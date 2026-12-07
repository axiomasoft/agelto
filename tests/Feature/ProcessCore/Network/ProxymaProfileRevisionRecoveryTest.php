<?php

declare(strict_types=1);

use App\Actions\Procurement\Network\ResetAdapterHealth;
use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Platforms\Eis\EisSearchFilter;
use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Network\AdapterValidation\AdapterContractRef;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\DeliveryEnvelope;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeliveryOutcome;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Crawler\RawArtifact;
use App\Models\Procurement\Platform\Okpd2Node;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\User;
use App\Providers\ProxymaServiceProvider;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Platforms\Eis\Listing\EisProfilePreparer;
use App\Services\Procurement\Acquisition\Diagnostics\AcquisitionValidation;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionHandler;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionRuntime;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionScheduler;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Execution\WorkRunner;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Services\Procurement\Proxyma\Panel\UiAuthority;
use App\Services\Procurement\Proxyma\Panel\UiAuthorizer;
use App\Services\Procurement\Proxyma\Panel\UiTenantContext;
use Database\Factories\Platforms\Eis\EisCrawlerFactory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Catalog\CatalogMutationFence;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Filament\Actions\SaveCatalog;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\Platforms\Eis\EisListingFactsFixtures;
use Tests\Support\ProcessCore\AcquisitionProfileFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\HistoricalNetworkFixtures;
use Tests\Support\ProcessCore\Http\CallerFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PackageNetworkFacts;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

beforeEach(function (): void {
    ProxymaFixtures::clean();
    Artisan::call('guard:sync-roles');
    $this->rawBefore = RawArtifact::query()->pluck('id')->all();
    $this->userBefore = User::query()->pluck('id')->all();
    $this->platformBefore = Platform::query()->where('code', 'eis')->value('id');
    $this->registryBefore = Registry::query()->where('platform_id', $this->platformBefore)->where('code', 'fz44')->value('id');
    $this->wire = new WireFixture;
    Storage::fake('s3');
    config(['proxyma.private_proxies' => ['127.0.0.1' => ['127.0.0.1']]]);
});

afterEach(function (): void {
    $this->wire->stop();
    ProxymaFixtures::clean();
    RawArtifact::query()->whereNotIn('id', $this->rawBefore)->delete();
    DB::table('prc_eis_details')->delete();
    DB::table('prc_events')->delete();
    DB::table('prc_revisions')->delete();
    DB::table('prc_detail_snapshots')->delete();
    DB::table('prc_procurements')->delete();
    DB::table('prc_acquisition_schedules')->delete();
    DB::table('prc_crawlers')->delete();
    DB::table('prc_okpd2_nodes')->delete();
    User::query()->whereNotIn('id', $this->userBefore)->delete();
    if ($this->registryBefore === null) {
        DB::table('prc_registries')->where('code', 'fz44')->delete();
    }
    if ($this->platformBefore === null) {
        DB::table('prc_platforms')->where('code', 'eis')->delete();
    }
});

/**
 * Формирует валидный win1251 CSV листинга ЕИС на указанный день окна выборки.
 */
function eisListingCsvForDay(DateTimeInterface $day): string
{
    $date = $day->format('d.m.Y');
    $utf8 = EisListingFactsFixtures::body([
        EisListingFactsFixtures::row('0338200009125000001', [
            'Наименование закупки' => 'Капитальный ремонт кровли здания поликлиники',
            'Этап закупки' => 'Подача заявок',
            'Дата размещения' => $date,
            'Дата обновления' => $date.' 10:15:00',
            'Начальная (максимальная) цена контракта' => '1250000,50',
            'Способ определения поставщика (подрядчика, исполнителя), подрядной организации (размещения закупки)' => 'Электронный аукцион',
            'Идентификационный код закупки (ИКЗ)' => '252230802411223080100100090015814244',
            'Наименование Заказчика' => 'ГБУЗ КККВД',
            'Начало подачи заявок' => $date.' 09:00',
            'Окончание подачи заявок' => $date.' 18:00',
        ]),
    ]);

    return (string) iconv('UTF-8', 'Windows-1251//IGNORE', $utf8);
}

