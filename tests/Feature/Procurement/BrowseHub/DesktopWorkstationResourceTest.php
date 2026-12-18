<?php

declare(strict_types=1);

use App\Guards\Admin\Permissions\System\ProxyPermission;
use App\Models\User;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\DriverKind;
use BrowseHub\Filament\Resources\Workstations\Pages\ListWorkstations;
use BrowseHub\Filament\Resources\Workstations\Pages\ViewWorkstation;
use BrowseHub\Filament\Resources\Workstations\RelationManagers\ProfileBindingsRelationManager;
use BrowseHub\Filament\Resources\Workstations\WorkstationResource;
use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Livewire;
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
use Tests\Support\ProcessCore\ProxymaFixtures;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    ProxymaFixtures::clean();
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
});

afterEach(function (): void {
    DB::table(SchemaTables::table('control_outbox'))->delete();
    DB::table(SchemaTables::table('profile_bindings'))->delete();
    DB::table(SchemaTables::table('workstations'))->delete();
    ProxymaFixtures::clean();
});

function desktopUiProxyUser(bool $canMutate = true): User
{
    $user = User::factory()->create();
    $user->grantPermission(ProxyPermission::ViewAny);
    $user->grantPermission(ProxyPermission::View);
    if ($canMutate) {
        $user->grantPermission(ProxyPermission::Create);
        $user->grantPermission(ProxyPermission::Update);
    }

    return $user;
}

function desktopUiActor(User $user): CatalogMutationActor
{
    return new CatalogMutationActor(
        new ActorRef('operator', (string) $user->id),
        'filament desktop workstation ui test',
        expectedRevision: 0,
        idempotencyKey: 'desktop-ui-'.Str::uuid(),
    );
}

/**
 * @return array{route_id: string, route_key: string, host: string, port: int}
 */
function seedProxymaRoute(User $user, string $routeKey, string $host, int $port): array
{
    $commands = app(CatalogCommands::class);
    $tenant = TenantKey::system();
    $endpointId = Uuid::random();
    $routeId = Uuid::random();

    $commands->upsertEndpoint(new UpsertEndpointCommand(
        $endpointId,
        $tenant,
        ProxyProtocol::Http,
        $host,
        $port,
        null,
        desktopUiActor($user),
    ));

    $commands->upsertRoute(new UpsertRouteCommand(
        $routeId,
        $tenant,
        $routeKey,
        RouteKind::Proxy,
        $endpointId,
        true,
        new EgressIdentity('egress-'.$routeKey),
        null,
        false,
        desktopUiActor($user),
    ));

    return [
        'route_id' => $routeId->value,
        'route_key' => $routeKey,
        'host' => $host,
        'port' => $port,
    ];
}

