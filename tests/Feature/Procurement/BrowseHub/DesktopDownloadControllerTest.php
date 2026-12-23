<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Network\Http\BinaryBodyArtifact;
use App\Dto\Procurement\Network\Http\ResponseEnvelope;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\Document\ArtifactGarbageCollector;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Application\Tasks\UploadLockGuard;
use BrowseHub\Configuration\BrowseHubOptions;
use BrowseHub\Configuration\LocksOptions;
use BrowseHub\Configuration\MultipartOptions;
use BrowseHub\Configuration\TasksOptions;
use BrowseHub\Database\SchemaTables;
use GuzzleHttp\Client;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\SetRouteEnabledCommand;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;
use Tests\Support\Procurement\BrowseHub\MultipartFixture;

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
 * Создаёт активную рабочую станцию с привязанным и подтверждённым proxy-профилем в указанном пуле Proxyma.
 *
 * @return array{workstation_id: string, name: string, route_pool_key: ?string, token: string, profile_name: string, route_id: string}
 */
function provisionAppliedWorkstation(
    string $wsName,
    string $profileName,
    ?string $wsRouteProfileKey = 'eis-download',
    string $memberPoolKey = 'eis-download',
    string $namespace = 'default',
): array {
    $makeActor = static fn (int $expectedRevision = 0): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'desktop download test',
        expectedRevision: $expectedRevision,
        idempotencyKey: 'desktop-dl-'.Str::uuid(),
    );

    $epId = Uuid::random();
    $routeId = Uuid::random();
    $commands = app(CatalogCommands::class);

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $epId,
        TenantKey::system(),
        ProxyProtocol::Http,
        '10.30.0.'.random_int(10, 200),
        8080,
        null,
        $makeActor(),
    ));

    $commands->upsertRoute(new UpsertRouteCommand(
        $routeId,
        TenantKey::system(),
        'dl-route-'.strtolower(Str::random(6)),
        RouteKind::Proxy,
        $epId,
        true,
        new EgressIdentity('egress-'.strtolower(Str::random(6))),
        null,
        false,
        $makeActor(),
    ));

    $tables = PackageSchema::tables();
    $existingProfile = DB::table($tables['route_profiles'])
        ->where('tenant_key', TenantKey::SYSTEM)
        ->where('profile_key', $memberPoolKey)
        ->first(['id', 'revision']);
    if ($existingProfile !== null) {
        $existingMembers = DB::table($tables['route_profile_members'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('profile_id', $existingProfile->id)
            ->orderBy('position')
            ->pluck('route_id')
            ->map(static fn (mixed $id): Uuid => new Uuid((string) $id))
            ->all();
        $commands->upsertProfile(new UpsertRouteProfileCommand(
            new Uuid((string) $existingProfile->id),
            TenantKey::system(),
            $memberPoolKey,
            [...$existingMembers, $routeId],
            'uniform_random',
            $makeActor((int) $existingProfile->revision),
        ));
    } else {
        $commands->upsertProfile(new UpsertRouteProfileCommand(
            Uuid::random(),
            TenantKey::system(),
            $memberPoolKey,
            [$routeId],
            'uniform_random',
            $makeActor(),
        ));
    }

    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation($wsName, $wsRouteProfileKey);
    $binding = $sync->bindProfile($ws['workstation_id'], $profileName, $routeId->value, namespace: $namespace);
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => $profileName,
        'desired_generation' => $binding['desired_generation'],
        'applied_generation' => $binding['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    return [
        ...$ws,
        'profile_name' => $profileName,
        'route_id' => $routeId->value,
    ];
}

/**
 * Инструментирует fake S3 disk для точного подсчёта вызовов put() (включая ветку S3 в BlobStore).
 */
function instrumentFakeS3PutCounter(int &$putCalls, ?Closure $onPut = null): void
{
    $baseDisk = Storage::fake('s3');
    $mockDisk = Mockery::mock($baseDisk)->makePartial();
    $mockDisk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FlysystemAdapter::class));
    $mockDisk->shouldReceive('put')->andReturnUsing(function (string $path, mixed $contents, mixed $options = []) use (&$putCalls, $baseDisk, $onPut): bool {
        $putCalls++;
        if ($onPut !== null) {
            $onPut($path, $contents, $options);
        }

        return $baseDisk->put($path, $contents);
    });
    Storage::set('s3', $mockDisk);
    config()->set('filesystems.disks.s3', ['driver' => 's3', 'http' => ['timeout' => 15]]);
}

function seedPendingDesktopTask(
    DownloadFixtures $fixtures,
    WorkId $work,
    string $routeProfileKey = 'eis-download',
    int $maxBytes = 268435456,
    string $sourceUrl = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=123',
): string {
    $task = app(AgeltoBrowseHubTasks::class)->enqueueDocumentForWork(
        workId: $work->value,
        documentId: $fixtures->document->id,
        sourceUrl: $sourceUrl,
        refererUrl: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/documents.html?regNumber=0123456789012345678',
        expectedFilename: 'Смета_01.pdf',
        routeProfileKey: $routeProfileKey,
        maxBytes: $maxBytes,
    );

    return $task->id;
}

test('остановленный профиль и устаревшая станция не дают ёмкость по старому ACK', function (): void {
    new DownloadFixtures($this->wire);
    $station = provisionAppliedWorkstation('ws-stop', 'one');
    $id = $station['workstation_id'];
    $sync = app(WorkstationSyncService::class);
    $capacity = fn () => BrowserProfileCapacity::forRoute(app(BrowseHubTaskReadRepository::class), $sync, 'default', 'eis-download', false)->profiles;
    expect($capacity())->toBe(1);
    $sync->setProfilesDesiredRunning($id, false);
    expect($capacity())->toBe(0);
    $sync->setProfilesDesiredRunning($id, true);
    expect($capacity())->toBe(1);
    $stale = now()->subMinutes(10);
    DB::table(SchemaTables::table('profile_bindings'))->where('workstation_id', $id)->update(['last_seen_at' => $stale]);
    DB::table(SchemaTables::table('workstations'))->where('id', $id)->update(['last_seen_at' => $stale]);
    expect($capacity())->toBe(0);
    $sync->desiredConfigForWorkstation($id);
    expect($capacity())->toBe(1);
});

test('один снимок пула на расчёт и пустой опрос без повторного чтения, отзыв действует сразу', function (): void {
    new DownloadFixtures($this->wire);
    $one = provisionAppliedWorkstation('ws-one', 'one');
    provisionAppliedWorkstation('ws-two', 'two');
    $sync = app(WorkstationSyncService::class);
    $capacity = fn () => BrowserProfileCapacity::forRoute(app(BrowseHubTaskReadRepository::class), $sync, 'default', 'eis-download', false);
    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'from "pxm_route_profiles" where "tenant_key" = ? and "id"')) {
            $reads++;
        }
    });
    expect($capacity()->profiles)->toBe(2)->and($reads)->toBe(1);
    $reads = 0;
    $poll = fn () => $this->withToken($one['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'one', 'route_profile_key' => 'eis-download',
    ]);
    $poll()->assertNoContent();
    expect($reads)->toBe(1);

    $disable = new SetRouteEnabledCommand(new Uuid($one['route_id']), TenantKey::system(), false,
        new CatalogMutationActor(new ActorRef('worker', 'fixture-caller'), 'disable route', 1, 'disable-'.Str::uuid()));
    $commands = app(CatalogCommands::class);
    $commands->setRouteEnabled($disable);
    $commands->setRouteEnabled($disable);
    expect($capacity()->profiles)->toBe(1);
    $poll()->assertStatus(409);
    expect(DB::table('pxm_audit_events')->where('event_kind', 'read')->count())->toBe(0)
        ->and(DB::table('pxm_audit_events as a')
            ->join('pxm_catalog_command_receipts as r', function ($join): void {
                $join->on('a.tenant_key', '=', 'r.tenant_key')->on('a.id', '=', 'r.audit_event_id');
            })->where('a.event_kind', 'mutation')->where('a.entity_id', $one['route_id'])
            ->where('a.revision', 2)->count())->toBe(1);
});

