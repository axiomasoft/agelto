<?php

declare(strict_types=1);

use App\Actions\Procurement\Process\CancelWork;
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
use App\Dto\Procurement\Process\Primitives\DbInstant;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\Batch\DirectBatchState;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessor;
use App\Services\Procurement\Extraction\Batch\DirectBatchSendGate;
use App\Services\Procurement\Extraction\Batch\DirectBatchTransport;
use App\Services\Procurement\Extraction\Batch\DirectBatchWireStorage;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderRecoveryResolver;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Daemons\ReconcileDaemon;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Screening\ScreeningHandler;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

pest()->group('direct-batch', 'provider-financial-ledger', 'provider-and-worker-recovery');

final class ProcessorTestClock implements ProcessClock
{
    public function __construct(public DateTimeImmutable $now) {}

    public function dbNow(): DbInstant
    {
        return new DbInstant($this->now);
    }

    public function monotonicNs(): int
    {
        return 0;
    }

    public function sleep(Duration $duration): void {}
}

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

function processorOpenAiContext(): PinnedLlmContext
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

function processorGeminiContext(): PinnedLlmContext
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
function seedProcessorFirstWork(WireFixture $wire, PinnedLlmContext $llm): array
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
function seedProcessorSiblingWork(AnalysisRunSnapshot $templateRun): array
{
    $document = DocumentStorageFixtures::document();
    $domain = DocumentStorageFixtures::domain();
    $version = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        DocumentStorageFixtures::upload('second PDF bytes '.$document->id, $domain),
    );

    $text = "[page:1]\nСмета второй закупки строка 1\n[page:2]\nСмета второй закупки строка 2\n";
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
        requestedReason: 'fixture sibling',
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

function enqueueProcessorWork(WorkId $work, ExecutionLease $lease, AnalysisRunSnapshot $run): string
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

function computeManifestHashForBatch(string $batchId): string
{
    $repo = app(DirectBatchRepository::class);
    $storage = app(DirectBatchWireStorage::class);
    $wires = array_map(static fn ($item) => $storage->restore($item), $repo->itemsForBatch($batchId));

    return (new DirectBatch($wires))->hash;
}

