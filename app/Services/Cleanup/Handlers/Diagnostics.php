<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;

final readonly class Diagnostics implements CleanupHandler
{
    public function __construct(private AnalysisDiagnosticsSandbox $service, private PipelineRunStateRepository $states) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $count = $this->service->purgeExpired(
            retentionDays: (int) ceil($context->ttlHours / 24),
            maxDeletes: $context->limit,
            nowUnix: $context->now->getTimestamp(),
            dryRun: $context->dryRun,
            canPurge: fn (string $entry): bool => $context->budget?->stopReason() === null
                && $this->states->canPurgeDiagnostics($entry),
        );

        return new CleanupResult($count, $context->dryRun ? 0 : $count, reason: $context->budget?->stopReason());
    }
}
