<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Procurement;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\Document\DocumentPriorityScorer;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    app(ParsingDictionarySeeder::class)->run();
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

test('DocumentPriorityScorer ранжирует native XML > XLSX/ODS > digital PDF > scanned PDF > TZ > generic > DOCX/non-estimate', function (): void {
    $scorer = app(DocumentPriorityScorer::class);

    $nativeGsfx = $scorer->score('structured_xml', 'gsfx', 'ЛСР.gsfx');
    $nativeGge = $scorer->score('structured_xml', 'gge', 'Смета.gge');
    $xlsxEstimate = $scorer->score('text_grid', 'xlsx', 'Локальный сметный расчет №1.xlsx');
    $xlsxKs2 = $scorer->score('text_grid', 'xlsx', 'Акт КС-2 март.xlsx');
    $xlsxVor = $scorer->score('text_grid', 'ods', 'ВОР по объекту.ods');
    $pdfEstimateDigital = $scorer->score('text', 'pdf', 'ЛСР_02-01.pdf', ocrPageRatio: 0.0);
    $pdfEstimateScanned = $scorer->score('text', 'pdf', 'ЛСР_02-01_скан.pdf', ocrPageRatio: 1.0);
    $tzPdf = $scorer->score('text', 'pdf', 'Техническое задание.pdf', ocrPageRatio: 0.0);
    $genericXlsx = $scorer->score('text_grid', 'xlsx', 'Приложение_1.xlsx');
    $genericPdfDigital = $scorer->score('text', 'pdf', 'Приложение_2.pdf', ocrPageRatio: 0.0);
    $genericPdfScanned = $scorer->score('text', 'pdf', 'Приложение_3.pdf', ocrPageRatio: 1.0);
    $contractPdf = $scorer->score('text', 'pdf', 'Проект контракта.pdf', ocrPageRatio: 0.0);
    $docxFile = $scorer->score('text', 'docx', 'Смета_описание.docx');

    expect($nativeGsfx)->toBe(10)
        ->and($nativeGge)->toBe(10)
        ->and($xlsxEstimate)->toBe(20)
        ->and($xlsxKs2)->toBe(20)
        ->and($xlsxVor)->toBe(20)
        ->and($pdfEstimateDigital)->toBeGreaterThan($xlsxEstimate)
        ->and($pdfEstimateScanned)->toBeGreaterThan($pdfEstimateDigital)
        ->and($tzPdf)->toBeGreaterThan($pdfEstimateScanned)
        ->and($genericXlsx)->toBeGreaterThan($tzPdf)
        ->and($genericPdfDigital)->toBeGreaterThan($genericXlsx)
        ->and($genericPdfScanned)->toBeGreaterThan($genericPdfDigital)
        ->and($contractPdf)->toBe(80)
        ->and($docxFile)->toBe(80);
});

