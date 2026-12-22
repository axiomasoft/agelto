<?php

declare(strict_types=1);

use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use BrowseHub\Database\SchemaTables;
use Database\Seeders\BrowseHubCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Proxyma\Application\Catalog\RotateCredentials;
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
use Tests\Support\ProcessCore\ProxymaFixtures as P;

beforeEach(function (): void {
    P::clean();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
});

afterEach(function (): void {
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    P::clean();
});

test('закрытый JSON BrowseHub восстанавливает только конфигурацию и откатывается целиком при конфликте', function (): void {
    $actor = static fn (User $user, int $revision = 0) => new CatalogMutationActor(
        new ActorRef('operator', (string) $user->id), 'seed test', expectedRevision: $revision, idempotencyKey: 'seed-'.Str::uuid()
    );
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);
    $this->actingAs($user);

    $commands = app(CatalogCommands::class);
    $rotate = app(RotateCredentials::class);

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
        $actor($user),
    ));
    $rotate->handle($ep1, $tenant, 'user1', 'pass1', $actor($user, $endpoint1->revision));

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
        $actor($user),
    ));
    $commands->upsertProfile(new UpsertRouteProfileCommand(
        $profileId,
        $tenant,
        'eis-detail-test',
        [$route1],
        'uniform_random',
        $actor($user),
    ));

    $profile = ['name' => 'one', 'namespace' => 'eis', 'driver' => 'chromium_cdp', 'route' => 'eis-route-1'];
    $station = ['id' => (string) Str::uuid(), 'name' => 'ws-test', 'token_hash' => hash('sha256', random_bytes(32)), 'enabled' => true, 'pool' => 'eis-detail-test', 'profiles' => [$profile]];
    $encode = static fn (array $ws): string => json_encode(['version' => 1, 'stations' => [$ws]], JSON_THROW_ON_ERROR);
    $seeder = new BrowseHubCatalogSeeder;
    $invalid = $station;
    $invalid['profiles'][] = array_replace($profile, ['name' => 'two', 'route' => 'missing']);
    expect(fn () => $seeder->import($encode($invalid)))->toThrow(RuntimeException::class);
    expect(DB::table('bh_workstations')->count())->toBe(0);
    $seeder->import($encode($station));
    $first = DB::table('bh_profile_bindings')->sole();
    $seeder->import($encode($station));
    expect((array) DB::table('bh_profile_bindings')->sole())->toBe((array) $first)
        ->and($first->route_ref)->toBe($route1->value)
        ->and($first->apply_status)->toBe('pending_sync')
        ->and($first->last_seen_at)->toBeNull()
        ->and(json_decode($first->metadata, true)['desired_running'])->toBeFalse()
        ->and(DB::table('bh_workstations')->sole()->last_seen_at)->toBeNull();
    $conflict = array_replace($station, ['enabled' => false]);
    expect(fn () => $seeder->import($encode($conflict)))->toThrow(RuntimeException::class);
    expect(DB::table('bh_workstations')->sole()->enabled)->toBeTrue();
    expect(fn () => $seeder->import($encode($station + ['token' => 'forbidden'])))->toThrow(ValidationException::class);
});
