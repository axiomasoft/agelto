<?php

declare(strict_types=1);

use App\Actions\Procurement\Document\FinalizeRepresentationAction;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\PdfBatchText;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\PrepareReservations;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Prepare\DocumentFormatEvidence;
use App\Dto\Procurement\Process\Execution\CheckpointResult;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\LeaseRenewal;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\PrepareStorageRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Prepare\Dispatcher\ImagePrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\NativeEstimatePrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\SpreadsheetPrepareStrategy;
use App\Services\Procurement\Prepare\Dispatcher\WordPrepareStrategy;
use App\Services\Procurement\Prepare\Tools\PdfPreparationTools;
use App\Services\Procurement\Prepare\Tools\PdfTextExtractor;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Contracts\LeaseKeeper;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Storage\FileLocationResolver;
use App\Settings\DocumentAcquisitionSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls as XlsWriter;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;
use Tests\Support\Doubles\DefaultEnvTargetSelector;
use Tests\Support\EstimateSamples;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FakePrepareTools;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\ProcessCore\StubPdfTools;

beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

afterEach(fn () => FakePrepareTools::cleanup());

function seedDispatcherFixture(string $bytes, string $filename, string $extension, string $mime = 'application/octet-stream'): array
{
    $f = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata($filename, $mime));

    return [$f, DB::table('prc_document_versions')->where('id', $f->input->documentVersionId)->value('document_id')];
}

test('PrepareStageDispatcher пропускает skip_extensions (sig, dwg) без конвертеров и не сжигает бюджет', function (string $filename, string $ext, UnprocessableReason $expectedReason): void {
    [$f, $documentId] = seedDispatcherFixture('fake-sig-payload', $filename, $ext);
    $ctx = $f->context();

    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $doc = DB::table('prc_documents')->where('id', $documentId)->first();
    expect($doc->status)->toBe('unprocessable')
        ->and($doc->unprocessable_reason)->toBe($expectedReason->value)
        ->and(DB::table('prc_process_work')->where('id', $f->work->value->value)->value('item_failures'))->toBe(0);
})->with([
    'ЭЦП .sig' => ['document.sig', 'sig', UnprocessableReason::SignatureFile],
    'САПР .dwg' => ['plan.dwg', 'dwg', UnprocessableReason::UnsupportedFormat],
]);

test('PrepareStageDispatcher маршрутизирует GSFX, GGE и ARPS в structured_xml с CoverageUnit::Section и создаёт screening intent', function (string $kind): void {
    if ($kind === 'gsfx') {
        $bytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'));
        $filename = 'estimate.gsfx';
        $ext = 'gsfx';
    } elseif ($kind === 'gge') {
        $bytes = '<?xml version="1.0" encoding="UTF-8"?><Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd"><Object><Estimate><GUID>aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee</GUID><ТerritoryТype>1</ТerritoryТype><Sections><Section Num="1" Name="Раздел"><Items><Item><Cost><Num>1</Num><Name>Позиция</Name></Cost><Resources><Equipment><Name>Насос</Name><Quantity>1</Quantity><PriceCur>5000</PriceCur></Equipment></Resources></Item></Items></Section></Sections></Estimate></Object></Construction>';
        $filename = 'estimate.gge';
        $ext = 'gge';
    } else {
        $bytes = "1#АРПС 1.10#\r\n3#ЛСР-1#Объект############1200.00######\r\n10#1#1#Раздел 1#\r\n20#1#ФЕР01#м3#Работа###########100#40#30#5#30####1#0.5##12#0###\r\n";
        $filename = 'estimate.arps';
        $ext = 'arps';
    }

    [$f, $documentId] = seedDispatcherFixture($bytes, $filename, $ext);
    $ctx = $f->context();

    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $doc = DB::table('prc_documents')->where('id', $documentId)->first();
    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $coverage = json_decode($rep->coverage_manifest, true, flags: JSON_THROW_ON_ERROR);

    expect($doc->status)->toBe('prepared')
        ->and($rep->kind)->toBe(RepresentationKind::StructuredXml->value)
        ->and($rep->mime)->toBe('application/json')
        ->and($coverage['unit'])->toBe('section')
        ->and($coverage['complete'])->toBeTrue()
        ->and(DB::table('prc_operation_intents')->where('stage', StageCode::Screening->value)->where('subject_id', (string) $f->input->documentVersionId)->count())->toBe(1);
})->with(['gsfx', 'gge', 'arps']);

test('PrepareStageDispatcher маршрутизирует XLSX через 2-ступенчатый фильтр в text_grid с workbook_manifest и CoverageUnit::Row', function (): void {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Смета');
    $sheet->setCellValue('A1', 'Наименование');
    $sheet->setCellValue('B1', 'Стоимость');
    $sheet->setCellValue('A2', 'Монтаж');
    $sheet->setCellValue('B2', 1500);

    $hiddenSource = $spreadsheet->createSheet();
    $hiddenSource->setTitle('Source');
    $hiddenSource->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hiddenSource->setCellValue('A1', 'SRC');

    $service = $spreadsheet->createSheet();
    $service->setTitle('RV_DATA');
    $service->setCellValue('A1', 'service');

    $tmp = tempnam(sys_get_temp_dir(), 'p36_xls_').'.xlsx';
    (new XlsxWriter($spreadsheet))->save($tmp);
    $spreadsheet->disconnectWorksheets();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    [$f, $documentId] = seedDispatcherFixture($bytes, 'estimate.xlsx', 'xlsx');
    $ctx = $f->context();

    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $coverage = json_decode($rep->coverage_manifest, true, flags: JSON_THROW_ON_ERROR);
    $meta = json_decode($rep->meta, true, flags: JSON_THROW_ON_ERROR);
    $textGrid = Storage::disk($rep->disk)->get($rep->storage_path);

    expect(DB::table('prc_documents')->where('id', $documentId)->value('status'))->toBe('prepared')
        ->and($rep->kind)->toBe(RepresentationKind::TextGrid->value)
        ->and($coverage['unit'])->toBe('row')
        ->and($coverage['source_units'])->toBe(2)
        ->and($meta['has_smeta_ru_source_sheets'])->toBeTrue()
        ->and($meta['hidden_structured_sheets'])->toBe(['Source'])
        ->and($meta['workbook_manifest']['visible_sheets'][0]['name'])->toBe('Смета')
        ->and($textGrid)->toContain('## SHEET: Смета', "2\tМонтаж\t1500")
        ->and($textGrid)->not->toContain('RV_DATA', '## SHEET: Source');
});

test('PrepareStageDispatcher маршрутизирует RTF/DOCX через WordPrepareStrategy в text', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("Текст договора")');

    [$fWord, $docWordId] = seedDispatcherFixture('{\rtf1\ansi Договор}', 'contract.rtf', 'rtf', 'application/rtf');
    DB::table('prc_documents')->where('id', $docWordId)->update([
        'status' => 'unprocessable', 'unprocessable_reason' => 'conversion_failed', 'last_error' => 'soffice crashed',
    ]);
    $ctxWord = $fWord->context();
    $outWord = app(PrepareHandler::class)->execute($fWord->input, $ctxWord);
    expect(app(WorkFinalizer::class)->finish($ctxWord->lease(), $outWord)->status)->toBe(CompletionStatus::Applied);
    $repWord = DB::table('prc_document_representations')->where('document_version_id', $fWord->input->documentVersionId)->where('range_key', 'complete')->first();
    $document = DB::table('prc_documents')->find($docWordId);
    expect($document->status)->toBe('prepared')
        ->and($document->unprocessable_reason)->toBeNull()
        ->and($document->last_error)->toBeNull()
        ->and($repWord->kind)->toBe(RepresentationKind::Text->value)
        ->and(Storage::disk($repWord->disk)->get($repWord->storage_path))->toContain('[page:1]', 'Текст договора');
});

test('PrepareStageDispatcher маршрутизирует PNG через ImagePrepareStrategy в text и отклоняет битое изображение', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->configure(key: 'tesseract_bin', code: 'print("tesseract 5.5.0")');
    $tools->configure(key: 'ocrmypdf_bin', code: <<<'PY'
Path(args[args.index('--sidecar') + 1]).write_text("Скан сметы позиция 1\n")
Path(args[-1]).write_text('%PDF-1.4')
PY);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("Скан сметы позиция 1")');

    $pngBytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-PNG-PIXEL-001.png'));
    [$fImg, $docImgId] = seedDispatcherFixture($pngBytes, 'scan.png', 'png', 'image/png');
    $ctxImg = $fImg->context();
    $outImg = app(PrepareHandler::class)->execute($fImg->input, $ctxImg);
    expect(app(WorkFinalizer::class)->finish($ctxImg->lease(), $outImg)->status)->toBe(CompletionStatus::Applied);
    $repImg = DB::table('prc_document_representations')->where('document_version_id', $fImg->input->documentVersionId)->where('range_key', 'complete')->first();
    expect(DB::table('prc_documents')->where('id', $docImgId)->value('status'))->toBe('prepared')
        ->and($repImg->kind)->toBe(RepresentationKind::Text->value)
        ->and(Storage::disk($repImg->disk)->get($repImg->storage_path))->toContain('[page:1]', 'Скан сметы позиция 1');
});

test('PrepareStageDispatcher отклоняет усечённое изображение (< 64B) как unreadable_format', function (): void {
    $tinyPng = substr((string) file_get_contents(resource_path('corpus/estimates/samples/EST-PNG-PIXEL-001.png')), 0, 33);
    [$f, $docId] = seedDispatcherFixture($tinyPng, 'tiny.png', 'png', 'image/png');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $doc = DB::table('prc_documents')->where('id', $docId)->first();
    expect($doc->status)->toBe('unprocessable')
        ->and($doc->unprocessable_reason)->toBe(UnprocessableReason::UnreadableFormat->value);
});

