<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperPassportCell;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Screening\ScreeningCompleted;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderSendGate;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as PhpSpreadsheetXlsxWriter;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\ChunkAssemblyFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\Procurement\ExtractionFixture;
use Webmozart\Assert\Assert;

beforeEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    app(ParsingDictionarySeeder::class)->run();
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

function hybridScreeningProgress(StageOutcome $outcome): ScreeningProgress
{
    Assert::isInstanceOf($outcome, StagePartial::class);

    return Assert::isInstanceOf($outcome->checkpoint, ScreeningProgress::class);
}

/** @param  array<string, list<list<mixed>>>  $sheetsSpec */
function buildSampleXlsxBytes(array $sheetsSpec): string
{
    $spreadsheet = new Spreadsheet;
    $first = true;
    foreach ($sheetsSpec as $title => $rows) {
        $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
        $first = false;
        $sheet->setTitle((string) $title);
        $sheet->fromArray($rows);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'track2a_xlsx_').'.xlsx';
    (new PhpSpreadsheetXlsxWriter($spreadsheet))->save($tmp);
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

function captureColumnMapperReceipt(
    ExecutionLease $lease,
    AnalysisRunSnapshot $run,
    string $period,
    string $rawJson,
): void {
    $ctx = $run->recipe->llm;
    $repo = app(AnalysisRequestRepository::class);
    if ($repo->columnMapperContext($run->id) === null) {
        $repo->storeColumnMapperContext($run->id, $ctx);
    }
    $snapshot = $run->recipe->tasks->task(TaskPurpose::ColumnMapper);
    $inputHash = $run->columnMapperInputHash()->hex;

    $identity = new RequestIdentity(
        $run->recipe->hash->hex,
        $inputHash,
        OperationPurpose::Generate,
        0,
        $run->id->value,
    );
    $plan = new ProviderOperationPlan(
        identity: $identity,
        context: $ctx,
        pricing: FinancialFixtures::pricing(),
        consumerCorrelationId: $lease->workId->value->value,
        generation: new ProviderGenerationInput(
            $snapshot->prompt,
            'fixture',
            (new ProviderSchemaCompiler)->compile($snapshot->schema),
            purpose: TaskPurpose::ColumnMapper,
        ),
        spendScopeKey: 'doc_ver:'.$run->documentVersionId,
    );
    $op = app(AnalysisCallCoordinator::class)
        ->authorize($lease, $run->id, $plan, $period);
    FinancialFixtures::claim($op);
    $body = json_encode([
        'fixture_receipt' => 1,
        'outcome' => 'success',
        'cost' => '0.00100000',
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $rawJson]]]]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    app(RequestLedger::class)
        ->capture(app(RequestRepository::class)->get($op->physicalCallId), 200, $body);
}

test('HybridExcelTrack разбирает многолистовую книгу (12-гр. БИМ ОСНО 22% + 12-гр. РИМ с авто-исправлением перестановки гр. 10 и УСН 5%) через БД-словари', function (): void {
    $textGrid = implode("\n", [
        '## SHEET: ЛСР-БИМ',
        '[sheet:1:row:1]',
        "1\tЛокальный сметный расчет № ЛСР-01-БИМ",
        '[sheet:1:row:2]',
        "2\t№ п/п\tОбоснование\tНаименование работ и затрат\tЕд. изм.\tНа ед.\tКоэф.\tКол-во всего\tБаз. цена на ед.\tКоэффициенты\tВсего в баз. ценах\tИндексы\tВсего в текущем уровне цен",
        '[sheet:1:row:3]',
        "3\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:4]',
        "4\tРаздел 1\t\tОбщестроительные работы",
        '[sheet:1:row:5]',
        "5\t1\tФЕР01-01-001\tРазработка грунта\t100 м3\t2\t1\t2\t1 000,00\t1,10\t2 200,00\t5,00\t11 000,00",
        '[sheet:1:row:6]',
        "6\t\t04.1.02.05\tПесок строительный\tм3\t\t\t5\t100,00\t\t500,00\t2,00\t1 000,00",
        '[sheet:1:row:7]',
        "7\t2\tФЕР01-02-001\tУплотнение грунта\t100 м3\t4\t1\t4\t500,00\t\t2 000,00\t4,50\t9 000,00",
        '[sheet:1:row:8]',
        "8\t\t\tИтого по разделу 1\t\t\t\t\t\t\t\t\t20 000,00",
        '[sheet:1:row:9]',
        "9\t\t\tИтого без НДС\t\t\t\t\t\t\t\t\t20 000,00",
        '[sheet:1:row:10]',
        "10\t\t\tНДС 22%\t\t\t\t\t\t\t\t\t4 400,00",
        '[sheet:1:row:11]',
        "11\t\t\tВсего по смете с НДС\t\t\t\t\t\t\t\t\t24 400,00",
        '[sheet:1:row:12]',
        "12\t\t\tВозвратные суммы\t\t\t\t\t\t\t\t\t300,00",
        '## SHEET: ЛСР-РИМ',
        '[sheet:2:row:1]',
        "1\tЛокальный сметный расчет № ЛСР-02-РИМ",
        '[sheet:2:row:2]',
        "2\t№ п/п\tОбоснование\tНаименование работ и затрат\tЕд. изм.\tНа ед.\tКоэф.\tКол-во всего\tНа ед. баз.\tИндекс ГОСР\tНа ед. в текущем ур. цен\tКоэффициенты\tВсего в текущем уровне цен",
        '[sheet:2:row:3]',
        "3\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:2:row:4]',
        "4\tРаздел 1\t\tИнженерные сети",
        '[sheet:2:row:5]',
        "5\t1\tГЭСН16-01-001\tПрокладка трубопровода\tм\t10\t1\t10\t100,00\t2,50\t250,00\t1,20\t3 000,00",
        '[sheet:2:row:6]',
        "6\t2\tГЭСН16-01-002\tМонтаж задвижки\tшт\t4\t1\t4\t500,00\t3,50\t1 750,00\t\t7 000,00",
        '[sheet:2:row:7]',
        "7\t\t\tИтого без НДС\t\t\t\t\t\t\t\t\t10 000,00",
        '[sheet:2:row:8]',
        "8\t\t\tКомпенсация входного НДС при УСН\t\t\t\t\t\t\t\t\t1 000,00",
        '[sheet:2:row:9]',
        "9\t\t\tИтого с учетом компенсации НДС при УСН\t\t\t\t\t\t\t\t\t11 000,00",
        '[sheet:2:row:10]',
        "10\t\t\tНДС 5%\t\t\t\t\t\t\t\t\t550,00",
        '[sheet:2:row:11]',
        "11\t\t\tВсего по смете с НДС\t\t\t\t\t\t\t\t\t11 550,00",
        '## SHEET: RV_DATA',
        '[sheet:3:row:1]',
        "1\tСлужебный параметр\t42",
    ]);

    // Intentionally mislabel Sheet 2 (RIM) as BIM to verify Column10SwapInspector auto-correction!
    $mapperOutput = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ЛСР-БИМ',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 1,
            header_row_end: 2,
            data_row_start: 3,
            data_row_end: 7,
            totals_row_start: 8,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [
                new ColumnMapperPassportCell('estimate_number', 'ЛСР-01-БИМ'),
                new ColumnMapperPassportCell('base_year', '2001'),
            ],
        ),
        new ColumnMapperSheet(
            sheet_name: 'ЛСР-РИМ',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col, // WRONG! Should be auto-swapped to RIM!
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 1,
            header_row_end: 2,
            data_row_start: 3,
            data_row_end: 5,
            totals_row_start: 6,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [
                new ColumnMapperPassportCell('estimate_number', 'ЛСР-02-РИМ'),
                new ColumnMapperPassportCell('base_year', '2022'),
            ],
        ),
        new ColumnMapperSheet(
            sheet_name: 'RV_DATA',
            is_estimate_sheet: false,
            estimate_type: null,
            form_variant: null,
            calc_method: null,
            unit_scale_rub: 1,
            header_row_start: null,
            header_row_end: null,
            data_row_start: null,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::unmapped(),
            passport_cells: [],
        ),
    ]);

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $preview = $track->buildMapperPreview($textGrid, ['filename' => 'multi.xlsx']);
    expect($preview)->toContain('### COLUMN_MAPPER_METADATA', '## SHEET: ЛСР-БИМ', '## SHEET: ЛСР-РИМ')
        ->and($preview)->not->toContain('## SHEET: RV_DATA');

    $outcome = $track->extractFromTextGrid($textGrid, $mapperOutput, filename: 'multi.xlsx');

    expect($outcome->escalated)->toBeFalse()
        ->and($outcome->attachedResult)->not->toBeNull()
        ->and(ExtractionFixture::field($outcome->attachedResult, 'estimates'))->toHaveCount(2)
        ->and(ExtractionFixture::field($outcome->telemetry, 'column10_swap_corrected_sheets'))->toBe(['ЛСР-РИМ'])
        ->and(ExtractionFixture::field($outcome->column10Inspections, 'ЛСР-РИМ.swap_corrected'))->toBeTrue();

    $bimEstimate = $outcome->attachedResult['estimates'][0] ?? throw new RuntimeException('Нет сметы');
    expect(ExtractionFixture::field($bimEstimate, 'source_sheet_name'))->toBe('ЛСР-БИМ')
        ->and(ExtractionFixture::field($bimEstimate, 'estimate_number'))->toBe('ЛСР-01-БИМ')
        ->and(ExtractionFixture::field($bimEstimate, 'total_amount'))->toBe('24400.00')
        ->and(ExtractionFixture::field($bimEstimate, 'passport.form_variant'))->toBe(EstimateFormVariant::Bim421_12Col->value)
        ->and(ExtractionFixture::field($bimEstimate, 'passport.tax_regime'))->toBe(TaxRegime::OsnoVat22->value)
        ->and(ExtractionFixture::field($bimEstimate, 'passport.vat_rate'))->toBe('22.00')
        ->and(ExtractionFixture::field($bimEstimate, 'rows.1.source_location'))->toBe('sheet:1:row:5')
        ->and(ExtractionFixture::field($bimEstimate, 'rows.1.resources'))->toHaveCount(1)
        ->and(array_column($bimEstimate['totals'], 'kind'))->toContain(
            TotalKind::SubtotalNoVat->value,
            TotalKind::Vat->value,
            TotalKind::GrandTotal->value,
            TotalKind::ReturnableInformational->value,
        );

    $rimEstimate = $outcome->attachedResult['estimates'][1] ?? throw new RuntimeException('Нет сметы');
    expect(ExtractionFixture::field($rimEstimate, 'source_sheet_name'))->toBe('ЛСР-РИМ')
        ->and(ExtractionFixture::field($rimEstimate, 'total_amount'))->toBe('11550.00')
        ->and(ExtractionFixture::field($rimEstimate, 'passport.form_variant'))->toBe(EstimateFormVariant::Rim421_12Col->value)
        ->and(ExtractionFixture::field($rimEstimate, 'passport.calc_method'))->toBe(CalcMethod::ResourceIndex->value)
        ->and(ExtractionFixture::field($rimEstimate, 'passport.tax_regime'))->toBe(TaxRegime::UsnVat5->value)
        ->and(ExtractionFixture::field($rimEstimate, 'passport.input_vat_compensation_amount'))->toBe('1000.00')
        ->and(ExtractionFixture::field($rimEstimate, 'rows.1.unit_price_curr'))->toBe('250.00')
        ->and(ExtractionFixture::field($rimEstimate, 'rows.1.total_price_curr'))->toBe('3000.00')
        ->and(array_column($rimEstimate['totals'], 'kind'))->toContain(
            TotalKind::InputVatCompensation->value,
            TotalKind::SubtotalWithCompensation->value,
            TotalKind::Vat->value,
            TotalKind::GrandTotal->value,
        );
});

