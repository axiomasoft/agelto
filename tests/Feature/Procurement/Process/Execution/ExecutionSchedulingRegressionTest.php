<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\FairnessCursor;
use App\Dto\Procurement\Process\Execution\DeliveryEnvelope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageOutcome;
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\AdmissionStatus;
use App\Enums\Procurement\Process\Outcomes\ClaimStatus;
use App\Enums\Procurement\Process\Outcomes\DeliveryOutcome;
use App\Exceptions\Procurement\Prepare\PreparationSourceSuperseded;
use App\Exceptions\Procurement\Process\DaemonStopRequested;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Ai\AnalysisPlanRepository;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Document\ArtifactRepairRepository;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Repositories\Procurement\Document\DownloadCapacityLocks;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Authority\DaemonHeartbeatRepository;
use App\Repositories\Procurement\Process\Projection\PlatformMetricsReadRepository;
use App\Repositories\Procurement\Process\Projection\RecoveryRepository;
use App\Repositories\Procurement\Process\Work\AdmissionRepository;
use App\Repositories\Procurement\Process\Work\OutboxRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Document\DocumentStorageReconciler;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Contracts\StageHandler;
use App\Services\Procurement\Process\Daemons\DaemonLoop;
use App\Services\Procurement\Process\Daemons\DaemonPolicy;
use App\Services\Procurement\Process\Daemons\FeederDaemon;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use App\Services\Procurement\Process\Diagnostics\InvariantScan;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\SystemProcessClock;
use App\Services\Procurement\Process\Execution\WorkFeeder;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Execution\WorkRunner;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Process\Projection\MetricProjector;
use App\Services\Procurement\Process\Projection\ProjectionRebuilder;
use App\Services\Procurement\Process\Projection\ProjectionRetention;
use App\Services\Procurement\Process\Projection\RetentionService;
use App\Settings\PipelineConcurrencySettings;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FixtureStagePayloadCodec;
use Tests\Support\ProcessCore\FixtureStageResultRepository;
use Tests\Support\ProcessCore\LedgerFixtures;

pest()->group('process-core-pc-fixes', 'claim-recovery-and-invariants', 'admission-fairness');

/**
 * Registers extraction authority + fixture codec/results so extraction work can be admitted in tests.
 *
 * @param  array<string, array<string, int>>  $lanes
 */
function pcSetupExtractionAuthority(array $lanes = []): void
{
    ExecutionFixtures::authority([], lanes: $lanes);
    $sync = app(ProcessAuthoritySync::class);
    $registry = app(StageRegistry::class);
    $registry->register(StageCode::Extraction, 'fixture-extraction/1');
    $sync->registerHandler(StageCode::Extraction, 'fixture-extraction/1');
    $registry->bindFinalization(
        StageCode::Extraction,
        new FixtureStagePayloadCodec(StageCode::Extraction),
        new FixtureStageResultRepository,
    );
}

/**
 * Creates a real document version + analysis run + $windowCount extraction window works.
 *
 * @return array{version_id: int, run: AnalysisRunSnapshot, works: list<WorkId>}
 */
function pcCreateDocumentExtractionWindows(int $windowCount, string $cohort = 'platform:eis', int $ageSeconds = 0): array
{
    AiFixtures::storageDomains();
    $recipe = AiFixtures::recipe();
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $source = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('source-'.$document->id, $domain),
    );
    $representation = DocumentStorageFixtures::upload('rep-'.$document->id, $domain);
    $repId = app(ProcessTransaction::class)->run(function () use ($source, $representation, $recipe, $domain): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $source->head,
            $representation,
            $recipe->preparationHash,
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });
    $run = new AnalysisRunSnapshot(
        LedgerFixtures::uuid(),
        $source->id,
        $repId,
        $representation->hash,
        $recipe,
        1,
        $source->head->generation,
        2,
        'fixture-fairness',
    );
    $windows = [];
    for ($i = 0; $i < $windowCount; $i++) {
        $start = $i;
        $range = new RowRange($start, $start + 2);
        $windows[] = new AnalysisWindowSnapshot(
            LedgerFixtures::uuid(),
            $run,
            "rows:{$start}:".($start + 2),
            $range,
            1,
            ["p0:r{$start}" => 0, 'p0:r'.($start + 1) => 0],
        );
    }
    app(ProcessTransaction::class)->run(function () use ($run, $windows, $document): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR NO KEY UPDATE', [$document->id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR NO KEY UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        app(AnalysisRepository::class)->storeWindowsLocked($run, $windows);
        $lastRange = new RowRange(0, count($windows) + 1);
        app(AnalysisPlanRepository::class)->sealLocked($run, [new AnalysisWindowPlan($run, 1, $lastRange, $windows)]);
    });

    $works = [];
    foreach ($windows as $idx => $window) {
        $workId = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(function () use ($workId, $run, $window, $cohort): void {
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $workId,
                input: new ExtractionWindowInput($run->id, $window->windowKey, $run->recipe->hash),
                inputRevision: 1,
                intentId: null,
                cohortKey: $cohort,
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });
        if ($ageSeconds > 0) {
            ExecutionFixtures::age($workId, $ageSeconds - $idx);
        }
        $works[] = $workId;
    }

    return ['version_id' => $source->id, 'run' => $run, 'works' => $works];
}

// ---------------------------------------------------------------------------
// WorkStoreRepository::supersedeLocked() releases prc_operation_intents
// ---------------------------------------------------------------------------

test('supersedeLocked освобождает active download intent, активирует pending и восстанавливает revalidation', function (): void {
    FinalizeFixtures::authority([StageCode::Download]);
    $document = Document::factory()->create(['next_revalidation_due_at' => null]);
    $version = DocumentVersion::factory()->create(['document_id' => $document->id]);
    DB::table('prc_documents')->where('id', $document->id)->update(['current_version_id' => $version->id]);

    $activeIntent = LedgerFixtures::uuid();
    $pendingIntent = LedgerFixtures::uuid();
    $subject = new SubjectKey(SubjectKind::Document, $document->id);

    app(ProcessTransaction::class)->run(function () use ($activeIntent, $pendingIntent, $subject): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: $activeIntent,
            intentKey: LedgerFixtures::hash('pc1:active:'.$activeIntent->value),
            stage: StageCode::Download,
            subject: $subject,
            semanticPolicyHash: LedgerFixtures::hash('sem'),
            accessPolicyHash: LedgerFixtures::hash('acc'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
        app(WorkStoreRepository::class)->storeIntent(
            id: $pendingIntent,
            intentKey: LedgerFixtures::hash('pc1:pending:'.$pendingIntent->value),
            stage: StageCode::Download,
            subject: $subject,
            semanticPolicyHash: LedgerFixtures::hash('sem'),
            accessPolicyHash: LedgerFixtures::hash('acc'),
            cycleSeq: 2,
            expectedHeadGeneration: 1,
            state: IntentState::Pending,
        );
    });

    $activeWork = LedgerFixtures::storeWork(LedgerFixtures::downloadInput($document->id, $activeIntent), intentId: $activeIntent);
    LedgerFixtures::storeWork(new DownloadInput($document->id, $pendingIntent, 2, LedgerFixtures::hash('access')), intentId: $pendingIntent);

    // Admit & run the first download work, then bump head_generation while running.
    $lease = FinalizeFixtures::running($activeWork);
    DB::update('UPDATE prc_documents SET head_generation = 2 WHERE id = ?', [$document->id]);

    $completion = app(WorkFinalizer::class)->finish($lease, FinalizeFixtures::succeeded(StageCode::Download, 'stale'));

    expect($completion->state?->value)->toBe('superseded')
        ->and(ExecutionFixtures::work($activeWork)->state)->toBe('superseded')
        ->and(DB::table('prc_operation_intents')->where('id', $activeIntent->value)->value('state'))->toBe('terminal')
        ->and(DB::table('prc_operation_intents')->where('id', $pendingIntent->value)->value('state'))->toBe('active')
        ->and(DB::table('prc_operation_intents')->where('id', $pendingIntent->value)->value('expected_head_generation'))->toBe(2);

    // Superseding a download with NO pending intent also marks intent terminal and restores next_revalidation_due_at.
    $doc2 = Document::factory()->create([
        'next_revalidation_due_at' => null,
        'source_document_key' => 'pc1-doc2',
        'source_key_version' => 1,
        'access_descriptor' => json_encode(['url' => 'https://zakupki.gov.ru/pc1-doc2'], JSON_THROW_ON_ERROR),
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
    ]);
    $ver2 = DocumentVersion::factory()->create(['document_id' => $doc2->id]);
    DB::table('prc_documents')->where('id', $doc2->id)->update(['current_version_id' => $ver2->id]);
    $intent2 = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(function () use ($intent2, $doc2): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: $intent2,
            intentKey: LedgerFixtures::hash('pc1:doc2:'.$intent2->value),
            stage: StageCode::Download,
            subject: new SubjectKey(SubjectKind::Document, $doc2->id),
            semanticPolicyHash: LedgerFixtures::hash('sem2'),
            accessPolicyHash: LedgerFixtures::hash('acc2'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
    });
    $work2 = LedgerFixtures::storeWork(LedgerFixtures::downloadInput($doc2->id, $intent2), intentId: $intent2);
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');
    DB::update('UPDATE prc_documents SET head_generation = 2 WHERE id = ?', [$doc2->id]);

    expect(app(AdmissionRepository::class)->admit($work2, FairnessCursor::empty(), 1)->status)->toBe(AdmissionStatus::Superseded)
        ->and(DB::table('prc_operation_intents')->where('id', $intent2->value)->value('state'))->toBe('terminal')
        ->and(DB::table('prc_documents')->where('id', $doc2->id)->value('next_revalidation_due_at'))->not->toBeNull();

    // DocumentWorkRepository must not be deadlocked for future revalidation once due.
    DB::update("UPDATE prc_documents SET next_revalidation_due_at = clock_timestamp() - interval '1 minute' WHERE id = ?", [$doc2->id]);
    expect(app(DocumentWorkRepository::class)->dueRevalidationDocumentIds())->toContain($doc2->id);
});

