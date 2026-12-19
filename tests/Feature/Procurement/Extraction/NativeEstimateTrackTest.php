<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ComplexityGuard;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\PrepareFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

beforeEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
});

function buildSampleGsfxZipBytes(): string
{
    $dataXml = <<<'XML'
<?xml version="1.0" encoding="windows-1251"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1. Общестроительные работы" SysID="1">
      <Position Caption="Устройство монолитных фундаментов" Number="1" Code="ФЕР06-01-001-01" Units="100 м3" Quantity="2.5" Vr2001="10">
        <PriceBase Value="10000.00" PZ="10000.00" OZ="2000.00" EM="3000.00" MT="5000.00"/>
        <PriceCurr Value="25000.00" PZ="25000.00" OZ="5000.00" EM="7500.00" MT="12500.00"/>
        <Resources>
          <Mat Caption="Бетон тяжелый B25" Code="04.1.02.05" Units="м3" Quantity="255" IndexCode="IND-1">
            <PriceBase Value="100.00"/>
            <PriceCurr Value="215.00"/>
          </Mat>
          <Mch Caption="Краны на автомобильном ходу" Code="91.05.05" Units="маш.-ч" Quantity="12.5">
            <PriceBase Value="200.00"/>
            <PriceCurr Value="1800.00"/>
            <Tzm2022 WorkClass="4" Quantity="1" Price="650.00"/>
          </Mch>
          <Equipment Caption="Насосный агрегат ЦНС" Code="ОБ-2026" Units="шт" Quantity="1">
            <PriceCurr Value="15000.00"/>
          </Equipment>
          <Tzr Caption="Затраты труда рабочих" Code="1-100-1" Units="чел.-ч" Quantity="120.5">
            <PriceCurr Value="500.00"/>
          </Tzr>
        </Resources>
      </Position>
    </Chapter>
  </Chapters>
  <VidRab_Catalog>
    <Vids_Rab Type="Виды работ 2001г">
      <VidRab_Group Caption="Бетонные работы" ID="1">
        <Vid_Rab Caption="Монолитные конструкции" ID="10" Category="Construction" NrCode="812/пр" SpCode="774/пр" Nacl="105" NaclCurr="95" Plan="65" PlanCurr="60"/>
      </VidRab_Group>
    </Vids_Rab>
  </VidRab_Catalog>
  <AddZatrats>
    <AddZatrGlava Glava="12">
      <AddZatr Caption="Компенсация входного НДС (УСН)" Value="4500.00" Options="InSmr"/>
      <AddZatr Caption="НДС 5%" Value="1475.00" Options="InSmr"/>
      <AddZatr Caption="Всего по смете" Value="30975.00" Options="InSmr"/>
    </AddZatrGlava>
  </AddZatrats>
  <Indexes>
    <IndexesRes>
      <Index Code="IND-1" Caption="Индекс на бетон" MT="2.15" EM="1.90"/>
    </IndexesRes>
  </Indexes>
</Document>
XML;

    $properties = implode("\r\n", [
        'DocType=sdtSmeta',
        'Attribs.LocNum=ЛСР-ГС-01',
        'Attribs.ObjName=Школа на 550 мест',
        'Total=30975.00',
        'TotalCalcMethod=Rim',
        'RegionInfo.RegionName=ФСНБ-2022',
        'GSmetaVersion=2026.1',
    ]);

    $tmp = tempnam(sys_get_temp_dir(), 'track1_gsfx_').'.gsfx';
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Data.xml', mb_convert_encoding($dataXml, 'Windows-1251', 'UTF-8'));
    $zip->addFromString('Properties.txt', mb_convert_encoding($properties, 'Windows-1251', 'UTF-8'));
    $zip->close();

    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    return $bytes;
}

function runTrack1Pipeline(string $bytes, string $filename, string $extension, string $mime, bool $expectShortfall = false): array
{
    app()->instance(StageRegistry::class, new StageRegistry);
    app()->instance(AnalysisProviderConnections::class, new AnalysisProviderConnections);
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection(AiFixtures::recipe()->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);

    $prepareFixture = new PrepareFixtures($bytes, metadata: new SourceDocumentMetadata($filename, $mime));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    // 1. Prepare -> structured_xml
    $prepCtx = $prepareFixture->context();
    $prepOutcome = app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx);
    expect($finalizer->finish($prepCtx->lease(), $prepOutcome)->status)->toBe(CompletionStatus::Applied);

    // 2. AnalysisFeeder admits prepared document
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $screeningWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $screeningHandler = app(ScreeningHandler::class);

    // 3. Screening tick 1 (seal source) -> tick 2 (Track 1 deterministic_native) -> tick 3 (StageSucceeded -> PublicationInput)
    for ($tick = 0; $tick < 4; $tick++) {
        $lease = FinalizeFixtures::running($screeningWork);
        $outcome = $screeningHandler->execute($screeningInput, $contexts->open($lease));
        $finished = $finalizer->finish($lease, $outcome);
        if ($outcome instanceof StageSucceeded) {
            expect($finished->state?->value)->toBe('succeeded');

            break;
        }
        expect($outcome)->toBeInstanceOf(StagePartial::class);
    }

    // Verify ZERO LLM calls and ZERO ExtractionWindowInput created
    expect(DB::table('llm_provider_calls')->count())->toBe(0)
        ->and(DB::table('llm_provider_requests')->count())->toBe(0)
        ->and(DB::table('llm_budget_reservations')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0);

    // 4. Publication -> EstimateWriter persists prc_estimates, items, resources, totals
    $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id')));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $pubOutcome = app(PublicationHandler::class)->execute($pubInput, $contexts->open($pubLease));
    $finished = $finalizer->finish($pubLease, $pubOutcome);
    if ($expectShortfall) {
        expect($finished->state?->value)->toBe('blocked')
            ->and(DB::table('prc_process_work')->where('id', $pubWork->value->value)->soleValue('reason_code'))->toBe('extraction_incomplete')
            ->and(DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->exists())->toBeFalse()
            ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('published_analysis_run_id'))->toBeNull();
        Http::assertNothingSent();

        return app(NativeEstimateTrack::class)->buildCanonicalDocuments($run, null, null);
    }
    expect($finished->state?->value)->toBe('succeeded');

    Http::assertNothingSent();

    return [
        'run' => DB::table('prc_analysis_runs')->where('id', $run->id->value)->first(),
        'estimate' => DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->sole(),
        'sections' => DB::table('prc_estimate_sections')->orderBy('position')->get(),
        'items' => DB::table('prc_estimate_items')->orderBy('row_index')->get(),
        'resources' => DB::table('prc_estimate_resources')->orderBy('id')->get(),
        'totals' => DB::table('prc_estimate_totals')->orderBy('position')->get(),
    ];
}

