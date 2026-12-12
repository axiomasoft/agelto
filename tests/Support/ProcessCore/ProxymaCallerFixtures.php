<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\TrafficClass;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\StandaloneOutboundClient;
use App\Services\Procurement\Proxyma\Caller\AdapterSendGuard;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerPolicyContext;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Services\Procurement\Proxyma\Catalog\ProcessOwnerAuthority;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Admission\DemandQueue;
use Proxyma\Application\Admission\OperationCommands;
use Proxyma\Application\Admission\ReservationService;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Application\Extensions\DefinitionRegistry;
use Proxyma\Application\Extensions\ExtensionConfiguration;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Application\Policy\SettingRegistry;
use Proxyma\Application\Routing\RouteSelector;
use Proxyma\Contracts\Admission\WorkBudget;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Contracts\Extensions\ExtensionProvider;
use Proxyma\Contracts\Policy\PolicyCommands;
use Proxyma\Contracts\Security\SecretResolver;
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\DemandWait;
use Proxyma\Domain\Admission\ReservationInput;
use Proxyma\Domain\Catalog as C;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\IdempotencyClass;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\RouteSelectionContext;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\ScheduledPermit;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Panels\PanelSlot;
use Proxyma\Domain\Policy as P;
use Proxyma\Infrastructure\Database\CatalogProvisioner;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Proxyma\Infrastructure\Http\DnsResolver;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\TestEnvironmentGuard;

final class ProxymaCallerFixtures implements ExtensionProvider
{
    public const string DIRECT_ROUTE_ID = '00000000-0000-4000-8000-000000000001';

    public const string DEFAULT_PROFILE_ID = '00000000-0000-4000-8000-000000000002';

    public function register(DefinitionRegistry $registry): void
    {
        $registry->registerPanel(new P\PanelDefinition('default', 'agelto.subjects',
            array_map(static fn (TrafficClass $traffic): PanelSlot => new PanelSlot($traffic->value,
                ['timeout.connect_ms', 'timeout.read_ms', 'timeout.total_ms', 'retry.max_attempts', 'retry.delays_ms',
                    'http.max_redirects', 'route.allow_direct', 'routes.denied', 'destinations.allowed', 'route.strategy']), TrafficClass::cases())));
    }

