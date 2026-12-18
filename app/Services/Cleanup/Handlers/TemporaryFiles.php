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
        $age = max(1, $context->ttlHours) * 3600;
        $now = $context->now->getTimestamp();
        if ($context->dryRun) {
            return new CleanupResult(PipelineTemporaryFile::purgeOlderThan($age, $context->limit, true, $now));
        }

        return $context->removeIndividually($context->limit, fn (): int => PipelineTemporaryFile::purgeOlderThan($age, 1, false, $now));
    }
}
