<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Llm\AsyncPollError;
use App\Enums\Llm\OperationDenialCode;
use App\Enums\Llm\UnknownOutcomeReason;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent;
use App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Http\Client\Response;

final readonly class AgentHubPolling
{
    public function __construct(
        private AgeltoAgentHubClient $client,
        private AgentHubNetwork $network,
        private AsyncOperationRepository $operations,
        private AgentHubWireCodec $codec,
        private AgentHubTerminalReceipts $terminalReceipts,
        private AgentHubAttemptEvents $events,
        private AgentHubRecoveryState $state,
    ) {}

    private function recordUnknown(
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        ProviderCall $call,
        ?string $purpose,
        int $hop,
        ?string $job,
        string $reason,
        string $summary,
        ?ProviderRow $expiredOperation = null,
    ): void {
        $physical = $call->authorization->physicalCallId;
        $this->state->recordRecoveryState($physical, incrementAttempts: false, unknownReason: $reason);
        $context = [
            'physical_call_id' => $physical,
            'unknown_reason' => $reason,
            'remote_job_id' => $job,
        ];
        if ($expiredOperation !== null) {
            $context['last_error_code'] = $expiredOperation->nullableString('last_error_code');
            $context['poll_attempts'] = $expiredOperation->int('poll_attempts');
        }
        LogChannel::Process->warning('process.agenthub_unknown_classified', $context);
        $this->events->recordContextEvent(
            run: $run,
            execution: $execution,
            llmContext: $call->context,
            outcome: AnalysisAttemptOutcome::Unknown->value,
            purpose: $purpose,
            physicalCallId: $physical,
            remoteJobId: $job,
            finishedAt: gmdate('c'),
            errorCode: $reason,
            errorSummary: $summary,
            failoverHop: $hop,
        );
    }

    public function poll(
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
            $this->recordUnknown(
                $run, $execution, $call, $purpose, $hop, $knownJob,
                reason: UnknownOutcomeReason::IdentityMismatch->value,
                summary: 'Async operation identity mismatch during poll',
            );

            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
        }
        if (! $this->operations->canRecoverInWork($operation)) {
            $lastError = $operation->nullableString('last_error_code');
            $subReason = self::classifyUnknownSubReason($operation);
            $this->recordUnknown(
                $run, $execution, $call, $purpose, $hop, $knownJob,
                reason: $subReason,
                summary: 'AgentHub wait timeout exceeded ('.$subReason.')'.($lastError !== null ? '; last_error_code='.$lastError : ''),
                expiredOperation: $operation,
            );

            throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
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
                $this->reschedule($operation, $hub, 404, AsyncPollError::RegistrationPending->value);
            }
            if ($response->status() !== 200) {
                $this->reschedule($operation, $hub, $response->status(), AsyncPollError::MetadataUnavailable->value, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
            $metadata = CanonicalJson::decodeAssocObject($response->body());
            $ack = AsyncOperationAck::fromMetadata($metadata);
            if (($job !== null && $job !== $ack->jobId) || ($metadata['request_sha256'] ?? null) !== $operation->string('request_hash')) {
                $this->state->recordRecoveryState($physical, unknownReason: UnknownOutcomeReason::IdentityMismatch->value);
                LogChannel::Process->warning('process.agenthub_unknown_classified', [
                    'physical_call_id' => $physical,
                    'unknown_reason' => UnknownOutcomeReason::IdentityMismatch->value,
                    'remote_job_id' => $job ?? $ack->jobId,
                ]);
                $this->events->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: AnalysisAttemptOutcome::Unknown->value,
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $job ?? $ack->jobId,
                    finishedAt: gmdate('c'),
                    errorCode: UnknownOutcomeReason::IdentityMismatch->value,
                    errorSummary: 'Remote job metadata mismatch on poll',
                    failoverHop: $hop,
                );

                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
            }
            if ($job === null) {
                $this->events->recordContextEvent(
                    run: $run,
                    execution: $execution,
                    llmContext: $call->context,
                    outcome: AnalysisAttemptOutcome::Queued->value,
                    purpose: $purpose,
                    physicalCallId: $physical,
                    remoteJobId: $ack->jobId,
                    failoverHop: $hop,
                    event: AnalysisAttemptEvent::RemoteJobDiscovered->value,
                );
            }
            $this->reschedule($operation, $hub, 200, ack: $ack);
        } catch (OutboundUnavailable $unavailable) {
            if ($unavailable->outcome instanceof TransportBlocked) {
                $desc = AnalysisSendPolicy::describeFailure($unavailable);
                $this->events->recordContextEvent(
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
                    event: AnalysisAttemptEvent::TransportBlocked->value,
                );

                throw $unavailable;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? AsyncPollError::ResultUnavailable->value : AsyncPollError::RemotePollUnavailable->value, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
        } catch (\InvalidArgumentException|\JsonException) {
            $this->reschedule($operation, $hub, null, $receiptSaved ? AsyncPollError::ResultUnavailable->value : AsyncPollError::RemotePollUnavailable->value, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? AsyncPollError::ResultUnavailable->value : AsyncPollError::RemotePollUnavailable->value, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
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
            if (! $this->terminalReceipts->isReceiptResponse($response)) {
                $this->reschedule($operation, $hub, $response->status(), AsyncPollError::TerminalReceiptUnavailable->value, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
            $raw = $response->body();
        }
        $receipt = CanonicalJson::decodeAssocObject($raw);
        try {
            $this->terminalReceipts->assertTerminalIdentity($call, $operation, $receipt, $job, $status);
        } catch (OperationDenied $denied) {
            $this->recordUnknown(
                $run, $execution, $call, $purpose, $hop, $job,
                reason: UnknownOutcomeReason::IdentityMismatch->value,
                summary: 'Terminal receipt identity verification failed',
            );

            throw $denied;
        }
        if (! $receiptSaved) {
            $this->operations->rememberTerminalReceipt($physical, $raw);
            $receiptSaved = true;
        }
        $result = null;
        $resultRetriesExpired = $operation->bool('evidence_expired') && $operation->nullableString('last_error_code') === AsyncPollError::ResultUnavailable->value;
        if ($status === AsyncOperationStatus::Completed) {
            if ($resultRetriesExpired) {
                $this->recordUnknown(
                    $run, $execution, $call, $purpose, $hop, $job,
                    reason: UnknownOutcomeReason::ResultUnavailable->value,
                    summary: 'AgentHub result fetch retries expired (evidence_expired)',
                );

                throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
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
                    $this->reschedule($operation, $hub, 200, AsyncPollError::ResultUnavailable->value, exponentialBackoff: true, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
                }
            } else {
                $this->reschedule($operation, $hub, $output->status(), AsyncPollError::ResultUnavailable->value, exponentialBackoff: true, execution: $execution, run: $run, call: $call, purpose: $purpose, hop: $hop);
            }
        }

        return $this->terminalReceipts->putReceipt($call, 200, $this->terminalReceipts->terminalBody($call, $raw, $result));
    }

    public function deferPending(string $physical): never
    {
        $this->defer($this->operation($physical));
    }

    private function operation(string $physical): ProviderRow
    {
        return $this->operations->get($physical) ?? throw new OperationDenied(OperationDenialCode::ProviderResultUnknown->value);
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
        if ($error !== null && $error !== AsyncPollError::RegistrationPending->value && $execution !== null && $run !== null && $call !== null) {
            $this->events->recordContextEvent(
                run: $run,
                execution: $execution,
                llmContext: $call->context,
                outcome: AnalysisAttemptOutcome::WaitingRemoteJob->value,
                purpose: $purpose,
                physicalCallId: $operation->string('physical_call_id'),
                remoteJobId: $ack->jobId ?? $operation->nullableString('remote_job_id'),
                errorCode: $error,
                errorSummary: 'Poll rescheduled (http='.($http !== null ? (string) $http : 'null').', error='.$error.')',
                failoverHop: $hop,
                event: AnalysisAttemptEvent::PollDeferred->value,
            );
        }
        $physical = $operation->string('physical_call_id');
        $attempts = max(0, $operation->int('poll_attempts'));
        $baseDelay = $exponentialBackoff
            ? min(3600, max(1, $hub->pollInterval) * (1 << min(6, $attempts)))
            : $hub->pollInterval * min(3, $attempts + 1);
        $maxDelay = $exponentialBackoff ? 3600 : max(60, $hub->pollInterval * 3);
        $delay = $this->state->jitteredDelay($baseDelay, $maxDelay);
        $this->operations->observe($physical, $ack, $http, $delay, $error);
        $this->defer($this->operation($physical));
    }

    private function defer(ProviderRow $operation): never
    {
        throw new AgentHubPending(new StageDeferred(DeferralReason::WaitingRemoteJob,
            new RetryAt(new \DateTimeImmutable($operation->string('next_poll_at')))));
    }

    public static function classifyUnknownSubReason(ProviderRow $operation): string
    {
        $lastError = $operation->nullableString('last_error_code');
        if ($lastError === AsyncPollError::RegistrationPending->value || $operation->nullableString('remote_job_id') === null) {
            return UnknownOutcomeReason::RegistrationPending->value;
        }
        $status = AsyncOperationStatus::from($operation->string('remote_status'));
        if ($lastError === AsyncPollError::ResultUnavailable->value
            || ($status->isTerminal() && $operation->nullableString('terminal_receipt_body') !== null)) {
            return UnknownOutcomeReason::ResultUnavailable->value;
        }
        if ($lastError === AsyncPollError::TerminalReceiptUnavailable->value || $status->isTerminal()) {
            return UnknownOutcomeReason::ReceiptUnavailable->value;
        }

        return UnknownOutcomeReason::ExecutionTimeout->value;
    }
}
