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
use App\Enums\Procurement\Process\Outcomes\WorkMutationStatus;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Extraction\Batch\DirectBatchProcessWake;
use App\Services\Procurement\Extraction\Batch\DirectBatchSendGate;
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
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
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
});

afterEach(function (): void {
    ProxymaFixtures::clean();
});

function openAiBatchContext(): PinnedLlmContext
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

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot, string}
 */
function seedFirstBatchScreeningWork(WireFixture $wire): array
{
    $llm = openAiBatchContext();
    [$work, $lease, $run, $period] = PageRuntimeFixtures::work($llm);

    $origin = rtrim($wire->url('/')->reveal(), '/');
    Provider::query()->updateOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'http', 'base_url' => $origin, 'is_active' => true],
    );
    app(SourceCatalogSync::class)->syncProviders(['openai']);
    ProxymaCallerFixtures::install($wire);

    app(AnalysisProviderConnections::class)->register(new AnalysisProviderConnection(
        context: $run->recipe->llm,
        origin: $origin,
        pricing: FinancialFixtures::pricing(),
        periodId: $period,
        profile: AnalysisProviderConnection::requestProfile(),
        apiKey: 'fixture-openai-key',
        urlPolicy: $wire->policy(),
    ), preferred: true);

    return [$work, $lease, $run, $period];
}

/**
 * @return array{WorkId, ExecutionLease, AnalysisRunSnapshot}
 */
function seedSiblingBatchScreeningWork(AnalysisRunSnapshot $templateRun): array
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

function enqueueScreeningToDirectBatch(WorkId $work, ExecutionLease $lease, AnalysisRunSnapshot $run): string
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

function openAiSuccessReceiptJson(string $textJson): string
{
    return json_encode([
        'id' => 'resp_batch_ok_1',
        'object' => 'response',
        'status' => 'completed',
        'usage' => ['input_tokens' => 120, 'output_tokens' => 45, 'total_tokens' => 165],
        'output' => [[
            'type' => 'message',
            'role' => 'assistant',
            'status' => 'completed',
            'content' => [['type' => 'output_text', 'text' => $textJson]],
        ]],
    ], JSON_THROW_ON_ERROR);
}