test('RPC получает реальную аренду и сохраняет ограничение на одну задачу на профиль', function (): void {
    $fixtures = new DownloadFixtures($this->wire);
    $station = provisionAppliedWorkstation('ws-rpc-download', 'pxm-rpc', namespace: $fixtures->network->code);
    [, $work] = $fixtures->running();
    $task = seedPendingDesktopTask($fixtures, $work);
    config()->set('browsehub.centrifugo.proxy_token', 'test-control-proxy');
    config()->set('services.desktop_centrifugo.proxy_token', 'test-control-proxy');
    app()->forgetInstance(BrowseHubOptions::class);

    $request = [
        'user' => $station['workstation_id'],
        'method' => 'desktop:next',
        'data' => [
            'profile_name' => $station['profile_name'],
            'route_profile_key' => 'eis-download',
            'lease_seconds' => 180,
        ],
    ];
    $headers = [
        'X-Desktop-Control-Proxy' => 'test-control-proxy',
        'Authorization' => 'Bearer '.$station['token'],
    ];
    $path = '/api/desktop/v1/centrifugo/rpc';
    $sync = app(WorkstationSyncService::class);
    $sync->setProfilesDesiredRunning($station['workstation_id'], false);
    $this->postJson($path, $request, $headers)->assertOk()->assertJsonPath('result.data.status', 204);
    $this->postJson('/api/browsehub/v1/tasks/next', [
        'profile_name' => $station['profile_name'], 'route_pool_key' => 'eis-download',
    ], $headers)->assertNoContent();
    $this->postJson('/api/desktop/v1/downloads/next', $request['data'], $headers)->assertNoContent();
    expect(DB::table(SchemaTables::table('tasks'))->where('id', $task)->value('attempts'))->toBe(0);
    $sync->setProfilesDesiredRunning($station['workstation_id'], true);
    $this->postJson($path, $request, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.task.id', $task)
        ->assertJsonPath('result.data.body.task.lease_attempt', 1);
    $this->postJson($path, $request, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 204)
        ->assertJsonPath('result.data.body', null);
});

test('постановка и повтор задачи будят только станции её пула', function (): void {
    $fixtures = new DownloadFixtures($this->wire);
    $station = provisionAppliedWorkstation('ws-push-ready', 'pxm-push', namespace: $fixtures->network->code);
    $other = provisionAppliedWorkstation('ws-push-other', 'pxm-other', 'other-pool', 'other-pool', namespace: $fixtures->network->code);
    [, $work] = $fixtures->running();
    config()->set('browsehub.centrifugo.push_enabled', true);
    app()->forgetInstance(BrowseHubOptions::class);

    $channel = 'desktop:#'.$station['workstation_id'];
    $otherChannel = 'desktop:#'.$other['workstation_id'];
    $outboxTable = SchemaTables::table('control_outbox');
    $ready = DB::table($outboxTable)->where('method', 'broadcast')->whereRaw("payload->'channels' @> ?::jsonb", [json_encode([$channel], JSON_THROW_ON_ERROR)]);
    $outside = DB::table($outboxTable)->where('method', 'broadcast')->whereRaw("payload->'channels' @> ?::jsonb", [json_encode([$otherChannel], JSON_THROW_ON_ERROR)]);
    try {
        $task = seedPendingDesktopTask($fixtures, $work);
        expect(seedPendingDesktopTask($fixtures, $work))->toBe($task)
            ->and($ready->count())->toBe(1)
            ->and($outside->count())->toBe(0);

        $this->withToken($station['token'])->postJson('/api/desktop/v1/downloads/next', [
            'profile_name' => $station['profile_name'], 'route_profile_key' => 'eis-download',
        ])->assertOk()->assertJsonPath('task.id', $task);
        $this->withToken($station['token'])->postJson("/api/desktop/v1/downloads/{$task}/fail", [
            'profile_name' => $station['profile_name'], 'lease_attempt' => 1, 'error_code' => 'temporary', 'retryable' => true,
        ])->assertOk()->assertJsonPath('status', 'pending');
        expect($ready->count())->toBe(2)->and($outside->count())->toBe(0);
    } finally {
        $ready->delete();
        $outside->delete();
    }
});

test('загрузка двух подписанных частей в изолированный Silo фиксируется только после проверки файла', function (): void {
    $disk = MultipartFixture::install();

    $fixtures = new DownloadFixtures($this->wire);
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $station = provisionAppliedWorkstation('ws-s3-direct', 'pxm-s3-direct', namespace: $fixtures->network->code);
    [, $work] = $fixtures->running();
    $task = seedPendingDesktopTask($fixtures, $work);
    $headers = ['Authorization' => 'Bearer '.$station['token']];
    $this->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $station['profile_name'], 'route_profile_key' => 'eis-download',
    ], $headers)->assertOk()->assertJsonPath('task.id', $task)->assertJsonPath('task.max_bytes', 268435456);

    $first = "%PDF-1.4\n".str_repeat('X', app(MultipartOptions::class)->partSizeBytes - 9);
    $second = "\n%%EOF\n";
    $body = [
        'profile_name' => $station['profile_name'],
        'lease_attempt' => 1,
        'size_bytes' => strlen($first) + strlen($second),
        'sha256' => hash('sha256', $first.$second),
        'part_sha256' => [base64_encode(hash('sha256', $first, true)), base64_encode(hash('sha256', $second, true))],
        'transfer_mode' => 'mv3_loopback',
        'filename' => 'fixture.pdf',
    ];
    $path = "/api/desktop/v1/downloads/{$task}/multipart";
    $tasksTable = SchemaTables::table('tasks');
    try {
        $expired = $this->postJson($path.'/start', $body, $headers)->assertOk()->json();
        DB::update("UPDATE {$tasksTable} SET multipart_upload = jsonb_set(multipart_upload, '{expires_at}', to_jsonb(1)) WHERE id = ?", [$task]);
        $session = $this->postJson($path.'/start', $body, $headers)->assertOk()->json();
        expect($session['session_id'])->not->toBe($expired['session_id']);
        $this->postJson($path.'/complete', ['session_id' => $expired['session_id'], 'profile_name' => $station['profile_name'], 'lease_attempt' => 1], $headers)
            ->assertNotFound()->assertJsonPath('code', 'multipart_not_found');
        $this->postJson($path.'/start', $body, $headers)->assertOk()->assertJsonPath('session_id', $session['session_id']);
        $this->postJson($path.'/start', ['sha256' => str_repeat('0', 64)] + $body, $headers)->assertConflict();
        $complete = ['session_id' => $session['session_id'], 'profile_name' => $station['profile_name'], 'lease_attempt' => 1];
        $this->postJson($path.'/complete', $complete, $headers)->assertUnprocessable()
            ->assertJsonPath('code', 'multipart_incomplete');
        $this->postJson($path.'/complete', ['lease_attempt' => 2] + $complete, $headers)->assertConflict();

        $http = new Client(['allow_redirects' => false, 'http_errors' => false, 'timeout' => 15]);
        $lastPart = $session['parts'][1];
        expect(parse_url($lastPart['url'], PHP_URL_HOST))->toBe('object-storage')
            ->and($lastPart['headers']['x-amz-content-sha256'])->toBe('UNSIGNED-PAYLOAD');
        $rejected = $http->request('PUT', $lastPart['url'], ['headers' => $lastPart['headers'], 'body' => str_repeat('Y', strlen($second))]);
        expect($rejected->getStatusCode())->toBeGreaterThanOrEqual(400);
        foreach ([$first, $second] as $idx => $chunk) {
            $part = $session['parts'][$idx];
            expect(parse_url($part['url'], PHP_URL_HOST))->toBe('object-storage');
            $put = $http->request('PUT', $part['url'], ['headers' => $part['headers'], 'body' => $chunk]);
            expect($put->getStatusCode())->toBe(200, (string) $put->getBody());
        }

        $response = $this->postJson($path.'/complete', $complete, $headers);
        expect($response->status())->toBe(200, (string) $response->getContent());
        $receipt = $response
            ->assertJsonPath('sha256', $body['sha256'])
            ->assertJsonPath('size_bytes', $body['size_bytes'])->json();
        $this->postJson($path.'/complete', $complete, $headers)->assertOk()->assertExactJson($receipt);
        $key = DB::table('prc_document_blobs')->where('id', $receipt['blob_id'])->value('object_key');
        expect($disk->size($key))->toBe($body['size_bytes'])
            ->and($disk->allFiles('desktop-multipart'))->toBe([]);
    } finally {
        MultipartFixture::cleanup($disk, $task);
    }
});

