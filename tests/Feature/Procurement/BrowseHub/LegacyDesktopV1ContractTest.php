<?php

declare(strict_types=1);

namespace Tests\Feature\Procurement\BrowseHub;

use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Http\Controllers\Procurement\LegacyDesktopV1CompatibilityController;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\BrowseHub\LegacyDesktopWindow;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Configuration\BrowseHubOptions;
use BrowseHub\Configuration\MultipartOptions;
use BrowseHub\Database\SchemaTables;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use Mockery;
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
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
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
 * @return array{workstation_id: string, name: string, route_pool_key: ?string, token: string, profile_name: string, route_id: string}
 */
function provisionLegacyWorkstation(
    string $wsName,
    string $profileName,
    ?string $wsRouteProfileKey = 'eis-download',
    string $memberPoolKey = 'eis-download',
    string $namespace = 'default',
): array {
    $makeActor = static fn (int $expectedRevision = 0): CatalogMutationActor => new CatalogMutationActor(
        new ActorRef('worker', 'fixture-caller'),
        'legacy desktop v1 contract test',
        expectedRevision: $expectedRevision,
        idempotencyKey: 'legacy-v1-'.Str::uuid(),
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
        'legacy-route-'.strtolower(Str::random(6)),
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

function instrumentLegacyFakeS3PutCounter(int &$putCalls, ?Closure $onPut = null): void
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

function seedLegacyPendingDesktopTask(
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

test('legacy v1 config и ack сохраняют HTTP-контракт', function (): void {
    ProxymaCallerFixtures::install($this->wire);
    $ws = provisionLegacyWorkstation('ws-legacy-cfg', 'pxm-legacy-cfg');

    $before = LegacyDesktopV1CompatibilityController::metricCount('config') ?? 0;
    $this->getJson('/api/desktop/v1/config')->assertUnauthorized();

    $cfg = $this->withToken($ws['token'])
        ->getJson('/api/desktop/v1/config')
        ->assertOk()
        ->assertJsonPath('workstation_id', $ws['workstation_id']);

    expect(LegacyDesktopV1CompatibilityController::metricCount('config'))->toBe($before + 2);
    $profiles = $cfg->json('profiles');
    expect($profiles)->toBeArray()->not->toBeEmpty()
        ->and($profiles[0]['profile_name'])->toBe('pxm-legacy-cfg');

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile_name' => $ws['profile_name'],
        'applied_generation' => $profiles[0]['desired_generation'],
        'status' => 'applied',
    ])->assertOk();
});

test('legacy v1 RPC desktop:config и desktop:next сохраняют контракт Centrifugo RPC', function (): void {
    $fixtures = new DownloadFixtures($this->wire);
    $station = provisionLegacyWorkstation('ws-legacy-rpc', 'pxm-legacy-rpc', namespace: $fixtures->network->code);
    [, $work] = $fixtures->running();
    $task = seedLegacyPendingDesktopTask($fixtures, $work);
    config()->set('browsehub.centrifugo.proxy_token', 'test-control-proxy');
    config()->set('services.desktop_centrifugo.proxy_token', 'test-control-proxy');
    app()->forgetInstance(BrowseHubOptions::class);

    $headers = [
        'X-Desktop-Control-Proxy' => 'test-control-proxy',
        'Authorization' => 'Bearer '.$station['token'],
    ];
    $path = '/api/desktop/v1/centrifugo/rpc';

    $beforeHttp = LegacyDesktopV1CompatibilityController::metricCount('config');
    $beforeTraffic = LegacyDesktopV1CompatibilityController::metricCount(LegacyDesktopWindow::TRAFFIC) ?? 0;
    $beforeBrowseHub = LegacyDesktopV1CompatibilityController::metricCount('centrifugo.rpc');
    $this->postJson($path, [
        'user' => $station['workstation_id'],
        'method' => 'browsehub:config',
    ], $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.workstation.id', $station['workstation_id']);
    expect(LegacyDesktopV1CompatibilityController::metricCount('centrifugo.rpc'))->toBe($beforeBrowseHub)
        ->and(LegacyDesktopV1CompatibilityController::metricCount(LegacyDesktopWindow::TRAFFIC))->toBe($beforeTraffic + 1);

    $this->postJson($path, [
        'user' => $station['workstation_id'],
        'method' => 'desktop:config',
    ], $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.workstation_id', $station['workstation_id'])
        ->assertJsonPath('result.data.body.profiles.0.profile_name', 'pxm-legacy-rpc');
    expect(LegacyDesktopV1CompatibilityController::metricCount('centrifugo.rpc'))->toBe(($beforeBrowseHub ?? 0) + 1)
        ->and(LegacyDesktopV1CompatibilityController::metricCount('config'))->toBe($beforeHttp);

    $nextReq = [
        'user' => $station['workstation_id'],
        'method' => 'desktop:next',
        'data' => [
            'profile_name' => $station['profile_name'],
            'route_profile_key' => 'eis-download',
            'lease_seconds' => 180,
        ],
    ];
    $this->postJson($path, $nextReq, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.task.id', $task)
        ->assertJsonPath('result.data.body.task.lease_attempt', 1);

    $this->postJson($path, $nextReq, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 204)
        ->assertJsonPath('result.data.body', null);

    $this->postJson($path, [
        'user' => $station['workstation_id'],
        'method' => 'desktop:next',
    ], $headers)->assertOk()
        ->assertJsonPath('result.data.status', 422)
        ->assertJsonValidationErrors(['profile_name', 'route_profile_key'], 'result.data.body.errors');

    $this->postJson($path, [
        'user' => $station['workstation_id'],
        'method' => 'desktop:upload',
    ], $headers)->assertOk()
        ->assertJsonPath('result.data.status', 404);
});

test('legacy v1 downloads next -> heartbeat -> fail -> upload сохраняют HTTP-контракт', function (): void {
    $f = new DownloadFixtures($this->wire);
    $ws = provisionLegacyWorkstation('ws-legacy-dl', 'pxm-legacy-dl', namespace: $f->network->code);
    config()->set('documents.disk', 's3');
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $s3PutCalls = 0;
    instrumentLegacyFakeS3PutCounter($s3PutCalls);

    [, $work] = $f->running();
    $taskId = seedLegacyPendingDesktopTask($f, $work);

    $this->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertUnauthorized();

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
    expect($claimResp->headers->get('Cache-Control'))->toContain('no-store');

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertNoContent();

    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/heartbeat", [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 1,
        'bytes_transferred' => 524288,
        'lease_seconds' => 300,
    ])->assertOk()->assertJsonPath('task_id', $taskId);

    $this->withToken($ws['token'])->postJson("/api/desktop/v1/downloads/{$taskId}/fail", [
        'profile_name' => $ws['profile_name'],
        'lease_attempt' => 1,
        'error_code' => 'temporary',
        'retryable' => true,
    ])->assertOk()->assertJsonPath('status', 'pending');

    $reclaimed = $this->withToken($ws['token'])->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $ws['profile_name'],
        'route_profile_key' => 'eis-download',
    ])->assertOk()->assertJsonPath('task.id', $taskId);
    $leaseAttempt = (int) $reclaimed->json('task.lease_attempt');

    $binaryPayload = "%PDF-1.4\n".random_bytes(1_200_000)."\n%%EOF\n";
    $sha256 = hash('sha256', $binaryPayload);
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
            'HTTP_X_FILENAME_BASE64' => base64_encode('Локальная_Смета.pdf'),
            'HTTP_X_HTTP_CONTENT_TYPE' => 'application/pdf',
        ],
        content: $binaryPayload,
    );

    $uploadResp->assertOk()
        ->assertJsonPath('task_id', $taskId)
        ->assertJsonPath('size_bytes', strlen($binaryPayload))
        ->assertJsonPath('sha256', $sha256)
        ->assertJsonPath('detected_extension', 'pdf');
    expect(Str::isUuid((string) $uploadResp->json('blob_id')))->toBeTrue()
        ->and($s3PutCalls)->toBe(1);
});

