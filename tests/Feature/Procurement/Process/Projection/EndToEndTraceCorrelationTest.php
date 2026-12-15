<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Ai\Execution\LocalAnalysisInput;
use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Diagnostics\AttemptFailureRepository;
use App\Repositories\Procurement\Process\Diagnostics\ProviderFailureRepository;
use App\Repositories\Procurement\Process\Projection\RunStoreRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\BrowseHub\AgeltoBrowseHubTasks;
use App\Services\Procurement\BrowseHub\AgeltoProcessCoreTaskObserver;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Orchestration\RerunAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Execution\ExecutionCorrelation;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use App\Support\Telemetry\TraceId;
use BrowseHub\Domain\Dto\StoredArtifact;
use BrowseHub\Infrastructure\Eloquent\Task;
use ControLlm\Application\Execution\ProviderFailureFacts;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DetailFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\FixtureStagePayloadCodec;
use Tests\Support\ProcessCore\FixtureStageResultRepository;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\ListingFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class);

beforeEach(function (): void {
    DocumentStorageFixtures::reset();
});

function makeLeaseForWork(WorkId $workId, StageCode $stage, ?ProcessUuid $attemptId = null): ExecutionLease
{
    return new ExecutionLease(
        workId: $workId,
        attemptId: $attemptId ?? LedgerFixtures::uuid(),
        generation: 1,
        token: LedgerFixtures::uuid(),
        leaseUntil: new DateTimeImmutable('+1 minute'),
        inputRevision: 1,
        inputHash: LedgerFixtures::hash('lease-input'),
        checkpointSeq: 0,
        checkpoint: null,
        stage: $stage,
        handlerVersion: ExecutionFixtures::HANDLERS[$stage->value] ?? 'fixture-'.$stage->value.'/1',
    );
}

