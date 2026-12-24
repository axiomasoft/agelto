<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisCardRoutes;
use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Detail\DetailFetched;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Fetch\FetchDeferred;
use App\Dto\Procurement\Acquisition\Fetch\ValidatedAcquisitionResult;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Platform\Diagnostics\CursorEnvelope;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierType;
use App\Dto\Procurement\Platform\Identity\SourceIdentifierValue;
use App\Dto\Procurement\Platform\Identity\SourceIdentity;
use App\Dto\Procurement\Process\Inputs\ListingInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Platform\InvalidPlatformDefinition;
use App\Models\Procurement\Platform\Registry;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Procurement\Acquisition\Diagnostics\BlockedBrowserUploads;
use App\Services\Procurement\Acquisition\Listing\DesktopBrowserListingTransport;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionHandler;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionRuntime;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Network\ProxyPool;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\Platforms\Contract\RecordingOutbound;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ListingFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

beforeEach(function (): void {
    PermitFixtures::clean();
    ProxymaFixtures::clean();
    DB::table('prc_browsehub_task_links')->delete();
    DB::table(SchemaTables::table('tasks'))->delete();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    Storage::fake('local');
    config()->set('documents.disk', 'local');
    config()->set('documents.download.disk', 'local');
    config()->set('platforms.eis.listing_transport', 'desktop_browser');
    config()->set('platforms.eis.listing_desktop.route_profile', 'eis-listing');
    config()->set('platforms.eis.listing_desktop.poll_defer_seconds', 15);
    config()->set('platforms.eis.listing_desktop.max_attempts', 2);
    config()->set('platforms.eis.listing_desktop.allow_direct', false);
    app()->forgetInstance(PlatformRegistry::class);
    $this->wire = new WireFixture;
});

afterEach(function (): void {
    $this->wire->stop();
    DB::table('prc_browsehub_task_links')->delete();
    DB::table(SchemaTables::table('tasks'))->delete();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    ProxymaFixtures::clean();
    PermitFixtures::clean();
});

/**
 * Создаёт рабочую станцию с профилем `eis-1`, привязанным к маршруту в пулах `eis.audit` и `eis-listing`.
 *
 * @return array{workstation_id: string, token: string, profile_name: string, route_id: string, listing_profile_id: string}
 */
function provisionDesktopListingWorkstation(WireFixture $wire, string $wsPool = 'eis.audit', array $memberPools = ['eis.audit', 'eis-listing']): array
{
    ProxymaCallerFixtures::install($wire);

    $makeActor = static fn (int $expectedRevision = 0): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'desktop listing test',
        expectedRevision: $expectedRevision,
        idempotencyKey: 'desktop-listing-'.Str::uuid(),
    );

    $epId = Uuid::random();
    $routeId = Uuid::random();
    $commands = app(CatalogCommands::class);

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $epId,
        TenantKey::system(),
        ProxyProtocol::Http,
        '10.40.0.10',
        8080,
        null,
        $makeActor(),
    ));

    $commands->upsertRoute(new UpsertRouteCommand(
        $routeId,
        TenantKey::system(),
        'eis-listing-proxy-1',
        RouteKind::Proxy,
        $epId,
        true,
        new EgressIdentity('egress-eis-listing-1'),
        null,
        false,
        $makeActor(),
    ));

    $listingProfileId = null;
    foreach ($memberPools as $poolKey) {
        $profileId = Uuid::random();
        $commands->upsertProfile(new UpsertRouteProfileCommand(
            $profileId,
            TenantKey::system(),
            $poolKey,
            [$routeId],
            'uniform_random',
            $makeActor(),
        ));
        if ($poolKey === 'eis-listing') {
            $listingProfileId = $profileId->value;
        }
    }

    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-eis-listing', $wsPool);
    $binding = $sync->bindProfile($ws['workstation_id'], 'eis-1', $routeId->value, 'eis');
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => 'eis-1',
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    return [
        'workstation_id' => $ws['workstation_id'],
        'token' => $ws['token'],
        'profile_name' => 'eis-1',
        'route_id' => $routeId->value,
        'listing_profile_id' => $listingProfileId ?? ProxymaCallerFixtures::DEFAULT_PROFILE_ID,
    ];
}

function makeWindows1251EisCsv(string $day = '15.01.2025', int $regNumber = 1234567890123456789): string
{
    $utf8 = "Реестровый номер закупки;Наименование закупки;Этап закупки;Дата размещения;Дата обновления;Начальная (максимальная) цена контракта;Валюта;Способ определения поставщика (подрядчика, исполнителя), подрядной организации (размещения закупки)\n"
        ."№ {$regNumber};Капитальный ремонт кровли;Подача заявок;{$day};{$day};1500000,00;RUB;Электронный аукцион\n";

    return (string) mb_convert_encoding($utf8, 'Windows-1251', 'UTF-8');
}

