<?php

declare(strict_types=1);

use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\Pages\ListEstimates;
use App\Filament\Resources\Procurement\Estimates\Pages\ViewEstimate;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\CandidateRunsRelationManager;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\Procurement\Estimates\RelationManagers\SiblingDocumentsRelationManager;
use App\Filament\Widgets\WeeklyEstimates;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Policies\Procurement\EstimatePolicy;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Procurement;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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

test('смежные документы отображаются для сметы из архива без столбца Закупка', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    $document = $estimate->documentVersion->document;
    $archive = Document::factory()->create([
        'procurement_id' => $document->procurement_id,
        'platform_id' => $document->platform_id,
        'title' => 'Архив документации.zip',
        'extension' => 'zip',
    ]);
    $document->update(['parent_document_id' => $archive->id]);

    $sibling = Document::factory()->create([
        'procurement_id' => $document->procurement_id,
        'platform_id' => $document->platform_id,
        'parent_document_id' => $archive->id,
        'title' => 'Смежный документ.pdf',
        'extension' => 'pdf',
    ]);
    $unrelated = Document::factory()->create([
        'procurement_id' => $document->procurement_id,
        'platform_id' => $document->platform_id,
        'parent_document_id' => null,
        'title' => 'Отдельный документ.pdf',
        'extension' => 'pdf',
    ]);

    $estimate->refresh();

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->assertSee('Смежные документы');

    Livewire::test(SiblingDocumentsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$document, $sibling])
        ->assertCanNotSeeTableRecords([$unrelated])
        ->assertTableColumnExists('title')
        ->assertTableColumnDoesNotExist('procurement.title');
});

test('смежные документы скрыты если документ сметы не из архива', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();
    $estimate->documentVersion->document->update(['parent_document_id' => null]);
    $estimate->refresh();

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->assertDontSee('Смежные документы');
});

