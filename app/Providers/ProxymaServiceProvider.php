<?php

declare(strict_types=1);

namespace App\Providers;

use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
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
use App\Services\Procurement\Proxyma\Transport\TlsTrustAdapter;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\OutboundExecutor;
use Proxyma\Application\Execution\OutcomePolicyRegistry;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Application\Extensions\AttemptObservers;
use Proxyma\Application\Extensions\DefinitionRegistry;
use Proxyma\Application\Extensions\ExtensionConfiguration;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Application\Policy\SettingRegistry;
use Proxyma\Application\Recovery\CompletionCoordinator;
use Proxyma\Application\Routing\RouteSelector;
use Proxyma\Contracts\Admission\OwnerAuthority;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Contracts\Policy\PolicyResolver as PolicyResolverContract;
use Proxyma\Contracts\Security\SecretResolver;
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
use Proxyma\Infrastructure\Cache\PolicyResolutionCache;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Infrastructure\Telemetry\OperationsTelemetry;
use Proxyma\Laravel\ProxymaServiceProvider as PackageProxymaServiceProvider;
use Psr\Log\LoggerInterface;

final class ProxymaServiceProvider extends ServiceProvider
{
    private const array MAINTENANCE_COMMANDS = [
        'proxyma:reconcile' => ProxymaMaintenanceContext::RECONCILE,
        'proxyma:prune' => ProxymaMaintenanceContext::PRUNE,
    ];

    public function register(): void
    {
        $config = $this->app->make(ConfigRepository::class);
        $packmanPlugins = $config->get('packman.plugins', []);
        if (! is_array($packmanPlugins)) {
            $packmanPlugins = [];
        }
        if (! in_array(AgeltoExtensionPlugin::class, $packmanPlugins, true)) {
            $packmanPlugins[] = AgeltoExtensionPlugin::class;
            $config->set('packman.plugins', $packmanPlugins);
        }

        $this->app->register(PackageProxymaServiceProvider::class);
        $this->app->scoped(ProcessOwnerAuthority::class);
        $this->app->scoped(AdapterSendGuard::class);
        $this->app->bind(OwnerAuthority::class, fn () => $this->app->make(ProcessOwnerAuthority::class));
        $this->app->bind(TlsTrustPolicy::class, TlsTrustAdapter::class);
        $this->app->scoped(RuntimeCaller::class);
        $this->app->scoped(ProxymaMaintenanceContext::class);
        $this->app->bind(Authorizer::class, AgeltoAuthorizer::class);
        $this->app->bind(TenantContextResolver::class, AgeltoTenantContext::class);
        $this->app->bind(CatalogExtension::class, AgeltoCatalogExtension::class);
        $this->app->bind(BindingTargetResolver::class, AgeltoBindingTargetResolver::class);
        $this->app->register(ProxymaFilamentServiceProvider::class);

        $this->app->afterResolving(ReconcileDaemon::class, function (ReconcileDaemon $daemon): void {
            $daemon->register($this->app->make(ProxymaReconcileCategory::class));
        });
    }

