<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Ai\Execution\PublicationCompleted;
use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Ai\Extraction\DocumentExtractionEnvelope;
use App\Dto\Procurement\Ai\Extraction\IntelPointerProjection;
use App\Dto\Procurement\Ai\Extraction\StoredExtractionResult;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Storage\PayloadStorageCode;
use App\Enums\Procurement\Intelligence\Storage\PiiStateCode;
use App\Enums\Procurement\Intelligence\Storage\SectionRoleCode;
use App\Enums\Procurement\Intelligence\Storage\SectionStatusCode;
use App\Enums\Procurement\Intelligence\Storage\SourceChannelCode;
use App\Enums\Procurement\Intelligence\Storage\SubjectKindCode;
use App\Enums\Procurement\Intelligence\Storage\SynthesisStateCode;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\CompletionStatus;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Ai\Analyses\Pages\ViewAnalysis;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisResultProjectionRepository;
use App\Repositories\Procurement\Ai\Reuse\AnalysisReuseRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository;
use App\Repositories\Procurement\Intelligence\Synthesis\IntelSynthesisRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Contracts\DocumentAnalyzerRegistry;
use App\Services\Procurement\Contracts\Dto\AnalysisSummary;
use App\Services\Procurement\Contracts\SupportsAnalysisPipeline;
use App\Services\Procurement\Extraction\AnalysisReuseService;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use App\Services\Procurement\Extraction\Publication\PublicationHandler;
use App\Services\Procurement\Extraction\Publication\PublicationStageCodec;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Intelligence\Storage\AnalysisPayloadStore;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Contracts\StageResultRepository;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Carbon\CarbonImmutable;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

use function Pest\Laravel\actingAs;

uses(RefreshesIntelDatabase::class, WithoutTestTransaction::class);

pest()->group('structured-extraction-contract', 'analysis-execution');

beforeEach(function (): void {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    IntelPublicationRepository::clearPreparedCache();
});

function techSpecEnvelope(string $itemLabel = 'Насос ЦНС 180-128'): DocumentExtractionEnvelope
{
    return new DocumentExtractionEnvelope(
        sections: [
            [
                'role' => 'tech_spec',
                'fragment_span' => ['part_start' => 0, 'part_end' => 3],
                'schema' => 'tech-spec-proposal/2',
                'status' => 'accepted',
                'null_reason' => null,
                'payload' => [
                    'claims' => [
                        ['item' => $itemLabel, 'quantity' => 2, 'unit' => 'шт'],
                        ['item' => 'Кабель ВВГнг 3х2.5', 'quantity' => 150, 'unit' => 'м'],
                    ],
                    'issues' => [],
                ],
                'prompt_version' => 'extraction:tech_spec_proposal_v2@1',
                'span_hash' => ContentHash::of('span:tech-spec:0-3')->hex,
                'claims_count' => 2,
                'issues_count' => 0,
            ],
            [
                'role' => 'marketplace_offer',
                'fragment_span' => ['page' => 4],
                'schema' => 'marketplace-offer/1',
                'status' => 'empty',
                'null_reason' => 'not_stated',
                'payload' => null,
                'prompt_version' => 'extraction:marketplace_offer_v1@1',
                'span_hash' => ContentHash::of('span:marketplace:4')->hex,
                'source_channel' => 'ozon',
                'claims_count' => 0,
                'issues_count' => 0,
            ],
        ],
        coverage: ['parts_read' => 4, 'parts_total' => 4, 'complete' => true],
        sourceObservedAt: '2026-12-20T10:15:30Z',
    );
}

/**
 * Регистрирует тестовый TechSpec-пайплайн с реальным IntelPublicationRepository в AnalysisStageRouter.
 */
function registerTechSpecIntelPipeline(?IntelPublicationRepository $publicationRepository = null): IntelPublicationRepository
{
    $repo = $publicationRepository ?? app(IntelPublicationRepository::class);
    $noopHandler = new class implements StageHandler
    {
        public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
        {
            throw new LogicException('Not invoked directly in publication fixture.');
        }
    };

    $pipeline = new class($noopHandler, $repo) implements SupportsAnalysisPipeline
    {
        public function __construct(
            private readonly StageHandler $handler,
            private readonly StageResultRepository $results,
        ) {}

        public function hasExtraction(): bool
        {
            return true;
        }

        public function dispatchExtraction(int $documentId): void {}

        public function promptSteps(): array
        {
            return [];
        }

        public function purposes(): array
        {
            return [];
        }

        public function summarize(Analysis $analysis): AnalysisSummary
        {
            return new AnalysisSummary('Техническое задание');
        }

        public function tasks(Closure $prompt): array
        {
            return [];
        }

        public function usesWindowPlan(): bool
        {
            return false;
        }

        public function handler(StageCode $stage): StageHandler
        {
            return $this->handler;
        }

        public function results(StageCode $stage): StageResultRepository
        {
            return $this->results;
        }
    };

    app()->instance($pipeline::class, $pipeline);
    config(['ai.analyzers' => [
        ...config('ai.analyzers', []),
        AiDocumentType::TechSpec->value => $pipeline::class,
    ]]);
    app()->instance(DocumentAnalyzerRegistry::class, new DocumentAnalyzerRegistry(app()));

    return $repo;
}

/**
 * Создаёт прогон `tech_spec` (`screening_disposition = 'extract'`) и готовую работу `publication`
 * с уже записанным кандидатом в `agelto_intel`.
 *
 * @return array{
 *     work: WorkId,
 *     lease: ExecutionLease,
 *     run: AnalysisRunSnapshot,
 *     input: PublicationInput,
 *     completed: PublicationCompleted,
 *     epoch_month: string,
 *     synthesis_id: ProcessUuid,
 *     procurement_id: int,
 *     document_id: int
 * }
 */