test('NativeEstimateTrack обрабатывает GSFX сквозным потоком за $0 (0 LLM calls) и сохраняет в БД', function (): void {
    $result = runTrack1Pipeline(buildSampleGsfxZipBytes(), 'smeta.gsfx', 'gsfx', 'application/zip');

    expect($result['run']->analysis_track)->toBe(ComplexityGuard::TRACK_1_NATIVE)
        ->and($result['run']->complexity_tier)->toBe('low')
        ->and($result['run']->publication_status)->toBe('published')
        ->and($result['estimate']->estimate_number)->toBe('ЛСР-ГС-01')
        ->and($result['estimate']->calc_method)->toBe(CalcMethod::ResourceIndex->value)
        ->and($result['estimate']->tax_regime)->toBe(TaxRegime::UsnVat5->value)
        ->and($result['estimate']->total_amount)->toBe('30975.00')
        ->and($result['estimate']->validation_status)->toBe('valid_unverified_coverage')
        ->and($result['sections'])->toHaveCount(1)
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]->code)->toBe('ФЕР06-01-001-01')
        ->and($result['items'][0]->total_price_curr)->toBe('25000.00')
        ->and($result['resources']->pluck('resource_type')->all())->toContain('material', 'machine', 'equipment', 'labor')
        ->and($result['totals']->pluck('kind')->all())->toContain(
            TotalKind::InputVatCompensation->value,
            TotalKind::Vat->value,
            TotalKind::GrandTotal->value,
        );

    $provenance = json_decode($result['estimate']->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($provenance['provenance_kind'])->toBe('deterministic_native');
});

