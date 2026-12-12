<?php

declare(strict_types=1);

use App\Enums\Organization\ProcurementPartyRole;
use App\Filament\Resources\Procurement\Procurements\Pages\ListProcurements;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Organization\Organization;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementParty;
use App\Models\User;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
});

test('поиск организаций по названию и ИНН загружает только видимые варианты после ввода', function (): void {
    $public = Procurement::factory()->create();
    $platform = Platform::factory()->create(['is_public' => false]);
    $private = Procurement::factory()->for(Registry::factory()->for($platform))->create(['platform_id' => $platform->id]);
    $org = Organization::factory()->create([
        'full_name' => 'Объединение Ремонтных Мастерских', 'short_name' => 'ОРМ', 'inn' => '7701234567', 'kpp' => '775001001',
    ]);
    $hidden = Organization::factory()->create(['full_name' => 'Объединение скрытое', 'inn' => '7701234568']);
    ProcurementParty::factory()->for($org)->create(['procurement_id' => $public->id]);
    ProcurementParty::factory()->for($hidden)->create(['procurement_id' => $private->id]);

    $page = Livewire::test(ListProcurements::class)->assertSuccessful();
    $field = $page->instance()->getTable()->getFiltersForm()->getComponentByStatePath('organization_id.value');
    expect($field)->toBeInstanceOf(Select::class)
        ->and($field->isPreloaded())->toBeFalse()
        ->and($field->getOptions())->toBe([])
        ->and($field->getSearchResults('об'))->toBe([])
        ->and($field->getSearchResults('%%%'))->toBe([]);
    $expected = [$org->id => 'ОРМ · ИНН 7701234567 · КПП 775001001'];
    foreach (['Объединение', 'ОРМ', '770123'] as $term) {
        expect($field->getSearchResults($term))->toBe($expected);
    }

    $page->filterTable('organization_id', (string) $hidden->id)
        ->assertCountTableRecords(0)
        ->assertDontSee('Объединение скрытое');
});

test('закупки фильтруются по любой роли организации без дублей и ограничение снимается', function (): void {
    $org = Organization::factory()->create(['short_name' => 'СТРОЙМОНТАЖ']);
    $first = Procurement::factory()->create();
    $second = Procurement::factory()->create();
    $other = Procurement::factory()->create();
    foreach ([[$first, ProcurementPartyRole::Participant], [$first, ProcurementPartyRole::Guarantor], [$second, ProcurementPartyRole::Customer]] as [$record, $role]) {
        ProcurementParty::factory()->for($org)->create(['procurement_id' => $record->id, 'role' => $role]);
    }

    Livewire::withQueryParams(['filters' => ['organization_id' => ['value' => (string) $org->id]]])
        ->test(ListProcurements::class)
        ->assertSee('Организация: СТРОЙМОНТАЖ')
        ->assertCanSeeTableRecords([$first, $second])
        ->assertCanNotSeeTableRecords([$other])
        ->assertCountTableRecords(2)
        ->removeTableFilter('organization_id')
        ->assertCanSeeTableRecords([$other]);
});