test('legacy v1 multipart start и complete сохраняют валидацию ошибок', function (): void {
    $disk = MultipartFixture::install();
    $fixtures = new DownloadFixtures($this->wire);
    config()->set('documents.download.disk', 's3');
    config()->set('documents.download.max_bytes', 268435456);
    $station = provisionLegacyWorkstation('ws-legacy-mp', 'pxm-legacy-mp', namespace: $fixtures->network->code);
    [, $work] = $fixtures->running();
    $task = seedLegacyPendingDesktopTask($fixtures, $work);
    $headers = ['Authorization' => 'Bearer '.$station['token']];

    $this->postJson('/api/desktop/v1/downloads/next', [
        'profile_name' => $station['profile_name'],
        'route_profile_key' => 'eis-download',
    ], $headers)->assertOk();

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

    $this->postJson($path.'/complete', [
        'session_id' => (string) Str::uuid(),
        'profile_name' => $station['profile_name'],
        'lease_attempt' => 1,
    ], $headers)->assertNotFound()->assertJsonPath('code', 'multipart_not_found');

    try {
        $session = $this->postJson($path.'/start', $body, $headers)->assertOk()->json();
        expect($session['session_id'])->toBeString();

        $this->postJson($path.'/complete', [
            'session_id' => $session['session_id'],
            'profile_name' => $station['profile_name'],
            'lease_attempt' => 1,
        ], $headers)->assertUnprocessable()->assertJsonPath('code', 'multipart_incomplete');
    } finally {
        MultipartFixture::cleanup($disk, $task);
    }
});
