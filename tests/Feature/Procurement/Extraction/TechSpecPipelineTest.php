<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\GenerationRequest;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimatePromptPack;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecLlmPurpose;
use App\Enums\Procurement\Analyzers\TechSpec\TechSpecPromptStep;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Repositories\Procurement\Ai\Execution\ExtractionQueueGroup;
use App\Repositories\Procurement\Ai\ScreeningFinalizer;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecEligibilityPolicy;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecExtractionHandler;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\ControLlm\Rules\AgeltoPurposeAliasResolver;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\Generation\GeminiAssetPreparation;
use App\Services\Procurement\Extraction\Orchestration\Generation\GeminiInteractions;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationAttachments;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPlanBuilder;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPricing;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationPrompt;
use App\Services\Procurement\Extraction\Orchestration\Generation\GenerationSourceFiles;
use App\Services\Procurement\Extraction\Pipeline\DiscoveryStep;
use App\Services\Procurement\Extraction\Provider\AnalysisAssetRecovery;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\PurposeAliasContext;
use ControLlm\Errors\UnsupportedConsumer;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\PromptSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\LaravelData\Data;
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

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

pest()->group('structured-extraction-contract', 'analysis-execution');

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

function registerRealAnalysisStages(): void
{
    $registry = new StageRegistry;
    app()->instance(StageRegistry::class, $registry);
    (new AnalysisRuntime)->register($registry);
    $sync = app(ProcessAuthoritySync::class);
    foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
        $sync->registerHandler($stage, AnalysisRuntime::versionFor($stage));
    }
}

function techSpecSampleText(): string
{
    return "[page:1]\n"
        ."Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч.\n"
        ."Контактное лицо: Иванов Иван Иванович, тел. +7 (999) 123-45-67, email: test@example.ru.\n";
}

function techSpecValidProposalJson(): string
{
    return CanonicalJson::encode([
        'schema' => 'tech-spec-proposal/2',
        'claims' => [
            [
                'id' => 'c1',
                'value_kind' => 'quantity',
                'item' => 'n1',
                'name' => 'насос',
                'role' => 'required',
                'actor' => 'contractor',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => '4',
                'unit_raw' => 'шт',
                'evidence' => [
                    [
                        'fragment_id' => 'p1-1',
                        'quote' => 'Подрядчик поставляет для НС-1 4 насоса. Подача каждого не менее 40 м³/ч. Контактное лицо: Иванов Иван Иванович, тел. +7 (999) 123-45-67, email: test@example.ru.',
                    ],
                ],
            ],
            [
                'id' => 'c2',
                'value_kind' => 'numeric_range',
                'item' => 'n1',
                'parameter' => 'flow_rate_per_unit',
                'operator' => 'gte',
                'value' => '40',
                'unit_raw' => 'м3/ч',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    [
                        'fragment_id' => 'p1-1',
                        'quote' => 'Подача каждого не менее 40 м³/ч.',
                    ],
                ],
            ],
        ],
        'tags' => [
            [
                'axis' => 'equipment',
                'label' => 'насосное оборудование',
                'claim_ids' => ['c1'],
            ],
        ],
        'review' => [
            [
                'text' => 'Подрядчик поставляет 4 насоса с подачей каждого не менее 40 м3/ч.',
                'claim_ids' => ['c1', 'c2'],
            ],
        ],
        'issues' => [],
    ]);
}

function techSpecScreeningOutput(array $overrides = []): ScreeningOutputV2
{
    return ScreeningOutputV2::from(array_replace_recursive([
        'document_type' => 'tech_spec',
        'confidence' => 0.96,
        'summary' => 'Техническое задание на поставку насосного оборудования',
        'tags' => ['тз', 'насосы'],
        'classification_note' => 'Чистое техническое задание',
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
    ], $overrides));
}

/**
 * @return array{
 *     run: AnalysisRunSnapshot,
 *     procurement: Procurement,
 *     document: Document,
 *     screeningWork: WorkId,
 *     period: string,
 *     llm: PinnedLlmContext
 * }
 */
function bootstrapTechSpecRun(
    ?string $text = null,
    RepresentationKind $kind = RepresentationKind::Text,
    bool $includeTechSpecInRecipe = true,
    ?PinnedLlmContext $llmContext = null,
    ?int $overrideSizeBytes = null,
): array {
    PermitFixtures::clean();
    app()->instance(StageRegistry::class, new StageRegistry);
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    registerRealAnalysisStages();

    $llm = $llmContext ?? new PinnedLlmContext(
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
        includeTechSpec: $includeTechSpecInRecipe,
    );

    $procurement = Procurement::factory()->create([
        'published_at' => '2026-12-10 12:00:00',
    ]);
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
    ]);
    $domain = DocumentStorageFixtures::domain(capacity: 2_000_000);
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('immutable tech spec source pdf bytes', $domain),
    );

    $body = $text ?? techSpecSampleText();
    $upload = DocumentStorageFixtures::upload($body, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        1,
        [new DocumentRange(0, 1)],
        [],
        [new PreparePage(1, PageTextStatus::NativeText)],
        'complete',
    );
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $coverage, $kind): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $upload,
            $recipe->preparationHash,
            $kind,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            [],
        );
    });

    if ($overrideSizeBytes !== null) {
        DB::table('prc_document_representations')->where('id', $repId)->update(['size_bytes' => $overrideSizeBytes]);
    }

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $upload->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'tech_spec_pilot',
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
    ];
}

function registerFakeLlmTarget(WireFixture $server, PinnedLlmContext $llm, string $period): void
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

function geminiEnvelope(string $modelJson, string $finishReason = 'STOP'): string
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

