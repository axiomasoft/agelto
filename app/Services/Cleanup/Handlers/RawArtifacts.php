<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Diagnostics\RawArtifactRetention;

final readonly class RawArtifacts implements CleanupHandler
{
    public function __construct(private RawArtifactRetention $service) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $count = $this->service->prune(min(100, $context->limit), $context->ttlHours, $context->dryRun);

        return CleanupResult::counted($count, $context->dryRun);
    }
}
