<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Services\Procurement\Process\Contracts\ReconcileCategory;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use Illuminate\Contracts\Container\Container;
use Proxyma\Application\Recovery\Reconciler;
use Proxyma\Domain\Policy\TenantKey;

final readonly class ProxymaReconcileCategory implements ReconcileCategory
{
    public function __construct(private Container $container) {}

    public function name(): string
    {
        return 'proxyma_reconcile';
    }

    public function reconcile(?\Closure $heartbeat = null): int
    {
        $heartbeat?->__invoke();

        $maintenance = $this->container->make(ProxymaMaintenanceContext::class);
        $reconciler = $this->container->make(Reconciler::class);

        return $maintenance->run(
            ability: ProxymaMaintenanceContext::RECONCILE,
            callback: fn (): int => $reconciler->run(TenantKey::system())->changed,
        );
    }
}