function prepareTechSpecPublication(
    ?DocumentExtractionEnvelope $envelope = null,
    ?IntelSynthesisRepository $syntheses = null,
    ?IntelPublicationRepository $publicationRepo = null,
    bool $forceExternalPayload = false,
): array {
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;

    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => CanonicalJson::encode([
            'document_type' => AiDocumentType::TechSpec->value,
            'confidence' => 0.97,
            'summary' => 'Техническое задание на поставку насосного оборудования',
            'estimate_cardinality' => 'none',
            'tags' => ['тз', 'насосы'],
        ]),
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'extract',
    ]);

    $docRow = DB::table('prc_document_versions as v')
        ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
        ->where('v.id', $run->documentVersionId)
        ->select(['d.id as document_id', 'd.procurement_id'])
        ->sole();

    $epochMonth = CarbonImmutable::now('UTC')->startOfMonth()->format('Y-m-d');
    $envelope ??= techSpecEnvelope();
    $syntheses ??= app(IntelSynthesisRepository::class);

    $candidate = $syntheses->upsertCandidate(
        epochMonth: $epochMonth,
        subjectKind: SubjectKindCode::Procurement,
        subjectId: (int) ($docRow->procurement_id ?? $docRow->document_id),
        procurementId: $docRow->procurement_id !== null ? (int) $docRow->procurement_id : null,
        lotId: null,
        documentId: (int) $docRow->document_id,
        documentVersionId: $run->documentVersionId,
        contentSha256: ContentHash::of('tech-spec-source-bytes'),
        analysisRunId: $run->id,
        recipeHash: $run->recipe->hash,
        envelope: $envelope,
        piiState: PiiStateCode::Redacted,
        redactorVersion: 1,
        forceExternalPayload: $forceExternalPayload,
    );

    registerTechSpecIntelPipeline($publicationRepo);

    $router = new AnalysisStageRouter(app(AnalysisRepository::class), app(DocumentAnalyzerRegistry::class));
    $registry = new StageRegistry;
    $registry->register(StageCode::Extraction, ExtractionRuntimeFixtures::VERSION);
    $registry->bindFinalization(StageCode::Extraction, new ExtractionStageCodec, $router);
    $registry->bindHandler(StageCode::Extraction, app(ExtractionHandler::class));
    $registry->register(StageCode::Publication, ExtractionRuntimeFixtures::VERSION);
    $registry->bindFinalization(StageCode::Publication, new PublicationStageCodec, $router);
    $registry->bindHandler(StageCode::Publication, app(PublicationHandler::class));
    app()->instance(StageRegistry::class, $registry);

    $pubInput = new PublicationInput($run->id, $run->recipe->hash, $run->generation);
    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($workId, $pubInput, $run): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: $pubInput,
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

    $lease = FinalizeFixtures::running($workId);
    $completed = new PublicationCompleted(
        runId: $run->id,
        recipeHash: $run->recipe->hash,
        generation: $run->generation,
        digest: new ContentHash($candidate['payload']->sha256),
    );

    return [
        'work' => $workId,
        'lease' => $lease,
        'run' => $run,
        'input' => $pubInput,
        'completed' => $completed,
        'epoch_month' => $epochMonth,
        'synthesis_id' => $candidate['synthesis_id'],
        'procurement_id' => (int) ($docRow->procurement_id ?? 0),
        'document_id' => (int) $docRow->document_id,
    ];
}

