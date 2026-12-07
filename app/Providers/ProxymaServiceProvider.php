<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Procurement\Network\ProxymaReconcileCategory;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use App\Services\Procurement\Proxyma\Panel\AgeltoAuthorizer;
use App\Services\Procurement\Proxyma\Panel\AgeltoBindingTargetResolver;
use App\Services\Procurement\Proxyma\Panel\AgeltoCatalogExtension;
use App\Services\Procurement\Proxyma\Panel\AgeltoExtensionPlugin;
use App\Services\Procurement\Proxyma\Panel\AgeltoTenantContext;
use App\Services\Procurement\Proxyma\Panel\SyncBrowserProfileOnCatalogMutation;
use App\Services\Procurement\Proxyma\Panel\UiAuthority;
use App\Services\Procurement\Proxyma\Transport\TlsTrustAdapter;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Contracts\Admission\OwnerAuthority;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogMutationFence;
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Domain\Catalog\Events\EndpointCredentialsRotated;
use Proxyma\Domain\Catalog\Events\EndpointRetired;
use Proxyma\Domain\Catalog\Events\EndpointUpserted;
use Proxyma\Domain\Catalog\Events\RouteEnabledChanged;
use Proxyma\Domain\Catalog\Events\RouteProfileUpserted;
use Proxyma\Domain\Catalog\Events\RouteUpserted;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Filament\Contracts\CatalogExtension;
use Proxyma\Filament\ProxymaFilamentServiceProvider;

final class ProxymaServiceProvider extends ServiceProvider
{
    private const array MAINTENANCE_COMMANDS = [
        'proxyma:reconcile' => ProxymaMaintenanceContext::RECONCILE,
        'proxyma:prune' => ProxymaMaintenanceContext::PRUNE,
    ];

    public function register(): void
    {
        $this->app->bind(ProxyResolver::class);
        $this->app->when(ProxyResolver::class)
            ->needs('$privateProxies')
            ->giveConfig('proxyma.private_proxies', []);
        $packmanPlugins = $this->app['config']->get('packman.plugins', []);
        if (! is_array($packmanPlugins)) {
            $packmanPlugins = [];
        }
        if (! in_array(AgeltoExtensionPlugin::class, $packmanPlugins, true)) {
            $packmanPlugins[] = AgeltoExtensionPlugin::class;
            $this->app['config']->set('packman.plugins', $packmanPlugins);
        }

        $this->app->register(InactiveProxymaServiceProvider::class);
        $this->app->scoped(ProcessOwnerAuthority::class);
        $this->app->scoped(AdapterSendGuard::class);
        $this->app->bind(OwnerAuthority::class, fn () => $this->app->make(ProcessOwnerAuthority::class));
        $this->app->bind(TlsTrustPolicy::class, TlsTrustAdapter::class);
        $this->app->scoped(RuntimeCaller::class);
        $this->app->scoped(ProxymaMaintenanceContext::class);
        $this->app->bind(Authorizer::class, AgeltoAuthorizer::class);
        $this->app->bind(TenantContextResolver::class, AgeltoTenantContext::class);
        $this->app->bind(CatalogMutationFence::class, UiAuthority::class);
        $this->app->bind(CatalogExtension::class, AgeltoCatalogExtension::class);
        $this->app->bind(BindingTargetResolver::class, AgeltoBindingTargetResolver::class);
        $this->app->register(ProxymaFilamentServiceProvider::class);

        $this->app->afterResolving(ReconcileDaemon::class, function (ReconcileDaemon $daemon): void {
            $daemon->register($this->app->make(ProxymaReconcileCategory::class));
        });
    }

    public function boot(Dispatcher $events): void
    {
        $events->listen(EndpointUpserted::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleEndpointUpserted']);
        $events->listen(EndpointCredentialsRotated::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleEndpointCredentialsRotated']);
        $events->listen(EndpointRetired::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleEndpointRetired']);
        $events->listen(RouteUpserted::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleRouteUpserted']);
        $events->listen(RouteEnabledChanged::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleRouteEnabledChanged']);
        $events->listen(RouteProfileUpserted::class, [SyncBrowserProfileOnCatalogMutation::class, 'handleRouteProfileUpserted']);

        if (! $this->app->runningInConsole()) {
            return;
        }

        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            $ability = self::MAINTENANCE_COMMANDS[$event->command] ?? null;
            if ($ability !== null) {
                $this->app->make(ProxymaMaintenanceContext::class)->begin(ability: $ability, owner: $event->input);
            }
        });
        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
            if (isset(self::MAINTENANCE_COMMANDS[$event->command])) {
                $this->app->make(ProxymaMaintenanceContext::class)->end($event->input);
            }
        });
    }
}
