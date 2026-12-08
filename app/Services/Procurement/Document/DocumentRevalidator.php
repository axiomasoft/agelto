<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/** Allocates durable due cycles only. DocumentFeeder owns activation; ReconcileDaemon owns source recovery. */
final readonly class DocumentRevalidator
{
    public function __construct(private ProcessTransaction $transactions, private DocumentWorkRepository $works) {}

    /**
     * @param  (Closure(): void)|null  $heartbeat
     */
    public function recoverPreparationSources(?Closure $heartbeat = null, ?ProcessUuid &$cursor = null, int $limit = 50): int
    {
        if (! $this->autoDownloadEnabled()) {
            return 0;
        }

        $rows = $this->works->preparationStorageWaits(afterId: $cursor, limit: $limit);
        if ($rows === [] && $cursor !== null) {
            $cursor = null;
            $rows = $this->works->preparationStorageWaits(limit: $limit);
        }

        $recovered = 0;
        foreach ($rows as $work) {
            $cursor = new ProcessUuid($work->string('id'));
            $heartbeat?->__invoke();
            try {
                $present = Storage::disk($work->string('disk'))->fileExists($work->string('object_key'));
            } catch (FilesystemException) {
                continue;
            }

            if (! $present) {
                $scheduled = $this->transactions->run(fn (): bool => $this->works->ensureAnalysisDownloadLocked(
                    $work->int('document_id'),
                    ProcessUuid::derived('prepare-download-recovery:'.$work->string('id')),
                    $work->int('head_generation'),
                ));
                if ($scheduled) {
                    $recovered++;
                }
            }
        }

        if (count($rows) < $limit) {
            $cursor = null;
        }

        return $recovered;
    }

    public function allocate(int $documentId): ?ProcessUuid
    {
        if ($documentId < 1) {
            throw new \InvalidArgumentException('Document identity required.');
        }
        if (! $this->autoDownloadEnabled()) {
            return null;
        }
        $intent = new ProcessUuid((string) Str::uuid());

        return $this->transactions->run(fn (): ?ProcessUuid => $this->works->allocateRevalidationLocked(
            documentId: $documentId,
            intentId: $intent,
        ));
    }

    private function autoDownloadEnabled(): bool
    {
        try {
            return app(PipelineConcurrencySettings::class)->auto_download_enabled;
        } catch (MissingSettings|QueryException) {
            return true;
        }
    }
}