test('строго соблюдает порог эскалации >5% (ровно 5.00% проходит, 5.26% эскалирует) и эскалирует при конфликтах', function (): void {
    $track = new HybridExcelTrack(new AnalysisRepresentation);

    $buildGrid = static function (int $goodCount, int $badCount): string {
        $lines = [
            '## SHEET: ЛСР',
            '[sheet:1:row:1]',
            "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tКол-во\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
            '[sheet:1:row:2]',
            "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        ];
        $row = 3;
        for ($i = 1; $i <= $goodCount; $i++, $row++) {
            $lines[] = "[sheet:1:row:{$row}]";
            $lines[] = "{$row}\t{$i}\tФЕР01-{$i}\tРабота {$i}\tшт\t2\t1\t2\t100,00\t\t200,00\t5,00\t1 000,00";
        }
        for ($j = 1; $j <= $badCount; $j++, $row++) {
            $lines[] = "[sheet:1:row:{$row}]";
            // Deliberately broken arithmetic (2 * 100 != 999)
            $lines[] = "{$row}\t".($goodCount + $j)."\tФЕР99-{$j}\tБитая строка {$j}\tшт\t2\t1\t2\t100,00\t\t999,00\t5,00\t4 995,00";
        }

        return implode("\n", $lines);
    };

    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ЛСР',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [],
        ),
    ]);

    // 19 good + 1 bad = 1/20 = exactly 5.0000% -> MUST NOT escalate!
    // Wait: AttachedEstimateContract::validate() checks strict arithmetic on every row,
    // so test unparsed row ratio: 19 good items + 1 unparsed row = 1/20 = 5.00% vs 18 good + 1 unparsed = 1/19 = 5.26%!
    $buildUnparsedGrid = static function (int $goodCount, int $unparsedCount): string {
        $lines = [
            '## SHEET: ЛСР',
            '[sheet:1:row:1]',
            "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tКол-во\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
            '[sheet:1:row:2]',
            "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        ];
        $row = 3;
        for ($i = 1; $i <= $goodCount; $i++, $row++) {
            $lines[] = "[sheet:1:row:{$row}]";
            $lines[] = "{$row}\t{$i}\tФЕР01-{$i}\tРабота {$i}\tшт\t2\t1\t2\t100,00\t\t200,00\t5,00\t1 000,00";
        }
        for ($j = 1; $j <= $unparsedCount; $j++, $row++) {
            $lines[] = "[sheet:1:row:{$row}]";
            // Ambiguous row: text in col 10 (not name, not numeric, no pos/code)
            $lines[] = "{$row}\t\t\t\t\t\t\t\t\t\tНЕЧИТАЕМО_{$j}\t\t";
        }

        return implode("\n", $lines);
    };

    $exactlyFive = $track->extractFromTextGrid($buildUnparsedGrid(19, 1), $map);
    expect($exactlyFive->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($exactlyFive->telemetry, 'error_rate'))->toBe('0.050000')
        ->and(ExtractionFixture::field($exactlyFive->telemetry, 'rows_extracted'))->toBe(19)
        ->and(ExtractionFixture::field($exactlyFive->telemetry, 'unparsed_rows'))->toBe(1);

    $aboveFive = $track->extractFromTextGrid($buildUnparsedGrid(18, 1), $map);
    expect($aboveFive->escalated)->toBeTrue()
        ->and($aboveFive->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($aboveFive->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($aboveFive->targetComplexityTier)->toBe(ComplexityTier::Medium)
        ->and($aboveFive->escalationTriggers)->toContain('unparsed_row_ratio_exceeded')
        ->and(bccomp(EstimateBcMath::parse(Assert::string($aboveFive->telemetry['error_rate'] ?? null)) ?? throw new RuntimeException('Некорректная доля ошибок'), '0.050000', 6))->toBe(1);

    // Arithmetic >5% also escalates cleanly
    $badArith = $track->extractFromTextGrid($buildGrid(10, 2), $map);
    expect($badArith->escalated)->toBeTrue()
        ->and($badArith->escalationTriggers)->toContain('arithmetic_error_ratio_exceeded');

    // Zero rows extracted on declared estimate sheet -> escalates
    $emptyEstimateGrid = "## SHEET: ЛСР\n[sheet:1:row:1]\n1\t№\tШифр\tНаименование\n[sheet:1:row:2]\n2\t1\t2\t3";
    $zeroRows = $track->extractFromTextGrid($emptyEstimateGrid, $map);
    expect($zeroRows->escalated)->toBeTrue()
        ->and($zeroRows->escalationTriggers)->toContain('zero_rows_extracted');

    // Broken 425-FZ VAT arithmetic (subtotal 10000 + VAT 22% = 5000 != 2200) -> totals_verification_failed
    $badTotalsGrid = implode("\n", [
        '## SHEET: ЛСР',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tКол-во\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
        '[sheet:1:row:2]',
        "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:3]',
        "3\t1\tФЕР01\tРабота\tшт\t2\t1\t2\t100,00\t\t200,00\t50,00\t10 000,00",
        '[sheet:1:row:4]',
        "4\t\t\tИтого без НДС\t\t\t\t\t\t\t\t\t10 000,00",
        '[sheet:1:row:5]',
        "5\t\t\tНДС 22%\t\t\t\t\t\t\t\t\t5 000,00",
        '[sheet:1:row:6]',
        "6\t\t\tВсего по смете с НДС\t\t\t\t\t\t\t\t\t15 000,00",
    ]);
    $badTotals = $track->extractFromTextGrid($badTotalsGrid, $map);
    expect($badTotals->escalated)->toBeTrue()
        ->and($badTotals->escalationTriggers)->toContain('totals_verification_failed');

    // Unresolved Column10SwapInspector conflict -> escalates
    $conflictGrid = implode("\n", [
        '## SHEET: ЛСР',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tКол-во\tБаз. цена\t?\t?\t?\tВсего",
        '[sheet:1:row:2]',
        "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:3]',
        "3\t1\tФЕР01\tРабота 1\tшт\t5\t1\t5\t100\t1,5\t777\t2,0\t8888",
        '[sheet:1:row:4]',
        "4\t2\tФЕР02\tРабота 2\tшт\t3\t1\t3\t200\t2,0\t999\t3,0\t4444",
    ]);
    $conflict = $track->extractFromTextGrid($conflictGrid, $map);
    expect($conflict->escalated)->toBeTrue()
        ->and($conflict->escalationTriggers)->toContain('column10_unresolved_conflict');
});

test('сквозной Process Core Track 2a: 1 вызов column_mapper -> Publication -> prc_estimates (0 ExtractionWindowInput и 0 DiscoveryStep)', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    app()->bind(AnalysisTargetSelector::class, static fn () => new class($llm) implements AnalysisTargetSelector
    {
        public function __construct(private PinnedLlmContext $llm) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            return $this->llm;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            return $this->llm;
        }
    });
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);

    $xlsxBytes = buildSampleXlsxBytes([
        'ЛСР-1' => [
            ['Локальный сметный расчет № ЛСР-2026-Х'],
            ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во', 'Баз. цена', 'Коэффициенты', 'Всего баз.', 'Индексы', 'Всего в текущем уровне цен'],
            range(1, 12),
            ['Раздел 1', '', 'Отделочные работы'],
            [1, 'ФЕР15-01-001', 'Штукатурка стен', '100 м2', 2, 1, 2, 500, 1, 1000, 10, 10000],
            [2, 'ФЕР15-02-001', 'Окраска стен', '100 м2', 3, 1, 3, 200, 1, 600, 10, 6000],
            ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', 16000],
            ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', 3520],
            ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', 19520],
        ],
    ]);

    $prepareFixture = new PrepareFixtures($xlsxBytes, metadata: new SourceDocumentMetadata('smeta_bim.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    // 1. Prepare -> text_grid
    $prepCtx = $prepareFixture->context();
    $prepOutcome = app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx);
    expect($finalizer->finish($prepCtx->lease(), $prepOutcome)->status)->toBe(CompletionStatus::Applied);

    // 2. AnalysisFeeder -> creates Screening work with pinned TaskPurpose::ColumnMapper
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid(Assert::string($runId)));
    $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id'))));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $handler = app(ScreeningHandler::class);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);

    // Tick 2: Screening LLM response (low complexity estimate -> Track 2a eligible)
    $lease2 = FinalizeFixtures::running($work);
    $run = app(AnalysisRepository::class)->getRun($run->id);
    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Локальный сметный расчет № ЛСР-2026-Х',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР', 'БИМ'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_bim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease2, $run, $period, $screeningJson);
    $out2 = $handler->execute($input, $contexts->open($lease2));
    expect($out2)->toBeInstanceOf(StagePartial::class);
    expect($finalizer->finish($lease2, $out2)->status)->toBe(CompletionStatus::Applied);

    // Tick 3: Track 2a single `column_mapper` call -> deterministic full-sheet parse -> hybridExcelCompleted=true!
    $lease3 = FinalizeFixtures::running($work);
    $mapperJson = json_encode([
        'sheets' => [[
            'sheet_name' => 'ЛСР-1',
            'is_estimate_sheet' => true,
            'estimate_type' => EstimateType::LocalEstimate->value,
            'form_variant' => EstimateFormVariant::Bim421_12Col->value,
            'calc_method' => CalcMethod::BaseIndex->value,
            'unit_scale_rub' => 1,
            'header_row_start' => 1,
            'header_row_end' => 2,
            'data_row_start' => 3,
            'data_row_end' => 5,
            'totals_row_start' => 6,
            'columns' => ColumnMapperColumns::forBim421_12Col()->asMap(),
            'passport_cells' => [
                ['field' => 'estimate_number', 'value' => 'ЛСР-2026-Х'],
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    captureColumnMapperReceipt($lease3, $run, $period, $mapperJson);
    $out3 = $handler->execute($input, $contexts->open($lease3));
    expect($out3)->toBeInstanceOf(StagePartial::class)
        ->and(hybridScreeningProgress($out3)->hybridExcelCompleted)->toBeTrue()
        ->and(hybridScreeningProgress($out3)->hybridExcelEscalated)->toBeFalse();
    expect($finalizer->finish($lease3, $out3)->status)->toBe(CompletionStatus::Applied);

    // Tick 4: Screening finishes -> directly spawns PublicationInput (0 Extraction windows!)
    $lease4 = FinalizeFixtures::running($work);
    $out4 = $handler->execute($input, $contexts->open($lease4));
    expect($out4)->toBeInstanceOf(StageSucceeded::class)
        ->and(Assert::isInstanceOf(Assert::isInstanceOf($out4, StageSucceeded::class)->result, ScreeningCompleted::class)->hybridExcel)->toBeTrue();
    expect($finalizer->finish($lease4, $out4)->state?->value)->toBe('succeeded');

    expect(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'publication')->count())->toBe(1);

    // 3. Publication -> EstimateWriter persists prc_estimates, sections, items, totals
    $pubWork = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id'))));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubOutcome = app(PublicationHandler::class)->execute(
        new PublicationInput($run->id, $run->recipe->hash, $run->generation),
        $contexts->open($pubLease),
    );
    expect($finalizer->finish($pubLease, $pubOutcome)->state?->value)->toBe('succeeded');

    $runRow = DB::table('prc_analysis_runs')->where('id', $run->id->value)->sole();
    $estimate = DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->sole();
    $items = DB::table('prc_estimate_items')->orderBy('row_index')->get();
    $totals = DB::table('prc_estimate_totals')->orderBy('position')->get();
    $provenance = CanonicalJson::decodeAssocObject(Assert::string($estimate->analysis_provenance));

    expect($runRow->analysis_track)->toBe(ComplexityGuard::TRACK_2A_HYBRID_EXCEL)
        ->and($runRow->complexity_tier)->toBe('low')
        ->and($runRow->publication_status)->toBe('published')
        ->and($estimate->estimate_number)->toBe('ЛСР-2026-Х')
        ->and($estimate->total_amount)->toBe('19520.00')
        ->and($estimate->tax_regime)->toBe(TaxRegime::OsnoVat22->value)
        ->and($estimate->validation_status)->toBe('valid')
        ->and(ExtractionFixture::field($provenance, 'provenance_kind'))->toBe('hybrid_excel_mapper')
        ->and($items)->toHaveCount(2)
        ->and($items[0]?->total_price_curr)->toBe('10000.00')
        ->and($items[1]?->total_price_curr)->toBe('6000.00')
        ->and($totals->pluck('kind')->all())->toContain(
            TotalKind::SubtotalNoVat->value,
            TotalKind::Vat->value,
            TotalKind::GrandTotal->value,
        );

    Http::assertNothingSent();
});

test('сквозной Process Core: при >5% ошибок Track 2a автоматически эскалирует в Track 2b/3 (medium) и создаёт ExtractionWindowInput', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $llm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    app()->bind(AnalysisTargetSelector::class, static fn () => new class($llm) implements AnalysisTargetSelector
    {
        public function __construct(private PinnedLlmContext $llm) {}

        public function selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext
        {
            return $this->llm;
        }

        public function selectForLocalInput(LocalAnalysisInput $input): PinnedLlmContext
        {
            return $this->llm;
        }
    });
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);

    // 4 items where 2 have corrupted arithmetic (50% error rate >> 5%)
    $xlsxBytes = buildSampleXlsxBytes([
        'ЛСР-Битая' => [
            ['Локальная смета с битыми строками'],
            ['№ п/п', 'Обоснование', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Кол-во', 'Баз. цена', 'Коэффициенты', 'Всего баз.', 'Индексы', 'Всего тек.'],
            range(1, 12),
            [1, 'ФЕР01', 'Работа 1', 'шт', 2, 1, 2, 100, 1, 200, 5, 1000],
            [2, 'ФЕР02', 'Работа 2', 'шт', 2, 1, 2, 100, 1, 200, 5, 1000],
            [3, 'ФЕР03', 'Битая 3', 'шт', 2, 1, 2, 100, 1, 999, 5, 4995],
            [4, 'ФЕР04', 'Битая 4', 'шт', 2, 1, 2, 100, 1, 888, 5, 4440],
        ],
    ]);

    $prepareFixture = new PrepareFixtures($xlsxBytes, metadata: new SourceDocumentMetadata('corrupted.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    expect($finalizer->finish($prepCtx->lease(), app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx))->status)->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid(Assert::string($runId)));
    $work = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id'))));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $handler = app(ScreeningHandler::class);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    $finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)));

    // Tick 2: Screening LLM (low -> Track 2a)
    $lease2 = FinalizeFixtures::running($work);
    $run = app(AnalysisRepository::class)->getRun($run->id);
    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.90,
        'summary' => 'Смета с битыми строками',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_bim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease2, $run, $period, $screeningJson);
    $finalizer->finish($lease2, $handler->execute($input, $contexts->open($lease2)));

    // Tick 3: Track 2a `column_mapper` -> >5% errors -> automatic escalation!
    $lease3 = FinalizeFixtures::running($work);
    $mapperJson = json_encode([
        'sheets' => [[
            'sheet_name' => 'ЛСР-Битая',
            'is_estimate_sheet' => true,
            'estimate_type' => EstimateType::LocalEstimate->value,
            'form_variant' => EstimateFormVariant::Bim421_12Col->value,
            'calc_method' => CalcMethod::BaseIndex->value,
            'unit_scale_rub' => 1,
            'header_row_start' => 1,
            'header_row_end' => 2,
            'data_row_start' => 3,
            'data_row_end' => 6,
            'totals_row_start' => null,
            'columns' => ColumnMapperColumns::forBim421_12Col()->asMap(),
            'passport_cells' => [],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    captureColumnMapperReceipt($lease3, $run, $period, $mapperJson);
    $out3 = $handler->execute($input, $contexts->open($lease3));
    expect($out3)->toBeInstanceOf(StagePartial::class)
        ->and(hybridScreeningProgress($out3)->hybridExcelEscalated)->toBeTrue()
        ->and(hybridScreeningProgress($out3)->hybridEscalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON);
    $finalizer->finish($lease3, $out3);

    // Tick 4: Escalated run seamlessly executes DiscoveryStep
    $lease4 = FinalizeFixtures::running($work);
    $discoveryJson = json_encode([
        'pages' => [['page_index' => 0, 'estimate_ordinal' => 1]],
        'ambiguous_pages' => [],
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease4, $run, $period, $discoveryJson, new PageRange(0, $run->source->pageCount ?? throw new RuntimeException('Нет числа страниц')));
    $finalizer->finish($lease4, $handler->execute($input, $contexts->open($lease4)));

    // Tick 5: Screening completes -> escalates prc_analysis_runs to track_3_llm + medium & spawns ExtractionWindowInput!
    $lease5 = FinalizeFixtures::running($work);
    $out5 = $handler->execute($input, $contexts->open($lease5));
    expect($out5)->toBeInstanceOf(StageSucceeded::class)
        ->and(Assert::isInstanceOf(Assert::isInstanceOf($out5, StageSucceeded::class)->result, ScreeningCompleted::class)->hybridExcel)->toBeFalse();
    expect($finalizer->finish($lease5, $out5)->state?->value)->toBe('succeeded');

    $runRow = DB::table('prc_analysis_runs')->where('id', $run->id->value)->sole();
    $escalation = app(AnalysisRequestRepository::class)->hybridEscalation($run->id);
    $routing = app(AnalysisRequestRepository::class)->readDocumentRoutingInputs($run->documentVersionId);

    expect($runRow->analysis_track)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($runRow->complexity_tier)->toBe(ComplexityTier::Medium->value)
        ->and($escalation)->not->toBeNull()
        ->and(ExtractionFixture::field($escalation, 'reason'))->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and(ExtractionFixture::field($routing, 'tier'))->toBe(ComplexityTier::Medium)
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBeGreaterThan(0)
        ->and(DB::table('prc_process_work')->where('stage', 'publication')->count())->toBe(0);

    Http::assertNothingSent();
});

test('HybridExcelTrack поддерживает 11-гр. МДС 81-35, КС-3, ВОР и все 5 налоговых режимов 425-ФЗ (2026)', function (string $scenario): void {
    $track = new HybridExcelTrack(new AnalysisRepresentation);

    if ($scenario === 'mds_usn_no_vat') {
        $grid = implode("\n", [
            '## SHEET: ЛСР-МДС',
            '[sheet:1:row:1]',
            "1\t№ п/п\tШифр\tНаименование работ\tКоличество и ед. изм.\tСтоимость ед. | всего\tСтоимость ед. | оплаты труда\tСтоимость ед. | эксплуатации машин\tОбщая стоимость | всего\tОбщая стоимость | оплаты труда\tОбщая стоимость | эксплуатации машин\tЗатраты труда рабочих, чел.-ч",
            '[sheet:1:row:2]',
            "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11",
            '[sheet:1:row:3]',
            "3\t1\tТЕР01\tМонтаж кабеля\t100 м\t200,00\t80,00\t50,00\t20 000,00\t8 000,00\t5 000,00\t120,0",
            '[sheet:1:row:4]',
            "4\t\t\tИтого без НДС\t\t\t\t\t20 000,00\t\t\t",
            '[sheet:1:row:5]',
            "5\t\t\tКомпенсация затрат на уплату НДС при применении УСН\t\t\t\t\t2 400,00\t\t\t",
            '[sheet:1:row:6]',
            "6\t\t\tВсего по смете (НДС не облагается)\t\t\t\t\t22 400,00\t\t\t",
        ]);
        $map = new ColumnMapperOutput([
            new ColumnMapperSheet('ЛСР-МДС', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::BaseIndex, 1, 0, 1, 2, 2, 3, ColumnMapperColumns::forMds8135_11Col(), []),
        ]);
        $out = $track->extractFromTextGrid($grid, $map);
        expect($out->escalated)->toBeFalse()
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.passport.form_variant'))->toBe(EstimateFormVariant::Mds8135_11Col->value)
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.passport.tax_regime'))->toBe(TaxRegime::UsnNoVatCompensation->value)
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.passport.input_vat_compensation_amount'))->toBe('2400.00')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.total_amount'))->toBe('22400.00');
    } elseif ($scenario === 'ks3_usn_7') {
        $grid = implode("\n", [
            '## SHEET: КС-3',
            '[sheet:1:row:1]',
            "1\t№\tНаименование\tКод\tС начала работ\tС начала года\tЗа отчетный период",
            '[sheet:1:row:2]',
            "2\t1\tСтроительные работы по этапу 1\t01\t50 000,00\t50 000,00\t10 000,00",
            '[sheet:1:row:3]',
            "3\t\tИтого без НДС\t\t\t\t10 000,00",
            '[sheet:1:row:4]',
            "4\t\tКомпенсация входного НДС\t\t\t\t500,00",
            '[sheet:1:row:5]',
            "5\t\tИтого с компенсацией НДС\t\t\t\t10 500,00",
            '[sheet:1:row:6]',
            "6\t\tНДС 7%\t\t\t\t735,00",
            '[sheet:1:row:7]',
            "7\t\tВсего с НДС\t\t\t\t11 235,00",
        ]);
        $map = new ColumnMapperOutput([
            new ColumnMapperSheet('КС-3', true, EstimateType::SummaryCertificate, EstimateFormVariant::Ks3Okud0322001, null, 1, 0, 0, 1, 1, 2, ColumnMapperColumns::forKs3(), []),
        ]);
        $out = $track->extractFromTextGrid($grid, $map);
        expect($out->escalated)->toBeFalse()
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.row_type'))->toBe('summary_row')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.ks3_amounts.since_start'))->toBe('50000.00')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.ks3_amounts.reporting_period'))->toBe('10000.00')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.passport.tax_regime'))->toBe(TaxRegime::UsnVat7->value)
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.total_amount'))->toBe('11235.00');
    } else {
        // ВОР без ценовых колонок (П11.1)
        $grid = implode("\n", [
            '## SHEET: ВОР',
            '[sheet:1:row:1]',
            "1\t№\tНаименование работ\tЕд. изм.\tКоличество\tФормула расчета объемов\tСсылка на чертежи",
            '[sheet:1:row:2]',
            "2\t1\tУстройство стяжки пола\tм2\t120,5\t10*12.05\tАР-02 лист 4",
        ]);
        $map = new ColumnMapperOutput([
            new ColumnMapperSheet('ВОР', true, EstimateType::BillOfQuantities, EstimateFormVariant::Vor301, null, 1, 0, 0, 1, 1, null, ColumnMapperColumns::forVor(), []),
        ]);
        $out = $track->extractFromTextGrid($grid, $map);
        expect($out->escalated)->toBeFalse()
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.total_amount'))->toBeNull()
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.quantity'))->toBe('120.500000')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.vor_formula'))->toBe('10*12.05')
            ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.vor_project_link'))->toBe('АР-02 лист 4');
    }
})->with(['mds_usn_no_vat', 'ks3_usn_7', 'vor_no_prices']);

