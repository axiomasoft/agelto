<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionProgress;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageBlocked;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\MissingParts;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\DocumentAnalysisRequestRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\Handlers\DocumentBlobs;
use App\Services\Cleanup\Handlers\NonEstimateRepresentations;
use App\Services\Cleanup\Handlers\Representations;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateAnalyzer;
use App\Services\Procurement\Analyzers\TechSpec\Pipeline\TechSpecExtractionHandler;
use App\Services\Procurement\Analyzers\TechSpec\TechSpecAnalyzer;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Document\Retention\DocumentBlobEviction;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRuntime;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\ManualDocumentAnalysis;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderRecoveryResolver;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Settings\PipelineConcurrencySettings;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
use Tests\Support\ProcessCore\StoredDocumentFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

pest()->group('structured-extraction-contract', 'document-storage-and-references', 'analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    IntelPublicationRepository::clearPreparedCache();
    StoredDocumentFixtures::reset();
    PermitFixtures::clean();
    config()->set([
        'documents.disk' => 'local',
        'documents.download.disk' => 'local',
        'documents.retention.enabled' => true,
        'documents.retention.policy' => 'after_processing',
        'documents.retention.representations_enabled' => true,
        'documents.retention.representation_days' => 1,
        'documents.retention.after_analysis_hours' => 0,
        'intel.payload.storage' => AnalysisPayloadStore::MODE_INLINE_ONLY,
        'intel.payload.disk' => 'intel_s3',
        'intel.payload.inline_max_bytes' => 8192,
        'ai.tech_spec_extraction_enabled' => true,
        'ai.tech_spec.pilot_procurement_ids' => [],
        'ai.tech_spec.pilot_document_ids' => [],
        'ai.tech_spec.max_text_bytes' => 262_144,
        'ai.analyzers' => [
            AiDocumentType::Estimate->value => EstimateAnalyzer::class,
            AiDocumentType::TechSpec->value => TechSpecAnalyzer::class,
        ],
    ]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);
    app()->forgetInstance(AnalysisPayloadStore::class);
    app()->forgetInstance(IntelSynthesisRepository::class);
    app()->forgetInstance(IntelPublicationRepository::class);
});

function gcRaceRegisterStages(): void
{
    $registry = new StageRegistry;
    app()->instance(StageRegistry::class, $registry);
    (new AnalysisRuntime)->register($registry);
    app(RecoveryReconciler::class)->bindProviderResolver(app(AnalysisProviderRecoveryResolver::class));
    $sync = app(ProcessAuthoritySync::class);
    foreach ([StageCode::Screening, StageCode::Extraction, StageCode::Publication] as $stage) {
        $sync->registerHandler($stage, AnalysisRuntime::versionFor($stage));
    }
}

function gcRaceSampleText(string $suffix = 'v1', string $quantity = '4'): string
{
    return "[page:1]\n"
        ."Техническое задание ({$suffix}): подрядчик поставляет для НС-1 {$quantity} насоса. Подача каждого не менее 40 м³/ч.\n"
        ."Контактное лицо: Петров Пётр Петрович, тел. +7 (999) 555-44-33, email: petrov@example.ru.\n";
}

function gcRaceValidProposalJson(string $suffix = 'v1', string $quantity = '4'): string
{
    return CanonicalJson::encode([
        'schema' => 'tech-spec-proposal/2',
        'claims' => [
            [
                'id' => 'c1',
                'value_kind' => 'quantity',
                'item' => 'n1',
                'name' => 'насос '.$suffix,
                'role' => 'required',
                'actor' => 'contractor',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'quantity' => $quantity,
                'unit_raw' => 'шт',
                'evidence' => [
                    [
                        'fragment_id' => 'p1-1',
                        'quote' => "Техническое задание ({$suffix}): подрядчик поставляет для НС-1 {$quantity} насоса. Подача каждого не менее 40 м³/ч.",
                    ],
                ],
            ],
        ],
        'tags' => [
            [
                'axis' => 'equipment',
                'label' => 'насосы '.$suffix,
                'claim_ids' => ['c1'],
            ],
        ],
        'review' => [
            [
                'text' => "Подрядчик поставляет {$quantity} насоса ({$suffix}).",
                'claim_ids' => ['c1'],
            ],
        ],
        'issues' => [],
    ]);
}

function gcRaceScreeningOutput(): ScreeningOutputV2
{
    return ScreeningOutputV2::from([
        'document_type' => 'tech_spec',
        'confidence' => 0.97,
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
    ]);
}

function gcRaceGeminiEnvelope(string $modelJson, string $finishReason = 'STOP'): string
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

function gcRaceRegisterFakeLlm(WireFixture $server, PinnedLlmContext $llm, string $period): void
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
 * Создаёт реалистичный EIS-документ с живой ссылкой на скачивание, `prc_source_targets`,
 * терминальным `download` intent, оригинальным blob и текстовым представлением (кандидат для GC,
 * если бы не защита активного/извлекаемого TechSpec).
 *
 * @return array{
 *     procurement: Procurement,
 *     document: Document,
 *     version: DocumentRevision,
 *     representation_id: int,
 *     representation_blob_id: string,
 *     representation_disk: string,
 *     representation_path: string,
 *     domain: ProcessUuid,
 *     run: AnalysisRunSnapshot,
 *     screening_work: WorkId,
 *     period: string,
 *     llm: PinnedLlmContext
 * }
 */