test('PrepareStageDispatcher разворачивает архив через ArchivePrepareStrategy и планирует prepare для детей', function (): void {
    $zipBytes = EstimateSamples::workbookArchive();
    [$f, $docId] = seedDispatcherFixture($zipBytes, 'bundle.zip', 'zip', 'application/zip');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $childIds = DB::table('prc_documents')->where('parent_document_id', $docId)->pluck('id')->all();
    expect(DB::table('prc_documents')->where('id', $docId)->value('status'))->toBe('expanded')
        ->and($childIds)->toHaveCount(1)
        ->and(DB::table('prc_process_work')->where('stage', StageCode::Prepare->value)->count())->toBe(2);
});

test('PrepareStageCodec корректно сериализует и десериализует расширенный PreparedDocument', function (): void {
    $f = new PrepareFixtures('%PDF-fixture');
    $tools = new StubPdfTools(1);
    $deliveries = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $deliveries++;
        app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);
    } while ($outcome instanceof StagePartial && $deliveries < 5);

    /** @var PreparedDocument $base */
    $base = $outcome->result;
    $extended = new PreparedDocument(
        head: $base->head,
        manifest: $base->manifest,
        text: $base->text,
        kind: RepresentationKind::TextGrid,
        mime: 'text/tab-separated-values',
        meta: ['sheets' => 2, 'has_smeta_ru_source_sheets' => true],
        coverageUnit: CoverageUnit::Row,
        expandedChildDocumentIds: [11, 22],
        coverageTotal: 42,
        pageCount: null,
        tokenEstimate: 300,
        toolVersion: 'phpspreadsheet',
    );

    $codec = new PrepareStageCodec;
    $decoded = $codec->decodeResult($codec->encodeResult($extended));
    expect($decoded)->toBeInstanceOf(PreparedDocument::class)
        ->and($decoded->kind)->toBe(RepresentationKind::TextGrid)
        ->and($decoded->mime)->toBe('text/tab-separated-values')
        ->and($decoded->meta)->toBe(['sheets' => 2, 'has_smeta_ru_source_sheets' => true])
        ->and($decoded->coverageUnit)->toBe(CoverageUnit::Row)
        ->and($decoded->expandedChildDocumentIds)->toBe([11, 22])
        ->and($decoded->coverageTotal)->toBe(42)
        ->and($decoded->tokenEstimate)->toBe(300)
        ->and($decoded->toolVersion)->toBe('phpspreadsheet');
});

test('PrepareStageDispatcher записывает PDF-метрики качества (ocr_page_ratio, proved_blank_pages, avg_chars_per_page) в meta', function (): void {
    $f = new PrepareFixtures('%PDF-fixture');
    $tools = new StubPdfTools(2);
    $deliveries = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $deliveries++;
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    } while ($outcome instanceof StagePartial && $deliveries < 10);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $meta = json_decode($rep->meta, true, flags: JSON_THROW_ON_ERROR);
    expect($meta['page_count'])->toBe(2)
        ->and($meta['ocr_page_ratio'])->toBe(0.5)
        ->and($meta['low_confidence_pages'])->toBe(0)
        ->and($meta['proved_blank_pages'])->toBe(0)
        ->and($meta['avg_chars_per_page'])->toBeGreaterThan(0);
});

test('AnalysisRepresentation::source() и создание screening work работают для native XML, spreadsheet grid, Word (multi-page с blank), Image и LibreOffice fallback', function (string $scenario): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection(AiFixtures::recipe()->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
    app()->bind(AnalysisTargetSelector::class, DefaultEnvTargetSelector::class);

    $tools = FakePrepareTools::instance();

    if ($scenario === 'gge') {
        $bytes = '<?xml version="1.0" encoding="UTF-8"?><Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd"><Object><Estimate><GUID>aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee</GUID><Sections><Section Num="1" Name="Раздел"><Items><Item><Cost><Num>1</Num><Name>Позиция</Name></Cost></Item></Items></Section></Sections></Estimate></Object></Construction>';
        $filename = 'estimate.gge';
        $mime = 'application/xml';
        $expectedKind = RepresentationKind::StructuredXml->value;
    } elseif ($scenario === 'xlsx_grid') {
        $s = new Spreadsheet;
        $s->getActiveSheet()->setTitle('Смета');
        $s->getActiveSheet()->setCellValue('A1', 'Позиция 1');
        $s->getActiveSheet()->setCellValue('B1', 1200);
        $tmp = tempnam(sys_get_temp_dir(), 'handoff_xls_').'.xlsx';
        (new XlsxWriter($s))->save($tmp);
        $s->disconnectWorksheets();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $filename = 'estimate.xlsx';
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $expectedKind = RepresentationKind::TextGrid->value;
    } elseif ($scenario === 'word_multipage') {
        $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
        $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 2")');
        $tools->configure(key: 'pdftotext_bin', code: 'print("Страница 1 текст\f")');
        $tools->configure(key: 'pdftoppm_bin', code: 'Path(args[-1] + ".pgm").write_bytes(b"P5\n10 10\n255\n" + (b"\xff" * 100))');
        $bytes = '{\rtf1\ansi Договор}';
        $filename = 'contract.rtf';
        $mime = 'application/rtf';
        $expectedKind = RepresentationKind::Text->value;
    } elseif ($scenario === 'image_ocr') {
        $tools->configure(key: 'tesseract_bin', code: 'print("tesseract 5.5.0")');
        $tools->configure(key: 'ocrmypdf_bin', code: "Path(args[args.index('--sidecar') + 1]).write_text('Скан сметы позиция 1\\n')\nPath(args[-1]).write_text('%PDF-1.4')");
        $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
        $tools->configure(key: 'pdftotext_bin', code: 'print("Скан сметы позиция 1")');
        $bytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-PNG-PIXEL-001.png'));
        $filename = 'scan.png';
        $mime = 'image/png';
        $expectedKind = RepresentationKind::Text->value;
    } else {
        // LibreOffice fallback for .xlsx exceeding xlsx_max_rows
        config(['ai.prepare.xlsx_max_rows' => 1]);
        $s = new Spreadsheet;
        $s->getActiveSheet()->setTitle('Смета');
        $s->getActiveSheet()->setCellValue('A1', 'Строка 1');
        $s->getActiveSheet()->setCellValue('A2', 'Строка 2');
        $tmp = tempnam(sys_get_temp_dir(), 'handoff_lo_').'.xlsx';
        (new XlsxWriter($s))->save($tmp);
        $s->disconnectWorksheets();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
        $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
        $tools->configure(key: 'pdftotext_bin', code: 'print("Таблица из LibreOffice")');
        $filename = 'large.xlsx';
        $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $expectedKind = RepresentationKind::Text->value;
    }

    [$f] = seedDispatcherFixture($bytes, $filename, pathinfo($filename, PATHINFO_EXTENSION), $mime);
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $coverage = json_decode($rep->coverage_manifest, true, flags: JSON_THROW_ON_ERROR);
    expect($rep->kind)->toBe($expectedKind);

    if ($scenario === 'word_multipage') {
        expect($coverage['quality_label'])->toBe('complete')
            ->and($coverage['pages'])->toHaveCount(2)
            ->and($coverage['pages'][0]['status'])->toBe(PageTextStatus::NativeText->value)
            ->and($coverage['pages'][1]['status'])->toBe(PageTextStatus::ProvedBlank->value);
    } elseif ($scenario === 'image_ocr') {
        expect($coverage['quality_label'])->toBe('complete')
            ->and($coverage['pages'][0]['status'])->toBe(PageTextStatus::OcrText->value);
    } elseif ($scenario === 'lo_fallback') {
        expect($coverage['quality_label'])->toBe('complete')
            ->and($coverage['pages'][0]['status'])->toBe(PageTextStatus::NativeText->value);
    }

    // 1. AnalysisRepresentation::source() succeeds directly
    $text = Storage::disk($rep->disk)->get($rep->storage_path);
    $source = app(AnalysisRepresentation::class)->source($text, ContentHash::of($text), $rep->coverage_manifest);
    expect($source->pageCount)->toBeGreaterThanOrEqual(1);

    // 2. AnalysisFeeder creates runnable screening work & ScreeningHandler seals source (never ExtractionIncomplete!)
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $lease = FinalizeFixtures::running($work);
    $screeningOutcome = app(ScreeningHandler::class)->execute(
        new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
        app(ExecutionContextFactory::class)->open($lease),
    );
    expect($screeningOutcome)->toBeInstanceOf(StagePartial::class);
})->with(['gge', 'xlsx_grid', 'word_multipage', 'image_ocr', 'lo_fallback']);

