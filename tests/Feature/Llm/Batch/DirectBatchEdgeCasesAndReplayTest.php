<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessor;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake;
use App\Services\Procurement\Extraction\Batch\DirectBatchSendGate;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderRecoveryResolver;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('direct-batch', 'provider-financial-ledger', 'provider-and-worker-recovery');

beforeEach(function (): void {
    ProxymaFixtures::clean();
    config()->set('llm.direct_batch.enabled', true);
    config()->set('llm.direct_batch.collect_window_seconds', 0);
    config()->set('llm.direct_batch.poll_interval_seconds', 5);
    config()->set('llm.direct_batch.max_poll_interval_seconds', 60);
    config()->set('llm.direct_batch.reconcile_deadline_seconds', 120);
});

afterEach(function (): void {
    ProxymaFixtures::clean();
});

function edgeBatchOpenAiContext(): PinnedLlmContext
{
    return new PinnedLlmContext(
        provider: 'openai',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gpt-4o-mini',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: [],
    );
}

function edgeBatchGeminiContext(): PinnedLlmContext
{
    return new PinnedLlmContext(
        provider: 'gemini',
        account: 'fixture-account',
        apiVersion: 'v1',
        model: 'gemini-2.5-flash',
        routePolicyVersion: 'route/1',
        options: ['max_output_tokens' => 4096],
        thinking: [],
    );
}

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot, string}
 */
function edgeBatchSeedFirstWork(WireFixture $wire, PinnedLlmContext $llm): array
{
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($llm);

    $origin = rtrim($wire->url('/')->reveal(), '/');
    Provider::query()->updateOrCreate(
        ['code' => $llm->provider],
        ['driver' => $llm->provider, 'transport_kind' => 'http', 'base_url' => $origin, 'is_active' => true],
    );
    app(SourceCatalogSync::class)->syncProviders([$llm->provider]);
    ProxymaCallerFixtures::install($wire);

    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        context: $run->recipe->llm,
        origin: $origin,
        pricing: FinancialFixtures::pricing(),
        periodId: $period,
        profile: AnalysisProviderConnection::requestProfile(),
        apiKey: 'fixture-api-key',
        urlPolicy: $wire->policy(),
    ), preferred: true);

    app()->instance(DirectBatchTransport::class, app()->makeWith(DirectBatchTransport::class, ['urls' => $wire->policy()]));
    app()->instance(DirectBatchSendGate::class, app()->makeWith(DirectBatchSendGate::class, ['urls' => $wire->policy()]));

    return [$work, $lease, $run, $period];
}

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot}
 */
function edgeBatchSeedSiblingWork(AnalysisRunSnapshot $templateRun): array
{
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('edge sibling PDF bytes '.$document->id, $domain),
    );

    $text = "[page:1]\nСмета edge sibling строка 1\n[page:2]\nСмета edge sibling строка 2\n";
    $upload = DocumentStorageFixtures::upload($text, $domain);
    $coverage = new RepresentationCoverage(
        CoverageUnit::Page,
        2,
        [new DocumentRange(0, 2)],
        [],
        array_map(static fn (int $page): PreparePage => new PreparePage($page, PageTextStatus::NativeText), range(1, 2)),
        'complete',
    );
    $source = (new AnalysisRepresentation)->source($text, ContentHash::of($text), $coverage->json());

    $repId = app(ProcessTransaction::class)->run(static function () use ($domain, $version, $upload, $templateRun, $coverage): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            $version->head,
            $upload,
            $templateRun->recipe->preparationHash,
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
        recipe: $templateRun->recipe,
        generation: 1,
        expectedDocumentHeadGeneration: $version->head->generation,
        expectedAnalysisGeneration: 2,
        requestedReason: 'edge sibling',
        source: $source,
    );

    $work = new WorkId(LedgerFixtures::uuid());
    app(ProcessTransaction::class)->run(static function () use ($run, $document, $work): void {
        DB::select('SELECT id FROM prc_documents WHERE id=? FOR UPDATE', [$document->id]);
        DB::select('SELECT id FROM prc_document_versions WHERE id=? FOR UPDATE', [$run->documentVersionId]);
        app(AnalysisRepository::class)->storeRunLocked($run);
        app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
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
        ));
    });

    return [$work, FinalizeFixtures::running($work), $run];
}