test('supersedeLocked сохраняет active detail intent при переносе на repinned successor', function (): void {
    ExecutionFixtures::authority([StageCode::Detail]);
    $procurement = Procurement::factory()->create();
    $intent = LedgerFixtures::uuid();
    app(ProcessTransaction::class)->run(function () use ($intent, $procurement): void {
        app(WorkStoreRepository::class)->storeIntent(
            id: $intent,
            intentKey: LedgerFixtures::hash('pc1:detail:'.$intent->value),
            stage: StageCode::Detail,
            subject: new SubjectKey(SubjectKind::Procurement, $procurement->id),
            semanticPolicyHash: LedgerFixtures::hash('sem-detail'),
            accessPolicyHash: LedgerFixtures::hash('acc-detail'),
            cycleSeq: 1,
            expectedHeadGeneration: 1,
            state: IntentState::Active,
        );
    });
    $work = LedgerFixtures::storeWork(LedgerFixtures::detailInput($procurement->id, $intent), intentId: $intent);
    ExecutionFixtures::ensureWorkScopes(StageCode::Detail, 'manual');
    DB::update('UPDATE prc_procurements SET head_generation = 2 WHERE id = ?', [$procurement->id]);

    expect(app(AdmissionRepository::class)->admit($work, FairnessCursor::empty(), 1)->status)->toBe(AdmissionStatus::Superseded)
        ->and(ExecutionFixtures::work($work)->state)->toBe('superseded')
        ->and(DB::table('prc_operation_intents')->where('id', $intent->value)->value('state'))->toBe('active')
        ->and(DB::table('prc_operation_intents')->where('id', $intent->value)->value('expected_head_generation'))->toBe(2)
        ->and(DB::table('prc_process_work')->where('intent_id', $intent->value)->where('state', 'ready')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Non-failing PreparationSourceSuperseded
// ---------------------------------------------------------------------------

test('PrepareSourceRepository кидает PreparationSourceSuperseded и WorkRunner переводит в superseded без fault budget и handler_hold', function (): void {
    // BlobStore::put requires no outer RefreshDatabase transaction.
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        FinalizeFixtures::authority([StageCode::Prepare]);
        $domain = DocumentStorageFixtures::domain(1073741824, 'pc3-prepare');
        $policy = app(PreparePolicy::class);

        // First verify PrepareSourceRepository::get() directly (including when old blob is deletion_marked!).
        for ($i = 0; $i < 4; $i++) {
            $document = DocumentStorageFixtures::document();
            $v1 = DocumentStorageFixtures::observe(
                new DocumentHead($document->id, 1, null),
                DocumentStorageFixtures::upload("%PDF-1.4 old-{$i}", $domain),
            );
            $work = new WorkId(LedgerFixtures::uuid());
            app(ProcessTransaction::class)->run(function () use ($work, $v1, $policy): void {
                app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                    id: $work,
                    input: new PrepareInput($v1->id, $policy->hash),
                    inputRevision: $v1->head->generation,
                    intentId: null,
                    cohortKey: 'manual',
                    platformId: null,
                    originRunId: null,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ));
            });
            expect(app(WorkFeeder::class)->tick('prepare'))->toBe(1);

            $delivery = ExecutionFixtures::delivery($work);
            $claim = app(WorkStoreRepository::class)->claim($work, $delivery);
            expect($claim->status)->toBe(ClaimStatus::Claimed);

            DocumentStorageFixtures::observe($v1->head, DocumentStorageFixtures::upload("%PDF-1.4 new-{$i}", $domain));
            if ($i === 0) {
                DB::table('prc_document_blobs')->where('id', $v1->blob->id->value)->update(['deletion_marked_at' => DB::raw('clock_timestamp()')]);
            }

            expect(fn () => app(PrepareSourceRepository::class)->get($v1->id))->toThrow(PreparationSourceSuperseded::class);

            $res = app(WorkFinalizer::class)->finishInputSuperseded($claim->lease);
            expect($res->state?->value)->toBe('superseded');
        }

        // End-to-end WorkRunner::runDelivery test: document revalidates between claim and PrepareSourceRepository::get().
        $revalidatingHandler = new class(app(PrepareSourceRepository::class)) implements StageHandler
        {
            public ?Closure $beforeRead = null;

            public function __construct(private readonly PrepareSourceRepository $sources) {}

            public function execute(WorkInput $input, ExecutionContext $execution): StageOutcome
            {
                if (! $input instanceof PrepareInput) {
                    throw new InvalidArgumentException('PrepareInput expected.');
                }
                if ($this->beforeRead !== null) {
                    ($this->beforeRead)();
                }
                $this->sources->get($input->documentVersionId);

                return FinalizeFixtures::succeeded(StageCode::Prepare, 'unreachable');
            }
        };
        app(StageRegistry::class)->bindHandler(StageCode::Prepare, $revalidatingHandler);

        for ($j = 0; $j < 4; $j++) {
            $document = DocumentStorageFixtures::document();
            $v1 = DocumentStorageFixtures::observe(
                new DocumentHead($document->id, 1, null),
                DocumentStorageFixtures::upload("%PDF-1.4 runner-old-{$j}", $domain),
            );
            $work = new WorkId(LedgerFixtures::uuid());
            app(ProcessTransaction::class)->run(function () use ($work, $v1, $policy): void {
                app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                    id: $work,
                    input: new PrepareInput($v1->id, $policy->hash),
                    inputRevision: $v1->head->generation,
                    intentId: null,
                    cohortKey: 'manual',
                    platformId: null,
                    originRunId: null,
                    priority: 100,
                    eventId: LedgerFixtures::uuid(),
                    projectionMessageId: LedgerFixtures::uuid(),
                ));
            });
            expect(app(WorkFeeder::class)->tick('prepare'))->toBe(1);

            $revalidatingHandler->beforeRead = static function () use ($v1, $domain, $j): void {
                DocumentStorageFixtures::observe($v1->head, DocumentStorageFixtures::upload("%PDF-1.4 runner-new-{$j}", $domain));
            };

            $envelope = DeliveryEnvelope::fromScalars($work->value->value, ExecutionFixtures::delivery($work)->value, LedgerFixtures::uuid()->value, 1);
            expect(app(WorkRunner::class)->runDelivery($envelope))->toBe(DeliveryOutcome::Executed);

            $row = ExecutionFixtures::work($work);
            $attempt = DB::table('prc_process_attempts')->where('work_id', $work->value->value)->sole();
            expect([$row->state, $row->reason_code, $row->item_failures])->toBe(['superseded', 'input_invalidated', 0])
                ->and($attempt->terminal_kind)->toBe('superseded')
                ->and($attempt->fault_signature)->toBeNull()
                ->and(DB::table('prc_process_reservations')->where('work_id', $work->value->value)->count())->toBe(0);
        }

        // Even after 8 superseded prepare works in <1 min, fault detector leaves prepare handler healthy with 0 incidents!
        expect(app(RecoveryReconciler::class)->sweepHandlerFaults())->toBe(0)
            ->and(DB::table('prc_process_handler_holds')->where('stage', 'prepare')->value('state'))->toBe('healthy')
            ->and(DB::table('prc_process_incidents')->count())->toBe(0);
    } finally {
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

// ---------------------------------------------------------------------------
// waitForCapacityLocked(), projectionLag, RetentionService, bounded
//       dispatch_claim_until, instant wake from WorkFinalizer
// ---------------------------------------------------------------------------

test('CapacityWait не ломает projectionLag и RetentionService, ограничивает dispatch_claim_until и мгновенно будится из WorkFinalizer', function (): void {
    $platform = Platform::query()->where('code', 'eis')->first() ?? Platform::factory()->create(['code' => 'eis']);
    FinalizeFixtures::authority([StageCode::Listing, StageCode::Detail], lanes: [
        'acquisition' => ['max_outstanding' => 6, 'max_running' => 2, 'low_watermark' => 5, 'refill_max' => 6],
        'acquisition.listing' => ['max_outstanding' => 6, 'max_running' => 1, 'low_watermark' => 5, 'refill_max' => 6],
        'acquisition.detail' => ['max_outstanding' => 6, 'max_running' => 2, 'low_watermark' => 5, 'refill_max' => 6],
    ]);
    $listingA = ExecutionFixtures::listingWork('platform:eis');
    $listingB = ExecutionFixtures::listingWork('platform:eis');
    $detailA = ExecutionFixtures::detailWork('platform:eis');
    $detailB = ExecutionFixtures::detailWork('platform:eis');
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(4);

    $works = app(WorkStoreRepository::class);
    $leaseListingA = $works->claim($listingA, ExecutionFixtures::delivery($listingA))->lease;
    $leaseDetailA = $works->claim($detailA, ExecutionFixtures::delivery($detailA))->lease;
    expect($leaseListingA)->not->toBeNull()->and($leaseDetailA)->not->toBeNull();

    // Both listingB and detailB hit CapacityWait -> delayed work_wake 5..10s, zero capacity_wait transitions.
    expect($works->claim($listingB, ExecutionFixtures::delivery($listingB))->status)->toBe(ClaimStatus::CapacityWait)
        ->and($works->claim($detailB, ExecutionFixtures::delivery($detailB))->status)->toBe(ClaimStatus::CapacityWait)
        ->and(DB::table('prc_process_transitions')->where('reason_code', 'capacity_wait')->count())->toBe(0);

    // Bounded dispatch_claim_until: once admitted_at + 2 * claim_visibility is reached, CapacityWait does NOT extend further.
    DB::update("UPDATE prc_admission_groups SET admitted_at = clock_timestamp() - interval '580 seconds' WHERE work_id = ?", [$listingB->value->value]);
    DB::update(
        "UPDATE prc_process_work w
         SET dispatch_claim_until = g.admitted_at + interval '600 seconds'
         FROM prc_admission_groups g
         WHERE w.id = ? AND g.work_id = w.id AND g.state <> 'released'",
        [$listingB->value->value],
    );
    $beforeClaimUntil = DB::table('prc_process_work')->where('id', $listingB->value->value)->value('dispatch_claim_until');

    expect($works->claim($listingB, ExecutionFixtures::delivery($listingB))->status)->toBe(ClaimStatus::CapacityWait);
    $afterClaimUntil = DB::table('prc_process_work')->where('id', $listingB->value->value)->value('dispatch_claim_until');
    expect($afterClaimUntil)->toBe($beforeClaimUntil);

    // Restore valid future claim window on listingB and verify selective slot wake from WorkFinalizer:
    // Make listingB's wake slightly older than detailB's, then finish detailA while listingA still holds acquisition.listing (1/1).
    $listingBGen = ExecutionFixtures::delivery($listingB)->value;
    $detailBGen = ExecutionFixtures::delivery($detailB)->value;
    DB::update("UPDATE prc_process_outbox SET available_at = clock_timestamp() + interval '7 seconds' WHERE dedup_key = ?", ['wake:'.$listingB->value->value.':'.$listingBGen]);
    DB::update("UPDATE prc_process_outbox SET available_at = clock_timestamp() + interval '9 seconds' WHERE dedup_key = ?", ['wake:'.$detailB->value->value.':'.$detailBGen]);

    // Finish detailA: frees parent slot (acquisition 1/2) & detail slot (0/2), while acquisition.listing is still 1/1!
    expect(app(WorkFinalizer::class)->finish($leaseDetailA, FinalizeFixtures::succeeded(StageCode::Detail, 'slot-freed'))->state?->value)->toBe('succeeded');

    $detailBWakeDelay = (float) DB::selectOne('SELECT extract(epoch FROM available_at - clock_timestamp()) AS d FROM prc_process_outbox WHERE dedup_key = ?', ['wake:'.$detailB->value->value.':'.$detailBGen])->d;
    $listingBWakeDelay = (float) DB::selectOne('SELECT extract(epoch FROM available_at - clock_timestamp()) AS d FROM prc_process_outbox WHERE dedup_key = ?', ['wake:'.$listingB->value->value.':'.$listingBGen])->d;
    expect($detailBWakeDelay)->toBeLessThanOrEqual(0.5)
        ->and($listingBWakeDelay)->toBeGreaterThan(3.0);

    // Now finish listingA -> listingB's delayed work_wake is immediately pulled to clock_timestamp() and claimable!
    expect(app(WorkFinalizer::class)->finish($leaseListingA, FinalizeFixtures::succeeded(StageCode::Listing, 'slot-freed-2'))->state?->value)->toBe('succeeded');
    $listingBWakeDelayAfter = (float) DB::selectOne('SELECT extract(epoch FROM available_at - clock_timestamp()) AS d FROM prc_process_outbox WHERE dedup_key = ?', ['wake:'.$listingB->value->value.':'.$listingBGen])->d;
    expect($listingBWakeDelayAfter)->toBeLessThanOrEqual(0.5);

    $claimedWakes = app(OutboxRepository::class)->claim(OutboxKind::WorkWake, LedgerFixtures::uuid(), 10, 30);
    $claimedWorkIds = array_map(static fn ($m): string => (string) (json_decode($m->payload->json, true)['work_id'] ?? ''), $claimedWakes);
    expect($claimedWorkIds)->toContain($detailB->value->value)->toContain($listingB->value->value);

    // Age the fixture before projection. Receipts reference both occurred_at and event_id.
    $historicalDays = [now('UTC')->subDays(400), now('UTC')->subDays(399)];
    app(PartitionCoverage::class)->ensureMonths('prc_process_transitions', $historicalDays);
    app(PartitionCoverage::class)->ensureDays('prc_process_projection_receipts', $historicalDays);
    DB::table('prc_process_transitions')->where('work_id', $listingA->value->value)
        ->update(['occurred_at' => DB::raw("clock_timestamp() - interval '400 days'")]);

    // Project all real transitions -> projectionLag must be 0 even if a legacy historical capacity_wait row exists without a receipt!
    $projector = app(MetricProjector::class);
    $projector->ensureStates();
    foreach (DB::table('prc_process_transitions')->pluck('event_id') as $eventId) {
        $projector->apply(new ProcessUuid((string) $eventId));
        DB::table('prc_process_outbox')->where('dedup_key', 'project:'.$eventId)->update(['published_at' => DB::raw('clock_timestamp()')]);
    }

    // Inject a pre-fix historical capacity_wait transition row (no outbox, no receipt) aged 400 days on terminal listingA.
    $legacyEventId = LedgerFixtures::uuid();
    $maxSeq = (int) DB::table('prc_process_transitions')->where('work_id', $listingA->value->value)->max('entity_seq');
    DB::insert(
        "INSERT INTO prc_process_transitions
           (event_id, entity_kind, work_id, entity_seq, previous_state, new_state, reason_code, actor_kind, generation, schema_version, occurred_at)
         VALUES (?, 'work', ?, ?, 'admitted', 'admitted', 'capacity_wait', 'worker', 0, 1, clock_timestamp() - interval '400 days')",
        [$legacyEventId->value, $listingA->value->value, $maxSeq + 100],
    );
    // Keep a later terminal transition so legacyEventId is not the tombstone (last entity_seq) of listingA.
    $tombstoneId = LedgerFixtures::uuid();
    DB::insert(
        "INSERT INTO prc_process_transitions
           (event_id, entity_kind, work_id, entity_seq, previous_state, new_state, reason_code, actor_kind, generation, schema_version, occurred_at)
         VALUES (?, 'work', ?, ?, 'running', 'succeeded', null, 'worker', 1, 1, clock_timestamp() - interval '399 days')",
        [$tombstoneId->value, $listingA->value->value, $maxSeq + 101],
    );
    $projector->apply($tombstoneId);

    // 1. PlatformMetricsReadRepository::projectionLag ignores unprojected legacy capacity_wait!
    $metrics = app(PlatformMetricsReadRepository::class)->read(new PlatformCode($platform->code));
    expect($metrics->projectionLag->value)->toBe(0);

    // 2. ProjectionRebuilder ignores legacy capacity_wait without inflating totals!
    $totalsBeforeRebuild = DB::table('prc_process_metric_totals')->where('projector_key', 'work_transitions')->orderBy('dimension_key')->pluck('value', 'dimension_key')->all();
    $rebuild = app(ProjectionRebuilder::class)->rebuild('work_transitions');
    $totalsAfterRebuild = DB::table('prc_process_metric_totals')->where('projector_key', 'work_transitions')->where('generation', $rebuild->newGeneration)->orderBy('dimension_key')->pluck('value', 'dimension_key')->all();
    expect($totalsAfterRebuild)->toBe($totalsBeforeRebuild);

    // 3. ProjectionRetention & RetentionService cleanly prune the legacy capacity_wait event without getting stuck!
    $pruned = app(RetentionService::class)->prune(new DateTimeImmutable);
    expect($pruned->pruned)->toBeGreaterThanOrEqual(1)
        ->and($pruned->ineligible)->toBe(0)
        ->and(DB::table('prc_process_transitions')->where('event_id', $legacyEventId->value)->exists())->toBeFalse()
        ->and(app(ProjectionRetention::class)->prune([$legacyEventId])->ineligible)->toBe(0);
});

// ---------------------------------------------------------------------------
// Indexed parentEligiblePairs, cursor pagination in admitNext,
//                 and max_concurrent_windows_per_document anti-monopoly limit
// ---------------------------------------------------------------------------

test('parentEligiblePairs и eligiblePairs используют partial index prc_process_work_fairness_idx без SELECT DISTINCT по всей очереди', function (): void {
    ExecutionFixtures::authority([StageCode::Listing, StageCode::Detail]);
    ExecutionFixtures::listingWork('platform:aaa');
    ExecutionFixtures::listingWork('platform:bbb');
    ExecutionFixtures::detailWork('platform:aaa');
    $work = ExecutionFixtures::listingWork('platform:aaa');
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'platform:aaa');
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'platform:bbb');
    ExecutionFixtures::ensureWorkScopes(StageCode::Detail, 'platform:aaa');

    $pairQueries = [];
    DB::listen(static function (QueryExecuted $query) use (&$pairQueries): void {
        if (str_contains($query->sql, 'stage_cohorts')) {
            $pairQueries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        }
    });

    expect(app(AdmissionRepository::class)->eligiblePairs([StageCode::Listing, StageCode::Detail]))->toHaveCount(3)
        ->and(app(AdmissionRepository::class)->admit($work, FairnessCursor::empty(), 2)->status)->toBe(AdmissionStatus::Admitted)
        ->and($pairQueries)->toHaveCount(3); // eligiblePairs + unlocked parentEligiblePairs + locked parentEligiblePairs

    foreach ($pairQueries as $captured) {
        expect($captured['sql'])->not->toContain('SELECT DISTINCT')
            ->and($captured['sql'])->toContain('EXISTS (');
    }

    // Verify PostgreSQL planner uses prc_process_work_fairness_idx for the loose index scan + EXISTS probe.
    // The fixture tables hold a handful of rows and have no statistics, so the planner's choice between the
    // index and a scan is arbitrary; ANALYZE plus no seqscan/bitmap scan makes the index the only legal path.
    DB::statement('ANALYZE prc_process_work');
    DB::transaction(function () use ($pairQueries): void {
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_bitmapscan = off');
        $plan = implode("\n", array_map(
            static fn (object $row): string => (string) $row->{'QUERY PLAN'},
            DB::select('EXPLAIN (COSTS OFF) '.$pairQueries[1]['sql'], $pairQueries[1]['bindings']),
        ));
        expect($plan)->toContain('prc_process_work_fairness_idx');
    });
});