/** @return array{work: WorkId, input: ListingInput, crawlBlockId: ProcessUuid} */
function setupDesktopListingRun(string $listingProfileId, string $day = '2025-01-15'): array
{
    app()->instance(StageRegistry::class, new StageRegistry);
    $runtime = app(AcquisitionRuntime::class);
    $runtime->register(app(StageRegistry::class), $runtime->values());
    $authority = app(ProcessAuthoritySync::class);
    $authority->ensureBaseline();
    foreach ([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh] as $stage) {
        $authority->registerHandler($stage, AcquisitionRuntime::VERSION);
    }

    $run = ListingFixtures::run(from: $day, kind: AcquisitionKind::Archive);
    app(SourceCatalogSync::class)->syncRegistered(['eis']);

    // Обновляем adapter_version с fixture-listing/1 на реальный адаптер ЕИС '1' и привязываем platform_id ЕИС.
    $eisPlatformId = (int) DB::table('prc_platforms')->where('code', 'eis')->value('id');
    $workRow = DB::table('prc_process_work')->where('id', $run['work']->value->value)->sole();
    DB::table('prc_crawl_runs')->where('id', $run['crawl']->value)->update(['adapter_version' => '1']);
    $realInput = new ListingInput(
        $run['input']->crawlBlockId,
        $run['input']->filterHash,
        $run['input']->accessPolicyHash,
        '1',
        $run['input']->cursorVersion,
    );
    $encoded = (new ProcessPayloadCodec)->encodeInput($realInput);
    $hash = WorkStoreRepository::inputHash($encoded->json ?? '');
    DB::table('prc_process_work')->where('id', $run['work']->value->value)->update([
        'platform_id' => $eisPlatformId,
        'input_payload' => $encoded->json,
        'input_hash' => DB::raw("decode('".$hash->hex."','hex')"),
    ]);

    $profileRev = (int) (DB::table(PackageSchema::tables()['route_profiles'])->where('id', $listingProfileId)->value('revision') ?? 1);
    $config = new AcquisitionConfiguration(
        1,
        new ProcessUuid($listingProfileId),
        $profileRev,
        AcquisitionKind::Archive,
        new DateTimeImmutable($day),
        new DateTimeImmutable($day),
        null,
        null,
    );
    DB::table('prc_process_runs')
        ->where('id', $workRow->origin_run_id)
        ->update([
            'configuration_snapshot' => $config->encode()->json,
            'configuration_schema_version' => $config->encode()->schemaVersion,
        ]);

    return [
        'work' => $run['work'],
        'input' => $realInput,
        'crawlBlockId' => $realInput->crawlBlockId,
    ];
}

