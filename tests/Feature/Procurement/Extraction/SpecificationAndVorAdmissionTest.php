<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Intelligence\Package\SubjectRef;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Intelligence\Demand\DemandKind;
use App\Enums\Procurement\Intelligence\Demand\DemandSheetBucket;
use App\Enums\Procurement\Intelligence\Demand\DemandSubkind;
use App\Enums\Procurement\Intelligence\Demand\DuplicateClusterStatus;
use App\Enums\Procurement\Intelligence\Demand\EstimateLevel;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Guards\Admin\Permissions\Procurement\DocumentPermission;
use App\Guards\Admin\Permissions\Procurement\EstimatePermission;
use App\Guards\Admin\Permissions\Procurement\ProcurementPermission;
use App\Guards\Admin\Roles\AnalystRole;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Estimate\Resource as EstimateResourceModel;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Contract\ProposalErrorCode;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Review\TechSpecReviewBuilder;
use App\Services\Procurement\Analyzers\TechSpec\Specification\SpecificationSectionExtractor;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Validation\DocumentExtractionSchemaValidator;
use App\Services\Procurement\Analyzers\TechSpec\Validation\TechSpecProposalValidator;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Intelligence\Demand\DemandLedgerBuilder;
use App\Services\Procurement\Intelligence\Demand\DemandRegistryExporter;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedPromptCanon;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    IntelPublicationRepository::clearPreparedCache();
    config()->set('ai.tech_spec_extraction_enabled', false);
    config()->set('ai.tech_spec.pilot_procurement_ids', []);
    config()->set('ai.tech_spec.pilot_document_ids', []);
    config()->set('ai.tech_spec.max_text_bytes', 262_144);
    config()->set('ai.analyzers', [
        AiDocumentType::Estimate->value => EstimateAnalyzer::class,
        AiDocumentType::TechSpec->value => TechSpecAnalyzer::class,
    ]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
});

function specAdmissionRegisterStages(): void
{
    $registry = new StageRegistry;
    app()->instance(StageRegistry::class, $registry);
    (new AnalysisRuntime)->register($registry);
    $sync = app(ProcessAuthoritySync::class);
    foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
        $sync->registerHandler($stage, AnalysisRuntime::versionFor($stage));
    }
}

function specAdmissionDocumentText(): string
{
    return "[page:1]\n"
        ."Техническое задание на поставку оборудования для НС-1.\n\n"
        ."[page:2]\n"
        ."Спецификация оборудования НС-1\n"
        ."Поз. | Наименование | Кол-во | Ед. | Требования\n"
        ."1 | Насосный комплект Grundfos CR 32-4 (или эквивалент) | 2 | компл | Подрядчик поставляет для НС-1 2 комплекта Grundfos CR 32-4 или эквивалент. Подача каждого не менее 40 м³/ч.*\n"
        ."2 | Датчик давления | 3 | шт | В состав каждого комплекта входят 3 датчика давления, поставляет подрядчик.\n"
        ."* Примечание: допустим эквивалент при сохранении характеристик. Контакт: Петров П.П., тел. +7 (916) 555-44-33.\n\n"
        ."[page:3]\n"
        ."Приложение 2. Прочие сведения.\n"
        ."* Примечание: марка строго без аналогов и без замены.\n";
}

function specAdmissionValidProposalJson(): string
{
    return CanonicalJson::encode([
        'schema' => 'tech-spec-proposal/2',
        'claims' => [
            [
                'id' => 'c1',
                'value_kind' => 'quantity',
                'item' => 'ns1_kit',
                'name' => 'насосный комплект',
                'role' => 'required',
                'actor' => 'contractor',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '2',
                'unit_raw' => 'компл',
                'evidence' => [
                    [
                        'fragment_id' => 'p2-3',
                        'quote' => 'Подрядчик поставляет для НС-1 2 комплекта Grundfos CR 32-4 или эквивалент.',
                    ],
                ],
            ],
            [
                'id' => 'c2',
                'value_kind' => 'numeric_range',
                'item' => 'ns1_kit',
                'parameter' => 'flow_rate_per_unit',
                'operator' => 'gte',
                'value' => '40',
                'unit_raw' => 'м3/ч',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    [
                        'fragment_id' => 'p2-3',
                        'quote' => 'Подача каждого не менее 40 м³/ч.',
                    ],
                ],
            ],
            [
                'id' => 'c3',
                'value_kind' => 'quantity',
                'item' => 'ns1_sensor',
                'parent_item' => 'ns1_kit',
                'name' => 'датчик давления',
                'role' => 'required',
                'actor' => 'contractor',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '3',
                'unit_raw' => 'шт',
                'evidence' => [
                    [
                        'fragment_id' => 'p2-4',
                        'quote' => 'В состав каждого комплекта входят 3 датчика давления, поставляет подрядчик.',
                    ],
                ],
            ],
        ],
        'tags' => [
            [
                'axis' => 'document_kind',
                'label' => 'specification',
                'claim_ids' => ['c1', 'c3'],
            ],
            [
                'axis' => 'brand',
                'label' => 'Grundfos CR 32-4',
                'claim_ids' => ['c1'],
            ],
            [
                'axis' => 'requirement_tag',
                'label' => 'допустим эквивалент',
                'claim_ids' => ['c1'],
            ],
        ],
        'review' => [
            [
                'text' => 'Для НС-1 подрядчик поставляет 2 комплекта с подачей каждого не менее 40 м3/ч и 3 датчика давления.',
                'claim_ids' => ['c1', 'c2', 'c3'],
            ],
        ],
        'issues' => [],
    ]);
}