function edgeBatchEnqueueWork(WorkId $work, ExecutionLease $lease, AnalysisRunSnapshot $run): string
{
    $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
    $outcome = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingRemoteJob);

    app(WorkFinalizer::class)->finish($lease, $outcome);

    $link = app(AnalysisRequestRepository::class)->active($work);
    expect($link)->not->toBeNull();

    return $link->physicalCallId;
}

function edgeBatchManifestHash(string $batchId): string
{
    $repo = app(DirectBatchRepository::class);
    $storage = app(DirectBatchWireStorage::class);
    $wires = array_map(static fn ($item) => $storage->restore($item), $repo->itemsForBatch($batchId));

    return (new DirectBatch($wires))->hash;
}

function edgeBatchOpenAiResponsePayload(string $respId = 'resp_edge_1'): array
{
    return [
        'id' => $respId,
        'object' => 'response',
        'status' => 'completed',
        'usage' => ['input_tokens' => 100, 'output_tokens' => 40, 'total_tokens' => 140],
        'output' => [[
            'type' => 'message',
            'role' => 'assistant',
            'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => ScreeningRuntimeFixtures::raw()]],
        ]],
    ];
}

function edgeBatchPostRequests(WireFixture $wire, string $path): array
{
    return array_values(array_filter(
        $wire->receipts(),
        static fn (array $req): bool => ($req['method'] ?? null) === 'POST' && str_starts_with((string) ($req['path'] ?? ''), $path),
    ));
}

test('crash recovery из зависшего submitting с истёкшим processor_lease_until переводит партию только в submit_reconciling с 0 новых POST', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);
        $submitAttemptId = (string) Str::uuid();

        app(ProcessTransaction::class)->run(static function () use ($repo, $requests, $batchId, $manifestHash, $item1, $callId1, $submitAttemptId): void {
            $batch = $repo->lockBatch($batchId);
            $sealed = $repo->markSealedLocked($batchId, $manifestHash, $batch->revision);
            $uploading = $repo->markUploadingLocked($batchId, $sealed->revision);
            $uploaded = $repo->saveUploadedFileLocked($batchId, 'file_in_stale_1', $uploading->revision, 200);
            $repo->markSubmittingLocked($batchId, $submitAttemptId, $uploaded->revision);

            $call = $requests->lock($requests->get($callId1));
            $requests->claimFinancialLocked($call->authorization, $item1->wireFingerprint);
            $repo->updateItemFinancialStateLocked($item1->id, DirectBatchItemFinancialState::Claimed);
        });

        // Имитируем падение воркера с зависшим processor_lease_until в состоянии submitting.
        DB::update(
            "UPDATE prc_direct_batches
             SET processor_token = ?::uuid,
                 processor_lease_until = clock_timestamp() - interval '5 minutes'
             WHERE id = ?::uuid",
            [(string) Str::uuid(), $batchId],
        );

        // Даже если POST настроен, stale submitting НИКОГДА не делает повторный POST.
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_should_never_be_posted'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        expect($processor->reconcile())->toBe(1);

        $after = $repo->findBatch($batchId);
        $callAfter = $requests->get($callId1);

        expect($after->state)->toBe(DirectBatchState::SubmitReconciling)
            ->and($after->lastErrorCode)->toBe('submit_interrupted')
            ->and($after->reconcileAttempts)->toBe(1)
            ->and($after->processorToken)->toBeNull()
            ->and($after->processorLeaseUntil)->toBeNull()
            ->and($callAfter->claimed)->toBeTrue()
            ->and($callAfter->outcome)->toBe('unknown')
            ->and(edgeBatchPostRequests($wire, '/v1/batches'))->toHaveCount(0);
    } finally {
        $wire->stop();
    }
});