test('DirectBatchSendGate выполняет атомарный multi-work joint-send для 2 работ одним POST через Proxyma', function (): void {
    $wire = new WireFixture;

    try {
        [$work1, $lease1, $run1] = seedFirstBatchScreeningWork($wire);
        [$work2, $lease2, $run2] = seedSiblingBatchScreeningWork($run1);

        $callId1 = enqueueScreeningToDirectBatch($work1, $lease1, $run1);
        $callId2 = enqueueScreeningToDirectBatch($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        expect($item1)->not->toBeNull()
            ->and($item2)->not->toBeNull()
            ->and($item1->batchId)->toBe($item2->batchId);

        $batchId = $item1->batchId;
        $storage = app(DirectBatchWireStorage::class);
        $wires = array_map(
            static fn ($item) => $storage->restore($item),
            $repo->itemsForBatch($batchId),
        );
        $manifestHash = (new DirectBatch($wires))->hash;

        app(ProcessTransaction::class)->run(static function () use ($repo, $batchId, $manifestHash): void {
            $batch = $repo->lockBatch($batchId);
            $sealed = $repo->markSealedLocked($batchId, $manifestHash, $batch->revision);
            $uploading = $repo->markUploadingLocked($batchId, $sealed->revision);
            $repo->saveUploadedFileLocked($batchId, 'file_in_joint_1', $uploading->revision);
        });

        $wire->respond(
            '/v1/batches',
            json_encode(['id' => 'batch_remote_joint_1', 'status' => 'validating'], JSON_THROW_ON_ERROR),
            status: 200,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
            recordBody: true,
        );

        $outcome = app()->makeWith(DirectBatchSendGate::class, ['urls' => $wire->policy()])->submit($batchId, '01950000-0000-7000-8000-000000000101');
        $batchRequests = array_values(array_filter(
            $wire->receipts(),
            static fn (array $req): bool => ($req['method'] ?? null) === 'POST' && ($req['path'] ?? null) === '/v1/batches',
        ));
        expect($outcome->status)->toBe(200)
            ->and($batchRequests)->toHaveCount(1);

        $updatedBatch = $repo->findBatch($batchId);
        $updatedItem1 = $repo->findItemByPhysicalCall($callId1);
        $updatedItem2 = $repo->findItemByPhysicalCall($callId2);
        $requests = app(RequestRepository::class);

        expect($updatedBatch->state)->toBe(DirectBatchState::Submitting)
            ->and($updatedItem1->financialState)->toBe(DirectBatchItemFinancialState::Claimed)
            ->and($updatedItem2->financialState)->toBe(DirectBatchItemFinancialState::Claimed)
            ->and($requests->get($callId1)->claimed)->toBeTrue()
            ->and($requests->get($callId2)->claimed)->toBeTrue();
    } finally {
        $wire->stop();
    }
});

test('отмена одной работы после OpenAI upload до submit откатывает claims, не шлёт POST и будит вторую работу', function (): void {
    $wire = new WireFixture;

    try {
        [$work1, $lease1, $run1] = seedFirstBatchScreeningWork($wire);
        [$work2, $lease2, $run2] = seedSiblingBatchScreeningWork($run1);

        $callId1 = enqueueScreeningToDirectBatch($work1, $lease1, $run1);
        $callId2 = enqueueScreeningToDirectBatch($work2, $lease2, $run2);

        $repo = app(DirectBatchRepository::class);
        $batchId = $repo->findItemByPhysicalCall($callId1)->batchId;
        $storage = app(DirectBatchWireStorage::class);
        $wires = array_map(
            static fn ($item) => $storage->restore($item),
            $repo->itemsForBatch($batchId),
        );
        $manifestHash = (new DirectBatch($wires))->hash;

        app(ProcessTransaction::class)->run(static function () use ($repo, $batchId, $manifestHash): void {
            $batch = $repo->lockBatch($batchId);
            $sealed = $repo->markSealedLocked($batchId, $manifestHash, $batch->revision);
            $uploading = $repo->markUploadingLocked($batchId, $sealed->revision);
            $repo->saveUploadedFileLocked($batchId, 'file_old_unsubmitted', $uploading->revision);
        });

        $cancelResult = app(CancelWork::class)->execute($work1, 'operator_cancelled_after_upload');
        expect($cancelResult->status)->toBe(WorkMutationStatus::Applied);

        $wire->respond(
            '/v1/batches',
            json_encode(['id' => 'batch_must_never_be_created'], JSON_THROW_ON_ERROR),
            status: 200,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
            recordBody: true,
        );

        expect(fn () => app()->makeWith(DirectBatchSendGate::class, ['urls' => $wire->policy()])->submit($batchId))
            ->toThrow(OperationDenied::class, 'direct_batch_cancelled_before_submit');

        $batchRequests = array_values(array_filter(
            $wire->receipts(),
            static fn (array $req): bool => ($req['method'] ?? null) === 'POST' && ($req['path'] ?? null) === '/v1/batches',
        ));
        expect($batchRequests)->toHaveCount(0);

        $cancelledBatch = $repo->findBatch($batchId);
        $item1 = $repo->findItemByPhysicalCall($callId1);
        $item2 = $repo->findItemByPhysicalCall($callId2);
        $requests = app(RequestRepository::class);

        expect($cancelledBatch->state)->toBe(DirectBatchState::CancelledBeforeSubmit)
            ->and($item1->consumerState)->toBe(DirectBatchItemConsumerState::Cancelled)
            ->and($item1->financialState)->toBe(DirectBatchItemFinancialState::NotSent)
            ->and($item2->financialState)->toBe(DirectBatchItemFinancialState::NotSent)
            ->and($item2->consumerState)->toBe(DirectBatchItemConsumerState::Woken)
            ->and($requests->get($callId1)->claimed)->toBeFalse()
            ->and($requests->get($callId1)->outcome)->toBe('not_sent')
            ->and($requests->get($callId2)->claimed)->toBeFalse()
            ->and($requests->get($callId2)->outcome)->toBe('not_sent')
            ->and(ExecutionFixtures::work($work2)->state)->toBe(WorkState::Ready->value);

        // Вторая актуальная работа заново диспатчится и попадает в новую партию.
        $retryLease2 = FinalizeFixtures::running($work2);
        $newCallId2 = enqueueScreeningToDirectBatch($work2, $retryLease2, $run2);
        $newItem2 = $repo->findItemByPhysicalCall($newCallId2);
        expect($newCallId2)->not->toBe($callId2)
            ->and($newItem2)->not->toBeNull()
            ->and($newItem2->batchId)->not->toBe($batchId)
            ->and($newItem2->financialState)->toBe(DirectBatchItemFinancialState::Queued);
    } finally {
        $wire->stop();
    }
});

test('wake после ReceiptOutcome::Success с generation + 1 возвращает квитанцию даже при llm.direct_batch.enabled = false', function (): void {
    $wire = new WireFixture;

    try {
        [$work, $lease, $run] = seedFirstBatchScreeningWork($wire);
        $callId = enqueueScreeningToDirectBatch($work, $lease, $run);

        $repo = app(DirectBatchRepository::class);
        $item = $repo->findItemByPhysicalCall($callId);
        $requests = app(RequestRepository::class);

        app(ProcessTransaction::class)->run(static function () use ($repo, $requests, $item, $callId): void {
            $call = $requests->lock($requests->get($callId));
            $requests->claimFinancialLocked($call->authorization, $item->wireFingerprint);
            $repo->updateItemFinancialStateLocked($item->id, DirectBatchItemFinancialState::Claimed);
        });

        $call = $requests->get($callId);
        $receipt = app(ReceiptStore::class)->put($call, 200, openAiSuccessReceiptJson(ScreeningRuntimeFixtures::raw()));
        expect($receipt->assessment->outcome)->toBe(ReceiptOutcome::Success);

        app(ProcessTransaction::class)->run(static function () use ($requests, $repo, $item, $receipt): void {
            $requests->acceptReceiptLocked($receipt);
            $repo->updateItemFinancialStateLocked(
                $item->id,
                DirectBatchItemFinancialState::ReceiptRecorded,
                ReceiptOutcome::Success->value,
            );
        });

        $woken = app(ProcessTransaction::class)->run(
            static fn (): bool => app(DirectBatchProcessWake::class)->wakeIfLiveLocked($callId, $receipt),
        );
        expect($woken)->toBeTrue();

        $workAfterWake = ExecutionFixtures::work($work);
        $wokenItem = $repo->findItemByPhysicalCall($callId);
        expect($workAfterWake->state)->toBe(WorkState::Ready->value)
            ->and($wokenItem->consumerState)->toBe(DirectBatchItemConsumerState::Woken);

        // Выключаем приём новых партий, но ранее полученная квитанция всё равно принимается!
        config()->set('llm.direct_batch.enabled', false);

        $resumeLease = FinalizeFixtures::running($work);
        expect($resumeLease->generation)->toBe($lease->generation + 1)
            ->and($resumeLease->checkpoint?->providerRecoveryPlan?->mode)->toBe(ProviderRecoveryMode::ResumeFromReceipt);

        $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
        $stageOutcome = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($resumeLease));

        expect($stageOutcome)->toBeInstanceOf(StagePartial::class)
            ->and($stageOutcome->checkpoint)->toBeInstanceOf(ScreeningProgress::class)
            ->and($stageOutcome->checkpoint->result)->toBeInstanceOf(ScreeningOutputV2::class)
            ->and($repo->findItemByPhysicalCall($callId)->consumerState)->toBe(DirectBatchItemConsumerState::Consumed)
            ->and($wire->receipts())->toHaveCount(0);
    } finally {
        $wire->stop();
    }
});