test('полный браузерный путь листинга ЕИС: enqueue -> defer -> идемпотентность -> claim (cross-pool eis.audit/eis-listing) -> upload CSV -> wake -> parse & close block + detail intent + consumed', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire);
    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-15');
    $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing]);

    // 1. Первая попытка: ставит задачу listing_csv и сразу возвращает StageDeferred(WaitingRemoteJob).
    $lease1 = FinalizeFixtures::running($run['work']);
    $outcome1 = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease1));
    expect($outcome1)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome1->reason)->toBe(DeferralReason::WaitingRemoteJob);

    $tasksTable = SchemaTables::table('tasks');
    $tasks = DB::table($tasksTable.' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $run['work']->value->value)
        ->get(['t.id', 'l.task_kind', 'l.document_id', 't.namespace', 't.route_pool_key', 't.status', 't.target_url']);
    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->task_kind)->toBe(AgeltoBrowseHubTasks::KIND_LISTING_CSV)
        ->and($tasks[0]->document_id)->toBeNull()
        ->and($tasks[0]->namespace)->toBe('eis')
        ->and($tasks[0]->route_pool_key)->toBe('eis-listing')
        ->and($tasks[0]->status)->toBe('pending')
        ->and($tasks[0]->target_url)->toContain('zakupki.gov.ru/epz/order/orderCsvSettings/download.html');
    $taskId = (string) $tasks[0]->id;
    $pool = app(ProxyPool::class);
    $pending = $pool->status()[0];
    expect($pending->int('occupied'))->toBe(1)
        ->and($pending->int('running_attempt'))->toBe(0)
        ->and($pending->int('bh_pending'))->toBe(1)
        ->and(DB::table('prc_process_work')->where('id', $run['work']->value->value)->value('proxy_owner_generation'))->toBeNull();

    app(WorkFinalizer::class)->finish($lease1, $outcome1);
    expect(DB::table('prc_process_work')->where('id', $run['work']->value->value)->value('state'))->toBe('deferred');

    $fallback = DB::table('prc_process_work')->where('id', $run['work']->value->value)
        ->selectRaw('extract(epoch FROM due_at - updated_at) AS seconds')->sole();
    expect((float) $fallback->seconds)->toBeBetween(50, 60);

    // 2. Повторный запуск до загрузки идемпотентен: не плодит дубль задачи.
    $lease1b = FinalizeFixtures::rerun($run['work']);
    $outcome1b = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease1b));
    expect($outcome1b)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome1b->reason)->toBe(DeferralReason::WaitingRemoteJob)
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $run['work']->value->value)->count())->toBe(1);
    app(WorkFinalizer::class)->finish($lease1b, $outcome1b);

    // A pending acquisition must respect physical pressure even when the owner still exists.
    AiFixtures::storageDomains();
    $originalPressure = config('documents.backpressure');
    config([
        'documents.backpressure.guard_disk' => true, 'documents.backpressure.download_bytes' => 1,
        'documents.backpressure.prepare_bytes' => 10000000, 'documents.prepare.raster_batch_bytes' => 1,
        'documents.backpressure.volumes' => ['local' => sys_get_temp_dir(), 's3' => sys_get_temp_dir()],
        'documents.backpressure.min_free_bytes' => 1, 'documents.backpressure.min_free_inodes' => PHP_INT_MAX,
        'documents.backpressure.min_free_percent' => 1, 'documents.backpressure.resume_bytes' => 1,
        'documents.backpressure.resume_inodes' => 1, 'documents.backpressure.reservation_inodes' => 1,
    ]);
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertNoContent();
    config(['documents.backpressure.min_free_inodes' => 1, 'documents.backpressure.download_bytes' => 5000000]);

    // 3. desktop-worker со станцией eis.audit забирает задачу eis-listing (маршрут входит в оба пула).
    $claimResp = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
        'lease_seconds' => 180,
    ]);
    $claimResp->assertOk()
        ->assertJsonPath('task.id', $taskId)
        ->assertJsonPath('task.task_kind', AgeltoBrowseHubTasks::KIND_LISTING_CSV)
        ->assertJsonPath('task.document_id', null)
        ->assertJsonPath('task.lease_attempt', 1);

    $leased = $pool->status()[0];
    expect($leased->int('occupied'))->toBe(1)
        ->and($leased->int('bh_pending'))->toBe(0)
        ->and($leased->int('bh_leased'))->toBe(1);

    // 4. Невалидный HTML/Anubis отклоняется контроллером с 422 challenge_or_html_payload.
    $anubisHtml = '<!DOCTYPE html><html><body><div id="anubis_challenge">Proof of work</div></body></html>';
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($anubisHtml),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $anubisHtml),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: $anubisHtml,
    )->assertStatus(422)->assertJsonPath('code', 'challenge_or_html_payload');

    // 5. Загрузка реального Windows-1251 CSV листинга: 200 OK + автоматический wake deferred work -> ready.
    $csvBytes = makeWindows1251EisCsv('15.01.2025', 1000000000000000042);
    $uploadResp = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($csvBytes),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $csvBytes),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
            'HTTP_X_FILENAME_BASE64' => base64_encode('eis-listing-2025-01-15.csv'),
            'HTTP_X_HTTP_CONTENT_TYPE' => 'text/csv; charset=windows-1251',
        ],
        content: $csvBytes,
    );
    $uploadResp->assertOk()->assertJsonPath('task_id', $taskId);

    // Work должен проснуться (deferred -> ready).
    expect(DB::table('prc_process_work')->where('id', $run['work']->value->value)->value('state'))->toBe('ready')
        ->and(DB::table($tasksTable)->where('id', $taskId)->value('status'))->toBe('uploaded');

    expect($pool->status())->toBeEmpty()
        ->and(DB::table('prc_process_transitions')->where('work_id', $run['work']->value->value)
            ->where('reason_code', 'desktop_download_uploaded')->count())->toBe(1);

    // 6. Повторный запуск AcquisitionHandler читает загруженный CSV, валидирует provenance и закрывает pass 1.
    config(['documents.backpressure.download_bytes' => 1]);
    expect(app(DocumentBackpressure::class)->collectionStop())->toBe('storage_limit');
    $lease2 = FinalizeFixtures::running($run['work']);
    config(['documents.backpressure' => $originalPressure]);
    $outcome2 = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease2));
    expect($outcome2)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome2->result)->toBeInstanceOf(ValidatedAcquisitionResult::class);

    app(WorkFinalizer::class)->finish($lease2, $outcome2);

    // Закупка записана, detail intent создан, задача desktop помечена consumed, адаптер стал healthy.
    expect(DB::table('prc_procurements')->where('source_identity_value', '1000000000000000042')->exists())->toBeTrue()
        ->and(DB::table('prc_operation_intents')->where('stage', 'detail')->count())->toBe(1)
        ->and(DB::table($tasksTable)->where('id', $taskId)->value('status'))->toBe('consumed')
        ->and(DB::table('prc_adapter_health')->where('capability', 'listing')->value('state'))->toBe('healthy');

    // Pass 2 создан как преемник; прогоняем pass 2 тем же CSV -> блок закрывается с outcome = 'complete'.
    $pass2Row = DB::table('prc_process_work')
        ->where('stage', 'listing')
        ->where('id', '!=', $run['work']->value->value)
        ->first();
    expect($pass2Row)->not->toBeNull();
    $pass2WorkId = new WorkId(new ProcessUuid((string) $pass2Row->id));
    $pass2Input = new ListingInput(
        new ProcessUuid((string) $pass2Row->crawl_block_id),
        $run['input']->filterHash,
        $run['input']->accessPolicyHash,
        $run['input']->adapterVersion,
        $run['input']->cursorVersion,
    );

    $lease3 = FinalizeFixtures::running($pass2WorkId);
    $outcome3 = $handler->execute($pass2Input, app(ExecutionContextFactory::class)->open($lease3));
    expect($outcome3)->toBeInstanceOf(StageDeferred::class);
    app(WorkFinalizer::class)->finish($lease3, $outcome3);

    $claim2 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    $taskId2 = (string) $claim2->json('task.id');

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId2}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($csvBytes),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $csvBytes),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: $csvBytes,
    )->assertOk();

    $lease4 = FinalizeFixtures::running($pass2WorkId);
    $outcome4 = $handler->execute($pass2Input, app(ExecutionContextFactory::class)->open($lease4));
    expect($outcome4)->toBeInstanceOf(StageSucceeded::class);
    app(WorkFinalizer::class)->finish($lease4, $outcome4);

    $proof = json_decode((string) DB::table('prc_crawl_blocks')->where('id', (string) $pass2Row->crawl_block_id)->value('terminal_proof'), true, flags: JSON_THROW_ON_ERROR);
    expect($proof['outcome'])->toBe('complete')
        ->and(DB::table($tasksTable)->where('id', $taskId2)->value('status'))->toBe('consumed');
});

