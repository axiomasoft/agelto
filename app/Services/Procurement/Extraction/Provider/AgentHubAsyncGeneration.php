<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Ai\Execution\ProviderCatalogRepository;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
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
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

final readonly class AgentHubAsyncGeneration
{
    public const int MAX_NONBILLABLE_RETRY_ATTEMPTS = 3;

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
        private ?AnalysisAttemptJournal $journal = null,
        private ?PipelineRunStateRepository $runStates = null,
    ) {}

    public function connection(AnalysisRunSnapshot $run, ?WorkId $workId = null, TaskPurpose|string|null $scope = null): AgeltoAgentHubConnection
    {
        $context = $this->mapping->effectiveContext($run, $workId, $scope);
        $id = $context->options['connection_id'] ?? null;
        if (! is_string($id)) {
            throw new OperationDenied('provider_configuration_hold');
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
        $raw = $this->runStates()->getCallInteraction($receipt->call->authorization->physicalCallId);
        if ($raw === null) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $ids = is_array($decoded) ? ($decoded['reference_file_ids'] ?? null) : null;
        if (! is_array($ids)) {
            return null;
        }

        foreach ($ids as $id) {
            if (is_string($id) && Str::isUuid($id)) {
                return $id;
            }
        }

        return null;
    }

    public function resume(AnalysisRunSnapshot $run, ExecutionContext $execution, ContentHash $inputHash, TaskPurpose|string|null $scope = null): ?VerifiedReceipt
    {
        $lease = $execution->lease();
        $this->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $link = $this->mapping->active($lease->workId);
        if ($link === null) {
            return null;
        }
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId, $scope);
        $call = $this->requests->get($link->physicalCallId);
        $purpose = self::callPurpose($call);
        $hop = $this->mapping->failoverState($lease->workId, $scope)['hop_count'] ?? 0;
        if ($link->analysisRunId != $run->id || $link->expectedWorkInputHash != $lease->inputHash
            || $call->recipeHash !== $run->recipe->hash->hex || $call->inputHash !== $inputHash->hex || $call->context != $llmContext) {
            $this->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $llmContext,
                outcome: 'blocked',
                purpose: $purpose,
                physicalCallId: $link->physicalCallId,
                errorCode: 'provider_receipt_identity_drift',
                errorSummary: 'Provider call identity drift detected during resume',
                finishedAt: gmdate('c'),
                failoverHop: $hop,
                event: 'attempt_failed',
            );

            throw new OperationDenied('provider_receipt_identity_drift');
        }
        if (! $call->claimed || in_array($call->outcome, ['not_sent', 'known_retryable_nonbillable'], true)) {
            $this->pinKnownRetry($execution, $call, $run, $llmContext, $purpose, $hop);

            return null;
        }
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null) {
            try {
                $receipt = $this->poll($execution, $this->connection($run, $lease->workId, $scope), $call, $run, $purpose, $hop, $scope);
            } catch (OperationDenied $denied) {
                if ($denied->getMessage() === 'provider_result_unknown') {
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

        $receiptMeta = $this->extractReceiptMeta($call, $receipt);
        if ($receipt->assessment->outcome === ReceiptOutcome::Success) {
            $this->confirmSmartResolverSuccess($llmContext);
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'completed',
                failoverHop: $hop,
                event: 'attempt_completed',
            );

            return $receipt;
        }

        if ($receipt->assessment->outcome === ReceiptOutcome::Unknown) {
            $subReason = str_contains(strtolower($receipt->assessment->policyEvidence), 'result')
                ? 'result_unavailable'
                : 'receipt_unavailable';
            $this->recordRecoveryState($call->authorization->physicalCallId, unknownReason: $subReason);
            LogChannel::Process->warning('process.agenthub_unknown_classified', [
                'physical_call_id' => $call->authorization->physicalCallId,
                'unknown_reason' => $subReason,
                'policy_evidence' => $receipt->assessment->policyEvidence,
            ]);
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'unknown',
                errorCode: $subReason,
                errorSummary: $receiptMeta['error_summary'] ?? 'Verified AgentHub receipt outcome is unknown ('.$subReason.')',
                failoverHop: $hop,
                event: 'attempt_failed',
            );

            throw new OperationDenied('provider_result_unknown');
        }

        if (in_array($receipt->assessment->outcome, [ReceiptOutcome::BilledError, ReceiptOutcome::NonbillableRetry], true)) {
            $this->handleTerminalFailureReceipt(
                context: $llmContext,
                run: $run,
                execution: $execution,
                receipt: $receipt,
                call: $call,
                linkageAlreadyConsumed: ! $isNonbillableRetry,
                purpose: $purpose,
                hop: $hop,
                retryEvent: 'retry_scheduled',
                blockedEvent: 'attempt_failed',
                scope: $scope,
            );
        }

        throw new OperationDenied('provider_error_review');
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
        $input = $plan->generation ?? throw new OperationDenied('missing_agenthub_generation');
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
        $this->journal()->clearAttemptFailureFlag($run->id->value, $lease->attemptId->value);
        $purpose = $wire->operation->identity->taskPurpose ?? $wire->operation->identity->purpose->value;
        $effectiveScope = $scope ?? ($purpose === 'screening:second_opinion' || $purpose === 'extraction:second_opinion' ? $purpose : null);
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
                        $this->runStates()->putCallInteraction(
                            $authorized->physicalCallId,
                            CanonicalJson::encode(['reference_file_ids' => $referenceFileIds]),
                            ttlDays: null,
                        );
                    }
                },
                execution: $execution,
            );
        } catch (AnalysisSendDenied|OutboundUnavailable|OperationDenied $failure) {
            if ($failure instanceof OperationDenied && $failure->getMessage() === 'physical_attempt_budget_exhausted') {
                $capacityCode = $this->recoverExhaustedCapacityBudget(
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
            $this->recordContextEvent(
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
                event: 'attempt_denied',
            );

            throw $failure;
        }

        $startedAt = gmdate('c');
        $this->recordContextEvent(
            run: $run,
            execution: $execution,
            llmContext: $llmContext,
            outcome: 'started',
            purpose: $purpose,
            physicalCallId: $operation->physicalCallId,
            startedAt: $startedAt,
            failoverHop: $hop,
            event: 'attempt_started',
        );

        $response = $this->client->submitJob($operation, $wire, $gate);
        if ($response instanceof SendClaimResult) {
            $desc = AnalysisSendPolicy::describeFailure(new AnalysisSendDenied($response));
            $this->recordContextEvent(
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
                event: 'submit_send_denied',
            );
            $call = $this->requests->get($operation->physicalCallId);
            if ($call->outcome === 'not_sent') {
                $this->pinKnownRetry($execution, $call, $run, $llmContext, $purpose, $hop);
            }
            throw new AnalysisSendDenied($response);
        }
        $body = $response->body();
        if ($response->status !== null && $body !== null && AgentHubReceiptPolicy::isSubmitRejection($response->status, $body)) {
            $call = $this->requests->get($operation->physicalCallId);
            $receipt = $this->putReceipt($call, $response->status, $body, $response->headers);
            $receiptMeta = $this->extractReceiptMeta($call, $receipt, $response->status, $body);
            $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
            $this->coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, consumeLinkage: ! $isNonbillableRetry, execution: $execution);
            $this->handleTerminalFailureReceipt(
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
                retryEvent: 'submit_rejected',
                blockedEvent: 'submit_rejected',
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
        $this->recordContextEvent(
            run: $run,
            execution: $execution,
            llmContext: $llmContext,
            outcome: $ack !== null ? 'queued' : 'waiting_remote_job',
            purpose: $purpose,
            physicalCallId: $operation->physicalCallId,
            remoteJobId: $ack?->jobId,
            startedAt: $startedAt,
            errorCode: $error,
            errorSummary: $error !== null ? 'Submit observed '.$error.' (http='.($response->status !== null ? (string) $response->status : 'null').')' : null,
            failoverHop: $hop,
            event: 'remote_submitted',
        );
        $this->defer($this->operation($operation->physicalCallId));
    }

    private function poll(
        ExecutionContext $execution,
        AgeltoAgentHubConnection $hub,
        ProviderCall $call,
        AnalysisRunSnapshot $run,
        ?string $purpose = null,
        int $hop = 0,
        TaskPurpose|string|null $scope = null,
    ): VerifiedReceipt {
        $physical = $call->authorization->physicalCallId;
        $operation = $this->operation($physical);
        $knownJob = $operation->nullableString('remote_job_id');
        if ($operation->string('connection_id') !== $hub->id || $operation->string('idempotency_key') !== $physical) {
            $this->recordRecoveryState($physical, unknownReason: 'identity_mismatch');
            LogChannel::Process->warning('process.agenthub_unknown_classified', [
                'physical_call_id' => $physical,
                'unknown_reason' => 'identity_mismatch',
                'remote_job_id' => $knownJob,
            ]);
            $this->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $call->context,
                outcome: 'unknown',
                purpose: $purpose,
                physicalCallId: $physical,
                remoteJobId: $knownJob,
                finishedAt: gmdate('c'),
                errorCode: 'identity_mismatch',
                errorSummary: 'Async operation identity mismatch during poll',
                failoverHop: $hop,
            );

            throw new OperationDenied('provider_result_unknown');
        }
        if (! $this->operations->canRecoverInWork($operation)) {
            $lastError = $operation->nullableString('last_error_code');
            $subReason = self::classifyUnknownSubReason($operation);
            $this->recordRecoveryState($physical, unknownReason: $subReason);
            LogChannel::Process->warning('process.agenthub_unknown_classified', [
                'physical_call_id' => $physical,
                'unknown_reason' => $subReason,
                'remote_job_id' => $knownJob,
                'last_error_code' => $lastError,
                'poll_attempts' => $operation->int('poll_attempts'),
            ]);
            $this->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $call->context,
                outcome: 'unknown',
                purpose: $purpose,
                physicalCallId: $physical,
                remoteJobId: $knownJob,
                finishedAt: gmdate('c'),
                errorCode: $subReason,
                errorSummary: 'AgentHub wait timeout exceeded ('.$subReason.')'.($lastError !== null ? '; last_error_code='.$lastError : ''),
                failoverHop: $hop,
            );

            throw new OperationDenied('provider_result_unknown');
        }
        if ($operation->bool('waiting')) {
            $this->defer($operation);
        }
        $job = $knownJob;
        $status = AsyncOperationStatus::from($operation->string('remote_status'));
        $receiptSaved = $operation->nullableString('terminal_receipt_body') !== null;
        try {
            $exchange = $this->network->forExecution($hub, $execution, $run, $scope);
            if ($job !== null && $status->isTerminal()) {
                return $this->terminal($exchange, $hub, $call, $operation, $job, $status, $receiptSaved, $execution, $run, $purpose, $hop);
            }
            $response = $job === null
                ? $this->client->lookupByIdempotencyKey($exchange, $physical)
                : $this->client->getJob($exchange, $job);
            if ($job === null && $response->status() === 404) {
                // Hub can still be copying attachments before creating the idempotency record;
                // canRecoverInWork() above enforces the DB-clock recovery deadline.
                $this->reschedule($operation, $hub, 404, 'registration_pending');
            }
            if ($response->status() !== 200) {
                $this->reschedule($operation, $hub, $response->status(), 'metadata_unavailable', execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
            $metadata = CanonicalJson::decodeAssocObject($response->body());
            $ack = AsyncOperationAck::fromMetadata($metadata);
            if (($job !== null && $job !== $ack->jobId) || ($metadata['request_sha256'] ?? null) !== $operation->string('request_hash')) {
                $this->recordRecoveryState($physical, unknownReason: 'identity_mismatch');
                LogChannel::Process->warning('process.agenthub_unknown_classified', [
                    'physical_call_id' => $physical,
                    'unknown_reason' => 'identity_mismatch',
                    'remote_job_id' => $job ?? $ack->jobId,
                ]);
                $this->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: 'unknown',
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $job ?? $ack->jobId,
                    finishedAt: gmdate('c'),
                    errorCode: 'identity_mismatch',
                    errorSummary: 'Remote job metadata mismatch on poll',
                    failoverHop: $hop,
                );

                throw new OperationDenied('provider_result_unknown');
            }
            if ($job === null) {
                $this->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: 'queued',
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $ack->jobId,
                    failoverHop: $hop,
                    event: 'remote_job_discovered',
                );
            }
            $this->reschedule($operation, $hub, 200, ack: $ack);
        } catch (OutboundUnavailable $unavailable) {
            if ($unavailable->outcome instanceof TransportBlocked) {
                $desc = AnalysisSendPolicy::describeFailure($unavailable);
                $this->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: $desc['outcome'],
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $job,
                    finishedAt: gmdate('c'),
                    errorCode: $desc['error_code'],
                    errorSummary: $desc['error_summary'],
                    failoverHop: $hop,
                    event: 'transport_blocked',
                );

                throw $unavailable;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable', execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
        } catch (\InvalidArgumentException|\JsonException) {
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable', execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable', execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
        }
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    private function terminal(
        \Closure $exchange,
        AgeltoAgentHubConnection $hub,
        ProviderCall $call,
        ProviderRow $operation,
        string $job,
        AsyncOperationStatus $status,
        bool &$receiptSaved,
        ExecutionContext $execution,
        AnalysisRunSnapshot $run,
        ?string $purpose = null,
        int $hop = 0,
    ): VerifiedReceipt {
        $physical = $call->authorization->physicalCallId;
        $raw = $operation->nullableString('terminal_receipt_body');
        if ($raw === null) {
            $response = $this->client->getReceipt($exchange, $job);
            if (! $this->isReceiptResponse($response)) {
                $this->reschedule($operation, $hub, $response->status(), 'terminal_receipt_unavailable', execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
            $raw = $response->body();
        }
        $receipt = CanonicalJson::decodeAssocObject($raw);
        try {
            $this->assertTerminalIdentity($call, $operation, $receipt, $job, $status);
        } catch (OperationDenied $denied) {
            $this->recordRecoveryState($physical, unknownReason: 'identity_mismatch');
            LogChannel::Process->warning('process.agenthub_unknown_classified', [
                'physical_call_id' => $physical,
                'unknown_reason' => 'identity_mismatch',
                'remote_job_id' => $job,
            ]);
            $this->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $call->context,
                outcome: 'unknown',
                purpose: $purpose,
                physicalCallId: $physical,
                remoteJobId: $job,
                finishedAt: gmdate('c'),
                errorCode: 'identity_mismatch',
                errorSummary: 'Terminal receipt identity verification failed',
                failoverHop: $hop,
            );

            throw $denied;
        }
        if (! $receiptSaved) {
            $this->operations->rememberTerminalReceipt($physical, $raw);
            $receiptSaved = true;
        }
        $result = null;
        $resultRetriesExpired = $operation->bool('evidence_expired') && $operation->nullableString('last_error_code') === 'result_unavailable';
        if ($status === AsyncOperationStatus::Completed) {
            if ($resultRetriesExpired) {
                $this->recordRecoveryState($physical, unknownReason: 'result_unavailable');
                LogChannel::Process->warning('process.agenthub_unknown_classified', [
                    'physical_call_id' => $physical,
                    'unknown_reason' => 'result_unavailable',
                    'remote_job_id' => $job,
                ]);
                $this->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: 'unknown',
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $job,
                    finishedAt: gmdate('c'),
                    errorCode: 'result_unavailable',
                    errorSummary: 'AgentHub result fetch retries expired (evidence_expired)',
                    failoverHop: $hop,
                );

                throw new OperationDenied('provider_result_unknown');
            }
            $output = $this->client->getResult($exchange, $job);
            if ($output->status() === 410) {
                $result = null;
            } elseif ($output->status() === 200) {
                $expectedSha = is_string($receipt['result_sha256'] ?? null) ? $receipt['result_sha256'] : null;
                $result = $expectedSha !== null
                    ? $this->codec->verifiedResult($output->body(), $job, $expectedSha)
                    : null;
                if ($result === null) {
                    $this->reschedule($operation, $hub, 200, 'result_unavailable', exponentialBackoff: true, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
                }
            } else {
                $this->reschedule($operation, $hub, $output->status(), 'result_unavailable', exponentialBackoff: true, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
        }

        return $this->putReceipt($call, 200, $this->terminalBody($call, $raw, $result));
    }

    public function recoverRemoteReceipt(ProviderCall $call, ProviderRow $operation, bool $recoverResult): ?VerifiedReceipt
    {
        $physical = $call->authorization->physicalCallId;
        $connectionId = $call->context->options['connection_id'] ?? null;
        if ($operation->bool('waiting') || ! is_string($connectionId) || $connectionId !== $operation->string('connection_id')
            || $physical !== $operation->string('idempotency_key')) {
            return null;
        }
        try {
            $hub = AgeltoAgentHubConnection::configured($connectionId);
            $this->connections->for($call->context);
            $job = $operation->nullableString('remote_job_id');
            $raw = $operation->nullableString('terminal_receipt_body');
            if ($operation->bool('recovery_expired')) {
                if ($operation->nullableString('last_error_code') !== 'recovery_ttl_expired') {
                    LogChannel::Process->warning('process.agenthub_recovery_ttl_expired', [
                        'physical_call_id' => $physical,
                        'connection_id' => $connectionId,
                        'remote_job_id' => $job,
                        'poll_attempts' => $operation->int('poll_attempts'),
                    ]);
                    $this->recordRecoveryTtlExpired($call, $physical, $job);
                }
                $this->operations->markRecoveryTtlExpired($physical);

                return null;
            }
            if ($raw === null) {
                $backoffDelay = $this->nextRecoveryBackoffDelay($physical);
                if (! $this->operations->scheduleFinancialPoll($physical, $backoffDelay)) {
                    return null;
                }
                $this->recordRecoveryState($physical, incrementAttempts: true);
                $exchange = $this->network->forFinancialRecovery($hub, $physical, $job);
                if ($job === null) {
                    $response = $this->client->lookupByIdempotencyKey($exchange, $physical);
                    if ($response->status() === 404) {
                        $this->operations->recordRegistrationPending($physical);
                    }
                    if ($response->status() === 200) {
                        $metadata = CanonicalJson::decodeAssocObject($response->body());
                        if (($metadata['request_sha256'] ?? null) === $operation->string('request_hash')) {
                            $this->operations->observe($physical, AsyncOperationAck::fromMetadata($metadata), 200, $hub->pollInterval);
                        }
                    }

                    return null;
                }
                $response = $this->client->getReceipt($exchange, $job);
                if (! $this->isReceiptResponse($response)) {
                    return null;
                }
                $raw = $response->body();
            }
            $receipt = CanonicalJson::decodeAssocObject($raw);
            $status = AsyncOperationStatus::fromHub($receipt['status'] ?? null);
            $observedStatus = AsyncOperationStatus::from($operation->string('remote_status'));
            if ($job === null || $status === null || ! $status->isTerminal()
                || ($observedStatus->isTerminal() && $observedStatus !== $status)) {
                return null;
            }
            $this->assertTerminalIdentity($call, $operation, $receipt, $job, $status);
            $receivedNow = $operation->nullableString('terminal_receipt_body') === null;
            if ($receivedNow) {
                $this->operations->observe($physical, new AsyncOperationAck($job, $status), 200, $hub->pollInterval);
            }
            $result = null;
            if ($recoverResult && $status === AsyncOperationStatus::Completed) {
                // Keep receipt evidence across scans so each recovery attempt performs one read.
                if ($receivedNow) {
                    $this->operations->rememberTerminalReceipt($physical, $raw);

                    return null;
                }
                $resultBackoff = $this->nextRecoveryBackoffDelay($physical);
                if (! $this->operations->scheduleFinancialPoll($physical, $resultBackoff)) {
                    return null;
                }
                $this->recordRecoveryState($physical, incrementAttempts: true);
                $exchange = $this->network->forFinancialRecovery($hub, $physical, $job, result: true);
                $output = $this->client->getResult($exchange, $job);
                if ($output->status() === 410) {
                    $result = null;
                } elseif ($output->status() === 200) {
                    $expectedSha = is_string($receipt['result_sha256'] ?? null) ? $receipt['result_sha256'] : null;
                    $result = $expectedSha !== null
                        ? $this->codec->verifiedResult($output->body(), $job, $expectedSha)
                        : null;
                    if ($result === null) {
                        return null;
                    }
                } else {
                    return null;
                }
            }

            $verified = $this->putReceipt($call, 200, $this->terminalBody($call, $raw, $result));
            $this->recordRecoveredReceipt($call, $verified);

            return $verified;
        } catch (\InvalidArgumentException|\JsonException|OperationDenied|OutboundUnavailable $failure) {
            LogChannel::Process->warning('process.agenthub_financial_recovery_skipped', [
                'physical_call_id' => $physical,
                'connection_id' => $connectionId,
                'exception' => $failure::class,
                'reason' => $failure->getMessage(),
            ]);

            return null;
        }
    }

    private function isReceiptResponse(Response $response): bool
    {
        return $response->status() === 200 && strlen($response->body()) <= 1_048_576;
    }

    /** @param array<string,mixed> $receipt */
    private function assertTerminalIdentity(ProviderCall $call, ProviderRow $operation, array $receipt, string $job, AsyncOperationStatus $status): void
    {
        $options = $call->context->options;
        $undispatched = in_array($status, [AsyncOperationStatus::Failed, AsyncOperationStatus::Cancelled], true) && ($receipt['attempts'] ?? null) === []
            && ($receipt['actual_account_id'] ?? null) === null && ($receipt['provider'] ?? null) === null;
        if (($receipt['schema_version'] ?? null) !== '1.0' || ($receipt['job_id'] ?? null) !== $job
            || ($receipt['idempotency_key'] ?? null) !== $operation->string('idempotency_key')
            || ($receipt['request_sha256'] ?? null) !== $operation->string('request_hash')
            || ($receipt['status'] ?? null) !== strtoupper($status->value)
            || (! $undispatched && (($receipt['actual_account_id'] ?? null) !== ($options['remote_account_id'] ?? null)
                || ($receipt['provider'] ?? null) !== ($options['remote_provider'] ?? null)))
            || ($receipt['billing_mode'] ?? null) !== ($options['billing_mode'] ?? null)
            || ($receipt['requested_model'] ?? null) !== $call->context->model
            || self::normalizedEffort($receipt['requested_effort'] ?? null) !== self::normalizedEffort($call->context->thinking['effort'] ?? null)
            || ($receipt['failover_policy'] ?? 'none') !== 'none') {
            throw new OperationDenied('provider_result_unknown');
        }
    }

    private static function normalizedEffort(mixed $effort): ?string
    {
        if (! is_string($effort)) {
            return null;
        }
        $trimmed = strtolower(trim($effort));

        return $trimmed === '' ? null : $trimmed;
    }

    /** @param array<string, string|list<string>> $headers */
    private function putReceipt(ProviderCall $call, int $status, string $body, array $headers = []): VerifiedReceipt
    {
        try {
            return $this->receipts->put($call, $status, $body, $headers);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'immutable_receipt_conflict') {
                throw $denied;
            }

            // Cancellation and a finishing worker can capture the exact call concurrently.
            return $this->receipts->inspect($call) ?? throw $denied;
        }
    }

    private function terminalBody(ProviderCall $call, string $raw, ?string $result): string
    {
        $failoverPolicy = $call->context->options['failover_policy']
            ?? throw new \LogicException('Missing failover_policy in pinned context options.');

        return CanonicalJson::encode([
            'receipt' => $raw, 'result' => $result, 'failover_policy' => $failoverPolicy,
        ]);
    }

    public function consumeSettledLinkage(ExecutionContext $execution, VerifiedReceipt $receipt): void
    {
        $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
    }

    public function knownFailureReason(VerifiedReceipt $receipt): BlockedReason
    {
        $hubCode = AgentHubReceiptPolicy::extractHubErrorCode($receipt->body);
        if ($hubCode !== null && strtolower(trim($hubCode)) === 'ingest_invalid_input') {
            return BlockedReason::DocumentQuality;
        }
        if ($receipt->status !== 200) {
            return BlockedReason::InvalidRecipeConfiguration;
        }
        $remote = $this->codec->remoteReceipt($receipt);

        return in_array($remote['status'] ?? null, ['COMPLETED', 'VALIDATION_FAILED'], true)
            ? BlockedReason::AiResponseInvalid : BlockedReason::PolicyReview;
    }

    public static function isSubscriptionCliContext(PinnedLlmContext $context): bool
    {
        $billingMode = $context->billingMode ?? ($context->options['billing_mode'] ?? null);
        $executionVia = $context->options['execution_via'] ?? null;

        return $billingMode === 'subscription_quota' || $executionVia === 'agenthub_cli';
    }

    public static function isRetryBudgetExhausted(int $attemptedCalls): bool
    {
        return $attemptedCalls >= self::MAX_NONBILLABLE_RETRY_ATTEMPTS;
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
        $status = $receiptStatus;
        $body = $receiptBody;
        $resolvedCode = AgentHubReceiptPolicy::extractHubErrorCode($receiptBody);

        if ($receiptStatus === 200) {
            try {
                $envelope = CanonicalJson::decodeAssocObject($receiptBody);
                $rawRemote = $envelope['receipt'] ?? null;
                if (! is_string($rawRemote)) {
                    return null;
                }
                $remote = CanonicalJson::decodeAssocObject($rawRemote);
                $attempts = is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [];
                $lastKey = array_key_last($attempts);
                $lastAttempt = $lastKey !== null ? ($attempts[$lastKey] ?? null) : null;

                $resolvedCode = self::extractTerminalErrorCode($remote, $attempts);
                $rawAttemptError = is_array($lastAttempt) && is_string($lastAttempt['error'] ?? null)
                    ? $lastAttempt['error']
                    : null;

                if (is_array($lastAttempt) && is_int($lastAttempt['http_status'] ?? null)) {
                    $status = $lastAttempt['http_status'];
                } elseif ($resolvedCode !== null) {
                    $status = self::httpStatusForHubErrorCode($resolvedCode);
                } else {
                    return null;
                }

                if ($resolvedCode !== null) {
                    $payload = [
                        'error_code' => $resolvedCode,
                        'status' => is_string($remote['status'] ?? null) ? $remote['status'] : 'FAILED',
                        'attempts' => $attempts,
                    ];
                    if ($rawAttemptError !== null && $rawAttemptError !== '') {
                        $payload['error'] = $rawAttemptError;
                    }
                    $body = CanonicalJson::encode($payload);
                } elseif ($rawAttemptError !== null) {
                    $body = $rawAttemptError;
                }
            } catch (\Throwable) {
                return null;
            }
        }

        if ($treatTimeoutAsServiceUnavailable) {
            $classification = (new AgentHubReceiptPolicy)->classifyHttpError($status, $body, $headers);
            if ($classification->kind === ProviderErrorKind::Timeout) {
                $status = 503;
                $body = CanonicalJson::encode([
                    'error_code' => 'service_unavailable',
                    'original_error_code' => $resolvedCode ?? 'timeout',
                ]);
            }
        }

        return [
            'http_status' => $status,
            'body' => $body,
            'hub_error_code' => $resolvedCode,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $remote
     * @param  array<array-key, mixed>  $attempts
     */
    private static function extractTerminalErrorCode(array $remote, array $attempts): ?string
    {
        foreach (array_reverse($attempts) as $attempt) {
            if (is_array($attempt) && is_string($attempt['error_code'] ?? null) && trim($attempt['error_code']) !== '') {
                return trim($attempt['error_code']);
            }
        }

        $remoteErrorCode = is_string($remote['error_code'] ?? null) ? trim($remote['error_code']) : null;

        return ($remoteErrorCode !== null && $remoteErrorCode !== '') ? $remoteErrorCode : null;
    }

    private function pinKnownRetry(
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
                $this->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $llmContext,
                    outcome: 'blocked',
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

    private function operation(string $physical): ProviderRow
    {
        return $this->operations->get($physical) ?? throw new OperationDenied('provider_result_unknown');
    }

    private function reschedule(
        ProviderRow $operation,
        AgeltoAgentHubConnection $hub,
        ?int $http,
        ?string $error = null,
        ?AsyncOperationAck $ack = null,
        bool $exponentialBackoff = false,
        ?ExecutionContext $execution = null,
        ?AnalysisRunSnapshot $run = null,
        ?ProviderCall $call = null,
        ?string $purpose = null,
        int $hop = 0,
    ): never {
        if ($error !== null && $error !== 'registration_pending' && $execution !== null && $run !== null && $call !== null) {
            $this->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $call->context,
                outcome: 'waiting_remote_job',
                purpose: $purpose,
                physicalCallId: $operation->string('physical_call_id'),
                remoteJobId: $ack->jobId ?? $operation->nullableString('remote_job_id'),
                errorCode: $error,
                errorSummary: 'Poll rescheduled (http='.($http !== null ? (string) $http : 'null').', error='.$error.')',
                failoverHop: $hop,
                event: 'poll_deferred',
            );
        }
        $physical = $operation->string('physical_call_id');
        $attempts = max(0, $operation->int('poll_attempts'));
        $baseDelay = $exponentialBackoff
            ? min(3600, max(1, $hub->pollInterval) * (1 << min(6, $attempts)))
            : $hub->pollInterval * min(3, $attempts + 1);
        $maxDelay = $exponentialBackoff ? 3600 : max(60, $hub->pollInterval * 3);
        $delay = $this->jitteredDelay($baseDelay, $maxDelay);
        $this->operations->observe($physical, $ack, $http, $delay, $error);
        $this->defer($this->operation($physical));
    }

    private function jitteredDelay(int $baseSeconds, int $maxSeconds = 3600): int
    {
        $clamped = max(1, min($maxSeconds, $baseSeconds));
        $spread = (int) floor($clamped * 0.2);
        if ($spread < 1) {
            return $clamped;
        }

        return max(1, min($maxSeconds, random_int($clamped - $spread, $clamped + $spread)));
    }

    private function defer(ProviderRow $operation): never
    {
        throw new AgentHubPending(new StageDeferred(DeferralReason::WaitingRemoteJob,
            new RetryAt(new \DateTimeImmutable($operation->string('next_poll_at')))));
    }

    private function confirmSmartResolverSuccess(PinnedLlmContext $context): void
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
    private function handleTerminalFailureReceipt(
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
        $receiptMeta = $this->extractReceiptMeta($call, $receipt, $httpStatus, $rawBody);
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
            $attemptsExhausted = self::isRetryBudgetExhausted($attempts);
        }

        $this->notifySmartResolverFailure(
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
                $this->recordReceiptEvent(
                    runId: $run->id->value,
                    workId: $lease->workId->value->value,
                    attemptId: $lease->attemptId->value,
                    stage: $lease->stage->value,
                    purpose: $purpose,
                    physicalCallId: $call->authorization->physicalCallId,
                    meta: $receiptMeta,
                    outcome: 'blocked',
                    errorCode: $receiptMeta['error_code'] ?? 'physical_attempt_budget_exhausted',
                    errorSummary: $receiptMeta['error_summary'] ?? 'AgentHub nonbillable retry budget exhausted',
                    failoverHop: $hop,
                    event: $blockedEvent,
                );

                throw new OperationDenied('physical_attempt_budget_exhausted');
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
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'deferred',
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
                $retryAfter = max($retryAfter ?? 0, $this->jitteredDelay(15));
            }

            throw new OperationDenied($denialCode, retryAfterSeconds: $retryAfter);
        }

        $reason = $this->knownFailureReason($receipt)->value;
        $this->recordReceiptEvent(
            runId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $call->authorization->physicalCallId,
            meta: $receiptMeta,
            outcome: 'blocked',
            errorCode: $receiptMeta['error_code'] ?? $reason,
            errorSummary: $receiptMeta['error_summary'] ?? ($httpStatus !== null
                ? 'AgentHub submit rejected (http='.$httpStatus.')'
                : 'AgentHub terminal failure ('.$reason.')'),
            failoverHop: $hop,
            event: $blockedEvent,
        );

        throw new OperationDenied($reason);
    }

    /** @param array<string, string|list<string>> $headers */
    private function notifySmartResolverFailure(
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

        $receiptMeta = $this->extractReceiptMeta($receipt->call, $receipt, $httpStatus, $rawBody);
        $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
        $treatTimeoutAsServiceUnavailable = $isNonbillableRetry && self::isSubscriptionCliContext($context);
        $probe = self::resolveFailureProbeEnvelope(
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
                'screening:second_opinion', 'screening_second_opinion' => TaskPurpose::Screening,
                'extraction:repair_escalated', 'extraction_repair' => TaskPurpose::Repair,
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
                spendScopeKey: 'doc_ver:'.$run->documentVersionId,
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

            throw new OperationDenied('physical_attempt_budget_exhausted');
        }

        if ($allowFailover && ! $isNonbillableRetry && $provenSafeFailure && $hopCount >= $maxHops) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'blocked',
                errorCode: $receiptMeta['error_code'] ?? 'max_failover_hops_reached',
                errorSummary: $receiptMeta['error_summary'] ?? ('Max failover hops reached ('.$maxHops.')'),
                nextAction: 'Достигнут лимит failover (max_failover_hops='.$maxHops.'); проверить модели/аккаунты (php artisan llm:agenthub:sync) и повторить через process:control',
                failoverHop: $hopCount,
                event: 'attempt_failed',
            );

            throw new OperationDenied('max_failover_hops_reached');
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            $nextContext = AnalysisContextFactory::fromTarget($failoverOutcome);
            if ($run->inputMode === AnalysisInputMode::AttachedDocumentDialogue && $nextContext->provider !== 'agenthub') {
                return;
            }
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            // При смене аккаунта окно сохраняет контракт rows, даже если цель принимает вложения.
            if ($this->mapping->effectiveInputMode($run, $workId) === AnalysisInputMode::AttachedDocumentDialogue && $nextContext->provider === 'agenthub'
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
            $nextMeta = self::extractContextMeta($nextContext);
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'failover_retry',
                errorCode: $receiptMeta['error_code'] ?? ($status >= 400 ? 'http_'.$status : 'provider_error'),
                errorSummary: $receiptMeta['error_summary'] ?? ('Provider failed with http='.$status.'; switching target'),
                nextAction: 'Failover hop '.($hopCount + 1).': переключение на '.$nextMeta['model']
                    .($nextMeta['effort'] !== null ? ' (effort='.$nextMeta['effort'].')' : '')
                    .' ['.$nextMeta['provider'].']',
                failoverHop: $hopCount,
                event: 'failover_scheduled',
            );

            throw new OperationDenied('provider_failover_retry', retryAfterSeconds: 1);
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
            $this->recordReceiptEvent(
                runId: $run->id->value,
                workId: $lease->workId->value->value,
                attemptId: $lease->attemptId->value,
                stage: $lease->stage->value,
                purpose: $purpose,
                physicalCallId: $receipt->call->authorization->physicalCallId,
                meta: $receiptMeta,
                outcome: 'deferred',
                errorCode: $receiptMeta['error_code'] ?? 'llm_all_routes_exhausted',
                errorSummary: $receiptMeta['error_summary'] ?? 'All failover routes exhausted; deferring until retry window',
                nextAction: 'Все маршруты в cooldown (retry_after='.$retryAfterSeconds.'s); проверить llm_accounts/llm_execution_targets (php artisan llm:agenthub:sync)',
                failoverHop: $hopCount,
                event: 'attempt_failed',
            );

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
        }
    }

    private function recoverExhaustedCapacityBudget(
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
        if (self::isRetryBudgetExhausted($nonCapacityAttempts)) {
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

    private function findCatalogAccount(PinnedLlmContext $context): ?LlmAccount
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return null;
        }

        return app(ProviderCatalogRepository::class)->accountForRequest($context);
    }

    private static function httpStatusForHubErrorCode(string $errorCode): int
    {
        return match (strtolower(trim($errorCode))) {
            'quota_budget_exceeded', 'billing_hard_limit_reached', 'payment_required', 'credit_balance_exhausted', 'insufficient_quota' => 402,
            'auth_required', 'invalid_token', 'unauthorized', 'invalid_api_key' => 401,
            'policy_denied' => 403,
            'quota_exhausted', 'rate_limit', 'rate_limit_exceeded', 'too_many_requests', 'concurrent_job_limit' => 429,
            'timeout', 'gateway_timeout', 'print_timeout' => 504,
            'pool_busy', 'route_unavailable', 'no_eligible_route', 'node_unavailable',
            'provider_error', 'service_unavailable', 'upstream_error', 'upstream_unavailable' => 503,
            'validation_failed', 'invalid_request', 'ingest_invalid_input' => 422,
            default => 502,
        };
    }

    private function journal(): AnalysisAttemptJournal
    {
        if ($this->journal !== null) {
            return $this->journal;
        }

        $container = Container::getInstance();

        return $container->bound(AnalysisAttemptJournal::class) || class_exists(AnalysisAttemptJournal::class)
            ? $container->make(AnalysisAttemptJournal::class)
            : new AnalysisAttemptJournal;
    }

    /** @return array{model: string, effort: ?string, provider: string} */
    private static function extractContextMeta(PinnedLlmContext $context): array
    {
        $effort = is_string($context->thinking['effort'] ?? null) && trim($context->thinking['effort']) !== ''
            ? trim($context->thinking['effort'])
            : null;
        $remoteProvider = is_string($context->options['remote_provider'] ?? null) && trim($context->options['remote_provider']) !== ''
            ? trim($context->options['remote_provider'])
            : null;
        $provider = $remoteProvider !== null && $remoteProvider !== $context->provider
            ? $context->provider.'/'.$remoteProvider
            : $context->provider;

        return [
            'model' => $context->model,
            'effort' => $effort,
            'provider' => $provider,
        ];
    }

    /**
     * @return array{
     *   remote_job_id: ?string,
     *   model: string,
     *   effort: ?string,
     *   provider: string,
     *   started_at: ?string,
     *   finished_at: string,
     *   error_code: ?string,
     *   error_summary: ?string,
     * }
     */
    private function extractReceiptMeta(ProviderCall $call, VerifiedReceipt $receipt, ?int $httpStatus = null, ?string $rawBody = null): array
    {
        $contextMeta = self::extractContextMeta($call->context);
        $jobId = null;
        $model = $contextMeta['model'];
        $effort = $contextMeta['effort'];
        $provider = $contextMeta['provider'];
        $startedAt = null;
        $finishedAt = gmdate('c');
        $errorCode = null;
        $errorSummary = null;

        try {
            $remote = $this->codec->remoteReceipt($receipt);
            if (is_string($remote['job_id'] ?? null) && $remote['job_id'] !== '') {
                $jobId = $remote['job_id'];
            }
            if (is_string($remote['reported_model'] ?? null) && trim($remote['reported_model']) !== '') {
                $model = trim($remote['reported_model']);
            } elseif (is_string($remote['requested_model'] ?? null) && trim($remote['requested_model']) !== '') {
                $model = trim($remote['requested_model']);
            }
            if (is_string($remote['requested_effort'] ?? null) && trim($remote['requested_effort']) !== '') {
                $effort = trim($remote['requested_effort']);
            }
            if (is_string($remote['provider'] ?? null) && trim($remote['provider']) !== '') {
                $remoteProv = trim($remote['provider']);
                $provider = $remoteProv !== $call->context->provider ? $call->context->provider.'/'.$remoteProv : $call->context->provider;
            }
            if (is_string($remote['created_at'] ?? null) && trim($remote['created_at']) !== '') {
                $startedAt = trim($remote['created_at']);
            }
            if (is_string($remote['finished_at'] ?? null) && trim($remote['finished_at']) !== '') {
                $finishedAt = trim($remote['finished_at']);
            }

            $attempts = is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [];
            $lastKey = array_key_last($attempts);
            $lastAttempt = $lastKey !== null ? ($attempts[$lastKey] ?? null) : null;

            $attemptCode = is_array($lastAttempt) && is_string($lastAttempt['error_code'] ?? null) && trim($lastAttempt['error_code']) !== ''
                ? trim($lastAttempt['error_code'])
                : null;
            $remoteCode = is_string($remote['error_code'] ?? null) && trim($remote['error_code']) !== ''
                ? trim($remote['error_code'])
                : null;
            $errorCode = $attemptCode ?? $remoteCode;

            $attemptMsg = is_array($lastAttempt) && is_string($lastAttempt['error'] ?? null) && trim($lastAttempt['error']) !== ''
                ? trim($lastAttempt['error'])
                : null;
            $remoteMsg = is_string($remote['error'] ?? null) && trim($remote['error']) !== ''
                ? trim($remote['error'])
                : null;
            $errorSummary = $attemptMsg ?? $remoteMsg;

            if ($errorSummary === null && $errorCode !== null) {
                $statusText = is_string($remote['status'] ?? null) ? $remote['status'] : 'FAILED';
                $attemptHttp = is_array($lastAttempt) && is_int($lastAttempt['http_status'] ?? null)
                    ? ' http='.$lastAttempt['http_status']
                    : '';
                $errorSummary = 'AgentHub '.$statusText.': '.$errorCode.$attemptHttp;
            }
        } catch (\Throwable) {
            $bodyText = $rawBody ?? $receipt->body;
            $decoded = json_decode($bodyText, true);
            if (is_array($decoded)) {
                if (is_string($decoded['error_code'] ?? null) && trim($decoded['error_code']) !== '') {
                    $errorCode = trim($decoded['error_code']);
                } elseif (is_array($decoded['error'] ?? null) && is_string($decoded['error']['code'] ?? null) && trim($decoded['error']['code']) !== '') {
                    $errorCode = trim($decoded['error']['code']);
                }
                if (is_string($decoded['message'] ?? null) && trim($decoded['message']) !== '') {
                    $errorSummary = trim($decoded['message']);
                } elseif (is_array($decoded['error'] ?? null) && is_string($decoded['error']['message'] ?? null) && trim($decoded['error']['message']) !== '') {
                    $errorSummary = trim($decoded['error']['message']);
                } elseif (is_string($decoded['detail'] ?? null) && trim($decoded['detail']) !== '') {
                    $errorSummary = trim($decoded['detail']);
                }
            }
            $effectiveStatus = $httpStatus ?? $receipt->status;
            if ($errorCode === null && $effectiveStatus !== 200) {
                $errorCode = match ($effectiveStatus) {
                    422 => 'ingest_invalid_input',
                    429 => 'rate_limit',
                    402 => 'provider_budget',
                    default => 'http_'.$effectiveStatus,
                };
            }
            if ($errorSummary === null && $effectiveStatus !== 200) {
                $errorSummary = 'AgentHub HTTP '.$effectiveStatus.' ('.$errorCode.')';
            }
        }

        return [
            'remote_job_id' => $jobId,
            'model' => $model,
            'effort' => $effort,
            'provider' => $provider,
            'started_at' => $startedAt,
            'finished_at' => $finishedAt,
            'error_code' => $errorCode,
            'error_summary' => $errorSummary,
        ];
    }

    private function recordContextEvent(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        PinnedLlmContext $llmContext,
        string $outcome,
        ?string $purpose = null,
        ?string $physicalCallId = null,
        ?string $remoteJobId = null,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $lease = $execution->lease();
        $meta = self::extractContextMeta($llmContext);
        $this->journal()->recordSafely(
            analysisRunId: $run->id->value,
            workId: $lease->workId->value->value,
            attemptId: $lease->attemptId->value,
            outcome: $outcome,
            stage: $lease->stage->value,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            remoteJobId: $remoteJobId,
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            errorCode: $errorCode,
            errorSummary: $errorSummary,
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }

    /**
     * @param  array{
     *   remote_job_id: ?string,
     *   model: string,
     *   effort: ?string,
     *   provider: string,
     *   started_at: ?string,
     *   finished_at: string,
     *   error_code: ?string,
     *   error_summary: ?string,
     * }  $meta
     */
    private function recordReceiptEvent(
        string $runId,
        string $workId,
        string $attemptId,
        ?string $stage,
        ?string $purpose,
        string $physicalCallId,
        array $meta,
        string $outcome,
        ?string $errorCode = null,
        ?string $errorSummary = null,
        ?string $nextAction = null,
        ?int $failoverHop = null,
        ?string $event = null,
    ): void {
        $this->journal()->recordSafely(
            analysisRunId: $runId,
            workId: $workId,
            attemptId: $attemptId,
            outcome: $outcome,
            stage: $stage,
            purpose: $purpose,
            physicalCallId: $physicalCallId,
            remoteJobId: $meta['remote_job_id'],
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            startedAt: $meta['started_at'],
            finishedAt: $meta['finished_at'],
            errorCode: $errorCode ?? $meta['error_code'],
            errorSummary: $errorSummary ?? $meta['error_summary'],
            nextAction: $nextAction,
            failoverHop: $failoverHop,
            event: $event,
        );
    }

    private function recordRecoveryTtlExpired(ProviderCall $call, string $physical, ?string $remoteJobId): void
    {
        $link = $this->mapping->findPhysical($physical);
        if ($link === null || $link->attemptId === null) {
            return;
        }
        $meta = self::extractContextMeta($call->context);
        $this->journal()->recordSafely(
            analysisRunId: $link->analysisRunId->value,
            workId: $link->workId->value->value,
            attemptId: $link->attemptId->value,
            outcome: 'unknown',
            purpose: self::callPurpose($call),
            physicalCallId: $physical,
            remoteJobId: $remoteJobId,
            model: $meta['model'],
            effort: $meta['effort'],
            provider: $meta['provider'],
            finishedAt: gmdate('c'),
            errorCode: 'recovery_ttl_expired',
            errorSummary: 'AgentHub financial recovery TTL expired',
            event: 'recovery_ttl_expired',
        );
    }

    private function recordRecoveredReceipt(ProviderCall $call, VerifiedReceipt $receipt): void
    {
        $link = $this->mapping->findPhysical($call->authorization->physicalCallId);
        if ($link === null || $link->attemptId === null) {
            return;
        }
        $meta = $this->extractReceiptMeta($call, $receipt);
        $outcome = match ($receipt->assessment->outcome) {
            ReceiptOutcome::Success => 'completed',
            ReceiptOutcome::BilledError => 'failed',
            ReceiptOutcome::NonbillableRetry => 'deferred',
            default => 'unknown',
        };
        $this->recordReceiptEvent(
            runId: $link->analysisRunId->value,
            workId: $link->workId->value->value,
            attemptId: $link->attemptId->value,
            stage: null,
            purpose: self::callPurpose($call),
            physicalCallId: $call->authorization->physicalCallId,
            meta: $meta,
            outcome: $outcome,
            event: 'recovery_receipt_captured',
        );
    }

    private static function callPurpose(ProviderCall $call): string
    {
        return $call->purpose->value;
    }

    private function runStates(): PipelineRunStateRepository
    {
        if (isset($this->runStates)) {
            return $this->runStates;
        }

        $container = Container::getInstance();

        return $container->bound(PipelineRunStateRepository::class) || class_exists(PipelineRunStateRepository::class)
            ? $container->make(PipelineRunStateRepository::class)
            : new PipelineRunStateRepository;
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

    private static function classifyUnknownSubReason(ProviderRow $operation): string
    {
        $lastError = $operation->nullableString('last_error_code');
        if ($lastError === 'registration_pending' || $operation->nullableString('remote_job_id') === null) {
            return 'registration_pending';
        }
        $status = AsyncOperationStatus::from($operation->string('remote_status'));
        if ($lastError === 'result_unavailable'
            || ($status->isTerminal() && $operation->nullableString('terminal_receipt_body') !== null)) {
            return 'result_unavailable';
        }
        if ($lastError === 'terminal_receipt_unavailable' || $status->isTerminal()) {
            return 'receipt_unavailable';
        }

        return 'execution_timeout';
    }

    /** @return array<string, mixed> */
    private function callState(string $physical): array
    {
        if (! Container::getInstance()->bound('db')) {
            return [];
        }
        $raw = $this->runStates()->getCallInteraction($physical);
        if ($raw === null) {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k)) {
                $result[$k] = $v;
            }
        }

        return $result;
    }

    private function nextRecoveryBackoffDelay(string $physical): int
    {
        $state = $this->callState($physical);
        $rawAttempts = $state['recovery_attempts'] ?? 0;
        $attempts = is_int($rawAttempts) ? max(0, $rawAttempts) : 0;
        $base = min(3600, 15 * (1 << min(8, $attempts)));

        return $this->jitteredDelay($base, 3600);
    }

    private function recordRecoveryState(string $physical, bool $incrementAttempts = false, ?string $unknownReason = null): void
    {
        if (! Container::getInstance()->bound('db')) {
            return;
        }
        $state = $this->callState($physical);
        if ($incrementAttempts) {
            $rawAttempts = $state['recovery_attempts'] ?? 0;
            $attempts = is_int($rawAttempts) ? max(0, $rawAttempts) : 0;
            $state['recovery_attempts'] = $attempts + 1;
        }
        if ($unknownReason !== null) {
            $state['unknown_reason'] = $unknownReason;
        }
        $this->runStates()->putCallInteraction($physical, CanonicalJson::encode($state), ttlDays: null);
    }
}