test('все 4 стратегии пробрасывают LeaseLost, ToolUnavailable, ToolCleanupUnconfirmed и ArtifactUnavailable без перевода документа в unprocessable', function (string $strategyKind, string $exceptionClass): void {
    $tools = FakePrepareTools::instance();
    $dir = sys_get_temp_dir().'/fencing-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    try {
        [$f] = seedDispatcherFixture('payload', 'doc.bin', 'bin');
        $source = app(PrepareSourceRepository::class)->get($f->input->documentVersionId);
        $baseLease = FinalizeFixtures::running($f->work);
        $reservations = app(PrepareStorageRepository::class)->reserve($baseLease);
        Assert::assertInstanceOf(PrepareReservations::class, $reservations);

        $lostKeeper = new class implements LeaseKeeper
        {
            public function heartbeat(ExecutionLease $lease): LeaseRenewal
            {
                return LeaseRenewal::lost();
            }

            public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
            {
                throw new LogicException('Unused');
            }
        };

        $ctx = $exceptionClass === LeaseLost::class
            ? new ExecutionContext(
                $baseLease,
                $lostKeeper,
                app(ProcessClock::class),
                Duration::seconds(240),
                Duration::seconds(360),
                new Duration(1),
                Duration::seconds(30),
                Duration::seconds(30),
            )
            : new ExecutionContext(
                $baseLease,
                app(WorkStoreRepository::class),
                app(ProcessClock::class),
                Duration::seconds(240),
                Duration::seconds(360),
                Duration::seconds(15),
                Duration::seconds(30),
                Duration::seconds(30),
            );

        if ($exceptionClass === LeaseLost::class) {
            usleep(2000);
        }

        $deadline = hrtime(true) / 1e9 + 200;

        // Trigger ArtifactUnavailable during PreparedArtifactPublisher::publishString() -> BlobStore::put()
        if ($exceptionClass === ArtifactUnavailable::class) {
            $diskName = $reservations->output->disk;
            $diskMock = Mockery::mock(Storage::disk($diskName))->makePartial();
            $diskMock->shouldReceive('put')->andReturn(false);
            Storage::set($diskName, $diskMock);
        }

        if ($strategyKind === 'image') {
            copy(resource_path('corpus/estimates/samples/EST-PNG-PIXEL-001.png'), $dir.'/source.png');
            if ($exceptionClass === ToolUnavailable::class) {
                config(['ai.tools.ocrmypdf_bin' => '/nonexistent/p36-missing-ocrmypdf']);
            } elseif ($exceptionClass === ToolCleanupUnconfirmed::class) {
                $tools->configure(key: 'ocrmypdf_bin', code: "import os, signal\nos.kill(os.getppid(), signal.SIGKILL)");
            } else {
                $tools->configure(key: 'tesseract_bin', code: 'print("tesseract 5.5.0")');
                $tools->configure(key: 'ocrmypdf_bin', code: "Path(args[args.index('--sidecar') + 1]).write_text('Текст')\nPath(args[-1]).write_text('%PDF-1.4')");
                $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
                $tools->configure(key: 'pdftotext_bin', code: 'print("Текст")');
            }
            $strategy = app(ImagePrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Png, 'png', 'image/png', ImagePrepareStrategy::class, null, null);
        } elseif ($strategyKind === 'word') {
            file_put_contents($dir.'/source.rtf', '{\rtf1\ansi Test}');
            if ($exceptionClass === ToolUnavailable::class) {
                config(['ai.tools.soffice_bin' => '/nonexistent/p36-missing-soffice']);
            } elseif ($exceptionClass === ToolCleanupUnconfirmed::class) {
                $tools->configure(key: 'soffice_bin', code: "import os, signal\nos.kill(os.getppid(), signal.SIGKILL)");
            } else {
                $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
                $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
                $tools->configure(key: 'pdftotext_bin', code: 'print("Текст")');
            }
            $strategy = app(WordPrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Rtf, 'rtf', 'application/rtf', WordPrepareStrategy::class, null, null);
        } elseif ($strategyKind === 'spreadsheet') {
            $s = new Spreadsheet;
            $s->getActiveSheet()->setCellValue('A1', 'Данные');
            (new XlsxWriter($s))->save($dir.'/source.xlsx');
            $s->disconnectWorksheets();

            if ($exceptionClass === ToolUnavailable::class) {
                config(['ai.tools.php_bin' => '/nonexistent/p36-missing-php']);
            } elseif ($exceptionClass === ToolCleanupUnconfirmed::class) {
                $tools->configure(key: 'php_bin', code: "import os, signal\nos.kill(os.getppid(), signal.SIGKILL)");
            }
            $strategy = app(SpreadsheetPrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Xlsx, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', SpreadsheetPrepareStrategy::class, null, null);
        } else {
            copy(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'), $dir.'/source.gsfx');
            if ($exceptionClass === ToolUnavailable::class) {
                config(['ai.tools.php_bin' => '/nonexistent/p36-missing-php']);
            } elseif ($exceptionClass === ToolCleanupUnconfirmed::class) {
                $tools->configure(key: 'php_bin', code: "import os, signal\nos.kill(os.getppid(), signal.SIGKILL)");
            }
            $strategy = app(NativeEstimatePrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Gsfx, 'gsfx', 'application/octet-stream', NativeEstimatePrepareStrategy::class, null, null);
        }

        $execute = $strategy instanceof SpreadsheetPrepareStrategy ? $strategy->executeSpreadsheet(...) : $strategy->execute(...);
        expect(fn () => $execute($source, $evidence, $reservations, $dir, $ctx, $deadline))
            ->toThrow($exceptionClass);
    } finally {
        File::deleteDirectory($dir);
    }
})->with([
    'image', 'word', 'spreadsheet', 'native',
])->with([
    LeaseLost::class,
    ToolUnavailable::class,
    ToolCleanupUnconfirmed::class,
    ArtifactUnavailable::class,
]);

test('SpreadsheetPrepareStrategy переводит all-sheets-filtered в unprocessable без LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    $junkBook = new Spreadsheet;
    $junkBook->getActiveSheet()->setTitle('RV_DATA');
    $junkBook->getActiveSheet()->setCellValue('A1', 'service');
    $hidden = $junkBook->createSheet();
    $hidden->setTitle('HiddenJunk');
    $hidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hidden->setCellValue('A1', 'hidden');
    $tmpJunk = tempnam(sys_get_temp_dir(), 'junk_xls_').'.xlsx';
    (new XlsxWriter($junkBook))->save($tmpJunk);
    $junkBook->disconnectWorksheets();
    $junkBytes = (string) file_get_contents($tmpJunk);
    @unlink($tmpJunk);

    [$fJunk, $docJunkId] = seedDispatcherFixture($junkBytes, 'junk.xlsx', 'xlsx');
    $ctxJunk = $fJunk->context();
    $outJunk = app(PrepareHandler::class)->execute($fJunk->input, $ctxJunk);
    expect($outJunk)->toBeInstanceOf(StageSucceeded::class)
        ->and($outJunk->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($tools->calls('soffice_bin'))->toBe([]);
    expect(app(WorkFinalizer::class)->finish($ctxJunk->lease(), $outJunk)->status)->toBe(CompletionStatus::Applied);
    expect(DB::table('prc_documents')->where('id', $docJunkId)->value('status'))->toBe('unprocessable');
});

test('SpreadsheetPrepareStrategy переводит service-only книгу, превысившую лимит строк, в unprocessable без LibreOffice fallback', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    config(['ai.prepare.xlsx_max_rows' => 1]);
    $serviceOnlyBook = new Spreadsheet;
    $serviceOnlyBook->getActiveSheet()->setTitle('RV_DATA');
    $serviceOnlyBook->getActiveSheet()->setCellValue('A1', 'service-row-1');
    $serviceOnlyBook->getActiveSheet()->setCellValue('A2', 'service-row-2');
    $serviceOnlyBook->getActiveSheet()->setCellValue('A3', 'service-row-3');
    $hidden = $serviceOnlyBook->createSheet();
    $hidden->setTitle('HiddenNotes');
    $hidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hidden->setCellValue('A1', 'hidden');

    $tmp = tempnam(sys_get_temp_dir(), 'svc_over_').'.xlsx';
    (new XlsxWriter($serviceOnlyBook))->save($tmp);
    $serviceOnlyBook->disconnectWorksheets();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    [$f, $docId] = seedDispatcherFixture($bytes, 'service-only-oversize.xlsx', 'xlsx');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($outcome->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
        ->and($tools->calls('soffice_bin'))->toBe([])
        ->and(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docId)->value('status'))->toBe('unprocessable');
});

test('SpreadsheetPrepareStrategy использует LibreOffice fallback при превышении лимита инструмента', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("LibreOffice fallback text")');

    config(['ai.prepare.xlsx_max_rows' => 1]);
    $bigBook = new Spreadsheet;
    $bigBook->getActiveSheet()->setTitle('Смета');
    $bigBook->getActiveSheet()->setCellValue('A1', 'Р1');
    $bigBook->getActiveSheet()->setCellValue('A2', 'Р2');
    $tmpBig = tempnam(sys_get_temp_dir(), 'big_xls_').'.xlsx';
    (new XlsxWriter($bigBook))->save($tmpBig);
    $bigBook->disconnectWorksheets();
    $bigBytes = (string) file_get_contents($tmpBig);
    @unlink($tmpBig);

    [$fBig, $docBigId] = seedDispatcherFixture($bigBytes, 'big.xlsx', 'xlsx');
    $ctxBig = $fBig->context();
    $outBig = app(PrepareHandler::class)->execute($fBig->input, $ctxBig);
    expect($tools->calls('soffice_bin'))->toHaveCount(1)
        ->and(app(WorkFinalizer::class)->finish($ctxBig->lease(), $outBig)->status)->toBe(CompletionStatus::Applied);
    $repBig = DB::table('prc_document_representations')->where('document_version_id', $fBig->input->documentVersionId)->where('range_key', 'complete')->first();
    expect(DB::table('prc_documents')->where('id', $docBigId)->value('status'))->toBe('prepared')
        ->and($repBig->kind)->toBe(RepresentationKind::Text->value)
        ->and(Storage::disk($repBig->disk)->get($repBig->storage_path))->toContain('LibreOffice fallback text');
});