function specAdmissionGeminiEnvelope(string $modelJson, string $finishReason = 'STOP'): string
{
    return json_encode([
        'fixture_receipt' => 1,
        'outcome' => 'success',
        'cost' => '0.00200001',
        'candidates' => [[
            'finishReason' => $finishReason,
            'content' => ['parts' => [['text' => $modelJson]]],
        ]],
    ], JSON_THROW_ON_ERROR);
}

function specAdmissionRegisterLlm(WireFixture $server, PinnedLlmContext $llm, string $period): void
{
    $profile = TransportFixtures::profile(['total_seconds' => 4]);
    $origin = $server->url('/')->origin;
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
        new ProviderKey($llm->provider),
        [new SourceTargetDefinition(
            'provider:'.$llm->provider.':generate',
            'provider',
            $origin,
            [$profile],
            new OriginBudgetPolicy(600, 1, 4),
        )],
    ));
    ProxymaProviderFixtures::installTarget(
        DB::table('prc_source_targets')->where('provider_key', $llm->provider)->sole()->id,
        $origin->value(),
    );
    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        context: $llm,
        origin: $origin->value(),
        pricing: FinancialFixtures::pricing(),
        periodId: $period,
        profile: $profile,
        apiKey: 'fixture-only-key',
        urlPolicy: $server->policy(),
    ));
}

/**
 * @return array{
 *     run: AnalysisRunSnapshot,
 *     procurement: Procurement,
 *     document: Document,
 *     screeningWork: WorkId,
 *     period: string,
 *     llm: PinnedLlmContext,
 *     versionId: int
 * }
 */
function specAdmissionBootstrapRun(string $text, int $pageCount = 3): array
{
    PermitFixtures::clean();
    app()->instance(StageRegistry::class, new StageRegistry);
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    specAdmissionRegisterStages();

    $llm = new PinnedLlmContext(
        provider: 'fixture-provider',
        account: 'fixture-account',
        apiVersion: 'v1beta',
        model: 'fixture-model',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: ['include_thoughts' => false],
    );

    $base = AiFixtures::recipe($llm);
    $recipe = (new AnalysisRecipeFactory)->make(
        preparation: $base->preparationHash,
        context: $llm,
        coverage: new CoverageStrategy(4, 1),
        analyzerVersion: AnalysisRecipe::POSITION_ANALYZER,
        includeTechSpec: true,
    );

    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-10 12:00:00',
        'currency' => 'RUB',
    ]);
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ТЗ-и-Спецификация-НС1.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $domain = DocumentStorageFixtures::domain(capacity: 2_000_000);
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('immutable tech spec with specification pdf bytes', $domain),
    );

    $upload = DocumentStorageFixtures::upload($text, $domain);
    $pages = [];
    for ($p = 1; $p <= $pageCount; $p++) {
        $pages[] = new PreparePage($p, PageTextStatus::NativeText);
    }
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        $pageCount,
        [new DocumentRange(0, $pageCount)],
        [],
        $pages,
        'complete',
    );
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $upload,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            [],
        );
    });

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $upload->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'tech_spec_specification_pilot',
    );
    expect(app(ProcessTransaction::class)->run(
        fn (): bool => app(AnalysisRepository::class)->startPreparedRunLocked($document->id, $run),
    ))->toBeTrue();

    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $screeningWork = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($screeningWork, $screeningInput, $run): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $screeningWork,
            input: $screeningInput,
            inputRevision: $run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    return [
        'run' => $run,
        'procurement' => $procurement,
        'document' => $document,
        'screeningWork' => $screeningWork,
        'period' => $period,
        'llm' => $llm,
        'versionId' => $version->id,
    ];
}

function specAdmissionRunScreening(WorkId $screeningWork, AnalysisRunSnapshot $run, WireFixture $server): WorkId
{
    $screening = ScreeningOutputV2::from([
        'document_type' => 'tech_spec',
        'confidence' => 0.96,
        'summary' => 'ТЗ со спецификацией оборудования НС-1',
        'tags' => ['тз', 'спецификация'],
        'classification_note' => 'Техническое задание со спецификацией',
        'estimate_cardinality' => 'none',
        'estimate_subtype' => null,
        'is_estimate_candidate' => false,
        'detected_signals' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
    ]);

    $server->respond(
        '/v1beta/models/'.$run->recipe->llm->model.':generateContent',
        specAdmissionGeminiEnvelope(CanonicalJson::encode($screening->toArray())),
        headers: ['Content-Type' => 'application/json'],
        method: 'POST',
    );
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    for ($step = 0; $step < 4; $step++) {
        $workRow = ExecutionFixtures::work($screeningWork);
        if (in_array($workRow->state, ['succeeded', 'blocked', 'superseded'], true)) {
            break;
        }
        $lease = $step === 0 ? FinalizeFixtures::running($screeningWork) : FinalizeFixtures::rerun($screeningWork);
        $outcome = app(ScreeningHandler::class)->execute($screeningInput, app(ExecutionContextFactory::class)->open($lease));
        app(WorkFinalizer::class)->finish($lease, $outcome);
    }

    $extractionRow = DB::table('prc_process_work')
        ->where('stage', StageCode::Extraction->value)
        ->where('analysis_run_id', $run->id->value)
        ->sole();

    return new WorkId(new ProcessUuid((string) $extractionRow->id));
}

