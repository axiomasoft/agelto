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
            canPurge: $this->states->canPurgeDiagnostics(...),
        );

        return CleanupResult::counted($count, $context->dryRun);
    }
}
