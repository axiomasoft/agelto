<?php

declare(strict_types=1);

use App\Enums\Organization\ProcurementPartyRole;
use App\Filament\Resources\Organization\Organizations\Pages\ListOrganizations;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Organization\Organization;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementParty;
use App\Models\User;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

test('фильтры справочника учитывают код региона, наличие ИНН и роль в доступной закупке', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $public = Procurement::factory()->create();
    $platform = Platform::factory()->create(['is_public' => false]);
    $private = Procurement::factory()->for(Registry::factory()->for($platform))->create(['platform_id' => $platform->id]);
    $customer = Organization::factory()->create(['region_code' => '77']);
    $winner = Organization::factory()->create(['region_code' => '30', 'inn' => null]);
    $hidden = Organization::factory()->create(['region_code' => '99']);
    foreach ([
        [$customer, $public, ProcurementPartyRole::Customer],
        [$customer, $private, ProcurementPartyRole::Winner],
        [$winner, $public, ProcurementPartyRole::Winner],
        [$hidden, $private, ProcurementPartyRole::Winner],
    ] as [$org, $procurement, $role]) {
        ProcurementParty::factory()->for($org, 'organization')->create(['procurement_id' => $procurement->id, 'role' => $role]);
    }

    $page = Livewire::test(ListOrganizations::class);
    $table = $page->instance()->getTable();
    $regions = $table->getFilter('region_code');
    expect($table->getFiltersFormColumns())->toBe(2)
        ->and($regions)->toBeInstanceOf(SelectFilter::class)
        ->and($regions->getOptions())->toBe([30 => '30', 77 => '77']);

    $page->filterTable('role', ProcurementPartyRole::Winner->value)
        ->assertCanSeeTableRecords([$winner])
        ->assertCanNotSeeTableRecords([$customer, $hidden])
        ->filterTable('region_code', '77')
        ->assertCountTableRecords(0)
        ->removeTableFilter('role')
        ->assertCanSeeTableRecords([$customer])
        ->assertCanNotSeeTableRecords([$winner, $hidden])
        ->removeTableFilter('region_code')
        ->filterTable('has_inn', false)
        ->assertCanSeeTableRecords([$winner])
        ->assertCanNotSeeTableRecords([$customer, $hidden])
        ->filterTable('has_inn', true)
        ->assertCanSeeTableRecords([$customer])
        ->assertCanNotSeeTableRecords([$winner, $hidden]);
});
