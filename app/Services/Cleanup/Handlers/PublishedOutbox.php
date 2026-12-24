<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Cleanup\CleanupReason;
use App\Repositories\Cleanup\CleanupHistory;
use App\Repositories\Cleanup\OutboxCleanup;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use Illuminate\Support\Facades\Log;

final readonly class PublishedOutbox implements CleanupHandler
{
    public function __construct(private OutboxCleanup $service, private CleanupHistory $history) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $reserve = 100 + max(1, (int) ceil(1.5 * $this->history->averageMs(CleanupHandlerKey::ProcessOutbox->value)));
        if (($context->budget?->remainingMs() ?? PHP_INT_MAX) < $reserve) {
            return CleanupResult::skippedFor(CleanupReason::PartialBudget);
        }
        $pressure = $this->service->sample($context);
        Log::info('cleanup.outbox', $pressure + ['batch' => $context->limit, 'dry_run' => $context->dryRun]);

        return $this->service->batch($context, $reserve);
    }
}