/** @param list<array{name: string, state: int}> $sheets */
function buildSyntheticXlsbFixture(array $sheets, ?string $rawWorkbookBin = null): string
{
    $biffRecord = static function (int $id, string $payload): string {
        $sizeBytes = '';
        $size = strlen($payload);
        do {
            $byte = $size & 0x7F;
            $size >>= 7;
            if ($size > 0) {
                $byte |= 0x80;
            }
            $sizeBytes .= chr($byte);
        } while ($size > 0);

        $idBytes = $id < 0x80
            ? chr($id)
            : chr(($id & 0x7F) | 0x80).chr(($id >> 7) & 0x7F);

        return $idBytes.$sizeBytes.$payload;
    };

    if ($rawWorkbookBin === null) {
        $workbookBin = $biffRecord(0x0083, '').$biffRecord(0x008F, '');
        foreach ($sheets as $index => $sheet) {
            $relId = 'rId'.($index + 1);
            $relUtf16 = mb_convert_encoding($relId, 'UTF-16LE', 'UTF-8');
            $nameUtf16 = mb_convert_encoding($sheet['name'], 'UTF-16LE', 'UTF-8');
            $payload = pack('VVV', $sheet['state'], $index + 1, intdiv(strlen($relUtf16), 2))
                .$relUtf16
                .pack('V', intdiv(strlen($nameUtf16), 2))
                .$nameUtf16;
            $workbookBin .= $biffRecord(0x009C, $payload);
        }
        $workbookBin .= $biffRecord(0x0090, '').$biffRecord(0x0084, '');
    } else {
        $workbookBin = $rawWorkbookBin;
    }

    $baseTmp = tempnam(sys_get_temp_dir(), 'xlsb_fix_');
    $tmp = $baseTmp.'.xlsb';
    $zip = new ZipArchive;
    expect($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.bin"/></Relationships>');
    $zip->addFromString('xl/workbook.bin', $workbookBin);
    foreach ($sheets as $index => $_sheet) {
        $zip->addFromString('xl/worksheets/sheet'.($index + 1).'.bin', $biffRecord(0x0081, '').$biffRecord(0x0082, ''));
    }
    $zip->close();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    @unlink($baseTmp);

    return $bytes;
}

test('SpreadsheetPrepareStrategy отклоняет service-only XLSB без запуска LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    $serviceXlsb = buildSyntheticXlsbFixture([
        ['name' => 'RV_DATA', 'state' => 0],
        ['name' => 'HiddenNotes', 'state' => 1],
    ]);
    [$fSvc, $docSvcId] = seedDispatcherFixture($serviceXlsb, 'service-only.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
    $ctxSvc = $fSvc->context();
    $outSvc = app(PrepareHandler::class)->execute($fSvc->input, $ctxSvc);
    expect($outSvc)->toBeInstanceOf(StageSucceeded::class)
        ->and($outSvc->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($outSvc->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
        ->and($tools->calls('soffice_bin'))->toBe([])
        ->and(app(WorkFinalizer::class)->finish($ctxSvc->lease(), $outSvc)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docSvcId)->value('status'))->toBe('unprocessable');
});

test('SpreadsheetPrepareStrategy отклоняет нечитаемый XLSB без запуска LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    config(['ai.prepare.rust_excel_prepare_enabled' => false]);
    $corruptXlsb = buildSyntheticXlsbFixture([], rawWorkbookBin: 'corrupt-non-biff12');
    [$fBad, $docBadId] = seedDispatcherFixture($corruptXlsb, 'corrupt.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
    $ctxBad = $fBad->context();
    $outBad = app(PrepareHandler::class)->execute($fBad->input, $ctxBad);
    expect($outBad)->toBeInstanceOf(StageSucceeded::class)
        ->and($outBad->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($outBad->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
        ->and($outBad->result->detail)->toContain('прочитать структуру листов')
        ->and($tools->calls('soffice_bin'))->toBe([])
        ->and(app(WorkFinalizer::class)->finish($ctxBad->lease(), $outBad)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docBadId)->value('status'))->toBe('unprocessable');
});

test('SpreadsheetPrepareStrategy пропускает допустимый XLSB в LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("Смета XLSB")');

    $validXlsb = buildSyntheticXlsbFixture([
        ['name' => 'Смета', 'state' => 0],
        ['name' => 'HiddenNotes', 'state' => 1],
    ]);
    [$fOk, $docOkId] = seedDispatcherFixture($validXlsb, 'estimate.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
    $ctxOk = $fOk->context();
    $outOk = app(PrepareHandler::class)->execute($fOk->input, $ctxOk);
    expect($tools->calls('soffice_bin'))->toHaveCount(1)
        ->and(app(WorkFinalizer::class)->finish($ctxOk->lease(), $outOk)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docOkId)->value('status'))->toBe('prepared');
});

test('SpreadsheetPrepareStrategy проверяет реальную видимость листов .xls и отклоняет hidden-sheet XLS без LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    config(['ai.prepare.xlsx_max_rows' => 1]);
    $xlsBook = new Spreadsheet;
    $hiddenEstimate = $xlsBook->getActiveSheet();
    $hiddenEstimate->setTitle('СкрытаяСмета');
    $hiddenEstimate->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hiddenEstimate->setCellValue('A1', 'Строка 1');
    $hiddenEstimate->setCellValue('A2', 'Строка 2');

    $visibleService = $xlsBook->createSheet();
    $visibleService->setTitle('RV_DATA');
    $visibleService->setCellValue('A1', 'service-secret');

    $tmp = tempnam(sys_get_temp_dir(), 'hidden_xls_').'.xls';
    (new XlsWriter($xlsBook))->save($tmp);
    $xlsBook->disconnectWorksheets();
    $xlsBytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    [$f, $docId] = seedDispatcherFixture($xlsBytes, 'hidden-only.xls', 'xls', 'application/vnd.ms-excel');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);

    expect($outcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($outcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($outcome->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
        ->and($tools->calls('soffice_bin'))->toBe([])
        ->and(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docId)->value('status'))->toBe('unprocessable');
});

test('SpreadsheetPrepareStrategy при mixed-sheet fallback фильтрует XLSX для LibreOffice без утечки служебных листов', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->configure(key: 'soffice_bin', code: <<<'PY'
import xml.etree.ElementTree as ET
import zipfile

if args == ['--version']:
    print('LibreOffice 7.6.4.1 30(Build:4)')
    sys.exit(0)

src = Path(args[-1])
with zipfile.ZipFile(src) as zf:
    wb = ET.fromstring(zf.read('xl/workbook.xml'))
    visible = []
    for elem in wb.iter():
        if elem.tag.endswith('}sheet') or elem.tag == 'sheet':
            if elem.attrib.get('state', 'visible') == 'visible':
                visible.append(elem.attrib['name'])

if 'RV_DATA' in visible:
    sys.exit('RV_DATA service sheet leaked as visible to LibreOffice')

out = Path(args[args.index('--outdir') + 1]) / src.with_suffix('.pdf').name
out.write_text('%PDF-1.4\n' + ','.join(visible))
PY);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("Смета чистая позиция 1")');

    config(['ai.prepare.xlsx_max_rows' => 1]);

    // Mixed XLSX exceeding grid limits -> selectively hides RV_DATA before LibreOffice
    $mixedXlsx = new Spreadsheet;
    $s1 = $mixedXlsx->getActiveSheet();
    $s1->setTitle('Смета');
    $s1->setCellValue('A1', 'Строка 1');
    $s1->setCellValue('A2', 'Строка 2');
    $s2 = $mixedXlsx->createSheet();
    $s2->setTitle('RV_DATA');
    $s2->setCellValue('A1', 'SECRET_SERVICE_CELL');

    $tmpXlsx = tempnam(sys_get_temp_dir(), 'mixed_xlsx_').'.xlsx';
    (new XlsxWriter($mixedXlsx))->save($tmpXlsx);
    $mixedXlsx->disconnectWorksheets();
    $xlsxBytes = (string) file_get_contents($tmpXlsx);
    @unlink($tmpXlsx);

    [$fXlsx, $docXlsxId] = seedDispatcherFixture($xlsxBytes, 'mixed.xlsx', 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    $ctxXlsx = $fXlsx->context();
    $outXlsx = app(PrepareHandler::class)->execute($fXlsx->input, $ctxXlsx);
    expect($tools->calls('soffice_bin'))->toHaveCount(1)
        ->and(app(WorkFinalizer::class)->finish($ctxXlsx->lease(), $outXlsx)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docXlsxId)->value('status'))->toBe('prepared');

    $repXlsx = DB::table('prc_document_representations')->where('document_version_id', $fXlsx->input->documentVersionId)->where('range_key', 'complete')->first();
    expect(Storage::disk($repXlsx->disk)->get($repXlsx->storage_path))
        ->toContain('Смета чистая позиция 1')
        ->not->toContain('RV_DATA', 'SECRET_SERVICE_CELL');
});

