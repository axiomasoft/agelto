<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Contracts\Authorization\TenantContextResolver;

final readonly class ProxymaRetention implements CleanupHandler
{
    public function __construct(private RetentionPruner $pruner, private TenantContextResolver $tenants) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if ($context->dryRun) {
            return new CleanupResult(reason: 'preview_unavailable');
        }
        $count = $this->pruner->prune($this->tenants->resolve()->tenant, max(1, $context->ttlHours * 3600), min(64, $context->limit));

        return CleanupResult::counted($count, false);
    }
}
