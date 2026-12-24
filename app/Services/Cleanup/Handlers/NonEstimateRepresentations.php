<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupReason;
use App\Repositories\Procurement\Document\EvictedDocumentRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupFailureReport;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Support\Facades\Config;

final readonly class NonEstimateRepresentations implements CleanupHandler
{
    public function __construct(private EvictedDocumentRepository $repository, private DocumentBlobEviction $eviction) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $apply = ! $context->dryRun;
        if ($apply && (! Config::boolean('documents.retention.enabled') || ! Config::boolean('documents.retention.representations_enabled'))) {
            return CleanupResult::skippedFor(CleanupReason::StorageDisabled);
        }
        $limit = min(100, $context->limit);
        $cursor = RetentionCursor::evictedRepresentations();
        $rows = $this->repository->representations($limit, $cursor->position(), hours: $context->ttlHours);
        $skipped = $failed = $evicted = $eligible = $bytes = 0;
        $last = $stop = null;
        foreach ($rows as $id => $row) {
            if (($stop = $context->budget?->stopReason()) !== null) {
                break;
            }
            $last = $id;
            if ($row === null) {
                continue;
            }
            if ($row->int('deletion_generation') > 0) {
                $skipped++;

                continue;
            }
            $eligible++;
            $bytes += $row->int('size_bytes');
            if ($apply) {
                try {
                    $evicted += (int) $this->eviction->evictRepresentation($row, $context->ttlHours);
                } catch (\Throwable $error) {
                    CleanupFailureReport::record(CleanupHandlerKey::DocumentsNonEstimates->value, $error);
                    $failed++;
                }
            }
        }
        if ($apply && $last !== null) {
            $cursor->advance($last);
        }

        return new CleanupResult($eligible, $evicted, failed: $failed, reason: $stop, bytes: $bytes, skipped: $skipped);
    }
}