    public function boot(Dispatcher $events): void
    {
        $this->loadMigrationsFrom(base_path('vendor/axiomasoft/proxyma-core/database/migrations'));

        $this->app->booted(function (): void {
            $this->bindAgeltoOverrides();
        });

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

    private function bindAgeltoOverrides(): void
    {
        $this->app->bind(DestinationPolicy::class, static function (Application $app): DestinationPolicy {
            $dns = $app->make(DnsResolver::class);
            $privateTargets = [];
            $allowedPorts = [80, 443];

            if ($app->environment(['local', 'development']) && (bool) $app->make(ConfigRepository::class)->get('controllm.agenthub.enabled', false)) {
                $connections = $app->make(ConfigRepository::class)->get('controllm.agenthub.connections', $app->make(ConfigRepository::class)->get('llm.agenthub.connections', []));
                if (is_array($connections)) {
                    $db = $app->make(DatabaseManager::class)->connection();
                    foreach ($connections as $connection) {
                        $origin = is_array($connection) ? ($connection['origin'] ?? null) : null;
                        if (! is_string($origin) || trim($origin) === '') {
                            continue;
                        }
                        try {
                            $canonical = CanonicalOrigin::fromUrl($origin);
                        } catch (\Throwable) {
                            continue;
                        }
                        if (! in_array($canonical->port, $allowedPorts, true)) {
                            $allowedPorts[] = $canonical->port;
                        }
                        $addresses = [];
                        try {
                            $addresses = $dns->resolve($canonical->host, 2000);
                        } catch (\Throwable) {
                            continue;
                        }
                        $privateAddresses = array_values(array_filter(
                            $addresses,
                            static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false
                                && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false,
                        ));
                        if ($privateAddresses === []) {
                            continue;
                        }
                        try {
                            $targetIds = $db->table('prc_proxyma_target_links as l')
                                ->join('prc_source_targets as s', 's.id', '=', 'l.source_target_id')
                                ->where('s.provider_key', 'agenthub')
                                ->where('s.capability', 'provider')
                                ->where('s.canonical_origin', $canonical->value())
                                ->whereNull('s.retired_at')
                                ->pluck('l.target_id')
                                ->all();
                        } catch (\Throwable) {
                            continue;
                        }
                        foreach ($targetIds as $targetId) {
                            if (is_string($targetId) && $targetId !== '') {
                                $privateTargets[$targetId][$canonical->host] = $privateAddresses;
                            }
                        }
                    }
                }
            }

            return new DestinationPolicy($dns, $privateTargets, $allowedPorts);
        });
        $this->app->bind(DestinationResolver::class, DestinationPolicy::class);

        $this->app->bind(PolicyResolver::class, static function (Application $app): PolicyResolver {
            $configuration = $app->make(ConfigRepository::class);
            $config = $configuration->get('proxyma.policy', []);
            $config = is_array($config) ? $config : [];
            $connection = $configuration->get('proxyma.connection', 'pgsql');

            return new PolicyResolver(
                db: $app->make(DatabaseManager::class)->connection(is_string($connection) ? $connection : 'pgsql'),
                access: $app->make(CatalogAccess::class),
                registry: null,
                cache: $app->make(PolicyResolutionCache::class),
                registryResolver: static fn (): SettingRegistry => $app->make(SettingRegistry::class),
                policyConfigResolver: static function () use ($app): array {
                    $value = $app->make(ConfigRepository::class)->get('proxyma.policy', []);
                    /** @var array<string, mixed> $policy */
                    $policy = is_array($value) ? $value : [];

                    return $policy;
                },
                defaultPanelKey: is_string($config['default_panel'] ?? null) ? $config['default_panel'] : 'default',
                definitions: $app->make(DefinitionRegistry::class),
            );
        });
        $this->app->bind(PhysicalTransport::class, static function (Application $app, array $parameters): PhysicalHttpTransport {
            $logger = $app->bound('log') ? $app->make('log')->channel('network') : null;

            return new PhysicalHttpTransport(
                $app->make(ConnectionScope::class),
                $app->make(WireSealer::class),
                is_int($parameters['maxResponseBytes'] ?? null) ? $parameters['maxResponseBytes'] : 67_108_864,
                ($parameters['cancelled'] ?? null) instanceof \Closure ? $parameters['cancelled'] : null,
                directOnly: ($parameters['directOnly'] ?? false) === true,
                tempDir: is_string($parameters['tempDir'] ?? null) ? $parameters['tempDir'] : $app->storagePath('app/private/proxyma-tmp'),
                logger: $logger instanceof LoggerInterface ? $logger : null,
            );
        });
        $this->app->bind(OutboundExecutor::class, static fn (Application $app, array $parameters): OutboundExecutor => new OutboundExecutor(
            $app->make(ConnectionScope::class), $app->make(CatalogQueries::class),
            ($parameters['policies'] ?? null) instanceof PolicyResolverContract ? $parameters['policies'] : $app->make(PolicyResolverContract::class),
            $app->make(DestinationResolver::class),
            ($parameters['selector'] ?? null) instanceof RouteSelector ? $parameters['selector'] : $app->make(RouteSelector::class),
            $app->make(ProxyResolver::class), $app->make(SecretResolver::class),
            $app->make(TlsTrustPolicy::class), $app->make(WireSealer::class),
            $app->make(OperationCommands::class), $app->make(ReservationService::class), $app->make(ClaimSend::class),
            ($parameters['transport'] ?? null) instanceof PhysicalTransport ? $parameters['transport'] : $app->make(PhysicalTransport::class),
            $app->make(OutcomePolicyRegistry::class), $app->make(CompletionCoordinator::class),
            telemetry: $app->make(OperationsTelemetry::class), observers: $app->make(AttemptObservers::class),
        ));
        // Frozen definitions содержат scoped guards/resolvers; worker не наследует чужой scope.
        $this->app->scoped(DefinitionRegistry::class, function (): DefinitionRegistry {
            $registry = new DefinitionRegistry($this->app->make(SettingRegistry::class));
            $configuration = $this->app->make(ExtensionConfiguration::class);
            $rawConfig = config('proxyma.extensions', []);
            if (! is_array($rawConfig)) {
                throw new \LogicException('Proxyma extensions configuration must be an array.');
            }
            $config = [];
            foreach ($rawConfig as $key => $value) {
                if (! is_string($key)) {
                    throw new \LogicException('Proxyma extensions configuration keys must be strings.');
                }
                $config[$key] = $value;
            }
            $configuration->register($registry, $config);
            $registry->freeze();
            $configuration->validate($registry, $config);

            return $registry;
        });
    }
}