test('полный цикл claim -> heartbeat -> бинарный upload > 1 MiB (обход EnforceJsonDepthMiddleware) -> 1 S3 PUT -> preCataloguedBlob -> consumed', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-dl-1', 'pxm-dl1', namespace: $f->network->code);
    // The fixture uses its own random namespace. Only two of the source's hosts belong to it.
    config()->set('platforms.'.$f->network->code.'.documents_allowed_hosts', ['zakupki.gov.ru', 'filestore.zakupki.gov.ru']);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    // Переводим work в deferred (WaitingRemoteJob), как делает DownloadHandler при эскалации.
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );
    expect(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('deferred');

    // Неавторизованный запрос отклоняется 401.
    $this->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertUnauthorized();

    // 1. Claim задачи (200) + второй claim на том же профиле возвращает 204 (1 активный lease на профиль).
    $claimResp = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
        'lease_seconds' => 180,
    ]);
    $claimResp->assertOk()
        ->assertJsonPath('task.id', $taskId)
        ->assertJsonPath('task.document_id', $f->document->id)
        ->assertJsonPath('task.lease_attempt', 1)
        ->assertJsonPath('task.preferred_tier', 'mv3_loopback')
        ->assertJsonPath('task.expected_filename', 'Смета_01.pdf');
    $leaseAttempt = (int) $claimResp->json('task.lease_attempt');
    expect($claimResp->headers->get('Cache-Control'))->toContain('no-store')
        ->and($claimResp->json('task.allowed_redirect_hosts'))->toContain('zakupki.gov.ru', 'filestore.zakupki.gov.ru')
        ->not->toContain('storage.zakupki.gov.ru');

    $card = app(AgeltoBrowseHubTasks::class)->enqueueTextTaskForWork(
        workId: DB::transaction(fn () => ExecutionFixtures::detailWork())->value, platformCode: $f->network->code,
        sourceUrl: 'https://zakupki.gov.ru/epz/order/notice/ea20/view/common-info.html?regNumber=0123456789012345678',
        refererUrl: null, expectedFilename: 'card.html', routeProfileKey: 'eis-download', maxBytes: 1048576,
        taskKind: AgeltoBrowseHubTasks::KIND_DETAIL_PART,
    );
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertNoContent();

    // 2. Heartbeat продлевает lease и обновляет bytes_transferred.
    $tasksTable = SchemaTables::table('tasks');
    $initialLeaseUntil = DB::table($tasksTable)->where('id', $taskId)->value('lease_until');
    $hbResp = $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => $leaseAttempt,
        'bytes_transferred' => 524288,
        'lease_seconds' => 300,
    ]);
    $hbResp->assertOk()->assertJsonPath('task_id', $taskId);
    expect($hbResp->headers->get('Cache-Control'))->toContain('no-store');
    $taskRowAfterHb = DB::table($tasksTable)->where('id', $taskId)->first();
    expect($taskRowAfterHb->bytes_transferred)->toBe(524288)
        ->and($taskRowAfterHb->last_heartbeat_at)->not->toBeNull()
        ->and((string) $taskRowAfterHb->lease_until)->not->toBe((string) $initialLeaseUntil);

    // 3. Потоковый бинарный upload > 1 MiB (не-JSON бинарные байты; не падает в EnforceJsonDepthMiddleware).
    $binaryPayload = "%PDF-1.4\n".random_bytes(1_200_000)."\n%%EOF\n";
    $sha256 = hash('sha256', $binaryPayload);
    $encodedFilename = base64_encode('../../Локальная_Смета.pdf');

    $uploadResp = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($binaryPayload),
            'HTTP_X_CONTENT_SHA256' => $sha256,
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $leaseAttempt,
            'HTTP_X_FILENAME_BASE64' => $encodedFilename,
            'HTTP_X_HTTP_CONTENT_TYPE' => 'application/pdf',
        ],
        content: $binaryPayload,
    );

    $uploadResp->assertOk()
        ->assertJsonPath('task_id', $taskId)
        ->assertJsonPath('size_bytes', strlen($binaryPayload))
        ->assertJsonPath('sha256', $sha256)
        ->assertJsonPath('detected_extension', 'pdf');
    expect($uploadResp->headers->get('Cache-Control'))->toContain('no-store');

    $blobId = $uploadResp->json('blob_id');
    expect(Str::isUuid((string) $blobId))->toBeTrue();

    // Проверяем: ровно 1 объект в S3, ровно 1 prc_document_blobs, work разбужен в ready + feeder_wake в outbox.
    expect($s3PutCalls)->toBe(1);
    $s3Files = Storage::disk('s3')->allFiles();
    expect($s3Files)->toHaveCount(1);
    $blobObjectKey = $s3Files[0];
    $blobFileInode = stat(Storage::disk('s3')->path($blobObjectKey))['ino'];
    expect(Storage::disk('s3')->get($blobObjectKey))->toBe($binaryPayload)
        ->and(DB::table('prc_storage_reservations')->count())->toBe(1)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1)
        ->and(DB::table($tasksTable)->where('id', $taskId)->value('status'))->toBe('uploaded')
        ->and(DB::table($tasksTable)->where('id', $taskId)->value('artifact_filename'))->toBe('Локальная_Смета.pdf')
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('ready')
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('due_at'))->toBeNull()
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->exists())->toBeTrue();

    // GC не должен считать загруженный блоб неиспользуемым до финализации.
    expect(app(ArtifactGcRepository::class)->unreferencedBatch(0, 25))->toBe([]);

    // 4. Пробуждённый DownloadHandler потребляет preCataloguedBlob БЕЗ повторного S3 PUT.
    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext(
        $lease2,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => Mockery::mock(PlatformOutbound::class),
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $ctx2);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class);
    /** @var StageSucceeded $outcome */
    $result = $outcome->result;
    expect($result)->toBeInstanceOf(DownloadResult::class)
        ->and($result->preCataloguedBlob)->not->toBeNull()
        ->and($result->preCataloguedBlob?->id->value)->toBe($blobId)
        ->and($result->metadata->filename)->toBe('Локальная_Смета.pdf')
        ->and($result->metadata->detectedExtension)->toBe('pdf');

    // Finalizer публикует версию документа и переводит задачу в consumed без второго S3 PUT.
    app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome);

    expect($s3PutCalls)->toBe(1)
        ->and(Storage::disk('s3')->allFiles())->toBe([$blobObjectKey])
        ->and(stat(Storage::disk('s3')->path($blobObjectKey))['ino'])->toBe($blobFileInode)
        ->and(DB::table('prc_storage_reservations')->count())->toBe(1)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1)
        ->and(DB::table($tasksTable)->where('id', $taskId)->value('status'))->toBe('consumed')
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->value('blob_id'))->toBe($blobId);
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'], 'route_profile_key' => 'eis-download',
    ])->assertOk()->assertJsonPath('task.id', $card->id);
});

