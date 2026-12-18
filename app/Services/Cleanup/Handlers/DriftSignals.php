<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Repositories\Procurement\Parsing\ParsingDriftSignalRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use Carbon\CarbonImmutable;

final readonly class DriftSignals implements CleanupHandler
{
    public function __construct(private ParsingDriftSignalRepository $service) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $count = $this->service->pruneExpired(CarbonImmutable::instance($context->now), $context->ttlHours, $context->limit, $context->dryRun);

        return CleanupResult::counted($count, $context->dryRun);
    }
}
