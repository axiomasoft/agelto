<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Filament\Support\AdminPresentation;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\Dedup\DocumentSiblingRepository;
use App\Repositories\Procurement\Document\DocumentCatalogRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentVersionRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Estimate\Dedup\EstimateSiblingRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\ProcurementSiblingDeduplicator;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('document-processing', 'analysis-execution');

/** @return list<int> */
function activeCanonicalEstimateIds(int $procurementId): array
{
    $rows = app(ProcessTransaction::class)->run(fn () => app(EstimateSiblingRepository::class)->lockEstimateCandidates($procurementId));
    $ids = [];
    foreach ($rows as $row) {
        if ($row->nullableInt('duplicate_of_estimate_id') === null) {
            $ids[] = $row->int('id');
        }
    }

    return $ids;
}

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

test('ProcurementSiblingDeduplicator нормализует имена файлов и выстраивает матрицу приоритетов форматов', function (): void {
    expect(ProcurementSiblingDeduplicator::normalizeStem('ЛСР 02-01-01 (1).pdf', 'pdf'))
        ->toBe('лср 02 01 01')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('ЛСР_02-01-01_ред2_2026-03-15 (2).gsfx', 'gsfx'))
        ->toBe('лср 02 01 01')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Смета_№1_копия.xlsx', 'xlsx'))
        ->toBe('смета №1')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Estimate-12345678.xlsx', 'xlsx'))
        ->toBe('estimate 12345678')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Estimate-87654321.pdf', 'pdf'))
        ->toBe('estimate 87654321')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Estimate-12345678.xlsx', 'xlsx'))
        ->not->toBe(ProcurementSiblingDeduplicator::normalizeStem('Estimate-87654321.pdf', 'pdf'))
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Bridge works (12345678).xlsx', 'xlsx'))
        ->toBe('bridge works (12345678)')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Bridge works (87654321).pdf', 'pdf'))
        ->toBe('bridge works (87654321)')
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Bridge works (12345678).xlsx', 'xlsx'))
        ->not->toBe(ProcurementSiblingDeduplicator::normalizeStem('Bridge works (87654321).pdf', 'pdf'))
        ->and(ProcurementSiblingDeduplicator::normalizeStem('Bridge works (копия).pdf', 'pdf'))
        ->toBe('bridge works');

    expect(ProcurementSiblingDeduplicator::formatPriority('gge'))->toBe(1)
        ->and(ProcurementSiblingDeduplicator::formatPriority('xml'))->toBe(1)
        ->and(ProcurementSiblingDeduplicator::formatPriority('gsfx'))->toBe(2)
        ->and(ProcurementSiblingDeduplicator::formatPriority('arps'))->toBe(3)
        ->and(ProcurementSiblingDeduplicator::formatPriority('xlsx'))->toBe(4)
        ->and(ProcurementSiblingDeduplicator::formatPriority('pdf', 'a.pdf', json_encode(['ocr_page_ratio' => 0.0])))->toBe(5)
        ->and(ProcurementSiblingDeduplicator::formatPriority('pdf', 'a.pdf', json_encode(['ocr_page_ratio' => 0.9])))->toBe(6)
        ->and(ProcurementSiblingDeduplicator::formatPriority('docx'))->toBe(7);
});

test('Барьер 1 в AnalysisFeeder переводит PDF-дубль рядом с GSFX/XLSX в deduplicated_sibling и экономит LLM', function (): void {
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
    $parent = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Архив_смет.zip',
        'extension' => 'zip',
        'status' => 'expanded',
    ]);

    $domain = DocumentStorageFixtures::domain();
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    // Create PDF FIRST (smaller version ID) and GSFX SECOND (higher version ID) with matching normalized stem.
    $pdfDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $parent->id,
        'title' => 'ЛСР_02-01-01 (1)_ред2.pdf',
        'extension' => 'pdf',
        'status' => 'prepared',
    ]);
    $pdfRev = DocumentStorageFixtures::observe(
        new DocumentHead($pdfDoc->id, 1, null),
        DocumentStorageFixtures::upload('%PDF-rendered-copy', $domain),
        new SourceDocumentMetadata('ЛСР_02-01-01 (1)_ред2.pdf', 'application/pdf', detectedExtension: 'pdf'),
    );
    $pdfRepr = DocumentStorageFixtures::upload("[page:1]\nЛСР 02-01-01\n", $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $pdfRev, $pdfRepr, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($pdfRev->head, $pdfRepr, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $cov);
    });
    DB::table('prc_documents')->where('id', $pdfDoc->id)->update(['status' => 'prepared']);

    $gsfxDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'parent_document_id' => $parent->id,
        'title' => 'ЛСР_02-01-01.gsfx',
        'extension' => 'gsfx',
        'status' => 'prepared',
    ]);
    $gsfxRev = DocumentStorageFixtures::observe(
        new DocumentHead($gsfxDoc->id, 1, null),
        DocumentStorageFixtures::upload('PK-gsfx-bytes', $domain),
        new SourceDocumentMetadata('ЛСР_02-01-01.gsfx', 'application/xml', detectedExtension: 'gsfx'),
    );
    $gsfxRepr = DocumentStorageFixtures::upload('<canonical_estimate/>', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $gsfxRev, $gsfxRepr, $recipe, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($gsfxRev->head, $gsfxRepr, $recipe->preparationHash, RepresentationKind::StructuredXml, 'complete', 'fixture/1', 'application/xml', $cov);
    });
    DB::table('prc_documents')->where('id', $gsfxDoc->id)->update(['status' => 'prepared']);

    // Only GSFX is admitted; PDF is suppressed as deduplicated_sibling.
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->count())->toBe(1)
        ->and(DB::table('prc_analysis_runs')->value('document_version_id'))->toBe($gsfxRev->id);

    $pdfRow = DB::table('prc_documents')->where('id', $pdfDoc->id)->sole();
    $pdfModel = Document::query()->findOrFail($pdfDoc->id);
    expect($pdfRow->status)->toBe('deduplicated_sibling')
        ->and($pdfModel->status)->toBe(DocumentStatus::DeduplicatedSibling)
        ->and(AdminPresentation::label(DocumentStatus::class, DocumentStatus::DeduplicatedSibling))->not->toBe('deduplicated_sibling')
        ->and(AdminPresentation::color(DocumentStatus::class, DocumentStatus::DeduplicatedSibling))->toBe('gray')
        ->and($pdfRow->deduplicated_by_document_id)->toBe($gsfxDoc->id)
        ->and($pdfRow->deduplication_reason)->toBe(ProcurementSiblingDeduplicator::versionBoundReason($pdfRev->id, $gsfxRev->id));

    // Subsequent reconcile does not pick up deduplicated_sibling PDF.
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(0);
});

