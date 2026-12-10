<?php

declare(strict_types=1);

use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Application\Catalog\RotateCredentials;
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
use Tests\Support\ProcessCore\ProxymaFixtures as P;

beforeEach(function (): void {
    P::clean();
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
});

afterEach(function (): void {
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
    P::clean();
});

function desktopMutationActor(User $user, int $expectedRevision = 0): CatalogMutationActor
{
    return new CatalogMutationActor(
        new ActorRef('operator', (string) $user->id),
        'desktop sync test',
        expectedRevision: $expectedRevision,
        idempotencyKey: 'desktop-sync-'.Str::uuid(),
    );
}

test('динамическая синхронизация профиля маршрутов автоматически создаёт и блокирует профили станции', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $rotate = app(RotateCredentials::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $ep1 = Uuid::random();
    $ep2 = Uuid::random();
    $route1 = Uuid::random();
    $route2 = Uuid::random();
    $profileId = Uuid::random();

    $endpoint1 = $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep1,
        $tenant,
        ProxyProtocol::Http,
        '10.10.0.1',
        8081,
        null,
        desktopMutationActor($user),
    ));
    $rotate->handle($ep1, $tenant, 'user1', 'pass1', desktopMutationActor($user, $endpoint1->revision));

    $commands->upsertRoute(new UpsertRouteCommand(
        $route1,
        $tenant,
        'eis-route-1',
        RouteKind::Proxy,
        $ep1,
        true,
        new EgressIdentity('egress-1'),
        null,
        false,
        desktopMutationActor($user),
    ));
    $profile = $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'eis-detail-test',
        [$route1],
        'uniform_random',
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-auto-1', 'eis-detail-test');

    // 1. Первый опрос автоматически создаёт привязку для route1 и отдаёт креды из SecretResolver.
    $response1 = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config');
    $response1->assertOk();
    expect($response1->headers->get('Cache-Control'))->toContain('no-store');
    $profiles1 = $response1->json('profiles');
    expect($profiles1)->toHaveCount(1);
    expect($profiles1[0]['mode'])->toBe('proxy');
    expect($profiles1[0]['route_id'])->toBe($route1->value);
    expect($profiles1[0]['proxy']['host'])->toBe('10.10.0.1');
    expect($profiles1[0]['proxy']['port'])->toBe(8081);
    expect($profiles1[0]['proxy']['username'])->toBe('user1');
    expect($profiles1[0]['proxy']['password'])->toBe('pass1');

    $profileName1 = $profiles1[0]['profile'];
    $gen1 = $profiles1[0]['generation'];

    // 2. Станция подтверждает применение; в БД нет пароля, а статус in_sync = true.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => $profileName1,
        'applied_generation' => $gen1,
        'status' => 'applied',
    ])->assertOk()->assertJson(['stale' => false, 'apply_status' => 'applied']);

    $report = $sync->statusReport($ws['workstation_id']);
    expect($report[0]['in_sync'])->toBeTrue();

    // 3. Администратор динамически добавляет второй прокси в профиль eis-detail-test.
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep2,
        $tenant,
        ProxyProtocol::Http,
        '10.10.0.2',
        8082,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route2,
        $tenant,
        'eis-route-2',
        RouteKind::Proxy,
        $ep2,
        true,
        new EgressIdentity('egress-2'),
        null,
        false,
        desktopMutationActor($user),
    ));
    $profile = $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'eis-detail-test',
        [$route1, $route2],
        'uniform_random',
        desktopMutationActor($user, $profile->revision),
    ));

    $response2 = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk();
    expect($response2->json('profiles'))->toHaveCount(2);

    // 4. Администратор удаляет route1 из профиля и отключает route2 -> оба переходят в fail-closed blocked без падения.
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'eis-detail-test',
        [$route2],
        'uniform_random',
        desktopMutationActor($user, $profile->revision),
    ));
    $commands->setRouteEnabled(new SetRouteEnabledCommand(
        $route2,
        $tenant,
        false,
        desktopMutationActor($user, 1),
    ));

    $response3 = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk();
    $byRoute = collect($response3->json('profiles'))->keyBy('route_id');
    expect($byRoute[$route1->value]['mode'])->toBe('blocked');
    expect($byRoute[$route1->value]['block_reason'])->toBe('removed_from_profile');
    expect($byRoute[$route2->value]['mode'])->toBe('blocked');
    expect($byRoute[$route2->value]['block_reason'])->toBe('route_disabled');
});

