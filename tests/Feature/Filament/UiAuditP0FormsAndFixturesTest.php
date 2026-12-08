<?php

declare(strict_types=1);

use App\Enums\Procurement\ProcurementStatus;
use App\Enums\Procurement\StatusMappingApplicability;
use App\Filament\Resources\Procurement\Ai\Fixtures\FixtureResource;
use App\Filament\Resources\Procurement\Ai\Fixtures\Pages\EditFixture;
use App\Filament\Resources\Procurement\Platform\Registries\Pages\EditRegistry;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Pages\CreateStatusMapping;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Pages\EditStatusMapping;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Pages\ListStatusMappings;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Schemas\StatusMappingForm;
use App\Filament\Resources\Procurement\Platform\StatusMappings\Tables\StatusMappingsTable;
use App\Guards\Admin\Roles\OperatorRole;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Ai\Fixture;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
use App\Models\User;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

function uiAuditSuperAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole(SuperAdminRole::class);

    return $user;
}

function uiAuditOperator(): User
{
    $user = User::factory()->create();
    $user->assignRole(OperatorRole::class);

    return $user;
}

test('UI-1: RegistryForm сохраняет 3-уровневые card_url_templates без потерь при редактировании', function (): void {
    actingAs(uiAuditSuperAdmin());

    $nestedSettings = [
        'card_url_templates' => [
            'ea44' => [
                'common' => 'https://zakupki.gov.ru/epz/order/notice/ea44/view/common-info.html?regNumber={regNumber}',
                'documents' => 'https://zakupki.gov.ru/epz/order/notice/ea44/view/documents.html?regNumber={regNumber}',
                'supplier-results' => null,
            ],
            'zk20' => [
                'common' => 'https://zakupki.gov.ru/epz/order/notice/zk20/view/common-info.html?regNumber={regNumber}',
            ],
        ],
        'procedure_url_types' => [
            'ea44' => 'ea44',
            'zk20' => 'zk20',
        ],
    ];

    $registry = Registry::factory()->create([
        'name' => 'ЕИС 44-ФЗ',
        'settings' => $nestedSettings,
    ]);

    Livewire::test(EditRegistry::class, ['record' => $registry->getKey()])
        ->assertSuccessful()
        ->fillForm([
            'name' => 'ЕИС 44-ФЗ (обновлён)',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $registry->refresh();

    expect($registry->name)->toBe('ЕИС 44-ФЗ (обновлён)')
        ->and($registry->settings)->toBe($nestedSettings);
});

test('UI-1: RegistryForm отклоняет невалидный JSON, JSON-список и небезопасные URL-шаблоны', function (): void {
    actingAs(uiAuditSuperAdmin());

    $registry = Registry::factory()->create(['settings' => []]);

    Livewire::test(EditRegistry::class, ['record' => $registry->getKey()])
        ->fillForm(['settings' => '{broken json'])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    Livewire::test(EditRegistry::class, ['record' => $registry->getKey()])
        ->fillForm(['settings' => '["not-an-object"]'])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    Livewire::test(EditRegistry::class, ['record' => $registry->getKey()])
        ->fillForm([
            'settings' => json_encode([
                'card_url_templates' => [
                    'ea44' => [
                        'common' => 'https://user:secret@zakupki.gov.ru/card/{regNumber}',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ])
        ->call('save')
        ->assertHasFormErrors(['settings']);

    Livewire::test(EditRegistry::class, ['record' => $registry->getKey()])
        ->fillForm([
            'settings' => json_encode([
                'card_url_templates' => [
                    'ea44' => [
                        'common' => 'ftp://zakupki.gov.ru/card/{regNumber}',
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ])
        ->call('save')
        ->assertHasFormErrors(['settings']);
});

test('UI-1: EditStatusMapping сохраняет правки без ложной коллизии уникальности, но отклоняет чужой дубликат', function (): void {
    actingAs(uiAuditSuperAdmin());

    $platform = Platform::factory()->create();
    $first = StatusMapping::factory()->forPlatform($platform)->create([
        'source_stage' => 'Подача заявок',
        'canonical_status' => ProcurementStatus::Unknown->value,
    ]);
    StatusMapping::factory()->forPlatform($platform)->create([
        'source_stage' => 'Работа комиссии',
        'canonical_status' => ProcurementStatus::Evaluation->value,
    ]);

    Livewire::test(EditStatusMapping::class, ['record' => $first->getKey()])
        ->assertSuccessful()
        ->fillForm([
            'canonical_status' => ProcurementStatus::Bidding->value,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($first->fresh()->canonical_status)->toBe(ProcurementStatus::Bidding->value);

    $registry = Registry::factory()->for($platform)->create();
    $regFirst = StatusMapping::factory()->for($registry)->create([
        'source_stage' => 'Реестровый этап A',
        'canonical_status' => ProcurementStatus::Unknown->value,
    ]);
    StatusMapping::factory()->for($registry)->create([
        'source_stage' => 'Реестровый этап B',
        'canonical_status' => ProcurementStatus::Completed->value,
    ]);

    Livewire::test(EditStatusMapping::class, ['record' => $regFirst->getKey()])
        ->assertSuccessful()
        ->fillForm([
            'canonical_status' => ProcurementStatus::Evaluation->value,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($regFirst->fresh()->canonical_status)->toBe(ProcurementStatus::Evaluation->value)
        ->and($regFirst->fresh()->registry_id)->toBe($registry->id);

    // Чужой дубликат в том же реестре по-прежнему блокируется на CreateStatusMapping.
    Livewire::test(CreateStatusMapping::class)
        ->fillForm([
            'applicability' => StatusMappingApplicability::Registry->value,
            'selected_platform_id' => $platform->id,
            'registry_id' => $registry->id,
            'source_stage' => 'Реестровый этап B',
            'canonical_status' => ProcurementStatus::Completed->value,
        ])
        ->call('create')
        ->assertHasFormErrors(['source_stage']);
});

test('UI-1: EditStatusMapping блокирует selected_platform_id и не стирает registry_id', function (): void {
    actingAs(uiAuditSuperAdmin());

    $platformA = Platform::factory()->create();
    $platformB = Platform::factory()->create();
    $registryA = Registry::factory()->for($platformA)->create();
    $mapping = StatusMapping::factory()->for($registryA)->create([
        'source_stage' => 'Этап реестра',
        'canonical_status' => ProcurementStatus::Unknown->value,
    ]);

    Livewire::test(EditStatusMapping::class, ['record' => $mapping->getKey()])
        ->assertFormFieldExists('selected_platform_id', function (Select $field): bool {
            expect($field->isDisabled())->toBeTrue();

            return true;
        })
        ->set('data.selected_platform_id', $platformB->id)
        ->fillForm([
            'canonical_status' => ProcurementStatus::Bidding->value,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $mapping->refresh();

    expect($mapping->registry_id)->toBe($registryA->id)
        ->and($mapping->canonical_status)->toBe(ProcurementStatus::Bidding->value);
});

test('UI-1: StatusMappingForm и StatusMappingsTable не выполняют SQL-запросов при сборке схемы/таблицы', function (): void {
    Platform::factory()->count(3)->create();

    DB::flushQueryLog();
    DB::enableQueryLog();

    $editComponent = new EditStatusMapping;
    StatusMappingForm::configure(Schema::make($editComponent));

    $listComponent = new ListStatusMappings;
    StatusMappingsTable::configure(Table::make($listComponent));

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toBeEmpty();
});

test('UI-1: EditFixture открывается без AssertionError и строит record sub-navigation для EditRecord', function (): void {
    actingAs(uiAuditOperator());

    $fixture = Fixture::factory()->create(['title' => 'Эталон для правки']);

    $component = Livewire::test(EditFixture::class, ['record' => $fixture->getKey()])
        ->assertSuccessful();

    $items = FixtureResource::getRecordSubNavigation($component->instance());

    expect($items)->not->toBeEmpty();

    $component
        ->fillForm(['title' => 'Обновлённый эталон'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($fixture->fresh()->title)->toBe('Обновлённый эталон');
});
