<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers\Operational;

use App\Repositories\Cleanup\AttemptsRetentionRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;

final readonly class ProcessAttemptsRetention implements CleanupHandler
{
    public function __construct(private AttemptsRetentionRepository $repository) {}

    public function run(CleanupContext $context): CleanupResult
    {
        return $this->repository->runRetention($context);
    }
}