test('сквозной trace_id сохраняется от listing до publication и стабилен между повторными попытками и при сбое БД', function (): void {
    AiFixtures::ensurePromptsSeeded();
    ListingFixtures::bind();
    DetailFixtures::bind();
    ExecutionFixtures::authority([StageCode::Download, StageCode::Prepare, StageCode::Screening]);
    $downloadRepo = FinalizeFixtures::bind(StageCode::Download);
    $prepareRepo = FinalizeFixtures::bind(StageCode::Prepare);
    $screeningRepo = FinalizeFixtures::bind(StageCode::Screening);
    $extractionRepo = new FixtureStageResultRepository;
    $publicationRepo = new FixtureStageResultRepository;
    app(StageRegistry::class)->register(StageCode::Extraction, 'fixture-extraction/1');
    app(StageRegistry::class)->bindFinalization(StageCode::Extraction, new FixtureStagePayloadCodec(StageCode::Extraction), $extractionRepo);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Extraction, 'fixture-extraction/1');
    app(StageRegistry::class)->register(StageCode::Publication, 'fixture-publication/1');
    app(StageRegistry::class)->bindFinalization(StageCode::Publication, new FixtureStagePayloadCodec(StageCode::Publication), $publicationRepo);
    app(ProcessAuthoritySync::class)->registerHandler(StageCode::Publication, 'fixture-publication/1');
    expect($downloadRepo)->toBeInstanceOf(FixtureStageResultRepository::class);

    // 1. Listing -> Detail (origin_run_id inherited via WorkFinalizationRepository::storeSuccessors).
    $listing = ListingFixtures::run();
    $rootRun = $listing['run'];
    $expectedTraceId = TraceId::fromUuid($rootRun);

    $listingLease = makeLeaseForWork($listing['work'], StageCode::Listing);
    expect(app(ExecutionCorrelation::class)->describe($listingLease)->traceId)->toBe($expectedTraceId);

    ListingFixtures::finish($listing['work'], $listing['input'], ListingFixtures::page([
        ListingFixtures::summary('reg-e2e-trace-1'),
    ]));

    $detailWorkRow = DB::table('prc_process_work')->where('stage', 'detail')->sole();
    $detailWorkId = new WorkId(new ProcessUuid($detailWorkRow->id));
    $detailProcurementId = (int) $detailWorkRow->procurement_id;
    $platformId = (int) ($detailWorkRow->platform_id ?? DB::table('prc_procurements')->where('id', $detailProcurementId)->value('platform_id'));
    $detailLease = makeLeaseForWork($detailWorkId, StageCode::Detail);
    expect(app(ExecutionCorrelation::class)->describe($detailLease)->traceId)->toBe($expectedTraceId);

    // 2. Detail -> Download (via DocumentWorkRepository::activate / createLocked).
    $domain = DocumentStorageFixtures::domain();
    $document = Document::factory()->create([
        'procurement_id' => $detailProcurementId,
        'platform_id' => $platformId,
        'source_document_key' => 'doc-e2e-trace-1',
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => 'https://example.test/doc.pdf', 'expires_at' => null], JSON_THROW_ON_ERROR),
    ]);
    $intentId = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(function () use ($document, $intentId): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: $intentId,
            intentKey: LedgerFixtures::hash('dl-intent:'.$document->id),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $document->id),
            semanticPolicyHash: LedgerFixtures::hash('dl-sem'),
            accessPolicyHash: LedgerFixtures::hash('dl-acc'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Pending,
        );
    });
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $detailProcurementId,
        'document_id' => $document->id,
        'observed_at' => now(),
    ]);
    app(PipelineConcurrencySettings::class)->fill([
        'auto_download_enabled' => true,
        'auto_analysis_enabled' => true,
    ])->save();
    expect(app(DocumentWorkRepository::class)->grantInitialDownloads(10))->toBe(1);

    $downloadWorkRow = DB::table('prc_process_work')->where('stage', 'download')->where('document_id', $document->id)->sole();
    $downloadWorkId = new WorkId(new ProcessUuid($downloadWorkRow->id));
    $downloadConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $downloadWorkRow->origin_run_id)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($downloadConfig['trace_id'] ?? null)->toBe($expectedTraceId)
        ->and($downloadConfig['parent_work_id'] ?? null)->toBe($detailWorkRow->id);

    $downloadLease1 = makeLeaseForWork($downloadWorkId, StageCode::Download);
    $downloadLease2 = makeLeaseForWork($downloadWorkId, StageCode::Download);
    $correlation = app(ExecutionCorrelation::class);
    expect($correlation->describe($downloadLease1)->traceId)->toBe($expectedTraceId)
        ->and($correlation->describe($downloadLease2)->traceId)->toBe($expectedTraceId);

    // 3. Download -> Prepare (via DocumentWorkRepository::prepareLocked).
    $revision = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('%PDF-1.7-e2e-trace', $domain),
    );
    $docWorks = app(DocumentWorkRepository::class);
    expect($docWorks->resolvePreparationRecipe())->toBeTrue();
    app(ProcessTransaction::class)->run(function () use ($docWorks, $revision, $platformId): void {
        expect($docWorks->prepareLocked($revision->id, $revision->head->generation, $platformId))->toBeTrue();
    });

    $prepareWorkRow = DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $revision->id)->sole();
    $prepareWorkId = new WorkId(new ProcessUuid($prepareWorkRow->id));
    $prepareConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $prepareWorkRow->origin_run_id)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($prepareConfig['trace_id'] ?? null)->toBe($expectedTraceId)
        ->and($prepareConfig['parent_work_id'] ?? null)->toBe($downloadWorkRow->id)
        ->and($correlation->describe(makeLeaseForWork($prepareWorkId, StageCode::Prepare))->traceId)->toBe($expectedTraceId);

    // 4. Multiple detail revisions AFTER download is created MUST NOT mutate download/prepare trace_id.
    $laterDetailRun = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(function () use ($laterDetailRun, $detailProcurementId): void {
        app(RunStoreRepository::class)->storeRun(
            $laterDetailRun,
            RunKind::Manual,
            'later-detail:'.$laterDetailRun->value,
            null,
            new VersionedPayload('{"trace_id":"ffffffffffffffffffffffffffffffff"}', 1),
            null,
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );
        $laterIntent = LedgerFixtures::uuid();
        app(WorkStoreRepository::class)->storeIntent(
            id: $laterIntent,
            intentKey: LedgerFixtures::hash('later-detail-intent:'.$laterIntent->value),
            stage: StageCode::Detail,
            subject: new SubjectKey(SubjectKind::Procurement, $detailProcurementId),
            semanticPolicyHash: LedgerFixtures::hash('later-sem'),
            accessPolicyHash: LedgerFixtures::hash('later-acc'),
            cycleSeq: 99,
            expectedHeadGeneration: 2,
            state: IntentState::Pending,
        );
        $laterDetailInput = LedgerFixtures::detailInput($detailProcurementId, $laterIntent);
        LedgerFixtures::storeWork($laterDetailInput, $laterIntent, $laterDetailRun);
    });
    expect($correlation->describe($downloadLease1)->traceId)->toBe($expectedTraceId)
        ->and($correlation->describe(makeLeaseForWork($prepareWorkId, StageCode::Prepare))->traceId)->toBe($expectedTraceId);

    // 5. Prepare -> Screening -> Extraction -> Publication (via AnalysisFeeder + WorkFinalizer successors).
    $repBlob = DocumentStorageFixtures::upload('prepared text for screening', $domain);
    $prepPolicy = app(PreparePolicy::class);
    app(ProcessTransaction::class)->run(function () use ($domain, $revision, $repBlob, $prepPolicy): void {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);
        app(DocumentRepresentationRepository::class)->storeLocked(
            $revision->head,
            $repBlob,
            $prepPolicy->hash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });

    app(PipelineConcurrencySettings::class)->fill(['auto_analysis_enabled' => true])->save();
    $pinnedLlm = new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1beta', 'fixture-model', 'route/1', ['max_output_tokens' => 4096], []);
    $selector = new class($pinnedLlm) implements AnalysisTargetSelector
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
    };
    $feeder = app()->makeWith(AnalysisFeeder::class, ['selector' => $selector]);
    expect($feeder->reconcile())->toBe(1);

    $screeningWorkRow = DB::table('prc_process_work')->where('stage', 'screening')->where('document_version_id', $revision->id)->sole();
    $screeningWorkId = new WorkId(new ProcessUuid($screeningWorkRow->id));
    $analysisProcessRunId = new ProcessUuid((string) $screeningWorkRow->origin_run_id);
    $analysisConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $analysisProcessRunId->value)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($analysisConfig['trace_id'] ?? null)->toBe($expectedTraceId)
        ->and($analysisConfig['parent_work_id'] ?? null)->toBe($prepareWorkRow->id)
        ->and($correlation->describe(makeLeaseForWork($screeningWorkId, StageCode::Screening))->traceId)->toBe($expectedTraceId);

    // Screening -> Extraction -> Publication inherit origin_run_id via WorkFinalizationRepository::storeSuccessors().
    $analysisRunRow = DB::table('prc_analysis_runs')->where('document_version_id', $revision->id)->sole();
    $analysisRunId = new ProcessUuid($analysisRunRow->id);
    $recipeHash = new ContentHash(bin2hex(stream_get_contents($analysisRunRow->recipe_hash) ?: $analysisRunRow->recipe_hash));
    $extractionInput = new ExtractionWindowInput($analysisRunId, 'window-1', $recipeHash);
    $publicationInput = new PublicationInput($analysisRunId, $recipeHash, 1);

    DB::insert(
        "INSERT INTO prc_analysis_windows(id,run_id,window_key,input_hash,input_range,input_range_schema_version,expected_coverage,expected_coverage_schema_version,state,checkpoint_version)
         VALUES (?,?,?,decode(?,'hex'),?::jsonb,1,?::jsonb,1,'pending',0)",
        [
            LedgerFixtures::uuid()->value,
            $analysisRunId->value,
            'window-1',
            LedgerFixtures::hash('window-1')->hex,
            '{"start":0,"end":1,"unit":"page"}',
            '{"estimate_ordinal":1,"anchors":[]}',
        ],
    );

    $screeningRepo->successors = [$extractionInput];
    $screeningLease = FinalizeFixtures::running($screeningWorkId);
    expect(app(WorkFinalizer::class)->finish($screeningLease, FinalizeFixtures::succeeded(StageCode::Screening, 'screened'))->state?->value)->toBe('succeeded');

    $extractionWorkRow = DB::table('prc_process_work')->where('stage', 'extraction')->sole();
    $extractionWorkId = new WorkId(new ProcessUuid($extractionWorkRow->id));
    expect($extractionWorkRow->origin_run_id)->toBe($analysisProcessRunId->value)
        ->and($correlation->describe(makeLeaseForWork($extractionWorkId, StageCode::Extraction))->traceId)->toBe($expectedTraceId);

    $extractionRepo->successors = [$publicationInput];
    $extractionLease = FinalizeFixtures::running($extractionWorkId);
    expect(app(WorkFinalizer::class)->finish($extractionLease, FinalizeFixtures::succeeded(StageCode::Extraction, 'extracted'))->state?->value)->toBe('succeeded');

    $publicationWorkRow = DB::table('prc_process_work')->where('stage', 'publication')->sole();
    $publicationWorkId = new WorkId(new ProcessUuid($publicationWorkRow->id));
    expect($publicationWorkRow->origin_run_id)->toBe($analysisProcessRunId->value)
        ->and($correlation->describe(makeLeaseForWork($publicationWorkId, StageCode::Publication))->traceId)->toBe($expectedTraceId);
    expect($prepareRepo)->toBeInstanceOf(FixtureStageResultRepository::class)
        ->and($publicationRepo)->toBeInstanceOf(FixtureStageResultRepository::class);

    // 6. DB outage fallback in ExecutionCorrelation::describe() stays deterministic across retries.
    $originalDb = DB::getFacadeRoot();
    $brokenDb = Mockery::mock();
    $brokenDb->shouldReceive('select')->andThrow(new RuntimeException('db_down'));
    DB::swap($brokenDb);
    try {
        $fallback1 = $correlation->describe(makeLeaseForWork($downloadWorkId, StageCode::Download))->traceId;
        $fallback2 = $correlation->describe(makeLeaseForWork($downloadWorkId, StageCode::Download))->traceId;
    } finally {
        DB::swap($originalDb);
    }
    expect($fallback1)->toBe(TraceId::fromUuid($downloadWorkId->value))
        ->and($fallback2)->toBe($fallback1);
});

