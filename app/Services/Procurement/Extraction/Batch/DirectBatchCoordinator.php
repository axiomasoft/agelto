<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Batch;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState;
use App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Ai\DirectBatchPending;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Batch\DirectBatchRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Support\Database\TransactionGuard;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Container\Container;
use Illuminate\Support\Str;

/**
 * Постановка совместимых wire-запросов в DirectBatch и возобновление работы из квитанции партии.
 */
final readonly class DirectBatchCoordinator
{
    public function __construct(
        private DirectBatchPolicy $policy,
        private DirectBatchWireStorage $wires,
        private DirectBatchRepository $batches,
        private AnalysisCallCoordinator $coordinator,
        private AnalysisProviderConnections $connections,
        private FinancialReservationRepository $finance,
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private ProcessTransaction $transactions,
        private AnalysisCatalogRepository $catalog = new AnalysisCatalogRepository,
        private ?SmartTargetResolver $smartResolver = null,
    ) {}

    public function enqueue(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        ProviderOperationPlan $plan,
        ProviderWireRequest $wire,
        TaskPurpose $purpose,
    ): never {
        TransactionGuard::forbidActive('DirectBatch enqueue');
        $this->policy->assertEligible($wire);

        $lease = $execution->lease();
        $compatibilityKey = $this->policy->compatibilityKey($wire, $purpose->value);
        $itemId = (string) Str::uuid();
        $storedWire = $this->wires->put($wire, $itemId);

        $connection = $this->connections->for($plan->context);
        $periodId = $connection->periodId !== ''
            ? $connection->periodId
            : $this->finance->currentPeriod(account: $plan->context->account, currency: $plan->pricing->currency);

        $providerDeadlineSeconds = $this->policy->providerDeadlineSeconds($compatibilityKey->provider);
        $workWaitDeadlineSeconds = $providerDeadlineSeconds + $this->policy->reconcileDeadlineSeconds;
        $financialRecoveryDeadlineSeconds = $workWaitDeadlineSeconds + $this->policy->financialRecoveryGraceSeconds;
        $maxActiveBatchesPerAccount = $this->policy->maxActiveBatchesPerAccount;

        $this->coordinator->authorize(
            lease: $lease,
            runId: $run->id,
            plan: $wire->operation,
            periodId: $periodId,
            wire: $wire,
            afterAuthorize: function (AuthorizedProviderOperation $operation) use (
                $compatibilityKey,
                $providerDeadlineSeconds,
                $workWaitDeadlineSeconds,
                $financialRecoveryDeadlineSeconds,
                $maxActiveBatchesPerAccount,
                $lease,
                $run,
                $wire,
                $storedWire,
                $itemId,
            ): void {
                $batch = $this->batches->findOrCreateCollectingLocked(
                    key: $compatibilityKey,
                    providerDeadlineSeconds: $providerDeadlineSeconds,
                    workWaitDeadlineSeconds: $workWaitDeadlineSeconds,
                    financialRecoveryDeadlineSeconds: $financialRecoveryDeadlineSeconds,
                    maxActiveBatchesPerAccount: $maxActiveBatchesPerAccount,
                );

                $this->batches->appendItemLocked(
                    batchId: $batch->id,
                    physicalCallId: $operation->physicalCallId,
                    logicalRequestId: $operation->logicalRequestId,
                    reservationId: $operation->reservationId,
                    workId: $lease->workId->value->value,
                    analysisRunId: $run->id->value,
                    ownerAttemptId: $operation->ownerAttemptId,
                    authorizedWorkGeneration: $operation->ownerWorkGeneration,
                    requestEpoch: $operation->requestEpoch,
                    recipeHash: $wire->operation->identity->recipeHash,
                    expectedInputHash: $lease->inputHash->hex,
                    logicalKey: $wire->operation->identity->logicalKey,
                    wireFingerprint: $wire->fingerprint,
                    wireDisk: $storedWire['disk'],
                    wireKey: $storedWire['key'],
                    wireSha256: $storedWire['sha256'],
                    wireBytes: $storedWire['bytes'],
                    wireMetaJson: $storedWire['meta_json'],
                    itemId: $itemId,
                );
            },
            execution: $execution,
        );

        throw new DirectBatchPending(new StageDeferred(
            DeferralReason::WaitingRemoteJob,
            new RetryAt($execution->dbNow()->value->modify('+'.$this->policy->deferSeconds().' seconds')),
        ));
    }

    public function resume(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        ContentHash $inputHash,
        TaskPurpose $purpose,
    ): ?VerifiedReceipt {
        $lease = $execution->lease();
        $link = $this->mapping->active($lease->workId);
        if ($link === null) {
            return null;
        }

        $item = $this->batches->findItemByPhysicalCall($link->physicalCallId);
        if ($item === null) {
            return null;
        }

        $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $purpose);
        $call = $this->requests->get($link->physicalCallId);

        if ($link->analysisRunId != $run->id
            || $item->analysisRunId !== $run->id->value
            || $link->expectedWorkInputHash != $lease->inputHash
            || $item->expectedInputHash !== $lease->inputHash->hex
            || $item->recipeHash !== $run->recipe->hash->hex
            || $call->recipeHash !== $run->recipe->hash->hex
            || $call->inputHash !== $inputHash->hex
            || $call->context != $llmContext) {
            throw new OperationDenied('provider_receipt_identity_drift');
        }

        return match ($item->financialState) {
            DirectBatchItemFinancialState::Queued, DirectBatchItemFinancialState::Claimed => throw new DirectBatchPending(
                new StageDeferred(
                    DeferralReason::WaitingRemoteJob,
                    new RetryAt($execution->dbNow()->value->modify('+'.$this->policy->deferSeconds().' seconds')),
                ),
            ),
            DirectBatchItemFinancialState::NotSent => $this->pinKnownRetryAndConsumeItem($execution, $call, $item->id),
            DirectBatchItemFinancialState::UnknownUnresolved => throw new OperationDenied('provider_result_unknown'),
            DirectBatchItemFinancialState::ReceiptRecorded => $this->resumeFromRecordedReceipt(
                execution: $execution,
                llmContext: $llmContext,
                call: $call,
                itemId: $item->id,
            ),
        };
    }

    private function resumeFromRecordedReceipt(
        ExecutionContext $execution,
        PinnedLlmContext $llmContext,
        ProviderCall $call,
        string $itemId,
    ): ?VerifiedReceipt {
        $lease = $execution->lease();
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null) {
            throw new OperationDenied('provider_result_unknown');
        }

        switch ($receipt->assessment->outcome) {
            case ReceiptOutcome::Success:
                if ($call->receiptHash === null) {
                    $this->coordinator->acceptAgentHubReceipt($lease, $receipt, consumeLinkage: false, execution: $execution);
                }
                $this->confirmSmartResolverSuccess($llmContext);
                $this->markConsumed($itemId);

                return $receipt;

            case ReceiptOutcome::NonbillableRetry:
            case ReceiptOutcome::NonbillableCacheMiss:
                $this->pinKnownRetryAndConsumeItem($execution, $call, $itemId);

                return null;

            case ReceiptOutcome::BilledError:
                $this->resolveSmartResolver()?->handleBilledErrorReceipt($receipt);
                $this->coordinator->consumeAgentHubLinkage($lease, $receipt, execution: $execution);
                $this->markConsumed($itemId);

                throw new OperationDenied('provider_error_review');
            case ReceiptOutcome::Unknown:
                $this->coordinator->markAgentHubUnknown($lease, $call);

                throw new OperationDenied('provider_result_unknown');
        }
    }

    private function pinKnownRetryAndConsumeItem(ExecutionContext $execution, ProviderCall $call, string $itemId): null
    {
        $hold = $this->coordinator->pinKnownRetry($execution->lease(), $call->authorization, execution: $execution);
        $this->markConsumed($itemId);
        if ($hold !== null) {
            throw new OperationDenied($hold);
        }

        return null;
    }

    private function markConsumed(string $itemId): void
    {
        $this->transactions->run(function () use ($itemId): void {
            $this->batches->updateItemConsumerStateLocked($itemId, DirectBatchItemConsumerState::Consumed);
        });
    }

    private function confirmSmartResolverSuccess(PinnedLlmContext $context): void
    {
        $resolver = $this->resolveSmartResolver();
        if ($resolver === null) {
            return;
        }

        $account = $this->findCatalogAccount($context);
        if ($account === null) {
            return;
        }

        $resolver->confirmLaunch($account->label, $context->model);
    }

    private function resolveSmartResolver(): ?SmartTargetResolver
    {
        if ($this->smartResolver !== null) {
            return $this->smartResolver;
        }

        $container = Container::getInstance();

        return $container->bound(SmartTargetResolver::class)
            ? $container->make(SmartTargetResolver::class)
            : null;
    }

    private function findCatalogAccount(PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        return $this->catalog->account($context);
    }
}