test('профиль из другого пространства имён не получает задачу даже при общем пуле станции и площадки', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire, 'eis-listing');
    $sync = app(WorkstationSyncService::class);
    $binding = $sync->bindProfile($ws['workstation_id'], $ws['profile_name'], $ws['route_id'], 'default');
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => $ws['profile_name'],
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);
    $tasks = app(AgeltoBrowseHubTasks::class);
    expect($tasks->hasEligibleDownloadProfile('eis-listing', 'default'))->toBeTrue()
        ->and($tasks->hasEligibleDownloadProfile('eis-listing', 'eis'))->toBeFalse()
        ->and($tasks->hasEligibleDownloadProfile('unrelated', 'default'))->toBeFalse();

    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-15');
    $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing]);
    $lease = FinalizeFixtures::running($run['work']);
    $outcome = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease));

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::NoRoute)
        ->and(DB::table(SchemaTables::table('tasks'))->count())->toBe(0);
});

test('нет подходящего профиля браузера -> StageDeferred(NoRoute) без создания задачи-сироты', function (): void {
    ProxymaCallerFixtures::install($this->wire);
    $run = setupDesktopListingRun(ProxymaCallerFixtures::DEFAULT_PROFILE_ID, '2025-01-15');
    $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing]);

    $lease = FinalizeFixtures::running($run['work']);
    $outcome = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease));

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::NoRoute)
        ->and(DB::table(SchemaTables::table('tasks'))->count())->toBe(0);
});

