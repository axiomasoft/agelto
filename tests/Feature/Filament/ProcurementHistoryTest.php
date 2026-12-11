<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\ProcurementEventType;
use App\Enums\Procurement\ProcurementStatus;
use App\Filament\Resources\Procurement\Procurements\Pages\ListProcurements;
use App\Filament\Resources\Procurement\Procurements\Pages\ViewProcurement;
use App\Filament\Resources\Procurement\Procurements\Related\DocumentsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\EventsRelationManager;
use App\Filament\Resources\Procurement\Procurements\RelationManagers\RevisionsRelationManager;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Procurement;
use App\Models\Procurement\ProcurementEvent;
use App\Models\Procurement\ProcurementRevision;
use App\Models\User;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
});

test('вкладка событий показывает записи закупки в окне по умолчанию', function (): void {
    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(10)]);
    $recent = ProcurementEvent::factory()->for($procurement)->create([
        'event_type' => ProcurementEventType::StatusChanged,
        'field' => 'status',
        'old_value' => 'bidding',
        'new_value' => 'evaluation',
        'occurred_at' => now()->subDay(),
    ]);
    $old = ProcurementEvent::factory()->for($procurement)->create(['occurred_at' => now()->subDays(91)]);

    Livewire::test(EventsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])
        ->assertCanSeeTableRecords([$recent])
        ->assertSee('Изменился статус')
        ->assertSee('Работа комиссии')
        ->assertCanNotSeeTableRecords([$old]);
});

test('вкладка редакций показывает записи закупки', function (): void {
    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(10)]);
    $revision = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'detected_at' => now()->subDay(),
    ]);

    Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->assertCanSeeTableRecords([$revision]);
});

test('сравнение с предыдущей редакцией показывает изменённые поля', function (): void {
    $procurement = Procurement::factory()->create(['published_at' => now()->subDays(10)]);
    ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 1,
        'snapshot' => ['title' => 'Было', 'currency' => 'RUB'],
        'detected_at' => now()->subDays(2),
    ]);
    $revision = ProcurementRevision::factory()->for($procurement)->create([
        'revision_number' => 2,
        'snapshot' => ['title' => 'Стало', 'currency' => 'RUB'],
        'detected_at' => now()->subDay(),
    ]);

    $component = Livewire::test(RevisionsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->mountTableAction('comparePrevious', record: $revision);

    $content = $component->instance()->getMountedAction()?->getModalContent();

    expect((string) $content)
        ->toContain('Наименование')
        ->toContain('Было')
        ->toContain('Стало')
        ->not->toContain('Валюта');
});

test('карточка закупки без истории рендерится без ошибки', function (): void {
    $procurement = Procurement::factory()->create();

    Livewire::test(ViewProcurement::class, ['record' => $procurement->getKey()])
        ->assertSuccessful()
        ->assertSee('Документы')
        ->assertSee('События')
        ->assertSee('Редакции')
        ->assertSee('Наблюдаемая длительность')
        ->assertSee('идёт');
});

test('витрина истории не содержит действий мутации', function (): void {
    $relationManagers = [
        app_path('Filament/Resources/Procurement/Procurements/RelationManagers/EventsRelationManager.php'),
        app_path('Filament/Resources/Procurement/Procurements/RelationManagers/RevisionsRelationManager.php'),
    ];

    foreach ($relationManagers as $relationManager) {
        expect(file_get_contents($relationManager))
            ->not->toContain('CreateAction')
            ->not->toContain('EditAction')
            ->not->toContain('DeleteAction')
            ->not->toContain('DeleteBulkAction')
            ->not->toContain('->form(');
    }
});

test('название и статус закупки видны в списке', function (): void {
    $procurement = Procurement::factory()->create([
        'title' => 'Ремонт школьной кровли',
        'status' => ProcurementStatus::Completed,
    ]);

    Livewire::test(ListProcurements::class)
        ->searchTable('Школьной')
        ->assertCanSeeTableRecords([$procurement])
        ->assertSee('Ремонт школьной кровли')
        ->assertSee('Завершена')
        ->assertDontSee('Приём до')
        ->assertDontSee('Редакций');
});

test('вкладка документов показывает файлы выбранной закупки и состояние обработки', function (): void {
    $procurement = Procurement::factory()->create();
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Локальная смета на ремонт',
        'status' => DocumentStatus::Discovered,
    ]);
    $other = Document::factory()->create();

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])
        ->assertCanSeeTableRecords([$document])
        ->assertCanNotSeeTableRecords([$other])
        ->assertSee('Локальная смета на ремонт')
        // The status column is toggled hidden by default to keep the tab compact.
        ->toggleAllTableColumns()
        ->assertSee('Не скачан');
});

test('вкладка документов закрыта пользователю без доступа к закупке', function (): void {
    $procurement = Procurement::factory()->create();
    actingAs(User::factory()->create());

    Livewire::test(DocumentsRelationManager::class, [
        'ownerRecord' => $procurement,
        'pageClass' => ViewProcurement::class,
    ])->assertForbidden();
});

test('закупки фильтруются по реестру, площадке, дате, статусу и цене', function (): void {
    $record = Procurement::factory()->create([
        'published_at' => '2026-03-20 14:40:00',
        'initial_price' => '100000.00',
        'status' => ProcurementStatus::Completed,
    ]);
    $other = Procurement::factory()->create([
        'registry_id' => $record->registry_id,
        'platform_id' => $record->platform_id,
        'published_at' => '2026-03-21 09:00:00',
        'initial_price' => '200000.00',
        'status' => ProcurementStatus::Bidding,
    ]);
    $otherRegistry = Procurement::factory()->create([
        'registry_id' => Registry::factory(),
        'published_at' => '2026-03-20 12:00:00',
        'initial_price' => '100000.00',
        'status' => ProcurementStatus::Completed,
    ]);

    Livewire::test(ListProcurements::class)
        ->filterTable('registry_id', [$record->registry_id])
        ->filterTable('platform_id', [$record->platform_id])
        ->filterTable('published_at', ['from' => '2026-03-20', 'until' => '2026-03-20'])
        ->filterTable('status', [ProcurementStatus::Completed->value])
        ->filterTable('initial_price', ['min' => '100000', 'max' => '100000'])
        ->assertCanSeeTableRecords([$record])
        ->assertCanNotSeeTableRecords([$other, $otherRegistry]);
});

test('счётчики вкладок показывают все доступные документы, события и редакции закупки', function (): void {
    $procurement = Procurement::factory()->create();
    Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id]);
    Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => Platform::factory()->create(['is_public' => false])->id,
    ]);
    ProcurementEvent::factory()->for($procurement)->create();
    ProcurementEvent::factory()->for($procurement)->create(['occurred_at' => now()->subDays(100)]);
    ProcurementRevision::factory()->for($procurement)->create();

    $component = Livewire::test(ViewProcurement::class, ['record' => $procurement->id])->assertSuccessful();

    expect(DocumentsRelationManager::getTabComponent($procurement, ViewProcurement::class)->getBadge())->toBe('1')
        ->and(EventsRelationManager::getTabComponent($procurement, ViewProcurement::class)->getBadge())->toBe('2')
        ->and(RevisionsRelationManager::getTabComponent($procurement, ViewProcurement::class)->getBadge())->toBe('1')
        ->and($component->instance()->getContentTabComponent()->getBadge())->toBeNull();
});