function round2SimpleCols(): ColumnMapperColumns
{
    return ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'code' => 1,
        'name' => 2,
        'unit' => 3,
        'quantity' => 4,
        'unit_price_curr' => 5,
        'total_price_curr' => 6,
    ]);
}

/**
 * Helper for Round-2 Process Core TextGrid runs without touching earlier tests.
 *
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot, string}
 */
function setupRound2TextGridProcessRun(string $textGrid, ?PinnedLlmContext $context = null, int $rowCount = 10): array
{
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $base = AiFixtures::recipe($context);
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($base->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);

    $recipe = (new AnalysisRecipeFactory)->make(
        $base->preparationHash,
        $base->llm,
        new CoverageStrategy(2, 0),
    );
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('immutable xlsx bytes', $domain),
        new SourceDocumentMetadata('estimate.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
    );
    $upload = DocumentStorageFixtures::upload($textGrid, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Row,
        $rowCount,
        [new DocumentRange(0, $rowCount)],
        [],
        [],
        'complete',
    );
    $source = (new AnalysisRepresentation)->source(
        $textGrid,
        ContentHash::of($textGrid),
        $coverage->json(),
    );
    $repId = app(ProcessTransaction::class)->run(
        function () use ($domain, $version, $upload, $recipe, $coverage): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $version->head,
                $upload,
                $recipe->preparationHash,
                RepresentationKind::TextGrid,
                'complete',
                'fixture/text-grid',
                'text/plain',
                $coverage,
            );
        },
    );
    $run = new AnalysisRunSnapshot(
        LedgerFixtures::uuid(),
        $version->id,
        $repId,
        $upload->hash,
        $recipe,
        1,
        $version->head->generation,
        2,
        'fixture',
        source: $source,
    );
    $work = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(
        function () use ($run, $document, $work): void {
            DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$document->id]);
            DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
            app(AnalysisRepository::class)->storeRunLocked($run);
            app(WorkStoreRepository::class)->storeWork(
                new StoreWorkData(
                    id: $work,
                    input: new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash),
                    inputRevision: $run->expectedAnalysisGeneration,
                    intentId: null,
                    cohortKey: 'manual',
                    platformId: null,
                    originRunId: null,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ),
            );
        },
    );

    return [$work, FinalizeFixtures::running($work), $run, $period];
}

function captureRound2ColumnMapperReceipt(
    ExecutionLease $lease,
    AnalysisRunSnapshot $run,
    string $period,
    string $rawJson,
): void {
    $purpose = TaskPurpose::ColumnMapper;
    $snapshot = $run->recipe->tasks->task($purpose);
    $ctx = app(AnalysisRequestRepository::class)->effectiveContext($run, $lease->workId, $purpose);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(
            $run->recipe->hash->hex,
            $run->columnMapperInputHash()->hex,
            OperationPurpose::Generate,
            0,
            $run->id->value,
            taskPurpose: $purpose->value,
        ),
        $ctx,
        FinancialFixtures::pricing(),
        $lease->workId->value->value,
        generation: new ProviderGenerationInput(
            $snapshot->prompt,
            'fixture mapper input',
            (new ProviderSchemaCompiler)->compile($snapshot->schema),
            purpose: $purpose,
        ),
    );
    $op = app(AnalysisCallCoordinator::class)->authorize($lease, $run->id, $plan, $period);
    FinancialFixtures::claim($op);
    $body = $ctx->provider === 'openai'
        ? json_encode([
            'object' => 'response',
            'status' => 'completed',
            'model' => $ctx->model,
            'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $rawJson]],
            ]],
        ], JSON_THROW_ON_ERROR)
        : json_encode([
            'fixture_receipt' => 1,
            'outcome' => 'success',
            'cost' => '0.00050001',
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $rawJson]]]]],
        ], JSON_THROW_ON_ERROR);
    app(RequestLedger::class)->capture(app(RequestRepository::class)->get($op->physicalCallId), 200, $body);
}

test('каноническая 12-гр. БИМ (qty=2, col9=100, col10=3, col11=300, col12=600) проходит HybridExcelTrack без эскалации', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР БИМ',
        '[sheet:1:row:1]',
        "1\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:2]',
        "2\t1\tГЭСН-01\tМонтаж конструкции\tшт\t2\t1\t2\t1\t100\t3\t300\t600",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t\t\t\t\t\t600",
    ]);
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            'ЛСР БИМ',
            true,
            EstimateType::LocalEstimate,
            EstimateFormVariant::Bim421_12Col,
            CalcMethod::BaseIndex,
            1,
            0,
            0,
            1,
            1,
            2,
            ColumnMapperColumns::forBim421_12ColUnitIndexed(0),
            [],
        ),
    ]);
    $out = app(HybridExcelTrack::class)->extractFromTextGrid($grid, $map);

    expect($out->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($out->telemetry, 'arithmetic_anomalies'))->toBe(0)
        ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.unit_price_base'))->toBe('100.00')
        ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.index_value'))->toBe('3.000000')
        ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.unit_price_curr'))->toBe('300.00')
        ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.rows.0.total_price_curr'))->toBe('600.00')
        ->and(ExtractionFixture::field($out->attachedResult, 'estimates.0.total_amount'))->toBe('600.00');
});