test('Eloquent модели DesktopWorkstation и DesktopProfileBinding корректно кастят поля, связи, хелперы и скрывают token_hash', function (): void {
    $operator = desktopUiProxyUser();
    actingAs($operator);
    $route = seedProxymaRoute($operator, 'ui-model-route', '10.20.0.1', 8080);

    $sync = app(WorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-model-check', 'pool-alpha');
    $sync->bindProfile(
        workstationId: $created['workstation_id'],
        profileName: 'prof-1',
        routeRef: $route['route_id'],
        metadata: [
            'driver_kind' => 'chromium_cdp',
            'desired_running' => true,
            'allow_direct' => false,
        ],
    );
    $sync->bindProfile(
        workstationId: $created['workstation_id'],
        profileName: 'prof-direct',
        routeRef: null,
        metadata: [
            'allow_direct' => true,
        ],
    );

    $workstation = Workstation::query()->with('bindings.workstation')->findOrFail($created['workstation_id']);

    expect($workstation->id)->toBe($created['workstation_id'])
        ->and($workstation->enabled)->toBeTrue()
        ->and($workstation->route_pool_key)->toBe('pool-alpha')
        ->and($workstation->toArray())->not->toHaveKey('token_hash')
        ->and($workstation->toJson())->not->toContain($workstation->token_hash)
        ->and($workstation->bindings)->toHaveCount(2);

    $proxyBinding = $workstation->bindings->firstWhere('profile_name', 'prof-1');
    $directBinding = $workstation->bindings->firstWhere('profile_name', 'prof-direct');

    expect($proxyBinding)->toBeInstanceOf(ProfileBinding::class)
        ->and($proxyBinding->workstation->id)->toBe($workstation->id)
        ->and($proxyBinding->binding_revision)->toBe(1)
        ->and($proxyBinding->auto_managed)->toBeFalse()
        ->and($proxyBinding->driverKind())->toBe(DriverKind::ChromiumCdp)
        ->and($proxyBinding->desiredRunning())->toBeTrue()
        ->and($proxyBinding->allowDirect())->toBeFalse()
        ->and($directBinding)->toBeInstanceOf(ProfileBinding::class)
        ->and($directBinding->driverKind())->toBe(DriverKind::YandexMv3)
        ->and($directBinding->desiredRunning())->toBeNull()
        ->and($directBinding->allowDirect())->toBeTrue();
});

test('доступ к ListWorkstations, ViewWorkstation и ProfileBindingsRelationManager запрещён (403) без ProxyPermission', function (): void {
    $sync = app(WorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-auth-guard');
    $workstation = Workstation::query()->findOrFail($created['workstation_id']);

    $guest = User::factory()->create();
    actingAs($guest);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListWorkstations::class)->assertForbidden();
    Livewire::test(ViewWorkstation::class, ['record' => $workstation->id])->assertNotFound();
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])->assertForbidden();

    expect(WorkstationResource::canViewAny())->toBeFalse()
        ->and(WorkstationResource::canView($workstation))->toBeFalse()
        ->and(WorkstationResource::canCreate())->toBeFalse()
        ->and(WorkstationResource::canEdit($workstation))->toBeFalse()
        ->and(WorkstationResource::canDelete($workstation))->toBeFalse()
        ->and(WorkstationResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(Route::has('filament.admin.resources.workstations.create'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.workstations.edit'))->toBeFalse();
});

test('пользователь с ProxyPermission открывает список, регистрирует узел через header action и управляет им', function (): void {
    $operator = desktopUiProxyUser();
    actingAs($operator);

    $route = seedProxymaRoute($operator, 'ui-reg-route', '10.20.1.1', 3128);
    app(CatalogCommands::class)->upsertProfile(new UpsertRouteProfileCommand(
        Uuid::random(),
        TenantKey::system(),
        'stage-detail-ui',
        [new Uuid($route['route_id'])],
        'uniform_random',
        desktopUiActor($operator),
    ));

    Livewire::test(ListWorkstations::class)
        ->assertSuccessful()
        ->callAction('registerWorkstation', data: [
            'name' => 'office-linux-01',
            'route_pool_key' => 'stage-detail-ui',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $workstation = Workstation::query()->where('name', 'office-linux-01')->sole();
    expect($workstation->route_pool_key)->toBe('stage-detail-ui')
        ->and($workstation->enabled)->toBeTrue();

    // Проверка отображения в таблице, отключения/включения и ротации токена.
    $initialHash = $workstation->token_hash;

    Livewire::test(ListWorkstations::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$workstation])
        ->assertSee('office-linux-01')
        ->assertSee('stage-detail-ui')
        ->callTableAction('disable', $workstation)
        ->assertHasNoTableActionErrors();

    expect($workstation->fresh()->enabled)->toBeFalse();

    Livewire::test(ListWorkstations::class)
        ->callTableAction('enable', $workstation)
        ->assertHasNoTableActionErrors()
        ->callTableAction('rotateToken', $workstation)
        ->assertHasNoTableActionErrors()
        ->assertNotified("Токен узла «{$workstation->name}» обновлён");

    $workstation->refresh();
    expect($workstation->enabled)->toBeTrue()
        ->and($workstation->token_hash)->not->toBe($initialHash);

    // Просмотр карточки узла и header actions.
    app(WorkstationSyncService::class)->bindProfile($workstation->id, 'p-one', $route['route_id']);

    Livewire::test(ViewWorkstation::class, ['record' => $workstation->id])
        ->assertSuccessful()
        ->assertSee($workstation->id)
        ->assertSee('office-linux-01')
        ->assertSee('stage-detail-ui')
        ->callAction('startAllProfiles')
        ->assertHasNoActionErrors()
        ->callAction('setAllProfilesDriver', data: ['driver_kind' => 'chromium_cdp'])
        ->assertHasNoActionErrors();

    $binding = ProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'p-one')
        ->sole();

    expect($binding->desiredRunning())->toBeTrue()
        ->and($binding->driverKind())->toBe(DriverKind::ChromiumCdp);

    Livewire::test(ViewWorkstation::class, ['record' => $workstation->id])
        ->callAction('stopAllProfiles')
        ->assertHasNoActionErrors();
    expect($binding->fresh()->desiredRunning())->toBeFalse();

    Livewire::test(ViewWorkstation::class, ['record' => $workstation->id])
        ->callAction('releaseAllProfiles')
        ->assertHasNoActionErrors();
    expect($binding->fresh()->desiredRunning())->toBeNull();
});

test('ProfileBindingsRelationManager отображает привязки, меняет driver_kind и привязывает новый профиль через action', function (): void {
    $operator = desktopUiProxyUser();
    actingAs($operator);

    $route1 = seedProxymaRoute($operator, 'proxy-msk-01', '10.30.0.1', 8081);
    $route2 = seedProxymaRoute($operator, 'proxy-spb-02', '10.30.0.2', 8082);

    $sync = app(WorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-bindings-ui');
    $workstation = Workstation::query()->findOrFail($created['workstation_id']);

    $sync->bindProfile(
        workstationId: $workstation->id,
        profileName: 'profile-a',
        routeRef: $route1['route_id'],
        metadata: ['driver_kind' => 'yandex_mv3'],
    );

    $bindingA = ProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'profile-a')
        ->sole();

    // 1. Рендеринг и переключение driver_kind: yandex_mv3 -> chromium_cdp.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$bindingA])
        ->assertSee('profile-a')
        ->assertSee('Яндекс Браузер (MV3)')
        ->assertSee('proxy-msk-01 (http://10.30.0.1:8081)')
        ->callTableAction('setDriver', $bindingA, data: [
            'driver_kind' => 'chromium_cdp',
        ])
        ->assertHasNoTableActionErrors()
        ->assertSee('Chromium CDP (виртуальный)');

    $bindingA->refresh();
    expect($bindingA->driverKind())->toBe(DriverKind::ChromiumCdp)
        ->and($bindingA->binding_revision)->toBe(2)
        ->and($bindingA->apply_status)->toBe('pending_sync');

    // 2. Привязка нового профиля к свободному маршруту Proxyma через header action.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])
        ->callTableAction('bindProfile', data: [
            'profile_name' => 'profile-cdp-2',
            'driver_kind' => 'chromium_cdp',
            'allow_direct' => false,
            'route_ref' => $route2['route_id'],
        ])
        ->assertHasNoTableActionErrors();

    $bindingB = ProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'profile-cdp-2')
        ->sole();

    expect($bindingB->route_ref)->toBe($route2['route_id'])
        ->and($bindingB->driverKind())->toBe(DriverKind::ChromiumCdp)
        ->and($bindingB->apply_status)->toBe('pending_sync');

    // 3. Управление запуском (Старт / Стоп / Снять управление) и отвязка прокси.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])
        ->assertSee('proxy-spb-02 (http://10.30.0.2:8082)')
        ->callTableAction('startProfile', $bindingB)
        ->assertHasNoTableActionErrors();
    expect($bindingB->fresh()->desiredRunning())->toBeTrue();

    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])
        ->callTableAction('stopProfile', $bindingB)
        ->assertHasNoTableActionErrors();
    expect($bindingB->fresh()->desiredRunning())->toBeFalse();

    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewWorkstation::class,
    ])
        ->callTableAction('releaseProfile', $bindingB)
        ->assertHasNoTableActionErrors()
        ->callTableAction('unbindProfile', $bindingB)
        ->assertHasNoTableActionErrors();

    $bindingB->refresh();
    expect($bindingB->desiredRunning())->toBeNull()
        ->and($bindingB->route_ref)->toBeNull()
        ->and($bindingB->apply_status)->toBe('unbound');
});
