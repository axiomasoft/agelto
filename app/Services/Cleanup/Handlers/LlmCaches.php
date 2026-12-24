<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupReason;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;

final readonly class LlmCaches implements CleanupHandler
{
    public function __construct(private AssetRepository $assets, private CallScopeRepository $scopes) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if ($context->dryRun) {
            return CleanupResult::skippedFor(CleanupReason::PreviewUnavailable);
        }

        $assets = $this->assets->pruneExpired();
        if (($stop = $context->budget?->stopReason()) !== null) {
            $count = $assets['files'] + $assets['caches'];

            return new CleanupResult($count, $count, reason: $stop);
        }
        $scopes = $this->scopes->pruneExpired($context->now->modify("-{$context->ttlHours} hours"), $context->limit);

        return CleanupResult::counted($assets['files'] + $assets['caches'] + $scopes, false);
    }
}
