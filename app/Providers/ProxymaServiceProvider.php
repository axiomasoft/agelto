<?php

declare(strict_types=1);

namespace App\Providers;

use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Repositories\Procurement\Proxy\TargetMappingRepository;
use App\Services\Procurement\Network\ProxymaReconcileCategory;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\ProxymaMaintenanceContext;
use App\Services\Procurement\Proxyma\Panel\AgeltoAuthorizer;
use App\Services\Procurement\Proxyma\Panel\AgeltoBindingTargetResolver;
use App\Services\Procurement\Proxyma\Panel\AgeltoExtensionPlugin;
use App\Services\Procurement\Proxyma\Panel\AgeltoTenantContext;
use App\Services\Procurement\Proxyma\Transport\TlsTrustAdapter;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Authorization\AuthorizationDenied;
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
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Admission\OwnerAuthority;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Contracts\Policy\PolicyResolver as PolicyResolverContract;
use Proxyma\Contracts\Security\SecretResolver;
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Egress\Guards\DraftOnlyPayloadGuard;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Filament\ProxymaFilamentServiceProvider;
use Proxyma\Infrastructure\Cache\PolicyResolutionCache;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Infrastructure\Telemetry\OperationsTelemetry;
use Proxyma\Laravel\Console\PruneCommand;
use Proxyma\Laravel\ProxymaServiceProvider as PackageProxymaServiceProvider;
use Proxyma\Tls\GostMtlsProfileRegistry;
use Psr\Log\LoggerInterface;

final class ProxymaServiceProvider extends ServiceProvider
{
    private const array MAINTENANCE_COMMANDS = [
        'proxyma:reconcile' => ProxymaMaintenanceContext::RECONCILE,
    ];