test('отклоняет пропущенный профиль/attempt (422), чужую станцию/профиль (403), просроченную и перехваченную аренду (409)', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws1 = provisionAppliedWorkstation('ws-owner-1', 'pxm-own1', namespace: $f->network->code);
    $ws2 = provisionAppliedWorkstation('ws-other-2', 'pxm-oth2', namespace: $f->network->code);
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);

    // Пока задача pending (не leased) -> heartbeat / upload / fail возвращают 409.
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(409);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws1['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(409);

    // Станция 1 забирает задачу (lease_attempt = 1).
    $claim1 = $this->withToken($ws1['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws1['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    expect($claim1->json('task.lease_attempt'))->toBe(1);

    // Пропущенный profile_name или lease_attempt -> 422 на heartbeat, upload и fail.
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'lease_attempt' => 1,
    ])->assertStatus(422);
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
    ])->assertStatus(422);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(422)->assertJsonPath('code', 'invalid_profile_name');

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws1['profile_name'],
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(422)->assertJsonPath('code', 'invalid_lease_attempt');

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
        'lease_attempt' => 1,
    ])->assertStatus(422);
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
        'profile_name' => $ws1['profile_name'],
    ])->assertStatus(422);

    // Чужая станция 2 получает 403 на heartbeat, upload и fail.
    $this->withToken($ws2['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws2['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(403);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws2['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws2['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(403);

    $this->withToken($ws2['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
        'profile_name' => $ws2['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(403);

    // Неправильный профиль на той же станции тоже получает 403 на heartbeat, upload и fail.
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => 'other-profile',
        'lease_attempt' => 1,
    ])->assertStatus(403);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => 'other-profile',
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(403);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
        'profile_name' => 'other-profile',
        'lease_attempt' => 1,
    ])->assertStatus(403);

    // Просрочиваем аренду станции 1 в БД -> 409 на heartbeat, upload и fail.
    DB::update('UPDATE '.SchemaTables::table('tasks').' SET lease_until = clock_timestamp() - make_interval(secs => ?) WHERE id = ?', [
        app(TasksOptions::class)->leaseGraceSeconds + 5, $taskId,
    ]);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(409);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws1['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(409);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'browser_timeout',
        'retryable' => true,
        'profile_name' => $ws1['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(409);

    // Та же станция и тот же профиль перехватывают истёкшую аренду (attempts = 2);
    // старый lease_attempt=1 на той же станции+профиле получает 409!
    $reclaimSame = $this->withToken($ws1['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws1['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    expect($reclaimSame->json('task.lease_attempt'))->toBe(2);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(409);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen('%PDF-1.4 test'),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws1['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => '1',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(409);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'stale_lease',
        'retryable' => false,
        'profile_name' => $ws1['profile_name'],
        'lease_attempt' => 1,
    ])->assertStatus(409);

    // Снова просрочиваем аренду -> станция 2 перехватывает; attempts становится 3.
    DB::update('UPDATE '.SchemaTables::table('tasks').' SET lease_until = clock_timestamp() - make_interval(secs => ?) WHERE id = ?', [
        app(TasksOptions::class)->leaseGraceSeconds + 5, $taskId,
    ]);
    $this->withToken($ws2['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws2['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk()->assertJsonPath('task.id', $taskId)->assertJsonPath('task.lease_attempt', 3);

    $reclaimed = DB::table(SchemaTables::table('tasks'))->where('id', $taskId)->first();
    expect($reclaimed->attempts)->toBe(3)
        ->and($reclaimed->assigned_workstation_id)->toBe($ws2['workstation_id'])
        ->and($reclaimed->assigned_profile_name)->toBe($ws2['profile_name']);
});

test('отклоняет превышение max_bytes (413), пустое тело, несовпадение SHA-256 и Anubis/HTML payload (422)', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-guard-1', 'pxm-grd1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work, maxBytes: 1024);

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $attempt = (string) $claim->json('task.lease_attempt');

    // 1. Превышение max_bytes по Content-Length -> 413.
    $oversized = "%PDF-1.4\n".str_repeat('A', 2048);
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($oversized),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $oversized),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $oversized,
    )->assertStatus(413)->assertJsonPath('code', 'payload_too_large');

    // 2. Без Content-Length BrowseHub отклоняет запрос до чтения тела.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $oversized),
            'HTTP_X_TRANSFER_MODE' => 'chrome_downloads',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $oversized,
    )->assertStatus(411)->assertJsonPath('code', 'length_required');

    // 3. Пустое тело (0 байт) -> 422.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => '0',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', ''),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: '',
    )->assertStatus(422)->assertJsonPath('code', 'upstream_empty_body');

    // 4. Несовпадение SHA-256 -> 422.
    $validBytes = "%PDF-1.4\nok\n%%EOF\n";
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($validBytes),
            'HTTP_X_CONTENT_SHA256' => str_repeat('0', 64),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $validBytes,
    )->assertStatus(422)->assertJsonPath('code', 'sha256_mismatch');

    // 5. Anubis HTML / error HTML -> 422.
    $anubisHtml = '<html><body><script id="anubis_challenge" src="/.within.website/x/cmd/anubis/static/main.js"></script></body></html>';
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
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $anubisHtml,
    )->assertStatus(422)->assertJsonPath('code', 'challenge_or_html_payload');

    expect(Storage::disk('s3')->allFiles())->toBe([])
        ->and(DB::table('prc_document_blobs')->count())->toBe(0);
});

test('fail с retryable=true переводит обратно в pending до 3 попыток, а затем failed и будит work', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-fail-1', 'pxm-fl1', namespace: $f->network->code);
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);

    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    // Попытка 1 -> retryable fail возвращает в pending, work остаётся deferred.
    $c1 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'browser_timeout',
        'detail' => 'slow channel',
        'retryable' => true,
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => $c1->json('task.lease_attempt'),
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'pending', 'attempts' => 1]);
    expect(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('deferred');

    // Попытка 2 -> retryable fail возвращает в pending.
    $c2 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => $c2->json('task.lease_attempt'),
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'pending', 'attempts' => 2]);

    // Попытка 3 (attempts == 3) -> даже с retryable=true переходит в failed и будит work.
    $c3 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'anubis_blocked',
        'detail' => 'challenge unresolved',
        'retryable' => true,
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => $c3->json('task.lease_attempt'),
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'failed', 'attempts' => 3]);

    expect(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('ready')
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->exists())->toBeTrue();

    // Пробуждённый DownloadHandler фиксирует StageBlocked(PolicyReview).
    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext(
        $lease2,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $outcome = $f->handler()->execute($input, $ctx2);
    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::PolicyReview);
});

test('next отклоняет профиль не в статусе applied/proxy с кодом 409', function (): void {
    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-unready-1');
    $sync->bindProfile($ws['workstation_id'], 'pxm-pend1', null);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'pxm-pend1',
        'route_profile_key' => 'eis-download',
    ])->assertStatus(409);
});

