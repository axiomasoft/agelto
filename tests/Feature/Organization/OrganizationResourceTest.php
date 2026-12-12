<?php

declare(strict_types=1);

use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Organization\Organizations\OrganizationResource;
use App\Filament\Resources\Organization\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organization\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organization\Organizations\RelationManagers\ProcurementsRelationManager;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Organization\Organization;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementParty;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

test('аналитик ищет организацию по ИНН и видит вкладку закупок в карточке', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $organization = Organization::factory()->create(['inn' => '7701002345']);
    $other = Organization::factory()->create();
    $procurement = Procurement::factory()->create();
    ProcurementParty::factory()->for($organization)->create(['procurement_id' => $procurement->id]);
    ProcurementParty::factory()->for($other, 'organization')->create(['procurement_id' => $procurement->id]);

    Livewire::test(ListOrganizations::class)
        ->assertCanSeeTableRecords([$organization, $other])
        ->searchTable('7701002345')
        ->assertCanSeeTableRecords([$organization])
        ->assertCanNotSeeTableRecords([$other]);

    $this->get(OrganizationResource::getUrl('view', ['record' => $organization]))
        ->assertOk()
        ->assertSee($organization->inn)
        ->assertSeeLivewire(ProcurementsRelationManager::class);
    expect(array_keys(OrganizationResource::getPages()))->toBe(['index', 'view']);
});

test('вкладка закупок организации объединяет роли и фильтрует доступные закупки', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    $owner = Organization::factory()->create();
    $completed = Procurement::factory()->create(['status' => ProcurementStatus::Completed]);
    $bidding = Procurement::factory()->create(['status' => ProcurementStatus::Bidding]);
    $unrelated = Procurement::factory()->create();
    $platform = Platform::factory()->create(['is_public' => false]);
    $hidden = Procurement::factory()->for(Registry::factory()->for($platform))->create(['platform_id' => $platform->id]);
    foreach ([[$completed, ProcurementPartyRole::Customer], [$completed, ProcurementPartyRole::Guarantor],
        [$bidding, ProcurementPartyRole::Participant], [$hidden, ProcurementPartyRole::Customer]] as [$record, $role]) {
        ProcurementParty::factory()->for($owner)->create(['procurement_id' => $record->id, 'role' => $role]);
    }
    $component = Livewire::test(ProcurementsRelationManager::class, [
        'ownerRecord' => $owner, 'pageClass' => ViewOrganization::class,
    ]);
    $component->assertCanSeeTableRecords([$completed, $bidding])
        ->assertCanNotSeeTableRecords([$unrelated, $hidden])
        ->assertCountTableRecords(2)
        ->assertSee(ProcurementResource::getUrl('view', ['record' => $completed]))
        ->filterTable('status', [ProcurementStatus::Completed->value])
        ->assertCanSeeTableRecords([$completed])
        ->assertCanNotSeeTableRecords([$bidding]);
    expect($component->instance()->isReadOnly())->toBeTrue()
        ->and($component->instance()->getTable()->getFilter('organization_id'))->toBeNull();
});

test('справочник ограничивает список и прямую ссылку видимостью закупки и правами пользователя', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $privatePlatform = Platform::factory()->create(['is_public' => false]);
    $privateRegistry = Registry::factory()->for($privatePlatform)->create();
    $privateProcurement = Procurement::factory()->for($privateRegistry)->create();
    $hidden = Organization::factory()->create();
    $visible = Organization::factory()->create();
    ProcurementParty::factory()->for($hidden, 'organization')->create(['procurement_id' => $privateProcurement->id]);
    ProcurementParty::factory()->for($visible, 'organization')->create();

    Livewire::test(ListOrganizations::class)
        ->assertCanSeeTableRecords([$visible])
        ->assertCanNotSeeTableRecords([$hidden]);
    $this->get(OrganizationResource::getUrl('view', ['record' => $hidden]))->assertNotFound();
    Livewire::test(ProcurementsRelationManager::class, [
        'ownerRecord' => $hidden, 'pageClass' => ViewOrganization::class,
    ])->assertForbidden();

    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);
    $this->get(OrganizationResource::getUrl())->assertForbidden();
    $this->get(OrganizationResource::getUrl('view', ['record' => $visible]))->assertNotFound();
    Livewire::test(ProcurementsRelationManager::class, [
        'ownerRecord' => $visible, 'pageClass' => ViewOrganization::class,
    ])->assertForbidden();
});