test('AC-1: D03 публикация пишет полный синтез в agelto_intel и компактный intel-pointer/1 (< 1 КБ) в prc_ai_analyses без prc_estimates и prc_analysis_promotions', function (): void {
    $syntheses = app(IntelSynthesisRepository::class);
    $fixture = prepareTechSpecPublication(syntheses: $syntheses);
    $run = $fixture['run'];

    // Повторный upsertCandidate полностью идемпотентен по (epoch_month, document_version_id, analysis_run_id).
    $reupserted = $syntheses->upsertCandidate(
        epochMonth: $fixture['epoch_month'],
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $fixture['procurement_id'] ?: $fixture['document_id'],
        procurementId: $fixture['procurement_id'] ?: null,
        lotId: null,
        documentId: $fixture['document_id'],
        documentVersionId: $run->documentVersionId,
        contentSha256: ContentHash::of('tech-spec-source-bytes'),
        analysisRunId: $run->id,
        recipeHash: $run->recipe->hash,
        envelope: techSpecEnvelope(),
        piiState: PiiStateCode::Redacted,
    );
    expect($reupserted['synthesis_id']->value)->toBe($fixture['synthesis_id']->value)
        ->and($reupserted['state'])->toBe(SynthesisStateCode::Candidate)
        ->and($reupserted['is_active'])->toBeFalse()
        ->and(DB::connection('intel')->table('intel_document_syntheses')->count())->toBe(1)
        ->and(DB::connection('intel')->table('intel_document_sections')->count())->toBe(2);

    // Финализация через реальный WorkFinalizer -> AnalysisStageRouter -> IntelPublicationRepository.
    $completion = app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed']));

    expect($completion->status)->toBe(CompletionStatus::Applied)
        ->and($completion->state)->toBe(WorkState::Succeeded)
        ->and(ExecutionFixtures::work($fixture['work'])->state)->toBe('succeeded')
        ->and(DB::table('prc_estimates')->count())->toBe(0)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->soleValue('publication_status'))->toBe('published')
        ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('published_analysis_run_id'))->toBe($run->id->value);

    // Проверяем компактную квитанцию intel-pointer/1 (< 1 КБ) в agelto.prc_ai_analyses.
    $analysisRow = DB::table('prc_ai_analyses')
        ->where('document_version_id', $run->documentVersionId)
        ->where('step', 'extraction')
        ->whereNull('superseded_at')
        ->sole();

    $rawPointerJson = (string) $analysisRow->result;
    expect($analysisRow->document_type)->toBe(AiDocumentType::TechSpec->value)
        ->and(strlen($rawPointerJson))->toBeLessThan(IntelPointerProjection::MAX_JSON_BYTES);

    $pointer = IntelPointerProjection::fromJson($rawPointerJson);
    expect($pointer->schema)->toBe('intel-pointer/1')
        ->and($pointer->synthesisId->value)->toBe($fixture['synthesis_id']->value)
        ->and($pointer->epochMonth)->toBe($fixture['epoch_month'])
        ->and($pointer->documentType)->toBe(AiDocumentType::TechSpec)
        ->and($pointer->schemaVersion)->toBe(DocumentExtractionEnvelope::SCHEMA_VERSION)
        ->and($pointer->payloadSha256->hex)->toBe($fixture['completed']->digest->hex)
        ->and($pointer->piiState)->toBe(PiiStateCode::Redacted)
        ->and($pointer->sectionsSummary)->toHaveCount(2);

    // Проверяем чтение активного синтеза + секций + verified payload из agelto_intel.
    $active = $syntheses->findActiveForVersion($run->documentVersionId, $fixture['epoch_month']);
    expect($active)->not->toBeNull()
        ->and($active['synthesis_id']->value)->toBe($fixture['synthesis_id']->value)
        ->and($active['state'])->toBe(SynthesisStateCode::Active)
        ->and($active['is_active'])->toBeTrue()
        ->and($active['published_at'])->not->toBeNull()
        ->and($active['core_analysis_id'])->toBe((int) $analysisRow->id)
        ->and($active['sections'])->toHaveCount(2)
        ->and($active['sections'][0]['role'])->toBe(SectionRoleCode::TechSpec)
        ->and($active['sections'][0]['status'])->toBe(SectionStatusCode::Accepted)
        ->and($active['sections'][0]['claims_count'])->toBe(2)
        ->and($active['sections'][1]['role'])->toBe(SectionRoleCode::MarketplaceOffer)
        ->and($active['sections'][1]['source_channel'])->toBe(SourceChannelCode::Ozon)
        ->and($active['payload'])->toBeArray()
        ->and($active['payload']['schema'])->toBe('document-extraction/1');

    // Проверяем авто-компактизацию IntelPointerProjection::fromSynthesis при большом числе секций (< 1 КБ).
    $manySections = [];
    for ($i = 0; $i < 25; $i++) {
        $manySections[] = [
            'role' => 'tech_spec',
            'schema' => "tech-spec-section-{$i}/1",
            'status' => 'accepted',
            'claims_count' => 1,
            'issues_count' => 0,
        ];
    }
    $compacted = IntelPointerProjection::fromSynthesis(
        synthesisId: $fixture['synthesis_id'],
        epochMonth: $fixture['epoch_month'],
        documentType: AiDocumentType::TechSpec,
        schemaVersion: DocumentExtractionEnvelope::SCHEMA_VERSION,
        sectionsSummary: $manySections,
        payloadSha256: $fixture['completed']->digest,
    );
    expect(strlen($compacted->toJson()))->toBeLessThan(IntelPointerProjection::MAX_JSON_BYTES);
});

test('AC-1 + AC-2: hybrid_s3 публикует внешний zstd payload и переводит работу в deferred(dependency_unavailable) при недоступности S3 без активации в intel', function (): void {
    Storage::fake('intel_s3_test');
    $store = new AnalysisPayloadStore(
        storageMode: AnalysisPayloadStore::MODE_HYBRID_S3,
        diskName: 'intel_s3_test',
        inlineMaxBytes: 64,
        diskResolver: static fn (string $disk) => Storage::disk($disk),
    );
    $syntheses = new IntelSynthesisRepository($store);
    $pubRepo = new IntelPublicationRepository(
        syntheses: $syntheses,
        analyses: app(AnalysisRepository::class),
        projection: app(AnalysisResultProjectionRepository::class),
        clock: app(ProcessClock::class),
    );

    $fixture = prepareTechSpecPublication(
        syntheses: $syntheses,
        publicationRepo: $pubRepo,
        forceExternalPayload: true,
    );

    $candidate = $syntheses->findCandidateForRun($fixture['run']->documentVersionId, $fixture['run']->id);
    expect($candidate)->not->toBeNull()
        ->and($candidate['payload_storage'])->toBe(PayloadStorageCode::S3)
        ->and($candidate['payload_ref'])->not->toBeNull();

    // Удаляем объект в S3 -> имитация недоступности S3 в preparePublication().
    $savedBytes = Storage::disk('intel_s3_test')->get((string) $candidate['payload_ref']);
    Storage::disk('intel_s3_test')->delete((string) $candidate['payload_ref']);

    $deferred = app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed']));
    expect($deferred->status)->toBe(CompletionStatus::Applied)
        ->and($deferred->state)->toBe(WorkState::Deferred)
        ->and(ExecutionFixtures::work($fixture['work'])->reason_code)->toBe(DeferralReason::DependencyUnavailable->value)
        ->and(DB::table('prc_process_attempts')->where('work_id', $fixture['work']->value->value)->whereNotNull('fault_signature')->count())->toBe(0)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(0)
        ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0);

    // Восстанавливаем объект в S3 и повторяем доставку -> идемпотентный успех.
    Storage::disk('intel_s3_test')->put((string) $candidate['payload_ref'], (string) $savedBytes);
    $retryLease = FinalizeFixtures::rerun($fixture['work']);
    $done = app(WorkFinalizer::class)->finish($retryLease, new StageSucceeded($fixture['completed']));

    expect($done->status)->toBe(CompletionStatus::Applied)
        ->and($done->state)->toBe(WorkState::Succeeded);

    $active = $syntheses->findActiveForVersion($fixture['run']->documentVersionId);
    expect($active)->not->toBeNull()
        ->and($active['payload_storage'])->toBe(PayloadStorageCode::S3)
        ->and($active['payload']['schema'])->toBe('document-extraction/1');
});