test('nginx и PHP конфигурации разрешают >= 256 MiB на /upload и сохраняют лимит 2m для остальных desktop JSON роутов', function (): void {
    $hostNginx = file_get_contents(base_path('docker/host/nginx/agelto.conf'));
    $appNginx = file_get_contents(base_path('docker/nginx/default.conf'));
    $dockerfile = file_get_contents(base_path('docker/php/Dockerfile'));

    expect($hostNginx)->toBeString()
        ->and($appNginx)->toBeString()
        ->and($dockerfile)->toBeString();

    $parseMb = static function (string $value): int {
        if (preg_match('/^(\d+)\s*([mMgG])$/', trim($value), $m) !== 1) {
            throw new RuntimeException("Unexpected size literal: {$value}");
        }

        return strtolower($m[2]) === 'g' ? ((int) $m[1]) * 1024 : (int) $m[1];
    };

    // Host nginx: внешний /api/desktop/v1/ держит 2m, вложенный /upload разрешает >= 256 MiB без буферизации.
    expect($hostNginx)->toContain('location ^~ /api/desktop/v1/ {')
        ->and($hostNginx)->toContain('client_max_body_size 2m;')
        ->and($hostNginx)->toContain('location ~ ^/api/desktop/v1/downloads/[^/]+/upload$ {')
        ->and($hostNginx)->toContain('proxy_request_buffering off;');
    preg_match('/location ~ \^\/api\/desktop\/v1\/downloads\/\[\^\/\]\+\/upload\$ \{[^}]*client_max_body_size\s+([^;\s]+);/s', (string) $hostNginx, $hostUploadMatch);
    expect($hostUploadMatch[1] ?? null)->not->toBeNull()
        ->and($parseMb((string) $hostUploadMatch[1]))->toBeGreaterThanOrEqual(256);

    // App nginx: внешний /api/desktop/v1/ держит 2m, вложенный /upload разрешает >= 256 MiB без fastcgi буферизации.
    expect($appNginx)->toContain('location ^~ /api/desktop/v1/ {')
        ->and($appNginx)->toContain('client_max_body_size 2m;')
        ->and($appNginx)->toContain('location ~ ^/api/desktop/v1/downloads/[^/]+/upload$ {')
        ->and($appNginx)->toContain('fastcgi_request_buffering off;');
    preg_match('/location ~ \^\/api\/desktop\/v1\/downloads\/\[\^\/\]\+\/upload\$ \{[^}]*client_max_body_size\s+([^;\s]+);/s', (string) $appNginx, $appUploadMatch);
    expect($appUploadMatch[1] ?? null)->not->toBeNull()
        ->and($parseMb((string) $appUploadMatch[1]))->toBeGreaterThanOrEqual(256);

    // PHP Dockerfile: PHP_UPLOAD_MAX_FILE_SIZE и PHP_POST_MAX_SIZE >= 256M.
    preg_match('/PHP_UPLOAD_MAX_FILE_SIZE=([0-9]+[mMgG])/', (string) $dockerfile, $uploadMaxMatch);
    preg_match('/PHP_POST_MAX_SIZE=([0-9]+[mMgG])/', (string) $dockerfile, $postMaxMatch);
    expect($uploadMaxMatch[1] ?? null)->not->toBeNull()
        ->and($postMaxMatch[1] ?? null)->not->toBeNull()
        ->and($parseMb((string) $uploadMaxMatch[1]))->toBeGreaterThanOrEqual(256)
        ->and($parseMb((string) $postMaxMatch[1]))->toBeGreaterThanOrEqual(256);
});

test('станция пула A не может забрать задачу пула B (проверка членства маршрута в route_profile_key)', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work, routeProfileKey: 'pool-b');

    // Станция настроена на pool-a и привязана к маршруту в pool-a.
    $wsPoolA = provisionAppliedWorkstation('ws-pool-a', 'pxm-pa1', wsRouteProfileKey: 'pool-a', memberPoolKey: 'pool-a', namespace: $f->network->code);
    $this->withToken($wsPoolA['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $wsPoolA['profile_name'],
        'route_profile_key' => 'pool-b',
    ])->assertStatus(409);

    // Станция с NULL route_profile_key, но профилем из pool-a, также не может забрать задачу pool-b.
    $wsManualA = provisionAppliedWorkstation('ws-manual-a', 'pxm-ma1', wsRouteProfileKey: null, memberPoolKey: 'pool-a', namespace: $f->network->code);
    $this->withToken($wsManualA['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $wsManualA['profile_name'],
        'route_profile_key' => 'pool-b',
    ])->assertStatus(409);

    // Задача pool-b осталась pending и забирается станцией из pool-b.
    expect(DB::table(SchemaTables::table('tasks'))->where('id', $taskId)->value('status'))->toBe('pending');
    $wsPoolB = provisionAppliedWorkstation('ws-pool-b', 'pxm-pb1', wsRouteProfileKey: 'pool-b', memberPoolKey: 'pool-b', namespace: $f->network->code);
    $this->withToken($wsPoolB['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $wsPoolB['profile_name'],
        'route_profile_key' => 'pool-b',
    ])->assertOk()->assertJsonPath('task.id', $taskId);
});

test('перекрывающийся upload сериализуется в PostgreSQL до S3 PUT и даёт ровно 1 S3 PUT', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-lock-1', 'pxm-lck1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);

    // Отдельное соединение должно видеть committed claim во время PUT.
    while (DB::transactionLevel() > 0) {
        DB::commit();
    }
    config(['database.connections.upload_peer' => config('database.connections.pgsql')]);
    $peer = new UploadLockGuard(DB::connection('upload_peer'), app(LocksOptions::class));

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $attempt = (string) $claim->json('task.lease_attempt');

    $binaryPayload = "%PDF-1.4\n".str_repeat('X', 2048)."\n%%EOF\n";
    $sha256 = hash('sha256', $binaryPayload);

    $s3PutCalls = 0;
    $peerSawLockHeldDuringPut = false;
    instrumentFakeS3PutCounter($s3PutCalls, function () use ($peer, $taskId, &$peerSawLockHeldDuringPut): void {
        $other = $peer->acquire($taskId);
        $peerSawLockHeldDuringPut = $other === null;
        if ($other !== null) {
            $peer->releaseClaim($other);
        }
    });

    $claimByPeer = $peer->acquire($taskId, $ws['workstation_id'], $ws['profile_name'], (int) $attempt);
    expect($claimByPeer)->not->toBeNull();
    try {
        // 1. Атомарный владелец bh_task_upload_locks уже назначен на другом соединении.
        $upperTaskId = strtoupper($taskId);
        $mixedCaseTaskId = substr($upperTaskId, 0, 8).substr($taskId, 8);

        $this->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$mixedCaseTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($binaryPayload),
                'HTTP_X_CONTENT_SHA256' => $sha256,
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
            ],
            content: $binaryPayload,
        )->assertStatus(409)->assertJsonPath('code', 'upload_in_progress');
        expect($s3PutCalls)->toBe(0);

        expect($peer->isOwnedBy($claimByPeer))->toBeTrue()
            ->and($peer->releaseClaim($claimByPeer))->toBeTrue();

        // 2. Пока победитель пишет в S3, конкурент не может получить владение.
        $this->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$upperTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($binaryPayload),
                'HTTP_X_CONTENT_SHA256' => $sha256,
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
            ],
            content: $binaryPayload,
        )->assertOk();
        expect($peerSawLockHeldDuringPut)->toBeTrue()
            ->and($s3PutCalls)->toBe(1);

        // 3. Повторный retry (в смешанном регистре UUID) после завершения -> 409 без дополнительного S3 PUT.
        $this->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$mixedCaseTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($binaryPayload),
                'HTTP_X_CONTENT_SHA256' => $sha256,
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
            ],
            content: $binaryPayload,
        )->assertStatus(409);
        expect($s3PutCalls)->toBe(1);

        // 4. DownloadHandler + WorkFinalizer потребляют блоб без второго S3 PUT.
        $lease2 = FinalizeFixtures::rerun($work);
        $ctx2 = new ExecutionContext(
            $lease2,
            app(WorkStoreRepository::class),
            app(ProcessClock::class),
            Duration::seconds(300),
            Duration::seconds(420),
            Duration::seconds(15),
            Duration::seconds(15),
            Duration::seconds(30),
        );
        $handler = app()->makeWith(DownloadHandler::class, [
            'access' => $f->access,
            'outbound' => Mockery::mock(PlatformOutbound::class),
            'policy' => app(DownloadPolicy::class),
        ]);
        $outcome = $handler->execute($input, $ctx2);
        app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome);

        expect($s3PutCalls)->toBe(1);
    } finally {
        $peer->releaseClaim($claimByPeer);
        DB::purge('upload_peer');
    }
});

