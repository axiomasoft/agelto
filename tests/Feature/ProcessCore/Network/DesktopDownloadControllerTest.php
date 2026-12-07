<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Document\ArtifactGcRepository;
use App\Repositories\Procurement\Document\DesktopDownloadTaskRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\DownloadHandler;
use App\Services\Procurement\Document\DownloadPolicy;
use App\Services\Procurement\Platform\Contracts\PlatformOutbound;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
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
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaFixtures;

beforeEach(function (): void {
    PermitFixtures::clean();
    ProxymaFixtures::clean();
    DB::table('prc_desktop_download_tasks')->delete();
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $this->wire = new WireFixture;
});

afterEach(function (): void {
    $this->wire->stop();
    DB::table('prc_desktop_download_tasks')->delete();
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
    ProxymaFixtures::clean();
    PermitFixtures::clean();
});

/**
 * Создаёт активную рабочую станцию с привязанным и подтверждённым proxy-профилем.
 *
 * @return array{workstation_id: string, name: string, route_profile_key: ?string, token: string, profile_name: string}
 */
function provisionAppliedWorkstation(string $wsName, string $profileName): array
{
    $makeActor = static fn (): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'desktop download test',
        expectedRevision: 0,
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

    $sync = app(DesktopWorkstationSyncService::class);
    $ws = $sync->registerWorkstation($wsName);
    $binding = $sync->bindProfile($ws['workstation_id'], $profileName, $routeId->value);
    $sync->recordAck($ws['workstation_id'], $profileName, $binding['desired_generation'], 'applied');

    return [
        ...$ws,
        'profile_name' => $profileName,
    ];
}

function seedPendingDesktopTask(
    DownloadFixtures $fixtures,
    WorkId $work,
    string $routeProfileKey = 'eis-download',
    int $maxBytes = 268435456,
    string $sourceUrl = 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid=123',
): string {
    $task = app(DesktopDownloadTaskRepository::class)->enqueueForWork(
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

test('полный цикл claim -> heartbeat -> бинарный upload > 1 MiB (обход EnforceJsonDepthMiddleware) -> 1 S3 PUT -> preCataloguedBlob -> consumed', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-dl-1', 'pxm-dl1');
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    Storage::fake('s3');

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
        ->assertJsonPath('task.preferred_tier', 'mv3_loopback')
        ->assertJsonPath('task.expected_filename', 'Смета_01.pdf');
    expect($claimResp->headers->get('Cache-Control'))->toContain('no-store')
        ->and($claimResp->json('task.allowed_redirect_hosts'))->toContain('zakupki.gov.ru', 'filestore.zakupki.gov.ru');

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertNoContent();

    // 2. Heartbeat продлевает lease и обновляет bytes_transferred.
    $initialLeaseUntil = DB::table('prc_desktop_download_tasks')->where('id', $taskId)->value('lease_until');
    $hbResp = $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws['profile_name'],
        'bytes_transferred' => 524288,
        'lease_seconds' => 300,
    ]);
    $hbResp->assertOk()->assertJsonPath('task_id', $taskId);
    expect($hbResp->headers->get('Cache-Control'))->toContain('no-store');
    $taskRowAfterHb = DB::table('prc_desktop_download_tasks')->where('id', $taskId)->first();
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
    $s3Files = Storage::disk('s3')->allFiles();
    expect($s3Files)->toHaveCount(1);
    $blobObjectKey = $s3Files[0];
    $blobFileInode = stat(Storage::disk('s3')->path($blobObjectKey))['ino'];
    expect(Storage::disk('s3')->get($blobObjectKey))->toBe($binaryPayload)
        ->and(DB::table('prc_storage_reservations')->count())->toBe(1)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1)
        ->and(DB::table('prc_desktop_download_tasks')->where('id', $taskId)->value('status'))->toBe('uploaded')
        ->and(DB::table('prc_desktop_download_tasks')->where('id', $taskId)->value('uploaded_filename'))->toBe('Локальная_Смета.pdf')
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('ready')
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('due_at'))->toBeNull()
        ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->exists())->toBeTrue();

    // GC не должен считать загруженный блоб неиспользуемым до финализации.
    expect(app(ArtifactGcRepository::class)->unreferencedCandidates(0, 25))->toBe([]);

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

    expect(Storage::disk('s3')->allFiles())->toBe([$blobObjectKey])
        ->and(stat(Storage::disk('s3')->path($blobObjectKey))['ino'])->toBe($blobFileInode)
        ->and(DB::table('prc_storage_reservations')->count())->toBe(1)
        ->and(DB::table('prc_document_blobs')->count())->toBe(1)
        ->and(DB::table('prc_desktop_download_tasks')->where('id', $taskId)->value('status'))->toBe('consumed')
        ->and(DB::table('prc_document_versions')->where('document_id', $f->document->id)->value('blob_id'))->toBe($blobId);
});