function gcRaceBootstrapTechSpec(?string $text = null, ?string $originalBytes = null): array
{
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    gcRaceRegisterStages();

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
    ]);
    $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
        new SourceTargetDefinition(
            'card',
            'download',
            CanonicalOrigin::fromUrl('https://zakupki.gov.ru/'),
            [$profile],
            new OriginBudgetPolicy(600, 1, 2),
        ),
    ]));

    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => 'Техническое задание.pdf',
        'extension' => 'pdf',
        'source_url' => null,
        'source_document_key' => 'eis:document:techspec:'.$procurement->id,
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'acquisition_cycle_seq' => 1,
        'access_descriptor' => json_encode([
            'url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/tz.pdf?uid='.$procurement->id,
            'expires_at' => null,
        ], JSON_THROW_ON_ERROR),
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $document->id,
        'observed_at' => now(),
    ]);

    $acqKey = ContentHash::of("document-acquisition:{$document->id}:1");
    app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
        ProcessUuid::derived('document-intent:'.$acqKey->hex),
        $acqKey,
        StageCode::Download,
        new SubjectKey(SubjectKind::Document, $document->id),
        ContentHash::of('document-reference:v1'),
        LedgerFixtures::hash('access'),
        1,
        1,
        IntentState::Terminal,
    ));

    $domain = DocumentStorageFixtures::domain(capacity: 2_000_000);
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload($originalBytes ?? '%PDF-tech-spec-original-'.$document->id, $domain),
    );
    $body = $text ?? gcRaceSampleText('v1');
    $repUpload = DocumentStorageFixtures::upload($body, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        1,
        [new DocumentRange(0, 1)],
        [],
        [new PreparePage(1, PageTextStatus::NativeText)],
        'complete',
    );
    $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $repUpload, $recipe, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $repUpload,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            $coverage,
            [],
        );
    });
    DB::table('prc_documents')->where('id', $document->id)->update(['status' => 'prepared']);

    $run = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $version->id,
        representationId: $repId,
        representationHash: $repUpload->hash,
        recipe: $recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'tech_spec_gc_race',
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

    config()->set('ai.tech_spec.pilot_procurement_ids', [$procurement->id]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    $repRow = DB::table('prc_document_representations')->where('id', $repId)->sole();

    return [
        'procurement' => $procurement,
        'document' => $document,
        'version' => $version,
        'representation_id' => $repId,
        'representation_blob_id' => (string) $repRow->blob_id,
        'representation_disk' => (string) $repRow->disk,
        'representation_path' => (string) $repRow->storage_path,
        'domain' => $domain,
        'run' => $run,
        'screening_work' => $screeningWork,
        'period' => $period,
        'llm' => $llm,
    ];
}

function gcRaceCompleteScreening(WorkId $screeningWork, AnalysisRunSnapshot $run, WireFixture $server): WorkId
{
    $server->respond(
        '/v1beta/models/'.$run->recipe->llm->model.':generateContent',
        gcRaceGeminiEnvelope(CanonicalJson::encode(gcRaceScreeningOutput()->toArray())),
        headers: ['Content-Type' => 'application/json'],
        method: 'POST',
    );
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);

    for ($step = 0; $step < 4; $step++) {
        $row = ExecutionFixtures::work($screeningWork);
        if (in_array($row->state, ['succeeded', 'blocked', 'superseded'], true)) {
            break;
        }
        $lease = $step === 0 ? FinalizeFixtures::running($screeningWork) : FinalizeFixtures::rerun($screeningWork);
        $outcome = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
        app(WorkFinalizer::class)->finish($lease, $outcome);
    }

    $extractionId = DB::table('prc_process_work')
        ->where('stage', StageCode::Extraction->value)
        ->where('analysis_run_id', $run->id->value)
        ->soleValue('id');

    return new WorkId(new ProcessUuid((string) $extractionId));
}

function gcRaceCompleteExtraction(WorkId $extractionWork, AnalysisRunSnapshot $run, WireFixture $server, string $proposalJson): WorkId
{
    $server->respond(
        '/v1beta/models/'.$run->recipe->llm->model.':generateContent',
        gcRaceGeminiEnvelope($proposalJson),
        headers: ['Content-Type' => 'application/json'],
        method: 'POST',
    );
    $input = new DocumentExtractionInput($run->id, $run->recipe->hash);

    $lease1 = FinalizeFixtures::running($extractionWork);
    $outcome1 = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease1));
    expect($outcome1)->toBeInstanceOf(StagePartial::class);
    app(WorkFinalizer::class)->finish($lease1, $outcome1);

    $lease2 = FinalizeFixtures::rerun($extractionWork);
    $outcome2 = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease2));
    expect($outcome2)->toBeInstanceOf(StageSucceeded::class);
    app(WorkFinalizer::class)->finish($lease2, $outcome2);

    $pubId = DB::table('prc_process_work')
        ->where('stage', StageCode::Publication->value)
        ->where('analysis_run_id', $run->id->value)
        ->soleValue('id');

    return new WorkId(new ProcessUuid((string) $pubId));
}

function gcRaceRunAllGcSweeps(int $versionId): void
{
    app(DocumentBlobEviction::class)->afterScreening($versionId);
    app(DocumentBlobs::class)->run(new CleanupContext(new DateTimeImmutable('now'), 0, 100, false));
    app(NonEstimateRepresentations::class)->run(new CleanupContext(new DateTimeImmutable('now'), 0, 100, false));
    app(Representations::class)->run(new CleanupContext(new DateTimeImmutable('now'), 24, 100, false));
}

