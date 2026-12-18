<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Support\Files\PipelineTemporaryFile;

final readonly class TemporaryFiles implements CleanupHandler
{
    public function run(CleanupContext $context): CleanupResult
    {
        $count = PipelineTemporaryFile::purgeOlderThan(max(1, $context->ttlHours) * 3600, $context->limit, $context->dryRun, $context->now->getTimestamp());

        return CleanupResult::counted($count, $context->dryRun);
    }
}