test('Барьер 1 сохраняет PDF и ожидающий скрининг до восстановления обоих представлений', function (string $brokenExtension, ?string $replacement): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $policy = app(PreparePolicy::class);
    $intent = ProcessUuid::random();
    $paths = [];
    $contents = ['xlsx' => "1\tЛСР 02-01-01\n", 'pdf' => "[page:1]\nЛСР 02-01-01\n"];

    foreach ($contents as $extension => $content) {
        $title = 'ЛСР_02-01-01.'.$extension;
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $title,
            'extension' => $extension,
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload($title, $domain),
            new SourceDocumentMetadata($title, 'application/octet-stream', detectedExtension: $extension),
        );
        $representation = DocumentStorageFixtures::upload($content, $domain);
        $paths[$extension] = $representation->reservation->objectKey();
        $isPdf = $extension === 'pdf';
        app(ProcessTransaction::class)->run(function () use ($domain, $doc, $rev, $representation, $policy, $isPdf, $intent): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $coverage = $isPdf
                ? new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete')
                : new RepresentationCoverage(CoverageUnit::Row, 1, [new DocumentRange(0, 1)], [], [], 'complete');
            app(DocumentRepresentationRepository::class)->storeLocked(
                $rev->head, $representation, $policy->hash, $isPdf ? RepresentationKind::Text : RepresentationKind::TextGrid,
                'complete', 'fixture/1', 'text/plain', $coverage,
            );
            DB::table('prc_documents')->where('id', $doc->id)->update(['status' => 'prepared']);
            if ($isPdf) {
                app(WorkStoreRepository::class)->storeIntent(
                    $intent, ContentHash::of('screening-pending:'.$rev->id), StageCode::Screening,
                    new SubjectKey(SubjectKind::DocumentVersion, $rev->id), $policy->hash, $representation->hash,
                    1, $rev->head->generation, IntentState::Pending,
                );
            }
        });
        if ($isPdf) {
            $pdf = $doc;
        }
    }

    $disk = Storage::disk('local');
    $path = $paths[$brokenExtension];
    expect($replacement === null ? $disk->delete($path) : $disk->put($path, $replacement))->toBeTrue();
    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    $intentState = fn () => DB::table('prc_operation_intents')->where('id', $intent->value)->value('state');
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([])
        ->and($pdf->refresh()->status)->toBe(DocumentStatus::Prepared)
        ->and($pdf->deduplicated_by_document_id)->toBeNull()
        ->and($intentState())->toBe(IntentState::Pending->value);

    expect($disk->put($path, $contents[$brokenExtension]))->toBeTrue();
    $levels = [];
    $readsAtHeartbeat = [];
    $heartbeat = static function () use (&$readsAtHeartbeat, &$levels): void {
        $readsAtHeartbeat[] = count($levels);
    };
    $reader = Mockery::mock($disk)->makePartial();
    $reader->shouldReceive('readStream')->andReturnUsing(function (string $key) use ($disk, &$levels, $pdf): mixed {
        $levels[] = DB::transactionLevel();
        if (count($levels) === 1) {
            DB::table('prc_documents')->where('id', $pdf->id)->update(['removed_at' => now()]);
        }

        return $disk->readStream($key);
    });
    Storage::set('local', $reader);
    try {
        expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id], $heartbeat))->toBe([])
            ->and($readsAtHeartbeat)->toContain(1)
            ->and($levels)->toBe([0, 0])
            ->and($intentState())->toBe(IntentState::Pending->value);
    } finally {
        Storage::set('local', $disk);
    }
    DB::table('prc_documents')->where('id', $pdf->id)->update(['removed_at' => null]);
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([$pdf->id])
        ->and($pdf->refresh()->status)->toBe(DocumentStatus::DeduplicatedSibling)
        ->and($intentState())->toBe(IntentState::Terminal->value);
})->with([
    'нет объекта XLSX' => ['xlsx', null],
    'нет объекта PDF' => ['pdf', null],
    'прочитана только часть текста' => ['pdf', '[page:1]'],
]);

