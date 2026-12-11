<?php

declare(strict_types=1);

use App\Filament\Resources\Procurement\Network\DesktopWorkstations\DesktopWorkstationResource;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages\ListDesktopWorkstations;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\Pages\ViewDesktopWorkstation;
use App\Filament\Resources\Procurement\Network\DesktopWorkstations\RelationManagers\ProfileBindingsRelationManager;
use App\Guards\Admin\Permissions\ProxyPermission;
use App\Models\Procurement\Network\DesktopProfileBinding;
use App\Models\Procurement\Network\DesktopWorkstation;
use App\Models\User;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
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
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
});

afterEach(function (): void {
    DB::table('prc_desktop_captures')->delete();
    DB::table('prc_desktop_profile_bindings')->delete();
    DB::table('prc_desktop_workstations')->delete();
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

    $sync = app(DesktopWorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-model-check', 'pool-alpha');
    $sync->bindProfile(
        workstationId: $created['workstation_id'],
        profileName: 'prof-1',
        routeId: $route['route_id'],
        metadata: [
            'driver_kind' => 'chromium_cdp',
            'desired_running' => true,
            'allow_direct' => false,
        ],
    );
    $sync->bindProfile(
        workstationId: $created['workstation_id'],
        profileName: 'prof-direct',
        routeId: null,
        metadata: [
            'allow_direct' => true,
        ],
    );

    $workstation = DesktopWorkstation::query()->with('bindings.workstation')->findOrFail($created['workstation_id']);

    expect($workstation->id)->toBe($created['workstation_id'])
        ->and($workstation->enabled)->toBeTrue()
        ->and($workstation->route_profile_key)->toBe('pool-alpha')
        ->and($workstation->toArray())->not->toHaveKey('token_hash')
        ->and($workstation->toJson())->not->toContain($workstation->token_hash)
        ->and($workstation->bindings)->toHaveCount(2);

    $proxyBinding = $workstation->bindings->firstWhere('profile_name', 'prof-1');
    $directBinding = $workstation->bindings->firstWhere('profile_name', 'prof-direct');

    expect($proxyBinding)->toBeInstanceOf(DesktopProfileBinding::class)
        ->and($proxyBinding->workstation->id)->toBe($workstation->id)
        ->and($proxyBinding->binding_revision)->toBe(1)
        ->and($proxyBinding->auto_managed)->toBeFalse()
        ->and($proxyBinding->driverKind())->toBe('chromium_cdp')
        ->and($proxyBinding->desiredRunning())->toBeTrue()
        ->and($proxyBinding->allowDirect())->toBeFalse()
        ->and($directBinding)->toBeInstanceOf(DesktopProfileBinding::class)
        ->and($directBinding->driverKind())->toBe('yandex_mv3')
        ->and($directBinding->desiredRunning())->toBeNull()
        ->and($directBinding->allowDirect())->toBeTrue();
});

test('доступ к ListDesktopWorkstations, ViewDesktopWorkstation и ProfileBindingsRelationManager запрещён (403) без ProxyPermission', function (): void {
    $sync = app(DesktopWorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-auth-guard');
    $workstation = DesktopWorkstation::query()->findOrFail($created['workstation_id']);

    $guest = User::factory()->create();
    actingAs($guest);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListDesktopWorkstations::class)->assertForbidden();
    Livewire::test(ViewDesktopWorkstation::class, ['record' => $workstation->id])->assertNotFound();
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
    ])->assertForbidden();

    expect(DesktopWorkstationResource::canViewAny())->toBeFalse()
        ->and(DesktopWorkstationResource::canView($workstation))->toBeFalse()
        ->and(DesktopWorkstationResource::canCreate())->toBeFalse()
        ->and(DesktopWorkstationResource::canEdit($workstation))->toBeFalse()
        ->and(DesktopWorkstationResource::canDelete($workstation))->toBeFalse()
        ->and(DesktopWorkstationResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(Route::has('filament.admin.resources.procurement.network.desktop-workstations.create'))->toBeFalse()
        ->and(Route::has('filament.admin.resources.procurement.network.desktop-workstations.edit'))->toBeFalse();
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

    Livewire::test(ListDesktopWorkstations::class)
        ->assertSuccessful()
        ->callAction('registerWorkstation', data: [
            'name' => 'office-linux-01',
            'route_profile_key' => 'stage-detail-ui',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $workstation = DesktopWorkstation::query()->where('name', 'office-linux-01')->sole();
    expect($workstation->route_profile_key)->toBe('stage-detail-ui')
        ->and($workstation->enabled)->toBeTrue();

    // Проверка отображения в таблице, отключения/включения и ротации токена.
    $initialHash = $workstation->token_hash;

    Livewire::test(ListDesktopWorkstations::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$workstation])
        ->assertSee('office-linux-01')
        ->assertSee('stage-detail-ui')
        ->callTableAction('disable', $workstation)
        ->assertHasNoTableActionErrors();

    expect($workstation->fresh()->enabled)->toBeFalse();

    Livewire::test(ListDesktopWorkstations::class)
        ->callTableAction('enable', $workstation)
        ->assertHasNoTableActionErrors()
        ->callTableAction('rotateToken', $workstation)
        ->assertHasNoTableActionErrors()
        ->assertNotified("Токен узла «{$workstation->name}» обновлён");

    $workstation->refresh();
    expect($workstation->enabled)->toBeTrue()
        ->and($workstation->token_hash)->not->toBe($initialHash);

    // Просмотр карточки узла и header actions.
    app(DesktopWorkstationSyncService::class)->bindProfile($workstation->id, 'p-one', $route['route_id']);

    Livewire::test(ViewDesktopWorkstation::class, ['record' => $workstation->id])
        ->assertSuccessful()
        ->assertSee($workstation->id)
        ->assertSee('office-linux-01')
        ->assertSee('stage-detail-ui')
        ->callAction('startAllProfiles')
        ->assertHasNoActionErrors()
        ->callAction('setAllProfilesDriver', data: ['driver_kind' => 'chromium_cdp'])
        ->assertHasNoActionErrors();

    $binding = DesktopProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'p-one')
        ->sole();

    expect($binding->desiredRunning())->toBeTrue()
        ->and($binding->driverKind())->toBe('chromium_cdp');

    Livewire::test(ViewDesktopWorkstation::class, ['record' => $workstation->id])
        ->callAction('stopAllProfiles')
        ->assertHasNoActionErrors();
    expect($binding->fresh()->desiredRunning())->toBeFalse();

    Livewire::test(ViewDesktopWorkstation::class, ['record' => $workstation->id])
        ->callAction('releaseAllProfiles')
        ->assertHasNoActionErrors();
    expect($binding->fresh()->desiredRunning())->toBeNull();
});