/**
 * Создаёт активный prc_process_runs со слепком нативных профилей pxm_route_profiles версии V=2
 * и готовым work-заданием listing в изолированном контуре.
 *
 * @return array{
 *     run_id: ProcessUuid,
 *     work_id: WorkId,
 *     crawler: Crawler,
 *     listing_profile_id: string,
 *     detail_profile_id: string,
 *     initial_route_id: string,
 *     operator: User,
 *     admin: User
 * }
 */
function nativeProfileRunSetup(WireFixture $wire): array
{
    $network = new PermitFixtures;
    config([
        'platforms.eis.endpoints.listing.url' => $wire->url('/csv', true)->reveal(),
        'platforms.eis.endpoints.card.url' => $wire->url('/card', true)->reveal(),
        'outbound.http.tls_bundles' => ['fixture.test' => $wire->root.'/cert.pem'],
        'platforms.eis.stage_route_profiles' => [
            'listing' => 'eis-native-listing',
            'detail' => 'eis-native-detail',
            'status_refresh' => 'eis-native-detail',
        ],
    ]);
    app()->forgetInstance(EisPolicy::class);
    $platforms = new PlatformRegistry(config());
    app()->instance(PlatformRegistry::class, $platforms);
    $registry = EisCrawlerFactory::new()->make()->registry ?? throw new LogicException('Missing fixture registry.');
    app(SourceCatalogSync::class)->sync($platforms->get(new PlatformCode('eis'))->sourceTargets);
    HistoricalNetworkFixtures::synchronize();
    HistoricalNetworkFixtures::profile(app(OutboundPolicy::class)->defaultRouteProfile, [$network->route->routeId->value]);
    $routes = [];
    foreach (['common-info', 'documents', 'event-journal', 'supplier-results'] as $tab) {
        $routes[$tab] = $wire->url('/'.$tab.'?regNumber={regNumber}', true)->reveal();
    }
    app()->instance(EisCardRoutes::class, new EisCardRoutes(['ea20' => $routes]));
    CallerFixtures::healthReady();
    ProxymaCallerFixtures::install($wire);

    $tenant = TenantKey::system();
    $commands = app(CatalogCommands::class);
    $fixtureActor = static fn (int $revision): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'Инициализация нативного профиля Proxyma',
        $revision,
        Uuid::random()->value,
    );

    $initialEndpointId = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $initialEndpointId,
        $tenant,
        ProxyProtocol::Http,
        '127.0.0.1',
        $wire->ports['proxy'],
        null,
        $fixtureActor(0),
    ));
    $initialRouteId = Uuid::random();
    $commands->upsertRoute(new UpsertRouteCommand(
        $initialRouteId,
        $tenant,
        'native-proxy-v1',
        RouteKind::Proxy,
        $initialEndpointId,
        true,
        EgressIdentity::explicit('nat:native-proxy-v1'),
        null,
        false,
        $fixtureActor(0),
    ));

    $listingProfileId = Uuid::random();
    $detailProfileId = Uuid::random();
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $listingProfileId,
        $tenant,
        'eis-native-listing',
        [$initialRouteId],
        'uniform_random',
        $fixtureActor(0),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $listingProfileId,
        $tenant,
        'eis-native-listing',
        [$initialRouteId],
        'uniform_random',
        $fixtureActor(1),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $detailProfileId,
        $tenant,
        'eis-native-detail',
        [$initialRouteId],
        'uniform_random',
        $fixtureActor(0),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $detailProfileId,
        $tenant,
        'eis-native-detail',
        [$initialRouteId],
        'uniform_random',
        $fixtureActor(1),
    ));

    $day = AcquisitionProfileFixtures::sourceDay()->subDays(10);
    $crawler = EisCrawlerFactory::new()->create([
        'registry_id' => $registry->id,
        'route_profile_id' => null,
        'filter' => new EisSearchFilter(okpd2Codes: ['43'], publishedFrom: $day, publishedTo: $day),
    ]);
    if (! Okpd2Node::query()->where('platform_id', $registry->platform_id)->where('code', '43')->exists()) {
        Okpd2Node::factory()->create([
            'platform_id' => $registry->platform_id,
            'code' => '43',
            'external_id' => '123',
        ]);
    }

    foreach (['listing', 'detail', 'status_refresh'] as $slot) {
        $profileForSlot = $slot === 'listing' ? $listingProfileId : $detailProfileId;
        app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef($tenant, 'crawler', (string) $crawler->id),
            $profileForSlot,
            'native-slot-'.$slot,
            $fixtureActor(0),
            'agelto.acquisition',
            $slot,
        ));
    }

    $launch = app(EisProfilePreparer::class)->prepare($crawler, AcquisitionKind::Archive, $day, $day);
    $runId = app(AcquisitionScheduler::class)->manual($launch, LedgerFixtures::uuid(), null);
    $workRow = DB::table('prc_process_work')
        ->where('origin_run_id', $runId->value)
        ->where('stage', 'listing')
        ->sole();

    app()->bind(AcquisitionHandler::class, static fn ($app, array $params): AcquisitionHandler => new AcquisitionHandler(
        stage: $params['stage'],
        platforms: $app->make(PlatformRegistry::class),
        validation: $app->make(AcquisitionValidation::class),
        routes: $app->make(ProfileResolver::class),
        catalog: $app->make(SourceCatalogRepository::class),
        urls: $wire->policy(),
    ));
    app()->forgetInstance(StageRegistry::class);
    app(StageRegistry::class);
    $authoritySync = app(ProcessAuthoritySync::class);
    $authoritySync->ensureBaseline();
    foreach ([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh] as $stage) {
        $authoritySync->registerHandler($stage, AcquisitionRuntime::VERSION);
    }
    DB::table('prc_adapter_health')->update(['state' => 'healthy']);

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    $admin = User::factory()->create();
    $admin->assignRole(SuperAdminRole::class);

    return [
        'run_id' => $runId,
        'work_id' => new WorkId(new ProcessUuid($workRow->id)),
        'crawler' => $crawler,
        'listing_profile_id' => $listingProfileId->value,
        'detail_profile_id' => $detailProfileId->value,
        'initial_route_id' => $initialRouteId->value,
        'operator' => $operator,
        'admin' => $admin,
    ];
}