function commitScreeningAndAdvance(WorkId $screeningWork, AnalysisRunSnapshot $run, WireFixture $server, ScreeningOutputV2 $screening): ?WorkId
{
    $server->respond(
        '/v1beta/models/'.$run->recipe->llm->model.':generateContent',
        geminiEnvelope(CanonicalJson::encode($screening->toArray())),
        headers: ['Content-Type' => 'application/json'],
        method: 'POST',
    );
    $screeningInput = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    // Тик 1: preparation source (для estimate-positions/3) или сразу LLM-вызов скрининга.
    $maxSteps = 4;
    for ($step = 0; $step < $maxSteps; $step++) {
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
        ->first();

    return $extractionRow === null ? null : new WorkId(new ProcessUuid((string) $extractionRow->id));
}

test('AC-1: TechSpecAnalyzer реализует SupportsAnalysisPipeline, сохраняет v1 промпт и изолирует $recipe->hash смет (Вариант A)', function (): void {
    IsolatedPromptCanon::install();
    app(PromptSeeder::class)->run();

    $registry = app(DocumentAnalyzerRegistry::class);
    $analyzer = $registry->for(AiDocumentType::TechSpec);

    expect($analyzer)->toBeInstanceOf(TechSpecAnalyzer::class)
        ->and($analyzer)->toBeInstanceOf(SupportsAnalysisPipeline::class)
        ->and($analyzer->usesWindowPlan())->toBeFalse()
        ->and($analyzer->hasExtraction())->toBeFalse()
        ->and($registry->pipeline(AiDocumentType::TechSpec))->toBeNull()
        ->and($registry->registeredPipeline(AiDocumentType::TechSpec))->toBe($analyzer)
        ->and($analyzer->promptSteps())->toBe([
            TechSpecPromptStep::ExtractionSummary,
            TechSpecPromptStep::ExtractionProposalV2,
        ])
        ->and($analyzer->purposes())->toBe([
            TechSpecLlmPurpose::ExtractTechSpecSummary,
            TechSpecLlmPurpose::ExtractTechSpecProposal,
        ])
        ->and(fn () => $analyzer->dispatchExtraction(42))->toThrow(UnsupportedConsumer::class);

    // Wire-схема TechSpec проходит ProviderSchemaCompiler без ошибок.
    $tasks = $analyzer->tasks(static fn (string $step): PromptSnapshot => new PromptSnapshot("Prompt {$step}", 1));
    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->purpose)->toBe(TaskPurpose::ExtractTechSpecProposal);
    $compiled = (new ProviderSchemaCompiler)->compile($tasks[0]->schema);
    expect($compiled->canonicalHash)->toBe($tasks[0]->schema->hash);

    // Вариант A (S01 §3): переключение AI_TECH_SPEC_EXTRACTION_ENABLED=true НЕ меняет $recipe->hash смет.
    $legacy = AiFixtures::recipe();
    $factory = app(AnalysisRecipeFactory::class);

    config()->set('ai.tech_spec_extraction_enabled', false);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $estimateRecipeOff = $factory->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);

    config()->set('ai.tech_spec_extraction_enabled', true);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $estimateRecipeOn = $factory->make($legacy->preparationHash, $legacy->llm, $legacy->coverage);

    expect($estimateRecipeOn->hash)->toEqual($estimateRecipeOff->hash)
        ->and($estimateRecipeOn->json)->toBe($estimateRecipeOff->json);

    // Пилотный рецепт с includeTechSpec=true содержит ExtractTechSpecProposal.
    $pilotRecipe = $factory->make($legacy->preparationHash, $legacy->llm, $legacy->coverage, includeTechSpec: true);
    expect($pilotRecipe->tasks->task(TaskPurpose::ExtractTechSpecProposal)->prompt->content)
        ->toContain('tech-spec-proposal/2');
});