test('Барьер 2 дедуплицирует разноимённые сметы закупки через BCMath, выбирает GSFX > XLSX > digital PDF > scanned PDF', function (): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $policy = app(PreparePolicy::class);
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    $makeEstimate = function (string $title, string $ext, string $reprKind, array $meta, string $estimateNumber, string $totalAmount, int $rowsExtracted) use ($procurement, $domain, $policy, $cov): int {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $title,
            'extension' => $ext,
            'status' => 'prepared',
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload($title.'-bytes', $domain),
            new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext),
        );
        $reprBlob = DocumentStorageFixtures::upload($title.'-repr', $domain);
        app(ProcessTransaction::class)->run(function () use ($domain, $rev, $reprBlob, $policy, $cov, $reprKind, $meta): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked(
                $rev->head,
                $reprBlob,
                $policy->hash,
                RepresentationKind::from($reprKind),
                'complete',
                'fixture/1',
                'text/plain',
                $cov,
                meta: $meta,
            );
        });

        return DB::table('prc_estimates')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'analysis_id' => DB::table('prc_ai_analyses')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'document_version_id' => $rev->id,
                'step' => 'extraction',
                'status' => 'succeeded',
                'document_type' => 'estimate',
                'result' => '{}',
                'provider' => 'fixture',
                'model' => 'fixture',
                'created_at' => now(),
                'updated_at' => now(),
            ]),
            'document_version_id' => $rev->id,
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'ordinal' => 1,
            'estimate_number' => $estimateNumber,
            'currency' => 'RUB',
            'total_amount' => $totalAmount,
            'rows_extracted' => $rowsExtracted,
            'validation_status' => 'valid',
            'analysis_provenance' => CanonicalJson::encode(['fixture' => true]),
            'analysis_provenance_schema_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    // Scanned PDF created FIRST, then digital PDF, then XLSX, then GSFX (different filenames!).
    $scannedPdfId = $makeEstimate('Скан_сметы.pdf', 'pdf', 'text', ['ocr_page_ratio' => 1.0], '№ ЛСР 02-01-01', '250000.00', 100);
    $digitalPdfId = $makeEstimate('Вложение_4.pdf', 'pdf', 'text', ['ocr_page_ratio' => 0.0], 'ЛСР 02-01-01', '250000.04', 101);
    $xlsxId = $makeEstimate('1.xlsx', 'xlsx', 'text_grid', [], '02-01-01', '250000.00', 100); // Different normalized number -> won't merge unless matching
    $xlsxSameNumId = $makeEstimate('Таблица_смета.xlsx', 'xlsx', 'text_grid', [], 'лср 02-01-01', '250000.02', 102);
    $gsfxId = $makeEstimate('export_grand.gsfx', 'gsfx', 'structured_xml', [], 'ЛСР 02-01-01', '250000.00', 100);

    // Distinct estimate with diff = 0.06 (> 0.05 BCMath threshold) must NOT be marked duplicate!
    $distinctEstId = $makeEstimate('Отдельная_смета.pdf', 'pdf', 'text', ['ocr_page_ratio' => 0.0], 'ЛСР 02-01-01', '250000.06', 100);

    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    $changed = app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($procurement->id));

    expect($changed)->toBe(3); // scannedPdf, digitalPdf, xlsxSameNum -> duplicate of gsfxId

    expect(DB::table('prc_estimates')->where('id', $gsfxId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $scannedPdfId)->value('duplicate_of_estimate_id'))->toBe($gsfxId)
        ->and(DB::table('prc_estimates')->where('id', $digitalPdfId)->value('duplicate_of_estimate_id'))->toBe($gsfxId)
        ->and(DB::table('prc_estimates')->where('id', $xlsxSameNumId)->value('duplicate_of_estimate_id'))->toBe($gsfxId)
        ->and(DB::table('prc_estimates')->where('id', $xlsxId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $distinctEstId)->value('duplicate_of_estimate_id'))->toBeNull();

    expect(Estimate::query()->where('procurement_id', $procurement->id)->nonDuplicate()->count())->toBe(3)
        ->and(activeCanonicalEstimateIds($procurement->id))->toBe([$xlsxId, $gsfxId, $distinctEstId]);

    // Also check digital PDF > scanned PDF when no GSFX/XLSX exists
    $proc2 = Procurement::factory()->create();
    $docScan = Document::factory()->create(['procurement_id' => $proc2->id, 'platform_id' => $proc2->platform_id, 'title' => 'scan.pdf', 'extension' => 'pdf']);
    $revScan = DocumentStorageFixtures::observe(new DocumentHead($docScan->id, 1, null), DocumentStorageFixtures::upload('scan-b', $domain), new SourceDocumentMetadata('scan.pdf', 'application/pdf', detectedExtension: 'pdf'));
    $repScan = DocumentStorageFixtures::upload('scan-r', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revScan, $repScan, $policy, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revScan->head, $repScan, $policy->hash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov, ['ocr_page_ratio' => 1.0]);
    });
    $docDig = Document::factory()->create(['procurement_id' => $proc2->id, 'platform_id' => $proc2->platform_id, 'title' => 'digital.pdf', 'extension' => 'pdf']);
    $revDig = DocumentStorageFixtures::observe(new DocumentHead($docDig->id, 1, null), DocumentStorageFixtures::upload('dig-b', $domain), new SourceDocumentMetadata('digital.pdf', 'application/pdf', detectedExtension: 'pdf'));
    $repDig = DocumentStorageFixtures::upload('dig-r', $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revDig, $repDig, $policy, $cov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revDig->head, $repDig, $policy->hash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov, ['ocr_page_ratio' => 0.0]);
    });
    $estScan = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'analysis_id' => DB::table('prc_ai_analyses')->insertGetId(['uuid' => (string) Str::uuid(), 'document_version_id' => $revScan->id, 'step' => 'extraction', 'status' => 'succeeded', 'document_type' => 'estimate', 'result' => '{}', 'provider' => 'f', 'model' => 'm', 'created_at' => now(), 'updated_at' => now()]),
        'document_version_id' => $revScan->id, 'procurement_id' => $proc2->id, 'platform_id' => $proc2->platform_id,
        'ordinal' => 1, 'estimate_number' => 'ЛСР-77', 'total_amount' => '5000.00', 'rows_extracted' => 50, 'validation_status' => 'valid',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $estDig = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'analysis_id' => DB::table('prc_ai_analyses')->insertGetId(['uuid' => (string) Str::uuid(), 'document_version_id' => $revDig->id, 'step' => 'extraction', 'status' => 'succeeded', 'document_type' => 'estimate', 'result' => '{}', 'provider' => 'f', 'model' => 'm', 'created_at' => now(), 'updated_at' => now()]),
        'document_version_id' => $revDig->id, 'procurement_id' => $proc2->id, 'platform_id' => $proc2->platform_id,
        'ordinal' => 1, 'estimate_number' => 'ЛСР-77', 'total_amount' => '5000.00', 'rows_extracted' => 50, 'validation_status' => 'valid',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($proc2->id));
    expect(DB::table('prc_estimates')->where('id', $estDig)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $estScan)->value('duplicate_of_estimate_id'))->toBe($estDig);
});