test('исчерпание ошибок браузера (anubis_blocked / browser_timeout) приводит к StageBlocked без бесконечного цикла', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire);
    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-15');
    $handler = app()->makeWith(AcquisitionHandler::class, ['stage' => StageCode::Listing]);

    // Попытка 1: enqueue -> claim -> fail(non-retryable=false, retryable=false чтобы сразу получить status=failed).
    $lease1 = FinalizeFixtures::running($run['work']);
    $outcome1 = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease1));
    expect($outcome1)->toBeInstanceOf(StageDeferred::class);
    app(WorkFinalizer::class)->finish($lease1, $outcome1);

    $claim1 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/'.$claim1->json('task.id').'/fail', [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 1,
        'error_code' => 'anubis_blocked',
        'detail' => 'Anubis challenge rejected',
        'retryable' => false,
    ])->assertOk()->assertJsonPath('status', 'failed');

    expect(app(ProxyPool::class)->status())->toBeEmpty()
        ->and(DB::table('prc_process_transitions')->where('work_id', $run['work']->value->value)
            ->where('reason_code', 'desktop_download_failed')->count())->toBe(1);

    // Work проснулся после fail -> retry 2 ставит вторую задачу с RateLimit.
    expect(DB::table('prc_process_work')->where('id', $run['work']->value->value)->value('state'))->toBe('ready');
    $lease2 = FinalizeFixtures::running($run['work']);
    $outcome2 = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease2));
    expect($outcome2)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome2->reason)->toBe(DeferralReason::RateLimit);
    $earlyClaim = fn () => $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertNoContent();
    $earlyClaim();
    app(WorkFinalizer::class)->finish($lease2, $outcome2);
    $pending = DB::table(SchemaTables::table('tasks'))->where('status', 'pending');
    expect((int) $pending->value('context_payload->max_attempts'))->toBe(1);
    $pending->update(['created_at' => DB::raw("clock_timestamp() - interval '6 minutes'")]);
    $earlyClaim();
    DB::table('prc_process_work')->where('id', $run['work']->value->value)
        ->update(['due_at' => DB::raw("clock_timestamp() - interval '1 second'")]);

    $claim2 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/'.$claim2->json('task.id').'/fail', [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 1,
        'error_code' => 'browser_timeout',
        'detail' => 'Stream stalled',
        'retryable' => true,
    ])->assertOk()->assertJsonPath('status', 'failed');

    // max_attempts = 2 исчерпаны -> StageBlocked(PolicyReview), новая задача не создаётся.
    $lease3 = FinalizeFixtures::running($run['work']);
    $outcome3 = $handler->execute($run['input'], app(ExecutionContextFactory::class)->open($lease3));
    expect($outcome3)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome3->reason)->toBe(BlockedReason::PolicyReview)
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $run['work']->value->value)->count())->toBe(2);
});

test('direct-профиль браузера (без прокси) забирает только задачи с allow_direct=true и изолирован от proxy-only задач', function (): void {
    ProxymaCallerFixtures::install($this->wire);
    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-direct-1', 'direct');
    $binding = $sync->bindProfile(
        workstationId: $ws['workstation_id'],
        profileName: 'direct-1',
        routeRef: null,
        namespace: 'eis',
        metadata: ['allow_direct' => true],
    );
    expect($binding['desired_generation'])->toBe('b1:direct');
    $cfg = $sync->desiredConfigForWorkstation($ws['workstation_id']);
    expect($cfg['profiles'][0]['mode'])->toBe('direct');
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => 'direct-1',
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    $runProxyOnly = setupDesktopListingRun(ProxymaCallerFixtures::DEFAULT_PROFILE_ID, '2025-01-15');
    // Ставим proxy-only задачу в pool `direct`, но с allow_direct=false: direct-профиль НЕ должен её взять?
    // Нет — `route_profile_key = 'direct'` разрешён, а вот задача в `'eis-listing'` с `allow_direct=false` изолирована!
    $repo = app(AgeltoBrowseHubTasks::class);
    $tasksTable = SchemaTables::table('tasks');
    $proxyOnlyTask = $repo->enqueueTextTaskForWork(
        workId: $runProxyOnly['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?from=1&to=500',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'proxy-only.csv',
        routeProfileKey: 'eis-listing',
        maxBytes: 16777216,
        contextPayload: ['allow_direct' => false],
    );

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'direct-1',
        'route_profile_key' => 'direct',
    ])->assertNoContent();
    expect(DB::table($tasksTable)->where('id', $proxyOnlyTask->id)->value('status'))->toBe('pending');

    // А задача с allow_direct=true и route_profile_key='direct' успешно забирается direct-профилем.
    config()->set('platforms.eis.listing_desktop.route_profile', 'direct');
    config()->set('platforms.eis.listing_desktop.allow_direct', true);
    $existingRegistry = Registry::query()->where('code', 'fz44')->firstOrFail();
    $runDirect = ListingFixtures::run(from: '2025-01-16', registry: $existingRegistry, kind: AcquisitionKind::Archive);
    $directTask = $repo->enqueueTextTaskForWork(
        workId: $runDirect['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?from=1&to=500&day=16',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'direct.csv',
        routeProfileKey: 'direct',
        maxBytes: 16777216,
        contextPayload: ['allow_direct' => true],
    );

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'direct-1',
        'route_profile_key' => 'direct',
    ])->assertOk()->assertJsonPath('task.id', $directTask->id);
});