test('AC-1: полная матрица допуска (9 условий) даёт идентичный вердикт в ScreeningHandler и ScreeningFinalizer и сохраняет BlobRetentionPolicy', function (): void {
    $ctx = bootstrapTechSpecRun();
    $run = $ctx['run'];
    $procurement = $ctx['procurement'];
    $document = $ctx['document'];
    $handler = app(ScreeningHandler::class);
    $finalizer = app(ScreeningFinalizer::class);

    $assertSameVerdict = function (
        ScreeningOutputV2 $screening,
        ScreeningDisposition $expectedDisposition,
        ScreeningDecisionReason $expectedReason,
        ?string $expectedCode = null,
        ?bool $routeOverride = null,
    ) use ($handler, $finalizer, $run): void {
        $h = $handler->evaluateDecision($run, $screening, $routeOverride);
        $f = $finalizer->evaluateDecision($run, $screening, $routeOverride);

        expect($h['decision'])->toEqual($f['decision'])
            ->and($h['reason_code'])->toBe($f['reason_code'])
            ->and($h['note_suffix'])->toBe($f['note_suffix'])
            ->and($h['decision']->disposition)->toBe($expectedDisposition)
            ->and($h['decision']->reason)->toBe($expectedReason)
            ->and($h['reason_code'])->toBe($expectedCode);
    };

    // 1. flag=false -> Retain(KnownTypeNoAnalyzer)
    config()->set('ai.tech_spec_extraction_enabled', false);
    config()->set('ai.tech_spec.pilot_procurement_ids', [$procurement->id]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $assertSameVerdict(techSpecScreeningOutput(), ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, TechSpecEligibilityPolicy::REASON_FLAG_DISABLED);

    // 2. flag=true, вне пилотного allowlist -> Retain(KnownTypeNoAnalyzer)
    config()->set('ai.tech_spec_extraction_enabled', true);
    config()->set('ai.tech_spec.pilot_procurement_ids', [999_999_991]);
    config()->set('ai.tech_spec.pilot_document_ids', []);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $assertSameVerdict(techSpecScreeningOutput(), ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, TechSpecEligibilityPolicy::REASON_OUTSIDE_PILOT);

    // 3. unknown -> Ignore(UnknownType)
    $assertSameVerdict(
        techSpecScreeningOutput(['document_type' => 'unknown', 'is_estimate_candidate' => false]),
        ScreeningDisposition::Ignore,
        ScreeningDecisionReason::UnknownType,
    );

    // 4. is_estimate_candidate=true -> Review (никогда в TechSpec!)
    config()->set('ai.tech_spec.pilot_procurement_ids', [$procurement->id]);
    $assertSameVerdict(
        techSpecScreeningOutput(['is_estimate_candidate' => true]),
        ScreeningDisposition::Review,
        ScreeningDecisionReason::BorderlineConfidence,
    );

    // 5. estimate_cardinality != 'none' -> Review (никогда в TechSpec!)
    $assertSameVerdict(
        techSpecScreeningOutput(['estimate_cardinality' => 'single']),
        ScreeningDisposition::Review,
        ScreeningDecisionReason::BorderlineConfidence,
    );

    // 6. borderline confidence -> Review
    $assertSameVerdict(
        techSpecScreeningOutput(['confidence' => 0.55]),
        ScreeningDisposition::Review,
        ScreeningDecisionReason::BorderlineConfidence,
    );

    // 7. нет маршрута -> Retain(KnownTypeNoAnalyzer) (0 LLM вызовов)
    $assertSameVerdict(
        techSpecScreeningOutput(),
        ScreeningDisposition::Retain,
        ScreeningDecisionReason::KnownTypeNoAnalyzer,
        TechSpecEligibilityPolicy::REASON_NO_ROUTE,
        routeOverride: false,
    );

    // 8. только text_grid -> Retain(KnownTypeNoAnalyzer)
    $gridCtx = bootstrapTechSpecRun(kind: RepresentationKind::TextGrid);
    config()->set('ai.tech_spec_extraction_enabled', true);
    config()->set('ai.tech_spec.pilot_procurement_ids', [$gridCtx['procurement']->id]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $hGrid = app(ScreeningHandler::class)->evaluateDecision($gridCtx['run'], techSpecScreeningOutput());
    $fGrid = app(ScreeningFinalizer::class)->evaluateDecision($gridCtx['run'], techSpecScreeningOutput());
    expect($hGrid['decision'])->toEqual($fGrid['decision'])
        ->and($hGrid['decision']->disposition)->toBe(ScreeningDisposition::Retain)
        ->and($hGrid['decision']->reason)->toBe(ScreeningDecisionReason::KnownTypeNoAnalyzer)
        ->and($hGrid['reason_code'])->toBe(TechSpecEligibilityPolicy::REASON_GRID_ONLY);

    // 9. текст > max_text_bytes -> Retain(KnownTypeNoAnalyzer)
    $ctx = bootstrapTechSpecRun();
    $run = $ctx['run'];
    $procurement = $ctx['procurement'];
    $document = $ctx['document'];
    $handler = app(ScreeningHandler::class);
    $finalizer = app(ScreeningFinalizer::class);
    config()->set('ai.tech_spec_extraction_enabled', true);
    config()->set('ai.tech_spec.pilot_procurement_ids', [$procurement->id]);
    config()->set('ai.tech_spec.max_text_bytes', 16);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $hLarge = $handler->evaluateDecision($run, techSpecScreeningOutput());
    $fLarge = $finalizer->evaluateDecision($run, techSpecScreeningOutput());
    expect($hLarge['decision'])->toEqual($fLarge['decision'])
        ->and($hLarge['decision']->disposition)->toBe(ScreeningDisposition::Retain)
        ->and($hLarge['decision']->reason)->toBe(ScreeningDecisionReason::KnownTypeNoAnalyzer)
        ->and($hLarge['reason_code'])->toBe(TechSpecEligibilityPolicy::REASON_TEXT_TOO_LARGE);

    // 10. нет обработчика в реестре -> Retain(KnownTypeNoAnalyzer)
    config()->set('ai.tech_spec.max_text_bytes', 262_144);
    config()->set('ai.analyzers', [AiDocumentType::Estimate->value => EstimateAnalyzer::class]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $noPipelineHandler = new ScreeningHandler(
        app(AnalysisRepository::class),
        app(AnalysisGeneration::class),
        app(ScreeningContract::class),
        app(StructuredTaskValidator::class),
        app(ProcessClock::class),
        app(StructuredCallExecutor::class),
        app(AnalysisAssetRecovery::class),
        app(AnalysisSendPolicy::class),
        app(DiscoveryStep::class),
        new ScreeningPolicy(app(DocumentAnalyzerRegistry::class)),
        app(AnalysisRepresentation::class),
    );
    expect($noPipelineHandler->evaluateDecision($run, techSpecScreeningOutput())['reason_code'])
        ->toBe(TechSpecEligibilityPolicy::REASON_NO_PIPELINE);

    // Восстанавливаем реестр: все 9 условий выполнены -> Extract!
    config()->set('ai.analyzers', [
        AiDocumentType::Estimate->value => EstimateAnalyzer::class,
        AiDocumentType::TechSpec->value => TechSpecAnalyzer::class,
    ]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    $freshHandler = app(ScreeningHandler::class);
    $freshFinalizer = app(ScreeningFinalizer::class);
    $hAllowed = $freshHandler->evaluateDecision($run, techSpecScreeningOutput(), true);
    $fAllowed = $freshFinalizer->evaluateDecision($run, techSpecScreeningOutput(), true);
    expect($hAllowed['decision'])->toEqual($fAllowed['decision'])
        ->and($hAllowed['decision']->disposition)->toBe(ScreeningDisposition::Extract)
        ->and($hAllowed['decision']->reason)->toBe(ScreeningDecisionReason::AnalyzerAvailable);

    // Проверяем также допуск по pilot_document_ids (без pilot_procurement_ids).
    config()->set('ai.tech_spec.pilot_procurement_ids', []);
    config()->set('ai.tech_spec.pilot_document_ids', [$document->id]);
    $hDocPilot = $freshHandler->evaluateDecision($run, techSpecScreeningOutput(), true);
    $fDocPilot = $freshFinalizer->evaluateDecision($run, techSpecScreeningOutput(), true);
    expect($hDocPilot['decision'])->toEqual($fDocPilot['decision'])
        ->and($hDocPilot['decision']->disposition)->toBe(ScreeningDisposition::Extract)
        ->and($hDocPilot['decision']->reason)->toBe(ScreeningDecisionReason::AnalyzerAvailable);

    // Проверяем BlobRetentionPolicy::confirmedNonEstimate() на отклонённом ТЗ (outside_pilot) — без правок BlobRetentionPolicy!
    $note = TechSpecEligibilityPolicy::appendNote('Чистое ТЗ', 'tech_spec_ineligible:outside_pilot');
    $source = techSpecScreeningOutput()->toArray();
    $projection = [
        'schema_version' => 2,
        'screening' => [
            'confidence' => 0.96,
            'summary' => 'Техническое задание на поставку насосного оборудования',
            'estimate_cardinality' => 'none',
            'tags' => ['тз', 'насосы'],
            'classification_note' => $note,
            'page_count_estimate' => 1,
        ],
        'decision' => [
            'disposition' => 'retain',
            'reason' => 'known_type_no_analyzer',
            'extraction_dispatched' => false,
        ],
    ];
    $screeningsJson = json_encode([[
        'id' => $run->id->value,
        'current' => true,
        'active' => true,
        'type' => 'tech_spec',
        'disposition' => 'retain',
        'schema' => 2,
        'source' => $source,
        'projection' => $projection,
    ]], JSON_THROW_ON_ERROR);
    expect((new BlobRetentionPolicy(RetentionMode::AfterProcessing))->confirmedNonEstimate('tz.pdf', $screeningsJson))
        ->toBeTrue();
});

test('AC-1/AC-2: ScreeningFinalizer пиннит extraction context из SmartTargetResolver (не оставляет модель скрининга) для !usesWindowPlan()', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        // Создаём каталог LLM через LlmCatalogSeeder с отдельной моделью для extract_tech_spec_proposal (отличной от модели скрининга).
        $this->seed(LlmCatalogSeeder::class);
        $provider = Provider::query()->where('code', 'gemini')->sole();
        DB::table('llm_providers')->where('id', $provider->id)->update(['is_active' => true]);
        $model = LlmModel::query()->where('vendor', 'gemini')->where('is_active', true)->firstOrFail();
        $accountId = (string) Str::uuid();
        $budget = app(FinancialReservationRepository::class);
        $budgetAccountId = 'techspec-pilot:'.$accountId;
        $budget->configureAccount($budgetAccountId, 'USD', 5, null, 'pilot', 'TechSpec pilot test');
        $budget->openPeriod($budgetAccountId, 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '999999');
        DB::table('llm_accounts')->insert([
            'id' => $accountId,
            'provider_id' => $provider->id,
            'execution_via' => 'direct',
            'label' => 'tech-spec-pilot-account',
            'budget_account_id' => $budgetAccountId,
            'billing_mode' => 'subscription_quota',
            'billing_tier' => 'subscription_pro',
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => true,
            'max_concurrency' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('llm_execution_targets')->insert([
            'id' => (string) Str::uuid(),
            'account_id' => $accountId,
            'model_id' => $model->id,
            'remote_model_id' => $model->model_key,
            'quota_group' => $model->vendor,
            'allowed_efforts' => json_encode($model->allowed_efforts, JSON_THROW_ON_ERROR),
            'default_effort' => $model->default_effort,
            'capabilities_override' => '{}',
            'availability' => 'ready',
            'priority' => 10,
            'is_available_remote' => true,
            'locally_enabled' => true,
            'synced_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('llm_routing_policies')->insert([
            'scope_key' => AiDocumentType::TechSpec->value,
            'purpose' => TaskPurpose::ExtractTechSpecProposal->value,
            'complexity_tier' => 'any',
            'priority' => 1,
            'model_id' => $model->id,
            'pinned_account_id' => $accountId,
            'input_mode' => 'windowed_structured',
            'is_active' => true,
        ]);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();

        $requests = app(AnalysisRequestRepository::class);
        $routingInputs = $requests->readDocumentRoutingInputs($run->documentVersionId);
        $pinnedExtraction = $requests->extractionContext($run->id);

        expect($routingInputs)->not->toBeNull()
            ->and($routingInputs['doc_type'])->toBe('tech_spec')
            ->and($routingInputs['requires_raw_pdf_vision'])->toBeFalse()
            ->and($pinnedExtraction)->not->toBeNull()
            ->and($pinnedExtraction->model)->toBe($model->model_key)
            ->and($pinnedExtraction->model)->not->toBe($run->recipe->llm->model)
            ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->value('analysis_track'))->toBe('non_estimate');
    } finally {
        $server->stop();
    }
});

test('AC-2: сквозной цикл Screening -> DocumentExtractionInput -> PublicationInput на fake HTTP пишет document-extraction/1 в agelto_intel + intel-pointer/1 (<1КБ, 0 prc_estimates) и идемпотентен при повторной доставке', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        // Стадия 1: Screening -> DocumentExtractionInput.
        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull()
            ->and(ExecutionFixtures::work($ctx['screeningWork'])->state)->toBe(WorkState::Succeeded->value);

        // Стадия 2: Extraction (DocumentExtractionInput -> DocumentExtractionProgress v6 -> PublicationInput).
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope(techSpecValidProposalJson()),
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

        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Succeeded->value);

        $pubRow = DB::table('prc_process_work')
            ->where('stage', StageCode::Publication->value)
            ->where('analysis_run_id', $run->id->value)
            ->sole();
        $pubWork = new WorkId(new ProcessUuid((string) $pubRow->id));
        $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);

        // Стадия 3: Publication -> agelto_intel active synthesis + intel-pointer/1 (<1КБ, 0 prc_estimates).
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubOutcome = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease));
        expect($pubOutcome)->toBeInstanceOf(StageSucceeded::class);
        $pubCompletion = app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);
        expect($pubCompletion->status)->toBe(CompletionStatus::Applied)
            ->and(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Succeeded->value);

        // Проверяем agelto_intel: ровно 1 активный синтез, ПДн отредактированы, 1 секция tech_spec.
        $intelCount = DB::connection('intel')->table('intel_document_syntheses')
            ->where('document_version_id', $run->documentVersionId)
            ->where('is_active', true)
            ->count();
        $activeSynthesis = app(IntelSynthesisRepository::class)->findActiveForVersion($run->documentVersionId);
        expect($intelCount)->toBe(1)
            ->and($activeSynthesis)->not->toBeNull()
            ->and($activeSynthesis['schema_version'])->toBe('document-extraction/1')
            ->and($activeSynthesis['pii_state']->key())->toBe('redacted')
            ->and($activeSynthesis['sections'])->toHaveCount(1)
            ->and($activeSynthesis['sections'][0]['claims_count'])->toBe(2)
            ->and(json_encode($activeSynthesis['payload'], JSON_UNESCAPED_UNICODE))->not->toContain('+7 (999) 123-45-67')
            ->and(json_encode($activeSynthesis['payload'], JSON_UNESCAPED_UNICODE))->not->toContain('test@example.ru');

        // Проверяем основную БД agelto: лёгкая квитанция intel-pointer/1 (< 1024 байт), 0 смет, 0 promotions.
        $coreAnalysis = DB::table('prc_ai_analyses')
            ->where('document_version_id', $run->documentVersionId)
            ->where('step', 'extraction')
            ->whereNull('superseded_at')
            ->sole();
        $pointerRaw = (string) $coreAnalysis->result;
        $pointerDecoded = json_decode($pointerRaw, true, flags: JSON_THROW_ON_ERROR);
        expect(strlen($pointerRaw))->toBeLessThan(1024)
            ->and($pointerDecoded['schema'] ?? null)->toBe(IntelPointerProjection::SCHEMA)
            ->and($pointerDecoded['synthesis_id'] ?? null)->toBe($activeSynthesis['synthesis_id']->value)
            ->and(DB::table('prc_estimates')->count())->toBe(0)
            ->and(DB::table('prc_analysis_promotions')->count())->toBe(0);

        // Идемпотентность: повторная доставка PublicationInput создаёт ровно 1 активный синтез и 1 intel-pointer/1.
        $router = app(AnalysisStageRouter::class);
        $router->preparePublication($pubOutcome->result);
        app(ProcessTransaction::class)->run(fn (): array => $router->storeResult($pubInput, $pubOutcome->result));

        expect(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $run->documentVersionId)->where('is_active', true)->count())->toBe(1)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run->documentVersionId)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1);
    } finally {
        $server->stop();
    }
});