test('приём карточки идемпотентен, отклоняет конфликт и не пускает неавторизованную станцию', function (): void {
    $sync = app(DesktopWorkstationSyncService::class);
    $ws = $sync->registerWorkstation('ws-capture-1');

    $this->getJson('/api/desktop/v1/config')->assertUnauthorized();

    $workUuid = (string) Str::uuid();
    $body = [
        'work_uuid' => $workUuid,
        'work_revision' => 2,
        'profile_name' => 'eis-1',
        'schema_name' => 'eis.common_info_fields.v1',
        'reg_number' => '0338200009125000001',
        'event_kind' => 'finished',
        'payload' => ['fields' => [['label' => 'ИКЗ', 'value' => '252410001365041010100100020011811244']]],
    ];

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $body)
        ->assertOk()
        ->assertJson(['accepted' => true, 'duplicate' => false]);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $body)
        ->assertOk()
        ->assertJson(['accepted' => true, 'duplicate' => true]);

    $conflicting = $body;
    $conflicting['payload'] = ['fields' => [['label' => 'ИКЗ', 'value' => '999999999999999999999999999999999999']]];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $conflicting)
        ->assertStatus(409);
});

test('один прокси-маршрут нельзя привязать одновременно к двум профилям и поддерживаются platform_code и metadata', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $ep = Uuid::random();
    $route = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep,
        $tenant,
        ProxyProtocol::Http,
        '10.20.0.1',
        8080,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route,
        $tenant,
        'eis-exclusive-route',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-excl'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-exclusive-1');
    $sync->bindProfile($ws['workstation_id'], 'eis-1', $route->value, 'eis', ['slot' => 'primary', 'region' => 'ru']);

    expect(fn () => $sync->bindProfile($ws['workstation_id'], 'eis-2', $route->value, 'eis'))
        ->toThrow(DomainException::class, 'One proxy route can only run in one browser profile');

    $cfg = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk()->json('profiles');
    expect($cfg)->toHaveCount(1);
    expect($cfg[0]['platform_code'])->toBe('eis');
    expect($cfg[0]['metadata'])->toBe(['slot' => 'primary', 'region' => 'ru']);
});

test('устаревший ACK отбрасывается, browser_disconnected сохраняется, socks5 блокируется, отключённая станция получает 401', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $epSocks = Uuid::random();
    $routeSocks = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $epSocks,
        $tenant,
        ProxyProtocol::Socks5,
        '5.129.193.16',
        1080,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $routeSocks,
        $tenant,
        'eis-socks-route',
        RouteKind::Proxy,
        $epSocks,
        true,
        new EgressIdentity('egress-socks'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-edge-1');
    $sync->bindProfile($ws['workstation_id'], 'eis-1', $routeSocks->value);

    // 1. SOCKS5 маршрут в браузерном профиле поддерживается и отдаётся с scheme=socks5.
    $cfg = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk()->json('profiles');
    expect($cfg[0]['mode'])->toBe('proxy');
    expect($cfg[0]['proxy']['scheme'])->toBe('socks5');
    expect($cfg[0]['force_revoke'])->toBeFalse();

    // 2. ACK со статусом browser_disconnected сохраняется, а более старый b1 после b3 отбрасывается как stale.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b3:r1:e1:c1',
        'status' => 'browser_disconnected',
        'error' => 'Браузер закрыт',
    ])->assertOk()->assertJson(['stale' => false, 'apply_status' => 'browser_disconnected']);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b1:r1:e1:c1',
        'status' => 'applied',
    ])->assertOk()->assertJson(['stale' => true, 'applied_generation' => 'b3:r1:e1:c1']);

    $report = $sync->statusReport($ws['workstation_id']);
    expect($report[0]['in_sync'])->toBeFalse();
    expect($report[0]['apply_status'])->toBe('browser_disconnected');

    // 3. Отключённая рабочая станция немедленно получает 401 на всех эндпоинтах.
    DB::table('prc_desktop_workstations')->where('id', $ws['workstation_id'])->update(['enabled' => false]);
    $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertUnauthorized();
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b4:r1:e1:c1',
        'status' => 'applied',
    ])->assertUnauthorized();
});

