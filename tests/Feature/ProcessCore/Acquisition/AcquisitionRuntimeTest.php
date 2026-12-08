<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisListingCursor;
use App\Dto\Platforms\Eis\EisListingFilter;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Control\AcquisitionLaunch;
use App\Dto\Procurement\Acquisition\Fetch\ValidatedAcquisitionResult;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Platforms\Eis\EisListingPartitioner;
use App\Services\Platforms\Eis\EisListingSource;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionHandler;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionRuntime;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionScheduler;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use Database\Factories\Platforms\Eis\EisCrawlerFactory;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CanonicalOrigin as ProxymaOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Catalog\UpsertTargetCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures as F;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PackageNetworkFacts;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\RawEvidenceFixtures;

beforeEach(function (): void {
    F::clean();
    $this->rawEvidence = new RawEvidenceFixtures;
});
afterEach(function (): void {
    F::clean();
    $this->rawEvidence->clean();
});

test('real EIS producer work runs through registry composition local HTTP canary and fenced publication', function (): void {
    $wire = new WireFixture;
    try {
        $f = new F;
        config(['platforms.eis.endpoints.listing.url' => $wire->url('/listing')->reveal()]);
        $platforms = new PlatformRegistry(config());
        app()->instance(PlatformRegistry::class, $platforms);
        $definition = $platforms->get(new PlatformCode('eis'));
        $profile = EisCrawlerFactory::new()->create();
        app(SourceCatalogSync::class)->sync($definition->sourceTargets);
        ProxymaCallerFixtures::install($wire);
        $routeKey = app(OutboundPolicy::class)->defaultRouteProfile;
        $route = DB::table('pxm_route_profiles')->where('profile_key', $routeKey)->sole();
        app()->forgetInstance(StageRegistry::class);
        $stages = app(StageRegistry::class);
        expect($stages->handlerVersion(StageCode::Listing))->toBe(AcquisitionRuntime::VERSION);
        app(ProcessAuthoritySync::class)->ensureBaseline();
        foreach ([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh] as $stage) {
            app(ProcessAuthoritySync::class)->registerHandler($stage, AcquisitionRuntime::VERSION);
        }
        $partitioner = new EisListingPartitioner;
        $filter = new EisListingFilter(['123']);
        $settings = new VersionedPayload(json_encode(['profile_version' => 1, 'route_profile_id' => $route->id,
            'route_policy_version' => $route->revision, 'kind' => 'archive',
            'initial_from' => '2026-01-01T00:00:00+00:00', 'through' => '2026-01-01T23:59:59+00:00'], JSON_THROW_ON_ERROR), 1);
        $launch = new AcquisitionLaunch($profile->id, 1, $profile->registry->platform_id, $profile->registry_id, 'fz44',
            AcquisitionKind::Archive, '1', $partitioner->snapshot($filter), ContentHash::of('access'), ContentHash::of('stream'),
            $partitioner->plan($filter, '2026-01-01', '2026-01-01'), $settings);
        $run = app(AcquisitionScheduler::class)->manual($launch, LedgerFixtures::uuid(), null);
        $row = DB::table('prc_process_work')->where('origin_run_id', $run->value)->sole();
        $work = new WorkId(new ProcessUuid($row->id));
        $input = (new ProcessPayloadCodec)->decodeInput(new VersionedPayload($row->input_payload, $row->input_schema_version));
        $task = app(ListingStoreRepository::class)->task($input);
        $target = DB::table('prc_source_targets')->where('platform_id', $profile->registry->platform_id)->where('target_key', $definition->endpoints->get('listing')->targetKey)->sole();
        $source = new EisListingSource(new EisPolicy(config()), new RecordingOutbound, new ProcessUuid($target->id));
        $plan = $source->plan(new ListingRequest('fz44', $filter, $task->cursor, [], AcquisitionKind::Archive));
        $url = $plan->url->reveal();
        $wire->respond(parse_url($url, PHP_URL_PATH),
            file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Csv/neutral-empty.csv')), headers: ['Content-Type' => 'text/csv; charset=UTF-8']);
        $lease = FinalizeFixtures::running($work);
        $context = new ExecutionContext($lease, app(WorkStoreRepository::class), app(ProcessClock::class),
            Duration::seconds(240), Duration::seconds(360), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
        $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing, 'urls' => $wire->policy()]);
        $outcome = $handler->execute($input, $context);
        expect($outcome)->toBeInstanceOf(StageSucceeded::class)->and($outcome->result)->toBeInstanceOf(ValidatedAcquisitionResult::class);
        app(WorkFinalizer::class)->finish($context->lease(), $outcome);
        expect(DB::table('prc_process_work')->where('id', $row->id)->sole()->state)->toBe('succeeded')
            ->and(PackageNetworkFacts::attempts()->count())->toBe(1)
            ->and(DB::table('prc_outbound_operations')->where('kind', 'standalone')->count())->toBe(0)
            ->and(DB::table('prc_outbound_operations')->sole()->parent_attempt_id)->toBe($lease->attemptId->value)
            ->and($wire->receipts())->toHaveCount(1)
            ->and(app()->bound(PlatformOutbound::class))->toBeFalse();
    } finally {
        $wire->stop();
    }
})->group('acquisition-operations', 'run-state-reduction', 'provider-send-fencing');