test('ручной LaunchCandidateAnalysisAction, RerunAnalysisAction и manual prepare создают собственную цепочку со ссылкой на source_trace_id и parent_work_id', function (): void {
    $period = FinancialFixtures::reset();
    expect($period)->toBeString();
    ScreeningRuntimeFixtures::bind();
    ExecutionFixtures::authority([StageCode::Prepare]);

    $window = AiFixtures::window();
    $versionId = $window->run->documentVersionId;
    $documentId = (int) DB::table('prc_document_versions')->where('id', $versionId)->value('document_id');
    $platformId = (int) (DB::table('prc_documents')->where('id', $documentId)->value('platform_id')
        ?? DB::table('prc_platforms')->insertGetId(['code' => 'trace-man', 'name' => 'Trace Manual', 'created_at' => now(), 'updated_at' => now()]));
    DB::table('prc_documents')->where('id', $documentId)->update(['platform_id' => $platformId]);

    $sourceTraceId = '11112222333344445555666677778888';
    $prepareRunId = LedgerFixtures::uuid();
    $prepareWorkId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($prepareRunId, $prepareWorkId, $versionId, $platformId, $sourceTraceId): void {
        app(RunStoreRepository::class)->storeRun(
            $prepareRunId,
            RunKind::Profile,
            'prepare-trace:'.$prepareRunId->value,
            null,
            new VersionedPayload(json_encode(['pipeline' => 'documents', 'trace_id' => $sourceTraceId], JSON_THROW_ON_ERROR), 1),
            null,
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $prepareWorkId,
            input: new PrepareInput($versionId, LedgerFixtures::hash('prep-recipe')),
            inputRevision: 1,
            intentId: null,
            cohortKey: 'manual',
            platformId: $platformId,
            originRunId: $prepareRunId,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    // Mark basis run published with a window plan so LaunchCandidateAnalysisAction can use it.
    DB::table('prc_analysis_runs')->where('id', $window->run->id->value)->update([
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode('".LedgerFixtures::hash('pub-digest')->hex."', 'hex')"),
    ]);
    DB::table('prc_document_versions')->where('id', $versionId)->update([
        'published_analysis_run_id' => $window->run->id->value,
        'current_analysis_run_id' => $window->run->id->value,
    ]);
    $actor = User::factory()->create();
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    app(AnalysisProviderConnections::class)->register(
        new AnalysisProviderConnection($window->run->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), $period, $profile, 'fixture-secret'),
        name: 'local',
    );
    $targetProfile = 'local';

    $candidateRunId = app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand(
        commandId: ProcessUuid::random()->value,
        documentVersionId: $versionId,
        basisRunId: $window->run->id->value,
        inputMode: AnalysisInputMode::WindowedStructured,
        targetRef: $targetProfile,
        reasoningEffort: null,
        actorId: $actor->id,
    ));
    $candidateConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $candidateRunId)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($candidateConfig['trace_id'] ?? null)->toBe(TraceId::fromUuid($candidateRunId))
        ->and($candidateConfig['trace_id'] ?? null)->not->toBe($sourceTraceId)
        ->and($candidateConfig['source_trace_id'] ?? null)->toBe($sourceTraceId)
        ->and($candidateConfig['parent_work_id'] ?? null)->toBe($prepareWorkId->value->value);

    // Seed previous screening work on document version so rerun resolves cleanly and verify RerunAnalysisAction snapshot.
    app(ProcessTransaction::class)->run(function () use ($versionId, $window, $platformId): void {
        $prevScreenId = new WorkId(LedgerFixtures::uuid());
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $prevScreenId,
            input: new ScreeningInput($versionId, $window->run->representationHash, $window->run->recipe->hash),
            inputRevision: $window->run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'manual',
            platformId: $platformId,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
        DB::table('prc_process_work')->where('id', $prevScreenId->value->value)->update(['state' => WorkState::Succeeded->value]);
    });

    $rerunCommandId = ProcessUuid::random();
    $rerunWorkId = app(RerunAnalysisAction::class)->runFromRun(
        $window->run->id,
        $window->run->recipe->llm,
        commandId: $rerunCommandId,
        actorId: $actor->id,
    );
    $rerunRunId = (string) DB::table('prc_process_work')->where('id', $rerunWorkId->value->value)->value('origin_run_id');
    $rerunConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $rerunRunId)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($rerunConfig['trace_id'] ?? null)->toBe(TraceId::fromUuid($rerunRunId))
        ->and($rerunConfig['trace_id'] ?? null)->not->toBe($sourceTraceId)
        ->and($rerunConfig['trace_id'] ?? null)->not->toBe($candidateConfig['trace_id'])
        ->and($rerunConfig['source_trace_id'] ?? null)->toBe($sourceTraceId)
        ->and($rerunConfig['parent_work_id'] ?? null)->toBe($prepareWorkId->value->value);

    // Manual DocumentWorkRepository::prepare(..., manual: true) creates its own isolated trace_id.
    $domain = DocumentStorageFixtures::domain();
    $manualDoc = Document::factory()->create(['platform_id' => $platformId]);
    $manualRev = DocumentStorageFixtures::observe(new DocumentHead($manualDoc->id, 1, null), DocumentStorageFixtures::upload('%PDF-manual', $domain));
    // Give manualDoc a prior download work with a different trace_id to prove manual: true does NOT inherit it.
    $priorRun = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(function () use ($priorRun, $manualDoc, $platformId): void {
        app(RunStoreRepository::class)->storeRun(
            $priorRun,
            RunKind::Profile,
            'prior-doc:'.$priorRun->value,
            null,
            new VersionedPayload('{"trace_id":"99998888777766665555444433332222"}', 1),
            null,
            LedgerFixtures::uuid(),
            LedgerFixtures::uuid(),
        );
        LedgerFixtures::storeWork(new DownloadInput($manualDoc->id, LedgerFixtures::uuid(), 1, LedgerFixtures::hash('acc')), originRunId: $priorRun);
        DB::table('prc_process_work')->where('document_id', $manualDoc->id)->update(['platform_id' => $platformId]);
    });

    expect(app(DocumentWorkRepository::class)->prepare($manualDoc->id, $actor->id, manual: true))->toBe(1);
    $manualPrepRunId = (string) DB::table('prc_process_work')->where('stage', 'prepare')->where('document_version_id', $manualRev->id)->value('origin_run_id');
    $manualPrepConfig = json_decode((string) DB::table('prc_process_runs')->where('id', $manualPrepRunId)->value('configuration_snapshot'), true, flags: JSON_THROW_ON_ERROR);
    expect($manualPrepConfig['trace_id'] ?? null)->toBe(TraceId::fromUuid($manualPrepRunId))
        ->and($manualPrepConfig['trace_id'] ?? null)->not->toBe('99998888777766665555444433332222');
});

