<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class AgentHubRetries
{
    public function __construct(
        private AnalysisCallCoordinator $coordinator,
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private AgentHubWireCodec $codec,
        private AgentHubFailover $routing,
        private AgentHubAttemptEvents $events,
        private AgentHubRecoveryState $state,
    ) {}

    public function pinKnownRetry(
        ExecutionContext $execution,
        ProviderCall $call,
        ?AnalysisRunSnapshot $run = null,
        ?PinnedLlmContext $llmContext = null,
        ?string $purpose = null,
        int $hop = 0,
        ?string $remoteJobId = null,
    ): null {
        $hold = $this->coordinator->pinKnownRetry($execution->lease(), $call->authorization, execution: $execution);
        if ($hold !== null) {
            if ($run !== null && $llmContext !== null) {
                $this->events->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $llmContext,
                    outcome: AnalysisAttemptOutcome::Blocked->value,
                    purpose: $purpose,
                    physicalCallId: $call->authorization->physicalCallId,
                    remoteJobId: $remoteJobId,
                    finishedAt: gmdate('c'),
                    errorCode: $hold,
                    errorSummary: 'Known retry blocked by '.$hold,
                    failoverHop: $hop,
                );
            }

            throw new OperationDenied($hold);
        }

        return null;
    }

    /** @param array<string, string|list<string>> $headers */
    public function handleTerminalFailureReceipt(
        PinnedLlmContext $context,
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        VerifiedReceipt $receipt,
        ProviderCall $call,
        array $headers = [],
        bool $linkageAlreadyConsumed = false,
        ?string $purpose = null,
        ?int $httpStatus = null,
        ?string $rawBody = null,
        int $hop = 0,
        string $retryEvent = 'retry_scheduled',
        string $blockedEvent = 'attempt_failed',
        TaskPurpose|string|null $scope = null,
    ): never {
        $lease = $execution->lease();
        $receiptMeta = $this->events->extractReceiptMeta($call, $receipt, $httpStatus, $rawBody);
        $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
        $hubErrorCode = $receiptMeta['error_code'] ?? AgentHubReceiptPolicy::extractHubErrorCode($rawBody ?? $receipt->body);
        $capacityDeferralCode = $isNonbillableRetry
            ? AgentHubReceiptPolicy::transientCapacityDeferralCode($hubErrorCode)
            : null;
        $isTransientCapacityFailure = $capacityDeferralCode !== null;
        $attemptsExhausted = false;
        if ($isNonbillableRetry && ! $isTransientCapacityFailure) {
            $attempts = $this->mapping->countAttemptedGenerationCalls(
                $lease->workId,
                $call->inputHash,
                $call->authorization->logicalRequestId,
            );
            $attemptsExhausted = AgentHubFailurePolicy::isRetryBudgetExhausted($attempts);
        }

        $this->routing->notifySmartResolverFailure(
            context: $context,
            run: $run,
            execution: $execution,
            receipt: $receipt,
            headers: $headers,
            linkageAlreadyConsumed: $linkageAlreadyConsumed,
            purpose: $purpose,
            httpStatus: $httpStatus,
            rawBody: $rawBody,
            allowFailover: ! $isNonbillableRetry || ! $attemptsExhausted,
            scope: $scope,
            capacityDeferralCode: $capacityDeferralCode,
        );

        if ($isNonbillableRetry) {
            if ($attemptsExhausted) {
                if (! $linkageAlreadyConsumed) {
                    $this->coordinator->consumeAgentHubLinkage($lease, $receipt, execution: $execution);
                }
                $this->events->recordReceiptEvent(
                    runId: $run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    stage: $lease->stage->value,
                    purpose: $purpose,
                    physicalCallId: $call->authorization->physicalCallId,
                    meta: $receiptMeta,
                    outcome: AnalysisAttemptOutcome::Blocked->value,
                    errorCode: $receiptMeta['error_code'] ?? 'physical_attempt_budget_exhausted',
                    errorSummary: $receiptMeta['error_summary'] ?? 'AgentHub nonbillable retry budget exhausted',
                    failoverHop: $hop,
                    event: $blockedEvent,
                );

                throw new OperationDenied(OperationDenialCode::PhysicalAttemptBudgetExhausted->value);
            }

            $denialCode = $capacityDeferralCode ?? 'provider_unavailable';
            $capacityState = $this->mapping->logicalRequestCapacityState($call->authorization->logicalRequestId);
            if ($capacityState['spent_attempts'] >= $capacityState['max_physical_attempts']) {
                if (! $linkageAlreadyConsumed) {
                    $this->coordinator->consumeAgentHubLinkage($lease, $receipt, execution: $execution);
                }
                $this->mapping->advanceCapacityRetryEpoch($lease->workId, $scope);
            } else {
                $this->pinKnownRetry($execution, $call, $run, $context, $purpose, $hop, $receiptMeta['remote_job_id']);
            }
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::Deferred->value,
                errorCode: $receiptMeta['error_code'] ?? ($capacityDeferralCode ?? ($httpStatus !== null ? 'provider_unavailable' : 'nonbillable_retry')),
                errorSummary: $receiptMeta['error_summary'] ?? ($httpStatus !== null
                    ? 'AgentHub submit rejected transiently (http='.$httpStatus.')'
                    : 'AgentHub nonbillable retry scheduled'),
                failoverHop: $hop,
                event: $retryEvent,
            );

            $retryAfter = $receipt->assessment->retryAfterSeconds;
            if ($denialCode === 'capacity_wait') {
                // Stagger parallel windows and respect a longer Retry-After from the hub.
                $retryAfter = max($retryAfter ?? 0, $this->state->jitteredDelay(15));
            }

            throw new OperationDenied($denialCode, retryAfterSeconds: $retryAfter);
        }

        $reason = AgentHubFailurePolicy::knownFailureReason($this->codec, $receipt)->value;
        $this->events->recordReceiptEvent(
            runId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $call->authorization->physicalCallId,
            meta: $receiptMeta,
            outcome: AnalysisAttemptOutcome::Blocked->value,
            errorCode: $receiptMeta['error_code'] ?? $reason,
            errorSummary: $receiptMeta['error_summary'] ?? ($httpStatus !== null
                ? 'AgentHub submit rejected (http='.$httpStatus.')'
                : 'AgentHub terminal failure ('.$reason.')'),
            failoverHop: $hop,
            event: $blockedEvent,
        );

        throw new OperationDenied($reason);
    }

    public function recoverExhaustedCapacityBudget(
        ExecutionContext $execution,
        string $logicalKeyHex,
        string $inputHashHex,
        TaskPurpose|string|null $scope = null,
    ): ?string {
        $lease = $execution->lease();
        $logicalRequestId = $this->mapping->logicalRequestIdForKey($logicalKeyHex);
        if ($logicalRequestId === null) {
            return null;
        }

        $state = $this->mapping->logicalRequestCapacityState($logicalRequestId);
        if (! $state['has_capacity_rejection'] || $state['spent_attempts'] < $state['max_physical_attempts']) {
            return null;
        }

        $nonCapacityAttempts = $this->mapping->countAttemptedGenerationCalls($lease->workId, $inputHashHex, $logicalRequestId);
        if (AgentHubFailurePolicy::isRetryBudgetExhausted($nonCapacityAttempts)) {
            return null;
        }

        $active = $this->mapping->active($lease->workId);
        if ($active === null) {
            $this->mapping->advanceCapacityRetryEpoch($lease->workId, $scope);
        } elseif ($active->logicalRequestId === $logicalRequestId) {
            $this->coordinator->rotateCapacityRetry($execution, $this->requests->get($active->physicalCallId), $scope);
        } else {
            return null;
        }

        return $state['last_capacity_code'] ?? 'capacity_wait';
    }
}
