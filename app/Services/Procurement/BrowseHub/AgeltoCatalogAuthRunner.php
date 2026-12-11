<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use BrowseHub\ProxymaBridge\Contracts\CatalogAuthRunner;
use Closure;
use LogicException;
use Override;

/**
 * Reentrant {@see CatalogAuthRunner} granting `ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ`.
 * Registered as scoped in the container so depth resets cleanly between requests and queue jobs.
 */
final class AgeltoCatalogAuthRunner implements CatalogAuthRunner
{
    private int $depth = 0;

    public function __construct(private readonly ProxymaMaintenanceContext $context) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    #[Override]
    public function runWithCatalogReadAccess(Closure $callback): mixed
    {
        if ($this->depth > 0) {
            return $callback();
        }

        if ($this->context->isActive() && ! $this->context->isActive(ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ)) {
            throw new LogicException('Another Proxyma maintenance context is already active without BrowseHub catalog read abilities.');
        }

        $this->depth++;
        try {
            return $this->context->run(ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ, $callback);
        } finally {
            $this->depth--;
        }
    }
}