test('AC-1: секция specification (section_role_id=2) проходит строгую схему agelto_document_extraction.v1, пишется в intel_document_sections без нового AiDocumentType, изолирует сноску с другого листа и идемпотентна', function (): void {
    $server = new WireFixture;
    try {
        $ctx = specAdmissionBootstrapRun(specAdmissionDocumentText(), 3);
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        specAdmissionRegisterLlm($server, $ctx['llm'], $ctx['period']);

        $extractionWork = specAdmissionRunScreening($ctx['screeningWork'], $run, $server);
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            specAdmissionGeminiEnvelope(specAdmissionValidProposalJson()),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        $lease1 = FinalizeFixtures::running($extractionWork);
        $outcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1));
        expect($outcome1)->toBeInstanceOf(StagePartial::class)
            ->and($outcome1->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($outcome1->checkpoint->intelSynthesisId)->not->toBeNull();
        app(WorkFinalizer::class)->finish($lease1, $outcome1);

        $lease2 = FinalizeFixtures::rerun($extractionWork);
        $outcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease2));
        expect($outcome2)->toBeInstanceOf(StageSucceeded::class);
        app(WorkFinalizer::class)->finish($lease2, $outcome2);

        $pubRow = DB::table('prc_process_work')
            ->where('stage', StageCode::Publication->value)
            ->where('analysis_run_id', $run->id->value)
            ->sole();
        $pubWork = new WorkId(new ProcessUuid((string) $pubRow->id));
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubOutcome = app(PublicationHandler::class)->execute(
            new PublicationInput($run->id, $run->recipe->hash, $run->generation),
            app(ExecutionContextFactory::class)->open($pubLease),
        );
        expect($pubOutcome)->toBeInstanceOf(StageSucceeded::class);
        expect(app(WorkFinalizer::class)->finish($pubLease, $pubOutcome)->status)->toBe(CompletionStatus::Applied);

        // Проверяем: нового AiDocumentType нет (document_type остаётся tech_spec, 0 записей в prc_estimates).
        $coreAnalysis = DB::table('prc_ai_analyses')
            ->where('document_version_id', $run->documentVersionId)
            ->where('step', 'extraction')
            ->whereNull('superseded_at')
            ->sole();
        $pointerDecoded = json_decode((string) $coreAnalysis->result, true, flags: JSON_THROW_ON_ERROR);
        expect($coreAnalysis->document_type)->toBe(AiDocumentType::TechSpec->value)
            ->and($pointerDecoded['schema'] ?? null)->toBe(IntelPointerProjection::SCHEMA)
            ->and(strlen((string) $coreAnalysis->result))->toBeLessThan(1024)
            ->and(DB::table('prc_estimates')->count())->toBe(0);

        // Проверяем intel_document_sections: есть секции tech_spec (1) и specification (2)!
        $activeSynthesis = app(IntelSynthesisRepository::class)->findActiveForVersion($run->documentVersionId);
        expect($activeSynthesis)->not->toBeNull()
            ->and($activeSynthesis['schema_version'])->toBe('document-extraction/1')
            ->and($activeSynthesis['sections'])->toHaveCount(2);

        $specSectionRow = collect($activeSynthesis['sections'])
            ->first(static fn (array $sec): bool => $sec['role'] === SectionRoleCode::Specification);
        expect($specSectionRow)->not->toBeNull()
            ->and($specSectionRow['role']->value)->toBe(2)
            ->and($specSectionRow['section_schema'])->toBe(DocumentExtractionSchemaValidator::SPECIFICATION_SECTION_SCHEMA)
            ->and($specSectionRow['status'])->toBe(SectionStatusCode::Accepted)
            ->and($specSectionRow['claims_count'])->toBe(2);

        // Валидируем сохранённый payload против agelto_document_extraction.v1.schema.json.
        $validator = new DocumentExtractionSchemaValidator;
        $validation = $validator->validateEnvelopeArray($activeSynthesis['payload']);
        expect($validation->valid)->toBeTrue()
            ->and($validation->errors)->toBe([]);

        // Проверяем S05-поля секции specification: заголовок, узел, марка, альтернатива, комплект, изоляция сноски с листа 3!
        $payloadSpecSection = collect($activeSynthesis['payload']['sections'])
            ->first(static fn (array $sec): bool => ($sec['role'] ?? null) === 'specification');
        $kitItem = collect($payloadSpecSection['payload']['items'])->firstWhere('id', 'c1');
        $sensorItem = collect($payloadSpecSection['payload']['items'])->firstWhere('id', 'c3');

        expect($kitItem)->not->toBeNull()
            ->and($kitItem['node_ref'])->toBe('НС-1')
            ->and($kitItem['brand_as_written'])->toBe('Grundfos CR 32-4')
            ->and($kitItem['alternatives_allowed'])->toBeTrue()
            ->and($kitItem['kit_composition'])->toBe(['ns1_sensor'])
            ->and($kitItem['heading_path'])->toContain('Спецификация оборудования НС-1')
            ->and($kitItem['parameters'])->toHaveCount(1)
            ->and($kitItem['parameters'][0]['operator'])->toBe('gte')
            ->and($kitItem['parameters'][0]['value'])->toBe('40');

        // S05 негатив: сноска с 3-й страницы («марка строго без аналогов») НЕ попала в applicable_footnotes позиции на 2-й странице!
        $footnoteFragmentIds = array_map(static fn (array $f): string => $f['fragment_id'], $kitItem['applicable_footnotes']);
        expect($footnoteFragmentIds)->toContain('p2-5')
            ->and($footnoteFragmentIds)->not->toContain('p3-2')
            ->and(json_encode($activeSynthesis['payload'], JSON_UNESCAPED_UNICODE))->not->toContain('+7 (916) 555-44-33');

        expect($sensorItem)->not->toBeNull()
            ->and($sensorItem['parent_item_ref'])->toBe('ns1_kit')
            ->and($sensorItem['quantity'])->toBe('3')
            ->and($sensorItem['unit_raw'])->toBe('шт');

        // Конкурентность / идемпотентность: повторный upsertCandidate той же секции specification
        // не создаёт дубля по UNIQUE(epoch_month, synthesis_id, section_role_id, section_schema, span_hash).
        $syntheses = app(IntelSynthesisRepository::class);
        $envelope = DocumentExtractionEnvelope::fromArray($activeSynthesis['payload']);
        $freshRunId = LedgerFixtures::uuid();
        $firstCandidate = $syntheses->upsertCandidate(
            epochMonth: $activeSynthesis['epoch_month'],
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $ctx['procurement']->id,
            procurementId: $ctx['procurement']->id,
            lotId: null,
            documentId: $ctx['document']->id,
            documentVersionId: $run->documentVersionId,
            contentSha256: $run->representationHash,
            analysisRunId: $freshRunId,
            recipeHash: $run->recipe->hash,
            envelope: $envelope,
            piiState: PiiStateCode::Redacted,
            redactorVersion: 1,
            step: AnalysisStep::Extraction,
        );
        $secondCandidate = $syntheses->upsertCandidate(
            epochMonth: $activeSynthesis['epoch_month'],
            subjectKind: SubjectKindCode::Procurement,
            subjectId: $ctx['procurement']->id,
            procurementId: $ctx['procurement']->id,
            lotId: null,
            documentId: $ctx['document']->id,
            documentVersionId: $run->documentVersionId,
            contentSha256: $run->representationHash,
            analysisRunId: $freshRunId,
            recipeHash: $run->recipe->hash,
            envelope: $envelope,
            piiState: PiiStateCode::Redacted,
            redactorVersion: 1,
            step: AnalysisStep::Extraction,
        );

        expect($secondCandidate['synthesis_id']->value)->toBe($firstCandidate['synthesis_id']->value);
        $specRowsForCandidate = DB::connection('intel')->table('intel_document_sections')
            ->where('epoch_month', $activeSynthesis['epoch_month'])
            ->where('synthesis_id', $firstCandidate['synthesis_id']->value)
            ->where('section_role_id', SectionRoleCode::Specification->value)
            ->count();
        expect($specRowsForCandidate)->toBe(1);
    } finally {
        $server->stop();
    }
});

