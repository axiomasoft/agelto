<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Generation;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\AnalysisCatalogRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRoutingLookup;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;

final readonly class GenerationFailureHandler
{
    public function __construct(
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private AnalysisCallCoordinator $coordinator,
        private ?SmartTargetResolver $smartResolver,
        private AnalysisCatalogRepository $catalog,
        private GenerationEvents $events,
    ) {}

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function handleFailureAndFailover(
        PinnedLlmContext $context,
        TaskPurpose $purpose,
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        ProviderCall $call,
        VerifiedReceipt $receipt,
        array $headers,
        ?ExecutionContext $execution = null,
    ): bool {
        $resolver = AnalysisRoutingLookup::resolver($this->smartResolver);
        $classification = $resolver?->classifyProviderError(
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            headers: $headers,
        );

        if ($classification?->kind === ProviderErrorKind::FileProcessing) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied(
                'provider_file_processing',
                retryAfterSeconds: max(1, $classification->retryAfterSeconds ?? $receipt->assessment->retryAfterSeconds ?? 30),
            );
        }

        if ($classification?->kind === ProviderErrorKind::ContextLengthExceeded) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied(OperationDenialCode::ContextLengthExceeded->value);
        }

        $account = AnalysisRoutingLookup::account($this->catalog, $context);
        if ($resolver === null || $account === null) {
            return false;
        }

        $provenSafeFailure = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry
            || ($receipt->assessment->outcome === ReceiptOutcome::BilledError
                && $receipt->assessment->cost !== null
                && bccomp($receipt->assessment->cost, '0', 8) === 0);

        $priorState = $this->mapping->failoverState($lease->workId, $purpose);
        $hopCount = $priorState['hop_count'] ?? 0;
        $excludedIds = array_values(array_unique([...($priorState['excluded_account_ids'] ?? []), $account->id]));
        $maxHops = (new SafeLlmSettings)->routing()['max_failover_hops'];

        $failoverRequest = null;
        if ($provenSafeFailure && $hopCount < $maxHops) {
            $stored = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
            $isMapper = $purpose === TaskPurpose::ColumnMapper;
            $failoverTier = $isMapper && ($stored['tier'] ?? ComplexityTier::Triage) === ComplexityTier::Triage
                ? ComplexityTier::Low
                : ($stored['tier'] ?? ($purpose === TaskPurpose::Screening ? ComplexityTier::Triage : ComplexityTier::Any));
            $failoverRequest = new TargetSelectionRequest(
                docType: $stored['doc_type'] ?? ($isMapper ? 'estimate' : 'any'),
                purpose: $purpose,
                tier: $failoverTier,
                requiresRawPdfVision: ! $isMapper && ($stored['requires_raw_pdf_vision'] ?? false),
                estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
                pageCount: $isMapper ? 1 : ($stored['page_count'] ?? 1),
                isScanned: ! $isMapper && ($stored['is_scanned'] ?? false),
                expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? ($isMapper ? 1 : 0),
                preferredMode: $isMapper ? null : ($stored['preferred_mode'] ?? null),
                excludedAccountIds: $excludedIds,
                spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
            );
        }

        $failoverOutcome = $resolver->handleProviderFailure(
            account: $account,
            providerCode: $context->provider,
            httpStatus: $receipt->status,
            body: $receipt->body,
            headers: $headers,
            failoverRequest: $failoverRequest,
        );

        if ($provenSafeFailure && $hopCount >= $maxHops) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);

            throw new OperationDenied(OperationDenialCode::MaxFailoverHopsReached->value);
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);
            $nextContext = AnalysisContextFactory::fromTarget($failoverOutcome);
            $this->mapping->persistFailoverState(
                workId: $lease->workId,
                context: $nextContext,
                hopCount: $hopCount + 1,
                excludedAccountIds: $excludedIds,
                purpose: $purpose,
            );
            if ($this->events->journal()->hasSandbox($run->id->value)) {
                $nextEffort = is_string($nextContext->thinking['effort'] ?? null) ? $nextContext->thinking['effort'] : null;
                $this->events->recordDirectContextEvent(
                    run: $run,
                    lease: $lease,
                    llmContext: $context,
                    purpose: $purpose->value,
                    outcome: AnalysisAttemptOutcome::FailoverRetry->value,
                    physicalCallId: $call->authorization->physicalCallId,
                    finishedAt: gmdate('c'),
                    errorCode: 'http_'.$receipt->status,
                    errorSummary: 'Provider HTTP '.$receipt->status.'; failing over to '.$nextContext->model,
                    nextAction: 'Failover hop '.($hopCount + 1).': переключение на '.$nextContext->model
                        .($nextEffort !== null ? ' (effort='.$nextEffort.')' : '')
                        .' ['.$nextContext->provider.']',
                    failoverHop: $hopCount,
                    event: AnalysisAttemptEvent::FailoverScheduled->value,
                );
            }

            throw new OperationDenied(OperationDenialCode::ProviderFailoverRetry->value, retryAfterSeconds: 1);
        }

        if ($failoverOutcome instanceof AllTargetsExhausted) {
            $this->consumeSettledIfFinalized($lease, $call, $execution);
            $retryAfterSeconds = max(1, $failoverOutcome->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied(OperationDenialCode::LlmAllRoutesExhausted->value, retryAfterSeconds: $retryAfterSeconds);
        }

        return true;
    }

    private function consumeSettledIfFinalized(ExecutionLease $lease, ProviderCall $call, ?ExecutionContext $execution = null): void
    {
        $latest = $this->requests->get($call->authorization->physicalCallId);
        if ($latest->receiptHash !== null && $latest->outcome !== 'unknown') {
            $this->coordinator->consumeSettledOperation($lease, $latest->authorization->physicalCallId, execution: $execution);
        }
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function handleNonSuccessReceipt(
        PinnedLlmContext $llmContext,
        TaskPurpose $purpose,
        AnalysisRunSnapshot $run,
        ExecutionLease $lease,
        ProviderCall $call,
        ?VerifiedReceipt $receipt,
        ?SendClaimResult $claimResult,
        array $headers,
        ?ExecutionContext $execution = null,
    ): never {
        $handledByResolver = false;
        if ($receipt !== null) {
            $handledByResolver = $this->handleFailureAndFailover(
                context: $llmContext,
                purpose: $purpose,
                run: $run,
                lease: $lease,
                call: $call,
                receipt: $receipt,
                headers: $headers,
                execution: $execution,
            );
        }
        if (in_array($call->outcome, ['not_sent', 'known_nonbillable_cache_miss', 'known_retryable_nonbillable'], true)) {
            $control = $this->coordinator->pinKnownRetry(lease: $execution?->lease() ?? $lease, operation: $call->authorization, execution: $execution);
            if ($control !== null) {
                throw new OperationDenied($control);
            }
            if ($claimResult !== null) {
                throw new AnalysisSendDenied($claimResult);
            }

            throw new OperationDenied(OperationDenialCode::ProviderSendNotSent->value, retryAfterSeconds: $receipt?->assessment->retryAfterSeconds);
        }
        if ($receipt?->assessment->outcome === ReceiptOutcome::BilledError) {
            if (! $handledByResolver) {
                AnalysisRoutingLookup::resolver($this->smartResolver)?->handleBilledErrorReceipt($receipt);
            }

            throw new OperationDenied(OperationDenialCode::ProviderErrorReview->value);
        }

        throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
    }
}