test('WorkFeeder::admitNext курсорно пагинирует мимо заблокированных/битых задач #1..#6 и допускает #7..#8', function (): void {
    config()->set('process.admission.candidate_limit', 5);
    ExecutionFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 4],
        'acquisition.listing' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 4],
    ]);

    // First 6 works (older) have corrupt orphan admission groups -> InvariantViolation on admit (not admitted!).
    $blocked = [];
    for ($i = 0; $i < 6; $i++) {
        $w = ExecutionFixtures::listingWork('manual');
        ExecutionFixtures::age($w, 100 - $i);
        DB::insert(
            "INSERT INTO prc_admission_groups (id, work_id, dispatch_generation, required_lane_set_hash, state, admitted_at)
             VALUES (?, ?, 1, decode(?, 'hex'), 'admitted', clock_timestamp())",
            [LedgerFixtures::uuid()->value, $w->value->value, ExecutionFixtures::hash('orphan-'.$i)->hex],
        );
        $blocked[] = $w;
    }

    // Works #7 and #8 are healthy and sit strictly past candidate_limit = 5!
    $healthy7 = ExecutionFixtures::listingWork('manual');
    $healthy8 = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::age($healthy7, 10);
    ExecutionFixtures::age($healthy8, 5);

    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(2)
        ->and(ExecutionFixtures::work($healthy7)->state)->toBe('admitted')
        ->and(ExecutionFixtures::work($healthy8)->state)->toBe('admitted');

    foreach ($blocked as $w) {
        expect(ExecutionFixtures::work($w)->state)->toBe('ready');
    }
});