test('per-sheet preview budget сохраняет второй лист и пропущенный сметный лист эскалирует в TRACK_3_LLM', function (): void {
    $track = app(HybridExcelTrack::class);

    // 1. Per-sheet preview budget: Sheet 1 is huge (>40KB), Sheet 2 still remains visible in preview.
    $hugeLines = [
        '## SHEET: Гигантская смета',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена\tВсего",
    ];
    for ($i = 1; $i <= 320; $i++) {
        $hugeLines[] = '[sheet:1:row:'.($i + 1).']';
        $hugeLines[] = ($i + 1)."\t{$i}\tФЕР-{$i}\t".str_repeat('Длинная строка работы ', 6)."№{$i}\tшт\t1\t10\t10";
    }
    $hugeLines[] = '## SHEET: Смета №2';
    $hugeLines[] = '[sheet:2:row:1]';
    $hugeLines[] = "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена\tВсего";
    $hugeLines[] = '[sheet:2:row:2]';
    $hugeLines[] = "2\t1\tГЭСН-99\tПусконаладка\tкомпл\t1\t500\t500";
    $hugeGrid = implode("\n", $hugeLines);

    $preview = $track->buildMapperPreview($hugeGrid);
    expect(strlen($hugeGrid))->toBeGreaterThan(HybridExcelTrack::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('## SHEET: Гигантская смета')
        ->and($preview)->toContain('## SHEET: Смета №2')
        ->and($preview)->toContain('Пусконаладка');

    // 2. Omitted / suppressed second estimate-like sheet triggers omitted_estimate_sheet + TRACK_3_LLM.
    $twoSheetGrid = implode("\n", [
        '## SHEET: ЛСР №1',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
        '## SHEET: ЛСР №2',
        '[sheet:2:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:2:row:2]',
        "2\t1\tФЕР-02\tМонтаж лотка\tм\t5\t100\t500",
        '[sheet:2:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
    ]);
    $omittedMap = new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР №1', true, EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
    ]);
    $omittedOut = $track->extractFromTextGrid($twoSheetGrid, $omittedMap);
    expect($omittedOut->escalated)->toBeTrue()
        ->and($omittedOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($omittedOut->escalationTriggers)->toContain('omitted_estimate_sheet')
        ->and(ExtractionFixture::field($omittedOut->telemetry, 'omitted_estimate_sheets'))->toBe(['ЛСР №2']);

    $suppressedMap = new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР №1', true, EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
        new ColumnMapperSheet('ЛСР №2', false, null, null, null, 1, 0, 0, 1, 1, 2, ColumnMapperColumns::unmapped(), []),
    ]);
    $suppressedOut = $track->extractFromTextGrid($twoSheetGrid, $suppressedMap);
    expect($suppressedOut->escalated)->toBeTrue()
        ->and($suppressedOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($suppressedOut->escalationTriggers)->toContain('omitted_estimate_sheet');
});

test('многострочность, обязательные операнды, #REF!, одиночный итог, unit_scale_rub, глава и КС-3 период', function (): void {
    $track = app(HybridExcelTrack::class);

    // 1. Finding 4 (multiline escaped cell in TextGrid) + Finding 7b (unit_scale_rub=1000 BEFORE rounding: 2.468 -> 2468.00) + Finding 8b (Глава 2)
    $scaledGrid = implode("\n", [
        DeterministicSpreadsheetEstimateParser::TEXT_GRID_ESCAPED_MARKER,
        '## SHEET: Смета тыс. руб.',
        '[sheet:1:row:1]',
        "1\tСоставлена в тыс. руб.",
        '[sheet:1:row:2]',
        "2\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:3]',
        "3\tГлава 2. Монтажные работы",
        '[sheet:1:row:4]',
        "4\t1\tФЕР-01\tМонтаж щита\\nс маркировкой линий\tшт\t1\t2,468\t2,468",
        '[sheet:1:row:5]',
        "5\t\t\tИтого по главе 2\t\t\t\t2,468",
        '[sheet:1:row:6]',
        "6\t\t\tИтого по смете\t\t\t\t2,468",
        '[sheet:1:row:7]',
        "7\t\t\tНДС 22%\t\t\t\t0,54296",
        '[sheet:1:row:8]',
        "8\t\t\tВсего по смете\t\t\t\t3,01096",
    ]);
    $scaledMap = new ColumnMapperOutput([
        new ColumnMapperSheet('Смета тыс. руб.', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1000, 1, 1, 2, 4, 5, round2SimpleCols(), [
            new ColumnMapperPassportCell('tax_regime', TaxRegime::OsnoVat22->value),
        ]),
    ]);
    $scaledOut = $track->extractFromTextGrid($scaledGrid, $scaledMap);
    $itemRows = array_values(array_filter(
        $scaledOut->attachedResult['estimates'][0]['rows'] ?? throw new RuntimeException('Нет строк'),
        static fn (array $r): bool => $r['row_type'] === 'item',
    ));
    expect($scaledOut->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($scaledOut->attachedResult, 'estimates.0.rows'))->toHaveCount(2)
        ->and(ExtractionFixture::field($scaledOut->attachedResult, 'estimates.0.rows.0.row_type'))->toBe('section_header')
        ->and($itemRows)->toHaveCount(1)
        ->and(ExtractionFixture::field($itemRows, '0.name'))->toContain("\n")
        ->and(ExtractionFixture::field($itemRows, '0.unit_price_curr'))->toBe('2468.00')
        ->and(ExtractionFixture::field($itemRows, '0.total_price_curr'))->toBe('2468.00')
        ->and(ExtractionFixture::field($scaledOut->attachedResult, 'estimates.0.total_amount'))->toBe('3010.96');
    $vatTotals = array_values(array_filter(
        $scaledOut->attachedResult['estimates'][0]['totals'],
        static fn (array $t): bool => ($t['kind'] ?? null) === TotalKind::Vat->value,
    ));
    expect($vatTotals)->toHaveCount(1)
        ->and(ExtractionFixture::field($vatTotals, '0.value'))->toBe('542.96');
    $chapterTotals = array_values(array_filter(
        $scaledOut->attachedResult['estimates'][0]['totals'],
        static fn (array $t): bool => ($t['chapter_number'] ?? null) === 2,
    ));
    expect($chapterTotals)->toHaveCount(1)
        ->and(ExtractionFixture::field($chapterTotals, '0.value'))->toBe('2468.00');

    // 2. Finding 5a: costed sheet missing quantity column -> missing_critical_columns -> TRACK_3_LLM
    $missingColGrid = implode("\n", [
        '## SHEET: Битая смета',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tЦена\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tРаботы\t100\t100",
    ]);
    $missingColMap = new ColumnMapperOutput([
        new ColumnMapperSheet('Битая смета', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, null, ColumnMapperColumns::fromPartial([
            'position_no' => 0,
            'name' => 1,
            'unit_price_curr' => 2,
            'total_price_curr' => 3,
        ]), []),
    ]);
    $missingColOut = $track->extractFromTextGrid($missingColGrid, $missingColMap);
    expect($missingColOut->escalated)->toBeTrue()
        ->and($missingColOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($missingColOut->escalationTriggers)->toContain('missing_critical_columns');

    // 3. Finding 5a: rows with name + unit price only (missing quantity and line total) count toward >5% escalation ratio
    $missingOperandsGrid = implode("\n", [
        '## SHEET: Смета без операндов',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tПозиция без кол-ва и суммы\tшт\t\t150\t",
    ]);
    $missingOpOut = $track->extractFromTextGrid($missingOperandsGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('Смета без операндов', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, null, round2SimpleCols(), []),
    ]));
    expect($missingOpOut->escalated)->toBeTrue()
        ->and($missingOpOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and(ExtractionFixture::field($missingOpOut->telemetry, 'arithmetic_anomalies'))->toBe(1);

    // 4. Finding 5b: #REF! in mapped total cell must NOT fall back to other column's number and must report sheet+row anchor
    $refErrorGrid = implode("\n", [
        '## SHEET: Ошибка формулы',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tПозиция\tшт\t1\t100\t100",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t100\t#REF!",
    ]);
    $refErrorOut = $track->extractFromTextGrid($refErrorGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('Ошибка формулы', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
    ]));
    expect($refErrorOut->escalated)->toBeTrue()
        ->and($refErrorOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($refErrorOut->escalationTriggers)->toContain('totals_verification_failed')
        ->and(ExtractionFixture::field($refErrorOut->telemetry, 'sheets.Ошибка формулы.totals_error_location'))->toContain('row:3');

    // 5. Finding 6a: 1 item worth 20 + lone grand total 999 -> must escalate instead of 0% pass!
    $loneGrandGrid = implode("\n", [
        '## SHEET: Несходящийся итог',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж розетки\tшт\t2\t10\t20",
        '[sheet:1:row:3]',
        "3\t\t\tВсего по смете\t\t\t\t999",
    ]);
    $loneGrandOut = $track->extractFromTextGrid($loneGrandGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('Несходящийся итог', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
    ]));
    expect($loneGrandOut->escalated)->toBeTrue()
        ->and($loneGrandOut->targetTrack)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($loneGrandOut->escalationTriggers)->toContain('totals_verification_failed');

    // 6. Finding 8c: KS-3 total reconciles against reporting_period (10000), ignoring cumulative 50000 in earlier column
    $ks3PeriodGrid = implode("\n", [
        '## SHEET: КС-3',
        '[sheet:1:row:1]',
        "1\t№\tНаименование работ\tЦена\tВсего с начала строительства\tС начала года\tЗа отчетный период",
        '[sheet:1:row:2]',
        "2\t1\tМонтаж кабеля\t10000\t50000\t25000\t10000",
        '[sheet:1:row:3]',
        "3\t\tВсего за отчетный период\t\t50000\t25000\t10000",
    ]);
    $ks3Cols = ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'name' => 1,
        'unit_price_curr' => 2,
        'total_price_curr' => 5,
        'ks3_from_start' => 3,
        'ks3_ytd' => 4,
        'ks3_period' => 5,
    ]);
    $ks3Out = $track->extractFromTextGrid($ks3PeriodGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('КС-3', true, EstimateType::SummaryCertificate, EstimateFormVariant::Ks3Okud0322001, null, 1, 0, 0, 1, 1, 2, $ks3Cols, []),
    ]));
    expect($ks3Out->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.total_amount'))->toBe('10000.00')
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.totals.0.kind'))->toBe(TotalKind::GrandTotal->value)
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.rows.0.ks3_amounts.since_start'))->toBe('50000.00')
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.rows.0.ks3_amounts.reporting_period'))->toBe('10000.00');
});

test('локальный payload >1 MiB (1000 строк) проходит validateLocalPayload без падения, а CanonicalSchemaValidator отвергает >1 MiB удалённый ответ', function (): void {
    $lines = [
        '## SHEET: Большая ЛСР',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
    ];
    $longName = str_repeat('Очень длинное наименование строительной работы ', 16);
    for ($i = 1; $i <= 1000; $i++) {
        $lines[] = '[sheet:1:row:'.($i + 1).']';
        $lines[] = ($i + 1)."\t{$i}\tФЕР-{$i}\t{$longName} №{$i}\tшт\t1\t100\t100";
    }
    $lines[] = '[sheet:1:row:1002]';
    $lines[] = "1002\t\t\tИтого по смете\t\t\t\t100000";
    $grid = implode("\n", $lines);

    $map = new ColumnMapperOutput([
        new ColumnMapperSheet('Большая ЛСР', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1000, 1001, round2SimpleCols(), []),
    ]);
    $out = app(HybridExcelTrack::class)->extractFromTextGrid($grid, $map);
    $encoded = CanonicalJson::encode($out->attachedResult);
    expect($out->escalated)->toBeFalse()
        ->and(strlen($encoded))->toBeGreaterThan(1_048_576);

    $contract = app(AttachedEstimateContract::class);
    $schema = $contract->schema();
    $remoteCheck = app(CanonicalSchemaValidator::class)->validate($encoded, $schema);
    expect($remoteCheck->valid())->toBeFalse()
        ->and($remoteCheck->splitRequired)->toBeTrue()
        ->and($remoteCheck->errors)->toBe(['response_size_limit']);
    expect($contract->validateLocalPayload($out->attachedResult ?? throw new RuntimeException('Нет результата'), $schema)['estimates'][0]['rows'])->toHaveCount(1000)
        ->and($contract->validate($encoded, $schema)['estimates'][0]['rows'])->toHaveCount(1000);
});