test('AC-2: недоступность DB::connection(intel) в preparePublication переводит работу в deferred(dependency_unavailable) без handler_fault и повторного LLM, а повтор после восстановления идемпотентен', function (): void {
    $fixture = prepareTechSpecPublication();
    $run = $fixture['run'];
    $llmCallsBefore = DB::table('llm_provider_calls')->count();

    $originalConfig = config('database.connections.intel');
    config(['database.connections.intel' => [
        ...$originalConfig,
        'host' => '127.0.0.1',
        'port' => 1,
        'connect_timeout' => 1,
    ]]);
    DB::purge('intel');

    try {
        $result = app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed']));
    } finally {
        config(['database.connections.intel' => $originalConfig]);
        DB::purge('intel');
    }

    $workRow = ExecutionFixtures::work($fixture['work']);
    expect($result->status)->toBe(CompletionStatus::Applied)
        ->and($result->state)->toBe(WorkState::Deferred)
        ->and($workRow->state)->toBe('deferred')
        ->and($workRow->reason_code)->toBe(DeferralReason::DependencyUnavailable->value)
        ->and($workRow->due_at)->not->toBeNull()
        ->and(DB::table('prc_process_attempts')->where('work_id', $fixture['work']->value->value)->whereNotNull('fault_signature')->count())->toBe(0)
        ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0)
        ->and(DB::table('prc_estimates')->count())->toBe(0)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(0)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->soleValue('publication_status'))->toBe('unpublished')
        ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('published_analysis_run_id'))->toBeNull()
        ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallsBefore);

    // Восстанавливаем соединение intel и повторяем доставку той же работы: 0 повторных LLM-вызовов, чистая публикация.
    $retryLease = FinalizeFixtures::rerun($fixture['work']);
    $retryResult = app(WorkFinalizer::class)->finish($retryLease, new StageSucceeded($fixture['completed']));

    expect($retryResult->status)->toBe(CompletionStatus::Applied)
        ->and($retryResult->state)->toBe(WorkState::Succeeded)
        ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->soleValue('publication_status'))->toBe('published')
        ->and(DB::table('prc_document_versions')->where('id', $run->documentVersionId)->soleValue('published_analysis_run_id'))->toBe($run->id->value)
        ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run->documentVersionId)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1)
        ->and(DB::table('prc_estimates')->count())->toBe(0)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(0)
        ->and(DB::table('llm_provider_calls')->count())->toBe($llmCallsBefore)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(1);
});

test('Конкурентность: частичный сбой (intel активирован, TX agelto откатился) идемпотентно завершается при повторной доставке без дублей', function (): void {
    $fixture = prepareTechSpecPublication();
    $run = $fixture['run'];

    DB::unprepared("CREATE FUNCTION fixture_intel_pub_reject() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'agelto journal rollback'; END $$");
    DB::unprepared('CREATE TRIGGER fixture_intel_pub_reject BEFORE INSERT ON prc_process_transitions FOR EACH ROW EXECUTE FUNCTION fixture_intel_pub_reject()');
    try {
        expect(fn () => app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed'])))
            ->toThrow(QueryException::class, 'agelto journal rollback');

        // intel уже активирован, но TX agelto полностью откатился.
        expect(DB::connection('intel')->table('intel_document_syntheses')->where('id', $fixture['synthesis_id']->value)->soleValue('is_active'))->toBeTrue()
            ->and(DB::table('prc_ai_analyses')->where('step', 'extraction')->count())->toBe(0)
            ->and(DB::table('prc_analysis_runs')->where('id', $run->id->value)->soleValue('publication_status'))->toBe('unpublished')
            ->and(ExecutionFixtures::work($fixture['work'])->state)->toBe('running');
    } finally {
        DB::unprepared('DROP TRIGGER fixture_intel_pub_reject ON prc_process_transitions');
        DB::unprepared('DROP FUNCTION fixture_intel_pub_reject()');
    }

    // Повторная доставка после сброса in-memory кеша (как после перезапуска воркера) идемпотентно находит уже активную запись в intel.
    IntelPublicationRepository::clearPreparedCache();
    $redelivery = app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed']));

    expect($redelivery->status)->toBe(CompletionStatus::Applied)
        ->and($redelivery->state)->toBe(WorkState::Succeeded)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(1)
        ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run->documentVersionId)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1)
        ->and(DB::table('prc_estimates')->count())->toBe(0)
        ->and(DB::table('prc_analysis_promotions')->count())->toBe(0);
});

