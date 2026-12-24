<?php

declare(strict_types=1);

namespace App\Services\Cleanup\Handlers;

use App\Enums\Cleanup\CleanupReason;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupHandler;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Execution\Uuid;

final readonly class ProxymaRetention implements CleanupHandler
{
    public function __construct(
        private RetentionPruner $pruner,
        private TenantContextResolver $tenants,
        private ProxymaMaintenanceContext $maintenance,
        private CatalogAccess $access,
    ) {}

    public function run(CleanupContext $context): CleanupResult
    {
        if (app()->isDownForMaintenance()) {
            return CleanupResult::skippedFor(CleanupReason::Maintenance);
        }

        if ($context->dryRun) {
            return $this->maintenance->run(ProxymaMaintenanceContext::PRUNE, function (): CleanupResult {
                $tenant = $this->tenants->resolve()->tenant;
                // Тот же системный ресурс, который проверяет RetentionPruner::prune.
                $this->access->authorize($tenant, ProxymaMaintenanceContext::PRUNE, new Uuid('00000000-0000-0000-0000-000000000001'));

                return CleanupResult::skippedFor(CleanupReason::PreviewUnavailable);
            });
        }

        $seconds = max(1, $context->ttlHours * 3600);

        return $context->removeIndividually(64, fn (): int => $this->maintenance->run(
            ProxymaMaintenanceContext::PRUNE,
            fn (): int => $this->pruner->prune($this->tenants->resolve()->tenant, $seconds, 1),
        ));
    }
}