test('несовпадение хеша/размера в DownloadHandler переводит задачу в failed, освобождает отклонённый блоб для GC и запускает ограниченный recovery retry до успеха или исчерпания', function (): void {
    $expectedPayload = "%PDF-1.4\nexpected-valid-payload\n%%EOF\n";
    $expectedHash = new ContentHash(hash('sha256', $expectedPayload));
    $f = new DownloadFixtures($this->wire, expectedHash: $expectedHash);
    $ws = provisionAppliedWorkstation('ws-mismatch-1', 'pxm-mm1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();

    $actualBytes = "%PDF-1.4\nactual-wrong-content\n%%EOF\n";
    $uploadResp = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($actualBytes),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $actualBytes),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claim->json('task.lease_attempt'),
        ],
        content: $actualBytes,
    )->assertOk();
    $rejectedBlobId = $uploadResp->json('blob_id');

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext(
        $lease2,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => Mockery::mock(PlatformOutbound::class),
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $ctx2);

    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob);
    $finalizedRetry = app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome);
    expect($finalizedRetry->state)->toBe(WorkState::Deferred);

    $tasksTable = SchemaTables::table('tasks');
    $taskRow = DB::table($tasksTable)->where('id', $taskId)->first();
    expect($taskRow->status)->toBe('failed')
        ->and($taskRow->artifact_ref)->toBeNull()
        ->and($taskRow->artifact_sha256)->toBeNull()
        ->and($taskRow->artifact_size_bytes)->toBeNull()
        ->and($taskRow->error_code)->toBe('expected_digest_or_size_mismatch')
        ->and(DB::table('prc_browsehub_task_links')->where('task_id', $taskId)->value('uploaded_blob_id'))->toBeNull();

    // Отклонённый блоб становится GC-кандидатом и полностью удаляется из S3 и prc_document_blobs.
    DB::update("UPDATE prc_document_blobs SET verified_at = clock_timestamp() - interval '1 hour' WHERE id = ?", [$rejectedBlobId]);
    $gcRepo = app(ArtifactGcRepository::class);
    $candidates = $gcRepo->unreferencedBatch(900, 25);
    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->blob->id->value)->toBe($rejectedBlobId);

    $mark = $gcRepo->markDeletion($candidates[0]->blob, 900);
    expect($mark)->not->toBeNull()
        ->and(app(ArtifactGarbageCollector::class)->deleteMarked($mark))->toBeTrue()
        ->and(DB::table('prc_document_blobs')->where('id', $rejectedBlobId)->exists())->toBeFalse()
        ->and(Storage::disk('s3')->allFiles())->toBe([]);

    // Автоматически создана свежая retry-задача; следующий запуск до upload видит её (pending) и НЕ зацикливается в blocked на старой failed-задаче!
    $retryTaskRow = DB::table($tasksTable.' as t')
        ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
        ->where('l.work_id', $work->value->value)
        ->where('t.status', 'pending')
        ->sole(['t.id']);
    $retryTaskId = (string) $retryTaskRow->id;
    expect($retryTaskId)->not->toBe($taskId);

    $lease3 = FinalizeFixtures::rerun($work);
    $ctx3 = new ExecutionContext(
        $lease3,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $pendingOutcome = $handler->execute($input, $ctx3);
    expect($pendingOutcome)->toBeInstanceOf(StageDeferred::class)
        ->and($pendingOutcome->reason)->toBe(DeferralReason::WaitingRemoteJob);
    app(WorkFinalizer::class)->finish($ctx3->lease(), $pendingOutcome);

    // Станция забирает retry-задачу, загружает корректный payload, а следующий execution завершает work!
    $claim2 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk()->assertJsonPath('task.id', $retryTaskId);

    $validUpload = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$retryTaskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($expectedPayload),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $expectedPayload),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claim2->json('task.lease_attempt'),
        ],
        content: $expectedPayload,
    )->assertOk();
    $validBlobId = $validUpload->json('blob_id');

    $lease4 = FinalizeFixtures::rerun($work);
    $ctx4 = new ExecutionContext(
        $lease4,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $successOutcome = $handler->execute($input, $ctx4);
    expect($successOutcome)->toBeInstanceOf(StageSucceeded::class);
    $completed = app(WorkFinalizer::class)->finish($ctx4->lease(), $successOutcome);
    expect($completed->state)->toBe(WorkState::Succeeded)
        ->and(DB::table($tasksTable)->where('id', $retryTaskId)->value('status'))->toBe('consumed')
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->value('blob_id'))->toBe($validBlobId);
});

test('исчерпание бюджета отклонённых загрузок переводит work в StageBlocked(PolicyReview) без создания бесконечных задач', function (): void {
    $expectedHash = new ContentHash(hash('sha256', '%PDF-1.4 expected-other-payload'));
    $f = new DownloadFixtures($this->wire, expectedHash: $expectedHash);
    $ws = provisionAppliedWorkstation('ws-exhaust-1', 'pxm-ex1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => Mockery::mock(PlatformOutbound::class),
        'policy' => app(DownloadPolicy::class),
    ]);

    $wrongPayload = "%PDF-1.4\nwrong-payload\n%%EOF\n";
    for ($attemptNum = 1; $attemptNum <= 3; $attemptNum++) {
        $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
            'profile_name' => $ws['profile_name'],
            'route_profile_key' => 'eis-download',
        ])->assertOk();
        $currentTaskId = (string) $claim->json('task.id');

        $this->call(
            method: 'POST',
            uri: "/api/desktop/v1/downloads/{$currentTaskId}/upload",
            server: [
                'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
                'CONTENT_TYPE' => 'application/octet-stream',
                'CONTENT_LENGTH' => (string) strlen($wrongPayload),
                'HTTP_X_CONTENT_SHA256' => hash('sha256', $wrongPayload),
                'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
                'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
                'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claim->json('task.lease_attempt'),
            ],
            content: $wrongPayload,
        )->assertOk();

        $lease = FinalizeFixtures::rerun($work);
        $ctx = new ExecutionContext(
            $lease,
            app(WorkStoreRepository::class),
            app(ProcessClock::class),
            Duration::seconds(300),
            Duration::seconds(420),
            Duration::seconds(15),
            Duration::seconds(15),
            Duration::seconds(30),
        );
        $outcome = $handler->execute($input, $ctx);
        $completion = app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);

        if ($attemptNum < 3) {
            expect($outcome)->toBeInstanceOf(StageDeferred::class)
                ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob)
                ->and($completion->state)->toBe(WorkState::Deferred);
        } else {
            expect($outcome)->toBeInstanceOf(StageBlocked::class)
                ->and($outcome->reason)->toBe(BlockedReason::PolicyReview)
                ->and($completion->state)->toBe(WorkState::Blocked);
        }
    }

    expect(DB::table('prc_browsehub_task_links')->where('work_id', $work->value->value)->count())->toBe(3)
        ->and(DB::table(SchemaTables::table('tasks').' as t')
            ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
            ->where('l.work_id', $work->value->value)
            ->where('t.status', 'failed')
            ->count())->toBe(3);
});