test('NativeEstimateTrack обрабатывает GGE 3.01 (РИМ с гомоглифами, БИМ, ВОР), GGE 4.02 (КАЦ) и ССРСС с НДС 22% без вызовов LLM', function (string $scenario): void {
    if ($scenario === 'rim') {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateResourceIndexMethod-3_01.xsd">
  <Object>
    <Estimate>
      <GUID>11111111-2222-3333-4444-555555555555</GUID>
      <ТerritoryТype>1</ТerritoryТype>
      <Sections>
        <Section Num="1" Name="Раздел РИМ">
          <SectionPrice>
            <Direct>40000.00</Direct>
            <Overhead>4500.00</Overhead>
            <Profit>2352.30</Profit>
            <Total>46852.30</Total>
          </SectionPrice>
          <Items>
            <Item>
              <Cost>
                <Num>1</Num>
                <Code>ГЭСН08-02-001-01</Code>
                <Name>Кладка стен кирпичных</Name>
                <Unit>м3</Unit>
                <Quantity>10</Quantity>
                <Totals><PriceCur>46852.30</PriceCur><PriceBase>12000.00</PriceBase></Totals>
              </Cost>
              <Natural><LaborCosts>32.5</LaborCosts><MachinistLaborCosts>4.2</MachinistLaborCosts></Natural>
              <Resources>
                <Material><Code>06.1.01</Code><Name>Кирпич</Name><Unit>тыс. шт</Unit><Quantity>4</Quantity><PriceCur>25000.00</PriceCur></Material>
                <Equipment><Code>ОБ-1</Code><Name>Бетономешалка</Name><Unit>шт</Unit><Quantity>1</Quantity><PriceCur>12000.00</PriceCur></Equipment>
              </Resources>
            </Item>
          </Items>
        </Section>
      </Sections>
    </Estimate>
  </Object>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'rim.gge', 'gge', 'application/xml');
        $passport = json_decode($res['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
        expect($res['estimate']->calc_method)->toBe(CalcMethod::ResourceIndex->value)
            ->and($passport['form_variant'])->toBe(EstimateFormVariant::Rim421_12Col->value)
            ->and($res['estimate']->total_amount)->toBe('46852.30')
            ->and($res['totals']->pluck('kind')->all())->toContain(TotalKind::DirectCosts->value, TotalKind::Overhead->value, TotalKind::Profit->value, TotalKind::SubtotalNoVat->value);
    } elseif ($scenario === 'vor') {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="QuantityTakeoff-3_01.xsd">
  <Meta><File><ID>22222222-2222-3333-4444-555555555555</ID></File></Meta>
  <Sections>
    <Section Num="1" Name="Земляные работы">
      <Works>
        <Work>
          <Num>1</Num>
          <Type>работа</Type>
          <Name>Разработка грунта экскаватором</Name>
          <Unit>1000 м3</Unit>
          <Quantity>3.5</Quantity>
          <QuantityFormula>7*0.5</QuantityFormula>
          <Links><Link><FileID>АР-01</FileID><PageNumber>4</PageNumber></Link></Links>
        </Work>
      </Works>
    </Section>
  </Sections>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'vor.gge', 'gge', 'application/xml');
        $passport = json_decode($res['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
        $attrs = json_decode($res['items'][0]->attributes, true, flags: JSON_THROW_ON_ERROR);
        expect($res['estimate']->total_amount)->toBeNull()
            ->and($passport['form_variant'])->toBe(EstimateFormVariant::Vor301->value)
            ->and($attrs['vor_formula'])->toBe('7*0.5')
            ->and($attrs['vor_project_link'])->toContain('АР-01');
    } elseif ($scenario === 'market_analysis') {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <Sections>
    <Section Num="1" Name="Оборудование">
      <Items>
        <ItemFSBC>
          <Num>1</Num>
          <FSBCCode>ТЦ_2026_01</FSBCCode>
          <Name>Шкаф распределительный</Name>
          <Unit>шт</Unit>
          <Quantity>2</Quantity>
          <PriceCur>15000.00</PriceCur>
          <Transport><PriceCur>1200.50</PriceCur></Transport>
          <WarehouseCur>300.00</WarehouseCur>
        </ItemFSBC>
      </Items>
    </Section>
  </Sections>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'kac.gge', 'gge', 'application/xml');
        $passport = json_decode($res['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
        expect($passport['form_variant'])->toBe(EstimateFormVariant::MarketAnalysis402->value)
            ->and($res['items'][0]->unit_price_curr)->toBe('15000.00')
            ->and($res['items'][0]->total_price_curr)->toBe('30000.00')
            ->and($res['estimate']->total_amount)->toBe('30000.00');
    } elseif ($scenario === 'bim') {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod-3_01.xsd">
  <Object>
    <Estimate>
      <GUID>33333333-2222-3333-4444-555555555555</GUID>
      <Sections>
        <Section Num="1" Name="Раздел БИМ 3.01">
          <SectionPrice>
            <Direct>20000.00</Direct>
            <Overhead>2500.00</Overhead>
            <Profit>1500.00</Profit>
            <Total>24000.00</Total>
          </SectionPrice>
          <Items>
            <Item>
              <Cost>
                <Num>1</Num>
                <Code>ФЕР08-01-001-01</Code>
                <Name>Кирпичная кладка БИМ</Name>
                <Unit>м3</Unit>
                <Quantity>5</Quantity>
                <Totals><PriceCur>24000.00</PriceCur><PriceBase>6000.00</PriceBase></Totals>
              </Cost>
            </Item>
          </Items>
        </Section>
      </Sections>
    </Estimate>
  </Object>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'bim-301.gge', 'gge', 'application/xml');
        $passport = json_decode($res['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
        $provenance = json_decode($res['estimate']->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
        expect($res['run']->analysis_track)->toBe(ComplexityGuard::TRACK_1_NATIVE)
            ->and($res['estimate']->calc_method)->toBe(CalcMethod::BaseIndex->value)
            ->and($passport['form_variant'])->toBe(EstimateFormVariant::Bim421_12Col->value)
            ->and($res['estimate']->total_amount)->toBe('24000.00')
            ->and($provenance['provenance_kind'])->toBe('deterministic_native')
            ->and($provenance['schema_version'])->toBe('3_01');
    } elseif ($scenario === 'gge_3_02') {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod-3_02.xsd">
  <Object>
    <Estimate>
      <GUID>44444444-2222-3333-4444-555555555555</GUID>
      <Sections>
        <Section Num="1" Name="Раздел БИМ 3.02">
          <SectionPrice>
            <Direct>30000.00</Direct>
            <Total>35500.00</Total>
          </SectionPrice>
          <Items>
            <Item>
              <Cost>
                <Num>1</Num>
                <Code>ФЕР10-01-001-01</Code>
                <Name>Устройство кровли 3.02</Name>
                <Unit>100 м2</Unit>
                <Quantity>4</Quantity>
                <Totals><PriceCur>35500.00</PriceCur><PriceBase>8000.00</PriceBase></Totals>
              </Cost>
            </Item>
          </Items>
        </Section>
      </Sections>
    </Estimate>
  </Object>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'bim-302.gge', 'gge', 'application/xml');
        $passport = json_decode($res['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
        $provenance = json_decode($res['estimate']->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
        expect($res['run']->analysis_track)->toBe(ComplexityGuard::TRACK_1_NATIVE)
            ->and($res['estimate']->calc_method)->toBe(CalcMethod::BaseIndex->value)
            ->and($passport['form_variant'])->toBe(EstimateFormVariant::Bim421_12Col->value)
            ->and($res['estimate']->total_amount)->toBe('35500.00')
            ->and($provenance['provenance_kind'])->toBe('deterministic_native')
            ->and($provenance['schema_version'])->toBe('3_02');
    } else {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="SummaryEstimate-3_01.xsd">
  <Sections>
    <Section Num="1" Name="Глава 2. Основные объекты">
      <Cost><Num>1</Num><Name>Здание цеха</Name><PriceCur>1000000.00</PriceCur></Cost>
      <Cost><Num>2</Num><Name>Резерв средств на непредвиденные работы и затраты</Name><PriceCur>20000.00</PriceCur></Cost>
      <Cost><Num>3</Num><Name>НДС 22%</Name><PriceCur>224400.00</PriceCur></Cost>
      <Cost><Num>4</Num><Name>Всего по смете</Name><PriceCur>1244400.00</PriceCur></Cost>
    </Section>
  </Sections>
</Construction>
XML;
        $res = runTrack1Pipeline($xml, 'ssrss.gge', 'gge', 'application/xml');
        expect($res['estimate']->tax_regime)->toBe(TaxRegime::OsnoVat22->value)
            ->and($res['estimate']->total_amount)->toBe('1244400.00')
            ->and($res['totals']->pluck('kind')->all())->toContain(TotalKind::ContingencyReserve->value, TotalKind::Vat->value, TotalKind::GrandTotal->value);
    }
})->with(['rim', 'vor', 'market_analysis', 'bim', 'gge_3_02', 'ssrss_vat22']);

test('NativeEstimateTrack обрабатывает АРПС 1.10 за $0 (off-by-one фиксы, тип 50, пропуск 40, Q_sub и ресурсы 30)', function (): void {
    $arpsLines = [
        '1#АРПС 1.10#Гранд-Смета#2026#',
        '3#Договор №1#Объект Б#г. Казань#ЛСР-АРПС-1#Смета на ремонт#########1220.00#2001#0#Стройка#ПД#ФЕР-2022#',
        '10#0#1#Общестроительные работы#',
        '20#1#ФЕР01-01-001#м3#Разработка грунта#100#40#50#10#10#0#0#0#2.0#0.5#100#40#50#10#10#0#0#0#2.0#0.5#0#10#0###',
        '30#01.1.01#м3#Песок строительный#2#1.5#200#0#0#',
        '50#НДС 22%#0#220.00#',
        '40#нестандартная запись#',
    ];
    $arpsBytes = mb_convert_encoding(implode("\r\n", $arpsLines)."\r\n", 'CP866', 'UTF-8');

    $res = runTrack1Pipeline($arpsBytes, 'estimate.arps', 'arps', 'text/plain');

    expect($res['run']->analysis_track)->toBe(ComplexityGuard::TRACK_1_NATIVE)
        ->and($res['estimate']->estimate_number)->toBe('ЛСР-АРПС-1')
        ->and($res['estimate']->tax_regime)->toBe(TaxRegime::OsnoVat22->value)
        ->and($res['estimate']->total_amount)->toBe('1220.00')
        ->and($res['totals']->firstWhere('kind', TotalKind::Vat->value)->amount)->toBe('220.00')
        ->and($res['sections'])->toHaveCount(1)
        ->and($res['sections'][0]->title)->toBe('1. Общестроительные работы')
        ->and($res['items'])->toHaveCount(1)
        ->and($res['items'][0]->total_price_curr)->toBe('1000.00')
        ->and($res['resources'])->toHaveCount(1)
        ->and($res['resources'][0]->code)->toBe('01.1.01')
        ->and($res['totals']->pluck('kind')->all())->toContain(TotalKind::Vat->value, TotalKind::GrandTotal->value);
});

test('ScreeningHandler при NativeParseException логирует native_parser_fallback и переводит structured_xml в LLM Screening', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $fallbackLlm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    app()->bind(AnalysisTargetSelector::class, static fn () => new class($fallbackLlm) implements AnalysisTargetSelector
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

    $xml = '<?xml version="1.0" encoding="UTF-8"?><ExplanatoryNote xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="ExplanatoryNote-2026.xsd"><GeneralInfo><Name>Пояснительная записка</Name></GeneralInfo></ExplanatoryNote>';
    $prepareFixture = new PrepareFixtures($xml, metadata: new SourceDocumentMetadata('pz.xml', 'application/xml'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    $prepOutcome = app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx);
    expect($finalizer->finish($prepCtx->lease(), $prepOutcome)->status)->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    $finalizer->finish($lease1, app(ScreeningHandler::class)->execute($input, $contexts->open($lease1)));

    // Tick 2: ExplanatoryNote triggers NativeParseException('explanatory_note_not_estimate') -> falls back to LLM screening receipt!
    $lease2 = FinalizeFixtures::running($work);
    $nonEstimateJson = json_encode([
        'document_type' => 'tech_spec',
        'confidence' => 0.90,
        'summary' => 'Пояснительная записка к проекту',
        'estimate_cardinality' => 'none',
        'tags' => ['ПЗ'],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'is_estimate_candidate' => false,
        'detected_signals' => ['explanatory_note'],
        'estimate_subtype' => null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => 'non_estimate',
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease2, app(AnalysisRepository::class)->getRun($run->id), $period, $nonEstimateJson);
    $out2 = app(ScreeningHandler::class)->execute($input, $contexts->open($lease2));

    expect($out2)->toBeInstanceOf(StagePartial::class)
        ->and($out2->checkpoint->deterministicNative)->toBeFalse()
        ->and($out2->checkpoint->result?->document_type->value)->toBe('tech_spec');
});

test('NativeParseException -> LLM estimate-positive fallback сохраняет реальный fallback-трек (track_3_llm) и публикует извлечённые окна', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $fallbackLlm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], ['include_thoughts' => false]);
    app()->bind(AnalysisTargetSelector::class, static fn () => new class($fallbackLlm) implements AnalysisTargetSelector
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

    // Empty GGE estimate -> Prepare succeeds with structured_xml, then NativeEstimateTrack throws NativeParseException('empty_native_items')!
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod-3_01.xsd"><Object><Estimate><Sections/></Estimate></Object></Construction>';
    $prepareFixture = new PrepareFixtures($xml, metadata: new SourceDocumentMetadata('fallback-estimate.gge', 'application/xml'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    $prepOutcome = app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx);
    expect($finalizer->finish($prepCtx->lease(), $prepOutcome)->status)->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $handler = app(ScreeningHandler::class);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    $finalizer->finish($lease1, $handler->execute($input, $contexts->open($lease1)));

    // Tick 2: NativeParseException -> falls back to LLM screening -> positive estimate v2
    $lease2 = FinalizeFixtures::running($work);
    PageRuntimeFixtures::capture($lease2, app(AnalysisRepository::class)->getRun($run->id), $period, ScreeningRuntimeFixtures::raw());
    $finalizer->finish($lease2, $handler->execute($input, $contexts->open($lease2)));

    // Tick 3: DiscoveryStep
    $lease3 = FinalizeFixtures::running($work);
    $discovery = json_encode(['pages' => [['page_index' => 0, 'estimate_ordinal' => 1]], 'ambiguous_pages' => []], JSON_THROW_ON_ERROR);
    PageRuntimeFixtures::capture($lease3, app(AnalysisRepository::class)->getRun($run->id), $period, $discovery, new PageRange(0, 1));
    $finalizer->finish($lease3, $handler->execute($input, $contexts->open($lease3)));

    // Tick 4: Screening finalization must persist track_3_llm (NOT track_1_native!) and create ExtractionWindowInput
    $lease4 = FinalizeFixtures::running($work);
    $screenFinish = $finalizer->finish($lease4, $handler->execute($input, $contexts->open($lease4)));
    expect($screenFinish->state?->value)->toBe('succeeded');

    $runRow = DB::table('prc_analysis_runs')->where('id', $run->id->value)->first();
    expect($runRow->analysis_track)->toBe(ComplexityGuard::TRACK_3_LLM)
        ->and($runRow->screening_result_schema_version)->toBe(2)
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(1);

    // Extraction window
    $extWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'extraction')->soleValue('id')));
    $windowKey = DB::table('prc_analysis_windows')->where('run_id', $run->id->value)->soleValue('window_key');
    assert(is_string($windowKey));
    $extInput = new ExtractionWindowInput($run->id, $windowKey, $run->recipe->hash);
    $extWindow = app(AnalysisRepository::class)->windowFor($extInput);
    $extLease = FinalizeFixtures::running($extWork);
    $templateRow = json_decode(AiFixtures::raw(), true, flags: JSON_THROW_ON_ERROR)['rows'][0];
    $templateRow['estimate_ordinal'] = 1;
    $templateRow['page_index'] = 0;
    $templateRow['source_anchor'] = 'page:0:line:0';
    $templateRow['row']['row_index'] = 0;
    $chunkRaw = json_encode(['rows' => [$templateRow], 'totals' => [], 'covered_pages' => [0]], JSON_THROW_ON_ERROR);
    ExtractionRuntimeFixtures::capture($extLease, $extWindow, $period, $chunkRaw, range: new PageRange(0, 1));
    $extHandler = app(ExtractionHandler::class);
    $finalizer->finish($extLease, $extHandler->execute($extInput, $contexts->open($extLease)));
    $extLease2 = FinalizeFixtures::running($extWork);
    $finalizer->finish($extLease2, $extHandler->execute($extInput, $contexts->open($extLease2)));

    // Publication must publish the extracted LLM window instead of re-calling the failed native parser!
    $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id')));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $pubOutcome = app(PublicationHandler::class)->execute($pubInput, $contexts->open($pubLease));
    expect($finalizer->finish($pubLease, $pubOutcome)->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('publication_status'))->toBe('published')
        ->and(DB::table('prc_estimates')->where('analysis_run_id', $run->id->value)->count())->toBe(1)
        ->and(DB::table('prc_estimate_items')->count())->toBeGreaterThan(0);
});

test('NativeEstimateTrack не задваивает родительский Chapter с вложенным Cost, точно умножает decimal до округления и сохраняет точные якоря секций и AddZatr', function (): void {
    // 1. GGE parent Chapter (100.00) + child Cost (100.00) without explicit document total => 100.00 (NOT 200.00!)
    $ggeHierarchyXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="ObjectEstimate-3_01.xsd">
  <ObjectEstimate>
    <Chapter Num="1" Name="Глава 1">
      <ChapterPrice><Total>100.00</Total></ChapterPrice>
      <Cost><Num>1</Num><Name>Здание А</Name><PriceCur>100.00</PriceCur></Cost>
    </Chapter>
  </ObjectEstimate>
</Construction>
XML;
    $hierRes = runTrack1Pipeline($ggeHierarchyXml, 'hierarchy.gge', 'gge', 'application/xml');
    expect($hierRes['estimate']->total_amount)->toBe('100.00');

    // 2. MarketAnalysis 100 * 1.2345 = 123.45 (NOT 123.00!)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $marketPrecisionXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <Sections>
    <Section Num="1" Name="Материалы">
      <Items>
        <ItemFSBC>
          <Num>1</Num><FSBCCode>ТЦ_1</FSBCCode><Name>Кабель</Name><Unit>м</Unit>
          <Quantity>100</Quantity><PriceCur>1.2345</PriceCur>
        </ItemFSBC>
      </Items>
    </Section>
  </Sections>
</Construction>
XML;
    $mktRes = runTrack1Pipeline($marketPrecisionXml, 'kac-prec.gge', 'gge', 'application/xml');
    expect($mktRes['items'][0]->unit_price_curr)->toBe('1.2345')
        ->and($mktRes['items'][0]->total_price_curr)->toBe('123.45')
        ->and($mktRes['estimate']->total_amount)->toBe('123.45');

    // 3. GSFX: resource-sum fallback (100 * 1.2345 = 123.45), composite VAT/compensation label precedence, & AddZatr grand total when Properties omits Total
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $gsfxXml = <<<'XML'
<?xml version="1.0" encoding="windows-1251"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1" SysID="1">
      <Position Caption="Монтаж" Number="1" Code="ФЕР01" Units="шт" Quantity="1">
        <Resources>
          <Mat Caption="Болт" Code="М-1" Units="шт" Quantity="100">
            <PriceCurr Value="1.2345"/>
          </Mat>
        </Resources>
      </Position>
    </Chapter>
  </Chapters>
  <AddZatrats>
    <AddZatrGlava Glava="12">
      <AddZatr Caption="Компенсация входного НДС (УСН)" Value="500.00" Options="InSmr"/>
      <AddZatr Caption="Итого с компенсацией НДС (до выходного НДС)" Value="623.45" Options="InSmr"/>
      <AddZatr Caption="НДС 5%" Value="31.17" Options="InSmr"/>
      <AddZatr Caption="Всего с НДС (итог по смете)" Value="654.62" Options="InSmr"/>
    </AddZatrGlava>
  </AddZatrats>
</Document>
XML;
    $tmp = tempnam(sys_get_temp_dir(), 'gsfx_prec_').'.gsfx';
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Data.xml', mb_convert_encoding($gsfxXml, 'Windows-1251', 'UTF-8'));
    $zip->addFromString('Properties.txt', mb_convert_encoding("DocType=sdtSmeta\r\nTotalCalcMethod=Rim\r\n", 'Windows-1251', 'UTF-8'));
    $zip->close();
    $gsfxBytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    $gsfxRes = runTrack1Pipeline($gsfxBytes, 'gsfx-prec.gsfx', 'gsfx', 'application/zip');
    $gsfxPassport = json_decode($gsfxRes['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
    $totalsByLabel = $gsfxRes['totals']->keyBy('label');
    $grandProv = json_decode($totalsByLabel['Всего с НДС (итог по смете)']->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($gsfxRes['items'][0]->total_price_curr)->toBe('123.45')
        ->and($gsfxRes['estimate']->total_amount)->toBe('654.62')
        ->and($gsfxRes['estimate']->tax_regime)->toBe(TaxRegime::UsnVat5->value)
        ->and($gsfxPassport['vat_rate'])->toBe('5.00')
        ->and($gsfxPassport['input_vat_compensation_amount'])->toBe('500.00')
        ->and($totalsByLabel['Компенсация входного НДС (УСН)']->kind)->toBe(TotalKind::InputVatCompensation->value)
        ->and($totalsByLabel['Итого с компенсацией НДС (до выходного НДС)']->kind)->toBe(TotalKind::SubtotalWithCompensation->value)
        ->and($totalsByLabel['НДС 5%']->kind)->toBe(TotalKind::Vat->value)
        ->and($totalsByLabel['Всего с НДС (итог по смете)']->kind)->toBe(TotalKind::GrandTotal->value)
        ->and($grandProv['source_location'])->toBe('gsfx:add_zatr:12:3');

    // 4. ARPS rounding consistency (qty=2, rate=1.2345 -> total=2.47) & section header provenance (section 1 after 10 items)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $arpsLines = [
        '1#АРПС 1.10#Гранд-Смета#2026#',
        '3#Д#Объект#г. Казань#ЛСР-2#Смета#########2.47#2001#0#С#ПД#ФЕР#',
        '10#0#1#Первый раздел#',
    ];
    for ($i = 1; $i <= 10; $i++) {
        $arpsLines[] = "20#{$i}#ФЕР01-01-00{$i}#шт#Позиция {$i}#1.2345#0#0#0#0#0#0#0#0#0#1.2345#0#0#0#0#0#0#0#0#0#0#2#0###";
    }
    $arpsLines[] = '10#0#2#Второй раздел#';
    $arpsLines[] = '20#11#ФЕР01-01-011#шт#Позиция 11#100#0#0#0#0#0#0#0#0#0#100#0#0#0#0#0#0#0#0#0#0#1#0###';
    $arpsBytes = mb_convert_encoding(implode("\r\n", $arpsLines)."\r\n", 'CP866', 'UTF-8');

    $arpsRes = runTrack1Pipeline($arpsBytes, 'arps-prec.arps', 'arps', 'text/plain');
    $arpsSec1Prov = json_decode($arpsRes['sections'][1]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($arpsRes['run']->analysis_track)->toBe(ComplexityGuard::TRACK_1_NATIVE)
        ->and($arpsRes['items'][0]->unit_price_curr)->toBe('1.2345')
        ->and($arpsRes['items'][0]->total_price_curr)->toBe('2.47')
        ->and($arpsSec1Prov['source_location'])->toBe('arps:section:1');

    // 5. GGE section header provenance (section 1 after 10 items -> gge:section:1, NOT gge:section:10)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $sec0Items = '';
    for ($i = 1; $i <= 10; $i++) {
        $sec0Items .= "<Item><Cost><Num>{$i}</Num><Code>ФЕР-{$i}</Code><Name>Работа {$i}</Name><Unit>шт</Unit><Quantity>1</Quantity><Totals><PriceCur>10.00</PriceCur></Totals></Cost></Item>";
    }
    $ggeSecXml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod-3_01.xsd">
  <Object><Estimate><Sections>
    <Section Num="1" Name="Секция 0"><Items>{$sec0Items}</Items></Section>
    <Section Num="2" Name="Секция 1"><Items><Item><Cost><Num>11</Num><Code>ФЕР-11</Code><Name>Работа 11</Name><Unit>шт</Unit><Quantity>1</Quantity><Totals><PriceCur>50.00</PriceCur></Totals></Cost></Item></Items></Section>
  </Sections></Estimate></Object>
</Construction>
XML;
    $ggeSecRes = runTrack1Pipeline($ggeSecXml, 'gge-sections.gge', 'gge', 'application/xml');
    $ggeSec1Prov = json_decode($ggeSecRes['sections'][1]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR);
    expect($ggeSec1Prov['source_location'])->toBe('gge:section:1');
});

test('EstimatePublisher публикует Track 1 native с ровно 1 чтением S3 вне транзакции БД (0 чтений внутри tx)', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);
    FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $prepareFixture = new PrepareFixtures(buildSampleGsfxZipBytes(), metadata: new SourceDocumentMetadata('single-read.gsfx', 'application/zip'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    $prepOutcome = app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx);
    expect($finalizer->finish($prepCtx->lease(), $prepOutcome)->status)->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $screeningWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $screeningHandler = app(ScreeningHandler::class);

    for ($tick = 0; $tick < 4; $tick++) {
        $lease = FinalizeFixtures::running($screeningWork);
        $outcome = $screeningHandler->execute($screeningInput, $contexts->open($lease));
        $finalizer->finish($lease, $outcome);
        if ($outcome instanceof StageSucceeded) {
            break;
        }
    }

    // Wrap the representation's actual storage disk with a read counter right before Publication!
    $repDisk = (string) DB::table('prc_document_representations')->where('id', $run->representationId)->value('disk');
    $counter = (object) ['reads' => 0, 'txReads' => 0];
    $realDisk = Storage::disk($repDisk);
    $countingDisk = new class($realDisk->getDriver(), $realDisk->getAdapter(), $realDisk->getConfig(), $counter) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, array $config, private object $counter)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function readStream($path)
        {
            $this->counter->reads++;
            if (DB::transactionLevel() > 0) {
                $this->counter->txReads++;
            }

            return parent::readStream($path);
        }
    };
    Storage::set($repDisk, $countingDisk);

    try {
        $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id')));
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
        $pubOutcome = app(PublicationHandler::class)->execute($pubInput, $contexts->open($pubLease));
        $pubFinish = $finalizer->finish($pubLease, $pubOutcome);

        expect($pubFinish->state?->value)->toBe('succeeded')
            ->and($counter->reads)->toBe(1)
            ->and($counter->txReads)->toBe(0)
            ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('publication_status'))->toBe('published');
    } finally {
        Storage::forgetDisk($repDisk);
    }
});

test('ScreeningHandler возобновляет и потребляет pinned provider operation ДО native shortcut и сохраняет pinned LegacyScreeningResult путь', function (): void {
    // 3a: Pinned/recovered provider operation on structured_xml must be consumed BEFORE native shortcut!
    app()->instance(StageRegistry::class, new StageRegistry);
    app()->instance(AnalysisProviderConnections::class, new AnalysisProviderConnections);
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);

    $llm = AiFixtures::recipe()->llm;
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection($llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'), preferred: true);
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

    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8, 'deterministic_native_enabled' => false])->save();
    $prepareFixture = new PrepareFixtures(buildSampleGsfxZipBytes(), metadata: new SourceDocumentMetadata('pinned-op.gsfx', 'application/zip'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    expect($finalizer->finish($prepCtx->lease(), app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx))->status)
        ->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    // Tick 1: seal source
    $lease1 = FinalizeFixtures::running($work);
    $finalizer->finish($lease1, app(ScreeningHandler::class)->execute($input, $contexts->open($lease1)));

    // Capture a real provider operation and recover expired running lease -> ProviderRecoveryPlan pinned!
    $lease2 = FinalizeFixtures::running($work);
    PageRuntimeFixtures::capture($lease2, app(AnalysisRepository::class)->getRun($run->id), $period, ScreeningRuntimeFixtures::raw());
    FinalizeFixtures::expire($work, 600);
    expect(app(RecoveryReconciler::class)->recoverExpiredRunning())->toBe(1);

    // Now flip deterministic_native_enabled=true BEFORE resuming!
    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8, 'deterministic_native_enabled' => true])->save();

    $lease3 = FinalizeFixtures::running($work);
    expect($lease3->checkpoint->providerRecoveryPlan)->toBeInstanceOf(ProviderRecoveryPlan::class);
    $resumedOutcome = app(ScreeningHandler::class)->execute($input, $contexts->open($lease3));
    expect($resumedOutcome)->toBeInstanceOf(StagePartial::class)
        ->and($resumedOutcome->checkpoint->deterministicNative)->toBeFalse()
        ->and($resumedOutcome->checkpoint->physicalCallId)->not->toBeNull();
    $finalizer->finish($lease3, $resumedOutcome);

    $lease4 = FinalizeFixtures::running($work);
    expect($lease4->checkpoint->providerRecoveryPlan)->toBeInstanceOf(NoProviderRecovery::class)
        ->and(DB::table('prc_analysis_llm_requests')->where('recovery_active', true)->count())->toBe(0);

    // 3b: Run pinned to 6-field LegacyScreeningResult stays on its pinned schema path without extra fields
    app()->instance(StageRegistry::class, new StageRegistry);
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $period2 = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8, 'deterministic_native_enabled' => true])->save();

    $base = AiFixtures::recipe();
    $legacySchema = new CanonicalSchema((new JsonSchemaGenerator)->generate(LegacyScreeningResult::class, canonical: true));
    $tasks = array_map(
        static fn (TaskSnapshot $s): TaskSnapshot => $s->purpose === TaskPurpose::Screening
            ? new TaskSnapshot($s->purpose, $s->prompt, $legacySchema)
            : $s,
        $base->tasks->tasks,
    );
    $legacyRecipe = new AnalysisRecipe(
        $base->preparationHash, $base->analyzerVersion, new TaskManifest($tasks),
        $base->llm, $base->coverage, $base->currency, $base->locale, $base->screening, $base->arithmetic,
    );
    $windowLegacy = AiFixtures::window(recipe: $legacyRecipe);
    $repUpload = DocumentStorageFixtures::upload(file_get_contents(__FILE__) ?: '{}', DocumentStorageFixtures::domain());
    DB::statement('ALTER TABLE prc_document_representations DISABLE TRIGGER prc_representations_immutable');
    DB::table('prc_document_representations')->where('id', $windowLegacy->run->representationId)->update([
        'kind' => 'structured_xml',
    ]);
    DB::statement('ALTER TABLE prc_document_representations ENABLE TRIGGER prc_representations_immutable');

    $workLegacy = new WorkId(LedgerFixtures::uuid());
    $inputLegacy = new ScreeningInput($windowLegacy->run->documentVersionId, $windowLegacy->run->representationHash, $windowLegacy->run->recipe->hash);
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $workLegacy,
        input: $inputLegacy,
        inputRevision: $windowLegacy->run->expectedAnalysisGeneration,
        intentId: null,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
    )));

    $leaseLegacy = FinalizeFixtures::running($workLegacy);
    $legacyRaw = json_encode([
        'document_type' => 'estimate',
        'confidence' => 0.95,
        'summary' => 'Legacy 6-field',
        'estimate_cardinality' => 'single',
        'tags' => [],
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);
    ScreeningRuntimeFixtures::capture($leaseLegacy, $windowLegacy, $period2, $legacyRaw);

    $outLegacy1 = app(ScreeningHandler::class)->execute($inputLegacy, $contexts->open($leaseLegacy));
    expect($outLegacy1)->toBeInstanceOf(StagePartial::class)
        ->and($outLegacy1->checkpoint->deterministicNative)->toBeFalse()
        ->and($outLegacy1->checkpoint->result)->toBeInstanceOf(LegacyScreeningResult::class);
    $finalizer->finish($leaseLegacy, $outLegacy1);

    $leaseLegacy2 = FinalizeFixtures::running($workLegacy);
    $outLegacyFinal = $finalizer->finish($leaseLegacy2, app(ScreeningHandler::class)->execute($inputLegacy, $contexts->open($leaseLegacy2)));
    expect($outLegacyFinal->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_analysis_runs')->where('id', $windowLegacy->run->id->value)->value('screening_result_schema_version'))->toBe(1);
});