    private const string DESTINATION_POLICY_CACHE_KEY = 'proxyma.destination_policy.cache';

    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, AgeltoExtensionPlugin::class);

        $this->app->register(PackageProxymaServiceProvider::class);
        $this->app->scoped(ProcessOwnerAuthority::class);
        $this->app->scoped(AdapterSendGuard::class);
        $this->app->bind(OwnerAuthority::class, fn () => $this->app->make(ProcessOwnerAuthority::class));
        $this->app->bind(TlsTrustPolicy::class, TlsTrustAdapter::class);
        $this->app->scoped(RuntimeCaller::class);
        $this->app->scoped(ProxymaMaintenanceContext::class);
        $this->app->bind(Authorizer::class, AgeltoAuthorizer::class);
        $this->app->bind(TenantContextResolver::class, AgeltoTenantContext::class);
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

        if (! $this->app->runningInConsole()) {
            return;
        }

        // Область живёт ровно до выхода из handle, даже если CommandFinished не пришёл.
        $this->app->bindMethod([PruneCommand::class, 'handle'], function (PruneCommand $command): int {
            return $this->app->make(ProxymaMaintenanceContext::class)->run(ProxymaMaintenanceContext::PRUNE, $command->handle(...));
        });
        $events->listen(JobProcessing::class, function (): void {
            if ($this->app->make(ProxymaMaintenanceContext::class)->isActive(ProxymaMaintenanceContext::PRUNE)) {
                throw new AuthorizationDenied;
            }
        });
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
        $this->app->scoped(self::DESTINATION_POLICY_CACHE_KEY, static fn (): \stdClass => (object) ['policy' => null]);

        $this->app->bind(DestinationPolicy::class, static function (Application $app): DestinationPolicy {
            /** @var \stdClass $cache */
            $cache = $app->make(self::DESTINATION_POLICY_CACHE_KEY);
            if ($cache->policy instanceof DestinationPolicy) {
                return $cache->policy;
            }

            $dns = $app->make(DnsResolver::class);
            $privateTargets = [];
            $allowedPorts = [80, 443];
            $degraded = false;
            $config = $app->make(ConfigRepository::class);
            $agentHubEnabled = (bool) $config->get('llm.agenthub.enabled', $config->get('controllm.agenthub.enabled', false));

            if ($app->environment(['local', 'development']) && $agentHubEnabled) {
                $connections = $config->get('llm.agenthub.connections', $config->get('controllm.agenthub.connections', []));
                if (is_array($connections)) {
                    $db = $app->make(DatabaseManager::class)->connection();
                    foreach ($connections as $connectionKey => $connection) {
                        $origin = is_array($connection) ? ($connection['origin'] ?? null) : null;
                        if (! is_string($origin) || trim($origin) === '') {
                            continue;
                        }
                        try {
                            $canonical = CanonicalOrigin::fromUrl($origin);
                        } catch (\Throwable $failure) {
                            self::logDestinationWarning($app, 'proxyma_agenthub_origin_invalid', [
                                'connection' => (string) $connectionKey,
                                'exception' => $failure::class,
                            ]);

                            continue;
                        }
                        if (! in_array($canonical->port, $allowedPorts, true)) {
                            $allowedPorts[] = $canonical->port;
                        }
                        $addresses = [];
                        if (filter_var($canonical->host, FILTER_VALIDATE_IP) !== false) {
                            $addresses = [$canonical->host];
                        } elseif ($db->transactionLevel() === 0) {
                            try {
                                $addresses = $dns->resolve($canonical->host, 2000);
                            } catch (\Throwable $failure) {
                                $degraded = true;
                                self::logDestinationWarning($app, 'proxyma_agenthub_dns_failed', [
                                    'connection' => (string) $connectionKey,
                                    'host' => $canonical->host,
                                    'exception' => $failure::class,
                                ]);

                                continue;
                            }
                        } else {
                            $degraded = true;
                            self::logDestinationWarning($app, 'proxyma_agenthub_dns_skipped_in_transaction', [
                                'connection' => (string) $connectionKey,
                                'host' => $canonical->host,
                                'transaction_level' => $db->transactionLevel(),
                            ]);

                            continue;
                        }
                        $privateAddresses = [];
                        foreach ($addresses as $ip) {
                            if (filter_var($ip, FILTER_VALIDATE_IP) === false
                                || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                                continue;
                            }
                            $packed = @inet_pton($ip);
                            $canonicalIp = $packed !== false ? inet_ntop($packed) : false;
                            if (is_string($canonicalIp) && $canonicalIp !== '') {
                                $privateAddresses[] = $canonicalIp;
                            }
                        }
                        $privateAddresses = array_values(array_unique($privateAddresses));
                        if ($privateAddresses === []) {
                            continue;
                        }
                        try {
                            $targetIds = $app->make(TargetMappingRepository::class)->agentHubTargets($db, $canonical->value());
                        } catch (\Throwable $failure) {
                            $degraded = true;
                            self::logDestinationWarning($app, 'proxyma_agenthub_targets_unavailable', [
                                'connection' => (string) $connectionKey,
                                'origin' => $canonical->value(),
                                'exception' => $failure::class,
                            ]);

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

            $policy = new DestinationPolicy($dns, $privateTargets, $allowedPorts);
            if (! $degraded) {
                $cache->policy = $policy;
            }

            return $policy;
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
            $options = $app->make(ProxymaOptions::class);

            return new PhysicalHttpTransport(
                $app->make(ConnectionScope::class),
                $app->make(WireSealer::class),
                is_int($parameters['maxResponseBytes'] ?? null) ? $parameters['maxResponseBytes'] : 67_108_864,
                ($parameters['cancelled'] ?? null) instanceof \Closure ? $parameters['cancelled'] : null,
                directOnly: ($parameters['directOnly'] ?? false) === true,
                tempDir: is_string($parameters['tempDir'] ?? null) ? $parameters['tempDir'] : $app->storagePath('app/private/proxyma-tmp'),
                logger: $logger instanceof LoggerInterface ? $logger : null,
                draftOnlyGuard: $app->make(DraftOnlyPayloadGuard::class),
                draftOnlyProfiles: $options->egress->draftOnlyProfiles,
                gostProfiles: $app->bound(GostMtlsProfileRegistry::class)
                    ? $app->make(GostMtlsProfileRegistry::class)
                    : null,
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

    /** @param array<string, mixed> $context */
    private static function logDestinationWarning(Application $app, string $event, array $context): void
    {
        try {
            if ($app->bound('log')) {
                $app->make('log')->channel('network')->warning($event, $context);
            }
        } catch (\Throwable) {
        }
    }
}