test('GC после удаления версии документа безопасно удаляет S3-объект и prc_document_blobs без ошибки FK 23503 от consumed задачи', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-gc-1', 'pxm-gc1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();

    $payload = "%PDF-1.4\nconsumed-gc-body\n%%EOF\n";
    $uploadResp = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($payload),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $payload),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claim->json('task.lease_attempt'),
        ],
        content: $payload,
    )->assertOk();
    $blobId = $uploadResp->json('blob_id');

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext(
        $lease2,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => Mockery::mock(PlatformOutbound::class),
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $ctx2);
    app(WorkFinalizer::class)->finish($ctx2->lease(), $outcome);

    $tasksTable = SchemaTables::table('tasks');
    expect(DB::table($tasksTable)->where('id', $taskId)->value('status'))->toBe('consumed');

    // Удаляем версию документа, чтобы блоб потерял единственную предметную ссылку.
    $versionIds = DB::table('prc_document_versions')
        ->where('document_id', $f->document->id)
        ->pluck('id')
        ->all();
    $prepareWorkIds = DB::table('prc_process_work')
        ->whereIn('document_version_id', $versionIds)
        ->pluck('id')
        ->all();
    if ($prepareWorkIds !== []) {
        DB::table('prc_process_transitions')->whereIn('work_id', $prepareWorkIds)->delete();
        DB::table('prc_process_run_work')->whereIn('work_id', $prepareWorkIds)->delete();
        DB::table('prc_process_work')->whereIn('id', $prepareWorkIds)->delete();
    }
    DB::table('prc_documents')->where('id', $f->document->id)->update(['current_version_id' => null]);
    DB::unprepared('ALTER TABLE prc_document_versions DISABLE TRIGGER prc_versions_immutable');
    try {
        DB::table('prc_document_versions')->where('document_id', $f->document->id)->delete();
    } finally {
        DB::unprepared('ALTER TABLE prc_document_versions ENABLE TRIGGER prc_versions_immutable');
    }

    DB::update("UPDATE prc_document_blobs SET verified_at = clock_timestamp() - interval '1 hour' WHERE id = ?", [$blobId]);
    $gcRepo = app(ArtifactGcRepository::class);
    $candidates = $gcRepo->unreferencedBatch(900, 25);
    expect($candidates)->toHaveCount(1)
        ->and($candidates[0]->blob->id->value)->toBe($blobId);

    $mark = $gcRepo->markDeletion($candidates[0]->blob, 900);
    expect($mark)->not->toBeNull()
        ->and(app(ArtifactGarbageCollector::class)->deleteMarked($mark))->toBeTrue()
        ->and(Storage::disk('s3')->allFiles())->toBe([])
        ->and(DB::table('prc_document_blobs')->where('id', $blobId)->exists())->toBeFalse()
        ->and(DB::table('prc_browsehub_task_links')->where('task_id', $taskId)->value('uploaded_blob_id'))->toBeNull();
});

test('enqueueDocumentForWork и escalateToBrowser идемпотентны при повторной/конкурентной постановке без unique-constraint ошибок', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $repo = app(AgeltoBrowseHubTasks::class);

    // 1. DownloadHandler::escalateToBrowser() (даже если конкурирующий вызов вставил задачу
    // во время outbound-запроса) использует конфликт-безопасный enqueueDocumentForWork без unique-constraint ошибок.
    $html = '<html><body><script id="anubis_challenge" src="/.within.website/x/cmd/anubis/static/main.js"></script></body></html>';
    $key = 'outbound/staged/'.LedgerFixtures::uuid()->value;
    Storage::disk('local')->put($key, $html);

    $preexistingId = null;
    $outbound = Mockery::mock(PlatformOutbound::class);
    $outbound->shouldReceive('execute')->once()->andReturnUsing(function () use ($repo, $work, $f, $key, $html, &$preexistingId) {
        $preexistingId = $repo->enqueueDocumentForWork(
            workId: $work->value,
            documentId: $f->document->id,
            sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=2',
            refererUrl: null,
            expectedFilename: 'test2.pdf',
            routeProfileKey: 'eis-download',
            maxBytes: 268435456,
        )->id;

        return new TransportSucceeded(new ResponseEnvelope(
            200,
            ['Content-Type' => ['text/html; charset=utf-8']],
            new BinaryBodyArtifact(new ArtifactRef('local', $key, ContentHash::of($html)), strlen($html)),
            strlen($html),
            strlen($html),
        ));
    });

    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => $outbound,
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $context);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob)
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $work->value->value)->count())->toBe(1)
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $work->value->value)->value('task_id'))->toBe($preexistingId);

    // 2. Повторный прямой вызов enqueueDocumentForWork возвращает ту же активную задачу без unique-constraint ошибки.
    $second = $repo->enqueueDocumentForWork(
        workId: $work->value,
        documentId: $f->document->id,
        sourceUrl: 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=1',
        refererUrl: null,
        expectedFilename: 'test.pdf',
        routeProfileKey: 'eis-download',
        maxBytes: 268435456,
    );

    expect($second->id)->toBe($preexistingId)
        ->and(DB::table('prc_browsehub_task_links')->where('work_id', $work->value->value)->count())->toBe(1);
});

test('запоздалый ACK от предыдущего маршрута пула A после rebinding на пул B не разрешает claim задачи из пула B', function (): void {
    $f = new DownloadFixtures($this->wire);
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work, routeProfileKey: 'pool-b');

    $commands = app(CatalogCommands::class);
    $makeActor = static fn (int $expectedRevision = 0): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'rebind delayed ack test',
        expectedRevision: $expectedRevision,
        idempotencyKey: 'rebind-ack-'.Str::uuid(),
    );

    $epA = Uuid::random();
    $routeA = Uuid::random();
    $epB = Uuid::random();
    $routeB = Uuid::random();

    $commands->upsertEndpoint(new UpsertEndpointCommand($epA, TenantKey::system(), ProxyProtocol::Http, '10.31.0.1', 8080, null, $makeActor()));
    $commands->upsertRoute(new UpsertRouteCommand($routeA, TenantKey::system(), 'rebind-route-a', RouteKind::Proxy, $epA, true, new EgressIdentity('egress-ra'), null, false, $makeActor()));
    $commands->upsertProfile(new UpsertRouteProfileCommand(Uuid::random(), TenantKey::system(), 'pool-a', [$routeA], 'uniform_random', $makeActor()));

    $commands->upsertEndpoint(new UpsertEndpointCommand($epB, TenantKey::system(), ProxyProtocol::Http, '10.31.0.2', 8080, null, $makeActor()));
    $commands->upsertRoute(new UpsertRouteCommand($routeB, TenantKey::system(), 'rebind-route-b', RouteKind::Proxy, $epB, true, new EgressIdentity('egress-rb'), null, false, $makeActor()));
    $commands->upsertProfile(new UpsertRouteProfileCommand(Uuid::random(), TenantKey::system(), 'pool-b', [$routeB], 'uniform_random', $makeActor()));

    $sync = app(WorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-rebind-1', null);
    $bindingA = $sync->bindProfile($ws['workstation_id'], 'pxm-reb1', $routeA->value, namespace: $f->network->code);
    $sync->recordAckBatch($ws['workstation_id'], [[
        'profile_name' => 'pxm-reb1',
        'desired_generation' => $bindingA['desired_generation'],
        'applied_generation' => $bindingA['desired_generation'],
        'apply_status' => 'applied',
    ]]);

    // Перепривязываем профиль к route B (pool-b); desired_generation становится b2:...
    $bindingB = $sync->bindProfile($ws['workstation_id'], 'pxm-reb1', $routeB->value, namespace: $f->network->code);
    expect($bindingB['desired_generation'])->not->toBe($bindingA['desired_generation']);

    // Станция присылает запоздалый ACK от старого route A (b1:...) со статусом applied.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'pxm-reb1',
        'applied_generation' => $bindingA['desired_generation'],
        'status' => 'applied',
    ])->assertOk();

    // applied_generation (b1:...) !== current_generation (b2:...) -> claim задачи из пула B отклонён 409!
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'pxm-reb1',
        'route_profile_key' => 'pool-b',
    ])->assertStatus(409);
    expect(DB::table(SchemaTables::table('tasks'))->where('id', $taskId)->value('status'))->toBe('pending');

    // После реального применения поколения route B (b2:...) claim из пула B проходит (200).
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'pxm-reb1',
        'applied_generation' => $bindingB['desired_generation'],
        'status' => 'applied',
    ])->assertOk();

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'pxm-reb1',
        'route_profile_key' => 'pool-b',
    ])->assertOk()->assertJsonPath('task.id', $taskId);
});