test('ScreeningFinalizer и Publication завершают Track 1 native даже если deterministic_native_enabled выключили после коммита чекпоинта', function (): void {
    app()->instance(StageRegistry::class, new StageRegistry);
    $period = FinancialFixtures::reset();
    AiFixtures::ensurePromptsSeeded();
    AiFixtures::storageDomains();
    ScreeningRuntimeFixtures::bind();
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ScreeningRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);
    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8, 'deterministic_native_enabled' => true])->save();

    $prepareFixture = new PrepareFixtures(buildSampleGsfxZipBytes(), metadata: new SourceDocumentMetadata('flip-off.gsfx', 'application/zip'));
    $finalizer = app(WorkFinalizer::class);
    $contexts = app(ExecutionContextFactory::class);

    $prepCtx = $prepareFixture->context();
    expect($finalizer->finish($prepCtx->lease(), app(PrepareHandler::class)->execute($prepareFixture->input, $prepCtx))->status)
        ->toBe(CompletionStatus::Applied);
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

    $runId = DB::table('prc_analysis_runs')->soleValue('id');
    $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
    $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $handler = app(ScreeningHandler::class);

    // Tick 1 (seal source) + Tick 2 (commit native screening checkpoint)
    for ($t = 0; $t < 2; $t++) {
        $lease = FinalizeFixtures::running($work);
        $finalizer->finish($lease, $handler->execute($input, $contexts->open($lease)));
    }

    // Flip deterministic_native_enabled OFF AFTER native screening checkpoint committed!
    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8, 'deterministic_native_enabled' => false])->save();

    // Tick 3: Screening finalization must honor accepted native checkpoint and emit PublicationInput!
    $lease3 = FinalizeFixtures::running($work);
    $finish = $finalizer->finish($lease3, $handler->execute($input, $contexts->open($lease3)));
    expect($finish->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('analysis_track'))->toBe(ComplexityGuard::TRACK_1_NATIVE)
        ->and(DB::table('prc_process_work')->where('stage', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_process_work')->where('stage', 'publication')->count())->toBe(1);

    $pubWork = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'publication')->soleValue('id')));
    $pubLease = FinalizeFixtures::running($pubWork);
    $pubFinish = $finalizer->finish($pubLease, app(PublicationHandler::class)->execute(
        new PublicationInput($run->id, $run->recipe->hash, $run->generation),
        $contexts->open($pubLease),
    ));
    expect($pubFinish->state?->value)->toBe('succeeded')
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('publication_status'))->toBe('published');
});