test('репозиторий и планировщик выбирают structured_xml > text_grid > text и передают priority в prc_process_work', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $base = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    // 1. Contract DOCX (created first -> lowest version id, priority 80)
    $docContract = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'Проект_контракта.docx', 'extension' => 'docx', 'status' => 'prepared']);
    $revContract = DocumentStorageFixtures::observe(new DocumentHead($docContract->id, 1, null), DocumentStorageFixtures::upload('doc-1', $domain), new SourceDocumentMetadata('Проект_контракта.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', detectedExtension: 'docx'));
    $repContract = DocumentStorageFixtures::upload('contract text', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revContract, $repContract, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revContract->head, $repContract, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov);
    });

    // 2. XLSX KS-2 (priority 20)
    $docXlsx = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'КС-2_объект.xlsx', 'extension' => 'xlsx', 'status' => 'prepared']);
    $revXlsx = DocumentStorageFixtures::observe(new DocumentHead($docXlsx->id, 1, null), DocumentStorageFixtures::upload('doc-2', $domain), new SourceDocumentMetadata('КС-2_объект.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', detectedExtension: 'xlsx'));
    $repXlsx = DocumentStorageFixtures::upload('xlsx grid', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revXlsx, $repXlsx, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revXlsx->head, $repXlsx, $recipe->preparationHash, RepresentationKind::TextGrid, 'complete', 'f', 'text/plain', $cov);
    });

    // 3. Native GSFX having BOTH text and structured_xml representations -> must pick structured_xml (priority 10)
    $docGsfx = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'ЛСР_главная.gsfx', 'extension' => 'gsfx', 'status' => 'prepared']);
    $revGsfx = DocumentStorageFixtures::observe(new DocumentHead($docGsfx->id, 1, null), DocumentStorageFixtures::upload('doc-3', $domain), new SourceDocumentMetadata('ЛСР_главная.gsfx', 'application/xml', detectedExtension: 'gsfx'));
    $repGsfxText = DocumentStorageFixtures::upload('gsfx text fallback', $domain);
    $repGsfxXml = DocumentStorageFixtures::upload('<canonical/>', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revGsfx, $repGsfxText, $repGsfxXml, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revGsfx->head, $repGsfxText, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov);
        app(DocumentRepresentationRepository::class)->storeLocked($revGsfx->head, $repGsfxXml, $recipe->preparationHash, RepresentationKind::StructuredXml, 'complete', 'f', 'application/xml', $cov);
    });

    $backlog = app(AnalysisRepository::class)->preparedPages(1)->current();
    expect($backlog)->toHaveCount(3)
        ->and($backlog[0]->documentId)->toBe($docGsfx->id)
        ->and($backlog[0]->representationKind)->toBe('structured_xml')
        ->and($backlog[1]->documentId)->toBe($docXlsx->id)
        ->and($backlog[1]->representationKind)->toBe('text_grid')
        ->and($backlog[2]->documentId)->toBe($docContract->id)
        ->and($backlog[2]->representationKind)->toBe('text');

    expect(app(AnalysisFeeder::class)->reconcile())->toBe(3);

    expect(DB::table('prc_process_work')->where('document_version_id', $revGsfx->id)->value('priority'))->toBe(10)
        ->and(DB::table('prc_process_work')->where('document_version_id', $revXlsx->id)->value('priority'))->toBe(20)
        ->and(DB::table('prc_process_work')->where('document_version_id', $revContract->id)->value('priority'))->toBe(80);
});

test('AnalysisRepository::preparedPages() оценивает приоритет в SQL ДО LIMIT 50 и не замариновывает сметный PDF за 55 старыми документами', function (): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $recipe = (new AnalysisRecipeFactory)->make(
        AiFixtures::recipe()->preparationHash,
        AiFixtures::recipe()->llm,
        new CoverageStrategy(8, 1),
    );
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    // Insert 55 older generic PDFs first (lower version_id, priority 54).
    for ($i = 1; $i <= 55; $i++) {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => "Приложение_{$i}.pdf",
            'extension' => 'pdf',
            'status' => 'prepared',
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload("generic-{$i}", $domain),
            new SourceDocumentMetadata("Приложение_{$i}.pdf", 'application/pdf', detectedExtension: 'pdf'),
        );
        $rep = DocumentStorageFixtures::upload("generic-repr-{$i}", $domain);
        app(ProcessTransaction::class)->run(function () use ($domain, $rev, $rep, $recipe, $cov): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $rep, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov, ['ocr_page_ratio' => 0.0]);
        });
    }

    // Insert 56th document: high-priority digital estimate PDF (priority 24).
    $highDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР_02-01-01_главная.pdf',
        'extension' => 'pdf',
        'status' => 'prepared',
    ]);
    $highRev = DocumentStorageFixtures::observe(
        new DocumentHead($highDoc->id, 1, null),
        DocumentStorageFixtures::upload('high-estimate-pdf', $domain),
        new SourceDocumentMetadata('ЛСР_02-01-01_главная.pdf', 'application/pdf', detectedExtension: 'pdf'),
    );
    $highRep = DocumentStorageFixtures::upload('high-estimate-repr', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $highRev, $highRep, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($highRev->head, $highRep, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov, ['ocr_page_ratio' => 0.0]);
    });

    $backlog = app(AnalysisRepository::class)->preparedPages(1)->current();
    expect($backlog)->toHaveCount(50)
        ->and($backlog[0]->documentId)->toBe($highDoc->id)
        ->and($backlog[0]->documentTitle)->toBe('ЛСР_02-01-01_главная.pdf');
});