test('AC-2: повреждённый JSON / нарушение схемы ответа даёт ровно 1 ограниченный reask, далее Blocked(AiResponseInvalid) и 0 публикаций в intel', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();

        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        // Попытка 1 (ordinal 0): повреждённый / невалидный по схеме JSON (запрещённое поле published=true) -> reaskOrdinal=1.
        $invalidProposal = CanonicalJson::encode([
            'schema' => 'tech-spec-proposal/2',
            'published' => true,
            'claims' => [],
            'tags' => [],
            'review' => [],
            'issues' => [],
        ]);
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope($invalidProposal),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );

        $lease0 = FinalizeFixtures::running($extractionWork);
        $outcome0 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease0));
        expect($outcome0)->toBeInstanceOf(StagePartial::class)
            ->and($outcome0->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($outcome0->checkpoint->reaskOrdinal)->toBe(1)
            ->and($outcome0->checkpoint->blockedReason)->toBeNull();
        app(WorkFinalizer::class)->finish($lease0, $outcome0);

        // Попытка 2 (ordinal 1, ровно 1 reask): снова битый JSON -> blockedReason=AiResponseInvalid.
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope('{broken json'),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $lease1 = FinalizeFixtures::rerun($extractionWork);
        $outcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1));
        expect($outcome1)->toBeInstanceOf(StagePartial::class)
            ->and($outcome1->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($outcome1->checkpoint->reaskOrdinal)->toBe(1)
            ->and($outcome1->checkpoint->blockedReason)->toBe(BlockedReason::AiResponseInvalid);
        app(WorkFinalizer::class)->finish($lease1, $outcome1);

        // Тик 3: немедленно Blocked(AiResponseInvalid) без третьего LLM-вызова!
        $receiptsBeforeBlock = count($server->receipts());
        $lease2 = FinalizeFixtures::rerun($extractionWork);
        $outcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease2));
        expect($outcome2)->toBeInstanceOf(StageBlocked::class)
            ->and($outcome2->reason)->toBe(BlockedReason::AiResponseInvalid);
        app(WorkFinalizer::class)->finish($lease2, $outcome2);

        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Blocked->value)
            ->and(ExecutionFixtures::work($extractionWork)->reason_code)->toBe(BlockedReason::AiResponseInvalid->value)
            ->and($server->receipts())->toHaveCount($receiptsBeforeBlock)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $run->documentVersionId)->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-2: потерянный ответ (обрыв после отправки / provider_result_unknown) восстанавливается по квитанции через GenerationReceiptRecovery без повторной отправки и двойной оплаты', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        // Симулируем уже отправленный и зафиксированный в ReceiptStore вызов (как при потере ответа/SIGKILL после capture, до WorkFinalizer).
        $lease = FinalizeFixtures::running($extractionWork);
        $taskSnapshot = $run->recipe->tasks->task(TaskPurpose::ExtractTechSpecProposal);
        $generationInput = new ProviderGenerationInput(
            system: $taskSnapshot->prompt,
            user: 'recovered-user',
            schema: (new ProviderSchemaCompiler)->compile($taskSnapshot->schema),
            purpose: TaskPurpose::ExtractTechSpecProposal,
        );
        $plan = new ProviderOperationPlan(
            identity: new RequestIdentity(
                recipeHash: $run->recipe->hash->hex,
                inputHash: TechSpecExtractionHandler::inputHash($run)->hex,
                purpose: OperationPurpose::Generate,
                semanticReaskOrdinal: 0,
                replayIntentId: $run->id->value,
                taskPurpose: TaskPurpose::ExtractTechSpecProposal->value,
            ),
            context: $run->recipe->llm,
            pricing: FinancialFixtures::pricing(),
            consumerCorrelationId: $extractionWork->value->value,
            generation: $generationInput,
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );
        $operation = app(AnalysisCallCoordinator::class)->authorize($lease, $run->id, $plan, $ctx['period']);
        FinancialFixtures::claim($operation);
        // Сначала вызов в состоянии claimed без receipt -> provider_result_unknown (без нового HTTP-запроса!).
        $receiptsBefore = count($server->receipts());
        $unknownOutcome = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease));
        expect($unknownOutcome)->toBeInstanceOf(StageBlocked::class)
            ->and($unknownOutcome->reason)->toBe(BlockedReason::ProviderResultUnknown)
            ->and($server->receipts())->toHaveCount($receiptsBefore);
        app(WorkFinalizer::class)->finish($lease, $unknownOutcome);
        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Blocked->value)
            ->and(ExecutionFixtures::work($extractionWork)->reason_code)->toBe(BlockedReason::ProviderResultUnknown->value);

        // Теперь квитанция появляется в RequestLedger / ReceiptStore (восстановленный ответ провайдера).
        $call = app(RequestRepository::class)->get($operation->physicalCallId);
        app(RequestLedger::class)->capture($call, 200, geminiEnvelope(techSpecValidProposalJson()));
        $capturedCall = app(RequestRepository::class)->get($operation->physicalCallId);
        $verifiedReceipt = app(ReceiptStore::class)->inspect($capturedCall);
        expect($verifiedReceipt)->not->toBeNull();

        // RecoveryReconciler сам переводит работу в ready с ResumeFromReceipt, а ExtractionHandler восстанавливает по квитанции
        // через GenerationReceiptRecovery — 0 новых HTTP-запросов и 0 новых финансовых вызовов!
        DB::table('prc_process_work')->where('id', $extractionWork->value->value)->update([
            'provider_recovery_due_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        app(RecoveryReconciler::class)->recoverBlockedProvider();
        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Ready->value);

        $callsBeforeResume = DB::table('llm_provider_calls')->count();
        $resumeLease = FinalizeFixtures::rerun($extractionWork);
        $resumeOutcome = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($resumeLease));
        expect($resumeOutcome)->toBeInstanceOf(StagePartial::class)
            ->and($resumeOutcome->checkpoint)->toBeInstanceOf(DocumentExtractionProgress::class)
            ->and($resumeOutcome->checkpoint->intelSynthesisId)->not->toBeNull()
            ->and($server->receipts())->toHaveCount($receiptsBefore)
            ->and(DB::table('llm_provider_calls')->count())->toBe($callsBeforeResume);
        app(WorkFinalizer::class)->finish($resumeLease, $resumeOutcome);
    } finally {
        $server->stop();
    }
});