test('дубликаты совпадений в list (>1) для OpenAI переводят партию в ambiguous_unknown, держат резерв и будят работу в BlockedUnknown', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_dup_oa_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', '{"error":{"message":"gateway timeout"}}', status: 504, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $reconciling = $repo->findBatch($batchId);
        expect($reconciling->state)->toBe(DirectBatchState::SubmitReconciling);

        $wire->respond('/v1/batches', json_encode([
            'object' => 'list',
            'data' => [
                [
                    'id' => 'batch_dup_oa_1',
                    'status' => 'in_progress',
                    'input_file_id' => 'file_in_dup_oa_1',
                    'created_at' => time(),
                    'metadata' => ['manifest' => $reconciling->manifestHash],
                ],
                [
                    'id' => 'batch_dup_oa_2',
                    'status' => 'validating',
                    'input_file_id' => 'file_in_dup_oa_1',
                    'created_at' => time(),
                    'metadata' => ['manifest' => $reconciling->manifestHash],
                ],
            ],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $ambiguous = $repo->findBatch($batchId);
        $item = $repo->findItemByPhysicalCall($callId1);
        $call = app(RequestRepository::class)->get($callId1);

        expect($ambiguous->state)->toBe(DirectBatchState::AmbiguousUnknown)
            ->and($ambiguous->lastErrorCode)->toBe('reconcile_multiple_matches')
            ->and($item->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($item->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $item->reservationId)->soleValue('state'))->toBe('reserved')
            ->and(edgeBatchPostRequests($wire, '/v1/batches'))->toHaveCount(1);

        $inspected = app(AnalysisProviderRecoveryResolver::class)->inspect($work1, null);
        expect($inspected)->not->toBeNull()
            ->and($inspected->mode)->toBe(ProviderRecoveryMode::BlockedUnknown)
            ->and($inspected->recoveryExpired)->toBeTrue();

        $resume = FinalizeFixtures::running($work1);
        expect($resume->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);
    } finally {
        $wire->stop();
    }
});

test('дубликаты совпадений в list (>1) для Gemini переводят партию в ambiguous_unknown, держат резерв и будят работу в BlockedUnknown', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchGeminiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/models/gemini-2.5-flash:batchGenerateContent', '{"error":{"message":"unavailable"}}', status: 500, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $reconciling = $repo->findBatch($batchId);
        expect($reconciling->state)->toBe(DirectBatchState::SubmitReconciling);

        $wire->respond('/v1/batches', json_encode([
            'operations' => [
                [
                    'name' => 'batches/gem_dup_1',
                    'metadata' => [
                        'displayName' => $reconciling->manifestHash,
                        'model' => 'models/gemini-2.5-flash',
                        'state' => 'JOB_STATE_RUNNING',
                        'createTime' => gmdate('Y-m-d\TH:i:s\Z'),
                    ],
                ],
                [
                    'name' => 'batches/gem_dup_2',
                    'metadata' => [
                        'displayName' => $reconciling->manifestHash,
                        'model' => 'models/gemini-2.5-flash',
                        'state' => 'JOB_STATE_PENDING',
                        'createTime' => gmdate('Y-m-d\TH:i:s\Z'),
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $ambiguous = $repo->findBatch($batchId);
        $item = $repo->findItemByPhysicalCall($callId1);
        $call = app(RequestRepository::class)->get($callId1);

        expect($ambiguous->state)->toBe(DirectBatchState::AmbiguousUnknown)
            ->and($ambiguous->lastErrorCode)->toBe('reconcile_multiple_matches')
            ->and($item->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($item->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $item->reservationId)->soleValue('state'))->toBe('reserved')
            ->and(edgeBatchPostRequests($wire, '/v1/models/gemini-2.5-flash:batchGenerateContent'))->toHaveCount(1);

        $inspected = app(AnalysisProviderRecoveryResolver::class)->inspect($work1, null);
        expect($inspected)->not->toBeNull()
            ->and($inspected->mode)->toBe(ProviderRecoveryMode::BlockedUnknown)
            ->and($inspected->recoveryExpired)->toBeTrue();

        $resume = FinalizeFixtures::running($work1);
        expect($resume->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);
    } finally {
        $wire->stop();
    }
});

test('OpenAI partial completion 3-row batch: Success, batch_expired NonbillableRetry (cost 0 + retry), missing UnknownUnresolved', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        [$work2, $lease2, $run2] = edgeBatchSeedSiblingWork($run1);
        [$work3, $lease3, $run3] = edgeBatchSeedSiblingWork($run1);

        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $callId2 = edgeBatchEnqueueWork($work2, $lease2, $run2);
        $callId3 = edgeBatchEnqueueWork($work3, $lease3, $run3);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $item3 = $repo->findItemByPhysicalCall($callId3);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_partial_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_partial_1', 'status' => 'validating'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $wire->respond('/v1/batches/batch_partial_1', json_encode([
            'id' => 'batch_partial_1',
            'status' => 'completed',
            'metadata' => ['manifest' => $manifestHash],
            'output_file_id' => 'file_out_partial_1',
            'error_file_id' => 'file_err_partial_1',
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        $outBody = json_encode([
            'id' => 'batch_req_p1',
            'custom_id' => $item1->logicalKey,
            'response' => [
                'status_code' => 200,
                'body' => edgeBatchOpenAiResponsePayload('resp_partial_1'),
            ],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n";

        $errBody = json_encode([
            'id' => 'batch_req_p2',
            'custom_id' => $item2->logicalKey,
            'response' => null,
            'error' => ['code' => 'batch_expired', 'message' => 'Expired before execution'],
        ], JSON_THROW_ON_ERROR)."\n";

        $wire->respond('/v1/files/file_out_partial_1/content', $outBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);
        $wire->respond('/v1/files/file_err_partial_1/content', $errBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $requests = app(RequestRepository::class);
        $receipts = app(ReceiptStore::class);
        $call2 = $requests->get($callId2);
        $receipt2 = $receipts->inspect($call2);

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Completed)
            ->and($repo->findItemByPhysicalCall($callId1)->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($repo->findItemByPhysicalCall($callId1)->receiptOutcome)->toBe('success')
            ->and($repo->findItemByPhysicalCall($callId2)->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($repo->findItemByPhysicalCall($callId2)->receiptOutcome)->toBe('known_retryable_nonbillable')
            ->and($receipt2)->not->toBeNull()
            ->and($receipt2->assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
            ->and($receipt2->assessment->cost)->toBe('0.00000000')
            ->and(DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->soleValue('state'))->toBe('settled')
            ->and(DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->soleValue('settled_amount'))->toBe('0.00000000')
            ->and($repo->findItemByPhysicalCall($callId3)->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and(DB::table('llm_budget_reservations')->where('id', $item3->reservationId)->soleValue('state'))->toBe('reserved');

        // Row 1: просыпается с generation + 1 и потребляет квитанцию без новых HTTP-запросов.
        $httpCountBeforeConsume = count($wire->receipts());
        $resume1 = FinalizeFixtures::running($work1);
        expect($resume1->generation)->toBe($lease1->generation + 1)
            ->and($resume1->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt);
        $stage1 = app(ScreeningHandler::class)->execute(
            new ScreeningInput($run1->documentVersionId, $run1->representationHash, $run1->recipe->hash),
            app(ExecutionContextFactory::class)->open($resume1),
        );
        expect($stage1)->toBeInstanceOf(StagePartial::class)
            ->and($stage1->checkpoint)->toBeInstanceOf(ScreeningProgress::class)
            ->and($stage1->checkpoint->result)->toBeInstanceOf(ScreeningOutputV2::class)
            ->and($repo->findItemByPhysicalCall($callId1)->consumerState)->toBe(DirectBatchItemConsumerState::Consumed)
            ->and($wire->receipts())->toHaveCount($httpCountBeforeConsume);

        // Row 2: KnownRetryEligible чисто ставит новый вызов в новую партию.
        $resume2 = FinalizeFixtures::running($work2);
        expect($resume2->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::KnownRetryEligible);
        $retryCallId2 = edgeBatchEnqueueWork($work2, $resume2, $run2);
        $retryItem2 = $repo->findItemByPhysicalCall($retryCallId2);
        expect($retryCallId2)->not->toBe($callId2)
            ->and($retryItem2)->not->toBeNull()
            ->and($retryItem2->batchId)->not->toBe($batchId)
            ->and($retryItem2->financialState)->toBe(DirectBatchItemFinancialState::Queued)
            ->and($repo->findItemByPhysicalCall($callId2)->consumerState)->toBe(DirectBatchItemConsumerState::Consumed);

        // Row 3: BlockedUnknown с recoveryExpired = true и удержанным unknown-резервом.
        $inspected3 = app(AnalysisProviderRecoveryResolver::class)->inspect($work3, null);
        expect($inspected3)->not->toBeNull()
            ->and($inspected3->mode)->toBe(ProviderRecoveryMode::BlockedUnknown)
            ->and($inspected3->recoveryExpired)->toBeTrue();
        $resume3 = FinalizeFixtures::running($work3);
        expect($resume3->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);
    } finally {
        $wire->stop();
    }
});

test('Gemini JOB_STATE_EXPIRED без item outputs переводит элементы в UnknownUnresolved, держит резервы и закрывает партию Expired', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchGeminiContext());
        [$work2, $lease2, $run2] = edgeBatchSeedSiblingWork($run1);

        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $callId2 = edgeBatchEnqueueWork($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/models/gemini-2.5-flash:batchGenerateContent', json_encode([
            'name' => 'batches/gem_exp_1',
            'metadata' => ['state' => 'JOB_STATE_PENDING', 'displayName' => $manifestHash],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $wire->respond('/v1/batches/gem_exp_1', json_encode([
            'name' => 'batches/gem_exp_1',
            'done' => true,
            'metadata' => ['state' => 'JOB_STATE_EXPIRED', 'displayName' => $manifestHash],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $requests = app(RequestRepository::class);
        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Expired)
            ->and($repo->findBatch($batchId)->remoteStatus)->toBe('JOB_STATE_EXPIRED')
            ->and($repo->findItemByPhysicalCall($callId1)->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($repo->findItemByPhysicalCall($callId1)->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($repo->findItemByPhysicalCall($callId2)->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($repo->findItemByPhysicalCall($callId2)->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($requests->get($callId1)->outcome)->toBe('unknown')
            ->and($requests->get($callId2)->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->soleValue('state'))->toBe('reserved')
            ->and(DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->soleValue('state'))->toBe('reserved');

        $inspected1 = app(AnalysisProviderRecoveryResolver::class)->inspect($work1, null);
        expect($inspected1)->not->toBeNull()
            ->and($inspected1->mode)->toBe(ProviderRecoveryMode::BlockedUnknown)
            ->and($inspected1->recoveryExpired)->toBeTrue();
    } finally {
        $wire->stop();
    }
});

test('неподтверждённая запись ошибки Gemini маппится fail-closed в HTTP 500 (ReceiptOutcome::Unknown) и держит резерв', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchGeminiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/models/gemini-2.5-flash:batchGenerateContent', json_encode([
            'name' => 'batches/gem_unproven_1',
            'metadata' => ['state' => 'JOB_STATE_PENDING', 'displayName' => $manifestHash],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $wire->respond('/v1/batches/gem_unproven_1', json_encode([
            'name' => 'batches/gem_unproven_1',
            'done' => true,
            'metadata' => ['state' => 'JOB_STATE_SUCCEEDED', 'displayName' => $manifestHash],
            'response' => [
                'inlinedResponses' => [
                    'inlinedResponses' => [[
                        'metadata' => ['key' => $item1->logicalKey],
                        'error' => ['code' => 429, 'message' => 'Unproven status mismatch', 'status' => 'INTERNAL'],
                    ]],
                ],
            ],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $requests = app(RequestRepository::class);
        $call = $requests->get($callId1);
        $storedReceipt = app(ReceiptStore::class)->inspect($call);

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Completed)
            ->and($repo->findItemByPhysicalCall($callId1)->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($repo->findItemByPhysicalCall($callId1)->receiptOutcome)->toBe('unknown')
            ->and($call->outcome)->toBe('unknown')
            ->and($call->requestState)->toBe('unknown')
            ->and($storedReceipt)->not->toBeNull()
            ->and($storedReceipt->status)->toBe(500)
            ->and($storedReceipt->assessment->outcome)->toBe(ReceiptOutcome::Unknown)
            ->and(DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->soleValue('state'))->toBe('reserved');

        $resume = FinalizeFixtures::running($work1);
        expect($resume->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);
    } finally {
        $wire->stop();
    }
});

test('crash после ReceiptStore::put() до commit в БД идемпотентно завершается при повторном reconcile без двойного списания', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_crash_put_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_crash_put_1', 'status' => 'validating'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $responseBody = edgeBatchOpenAiResponsePayload('resp_crash_put_1');
        $encodedResponseBody = json_encode($responseBody, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Предварительно кладём immutable квитанцию на диск (имитация crash после ReceiptStore::put() до DB commit).
        $claimedCall = $requests->get($callId1);
        expect($claimedCall->claimed)->toBeTrue()
            ->and($claimedCall->receiptHash)->toBeNull();
        $prePutReceipt = app(ReceiptStore::class)->put($claimedCall, 200, $encodedResponseBody, []);
        expect($requests->get($callId1)->receiptHash)->toBeNull()
            ->and(DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->soleValue('state'))->toBe('reserved');

        $wire->respond('/v1/batches/batch_crash_put_1', json_encode([
            'id' => 'batch_crash_put_1',
            'status' => 'completed',
            'metadata' => ['manifest' => $manifestHash],
            'output_file_id' => 'file_out_crash_put_1',
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        $outBody = json_encode([
            'id' => 'batch_req_cp1',
            'custom_id' => $item1->logicalKey,
            'response' => [
                'status_code' => 200,
                'body' => $responseBody,
            ],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n";
        $wire->respond('/v1/files/file_out_crash_put_1/content', $outBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $finalCall = $requests->get($callId1);
        $finalItem = $repo->findItemByPhysicalCall($callId1);
        $reservation = DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->sole();

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Completed)
            ->and($finalItem->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($finalItem->receiptOutcome)->toBe('success')
            ->and($finalItem->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($finalCall->receiptHash)->toBe($prePutReceipt->hash)
            ->and($finalCall->outcome)->toBe('success')
            ->and($finalCall->recordedAssessment?->cost)->not->toBeNull()
            ->and(bccomp((string) $reservation->settled_amount, '0', 8))->toBe(1)
            ->and($reservation->state)->toBe('settled')
            ->and($reservation->settled_amount)->toBe($finalCall->recordedAssessment?->cost)
            ->and(DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->count())->toBe(1)
            ->and(DB::table('llm_provider_calls')->where('reservation_id', $item1->reservationId)->count())->toBe(1);

        $resume = FinalizeFixtures::running($work1);
        $stage = app(ScreeningHandler::class)->execute(
            new ScreeningInput($run1->documentVersionId, $run1->representationHash, $run1->recipe->hash),
            app(ExecutionContextFactory::class)->open($resume),
        );
        expect($stage)->toBeInstanceOf(StagePartial::class)
            ->and($stage->checkpoint)->toBeInstanceOf(ScreeningProgress::class)
            ->and($stage->checkpoint->result)->toBeInstanceOf(ScreeningOutputV2::class);
    } finally {
        $wire->stop();
    }
});

test('crash после расчёта квитанции до пробуждения (Deferred WaitingRemoteJob) разрешается в ResumeFromReceipt без потери чека и без двойного списания', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);

        app(ProcessTransaction::class)->run(static function () use ($repo, $requests, $item1, $callId1): void {
            $call = $requests->lock($requests->get($callId1));
            $requests->claimFinancialLocked($call->authorization, $item1->wireFingerprint);
            $repo->updateItemFinancialStateLocked($item1->id, DirectBatchItemFinancialState::Claimed);
        });

        $encodedResponseBody = json_encode(edgeBatchOpenAiResponsePayload('resp_before_wake_1'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $receipt = app(ReceiptStore::class)->put($requests->get($callId1), 200, $encodedResponseBody, []);

        // Имитируем commit финансового расчёта без вызова DirectBatchProcessWake::wakeIfLiveLocked().
        app(ProcessTransaction::class)->run(static function () use ($requests, $repo, $item1, $receipt): void {
            $requests->acceptReceiptLocked($receipt);
            $repo->updateItemFinancialStateLocked(
                $item1->id,
                DirectBatchItemFinancialState::ReceiptRecorded,
                ReceiptOutcome::Success->value,
            );
        });

        expect(ExecutionFixtures::work($work1)->state)->toBe(WorkState::Deferred->value)
            ->and(ExecutionFixtures::work($work1)->reason_code)->toBe(DeferralReason::WaitingRemoteJob->value)
            ->and($repo->findItemByPhysicalCall($callId1)->consumerState)->toBe(DirectBatchItemConsumerState::Waiting);

        $inspected = app(AnalysisProviderRecoveryResolver::class)->inspect($work1, null);
        expect($inspected)->not->toBeNull()
            ->and($inspected->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt)
            ->and($inspected->recoveryExpired)->toBeFalse()
            ->and($inspected->verifiedReceipt?->hash)->toBe($receipt->hash);

        // Повторный запуск/пробуждение работы потребляет тот же чек с 0 HTTP и 1 settled резервом.
        $woken = app(ProcessTransaction::class)->run(
            static fn (): bool => app(DirectBatchProcessWake::class)->wakeIfLiveLocked($callId1, $receipt),
        );
        expect($woken)->toBeTrue();

        $resume = FinalizeFixtures::running($work1);
        expect($resume->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt);

        $stage = app(ScreeningHandler::class)->execute(
            new ScreeningInput($run1->documentVersionId, $run1->representationHash, $run1->recipe->hash),
            app(ExecutionContextFactory::class)->open($resume),
        );
        $settledCall = $requests->get($callId1);
        $reservationAfter = DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->sole();

        expect($stage)->toBeInstanceOf(StagePartial::class)
            ->and($stage->checkpoint)->toBeInstanceOf(ScreeningProgress::class)
            ->and($stage->checkpoint->result)->toBeInstanceOf(ScreeningOutputV2::class)
            ->and($repo->findItemByPhysicalCall($callId1)->consumerState)->toBe(DirectBatchItemConsumerState::Consumed)
            ->and($settledCall->recordedAssessment?->cost)->not->toBeNull()
            ->and(bccomp((string) $reservationAfter->settled_amount, '0', 8))->toBe(1)
            ->and($reservationAfter->state)->toBe('settled')
            ->and($reservationAfter->settled_amount)->toBe($settledCall->recordedAssessment?->cost)
            ->and($wire->receipts())->toHaveCount(0);
    } finally {
        $wire->stop();
    }
});

test('конфликтующий SHA-256 квитанции (immutable_receipt_conflict) переводит элемент в unknown_unresolved fail-closed без двойного списания', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        [$work2, $lease2, $run2] = edgeBatchSeedSiblingWork($run1);

        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $callId2 = edgeBatchEnqueueWork($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_conflict_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_conflict_1', 'status' => 'validating'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        // Случай A (disk conflict): на диске для call1 уже лежит другая квитанция, а в БД receipt_hash = NULL.
        $otherDiskBody = json_encode(edgeBatchOpenAiResponsePayload('resp_other_disk_1'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $diskReceipt1 = app(ReceiptStore::class)->put($requests->get($callId1), 200, $otherDiskBody, []);

        // Случай B (DB conflict): между put() и lock() для call2 в БД уже записан другой receipt_hash.
        $conflictingDbSha = str_repeat('a', 64);
        $call2Before = $requests->get($callId2);
        $dbConflictInjected = false;
        Event::listen(TransactionBeginning::class, static function () use (&$dbConflictInjected, $call2Before, $conflictingDbSha): void {
            if ($dbConflictInjected) {
                return;
            }
            if (Storage::disk($call2Before->receiptDisk)->exists($call2Before->receiptUploadKey)) {
                $dbConflictInjected = true;
                DB::update(
                    "UPDATE llm_provider_calls
                     SET receipt_hash = decode(?, 'hex'),
                         receipt_key = ?,
                         receipt_schema_version = 1,
                         receipt_state = 'verified',
                         outcome = 'success',
                         cost_actual = 0.00114000,
                         charge_evidence = 'openai/1:ok'
                     WHERE physical_call_id = ?",
                    [$conflictingDbSha, $call2Before->receiptUploadKey, $call2Before->authorization->physicalCallId],
                );
            }
        });

        $wire->respond('/v1/batches/batch_conflict_1', json_encode([
            'id' => 'batch_conflict_1',
            'status' => 'completed',
            'metadata' => ['manifest' => $manifestHash],
            'output_file_id' => 'file_out_conflict_1',
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        $outBody = json_encode([
            'id' => 'batch_req_cf1',
            'custom_id' => $item1->logicalKey,
            'response' => ['status_code' => 200, 'body' => edgeBatchOpenAiResponsePayload('resp_new_batch_1')],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n".json_encode([
            'id' => 'batch_req_cf2',
            'custom_id' => $item2->logicalKey,
            'response' => ['status_code' => 200, 'body' => edgeBatchOpenAiResponsePayload('resp_new_batch_2')],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n";
        $wire->respond('/v1/files/file_out_conflict_1/content', $outBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $finalItem1 = $repo->findItemByPhysicalCall($callId1);
        $finalItem2 = $repo->findItemByPhysicalCall($callId2);
        $call1After = $requests->get($callId1);
        $call2After = $requests->get($callId2);

        expect($dbConflictInjected)->toBeTrue()
            ->and($repo->findBatch($batchId)->lastErrorCode)->toBeNull()
            ->and($finalItem1->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($finalItem1->receiptOutcome)->toBe('unknown')
            ->and($finalItem1->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call1After->receiptHash)->toBeNull()
            ->and($call1After->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->soleValue('state'))->toBe('reserved')
            ->and($finalItem2->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($finalItem2->receiptOutcome)->toBe('unknown')
            ->and($finalItem2->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call2After->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->soleValue('state'))->toBe('reserved')
            ->and($diskReceipt1->hash)->not->toBe('');
    } finally {
        $wire->stop();
    }
});

test('RequestLedger::replay() запрещён для завершённого вызова DirectBatch (Success) и выдаёт новый RequestIdentity для UnknownUnresolved с сохранением финансового аудита', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = edgeBatchSeedFirstWork($wire, edgeBatchOpenAiContext());
        [$work2, $lease2, $run2] = edgeBatchSeedSiblingWork($run1);

        $callId1 = edgeBatchEnqueueWork($work1, $lease1, $run1);
        $callId2 = edgeBatchEnqueueWork($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $ledger = app(RequestLedger::class);

        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $batchId = $item1->batchId;
        $manifestHash = edgeBatchManifestHash($batchId);

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_replay_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_replay_1', 'status' => 'validating'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        // item1 -> Success (ReceiptRecorded), item2 -> missing (UnknownUnresolved).
        $wire->respond('/v1/batches/batch_replay_1', json_encode([
            'id' => 'batch_replay_1',
            'status' => 'completed',
            'metadata' => ['manifest' => $manifestHash],
            'output_file_id' => 'file_out_replay_1',
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        $outBody = json_encode([
            'id' => 'batch_req_rep1',
            'custom_id' => $item1->logicalKey,
            'response' => ['status_code' => 200, 'body' => edgeBatchOpenAiResponsePayload('resp_replay_1')],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n";
        $wire->respond('/v1/files/file_out_replay_1/content', $outBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);

        DB::update("UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval '1 second' WHERE id = ?::uuid", [$batchId]);
        $processor->reconcile();

        $completedCall = $requests->get($callId1);
        $unknownCall = $requests->get($callId2);
        $res1Before = DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->sole();
        $res2Before = DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->sole();

        expect($completedCall->requestState)->toBe('completed')
            ->and($completedCall->outcome)->toBe('success')
            ->and($unknownCall->requestState)->toBe('unknown')
            ->and($unknownCall->outcome)->toBe('unknown')
            ->and($unknownCall->receiptHash)->toBeNull();

        // 1. Завершённый DirectBatch call (ReceiptRecorded, Success) НЕ может быть replayed — контракт ControLlm.
        $deniedCommandId = (string) Str::uuid7();
        expect(fn () => $ledger->replay($completedCall, $deniedCommandId, 'operator', 'reprocess'))
            ->toThrow(OperationDenied::class, 'replay_requires_missing_receipt');

        // 2. Нерешённый UnknownUnresolved DirectBatch call получает новый RequestIdentity с полным сохранением исходного аудита и резерва.
        $replayCommandId = (string) Str::uuid7();
        $replayIdentity = $ledger->replay($unknownCall, $replayCommandId, 'operator', 'reprocess');

        $originalRequestRow = DB::table('llm_provider_requests')
            ->selectRaw("*, encode(logical_key, 'hex') AS logical_key_hex")
            ->where('logical_request_id', $unknownCall->authorization->logicalRequestId)
            ->sole();

        expect($replayIdentity->replayIntentId)->not->toBe($unknownCall->authorization->logicalRequestId)
            ->and($replayIdentity->logicalKey)->not->toBe($originalRequestRow->logical_key_hex)
            ->and($requests->approvedReplay($replayIdentity))->toBeTrue();

        $auditRow = DB::table('llm_provider_requests')->where('command_id', $replayCommandId)->sole();
        expect($auditRow->replay_of)->toBe($unknownCall->authorization->logicalRequestId)
            ->and($auditRow->replay_actor)->toBe('operator')
            ->and($auditRow->replay_reason)->toBe('reprocess')
            ->and($auditRow->state)->toBe('prepared');

        // Оригинальные финансовые записи и резервы не затронуты.
        $res1After = DB::table('llm_budget_reservations')->where('id', $item1->reservationId)->sole();
        $res2After = DB::table('llm_budget_reservations')->where('id', $item2->reservationId)->sole();
        expect($res1After->state)->toBe($res1Before->state)
            ->and($res1After->settled_amount)->toBe($res1Before->settled_amount)
            ->and($res2After->state)->toBe($res2Before->state)
            ->and($res2After->upper_bound)->toBe($res2Before->upper_bound)
            ->and($repo->findItemByPhysicalCall($callId1)->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($repo->findItemByPhysicalCall($callId2)->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved);
    } finally {
        $wire->stop();
    }
});