test('resource source_location сохраняется отдельно от родительской позиции при публикации в prc_estimate_rows', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР с ресурсом',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tГЭСН-01\tМонтаж кабеля\tшт\t1\t150\t150",
        '[sheet:1:row:3]',
        "3\t1.1\tФССЦ-01\tКабель ВВГнг\tшт\t1\t50\t50",
        '[sheet:1:row:4]',
        "4\t\t\tИтого по смете\t\t\t\t150",
    ]);
    [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid, rowCount: 4);
    $handler = app(ScreeningHandler::class);
    $contexts = app(ExecutionContextFactory::class);
    $finalizer = app(WorkFinalizer::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Локальный сметный расчёт',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_rim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);
    app(AnalysisRequestRepository::class)->storeColumnMapperContext($run->id, $run->recipe->llm);

    $lease2 = FinalizeFixtures::running($work);
    $mapperJson = json_encode((new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР с ресурсом', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 2, 3, round2SimpleCols(), [
            new ColumnMapperPassportCell('tax_regime', TaxRegime::VatExemptNoCompensation->value),
        ]),
    ]))->toArray(), JSON_THROW_ON_ERROR);
    captureRound2ColumnMapperReceipt($lease2, $run, $period, $mapperJson);
    FinalizeFixtures::expire($work, 600);
    app()->forgetInstance(RecoveryReconciler::class);
    $daemon = app(ReconcileDaemon::class);
    foreach (app(RecoveryReconciler::class)->categories() as $category) {
        $daemon->register($category);
    }
    expect($daemon->tick()->errorCode)->toBeNull();
    $lease2 = FinalizeFixtures::running($work);
    $out2 = $handler->execute($input, $contexts->open($lease2));
    expect($out2)->toBeInstanceOf(StagePartial::class)
        ->and(app(AnalysisRequestRepository::class)->hybridExcelResult($run->id))->toBeNull(); // Finding 10d: not written before WorkFinalizer
    expect($finalizer->finish($lease2, $out2)->status)->toBe(CompletionStatus::Applied);

    $lease3 = FinalizeFixtures::running($work);
    expect($finalizer->finish($lease3, $handler->execute($input, $contexts->open($lease3)))->status)->toBe(CompletionStatus::Applied);

    $pubWork = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id'))));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubOutcome = app(PublicationHandler::class)->execute(
        new PublicationInput($run->id, $run->recipe->hash, 1),
        $contexts->open($pubLease),
    );
    expect($finalizer->finish($pubLease, $pubOutcome)->status)->toBe(CompletionStatus::Applied);

    $items = DB::table('prc_estimate_items')->orderBy('row_index')->get();
    $resources = DB::table('prc_estimate_resources')->orderBy('id')->get();
    $itemProvenance = CanonicalJson::decodeAssocObject(Assert::string($items[0]?->analysis_provenance));
    $resProvenance = CanonicalJson::decodeAssocObject(Assert::string($resources[0]?->analysis_provenance));
    expect($items)->toHaveCount(1)
        ->and(ExtractionFixture::field($itemProvenance, 'source_location'))->toBe('sheet:1:row:2')
        ->and($resources)->toHaveCount(1)
        ->and(ExtractionFixture::field($resProvenance, 'source_location'))->toBe('sheet:1:row:3');
});

test('dedicated column_mapper контекст (gpt-6-luna, 4096 tokens) и ровно 1 вызов без повторного запроса при InvalidSchema/InvalidSemantics -> TRACK_3_LLM', function (string $badCase): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР Тест',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
    ]);
    [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid, rowCount: 2);

    (new LlmCatalogSeeder)->run();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    // Маршрутизатор проверяет бюджет уже при закреплении контекста после скрининга.
    $budget = app(FinancialReservationRepository::class);
    $budget->configureAccount('round2-luna-direct', 'USD', 1, null, 'fixture', 'round2 luna test policy');
    $lunaPeriod = $budget->openPeriod('round2-luna-direct', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
    $account = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'round2-luna-direct',
        'credential_key' => 'openai',
        'budget_account_id' => 'round2-luna-direct',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'credit_deposited_micros' => 100_000_000,
    ]);
    ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $luna->id,
        'remote_model_id' => $luna->model_key,
        'quota_group' => $luna->vendor,
        'allowed_efforts' => $luna->allowed_efforts,
        'default_effort' => $luna->default_effort,
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $handler = app(ScreeningHandler::class);
    $contexts = app(ExecutionContextFactory::class);
    $finalizer = app(WorkFinalizer::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Локальный сметный расчёт',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_rim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);

    // ScreeningFinalizer must have pinned dedicated column_mapper low-tier context (gpt-6-luna, 4096 tokens)!
    $mapperCtx = app(AnalysisRequestRepository::class)->columnMapperContext($run->id);
    expect($mapperCtx)->not->toBeNull()
        ->and($mapperCtx?->model)->toBe('gpt-6-luna')
        ->and($mapperCtx?->options['max_output_tokens'] ?? null)->toBe(4096)
        ->and($mapperCtx?->model)->not->toBe($run->recipe->llm->model);

    // Register provider connection for dedicated gpt-6-luna context as well if queried
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection(
            $mapperCtx ?? throw new RuntimeException('Нет контекста'),
            'https://fixture.test',
            FinancialFixtures::pricing(),
            $lunaPeriod,
            new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1),
            'fixture-secret',
        ),
    );

    // Tick 2: InvalidSchema / InvalidSemantics response consumes 1st receipt and escalates directly to TRACK_3_LLM with ZERO 2nd call!
    $lease2 = FinalizeFixtures::running($work);
    $badRaw = $badCase === 'invalid_schema'
        ? json_encode(['unexpected' => true], JSON_THROW_ON_ERROR)
        : json_encode((new ColumnMapperOutput([
            new ColumnMapperSheet('ЛСР Тест', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, null, null, null, null, null, round2SimpleCols(), []),
        ]))->toArray(), JSON_THROW_ON_ERROR);
    captureRound2ColumnMapperReceipt($lease2, $run, $lunaPeriod, $badRaw);
    $out2 = $handler->execute($input, $contexts->open($lease2));
    expect($out2)->toBeInstanceOf(StagePartial::class)
        ->and(hybridScreeningProgress($out2)->hybridEscalationPayload['triggers'] ?? [])->toContain(
            $badCase === 'invalid_schema'
                ? 'column_mapper_llm_rejected:ai_response_invalid'
                : 'column_mapper_llm_rejected:semantic_review_required',
        )
        ->and($finalizer->finish($lease2, $out2)->status)->toBe(CompletionStatus::Applied);

    $countMapperCalls = static fn (): int => DB::table('prc_analysis_llm_requests as r')
        ->join('llm_provider_requests as req', 'req.logical_request_id', '=', 'r.logical_request_id')
        ->join('llm_provider_calls as c', 'c.physical_call_id', '=', 'r.physical_call_id')
        ->where('r.analysis_run_id', $run->id->value)
        ->whereRaw("encode(req.input_hash, 'hex') = ?", [$run->columnMapperInputHash()->hex])
        ->where('c.model', 'gpt-6-luna')
        ->count();
    expect($countMapperCalls())->toBe(1);

    // Register a medium-tier extraction target (gpt-6.1-terra) so escalated ScreeningFinalizer routes Rows without AllTargetsExhausted
    $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();
    ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $terra->id,
        'remote_model_id' => $terra->model_key,
        'quota_group' => $terra->vendor,
        'allowed_efforts' => $terra->allowed_efforts,
        'default_effort' => $terra->default_effort,
        'availability' => 'ready',
        'priority' => 2,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    // Tick 3: Escalated run goes straight to Discovery -> Screening completes -> TRACK_3_LLM recorded!
    $lease3 = FinalizeFixtures::running($work);
    $discoveryJson = json_encode([
        'pages' => [['page_index' => 0, 'estimate_ordinal' => 1]],
        'ambiguous_pages' => [],
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease3, $run, $period, $discoveryJson, new PageRange(0, $run->source->pageCount ?? throw new RuntimeException('Нет числа страниц')));
    expect($finalizer->finish($lease3, $handler->execute($input, $contexts->open($lease3)))->status)->toBe(CompletionStatus::Applied);

    $lease4 = FinalizeFixtures::running($work);
    $out4 = $handler->execute($input, $contexts->open($lease4));
    expect($out4)->toBeInstanceOf(StageSucceeded::class)
        ->and($finalizer->finish($lease4, $out4)->status)->toBe(CompletionStatus::Applied);

    // Still strictly 1 column_mapper call total!
    expect($countMapperCalls())->toBe(1);

    $runRow = DB::table('prc_analysis_runs')->where('id', $run->id->value)->sole();
    $escalation = app(AnalysisRequestRepository::class)->hybridEscalation($run->id);
    expect($runRow->analysis_track)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($runRow->complexity_tier)->toBe(ComplexityTier::Medium->value)
        ->and($escalation)->not->toBeNull()
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBeGreaterThan(0);
})->with(['invalid_schema', 'invalid_semantics']);

test('EstimatePublisher публикует legacy Track 2a run с завершёнными prc_analysis_windows без hybrid_excel_result', function (): void {
    [$work, $lease, $window, $period] = ExtractionRuntimeFixtures::work(new RowRange(0, 2));
    // Simulate legacy Track 2a run routed to extraction windows (no hybrid_excel_result row in prc_analysis_mappings)
    DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->update([
        'analysis_track' => ComplexityGuard::TRACK_2A_HYBRID_EXCEL,
    ]);

    $extInput = new ExtractionWindowInput($window->run->id, $window->windowKey, $window->run->recipe->hash);
    $chunk = ChunkAssemblyFixtures::chunk($window, new RowRange(0, 2));
    ExtractionRuntimeFixtures::capture($lease, $window, $period, $chunk->canonicalRows, range: new RowRange(0, 2));
    app(WorkFinalizer::class)->finish(
        $lease,
        app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($lease)),
    );
    $leaseDone = FinalizeFixtures::running($work);
    app(WorkFinalizer::class)->finish(
        $leaseDone,
        app(ExtractionHandler::class)->execute($extInput, app(ExecutionContextFactory::class)->open($leaseDone)),
    );

    $pubWork = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id'))));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubOutcome = app(PublicationHandler::class)->execute(
        new PublicationInput($window->run->id, $window->run->recipe->hash, 1),
        app(ExecutionContextFactory::class)->open($pubLease),
    );
    $done = app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);

    expect($done->status)->toBe(CompletionStatus::Applied)
        ->and(DB::table('prc_estimates')->count())->toBe(1)
        ->and(DB::table('prc_estimate_items')->count())->toBe(2);
});

test('просроченный worker получает LostOwnership и не может перезаписать hybrid_excel_result принятого воркера', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР Lease',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
    ]);
    [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid, rowCount: 3);
    $handler = app(ScreeningHandler::class);
    $contexts = app(ExecutionContextFactory::class);
    $finalizer = app(WorkFinalizer::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Локальный сметный расчёт',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_rim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);
    app(AnalysisRequestRepository::class)->storeColumnMapperContext($run->id, $run->recipe->llm);

    // Active worker takes lease2, receives column_mapper output, produces StagePartial
    $lease2 = FinalizeFixtures::running($work);
    $mapperJson = json_encode((new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР Lease', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), [
            new ColumnMapperPassportCell('tax_regime', TaxRegime::VatExemptNoCompensation->value),
        ]),
    ]))->toArray(), JSON_THROW_ON_ERROR);
    captureRound2ColumnMapperReceipt($lease2, $run, $period, $mapperJson);
    $winnerOutcome = $handler->execute($input, $contexts->open($lease2));

    // Before WorkFinalizer commits, mapping must still be empty.
    $repo = app(AnalysisRequestRepository::class);
    expect($repo->hybridExcelResult($run->id))->toBeNull();

    // Clone a stale outcome with forged hash for the same lease (older fence token) before advancing fence token
    $staleLease = $lease2;
    expect($finalizer->finish($lease2, $winnerOutcome)->status)->toBe(CompletionStatus::Applied);
    $accepted = $repo->hybridExcelResult($run->id);
    expect($accepted)->not->toBeNull();
    $acceptedHash = ExtractionFixture::field($accepted, 'output_hash');

    // Reclaim lease to increment fence token, then attempt finalization with expired $staleLease -> LostOwnership!
    FinalizeFixtures::running($work);
    Assert::isInstanceOf($winnerOutcome, StagePartial::class);
    $winnerProgress = hybridScreeningProgress($winnerOutcome);
    $tamperedOutcome = new StagePartial(
        new ScreeningProgress(
            reaskOrdinal: $winnerProgress->reaskOrdinal,
            result: $winnerProgress->result,
            physicalCallId: $winnerProgress->physicalCallId,
            receipt: $winnerProgress->receipt,
            discovery: $winnerProgress->discovery,
            columnMapperReaskOrdinal: $winnerProgress->columnMapperReaskOrdinal,
            hybridExcelCompleted: true,
            hybridExcelEscalated: false,
            consumedPurpose: $winnerProgress->consumedPurpose,
            hybridOutputHash: str_repeat('a', 64),
            hybridResultPayload: [
                'tampered' => true,
                'physical_call_id' => $winnerProgress->physicalCallId?->value,
                'output_hash' => str_repeat('a', 64),
                'canonical_json' => '{"tampered":true}',
            ],
        ),
        $winnerOutcome->missing,
    );
    $staleResult = $finalizer->finish($staleLease, $tamperedOutcome);
    expect($staleResult->status)->toBe(CompletionStatus::LostOwnership);

    $after = $repo->hybridExcelResult($run->id);
    expect(ExtractionFixture::field($after, 'output_hash'))->toBe($acceptedHash)
        ->and(ExtractionFixture::field($after, 'canonical_json'))->toBe(ExtractionFixture::field($accepted, 'canonical_json'));
});

