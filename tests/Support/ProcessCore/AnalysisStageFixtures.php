<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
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
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use Illuminate\Support\Facades\DB;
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
    ?int $gridRows = null,
    string $source = 'immutable tech spec source pdf bytes',
    int $pages = 1,
    array $meta = [],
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
        DocumentStorageFixtures::upload($source, $domain),
    );

    $body = $text ?? techSpecSampleText();
    $upload = DocumentStorageFixtures::upload($body, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        $pages,
        [new DocumentRange(0, $pages)],
        [],
        array_map(static fn (int $i) => new PreparePage($i, PageTextStatus::NativeText), range(1, $pages)),
        'complete',
    );
    if ($gridRows !== null) {
        $coverage = new RepresentationCoverage(CoverageUnit::Row, $gridRows, [new DocumentRange(0, $gridRows)], []);
    }
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $recipe, $coverage, $kind, $meta): int {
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
            $meta,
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