test('AC-1 · Гонка 1 (скрининг -> GC -> извлечение -> публикация): мгновенный GC не удаляет ни оригинал, ни представление ТЗ и идемпотентен', function (): void {
    $server = new WireFixture;
    try {
        $ctx = gcRaceBootstrapTechSpec();
        $run = $ctx['run'];
        $version = $ctx['version'];
        gcRaceRegisterFakeLlm($server, $ctx['llm'], $ctx['period']);

        $durableBefore = (int) DB::table('prc_storage_domains')->where('id', $ctx['domain']->value)->soleValue('accounted_durable_bytes');

        // 1. Завершаем скрининг ТЗ -> disposition=extract, создана работа DocumentExtractionInput.
        $extractionWork = gcRaceCompleteScreening($ctx['screening_work'], $run, $server);
        expect(ExecutionFixtures::work($ctx['screening_work'])->state)->toBe(WorkState::Succeeded->value)
            ->and(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Ready->value);

        // 2. Мгновенный повторный вызов всех GC-свипов (afterScreening + DocumentBlobs + NonEstimateRepresentations + Representations).
        gcRaceRunAllGcSweeps($version->id);
        gcRaceRunAllGcSweeps($version->id);

        // Ни оригинал, ни представление не помечены и не удалены; резервы хранения без дрейфа.
        $origBlob = DB::table('prc_document_blobs')->where('id', $version->blob->id->value)->sole();
        $repBlob = DB::table('prc_document_blobs')->where('id', $ctx['representation_blob_id'])->sole();
        expect($origBlob->deletion_marked_at)->toBeNull()
            ->and($origBlob->evicted_at)->toBeNull()
            ->and($repBlob->deletion_marked_at)->toBeNull()
            ->and($repBlob->evicted_at)->toBeNull()
            ->and((int) DB::table('prc_storage_domains')->where('id', $ctx['domain']->value)->soleValue('accounted_durable_bytes'))->toBe($durableBefore);
        Storage::disk($version->blob->disk)->assertExists($version->blob->objectKey);
        Storage::disk($ctx['representation_disk'])->assertExists($ctx['representation_path']);

        // 3. Извлечение завершается успешно и создаёт кандидата в agelto_intel + работу publication.
        $pubWork = gcRaceCompleteExtraction($extractionWork, $run, $server, gcRaceValidProposalJson('v1'));

        // Повторный GC пока кандидат не опубликован (publication=ready) также ничего не удаляет.
        gcRaceRunAllGcSweeps($version->id);
        Storage::disk($version->blob->disk)->assertExists($version->blob->objectKey);
        Storage::disk($ctx['representation_disk'])->assertExists($ctx['representation_path']);

        // 4. Публикация завершается успешно: 1 активный синтез в agelto_intel и 1 intel-pointer/1 в agelto.
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
        $pubOutcome = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease));
        expect($pubOutcome)->toBeInstanceOf(StageSucceeded::class);
        $completion = app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);

        $corePointerRaw = (string) DB::table('prc_ai_analyses')
            ->where('document_version_id', $version->id)
            ->where('step', 'extraction')
            ->whereNull('superseded_at')
            ->soleValue('result');
        $corePointer = json_decode($corePointerRaw, true, flags: JSON_THROW_ON_ERROR);

        expect($completion->status)->toBe(CompletionStatus::Applied)
            ->and(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Succeeded->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $version->id)->where('is_active', true)->count())->toBe(1)
            ->and($corePointer['schema'] ?? null)->toBe(IntelPointerProjection::SCHEMA)
            ->and(strlen($corePointerRaw))->toBeLessThan(1024)
            ->and(DB::table('prc_estimates')->count())->toBe(0);

        // 5. Повторный GC после публикации в 03.3 сохраняет политику защиты опубликованных оригиналов ТЗ и представлений.
        gcRaceRunAllGcSweeps($version->id);
        Storage::disk($version->blob->disk)->assertExists($version->blob->objectKey);
        Storage::disk($ctx['representation_disk'])->assertExists($ctx['representation_path']);
        expect((int) DB::table('prc_storage_domains')->where('id', $ctx['domain']->value)->soleValue('accounted_durable_bytes'))->toBe($durableBefore);
    } finally {
        $server->stop();
    }
});

