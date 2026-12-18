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
        $limit = min(100, $context->limit);
        if ($context->dryRun) {
            return new CleanupResult($this->service->prune($limit, $context->ttlHours, true));
        }

        return $context->removeIndividually($limit, fn (): int => $this->service->prune(1, $context->ttlHours));
    }
}