test('BrowseHub задача сохраняет trace_id, observer восстанавливает Context в finally и пишет trace_id в transition details', function (): void {
    ExecutionFixtures::authority([StageCode::Download]);
    $platform = Platform::factory()->create(['code' => 'eis']);
    $procurement = Procurement::factory()->create(['platform_id' => $platform->id]);
    $document = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $platform->id,
        'source_document_key' => 'bh-trace-doc',
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'access_descriptor' => json_encode(['url' => 'https://zakupki.gov.ru/doc.pdf'], JSON_THROW_ON_ERROR),
    ]);

    $intentId = LedgerFixtures::uuid();
    $workId = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(function () use ($document, $intentId, $workId, $platform): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: $intentId,
            intentKey: LedgerFixtures::hash('bh-intent:'.$document->id),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $document->id),
            semanticPolicyHash: LedgerFixtures::hash('bh-sem'),
            accessPolicyHash: LedgerFixtures::hash('bh-acc'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $workId,
            input: new DownloadInput($document->id, $intentId, 1, LedgerFixtures::hash('bh-acc')),
            inputRevision: 1,
            intentId: $intentId,
            cohortKey: 'platform:eis',
            platformId: $platform->id,
            originRunId: null,
            priority: 100,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        ));
    });

    $traceId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    $outerTrace = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    $hadContext = Context::has('trace_id');
    $prevContext = $hadContext ? Context::get('trace_id') : null;

    try {
        Context::forget('trace_id');
        Context::add('trace_id', $traceId);

        $tasks = app(AgeltoBrowseHubTasks::class);
        $task = $tasks->enqueueDocumentForWork(
            workId: $workId->value,
            documentId: $document->id,
            sourceUrl: 'https://zakupki.gov.ru/doc.pdf',
            refererUrl: 'https://zakupki.gov.ru/',
            expectedFilename: 'doc.pdf',
            routeProfileKey: 'direct',
            maxBytes: 1024 * 1024,
        );
        expect($task->context_payload['trace_id'] ?? null)->toBe($traceId);

        // Reusing the active task must succeed without error.
        $reused = $tasks->enqueueDocumentForWork(
            workId: $workId->value,
            documentId: $document->id,
            sourceUrl: 'https://zakupki.gov.ru/doc.pdf',
            refererUrl: 'https://zakupki.gov.ru/',
            expectedFilename: 'doc.pdf',
            routeProfileKey: 'direct',
            maxBytes: 1024 * 1024,
        );
        expect($reused->id)->toBe($task->id);

        // Near-65536 context_payload omits trace_id rather than overflowing TaskQueueService limit.
        $textWorkId = ExecutionFixtures::listingWork();
        $oversizedTask = $tasks->enqueueTextTaskForWork(
            workId: $textWorkId->value,
            platformCode: 'eis',
            sourceUrl: 'https://zakupki.gov.ru/list',
            refererUrl: null,
            expectedFilename: 'list.csv',
            routeProfileKey: 'direct',
            maxBytes: 1024 * 1024,
            contextPayload: ['blob' => str_repeat('x', 65500)],
        );
        expect($oversizedTask->context_payload)->not->toHaveKey('trace_id');

        // Put work into deferred(waiting_remote_job) and simulate observer upload wake.
        DB::update(
            "UPDATE prc_process_work SET state = 'deferred', reason_code = 'waiting_remote_job', due_at = clock_timestamp() + interval '30 seconds' WHERE id = ?",
            [$workId->value->value],
        );

        Context::add('trace_id', $outerTrace);
        $observer = app(AgeltoProcessCoreTaskObserver::class);
        $domain = DocumentStorageFixtures::domain();
        $blobId = LedgerFixtures::uuid();
        $blobHash = LedgerFixtures::hash('bh-blob');
        app(ProcessTransaction::class)->run(function () use ($domain, $blobId, $blobHash): void {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);
            DB::insert(
                "INSERT INTO prc_document_blobs(id, storage_domain_id, content_hash, disk, object_key, size_bytes, verified_at, deletion_generation)
                 VALUES (?, ?, decode(?, 'hex'), 'local', ?, 128, clock_timestamp(), 0)",
                [$blobId->value, $domain->value, $blobHash->hex, 'objects/'.$blobHash->hex],
            );
        });
        app(ProcessTransaction::class)->run(function () use ($observer, $task, $blobId): void {
            $freshTask = Task::query()->findOrFail($task->id);
            $observer->onUploaded($freshTask, new StoredArtifact($blobId->value, 'doc.pdf', 'application/pdf', 128, str_repeat('a', 64)));
        });

        expect(Context::get('trace_id'))->toBe($outerTrace);

        $wakeTransition = DB::table('prc_process_transitions')
            ->where('work_id', $workId->value->value)
            ->where('new_state', WorkState::Ready->value)
            ->where('reason_code', 'desktop_download_uploaded')
            ->sole();
        $wakeDetails = json_decode((string) $wakeTransition->details, true, flags: JSON_THROW_ON_ERROR);
        expect($wakeDetails['trace_id'] ?? null)->toBe($traceId)
            ->and($wakeDetails['task_id'] ?? null)->toBe($task->id);

        // onConsumed also restores Context in finally.
        $observer->onConsumed(Task::query()->findOrFail($task->id));
        expect(Context::get('trace_id'))->toBe($outerTrace);
    } finally {
        Context::forget('trace_id');
        if ($hadContext) {
            Context::add('trace_id', $prevContext);
        }
    }
});