test('DirectBatchProcessor зарегистрирован в ReconcileDaemon и проводит полный OpenAI цикл включая batch_expired и disabled-draining', function (): void {
    $daemon = app(ReconcileDaemon::class);
    expect($daemon->categories())->toContain('direct_batch');

    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorOpenAiContext());
        [$work2, $lease2, $run2] = seedProcessorSiblingWork($run1);
        [$work3, $lease3, $run3] = seedProcessorSiblingWork($run1);

        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $callId2 = enqueueProcessorWork($work2, $lease2, $run2);
        $callId3 = enqueueProcessorWork($work3, $lease3, $run3);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $item3 = $repo->findItemByPhysicalCall($callId3);
        $batchId = $item1->batchId;
        $manifestHash = computeManifestHashForBatch($batchId);

        // Выключаем приём новых партий — in-flight партия обязана полностью доработать и рассчитаться!
        config()->set('llm.direct_batch.enabled', false);

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_e2e_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);
        $wire->respond('/v1/batches', json_encode(['id' => 'batch_e2e_1', 'status' => 'validating'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);

        $processor = app(DirectBatchProcessor::class);
        expect($processor->reconcile())->toBeGreaterThanOrEqual(1);

        $afterSubmit = $repo->findBatch($batchId);
        expect($afterSubmit->state)->toBe(DirectBatchState::Polling)
            ->and($afterSubmit->remoteInputFileId)->toBe('file_in_e2e_1')
            ->and($afterSubmit->remoteJobId)->toBe('batch_e2e_1')
            ->and($afterSubmit->manifestHash)->toBe($manifestHash);

        // Первый poll: in_progress, затем второй poll: completed с output_file_id + error_file_id.
        $wire->respond('/v1/batches/batch_e2e_1', json_encode([
            'id' => 'batch_e2e_1',
            'status' => 'in_progress',
            'metadata' => ['manifest' => $manifestHash],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);
        $wire->respond('/v1/batches/batch_e2e_1', json_encode([
            'id' => 'batch_e2e_1',
            'status' => 'completed',
            'metadata' => ['manifest' => $manifestHash],
            'output_file_id' => 'file_out_e2e_1',
            'error_file_id' => 'file_err_e2e_1',
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        $outBody = json_encode([
            'id' => 'batch_req_1',
            'custom_id' => $item1->logicalKey,
            'response' => [
                'status_code' => 200,
                'body' => [
                    'id' => 'resp_e2e_1',
                    'object' => 'response',
                    'status' => 'completed',
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 40, 'total_tokens' => 140],
                    'output' => [[
                        'type' => 'message',
                        'role' => 'assistant',
                        'status' => 'completed',
                        'content' => [['type' => 'output_text', 'text' => ScreeningRuntimeFixtures::raw()]],
                    ]],
                ],
            ],
            'error' => null,
        ], JSON_THROW_ON_ERROR)."\n";

        $errBody = json_encode([
            'id' => 'batch_req_2',
            'custom_id' => $item2->logicalKey,
            'response' => null,
            'error' => ['code' => 'batch_expired', 'message' => 'Expired before execution'],
        ], JSON_THROW_ON_ERROR)."\n";

        $wire->respond('/v1/files/file_out_e2e_1/content', $outBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);
        $wire->respond('/v1/files/file_err_e2e_1/content', $errBody, status: 200, headers: ['Content-Type' => 'application/jsonl']);

        // Имитируем наступление next_poll_at и выполняем in_progress poll.
        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);
        $processor->reconcile();
        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Polling)
            ->and($repo->findBatch($batchId)->pollAttempts)->toBe(1);

        // Следующий poll -> completed -> downloading -> settling -> completed.
        // item1: success, item2: batch_expired (410 NonbillableRetry), item3: missing -> UnknownUnresolved.
        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);
        $processor->reconcile();

        $finalBatch = $repo->findBatch($batchId);
        $finalItem1 = $repo->findItemByPhysicalCall($callId1);
        $finalItem2 = $repo->findItemByPhysicalCall($callId2);
        $finalItem3 = $repo->findItemByPhysicalCall($callId3);
        $requests = app(RequestRepository::class);

        expect($finalBatch->state)->toBe(DirectBatchState::Completed)
            ->and($finalItem1->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($finalItem1->receiptOutcome)->toBe('success')
            ->and($finalItem1->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($finalItem2->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($finalItem2->receiptOutcome)->toBe('known_retryable_nonbillable')
            ->and($finalItem2->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($finalItem3->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($finalItem3->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($requests->get($callId1)->outcome)->toBe('success')
            ->and($requests->get($callId2)->outcome)->toBe('known_retryable_nonbillable')
            ->and($requests->get($callId3)->outcome)->toBe('unknown');

        // Work 1 возобновляется из квитанции без HTTP вызова, Work 2 может безопасно ретраить, Work 3 уходит в provider_result_unknown.
        $resume1 = FinalizeFixtures::running($work1);
        expect($resume1->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt);
        $stage1 = app(ScreeningHandler::class)->execute(
            new ScreeningInput($run1->documentVersionId, $run1->representationHash, $run1->recipe->hash),
            app(ExecutionContextFactory::class)->open($resume1),
        );
        expect($stage1)->toBeInstanceOf(StagePartial::class)
            ->and($stage1->checkpoint)->toBeInstanceOf(ScreeningProgress::class)
            ->and($stage1->checkpoint->result)->toBeInstanceOf(ScreeningOutputV2::class);

        $resume2 = FinalizeFixtures::running($work2);
        expect($resume2->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::KnownRetryEligible);

        $resume3 = FinalizeFixtures::running($work3);
        expect($resume3->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::BlockedUnknown);
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor проводит полный Gemini inline цикл с success и 429 RESOURCE_EXHAUSTED', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorGeminiContext());
        [$work2, $lease2, $run2] = seedProcessorSiblingWork($run1);

        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $callId2 = enqueueProcessorWork($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $batchId = $item1->batchId;
        $manifestHash = computeManifestHashForBatch($batchId);

        $wire->respond('/v1/models/gemini-2.5-flash:batchGenerateContent', json_encode([
            'name' => 'batches/gem_job_1',
            'metadata' => ['state' => 'JOB_STATE_PENDING', 'displayName' => $manifestHash],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST', recordBody: true);

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::Polling)
            ->and($repo->findBatch($batchId)->remoteJobId)->toBe('batches/gem_job_1');

        // Сортируем по logicalKey как DirectBatch
        $itemsSorted = $repo->itemsForBatch($batchId);
        $inlined = [];
        foreach ($itemsSorted as $idx => $it) {
            if ($it->id === $item1->id) {
                $inlined[] = [
                    'metadata' => ['key' => $it->logicalKey],
                    'response' => [
                        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => ScreeningRuntimeFixtures::raw()]]]]],
                        'usageMetadata' => ['promptTokenCount' => 40, 'candidatesTokenCount' => 20, 'totalTokenCount' => 60],
                    ],
                ];
            } else {
                $inlined[] = [
                    'metadata' => ['key' => $it->logicalKey],
                    'error' => ['code' => 429, 'message' => 'Rate limit exceeded', 'status' => 'RESOURCE_EXHAUSTED'],
                ];
            }
        }

        $wire->respond('/v1/batches/gem_job_1', json_encode([
            'name' => 'batches/gem_job_1',
            'done' => true,
            'metadata' => ['state' => 'JOB_STATE_SUCCEEDED', 'displayName' => $manifestHash],
            'response' => ['inlinedResponses' => ['inlinedResponses' => $inlined]],
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);
        $processor->reconcile();

        $finalBatch = $repo->findBatch($batchId);
        expect($finalBatch->state)->toBe(DirectBatchState::Completed)
            ->and($repo->findItemByPhysicalCall($callId1)->receiptOutcome)->toBe('success')
            ->and($repo->findItemByPhysicalCall($callId2)->receiptOutcome)->toBe('known_retryable_nonbillable');
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor очищает отменённые элементы в collecting/unsealed без отмены живой работы и отменяет пустую партию', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorOpenAiContext());
        [$work2, $lease2, $run2] = seedProcessorSiblingWork($run1);

        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $callId2 = enqueueProcessorWork($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;

        // Ставим большое окно сбора, чтобы партия оставалась в collecting, и отменяем work1.
        config()->set('llm.direct_batch.collect_window_seconds', 3600);
        expect(app(CancelWork::class)->execute($work1, 'cancelled_in_collecting')->status)->toBe(WorkMutationStatus::Applied);

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $batchAfterPrune = $repo->findBatch($batchId);
        $requests = app(RequestRepository::class);

        expect($batchAfterPrune->state)->toBe(DirectBatchState::Collecting)
            ->and($batchAfterPrune->itemCount)->toBe(1)
            ->and($repo->findItemByPhysicalCall($callId1))->toBeNull()
            ->and($requests->get($callId1)->outcome)->toBe('not_sent')
            ->and($repo->findItemByPhysicalCall($callId2))->not->toBeNull();

        // Теперь отменяем work2 -> в unsealed sealed или collecting пустая партия переходит в cancelled_before_submit.
        expect(app(CancelWork::class)->execute($work2, 'cancelled_last')->status)->toBe(WorkMutationStatus::Applied);
        $processor->reconcile();

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::CancelledBeforeSubmit)
            ->and($requests->get($callId2)->outcome)->toBe('not_sent')
            ->and($wire->receipts())->toHaveCount(0);
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor при transient ошибке upload откатывает uploading в sealed с backoff и 0 unknown резервами', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorOpenAiContext());
        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $batchId = app(DirectBatchRepository::class)->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/files', '{"error":{"message":"upstream overloaded"}}', status: 503, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $repo = app(DirectBatchRepository::class);
        $batch = $repo->findBatch($batchId);
        $item = $repo->findItemByPhysicalCall($callId1);
        $call = app(RequestRepository::class)->get($callId1);

        expect($batch->state)->toBe(DirectBatchState::Sealed)
            ->and($batch->lastErrorCode)->toBe('upload_http_503')
            ->and($batch->lastHttpStatus)->toBe(503)
            ->and($item->financialState)->toBe(DirectBatchItemFinancialState::Queued)
            ->and($call->claimed)->toBeFalse()
            ->and($call->outcome)->toBeNull();
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor при определённом HTTP 400 submit rejection фиксирует квитанции и закрывает партию Failed', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorGeminiContext());
        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $batchId = app(DirectBatchRepository::class)->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/models/gemini-2.5-flash:batchGenerateContent', json_encode([
            'error' => ['code' => 400, 'message' => 'Invalid batch payload', 'status' => 'INVALID_ARGUMENT'],
        ], JSON_THROW_ON_ERROR), status: 400, headers: ['Content-Type' => 'application/json'], method: 'POST');

        app(DirectBatchProcessor::class)->reconcile();

        $repo = app(DirectBatchRepository::class);
        $batch = $repo->findBatch($batchId);
        $item = $repo->findItemByPhysicalCall($callId1);
        $call = app(RequestRepository::class)->get($callId1);

        expect($batch->state)->toBe(DirectBatchState::Failed)
            ->and($batch->lastHttpStatus)->toBe(400)
            ->and($item->financialState)->toBe(DirectBatchItemFinancialState::ReceiptRecorded)
            ->and($item->receiptOutcome)->toBe('billed_error')
            ->and($item->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call->outcome)->toBe('billed_error');
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor переводит неоднозначный submit 500 и зависший submitting в submit_reconciling и усыновляет 1 совпадение', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorOpenAiContext());
        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_rec_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', '{"error":{"message":"gateway error"}}', status: 500, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $afterAmbiguous = $repo->findBatch($batchId);
        $call = app(RequestRepository::class)->get($callId1);
        expect($afterAmbiguous->state)->toBe(DirectBatchState::SubmitReconciling)
            ->and($afterAmbiguous->lastHttpStatus)->toBe(500)
            ->and($call->claimed)->toBeTrue()
            ->and($call->outcome)->toBe('unknown');

        // 1. Пустой список до дедлайна оставляет submit_reconciling (никогда не ставит provedNotSent=true!).
        $wire->respond('/v1/batches', json_encode(['object' => 'list', 'data' => [], 'has_more' => false], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);
        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);
        $processor->reconcile();

        expect($repo->findBatch($batchId)->state)->toBe(DirectBatchState::SubmitReconciling)
            ->and($repo->findBatch($batchId)->reconcileAttempts)->toBe(2)
            ->and(app(RequestRepository::class)->get($callId1)->outcome)->toBe('unknown');

        // 2. Ровно 1 уникальное совпадение по manifest + input_file_id -> усыновление и переход в polling (без повторного POST!).
        $wire->respond('/v1/batches', json_encode([
            'object' => 'list',
            'data' => [[
                'id' => 'batch_adopted_1',
                'status' => 'in_progress',
                'input_file_id' => 'file_in_rec_1',
                'created_at' => time(),
                'metadata' => ['manifest' => $afterAmbiguous->manifestHash],
            ]],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);

        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);
        $processor->reconcile();

        $adopted = $repo->findBatch($batchId);
        expect($adopted->state)->toBe(DirectBatchState::Polling)
            ->and($adopted->remoteJobId)->toBe('batch_adopted_1');

        $postBatchRequests = array_values(array_filter(
            $wire->receipts(),
            static fn (array $req): bool => ($req['method'] ?? null) === 'POST' && ($req['path'] ?? null) === '/v1/batches',
        ));
        expect($postBatchRequests)->toHaveCount(1);
    } finally {
        $wire->stop();
    }
});

test('DirectBatchProcessor при >1 совпадения или истечении reconcile_deadline переводит партию в ambiguous_unknown', function (): void {
    $wire = new WireFixture;
    try {
        [$work1, $lease1, $run1] = seedProcessorFirstWork($wire, processorOpenAiContext());
        $callId1 = enqueueProcessorWork($work1, $lease1, $run1);
        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;

        $wire->respond('/v1/files', json_encode(['id' => 'file_in_amb_1'], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $wire->respond('/v1/batches', '{"error":{"message":"timeout"}}', status: 504, headers: ['Content-Type' => 'application/json'], method: 'POST');

        $processor = app(DirectBatchProcessor::class);
        $processor->reconcile();

        $reconciling = $repo->findBatch($batchId);
        expect($reconciling->state)->toBe(DirectBatchState::SubmitReconciling);

        // Прокручиваем часы за reconcile_deadline -> 0 совпадений закрывают партию в ambiguous_unknown fail-closed.
        $futureNow = (new DateTimeImmutable($reconciling->submitStartedAt))->modify('+130 seconds');
        app()->instance(ProcessClock::class, new ProcessorTestClock($futureNow));
        app()->forgetInstance(DirectBatchProcessor::class);

        $wire->respond('/v1/batches', json_encode(['object' => 'list', 'data' => [], 'has_more' => false], JSON_THROW_ON_ERROR), status: 200, headers: ['Content-Type' => 'application/json']);
        DB::update('UPDATE prc_direct_batches SET next_poll_at = clock_timestamp() - interval \'1 second\' WHERE id = ?::uuid', [$batchId]);

        app(DirectBatchProcessor::class)->reconcile();

        $ambiguous = $repo->findBatch($batchId);
        $item = $repo->findItemByPhysicalCall($callId1);
        $call = app(RequestRepository::class)->get($callId1);

        expect($ambiguous->state)->toBe(DirectBatchState::AmbiguousUnknown)
            ->and($ambiguous->lastErrorCode)->toBe('reconcile_deadline_exceeded')
            ->and($item->financialState)->toBe(DirectBatchItemFinancialState::UnknownUnresolved)
            ->and($item->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($call->outcome)->toBe('unknown');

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