test('anti-monopoly лимит max_concurrent_windows_per_document распределяет пул extraction между разными документами', function (): void {
    // BlobStore::put requires no outer RefreshDatabase transaction.
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        config()->set('process.admission.candidate_limit', 5);
        pcSetupExtractionAuthority([
            'analysis' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
            'analysis.extraction' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
        ]);

        /** @var PipelineConcurrencySettings $settings */
        $settings = app(PipelineConcurrencySettings::class);
        $originalMaxWindows = $settings->max_concurrent_windows_per_document;
        $settings->max_concurrent_windows_per_document = 2;
        $settings->save();
        // Reset lanes after SettingsSaved synchronizer so max_outstanding=10 stays exact for this 5x2 pool assertion.
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 10, max_running = 10, low_watermark = 9, refill_max = 10 WHERE lane_key IN ('analysis', 'analysis.extraction')");

        // Giant Document 1 has 10 oldest windows; Documents 2..5 each have 3 newer windows.
        $docs = [];
        $docs[0] = pcCreateDocumentExtractionWindows(10, 'platform:eis', ageSeconds: 300);
        for ($d = 1; $d <= 4; $d++) {
            $docs[$d] = pcCreateDocumentExtractionWindows(3, 'platform:eis', ageSeconds: 100 - $d * 10);
        }

        expect(app(WorkFeeder::class)->tick('analysis'))->toBe(10);

        // Every single one of the 5 documents must receive EXACTLY 2 admitted windows!
        foreach ($docs as $doc) {
            $admittedCount = DB::table('prc_process_work')
                ->whereIn('id', array_map(static fn (WorkId $w): string => $w->value->value, $doc['works']))
                ->where('state', 'admitted')
                ->count();
            expect($admittedCount)->toBe(2);
        }

        // Direct AdmissionRepository::admit() on Document 1's 3rd window returns DocumentCapped under lock!
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 15 WHERE lane_key IN ('analysis', 'analysis.extraction')");
        $cursorRow = DB::table('prc_process_lanes')->where('lane_key', 'analysis')->value('fairness_cursor');
        $cursor = app(ProcessPayloadCodec::class)->decodeFairnessCursor(
            new VersionedPayload((string) $cursorRow, 1),
        );
        $doc1Remaining = array_values(array_filter(
            $docs[0]['works'],
            static fn (WorkId $w): bool => ExecutionFixtures::work($w)->state === 'ready',
        ));
        expect(app(AdmissionRepository::class)->admit($doc1Remaining[0], $cursor, 1)->status)
            ->toBe(AdmissionStatus::DocumentCapped)
            ->and(ExecutionFixtures::work($doc1Remaining[0])->state)->toBe('ready');

        // Also verify DocumentExtractionInput (owner column analysis_run_id) respects the same per-document cap!
        $wholeDocWork = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(function () use ($wholeDocWork, $docs): void {
            app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
                id: $wholeDocWork,
                input: new DocumentExtractionInput($docs[0]['run']->id, $docs[0]['run']->recipe->hash),
                inputRevision: 1,
                intentId: null,
                cohortKey: 'platform:eis',
                platformId: null,
                originRunId: null,
                priority: 100,
                eventId: LedgerFixtures::uuid(),
                projectionMessageId: LedgerFixtures::uuid(),
            ));
        });
        expect(app(AdmissionRepository::class)->admit($wholeDocWork, $cursor, 1)->status)
            ->toBe(AdmissionStatus::DocumentCapped);

        // Raising max_concurrent_windows_per_document to 3 immediately unblocks Document 1's 3rd window!
        $settings->max_concurrent_windows_per_document = 3;
        $settings->save();
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 15 WHERE lane_key IN ('analysis', 'analysis.extraction')");
        expect(app(AdmissionRepository::class)->admit($doc1Remaining[0], $cursor, 1)->status)
            ->toBe(AdmissionStatus::Admitted);
    } finally {
        if (isset($originalMaxWindows)) {
            $restore = app(PipelineConcurrencySettings::class);
            if ($restore->max_concurrent_windows_per_document !== $originalMaxWindows) {
                $restore->max_concurrent_windows_per_document = $originalMaxWindows;
                $restore->save();
            }
        }
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

// ---------------------------------------------------------------------------
// InvariantRepository REPEATABLE READ READ ONLY, merged lockStorageDomains,
//       and $heartbeat() in DocumentStorageReconciler
// ---------------------------------------------------------------------------

test('InvariantScan использует REPEATABLE READ READ ONLY без FOR SHARE на prc_control_scopes и prc_process_lanes', function (): void {
    // Release RefreshDatabase's outer transaction so InvariantScan opens a real outermost REPEATABLE READ READ ONLY tx.
    DB::commit();
    ExecutionFixtures::truncateLedger();
    try {
        FinalizeFixtures::authority([StageCode::Listing]);
        $work = ExecutionFixtures::listingWork();
        FinalizeFixtures::running($work);

        $sqls = [];
        DB::listen(static function (QueryExecuted $query) use (&$sqls): void {
            $sqls[] = $query->sql;
        });

        expect(app(InvariantScan::class)->reconcile())->toBe(0);

        expect(collect($sqls)->contains(static fn (string $sql): bool => str_contains($sql, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')))->toBeTrue()
            ->and(collect($sqls)->contains(static fn (string $sql): bool => str_contains($sql, 'FOR SHARE')))->toBeFalse();
    } finally {
        ExecutionFixtures::truncateLedger();
        DB::beginTransaction();
    }
});

test('AuthorityRepository::lockPrefix объединяет все storage_domain_id в один отсортированный запрос lockStorageDomains', function (): void {
    ExecutionFixtures::authority([StageCode::Download]);
    $domainA = new ProcessUuid('00000000-0000-4000-8000-000000000001');
    $domainB = new ProcessUuid('ffffffff-ffff-4fff-bfff-ffffffffffff');
    $capacity = app(StorageCapacityRepository::class);
    $capacity->ensureDomain($domainB, 'pc6.domain.b', 10_000, 9_000);
    $capacity->ensureDomain($domainA, 'pc6.domain.a', 10_000, 9_000);

    $document = Document::factory()->create();
    $work = ExecutionFixtures::store(LedgerFixtures::downloadInput($document->id, LedgerFixtures::uuid()), 'manual', 100);
    ExecutionFixtures::ensureWorkScopes(StageCode::Download, 'manual');
    $snapshot = app(AuthorityRepository::class)->readAuthoritySnapshot($work);
    expect($snapshot)->toBeInstanceOf(AuthoritySnapshot::class);

    $storageLockQueries = [];
    DB::listen(static function (QueryExecuted $query) use (&$storageLockQueries): void {
        if (str_contains($query->sql, 'FROM prc_storage_domains') && str_contains($query->sql, 'FOR UPDATE')) {
            $storageLockQueries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        }
    });

    // Pass domainB via storageDomains and domainA via DownloadCapacityLocks (StorageDomainLocks):
    // must merge into a SINGLE sorted query [domainA, domainB], never two separate lock queries!
    app(ProcessTransaction::class)->run(function () use ($snapshot, $domainA, $domainB): void {
        app(AuthorityRepository::class)->lockPrefix(
            $snapshot,
            skipLockedWork: false,
            publication: new DownloadCapacityLocks([$domainA]),
            storageDomains: [$domainB],
        );
    });

    expect($storageLockQueries)->toHaveCount(1)
        ->and($storageLockQueries[0]['bindings'])->toBe([$domainA->value, $domainB->value])
        ->and($storageLockQueries[0]['sql'])->toContain('ORDER BY id FOR UPDATE');
});

test('DocumentStorageReconciler вызывает $heartbeat() на каждом элементе и удерживает DaemonHealth::Healthy при долгом тике', function (): void {
    // ArtifactGarbageCollector enforces TransactionGuard::forbidActive('Artifact deletion').
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        FinalizeFixtures::authority([StageCode::Listing]);
        $domain = DocumentStorageFixtures::domain(100_000, 'pc6-hb');
        $capacity = app(StorageCapacityRepository::class);
        $ownerWork = ExecutionFixtures::listingWork();
        $ownerLease = FinalizeFixtures::running($ownerWork);
        app(WorkFinalizer::class)->finish($ownerLease, FinalizeFixtures::succeeded(StageCode::Listing, 'pc6-owner-done'));

        $seedAbandoned = static function (string $prefix, int $count) use ($capacity, $domain, $ownerWork, $ownerLease): void {
            for ($i = 0; $i < $count; $i++) {
                $req = new StorageReservationRequest(
                    LedgerFixtures::uuid(),
                    $domain,
                    LedgerFixtures::uuid(),
                    1,
                    512,
                    StoragePhase::Download,
                    'local',
                    $ownerWork->value,
                    $ownerLease->attemptId,
                );
                app(ProcessTransaction::class)->run(function () use ($capacity, $domain, $req): void {
                    $capacity->lockDomains([$domain]);
                    expect($capacity->reserveLocked($req))->toBeTrue();
                });
                Storage::disk('local')->put($req->objectKey(), $prefix.'-'.$i);
                $capacity->beginWrite($req);
                $capacity->finishWrite($req);
            }
        };

        // Seed 3 abandoned storage reservations so DocumentStorageReconciler processes multiple items in one tick.
        $seedAbandoned('stale-bytes', 3);

        // Direct call with custom heartbeat closure confirms per-item invocation.
        $beats = 0;
        $reconciler = app(DocumentStorageReconciler::class);
        $cleaned = $reconciler->reconcile(static function () use (&$beats): void {
            $beats++;
        });
        expect($cleaned)->toBe(3)->and($beats)->toBeGreaterThanOrEqual(3);

        // Seed 3 more reservations and run through ReconcileDaemon + DaemonLoop with advancing clock:
        // proves heartbeat refreshes mid-tick so DaemonHealth stays Healthy (never Down!).
        $seedAbandoned('stale-loop', 3);

        $clock = new class implements ProcessClock
        {
            public int $seconds = 0;

            public function dbNow(): DbInstant
            {
                return app(SystemProcessClock::class)->dbNow();
            }

            public function monotonicNs(): int
            {
                return $this->seconds * 1_000_000_000;
            }

            public function sleep(Duration $duration): void {}
        };

        $heartbeats = app(DaemonHeartbeatRepository::class);
        $policy = new DaemonPolicy(app('config'), maxTicks: 1);
        $daemon = new ReconcileDaemon($policy);
        $daemon->register($reconciler);

        // Advance clock past heartbeatSeconds on every storage reservation status update
        // (simulating slow S3 ops inside reconciler so each item must refresh the daemon heartbeat mid-tick!).
        $beatSqlCount = 0;
        $advanceBy = $policy->heartbeatSeconds + 2;
        DB::listen(static function (QueryExecuted $query) use ($clock, $advanceBy, &$beatSqlCount): void {
            if (str_contains($query->sql, 'UPDATE prc_storage_reservations')) {
                $clock->seconds += $advanceBy;
            }
            if (str_contains($query->sql, 'UPDATE prc_process_daemon_heartbeats')) {
                $beatSqlCount++;
            }
        });

        $instance = LedgerFixtures::uuid();
        $loop = new DaemonLoop(clock: $clock, heartbeats: $heartbeats, policy: $policy, memoryUsage: static fn (): int => 0);
        expect($loop->run(daemon: $daemon, instance: $instance, shouldStop: static fn (): bool => false))
            ->toBe(DaemonLoop::STOP_MAX_TICKS)
            ->and($beatSqlCount)->toBeGreaterThanOrEqual(3);
    } finally {
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

test('RecoveryRepository соблюдает абсолютный deadline capacity-wait группы — ограничивает redelivery до срока и освобождает группу после истечения', function (): void {
    FinalizeFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 4, 'max_running' => 1, 'low_watermark' => 3, 'refill_max' => 4],
        'acquisition.listing' => ['max_outstanding' => 4, 'max_running' => 1, 'low_watermark' => 3, 'refill_max' => 4],
    ]);
    $holder = ExecutionFixtures::listingWork('manual');
    $waiting = ExecutionFixtures::listingWork('manual');
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(2);

    $works = app(WorkStoreRepository::class);
    expect($works->claim($holder, ExecutionFixtures::delivery($holder))->status)->toBe(ClaimStatus::Claimed)
        ->and($works->claim($waiting, ExecutionFixtures::delivery($waiting))->status)->toBe(ClaimStatus::CapacityWait);

    // 1. Before absolute group deadline (admitted_at + 600s): recovery caps redelivery at admitted_at + 600s, NOT now + 300s.
    DB::update("UPDATE prc_admission_groups SET admitted_at = clock_timestamp() - interval '500 seconds' WHERE work_id = ? AND state <> 'released'", [$waiting->value->value]);
    DB::update("UPDATE prc_process_work SET dispatch_claim_until = clock_timestamp() - interval '10 seconds' WHERE id = ?", [$waiting->value->value]);
    expect(app(RecoveryReconciler::class)->recoverAdmitted())->toBe(1);

    $bounded = DB::selectOne(
        "SELECT w.state, w.dispatch_generation, w.dispatch_claim_until <= g.admitted_at + interval '600 seconds' AS within_deadline
         FROM prc_process_work w
         JOIN prc_admission_groups g ON g.work_id = w.id AND g.state <> 'released'
         WHERE w.id = ?",
        [$waiting->value->value],
    );
    expect([$bounded->state, $bounded->dispatch_generation, $bounded->within_deadline])->toBe(['admitted', 3, true]);

    // 2. Subsequent CapacityWait still keeps dispatch_claim_until <= admitted_at + 600s, and once past deadline recovery releases group + reservations!
    expect($works->claim($waiting, ExecutionFixtures::delivery($waiting))->status)->toBe(ClaimStatus::CapacityWait);
    DB::update("UPDATE prc_admission_groups SET admitted_at = clock_timestamp() - interval '620 seconds' WHERE work_id = ? AND state <> 'released'", [$waiting->value->value]);
    DB::update("UPDATE prc_process_work SET dispatch_claim_until = clock_timestamp() - interval '5 seconds' WHERE id = ?", [$waiting->value->value]);

    expect(app(RecoveryReconciler::class)->recoverAdmitted())->toBe(1);

    $releasedRow = ExecutionFixtures::work($waiting);
    $releasedGroup = DB::table('prc_admission_groups')->where('work_id', $waiting->value->value)->sole();
    expect([$releasedRow->state, $releasedRow->reason_code, $releasedRow->dispatch_claim_until])->toBe(['ready', null, null])
        ->and([$releasedGroup->state, $releasedGroup->release_reason])->toBe(['released', 'claim_expired'])
        ->and(DB::table('prc_process_reservations')->where('work_id', $waiting->value->value)->count())->toBe(0)
        ->and(ExecutionFixtures::laneCounts('acquisition'))->toBe(['outstanding' => 1, 'running' => 1]);

    // Re-queued work can be cleanly re-admitted by WorkFeeder on the next tick!
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($waiting)->state)->toBe('admitted');
});

test('WorkFeeder сохраняет курсор продолжения и не допускает голодания кандидата на странице 21+ при >100 пропущенных строках', function (): void {
    config()->set('process.admission.candidate_limit', 5);
    ExecutionFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 4],
        'acquisition.listing' => ['max_outstanding' => 10, 'max_running' => 4, 'low_watermark' => 9, 'refill_max' => 4],
    ]);

    // Seed 105 persistently skipped works (pages 1..21 at candidate_limit=5) ahead of #106 on page 22.
    $skipped = [];
    for ($i = 0; $i < 105; $i++) {
        $w = ExecutionFixtures::listingWork('manual');
        ExecutionFixtures::age($w, 300 - $i);
        DB::insert(
            "INSERT INTO prc_admission_groups (id, work_id, dispatch_generation, required_lane_set_hash, state, admitted_at)
             VALUES (?, ?, 1, decode(?, 'hex'), 'admitted', clock_timestamp())",
            [LedgerFixtures::uuid()->value, $w->value->value, ExecutionFixtures::hash('starve-'.$i)->hex],
        );
        $skipped[] = $w;
    }

    $page22Healthy = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::age($page22Healthy, 5);

    $feeder = app(WorkFeeder::class);
    expect($feeder->tick('acquisition'))->toBe(0)
        ->and(ExecutionFixtures::work($page22Healthy)->state)->toBe('ready')
        ->and($feeder->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($page22Healthy)->state)->toBe('admitted');

    foreach ($skipped as $w) {
        expect(ExecutionFixtures::work($w)->state)->toBe('ready');
    }
});