test('AC-2: mid-flight kill-switch (true -> false после постановки работы) доводит in-flight ТЗ до конца, а новые ТЗ получают Retain', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();

        // ВЫКЛЮЧАЕМ kill-switch mid-flight!
        config()->set('ai.tech_spec_extraction_enabled', false);
        app()->forgetInstance(DocumentAnalyzerRegistry::class);

        // Новое ТЗ получает Retain (не Extract).
        expect(app(ScreeningHandler::class)->evaluateDecision($run, techSpecScreeningOutput())['decision']->disposition)
            ->toBe(ScreeningDisposition::Retain);

        // Но уже поставленные DocumentExtractionInput и PublicationInput штатно доходят до конца!
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope(techSpecValidProposalJson()),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        $lease1 = FinalizeFixtures::running($extractionWork);
        $outcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1));
        app(WorkFinalizer::class)->finish($lease1, $outcome1);

        $lease2 = FinalizeFixtures::rerun($extractionWork);
        $outcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease2));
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
        app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);

        expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Succeeded->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $run->documentVersionId)->where('is_active', true)->count())->toBe(1);
    } finally {
        $server->stop();
    }
});

test('AC-2: отказ agelto_intel переводит публикацию в deferred(dependency_unavailable) с 0 повторных LLM-вызовов и восстанавливается при возврате БД', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();

        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope(techSpecValidProposalJson()),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        $lease1 = FinalizeFixtures::running($extractionWork);
        app(WorkFinalizer::class)->finish($lease1, app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1)));
        $lease2 = FinalizeFixtures::rerun($extractionWork);
        app(WorkFinalizer::class)->finish($lease2, app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease2)));

        $llmReceiptsBeforeOutage = count($server->receipts());
        $pubRow = DB::table('prc_process_work')
            ->where('stage', StageCode::Publication->value)
            ->where('analysis_run_id', $run->id->value)
            ->sole();
        $pubWork = new WorkId(new ProcessUuid((string) $pubRow->id));
        $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);

        // Имитируем отказ внешней БД agelto_intel (сломанный host на соединении intel).
        $originalIntelConfig = config('database.connections.intel');
        config()->set('database.connections.intel.host', '127.0.0.1');
        config()->set('database.connections.intel.port', 1);
        DB::purge('intel');
        try {
            $outageLease = FinalizeFixtures::running($pubWork);
            $outageOutcome = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($outageLease));
            expect($outageOutcome)->toBeInstanceOf(StageDeferred::class)
                ->and($outageOutcome->reason)->toBe(DeferralReason::DependencyUnavailable);
            app(WorkFinalizer::class)->finish($outageLease, $outageOutcome);

            expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Deferred->value)
                ->and(ExecutionFixtures::work($pubWork)->reason_code)->toBe(DeferralReason::DependencyUnavailable->value);
        } finally {
            config()->set('database.connections.intel', $originalIntelConfig);
            DB::purge('intel');
        }

        // После восстановления intel публикация завершается успешно с 0 дополнительных LLM-вызовов.
        $recoveredLease = FinalizeFixtures::rerun($pubWork);
        $recoveredOutcome = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($recoveredLease));
        app(WorkFinalizer::class)->finish($recoveredLease, $recoveredOutcome);

        expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Succeeded->value)
            ->and($server->receipts())->toHaveCount($llmReceiptsBeforeOutage);
    } finally {
        $server->stop();
    }
});