test('Барьер 1 защищает 8-значные номера и неоднозначные имена, требует structured_xml/text_grid, подавляет только PDF и сбрасывает подавление при смене версии или удалении канона', function (): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $policy = app(PreparePolicy::class);
    $pageCov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    $gridCov = new RepresentationCoverage(CoverageUnit::Row, 5, [new DocumentRange(0, 5)], [], [], 'complete');

    $makePrepared = function (string $title, string $ext, RepresentationKind $kind, string $content, RepresentationCoverage $cov, array $meta = []) use ($procurement, $domain, $policy): array {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $title,
            'extension' => $ext,
            'status' => 'prepared',
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload($title.'-src-'.Str::random(4), $domain),
            new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext),
        );
        $reprBlob = DocumentStorageFixtures::upload($content, $domain);
        app(ProcessTransaction::class)->run(function () use ($domain, $rev, $reprBlob, $policy, $cov, $kind, $meta): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $reprBlob, $policy->hash, $kind, 'complete', 'fixture/1', 'text/plain', $cov, $meta);
        });
        DB::table('prc_documents')->where('id', $doc->id)->update(['status' => 'prepared']);

        return [$doc, $rev];
    };

    // 1) Distinct 8-digit IDs MUST NOT collide.
    [$xlsx8] = $makePrepared('Estimate-12345678.xlsx', 'xlsx', RepresentationKind::TextGrid, "1\tПозиция\n", $gridCov);
    [$pdf8] = $makePrepared('Estimate-87654321.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nEstimate 87654321\n", $pageCov);

    // 2) Ambiguous generic stem without corroborating identity MUST NOT suppress!
    [$ambigXlsx] = $makePrepared('Смета.xlsx', 'xlsx', RepresentationKind::TextGrid, "1\tСмета № 111\tМонтаж\n", $gridCov);
    [$ambigPdf] = $makePrepared('Смета.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nСмета № 222\nДемонтаж\n", $pageCov);

    // 3) LibreOffice plain-text fallback (`kind=text`, NOT `text_grid`) MUST NOT act as canonical anchor!
    [$loFallbackXlsx] = $makePrepared('ЛСР_09-01-01.xlsx', 'xlsx', RepresentationKind::Text, "[page:1]\nЛСР 09-01-01\n", $pageCov, ['tool' => 'libreoffice+pdftotext', 'fallback_from' => 'xlsx']);
    [$loSiblingPdf] = $makePrepared('ЛСР_09-01-01.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР 09-01-01\n", $pageCov);

    // 4) Canonical `text_grid` suppresses ONLY eligible PDF siblings, NOT DOCX siblings!
    [$canonGrid, $canonGridRev] = $makePrepared('ЛСР_05-05-05.xlsx', 'xlsx', RepresentationKind::TextGrid, "1\tЛСР 05-05-05\n", $gridCov, ['tool' => 'phpspreadsheet']);
    [$docxSibling] = $makePrepared('ЛСР_05-05-05.docx', 'docx', RepresentationKind::Text, "[page:1]\nЛСР 05-05-05\n", $pageCov);
    [$pdfSibling, $pdfSiblingRev] = $makePrepared('ЛСР_05-05-05.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР 05-05-05\n", $pageCov);

    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    $suppressed = $deduplicator->deduplicatePreparedForProcurements([$procurement->id]);

    expect($suppressed)->toBe([$pdfSibling->id])
        ->and(Document::query()->findOrFail($pdf8->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($ambigPdf->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($loSiblingPdf->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($docxSibling->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($pdfSibling->id)->status)->toBe(DocumentStatus::DeduplicatedSibling)
        ->and(Document::query()->findOrFail($pdfSibling->id)->deduplication_reason)->toBe(ProcurementSiblingDeduplicator::versionBoundReason($pdfSiblingRev->id, $canonGridRev->id));

    $after = null;
    expect($deduplicator->restoreSuppressionBatch($after))->toBe(0);

    // Воспроизводим старое подавление при неполном покрытии текущей версии канона.
    $partial = new RepresentationCoverage(CoverageUnit::Row, 5, [new DocumentRange(0, 4)], [new DocumentRange(4, 5)]);
    [$incomplete, $gridRev] = $makePrepared('ЛСР_06-06-06.xlsx', 'xlsx', RepresentationKind::TextGrid, "1\tЛСР 06-06-06\n", $partial);
    [$pdf, $pdfRev] = $makePrepared('ЛСР_06-06-06.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР 06-06-06\n", $pageCov);
    $reason = ProcurementSiblingDeduplicator::versionBoundReason($pdfRev->id, $gridRev->id);
    expect(app(DocumentSiblingRepository::class)->suppressPrepared($incomplete->id, $reason, $pdf->id, $pdfRev->id))->toBe(1);
    expect($deduplicator->restoreSuppressionBatch($after))->toBe(1)
        ->and($pdf->refresh()->status)->toBe(DocumentStatus::Prepared)
        ->and($pdf->deduplicated_by_document_id)->toBeNull()
        ->and($pdfSibling->refresh()->status)->toBe(DocumentStatus::DeduplicatedSibling)
        ->and($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([]);

    // 5a) When canonical document is removed, suppression invalidates cleanly and restores PDF to prepared!
    DB::table('prc_documents')->where('id', $canonGrid->id)->update(['removed_at' => now()]);
    expect($deduplicator->restoreSuppressionBatch($after))->toBe(1)
        ->and(Document::query()->findOrFail($pdfSibling->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($pdfSibling->id)->deduplicated_by_document_id)->toBeNull();

    // Re-enable canonical and re-suppress, then test head change invalidation on canonical AND on suppressed sibling.
    DB::table('prc_documents')->where('id', $canonGrid->id)->update(['removed_at' => null]);
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([$pdfSibling->id]);

    // 5b) Changing canonical document head clears suppression on sibling!
    $newCanonBlob = DocumentStorageFixtures::upload('new-xlsx-v2', $domain);
    app(ProcessTransaction::class)->run(function () use ($canonGrid, $canonGridRev, $newCanonBlob, $domain): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentVersionRepository::class)->observeLocked(
            new DocumentHead($canonGrid->id, $canonGridRev->head->generation, $canonGridRev->id),
            $newCanonBlob,
            new SourceDocumentMetadata('ЛСР_05-05-05.xlsx', 'application/octet-stream', detectedExtension: 'xlsx'),
        );
    });
    expect(Document::query()->findOrFail($pdfSibling->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($pdfSibling->id)->deduplicated_by_document_id)->toBeNull();

    // 5c) Changing suppressed sibling head also clears its deduplicated_by_document_id & reason!
    DB::table('prc_documents')->where('id', $canonGrid->id)->update(['status' => 'prepared']);
    // Re-attach complete text_grid to canonGrid v2
    $canonV2Id = (int) DB::table('prc_documents')->where('id', $canonGrid->id)->value('current_version_id');
    $canonV2Head = new DocumentHead($canonGrid->id, (int) DB::table('prc_documents')->where('id', $canonGrid->id)->value('head_generation'), $canonV2Id);
    $canonV2Repr = DocumentStorageFixtures::upload("1\tЛСР 05-05-05\n", $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $canonV2Head, $canonV2Repr, $policy, $gridCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($canonV2Head, $canonV2Repr, $policy->hash, RepresentationKind::TextGrid, 'complete', 'fixture/1', 'text/plain', $gridCov);
    });
    DB::table('prc_documents')->where('id', $canonGrid->id)->update(['status' => 'prepared']);
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([$pdfSibling->id]);

    $newPdfBlob = DocumentStorageFixtures::upload('new-pdf-v2', $domain);
    app(ProcessTransaction::class)->run(function () use ($pdfSibling, $pdfSiblingRev, $newPdfBlob, $domain): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentVersionRepository::class)->observeLocked(
            new DocumentHead($pdfSibling->id, $pdfSiblingRev->head->generation, $pdfSiblingRev->id),
            $newPdfBlob,
            new SourceDocumentMetadata('ЛСР_05-05-05.pdf', 'application/pdf', detectedExtension: 'pdf'),
        );
    });
    $refreshedPdf = Document::query()->findOrFail($pdfSibling->id);
    expect($refreshedPdf->status)->toBe(DocumentStatus::Downloaded)
        ->and($refreshedPdf->deduplicated_by_document_id)->toBeNull()
        ->and($refreshedPdf->deduplication_reason)->toBeNull();

    // 5d) DocumentCatalogRepository::reconcile removing canonical document from procurement restores suppressed sibling.
    $docA = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'ЛСР_77-01.xlsx', 'extension' => 'xlsx', 'status' => 'prepared']);
    $revA = DocumentStorageFixtures::observe(new DocumentHead($docA->id, 1, null), DocumentStorageFixtures::upload('a-bytes', $domain), new SourceDocumentMetadata('ЛСР_77-01.xlsx', 'application/octet-stream', detectedExtension: 'xlsx'));
    $repA = DocumentStorageFixtures::upload("1\tЛСР 77-01\n", $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revA, $repA, $policy, $gridCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revA->head, $repA, $policy->hash, RepresentationKind::TextGrid, 'complete', 'f', 'text/plain', $gridCov);
    });
    DB::table('prc_documents')->where('id', $docA->id)->update(['status' => 'prepared']);

    $docB = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => 'ЛСР_77-01.pdf', 'extension' => 'pdf', 'status' => 'prepared']);
    $revB = DocumentStorageFixtures::observe(new DocumentHead($docB->id, 1, null), DocumentStorageFixtures::upload('b-bytes', $domain), new SourceDocumentMetadata('ЛСР_77-01.pdf', 'application/pdf', detectedExtension: 'pdf'));
    $repB = DocumentStorageFixtures::upload("[page:1]\nЛСР 77-01\n", $domain);
    app(ProcessTransaction::class)->run(function () use ($domain, $revB, $repB, $policy, $pageCov): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked($revB->head, $repB, $policy->hash, RepresentationKind::Text, 'complete', 'f', 'text/plain', $pageCov);
    });
    DB::table('prc_documents')->where('id', $docB->id)->update(['status' => 'prepared']);

    DB::table('prc_procurement_documents')->insert([
        ['procurement_id' => $procurement->id, 'document_id' => $docA->id, 'observed_at' => now()],
        ['procurement_id' => $procurement->id, 'document_id' => $docB->id, 'observed_at' => now()],
    ]);
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toContain($docB->id);

    app(ProcessTransaction::class)->run(fn () => app(DocumentCatalogRepository::class)->reconcile($procurement->id, [$docB->id]));
    expect(Document::query()->findOrFail($docB->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($docB->id)->deduplicated_by_document_id)->toBeNull();
});