test('изменение привязки маршрута между блоками меняет маршрут следующего запроса с обновлённым курсором', function (string $scope): void {
    $wire = new WireFixture;
    try {
        $f = new F;
        config([
            'platforms.eis.endpoints.listing.url' => $wire->url('/listing')->reveal(),
        ]);
        $platforms = new PlatformRegistry(config());
        app()->instance(PlatformRegistry::class, $platforms);
        $definition = $platforms->get(new PlatformCode('eis'));
        $profile = EisCrawlerFactory::new()->create();
        app(SourceCatalogSync::class)->sync($definition->sourceTargets);
        ProxymaCallerFixtures::install($wire);

        $routeKey = app(OutboundPolicy::class)->defaultRouteProfile;
        $route = DB::table('pxm_route_profiles')->where('profile_key', $routeKey)->sole();
        $target = DB::table('prc_source_targets')
            ->where('platform_id', $profile->registry->platform_id)
            ->where('target_key', $definition->endpoints->get('listing')->targetKey)
            ->sole();

        $tenant = TenantKey::system();
        $actor = static fn (int $expectedRevision = 0): CatalogMutationActor => new CatalogMutationActor(
            new ActorRef('worker', 'fixture-caller'),
            'route change between blocks',
            $expectedRevision,
            Uuid::random()->value,
        );
        $catalog = app(CatalogCommands::class);
        $secondRouteId = Uuid::random();
        $secondEgress = 'fixture-egress-block-2';
        $catalog->upsertRoute(new UpsertRouteCommand(
            $secondRouteId,
            $tenant,
            'direct-block-2',
            RouteKind::Direct,
            null,
            true,
            EgressIdentity::explicit($secondEgress),
            null,
            false,
            $actor(),
        ));
        $origin = ProxymaOrigin::fromUrl($target->canonical_origin);
        $firstRouteId = new Uuid(ProxymaCallerFixtures::DIRECT_ROUTE_ID);
        $firstEgress = app(OutboundPolicy::class)->directEgressId;
        $budgets = [
            new BudgetConstraint($origin->budgetScopeKey(), 100_000, 1, 2, true),
            new BudgetConstraint($origin->routeScopeKey($firstRouteId), 100_000, 1, 2, true),
            new BudgetConstraint($origin->egressScopeKey(new EgressIdentity($firstEgress)), 100_000, 1, 2, true),
            new BudgetConstraint($origin->routeScopeKey($secondRouteId), 100_000, 1, 2, true),
            new BudgetConstraint($origin->egressScopeKey(new EgressIdentity($secondEgress)), 100_000, 1, 2, true),
        ];
        $catalog->upsertTarget(new UpsertTargetCommand(
            new Uuid($target->id),
            $tenant,
            'source:'.$target->id,
            $origin,
            'default',
            $actor(1),
            $budgets,
        ));
        foreach (['route_health', 'route_target_health', 'profile_health', 'target_health'] as $healthTable) {
            DB::table(PackageSchema::tables()[$healthTable])->update(
                $healthTable === 'target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed'],
            );
        }

        app()->forgetInstance(StageRegistry::class);
        app(StageRegistry::class);
        app(ProcessAuthoritySync::class)->ensureBaseline();
        foreach ([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh] as $stage) {
            app(ProcessAuthoritySync::class)->registerHandler($stage, AcquisitionRuntime::VERSION);
        }

        $partitioner = new EisListingPartitioner;
        $filter = new EisListingFilter(['123']);
        $settings = new VersionedPayload(json_encode([
            'profile_version' => 1,
            'route_profile_id' => $route->id,
            'route_policy_version' => $route->revision,
            'kind' => 'fresh',
            'initial_from' => '2026-01-01T00:00:00+00:00',
            'through' => '2026-01-01T23:59:59+00:00',
        ], JSON_THROW_ON_ERROR), 1);
        $launch = new AcquisitionLaunch(
            $profile->id,
            1,
            $profile->registry->platform_id,
            $profile->registry_id,
            'fz44',
            AcquisitionKind::Fresh,
            '1',
            $partitioner->snapshot($filter),
            ContentHash::of('access'),
            ContentHash::of('stream'),
            $partitioner->plan($filter, '2026-01-01', '2026-01-01'),
            $settings,
        );
        $run = app(AcquisitionScheduler::class)->manual($launch, LedgerFixtures::uuid(), null);

        $block1Row = DB::table('prc_process_work')->where('origin_run_id', $run->value)->sole();
        $work1 = new WorkId(new ProcessUuid($block1Row->id));
        $input1 = (new ProcessPayloadCodec)->decodeInput(new VersionedPayload($block1Row->input_payload, $block1Row->input_schema_version));
        $task1 = app(ListingStoreRepository::class)->task($input1);
        $source = new EisListingSource(new EisPolicy(config()), new RecordingOutbound, new ProcessUuid($target->id));
        $plan1 = $source->plan(new ListingRequest('fz44', $filter, $task1->cursor, [], AcquisitionKind::Fresh));
        $listingPath = (string) parse_url($plan1->url->reveal(), PHP_URL_PATH);

        $fullBlockCsv = "Реестровый номер закупки;Наименование закупки;Этап закупки;Дата размещения;Дата обновления;Начальная (максимальная) цена контракта;Валюта\n";
        for ($i = 1; $i <= 500; $i++) {
            $reg = str_pad((string) $i, 5, '0', STR_PAD_LEFT);
            $fullBlockCsv .= "{$reg};Закупка {$i};Подача заявок;01.01.2026;01.01.2026 10:00;1000,00;RUB\n";
        }
        $wire->respond($listingPath, $fullBlockCsv, headers: ['Content-Type' => 'text/csv; charset=UTF-8']);

        $lease1 = FinalizeFixtures::running($work1);
        $context1 = new ExecutionContext($lease1, app(WorkStoreRepository::class), app(ProcessClock::class),
            Duration::seconds(240), Duration::seconds(360), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
        $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing, 'urls' => $wire->policy()]);
        $outcome1 = $handler->execute($input1, $context1);
        expect($outcome1)->toBeInstanceOf(StageSucceeded::class);
        app(WorkFinalizer::class)->finish($context1->lease(), $outcome1);

        $attemptsAfterBlock1 = PackageNetworkFacts::attempts()->orderBy('request_seq')->get();
        expect($attemptsAfterBlock1)->toHaveCount(1)
            ->and($attemptsAfterBlock1[0]->route_id)->toBe($firstRouteId->value);
        $receiptsAfterBlock1 = $wire->receipts();
        expect($receiptsAfterBlock1)->toHaveCount(1);
        parse_str((string) parse_url((string) ($receiptsAfterBlock1[0]['path'] ?? ''), PHP_URL_QUERY), $query1);
        expect($query1['from'] ?? null)->toBe('1')
            ->and($query1['to'] ?? null)->toBe('500');

        $block2Row = DB::table('prc_process_work')
            ->where('origin_run_id', $run->value)
            ->where('stage', 'listing')
            ->where('state', 'ready')
            ->sole();
        $work2 = new WorkId(new ProcessUuid($block2Row->id));
        $input2 = (new ProcessPayloadCodec)->decodeInput(new VersionedPayload($block2Row->input_payload, $block2Row->input_schema_version));
        $task2 = app(ListingStoreRepository::class)->task($input2);
        expect(EisListingCursor::decode($task2->cursor)->firstRow)->toBe(501);

        // Создаём отдельный второй профиль только со вторым маршрутом (исходный профиль остаётся на первом маршруте)
        // и переключаем только привязку тестируемого субъекта (registry / platform) между блоками.
        $secondProfileId = Uuid::random();
        $catalog->upsertProfile(new UpsertRouteProfileCommand(
            $secondProfileId,
            $tenant,
            'route-profile-block-2',
            [$secondRouteId],
            'uniform_random',
            $actor(),
        ));
        $subjectId = $scope === 'registry' ? (string) $profile->registry_id : (string) $profile->registry->platform_id;
        app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef($tenant, $scope, $subjectId),
            $secondProfileId,
            'fixture-caller',
            $actor($scope === 'platform' ? 1 : 0),
            'agelto.acquisition',
            'listing',
        ));
        foreach (['route_health', 'route_target_health', 'profile_health', 'target_health'] as $healthTable) {
            DB::table(PackageSchema::tables()[$healthTable])->update(
                $healthTable === 'target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed'],
            );
        }

        $wire->respond($listingPath, file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Csv/neutral-empty.csv')),
            headers: ['Content-Type' => 'text/csv; charset=UTF-8'], replace: true);
        $lease2 = FinalizeFixtures::running($work2);
        $context2 = new ExecutionContext($lease2, app(WorkStoreRepository::class), app(ProcessClock::class),
            Duration::seconds(240), Duration::seconds(360), Duration::seconds(15), Duration::seconds(15), Duration::seconds(30));
        $outcome2 = $handler->execute($input2, $context2);
        expect($outcome2)->toBeInstanceOf(StageSucceeded::class);
        app(WorkFinalizer::class)->finish($context2->lease(), $outcome2);

        $attemptsAfterBlock2 = PackageNetworkFacts::attempts()->orderBy('request_seq')->get();
        expect($attemptsAfterBlock2)->toHaveCount(2)
            ->and($attemptsAfterBlock2[1]->route_id)->toBe($secondRouteId->value);
        $receiptsAfterBlock2 = $wire->receipts();
        expect($receiptsAfterBlock2)->toHaveCount(2);
        parse_str((string) parse_url((string) ($receiptsAfterBlock2[1]['path'] ?? ''), PHP_URL_QUERY), $query2);
        expect($query2['from'] ?? null)->toBe('501')
            ->and($query2['to'] ?? null)->toBe('1000');
    } finally {
        $wire->stop();
    }
})->with(['registry' => 'registry', 'platform' => 'platform'])->group('acquisition-operations', 'run-state-reduction', 'provider-send-fencing');