test('ViewEstimate отображает raw_fields, offers, provenance, различает 0/пусто/null, переключатели режимов и экранирует XSS', function (): void {
    actingAs(estimateResourceOperator());

    $estimate = Estimate::factory()->create();

    $problemItem = Item::factory()->for($estimate)->create([
        'row_index' => 1,
        'name' => 'Поставка кабеля ВВГнг',
        'unit' => '',
        'quantity' => '0.000000',
        'unit_price_base' => null,
        'total_price_base' => null,
        'index_code' => null,
        'index_value' => null,
        'unit_price_curr' => '150.000000',
        'total_price_curr' => null,
        'quality' => [
            'model' => [
                'reason' => RowQualityReason::Unreadable->value,
                'fields' => ['quantity', 'total_price_curr'],
            ],
        ],
        'attributes' => [
            'supplier_name' => 'ООО КабельСнаб',
            'inn' => '7701234567',
            'prices' => [
                'offer_without_vat' => '125.50',
                'offer_with_vat' => '150.60',
            ],
            'raw_fields' => [
                'Manufacturer' => 'Завод Электро <script>alert("rf")</script>',
                'Delivery' => ['Region' => 'Москва'],
            ],
            'offers' => [
                [
                    'supplier_name' => 'ООО КабельСнаб <script>alert("sup")</script>',
                    'inn' => '7701234567',
                    'kpp' => '770101001',
                    'offer_date' => '2026-04-01',
                    'winner' => true,
                    'offer_without_vat' => '125.50',
                    'offer_with_vat' => '150.60',
                    'transport_cost' => '10.00',
                    'zsr_cost' => '2.50',
                ],
                [
                    'supplier_name' => 'ООО Альтернатива',
                    'winner' => false,
                    'offer_with_vat' => '180.00',
                ],
            ],
        ],
    ]);

    DB::table('prc_estimate_items')
        ->where('id', $problemItem->id)
        ->update([
            'analysis_provenance' => json_encode(['source_location' => 'gge:item:1 <script>alert("loc")</script>'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'analysis_provenance_schema_version' => 2,
        ]);

    Livewire::test(ViewEstimate::class, ['record' => $estimate->getKey()])
        ->assertSuccessful()
        ->assertSee('С исходными значениями (1)')
        ->assertSee('Только проблемы (1)')
        ->assertSee('Показать все колонки')
        ->assertSee('(пусто)')
        ->assertSeeHtml('estimate-val-zero')
        ->assertSeeHtml('estimate-val-null')
        ->assertSeeHtml('estimate-cell-issue')
        ->assertSee('Исходные поля документа')
        ->assertSee('Delivery.Region')
        ->assertSee('Завод Электро')
        ->assertSee('Коммерческие предложения поставщиков')
        ->assertSee('ООО КабельСнаб')
        ->assertSee('7701234567 / 770101001')
        ->assertSee('ООО Альтернатива')
        ->assertSee('Источник в документе')
        ->assertSee('gge:item:1')
        ->assertDontSee('<script>alert("rf")</script>', escape: false)
        ->assertDontSee('<script>alert("sup")</script>', escape: false)
        ->assertDontSee('<script>alert("loc")</script>', escape: false);
});

test('ViewEstimate не делает N+1 запросов при большом числе позиций с raw_fields и offers', function (): void {
    actingAs(estimateResourceOperator());

    $createWithItems = static function (int $count): Estimate {
        $estimate = Estimate::factory()->create();
        for ($i = 1; $i <= $count; $i++) {
            $item = Item::factory()->for($estimate)->create([
                'row_index' => $i,
                'attributes' => [
                    'raw_fields' => ['TagA' => 'Val '.$i, 'TagB' => 'Info '.$i],
                    'offers' => [['supplier_name' => 'Поставщик '.$i, 'offer_with_vat' => '100.00']],
                ],
            ]);
            DB::table('prc_estimate_items')
                ->where('id', $item->id)
                ->update([
                    'analysis_provenance' => json_encode(['source_location' => "gge:item:{$i}"], JSON_THROW_ON_ERROR),
                    'analysis_provenance_schema_version' => 2,
                ]);
        }

        return $estimate->refresh();
    };

    $small = $createWithItems(2);
    $large = $createWithItems(40);

    // Прогрев кэшей AzGuard и Filament до замера.
    Livewire::test(ViewEstimate::class, ['record' => $small->getKey()])->assertSuccessful();

    DB::flushQueryLog();
    DB::enableQueryLog();
    Livewire::test(ViewEstimate::class, ['record' => $small->getKey()])->assertSuccessful();
    $smallQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    Livewire::test(ViewEstimate::class, ['record' => $large->getKey()])->assertSuccessful();
    $largeQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeQueries)->toBe($smallQueries);
});

test('CandidateRunsRelationManager viewNotes авторизуется через estimate.view_notes для Operator и Analyst и запрещён без права', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $estimate = Estimate::factory()->create([
        'validation_notes' => ['Проверка итога по разделу 1'],
    ]);
    $version = $estimate->documentVersion;
    $representation = DocumentRepresentation::factory()->for($version, 'version')->create();
    $runId = (string) Str::uuid7();

    $recipeHashHex = hash('sha256', "notes-run-{$runId}");
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), '{}'::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipeHashHex],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs
            (id, document_version_id, representation_id, representation_hash, recipe_schema_version,
             recipe_hash, generation, expected_document_head_generation, expected_analysis_generation,
             requested_reason, publication_status)
         SELECT ?, ?, r.id, r.content_hash, 1, decode(?, 'hex'), 1, 1, 1, 'view-notes-test', 'pending'
         FROM prc_document_representations r
         WHERE r.id = ?",
        [$runId, $version->id, $recipeHashHex, $representation->id],
    );
    DB::table('prc_estimates')->where('id', $estimate->id)->update([
        'analysis_id' => null,
        'analysis_run_id' => $runId,
    ]);
    $estimate->refresh();
    $run = AnalysisRun::query()->findOrFail($runId);

    $operator = estimateResourceOperator();
    actingAs($operator);
    $operatorMounted = Livewire::test(CandidateRunsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->assertSuccessful()
        ->assertTableActionVisible('viewNotes', $run)
        ->mountTableAction('viewNotes', $run);

    expect((string) $operatorMounted->instance()->getMountedAction()?->getModalContent())
        ->toContain('Проверка итога по разделу 1');

    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    $analystMounted = Livewire::test(CandidateRunsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->assertSuccessful()
        ->assertTableActionVisible('viewNotes', $run)
        ->mountTableAction('viewNotes', $run);

    expect((string) $analystMounted->instance()->getMountedAction()?->getModalContent())
        ->toContain('Проверка итога по разделу 1');

    $viewOnly = User::factory()->create();
    $viewOnly->grantPermission(EstimatePermission::ViewAny);
    $viewOnly->grantPermission(EstimatePermission::View);
    actingAs($viewOnly);

    expect((new EstimatePolicy)->viewNotes($viewOnly, $run))->toBeFalse();

    Livewire::test(CandidateRunsRelationManager::class, [
        'ownerRecord' => $estimate,
        'pageClass' => ViewEstimate::class,
    ])
        ->assertSuccessful()
        ->assertTableActionHidden('viewNotes', $run);
});