test('verifyBlobReference отличает повреждённые S3-объекты (oversized, truncated, bad SHA-256) от транзиентной ошибки хранения', function (string $corruption): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-corrupt-1', 'pxm-cr1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();

    $payload = "%PDF-1.4\n".str_repeat('Z', 128)."\n%%EOF\n";
    $uploadResp = $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($payload),
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $payload),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => (string) $claim->json('task.lease_attempt'),
        ],
        content: $payload,
    )->assertOk();

    $blobId = (string) $uploadResp->json('blob_id');
    $objectKey = (string) DB::table('prc_document_blobs')->where('id', $blobId)->value('object_key');

    if ($corruption === 'oversized') {
        Storage::disk('s3')->put($objectKey, $payload.'EXTRA_BYTES');
    } elseif ($corruption === 'truncated') {
        Storage::disk('s3')->put($objectKey, substr($payload, 0, 16));
    } elseif ($corruption === 'bad_sha256') {
        $tampered = substr_replace($payload, 'X', 15, 1);
        expect(strlen($tampered))->toBe(strlen($payload));
        Storage::disk('s3')->put($objectKey, $tampered);
    } elseif ($corruption === 'transient_missing') {
        Storage::disk('s3')->delete($objectKey);
    }

    $lease2 = FinalizeFixtures::rerun($work);
    $ctx2 = new ExecutionContext(
        $lease2,
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(300),
        Duration::seconds(420),
        Duration::seconds(15),
        Duration::seconds(15),
        Duration::seconds(30),
    );
    $handler = app()->makeWith(DownloadHandler::class, [
        'access' => $f->access,
        'outbound' => Mockery::mock(PlatformOutbound::class),
        'policy' => app(DownloadPolicy::class),
    ]);
    $outcome = $handler->execute($input, $ctx2);

    expect($outcome)->toBeInstanceOf(StageDeferred::class);
    $tasksTable = SchemaTables::table('tasks');
    $taskRow = DB::table($tasksTable)->where('id', $taskId)->first();
    $linkBlobId = DB::table('prc_browsehub_task_links')->where('task_id', $taskId)->value('uploaded_blob_id');

    if ($corruption === 'transient_missing') {
        expect($outcome->reason)->toBe(DeferralReason::StorageUnavailable)
            ->and($taskRow->status)->toBe('uploaded')
            ->and($taskRow->artifact_ref)->toBe($blobId)
            ->and($linkBlobId)->toBe($blobId);
    } else {
        expect($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob)
            ->and($taskRow->status)->toBe('failed')
            ->and($taskRow->error_code)->toBe('stored_blob_integrity_mismatch')
            ->and($taskRow->artifact_ref)->toBeNull()
            ->and($linkBlobId)->toBeNull()
            ->and(DB::table($tasksTable.' as t')
                ->join('prc_browsehub_task_links as l', 'l.task_id', '=', 't.id')
                ->where('l.work_id', $work->value->value)
                ->where('t.status', 'pending')
                ->exists())->toBeTrue();
    }
})->with([
    'oversized' => 'oversized',
    'truncated' => 'truncated',
    'bad_sha256' => 'bad_sha256',
    'transient_missing' => 'transient_missing',
]);

test('heartbeat и fail одинаково принимают lease_attempt как int 1 и как строку "1"', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-norm-1', 'pxm-nrm1', namespace: $f->network->code);
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);

    $claim1 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    expect($claim1->json('task.lease_attempt'))->toBe(1);

    // Строковые значения "1", "1024", "240" в heartbeat не сбрасываются в 0 и не вызывают ложный 409.
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => '1',
        'bytes_transferred' => '1024',
        'lease_seconds' => '240',
    ])->assertOk()->assertJsonPath('task_id', $taskId);

    expect(DB::table(SchemaTables::table('tasks'))->where('id', $taskId)->value('bytes_transferred'))->toBe(1024);

    // Целочисленное значение 1 в heartbeat также принимается.
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 1,
    ])->assertOk()->assertJsonPath('task_id', $taskId);

    // Строковое "1" в fail (retryable=true) переводит в pending с attempts=1 (не 409).
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'transient_network',
        'retryable' => true,
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => '1',
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'pending', 'attempts' => 1]);

    // Повторный claim -> attempts = 2; целочисленное 2 в fail (retryable=false) переводит в failed.
    $claim2 = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    expect($claim2->json('task.lease_attempt'))->toBe(2);

    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'fatal_error',
        'retryable' => false,
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 2,
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'failed', 'attempts' => 2]);
});

test('upload принимает нейтральные X-Transfer-Mode (session_broker, browser_fetch, browser_download) и отклоняет неизвестный режим', function (string $transferMode): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-tm-1', 'pxm-tm1', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentFakeS3PutCounter($s3PutCalls);

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);
    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    $claim = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $attempt = (string) $claim->json('task.lease_attempt');

    $payload = "%PDF-1.4\ntransfer-mode-{$transferMode}\n%%EOF\n";
    $sha256 = hash('sha256', $payload);

    // Недопустимый режим отклоняется с 422 invalid_transfer_mode.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($payload),
            'HTTP_X_CONTENT_SHA256' => $sha256,
            'HTTP_X_TRANSFER_MODE' => 'unsupported_mode',
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $payload,
    )->assertStatus(422)->assertJsonPath('code', 'invalid_transfer_mode');

    // Нейтральный режим принимается и записывается в transport_tier задачи.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'CONTENT_LENGTH' => (string) strlen($payload),
            'HTTP_X_CONTENT_SHA256' => $sha256,
            'HTTP_X_TRANSFER_MODE' => $transferMode,
            'HTTP_X_PROFILE_NAME' => $ws['profile_name'],
            'HTTP_X_DESKTOP_LEASE_ATTEMPT' => $attempt,
        ],
        content: $payload,
    )->assertOk()
        ->assertJsonPath('task_id', $taskId)
        ->assertJsonPath('sha256', $sha256);

    expect(DB::table(SchemaTables::table('tasks'))->where('id', $taskId)->value('transport_tier'))->toBe($transferMode)
        ->and($s3PutCalls)->toBe(1);
})->with([
    'session_broker' => 'session_broker',
    'browser_fetch' => 'browser_fetch',
    'browser_download' => 'browser_download',
]);