test('Конкурентность: гонка 2 публикаций на один document_version_id гарантирует <= 1 активного синтеза в intel и 1 активный указатель в agelto', function (): void {
    $syntheses = app(IntelSynthesisRepository::class);
    $fixture = prepareTechSpecPublication(syntheses: $syntheses);
    $run1 = $fixture['run'];

    // 1. Два конкурентных финализатора одной работы: один applied, второй lost_ownership, 1 активный синтез в intel.
    $payload = base64_encode(serialize([$fixture['lease'], new StageSucceeded($fixture['completed'])]));
    $code = <<<'PHP'
        $repo = app(\App\Repositories\Procurement\Intelligence\Synthesis\IntelPublicationRepository::class);
        $noop = new class implements \App\Services\Procurement\Process\Contracts\StageHandler {
            public function execute(\App\Dto\Procurement\Process\Inputs\WorkInput $input, \App\Dto\Procurement\Process\Execution\ExecutionContext $execution): \App\Dto\Procurement\Process\Outcomes\StageOutcome {
                throw new \LogicException('noop');
            }
        };
        $pipeline = new class($noop, $repo) implements \App\Services\Procurement\Contracts\SupportsAnalysisPipeline {
            public function __construct(private readonly \App\Services\Procurement\Process\Contracts\StageHandler $h, private readonly \App\Services\Procurement\Process\Contracts\StageResultRepository $r) {}
            public function hasExtraction(): bool { return true; }
            public function dispatchExtraction(int $documentId): void {}
            public function promptSteps(): array { return []; }
            public function purposes(): array { return []; }
            public function summarize(\App\Models\Procurement\Ai\Analysis $analysis): \App\Services\Procurement\Contracts\Dto\AnalysisSummary { return new \App\Services\Procurement\Contracts\Dto\AnalysisSummary('ТЗ'); }
            public function tasks(\Closure $prompt): array { return []; }
            public function usesWindowPlan(): bool { return false; }
            public function handler(\App\Enums\Procurement\Process\Core\StageCode $stage): \App\Services\Procurement\Process\Contracts\StageHandler { return $this->h; }
            public function results(\App\Enums\Procurement\Process\Core\StageCode $stage): \App\Services\Procurement\Process\Contracts\StageResultRepository { return $this->r; }
        };
        app()->instance($pipeline::class, $pipeline);
        config(['ai.analyzers' => [...config('ai.analyzers', []), \App\Enums\Procurement\Ai\AiDocumentType::TechSpec->value => $pipeline::class]]);
        $analyzerRegistry = new \App\Services\Procurement\Contracts\DocumentAnalyzerRegistry(app());
        app()->instance(\App\Services\Procurement\Contracts\DocumentAnalyzerRegistry::class, $analyzerRegistry);
        $router = new \App\Services\Procurement\Extraction\Orchestration\AnalysisStageRouter(app(\App\Repositories\Procurement\Ai\AnalysisRepository::class), $analyzerRegistry);
        $registry = new \App\Services\Procurement\Process\Execution\StageRegistry;
        $registry->register(\App\Enums\Procurement\Process\Core\StageCode::Extraction, \Tests\Support\ProcessCore\ExtractionRuntimeFixtures::VERSION);
        $registry->bindFinalization(\App\Enums\Procurement\Process\Core\StageCode::Extraction, new \App\Services\Procurement\Extraction\Orchestration\ExtractionStageCodec, $router);
        $registry->bindHandler(\App\Enums\Procurement\Process\Core\StageCode::Extraction, app(\App\Services\Procurement\Extraction\Orchestration\ExtractionHandler::class));
        $registry->register(\App\Enums\Procurement\Process\Core\StageCode::Publication, \Tests\Support\ProcessCore\ExtractionRuntimeFixtures::VERSION);
        $registry->bindFinalization(\App\Enums\Procurement\Process\Core\StageCode::Publication, new \App\Services\Procurement\Extraction\Publication\PublicationStageCodec, $router);
        $registry->bindHandler(\App\Enums\Procurement\Process\Core\StageCode::Publication, app(\App\Services\Procurement\Extraction\Publication\PublicationHandler::class));
        app()->instance(\App\Services\Procurement\Process\Execution\StageRegistry::class, $registry);
    PHP;
    $workerCode = $code
        .'[$lease,$outcome]=unserialize(base64_decode('.var_export($payload, true).'));'
        .'$res=app(\App\Services\Procurement\Process\Execution\WorkFinalizer::class)->finish($lease,$outcome);'
        .'return ["status"=>$res->status->value,"pid"=>\Illuminate\Support\Facades\DB::selectOne("SELECT pg_backend_pid() AS id")->id];';

    $race = ConcurrentTransactions::concurrently(['first' => $workerCode, 'second' => $workerCode]);
    $statuses = [$race['first']['status'], $race['second']['status']];
    sort($statuses);

    expect($statuses)->toBe(['applied', 'lost_ownership'])
        ->and($race['first']['pid'])->not->toBe($race['second']['pid'])
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(1)
        ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run1->documentVersionId)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1);

    // 2. Второй прогон для того же document_version_id атомарно замещает первый (state=3, is_active=false) и активирует себя.
    $run2 = new AnalysisRunSnapshot(
        id: LedgerFixtures::uuid(),
        documentVersionId: $run1->documentVersionId,
        representationId: $run1->representationId,
        representationHash: $run1->representationHash,
        recipe: $run1->recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $run1->expectedDocumentHeadGeneration,
        expectedAnalysisGeneration: $run1->expectedAnalysisGeneration + 1,
        requestedReason: 'rerun-tech-spec',
        supersedesRunId: $run1->id,
    );
    app(ProcessTransaction::class)->run(function () use ($run2): void {
        app(AnalysisRepository::class)->storeRunLocked($run2);
        DB::table('prc_analysis_runs')->where('id', $run2->id->value)->update([
            'screening_result' => CanonicalJson::encode([
                'document_type' => AiDocumentType::TechSpec->value,
                'confidence' => 0.99,
                'summary' => 'ТЗ v2',
                'estimate_cardinality' => 'none',
                'tags' => ['тз'],
            ]),
            'screening_result_schema_version' => 2,
            'screening_disposition' => 'extract',
        ]);
    });

    $candidate2 = $syntheses->upsertCandidate(
        epochMonth: $fixture['epoch_month'],
        subjectKind: SubjectKindCode::Procurement,
        subjectId: $fixture['procurement_id'] ?: $fixture['document_id'],
        procurementId: $fixture['procurement_id'] ?: null,
        lotId: null,
        documentId: $fixture['document_id'],
        documentVersionId: $run2->documentVersionId,
        contentSha256: ContentHash::of('tech-spec-source-bytes'),
        analysisRunId: $run2->id,
        recipeHash: $run2->recipe->hash,
        envelope: techSpecEnvelope('Насос ЦНС 300-180 (обновлённый)'),
        piiState: PiiStateCode::Clean,
    );

    $work2 = new WorkId(LedgerFixtures::uuid());
    $pubInput2 = new PublicationInput($run2->id, $run2->recipe->hash, $run2->generation);
    app(ProcessTransaction::class)->run(function () use ($work2, $pubInput2, $run2): void {
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $work2,
            input: $pubInput2,
            inputRevision: $run2->expectedDocumentHeadGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: null,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });
    $lease2 = FinalizeFixtures::running($work2);
    $completed2 = new PublicationCompleted($run2->id, $run2->recipe->hash, $run2->generation, new ContentHash($candidate2['payload']->sha256));

    $res2 = app(WorkFinalizer::class)->finish($lease2, new StageSucceeded($completed2));
    expect($res2->status)->toBe(CompletionStatus::Applied)
        ->and($res2->state)->toBe(WorkState::Succeeded)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('id', $fixture['synthesis_id']->value)->soleValue('state'))->toBe(SynthesisStateCode::Superseded->value)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('id', $fixture['synthesis_id']->value)->soleValue('is_active'))->toBeFalse()
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('id', $candidate2['synthesis_id']->value)->soleValue('state'))->toBe(SynthesisStateCode::Active->value)
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('id', $candidate2['synthesis_id']->value)->soleValue('is_active'))->toBeTrue()
        ->and(DB::connection('intel')->table('intel_document_syntheses')->where('is_active', true)->count())->toBe(1)
        ->and(DB::table('prc_ai_analyses')->where('document_version_id', $run2->documentVersionId)->where('step', 'extraction')->whereNull('superseded_at')->count())->toBe(1)
        ->and(DB::table('prc_document_versions')->where('id', $run2->documentVersionId)->soleValue('published_analysis_run_id'))->toBe($run2->id->value);

    // 3. Partial UNIQUE index в intel физически запрещает иметь 2 активных синтеза одновременно.
    expect(fn () => DB::connection('intel')->update(
        'UPDATE intel_document_syntheses SET is_active = true, state = ? WHERE epoch_month = ? AND id = ?',
        [SynthesisStateCode::Active->value, $fixture['epoch_month'], $fixture['synthesis_id']->value],
    ))->toThrow(QueryException::class);
});