test('SpreadsheetPrepareStrategy при mixed-sheet fallback отклоняет mixed XLS без утечки служебных листов', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    config(['ai.prepare.xlsx_max_rows' => 1]);

    // Mixed XLS exceeding grid limits -> selective conversion unavailable, fails closed without LibreOffice
    $mixedXls = new Spreadsheet;
    $xs1 = $mixedXls->getActiveSheet();
    $xs1->setTitle('Смета');
    $xs1->setCellValue('A1', 'Строка 1');
    $xs1->setCellValue('A2', 'Строка 2');
    $xs2 = $mixedXls->createSheet();
    $xs2->setTitle('RV_DATA');
    $xs2->setCellValue('A1', 'SECRET_SERVICE_CELL');

    $tmpXls = tempnam(sys_get_temp_dir(), 'mixed_xls_').'.xls';
    (new XlsWriter($mixedXls))->save($tmpXls);
    $mixedXls->disconnectWorksheets();
    $xlsBytes = (string) file_get_contents($tmpXls);
    @unlink($tmpXls);

    [$fXls, $docXlsId] = seedDispatcherFixture($xlsBytes, 'mixed.xls', 'xls', 'application/vnd.ms-excel');
    $ctxXls = $fXls->context();
    $outXls = app(PrepareHandler::class)->execute($fXls->input, $ctxXls);
    expect($outXls)->toBeInstanceOf(StageSucceeded::class)
        ->and($outXls->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($outXls->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
        ->and($tools->calls('soffice_bin'))->toBe([])
        ->and(app(WorkFinalizer::class)->finish($ctxXls->lease(), $outXls)->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_documents')->where('id', $docXlsId)->value('status'))->toBe('unprocessable');
});

test('PdfPrepareStrategy точно считает avg_chars_per_page на 40000-символьной кириллической странице', function (): void {
    $cyrillic40k = str_repeat('Ж', 40_000);
    $tools40k = new class($cyrillic40k) implements PdfPreparationTools
    {
        public function __construct(private string $text) {}

        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return 1;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            return new PdfBatchText(
                "[page:1]\n".$this->text."\n",
                [new PreparePage(1, PageTextStatus::NativeText)],
                0.01,
            );
        }
    };

    $f = new PrepareFixtures('%PDF-fixture');
    $deliveries = 0;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools40k)->execute($f->input, $ctx);
        $deliveries++;
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    } while ($outcome instanceof StagePartial && $deliveries < 5);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $meta = json_decode($rep->meta, true, flags: JSON_THROW_ON_ERROR);
    expect($meta['avg_chars_per_page'])->toBe(40_000);
});

test('PrepareHandler не оставляет reserved-строк при StagePartial после ToolFailed batch split', function (): void {
    $fSplit = new PrepareFixtures('%PDF-fixture');
    $failingTools = new class implements PdfPreparationTools
    {
        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return 2;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            throw new ToolFailed('page_timeout', reason: 'page_timeout');
        }
    };
    $ctxSplit = $fSplit->context();
    $splitOutcome = $fSplit->handler($failingTools)->execute($fSplit->input, $ctxSplit);
    expect($splitOutcome)->toBeInstanceOf(StagePartial::class)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->where('status', 'reserved')->count())->toBe(0);
});

test('повышение prepare_artifact_max_bytes до 16 MiB пропускает результат 9 MiB', function (): void {
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->prepare_artifact_max_bytes = 16 * 1024 * 1024;
    $settings->save();

    $nineMbText = str_repeat('A', 9 * 1024 * 1024);
    $tools9Mb = new class($nineMbText) implements PdfPreparationTools
    {
        public function __construct(private string $text) {}

        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return 1;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            return new PdfBatchText(
                "[page:1]\n".$this->text."\n",
                [new PreparePage(1, PageTextStatus::NativeText)],
                0.01,
            );
        }
    };
    $f9Mb = new PrepareFixtures('%PDF-9mb');
    $deliveries = 0;
    do {
        $ctx = $f9Mb->context();
        $outcome = $f9Mb->handler($tools9Mb)->execute($f9Mb->input, $ctx);
        $deliveries++;
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    } while ($outcome instanceof StagePartial && $deliveries < 5);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f9Mb->input->documentVersionId)->where('range_key', 'complete')->first();
    $run = new AnalysisRunSnapshot(
        id: new ProcessUuid((string) Str::uuid()),
        documentVersionId: $f9Mb->input->documentVersionId,
        representationId: (int) $rep->id,
        representationHash: new ContentHash(bin2hex(hash('sha256', "[page:1]\n".$nineMbText."\n", true))),
        recipe: AiFixtures::recipe(),
        generation: 1,
        expectedDocumentHeadGeneration: 1,
        expectedAnalysisGeneration: 1,
        requestedReason: 'test_9mb',
    );
    expect(strlen(app(AnalysisRepresentation::class)->text($run)))->toBeGreaterThan(9 * 1024 * 1024);
});