test('AC-1 негатив: секция specification без evidence span, с невалидной единицей или с сечением кабеля 3×2,5 отклоняется без публикации', function (): void {
    $validator = new DocumentExtractionSchemaValidator;

    $validSection = [
        'role' => 'specification',
        'fragment_span' => [
            'representation_id' => 10,
            'fragment_ids' => ['p2-3'],
            'fragment_count' => 1,
            'first_fragment_id' => 'p2-3',
            'last_fragment_id' => 'p2-3',
        ],
        'schema' => 'specification/1',
        'status' => 'accepted',
        'null_reason' => null,
        'prompt_version' => 'extraction:tech_spec_proposal_v2@2',
        'claims_count' => 1,
        'issues_count' => 0,
        'payload' => [
            'schema' => 'specification/1',
            'items' => [
                [
                    'id' => 'c1',
                    'item_ref' => 'pump_1',
                    'parent_item_ref' => null,
                    'name' => 'Насос центробежный',
                    'quantity' => '2',
                    'unit_raw' => 'шт',
                    'role' => 'required',
                    'actor' => 'contractor',
                    'provenance_tier' => 'text',
                    'null_reason' => null,
                    'evidence' => [
                        [
                            'fragment_id' => 'p2-3',
                            'quote' => 'Подрядчик поставляет 2 шт. насосов.',
                            'locator' => [
                                'document_version_id' => 5,
                                'representation_id' => 10,
                                'navigation_type' => 'original_page',
                                'page' => 2,
                                'block_index' => 2,
                                'char_start' => 10,
                                'char_end' => 45,
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    expect($validator->validateSpecificationSection($validSection)->valid)->toBeTrue();

    // 1. Отсутствует fragment_span (пустой объект) -> отказ валидатора схемы.
    $noSpan = $validSection;
    $noSpan['fragment_span'] = [];
    $noSpanResult = $validator->validateSpecificationSection($noSpan);
    expect($noSpanResult->valid)->toBeFalse()
        ->and($noSpanResult->schemaValid)->toBeFalse()
        ->and($noSpanResult->hasError(ProposalErrorCode::SchemaInvalid))->toBeTrue();

    // 2. Позиция без evidence -> отказ валидатора схемы.
    $noEvidence = $validSection;
    $noEvidence['payload']['items'][0]['evidence'] = [];
    $noEvidenceResult = $validator->validateSpecificationSection($noEvidence);
    expect($noEvidenceResult->valid)->toBeFalse()
        ->and($noEvidenceResult->schemaValid)->toBeFalse();

    // 3. Невалидная / нераспознаваемая единица измерения -> отказ без публикации.
    $invalidUnit = $validSection;
    $invalidUnit['payload']['items'][0]['unit_raw'] = 'чудо_ед';
    $invalidUnitResult = $validator->validateSpecificationSection($invalidUnit);
    expect($invalidUnitResult->valid)->toBeFalse()
        ->and($invalidUnitResult->hasError(ProposalErrorCode::UnsupportedValue))->toBeTrue();

    // 4. S05 негатив: «3×2,5» в сечении кабеля НЕ даёт количества!
    $cableTuple = $validSection;
    $cableTuple['payload']['items'][0]['name'] = 'Кабель ВВГнг 3×2,5';
    $cableTuple['payload']['items'][0]['quantity'] = '3';
    $cableTuple['payload']['items'][0]['unit_raw'] = 'м';
    $cableTuple['payload']['items'][0]['evidence'][0]['quote'] = 'Кабель ВВГнг 3×2,5 мм² для освещения.';
    $cableResult = $validator->validateSpecificationSection($cableTuple);
    expect($cableResult->valid)->toBeFalse()
        ->and($cableResult->hasError(ProposalErrorCode::UnsupportedValue))->toBeTrue();

    // 5. E2E негатив в TechSpecExtractionHandler: невалидная единица в спецификации
    // блокирует публикацию (0 записей в intel_document_syntheses и intel_document_sections)!
    $server = new WireFixture;
    try {
        $text = "[page:1]\nСпецификация оборудования\n1 | Насос | 2 | абракадабра | Подрядчик поставляет 2 абракадабра насосов.\n";
        $ctx = specAdmissionBootstrapRun($text, 1);
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        specAdmissionRegisterLlm($server, $ctx['llm'], $ctx['period']);

        $extractionWork = specAdmissionRunScreening($ctx['screeningWork'], $run, $server);
        $badUnitProposal = CanonicalJson::encode([
            'schema' => 'tech-spec-proposal/2',
            'claims' => [
                [
                    'id' => 'c1',
                    'value_kind' => 'quantity',
                    'item' => 'pump_1',
                    'name' => 'насос',
                    'role' => 'required',
                    'actor' => 'contractor',
                    'provenance_tier' => 'text',
                    'null_reason' => null,
                    'quantity' => '2',
                    'unit_raw' => 'абракадабра',
                    'evidence' => [
                        [
                            'fragment_id' => 'p1-2',
                            'quote' => 'Подрядчик поставляет 2 абракадабра насосов.',
                        ],
                    ],
                ],
            ],
            'tags' => [
                ['axis' => 'document_kind', 'label' => 'specification', 'claim_ids' => ['c1']],
            ],
            'review' => [],
            'issues' => [],
        ]);

        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        // Попытка 0 -> reaskOrdinal=1 (ничего не пишется в intel)
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            specAdmissionGeminiEnvelope($badUnitProposal),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $lease0 = FinalizeFixtures::running($extractionWork);
        $outcome0 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease0));
        expect($outcome0)->toBeInstanceOf(StagePartial::class)
            ->and($outcome0->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($outcome0->checkpoint->intelSynthesisId)->toBeNull()
            ->and($outcome0->checkpoint->reaskOrdinal)->toBe(1);
        app(WorkFinalizer::class)->finish($lease0, $outcome0);

        // Попытка 1 -> blockedReason=AiResponseInvalid, далее StageBlocked, 0 строк в intel!
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            specAdmissionGeminiEnvelope($badUnitProposal),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $lease1 = FinalizeFixtures::rerun($extractionWork);
        $outcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1));
        expect($outcome1)->toBeInstanceOf(StagePartial::class)
            ->and($outcome1->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($outcome1->checkpoint->blockedReason)->toBe(BlockedReason::AiResponseInvalid);
        app(WorkFinalizer::class)->finish($lease1, $outcome1);

        $lease2 = FinalizeFixtures::rerun($extractionWork);
        $outcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease2));
        expect($outcome2)->toBeInstanceOf(StageBlocked::class)
            ->and($outcome2->reason)->toBe(BlockedReason::AiResponseInvalid);
        app(WorkFinalizer::class)->finish($lease2, $outcome2);

        expect(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $run->documentVersionId)->count())->toBe(0)
            ->and(DB::connection('intel')->table('intel_document_sections')->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-2: DemandLedgerBuilder принимает specification из intel_document_sections и ВОР/дефектовку без смешивания с деньгами ЛСР, без ложных дублей и с защитой S05', function (): void {
    $analyst = DB::transaction(static function (): User {
        $user = User::factory()->create();
        $user->assignRole(AnalystRole::class);

        return $user;
    });
    actingAs($analyst);

    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-10 12:00:00',
        'currency' => 'RUB',
    ]);

    // 1. Каноническая ЛСР (100000.00 RUB, 4 насоса к поставке).
    $lsrDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ЛСР-01.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $lsrVer = DocumentVersion::factory()->for($lsrDoc)->create();
    $lsrDoc->forceFill(['current_version_id' => $lsrVer->id])->save();
    $lsrEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $lsrVer->id,
        'estimate_number' => '01-01',
        'total_amount' => '100000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::LocalEstimate->value],
    ]);
    $lsrItem = Item::factory()->for($lsrEst)->create([
        'row_index' => 1,
        'code' => 'ФЕР07-01',
        'name' => 'Монтаж насосов',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '4',
        'total_price_curr' => '100000.00',
    ]);
    EstimateResourceModel::factory()->for($lsrItem)->create([
        'resource_type' => ResourceType::Equipment,
        'is_deductible' => false,
        'code' => 'ОБ-01',
        'name' => 'Насос центробежный',
        'unit' => 'шт',
        'unit_base' => 'шт',
        'unit_multiplier' => '1',
        'quantity' => '4',
    ]);

    // 2. ВОР (AiDocumentType::Estimate с type=vor, form_variant=vor_3_01) с ТЕМ ЖЕ номером 01-01 и суммой!
    // S05: «Снять 90 м, заново проложить 80 м» -> две независимые строки работ/демонтажа, НИКОГДА 170 м и НИКОГДА дубль ЛСР!
    $vorDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'ВОР-01-01.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $vorVer = DocumentVersion::factory()->for($vorDoc)->create();
    $vorDoc->forceFill(['current_version_id' => $vorVer->id])->save();
    $vorEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $vorVer->id,
        'estimate_number' => '01-01',
        'total_amount' => '100000.00',
        'currency' => 'RUB',
        'rows_extracted' => 2,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => [
            'type' => EstimateType::BillOfQuantities->value,
            'form_variant' => EstimateFormVariant::Vor301->value,
        ],
    ]);
    Item::factory()->for($vorEst)->create([
        'row_index' => 1,
        'source_position_number' => '1',
        'code' => 'ВОР-1',
        'name' => 'Снять трубу стальную ДУ100',
        'unit' => 'м',
        'unit_base' => 'м',
        'unit_multiplier' => '1',
        'quantity' => '90',
        'total_price_curr' => '50000.00',
        'attributes' => ['zone' => 'Этаж 1', 'preceding_operation' => 'отключение'],
    ]);
    Item::factory()->for($vorEst)->create([
        'row_index' => 2,
        'source_position_number' => '2',
        'code' => 'ВОР-2',
        'name' => 'Заново проложить трубу стальную ДУ100',
        'unit' => 'м',
        'unit_base' => 'м',
        'unit_multiplier' => '1',
        'quantity' => '80',
        'total_price_curr' => '50000.00',
        'attributes' => ['zone' => 'Этаж 1'],
    ]);

    // 3. Дефектная ведомость (type=defect_list) с отрицательным знаком БЕЗ слова «демонтаж» -> НЕ демонтаж (S05)!
    $defDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Дефектовка-01.xlsx',
        'extension' => 'xlsx',
        'status' => DocumentStatus::Prepared,
    ]);
    $defVer = DocumentVersion::factory()->for($defDoc)->create();
    $defDoc->forceFill(['current_version_id' => $defVer->id])->save();
    $defEst = Estimate::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'document_version_id' => $defVer->id,
        'estimate_number' => 'ДЕФ-01',
        'total_amount' => '75000.00',
        'currency' => 'RUB',
        'rows_extracted' => 1,
        'validation_status' => EstimateValidationStatus::Valid->value,
        'passport' => ['type' => EstimateType::DefectList->value],
    ]);
    Item::factory()->for($defEst)->create([
        'row_index' => 1,
        'source_position_number' => '1',
        'code' => 'ДЕФ-1',
        'name' => 'Участок трубопровода с коррозией (отрицательная поправка)',
        'unit' => 'м',
        'unit_base' => 'м',
        'unit_multiplier' => '1',
        'quantity' => '-45',
        'attributes' => ['defect_basis' => 'Акт осмотра №5'],
    ]);

    // 4. Активный синтез ТЗ в agelto_intel с секцией specification (section_role_id=2).
    $specDoc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Секретное-ТЗ-Спецификация.pdf',
        'extension' => 'pdf',
        'status' => DocumentStatus::Prepared,
    ]);
    $specVer = DocumentVersion::factory()->for($specDoc)->create();
    $specDoc->forceFill(['current_version_id' => $specVer->id])->save();

    $specText = specAdmissionDocumentText();
    $manifest = FragmentManifest::build(
        subject: SubjectRef::procurement($procurement->id),
        documentVersionId: $specVer->id,
        representationId: 7001,
        text: $specText,
        expectedContentHash: hash('sha256', $specText),
        coverageManifest: [
            'unit' => 'page',
            'source_units' => 3,
            'complete' => true,
            'pages' => [
                ['page' => 1, 'status' => 'native_text'],
                ['page' => 2, 'status' => 'native_text'],
                ['page' => 3, 'status' => 'native_text'],
            ],
        ],
    );
    $validated = (new TechSpecProposalValidator)->validate(specAdmissionValidProposalJson(), $manifest);
    expect($validated->valid)->toBeTrue();
    $review = (new TechSpecReviewBuilder)->build($validated, $manifest);
    $specSection = (new SpecificationSectionExtractor)->extract($validated, $review, $manifest, 'extraction:tech_spec_proposal_v2@2');
    expect($specSection)->not->toBeNull();

    $envelope = new DocumentExtractionEnvelope(
        sections: [$specSection],
        coverage: $manifest->coverage->toArray(),
        sourceObservedAt: '2026-12-10T12:00:00Z',
    );
    $syntheses = app(IntelSynthesisRepository::class);
    $runId = LedgerFixtures::uuid();
    $syntheses->upsertCandidate(
        epochMonth: '2026-12-01',
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $procurement->id,
        procurementId: $procurement->id,
        lotId: null,
        documentId: $specDoc->id,
        documentVersionId: $specVer->id,
        contentSha256: ContentHash::of($specText),
        analysisRunId: $runId,
        recipeHash: ContentHash::of('spec-recipe'),
        envelope: $envelope,
        piiState: PiiStateCode::Redacted,
        redactorVersion: 1,
    );
    $syntheses->activateSynthesis('2026-12-01', $specVer->id, $runId);

    // Запускаем DemandLedgerBuilder дважды -> проверяем детерминизм, изоляцию денег и идемпотентность.
    $builder = app(DemandLedgerBuilder::class);
    $exporter = app(DemandRegistryExporter::class);
    $ledger = $builder->buildForProcurement($procurement->id);
    $secondLedger = $builder->buildForProcurement($procurement->id);

    expect($exporter->exportLedgerToJson($ledger))->toBe($exporter->exportLedgerToJson($secondLedger));

    // Денежный итог ЛСР строго 100000.00 RUB — ВОР (100000), Дефектовка (75000) и Спецификация не примешиваются!
    expect($ledger->lsrMoneyTotalsByCurrency)->toBe(['RUB' => '100000.00'])
        ->and($ledger->summaryLevelTotalsByCurrency)->toBe([])
        ->and($ledger->objectLevelTotalsByCurrency)->toBe([]);

    // ВОР с тем же номером 01-01 НЕ помечен как дубль ЛСР!
    $lsrCluster = $ledger->clusterForEstimate($lsrEst->id);
    $vorCluster = $ledger->clusterForEstimate($vorEst->id);
    $defCluster = $ledger->clusterForEstimate($defEst->id);

    expect($lsrCluster)->not->toBeNull()
        ->and($lsrCluster->memberEstimateIds)->toBe([$lsrEst->id])
        ->and($vorCluster)->not->toBeNull()
        ->and($vorCluster->estimateLevel)->toBe(EstimateLevel::Vor)
        ->and($vorCluster->status)->toBe(DuplicateClusterStatus::Canonical)
        ->and($vorCluster->duplicateEstimateIds)->toBe([])
        ->and($defCluster)->not->toBeNull()
        ->and($defCluster->estimateLevel)->toBe(EstimateLevel::DefectList)
        ->and($defCluster->status)->toBe(DuplicateClusterStatus::Canonical);

    // Проверяем строки ВОР: 2 независимые операции (90 м демонтажа + 80 м прокладки, НИКОГДА 170 м поставки!).
    $vorLines = array_values(array_filter(
        $ledger->lines,
        static fn ($l): bool => $l->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_VOR_ITEM,
    ));
    expect($vorLines)->toHaveCount(2);
    $demolitionLine = collect($vorLines)->firstWhere('sourcePositionNumber', '1');
    $installLine = collect($vorLines)->firstWhere('sourcePositionNumber', '2');

    expect($demolitionLine->demandKind)->toBe(DemandKind::WorkOnly)
        ->and($demolitionLine->demandSubkind)->toBe(DemandSubkind::Demolition)
        ->and($demolitionLine->quantity->valueSi)->toBe('90')
        ->and($demolitionLine->includedInMoneyTotals)->toBeFalse()
        ->and($demolitionLine->includedInSupplyTotals)->toBeFalse()
        ->and($demolitionLine->unitPriceCurr)->toBeNull()
        ->and($demolitionLine->totalPriceCurr)->toBeNull()
        ->and($demolitionLine->evidenceRefs)->toContain('zone:Этаж 1')
        ->and($installLine->demandKind)->toBe(DemandKind::WorkOnly)
        ->and($installLine->demandSubkind)->toBe(DemandSubkind::WorkSection)
        ->and($installLine->quantity->valueSi)->toBe('80')
        ->and($installLine->includedInMoneyTotals)->toBeFalse()
        ->and($installLine->includedInSupplyTotals)->toBeFalse();

    // В итогах поставки НЕТ 170 м трубы и НЕТ 90/80 м ВОР — только 4 насоса из канонической ЛСР!
    expect($ledger->supplyQuantityTotalsByDimension)->toHaveKeys(['count:pcs'])
        ->and($ledger->supplyQuantityTotalsByDimension)->not->toHaveKey('length:m')
        ->and($ledger->supplyQuantityTotalsByDimension['count:pcs']->totalValueSi)->toBe('4');

    // Проверяем Дефектовку: отрицательный знак сам по себе НЕ классифицируется как Demolition -> NeedsClarification!
    $defLines = array_values(array_filter(
        $ledger->lines,
        static fn ($l): bool => $l->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_DEFECT_LIST_ITEM,
    ));
    expect($defLines)->toHaveCount(1)
        ->and($defLines[0]->demandSubkind)->not->toBe(DemandSubkind::Demolition)
        ->and($defLines[0]->bucket)->toBe(DemandSheetBucket::NeedsClarification)
        ->and($defLines[0]->clarificationReason)->toBe('negative_quantity')
        ->and($defLines[0]->includedInMoneyTotals)->toBeFalse()
        ->and($defLines[0]->includedInSupplyTotals)->toBeFalse()
        ->and($defLines[0]->evidenceRefs)->toContain('defect_basis:Акт осмотра №5');

    // Проверяем строки секции specification из agelto_intel!
    $specLines = array_values(array_filter(
        $ledger->lines,
        static fn ($l): bool => $l->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_SPECIFICATION,
    ));
    expect($specLines)->toHaveCount(2);
    $specKit = collect($specLines)->firstWhere('name', 'насосный комплект');
    $specSensor = collect($specLines)->firstWhere('name', 'датчик давления');

    expect($specKit)->not->toBeNull()
        ->and($specKit->estimateId)->toBe(0)
        ->and($specKit->documentId)->toBe($specDoc->id)
        ->and($specKit->documentVersionId)->toBe($specVer->id)
        ->and($specKit->documentTitle)->toBe('Секретное-ТЗ-Спецификация.pdf')
        ->and($specKit->code)->toBe('Grundfos CR 32-4')
        ->and($specKit->workTypeTitle)->toBe('НС-1')
        ->and($specKit->demandKind)->toBe(DemandKind::Supply)
        ->and($specKit->demandSubkind)->toBe(DemandSubkind::SupplyEquipment)
        ->and($specKit->bucket)->toBe(DemandSheetBucket::Confirmed)
        ->and($specKit->quantity->canonicalUnitCode)->toBe('839')
        ->and($specKit->quantity->valueSi)->toBe('2')
        ->and($specKit->includedInMoneyTotals)->toBeFalse()
        ->and($specKit->evidenceRefs)->toContain('alternatives_allowed:true')
        ->and($specSensor)->not->toBeNull()
        ->and($specSensor->quantity->canonicalUnitCode)->toBe('796')
        ->and($specSensor->quantity->valueSi)->toBe('3')
        ->and($specSensor->evidenceRefs)->toContain('parent_item:ns1_kit')
        ->and($specSensor->includedInMoneyTotals)->toBeFalse();

    // Проверка границ AzGuard (I9): без DocumentPermission::View (даже с ViewAny)
    // скрытый документ спецификации не раскрывает ни строки, ни заголовок, а сметы скрывают document_title.
    $viewAnyUser = DB::transaction(fn (): User => User::factory()->create());
    DB::transaction(function () use ($viewAnyUser): void {
        $this->actingAsWithPermissions($viewAnyUser, [
            ProcurementPermission::ViewAny,
            ProcurementPermission::View,
            EstimatePermission::ViewAny,
            EstimatePermission::View,
            DocumentPermission::ViewAny,
        ]);
    });
    $restrictedLedger = $builder->buildForProcurement($procurement->id);
    $restrictedSpecLines = array_values(array_filter(
        $restrictedLedger->lines,
        static fn ($l): bool => $l->sourceOrigin === DemandLedgerBuilder::SOURCE_ORIGIN_SPECIFICATION,
    ));
    expect($restrictedSpecLines)->toHaveCount(0);
    foreach ($restrictedLedger->lines as $line) {
        expect($line->documentTitle)->toBeNull();
    }

    // При экспорте ведомости с allowDocumentTitles=false строки specification сохраняются, но document_title=null.
    $maskedJson = $exporter->exportLedgerToJson($ledger, allowDocumentTitles: false);
    expect($maskedJson)->not->toContain('Секретное-ТЗ-Спецификация.pdf');
    $maskedDecoded = json_decode($maskedJson, true, flags: JSON_THROW_ON_ERROR);
    expect($maskedDecoded['sheets']['confirmed'])->toHaveCount(2);
    foreach ($maskedDecoded['sheets']['confirmed'] as $row) {
        expect($row['document_title'])->toBeNull();
    }
});

test('AC-3: PromptSeeder идемпотентен после обновления промпта v2 и ai:prompts:sync --check возвращает 0', function (): void {
    IsolatedPromptCanon::install();

    app(PromptSeeder::class)->run();
    app(PromptSeeder::class)->run();

    $this->artisan('ai:prompts:sync', ['--check' => true])->assertExitCode(0);
});
