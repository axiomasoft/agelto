<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\BlobRetentionCandidate;
use App\Enums\Procurement\Document\RetentionMode;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Support\Facades\Config;

final readonly class DocumentBlobs implements CleanupHandler
{
    public function __construct(
        private BlobRetentionRepository $repository,
        private DocumentBlobEviction $eviction,
        private ArtifactGcRepository $artifacts,
        private ArtifactGarbageCollector $collector,
    ) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if (! $context->dryRun && ! Config::boolean('documents.retention.enabled')) {
            return new CleanupResult(reason: 'storage_disabled');
        }

        return $this->sweep(RetentionMode::from(Config::string('documents.retention.policy')), $context->ttlHours, min(100, $context->limit), ! $context->dryRun);
    }

    public function preview(RetentionMode $mode, int $hours): CleanupResult
    {
        return $this->sweep($mode, $hours, PHP_INT_MAX, false);
    }

    private function sweep(RetentionMode $mode, int $hours, int $limit, bool $apply): CleanupResult
    {
        $policy = new BlobRetentionPolicy($mode, $hours);
        $grace = max(ArtifactGcRepository::ORPHAN_GRACE_SECONDS, $hours * 3600);
        $eligible = $orphans = $bytes = $evicted = $failed = $skipped = 0;
        $cursor = RetentionCursor::originals(Config::string('documents.retention.platform'), $mode);
        $budget = $limit !== PHP_INT_MAX ? max(10, $limit * 2) : PHP_INT_MAX;
        $originals = $this->repository->scan($policy, $limit !== PHP_INT_MAX ? $cursor->position() : 0, $budget);
        $lastExamined = null;
        $removedSources = [];
        foreach ($this->candidates($originals, $budget, $grace) as $id => $candidate) {
            if (is_int($id)) {
                $lastExamined = $id;
            }
            if ($candidate === null) {
                continue;
            }
            // Страница может содержать и архив, и его вложения. После удаления архива
            // вложения уже нельзя проверить, а в отчёте нельзя дважды считать место.
            if ($candidate instanceof BlobRetentionCandidate && isset($removedSources[$candidate->sourceDocumentId])) {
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
            try {
                if ($candidate instanceof BlobReference) {
                    $ticket = $this->artifacts->markDeletion($candidate, $grace);
                    $removed = $ticket !== null && $this->collector->deleteMarked($ticket);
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
            } catch (\Throwable) {
                $failed++;
            }
            if ($evicted >= $limit) {
                break;
            }
        }
        if ($apply && $lastExamined !== null) {
            $cursor->advance($lastExamined);
        }

        return new CleanupResult($eligible, $evicted, failed: $failed, bytes: $bytes, skipped: $skipped, orphans: $orphans);
    }

    /**
     * Курсор оригиналов числовой. Сироты идут отдельно по времени проверки и UUID.
     *
     * @param  \Generator<int, BlobRetentionCandidate|null>  $originals
     * @return \Generator<int|string, BlobRetentionCandidate|BlobReference|null>
     */
    private function candidates(\Generator $originals, int $budget, int $grace): \Generator
    {
        yield from $originals;

        $verifiedAt = $id = null;
        do {
            $size = min(100, $budget);
            $batch = $this->artifacts->unreferencedBatch($grace, $size, $verifiedAt, $id);
            foreach ($batch as $item) {
                $verifiedAt = $item->verifiedAt;
                $id = $item->blob->id;
                yield $id->value => $item->blob;
            }
            $budget -= count($batch);
        } while (count($batch) === $size && $budget > 0);
    }
}
