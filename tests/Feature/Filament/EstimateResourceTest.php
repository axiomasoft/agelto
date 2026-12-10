<?php

declare(strict_types=1);

use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\ItemsRelationManager;
use App\Filament\Widgets\WeeklyEstimates;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// PHP-роли зеркалятся в таблицу roles до назначения (class_name → assignRole).

function estimateResourceOperator(): User
{
    $operator = User::factory()->create();
    $operator->assignRole(OperatorRole::class);

    return $operator;
}

test('список смет открывается без колонки помеченных позиций', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    Item::factory()->count(2)->for($estimate)->create();
    Item::factory()->for($estimate)->create([
        'quality' => ['model' => ['reason' => RowQualityReason::Unreadable->value, 'fields' => ['quantity']]],
    ]);

    Livewire::test(ListEstimates::class)
        ->assertSuccessful()
        ->assertTableColumnDoesNotExist('marked_items_count')
        ->assertTableColumnFormattedStateSet('analysis.id', "Анализ #{$estimate->analysis_id}", record: $estimate);
});

test('просмотр сметы доступен оператору по прямой ссылке', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();

    $root = $estimate->sections()->create(['title' => 'Работы по ремонту', 'position' => 1]);
    $subsection = $estimate->sections()->create(['parent_id' => $root->id, 'title' => 'Отделка стен', 'position' => 1]);
    Item::factory()->for($estimate)->create(['section_id' => $subsection->id, 'name' => 'Окраска стен']);
    Item::factory()->for($estimate)->create(['section_id' => null, 'name' => 'Отдельная позиция']);

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->assertSeeHtml('<table class="estimate-grid">')
        ->assertSeeInOrder(['Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Цена за ед.', 'Сумма', 'Отдельная позиция', 'Работы по ремонту', 'Отделка стен', 'Окраска стен']);
});

test('скачивание выгружает позиции выбранной сметы и ведёт на опубликованный архив исходника', function (): void {
    actingAs(estimateResourceOperator());
    $estimate = Estimate::factory()->create();
    $document = $estimate->documentVersion->document;
    $archive = Document::factory()->create([
        'procurement_id' => $document->procurement_id, 'platform_id' => $document->platform_id,
        'source_url' => 'https://zakupki.gov.ru/files/archive.zip',
    ]);
    $document->update(['source_url' => null, 'parent_document_id' => $archive->id]);
    Item::factory()->for($estimate)->create(['name' => '=Текст позиции', 'quantity' => '2.500000']);
    Item::factory()->create(['name' => 'Строка другой сметы']);

    $url = route('filament.admin.procurement.estimates.download', ['estimate' => $estimate->id]);
    Livewire::test(ViewEstimate::class, ['record' => $estimate->id])->assertSeeHtml($url)
        ->assertSeeHtml($archive->source_url)->assertSee('Скачать с площадки (архив)');

    $response = $this->get($url)->assertOk()->assertDownload();
    expect(rawurldecode($response->headers->get('Content-Disposition')))->toContain("Смета-{$estimate->id}.xlsx");
    $path = tempnam(sys_get_temp_dir(), 'estimate-');
    try {
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        $sheet = $book->getSheetByName('Позиции');
        expect($sheet->getHighestDataRow())->toBe(2)
            ->and($sheet->getCell('B2')->getValue())->toBe('=Текст позиции')
            ->and($sheet->getCell('B2')->getDataType())->toBe('s')
            ->and($sheet->getCell('D2')->getValue())->toBe(2.5);
    } finally {
        unlink($path);
    }

    actingAs(User::factory()->create());
    $this->get($url)->assertForbidden();
});

test('недельный график меняет год и показывает пустые недели', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    $procurement = Procurement::factory()->create(['published_at' => '2024-12-17 12:00:00']);
    Estimate::factory()->count(2)->for($procurement)->create(['created_at' => '2025-01-02 12:00:00']);

    $widget = Livewire::withoutLazyLoading()->test(WeeklyEstimates::class)
        ->assertSuccessful()->assertSet('filters.date_basis', 'procurement')
        ->set('filter', '2024');
    $chart = new ReflectionMethod(WeeklyEstimates::class, 'getData');
    $data = $chart->invoke($widget->instance());
    expect($data['datasets'][0]['data'][array_search('16.12', $data['labels'], true)])->toBe(2)
        ->and(array_sum($data['datasets'][0]['data']))->toBe(2);

    $widget->set('filters.date_basis', 'parsing')->assertSet('filter', '2024')->assertDispatched('updateChartData');
    expect(array_sum($chart->invoke($widget->instance())['datasets'][0]['data']))->toBe(0);
    $widget->set('filter', '2025');
    $data = $chart->invoke($widget->instance());
    expect($data['labels'][0])->toBe('01.01')->and($data['datasets'][0]['data'][0])->toBe(2)
        ->and(array_sum($data['datasets'][0]['data']))->toBe(2);
});