/**
 * Добавляет новый HTTP-прокси в каталог Proxyma и обновляет нативные профили (revision V -> V+1).
 */
function rotateNativeProfileProxy(
    WireFixture $wire,
    User $operator,
    string $listingProfileId,
    string $detailProfileId,
    int $expectedRevision,
): string {
    test()->actingAs($operator);
    app()->bind(Authorizer::class, UiAuthorizer::class);
    app()->bind(TenantContextResolver::class, UiTenantContext::class);
    app()->bind(CatalogMutationFence::class, UiAuthority::class);

    try {
        $endpointId = Uuid::random()->value;
        app(SaveCatalog::class)->save('endpoint', $endpointId, 0, [
            'host' => '127.0.0.1',
            'port' => $wire->ports['proxy'],
            'protocol' => 'http',
            'reason' => 'Добавление резервного прокси для ротации',
        ], 'proxyma:2');

        $rotatedRouteId = Uuid::random()->value;
        app(SaveCatalog::class)->save('route', $rotatedRouteId, 0, [
            'route_key' => 'native-proxy-rotated',
            'kind' => 'proxy',
            'endpoint_id' => $endpointId,
            'enabled' => true,
            'egress_key' => 'nat:native-proxy-rotated',
            'conservative_pool' => false,
            'independence_group' => null,
            'reason' => 'Новый маршрут прокси при ротации',
        ], 'proxyma:2');

        $savedListing = app(SaveCatalog::class)->save('profile', $listingProfileId, $expectedRevision, [
            'profile_key' => 'eis-native-listing',
            'member_route_ids' => [$rotatedRouteId],
            'strategy_key' => 'uniform_random',
            'reason' => 'Ротация прокси в нативном профиле listing',
        ], 'proxyma:2');
        $savedDetail = app(SaveCatalog::class)->save('profile', $detailProfileId, $expectedRevision, [
            'profile_key' => 'eis-native-detail',
            'member_route_ids' => [$rotatedRouteId],
            'strategy_key' => 'uniform_random',
            'reason' => 'Ротация прокси в нативном профиле detail',
        ], 'proxyma:2');

        expect($savedListing->revision)->toBe($expectedRevision + 1)
            ->and($savedDetail->revision)->toBe($expectedRevision + 1);

        return $rotatedRouteId;
    } finally {
        Auth::logout();
        app()->register(ProxymaServiceProvider::class, force: true);
        app()->forgetScopedInstances();
        DB::connection()->setTransactionManager(app('db.transactions'));
    }
}

