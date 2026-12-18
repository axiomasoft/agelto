<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;

final readonly class RuntimeStates implements CleanupHandler
{
    public function __construct(private PipelineRunStateRepository $service) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $count = $this->service->runtimeBatch($context->now, $context->ttlHours, $context->limit, $context->dryRun);

        return CleanupResult::counted($count, $context->dryRun);
    }
}