test('снимок всех классов приоритета совпадает с правилами оценщика для валидных метаданных', function (): void {
    $cases = [
        ['Файл', RepresentationKind::StructuredXml, null, 10],
        ['ЛСР.xlsx', RepresentationKind::TextGrid, null, 20],
        ['ЛСР.ODS', RepresentationKind::Text, null, 20, ' . '],
        ['Смета.pdf', RepresentationKind::Text, 0.5, 24],
        ['Договор_ВОР2.pdf', RepresentationKind::Text, 0.1, 24],
        ['ВОР.PDF', RepresentationKind::Text, '5.01e-1', 28],
        ['[ТЗ]_объект.ods', RepresentationKind::TextGrid, null, 33],
        ['tz-объект.pdf', RepresentationKind::Text, null, 35],
        ['Техзадание.pdf', RepresentationKind::Text, 1, 37],
        ['Приложение', RepresentationKind::TextGrid, null, 50],
        ['Приложение.pdf', RepresentationKind::Text, null, 54],
        ['Пример.pdf', RepresentationKind::Text, null, 54],
        ['Квалификация.pdf', RepresentationKind::Text, null, 54],
        ['Приложение.PDF', RepresentationKind::Text, 0.501, 58],
        ['Договор.pdf', RepresentationKind::Text, 0.8, 80],
        ['Смета.DOCX', RepresentationKind::Text, null, 80],
    ];
    $expected = [];
    $scorer = app(DocumentPriorityScorer::class);
    foreach ($cases as $case) {
        [$title, $kind, $ratio, $priority] = $case;
        $extension = $case[4] ?? null;
        $document = Document::factory()->create(['title' => $title, 'extension' => $extension]);
        $version = DocumentVersion::factory()->create(['document_id' => $document->id]);
        DocumentRepresentation::factory()->create([
            'document_version_id' => $version->id, 'kind' => $kind, 'coverage_manifest' => '{"complete":true}',
            'meta' => ['ocr_page_ratio' => $ratio],
        ]);
        $expected[$version->id] = $priority;
        expect($scorer->score($kind->value, $extension, $title, $ratio === null ? null : (float) $ratio))->toBe($priority);
    }

    $repository = app(AnalysisRepository::class);
    $candidates = $repository->preparedPages(1)->current();
    expect(array_column($candidates, 'priority', 'documentVersionId'))->toBe($expected);

    Document::query()->whereKey($candidates[0]->documentId)->update(['removed_at' => now()]);
    $remaining = $repository->preparedPages(1)->current();
    expect(array_column($remaining, 'documentVersionId'))->toBe(array_slice(array_keys($expected), 1))
        ->and(array_column(array_slice($remaining, 0, 3), 'priority'))->toBe([20, 20, 24]);
});

test('словарь фиксируется до конца прохода и его произвольные значения ищутся буквально', function (): void {
    [, $first] = PageRuntimeFixtures::preparedBacklog(51);
    DB::table('prc_documents')->update(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    DB::table('prc_documents')->where('id', $first)->update(['title' => 'Акт_.*.pdf']);
    $entry = ParsingDictionaryEntry::query()->where('canonical_key', 'high_priority_estimate')->sole();
    $original = $entry->aliases;
    try {
        $entry->update(['aliases' => ['.*']]);
        $scorer = app(DocumentPriorityScorer::class);
        $repository = app(AnalysisRepository::class);
        $pages = $repository->preparedPages(2);
        $page = $pages->current();
        expect($scorer->score('text', 'pdf', 'Акт_.*.pdf'))->toBe(24)
            ->and($scorer->score('text', 'pdf', 'Приложение.pdf'))->toBe(54)
            ->and($page[0]->priority)->toBe(24)
            ->and($page[49]->priority)->toBe(54);

        $entry->update(['aliases' => ['Приложение']]);
        $pages->next();
        $next = $repository->preparedPages(1)->current()[0];
        expect(array_column($pages->current(), 'priority'))->toBe([54])
            ->and($next->priority)->toBe(24)
            ->and($next->documentTitle)->toBe('Приложение.pdf');
    } finally {
        $entry->update(['aliases' => $original]);
    }
});

test('повреждённое значение доли OCR не прерывает выбор остальных документов', function (): void {
    $document = Document::factory()->create(['title' => 'Приложение.pdf', 'extension' => 'pdf']);
    $version = DocumentVersion::factory()->create(['document_id' => $document->id]);
    DocumentRepresentation::factory()->create([
        'document_version_id' => $version->id, 'kind' => RepresentationKind::Text,
        'coverage_manifest' => '{"complete":true}', 'meta' => ['ocr_page_ratio' => str_repeat('9', 400)],
    ]);
    $other = DocumentVersion::factory()->create();
    DocumentRepresentation::factory()->create([
        'document_version_id' => $other->id, 'kind' => RepresentationKind::StructuredXml, 'coverage_manifest' => '{"complete":true}',
    ]);
    expect(array_column(app(AnalysisRepository::class)->preparedPages(1)->current(), 'priority', 'documentVersionId'))
        ->toBe([$other->id => 10, $version->id => 54]);
});