test('ProfileBindingsRelationManager отображает привязки, меняет driver_kind и привязывает новый профиль через action', function (): void {
    $operator = desktopUiProxyUser();
    actingAs($operator);

    $route1 = seedProxymaRoute($operator, 'proxy-msk-01', '10.30.0.1', 8081);
    $route2 = seedProxymaRoute($operator, 'proxy-spb-02', '10.30.0.2', 8082);

    $sync = app(DesktopWorkstationSyncService::class);
    $created = $sync->registerWorkstation('ws-bindings-ui');
    $workstation = DesktopWorkstation::query()->findOrFail($created['workstation_id']);

    $sync->bindProfile(
        workstationId: $workstation->id,
        profileName: 'profile-a',
        routeId: $route1['route_id'],
        metadata: ['driver_kind' => 'yandex_mv3'],
    );

    $bindingA = DesktopProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'profile-a')
        ->sole();

    // 1. Рендеринг и переключение driver_kind: yandex_mv3 -> chromium_cdp.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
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
    expect($bindingA->driverKind())->toBe('chromium_cdp')
        ->and($bindingA->binding_revision)->toBe(2)
        ->and($bindingA->apply_status)->toBe('pending_sync');

    // 2. Привязка нового профиля к свободному маршруту Proxyma через header action.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
    ])
        ->callTableAction('bindProfile', data: [
            'profile_name' => 'profile-cdp-2',
            'driver_kind' => 'chromium_cdp',
            'allow_direct' => false,
            'route_id' => $route2['route_id'],
        ])
        ->assertHasNoTableActionErrors();

    $bindingB = DesktopProfileBinding::query()
        ->where('workstation_id', $workstation->id)
        ->where('profile_name', 'profile-cdp-2')
        ->sole();

    expect($bindingB->route_id)->toBe($route2['route_id'])
        ->and($bindingB->driverKind())->toBe('chromium_cdp')
        ->and($bindingB->apply_status)->toBe('pending_sync');

    // 3. Управление запуском (Старт / Стоп / Снять управление) и отвязка прокси.
    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
    ])
        ->assertSee('proxy-spb-02 (http://10.30.0.2:8082)')
        ->callTableAction('startProfile', $bindingB)
        ->assertHasNoTableActionErrors();
    expect($bindingB->fresh()->desiredRunning())->toBeTrue();

    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
    ])
        ->callTableAction('stopProfile', $bindingB)
        ->assertHasNoTableActionErrors();
    expect($bindingB->fresh()->desiredRunning())->toBeFalse();

    Livewire::test(ProfileBindingsRelationManager::class, [
        'ownerRecord' => $workstation,
        'pageClass' => ViewDesktopWorkstation::class,
    ])
        ->callTableAction('releaseProfile', $bindingB)
        ->assertHasNoTableActionErrors()
        ->callTableAction('unbindProfile', $bindingB)
        ->assertHasNoTableActionErrors();

    $bindingB->refresh();
    expect($bindingB->desiredRunning())->toBeNull()
        ->and($bindingB->route_id)->toBeNull()
        ->and($bindingB->apply_status)->toBe('unbound');
});