test('AC-1 · Гонка 2 (отзыв/cancel -> поздняя квитанция): работа остаётся cancelled, 0 синтеза в intel, 0 intel-pointer/1 и бюджетный резерв закрыт', function (): void {
    $server = new WireFixture;
    try {
        $ctx = gcRaceBootstrapTechSpec();
        $run = $ctx['run'];
        gcRaceRegisterFakeLlm($server, $ctx['llm'], $ctx['period']);

        $extractionWork = gcRaceCompleteScreening($ctx['screening_work'], $run, $server);
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        // Авторизуем и claim-им реальный provider call для TechSpec (открыт финансовый резерв).
        $lease = FinalizeFixtures::running($extractionWork);
        $taskSnapshot = $run->recipe->tasks->task(TaskPurpose::ExtractTechSpecProposal);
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
            generation: new ProviderGenerationInput(
                system: $taskSnapshot->prompt,
                user: 'tech-spec-in-flight',
                schema: (new ProviderSchemaCompiler)->compile($taskSnapshot->schema),
                purpose: TaskPurpose::ExtractTechSpecProposal,
            ),
            spendScopeKey: 'doc_ver:'.$run->documentVersionId,
        );
        $operation = app(AnalysisCallCoordinator::class)->authorize($lease, $run->id, $plan, $ctx['period']);
        FinancialFixtures::claim($operation);

        expect(DB::table('llm_budget_reservations')->where('id', $operation->reservationId)->soleValue('state'))->toBe('reserved')
            ->and(bccomp((string) DB::table('llm_budget_periods')->where('id', $ctx['period'])->soleValue('reserved'), '0', 8))->toBeGreaterThan(0);

        // Отзываем работу во время полёта через штатный CancelWork.
        $cancelResult = app(CancelWork::class)->execute($extractionWork, 'operator cancelled mid-flight');
        expect($cancelResult->status)->toBe(WorkMutationStatus::Applied)
            ->and(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Cancelled->value)
            ->and(ExecutionFixtures::work($extractionWork)->checkpoint)->not->toBeNull();

        // Приходит поздняя квитанция от провайдера.
        $call = app(RequestRepository::class)->get($operation->physicalCallId);
        app(RequestLedger::class)->capture($call, 200, gcRaceGeminiEnvelope(gcRaceValidProposalJson('cancelled')));
        $verified = app(ReceiptStore::class)->inspect(app(RequestRepository::class)->get($operation->physicalCallId));
        expect($verified)->not->toBeNull();

        // Устаревший воркер пытается завершить работу с прежним lease -> lost_ownership, 0 записей!
        $staleOutcome = new StagePartial(
            new DocumentExtractionProgress(
                inputHash: TechSpecExtractionHandler::inputHash($run),
                receiptId: new ProcessUuid($operation->physicalCallId),
                reaskOrdinal: 0,
                physicalCallId: new ProcessUuid($operation->physicalCallId),
                receipt: $verified,
            ),
            new MissingParts(['tech_spec_finalization']),
        );
        $staleCompletion = app(WorkFinalizer::class)->finish($lease, $staleOutcome);
        expect($staleCompletion->status)->toBe(CompletionStatus::LostOwnership);

        // RecoveryReconciler сводит позднюю квитанцию отменённой работы -> закрывает бюджетный резерв (0 вечных резервов!).
        DB::table('prc_process_work')->where('id', $extractionWork->value->value)->update([
            'updated_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);
        expect(app(RecoveryReconciler::class)->recoverBlockedProvider())->toBe(1);

        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Cancelled->value)
            ->and(ExecutionFixtures::work($extractionWork)->checkpoint)->toBeNull()
            ->and(DB::table('llm_budget_reservations')->where('id', $operation->reservationId)->soleValue('state'))->toBe('settled')
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(0)
            ->and(bccomp((string) DB::table('llm_budget_periods')->where('id', $ctx['period'])->soleValue('reserved'), '0', 8))->toBe(0)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $run->documentVersionId)->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run->documentVersionId)->where('step', 'extraction')->count())->toBe(0)
            ->and(DB::table('prc_process_work')->where('stage', StageCode::Publication->value)->where('analysis_run_id', $run->id->value)->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-1 · Гонка 3 и негатив: исчезновение представления в S3/БД и повреждённый синтез дают defer(storage_unavailable) / blocked без битых публикаций и зависших резервов', function (): void {
    $server = new WireFixture;
    try {
        $ctx = gcRaceBootstrapTechSpec();
        $run = $ctx['run'];
        gcRaceRegisterFakeLlm($server, $ctx['llm'], $ctx['period']);

        $extractionWork = gcRaceCompleteScreening($ctx['screening_work'], $run, $server);
        $extractionInput = new DocumentExtractionInput($run->id, $run->recipe->hash);

        // 1. Исчезновение файла представления в S3 ДО чтения в Extraction -> defer(storage_unavailable), 0 LLM-вызовов, 0 резервов.
        $savedRepBytes = (string) Storage::disk($ctx['representation_disk'])->get($ctx['representation_path']);
        Storage::disk($ctx['representation_disk'])->delete($ctx['representation_path']);

        $llmCallsBefore = DB::table('llm_provider_calls')->count();
        $extLease1 = FinalizeFixtures::running($extractionWork);
        $extOutcome1 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($extLease1));
        expect($extOutcome1)->toBeInstanceOf(StageDeferred::class)
            ->and($extOutcome1->reason)->toBe(DeferralReason::StorageUnavailable);
        app(WorkFinalizer::class)->finish($extLease1, $extOutcome1);

        expect(ExecutionFixtures::work($extractionWork)->state)->toBe(WorkState::Deferred->value)
            ->and(ExecutionFixtures::work($extractionWork)->reason_code)->toBe(DeferralReason::StorageUnavailable->value)
            ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallsBefore)
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(0)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->count())->toBe(0);

        // Восстанавливаем файл представления -> Extraction успешно создаёт кандидата и работу Publication.
        Storage::disk($ctx['representation_disk'])->put($ctx['representation_path'], $savedRepBytes);
        $server->respond(
            '/v1beta/models/'.$ctx['llm']->model.':generateContent',
            gcRaceGeminiEnvelope(gcRaceValidProposalJson('v1')),
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $extLease2 = FinalizeFixtures::rerun($extractionWork);
        $extOutcome2 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($extLease2));
        expect($extOutcome2)->toBeInstanceOf(StagePartial::class);
        app(WorkFinalizer::class)->finish($extLease2, $extOutcome2);

        $extLease3 = FinalizeFixtures::rerun($extractionWork);
        $extOutcome3 = app(ExtractionHandler::class)->execute($extractionInput, app(ExecutionContextFactory::class)->open($extLease3));
        expect($extOutcome3)->toBeInstanceOf(StageSucceeded::class);
        app(WorkFinalizer::class)->finish($extLease3, $extOutcome3);

        $pubId = DB::table('prc_process_work')
            ->where('stage', StageCode::Publication->value)
            ->where('analysis_run_id', $run->id->value)
            ->soleValue('id');
        $pubWork = new WorkId(new ProcessUuid((string) $pubId));
        $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);

        // 2. Гонка 3a: исчезновение файла представления в S3 до PublicationHandler -> defer(storage_unavailable), 0 активного синтеза.
        Storage::disk($ctx['representation_disk'])->delete($ctx['representation_path']);
        $pubLease1 = FinalizeFixtures::running($pubWork);
        $pubOutcome1 = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease1));
        expect($pubOutcome1)->toBeInstanceOf(StageDeferred::class)
            ->and($pubOutcome1->reason)->toBe(DeferralReason::StorageUnavailable);
        app(WorkFinalizer::class)->finish($pubLease1, $pubOutcome1);

        expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Deferred->value)
            ->and(ExecutionFixtures::work($pubWork)->reason_code)->toBe(DeferralReason::StorageUnavailable->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0);

        // 3. Гонка 3b: представление помечено к удалению в окне ПОСЛЕ execute(), до IntelPublicationRepository::preparePublication() -> blocked(extraction_incomplete), 0 активаций в intel.
        Storage::disk($ctx['representation_disk'])->put($ctx['representation_path'], $savedRepBytes);
        $pubLease2 = FinalizeFixtures::rerun($pubWork);
        $pubOutcome2 = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease2));
        expect($pubOutcome2)->toBeInstanceOf(StageSucceeded::class);

        DB::table('prc_document_blobs')->where('id', $ctx['representation_blob_id'])->update([
            'deletion_marked_at' => now(),
            'deletion_generation' => 1,
        ]);
        $pubCompletion2 = app(WorkFinalizer::class)->finish($pubLease2, $pubOutcome2);
        expect($pubCompletion2->status)->toBe(CompletionStatus::Applied)
            ->and($pubCompletion2->state)->toBe(WorkState::Blocked)
            ->and(ExecutionFixtures::work($pubWork)->reason_code)->toBe(BlockedReason::ExtractionIncomplete->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0);

        // 4. Гонка 3c: представление помечено к удалению в БД (deletion_marked_at IS NOT NULL) до TechSpecPublicationHandler -> blocked(extraction_incomplete), 0 публикаций.
        DB::table('prc_process_work')->where('id', $pubWork->value->value)->update([
            'state' => WorkState::Ready->value,
            'reason_code' => null,
            'due_at' => null,
        ]);
        $pubLease3 = FinalizeFixtures::running($pubWork);
        $pubOutcome3 = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease3));
        expect($pubOutcome3)->toBeInstanceOf(StageBlocked::class)
            ->and($pubOutcome3->reason)->toBe(BlockedReason::ExtractionIncomplete);
        app(WorkFinalizer::class)->finish($pubLease3, $pubOutcome3);

        expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Blocked->value)
            ->and(ExecutionFixtures::work($pubWork)->reason_code)->toBe(BlockedReason::ExtractionIncomplete->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0);

        // 5. Негатив: повреждённый / пустой inline-синтез в agelto_intel отклоняется (blocked(chunk_conflict)) и никогда не публикуется.
        DB::table('prc_document_blobs')->where('id', $ctx['representation_blob_id'])->update([
            'deletion_marked_at' => null,
            'deletion_generation' => 0,
        ]);
        DB::table('prc_process_work')->where('id', $pubWork->value->value)->update([
            'state' => WorkState::Ready->value,
            'reason_code' => null,
            'due_at' => null,
        ]);
        DB::connection('intel')->table('intel_document_syntheses')
            ->where('analysis_run_id', $run->id->value)
            ->update(['sections_summary' => '[]']);
        $pubLease4 = FinalizeFixtures::running($pubWork);
        $pubOutcome4 = app(PublicationHandler::class)->execute($pubInput, app(ExecutionContextFactory::class)->open($pubLease4));
        expect($pubOutcome4)->toBeInstanceOf(StageBlocked::class)
            ->and($pubOutcome4->reason)->toBe(BlockedReason::ChunkConflict);
        app(WorkFinalizer::class)->finish($pubLease4, $pubOutcome4);

        expect(ExecutionFixtures::work($pubWork)->state)->toBe(WorkState::Blocked->value)
            ->and(ExecutionFixtures::work($pubWork)->reason_code)->toBe(BlockedReason::ChunkConflict->value)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0)
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-1 · Гонка 4 (замена версии v1 -> v2 во время полёта): старый ответ v1 переходит в Superseded и никогда не перетирает голову v2', function (): void {
    $server = new WireFixture;
    try {
        $ctx = gcRaceBootstrapTechSpec(gcRaceSampleText('v1'), '%PDF-v1-bytes');
        $runV1 = $ctx['run'];
        $doc = $ctx['document'];
        gcRaceRegisterFakeLlm($server, $ctx['llm'], $ctx['period']);

        // 1. v1 проходит Screening и Extraction, и даже PublicationHandler::execute() уже подготовил PublicationCompleted!
        $extWorkV1 = gcRaceCompleteScreening($ctx['screening_work'], $runV1, $server);
        $pubWorkV1 = gcRaceCompleteExtraction($extWorkV1, $runV1, $server, gcRaceValidProposalJson('v1', '4'));
        $pubInputV1 = new PublicationInput($runV1->id, $runV1->recipe->hash, $runV1->generation);
        $pubLeaseV1 = FinalizeFixtures::running($pubWorkV1);
        $pubOutcomeV1 = app(PublicationHandler::class)->execute($pubInputV1, app(ExecutionContextFactory::class)->open($pubLeaseV1));
        expect($pubOutcomeV1)->toBeInstanceOf(StageSucceeded::class);

        // 2. Во время полёта v1 у документа появляется версия v2 (head_generation + 1), которая проходит полный путь и публикуется!
        $versionV2 = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, $runV1->expectedDocumentHeadGeneration, $runV1->documentVersionId),
            DocumentStorageFixtures::upload('%PDF-v2-bytes', $ctx['domain']),
        );
        $repUploadV2 = DocumentStorageFixtures::upload(gcRaceSampleText('v2', '9'), $ctx['domain']);
        $coverage = new RepresentationCoverage(
            CoverageUnit::Page,
            1,
            [new DocumentRange(0, 1)],
            [],
            [new PreparePage(1, PageTextStatus::NativeText)],
            'complete',
        );
        $repIdV2 = app(ProcessTransaction::class)->run(function () use ($ctx, $versionV2, $repUploadV2, $runV1, $coverage): int {
            app(StorageCapacityRepository::class)->lockDomains([$ctx['domain']]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $versionV2->head,
                $repUploadV2,
                $runV1->recipe->preparationHash,
                RepresentationKind::Text,
                'complete',
                'fixture/1',
                'text/plain',
                $coverage,
                [],
            );
        });
        DB::table('prc_documents')->where('id', $doc->id)->update(['status' => 'prepared']);

        $runV2 = new AnalysisRunSnapshot(
            id: LedgerFixtures::uuid(),
            documentVersionId: $versionV2->id,
            representationId: $repIdV2,
            representationHash: $repUploadV2->hash,
            recipe: $runV1->recipe,
            generation: 1,
            expectedDocumentHeadGeneration: $versionV2->head->generation,
            expectedAnalysisGeneration: 2,
            requestedReason: 'tech_spec_v2',
        );
        expect(app(ProcessTransaction::class)->run(
            fn (): bool => app(AnalysisRepository::class)->startPreparedRunLocked($doc->id, $runV2),
        ))->toBeTrue();

        $screeningWorkV2 = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(function () use ($screeningWorkV2, $runV2): void {
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $screeningWorkV2,
                input: new ScreeningInput($runV2->documentVersionId, $runV2->representationHash, $runV2->recipe->hash),
                inputRevision: $runV2->expectedAnalysisGeneration,
                intentId: null,
                cohortKey: 'manual',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });

        $extWorkV2 = gcRaceCompleteScreening($screeningWorkV2, $runV2, $server);
        $pubWorkV2 = gcRaceCompleteExtraction($extWorkV2, $runV2, $server, gcRaceValidProposalJson('v2', '9'));
        $pubLeaseV2 = FinalizeFixtures::running($pubWorkV2);
        $pubOutcomeV2 = app(PublicationHandler::class)->execute(
            new PublicationInput($runV2->id, $runV2->recipe->hash, $runV2->generation),
            app(ExecutionContextFactory::class)->open($pubLeaseV2),
        );
        app(WorkFinalizer::class)->finish($pubLeaseV2, $pubOutcomeV2);

        $activeV2Before = app(IntelSynthesisRepository::class)->findActiveForVersion($versionV2->id);
        expect($activeV2Before)->not->toBeNull()
            ->and($activeV2Before['analysis_run_id']->value)->toBe($runV2->id->value);

        // 3. Теперь финализируется устаревший v1 Publication -> строго Superseded, голова v2 и её синтез не затронуты!
        $completionV1 = app(WorkFinalizer::class)->finish($pubLeaseV1, $pubOutcomeV1);
        expect($completionV1->status)->toBe(CompletionStatus::Applied)
            ->and($completionV1->state)->toBe(WorkState::Superseded)
            ->and(ExecutionFixtures::work($pubWorkV1)->state)->toBe(WorkState::Superseded->value)
            ->and(DB::table('prc_documents')->where('id', $doc->id)->soleValue('current_version_id'))->toBe($versionV2->id)
            ->and(DB::connection('intel')->table('intel_document_syntheses')->where('document_version_id', $runV1->documentVersionId)->where('is_active', true)->count())->toBe(0)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $runV1->documentVersionId)->where('step', 'extraction')->count())->toBe(0)
            ->and(DB::table('prc_analysis_runs')->where('id', $runV1->id->value)->soleValue('publication_status'))->toBe('unpublished');

        $activeV2After = app(IntelSynthesisRepository::class)->findActiveForVersion($versionV2->id);
        expect($activeV2After)->not->toBeNull()
            ->and($activeV2After['synthesis_id']->value)->toBe($activeV2Before['synthesis_id']->value)
            ->and(DB::table('prc_ai_analyses')->where('document_version_id', $versionV2->id)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1)
            ->and(DB::table('llm_budget_reservations')->where('state', 'reserved')->count())->toBe(0);
    } finally {
        $server->stop();
    }
});

