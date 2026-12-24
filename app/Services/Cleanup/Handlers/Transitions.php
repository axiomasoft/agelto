<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupReason;
use App\Repositories\Procurement\Process\Projection\TransitionStorage;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Projection\ProjectionPolicy;
use App\Services\Procurement\Process\Projection\ProjectionRetention;
use App\Services\Procurement\Process\Projection\RetentionPolicy;
use App\Services\Procurement\Process\Projection\RetentionService;

final readonly class Transitions implements CleanupHandler
{
    public function __construct(private RetentionService $retention, private RetentionPolicy $policy, private ProjectionPolicy $projection, private ProjectionRetention $pruner) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if (! app(TransitionStorage::class)->allowsLegacyPrune()) {
            return new CleanupResult(reason: 'partition_archive_required');
        }

        $extra = max(0, $context->ttlHours - $this->policy->transitionDays * 24);
        $now = $context->now->modify("-{$extra} hours");
        $limit = min($context->limit, $this->projection->pruneBatch);
        $cursor = null;
        $eligible = $deleted = 0;
        for ($i = 0; $i < 20; $i++) {
            if ($context->budget !== null && ($stop = $context->budget->stopReason()) !== null) {
                return new CleanupResult($eligible, $deleted, reason: $stop);
            }
            $ids = $this->retention->candidates($now, min($limit, $context->limit - $deleted), $cursor);
            $eligible += count($ids);
            if ($context->dryRun || $ids === []) {
                break;
            }
            if ($context->budget !== null && ($stop = $context->budget->stopReason()) !== null) {
                return new CleanupResult($eligible, $deleted, reason: $stop);
            }
            $result = $this->pruner->prune($ids);
            $deleted += $result->pruned;
            if ($result->deferredForMaintenance) {
                return new CleanupResult($eligible, $deleted, reason: CleanupReason::Maintenance->value);
            }
            if ($cursor === null || $deleted >= $context->limit) {
                break;
            }
        }

        return new CleanupResult($eligible, $deleted);
    }
}