test('фильтры ручной проверки и замечаний сохраняют выбранный вариант разбора', function (): void {
    actingAs(estimateResourceOperator());

    $reviewed = Estimate::factory()->verified()->create();
    $unreviewed = Estimate::factory()->create();
    $candidate = Estimate::factory()->verified()->create();
    $candidate->analysis()->update(['superseded_at' => now()]);

    foreach ([$reviewed, $candidate] as $estimate) {
        Item::factory()->for($estimate)->create(['quality' => null]);
        Item::factory()->for($estimate)->create([
            'quality' => ['model' => ['reason' => RowQualityReason::Unreadable->value, 'fields' => ['quantity']]],
        ]);
    }

    Livewire::test(ListEstimates::class)
        ->filterTable('marked_items', true)
        ->assertCanSeeTableRecords([$reviewed])
        ->assertCanNotSeeTableRecords([$candidate, $unreviewed])
        ->filterTable('primary', 'all')
        ->filterTable('verified_at', true)
        ->assertCanSeeTableRecords([$reviewed, $candidate])
        ->filterTable('verified_at', false)
        ->assertCanNotSeeTableRecords([$reviewed, $candidate, $unreviewed])
        ->filterTable('marked_items', false)
        ->assertCanSeeTableRecords([$unreviewed])
        ->filterTable('verified_at', null)
        ->assertCanNotSeeTableRecords([$reviewed, $candidate]);
});

test('фильтр «только помеченные» отбирает ожидаемое множество позиций', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    $clean = Item::factory()->for($estimate)->create(['quality' => null]);
    $marked = Item::factory()->for($estimate)->create([
        'quality' => ['validator' => ['reasons' => [RowQualityReason::NumberingGap->value], 'notes' => ['разрыв нумерации']]],
    ]);

    Livewire::test(ItemsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->filterTable('marked')
        ->assertCanSeeTableRecords([$marked])
        ->assertCanNotSeeTableRecords([$clean]);
});

test('фильтр причины пометки отбирает позиции validator-а', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    $other = Item::factory()->for($estimate)->create([
        'quality' => ['validator' => ['reasons' => [RowQualityReason::NumberingGap->value], 'notes' => ['разрыв нумерации']]],
    ]);
    $requiredFieldMissing = Item::factory()->for($estimate)->create([
        'quality' => ['validator' => ['reasons' => [RowQualityReason::RequiredFieldMissing->value], 'notes' => ['не заполнено обязательное поле «Количество»']]],
    ]);

    Livewire::test(ItemsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->filterTable('quality_reason', RowQualityReason::RequiredFieldMissing->value)
        ->assertCanSeeTableRecords([$requiredFieldMissing])
        ->assertCanNotSeeTableRecords([$other]);
});

test('число запросов списка не растёт с числом позиций сметы', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    Item::factory()->count(3)->for($estimate)->create();

    // Прогрев процессных кэшей (права AzGuard и т.п.) ДО замера — иначе первый рендер платит
    // за холодный кэш, и сравнение считает это ростом от числа позиций.
    Livewire::test(ListEstimates::class)->assertSuccessful();

    DB::enableQueryLog();
    Livewire::test(ListEstimates::class)->assertSuccessful();
    $fewItemsQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    Item::factory()->count(200)->for($estimate)->create();
    DB::flushQueryLog();

    Livewire::test(ListEstimates::class)->assertSuccessful();
    $manyItemsQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($manyItemsQueryCount)->toBe($fewItemsQueryCount);
});

test('фильтр по формату исходного документа отбирает сметы, включая вложенные файлы архивов', function (): void {
    actingAs(estimateResourceOperator());

    $directPdfDoc = Document::factory()->create(['extension' => 'pdf']);
    $directPdfVersion = DocumentVersion::factory()
        ->for($directPdfDoc, 'document')
        ->create(['extension' => 'pdf']);
    $directPdf = Estimate::factory()->create([
        'document_version_id' => $directPdfVersion->id,
        'procurement_id' => $directPdfDoc->procurement_id,
        'platform_id' => $directPdfDoc->platform_id,
    ]);

    $archiveDoc = Document::factory()->create([
        'procurement_id' => $directPdfDoc->procurement_id,
        'platform_id' => $directPdfDoc->platform_id,
        'title' => 'Документация.zip',
        'extension' => 'zip',
    ]);
    $archivedPdfDoc = Document::factory()->create([
        'procurement_id' => $directPdfDoc->procurement_id,
        'platform_id' => $directPdfDoc->platform_id,
        'parent_document_id' => $archiveDoc->id,
        'title' => 'Смета 1.pdf',
        'extension' => 'pdf',
    ]);
    $archivedPdfVersion = DocumentVersion::factory()
        ->for($archivedPdfDoc, 'document')
        ->create(['extension' => 'PDF']);
    $archivedPdf = Estimate::factory()->create([
        'document_version_id' => $archivedPdfVersion->id,
        'procurement_id' => $archivedPdfDoc->procurement_id,
        'platform_id' => $archivedPdfDoc->platform_id,
    ]);

    $xlsxDoc = Document::factory()->create(['extension' => 'xlsx']);
    $xlsxVersion = DocumentVersion::factory()
        ->for($xlsxDoc, 'document')
        ->create(['extension' => 'xlsx']);
    $xlsxEstimate = Estimate::factory()->create([
        'document_version_id' => $xlsxVersion->id,
        'procurement_id' => $xlsxDoc->procurement_id,
        'platform_id' => $xlsxDoc->platform_id,
    ]);

    Livewire::test(ListEstimates::class)
        ->filterTable('document_extension', ['pdf'])
        ->assertCanSeeTableRecords([$directPdf, $archivedPdf])
        ->assertCanNotSeeTableRecords([$xlsxEstimate])
        ->filterTable('document_extension', ['xlsx'])
        ->assertCanSeeTableRecords([$xlsxEstimate])
        ->assertCanNotSeeTableRecords([$directPdf, $archivedPdf]);
});

test('без права на index — 403', function (): void {
    $guest = User::factory()->create();
    actingAs($guest);

    expect(EstimateResource::canViewAny())->toBeFalse();

    get(EstimateResource::getUrl('index'))->assertForbidden();
});
