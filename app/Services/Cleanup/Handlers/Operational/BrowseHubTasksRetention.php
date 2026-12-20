<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers\Operational;

use App\Repositories\Cleanup\OperationalRetentionRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;

final readonly class BrowseHubTasksRetention implements CleanupHandler
{
    public function __construct(private OperationalRetentionRepository $repository) {}

    public function run(CleanupContext $context): CleanupResult
    {
        $failedTtlHours = $this->repository->effectiveBrowseHubFailedTtlHours($context->ttlHours);

        return $this->repository->batchDeleteBrowseHubTasks($context, $failedTtlHours);
    }
}