test('NativeEstimateTrack отклоняет legacy GGE summary без node_seq/parent_seq/depth, сверяет поддеревья, сохраняет полную точность GSFX и различает одинаковые смежные секции', function (): void {
    $track = new NativeEstimateTrack(new AnalysisRepresentation);

    // 5a: Legacy GGE summary artifact lacking node_seq/parent_seq/depth throws NativeParseException
    $legacyJson = json_encode([
        'schema_family' => 'gge_object_estimate',
        'schema_version' => '3_01',
        'guid' => null,
        'sections' => [],
        'items' => [
            ['kind' => 'chapter', 'num' => '1', 'name' => 'Глава 1', 'price_cur' => '100.00'],
            ['kind' => 'cost', 'num' => '1', 'name' => 'Здание А', 'price_cur' => '100.00'],
        ],
    ], JSON_THROW_ON_ERROR);
    expect(fn () => $track->mapToAttachedResult('gge-xml-parser', $legacyJson))
        ->toThrow(NativeParseException::class, 'node_seq/parent_seq/depth');

    // 5b: Per-subtree reconciliation: Chapter 1 (100.00, unpriced child) + Chapter 2 (50.00, priced 50.00 child) = 150.00 (NOT 50.00!)
    $multiChapterXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="ObjectEstimate-3_01.xsd">
  <ObjectEstimate>
    <Chapter Num="1" Name="Глава 1">
      <ChapterPrice><Total>100.00</Total></ChapterPrice>
      <Cost><Num>1</Num><Name>Позиция без цены</Name></Cost>
    </Chapter>
    <Chapter Num="2" Name="Глава 2">
      <ChapterPrice><Total>50.00</Total></ChapterPrice>
      <Cost><Num>2</Num><Name>Позиция с ценой</Name><PriceCur>50.00</PriceCur></Cost>
    </Chapter>
  </ObjectEstimate>
</Construction>
XML;
    // Сумма глав восстановлена, но позиции подтверждают лишь 50 из 150. Публикация запрещена.
    [$multi] = runTrack1Pipeline($multiChapterXml, 'multi-subtree.gge', 'gge', 'application/xml', expectShortfall: true);
    expect($multi->header['total_amount'])->toBe('150.00')
        ->and($multi->verification?->hasCode('cost_coverage_shortfall'))->toBeTrue();

    // 7: GSFX resource summation retains combined scale (decimals(qty) + decimals(rate) = 12) before single final round:
    // 1.005001 * (2500.123456 + 2499.876544) = 5025.005 -> 5025.01 (NOT 5025.00!)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $gsfxExactXml = <<<'XML'
<?xml version="1.0" encoding="windows-1251"?>
<Document>
  <Chapters>
    <Chapter Caption="Раздел 1" SysID="1">
      <Position Caption="Точная сумма ресурсов" Number="1" Code="ФЕР01" Units="шт" Quantity="1">
        <Resources>
          <Mat Caption="Ресурс А" Code="М-1" Units="шт" Quantity="1.005001">
            <PriceCurr Value="2500.123456"/>
          </Mat>
          <Mat Caption="Ресурс Б" Code="М-2" Units="шт" Quantity="1.005001">
            <PriceCurr Value="2499.876544"/>
          </Mat>
        </Resources>
      </Position>
    </Chapter>
  </Chapters>
</Document>
XML;
    $tmp = tempnam(sys_get_temp_dir(), 'gsfx_exact_').'.gsfx';
    $zip = new ZipArchive;
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('Data.xml', mb_convert_encoding($gsfxExactXml, 'Windows-1251', 'UTF-8'));
    $zip->addFromString('Properties.txt', mb_convert_encoding("DocType=sdtSmeta\r\nTotalCalcMethod=Rim\r\n", 'Windows-1251', 'UTF-8'));
    $zip->close();
    $gsfxExactBytes = (string) file_get_contents($tmp);
    @unlink($tmp);

    $gsfxExactRes = runTrack1Pipeline($gsfxExactBytes, 'gsfx-exact.gsfx', 'gsfx', 'application/zip');
    expect($gsfxExactRes['items'][0]->total_price_curr)->toBe('5025.01')
        ->and($gsfxExactRes['estimate']->total_amount)->toBe('5025.01');

    // 8a: Adjacent GGE sections with identical labels get distinct anchors (gge:section:0 and gge:section:1)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $dupGgeXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="LocalEstimateBaseIndexMethod-3_01.xsd">
  <Object><Estimate><Sections>
    <Section Num="1" Name="Одинаковый раздел"><Items><Item><Cost><Num>1</Num><Code>ФЕР-1</Code><Name>Работа 1</Name><Unit>шт</Unit><Quantity>1</Quantity><Totals><PriceCur>10.00</PriceCur></Totals></Cost></Item></Items></Section>
    <Section Num="1" Name="Одинаковый раздел"><Items><Item><Cost><Num>2</Num><Code>ФЕР-2</Code><Name>Работа 2</Name><Unit>шт</Unit><Quantity>1</Quantity><Totals><PriceCur>20.00</PriceCur></Totals></Cost></Item></Items></Section>
  </Sections></Estimate></Object>
</Construction>
XML;
    $dupGgeRes = runTrack1Pipeline($dupGgeXml, 'dup-gge-sec.gge', 'gge', 'application/xml');
    expect($dupGgeRes['sections'])->toHaveCount(2)
        ->and(json_decode($dupGgeRes['sections'][0]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR)['source_location'])->toBe('gge:section:0')
        ->and(json_decode($dupGgeRes['sections'][1]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR)['source_location'])->toBe('gge:section:1');

    // 8b: Adjacent ARPS sections with identical labels get distinct anchors (arps:section:0 and arps:section:1)
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $dupArpsLines = [
        '1#АРПС 1.10#Гранд-Смета#2026#',
        '3#Д#Объект#г. Казань#ЛСР-3#Смета#########30.00#2001#0#С#ПД#ФЕР#',
        '10#0#1#Одинаковый раздел#',
        '20#1#ФЕР01-01-001#шт#Позиция 1#10.00#0#0#0#0#0#0#0#0#0#10.00#0#0#0#0#0#0#0#0#0#0#1#0###',
        '10#0#1#Одинаковый раздел#',
        '20#2#ФЕР01-01-002#шт#Позиция 2#20.00#0#0#0#0#0#0#0#0#0#20.00#0#0#0#0#0#0#0#0#0#0#1#0###',
    ];
    $dupArpsBytes = mb_convert_encoding(implode("\r\n", $dupArpsLines)."\r\n", 'CP866', 'UTF-8');
    $dupArpsRes = runTrack1Pipeline($dupArpsBytes, 'dup-arps-sec.arps', 'arps', 'text/plain');
    expect($dupArpsRes['sections'])->toHaveCount(2)
        ->and(json_decode($dupArpsRes['sections'][0]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR)['source_location'])->toBe('arps:section:0')
        ->and(json_decode($dupArpsRes['sections'][1]->analysis_provenance, true, flags: JSON_THROW_ON_ERROR)['source_location'])->toBe('arps:section:1');
});

