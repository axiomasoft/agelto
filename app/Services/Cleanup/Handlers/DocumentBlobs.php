<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupReason;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Cleanup\BlobSweep;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Services\Cleanup\CleanupBudget;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupFailureReport;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

final readonly class DocumentBlobs implements CleanupHandler
{
    public function __construct(
        private BlobSweep $queues,
        private DocumentBlobEviction $eviction,
        private ArtifactGarbageCollector $collector,
    ) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if (! $context->dryRun && ! Config::boolean('documents.retention.enabled')) {
            return CleanupResult::skippedFor(CleanupReason::StorageDisabled);
        }

        return $this->sweep(RetentionMode::from(Config::string('documents.retention.policy')), $context->ttlHours, min(100, $context->limit), ! $context->dryRun, $context->budget);
    }

    public function preview(RetentionMode $mode, int $hours): CleanupResult
    {
        return $this->sweep($mode, $hours, PHP_INT_MAX, false);
    }

    private function sweep(RetentionMode $mode, int $hours, int $limit, bool $apply, ?CleanupBudget $budget = null): CleanupResult
    {
        $policy = new BlobRetentionPolicy($mode, $hours);
        $grace = max(ArtifactGcRepository::ORPHAN_GRACE_SECONDS, $hours * 3600);
        $eligible = $orphans = $bytes = $evicted = $failed = $skipped = 0;
        $removedSources = [];
        foreach ($this->queues->candidates($policy, $grace, $limit, $apply, $budget) as $candidate) {
            // Страница может содержать и архив, и его вложения. После удаления архива
            // вложения уже нельзя проверить, а в отчёте нельзя дважды считать место.
            if ($candidate instanceof BlobRetentionCandidate && isset($removedSources[$candidate->sourceDocumentId])) {
                continue;
            }
            // У восстановленного объекта прежний физический ключ. До смены ключа
            // или появления versioned DELETE не выдаём второе разрешение.
            if ($candidate instanceof BlobRetentionCandidate && $candidate->generation > 0) {
                $skipped++;

                continue;
            }
            $blob = $candidate instanceof BlobReference ? $candidate : $candidate->blob;
            $orphans += (int) ($candidate instanceof BlobReference);
            $eligible++;
            $bytes += $blob->sizeBytes;
            if (! $apply) {
                if ($candidate instanceof BlobRetentionCandidate && $candidate->archive === null) {
                    $removedSources[$candidate->documentId] = true;
                }

                if ($eligible >= $limit) {
                    break;
                }

                continue;
            }
            $retry = 'cleanup.blobs.retry.'.$blob->id->value;
            if (Cache::has($retry)) {
                $skipped++;

                continue;
            }
            try {
                if ($candidate instanceof BlobReference) {
                    $ticket = $this->queues->claimOrphan($candidate, $grace);
                    // После claim завершаем именно эту попытку, новый объект потребует новой проверки бюджета.
                    $removed = $ticket !== null && $this->collector->deleteMarked($ticket);
                    if ($ticket !== null && ! $removed) {
                        throw new \RuntimeException('Document deletion was not confirmed.');
                    }
                } else {
                    $removed = $this->eviction->evict($candidate, $policy);
                }
                if ($removed) {
                    $evicted++;
                    if ($candidate instanceof BlobRetentionCandidate && $candidate->archive === null) {
                        $removedSources[$candidate->documentId] = true;
                    }
                } else {
                    $skipped++;
                }
            } catch (\Throwable $error) {
                CleanupFailureReport::record(CleanupHandlerKey::DocumentsBlobs->value, $error, $blob->id);
                Cache::put($retry, $error::class, 300);
                $failed++;
            }
            if ($evicted >= $limit) {
                break;
            }
        }

        return new CleanupResult($eligible, $evicted, failed: $failed, reason: $budget?->stopReason(), bytes: $bytes, skipped: $skipped, orphans: $orphans);
    }
}