test('AC-2: смена current_version_id во время полёта переводит устаревший ответ ТЗ в Superseded и не перетирает голову', function (): void {
    $server = new WireFixture;
    try {
        $ctx = bootstrapTechSpecRun();
        $run = $ctx['run'];
        config()->set('ai.tech_spec_extraction_enabled', true);
        config()->set('ai.tech_spec.pilot_procurement_ids', [$ctx['procurement']->id]);
        registerFakeLlmTarget($server, $ctx['llm'], $ctx['period']);

        $extractionWork = commitScreeningAndAdvance($ctx['screeningWork'], $run, $server, techSpecScreeningOutput());
        expect($extractionWork)->not->toBeNull();

        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            geminiEnvelope(techSpecValidProposalJson()),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        $lease1 = FinalizeFixtures::running($extractionWork);
        $outcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($lease1));
        expect($outcome1)->toBeInstanceOf(StagePartial::class);

        // Во время полёта у документа появляется новая текущая версия (head_generation + 1).
        $domain = DocumentStorageFixtures::domain();
        $newRevision = DocumentStorageFixtures::observe(
            new DocumentHead($ctx['document']->id, $run->expectedDocumentHeadGeneration, $run->documentVersionId),
            DocumentStorageFixtures::upload('newer version bytes', $domain),
        );
        expect($newRevision->id)->not->toBe($run->documentVersionId);

        // Финализация устаревшего ответа переводит работу в Superseded и не создаёт публикацию / активный анализ.
        $completion = app(WorkFinalizer::class)->finish($lease1, $outcome1);
        expect($completion->status)->toBe(CompletionStatus::Applied)
            ->and(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Superseded->value)
            ->and(DB::table('prc_documents')->where('id', $ctx['document']->id)->value('current_version_id'))->toBe($newRevision->id)
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-3: приоритет очередей process-ai-tech-spec строго после всех сметных очередей, AgentHub priority < 100 и защита от Gemini PDF vision', function (): void {
    // 1. ExtractionQueueGroup::queues() ставит process-ai-tech-spec строго последним, после всех EstimatePromptPack.
    $queues = ExtractionQueueGroup::queues();
    $estimateQueues = array_map(
        static fn (EstimatePromptPack $pack): string => 'process-ai-'.$pack->value,
        EstimatePromptPack::cases(),
    );
    expect($queues[0])->toBe(ExtractionQueueGroup::DEFAULT_QUEUE)
        ->and(end($queues))->toBe(ExtractionQueueGroup::TECH_SPEC_QUEUE);

    $techSpecIndex = array_search(ExtractionQueueGroup::TECH_SPEC_QUEUE, $queues, true);
    foreach ($estimateQueues as $estimateQueue) {
        $estIndex = array_search($estimateQueue, $queues, true);
        expect($estIndex)->toBeInt()->and($estIndex)->toBeLessThan($techSpecIndex);
    }

    // 2. ExtractionQueueGroup::forWork() маршрутизирует tech_spec в process-ai-tech-spec.
    $ctx = bootstrapTechSpecRun();
    $run = $ctx['run'];
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => '{"document_type":"tech_spec"}',
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);
    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($workId, $run): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: new DocumentExtractionInput($run->id, $run->recipe->hash),
            inputRevision: $run->expectedDocumentHeadGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    expect(app(ExtractionQueueGroup::class)->forWork($workId))->toBe(ExtractionQueueGroup::TECH_SPEC_QUEUE);

    // 3. AgeltoPurposeAliasResolver: PolicyLookup -> 'extraction', TargetSelection -> null (не attached_document_dialogue).
    $aliasResolver = new AgeltoPurposeAliasResolver;
    expect($aliasResolver->canonicalPurpose(TaskPurpose::ExtractTechSpecProposal->value, PurposeAliasContext::PolicyLookup))->toBe('extraction')
        ->and($aliasResolver->canonicalPurpose(TaskPurpose::ExtractTechSpecProposal->value, PurposeAliasContext::TargetSelection))->toBeNull();

    // 4. AgentHubWireCodec: priority < 100 и отказ от estimate-валидаторов.
    $agentHubContext = new PinnedLlmContext(
        provider: BuiltinProvider::AgentHub->value,
        account: 'agenthub-account',
        apiVersion: '1.1',
        model: 'gpt-test',
        routePolicyVersion: 'route/1',
        options: [
            'remote_account_id' => (string) Str::uuid(),
            'failover_policy' => 'none',
            'agenthub_supports_job_priority' => true,
            'agenthub_api_version' => '1.1',
            'agenthub_validator' => 'agelto_estimate_v3',
            'agenthub_validator_config' => json_encode(['validation_mode' => 'full'], JSON_THROW_ON_ERROR),
            'agenthub_preset' => 'agelto-estimate-v3',
        ],
        thinking: ['effort' => 'low'],
    );
    $taskSnapshot = $run->recipe->tasks->task(TaskPurpose::ExtractTechSpecProposal);
    $techSpecPlan = new ProviderOperationPlan(
        identity: new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: TechSpecExtractionHandler::inputHash($run)->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: 0,
            replayIntentId: $run->id->value,
            taskPurpose: TaskPurpose::ExtractTechSpecProposal->value,
        ),
        context: $agentHubContext,
        pricing: FinancialFixtures::pricing(),
        consumerCorrelationId: $workId->value->value,
        generation: new ProviderGenerationInput(
            system: $taskSnapshot->prompt,
            user: 'tech spec prompt',
            schema: (new ProviderSchemaCompiler)->compile($taskSnapshot->schema),
            purpose: TaskPurpose::ExtractTechSpecProposal,
        ),
    );
    $estimatePlan = new ProviderOperationPlan(
        identity: new RequestIdentity(
            recipeHash: $run->recipe->hash->hex,
            inputHash: ContentHash::of('est-rows')->hex,
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: 0,
            replayIntentId: $run->id->value,
            taskPurpose: TaskPurpose::Rows->value,
        ),
        context: $agentHubContext,
        pricing: FinancialFixtures::pricing(),
        consumerCorrelationId: $workId->value->value,
        generation: new ProviderGenerationInput(
            system: $taskSnapshot->prompt,
            user: 'estimate rows prompt',
            schema: (new ProviderSchemaCompiler)->compile($taskSnapshot->schema),
            purpose: TaskPurpose::Rows,
        ),
    );

    $techSpecPriority = AgentHubWireCodec::resolveJobPriority($techSpecPlan);
    $estimatePriority = AgentHubWireCodec::resolveJobPriority($estimatePlan);
    expect($techSpecPriority)->toBeLessThan(100)
        ->and($techSpecPriority)->toBeLessThan($estimatePriority);

    $wire = (new AgentHubWireCodec)->compileGeneration($techSpecPlan, 'http://agenthub.local');
    $wireBody = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
    expect($wireBody['priority'] ?? null)->toBe($techSpecPriority)
        ->and($wireBody['preset'] ?? null)->toBe('structured-document-extractor')
        ->and($wireBody['response_format']['json_schema']['name'] ?? null)->toBe('agelto_tech_spec_proposal_v2')
        ->and(array_key_exists('validator_config', $wireBody))->toBeFalse();

    // 5. Защита GenerationPlanBuilder / GenerationAttachments от Gemini PDF vision даже при requires_raw_pdf_vision=true.
    $geminiContext = new PinnedLlmContext(
        provider: BuiltinProvider::Gemini->value,
        account: 'gemini-account',
        apiVersion: 'v1beta',
        model: 'gemini-test',
        routePolicyVersion: 'route/1',
        options: ['api_surface' => 'interactions', 'max_output_tokens' => 4096],
        thinking: ['include_thoughts' => false],
    );
    app(AnalysisRequestRepository::class)->storeDocumentRoutingInputs(
        $run->documentVersionId,
        new TargetSelectionRequest(
            docType: 'tech_spec',
            purpose: TaskPurpose::ExtractTechSpecProposal,
            tier: ComplexityTier::Low,
            requiresRawPdfVision: true,
            estimatedInputTokens: 1000,
            pageCount: 1,
            isScanned: true,
        ),
    );
    $lease = FinalizeFixtures::running($workId);
    $execution = app(ExecutionContextFactory::class)->open($lease);
    $mapping = app(AnalysisRequestRepository::class);
    $catalog = new AnalysisCatalogRepository;
    $representation = app(AnalysisRepresentation::class);
    $files = new GenerationSourceFiles(null, new AnalysisInputRepository);
    $geminiPrep = new GeminiAssetPreparation(
        $mapping,
        app(RequestRepository::class),
        app(ReceiptStore::class),
        app(AnalysisCallCoordinator::class),
        app(StructuredCallExecutor::class),
        app(AnalysisProviderConnections::class),
        app(SourceCatalogRepository::class),
        app(FinancialReservationRepository::class),
        null,
        new AnalysisInputRepository,
        $files,
    );
    $planBuilder = new GenerationPlanBuilder(
        $mapping,
        new GeminiInteractions($mapping, app(StructuredCallExecutor::class), $catalog),
        new GenerationPricing($mapping, app(AnalysisProviderConnections::class), $representation),
        new GenerationAttachments($catalog, $files, $geminiPrep),
        new GenerationPrompt($representation, null),
    );
    $noopValidator = new class implements SemanticValidator
    {
        public function errors(object $data): array
        {
            return [];
        }
    };
    /** @var StructuredTask<Data> $task */
    $task = new StructuredTask(Data::class, $taskSnapshot->prompt, TaskPurpose::ExtractTechSpecProposal, $noopValidator, $taskSnapshot->schema);
    $prepared = $planBuilder->prepare(
        request: new GenerationRequest(
            run: $run,
            inputHash: TechSpecExtractionHandler::inputHash($run),
            ordinal: 0,
            task: $task,
            context: $execution,
            fields: ['task_purpose' => TaskPurpose::ExtractTechSpecProposal->value],
            requiresRawPdfVisionFlag: true,
            taskPurpose: TaskPurpose::ExtractTechSpecProposal->value,
        ),
        lease: $lease,
        llmContext: $geminiContext,
        connection: new AnalysisProviderConnection(
            context: $geminiContext,
            origin: 'http://gemini.local',
            pricing: FinancialFixtures::pricing(),
            periodId: $ctx['period'],
            profile: TransportFixtures::profile(),
            apiKey: 'fixture-key',
            urlPolicy: (new WireFixture)->policy(),
        ),
        purpose: TaskPurpose::ExtractTechSpecProposal,
        effectiveScope: TaskPurpose::ExtractTechSpecProposal,
        taskPurpose: TaskPurpose::ExtractTechSpecProposal->value,
        isGeminiInteractions: true,
    );
    expect($prepared->requiresRawPdfVision)->toBeFalse()
        ->and($prepared->geminiFiles)->toBe([])
        ->and($prepared->plan->generation?->files)->toBe([])
        ->and($prepared->plan->generation?->inlineFiles)->toBe([])
        ->and($prepared->previousInteractionId)->toBeNull();
});