test('отклоняет чужую станцию/профиль (403) и просроченную или неактивную аренду (409), а также перехватывает истёкшую аренду', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws1 = provisionAppliedWorkstation('ws-owner-1', 'pxm-own1');
    $ws2 = provisionAppliedWorkstation('ws-other-2', 'pxm-oth2');
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);

    // Пока задача pending (не leased) -> heartbeat / upload / fail возвращают 409.
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
    ])->assertStatus(409);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(409);

    // Станция 1 забирает задачу.
    $this->withToken($ws1['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws1['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();

    // Чужая станция 2 получает 403 на heartbeat, upload и fail.
    $this->withToken($ws2['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws2['profile_name'],
    ])->assertStatus(403);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws2['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(403);

    $this->withToken($ws2['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
    ])->assertStatus(403);

    // Неправильный профиль на той же станции тоже получает 403.
    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => 'other-profile',
    ])->assertStatus(403);

    // Просрочиваем аренду станции 1 в БД -> 409 на heartbeat, upload и fail.
    DB::update("UPDATE prc_desktop_download_tasks SET lease_until = clock_timestamp() - interval '5 seconds' WHERE id = ?", [$taskId]);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws1['profile_name'],
    ])->assertStatus(409);

    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws1['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', '%PDF-1.4 test'),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
        ],
        content: '%PDF-1.4 test',
    )->assertStatus(409);

    $this->withToken($ws1['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'browser_timeout',
        'retryable' => true,
    ])->assertStatus(409);

    // Станция 2 перехватывает истёкшую аренду; attempts становится 2.
    $this->withToken($ws2['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws2['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk()->assertJsonPath('task.id', $taskId);

    $reclaimed = DB::table('prc_desktop_download_tasks')->where('id', $taskId)->first();
    expect($reclaimed->attempts)->toBe(2)
        ->and($reclaimed->assigned_workstation_id)->toBe($ws2['workstation_id'])
        ->and($reclaimed->assigned_profile_name)->toBe($ws2['profile_name']);
});

test('отклоняет превышение max_bytes (413), пустое тело, несовпадение SHA-256 и Anubis/HTML payload (422)', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-guard-1', 'pxm-grd1');
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    Storage::fake('s3');

    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work, maxBytes: 1024);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();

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
        ],
        content: $oversized,
    )->assertStatus(413)->assertJsonPath('code', 'payload_too_large');

    // 2. Превышение max_bytes потоком без Content-Length -> 413.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $oversized),
            'HTTP_X_TRANSFER_MODE' => 'chrome_downloads',
        ],
        content: $oversized,
    )->assertStatus(413)->assertJsonPath('code', 'payload_too_large');

    // 3. Пустое тело (0 байт) -> 422.
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => hash('sha256', ''),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
        ],
        content: '',
    )->assertStatus(422)->assertJsonPath('code', 'empty_payload');

    // 4. Несовпадение SHA-256 -> 422.
    $validBytes = "%PDF-1.4\nok\n%%EOF\n";
    $this->call(
        method: 'POST',
        uri: "/api/desktop/v1/downloads/{$taskId}/upload",
        server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$ws['token'],
            'CONTENT_TYPE' => 'application/octet-stream',
            'HTTP_X_CONTENT_SHA256' => str_repeat('0', 64),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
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
            'HTTP_X_CONTENT_SHA256' => hash('sha256', $anubisHtml),
            'HTTP_X_TRANSFER_MODE' => 'mv3_loopback',
        ],
        content: $anubisHtml,
    )->assertStatus(422)->assertJsonPath('code', 'anubis_or_html_payload');

    expect(Storage::disk('s3')->allFiles())->toBe([])
        ->and(DB::table('prc_document_blobs')->count())->toBe(0);
});

test('fail с retryable=true переводит обратно в pending до 3 попыток, а затем failed и будит work', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionAppliedWorkstation('ws-fail-1', 'pxm-fl1');
    [$input, $work, $context] = $f->running();
    $taskId = seedPendingDesktopTask($f, $work);

    app(WorkFinalizer::class)->finish(
        $context->lease(),
        new StageDeferred(DeferralReason::WaitingRemoteJob, new RetryAt(
            app(ProcessClock::class)->dbNow()->value->modify('+60 seconds')
        )),
    );

    // Попытка 1 -> retryable fail возвращает в pending, work остаётся deferred.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'browser_timeout',
        'detail' => 'slow channel',
        'retryable' => true,
        'profile_name' => $ws['profile_name'],
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'pending', 'attempts' => 1]);
    expect(DB::table('prc_process_work')->where('id', $work->value->value)->value('state'))->toBe('deferred');

    // Попытка 2 -> retryable fail возвращает в pending.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'proxy_error',
        'retryable' => true,
    ])->assertOk()->assertJson(['task_id' => $taskId, 'status' => 'pending', 'attempts' => 2]);

    // Попытка 3 (attempts == 3) -> даже с retryable=true переходит в failed и будит work.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk();
    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'error_code' => 'anubis_blocked',
        'detail' => 'challenge unresolved',
        'retryable' => true,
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
    $sync = app(DesktopWorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-unready-1');
    $sync->bindProfile($ws['workstation_id'], 'pxm-pend1', null);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => 'pxm-pend1',
        'route_profile_key' => 'eis-download',
    ])->assertStatus(409);
});