test('активный prc_process_runs со слепком нативного профиля pxm_route_profiles выдерживает рост revision при ротации прокси и выходит из policy_review', function (): void {
    $ctx = nativeProfileRunSetup($this->wire);
    $tables = PackageSchema::tables();

    $run = DB::table('prc_process_runs')->where('id', $ctx['run_id']->value)->sole();
    expect($run->discovery_outcome)->toBe('collecting')
        ->and($run->configuration_schema_version)->toBe(3)
        ->and(DB::table('prc_network_route_profiles')->whereIn('id', [$ctx['listing_profile_id'], $ctx['detail_profile_id']])->exists())->toBeFalse()
        ->and(DB::table('prc_proxyma_profile_links')->whereIn('profile_id', [$ctx['listing_profile_id'], $ctx['detail_profile_id']])->exists())->toBeFalse();

    $snapshot = AcquisitionConfiguration::decode(
        new VersionedPayload($run->configuration_snapshot, (int) $run->configuration_schema_version),
    );
    expect($snapshot->routeProfileIdForStage(StageCode::Listing)->value)->toBe($ctx['listing_profile_id'])
        ->and($snapshot->routePolicyVersionForStage(StageCode::Listing))->toBe(2)
        ->and($snapshot->routeProfileIdForStage(StageCode::Detail)->value)->toBe($ctx['detail_profile_id'])
        ->and($snapshot->routePolicyVersionForStage(StageCode::Detail))->toBe(2);

    $rotatedRouteId = rotateNativeProfileProxy(
        $this->wire,
        $ctx['operator'],
        $ctx['listing_profile_id'],
        $ctx['detail_profile_id'],
        2,
    );

    expect((int) DB::table($tables['route_profiles'])->where('id', $ctx['listing_profile_id'])->value('revision'))->toBe(3)
        ->and(DB::table($tables['route_profile_members'])->where('profile_id', $ctx['listing_profile_id'])->pluck('route_id')->all())
        ->toBe([$rotatedRouteId]);

    $bindings = app(BindingAdapter::class);
    expect($bindings->snapshotProfile($snapshot, StageCode::Listing))
        ->toBe(['profile_id' => $ctx['listing_profile_id'], 'profile_version' => 3])
        ->and($bindings->snapshotProfile($snapshot, StageCode::Detail))
        ->toBe(['profile_id' => $ctx['detail_profile_id'], 'profile_version' => 3]);

    // Негативная проверка: слепок из будущего (версия > текущей ревизии в БД) по-прежнему отвергается.
    $futureSnapshot = new AcquisitionConfiguration(
        1,
        new ProcessUuid($ctx['listing_profile_id']),
        4,
        AcquisitionKind::Archive,
        $snapshot->initialFrom,
        $snapshot->through,
        $snapshot->requestedFrom,
        $snapshot->requestedThrough,
    );
    expect(fn () => $bindings->snapshotProfile($futureSnapshot, StageCode::Listing))
        ->toThrow(DomainException::class, 'Missing immutable acquisition profile mapping.');

    // Имитация блокировки work в policy_review (как до фикса или при проверке политики) и восстановления оператором.
    app(WorkFinalizer::class)->finish(
        FinalizeFixtures::running($ctx['work_id']),
        new StageBlocked(BlockedReason::PolicyReview),
    );
    $blocked = ExecutionFixtures::work($ctx['work_id']);
    expect([$blocked->state, $blocked->reason_code])->toBe(['blocked', 'policy_review']);

    $released = app(ProcessOperatorCommands::class)->releaseReviewedListing(
        $ctx['admin'],
        $ctx['work_id'],
        $blocked->transition_seq,
        'Профиль прокси обновлён до ревизии 3, окно допущено к повтору',
    );
    expect($released->status)->toBe(OperatorCommandStatus::Applied)
        ->and(ExecutionFixtures::work($ctx['work_id'])->state)->toBe('ready')
        ->and(ExecutionFixtures::work($ctx['work_id'])->reason_code)->toBeNull();

    $this->wire->respond('/csv', eisListingCsvForDay($ctx['crawler']->filter->publishedFrom->toDateTimeImmutable()), headers: ['Content-Type' => 'text/csv; charset=windows-1251']);
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(1);
    $delivery = DeliveryEnvelope::fromScalars(
        $ctx['work_id']->value->value,
        ExecutionFixtures::delivery($ctx['work_id'])->value,
        LedgerFixtures::uuid()->value,
        1,
    );
    expect(app(WorkRunner::class)->runDelivery($delivery))->toBe(DeliveryOutcome::Executed);

    $finished = ExecutionFixtures::work($ctx['work_id']);
    expect([$finished->state, $finished->reason_code])->toBe(['succeeded', null])
        ->and(DB::table('prc_procurements')->count())->toBeGreaterThan(0)
        ->and(PackageNetworkFacts::attempts()->pluck('route_id')->unique()->all())->toBe([$rotatedRouteId])
        ->and(DB::table('prc_process_transitions')->where('work_id', $ctx['work_id']->value->value)->where('reason_code', 'listing_policy_reviewed')->exists())->toBeTrue();

    // Второй проход подтверждения стабильности в том же активном run завершает discovery как complete.
    $passTwoRow = DB::table('prc_process_work')
        ->where('origin_run_id', $ctx['run_id']->value)
        ->where('stage', 'listing')
        ->where('state', 'ready')
        ->sole();
    $passTwoWorkId = new WorkId(new ProcessUuid($passTwoRow->id));
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(2)
        ->and(ExecutionFixtures::work($passTwoWorkId)->state)->toBe('admitted');
    $passTwoDelivery = DeliveryEnvelope::fromScalars(
        $passTwoWorkId->value->value,
        ExecutionFixtures::delivery($passTwoWorkId)->value,
        LedgerFixtures::uuid()->value,
        1,
    );
    expect(app(WorkRunner::class)->runDelivery($passTwoDelivery))->toBe(DeliveryOutcome::Executed)
        ->and(ExecutionFixtures::work($passTwoWorkId)->state)->toBe('succeeded')
        ->and(DB::table('prc_process_runs')->where('id', $ctx['run_id']->value)->value('discovery_outcome'))->toBe('complete');
});