test('NativeEstimatePrepareStrategy уважает archive_max_depth из DocumentAcquisitionSettings', function (): void {
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->archive_max_depth = 1;
    $settings->save();
    $gsfxBytes = (string) file_get_contents(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'));
    [$fDepth, $docDepthId] = seedDispatcherFixture($gsfxBytes, 'nested.gsfx', 'gsfx');
    DB::table('prc_documents')->where('id', $docDepthId)->update(['archive_depth' => 1]);
    $ctxDepth = $fDepth->context();
    $depthOutcome = app(PrepareHandler::class)->execute($fDepth->input, $ctxDepth);
    expect($depthOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($depthOutcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($depthOutcome->result->reason)->toBe(UnprocessableReason::ArchiveDepthExceeded);
});

test('NativeEstimatePrepareStrategy вызывает execution->tick() при извлечении GSFX вложений', function (): void {
    $zipWithAttach = tempnam(sys_get_temp_dir(), 'gsfx_att_').'.gsfx';
    copy(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'), $zipWithAttach);
    $zip = new ZipArchive;
    $zip->open($zipWithAttach);
    $zip->addFromString('Attachments/spec.txt', 'Attachment body');
    $zip->close();
    $attBytes = (string) file_get_contents($zipWithAttach);
    @unlink($zipWithAttach);

    [$fAtt] = seedDispatcherFixture($attBytes, 'with_att.gsfx', 'gsfx');
    $tickCountingKeeper = new class implements LeaseKeeper
    {
        public int $heartbeats = 0;

        public function heartbeat(ExecutionLease $lease): LeaseRenewal
        {
            $this->heartbeats++;

            return LeaseRenewal::renewed(new DbInstant(new DateTimeImmutable('+360 seconds')));
        }

        public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
        {
            throw new LogicException('Unused');
        }
    };
    $attCtx = new ExecutionContext(
        FinalizeFixtures::running($fAtt->work),
        $tickCountingKeeper,
        app(ProcessClock::class),
        Duration::seconds(240),
        Duration::seconds(360),
        new Duration(1),
        Duration::seconds(30),
        Duration::seconds(30),
    );
    usleep(2000);
    $attOut = app(PrepareHandler::class)->execute($fAtt->input, $attCtx);
    expect($attOut)->toBeInstanceOf(StageSucceeded::class)
        ->and($attOut->result)->toBeInstanceOf(PreparedDocument::class)
        ->and($attOut->result->expandedChildDocumentIds)->toHaveCount(1)
        ->and($tickCountingKeeper->heartbeats)->toBeGreaterThanOrEqual(2);
});

test('AnalysisRepository фильтрует candidate representations по complete=true ДО ранжирования kind', function (): void {
    $s = new Spreadsheet;
    $s->getActiveSheet()->setTitle('Смета');
    $s->getActiveSheet()->setCellValue('A1', 'Позиция 1');
    $tmp = tempnam(sys_get_temp_dir(), 'rank_xls_').'.xlsx';
    (new XlsxWriter($s))->save($tmp);
    $s->disconnectWorksheets();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    [$f] = seedDispatcherFixture($bytes, 'estimate.xlsx', 'xlsx');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $version = DocumentVersion::query()->findOrFail($f->input->documentVersionId);
    $preparedGrid = DB::table('prc_document_representations')
        ->where('document_version_id', $version->id)
        ->where('kind', RepresentationKind::TextGrid->value)
        ->first();

    // Insert an imported 'text' representation with range_key='complete' but coverage_manifest complete=false
    $disk = app(FileLocationResolver::class)->currentDocumentsDisk();
    Storage::disk($disk)->put('documents/imported-incomplete.txt', 'incomplete imported text');
    app(FinalizeRepresentationAction::class)->execute($version, RepresentationKind::Text, [
        'storage_path' => 'documents/imported-incomplete.txt',
        'disk' => $disk,
        'mime' => 'text/plain',
        'size_bytes' => strlen('incomplete imported text'),
        'page_count' => 3,
        'generated_at' => now(),
    ]);

    $repo = app(AnalysisRepository::class);
    $candidate = $repo->preparedCandidate($version->id);
    $backlog = $repo->preparedPages(1)->current();

    expect($candidate)->not->toBeNull()
        ->and($candidate->representationId)->toBe((int) $preparedGrid->id)
        ->and($backlog)->toHaveCount(1)
        ->and($backlog[0]->representationId)->toBe((int) $preparedGrid->id);

    // A version with ONLY complete=false must NOT be returned
    $incompleteDoc = Document::factory()->create();
    $blobDomain = DocumentStorageFixtures::domain();
    $incompleteRevision = DocumentStorageFixtures::observe(
        new DocumentHead($incompleteDoc->id, 1, null),
        DocumentStorageFixtures::upload('incomplete-only', $blobDomain),
        new SourceDocumentMetadata('only.pdf', 'application/pdf'),
    );
    $incompleteVersion = DocumentVersion::query()->findOrFail($incompleteRevision->id);
    app(FinalizeRepresentationAction::class)->execute($incompleteVersion, RepresentationKind::Text, [
        'storage_path' => 'documents/imported-incomplete.txt',
        'disk' => $disk,
        'mime' => 'text/plain',
        'size_bytes' => strlen('incomplete imported text'),
        'page_count' => 2,
        'generated_at' => now(),
    ]);
    expect($repo->preparedCandidate($incompleteVersion->id))->toBeNull();
});

test('ImagePrepareStrategy извлекает постраничный текст и PreparePage для реального 2-страничного TIFF', function (): void {
    $tiffPath = tempnam(sys_get_temp_dir(), 'p36_tiff_').'.tiff';
    $py = <<<'PY'
import sys
from PIL import Image, ImageDraw, ImageFont

pages = []
for idx, text in enumerate(["PAGE ONE ESTIMATE 100", "PAGE TWO TOTAL 200"], start=1):
    img = Image.new("L", (800, 180), 255)
    draw = ImageDraw.Draw(img)
    try:
        font = ImageFont.truetype("/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf", 40)
    except Exception:
        font = ImageFont.load_default(size=36)
    draw.text((30, 60), text, fill=0, font=font)
    pages.append(img)

pages[0].save(sys.argv[1], format="TIFF", compression="tiff_deflate", save_all=True, append_images=pages[1:])
PY;
    $gen = new Process(['python3', '-c', $py, $tiffPath]);
    $gen->mustRun();
    $tiffBytes = (string) file_get_contents($tiffPath);
    @unlink($tiffPath);

    [$f, $docId] = seedDispatcherFixture($tiffBytes, 'scan-2page.tiff', 'tiff', 'image/tiff');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $coverage = json_decode($rep->coverage_manifest, true, flags: JSON_THROW_ON_ERROR);
    $meta = json_decode($rep->meta, true, flags: JSON_THROW_ON_ERROR);
    $text = Storage::disk($rep->disk)->get($rep->storage_path);

    expect(DB::table('prc_documents')->where('id', $docId)->value('status'))->toBe('prepared')
        ->and($rep->page_count)->toBe(2)
        ->and($meta['page_count'])->toBe(2)
        ->and($coverage['pages'])->toHaveCount(2)
        ->and($coverage['pages'][0]['page'])->toBe(1)
        ->and($coverage['pages'][0]['status'])->toBe(PageTextStatus::OcrText->value)
        ->and($coverage['pages'][1]['page'])->toBe(2)
        ->and($coverage['pages'][1]['status'])->toBe(PageTextStatus::OcrText->value)
        ->and($text)->toContain('[page:1]', '[page:2]', 'PAGE ONE', 'PAGE TWO');
});

test('AnalysisRepresentation::source() и anchored() поддерживают 3500-позиционный GGE (~2.2 MiB) и ячейку text_grid с литералом [page:2]', function (): void {
    // 1. 3,500-position GGE document (~2.2 MiB pretty JSON) stays well under 65,536 anchors
    $items = [];
    for ($i = 1; $i <= 3500; $i++) {
        $items[] = [
            'kind' => 'item',
            'section_num' => (string) ((int) (($i - 1) / 100) + 1),
            'section_name' => 'Раздел '.((int) (($i - 1) / 100) + 1),
            'num' => (string) $i,
            'prefix' => 'ФЕР',
            'code' => sprintf('01-01-%03d-01', $i % 999),
            'name' => 'Монтаж трубопровода стального электросварного диаметром 150 мм в стеснённых условиях с изоляцией позиция номер '.$i,
            'unit' => 'м',
            'quantity' => '12.50',
            'quantity_formula' => '6.25*2',
            'price_cur' => '4520.30',
            'price_base' => '1230.10',
            'resources' => [],
        ];
    }
    $ggePayload = [
        'schema_family' => 'gge_rim',
        'schema_version' => '3_01',
        'guid' => '11111111-2222-3333-4444-555555555555',
        'sections' => [['num' => '1', 'name' => 'Раздел 1']],
        'items' => $items,
    ];
    $ggeJson = json_encode($ggePayload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    expect(strlen($ggeJson))->toBeGreaterThan(2_000_000);

    $sectionCoverage = json_encode([
        'unit' => 'section',
        'source_units' => 1,
        'covered' => [[0, 1]],
        'missing' => [],
        'complete' => true,
    ], JSON_THROW_ON_ERROR);

    $repr = app(AnalysisRepresentation::class);
    $source = $repr->source($ggeJson, ContentHash::of($ggeJson), $sectionCoverage);
    expect($source->pageCount)->toBe(8)
        ->and(count($source->anchors))->toBeLessThan(4000)
        ->and($repr->anchored($ggeJson, new PageRange(0, 1), $sectionCoverage))
        ->toContain('[page:0]', '[page:0:line:0;row_index:0]', 'gge_rim');

    // 2. text_grid cell containing literal "\n[page:2]\n" must anchor uniformly as 'row'
    $s = new Spreadsheet;
    $s->getActiveSheet()->setTitle('Смета');
    $s->getActiveSheet()->setCellValue('A1', "Позиция 1\n[page:2]\nПримечание");
    $s->getActiveSheet()->setCellValue('B1', 1500);
    $tmp = tempnam(sys_get_temp_dir(), 'lit_page_').'.xlsx';
    (new XlsxWriter($s))->save($tmp);
    $s->disconnectWorksheets();
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    [$f] = seedDispatcherFixture($bytes, 'literal-page.xlsx', 'xlsx');
    $ctx = $f->context();
    $outcome = app(PrepareHandler::class)->execute($f->input, $ctx);
    expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);

    $rep = DB::table('prc_document_representations')->where('document_version_id', $f->input->documentVersionId)->where('range_key', 'complete')->first();
    $gridText = Storage::disk($rep->disk)->get($rep->storage_path);
    $gridSource = $repr->source($gridText, ContentHash::of($gridText), $rep->coverage_manifest);
    $anchoredGrid = $repr->anchored($gridText, new PageRange(0, $gridSource->pageCount), $rep->coverage_manifest);

    expect($anchoredGrid)->toContain('[page:0:line:0;row_index:0]', '[page:2]')
        ->and($repr->anchored($gridText))->toContain('[page:0:line:0;row_index:0]');
});

test('NativeEstimatePrepareStrategy пробрасывает QueryException при публикации GSFX вложений вместо UnreadableFormat', function (): void {
    $zipWithAttach = tempnam(sys_get_temp_dir(), 'gsfx_qe_').'.gsfx';
    copy(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'), $zipWithAttach);
    $zip = new ZipArchive;
    $zip->open($zipWithAttach);
    $zip->addFromString('Attachments/spec.txt', 'Attachment body');
    $zip->close();
    $attBytes = (string) file_get_contents($zipWithAttach);
    @unlink($zipWithAttach);

    [$fAtt] = seedDispatcherFixture($attBytes, 'with_att_qe.gsfx', 'gsfx');
    $source = app(PrepareSourceRepository::class)->get($fAtt->input->documentVersionId);
    $lease = FinalizeFixtures::running($fAtt->work);
    $reservations = app(PrepareStorageRepository::class)->reserve($lease);
    $ctx = app(ExecutionContextFactory::class)->open($lease);

    $dir = storage_path('app/testing/gsfx-qe-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);
    copy(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'), $dir.'/source.gsfx');
    $z2 = new ZipArchive;
    $z2->open($dir.'/source.gsfx');
    $z2->addFromString('Attachments/spec.txt', 'Attachment body');
    $z2->close();

    DB::unprepared("CREATE FUNCTION fixture_gsfx_attach_db_fail() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'fixture gsfx attachment db outage'; END \$\$");
    DB::unprepared('CREATE TRIGGER fixture_gsfx_attach_db_fail BEFORE INSERT ON prc_documents FOR EACH ROW EXECUTE FUNCTION fixture_gsfx_attach_db_fail()');

    try {
        $strategy = app(NativeEstimatePrepareStrategy::class);
        $evidence = new DocumentFormatEvidence(DocumentFormat::Gsfx, 'gsfx', 'application/octet-stream', NativeEstimatePrepareStrategy::class, null, null);
        expect(fn () => $strategy->execute($source, $evidence, $reservations, $dir, $ctx, hrtime(true) / 1e9 + 60))
            ->toThrow(QueryException::class, 'fixture gsfx attachment db outage');
    } finally {
        DB::unprepared('DROP TRIGGER fixture_gsfx_attach_db_fail ON prc_documents');
        DB::unprepared('DROP FUNCTION fixture_gsfx_attach_db_fail()');
        File::deleteDirectory($dir);
    }
});

test('OcrConverter, LibreOfficeConverter, TextGridRenderer и NativeEstimateParser прерывают долгий subprocess при LeaseLost', function (string $strategyKind): void {
    $tools = FakePrepareTools::instance();
    $dir = storage_path('app/testing/lease-midrun-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);

    try {
        [$f] = seedDispatcherFixture('payload', 'doc.bin', 'bin');
        $source = app(PrepareSourceRepository::class)->get($f->input->documentVersionId);
        $baseLease = FinalizeFixtures::running($f->work);
        $reservations = app(PrepareStorageRepository::class)->reserve($baseLease);

        $lostAfterFirstKeeper = new class implements LeaseKeeper
        {
            public function heartbeat(ExecutionLease $lease): LeaseRenewal
            {
                return LeaseRenewal::lost();
            }

            public function checkpoint(ExecutionLease $lease, StageCheckpoint $checkpoint, int $expectedSeq): CheckpointResult
            {
                throw new LogicException('Unused');
            }
        };

        $ctx = new ExecutionContext(
            $baseLease,
            $lostAfterFirstKeeper,
            app(ProcessClock::class),
            Duration::seconds(240),
            Duration::seconds(360),
            new Duration(1),
            Duration::seconds(30),
            Duration::seconds(30),
        );
        usleep(2000);

        $slowCode = "import time\ntime.sleep(5)";
        if ($strategyKind === 'image') {
            copy(resource_path('corpus/estimates/samples/EST-PNG-PIXEL-001.png'), $dir.'/source.png');
            $tools->configure(key: 'ocrmypdf_bin', code: $slowCode);
            $strategy = app(ImagePrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Png, 'png', 'image/png', ImagePrepareStrategy::class, null, null);
        } elseif ($strategyKind === 'word') {
            file_put_contents($dir.'/source.rtf', '{\rtf1\ansi Test}');
            $tools->configure(key: 'soffice_bin', code: $slowCode);
            $strategy = app(WordPrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Rtf, 'rtf', 'application/rtf', WordPrepareStrategy::class, null, null);
        } elseif ($strategyKind === 'spreadsheet') {
            $s = new Spreadsheet;
            $s->getActiveSheet()->setCellValue('A1', 'x');
            (new XlsxWriter($s))->save($dir.'/source.xlsx');
            $s->disconnectWorksheets();
            $tools->configure(key: 'php_bin', code: $slowCode);
            $strategy = app(SpreadsheetPrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Xlsx, 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', SpreadsheetPrepareStrategy::class, null, null);
        } else {
            copy(resource_path('corpus/estimates/samples/EST-GSFX-SYNTHETIC-001.gsfx'), $dir.'/source.gsfx');
            $tools->configure(key: 'php_bin', code: $slowCode);
            $strategy = app(NativeEstimatePrepareStrategy::class);
            $evidence = new DocumentFormatEvidence(DocumentFormat::Gsfx, 'gsfx', 'application/octet-stream', NativeEstimatePrepareStrategy::class, null, null);
        }

        $started = hrtime(true);
        Assert::assertInstanceOf(PrepareReservations::class, $reservations);
        $execute = $strategy instanceof SpreadsheetPrepareStrategy ? $strategy->executeSpreadsheet(...) : $strategy->execute(...);
        expect(fn () => $execute($source, $evidence, $reservations, $dir, $ctx, hrtime(true) / 1e9 + 200))
            ->toThrow(LeaseLost::class);
        expect((hrtime(true) - $started) / 1e9)->toBeLessThan(2.5);
    } finally {
        File::deleteDirectory($dir);
    }
})->with(['image', 'word', 'spreadsheet', 'native']);

test('PdfTextExtractor и TextGridRenderer пропускают >9 MiB при prepare_artifact_max_bytes = 16 MiB и PdfPrepareStrategy проверяет ceiling до BlobStore', function (): void {
    // 1. 16 MiB setting allows >9 MiB output in both PdfTextExtractor and TextGridRenderer
    $settings = app(DocumentAcquisitionSettings::class);
    $settings->prepare_artifact_max_bytes = 16 * 1024 * 1024;
    $settings->save();

    $tools = FakePrepareTools::instance();
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'sys.stdout.write("A" * (9 * 1024 * 1024 + 1024))');

    $dir = storage_path('app/testing/ceiling-'.bin2hex(random_bytes(4)));
    mkdir($dir, 0700, true);
    $pdfPath = $dir.'/dummy.pdf';
    file_put_contents($pdfPath, '%PDF-1.4');

    $s = new Spreadsheet;
    $sheet = $s->getActiveSheet();
    $sheet->setTitle('Смета');
    for ($r = 1; $r <= 1000; $r++) {
        $rowBlock = '';
        for ($k = 0; $k < 80; $k++) {
            $rowBlock .= hash('sha512', $r.':'.$k);
        }
        $sheet->setCellValue("A{$r}", substr($rowBlock, 0, 10_000));
    }
    $xlsxPath = $dir.'/large.xlsx';
    (new XlsxWriter($s))->save($xlsxPath);
    $s->disconnectWorksheets();

    try {
        $extracted = app(PdfTextExtractor::class)->extractAnchoredPages($pdfPath, $dir, null, hrtime(true) / 1e9 + 30);
        expect(strlen($extracted['text']))->toBeGreaterThan(9 * 1024 * 1024);

        $rendered = app(TextGridRenderer::class)->render($xlsxPath, 'xlsx', microtime(true) + 60);
        expect($rendered)->not->toBeFalse()
            ->and(strlen($rendered['text']))->toBeGreaterThan(9 * 1024 * 1024);
    } finally {
        File::deleteDirectory($dir);
    }

    // 2. Reset to 8 MiB: PdfPrepareStrategy checks ceiling BEFORE BlobStore::put (splits 2-page, blocks 1-page)
    $settings->prepare_artifact_max_bytes = 8 * 1024 * 1024;
    $settings->save();

    $oversizeTools = new class implements PdfPreparationTools
    {
        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return 2;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            return new PdfBatchText(
                "[page:1]\n".str_repeat('B', 9 * 1024 * 1024)."\n",
                [new PreparePage(1, PageTextStatus::NativeText), new PreparePage(2, PageTextStatus::NativeText)],
                0.01,
            );
        }
    };
    $fSplit = new PrepareFixtures('%PDF-oversize-2page');
    $ctxSplit = $fSplit->context();
    $splitOut = $fSplit->handler($oversizeTools)->execute($fSplit->input, $ctxSplit);
    expect($splitOut)->toBeInstanceOf(StagePartial::class)
        ->and($splitOut->checkpoint->pending)->toHaveCount(2)
        ->and(DB::table('prc_storage_reservations')->where('phase', 'prepare')->where('status', 'reserved')->count())->toBe(0);
});

test('PdfPrepareStrategy возвращает StageBlocked(DocumentQuality) на 1-страничном батче > ceiling до BlobStore', function (): void {
    $singletonOversizeTools = new class implements PdfPreparationTools
    {
        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return 1;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            return new PdfBatchText(
                "[page:1]\n".str_repeat('B', 9 * 1024 * 1024)."\n",
                [new PreparePage(1, PageTextStatus::NativeText)],
                0.01,
            );
        }
    };
    $fSingle = new PrepareFixtures('%PDF-oversize-1page');
    $ctxSingle = $fSingle->context();
    $singleOut = $fSingle->handler($singletonOversizeTools)->execute($fSingle->input, $ctxSingle);
    expect($singleOut)->toBeInstanceOf(StageBlocked::class)
        ->and($singleOut->reason)->toBe(BlockedReason::DocumentQuality);
});

test('PdfPrepareStrategy ограничивает ресурсные сбои ToolFailed(SIGKILL/memory_limit) и переводит в blocked без бесконечных StagePartial', function (int $pages, ?int $exitCode, ?string $reason): void {
    $tools = new class($pages, $exitCode, $reason) implements PdfPreparationTools
    {
        public int $calls = 0;

        public function __construct(
            private int $pages,
            private ?int $exitCode,
            private ?string $reason,
        ) {}

        public function pageCount(string $source, string $directory, ExecutionContext $execution, float $deadline): int
        {
            return $this->pages;
        }

        public function batch(string $source, string $directory, PrepareRange $range, ExecutionContext $execution, float $deadline): PdfBatchText
        {
            $this->calls++;

            throw new ToolFailed($this->reason ?? 'sigkill', reason: $this->reason, exitCode: $this->exitCode);
        }
    };

    $f = new PrepareFixtures('%PDF-oom-loop');
    $deliveries = 0;
    $outcome = null;
    do {
        $ctx = $f->context();
        $outcome = $f->handler($tools)->execute($f->input, $ctx);
        $deliveries++;
        expect(app(WorkFinalizer::class)->finish($ctx->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    } while ($outcome instanceof StagePartial && $deliveries < 10);

    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::ConverterPolicyIncompatible)
        ->and($deliveries)->toBeLessThanOrEqual(3)
        ->and($tools->calls)->toBe($deliveries);
})->with([
    'multi-page SIGKILL (-9)' => [16, -9, null],
    'multi-page memory_limit' => [16, -15, 'memory_limit'],
    'single-page SIGKILL (-9)' => [1, -9, null],
]);

test('WordPrepareStrategy не переводит документ в unprocessable при SIGKILL или page_timeout из PdfTextExtractor', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'import sys; sys.exit(137)');

    [$fWord] = seedDispatcherFixture('{\rtf1\ansi Договор}', 'contract-oom.rtf', 'rtf', 'application/rtf');
    $outcome = app(PrepareHandler::class)->execute($fWord->input, $fWord->context());
    expect($outcome)->toBeInstanceOf(StageBlocked::class)
        ->and($outcome->reason)->toBe(BlockedReason::ConverterPolicyIncompatible);
});

/** @return non-empty-string */
function makeFakeExcelPrepareScript(string $dir, string $name, int $exitCode, string $jsonPayload = ''): string
{
    $path = $dir.'/'.$name;
    if ($exitCode === 1) {
        file_put_contents($path, "#!/bin/sh\nexit 1\n");
    } else {
        file_put_contents($path, "#!/bin/sh\nout=\"\"\nprev=\"\"\nfor a in \"\$@\"; do\n  if [ \"\$prev\" = \"--output\" ]; then out=\"\$a\"; fi\n  prev=\"\$a\"\ndone\nprintf '%s' ".escapeshellarg($jsonPayload)." > \"\$out\"\nexit {$exitCode}\n");
    }
    chmod($path, 0755);

    return $path;
}

test('SpreadsheetPrepareStrategy с rust_excel_prepare_enabled обрабатывает XLSB в TextGrid без LibreOffice', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    $binDir = sys_get_temp_dir().'/sp_rust_ok_'.bin2hex(random_bytes(4));
    mkdir($binDir);

    try {
        $script = makeFakeExcelPrepareScript(
            $binDir,
            'agelto-estimates-kit',
            0,
            '{"ok":true,"text":"## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: Смета\n1\tНаименование\n2\tКабель АВВГ","sheets":1,"rows":2,"hidden_structured_sheets":["Source"],"workbook_manifest":{"visible_sheets":[{"name":"Смета","rows":2,"cols":1,"sheet_state":"visible"}],"candidate_row_candidates":{"total_candidate_rows":1,"total_priced_rows":0,"total_quantity_rows":0,"sheets":[]}}}',
        );

        config([
            'ai.prepare.rust_excel_prepare_enabled' => true,
            'llm.agenthub.doc_kit_binary' => $script,
        ]);

        $validXlsb = buildSyntheticXlsbFixture([['name' => 'Смета', 'state' => 0]]);
        [$fOk, $docOkId] = seedDispatcherFixture($validXlsb, 'rust-xlsb.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
        $ctxOk = $fOk->context();
        $outOk = app(PrepareHandler::class)->execute($fOk->input, $ctxOk);

        expect($outOk)->toBeInstanceOf(StageSucceeded::class)
            ->and($tools->calls('soffice_bin'))->toBe([])
            ->and(app(WorkFinalizer::class)->finish($ctxOk->lease(), $outOk)->status)->toBe(CompletionStatus::Applied)
            ->and(DB::table('prc_documents')->where('id', $docOkId)->value('status'))->toBe('prepared');

        $rep = DB::table('prc_document_representations')->where('document_version_id', $fOk->input->documentVersionId)->where('range_key', 'complete')->first();
        $meta = json_decode($rep->meta, true, flags: JSON_THROW_ON_ERROR);
        expect($rep->kind)->toBe(RepresentationKind::TextGrid->value)
            ->and($meta['tool'])->toBe('agelto-estimates-kit')
            ->and($meta['workbook_manifest']['candidate_row_candidates']['total_candidate_rows'])->toBe(1);
    } finally {
        array_map(static fn (string $f) => @unlink($f), glob($binDir.'/*') ?: []);
        @rmdir($binDir);
    }
});

test('SpreadsheetPrepareStrategy с rust_excel_prepare_enabled падает закрыто на exit 2 (security)', function (): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);

    $binDir = sys_get_temp_dir().'/sp_rust_sec_'.bin2hex(random_bytes(4));
    mkdir($binDir);

    try {
        $script = makeFakeExcelPrepareScript(
            $binDir,
            'agelto-estimates-kit',
            2,
            '{"ok":false,"kind":"security","code":"zip_xxe","message":"DOCTYPE forbidden","all_non_empty_sheets_service":false}',
        );
        config([
            'ai.prepare.rust_excel_prepare_enabled' => true,
            'llm.agenthub.doc_kit_binary' => $script,
        ]);

        $validXlsb = buildSyntheticXlsbFixture([['name' => 'Смета', 'state' => 0]]);
        [$fSec] = seedDispatcherFixture($validXlsb, 'rust-sec.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
        $outSec = app(PrepareHandler::class)->execute($fSec->input, $fSec->context());
        expect($outSec)->toBeInstanceOf(StageSucceeded::class)
            ->and($outSec->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
            ->and($outSec->result->reason)->toBe(UnprocessableReason::UnreadableFormat)
            ->and($tools->calls('soffice_bin'))->toBe([]);
    } finally {
        array_map(static fn (string $f) => @unlink($f), glob($binDir.'/*') ?: []);
        @rmdir($binDir);
    }
});

test('SpreadsheetPrepareStrategy с rust_excel_prepare_enabled отклоняет service-only limit и отправляет estimate limit в LibreOffice', function (bool $serviceOnly): void {
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: true, pdfContents: ["%PDF-1.4\n"]);
    $tools->configure(key: 'pdfinfo_bin', code: 'print("Pages: 1")');
    $tools->configure(key: 'pdftotext_bin', code: 'print("Fallback PDF text")');

    $binDir = sys_get_temp_dir().'/sp_rust_lim_'.bin2hex(random_bytes(4));
    mkdir($binDir);

    try {
        $payload = json_encode([
            'ok' => false,
            'kind' => 'limit',
            'code' => 'max_rows',
            'message' => 'too many rows',
            'all_non_empty_sheets_service' => $serviceOnly,
        ], JSON_THROW_ON_ERROR);
        $script = makeFakeExcelPrepareScript($binDir, 'agelto-estimates-kit', 3, $payload);

        config([
            'ai.prepare.rust_excel_prepare_enabled' => true,
            'llm.agenthub.doc_kit_binary' => $script,
        ]);

        $validXlsb = buildSyntheticXlsbFixture([['name' => 'Смета', 'state' => 0]]);
        [$f] = seedDispatcherFixture($validXlsb, 'rust-limit.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
        $out = app(PrepareHandler::class)->execute($f->input, $f->context());

        expect($out)->toBeInstanceOf(StageSucceeded::class);
        if ($serviceOnly) {
            expect($out->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
                ->and($tools->calls('soffice_bin'))->toBe([]);
        } else {
            expect($tools->calls('soffice_bin'))->toHaveCount(1);
        }
    } finally {
        array_map(static fn (string $f) => @unlink($f), glob($binDir.'/*') ?: []);
        @rmdir($binDir);
    }
})->with([
    'service-only limit' => [true],
    'estimate limit fallback' => [false],
]);

test('SpreadsheetPrepareStrategy с rust_excel_prepare_enabled откатывается на PHP PhpSpreadsheet при exit 1', function (): void {
    $binDir = sys_get_temp_dir().'/sp_rust_fb_'.bin2hex(random_bytes(4));
    mkdir($binDir);

    try {
        $script = makeFakeExcelPrepareScript($binDir, 'agelto-estimates-kit', 1);
        config([
            'ai.prepare.rust_excel_prepare_enabled' => true,
            'llm.agenthub.doc_kit_binary' => $script,
        ]);

        $book = new Spreadsheet;
        $book->getActiveSheet()->setTitle('Смета');
        $book->getActiveSheet()->setCellValue('A1', 'PHP фолбэк позиция');
        $tmpXlsx = tempnam(sys_get_temp_dir(), 'fb_xlsx_').'.xlsx';
        (new XlsxWriter($book))->save($tmpXlsx);
        $book->disconnectWorksheets();
        $xlsxBytes = (string) file_get_contents($tmpXlsx);
        @unlink($tmpXlsx);

        [$fPhp] = seedDispatcherFixture($xlsxBytes, 'php-fallback.xlsx', 'xlsx');
        $ctxPhp = $fPhp->context();
        $outPhp = app(PrepareHandler::class)->execute($fPhp->input, $ctxPhp);
        expect(app(WorkFinalizer::class)->finish($ctxPhp->lease(), $outPhp)->status)->toBe(CompletionStatus::Applied);
        $repPhp = DB::table('prc_document_representations')->where('document_version_id', $fPhp->input->documentVersionId)->where('range_key', 'complete')->first();
        expect(Storage::disk($repPhp->disk)->get($repPhp->storage_path))->toContain('PHP фолбэк позиция');
    } finally {
        array_map(static fn (string $f) => @unlink($f), glob($binDir.'/*') ?: []);
        @rmdir($binDir);
    }
});

test('сбой soffice повторяется в чистом каталоге и оставляет работу в карантине', function (string $format): void {
    config(['ai.prepare.rust_excel_prepare_enabled' => false, 'process.max_consecutive_deferrals' => 12]);
    $tools = FakePrepareTools::instance();
    $tools->soffice(succeeds: false);
    [$fixture, $id] = $format === 'rtf'
        ? seedDispatcherFixture('{\rtf1\ansi Test}', 'contract.rtf', 'rtf', 'application/rtf')
        : seedDispatcherFixture(buildSyntheticXlsbFixture([['name' => 'Смета', 'state' => 0]]), 'estimate.xlsb', 'xlsb', 'application/vnd.ms-excel.sheet.binary.macroenabled.12');
    $handler = app(PrepareHandler::class);
    $context = $fixture->context();
    for ($i = 0; $i <= 3; $i++) {
        if ($i > 0) {
            $context = app(ExecutionContextFactory::class)->open(FinalizeFixtures::rerun($fixture->work));
        }
        $outcome = $handler->execute($fixture->input, $context);
        expect($outcome)->toBeInstanceOf($i < 3 ? StageDeferred::class : StageBlocked::class)
            ->and($outcome->reason)->toBe($i < 3 ? DeferralReason::ConverterUnavailable : BlockedReason::DeferralLimit)
            ->and(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->status)->toBe(CompletionStatus::Applied);
    }
    $work = ExecutionFixtures::work($fixture->work);
    $attempt = DB::table('prc_process_attempts')->find($work->last_failure_attempt_id);
    expect($work->quarantine_tier)->toBe('auto_retry_exhausted')
        ->and($work->last_error_code)->toBe('converter_unavailable')
        ->and(json_decode($attempt->failure_context, true, flags: JSON_THROW_ON_ERROR))->toMatchArray(['tool' => 'libreoffice', 'exit_code' => 1])
        ->and(DB::table('prc_documents')->find($id)->status)->not->toBe('unprocessable');
    $paths = array_map(static fn (array $args): string => $args[array_search('--outdir', $args, true) + 1], $tools->calls('soffice_bin'));
    expect(array_unique($paths))->toHaveCount(4);
    foreach ($paths as $path) {
        expect(is_dir($path))->toBeFalse();
    }
})->with(['rtf', 'xlsb']);