test('нездоровый маршрут в pxm_route_health блокирует профиль, устаревший r/e/c ACK отбрасывается, API stateless и CLI валидирует ввод', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $ep = Uuid::random();
    $route = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep,
        $tenant,
        ProxyProtocol::Http,
        '10.30.0.1',
        8080,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route,
        $tenant,
        'eis-health-route',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-health'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-health-1');
    $sync->bindProfile($ws['workstation_id'], 'eis-1', $route->value);

    // 1. Stateless API не выставляет сессионные cookies.
    $healthyResp = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk();
    expect($healthyResp->headers->getCookies())->toBe([])
        ->and($healthyResp->json('profiles.0.mode'))->toBe('proxy');

    // Подтверждаем применение b1:r2:e2:c2, затем пробуем устаревший b1:r1:e1:c1.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b1:r2:e2:c2',
        'status' => 'applied',
    ])->assertOk()->assertJson(['stale' => false]);

    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b1:r1:e1:c1',
        'status' => 'applied',
    ])->assertOk()->assertJson(['stale' => true, 'applied_generation' => 'b1:r2:e2:c2']);

    // 2. Переводим маршрут в open в pxm_route_health -> config отдаёт blocked (route_unhealthy) и statusReport отражает рассинхрон.
    $tables = PackageSchema::tables();
    DB::table($tables['route_health'])->updateOrInsert(
        ['tenant_key' => TenantKey::SYSTEM, 'route_id' => $route->value],
        [
            'state' => 'open',
            'reason_code' => 'credential_hold:1',
            'open_until' => DB::raw("clock_timestamp() + interval '1 hour'"),
            'updated_at' => DB::raw('clock_timestamp()'),
        ],
    );

    $unhealthyResp = $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk();
    expect($unhealthyResp->json('profiles.0.mode'))->toBe('blocked')
        ->and($unhealthyResp->json('profiles.0.block_reason'))->toBe('route_unhealthy');

    $report = $sync->statusReport($ws['workstation_id']);
    expect($report[0]['desired_generation'])->toEndWith(':unhealthy')
        ->and($report[0]['in_sync'])->toBeFalse();

    // 3. Другая станция не может перезаписать или выдать дубль за чужую карточку (409).
    $ws2 = $sync->registerWorkstation('ws-health-2');
    $capture = [
        'work_uuid' => (string) Str::uuid(),
        'work_revision' => 2,
        'profile_name' => 'eis-1',
        'schema_name' => 'eis.common_info_fields.v1',
        'reg_number' => '0338200009125000001',
        'event_kind' => 'finished',
        'payload' => ['fields' => [['label' => 'ИКЗ', 'value' => '252410001365041010100100020011811244']]],
    ];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $capture)->assertOk();
    $this->withToken($ws2['token'])->postJson('/api/desktop/v1/captures', $capture)->assertStatus(409);

    // 4. CLI desktop:workstation корректно валидирует UUID, metadata и неизвестную станцию без неперехваченных исключений.
    $this->artisan('desktop:workstation', [
        'action' => 'bind',
        '--workstation' => 'not-a-uuid',
        '--profile' => 'eis-1',
        '--route' => $route->value,
    ])->assertExitCode(2);

    $this->artisan('desktop:workstation', [
        'action' => 'bind',
        '--workstation' => $ws['workstation_id'],
        '--profile' => 'eis-1',
        '--route' => $route->value,
        '--metadata' => '[1,2,3]',
    ])->assertExitCode(2);

    $this->artisan('desktop:workstation', [
        'action' => 'status',
        '--workstation' => (string) Str::uuid(),
    ])->assertExitCode(1);
});