test('восстановление работы после handler_hold при росте revision нативного профиля pxm_route_profiles завершает активный run', function (): void {
    $ctx = nativeProfileRunSetup($this->wire);
    $tables = PackageSchema::tables();

    // Блокируем работу в handler_hold через реальное удержание контракта адаптера при выполнении AcquisitionHandler.
    DB::table('prc_adapter_health')->where('capability', 'listing')->update(['state' => 'held']);
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(1);
    $firstDelivery = DeliveryEnvelope::fromScalars(
        $ctx['work_id']->value->value,
        ExecutionFixtures::delivery($ctx['work_id'])->value,
        LedgerFixtures::uuid()->value,
        1,
    );
    expect(app(WorkRunner::class)->runDelivery($firstDelivery))->toBe(DeliveryOutcome::Executed);

    $heldWork = ExecutionFixtures::work($ctx['work_id']);
    expect([$heldWork->state, $heldWork->reason_code])->toBe(['blocked', 'handler_hold']);

    // Пока обработчик/профиль удерживаются, обновляем нативный профиль ротацией прокси (V=2 -> V+1=3).
    $rotatedRouteId = rotateNativeProfileProxy(
        $this->wire,
        $ctx['operator'],
        $ctx['listing_profile_id'],
        $ctx['detail_profile_id'],
        2,
    );
    $run = DB::table('prc_process_runs')->where('id', $ctx['run_id']->value)->sole();
    $snapshot = AcquisitionConfiguration::decode(
        new VersionedPayload($run->configuration_snapshot, (int) $run->configuration_schema_version),
    );
    expect(app(BindingAdapter::class)->snapshotProfile($snapshot, StageCode::Listing))
        ->toBe(['profile_id' => $ctx['listing_profile_id'], 'profile_version' => 3]);

    // Если handler hold активен в prc_process_handler_holds, RecoveryReconciler не выпускает work до снятия hold.
    $incidentId = LedgerFixtures::uuid()->value;
    DB::insert(
        "INSERT INTO prc_process_incidents (id, fingerprint, scope_key, kind, state, first_seen_at, last_seen_at, evidence, evidence_schema_version)
         VALUES (?, decode(?, 'hex'), 'handler:listing:acquisition/1', 'handler_hold', 'open', clock_timestamp(), clock_timestamp(), '{}', 1)",
        [$incidentId, LedgerFixtures::hash('native-hold:'.$incidentId)->hex],
    );
    DB::update(
        "UPDATE prc_process_handler_holds SET state = 'held', version = version + 1, fault_signature = decode(?, 'hex'),
            incident_id = ?, held_at = clock_timestamp() WHERE stage = 'listing' AND handler_version = ?",
        [LedgerFixtures::hash('native-hold-sig')->hex, $incidentId, AcquisitionRuntime::VERSION],
    );
    expect(app(RecoveryReconciler::class)->releaseBlocked())->toBe(0)
        ->and(ExecutionFixtures::work($ctx['work_id'])->state)->toBe('blocked');

    // Снимаем hold обработчика и сбрасываем adapter health в validating, затем запускаем RecoveryReconciler.
    DB::update(
        "UPDATE prc_process_handler_holds SET state = 'healthy', version = version + 1 WHERE stage = 'listing' AND handler_version = ?",
        [AcquisitionRuntime::VERSION],
    );
    $adapterHealth = DB::table('prc_adapter_health')->where('capability', 'listing')->sole();
    $reset = app(ResetAdapterHealth::class)->execute(
        $ctx['admin'],
        new AdapterContractRef('eis', 'listing', '1', '1'),
        (int) $adapterHealth->state_version,
        'Контракт листинга подтверждён после ротации прокси',
    );
    expect($reset->status->value)->toBe('applied')
        ->and(DB::table('prc_adapter_health')->where('capability', 'listing')->value('state'))->toBe('validating');

    expect(app(RecoveryReconciler::class)->releaseBlocked())->toBe(1);
    $releasedWork = ExecutionFixtures::work($ctx['work_id']);
    expect([$releasedWork->state, $releasedWork->reason_code])->toBe(['ready', null]);

    $this->wire->respond('/csv', eisListingCsvForDay($ctx['crawler']->filter->publishedFrom->toDateTimeImmutable()), headers: ['Content-Type' => 'text/csv; charset=windows-1251']);
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(1);
    $secondDelivery = DeliveryEnvelope::fromScalars(
        $ctx['work_id']->value->value,
        ExecutionFixtures::delivery($ctx['work_id'])->value,
        LedgerFixtures::uuid()->value,
        1,
    );
    expect(app(WorkRunner::class)->runDelivery($secondDelivery))->toBe(DeliveryOutcome::Executed);

    $finished = ExecutionFixtures::work($ctx['work_id']);
    expect([$finished->state, $finished->reason_code])->toBe(['succeeded', null])
        ->and(DB::table('prc_adapter_health')->where('capability', 'listing')->value('state'))->toBe('healthy')
        ->and(DB::table('prc_procurements')->count())->toBeGreaterThan(0)
        ->and((int) DB::table($tables['route_profiles'])->where('id', $ctx['listing_profile_id'])->value('revision'))->toBe(3)
        ->and(PackageNetworkFacts::attempts()->pluck('route_id')->unique()->all())->toBe([$rotatedRouteId])
        ->and(DB::table('prc_process_transitions')->where('work_id', $ctx['work_id']->value->value)->where('reason_code', 'control_released')->exists())->toBeTrue();
});
