<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\DocumentSpendScope;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\Execution\FailoverScope;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Container\Container;

final readonly class AgentHubFailover
{
    public function __construct(
        private AnalysisCallCoordinator $coordinator,
        private AnalysisRequestRepository $mapping,
        private AgentHubAttemptEvents $events,
    ) {}

    public function confirmSmartResolverSuccess(PinnedLlmContext $context): void
    {
        $container = Container::getInstance();
        if (! $container->bound(SmartTargetResolver::class)) {
            return;
        }
        $account = $this->findCatalogAccount($context);
        if ($account === null) {
            return;
        }

        $container->make(SmartTargetResolver::class)->confirmLaunch($account->label, $context->model);
    }

    /** @param array<string, string|list<string>> $headers */
    public function notifySmartResolverFailure(
        PinnedLlmContext $context,
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        VerifiedReceipt $receipt,
        array $headers = [],
        bool $linkageAlreadyConsumed = false,
        ?string $purpose = null,
        ?int $httpStatus = null,
        ?string $rawBody = null,
        bool $allowFailover = true,
        TaskPurpose|string|null $scope = null,
        ?string $capacityDeferralCode = null,
    ): void {
        $container = Container::getInstance();
        if (! $container->bound(SmartTargetResolver::class)) {
            return;
        }
        $account = $this->findCatalogAccount($context);
        if ($account === null) {
            return;
        }

        $receiptMeta = $this->events->extractReceiptMeta($receipt->call, $receipt, $httpStatus, $rawBody);
        $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
        $treatTimeoutAsServiceUnavailable = $isNonbillableRetry && AgentHubFailurePolicy::isSubscriptionCliContext($context);
        $probe = AgentHubFailurePolicy::resolveFailureProbeEnvelope(
            $receipt->status,
            $receipt->body,
            $headers,
            $treatTimeoutAsServiceUnavailable,
        );
        if ($probe === null) {
            return;
        }

        $status = $probe['http_status'];
        $body = $probe['body'];
        $providerCode = $context->provider;

        $lease = $execution->lease();
        $workId = $lease->workId;
        $provenSafeFailure = $isNonbillableRetry
            || ($receipt->assessment->outcome === ReceiptOutcome::BilledError
                && $receipt->assessment->cost !== null
                && bccomp($receipt->assessment->cost, '0', 8) === 0);

        $priorState = $this->mapping->failoverState($workId, $scope);
        $hopCount = $priorState['hop_count'] ?? 0;
        $excludedIds = array_values(array_unique([...($priorState['excluded_account_ids'] ?? []), $account->id]));
        $maxHops = (new SafeLlmSettings)->routing()['max_failover_hops'];

        $failoverRequest = null;
        if ($allowFailover && $provenSafeFailure && $hopCount < $maxHops) {
            $stored = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
            $preferredMode = $run->inputMode === AnalysisInputMode::AttachedDocumentDialogue
                ? AnalysisInputMode::AttachedDocumentDialogue->value
                : ($stored['preferred_mode'] ?? null);
            $selectionPurpose = match ($scope) {
                TaskPurpose::ColumnMapper, TaskPurpose::ColumnMapper->value => TaskPurpose::ColumnMapper,
                EscalatedPurpose::ScreeningSecondOpinion->value, FailoverScope::ScreeningSecondOpinion->value => TaskPurpose::Screening,
                EscalatedPurpose::ExtractionRepairEscalated->value, FailoverScope::ExtractionRepair->value => TaskPurpose::Repair,
                default => TaskPurpose::Rows,
            };
            $isMapper = $selectionPurpose === TaskPurpose::ColumnMapper;
            $failoverTier = $isMapper && ($stored['tier'] ?? ComplexityTier::Triage) === ComplexityTier::Triage
                ? ComplexityTier::Low
                : ($stored['tier'] ?? ComplexityTier::Any);
            $failoverRequest = new TargetSelectionRequest(
                docType: $stored['doc_type'] ?? ($isMapper ? 'estimate' : 'any'),
                purpose: $selectionPurpose,
                tier: $failoverTier,
                requiresRawPdfVision: $selectionPurpose !== TaskPurpose::Screening && ! $isMapper && ($stored['requires_raw_pdf_vision'] ?? false),
                estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
                pageCount: $isMapper ? 1 : ($stored['page_count'] ?? 1),
                isScanned: $selectionPurpose !== TaskPurpose::Screening && ! $isMapper && ($stored['is_scanned'] ?? false),
                expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? ($isMapper ? 1 : 0),
                preferredMode: match (true) {
                    $selectionPurpose === TaskPurpose::Screening => null,
                    $isMapper => null,
                    default => $preferredMode,
                },
                excludedAccountIds: $excludedIds,
                spendScopeKey: DocumentSpendScope::forVersion($run->documentVersionId)->value,
            );
        }

        $failoverOutcome = $container->make(SmartTargetResolver::class)->handleProviderFailure(
            account: $account,
            providerCode: $providerCode,
            httpStatus: $status,
            body: $body,
            headers: $headers,
            failoverRequest: $failoverRequest,
        );

        if ($isNonbillableRetry && ! $allowFailover) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }

            throw new OperationDenied(OperationDenialCode::PhysicalAttemptBudgetExhausted->value);
        }

        if ($allowFailover && ! $isNonbillableRetry && $provenSafeFailure && $hopCount >= $maxHops) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::Blocked->value,
                errorCode: $receiptMeta['error_code'] ?? 'max_failover_hops_reached',
                errorSummary: $receiptMeta['error_summary'] ?? ('Max failover hops reached ('.$maxHops.')'),
                nextAction: 'Достигнут лимит failover (max_failover_hops='.$maxHops.'); проверить модели/аккаунты (php artisan llm:agenthub:sync) и повторить через process:control',
                failoverHop: $hopCount,
                event: AnalysisAttemptEvent::AttemptFailed->value,
            );

            throw new OperationDenied(OperationDenialCode::MaxFailoverHopsReached->value);
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            $nextContext = AnalysisContextFactory::fromTarget($failoverOutcome);
            if ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $nextContext->provider !== BuiltinProvider::AgentHub->value) {
                return;
            }
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            // При смене аккаунта окно сохраняет контракт rows, даже если цель принимает вложения.
            if ($this->mapping->effectiveInputMode($run, $workId) === AnalysisInputMode::AttachedDocumentDialogue && $nextContext->provider === BuiltinProvider::AgentHub->value
                && ($nextContext->options['input_mode'] ?? null) === AnalysisInputMode::AttachedDocumentDialogue->value
            ) {
                $attachedKeys = ['attached_schema', 'attached_system', 'attached_user', 'rules_hash', 'attached_schema_name', 'attached_wire_format'];
                $carried = array_intersect_key($context->options, array_flip($attachedKeys));
                if (! is_string($carried['attached_schema'] ?? null)
                    || ! is_string($carried['attached_system'] ?? null)
                    || ! is_string($carried['attached_user'] ?? null)
                ) {
                    $carried = array_merge($carried, AttachedEstimateContract::snapshot());
                }
                $nextContext = AnalysisContextFactory::withOptions($nextContext, $carried);
            }
            $this->mapping->persistFailoverState(
                workId: $workId,
                context: $nextContext,
                hopCount: $hopCount + 1,
                excludedAccountIds: $excludedIds,
                purpose: $scope,
            );
            $nextMeta = AgentHubAttemptEvents::extractContextMeta($nextContext);
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::FailoverRetry->value,
                errorCode: $receiptMeta['error_code'] ?? ($status >= 400 ? 'http_'.$status : 'provider_error'),
                errorSummary: $receiptMeta['error_summary'] ?? ('Provider failed with http='.$status.'; switching target'),
                nextAction: 'Failover hop '.($hopCount + 1).': переключение на '.$nextMeta['model']
                    .($nextMeta['effort'] !== null ? ' (effort='.$nextMeta['effort'].')' : '')
                    .' ['.$nextMeta['provider'].']',
                failoverHop: $hopCount,
                event: AnalysisAttemptEvent::FailoverScheduled->value,
            );

            throw new OperationDenied(OperationDenialCode::ProviderFailoverRetry->value, retryAfterSeconds: 1);
        }

        if ($failoverOutcome instanceof AllTargetsExhausted) {
            // The resolver already applied the account cooldown. Its next alternative
            // excludes this account, so it cannot schedule a retry on the same pool.
            if ($capacityDeferralCode === 'capacity_wait') {
                return;
            }
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            if ($isNonbillableRetry) {
                $capacityState = $this->mapping->logicalRequestCapacityState($receipt->call->authorization->logicalRequestId);
                if (($capacityDeferralCode !== null || $capacityState['has_capacity_rejection'])
                    && $capacityState['spent_attempts'] >= $capacityState['max_physical_attempts']) {
                    $this->mapping->advanceCapacityRetryEpoch($workId, $scope);
                }
            }
            $retryAfterSeconds = max(1, $failoverOutcome->nextRetryAt->getTimestamp() - time());
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::Deferred->value,
                errorCode: $receiptMeta['error_code'] ?? 'llm_all_routes_exhausted',
                errorSummary: $receiptMeta['error_summary'] ?? 'All failover routes exhausted; deferring until retry window',
                nextAction: 'Все маршруты в cooldown (retry_after='.$retryAfterSeconds.'s); проверить llm_accounts/llm_execution_targets (php artisan llm:agenthub:sync)',
                failoverHop: $hopCount,
                event: AnalysisAttemptEvent::AttemptFailed->value,
            );

            throw new OperationDenied(OperationDenialCode::LlmAllRoutesExhausted->value, retryAfterSeconds: $retryAfterSeconds);
        }
    }

    private function findCatalogAccount(PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        return app(ProviderCatalogRepository::class)->accountForRequest($context);
    }
}