test('Барьер 2 сериализует конкурентные публикации, чистит осиротевшие singleton-указатели, исключает superseded/shadow и сохраняет сметы разных валют', function (): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $policy = app(PreparePolicy::class);
    $cov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

    $seedDoc = function (string $title, string $ext) use ($procurement, $domain, $policy, $cov): int {
        $doc = Document::factory()->create(['procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id, 'title' => $title, 'extension' => $ext, 'status' => 'prepared']);
        $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($title.'-'.Str::random(4), $domain), new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext));
        $rep = DocumentStorageFixtures::upload($title.'-repr', $domain);
        app(ProcessTransaction::class)->run(function () use ($domain, $rev, $rep, $policy, $cov, $ext): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $rep, $policy->hash, $ext === 'gsfx' ? RepresentationKind::StructuredXml : RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov);
        });

        return $rev->id;
    };

    // 1) Singleton stale pointer cleanup + primary selection / superseded / shadow exclusion + mixed currencies.
    $revGsfx = $seedDoc('ЛСР_10.gsfx', 'gsfx');
    $revPdf = $seedDoc('ЛСР_10.pdf', 'pdf');
    $revUsd = $seedDoc('Доп_смета_USD.pdf', 'pdf');

    $insertLegacyEstimate = function (int $revId, string $estNum, string $amount, string $currency, bool $superseded = false) use ($procurement): int {
        $analysisId = DB::table('prc_ai_analyses')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'document_version_id' => $revId,
            'step' => 'extraction',
            'status' => 'succeeded',
            'document_type' => 'estimate',
            'result' => '{}',
            'provider' => 'f',
            'model' => 'm',
            'superseded_at' => $superseded ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('prc_estimates')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'analysis_id' => $analysisId,
            'document_version_id' => $revId,
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'ordinal' => 1,
            'estimate_number' => $estNum,
            'currency' => $currency,
            'total_amount' => $amount,
            'rows_extracted' => 20,
            'validation_status' => 'valid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    $estGsfx = $insertLegacyEstimate($revGsfx, 'ЛСР-10', '100000.00', 'RUB');
    $estPdf = $insertLegacyEstimate($revPdf, 'ЛСР-10', '100000.00', 'RUB');
    $estSuperseded = $insertLegacyEstimate($revPdf, 'ЛСР-10', '999999.00', 'RUB', superseded: true);
    $estUsd = $insertLegacyEstimate($revUsd, 'USD-1', '2500.00', 'USD');

    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($procurement->id));

    expect(DB::table('prc_estimates')->where('id', $estGsfx)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $estPdf)->value('duplicate_of_estimate_id'))->toBe($estGsfx)
        ->and(DB::table('prc_estimates')->where('id', $estSuperseded)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procurement->id))->toBe([$estGsfx, $estUsd]);

    // Remove the canonical GSFX document -> singleton surviving PDF estimate MUST clear duplicate_of_estimate_id!
    $gsfxDocId = (int) DB::table('prc_document_versions')->where('id', $revGsfx)->value('document_id');
    DB::table('prc_documents')->where('id', $gsfxDocId)->update(['removed_at' => now()]);
    app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($procurement->id));

    expect(DB::table('prc_estimates')->where('id', $estPdf)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procurement->id))->toBe([$estPdf, $estUsd]);

    // Also test singleton when total active estimates < 2 (remove USD doc too, and re-seed a stale pointer on the sole survivor).
    $usdDocId = (int) DB::table('prc_document_versions')->where('id', $revUsd)->value('document_id');
    DB::table('prc_documents')->where('id', $usdDocId)->update(['removed_at' => now()]);
    DB::table('prc_estimates')->where('id', $estPdf)->update(['duplicate_of_estimate_id' => $estGsfx]);
    app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($procurement->id));

    expect(DB::table('prc_estimates')->where('id', $estPdf)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procurement->id))->toBe([$estPdf]);

    // 2) Concurrent Barrier 2 serialization: two racing transactions publishing siblings in the same procurement
    //    MUST serialize via pg_advisory_xact_lock so NEVER both remain canonical!
    $concProc = Procurement::factory()->create();
    $seedConc = function (string $title, string $ext) use ($concProc, $domain, $policy, $cov): int {
        $doc = Document::factory()->create(['procurement_id' => $concProc->id, 'platform_id' => $concProc->platform_id, 'title' => $title, 'extension' => $ext, 'status' => 'prepared']);
        $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($title.'-c', $domain), new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext));
        $rep = DocumentStorageFixtures::upload($title.'-cr', $domain);
        app(ProcessTransaction::class)->run(function () use ($domain, $rev, $rep, $policy, $cov, $ext): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $rep, $policy->hash, $ext === 'gsfx' ? RepresentationKind::StructuredXml : RepresentationKind::Text, 'complete', 'f', 'text/plain', $cov);
        });

        return $rev->id;
    };
    $cGsfxRev = $seedConc('race.gsfx', 'gsfx');
    $cPdfRev = $seedConc('race.pdf', 'pdf');

    $insertCode = static function (int $revId, int $procId, int $platId): string {
        return '\Illuminate\Support\Facades\DB::transaction(function () { '
            .'$aid = \Illuminate\Support\Facades\DB::table("prc_ai_analyses")->insertGetId(["uuid" => (string) \Illuminate\Support\Str::uuid(), "document_version_id" => '.$revId.', "step" => "extraction", "status" => "succeeded", "document_type" => "estimate", "result" => "{}", "provider" => "f", "model" => "m", "created_at" => now(), "updated_at" => now()]); '
            .'$eid = \Illuminate\Support\Facades\DB::table("prc_estimates")->insertGetId(["uuid" => (string) \Illuminate\Support\Str::uuid(), "analysis_id" => $aid, "document_version_id" => '.$revId.', "procurement_id" => '.$procId.', "platform_id" => '.$platId.', "ordinal" => 1, "estimate_number" => "RACE-01", "currency" => "RUB", "total_amount" => "50000.00", "rows_extracted" => 10, "validation_status" => "valid", "created_at" => now(), "updated_at" => now()]); '
            .'app(\App\Services\Procurement\Document\ProcurementSiblingDeduplicator::class)->deduplicateEstimatesForProcurementLocked('.$procId.'); '
            .'return ["eid" => $eid]; '
            .'});';
    };

    $res = ConcurrentTransactions::concurrently([
        'txA' => 'return \Tests\Support\ProcessCore\FinalizeFixtures::holdUntilWaiter(function () { '
            .$insertCode($cGsfxRev, $concProc->id, $concProc->platform_id)
            .'return ["done" => true]; });',
        'txB' => 'return \Tests\Support\ProcessCore\FinalizeFixtures::afterHolder(function () { '
            .$insertCode($cPdfRev, $concProc->id, $concProc->platform_id)
            .'return ["done" => true]; });',
    ]);

    expect($res['txA']['done'])->toBeTrue()
        ->and($res['txB']['done'])->toBeTrue()
        ->and(DB::table('prc_estimates')->where('procurement_id', $concProc->id)->whereNull('duplicate_of_estimate_id')->count())->toBe(1)
        ->and(DB::table('prc_estimates')->where('procurement_id', $concProc->id)->whereNotNull('duplicate_of_estimate_id')->count())->toBe(1)
        ->and(activeCanonicalEstimateIds($concProc->id))->toHaveCount(1);
});