test('ack отзыва сходится, >1 MiB и чужой route_id отклоняются, канонический JSON сравнивается строго, disable/enable/rotate работают', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $ep = Uuid::random();
    $route1 = Uuid::random();
    $route2 = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep,
        $tenant,
        ProxyProtocol::Http,
        '10.40.0.1',
        8080,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route1,
        $tenant,
        'eis-rev-route-1',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-rev-1'),
        null,
        false,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route2,
        $tenant,
        'eis-rev-route-2',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-rev-2'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-hardening-1');
    $sync->bindProfile($ws['workstation_id'], 'eis-1', $route1->value);

    // 1. Revocation ACK convergence (b1:r1:disabled after b1:r2:e3:c1 must not be treated as stale when desired is b1:r1:disabled).
    DB::table('prc_desktop_profile_bindings')
        ->where('workstation_id', $ws['workstation_id'])
        ->where('profile_name', 'eis-1')
        ->update([
            'desired_generation' => 'b1:r1:disabled',
            'applied_generation' => 'b1:r2:e3:c1',
            'apply_status' => 'applied',
        ]);

    // Delayed active `applied` ACK is rejected while desired is blocked.
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b1:r9:e9:c9',
        'status' => 'applied',
    ])->assertOk()->assertJson(['stale' => true]);

    // Revocation ACK matching desired_generation converges cleanly with no-store header.
    $ackResp = $this->withToken($ws['token'])->postJson('/api/desktop/v1/ack', [
        'profile' => 'eis-1',
        'applied_generation' => 'b1:r1:disabled',
        'status' => 'blocked',
        'error' => 'route_disabled',
    ])->assertOk()->assertJson(['stale' => false, 'apply_status' => 'blocked']);
    expect($ackResp->headers->get('Cache-Control'))->toContain('no-store');

    // 2. Capture size cap (> 1 MiB -> 422), route_id ownership mismatch (-> 409), strict canonical JSON equality.
    $huge = [
        'work_uuid' => (string) Str::uuid(),
        'work_revision' => 2,
        'profile_name' => 'eis-1',
        'route_id' => $route1->value,
        'schema_name' => 'eis.common_info_fields.v1',
        'reg_number' => '0338200009125000002',
        'event_kind' => 'finished',
        'payload' => ['blob' => str_repeat('x', 1_100_000)],
    ];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $huge)->assertStatus(422);

    $wrongRoute = $huge;
    $wrongRoute['route_id'] = $route2->value;
    $wrongRoute['payload'] = ['fields' => [['label' => 'ИКЗ', 'value' => '1']]];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $wrongRoute)->assertStatus(409);

    $workUuid = (string) Str::uuid();
    $first = [
        'work_uuid' => $workUuid,
        'work_revision' => 2,
        'profile_name' => 'eis-1',
        'route_id' => $route1->value,
        'schema_name' => 'eis.common_info_fields.v1',
        'reg_number' => '0338200009125000003',
        'event_kind' => 'finished',
        'payload' => ['a' => 1, 'b' => 2],
    ];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $first)->assertOk()->assertJson(['duplicate' => false]);

    $reordered = $first;
    $reordered['payload'] = ['b' => 2, 'a' => 1];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $reordered)->assertOk()->assertJson(['duplicate' => true]);

    $strictDiff = $first;
    $strictDiff['payload'] = ['a' => '1', 'b' => 2];
    $this->withToken($ws['token'])->postJson('/api/desktop/v1/captures', $strictDiff)->assertStatus(409);

    // 3. disable / enable / rotate-token lifecycle via CLI & service.
    $this->artisan('desktop:workstation', ['action' => 'disable', '--workstation' => $ws['workstation_id']])->assertExitCode(0);
    $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertUnauthorized();

    $this->artisan('desktop:workstation', ['action' => 'enable', '--workstation' => $ws['workstation_id']])->assertExitCode(0);
    $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertOk();

    $rotated = $sync->rotateWorkstationToken($ws['workstation_id']);
    $this->withToken($ws['token'])->getJson('/api/desktop/v1/config')->assertUnauthorized();
    $this->withToken($rotated['token'])->getJson('/api/desktop/v1/config')->assertOk();
});

