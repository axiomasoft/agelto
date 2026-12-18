<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;

final readonly class PublishedOutbox implements CleanupHandler
{
    public function __construct(private OutboxRepository $service) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $count = $this->service->publishedBatch($context->ttlHours, $context->limit, $context->dryRun);

        return CleanupResult::counted($count, $context->dryRun);
    }
}