test('EisPolicy валидирует конфиг listing_transport, detail_transport и desktop-параметры', function (): void {
    config()->set('platforms.eis.listing_transport', 'http');
    config()->set('platforms.eis.detail_transport', 'desktop_browser');
    $policy = new EisPolicy(config());
    expect($policy->listingTransport)->toBe('http')
        ->and($policy->listingDesktopRouteProfile)->toBe('eis-listing')
        ->and($policy->detailTransport)->toBe('desktop_browser');

    config()->set('platforms.eis.listing_transport', 'invalid_mode');
    expect(fn () => new EisPolicy(config()))->toThrow(InvalidPlatformDefinition::class);
});

test('desktop upload для task_kind=detail_part принимает валидный HTML карточки и отклоняет Anubis challenge', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire, 'eis.audit', ['eis.audit', 'eis-listing', 'eis-detail']);
    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-17');
    $repo = app(AgeltoBrowseHubTasks::class);
    $tasksTable = SchemaTables::table('tasks');

    $task = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000001',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'eis-0338200009125000001-common-info.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        contextPayload: ['task_kind' => AgeltoBrowseHubTasks::KIND_DETAIL_PART],
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );

    $claimed = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    expect($claimed->json('task.id'))->toBe($task->id)
        ->and($claimed->json('task.task_kind'))->toBe('detail_part');

    $anubisHtml = '<!doctype html><html><script id="anubis_challenge">{"algorithm":"fast","difficulty":5}</script></html>';
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$task->id}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($anubisHtml),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $anubisHtml),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
            'HTTP_X_HTTP_CONTENT_TYPE' => 'text/html; charset=utf-8',
        ],
        content: $anubisHtml,
    )->assertStatus(422)->assertJsonPath('code', 'challenge_blocked');

    $validCardHtml = '<!doctype html><html><body><a class="cardMainInfo__purchaseLink">№ 0338200009125000001</a></body></html>';
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$task->id}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($validCardHtml),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $validCardHtml),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
            'HTTP_X_HTTP_CONTENT_TYPE' => 'text/html; charset=utf-8',
        ],
        content: $validCardHtml,
    )->assertOk();

    expect(DB::table($tasksTable)->where('id', $task->id)->value('status'))->toBe('uploaded');

    // После потребления слот work_id освобождается для следующей вкладки карточки.
    $repo->markTaskConsumed($task->id);
    expect(DB::table($tasksTable)->where('id', $task->id)->value('status'))->toBe('consumed');

    $nextTabTask = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=0338200009125000001',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'eis-0338200009125000001-documents.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        contextPayload: ['task_kind' => AgeltoBrowseHubTasks::KIND_DETAIL_PART],
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );
    expect($nextTabTask->id)->not->toBe($task->id);
});

test('claimNext уважает паузы acquisition/acquisition:stage:* для listing_csv и detail_part', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire, 'eis.audit', ['eis.audit', 'eis-listing', 'eis-detail']);
    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-18');
    $repo = app(AgeltoBrowseHubTasks::class);
    $tasksTable = SchemaTables::table('tasks');

    $listingTask = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/orderCsvSettings/download.html?from=1&to=500&day=18',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'listing.csv',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        taskKind: AgeltoBrowseHubTasks::KIND_LISTING_CSV,
    );

    $detailWork = DB::transaction(fn () => ExecutionFixtures::detailWork());
    $detailTask = $repo->enqueueTextTaskForWork(
        workId: $detailWork->value,
        platformCode: 'eis',
        sourceUrl: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0338200009125000009',
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'detail.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );

    ExecutionFixtures::setMode('acquisition:stage:listing', ControlMode::Paused);
    $claimedDetail = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    expect($claimedDetail->json('task.id'))->toBe($detailTask->id);

    // Вернём detail_part в pending и поставим на паузу acquisition:stage:detail — заберёт listing_csv после снятия listing паузы.
    DB::table($tasksTable)->where('id', $detailTask->id)->update([
        'status' => 'pending',
        'assigned_workstation_id' => null,
        'assigned_profile_name' => null,
        'lease_until' => null,
    ]);
    ExecutionFixtures::setMode('acquisition:stage:detail', ControlMode::Paused);
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertNoContent();

    ExecutionFixtures::setMode('acquisition:stage:listing', ControlMode::Enabled);
    $claimedListing = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertOk();
    expect($claimedListing->json('task.id'))->toBe($listingTask->id);

    // При паузе корня acquisition обе задачи заблокированы от выдачи.
    DB::table($tasksTable)->whereIn('id', [$listingTask->id, $detailTask->id])->update([
        'status' => 'pending',
        'assigned_workstation_id' => null,
        'assigned_profile_name' => null,
        'lease_until' => null,
    ]);
    ExecutionFixtures::setMode('acquisition:stage:detail', ControlMode::Enabled);
    ExecutionFixtures::setMode('acquisition', ControlMode::Paused);
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis.audit',
    ])->assertNoContent();
});