test('supersede работы после submit не будит и не публикует, но сохраняет финансовую квитанцию', function (): void {
    $wire = new WireFixture;

    try {
        [$work, $lease, $run] = seedFirstBatchScreeningWork($wire);
        $callId = enqueueScreeningToDirectBatch($work, $lease, $run);

        $repo = app(DirectBatchRepository::class);
        $item = $repo->findItemByPhysicalCall($callId);
        $requests = app(RequestRepository::class);

        app(ProcessTransaction::class)->run(static function () use ($repo, $requests, $item, $callId): void {
            $call = $requests->lock($requests->get($callId));
            $requests->claimFinancialLocked($call->authorization, $item->wireFingerprint);
            $repo->updateItemFinancialStateLocked($item->id, DirectBatchItemFinancialState::Claimed);
        });

        // Помечаем работу superseded после submit.
        DB::table('prc_process_work')->where('id', $work->value->value)->update([
            'state' => WorkState::Superseded->value,
            'reason_code' => 'superseded',
            'due_at' => null,
        ]);

        $call = $requests->get($callId);
        $receipt = app(ReceiptStore::class)->put($call, 200, openAiSuccessReceiptJson(ScreeningRuntimeFixtures::raw()));

        app(ProcessTransaction::class)->run(static function () use ($requests, $repo, $item, $receipt): void {
            $requests->acceptReceiptLocked($receipt);
            $repo->updateItemFinancialStateLocked(
                $item->id,
                DirectBatchItemFinancialState::ReceiptRecorded,
                ReceiptOutcome::Success->value,
            );
        });

        $transitionsBefore = DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count();
        $outboxBefore = DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->count();

        $woken = app(ProcessTransaction::class)->run(
            static fn (): bool => app(DirectBatchProcessWake::class)->wakeIfLiveLocked($callId, $receipt),
        );

        expect($woken)->toBeFalse()
            ->and(ExecutionFixtures::work($work)->state)->toBe(WorkState::Superseded->value)
            ->and($repo->findItemByPhysicalCall($callId)->consumerState)->toBe(DirectBatchItemConsumerState::Superseded)
            ->and(DB::table('prc_process_transitions')->where('work_id', $work->value->value)->count())->toBe($transitionsBefore)
            ->and(DB::table('prc_process_outbox')->where('kind', 'feeder_wake')->count())->toBe($outboxBefore)
            ->and($requests->get($callId)->outcome)->toBe('success')
            ->and($requests->get($callId)->receiptHash)->not->toBeNull();
    } finally {
        $wire->stop();
    }
});