test('AC-2 · D02 (живой text + evicted_at IS NOT NULL + deletion_marked_at IS NOT NULL): AnalysisFeeder даёт 0 загрузок/запусков/LLM, ручной rerun без restore_version_id не качает, триггер prc_versions_blob_gate блокирует UPDATE', function (): void {
    $period = FinancialFixtures::reset();
    AiFixtures::storageDomains();
    AiFixtures::ensurePromptsSeeded();
    gcRaceRegisterStages();

    // Включаем автоанализ и автозагрузку на максимум, чтобы доказать: D02-версии гарантированно игнорируются.
    $settings = app(PipelineConcurrencySettings::class);
    $settings->auto_analysis_enabled = true;
    $settings->save();
    DB::table('prc_control_scopes')->where('scope_key', 'documents')->update(['desired_mode' => 'running']);

    $domain = DocumentStorageFixtures::domain(capacity: 2_000_000);
    $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);

    $createD02Doc = function (bool $withExistingScreening) use ($domain, $profile): array {
        $procurement = Procurement::factory()->create(['published_at' => '2026-12-01 10:00:00']);
        app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
            new SourceTargetDefinition(
                'card',
                'download',
                CanonicalOrigin::fromUrl('https://zakupki.gov.ru/'),
                [$profile],
                new OriginBudgetPolicy(600, 1, 2),
            ),
        ]));
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => 'Техническое задание D02.pdf',
            'extension' => 'pdf',
            'source_document_key' => 'eis:d02:'.$procurement->id,
            'source_key_version' => 1,
            'access_schema_version' => 1,
            'access_descriptor_version' => 1,
            'reference_observed_at' => now(),
            'acquisition_cycle_seq' => 1,
            'access_descriptor' => json_encode([
                'url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/d02.pdf?uid='.$procurement->id,
                'expires_at' => null,
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('prc_procurement_documents')->insert([
            'procurement_id' => $procurement->id,
            'document_id' => $doc->id,
            'observed_at' => now(),
        ]);
        $acqKey = ContentHash::of("document-acquisition:{$doc->id}:1");
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeIntent(
            ProcessUuid::derived('document-intent:'.$acqKey->hex),
            $acqKey,
            StageCode::Download,
            new SubjectKey(SubjectKind::Document, $doc->id),
            ContentHash::of('document-reference:v1'),
            LedgerFixtures::hash('access'),
            1,
            1,
            IntentState::Terminal,
        ));

        $version = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload('%PDF-d02-evicted-original-'.$doc->id, $domain),
        );
        $repUpload = DocumentStorageFixtures::upload(gcRaceSampleText('d02-'.$doc->id), $domain);
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $version, $repUpload): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $version->head,
                $repUpload,
                LedgerFixtures::hash('prepare-d02'),
                RepresentationKind::Text,
                'complete',
                'fixture/1',
                'text/plain',
                new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete'),
                [],
            );
        });
        DB::table('prc_documents')->where('id', $doc->id)->update(['status' => 'prepared']);

        $screeningAnalysisId = null;
        if ($withExistingScreening) {
            $priorRun = AiFixtures::pinScreening($repId);
            $decision = new ScreeningDecision(ScreeningDisposition::Retain, ScreeningDecisionReason::KnownTypeNoAnalyzer, false);
            $stored = (new StoredScreeningResult(0.95, 'Техническое задание D02', EstimateCardinality::None, ['тз'], null, 1, $decision))->toArray();
            DB::table('prc_analysis_runs')->where('id', $priorRun->id->value)->update([
                'screening_result' => json_encode($stored, JSON_THROW_ON_ERROR),
                'screening_result_schema_version' => 2,
                'screening_disposition' => 'retain',
            ]);
            $screeningAnalysisId = Analysis::factory()->create([
                'document_version_id' => $version->id,
                'analysis_run_id' => $priorRun->id->value,
                'step' => 'screening',
                'status' => 'succeeded',
                'document_type' => 'tech_spec',
                'result' => $stored,
                'finished_at' => now(),
            ])->id;
        }

        // Эвиктируем ТОЛЬКО оригинал (D02): deletion_marked_at + evicted_at + удалён файл оригинала,
        // а text-представление и его файл остаются живыми!
        Storage::disk($version->blob->disk)->delete($version->blob->objectKey);
        DB::table('prc_document_blobs')->where('id', $version->blob->id->value)->update([
            'deletion_marked_at' => now()->subDay(),
            'evicted_at' => now()->subDay(),
            'deletion_generation' => 1,
        ]);

        return [
            'document' => $doc,
            'version' => $version,
            'rep_id' => $repId,
            'rep_disk' => $repUpload->reservation->disk,
            'rep_key' => $repUpload->reservation->objectKey(),
            'screening_analysis_id' => $screeningAnalysisId,
        ];
    };

    $d02Unanalyzed = $createD02Doc(withExistingScreening: false);
    $d02Screened = $createD02Doc(withExistingScreening: true);

    config()->set('ai.tech_spec.pilot_document_ids', [$d02Unanalyzed['document']->id, $d02Screened['document']->id]);
    app()->forgetInstance(DocumentAnalyzerRegistry::class);

    $intentsBefore = DB::table('prc_operation_intents')->where('stage', StageCode::Download->value)->count();
    $runsBefore = DB::table('prc_analysis_runs')->count();
    $worksBefore = DB::table('prc_process_work')->count();
    $llmCallsBefore = DB::table('llm_provider_calls')->count();

    // 1. AnalysisFeeder::reconcile() (дважды — идемпотентность): 0 авто-скачиваний, 0 запусков, 0 LLM-вызовов.
    $feeder = app(AnalysisFeeder::class);
    expect($feeder->reconcile())->toBe(0)
        ->and($feeder->reconcile())->toBe(0)
        ->and(DB::table('prc_operation_intents')->where('stage', StageCode::Download->value)->count())->toBe($intentsBefore)
        ->and(DB::table('prc_analysis_runs')->count())->toBe($runsBefore)
        ->and(DB::table('prc_process_work')->count())->toBe($worksBefore)
        ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallsBefore);

    // 2. Прямая попытка ensureAnalysisDownloadLocked для D02 без ручной заявки restore_version_id возвращает false.
    expect(app(ProcessTransaction::class)->run(fn (): bool => app(DocumentWorkRepository::class)->ensureAnalysisDownloadLocked(
        $d02Unanalyzed['document']->id,
        ProcessUuid::derived('d02-auto-check:'.$d02Unanalyzed['version']->id),
        $d02Unanalyzed['version']->head->generation,
    )))->toBeFalse();
    expect(DB::table('prc_operation_intents')->where('stage', StageCode::Download->value)->count())->toBe($intentsBefore);

    // 3. Ручной rerun БЕЗ restore_version_id через ManualDocumentAnalysis::reconcile() отклоняется с document_download_unavailable и 0 авто-скачиваний!
    $actor = User::factory()->create();
    $commandId = LedgerFixtures::uuid();
    $manualRunId = ProcessUuid::derived('analysis-command:'.$commandId->value);
    $manualPayload = CanonicalJson::encode([
        'pipeline' => 'document_analysis',
        'document_id' => $d02Screened['document']->id,
        'command_id' => $commandId->value,
        'llm' => AiFixtures::recipe()->llm->json,
    ]);
    app(ProcessTransaction::class)->run(fn () => app(RunStoreRepository::class)->storeRun(
        $manualRunId,
        RunKind::Manual,
        DocumentAnalysisRequestRepository::TRIGGER_PREFIX.$d02Screened['document']->id.':'.$commandId->value,
        null,
        new VersionedPayload($manualPayload, 1),
        $actor->id,
        ProcessUuid::derived('d02-manual-ev:'.$manualRunId->value),
        ProcessUuid::derived('d02-manual-pr:'.$manualRunId->value),
    ));

    expect(app(ManualDocumentAnalysis::class)->reconcile())->toBe(1)
        ->and(DB::table('prc_process_runs')->where('id', $manualRunId->value)->soleValue('discovery_reason_code'))->toBe('document_download_unavailable')
        ->and(DB::table('prc_operation_intents')->where('stage', StageCode::Download->value)->count())->toBe($intentsBefore)
        ->and(DB::table('prc_analysis_runs')->count())->toBe($runsBefore)
        ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallsBefore);

    // 4. Существующий screening и живое text-представление D02 полностью целы.
    $screeningRow = DB::table('prc_ai_analyses')->where('id', $d02Screened['screening_analysis_id'])->sole();
    expect($screeningRow->superseded_at)->toBeNull()
        ->and($screeningRow->document_type)->toBe('tech_spec');
    Storage::disk($d02Unanalyzed['rep_disk'])->assertExists($d02Unanalyzed['rep_key']);
    Storage::disk($d02Screened['rep_disk'])->assertExists($d02Screened['rep_key']);

    // 5. Триггер БД prc_versions_blob_gate физически блокирует UPDATE prc_document_versions (SQLSTATE 23514).
    $gateException = null;
    try {
        DB::update('UPDATE prc_document_versions SET analysis_generation = analysis_generation + 1 WHERE id = ?', [$d02Unanalyzed['version']->id]);
    } catch (QueryException $e) {
        $gateException = $e;
    }
    expect($gateException)->toBeInstanceOf(QueryException::class)
        ->and($gateException?->getCode())->toBe('23514');
});

