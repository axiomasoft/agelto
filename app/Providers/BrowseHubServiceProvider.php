<?php

declare(strict_types=1);

namespace App\Providers;

use App\Repositories\Procurement\BrowseHub\AgeltoProcessCoreTaskGate;
use App\Services\Procurement\BrowseHub\AgeltoBlobArtifactStorage;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubPlugin;
use App\Services\Procurement\BrowseHub\AgeltoCatalogAuthRunner;
use App\Services\Procurement\BrowseHub\AgeltoPayloadValidator;
use App\Services\Procurement\BrowseHub\AgeltoProcessCoreTaskObserver;
use App\Services\Procurement\BrowseHub\AgeltoS3MultipartArtifactStorage;
use App\Services\Procurement\BrowseHub\EisRedirectHostsResolver;
use App\Services\Procurement\BrowseHub\PlatformChallengeProfileProvider;
use App\Services\Procurement\BrowseHub\Security\AgeltoBrowseHubAuthorizer;
use BrowseHub\Contracts\Authorization\Authorizer;
use BrowseHub\Contracts\Challenges\ChallengeProfileProvider;
use BrowseHub\Contracts\Challenges\PayloadValidator;
use BrowseHub\Contracts\Routing\AllowedHostsResolver;
use BrowseHub\Contracts\Storage\ArtifactStorage;
use BrowseHub\Contracts\Storage\MultipartArtifactStorage;
use BrowseHub\Contracts\Tasks\TaskLeaseGate;
use BrowseHub\Contracts\Tasks\TaskLifecycleObserver;
use BrowseHub\Database\BrowseHubSchemaSets;
use BrowseHub\Filament\BrowseHubFilamentServiceProvider;
use BrowseHub\Filament\BrowseHubPlugin;
use BrowseHub\Laravel\BrowseHubServiceProvider as PackageBrowseHubServiceProvider;
use BrowseHub\ProxymaBridge\BrowseHubProxymaBridgeServiceProvider;
use BrowseHub\ProxymaBridge\Contracts\CatalogAuthRunner;
use BrowseHub\ProxymaBridge\Plugins\BrowseHubProxymaPlugin;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * Registers BrowseHub core, Proxyma bridge, Filament plugin, host adapters, and package migrations.
 */
final class BrowseHubServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $packmanPlugins = $config->get('packman.plugins', []);
        if (! is_array($packmanPlugins)) {
            $packmanPlugins = [];
        }
        if (! in_array(AgeltoBrowseHubPlugin::class, $packmanPlugins, true)) {
            $packmanPlugins[] = AgeltoBrowseHubPlugin::class;
            $config->set('packman.plugins', $packmanPlugins);
        }

        $this->app->bind(Authorizer::class, AgeltoBrowseHubAuthorizer::class);
        $this->app->bind(ChallengeProfileProvider::class, PlatformChallengeProfileProvider::class);
        $this->app->bind(PayloadValidator::class, AgeltoPayloadValidator::class);
        $this->app->bind(AllowedHostsResolver::class, EisRedirectHostsResolver::class);
        $this->app->bind(TaskLeaseGate::class, AgeltoProcessCoreTaskGate::class);
        $this->app->bind(TaskLifecycleObserver::class, AgeltoProcessCoreTaskObserver::class);
        $this->app->bind(ArtifactStorage::class, AgeltoBlobArtifactStorage::class);
        $this->app->bind(MultipartArtifactStorage::class, AgeltoS3MultipartArtifactStorage::class);
        $this->app->scoped(CatalogAuthRunner::class, AgeltoCatalogAuthRunner::class);

        $this->app->bindIf(BrowseHubPlugin::class, static fn (): BrowseHubPlugin => new BrowseHubPlugin);
        $this->app->bindIf(BrowseHubProxymaPlugin::class, static fn (): BrowseHubProxymaPlugin => new BrowseHubProxymaPlugin);

        // Explicit package boot order: core -> proxyma-bridge -> filament.
        $this->app->register(PackageBrowseHubServiceProvider::class);
        $this->app->register(BrowseHubProxymaBridgeServiceProvider::class);
        $this->app->register(BrowseHubFilamentServiceProvider::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(BrowseHubSchemaSets::migrationsPath());
    }
}