test('требует disposition для каждого непустого не-служебного листа (включая 2-колоночный ВОР и is_estimate_like=false)', function (): void {
    $track = app(HybridExcelTrack::class);

    // 2-column VOR sheet alongside ЛСР №1
    $gridWithVor = implode("\n", [
        '## SHEET: ЛСР №1',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
        '## SHEET: ВОР',
        '[sheet:2:row:1]',
        "1\tНаименование работ\tКоличество",
        '[sheet:2:row:2]',
        "2\tРытье траншеи\t15",
    ]);

    $lsrSheet = new ColumnMapperSheet('ЛСР №1', true, EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []);

    // 1. Omitted 2-column VOR sheet MUST fail and escalate!
    $omittedVor = $track->extractFromTextGrid($gridWithVor, new ColumnMapperOutput([$lsrSheet]));
    expect($omittedVor->escalated)->toBeTrue()
        ->and($omittedVor->escalationTriggers)->toContain('omitted_estimate_sheet')
        ->and(ExtractionFixture::field($omittedVor->telemetry, 'omitted_estimate_sheets'))->toBe(['ВОР']);

    // 2. Suppressed 2-column VOR sheet (is_estimate_sheet=false) MUST ALSO fail and escalate!
    $suppressedVor = $track->extractFromTextGrid($gridWithVor, new ColumnMapperOutput([
        $lsrSheet,
        new ColumnMapperSheet('ВОР', false, null, null, null, 1, null, null, null, null, null, ColumnMapperColumns::unmapped(), []),
    ]));
    expect($suppressedVor->escalated)->toBeTrue()
        ->and($suppressedVor->escalationTriggers)->toContain('omitted_estimate_sheet');

    // 3. Even a sheet with is_estimate_like=false (e.g. cover notes) MUST have an explicit mapper disposition!
    $gridWithCover = implode("\n", [
        '## SHEET: ЛСР №1',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
        '## SHEET: Примечания',
        '[sheet:2:row:1]',
        "1\tОбщие указания к смете",
    ]);
    $omittedCover = $track->extractFromTextGrid($gridWithCover, new ColumnMapperOutput([$lsrSheet]));
    expect($omittedCover->escalated)->toBeTrue()
        ->and($omittedCover->escalationTriggers)->toContain('omitted_estimate_sheet')
        ->and(ExtractionFixture::field($omittedCover->telemetry, 'omitted_estimate_sheets'))->toBe(['Примечания']);

    // Explicit is_estimate_sheet=false on true non-estimate cover sheet succeeds cleanly!
    $explicitCover = $track->extractFromTextGrid($gridWithCover, new ColumnMapperOutput([
        $lsrSheet,
        new ColumnMapperSheet('Примечания', false, null, null, null, 1, null, null, null, null, null, ColumnMapperColumns::unmapped(), []),
    ]));
    expect($explicitCover->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($explicitCover->attachedResult, 'estimates'))->toHaveCount(1);
});

test('независимая сверка GrandTotal при совпадении subtotal + классификация «Всего»/«Всего за отчетный период» как GrandTotal', function (): void {
    $track = app(HybridExcelTrack::class);

    // 1. 1 item 100 + subtotal_no_vat 100 + grand_total 9999 MUST fail and escalate!
    $disagreeGrandGrid = implode("\n", [
        '## SHEET: ЛСР Расхождение',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t1\t100\t100",
        '[sheet:1:row:3]',
        "3\t\t\tИтого без НДС\t\t\t\t100",
        '[sheet:1:row:4]',
        "4\t\t\tВсего\t\t\t\t9999",
    ]);
    $disagreeOut = $track->extractFromTextGrid($disagreeGrandGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР Расхождение', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
    ]));
    expect($disagreeOut->escalated)->toBeTrue()
        ->and($disagreeOut->escalationTriggers)->toContain('totals_verification_failed')
        ->and(ExtractionFixture::field($disagreeOut->telemetry, 'sheets.ЛСР Расхождение.totals_error'))->toBe('items_sum_grand_total_mismatch');

    // 2. Bare «Всего» matching item sum passes AND has kind === grand_total
    $agreeGrandGrid = str_replace("\t9999", "\t100", $disagreeGrandGrid);
    $agreeOut = $track->extractFromTextGrid($agreeGrandGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР Расхождение', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 1, 2, round2SimpleCols(), []),
    ]));
    expect($agreeOut->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($agreeOut->attachedResult, 'estimates.0.totals.1.kind'))->toBe(TotalKind::GrandTotal->value)
        ->and(ExtractionFixture::field($agreeOut->attachedResult, 'estimates.0.total_amount'))->toBe('100.00');

    // 3. KS-3 «Всего за отчетный период» mismatching items MUST also fail and escalate!
    $ks3BadGrid = implode("\n", [
        '## SHEET: КС-3',
        '[sheet:1:row:1]',
        "1\t№\tНаименование работ\tЦена\tВсего с начала строительства\tС начала года\tЗа отчетный период",
        '[sheet:1:row:2]',
        "2\t1\tМонтаж кабеля\t10000\t50000\t25000\t10000",
        '[sheet:1:row:3]',
        "3\t\tВсего за отчетный период\t\t50000\t25000\t99999",
    ]);
    $ks3Cols = ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'name' => 1,
        'unit_price_curr' => 2,
        'total_price_curr' => 5,
        'ks3_from_start' => 3,
        'ks3_ytd' => 4,
        'ks3_period' => 5,
    ]);
    $ks3BadOut = $track->extractFromTextGrid($ks3BadGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('КС-3', true, EstimateType::SummaryCertificate, EstimateFormVariant::Ks3Okud0322001, null, 1, 0, 0, 1, 1, 2, $ks3Cols, []),
    ]));
    expect($ks3BadOut->escalated)->toBeTrue()
        ->and($ks3BadOut->escalationTriggers)->toContain('totals_verification_failed');
});

test('безымянная строка (1000) не учитывается в сумме позиций и не проходит тихо при отбрасывании', function (): void {
    $track = app(HybridExcelTrack::class);

    // 1 named item (100) + 1 unnamed item (1000) + total (1100):
    // unnamed row MUST NOT contribute 1000 to itemsSum, so 100 != 1100 fails and escalates!
    $gridWithUnnamed = implode("\n", [
        '## SHEET: ЛСР Безымянная',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t1\t100\t100",
        '[sheet:1:row:3]',
        "3\t2\t\t\tм\t1\t1000\t1000",
        '[sheet:1:row:4]',
        "4\t\t\tИтого по смете\t\t\t\t1100",
    ]);
    $out = $track->extractFromTextGrid($gridWithUnnamed, new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР Безымянная', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 2, 3, round2SimpleCols(), []),
    ]));
    expect($out->escalated)->toBeTrue()
        ->and($out->escalationTriggers)->toContain('totals_verification_failed')
        ->and(ExtractionFixture::field($out->telemetry, 'sheets.ЛСР Безымянная.rows_extracted'))->toBe(1)
        ->and(ExtractionFixture::field($out->telemetry, 'sheets.ЛСР Безымянная.unnamed_items_dropped'))->toBe(1);
});

test('КС-3 ненумерованные строки + пустой ks3_period, и БИМ с col 8 cost_coefficients (qty=2, coeff=1.2, 100, 3, 300, 720)', function (): void {
    $track = app(HybridExcelTrack::class);

    // 1. KS-3 two unnumbered rows (100 and 200) -> 2 summary_row items, total 300
    $ks3TwoRowsGrid = implode("\n", [
        '## SHEET: КС-3 Две строки',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tС начала\tС начала года\tЗа отчетный период",
        '[sheet:1:row:2]',
        "2\t\tСтроительные работы\t1000\t500\t100",
        '[sheet:1:row:3]',
        "3\t\tМонтажные работы\t2000\t800\t200",
        '[sheet:1:row:4]',
        "4\t\tВсего за отчетный период\t3000\t1300\t300",
    ]);
    $ks3Cols = ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'name' => 1,
        'ks3_from_start' => 2,
        'ks3_ytd' => 3,
        'ks3_period' => 4,
    ]);
    $ks3Out = $track->extractFromTextGrid($ks3TwoRowsGrid, new ColumnMapperOutput([
        new ColumnMapperSheet('КС-3 Две строки', true, EstimateType::SummaryCertificate, EstimateFormVariant::Ks3Okud0322001, null, 1, 0, 0, 1, 2, 3, $ks3Cols, []),
    ]));
    expect($ks3Out->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.rows'))->toHaveCount(2)
        ->and(ExtractionFixture::field($ks3Out->attachedResult, 'estimates.0.total_amount'))->toBe('300.00');

    // 2. Canonical 12-col BIM with col 8 cost_coefficients = 1.2 (qty=2, coeff=1.2, col9=100, col10=3, col11=300, col12=720)
    $bimCoeffGrid = implode("\n", [
        '## SHEET: БИМ с коэф',
        '[sheet:1:row:1]',
        "1\t№ п/п\tОбоснование\tНаименование\tЕд. изм.\tНа ед.\tКоэф.\tКол-во\tКоэф. стоим.\tБазисная цена на ед.\tИндекс пересчёта\tТекущая цена на ед.\tВсего в текущем уровне цен",
        '[sheet:1:row:2]',
        "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:3]',
        "3\t1\tФЕР01-01\tМонтаж щита\tшт\t2\t1\t2\t1,2\t100,00\t3,00\t300,00\t720,00",
        '[sheet:1:row:4]',
        "4\t\t\tВсего по смете\t\t\t\t\t\t\t\t\t720,00",
    ]);
    $bimOut = $track->extractFromTextGrid($bimCoeffGrid, new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'БИМ с коэф',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: 2,
            totals_row_start: 3,
            columns: ColumnMapperColumns::forBim421_12ColUnitIndexed(0),
            passport_cells: [],
        ),
    ]));
    expect($bimOut->escalated)->toBeFalse()
        ->and(ExtractionFixture::field($bimOut->attachedResult, 'estimates.0.total_amount'))->toBe('720.00')
        ->and(ExtractionFixture::field($bimOut->attachedResult, 'estimates.0.rows.0.modifiers.0.value'))->toBe('1.200000')
        ->and(ExtractionFixture::field($bimOut->attachedResult, 'estimates.0.rows.0.total_price_curr'))->toBe('720.00');
});

test('обновление стоковых паттернов глав в существующей БД без затирания правок оператора и распознавание «Глава 2»', function (): void {
    // Simulate a previously seeded DB with pre-P5.2 stock patterns (only Раздел, no Глава)
    $rowDict = ParsingDictionary::query()->where('code', 'spreadsheet_row_patterns')->firstOrFail();
    $sectionEntry = ParsingDictionaryEntry::query()
        ->where('dictionary_id', $rowDict->id)
        ->where('canonical_key', 'section')
        ->firstOrFail();
    $sectionEntry->update(['aliases' => ['^\s*раздел\b']]);

    // Also simulate an operator edit on estimate_column_headers.position_no
    $headerDict = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $posEntry = ParsingDictionaryEntry::query()
        ->where('dictionary_id', $headerDict->id)
        ->where('canonical_key', 'position_no')
        ->firstOrFail();
    $posEntry->update(['aliases' => ['Кастомный №']]);
    app(ParsingDictionaryRepository::class)->invalidateAll();

    // 1. Even BEFORE re-seeding, DeterministicSpreadsheetEstimateParser recognizes untouched legacy stock and parses «Глава 2»
    $grid = implode("\n", [
        '## SHEET: Глава тест',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t\t\tГлава 2. Сети связи",
        '[sheet:1:row:3]',
        "3\t1\tФЕР-01\tПрокладка кабеля\tм\t1\t100\t100",
        '[sheet:1:row:4]',
        "4\t\t\tВсего\t\t\t\t100",
    ]);
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet('Глава тест', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 2, 3, round2SimpleCols(), []),
    ]);
    $directBeforeSeed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid, $map);
    expect(ExtractionFixture::field($directBeforeSeed, 'sections'))->toHaveCount(1)
        ->and(ExtractionFixture::field($directBeforeSeed, 'sections.0.chapter_number'))->toBe(2);

    // 2. Re-running ParsingDictionarySeeder upgrades untouched legacy stock sectionEntry WITHOUT clobbering operator edit on posEntry
    app(ParsingDictionarySeeder::class)->run();
    $sectionEntry->refresh();
    $posEntry->refresh();
    expect($sectionEntry->aliases)->toContain('^\s*(?:раздел|глава)\b')
        ->and($posEntry->aliases)->toBe(['Кастомный №']);

    // 3. Operator edit on section entry itself is NEVER clobbered by seeder
    $sectionEntry->update(['aliases' => ['^\s*операторская_глава\b']]);
    app(ParsingDictionarySeeder::class)->run();
    $sectionEntry->refresh();
    expect($sectionEntry->aliases)->toBe(['^\s*операторская_глава\b']);
});