test('AC-2 · BlobSweep и ArtifactGcRepository никогда не трогают объекты AnalysisPayloadStore на диске intel_s3 и идемпотентны', function (): void {
    Storage::fake('intel_s3');
    config()->set([
        'intel.payload.storage' => AnalysisPayloadStore::MODE_HYBRID_S3,
        'intel.payload.disk' => 'intel_s3',
        'intel.payload.inline_max_bytes' => 64,
    ]);
    app()->forgetInstance(AnalysisPayloadStore::class);
    app()->forgetInstance(IntelSynthesisRepository::class);
    app()->forgetInstance(IntelPublicationRepository::class);

    $server = new WireFixture;
    try {
        $ctx = gcRaceBootstrapTechSpec(gcRaceSampleText('s3-payload'));
        $run = $ctx['run'];
        gcRaceRegisterFakeLlm($server, $ctx['llm'], $ctx['period']);

        // 1. Полный прогон ТЗ в режиме hybrid_s3 -> payload сохранён на отдельном диске intel_s3.
        $extWork = gcRaceCompleteScreening($ctx['screening_work'], $run, $server);
        $pubWork = gcRaceCompleteExtraction($extWork, $run, $server, gcRaceValidProposalJson('s3-payload'));
        $pubLease = FinalizeFixtures::running($pubWork);
        $pubOutcome = app(PublicationHandler::class)->execute(
            new PublicationInput($run->id, $run->recipe->hash, $run->generation),
            app(ExecutionContextFactory::class)->open($pubLease),
        );
        app(WorkFinalizer::class)->finish($pubLease, $pubOutcome);

        $active = app(IntelSynthesisRepository::class)->findActiveForVersion($run->documentVersionId);
        expect($active)->not->toBeNull()
            ->and($active['payload_storage'])->toBe(PayloadStorageCode::S3)
            ->and($active['payload_ref'])->not->toBeNull();
        $intelRef = (string) $active['payload_ref'];
        Storage::disk('intel_s3')->assertExists($intelRef);
        $intelBytesBefore = Storage::disk('intel_s3')->get($intelRef);

        // 2. Создаём старый unreferenced orphan blob на диске документов (documents.disk), чтобы BlobSweep реально выполнил удаление.
        $orphanUpload = DocumentStorageFixtures::upload('orphan-unreferenced-blob-bytes', $ctx['domain']);
        $orphanBlob = app(ProcessTransaction::class)->run(function () use ($ctx, $orphanUpload) {
            app(StorageCapacityRepository::class)->lockDomains([$ctx['domain']]);

            return app(ArtifactRepository::class)->acquireLocked($orphanUpload);
        });
        DB::table('prc_document_blobs')->where('id', $orphanBlob->id->value)->update([
            'verified_at' => now()->subHours(3),
        ]);
        Storage::disk($orphanBlob->disk)->assertExists($orphanBlob->objectKey);

        // 3. Запускаем DocumentBlobs (BlobSweep + ArtifactGcRepository), NonEstimateRepresentations и Representations.
        $firstSweep = app(DocumentBlobs::class)->run(new CleanupContext(new DateTimeImmutable('now'), 0, 100, false));
        app(NonEstimateRepresentations::class)->run(new CleanupContext(new DateTimeImmutable('now'), 0, 100, false));
        app(Representations::class)->run(new CleanupContext(new DateTimeImmutable('now'), 24, 100, false));

        // Orphan на documents.disk удалён, а объект AnalysisPayloadStore на intel_s3 полностью сохранился!
        expect($firstSweep->deleted)->toBe(1);
        Storage::disk($orphanBlob->disk)->assertMissing($orphanBlob->objectKey);
        Storage::disk('intel_s3')->assertExists($intelRef);
        expect(Storage::disk('intel_s3')->get($intelRef))->toBe($intelBytesBefore);

        $durableAfterFirst = (int) DB::table('prc_storage_domains')->where('id', $ctx['domain']->value)->soleValue('accounted_durable_bytes');

        // 4. Повторный запуск GC идемпотентен: 0 удалений, 0 дрейфа резервов, payload из intel_s3 читается без ошибок.
        $secondSweep = app(DocumentBlobs::class)->run(new CleanupContext(new DateTimeImmutable('now'), 0, 100, false));
        expect($secondSweep->deleted)->toBe(0)
            ->and((int) DB::table('prc_storage_domains')->where('id', $ctx['domain']->value)->soleValue('accounted_durable_bytes'))->toBe($durableAfterFirst);

        $reloaded = app(IntelSynthesisRepository::class)->findActiveForVersion($run->documentVersionId);
        expect($reloaded)->not->toBeNull()
            ->and($reloaded['payload']['schema'] ?? null)->toBe('document-extraction/1')
            ->and($reloaded['sections'])->toHaveCount(1);
    } finally {
        $server->stop();
    }
});
