<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderCallOutcome;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\UnknownOutcomeReason;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\Execution\EscalatedPurpose;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubAttemptEvents;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubFailover;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubFailurePolicy;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubPolling;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubReceiptRecovery;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubRecoveryState;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubRetries;
use App\Services\Procurement\Extraction\Provider\Async\AgentHubTerminalReceipts;
use App\Services\Procurement\Process\Diagnostics\AnalysisAttemptJournal;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Str;

final readonly class AgentHubAsyncGeneration
{
    public const int MAX_NONBILLABLE_RETRY_ATTEMPTS = AgentHubFailurePolicy::MAX_NONBILLABLE_RETRY_ATTEMPTS;

    private AgentHubTerminalReceipts $terminalReceipts;

    private AgentHubAttemptEvents $events;

    private AgentHubRecoveryState $state;

    private AgentHubPolling $polling;

    private AgentHubReceiptRecovery $recovery;

    private AgentHubFailover $routing;

    private AgentHubRetries $retries;

    public function __construct(
        private AnalysisProviderConnections $connections,
        private AnalysisCallCoordinator $coordinator,
        private AgeltoAgentHubClient $client,
        private AgentHubNetwork $network,
        private AsyncOperationRepository $operations,
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private FinancialReservationRepository $finance,
        private ReceiptStore $receipts,
        private AgentHubWireCodec $codec,
        ?AnalysisAttemptJournal $journal = null,
        ?PipelineRunStateRepository $runStates = null,
    ) {
        $this->terminalReceipts = new AgentHubTerminalReceipts($receipts);
        $this->events = new AgentHubAttemptEvents($mapping, $codec, $journal);
        $this->state = new AgentHubRecoveryState($runStates);
        $this->polling = new AgentHubPolling(
            $client,
            $network,
            $operations,
            $codec,
            $this->terminalReceipts,
            $this->events,
            $this->state,
        );
        $this->recovery = new AgentHubReceiptRecovery(
            $connections,
            $client,
            $network,
            $operations,
            $codec,
            $this->terminalReceipts,
            $this->events,
            $this->state,
        );
        $this->routing = new AgentHubFailover($coordinator, $mapping, $this->events);
        $this->retries = new AgentHubRetries(
            $coordinator,
            $mapping,
            $requests,
            $codec,
            $this->routing,
            $this->events,
            $this->state,
        );
    }

    public function connection(AnalysisRunSnapshot $run, ?WorkId $workId = null, TaskPurpose|string|null $scope = null): AgeltoAgentHubConnection
    {
        $context = $this->mapping->effectiveContext($run, $workId, $scope);
        $id = $context->options['connection_id'] ?? null;
        if (! is_string($id)) {
            throw new OperationDenied(OperationDenialCode::ProviderConfigurationHold->value);
        }
        $this->connections->for($context);

        return AgeltoAgentHubConnection::configured($id);
    }

    public function requireBudget(AgeltoAgentHubConnection $connection): string
    {
        return $this->finance->currentPeriod($connection->account, 'USD');
    }

    public function uploadedFile(ExecutionContext $execution): ?string
    {
        $link = $this->mapping->active($execution->lease()->workId);

        return $link === null ? null : $this->operations->get($link->physicalCallId)?->nullableString('remote_file_id');
    }

    /** The original upload pinned at submit, never the active link of a later retry. */
    public function documentIdForReceipt(VerifiedReceipt $receipt): ?string
    {
        return $this->operations->get($receipt->call->authorization->physicalCallId)?->nullableString('remote_file_id');
    }

    /** Confirmed reference attachment (`agelto_reference.txt`) pinned to this exact attempt at submit. */
    public function referenceFileIdForReceipt(VerifiedReceipt $receipt): ?string
    {
        return $this->state->referenceFileIdForReceipt($receipt);
    }

    public function resume(AnalysisRunSnapshot $run, ExecutionContext $execution, ContentHash $inputHash, TaskPurpose|string|null $scope = null): ?VerifiedReceipt
    {
        $lease = $execution->lease();
        $this->events->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $link = $this->mapping->active($lease->workId);
        if ($link === null) {
            return null;
        }
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $scope);
        $call = $this->requests->get($link->physicalCallId);
        $purpose = AgentHubAttemptEvents::callPurpose($call);
        $hop = $this->mapping->failoverState($lease->workId, $scope)['hop_count'] ?? 0;
        if ($link->analysisRunId != $run->id || $link->expectedWorkInputHash != $lease->inputHash
            || $call->recipeHash !== $run->recipe->hash->hex || $call->inputHash !== $inputHash->hex || $call->context != $llmContext) {
            $this->events->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $llmContext,
                outcome: AnalysisAttemptOutcome::Blocked->value,
                purpose: $purpose,
                physicalCallId: $link->physicalCallId,
                errorCode: OperationDenialCode::ProviderReceiptIdentityDrift->value,
                errorSummary: 'Provider call identity drift detected during resume',
                finishedAt: gmdate('c'),
                failoverHop: $hop,
                event: AnalysisAttemptEvent::AttemptFailed->value,
            );

            throw new OperationDenied(OperationDenialCode::ProviderReceiptIdentityDrift->value);
        }
        if (! $call->claimed || (ProviderCallOutcome::parse($call->outcome)?->permitsAsyncRetry() === true)) {
            $this->retries->pinKnownRetry($execution, $call, $run, $llmContext, $purpose, $hop);

            return null;
        }
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null) {
            try {
                $receipt = $this->polling->poll($execution, $this->connection($run, $lease->workId, $scope), $call, $run, $purpose, $hop, $scope);
            } catch (OperationDenied $denied) {
                if ($denied->getMessage() === OperationDenialCode::ProviderResultUnknown->value) {
                    $this->coordinator->markAgentHubUnknown($execution->lease(), $call);
                }
                throw $denied;
            }
        }
        $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
        $this->coordinator->acceptAgentHubReceipt(
            $execution->lease(),
            $receipt,
            consumeLinkage: $receipt->assessment->outcome === ReceiptOutcome::BilledError,
            execution: $execution,
        );

        $receiptMeta = $this->events->extractReceiptMeta($call, $receipt);
        if ($receipt->assessment->outcome === ReceiptOutcome::Success) {
            $this->routing->confirmSmartResolverSuccess($llmContext);
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::Completed->value,
                failoverHop: $hop,
                event: AnalysisAttemptEvent::AttemptCompleted->value,
            );

            return $receipt;
        }

        if ($receipt->assessment->outcome === ReceiptOutcome::Unknown) {
            $subReason = str_contains(strtolower($receipt->assessment->policyEvidence), 'result')
                ? UnknownOutcomeReason::ResultUnavailable->value
                : UnknownOutcomeReason::ReceiptUnavailable->value;
            $this->state->recordRecoveryState($call->authorization->physicalCallId, unknownReason: $subReason);
            LogChannel::Process->warning('process.agenthub_unknown_classified', [
                'physical_call_id' => $call->authorization->physicalCallId,
                'unknown_reason' => $subReason,
                'policy_evidence' => $receipt->assessment->policyEvidence,
            ]);
            $this->events->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: AnalysisAttemptOutcome::Unknown->value,
                errorCode: $subReason,
                errorSummary: $receiptMeta['error_summary'] ?? 'Verified AgentHub receipt outcome is unknown ('.$subReason.')',
                failoverHop: $hop,
                event: AnalysisAttemptEvent::AttemptFailed->value,
            );

            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }

        if (in_array($receipt->assessment->outcome, [ReceiptOutcome::BilledError, ReceiptOutcome::NonbillableRetry], true)) {
            $this->retries->handleTerminalFailureReceipt(
                context: $llmContext,
                run: $run,
                execution: $execution,
                receipt: $receipt,
                call: $call,
                linkageAlreadyConsumed: ! $isNonbillableRetry,
                purpose: $purpose,
                hop: $hop,
                retryEvent: AnalysisAttemptEvent::RetryScheduled->value,
                blockedEvent: AnalysisAttemptEvent::AttemptFailed->value,
                scope: $scope,
            );
        }

        throw new OperationDenied(OperationDenialCode::ProviderErrorReview->value);
    }

    public function assertAccountEligible(PinnedLlmContext $context): void
    {
        $this->connections->assertCatalogEligibleForSend($context);
    }

    public function submitWindow(AnalysisRunSnapshot $run, ExecutionContext $execution,
        ProviderOperationPlan $plan, string $origin, TaskPurpose|string $scope,
        ?InlineFileAttachment $pdf, bool $isSlice): never
    {
        // Полная книга или agelto_reference.txt дали бы доступ к чужим позициям.
        // В сообщении уже есть целевой текст, вложить можно только срез для vision.
        $input = $plan->generation ?? throw new OperationDenied(OperationDenialCode::MissingAgentHubGeneration->value);
        $file = null;
        $attachments = [];
        if ($pdf !== null) {
            $hub = $this->connection($run, $execution->lease()->workId, $scope);
            $bytes = base64_decode($pdf->base64Data);
            $file = $this->client->uploadFile($this->network->forExecution($hub, $execution, $run), $pdf->filename, $bytes);
            $attachments[] = [$pdf->filename, strlen($bytes), hash('sha256', $bytes)];
        }
        $wire = $this->codec->compile($plan, $origin, $input->system->content, $input->user, (object) $input->schema->definition,
            fileId: $file, isSlice: $isSlice);
        $this->submit($run, $execution, $wire, $file, $attachments, $scope);
    }

    /** @param list<array{string,int,string}> $attachments */
    public function submit(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        ProviderWireRequest $wire,
        ?string $fileId = null,
        array $attachments = [],
        TaskPurpose|string|null $scope = null,
    ): never {
        $lease = $execution->lease();
        $this->events->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $purpose = $wire->operation->identity->taskPurpose ?? $wire->operation->identity->purpose->value;
        $effectiveScope = $scope ?? ($purpose === EscalatedPurpose::ScreeningSecondOpinion->value || $purpose === EscalatedPurpose::ExtractionSecondOpinion->value ? $purpose : null);
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $effectiveScope);
        $hop = $this->mapping->failoverState($lease->workId, $effectiveScope)['hop_count'] ?? 0;

        try {
            $hub = $this->connection($run, $lease->workId, $effectiveScope);
            $period = $this->requireBudget($hub);
            $this->connections->assertCatalogEligibleForSend($llmContext);
            $hash = $this->codec->requestHash($wire, $attachments);
            $referenceFileIds = self::extractReferenceAttachmentIds($wire);
            $gate = $this->network->gate($hub, $execution, $run, $effectiveScope);
            $operation = $this->coordinator->authorize(
                $lease, $run->id, $wire->operation, $period, $wire,
                function (AuthorizedProviderOperation $authorized) use ($hub, $hash, $fileId, $referenceFileIds, $attachments): void {
                    $waitSeconds = self::asyncWaitSeconds($hub, $fileId !== null || $attachments !== []);
                    $this->operations->create($authorized->physicalCallId, $hub->id, $hash, $fileId, $waitSeconds);
                    if ($referenceFileIds !== []) {
                        $this->state->storeReferences($authorized->physicalCallId, $referenceFileIds);
                    }
                },
                execution: $execution,
            );
        } catch (AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($failure instanceof OperationDenied && $failure->getMessage() === OperationDenialCode::PhysicalAttemptBudgetExhausted->value) {
                $capacityCode = $this->retries->recoverExhaustedCapacityBudget(
                    execution: $execution,
                    logicalKeyHex: $wire->operation->identity->logicalKey,
                    inputHashHex: $wire->operation->identity->inputHash,
                    scope: $effectiveScope,
                );
                if ($capacityCode !== null) {
                    $failure = new OperationDenied($capacityCode, retryAfterSeconds: 5);
                }
            }
            $desc = AnalysisSendPolicy::describeFailure($failure);
            $nowIso = gmdate('c');
            $this->events->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $llmContext,
                outcome: $desc['outcome'],
                purpose: $purpose,
                startedAt: $nowIso,
                finishedAt: $nowIso,
                errorCode: $desc['error_code'],
                errorSummary: $desc['error_summary'],
                failoverHop: $hop,
                event: AnalysisAttemptEvent::AttemptDenied->value,
            );

            throw $failure;
        }

        $startedAt = gmdate('c');
        $this->events->recordContextEvent(
            run: $run,
            execution: $execution,
            llmContext: $llmContext,
            outcome: AnalysisAttemptOutcome::Started->value,
            purpose: $purpose,
            physicalCallId: $operation->physicalCallId,
            startedAt: $startedAt,
            failoverHop: $hop,
            event: AnalysisAttemptEvent::AttemptStarted->value,
        );

        $response = $this->client->submitJob($operation, $wire, $gate);
        if ($response instanceof SendClaimResult) {
            $desc = AnalysisSendPolicy::describeFailure(new AnalysisSendDenied($response));
            $this->events->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $llmContext,
                outcome: $desc['outcome'],
                purpose: $purpose,
                physicalCallId: $operation->physicalCallId,
                startedAt: $startedAt,
                finishedAt: gmdate('c'),
                errorCode: $desc['error_code'],
                errorSummary: $desc['error_summary'],
                failoverHop: $hop,
                event: AnalysisAttemptEvent::SubmitSendDenied->value,
            );
            $call = $this->requests->get($operation->physicalCallId);
            if ($call->outcome === ProviderCallOutcome::NOT_SENT) {
                $this->retries->pinKnownRetry($execution, $call, $run, $llmContext, $purpose, $hop);
            }
            throw new AnalysisSendDenied($response);
        }
        $body = $response->body();
        if ($response->status !== null && $body !== null && AgentHubReceiptPolicy::isSubmitRejection($response->status, $body)) {
            $call = $this->requests->get($operation->physicalCallId);
            $receipt = $this->terminalReceipts->putReceipt($call, $response->status, $body, $response->headers);
            $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
            $this->coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, consumeLinkage: ! $isNonbillableRetry, execution: $execution);
            $this->retries->handleTerminalFailureReceipt(
                context: $llmContext,
                run: $run,
                execution: $execution,
                receipt: $receipt,
                call: $call,
                headers: $response->headers,
                linkageAlreadyConsumed: ! $isNonbillableRetry,
                purpose: $purpose,
                httpStatus: $response->status,
                rawBody: $body,
                hop: $hop,
                retryEvent: AnalysisAttemptEvent::SubmitRejected->value,
                blockedEvent: AnalysisAttemptEvent::SubmitRejected->value,
                scope: $effectiveScope,
            );
        }
        $ack = null;
        $error = $response->failure?->value;
        if ($response->status === 202) {
            try {
                $metadata = CanonicalJson::decodeAssocObject($body ?? '');
                if (isset($metadata['request_sha256']) && $metadata['request_sha256'] !== $hash) {
                    $error = 'ack_request_hash_mismatch';
                } else {
                    $ack = AsyncOperationAck::fromMetadata($metadata);
                }
            } catch (\InvalidArgumentException|\JsonException) {
                $error = 'invalid_ack';
            }
        }
        $this->operations->observe($operation->physicalCallId, $ack, $response->status, $hub->pollInterval, $error);
        $this->events->recordContextEvent(
            run: $run,
            execution: $execution,
            llmContext: $llmContext,
            outcome: $ack !== null ? AnalysisAttemptOutcome::Queued->value : AnalysisAttemptOutcome::WaitingRemoteJob->value,
            purpose: $purpose,
            physicalCallId: $operation->physicalCallId,
            remoteJobId: $ack?->jobId,
            startedAt: $startedAt,
            errorCode: $error,
            errorSummary: $error !== null ? 'Submit observed '.$error.' (http='.($response->status !== null ? (string) $response->status : 'null').')' : null,
            failoverHop: $hop,
            event: AnalysisAttemptEvent::RemoteSubmitted->value,
        );
        $this->polling->deferPending($operation->physicalCallId);
    }

    public function recoverRemoteReceipt(ProviderCall $call, ProviderRow $operation, bool $recoverResult): ?VerifiedReceipt
    {
        return $this->recovery->recoverRemoteReceipt($call, $operation, $recoverResult);
    }

    public function consumeSettledLinkage(ExecutionContext $execution, VerifiedReceipt $receipt): void
    {
        $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
    }

    public function knownFailureReason(VerifiedReceipt $receipt): BlockedReason
    {
        return AgentHubFailurePolicy::knownFailureReason($this->codec, $receipt);
    }

    public static function isSubscriptionCliContext(PinnedLlmContext $context): bool
    {
        return AgentHubFailurePolicy::isSubscriptionCliContext($context);
    }

    public static function isRetryBudgetExhausted(int $attemptedCalls): bool
    {
        return AgentHubFailurePolicy::isRetryBudgetExhausted($attemptedCalls);
    }

    /**
     * Resolves an HTTP probe status & JSON body for SmartTargetResolver::handleProviderFailure(),
     * normalizing proven-$0 subscription CLI timeouts to transient 503 service_unavailable so
     * FailureDispositionHandler applies cooldown and resolves failover instead of ignoring Timeout.
     *
     * @param  array<string, string|list<string>>  $headers
     * @return array{http_status: int, body: string, hub_error_code: ?string}|null
     */
    public static function resolveFailureProbeEnvelope(
        int $receiptStatus,
        string $receiptBody,
        array $headers = [],
        bool $treatTimeoutAsServiceUnavailable = false,
    ): ?array {
        return AgentHubFailurePolicy::resolveFailureProbeEnvelope(
            $receiptStatus,
            $receiptBody,
            $headers,
            $treatTimeoutAsServiceUnavailable,
        );
    }

    /** @return list<string> */
    private static function extractReferenceAttachmentIds(ProviderWireRequest $wire): array
    {
        $decoded = json_decode($wire->body, true);
        $attachments = is_array($decoded) ? ($decoded['attachments'] ?? null) : null;
        if (! is_array($attachments)) {
            return [];
        }

        $ids = [];
        foreach ($attachments as $attachment) {
            if (! is_array($attachment) || ($attachment['role'] ?? null) !== 'reference') {
                continue;
            }
            $id = $attachment['file_id'] ?? null;
            if (is_string($id) && Str::isUuid($id)) {
                $ids[] = strtolower($id);
            }
        }

        return array_values(array_unique($ids));
    }

    private static function asyncWaitSeconds(AgeltoAgentHubConnection $hub, bool $hasAttachments): int
    {
        if ($hub->maxWait < 600) {
            return $hub->maxWait;
        }

        // Account for attachment upload transfer, internal queue scheduling, and poll jitter
        // on top of the configured AgentHub wait timeout.
        $jitterHeadroom = min(60, max(15, $hub->pollInterval * 2));
        $attachmentHeadroom = $hasAttachments ? 30 : 0;

        return $hub->maxWait + $jitterHeadroom + $attachmentHeadroom;
    }
}