test('длинные числа в скобках и warnings ARPS/GSFX, блокировки старта дубля, авто-реконсиляция Барьера 2, candidate promotion и изоляция валют', function (): void {
    $procurement = Procurement::factory()->create();
    $domain = DocumentStorageFixtures::domain();
    $policy = app(PreparePolicy::class);
    $pageCov = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
    $secCov = new RepresentationCoverage(CoverageUnit::Section, 1, [new DocumentRange(0, 1)], [], [], 'complete');

    $makePrepared = function (string $title, string $ext, RepresentationKind $kind, string $content, RepresentationCoverage $cov, array $meta = []) use ($procurement, $domain, $policy): array {
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => $title,
            'extension' => $ext,
            'status' => 'prepared',
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload($title.'-src-'.Str::random(4), $domain),
            new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext),
        );
        $reprBlob = DocumentStorageFixtures::upload($content, $domain);
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev, $reprBlob, $policy, $cov, $kind, $meta): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $reprBlob, $policy->hash, $kind, 'complete', 'fixture/1', 'text/plain', $cov, $meta);
        });
        DB::table('prc_documents')->where('id', $doc->id)->update(['status' => 'prepared']);

        return [$doc, $rev, $repId, $reprBlob];
    };

    // 1) Bridge works (12345678).xlsx vs Bridge works (87654321).pdf MUST NOT collapse.
    [$bridgeXlsx] = $makePrepared('Bridge works (12345678).xlsx', 'xlsx', RepresentationKind::TextGrid, "1\tBridge works\n", new RepresentationCoverage(CoverageUnit::Row, 1, [new DocumentRange(0, 1)], [], [], 'complete'));
    [$bridgePdf] = $makePrepared('Bridge works (87654321).pdf', 'pdf', RepresentationKind::Text, "[page:1]\nBridge works\n", $pageCov);

    // 2) ARPS/GSFX with lost-content warnings MUST NOT be canonical anchors.
    [$arpsWarn] = $makePrepared('ЛСР_арпс.arps', 'arps', RepresentationKind::StructuredXml, '{"items":[]}', $secCov, [
        'tool' => 'arps-110-parser',
        'warnings' => [['code' => 'non_standard_record_type', 'record_type' => '40', 'line' => 5]],
    ]);
    [$arpsSiblingPdf] = $makePrepared('ЛСР_арпс.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР арпс\n", $pageCov);

    [$gsfxWarn] = $makePrepared('ЛСР_гсфх.gsfx', 'gsfx', RepresentationKind::StructuredXml, '{"chapters":[]}', $secCov, [
        'tool' => 'gsfx-reader',
        'unmapped' => ['PriceCurr@UnparsableComponent' => 1],
    ]);
    [$gsfxSiblingPdf] = $makePrepared('ЛСР_гсфх.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР гсфх\n", $pageCov);

    $deduplicator = app(ProcurementSiblingDeduplicator::class);
    $suppressed = $deduplicator->deduplicatePreparedForProcurements([$procurement->id]);
    expect($suppressed)->toBe([])
        ->and(Document::query()->findOrFail($bridgePdf->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($arpsSiblingPdf->id)->status)->toBe(DocumentStatus::Prepared)
        ->and(Document::query()->findOrFail($gsfxSiblingPdf->id)->status)->toBe(DocumentStatus::Prepared);
    unset($bridgeXlsx, $arpsWarn, $gsfxWarn);

    // 3) startPreparedRunLocked and startReusedRunLocked recheck status & deduplicated_by_document_id under lock, while allowing manual=true!
    [$canonDoc] = $makePrepared('ЛСР_лок.gsfx', 'gsfx', RepresentationKind::StructuredXml, '{"passport":{"loc_num":"99-01"}}', $secCov);
    [$dupDoc, $dupRev, $dupRepId, $dupReprBlob] = $makePrepared('ЛСР_лок.pdf', 'pdf', RepresentationKind::Text, "[page:1]\nЛСР 99-01\n", $pageCov);
    expect($deduplicator->deduplicatePreparedForProcurements([$procurement->id]))->toBe([$dupDoc->id]);

    $baseRecipe = AiFixtures::recipe();
    $recipe = (new AnalysisRecipeFactory)->make($policy->hash, $baseRecipe->llm, new CoverageStrategy(8, 1));
    $analyses = app(AnalysisRepository::class);
    $donorRunId = LedgerFixtures::uuid();
    $donorDoc = DocumentStorageFixtures::document();
    $donorRev = DocumentStorageFixtures::observe(new DocumentHead($donorDoc->id, 1, null), DocumentStorageFixtures::upload('donor-lock', $domain));
    $donorRepId = app(ProcessTransaction::class)->run(function () use ($domain, $donorRev, $dupReprBlob, $policy, $pageCov): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked($donorRev->head, $dupReprBlob, $policy->hash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $pageCov);
    });
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recipe->hash->hex, $recipe->json],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,run_role,input_mode)
         VALUES (?,?,?,decode(?,'hex'),2,decode(?,'hex'),1,?,2,'seed','unpublished','default','windowed_structured')",
        [$donorRunId->value, $donorRev->id, $donorRepId, $dupReprBlob->hash->hex, $recipe->hash->hex, $donorRev->head->generation],
    );

    $freshSnap = new AnalysisRunSnapshot(
        id: ProcessUuid::random(),
        documentVersionId: $dupRev->id,
        representationId: $dupRepId,
        representationHash: $dupReprBlob->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $dupRev->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'competing_feeder',
    );
    $autoFreshAccepted = app(ProcessTransaction::class)->run(fn (): bool => $analyses->startPreparedRunLocked($dupDoc->id, $freshSnap, manual: false));
    $autoReuseAccepted = app(ProcessTransaction::class)->run(fn (): bool => $analyses->startReusedRunLocked($dupDoc->id, $freshSnap, $donorRunId, 'low', 'track_1', '{}', 1, 'ignore', manual: false));
    expect($autoFreshAccepted)->toBeFalse()
        ->and($autoReuseAccepted)->toBeFalse();

    $manualAccepted = app(ProcessTransaction::class)->run(fn (): bool => $analyses->startPreparedRunLocked($dupDoc->id, $freshSnap, manual: true));
    expect($manualAccepted)->toBeTrue();
    unset($canonDoc);

    // 4) Currency isolation in Barrier 2 (`null`/unknown NEVER merges with RUB/USD; `rub` matches `RUB`),
    //    automatic Barrier 2 reconciliation on link removal, head replacement, and candidate promotion!
    $procCur = Procurement::factory()->create();
    $seedEstDoc = function (string $title, string $ext, ?string $currency, string $amount, string $estNum) use ($procCur, $domain, $policy, $pageCov, $secCov): array {
        $doc = Document::factory()->create(['procurement_id' => $procCur->id, 'platform_id' => $procCur->platform_id, 'title' => $title, 'extension' => $ext, 'status' => 'prepared']);
        $rev = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload($title.'-src-'.Str::random(4), $domain), new SourceDocumentMetadata($title, $ext === 'pdf' ? 'application/pdf' : 'application/octet-stream', detectedExtension: $ext));
        $rep = DocumentStorageFixtures::upload($title.'-repr', $domain);
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev, $rep, $policy, $pageCov, $secCov, $ext): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked($rev->head, $rep, $policy->hash, $ext === 'gsfx' ? RepresentationKind::StructuredXml : RepresentationKind::Text, 'complete', 'f', 'text/plain', $ext === 'gsfx' ? $secCov : $pageCov);
        });
        $runId = ProcessUuid::random();
        $rec = (new AnalysisRecipeFactory)->make($policy->hash, AiFixtures::recipe()->llm, new CoverageStrategy(8, 1));
        DB::insert(
            "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
             VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
             ON CONFLICT (recipe_hash) DO NOTHING",
            [$rec->hash->hex, $rec->json],
        );
        DB::insert(
            "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,publication_digest,run_role,input_mode)
             VALUES (?,?,?,decode(?,'hex'),2,decode(?,'hex'),1,?,2,'seed','published',decode(?,'hex'),'default','windowed_structured')",
            [$runId->value, $rev->id, $repId, $rep->hash->hex, $rec->hash->hex, $rev->head->generation, ContentHash::of('pub-'.$runId->value)->hex],
        );
        DB::update('UPDATE prc_document_versions SET analysis_generation=2,current_analysis_run_id=?,published_analysis_run_id=? WHERE id=?', [$runId->value, $runId->value, $rev->id]);
        $estId = DB::table('prc_estimates')->insertGetId([
            'uuid' => (string) Str::uuid(), 'analysis_run_id' => $runId->value, 'document_version_id' => $rev->id,
            'procurement_id' => $procCur->id, 'platform_id' => $procCur->platform_id,
            'ordinal' => 1, 'estimate_number' => $estNum, 'currency' => $currency, 'total_amount' => $amount, 'rows_extracted' => 10, 'validation_status' => 'valid',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$doc, $rev, $runId, $estId, $repId, $rep];
    };

    [$docCanon, $revCanon, $runCanonId, $estCanonId, $repCanonId, $repCanonBlob] = $seedEstDoc('main.gsfx', 'gsfx', 'RUB', '10000.00', 'ЛСР-55');
    [$docLowerRub, , , $estLowerRubId] = $seedEstDoc('lower_rub.pdf', 'pdf', 'rub', '10000.00', 'ЛСР-55');
    [$docUnknownCur, , , $estUnknownCurId] = $seedEstDoc('unknown_cur.pdf', 'pdf', null, '10000.00', 'ЛСР-55');

    DB::table('prc_procurement_documents')->insert([
        ['procurement_id' => $procCur->id, 'document_id' => $docCanon->id, 'observed_at' => now()],
        ['procurement_id' => $procCur->id, 'document_id' => $docLowerRub->id, 'observed_at' => now()],
        ['procurement_id' => $procCur->id, 'document_id' => $docUnknownCur->id, 'observed_at' => now()],
    ]);

    app(ProcessTransaction::class)->run(fn (): int => $deduplicator->deduplicateEstimatesForProcurementLocked($procCur->id));

    expect(DB::table('prc_estimates')->where('id', $estCanonId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $estLowerRubId)->value('duplicate_of_estimate_id'))->toBe($estCanonId)
        ->and(DB::table('prc_estimates')->where('id', $estUnknownCurId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procCur->id))->toBe([$estCanonId, $estUnknownCurId]);

    // 4a) Promote a candidate run on docCanon via SelectPrimaryEstimateAction -> automatically reconciles Barrier 2!
    $candRunId = ProcessUuid::random();
    $recCand = (new AnalysisRecipeFactory)->make($policy->hash, AiFixtures::recipe()->llm, new CoverageStrategy(8, 1));
    DB::insert(
        "INSERT INTO prc_analysis_recipes (recipe_hash, recipe_json, created_at)
         VALUES (decode(?, 'hex'), ?::jsonb, clock_timestamp())
         ON CONFLICT (recipe_hash) DO NOTHING",
        [$recCand->hash->hex, $recCand->json],
    );
    DB::insert(
        "INSERT INTO prc_analysis_runs(id,document_version_id,representation_id,representation_hash,recipe_schema_version,recipe_hash,generation,expected_document_head_generation,expected_analysis_generation,requested_reason,publication_status,publication_digest,run_role,input_mode,basis_run_id)
         VALUES (?,?,?,decode(?,'hex'),2,decode(?,'hex'),1,?,2,'candidate','published',decode(?,'hex'),'candidate','windowed_structured',?)",
        [$candRunId->value, $revCanon->id, $repCanonId, $repCanonBlob->hash->hex, $recCand->hash->hex, $revCanon->head->generation, ContentHash::of('cand-pub-'.$candRunId->value)->hex, $runCanonId->value],
    );
    $estCandId = DB::table('prc_estimates')->insertGetId([
        'uuid' => (string) Str::uuid(), 'analysis_run_id' => $candRunId->value, 'document_version_id' => $revCanon->id,
        'procurement_id' => $procCur->id, 'platform_id' => $procCur->platform_id,
        'ordinal' => 1, 'estimate_number' => 'ЛСР-55', 'currency' => 'RUB', 'total_amount' => '10000.00', 'rows_extracted' => 10, 'validation_status' => 'valid',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $actor = User::factory()->create();
    app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $revCanon->id,
        targetRunId: $candRunId->value,
        expectedSelectionRevision: 0,
        actorId: $actor->id,
        reason: 'operator_promoted_candidate',
    ));
    expect(DB::table('prc_estimates')->where('id', $estCandId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(DB::table('prc_estimates')->where('id', $estLowerRubId)->value('duplicate_of_estimate_id'))->toBe($estCandId)
        ->and(activeCanonicalEstimateIds($procCur->id))->toBe([$estUnknownCurId, $estCandId]);

    // 4b) DocumentCatalogRepository::reconcile removing docCanon link -> automatically clears estLowerRubId's duplicate pointer!
    app(ProcessTransaction::class)->run(fn () => app(DocumentCatalogRepository::class)->reconcile($procCur->id, [$docLowerRub->id, $docUnknownCur->id]));
    expect(DB::table('prc_estimates')->where('id', $estLowerRubId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procCur->id))->toBe([$estLowerRubId, $estUnknownCurId]);

    // Re-link docCanon & reconcile -> estLowerRubId re-deduplicated under estCandId; then head replacement on docCanon -> automatically clears estLowerRubId!
    app(ProcessTransaction::class)->run(fn () => app(DocumentCatalogRepository::class)->reconcile($procCur->id, [$docCanon->id, $docLowerRub->id, $docUnknownCur->id]));
    expect(DB::table('prc_estimates')->where('id', $estLowerRubId)->value('duplicate_of_estimate_id'))->toBe($estCandId);

    $newCanonHeadBlob = DocumentStorageFixtures::upload('main-gsfx-v2', $domain);
    app(ProcessTransaction::class)->run(function () use ($docCanon, $revCanon, $newCanonHeadBlob, $domain): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentVersionRepository::class)->observeLocked(
            new DocumentHead($docCanon->id, $revCanon->head->generation, $revCanon->id),
            $newCanonHeadBlob,
            new SourceDocumentMetadata('main.gsfx', 'application/octet-stream', detectedExtension: 'gsfx'),
        );
    });
    expect(DB::table('prc_estimates')->where('id', $estLowerRubId)->value('duplicate_of_estimate_id'))->toBeNull()
        ->and(activeCanonicalEstimateIds($procCur->id))->toBe([$estLowerRubId, $estUnknownCurId]);
});