test('AttemptFailureRepository и ProviderFailureRepository записывают trace_id в failure_context и transition details', function (): void {
    $work = ExecutionFixtures::listingWork();
    $attemptId = LedgerFixtures::uuid();
    $input = LedgerFixtures::listingInput(
        new ProcessUuid((string) DB::table('prc_process_work')->where('id', $work->value->value)->value('crawl_block_id')),
        LedgerFixtures::hash('f-filter'),
        LedgerFixtures::hash('f-access'),
    );

    DB::insert(
        "INSERT INTO prc_process_attempts (id, work_id, generation, owner_token_fingerprint, handler_version, started_at, finished_at, terminal_kind, worker_host, worker_pid)
         VALUES (?, ?, 1, decode(?, 'hex'), 'fixture-listing/1', clock_timestamp(), clock_timestamp(), 'deferred', 'test-host', 123)",
        [$attemptId->value, $work->value->value, LedgerFixtures::hash('tok')->hex],
    );

    $hadContext = Context::has('trace_id');
    $prevContext = $hadContext ? Context::get('trace_id') : null;
    $traceId = 'cccccccccccccccccccccccccccccccc';

    try {
        Context::forget('trace_id');
        $withoutTrace = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Deferred,
            'provider_unavailable',
            'provider_unavailable',
            $input,
        ));
        expect($withoutTrace)->not->toHaveKey('trace_id');

        Context::add('trace_id', $traceId);
        $withTrace = app(ProcessTransaction::class)->run(fn (): array => AttemptFailureRepository::record(
            $work->value->value,
            $attemptId->value,
            WorkState::Deferred,
            'provider_unavailable',
            'provider_unavailable',
            $input,
        ));
        $failureCtx = json_decode((string) DB::table('prc_process_attempts')->where('id', $attemptId->value)->value('failure_context'), true, flags: JSON_THROW_ON_ERROR);
        expect($withTrace['trace_id'] ?? null)->toBe($traceId)
            ->and($failureCtx['trace_id'] ?? null)->toBe($traceId);

        // ProviderFailureRepository writes trace_id when physical_call_id exists and facts are non-empty.
        [$llmWork, $llmLease, $window, $period] = ExtractionRuntimeFixtures::work();
        $plan = new ProviderOperationPlan(
            new RequestIdentity(
                $window->run->recipe->hash->hex,
                $window->subrangeInputHash($window->range)->hex,
                OperationPurpose::Generate,
                0,
                $window->run->id->value,
            ),
            $window->run->recipe->llm,
            FinancialFixtures::pricing(),
            $llmLease->workId->value->value,
        );
        $operation = app(AnalysisCallCoordinator::class)
            ->authorize($llmLease, $window->run->id, $plan, $period);

        $outcome = new ProviderTransportOutcome(
            physicalCallId: $operation->physicalCallId,
            status: 502,
            body: '{}',
            failure: null,
        );
        expect(ProviderFailureFacts::facts($outcome))->not->toBeEmpty();
        ProviderFailureRepository::record($outcome);
        $providerFailureCtx = json_decode((string) DB::table('prc_process_attempts')->where('id', $llmLease->attemptId->value)->value('failure_context'), true, flags: JSON_THROW_ON_ERROR);
        expect($providerFailureCtx['trace_id'] ?? null)->toBe($traceId)
            ->and($providerFailureCtx['provider']['physical_call_id'] ?? null)->toBe($operation->physicalCallId);
    } finally {
        Context::forget('trace_id');
        if ($hadContext) {
            Context::add('trace_id', $prevContext);
        }
    }
});
