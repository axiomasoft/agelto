<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrIssues;
use App\Services\Procurement\Prepare\Archive\ZipInventory;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Fail-open публикатор `document-ir/1` из живого `PrepareHandler` и legacy `RepresentationWriter` (IR0.1, S12 §1).
 *
 * Жёсткие инварианты:
 * - при `INTEL_IR_ENABLED=false` выполняется ровно 0 обращений к `intel`, `intel_s3` и построителю;
 * - любая публикация/касание `last_seen_month` выполняется строго вне открытой транзакции `pgsql`
 *   (через `DB::afterCommit()`, если транзакция активна);
 * - любая ошибка перехватывается, пишется в `ProcessLog::sinkFailed()` и никогда не прерывает `Prepare` или сметы.
 */
final readonly class DocumentIrPublisher
{
    public function __construct(
        private DocumentIrBuilder $builder,
        private DocumentIrStore $store,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<LayoutBlockInput>  $layoutBlocks
     */
    public function publishBestEffort(
        string $contentSha256,
        RepresentationKind $kind,
        string $content,
        ?string $sourceExt = null,
        string $mime = 'text/plain',
        array $meta = [],
        ?PrepareOcrCheckpoint $manifest = null,
        array $layoutBlocks = [],
    ): void {
        if (! $this->store->isEnabled()) {
            return;
        }

        $task = function () use ($contentSha256, $kind, $content, $sourceExt, $mime, $meta, $manifest, $layoutBlocks): void {
            try {
                if (! $this->store->isEnabled()) {
                    return;
                }

                $envelope = $this->builder->build(
                    kind: $kind,
                    content: $content,
                    sourceExt: $sourceExt,
                    mime: $mime,
                    meta: $meta,
                    manifest: $manifest,
                    layoutBlocks: $layoutBlocks,
                );

                $this->store->put($contentSha256, $envelope);
            } catch (\Throwable $failure) {
                ProcessLog::sinkFailed('document_ir', $failure);
            }
        };

        $this->runOutsidePgsqlTransaction($task);
    }

    public function publishFromArtifactBestEffort(
        string $contentSha256,
        DocumentVersion $version,
        PreparedDocument $prepared,
    ): void {
        if (! $this->store->isEnabled()) {
            return;
        }

        $sourceExt = $version->extension !== ''
            ? $version->extension
            : (string) pathinfo($version->filename, PATHINFO_EXTENSION);

        $task = function () use ($contentSha256, $sourceExt, $prepared, $version): void {
            try {
                if (! $this->store->isEnabled()) {
                    return;
                }

                $reservation = $prepared->text->reservation;
                $stream = Storage::disk($reservation->disk)->readStream($reservation->objectKey());
                if (! is_resource($stream)) {
                    throw new \RuntimeException('Prepared IR input unavailable.');
                }
                try {
                    $content = stream_get_contents($stream, $prepared->text->sizeBytes + 1);
                } finally {
                    fclose($stream);
                }
                if (! is_string($content) || strlen($content) !== $prepared->text->sizeBytes
                    || ! hash_equals($prepared->text->hash->hex, hash('sha256', $content))
                    || $version->id !== $prepared->head->versionId || $version->content_hash !== $contentSha256) {
                    throw new \RuntimeException('Prepared IR input mismatch.');
                }

                $envelope = $this->builder->build(
                    kind: $prepared->kind,
                    content: $content,
                    sourceExt: $sourceExt !== '' ? $sourceExt : null,
                    mime: $prepared->mime,
                    meta: $prepared->meta,
                    manifest: $prepared->manifest,
                );

                app(DocumentIrProof::class)->publish($version->id, $contentSha256, $prepared->text->hash->hex, $envelope, $content);
            } catch (\Throwable $failure) {
                try {
                    DocumentIrIssues::failure($version->id, $failure);
                } catch (\Throwable $diagnosticFailure) {
                    ProcessLog::sinkFailed('document_ir_issues', $diagnosticFailure);
                }
                ProcessLog::sinkFailed('document_ir', $failure);
            }
        };

        $this->runOutsidePgsqlTransaction($task);
    }

    public function touchLastSeenBestEffort(string $contentSha256, ?ReusedPreparedDocument $reuse = null): void
    {
        if (! $this->store->isEnabled()) {
            return;
        }

        $task = function () use ($contentSha256, $reuse): void {
            try {
                if (! $this->store->isEnabled()) {
                    return;
                }

                $this->store->touchLastSeen($contentSha256);
                if ($reuse !== null && $reuse->head->versionId !== null && $reuse->sourceContentHash->hex === $contentSha256) {
                    app(DocumentIrProof::class)->verifyExisting($reuse->head->versionId, $contentSha256, $reuse->representationHash->hex);
                }
            } catch (\Throwable $failure) {
                ProcessLog::sinkFailed('document_ir_touch', $failure);
            }
        };

        $this->runOutsidePgsqlTransaction($task);
    }

    public function publishZipBestEffort(string $sha, string $path, ExpandedArchiveResult|UnprocessableDocumentResult $result): void
    {
        $version = $result->head->versionId;
        if (! $this->store->isEnabled() || $version === null) {
            return;
        }
        try {
            // The workspace is gone after prepare. Do not defer access to the staged bytes.
            $ir = ZipDocumentIr::build(ZipInventory::prepared($path, $result));
            $this->runOutsidePgsqlTransaction(static function () use ($version, $sha, $ir): void {
                try {
                    $digest = $ir->meta['prepared_sha256'] ?? null;
                    if (is_string($digest)) {
                        app(DocumentIrProof::class)->publish($version, $sha, $digest, $ir);
                    }
                } catch (\Throwable $failure) {
                    ProcessLog::sinkFailed('document_ir_zip', $failure);
                    try {
                        DocumentIrIssues::failure($version, $failure);
                    } catch (\Throwable $diagnosticFailure) {
                        ProcessLog::sinkFailed('document_ir_issues', $diagnosticFailure);
                    }
                }
            });
        } catch (\Throwable $failure) {
            ProcessLog::sinkFailed('document_ir_zip', $failure);
        }
    }

    /**
     * @param  \Closure(): void  $task
     */
    private function runOutsidePgsqlTransaction(\Closure $task): void
    {
        if (DB::connection('pgsql')->transactionLevel() > 0) {
            DB::connection('pgsql')->afterCommit($task);

            return;
        }

        $task();
    }
}