test('failover изолирован по TaskPurpose и column_mapper никогда не откатывается к screening-провайдеру', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР Маршрут',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
    ]);
    [$work, $lease, $run] = setupRound2TextGridProcessRun($grid, rowCount: 2);
    $repo = app(AnalysisRequestRepository::class);

    // 1. Without a pinned columnMapperContext, effectiveContext(..., ColumnMapper) MUST fail (never fall back to screening recipe llm)!
    expect(fn () => $repo->effectiveContext($run, $work, TaskPurpose::ColumnMapper))
        ->toThrow(OperationDenied::class, 'column_mapper_context_missing');

    // 2. Screening failover persisted on the same WorkId MUST NOT leak into ColumnMapper!
    $screeningFailover = new PinnedLlmContext('openai', 'screening-failover-acct', 'v1', 'gpt-screening-fallback', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $repo->persistFailoverState($work, $screeningFailover, 1, ['acc-0'], TaskPurpose::Screening);
    expect(fn () => $repo->effectiveContext($run, $work, TaskPurpose::ColumnMapper))
        ->toThrow(OperationDenied::class, 'column_mapper_context_missing');

    // 3. Once columnMapperContext is pinned, ColumnMapper uses its own pinned context (NOT screening failover!)
    $mapperPinned = new PinnedLlmContext('openai', 'mapper-acct', 'v1', 'gpt-6-luna', 'route/mapper', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $repo->storeColumnMapperContext($run->id, $mapperPinned);
    expect($repo->effectiveContext($run, $work, TaskPurpose::ColumnMapper)->model)->toBe('gpt-6-luna')
        ->and($repo->effectiveContext($run, $work, TaskPurpose::Screening)->model)->toBe('gpt-screening-fallback');

    // 4. ColumnMapper failover is scoped to ColumnMapper and never leaks back into Screening!
    $mapperFailover = new PinnedLlmContext('openai', 'mapper-failover-acct', 'v1', 'gpt-6-luna-backup', 'route/mapper-2', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    $repo->persistFailoverState($work, $mapperFailover, 1, ['mapper-acct'], TaskPurpose::ColumnMapper);
    expect($repo->effectiveContext($run, $work, TaskPurpose::ColumnMapper)->model)->toBe('gpt-6-luna-backup')
        ->and($repo->effectiveContext($run, $work, TaskPurpose::Screening)->model)->toBe('gpt-screening-fallback');
});

test('5% граница арифметики end-to-end с сохранением quality, удаление escalateRunToFullLlm, и SliceExhausted без фолта', function (): void {
    // 11b: unfenced public escalateRunToFullLlm() helper must not exist
    expect((new ReflectionClass(HybridExcelTrack::class))->hasMethod('escalateRunToFullLlm'))->toBeFalse();

    // 11a: End-to-end 20 items with 1 arithmetic anomaly (5.00% <= 5%) passes HybridExcelTrack + validateLocalPayload + Publication with quality diagnostic preserved!
    $lines = [
        '## SHEET: ЛСР 5% граница',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
    ];
    for ($i = 1; $i <= 19; $i++) {
        $r = $i + 1;
        $lines[] = "[sheet:1:row:{$r}]";
        $lines[] = "{$r}\t{$i}\tФЕР-{$i}\tПозиция {$i}\tшт\t1\t100\t100";
    }
    // Row 21 (item #20): 2 * 100 = 200 != 250 (1 of 20 = 5.00% arithmetic anomaly; sheet total = 19*100 + 250 = 2150)
    $lines[] = '[sheet:1:row:21]';
    $lines[] = "21\t20\tФЕР-20\tАномальная позиция 20\tшт\t2\t100\t250";
    $lines[] = '[sheet:1:row:22]';
    $lines[] = "22\t\t\tИтого по смете\t\t\t\t2150";
    $grid5Pct = implode("\n", $lines);

    $validContext = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096, 'temperature' => '0.25'], ['budget' => 128, 'include_thoughts' => false]);
    [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid5Pct, context: $validContext, rowCount: 22);
    $handler = app(ScreeningHandler::class);
    $contexts = app(ExecutionContextFactory::class);
    $finalizer = app(WorkFinalizer::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    $screeningJson = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Локальный сметный расчёт 20 позиций',
        'estimate_cardinality' => 'single',
        'tags' => ['ЛСР'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'estimate_subtype' => 'lsr_rim',
        'is_estimate_candidate' => true,
        'detected_signals' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);
    app(AnalysisRequestRepository::class)->storeColumnMapperContext($run->id, $run->recipe->llm);

    // 11c: Simulate SliceExhausted denial on column_mapper attempt -> MUST preserve screening checkpoint cleanly without faulting!
    $existingConnection = app(AnalysisProviderConnections::class)->for($run->recipe->llm);
    $origin = CanonicalOrigin::fromUrl($existingConnection->origin);
    $freshConnections = new AnalysisProviderConnections;
    $freshConnections->register(new AnalysisProviderConnection(
        $existingConnection->context,
        $origin->value(),
        $existingConnection->pricing,
        $existingConnection->periodId,
        $existingConnection->profile,
        $existingConnection->credential(),
        $existingConnection->urlPolicy,
    ), preferred: true);
    app()->instance(AnalysisProviderConnections::class, $freshConnections);
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey($run->recipe->llm->provider), [
        new SourceTargetDefinition("provider:{$run->recipe->llm->provider}:generate", 'provider', $origin, [$existingConnection->profile], new OriginBudgetPolicy(600, 1, 2)),
    ]));
    app()->bind(AnalysisProviderSendGate::class, static fn () => new class implements ProviderSendGate
    {
        public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
        {
            $requests = app(RequestRepository::class);
            DB::transaction(static function () use ($requests, $operation): void {
                $call = $requests->get($operation->physicalCallId);
                if ($call->authorization == $operation && ! $call->claimed) {
                    $requests->interruptLocked($call);
                }
            });

            return new SendClaimResult(null, ProviderSendDenial::SliceExhausted);
        }

        public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void {}
    });

    $leaseSlice = FinalizeFixtures::running($work);
    $handler = app(ScreeningHandler::class);
    $sliceOut = $handler->execute($input, $contexts->open($leaseSlice));
    app()->offsetUnset(AnalysisProviderSendGate::class);
    expect($sliceOut)->toBeInstanceOf(StagePartial::class)
        ->and($finalizer->finish($leaseSlice, $sliceOut)->status)->toBe(CompletionStatus::Applied);
    expect(DB::table('prc_process_incidents')->count())->toBe(0);

    // Next attempt succeeds with captured column_mapper receipt & passes 5% arithmetic boundary end-to-end!
    $lease2 = FinalizeFixtures::running($work);
    $mapperJson = json_encode((new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР 5% граница', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 20, 21, round2SimpleCols(), [
            new ColumnMapperPassportCell('tax_regime', TaxRegime::VatExemptNoCompensation->value),
        ]),
    ]))->toArray(), JSON_THROW_ON_ERROR);
    captureRound2ColumnMapperReceipt($lease2, $run, $period, $mapperJson);
    FinalizeFixtures::expire($work, 600);
    app()->forgetInstance(RecoveryReconciler::class);
    $daemon = app(ReconcileDaemon::class);
    foreach (app(RecoveryReconciler::class)->categories() as $category) {
        $daemon->register($category);
    }
    expect($daemon->tick()->errorCode)->toBeNull();
    $lease2 = FinalizeFixtures::running($work);
    $out2 = $handler->execute($input, $contexts->open($lease2));
    expect($out2)->toBeInstanceOf(StagePartial::class)
        ->and(hybridScreeningProgress($out2)->hybridExcelCompleted)->toBeTrue()
        ->and(hybridScreeningProgress($out2)->hybridExcelEscalated)->toBeFalse()
        ->and($finalizer->finish($lease2, $out2)->status)->toBe(CompletionStatus::Applied);

    $lease3 = FinalizeFixtures::running($work);
    expect($finalizer->finish($lease3, $handler->execute($input, $contexts->open($lease3)))->status)->toBe(CompletionStatus::Applied);

    $pubWork = new WorkId(new ProcessUuid(Assert::string(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id'))));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubOutcome = app(PublicationHandler::class)->execute(
        new PublicationInput($run->id, $run->recipe->hash, 1),
        $contexts->open($pubLease),
    );
    expect($finalizer->finish($pubLease, $pubOutcome)->status)->toBe(CompletionStatus::Applied);

    $savedEstimate = DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->sole();
    $savedItems = DB::table('prc_estimate_items')->where('estimate_id', $savedEstimate->id)->orderBy('row_index')->get();
    $anomalousItem = $savedItems->last();
    $quality = CanonicalJson::decodeAssocObject(Assert::string($anomalousItem?->quality));
    expect($savedEstimate->total_amount)->toBe('2150.00')
        ->and($savedItems)->toHaveCount(20)
        ->and(data_get($quality, 'validator.reasons', []))->toContain('arithmetic_mismatch');

    // 2 of 20 (10.00% > 5%) MUST escalate!
    $grid10Pct = str_replace(
        "20\t19\tФЕР-19\tПозиция 19\tшт\t1\t100\t100",
        "20\t19\tФЕР-19\tПозиция 19\tшт\t2\t100\t250",
        $grid5Pct,
    );
    $grid10Pct = str_replace("\t2150", "\t2300", $grid10Pct);
    $overOut = app(HybridExcelTrack::class)->extractFromTextGrid($grid10Pct, new ColumnMapperOutput([
        new ColumnMapperSheet('ЛСР 5% граница', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::ResourceIndex, 1, 0, 0, 1, 20, 21, round2SimpleCols(), []),
    ]));
    expect($overOut->escalated)->toBeTrue()
        ->and($overOut->escalationTriggers)->toContain('arithmetic_error_ratio_exceeded');
});