test('когорта с исключительно capped-документами не отнимает квоту lane у другой когорты с доступными документами', function (): void {
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        pcSetupExtractionAuthority([
            'analysis' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
            'analysis.extraction' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 10],
        ]);
        /** @var PipelineConcurrencySettings $settings */
        $settings = app(PipelineConcurrencySettings::class);
        $originalMaxWindows = $settings->max_concurrent_windows_per_document;
        $settings->max_concurrent_windows_per_document = 2;
        $settings->save();
        DB::update("UPDATE prc_process_lanes SET max_outstanding = 10, max_running = 10, low_watermark = 9, refill_max = 10 WHERE lane_key IN ('analysis', 'analysis.extraction')");

        // Cohort A (platform:eis): Doc A has 4 windows — admit 2 so Doc A is capped, leaving 2 capped ready windows.
        $cohortA = pcCreateDocumentExtractionWindows(4, 'platform:eis', ageSeconds: 200);
        ExecutionFixtures::ensureWorkScopes(StageCode::Extraction, 'platform:eis');
        ExecutionFixtures::ensureWorkScopes(StageCode::Extraction, 'manual');
        $admissions = app(AdmissionRepository::class);
        expect($admissions->admit($cohortA['works'][0], FairnessCursor::empty(), 1)->status)->toBe(AdmissionStatus::Admitted)
            ->and($admissions->admit($cohortA['works'][1], FairnessCursor::empty()->advance('platform:eis', StageCode::Extraction), 1)->status)->toBe(AdmissionStatus::Admitted);

        // Cohort B (manual): 5 active windows across 3 docs (= ceil(10/2)), plus 3 eligible ready windows on uncapped docs.
        $cohortB1 = pcCreateDocumentExtractionWindows(2, 'manual', ageSeconds: 150);
        $cohortB2 = pcCreateDocumentExtractionWindows(2, 'manual', ageSeconds: 140);
        $cohortB3 = pcCreateDocumentExtractionWindows(1, 'manual', ageSeconds: 130);
        foreach ([...$cohortB1['works'], ...$cohortB2['works'], ...$cohortB3['works']] as $activeB) {
            $row = DB::table('prc_process_lanes')->where('lane_key', 'analysis')->first(['fairness_cursor', 'fairness_cursor_schema_version']);
            $cursor = app(ProcessPayloadCodec::class)->decodeFairnessCursor(new VersionedPayload($row->fairness_cursor, (int) $row->fairness_cursor_schema_version));
            expect($admissions->admit($activeB, $cursor, 1)->status)->toBe(AdmissionStatus::Admitted);
        }

        $cohortBEligible1 = pcCreateDocumentExtractionWindows(2, 'manual', ageSeconds: 100);
        $cohortBEligible2 = pcCreateDocumentExtractionWindows(1, 'manual', ageSeconds: 90);

        // Cohort A has ONLY capped work queued, so Cohort B must be allowed to fill the remaining 3 slots (5 -> 8, total 10)!
        expect(app(WorkFeeder::class)->tick('analysis'))->toBe(3)
            ->and(ExecutionFixtures::laneCounts('analysis'))->toBe(['outstanding' => 10, 'running' => 0]);

        $activeByCohort = $admissions->activeByCohort(DB::table('prc_process_lanes')->where('lane_key', 'analysis')->value('id'));
        expect($activeByCohort)->toHaveCount(2)
            ->and($activeByCohort['manual'] ?? null)->toBe(8)
            ->and($activeByCohort['platform:eis'] ?? null)->toBe(2);

        foreach ([...$cohortBEligible1['works'], ...$cohortBEligible2['works']] as $grantedB) {
            expect(ExecutionFixtures::work($grantedB)->state)->toBe('admitted');
        }
        expect(ExecutionFixtures::work($cohortA['works'][2])->state)->toBe('ready')
            ->and(ExecutionFixtures::work($cohortA['works'][3])->state)->toBe('ready');
    } finally {
        if (isset($originalMaxWindows)) {
            $restore = app(PipelineConcurrencySettings::class);
            if ($restore->max_concurrent_windows_per_document !== $originalMaxWindows) {
                $restore->max_concurrent_windows_per_document = $originalMaxWindows;
                $restore->save();
            }
        }
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

test('ArtifactGarbageCollector ограничивает S3 timeout и обновляет heartbeat между шагами deleteMarked на одном медленном кандидате и длинном батче', function (): void {
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $originalS3 = config('filesystems.disks.s3');
    $originalLiveSeconds = config('process.daemons.live_seconds');
    $originalHeartbeatSeconds = config('process.daemons.heartbeat_seconds');
    try {
        // Tight liveness window (20s TTL, 10s heartbeat throttle): S3 timeout must leave room for worst-case throttle < 20s!
        config()->set('process.daemons.live_seconds', 20);
        config()->set('process.daemons.heartbeat_seconds', 10);

        $domain = DocumentStorageFixtures::domain(100_000, 'pc6-s3-hb');
        $policy = new DaemonPolicy(app('config'), maxTicks: 1);
        $clock = new class implements ProcessClock
        {
            public int $seconds = 0;

            public function dbNow(): DbInstant
            {
                return app(SystemProcessClock::class)->dbNow();
            }

            public function monotonicNs(): int
            {
                return $this->seconds * 1_000_000_000;
            }

            public function sleep(Duration $duration): void {}
        };

        $observedTimeouts = [];
        $configureSlowS3 = static function () use ($clock, &$observedTimeouts): void {
            Storage::forgetDisk('s3');
            config()->set('filesystems.disks.s3', [
                'driver' => 's3',
                'key' => 'test-key',
                'secret' => 'test-secret',
                'region' => 'us-east-1',
                'bucket' => 'test-bucket',
                'endpoint' => 'http://127.0.0.1:9000',
                'use_path_style_endpoint' => true,
                'stream_reads' => true,
                'throw' => true,
                'report' => false,
                'http' => ['connect_timeout' => 5, 'timeout' => 60],
                'http_handler' => static function ($request, array $options) use ($clock, &$observedTimeouts) {
                    $timeout = (float) ($options['timeout'] ?? 0);
                    $observedTimeouts[] = $timeout;
                    $clock->seconds += (int) ceil($timeout);
                    if ($request->getMethod() === 'HEAD') {
                        $res = new Response(404);

                        return Create::rejectionFor([
                            'response' => $res,
                            'connection_error' => false,
                            'exception' => ClientException::create($request, $res),
                        ]);
                    }

                    return Create::promiseFor(new Response(200));
                },
            ]);
        };
        $configureSlowS3();

        $seedMarkedBlob = static function (string $keySuffix) use ($domain): void {
            $id = LedgerFixtures::uuid()->value;
            $hash = hash('sha256', 'pc6-s3-'.$keySuffix);
            DB::insert(
                "INSERT INTO prc_document_blobs
                    (id, storage_domain_id, content_hash, disk, object_key, size_bytes, deletion_generation, verified_at, deletion_marked_at)
                 VALUES (?, ?, decode(?, 'hex'), 's3', ?, 128, 1, clock_timestamp() - interval '1 hour', clock_timestamp() - interval '1 hour')",
                [$id, $domain->value, $hash, 'blobs/pc6-'.$keySuffix],
            );
            DB::update('UPDATE prc_storage_domains SET accounted_durable_bytes = accounted_durable_bytes + 128 WHERE id = ?', [$domain->value]);
        };

        $assertMaxBeatGapBelowLiveness = static function (array $beatTimestamps, int $livenessTtl): void {
            expect(count($beatTimestamps))->toBeGreaterThanOrEqual(2);
            $maxGap = 0;
            for ($i = 1; $i < count($beatTimestamps); $i++) {
                $maxGap = max($maxGap, $beatTimestamps[$i] - $beatTimestamps[$i - 1]);
            }
            expect($maxGap)->toBeLessThan($livenessTtl);
        };

        $beatTimestamps = [];
        $advancedPreIoThrottle = false;
        DB::listen(static function (QueryExecuted $query) use ($clock, $policy, &$beatTimestamps, &$advancedPreIoThrottle): void {
            if (str_starts_with($query->sql, 'UPDATE prc_process_daemon_heartbeats SET last_tick_at')
                || str_starts_with($query->sql, 'INSERT INTO prc_process_daemon_heartbeats')) {
                $beatTimestamps[] = $clock->seconds;
            }
            if (! $advancedPreIoThrottle && str_contains($query->sql, 'FROM prc_document_blobs')) {
                // Simulate 9s already elapsed since last DB heartbeat so pre-I/O heartbeat is throttled (< 10s).
                $advancedPreIoThrottle = true;
                $clock->seconds = $policy->heartbeatSeconds - 1;
            }
        });

        // 1. Single slow candidate starting just before heartbeat throttle boundary (9s < 10s).
        $seedMarkedBlob('single-slow');

        $heartbeats = app(DaemonHeartbeatRepository::class);
        $reconciler = app(DocumentStorageReconciler::class);
        $daemon = new ReconcileDaemon($policy);
        $daemon->register($reconciler);

        $instance = LedgerFixtures::uuid();
        $loop = new DaemonLoop(clock: $clock, heartbeats: $heartbeats, policy: $policy, memoryUsage: static fn (): int => 0);
        expect($loop->run(daemon: $daemon, instance: $instance, shouldStop: static fn (): bool => false))
            ->toBe(DaemonLoop::STOP_MAX_TICKS)
            ->and(DB::table('prc_document_blobs')->where('object_key', 'blobs/pc6-single-slow')->exists())->toBeFalse();

        $assertMaxBeatGapBelowLiveness($beatTimestamps, $policy->liveSeconds);

        $maxExpectedBudget = max(2, intdiv(max(2, $policy->liveSeconds - $policy->heartbeatSeconds), 2));
        expect($observedTimeouts)->not->toBeEmpty();
        foreach ($observedTimeouts as $timeout) {
            expect($timeout)->toBeFloat()
                ->toBeLessThanOrEqual((float) $maxExpectedBudget)
                ->toBeLessThan((float) ($policy->liveSeconds - $policy->heartbeatSeconds - 1));
        }

        // 2. Long batch (> BLOB_BATCH = 25): 30 slow candidates across 2 daemon ticks.
        for ($i = 0; $i < 30; $i++) {
            $seedMarkedBlob('batch-'.$i);
        }
        $beatTimestamps = [];
        $clock->seconds = 0;
        $longPolicy = new DaemonPolicy(app('config'), maxTicks: 2);
        $longDaemon = new ReconcileDaemon($longPolicy);
        $longDaemon->register(app(DocumentStorageReconciler::class));
        $longLoop = new DaemonLoop(clock: $clock, heartbeats: $heartbeats, policy: $longPolicy, memoryUsage: static fn (): int => 0);

        expect($longLoop->run(daemon: $longDaemon, instance: LedgerFixtures::uuid(), shouldStop: static fn (): bool => false))
            ->toBe(DaemonLoop::STOP_MAX_TICKS)
            ->and(DB::table('prc_document_blobs')->where('storage_domain_id', $domain->value)->count())->toBe(0)
            ->and(count($beatTimestamps))->toBeGreaterThanOrEqual(30);

        $assertMaxBeatGapBelowLiveness($beatTimestamps, $longPolicy->liveSeconds);
    } finally {
        Storage::forgetDisk('s3');
        config()->set('filesystems.disks.s3', $originalS3);
        config()->set('process.daemons.live_seconds', $originalLiveSeconds);
        config()->set('process.daemons.heartbeat_seconds', $originalHeartbeatSeconds);
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

test('RecoveryRepository выбирает и освобождает admitted work с истёкшим абсолютным deadline группы даже при будущем dispatch_claim_until', function (): void {
    FinalizeFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 4, 'max_running' => 1, 'low_watermark' => 3, 'refill_max' => 4],
        'acquisition.listing' => ['max_outstanding' => 4, 'max_running' => 1, 'low_watermark' => 3, 'refill_max' => 4],
    ]);
    $holder = ExecutionFixtures::listingWork('manual');
    $waiting = ExecutionFixtures::listingWork('manual');
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(2);

    $works = app(WorkStoreRepository::class);
    expect($works->claim($holder, ExecutionFixtures::delivery($holder))->status)->toBe(ClaimStatus::Claimed)
        ->and($works->claim($waiting, ExecutionFixtures::delivery($waiting))->status)->toBe(ClaimStatus::CapacityWait);

    // Group absolute capacity-wait deadline (admitted_at + 600s) expired, while dispatch_claim_until is still in the future.
    DB::update("UPDATE prc_admission_groups SET admitted_at = clock_timestamp() - interval '620 seconds' WHERE work_id = ? AND state <> 'released'", [$waiting->value->value]);
    DB::update("UPDATE prc_process_work SET dispatch_claim_until = clock_timestamp() + interval '180 seconds' WHERE id = ?", [$waiting->value->value]);

    $selected = array_map(static fn (WorkId $id): string => $id->value->value, app(RecoveryRepository::class)->admittedCandidates(10));
    expect($selected)->toContain($waiting->value->value)
        ->and(app(RecoveryReconciler::class)->recoverAdmitted())->toBe(1);

    $releasedRow = ExecutionFixtures::work($waiting);
    $releasedGroup = DB::table('prc_admission_groups')->where('work_id', $waiting->value->value)->sole();
    expect([$releasedRow->state, $releasedRow->reason_code, $releasedRow->dispatch_claim_until])->toBe(['ready', null, null])
        ->and([$releasedGroup->state, $releasedGroup->release_reason])->toBe(['released', 'claim_expired'])
        ->and(DB::table('prc_process_reservations')->where('work_id', $waiting->value->value)->count())->toBe(0)
        ->and(ExecutionFixtures::laneCounts('acquisition'))->toBe(['outstanding' => 1, 'running' => 1])
        ->and(app(WorkFeeder::class)->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($waiting)->state)->toBe('admitted');
});

test('WorkFeeder сбрасывает continuation cursor к голове после continuation grant, не допуская голодания разблокированной головы под хвостом', function (): void {
    config()->set('process.admission.candidate_limit', 5);
    ExecutionFixtures::authority([StageCode::Listing], lanes: [
        'acquisition' => ['max_outstanding' => 25, 'max_running' => 25, 'low_watermark' => 24, 'refill_max' => 4],
        'acquisition.listing' => ['max_outstanding' => 25, 'max_running' => 25, 'low_watermark' => 24, 'refill_max' => 4],
    ]);

    // 100 skipped head rows (pages 1..20 at candidate_limit=5).
    $headWorks = [];
    $headIds = [];
    for ($i = 0; $i < 100; $i++) {
        $w = ExecutionFixtures::listingWork('manual');
        ExecutionFixtures::age($w, 500 - $i);
        DB::insert(
            "INSERT INTO prc_admission_groups (id, work_id, dispatch_generation, required_lane_set_hash, state, admitted_at)
             VALUES (?, ?, 1, decode(?, 'hex'), 'admitted', clock_timestamp())",
            [LedgerFixtures::uuid()->value, $w->value->value, ExecutionFixtures::hash('head-revisit-'.$i)->hex],
        );
        $headWorks[] = $w;
        $headIds[] = $w->value->value;
    }

    $tail101 = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::age($tail101, 200);

    $feeder = app(WorkFeeder::class);
    // Tick 1 scans pages 1..20 (all skipped) and advances cursor past #100; Tick 2 grants #101.
    expect($feeder->tick('acquisition'))->toBe(0)
        ->and($feeder->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($tail101)->state)->toBe('admitted');

    // Unlock rows 1..100 while adding new tail candidates #102..#120.
    DB::table('prc_admission_groups')->whereIn('work_id', $headIds)->delete();
    $newTail = [];
    for ($j = 0; $j < 19; $j++) {
        $t = ExecutionFixtures::listingWork('manual');
        ExecutionFixtures::age($t, 150 - $j);
        $newTail[] = $t;
    }

    // Run 4 ticks (refill_max = 4 -> 16 grants): older head rows must be admitted instead of admitting only #102..#120.
    $totalGranted = 0;
    for ($tick = 0; $tick < 4; $tick++) {
        $totalGranted += $feeder->tick('acquisition');
    }
    expect($totalGranted)->toBe(16);

    $admittedHeadCount = 0;
    foreach ($headWorks as $w) {
        if (ExecutionFixtures::work($w)->state === 'admitted') {
            $admittedHeadCount++;
        }
    }
    $admittedNewTailCount = 0;
    foreach ($newTail as $t) {
        if (ExecutionFixtures::work($t)->state === 'admitted') {
            $admittedNewTailCount++;
        }
    }

    expect($admittedHeadCount)->toBeGreaterThanOrEqual(15)
        ->and($admittedNewTailCount)->toBeLessThanOrEqual(1);
});

test('DocumentStorageReconciler пробрасывает heartbeat в BlobStore::recoverStoppedRepair и chunk-hashing цикл', function (): void {
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        $domain = DocumentStorageFixtures::domain(1_000_000, 'pc6-repair-hb');
        $payload = str_repeat('R', 8192 * 10); // 10 chunks of 8192 bytes.
        $artifact = DocumentStorageFixtures::upload($payload, $domain);
        $blob = app(ProcessTransaction::class)->run(function () use ($domain, $artifact) {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(ArtifactRepository::class)->acquireLocked($artifact);
        });

        $writeStoppedOwner = static function () use ($blob): void {
            $disk = Storage::disk($blob->disk);
            $ownerPath = $disk->path($blob->objectKey).'.repair-owner';
            file_put_contents($ownerPath, json_encode([
                'blob' => $blob->id->value,
                'key' => $blob->objectKey,
                'pid' => 999999999,
                'start' => 'dead-start',
            ], JSON_THROW_ON_ERROR));
        };

        // 1. Direct reconcile() verifies heartbeat callback fires per 8KB chunk during hashing.
        expect(app(ArtifactRepairRepository::class)->beginLocalRepair($blob, takeoverStopped: false))->toBeString();
        $writeStoppedOwner();

        $reconciler = app(DocumentStorageReconciler::class);
        $callbackInvocations = 0;
        $cleaned = $reconciler->reconcile(static function () use (&$callbackInvocations): void {
            $callbackInvocations++;
        });
        expect($cleaned)->toBe(1)
            ->and($callbackInvocations)->toBeGreaterThanOrEqual(10)
            ->and(DB::table('prc_storage_reservations')->where('id', $blob->id->value)->value('status'))->toBe('transferred')
            ->and(is_file(Storage::disk($blob->disk)->path($blob->objectKey).'.repair-owner'))->toBeFalse();

        // 2. DaemonLoop + ReconcileDaemon with slow clock advancing across chunk hashing triggers multiple DB heartbeats.
        expect(app(ArtifactRepairRepository::class)->beginLocalRepair($blob, takeoverStopped: false))->toBeString();
        $writeStoppedOwner();

        $policy = new DaemonPolicy(app('config'), maxTicks: 1);
        $clock = new class implements ProcessClock
        {
            public int $seconds = 0;

            public function dbNow(): DbInstant
            {
                return app(SystemProcessClock::class)->dbNow();
            }

            public function monotonicNs(): int
            {
                $this->seconds += 4;

                return $this->seconds * 1_000_000_000;
            }

            public function sleep(Duration $duration): void {}
        };

        $beatSqlCount = 0;
        DB::listen(static function (QueryExecuted $query) use (&$beatSqlCount): void {
            if (str_starts_with($query->sql, 'UPDATE prc_process_daemon_heartbeats SET last_tick_at')) {
                $beatSqlCount++;
            }
        });

        $daemon = new ReconcileDaemon($policy);
        $daemon->register($reconciler);
        $loop = new DaemonLoop(clock: $clock, heartbeats: app(DaemonHeartbeatRepository::class), policy: $policy, memoryUsage: static fn (): int => 0);

        expect($loop->run(daemon: $daemon, instance: LedgerFixtures::uuid(), shouldStop: static fn (): bool => false))
            ->toBe(DaemonLoop::STOP_MAX_TICKS)
            ->and($beatSqlCount)->toBeGreaterThanOrEqual(3)
            ->and(DB::table('prc_storage_reservations')->where('id', $blob->id->value)->value('status'))->toBe('transferred');
    } finally {
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

test('остановка на второй странице допуска возвращает неподтверждённый wake и не начинает новый захват', function (): void {
    config()->set('process.admission.candidate_limit', 1);
    ExecutionFixtures::authority([StageCode::Listing]);
    $orphan = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::age($orphan, 100);
    DB::insert(
        "INSERT INTO prc_admission_groups (id, work_id, dispatch_generation, required_lane_set_hash, state, admitted_at)
         VALUES (?, ?, 1, decode(?, 'hex'), 'admitted', clock_timestamp())",
        [LedgerFixtures::uuid()->value, $orphan->value->value, ExecutionFixtures::hash('orphan-stop')->hex],
    );
    $next = ExecutionFixtures::listingWork('manual');
    $wake = LedgerFixtures::uuid();
    app(OutboxRepository::class)->enqueueFeederWake(messageId: $wake, laneKey: 'acquisition');
    $pages = 0;
    DB::listen(static function (QueryExecuted $query) use (&$pages): void {
        if (str_contains($query->sql, 'c.aged_before::text AS aged_before')) {
            $pages++;
        }
    });
    $daemon = app(FeederDaemon::class);
    $level = DB::transactionLevel();
    $heartbeat = static function (bool $interruptible = false) use (&$pages, $level): void {
        if ($interruptible && $pages === 2) {
            expect(DB::transactionLevel())->toBe($level);

            throw new DaemonStopRequested(DaemonLoop::STOP_SIGNAL);
        }
    };

    expect(fn () => $daemon->tick($heartbeat))->toThrow(DaemonStopRequested::class)
        ->and($pages)->toBe(2)
        ->and(ExecutionFixtures::work($next)->state)->toBe('ready');
    $row = DB::table('prc_process_outbox')->where('message_id', $wake->value)->sole();
    expect([$row->published_at, $row->claim_token, $row->claim_until, $row->last_error_code])
        ->toBe([null, null, null, 'feed_stopped']);
    expect(app(WorkFeeder::class)->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($next)->state)->toBe('admitted');
});

test('WorkFeeder::admitNext в полосе analysis строго приоритизирует extraction перед screening', function (): void {
    // BlobStore::put requires no outer RefreshDatabase transaction.
    DB::commit();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    try {
        pcSetupExtractionAuthority([
            'analysis' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 1],
            'analysis.extraction' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 1],
            'analysis.screening' => ['max_outstanding' => 10, 'max_running' => 10, 'low_watermark' => 9, 'refill_max' => 1],
        ]);
        app(ProcessAuthoritySync::class)->registerHandler(StageCode::Screening, ExecutionFixtures::HANDLERS['screening']);
        app(StageRegistry::class)->register(StageCode::Screening, ExecutionFixtures::HANDLERS['screening']);

        // Создаём 2 работы screening в двух cohorts и 1 работу extraction во втором cohort.
        $scrRun1 = AiFixtures::window();
        $scr1 = new WorkId(LedgerFixtures::uuid());
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $scr1,
            input: new ScreeningInput($scrRun1->run->documentVersionId, $scrRun1->run->representationHash, $scrRun1->run->recipe->hash),
            inputRevision: $scrRun1->run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'platform:aaa',
            platformId: null,
            originRunId: null,
            priority: 10,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        )));

        $extData = pcCreateDocumentExtractionWindows(1, 'platform:bbb');
        $ext1 = $extData['works'][0];

        $scr2 = new WorkId(LedgerFixtures::uuid());
        $scrRun2 = AiFixtures::window();
        app(ProcessTransaction::class)->run(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
            id: $scr2,
            input: new ScreeningInput($scrRun2->run->documentVersionId, $scrRun2->run->representationHash, $scrRun2->run->recipe->hash),
            inputRevision: $scrRun2->run->expectedAnalysisGeneration,
            intentId: null,
            cohortKey: 'platform:bbb',
            platformId: null,
            originRunId: null,
            priority: 10,
            eventId: LedgerFixtures::uuid(),
            projectionMessageId: LedgerFixtures::uuid(),
        )));

        $feeder = app(WorkFeeder::class);
        // Даже когда extraction находится в другом cohort и screening пришёл раньше, первый тик берёт extraction.
        expect($feeder->tick('analysis'))->toBe(1)
            ->and(ExecutionFixtures::work($ext1)->state)->toBe('admitted')
            ->and(ExecutionFixtures::work($scr1)->state)->toBe('ready')
            ->and(ExecutionFixtures::work($scr2)->state)->toBe('ready');

        // После исчерпания extraction следующий тик допускает screening.
        expect($feeder->tick('analysis'))->toBe(1)
            ->and(ExecutionFixtures::work($scr1)->state)->toBe('admitted');
    } finally {
        ExecutionFixtures::truncateLedger();
        DocumentStorageFixtures::reset();
        DB::beginTransaction();
    }
});

test('WorkFeeder сохраняет candidateCursor и возвращает 0 при паузе scope между eligibleCohorts и admit', function (): void {
    ExecutionFixtures::authority([StageCode::Listing]);
    $work = ExecutionFixtures::listingWork('manual');
    ExecutionFixtures::ensureWorkScopes(StageCode::Listing, 'manual');

    $checkpoints = 0;
    $heartbeat = static function () use (&$checkpoints): void {
        $checkpoints++;
        if ($checkpoints === 3) {
            ExecutionFixtures::setMode('acquisition:stage:listing', ControlMode::Paused);
        }
    };

    $feeder = app(WorkFeeder::class);
    expect($feeder->tick('acquisition', $heartbeat))->toBe(0)
        ->and($checkpoints)->toBeGreaterThanOrEqual(4)
        ->and(ExecutionFixtures::work($work)->state)->toBe('ready');

    ExecutionFixtures::setMode('acquisition:stage:listing', ControlMode::Enabled);
    expect($feeder->tick('acquisition'))->toBe(1)
        ->and(ExecutionFixtures::work($work)->state)->toBe('admitted');
});