test('AC-3 (D04 риск #1): AnalysisResultProjectionRepository::readProjection ветвится по всем 4 схемам и отклоняет неизвестный schema', function (): void {
    [, , $window] = ExtractionRuntimeFixtures::work();
    $run = $window->run;
    $projection = app(AnalysisResultProjectionRepository::class);

    // 1. Legacy flat
    $legacyId = DB::table('prc_ai_analyses')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'analysis_run_id' => $run->id->value,
        'document_version_id' => $run->documentVersionId,
        'step' => AnalysisStep::Extraction->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::Estimate->value,
        'result' => CanonicalJson::encode(['legacy_total' => 12345, 'items' => []]),
        'superseded_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $readLegacy = $projection->readProjection($legacyId);
    expect($readLegacy)->not->toBeNull()
        ->and($readLegacy['format'])->toBe('legacy_flat')
        ->and($readLegacy['schema'])->toBeNull()
        ->and($readLegacy['legacy'])->toBe(['items' => [], 'legacy_total' => 12345]);

    // 2. StoredExtractionResult v3
    $v3Id = app(ProcessTransaction::class)->run(fn (): int => $projection->activateExtractionLocked(
        $run,
        ContentHash::of('estimate-digest-v3'),
        LedgerFixtures::uuid(),
    ));
    $readV3 = $projection->readProjection($v3Id);
    expect($readV3)->not->toBeNull()
        ->and($readV3['format'])->toBe('stored_extraction_v3')
        ->and($readV3['extraction'])->toBeInstanceOf(StoredExtractionResult::class)
        ->and($readV3['extraction']->publicationDigest->hex)->toBe(ContentHash::of('estimate-digest-v3')->hex);

    // 3. DocumentExtractionEnvelope (document-extraction/1)
    $envelope = techSpecEnvelope();
    $envelopeId = DB::table('prc_ai_analyses')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'analysis_run_id' => $run->id->value,
        'document_version_id' => $run->documentVersionId,
        'step' => AnalysisStep::Extraction->value,
        'status' => AnalysisStatus::Succeeded->value,
        'document_type' => AiDocumentType::TechSpec->value,
        'result' => $envelope->toJson(),
        'superseded_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $readEnvelope = $projection->readProjection($envelopeId);
    expect($readEnvelope)->not->toBeNull()
        ->and($readEnvelope['format'])->toBe('document_extraction_v1')
        ->and($readEnvelope['schema'])->toBe(DocumentExtractionEnvelope::SCHEMA_VERSION)
        ->and($readEnvelope['envelope'])->toEqual($envelope);

    // 4. IntelPointerProjection (intel-pointer/1) через activateIntelPointerLocked
    $pointer = new IntelPointerProjection(
        synthesisId: LedgerFixtures::uuid(),
        epochMonth: '2026-12-01',
        documentType: AiDocumentType::TechSpec,
        schemaVersion: DocumentExtractionEnvelope::SCHEMA_VERSION,
        sectionsSummary: [[
            'role' => 'tech_spec',
            'schema' => 'tech-spec-proposal/2',
            'status' => 'accepted',
            'claims_count' => 2,
            'issues_count' => 0,
        ]],
        payloadSha256: $envelope->sha256(),
        piiState: PiiStateCode::Clean,
    );
    $pointerId = app(ProcessTransaction::class)->run(fn (): int => $projection->activateIntelPointerLocked(
        $run,
        AiDocumentType::TechSpec,
        $pointer,
        LedgerFixtures::uuid(),
    ));
    $readPointer = $projection->readActiveProjection($run->documentVersionId, AnalysisStep::Extraction);
    expect($readPointer)->not->toBeNull()
        ->and($readPointer['analysis_id'])->toBe($pointerId)
        ->and($readPointer['format'])->toBe('intel_pointer_v1')
        ->and($readPointer['schema'])->toBe(IntelPointerProjection::SCHEMA)
        ->and($readPointer['pointer'])->toEqual($pointer);

    // 5. Негатив: неизвестная схема бросает InvalidArgumentException.
    expect(fn () => AnalysisResultProjectionRepository::decodeProjectionPayload(['schema' => 'unknown-format/99']))
        ->toThrow(InvalidArgumentException::class);
});