test('Track 2a Medium tier закрепляет column_mapper с complexity_tier=any, пробрасывает scope в AgentHub submit/resume/failover без identity_drift и откладывает/эскалирует при проблемах маршрута', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР Medium',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t500",
    ]);
    $wire = new WireFixture;
    try {
        [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid, rowCount: 3);
        (new LlmCatalogSeeder)->run();
        AgentHubFixtures::install($wire);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 1, null, 'fixture', 'column mapper failover fixture');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '0');

        $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
        $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();

        // Replace low-only column_mapper policy with 'any' tier policy on AgentHub CLI models
        DB::table('llm_routing_policies')->where('purpose', TaskPurpose::ColumnMapper->value)->delete();
        LlmRoutingPolicy::query()->create([
            'scope_key' => 'estimate',
            'purpose' => 'column_mapper',
            'complexity_tier' => 'any',
            'priority' => 0,
            'model_id' => $hydrogen->id,
            'preferred_execution_via' => 'agenthub_cli',
            'pinned_account_id' => null,
            'input_mode' => 'hybrid_mapper',
            'service_tier' => 'standard',
            'effort' => 'low',
            'max_output_tokens' => null,
            'criteria' => ['requires_raw_pdf_vision' => false],
            'criteria_schema_version' => 1,
            'is_active' => true,
        ]);
        LlmRoutingPolicy::query()->create([
            'scope_key' => 'estimate',
            'purpose' => 'column_mapper',
            'complexity_tier' => 'any',
            'priority' => 1,
            'model_id' => $terra->id,
            'preferred_execution_via' => 'agenthub_cli',
            'pinned_account_id' => null,
            'input_mode' => 'hybrid_mapper',
            'service_tier' => 'standard',
            'effort' => 'low',
            'max_output_tokens' => null,
            'criteria' => ['requires_raw_pdf_vision' => false],
            'criteria_schema_version' => 1,
            'is_active' => true,
        ]);

        $primaryAcctId = '77777777-1111-4111-8111-111111111111';
        $backupAcctId = '88888888-2222-4222-8222-222222222222';
        AgentHubFixtures::json($wire, '/v1/catalog', [
            'revision' => 30,
            'observed_at' => '2026-12-17T06:00:00Z',
            'targets' => [
                [
                    'account_id' => $primaryAcctId,
                    'kind' => 'cli',
                    'provider' => 'agy',
                    'label' => 'mapper-agy-1',
                    'model_id' => 'gemini-4-hydrogen',
                    'display_name' => 'gemini-4-hydrogen',
                    'allowed_efforts' => ['low', 'medium'],
                    'default_effort' => 'low',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => false, 'supports_attachments' => false],
                    'quota_group' => 'mapper-agy',
                    'billing_mode' => 'subscription_quota',
                    'billing_tier' => 'subscription_pro',
                    'availability' => 'ready',
                    'cooldown_until' => null,
                ],
                [
                    'account_id' => $backupAcctId,
                    'kind' => 'cli',
                    'provider' => 'codex',
                    'label' => 'mapper-codex-2',
                    'model_id' => 'gpt-6.1-terra',
                    'display_name' => 'gpt-6.1-terra',
                    'allowed_efforts' => ['low', 'medium'],
                    'default_effort' => 'low',
                    'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => false, 'supports_attachments' => false],
                    'quota_group' => 'mapper-codex',
                    'billing_mode' => 'subscription_quota',
                    'billing_tier' => 'subscription_pro',
                    'availability' => 'ready',
                    'cooldown_until' => null,
                ],
            ],
        ]);
        app(AgentHubCatalogSynchronizer::class)->sync();

        $handler = app(ScreeningHandler::class);
        $contexts = app(ExecutionContextFactory::class);
        $finalizer = app(WorkFinalizer::class);
        $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

        $screeningJson = json_encode([
            'document_type' => 'estimate',
            'confidence' => 0.94,
            'summary' => 'Смета среднего уровня сложности',
            'estimate_cardinality' => 'single',
            'tags' => ['ЛСР'],
            'complexity_tier' => 'medium',
            'complexity_signals' => [
                'has_two_level_pricing' => true,
                'has_multi_row_headers' => false,
                'has_multiple_estimates' => false,
                'ocr_degraded' => false,
                'requires_raw_pdf_vision' => false,
                'estimated_positions_bucket' => 'medium',
            ],
            'estimate_subtype' => 'lsr_rim',
            'is_estimate_candidate' => true,
            'detected_signals' => [],
            'classification_note' => null,
        ], JSON_THROW_ON_ERROR);
        PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
        expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);

        $repo = app(AnalysisRequestRepository::class);
        $mapperCtx = $repo->columnMapperContext($run->id);
        $storedInputs = $repo->readDocumentRoutingInputs($run->documentVersionId);
        expect($mapperCtx)->not->toBeNull()
            ->and($mapperCtx?->model)->toBe('gpt-6.1-terra')
            ->and($storedInputs['doc_type'] ?? null)->toBe('estimate')
            ->and($storedInputs['tier'] ?? null)->toBe(ComplexityTier::Medium);

        // 1. Simulate submit -> 429 rate_limit failover: MUST resolve backup TaskPurpose::ColumnMapper (gemini-4-hydrogen), NOT Rows!
        $lease2 = FinalizeFixtures::running($work);
        $job1 = '94000000-0000-4000-8000-000000000001';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $job1, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $deferred = $handler->execute($input, $contexts->open($lease2));
        expect($deferred)->toBeInstanceOf(StageDeferred::class)
            ->and($finalizer->finish($lease2, $deferred)->status)->toBe(CompletionStatus::Applied);

        $op1 = DB::table('llm_async_operations')
            ->where('remote_job_id', $job1)
            ->selectRaw("physical_call_id, encode(request_sha256, 'hex') AS request_hash")
            ->sole();
        $logicalKeyHex = DB::table('llm_provider_requests')
            ->where('logical_request_id', DB::table('llm_provider_calls')->where('physical_call_id', $op1->physical_call_id)->soleValue('logical_request_id'))
            ->selectRaw("encode(logical_key, 'hex') AS hex")
            ->soleValue('hex');
        $expectedMapperId = new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: $run->columnMapperInputHash()->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: 0,
            replayIntentId: $run->id->value,
            taskPurpose: TaskPurpose::ColumnMapper->value,
        );
        expect($logicalKeyHex)->toBe($expectedMapperId->logicalKey);

        AgentHubFixtures::json($wire, '/v1/jobs/'.$job1, ['job_id' => $job1, 'status' => 'FAILED', 'request_sha256' => $op1->request_hash]);
        AgentHubFixtures::json($wire, '/v1/jobs/'.$job1.'/receipt', [
            'schema_version' => '1.0',
            'job_id' => $job1,
            'status' => 'FAILED',
            'request_sha256' => $op1->request_hash,
            'idempotency_key' => $op1->physical_call_id,
            'actual_account_id' => $backupAcctId,
            'provider' => 'codex',
            'requested_model' => 'gpt-6.1-terra',
            'reported_model' => 'gpt-6.1-terra',
            'requested_effort' => 'low',
            'cost_confirmed' => true,
            'total_cost_usd' => '0.000000',
            'billing_mode' => 'subscription_quota',
            'error_code' => 'rate_limit',
            'usage' => ['input_tokens' => 50, 'cached_read_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'tool_calls_count' => 0],
            'resolved_route' => 'mapper-codex-2',
            'created_at' => '2026-12-17T06:00:00Z',
            'finished_at' => '2026-12-17T06:00:05Z',
            'attempts' => [[
                'attempt_id' => ProcessUuid::random()->value,
                'account_id' => $backupAcctId,
                'cost_usd' => '0.000000',
                'attempt_number' => 1,
                'call_index' => 0,
                'is_repair' => false,
                'status' => 'FAILED',
                'error_code' => 'rate_limit',
                'http_status' => 429,
                'usage' => ['input_tokens' => 50, 'cached_read_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0],
            ]],
        ]);
        DB::table('llm_async_operations')->where('physical_call_id', $op1->physical_call_id)->update([
            'remote_status' => 'failed',
            'next_poll_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        AgentHubFixtures::tickRemote(Assert::string($op1->physical_call_id));

        $lease3 = FinalizeFixtures::rerun($work);
        $failoverDeferred = $handler->execute($input, $contexts->open($lease3));
        expect($failoverDeferred)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($failoverDeferred, StageDeferred::class)->reason)->toBe(DeferralReason::TargetCooldown)
            ->and($repo->failoverState($work, TaskPurpose::ColumnMapper)['context']->model ?? null)->toBe('gemini-4-hydrogen')
            ->and($repo->readDocumentRoutingInputs($run->documentVersionId)['doc_type'] ?? null)->toBe('estimate')
            ->and($finalizer->finish($lease3, $failoverDeferred)->status)->toBe(CompletionStatus::Applied);

        $lease4 = FinalizeFixtures::rerun($work);
        $job2 = '94000000-0000-4000-8000-000000000002';
        $wire->respond('/v1/jobs', json_encode(['job_id' => $job2, 'status' => 'QUEUED'], JSON_THROW_ON_ERROR), 202, ['Content-Type' => 'application/json'], 'POST', recordBody: true);
        $secondSubmit = $handler->execute($input, $contexts->open($lease4));
        expect($secondSubmit)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($secondSubmit, StageDeferred::class)->reason)->toBe(DeferralReason::WaitingRemoteJob)
            ->and($finalizer->finish($lease4, $secondSubmit)->status)->toBe(CompletionStatus::Applied);
        $op2 = DB::table('llm_async_operations')->where('remote_job_id', $job2)->sole();
        expect(DB::table('llm_provider_calls')->where('physical_call_id', $op2->physical_call_id)->soleValue('model'))->toBe('gemini-4-hydrogen');
    } finally {
        $wire->stop();
    }
});

test('отсутствие и временная недоступность column_mapper маршрута разделяются: cooldown -> StageDeferred(NoRoute), нет политики -> Track 2b', function (bool $temporaryExhaustion): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР Тест',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКоличество\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tФЕР-01\tМонтаж кабеля\tм\t10\t50\t500",
    ]);
    [$work, $lease1, $run, $period] = setupRound2TextGridProcessRun($grid, rowCount: 2);
    (new LlmCatalogSeeder)->run();

    $handler = app(ScreeningHandler::class);
    $contexts = app(ExecutionContextFactory::class);
    $finalizer = app(WorkFinalizer::class);
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    if ($temporaryExhaustion) {
        // Policy exists for estimate/low, but 0 active execution targets exist -> temporary AllTargetsExhausted -> StageDeferred(NoRoute)
        $screeningJson = json_encode([
            'document_type' => 'estimate',
            'confidence' => 0.95,
            'summary' => 'ЛСР',
            'estimate_cardinality' => 'single',
            'tags' => [],
            'complexity_tier' => 'low',
            'complexity_signals' => [
                'has_two_level_pricing' => false,
                'has_multi_row_headers' => false,
                'has_multiple_estimates' => false,
                'ocr_degraded' => false,
                'requires_raw_pdf_vision' => false,
                'estimated_positions_bucket' => 'small',
            ],
            'estimate_subtype' => 'lsr_rim',
            'is_estimate_candidate' => true,
            'detected_signals' => [],
            'classification_note' => null,
        ], JSON_THROW_ON_ERROR);
    } else {
        // Disable column_mapper policies completely -> missing route must escalate explicitly to Track 2b
        DB::table('llm_routing_policies')->where('purpose', TaskPurpose::ColumnMapper->value)->update(['is_active' => false]);
        $screeningJson = json_encode([
            'document_type' => 'estimate',
            'confidence' => 0.95,
            'summary' => 'ЛСР',
            'estimate_cardinality' => 'single',
            'tags' => [],
            'complexity_tier' => 'medium',
            'complexity_signals' => [
                'has_two_level_pricing' => true,
                'has_multi_row_headers' => false,
                'has_multiple_estimates' => false,
                'ocr_degraded' => false,
                'requires_raw_pdf_vision' => false,
                'estimated_positions_bucket' => 'medium',
            ],
            'estimate_subtype' => 'lsr_rim',
            'is_estimate_candidate' => true,
            'detected_signals' => [],
            'classification_note' => null,
        ], JSON_THROW_ON_ERROR);
    }

    PageRuntimeFixtures::capture($lease1, $run, $period, $screeningJson);
    expect($finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)))->status)->toBe(CompletionStatus::Applied);
    expect(app(AnalysisRequestRepository::class)->columnMapperContext($run->id))->toBeNull();

    $lease2 = FinalizeFixtures::running($work);
    $out2 = $handler->execute($input, $contexts->open($lease2));
    if ($temporaryExhaustion) {
        expect($out2)->toBeInstanceOf(StageDeferred::class)
            ->and(Assert::isInstanceOf($out2, StageDeferred::class)->reason)->toBe(DeferralReason::NoRoute);
    } else {
        expect($out2)->toBeInstanceOf(StagePartial::class)
            ->and(hybridScreeningProgress($out2)->hybridExcelEscalated)->toBeTrue()
            ->and(hybridScreeningProgress($out2)->hybridEscalationReason)->toBe('column_mapper_route_missing')
            ->and(hybridScreeningProgress($out2)->hybridEscalationPayload['target_track'] ?? null)->toBe(ComplexityGuard::TRACK_2B_EXCEL_LLM)
            ->and($finalizer->finish($lease2, $out2)->status)->toBe(CompletionStatus::Applied);
    }
})->with([
    'временная недоступность цели переводит в StageDeferred(NoRoute)' => true,
    'отсутствие политики явно эскалирует в Track 2b' => false,
]);

test('P0.6: HybridExcelTrack сохраняет 4-6 знаков unit_price_curr и цен ресурсов без преждевременного округления до копеек', function (): void {
    $textGrid = implode("\n", [
        '## SHEET: ЛСР',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд. изм.\tКол-во\tЦена за ед.\tВсего",
        '[sheet:1:row:2]',
        "2\t1\tГЭСН01-01-001\tМонтаж конструкции\tшт\t100\t12,3456\t1 234,56",
        '[sheet:1:row:3]',
        "3\t\t01.1.01.01\tРасходник (ресурс)\tшт\t1000\t1,234567\t1 234,57",
        '[sheet:1:row:4]',
        "4\t\t\tИтого по смете\t\t\t\t1 234,56",
    ]);

    $mapperOutput = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ЛСР',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::CommercialFreeform,
            calc_method: CalcMethod::ResourceIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 0,
            data_row_start: 1,
            data_row_end: 2,
            totals_row_start: 3,
            columns: ColumnMapperColumns::fromPartial([
                'position_no' => 0,
                'code' => 1,
                'name' => 2,
                'unit' => 3,
                'quantity' => 4,
                'unit_price_curr' => 5,
                'total_price_curr' => 6,
            ]),
            passport_cells: [
                new ColumnMapperPassportCell('estimate_number', 'ЛСР-P06'),
            ],
        ),
    ]);

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid($textGrid, $mapperOutput, filename: 'unit-precision.xlsx');

    expect($outcome->escalated)->toBeFalse()
        ->and($outcome->attachedResult)->not->toBeNull()
        ->and(data_get($outcome->telemetry, 'sheets.ЛСР.arithmetic_anomalies'))->toBe(0);

    $estimate = $outcome->attachedResult['estimates'][0] ?? throw new RuntimeException('Нет сметы');
    $itemRow = collect($estimate['rows'])->firstWhere('row_type', 'item');
    expect($itemRow)->toBeArray()
        ->and($itemRow['unit_price_curr'] ?? null)->toBe('12.3456')
        ->and($itemRow['total_price_curr'] ?? null)->toBe('1234.56')
        ->and($itemRow['resources'][0]['price_curr'] ?? null)->toBe('1.234567');

    $verification = (new AttachedEstimateContract)->verifyEstimate($estimate);
    expect($verification->status)->toBe(EstimateValidationStatus::Valid)
        ->and($verification->diagnostics)->toBe([]);
});

test('Track 2a сохраняет координаты манифеста после нормализации ответа Rust', function (int $case, int $count): void {
    config(['ai.prepare.rust_excel_prepare_enabled' => true]);
    $result = app(TextGridRenderer::class)->tryRustExcelPrepare(
        base_path("tests/Fixtures/Procurement/Extraction/rim-{$case}.xlsx"), 'xlsx',
    );
    expect($result['status'])->toBe('ok');
    $prepared = $result['rendered'];
    $manifest = PositionManifest::fromMeta($prepared, hash('sha256', $prepared['text']));
    expect($manifest->confidence)->toBe('exact')
        ->and($manifest->windowSpans)->toHaveCount($count);
    $mapper = new ColumnMapperOutput([new ColumnMapperSheet('ЛСР', true, EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col,
        CalcMethod::ResourceIndex, 1, 36, 37, 38, null, null, ColumnMapperColumns::forRim421_12Col(), [])]);
    $outcome = (new HybridExcelTrack(new AnalysisRepresentation))->extractFromTextGrid($prepared['text'], $mapper, $prepared);
    expect($outcome->escalated)->toBeFalse();
    $estimate = $outcome->attachedResult['estimates'][0];
    $items = array_filter($estimate['rows'], fn (array $row): bool => $row['row_type'] === 'item');
    expect($items)->toHaveCount($count)
        ->and($manifest->missing(array_column($items, 'source_location')))->toBe([])
        ->and((new AttachedEstimateContract)->verifyEstimate($estimate)->hasCode('cost_coverage_shortfall'))->toBeFalse();
})->with([[600, 34], [602, 118]]);