    public static function install(WireFixture $wire, string $routeStrategy = 'uniform_random', int $emissionIntervalUs = 100_000, int $maxInflight = 2): void
    {
        TestEnvironmentGuard::assertActiveTestDatabase(app());
        $expectedDb = config('database.connections.pgsql.database');
        if (getenv('PROCESS_CORE_TEST') !== '1' || DB::selectOne('SELECT current_database() AS db')->db !== $expectedDb) {
            throw new \LogicException('Caller fixtures require isolated agelto_test.');
        }
        $package = base_path('vendor/axiomasoft/proxyma-core');
        // RefreshDatabase удаляет tables/migration records, но PostgreSQL trigger functions остаются.
        // Guard выше и stopped serial rig ограничивают cleanup только disposable package schema.
        if (! DB::table('migrations')->where('migration', '2026_11_09_000001_create_pxm_authority_tables')->exists()) {
            foreach (DB::select("SELECT p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
                WHERE n.nspname='public' AND p.proname LIKE 'pxm\\_%' ESCAPE '\\' AND p.prorettype='trigger'::regtype AND p.pronargs=0") as $function) {
                $name = DB::connection()->getQueryGrammar()->wrap($function->proname);
                DB::statement("DROP FUNCTION {$name}() CASCADE");
            }
        }
        if (Artisan::call('migrate', ['--path' => [$package.'/database/migrations', $package.'/src/Laravel/Migrations'],
            '--realpath' => true, '--force' => true]) !== 0) {
            throw new \RuntimeException('Package caller migrations failed.');
        }
        $tables = DB::select("SELECT tablename FROM pg_tables WHERE schemaname='public' AND tablename LIKE 'pxm\\_%' ESCAPE '\\'");
        DB::statement('TRUNCATE '.implode(', ', array_map(fn ($r) => '"'.$r->tablename.'"', $tables)).' CASCADE');
        DB::statement('TRUNCATE prc_proxyma_target_links');
        self::configure();
        $tenant = P\TenantKey::system();
        $actor = fn () => new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'isolated local caller', 0, Uuid::random()->value);
        app(PolicyCommands::class)->update(new P\UpdatePolicyCommand(Uuid::random(), $tenant, P\PolicyScope::Global,
            P\TenantKey::SYSTEM, '{"schema_version":1,"operations":{}}', $actor()));
        $catalog = app(CatalogCommands::class);
        $directId = new Uuid(self::DIRECT_ROUTE_ID);
        $directEgress = app(OutboundPolicy::class)->directEgressId;
        $catalog->upsertRoute(new C\UpsertRouteCommand($directId, $tenant, 'direct', C\RouteKind::Direct, null, true,
            C\EgressIdentity::explicit($directEgress), null, false, $actor()));
        $fallback = new Uuid(self::DEFAULT_PROFILE_ID);
        $defaultProfileKey = app(OutboundPolicy::class)->defaultRouteProfile;
        $catalog->upsertProfile(new C\UpsertRouteProfileCommand($fallback, $tenant, $defaultProfileKey, [$directId], $routeStrategy, $actor()));
        $providerProfileKey = app(OutboundPolicy::class)->providerRouteProfile;
        if ($providerProfileKey !== $defaultProfileKey) {
            $catalog->upsertProfile(new C\UpsertRouteProfileCommand(Uuid::random(), $tenant, $providerProfileKey, [$directId], $routeStrategy, $actor()));
        }
        $routeRows = [(object) ['id' => $directId->value, 'egress_id' => $directEgress]];
        $origins = [];
        $ports = [];
        foreach (DB::table('prc_source_targets')->whereNull('retired_at')->get() as $target) {
            $id = new Uuid($target->id);
            $origin = C\CanonicalOrigin::fromUrl($target->canonical_origin);
            $budgets = [$origin->budgetScopeKey() => new P\BudgetConstraint($origin->budgetScopeKey(), $emissionIntervalUs, 1, $maxInflight, true)];
            foreach ($routeRows as $route) {
                $routeScope = $origin->routeScopeKey(new Uuid($route->id));
                $routeBudget = new P\BudgetConstraint($routeScope, $emissionIntervalUs, 1, $maxInflight, true);
                $budgets[$routeScope] = $routeBudget;
                $egressScope = $origin->egressScopeKey(new C\EgressIdentity($route->egress_id));
                $egressBudget = new P\BudgetConstraint($egressScope, $routeBudget->emissionIntervalUs, $routeBudget->burst,
                    $routeBudget->maxInflight, true, $routeBudget->hourLimit, $routeBudget->dayLimit);
                $budgets[$egressScope] = isset($budgets[$egressScope])
                    ? $budgets[$egressScope]->intersect($egressBudget)
                    : $egressBudget;
            }
            $catalog->upsertTarget(new C\UpsertTargetCommand($id, $tenant, 'source:'.$target->id, $origin, 'default', $actor(), array_values($budgets)));
            $probeBudget = new P\BudgetConstraint($origin->probeScopeKey(), $emissionIntervalUs, 1, $maxInflight, true);
            DB::transaction(function () use ($tenant, $probeBudget): void {
                $provisioner = new CatalogProvisioner(DB::connection());
                $provisioner->lockCatalog($tenant);
                $provisioner->materialize($tenant, [$probeBudget]);
            });
            DB::table((new TargetLink)->getTable())->insert(['source_target_id' => $target->id, 'tenant_key' => P\TenantKey::SYSTEM,
                'target_id' => $target->id, 'source_revision' => $target->policy_version]);
            $origins[$target->id] = [$origin->host => ['127.0.0.1']];
            $ports[] = $origin->port;
        }
        foreach (DB::table('prc_source_targets')->whereNotNull('platform_id')->distinct()->pluck('platform_id') as $id) {
            foreach (TrafficClass::cases() as $traffic) {
                app(BindingCommands::class)->bindPolicy(new P\BindSubjectPolicyCommand(new P\SubjectRef($tenant, 'platform', (string) $id),
                    $fallback, 'fixture-caller', $actor(), slotKey: $traffic->value));
            }
        }
        foreach (DB::table('prc_source_targets')->where('capability', 'provider')->whereNotNull('provider_key')->distinct()->pluck('provider_key') as $provider) {
            if (DB::table('llm_providers')->where('code', $provider)->where('is_active', true)->exists()) {
                app(BindingCommands::class)->bindPolicy(new P\BindSubjectPolicyCommand(new P\SubjectRef($tenant, 'provider', $provider),
                    $fallback, 'fixture-caller', $actor(), 'agelto.provider', 'llm'));
            }
        }
        foreach (TrafficClass::cases() as $traffic) {
            app(BindingCommands::class)->bindPolicy(new P\BindSubjectPolicyCommand(new P\SubjectRef($tenant, 'system', 'network'),
                $fallback, 'fixture-caller', $actor(), slotKey: $traffic->value));
        }
        foreach (['platform' => DB::table('prc_source_targets')->whereNotNull('platform_id')->distinct()->pluck('platform_id')->all(),
            'system' => ['network']] as $type => $ids) {
            foreach ($ids as $id) {
                foreach (['acquisition' => ['listing', 'detail', 'status_refresh'], 'document' => ['download'],
                    'reference' => ['reference'], 'notification' => ['notification']] as $panel => $slots) {
                    foreach ($slots as $slot) {
                        app(BindingCommands::class)->bindPolicy(new P\BindSubjectPolicyCommand(new P\SubjectRef($tenant, $type, (string) $id),
                            $fallback, 'fixture-caller', $actor(), 'agelto.'.$panel, $slot));
                    }
                }
            }
        }
        foreach (['route_health', 'route_target_health', 'profile_health', 'target_health'] as $name) {
            DB::table(PackageSchema::tables()[$name])->update($name === 'target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed']);
        }
        $client = app()->makeWith(StandaloneOutboundClient::class, ['urls' => $wire->policy()]);
        app()->instance(StandaloneOutboundClient::class, $client);
        app()->instance(StandaloneOutbound::class, $client);
    }

    public static function installAcceptanceProfile(WireFixture $wire): void
    {
        self::install($wire, emissionIntervalUs: 20_000, maxInflight: 2);
    }

    public static function addProxy(string $host, int $port, ?string $routeKey = null, ?string $egressId = null, bool $enabled = true, ?string $routeId = null): string
    {
        $tenant = P\TenantKey::system();
        $actor = fn () => new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'isolated proxy fixture', 0, Uuid::random()->value);
        $catalog = app(CatalogCommands::class);
        $endpoint = Uuid::random();
        $route = $routeId !== null ? new Uuid($routeId) : Uuid::random();
        $catalog->upsertEndpoint(new C\UpsertEndpointCommand($endpoint, $tenant, C\ProxyProtocol::Http, $host, $port, null, $actor()));
        $catalog->upsertRoute(new C\UpsertRouteCommand($route, $tenant, $routeKey ?? 'proxy:'.$host.':'.$port.':'.substr($route->value, 0, 8),
            C\RouteKind::Proxy, $endpoint, $enabled, C\EgressIdentity::explicit($egressId ?? 'proxy:'.$host.':'.$port), null, false, $actor()));
        foreach (['route_health', 'route_target_health'] as $name) {
            DB::table(PackageSchema::tables()[$name])->where('route_id', $route->value)->update(['state' => 'closed']);
        }

        return $route->value;
    }

    /** @param list<string> $routeIds */
    public static function upsertProfile(string $profileKey, array $routeIds, string $strategy = 'uniform_random', ?string $profileId = null): string
    {
        $tenant = P\TenantKey::system();
        $id = $profileId !== null ? new Uuid($profileId) : Uuid::random();
        $expectedRevision = (int) (DB::table(PackageSchema::tables()['route_profiles'])
            ->where('tenant_key', $tenant->value)
            ->where('id', $id->value)
            ->value('revision') ?? 0);
        $actor = new C\CatalogMutationActor(new C\ActorRef('worker', 'fixture-caller'), 'isolated profile fixture', $expectedRevision, Uuid::random()->value);
        app(CatalogCommands::class)->upsertProfile(new C\UpsertRouteProfileCommand($id, $tenant, $profileKey,
            array_map(static fn (string $routeId): Uuid => new Uuid($routeId), $routeIds), $strategy, $actor));
        DB::table(PackageSchema::tables()['profile_health'])->where('profile_id', $id->value)->update(['state' => 'closed']);

        return $id->value;
    }

    public static function configure(): void
    {
        TestEnvironmentGuard::assertActiveTestDatabase(app());
        $expectedDb = config('database.connections.pgsql.database');
        if (getenv('PROCESS_CORE_TEST') !== '1' || DB::selectOne('SELECT current_database() AS db')->db !== $expectedDb) {
            throw new \LogicException('Caller runtime requires isolated agelto_test.');
        }
        app()->forgetScopedInstances();
        DB::connection()->setTransactionManager(app('db.transactions'));
        // Historical parity cases разрешают retries/redirects явно; endpoint caller bounds остаются верхним пределом.
        config(['proxyma.wire.digest_key' => 'fixture-only-caller-hmac-key-32-bytes', 'proxyma.policy.project_defaults' => [
            'route.allow_direct' => true, 'retry.max_attempts' => 5, 'http.max_redirects' => 3]]);
        app()->scoped(DefinitionRegistry::class, function (): DefinitionRegistry {
            $registry = new DefinitionRegistry(app(SettingRegistry::class));
            $configuration = app(ExtensionConfiguration::class);
            $config = config('proxyma.extensions', []);
            $configuration->register($registry, is_array($config) ? $config : []);
            (new self)->register($registry);
            $registry->freeze();
            $configuration->validate($registry, is_array($config) ? $config : []);

            return $registry;
        });
        app()->instance(TenantContextResolver::class, new class implements TenantContextResolver
        {
            public function resolve(): P\TenantContext
            {
                return new P\TenantContext(P\TenantKey::system(), new C\ActorRef('worker', 'fixture-caller'));
            }
        });
        app()->instance(Authorizer::class, new class implements Authorizer
        {
            public function authorize(C\ActorRef $actor, P\TenantKey $tenant, string $ability, Uuid $resourceId): void
            {
                if (! $tenant->isSystem() || $actor->id !== 'fixture-caller') {
                    throw new \RuntimeException('Foreign caller fixture actor.');
                }
            }
        });
        $origins = [];
        $ports = [];
        foreach (DB::table('prc_source_targets')->whereNull('retired_at')->get() as $target) {
            $origin = C\CanonicalOrigin::fromUrl($target->canonical_origin);
            $origins[$target->id] = [$origin->host => ['127.0.0.1']];
            $ports[] = $origin->port;
        }
        $dns = new DnsResolver(app(ConnectionScope::class), static fn (): array => ['127.0.0.1']);
        app()->instance(DestinationResolver::class, new DestinationPolicy($dns, $origins, array_values(array_unique($ports))));
    }

    public static function gate(string $route): CallerGate
    {
        $policy = new ProfileBindings([new HttpRouteBinding(new ProcessUuid($route))]);

        return app()->makeWith(CallerGate::class, ['routes' => app(ProfileResolver::class)->outboundRoutes($policy)]);
    }

    /** @return array{0: ReservationInput, 1: ScheduledPermit, 2: SealedWire, 3: OperationCorrelation, 4: C\Target} */
    public static function reserve(OutboundRequestPlan $plan, OutboundExecutionContext $context): array
    {
        return app(RuntimeCaller::class)->run($plan, $context, function () use ($plan, $context): array {
            $tenant = P\TenantKey::system();
            $targetId = DB::table((new TargetLink)->getTable())->where('tenant_key', $tenant->value)
                ->where('source_target_id', $plan->targetId->value)->value('target_id');
            if (! is_string($targetId)) {
                throw new \LogicException('Caller target has no package mapping.');
            }
            $target = app(CatalogQueries::class)->findTarget($tenant, new Uuid($targetId));
            if ($target === null || $target->isRetired()) {
                throw new \LogicException('Caller target is not active in the package catalog.');
            }
            $settings = CallerPolicyContext::resolve($plan, $context);
            $effective = app(PolicyResolver::class)->resolveEffective($settings->subjects, $target->id, $settings->slot, panelKey: $settings->panel, bypassCache: true);
            $total = min($plan->profile->totalSeconds * 1000, $effective->timeouts->totalTimeoutMs);
            $attempts = min($plan->maxAttempts(), $effective->timeouts->maxAttempts);
            $delays = array_slice($plan->profile->delaysMs, 0, $attempts - 1);
            if ($attempts <= 1) {
                $delays = [];
            } elseif (($effective->explanations['retry.delays_ms']->explicit ?? false) && $effective->timeouts->retryDelaysMs !== []) {
                $delays = array_map(
                    fn (int $delay, int $index): int => min($plan->profile->delaysMs[$index] ?? PHP_INT_MAX, $delay),
                    array_slice($effective->timeouts->retryDelaysMs, 0, $attempts - 1),
                    array_keys(array_slice($effective->timeouts->retryDelaysMs, 0, $attempts - 1)),
                );
            }
            $timeouts = new RequestTimeoutPolicy(
                min($total, $plan->profile->connectSeconds * 1000, $effective->timeouts->connectTimeoutMs),
                min($total, $plan->profile->lowSpeedSeconds * 1000, $effective->timeouts->readTimeoutMs),
                $total,
                max(15_000, $effective->timeouts->cleanupMarginMs),
                $attempts,
                min($attempts, $plan->profile->distinctRoutes, $effective->timeouts->maxDistinctRoutes),
                min($plan->profile->redirects, $effective->timeouts->maxRedirects),
                retryDelaysMs: $delays,
            );
            $lease = $context->lease();
            $operation = new OperationCorrelation(new Uuid($plan->physicalRequestId->value), app(ProcessOwnerAuthority::class)->reference($lease),
                min($lease->leaseUntil, $lease->deadlineAt), $plan->physicalRequestId->value);
            $packageContext = new ExecutionContext($operation, $settings->subjects, new Duration($context->remainingSlice()->milliseconds),
                hrtime(true) + $context->remainingSlice()->nanos());
            // OutboundExecutor seals the selected profile into the wire fingerprint before reservation.
            $profileId = $effective->routeProfileId ?? throw new AdmissionRejected('profile_missing');
            $profile = app(CatalogQueries::class)->findProfile($tenant, $profileId) ?? throw new AdmissionRejected('profile_missing');
            $request = new WireRequest($operation->operationId, new Uuid($plan->physicalRequestId->value), $target->id,
                $effective->effectiveRevision, $plan->method, new SafeUrl($plan->url->reveal()), $timeouts, $operation->deadlineAt, new PreparedHeaders,
                idempotency: IdempotencyClass::from($plan->idempotency->value), trafficClass: $settings->slot,
                responseProfile: new ResponseProfile($plan->profile->maxTextBytes === null ? 'binary' : 'raw', $plan->profile->maxEntityBytes,
                    $plan->profile->maxEntityBytes, $plan->profile->maxTextBytes ?? $plan->profile->maxEntityBytes),
                draftOnly: $profile->draftOnly, profileKey: $profile->profileKey);
            $destination = app(DestinationResolver::class)->resolve($request->url, $packageContext, $timeouts->connectTimeoutMs, $target);
            $selected = app(RouteSelector::class)->select($tenant, $profileId,
                $effective, $request, new RouteSelectionContext);
            $route = $selected->route ?? throw new AdmissionRejected('route_unavailable');
            $selection = $selected->selection ?? throw new AdmissionRejected('route_unavailable');
            $credential = null;
            $proxy = null;
            $proxyTls = null;
            if ($route->kind === C\RouteKind::Proxy) {
                $endpoint = $route->endpointId === null ? null : app(CatalogQueries::class)->findEndpoint($tenant, $route->endpointId);
                if ($endpoint === null || $endpoint->isRetired()) {
                    throw new AdmissionRejected('proxy_endpoint_missing');
                }
                $proxy = app(ProxyResolver::class)->resolve($endpoint, $timeouts->connectTimeoutMs);
                if ($endpoint->credential !== null) {
                    $credential = app(SecretResolver::class)->resolve($endpoint->credential, $route->tenantKey)
                        ?? throw new AdmissionRejected('proxy_credential_missing');
                }
                if ($endpoint->protocol === C\ProxyProtocol::Https) {
                    $proxyTls = app(TlsTrustPolicy::class)->proxyConfigurationFor($endpoint->host);
                }
            }
            $wire = app(WireSealer::class)->seal($request, $route, $destination,
                app(TlsTrustPolicy::class)->tlsConfigurationFor($request->url->origin, $target->id), $credential, $proxyTls, $proxy);
            app(AdapterSendGuard::class)->prepare($plan);
            app(OperationCommands::class)->create($operation, $selection->profileId, $target->id, $timeouts);
            $work = new class($context) implements WorkBudget
            {
                public function __construct(private OutboundExecutionContext $context) {}

                public function canStart(Duration $required): bool
                {
                    $this->context->tick();

                    return $this->context->canStart(new \App\Dto\Procurement\Process\Primitives\Duration($required->milliseconds));
                }
            };
            $reservations = app(ReservationService::class);
            $input = $reservations->prepare($wire->request, $operation, $selection, $effective, $work);
            $ticket = $reservations->enqueue($input, $work);
            if ($ticket instanceof DemandWait) {
                throw new AdmissionRejected('fixture_reservation_deferred');
            }
            $permit = $reservations->reserve($ticket, $input);
            if ($permit instanceof DemandWait) {
                app(DemandQueue::class)->cancel($tenant, $operation->operationId, $ticket->demandId);
                throw new AdmissionRejected('fixture_reservation_deferred');
            }

            return [$input, $permit, $wire, $operation, $target];
        });
    }
}