test('NativeEstimateTrack для MarketAnalysis-1_02.xsd сохраняет unit_price_curr без quantity, все Offer в attributes и предотвращает ложный valid без цен', function (): void {
    // 1. Валидный КАЦ 1_02: quantity=null -> цена в unit_price_curr (total_price_curr=null),
    //    выбран 3-й оффер с Winner=true, все офферы + НДС-цены + нестандартные теги сохранены в attributes.
    $ka102Xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-1_02.xsd">
  <ObjectName>Капитальный ремонт кинозала ФОК "Светлогорский"</ObjectName>
  <Resources>
    <Resource CustomPosTag="special-attr">
      <Num>1</Num>
      <Name>Акустические минеральные плиты АкуЛайт</Name>
      <Unit>м2</Unit>
      <Offer>
        <Code>ТЦ_12.2.05.11_42_4205388864_15.11.2023_01</Code>
        <OfferDate>2023-11-15</OfferDate>
        <Company><Name>ООО "Гермес-Строй"</Name><KPP>0</KPP><INN>4205388864</INN><StorePlace>Кемерово</StorePlace></Company>
        <Price><OfferWithVAT>615.00</OfferWithVAT><OfferWithoutVAT>615.00</OfferWithoutVAT><EstimateWithoutVAT>615.00</EstimateWithoutVAT></Price>
        <Winner>false</Winner>
      </Offer>
      <Offer>
        <Code>ТЦ_12.2.05.11_39_390603188372_14.11.2023_01</Code>
        <OfferDate>2023-11-14</OfferDate>
        <Company><Name>ИП Вольский Е.Н.</Name><KPP>0</KPP><INN>390603188372</INN></Company>
        <Price><OfferWithVAT>585.00</OfferWithVAT><OfferWithoutVAT>585.00</OfferWithoutVAT><EstimateWithoutVAT>585.00</EstimateWithoutVAT></Price>
        <Winner>false</Winner>
      </Offer>
      <Offer>
        <Code>ТЦ_12.2.05.11_42_420508217568_29.10.2023_01</Code>
        <OfferDate>2023-10-29</OfferDate>
        <Company><Name>ИП СТЕРЕХОВА ЕЛЕНА ВАЛЕРЬЕВНА (KENIGZVUK)</Name><KPP>0</KPP><INN>420508217568</INN><StorePlace>Гурьевск</StorePlace></Company>
        <Price><OfferWithVAT>240.00</OfferWithVAT><OfferWithoutVAT>200.00</OfferWithoutVAT><EstimateWithoutVAT>200.00</EstimateWithoutVAT></Price>
        <OfferCustom>extra-offer-data</OfferCustom>
        <Winner>true</Winner>
      </Offer>
    </Resource>
  </Resources>
</Construction>
XML;

    $kaRes = runTrack1Pipeline($ka102Xml, 'Раздел ПД №12-КА_02-01-01.gge', 'gge', 'application/xml');
    $kaPassport = json_decode($kaRes['estimate']->passport, true, flags: JSON_THROW_ON_ERROR);
    $kaAttrs = json_decode($kaRes['items'][0]->attributes, true, flags: JSON_THROW_ON_ERROR);

    expect($kaRes['estimate']->validation_status)->toBe('valid_unverified_coverage')
        ->and($kaRes['estimate']->total_amount)->toBeNull()
        ->and($kaPassport['type'])->toBe('market_analysis')
        ->and($kaPassport['object_name'])->toBe('Капитальный ремонт кинозала ФОК "Светлогорский"')
        ->and($kaRes['items'][0]->code)->toBe('ТЦ_12.2.05.11_42_420508217568_29.10.2023_01')
        ->and($kaRes['items'][0]->quantity)->toBeNull()
        ->and($kaRes['items'][0]->unit_price_curr)->toBe('200.00')
        ->and($kaRes['items'][0]->total_price_curr)->toBeNull()
        ->and($kaAttrs['supplier_name'])->toBe('ИП СТЕРЕХОВА ЕЛЕНА ВАЛЕРЬЕВНА (KENIGZVUK)')
        ->and($kaAttrs['inn'])->toBe('420508217568')
        ->and($kaAttrs['kpp'])->toBe('0')
        ->and($kaAttrs['offer_date'])->toBe('2023-10-29')
        ->and($kaAttrs['winner_offer_index'])->toBe(2)
        ->and($kaAttrs['prices']['estimate_without_vat'])->toBe('200.00')
        ->and($kaAttrs['prices']['offer_without_vat'])->toBe('200.00')
        ->and($kaAttrs['prices']['offer_with_vat'])->toBe('240.00')
        ->and($kaAttrs['offers'])->toHaveCount(3)
        ->and($kaAttrs['offers'][2]['raw_fields']['OfferCustom'])->toBe('extra-offer-data')
        ->and($kaAttrs['raw_fields']['@CustomPosTag'])->toBe('special-attr');

    // 2. Нестандартный КА без распознанных цен: сырые офферы сохраняются, а статус НЕ может быть valid!
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $unpricedKaXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-1_02.xsd">
  <Resources>
    <Resource>
      <Num>1</Num>
      <Name>Ресурс с нестандартной структурой без стандартной цены</Name>
      <Unit>шт</Unit>
      <UnknownPrice>999.00</UnknownPrice>
      <Offer>
        <Code>CUSTOM-1</Code>
        <Company><Name>ООО "Тест"</Name><INN>7701234567</INN></Company>
        <VendorPriceTag>123.45</VendorPriceTag>
      </Offer>
    </Resource>
  </Resources>
</Construction>
XML;

    $unpricedRes = runTrack1Pipeline($unpricedKaXml, 'unpriced-ka.gge', 'gge', 'application/xml');
    $unpricedNotes = json_decode((string) $unpricedRes['estimate']->validation_notes, true, flags: JSON_THROW_ON_ERROR);
    $unpricedAttrs = json_decode((string) $unpricedRes['items'][0]->attributes, true, flags: JSON_THROW_ON_ERROR);

    expect($unpricedRes['estimate']->validation_status)->toBe('suspicious')
        ->and($unpricedNotes['diagnostic_codes'])->toContain('missing_prices')
        ->and($unpricedAttrs['raw_fields']['UnknownPrice'])->toBe('999.00')
        ->and($unpricedAttrs['offers'])->toHaveCount(1)
        ->and($unpricedAttrs['offers'][0]['raw_fields']['VendorPriceTag'])->toBe('123.45');

    // 3. MarketAnalysis 4_02 с Offers и Quantity: unit_price_curr + total_price_curr + offers в attributes
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $ka402Xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<Construction xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="MarketAnalysis-4_02.xsd">
  <Sections>
    <Section Num="1" Name="Материалы">
      <Items>
        <ItemFSBC>
          <Num>1</Num>
          <FSBCCode>01.2.03.04-0001</FSBCCode>
          <Name>Бетон В25</Name>
          <Measure>м3</Measure>
          <Quantity>10</Quantity>
          <Offers>
            <Offer>
              <SupplierName>Поставщик 1</SupplierName>
              <INN>1111111111</INN>
              <PriceCur>6200.00</PriceCur>
            </Offer>
            <Offer>
              <SupplierName>Поставщик 2</SupplierName>
              <INN>2222222222</INN>
              <PriceCur>5900.00</PriceCur>
              <Winner>true</Winner>
            </Offer>
          </Offers>
        </ItemFSBC>
      </Items>
    </Section>
  </Sections>
</Construction>
XML;

    $ka402Res = runTrack1Pipeline($ka402Xml, 'ka-402.gge', 'gge', 'application/xml');
    $ka402Attrs = json_decode((string) $ka402Res['items'][0]->attributes, true, flags: JSON_THROW_ON_ERROR);

    expect($ka402Res['estimate']->validation_status)->toBe('valid_unverified_coverage')
        ->and($ka402Res['items'][0]->unit_price_curr)->toBe('5900.00')
        ->and($ka402Res['items'][0]->total_price_curr)->toBe('59000.00')
        ->and($ka402Res['estimate']->total_amount)->toBe('59000.00')
        ->and($ka402Attrs['supplier_name'])->toBe('Поставщик 2')
        ->and($ka402Attrs['offers'])->toHaveCount(2);
});