test('DW-4 и DW-5: имена профилей используют sha256 без коллизии UUIDv7, а reconcileBindingsForWorkstation не трогает last_seen_at и секреты', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $rotate = app(RotateCredentials::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    // Two distinct UUIDv7 routes sharing the EXACT same 12-hex millisecond timestamp prefix!
    $route1 = new Uuid('0194b8c0-7f2a-7000-8000-000000000001');
    $route2 = new Uuid('0194b8c0-7f2a-7000-8000-000000000002');
    $ep1 = Uuid::random();
    $ep2 = Uuid::random();
    $profileId = Uuid::random();

    $createdEp1 = $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep1,
        $tenant,
        ProxyProtocol::Http,
        '10.50.0.1',
        8081,
        null,
        desktopMutationActor($user),
    ));
    $rotate->handle($ep1, $tenant, 'u1', 'p1', desktopMutationActor($user, $createdEp1->revision));

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep2,
        $tenant,
        ProxyProtocol::Https,
        '10.50.0.2',
        8443,
        null,
        desktopMutationActor($user),
    ));

    $commands->upsertRoute(new UpsertRouteCommand(
        $route1,
        $tenant,
        'uuidv7-same-ms-1',
        RouteKind::Proxy,
        $ep1,
        true,
        new EgressIdentity('egress-v7-1'),
        null,
        false,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route2,
        $tenant,
        'uuidv7-same-ms-2',
        RouteKind::Proxy,
        $ep2,
        true,
        new EgressIdentity('egress-v7-2'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-dw45-offline', 'eis-dw45-profile');
    expect(DB::table('prc_desktop_workstations')->where('id', $ws['workstation_id'])->value('last_seen_at'))->toBeNull();

    // Upserting the route profile dispatches RouteProfileUpserted -> SyncBrowserProfileOnCatalogMutation::handleRouteProfileUpserted
    // which must call reconcileBindingsForWorkstation() WITHOUT touching last_seen_at!
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'eis-dw45-profile',
        [$route1, $route2],
        'uniform_random',
        desktopMutationActor($user),
    ));

    // DW-5: offline workstation must still have NULL last_seen_at after catalog mutation!
    expect(DB::table('prc_desktop_workstations')->where('id', $ws['workstation_id'])->value('last_seen_at'))->toBeNull();

    // DW-4: both same-millisecond UUIDv7 routes must get distinct sha256-derived profile names!
    /** @var array<string, string> $profileByRoute */
    $profileByRoute = DB::table('prc_desktop_profile_bindings')
        ->where('workstation_id', $ws['workstation_id'])
        ->pluck('profile_name', 'route_id')
        ->all();

    expect($profileByRoute)->toHaveCount(2)
        ->and($profileByRoute[$route1->value] ?? null)->toBe('pxm-'.substr(hash('sha256', $route1->value), 0, 12))
        ->and($profileByRoute[$route2->value] ?? null)->toBe('pxm-'.substr(hash('sha256', $route2->value), 0, 12))
        ->and($profileByRoute[$route1->value] ?? null)->not->toBe($profileByRoute[$route2->value] ?? null);
});