test('AnalysisProviderRecoveryResolver::inspect и revokeUnclaimedLocked корректно обрабатывают queued и claimed строки DirectBatch', function (): void {
    $wire = new WireFixture;

    try {
        [$workQueued, $leaseQueued, $runQueued] = seedFirstBatchScreeningWork($wire);
        [$workClaimed, $leaseClaimed, $runClaimed] = seedSiblingBatchScreeningWork($runQueued);

        $callIdQueued = enqueueScreeningToDirectBatch($workQueued, $leaseQueued, $runQueued);
        $callIdClaimed = enqueueScreeningToDirectBatch($workClaimed, $leaseClaimed, $runClaimed);

        $repo = app(DirectBatchRepository::class);
        $requests = app(RequestRepository::class);
        $resolver = app(AnalysisProviderRecoveryResolver::class);

        $claimedItem = $repo->findItemByPhysicalCall($callIdClaimed);
        app(ProcessTransaction::class)->run(static function () use ($repo, $requests, $claimedItem, $callIdClaimed): void {
            $call = $requests->lock($requests->get($callIdClaimed));
            $requests->claimFinancialLocked($call->authorization, $claimedItem->wireFingerprint);
            $repo->updateItemFinancialStateLocked($claimedItem->id, DirectBatchItemFinancialState::Claimed);
        });

        // 1. Для обеих живых работ в нетерминальной партии inspect() возвращает ResumeAsyncOperation.
        $planQueued = $resolver->inspect($workQueued, null);
        $planClaimed = $resolver->inspect($workClaimed, null);
        expect($planQueued)->not->toBeNull()
            ->and($planQueued->mode)->toBe(ProviderRecoveryMode::ResumeAsyncOperation)
            ->and($planClaimed)->not->toBeNull()
            ->and($planClaimed->mode)->toBe(ProviderRecoveryMode::ResumeAsyncOperation);

        // 2. При живой работе revokeUnclaimedLocked() НЕ отзывает ни queued, ни claimed.
        app(ProcessTransaction::class)->run(static function () use ($resolver, $workQueued, $planQueued, $workClaimed, $planClaimed): void {
            $resolver->revokeUnclaimedLocked($workQueued, $planQueued);
            $resolver->revokeUnclaimedLocked($workClaimed, $planClaimed);
        });
        expect($requests->get($callIdQueued)->outcome)->toBeNull()
            ->and($repo->findItemByPhysicalCall($callIdQueued)->financialState)->toBe(DirectBatchItemFinancialState::Queued)
            ->and($requests->get($callIdClaimed)->outcome)->toBeNull()
            ->and($repo->findItemByPhysicalCall($callIdClaimed)->financialState)->toBe(DirectBatchItemFinancialState::Claimed);

        // 3. При отмене queued -> not_sent + consumer_state=cancelled; при supersede claimed -> unknown + consumer_state=superseded.
        DB::table('prc_process_work')->where('id', $workQueued->value->value)->update([
            'state' => WorkState::Cancelled->value,
            'reason_code' => 'cancelled',
            'due_at' => null,
        ]);
        DB::table('prc_process_work')->where('id', $workClaimed->value->value)->update([
            'state' => WorkState::Superseded->value,
            'reason_code' => 'superseded',
            'due_at' => null,
        ]);

        app(ProcessTransaction::class)->run(static function () use ($resolver, $workQueued, $planQueued, $workClaimed, $planClaimed): void {
            $resolver->revokeUnclaimedLocked($workQueued, $planQueued);
            $resolver->revokeUnclaimedLocked($workClaimed, $planClaimed);
        });

        expect($requests->get($callIdQueued)->outcome)->toBe('not_sent')
            ->and($repo->findItemByPhysicalCall($callIdQueued)->financialState)->toBe(DirectBatchItemFinancialState::NotSent)
            ->and($repo->findItemByPhysicalCall($callIdQueued)->consumerState)->toBe(DirectBatchItemConsumerState::Cancelled)
            ->and($requests->get($callIdClaimed)->outcome)->toBe('unknown')
            ->and($repo->findItemByPhysicalCall($callIdClaimed)->financialState)->toBe(DirectBatchItemFinancialState::Claimed)
            ->and($repo->findItemByPhysicalCall($callIdClaimed)->consumerState)->toBe(DirectBatchItemConsumerState::Superseded);
    } finally {
        $wire->stop();
    }
});
