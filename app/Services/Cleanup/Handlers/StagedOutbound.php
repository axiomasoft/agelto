<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use Illuminate\Support\Facades\Storage;

final readonly class StagedOutbound implements CleanupHandler
{
    public function run(CleanupContext $context): CleanupResult
    {
        $disk = Storage::disk('local');
        $cutoff = $context->now->getTimestamp() - max(2, $context->ttlHours) * 3600;
        $count = 0;
        foreach ($disk->files('outbound/staged') as $path) {
            if (($stop = $context->budget?->stopReason()) !== null) {
                return new CleanupResult($count, $context->dryRun ? 0 : $count, reason: $stop);
            }
            if ($disk->lastModified($path) >= $cutoff) {
                continue;
            }
            if (! $context->dryRun && ! $disk->delete($path)) {
                throw new \RuntimeException('Не удалось удалить временный файл.');
            }
            if (++$count >= $context->limit) {
                break;
            }
        }

        return CleanupResult::counted($count, $context->dryRun);
    }
}