test('detail_part не помечается consumed до успешного разбора и изоляция reject учитывает taskKind/sourceUrlFilter', function (): void {
    $ws = provisionDesktopListingWorkstation($this->wire, 'eis.audit', ['eis.audit', 'eis-listing', 'eis-detail']);
    $run = setupDesktopListingRun($ws['listing_profile_id'], '2025-01-19');
    $repo = app(AgeltoBrowseHubTasks::class);
    $tasksTable = SchemaTables::table('tasks');
    $transport = app(DesktopBrowserListingTransport::class);

    $urlCommon = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=00042';
    $urlDocs = 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=00042';

    // Записываем failed задачу другого URL — она не должна засчитываться при rejectUploadedAndDecide для $urlCommon.
    $otherTask = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: $urlDocs,
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'docs.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );
    DB::table($tasksTable)->where('id', $otherTask->id)->update(['status' => 'failed', 'error_code' => 'browser_timeout']);
    DB::table('prc_browsehub_task_links')->where('task_id', $otherTask->id)->update(['is_active' => false]);

    // Кейс 1: сломанная целостность uploaded_blob вызывает rejectUploadedAndDecide с taskKind/sourceUrlFilter (failedCount=1 < maxAttempts=2 -> Deferred, а не Blocked).
    $badBlobTask = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: $urlCommon,
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'common.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );
    $ref = AiFixtures::output('<html><body>stub</body></html>');
    $blobId = DB::table('prc_document_blobs')->where('object_key', $ref->key)->value('id');
    DB::table($tasksTable)->where('id', $badBlobTask->id)->update([
        'status' => 'uploaded',
        'artifact_ref' => $blobId,
        'artifact_size_bytes' => 999999, // mismatch!
        'artifact_sha256' => DB::raw("decode('".str_repeat('0', 64)."', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $badBlobTask->id)->update([
        'uploaded_blob_id' => $blobId,
    ]);

    config()->set('platforms.eis.detail_transport', 'desktop_browser');
    config()->set('platforms.eis.detail_source_mode', 'html');
    config()->set('platforms.eis.detail_desktop.route_profile', 'eis.audit');
    config()->set('platforms.eis.detail_desktop.max_attempts', 2);
    $policy = new EisPolicy(config());
    $routes = new EisCardRoutes(procedures: ['ea20' => [
        'common-info' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber={regNumber}',
        'documents' => 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber={regNumber}',
        'event-journal' => null,
        'supplier-results' => null,
    ]], procedureTypes: ['Электронный аукцион' => 'ea20']);
    $source = new EisDetailSource(
        policy: $policy,
        routes: $routes,
        parser: app(EisDetailParser::class),
        outbound: new RecordingOutbound,
        targetId: new ProcessUuid($ws['route_id']),
        desktopTransport: $transport,
    );

    $lease = FinalizeFixtures::running($run['work']);
    $ctx = app(ExecutionContextFactory::class)->open($lease);
    $request = new DetailRequest(
        registry: 'fz44',
        identity: new SourceIdentity(
            new PlatformCode('eis'),
            new SourceIdentifierType('registry:44fz'),
            new SourceIdentifierValue('00042'),
        ),
        locator: new CursorEnvelope('eis.card', 1, 'ea20'),
    );

    // При mismatch для $urlCommon countFailed = 1 < 2 -> FetchDeferred (а не FetchBlocked из-за чужого $urlDocs).
    $firstFetch = $source->fetchPart($request, 'common-info', $ctx);
    expect($firstFetch)->toBeInstanceOf(FetchDeferred::class);

    // Кейс 2: валидный HTML не помечается consumed внутри fetch(), а становится consumed после успешного EisDetailSource::fetchPart().
    $commonHtml = file_get_contents(base_path('tests/Fixtures/Platforms/Eis/Card/contract-common.html'));
    assert(is_string($commonHtml));
    $goodTask = $repo->enqueueTextTaskForWork(
        workId: $run['work']->value,
        platformCode: 'eis',
        sourceUrl: $urlCommon,
        refererUrl: 'https://zakupki.gov.ru/',
        expectedFilename: 'common.html',
        routeProfileKey: 'eis.audit',
        maxBytes: 8388608,
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );
    $goodRef = AiFixtures::output($commonHtml);
    $goodBlobId = DB::table('prc_document_blobs')->where('object_key', $goodRef->key)->value('id');
    DB::table($tasksTable)->where('id', $goodTask->id)->update([
        'status' => 'uploaded',
        'artifact_ref' => $goodBlobId,
        'artifact_mime' => 'text/html; charset=utf-8',
        'artifact_size_bytes' => strlen($commonHtml),
        'artifact_sha256' => DB::raw("decode('".$goodRef->sha256->hex."', 'hex')"),
    ]);
    DB::table('prc_browsehub_task_links')->where('task_id', $goodTask->id)->update([
        'uploaded_blob_id' => $goodBlobId,
    ]);

    // Прямой вызов transport->fetch() оставляет задачу в статусе uploaded до разбора.
    $plans = $source->plans($request);
    $transportOutcome = $transport->fetch(
        plan: $plans['common-info'],
        context: $ctx,
        platformCode: 'eis',
        routeProfileKey: 'eis.audit',
        taskKind: 'detail_part',
        allowHtml: true,
    );
    expect($transportOutcome)->toBeInstanceOf(TransportSucceeded::class)
        ->and(DB::table($tasksTable)->where('id', $goodTask->id)->value('status'))->toBe('uploaded');

    // Вызов EisDetailSource::fetchPart() возвращает DetailFetched с desktopTaskId, сохраняя задачу uploaded
    // до транзакционного подтверждения checkpoint/финализации владельца (T1).
    $parsedOutcome = $source->fetchPart($request, 'common-info', $ctx);
    expect($parsedOutcome)->toBeInstanceOf(DetailFetched::class)
        ->and($parsedOutcome->desktopTaskId?->value)->toBe($goodTask->id)
        ->and(DB::table($tasksTable)->where('id', $goodTask->id)->value('status'))->toBe('uploaded');

    // Потребление через transport->consume переводит задачу в consumed.
    $transport->consume($parsedOutcome->desktopTaskId);
    expect(DB::table($tasksTable)->where('id', $goodTask->id)->value('status'))->toBe('consumed');
});

test('диагностика policy_review отмечает 14 суток и сохраняет обе ссылки на один результат', function (): void {
    $tasks = app(AgeltoBrowseHubTasks::class);
    $body = 'fixture';
    $ref = AiFixtures::output($body);
    $blob = DB::table('prc_document_blobs')->where('object_key', $ref->key)->value('id');
    foreach ([13, 14] as $days) {
        $work = DB::transaction(fn () => ExecutionFixtures::detailWork());
        $task = $tasks->enqueueTextTaskForWork(
            workId: $work->value, platformCode: 'eis', sourceUrl: 'https://example.test/card.html',
            refererUrl: null, expectedFilename: 'card.html', routeProfileKey: 'cards', maxBytes: 1024,
            contextPayload: ['reading_key' => hash('sha256', (string) $days)], taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
        );
        DB::table('prc_process_work')->where('id', $work->value->value)->update(['state' => 'blocked', 'reason_code' => 'policy_review']);
        DB::table(SchemaTables::table('tasks'))->where('id', $task->id)->update([
            'status' => 'uploaded', 'artifact_ref' => $blob, 'artifact_size_bytes' => strlen($body),
            'artifact_sha256' => DB::raw("decode('".hash('sha256', $body)."','hex')"),
            'updated_at' => DB::raw("clock_timestamp() - interval '{$days} days'"),
        ]);
        DB::table('prc_browsehub_task_links')->where('task_id', $task->id)->update(['uploaded_blob_id' => $blob]);
    }

    $results = app(BlockedBrowserUploads::class)->oldest();
    expect($results)->toHaveCount(2)
        ->and($results[0]->bool('escalate'))->toBeTrue()
        ->and($results[1]->bool('escalate'))->toBeFalse()
        ->and($tasks->reconcileTerminalOwnerTasks())->toBe(0)
        ->and(app(ProxyPool::class)->status())->toBeEmpty()
        ->and(DB::table('prc_browsehub_task_links')->where('uploaded_blob_id', $blob)->where('is_active', true)->count())->toBe(2);
});
