<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupReason;
use App\Repositories\Procurement\Document\RepresentationRetentionRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupFailureReport;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Document\Retention\DocumentRepresentationEviction;
use App\Services\Procurement\Document\Retention\RetentionCursor;
use Illuminate\Support\Facades\Config;

final readonly class Representations implements CleanupHandler
{
    public function __construct(private RepresentationRetentionRepository $repository, private DocumentRepresentationEviction $eviction) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $apply = ! $context->dryRun;
        if ($apply && ! Config::boolean('documents.retention.representations_enabled')) {
            return CleanupResult::skippedFor(CleanupReason::StorageDisabled);
        }
        $days = max(1, (int) ceil($context->ttlHours / 24));
        $limit = min(100, $context->limit);
        $cursor = RetentionCursor::representations($days);
        $rows = $this->repository->candidates($days, $limit, $cursor->position());
        $failed = $retired = 0;
        $last = $stop = null;
        if ($apply) {
            foreach ($rows as $candidate) {
                if (($stop = $context->budget?->stopReason()) !== null) {
                    break;
                }
                $last = $candidate->id;
                try {
                    $retired += (int) $this->eviction->retire($candidate, $days);
                } catch (\Throwable $error) {
                    CleanupFailureReport::record(CleanupHandlerKey::DocumentsRepresentations->value, $error);
                    $failed++;
                }
            }
            // Повреждённая замена не должна блокировать все следующие партии.
            if ($last !== null) {
                $cursor->advance($last);
            }
        }

        return new CleanupResult(count($rows), archived: $retired, failed: $failed, reason: $stop);
    }
}