test('driver_kind поддерживается в bindProfile, desiredConfigForWorkstation, statusReport, setProfileDriverKind и CLI', function (): void {
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $sync = app(DesktopWorkstationSyncService::class);
    $tenant = TenantKey::system();

    $ep = Uuid::random();
    $route1 = Uuid::random();
    $route2 = Uuid::random();
    $profileId = Uuid::random();

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $ep,
        $tenant,
        ProxyProtocol::Http,
        '10.60.0.1',
        8080,
        null,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route1,
        $tenant,
        'driver-route-1',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-drv-1'),
        null,
        false,
        desktopMutationActor($user),
    ));
    $commands->upsertRoute(new UpsertRouteCommand(
        $route2,
        $tenant,
        'driver-route-2',
        RouteKind::Proxy,
        $ep,
        true,
        new EgressIdentity('egress-drv-2'),
        null,
        false,
        desktopMutationActor($user),
    ));

    $ws = $sync->registerWorkstation('ws-driver-1');

    // 1. Валидация недопустимого driver_kind в bindProfile и setProfileDriverKind.
    expect(fn () => $sync->bindProfile($ws['workstation_id'], 'drv-bad', $route1->value, 'eis', ['driver_kind' => 'firefox_gecko']))
        ->toThrow(InvalidArgumentException::class, 'Invalid driver_kind');
    expect(fn () => $sync->bindProfile($ws['workstation_id'], 'drv-bad', $route1->value, 'eis', ['driver_kind' => 42]))
        ->toThrow(InvalidArgumentException::class, 'Invalid driver_kind');
    expect(fn () => $sync->setProfileDriverKind($ws['workstation_id'], 'unknown_driver'))
        ->toThrow(InvalidArgumentException::class, 'Invalid driver_kind');

    // 2. По умолчанию без driver_kind в metadata возвращается yandex_mv3; явный chromium_cdp сохраняется.
    $b1 = $sync->bindProfile($ws['workstation_id'], 'drv-1', $route1->value, 'eis', [
        'allow_direct' => true,
        'desired_running' => true,
    ]);
    $b2 = $sync->bindProfile($ws['workstation_id'], 'drv-2', $route2->value, 'eis', [
        'driver_kind' => 'chromium_cdp',
    ]);
    $sync->recordAck($ws['workstation_id'], 'drv-1', $b1['desired_generation'], 'applied');
    $sync->recordAck($ws['workstation_id'], 'drv-2', $b2['desired_generation'], 'applied');

    $desired1 = $sync->desiredConfigForWorkstation($ws['workstation_id']);
    $desiredByName1 = collect($desired1['profiles'])->keyBy('profile');
    expect($desiredByName1['drv-1']['driver_kind'])->toBe(DesktopWorkstationSyncService::DEFAULT_DRIVER_KIND)
        ->and($desiredByName1['drv-2']['driver_kind'])->toBe('chromium_cdp');

    $status1 = collect($sync->statusReport($ws['workstation_id']))->keyBy('profile_name');
    expect($status1['drv-1']['driver_kind'])->toBe('yandex_mv3')
        ->and($status1['drv-2']['driver_kind'])->toBe('chromium_cdp');

    // 3. setProfileDriverKind для одного профиля: merge metadata без потери desired_running/allow_direct, ++binding_revision, pending_sync.
    $switchedOne = $sync->setProfileDriverKind($ws['workstation_id'], 'chromium_cdp', 'drv-1');
    expect($switchedOne)->toBe([
        'workstation_id' => $ws['workstation_id'],
        'driver_kind' => 'chromium_cdp',
        'updated_profiles' => ['drv-1'],
    ]);

    $row1 = DB::table('prc_desktop_profile_bindings')
        ->where('workstation_id', $ws['workstation_id'])
        ->where('profile_name', 'drv-1')
        ->first();
    $row2 = DB::table('prc_desktop_profile_bindings')
        ->where('workstation_id', $ws['workstation_id'])
        ->where('profile_name', 'drv-2')
        ->first();
    $meta1 = json_decode((string) $row1->metadata, true, 16, JSON_THROW_ON_ERROR);
    ksort($meta1);
    expect($meta1)->toBe([
        'allow_direct' => true,
        'desired_running' => true,
        'driver_kind' => 'chromium_cdp',
    ])
        ->and((int) $row1->binding_revision)->toBe(2)
        ->and((string) $row1->desired_generation)->toStartWith('b2:')
        ->and($row1->apply_status)->toBe('pending_sync')
        ->and((int) $row2->binding_revision)->toBe(1)
        ->and($row2->apply_status)->toBe('applied');

    // 4. setProfileDriverKind с profileName=null обновляет все профили станции.
    $switchedAll = $sync->setProfileDriverKind($ws['workstation_id'], 'yandex_mv3');
    expect($switchedAll)->toBe([
        'workstation_id' => $ws['workstation_id'],
        'driver_kind' => 'yandex_mv3',
        'updated_profiles' => ['drv-1', 'drv-2'],
    ]);
    $statusAll = collect($sync->statusReport($ws['workstation_id']))->keyBy('profile_name');
    expect($statusAll['drv-1']['driver_kind'])->toBe('yandex_mv3')
        ->and($statusAll['drv-2']['driver_kind'])->toBe('yandex_mv3')
        ->and($statusAll['drv-1']['apply_status'])->toBe('pending_sync')
        ->and($statusAll['drv-2']['apply_status'])->toBe('pending_sync');

    // 5. Ветка removedFromProfile в desiredConfigForWorkstation также включает driver_kind.
    $profile = $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'driver-auto-pool',
        [$route1],
        'uniform_random',
        desktopMutationActor($user),
    ));
    $wsAuto = $sync->registerWorkstation('ws-driver-auto', 'driver-auto-pool');
    $autoCfg1 = $sync->desiredConfigForWorkstation($wsAuto['workstation_id']);
    $autoProfileName = (string) $autoCfg1['profiles'][0]['profile'];
    expect($autoCfg1['profiles'][0]['driver_kind'])->toBe('yandex_mv3');

    $sync->setProfileDriverKind($wsAuto['workstation_id'], 'chromium_cdp', $autoProfileName);
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'driver-auto-pool',
        [$route2],
        'uniform_random',
        desktopMutationActor($user, $profile->revision),
    ));
    $autoCfg2 = $sync->desiredConfigForWorkstation($wsAuto['workstation_id']);
    $removedEntry = collect($autoCfg2['profiles'])->firstWhere('profile', $autoProfileName);
    expect($removedEntry)->not->toBeNull()
        ->and($removedEntry['block_reason'])->toBe('removed_from_profile')
        ->and($removedEntry['driver_kind'])->toBe('chromium_cdp');

    // 6. CLI desktop:workstation bind --driver=... и set-driver.
    $this->artisan('desktop:workstation', [
        'action' => 'bind',
        '--workstation' => $ws['workstation_id'],
        '--profile' => 'drv-1',
        '--route' => $route1->value,
        '--driver' => 'chromium_cdp',
    ])->assertExitCode(0);
    expect(collect($sync->statusReport($ws['workstation_id']))->keyBy('profile_name')['drv-1']['driver_kind'])
        ->toBe('chromium_cdp');

    $this->artisan('desktop:workstation', [
        'action' => 'set-driver',
        '--workstation' => $ws['workstation_id'],
        '--driver' => 'yandex_mv3',
        '--profile' => 'drv-1',
    ])->assertExitCode(0);
    expect(collect($sync->statusReport($ws['workstation_id']))->keyBy('profile_name')['drv-1']['driver_kind'])
        ->toBe('yandex_mv3');

    $this->artisan('desktop:workstation', [
        'action' => 'set-driver',
        '--workstation' => $ws['workstation_id'],
        '--driver' => 'invalid_driver',
    ])->assertExitCode(2);

    $this->artisan('desktop:workstation', [
        'action' => 'set-driver',
        '--workstation' => $ws['workstation_id'],
    ])->assertExitCode(2);
});