test('AC-3 (D04 риск #2): AnalysisReuseService отказывает в extract-reuse для TechSpec и учитывает section_manifest / prompt versions в ключе reuse', function (): void {
    DocumentStorageFixtures::reset();
    AiFixtures::storageDomains();
    $domain = DocumentStorageFixtures::domain();
    $base = AiFixtures::recipe();
    $estimateRecipe = (new AnalysisRecipeFactory)->make($base->preparationHash, $base->llm, new CoverageStrategy(8, 1));

    $techSpecPromptV1 = new PromptSnapshot('Извлеки требования ТЗ v1.', 1);
    $techSpecPromptV2 = new PromptSnapshot('Извлеки требования ТЗ v2.', 2);
    $techSpecSchema = new CanonicalSchema([
        'type' => 'object',
        'properties' => (object) ['claims' => (object) ['type' => 'array']],
        'required' => ['claims'],
        'additionalProperties' => false,
    ]);

    $techSpecRecipeV1 = new AnalysisRecipe(
        preparationHash: $estimateRecipe->preparationHash,
        analyzerVersion: $estimateRecipe->analyzerVersion,
        tasks: new TaskManifest([
            ...$estimateRecipe->tasks->tasks,
            new TaskSnapshot(TaskPurpose::ExtractTechSpecProposal, $techSpecPromptV1, $techSpecSchema),
        ]),
        llm: $estimateRecipe->llm,
        coverage: $estimateRecipe->coverage,
        currency: $estimateRecipe->currency,
        locale: $estimateRecipe->locale,
        screening: $estimateRecipe->screening,
        arithmetic: $estimateRecipe->arithmetic,
    );
    $techSpecRecipeV2 = new AnalysisRecipe(
        preparationHash: $estimateRecipe->preparationHash,
        analyzerVersion: $estimateRecipe->analyzerVersion,
        tasks: new TaskManifest([
            ...$estimateRecipe->tasks->tasks,
            new TaskSnapshot(TaskPurpose::ExtractTechSpecProposal, $techSpecPromptV2, $techSpecSchema),
        ]),
        llm: $estimateRecipe->llm,
        coverage: $estimateRecipe->coverage,
        currency: $estimateRecipe->currency,
        locale: $estimateRecipe->locale,
        screening: $estimateRecipe->screening,
        arithmetic: $estimateRecipe->arithmetic,
    );

    $textBlob = DocumentStorageFixtures::upload("Техническое задание на поставку насосов\n1. Насос ЦНС 180-128\n", $domain);
    $prepareDoc = function (AnalysisRecipe $recipe, array $extraMeta = []) use ($domain, $textBlob): array {
        $procurement = Procurement::factory()->create();
        $doc = Document::factory()->create([
            'procurement_id' => $procurement->id,
            'platform_id' => $procurement->platform_id,
            'title' => 'ТЗ.docx',
            'extension' => 'docx',
        ]);
        $rev = DocumentStorageFixtures::observe(
            new DocumentHead($doc->id, 1, null),
            DocumentStorageFixtures::upload('shared-tech-spec-bytes', $domain),
        );
        $repId = app(ProcessTransaction::class)->run(function () use ($domain, $rev, $textBlob, $recipe, $extraMeta): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            $coverage = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $rev->head, $textBlob, $recipe->preparationHash, RepresentationKind::Text, 'complete', 'fixture/1', 'text/plain', $coverage,
                [...AiFixtures::singlePositionMeta($textBlob->hash), ...$extraMeta],
            );
        });

        $run = new AnalysisRunSnapshot(ProcessUuid::random(), $rev->id, $repId, $textBlob->hash, $recipe, 1, $rev->head->generation, 2, 'reuse-check');
        $candidate = new PreparedAnalysisCandidate(
            documentId: $doc->id,
            documentVersionId: $rev->id,
            representationId: $repId,
            representationHash: $textBlob->hash,
            preparationHash: $recipe->preparationHash,
            documentHeadGeneration: $rev->head->generation,
            analysisGeneration: 1,
            platformId: $procurement->platform_id,
            procurementId: $procurement->id,
            fileDisk: $textBlob->reservation->disk,
            fileKey: $textBlob->reservation->objectKey(),
            documentTitle: 'ТЗ.docx',
            documentExtension: 'docx',
        );

        return [$run, $candidate];
    };

    $manifestV1 = ['section_manifest' => ['version' => 'sections-manifest/1', 'role_prompt_versions' => ['tech_spec' => 'extraction:tech_spec_proposal_v2@1']]];
    $manifestV2 = ['section_manifest' => ['version' => 'sections-manifest/2', 'role_prompt_versions' => ['tech_spec' => 'extraction:tech_spec_proposal_v2@1']]];

    [$donorRun] = $prepareDoc($estimateRecipe, $manifestV1);
    [$targetSameEstimate, $targetSameCandidate] = $prepareDoc($estimateRecipe, $manifestV1);
    [$targetTechSpecV1, $targetTechSpecV1Candidate] = $prepareDoc($techSpecRecipeV1, $manifestV1);
    [$targetTechSpecV2] = $prepareDoc($techSpecRecipeV2, $manifestV1);
    [$targetOtherManifest, $targetOtherManifestCandidate] = $prepareDoc($estimateRecipe, $manifestV2);

    $reuseService = app(AnalysisReuseService::class);

    // 1. Ключ reuse зависит от версии section_manifest, версий промптов по ролям и версий задач рецепта.
    $keyV1 = $reuseService->reuseKey($targetTechSpecV1, 'sections-manifest/1', ['tech_spec' => 'extraction:tech_spec_proposal_v2@1']);
    $keyManifestChanged = $reuseService->reuseKey($targetTechSpecV1, 'sections-manifest/2', ['tech_spec' => 'extraction:tech_spec_proposal_v2@1']);
    $keyRolePromptChanged = $reuseService->reuseKey($targetTechSpecV1, 'sections-manifest/1', ['tech_spec' => 'extraction:tech_spec_proposal_v2@2']);
    $keyTaskPromptChanged = $reuseService->reuseKey($targetTechSpecV2, 'sections-manifest/1', ['tech_spec' => 'extraction:tech_spec_proposal_v2@1']);

    expect($keyV1->hex)->not->toBe($keyManifestChanged->hex)
        ->and($keyV1->hex)->not->toBe($keyRolePromptChanged->hex)
        ->and($keyV1->hex)->not->toBe($keyTaskPromptChanged->hex);

    // 2. Создаём опубликованного донора-смету и доказываем: TechSpec отказывает в reuse сметного прогона.
    app(ProcessTransaction::class)->run(function () use ($donorRun): void {
        app(AnalysisRepository::class)->storeRunLocked($donorRun);
        DB::update(
            "UPDATE prc_analysis_runs
             SET screening_result = ?::jsonb,
                 screening_result_schema_version = 2,
                 screening_disposition = 'extract',
                 publication_status = 'published',
                 publication_digest = decode(?, 'hex')
             WHERE id = ?",
            [
                CanonicalJson::encode([
                    'document_type' => AiDocumentType::Estimate->value,
                    'confidence' => 0.99,
                    'summary' => 'Смета',
                    'estimate_cardinality' => 'single',
                    'tags' => [],
                ]),
                ContentHash::of('donor-est')->hex,
                $donorRun->id->value,
            ],
        );
        DB::table('prc_estimates')->insert([
            'uuid' => (string) Str::uuid(),
            'analysis_run_id' => $donorRun->id->value,
            'document_version_id' => $donorRun->documentVersionId,
            'ordinal' => 1,
            'estimate_number' => 'ЛСР-1',
            'currency' => 'RUB',
            'total_amount' => '1000.00',
            'rows_extracted' => 1,
            'validation_status' => 'valid',
            'analysis_provenance' => '{}',
            'analysis_provenance_schema_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    // TechSpec ожидает tech_spec или имеет ExtractTechSpecProposal в рецепте -> отказ reuse сметного донора.
    expect($reuseService->tryReuse($targetSameCandidate, $targetSameEstimate, expectedDocumentType: AiDocumentType::TechSpec))->toBeFalse()
        ->and($reuseService->tryReuse($targetTechSpecV1Candidate, $targetTechSpecV1))->toBeFalse()
        // Другая версия section_manifest или prompt -> отказ даже для сметного рецепта.
        ->and($reuseService->tryReuse($targetOtherManifestCandidate, $targetOtherManifest))->toBeFalse()
        ->and($reuseService->tryReuse($targetSameCandidate, $targetSameEstimate, sectionManifestVersion: 'sections-manifest/2'))->toBeFalse()
        ->and($reuseService->tryReuse($targetSameCandidate, $targetSameEstimate, sectionManifestVersion: 'sections-manifest/1', rolePromptVersions: ['tech_spec' => 'extraction:tech_spec_proposal_v2@2']))->toBeFalse();

    // 3. Опубликованный TechSpec extract-донор НЕ допускается к extract-reuse в AnalysisReuseRepository и AnalysisReuseService.
    [$techSpecDonorRun] = $prepareDoc($techSpecRecipeV1, $manifestV1);
    app(ProcessTransaction::class)->run(function () use ($techSpecDonorRun): void {
        app(AnalysisRepository::class)->storeRunLocked($techSpecDonorRun);
        DB::update(
            "UPDATE prc_analysis_runs
             SET screening_result = ?::jsonb,
                 screening_result_schema_version = 2,
                 screening_disposition = 'extract',
                 publication_status = 'published',
                 publication_digest = decode(?, 'hex')
             WHERE id = ?",
            [
                CanonicalJson::encode([
                    'document_type' => AiDocumentType::TechSpec->value,
                    'confidence' => 0.99,
                    'summary' => 'ТЗ',
                    'estimate_cardinality' => 'none',
                    'tags' => ['тз'],
                ]),
                ContentHash::of('donor-tz')->hex,
                $techSpecDonorRun->id->value,
            ],
        );
    });

    expect(app(AnalysisReuseRepository::class)->findSource($targetTechSpecV1, EstimateArithmeticVerifier::VERSION, 'sections-manifest/1'))->toBeNull()
        ->and($reuseService->tryReuse($targetTechSpecV1Candidate, $targetTechSpecV1, sectionManifestVersion: 'sections-manifest/1'))->toBeFalse();
});

test('AC-3 (D04 риск #3 + Filament): SelectPrimaryEstimateAction отказывает на TechSpec run, а ViewAnalysis/ListAnalyses не падают на intel-pointer/1', function (): void {
    $fixture = prepareTechSpecPublication();
    $run = $fixture['run'];

    // Публикуем TechSpec run через D03.
    $done = app(WorkFinalizer::class)->finish($fixture['lease'], new StageSucceeded($fixture['completed']));
    expect($done->status)->toBe(CompletionStatus::Applied)
        ->and($done->state)->toBe(WorkState::Succeeded);

    // 1. D04 риск #3: SelectPrimaryEstimateAction на TechSpec run (без prc_estimates) обязан отказать.
    expect(fn () => app(SelectPrimaryEstimateAction::class)->selectPrimary(new SelectPrimaryCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $run->documentVersionId,
        targetRunId: $run->id->value,
        expectedSelectionRevision: 0,
        actorId: null,
        reason: 'Попытка выбрать ТЗ основной сметой',
    )))->toThrow(InvalidArgumentException::class, 'Для этой версии требуется готовая смета.');

    expect(DB::table('prc_analysis_promotions')->count())->toBe(0)
        ->and(DB::table('prc_estimates')->count())->toBe(0);

    // 2. Filament AnalysisResource / AnalysisResultSection не падают на строке prc_ai_analyses с intel-pointer/1.
    $operator = DB::transaction(static function (): User {
        $user = User::factory()->create();
        $user->assignRole(OperatorRole::class);

        return $user;
    });
    actingAs($operator);

    $analysis = Analysis::query()
        ->where('document_version_id', $run->documentVersionId)
        ->where('step', AnalysisStep::Extraction)
        ->whereNull('superseded_at')
        ->sole();

    Livewire::test(ListAnalyses::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$analysis]);

    Livewire::test(ViewAnalysis::class, ['record' => $analysis->getKey()])
        ->assertSuccessful()
        ->assertSee('Проверенный обзор документа (agelto_intel)')
        ->assertDontSee('Результат сохранён в неподдерживаемом или повреждённом формате.');
});
