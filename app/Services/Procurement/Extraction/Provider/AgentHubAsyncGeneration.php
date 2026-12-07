<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider;

use App\Dto\Llm\AgentHub\AsyncOperationAck;
use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Dto\Llm\Requests\ProviderCall;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use App\Enums\Llm\AsyncOperationStatus;
use App\Enums\Llm\ReceiptOutcome;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Procurement\Ai\AgentHubPending;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Llm\Async\AsyncOperationRepository;
use App\Repositories\Llm\Request\FinancialReservationRepository;
use App\Repositories\Llm\Request\ProviderRow;
use App\Repositories\Llm\Request\RequestRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Llm\AgentHub\AgentHubJobClient;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Execution\ReceiptStore;
use App\Services\Llm\Execution\SendClaimResult;
use App\Services\Llm\Providers\AgentHubReceiptPolicy;
use App\Services\Llm\Providers\AgentHubWireCodec;
use App\Services\Llm\Schema\CanonicalJson;
use Illuminate\Http\Client\Response;

final readonly class AgentHubAsyncGeneration
{
    public function __construct(
        private AnalysisProviderConnections $connections,
        private AnalysisCallCoordinator $coordinator,
        private AgentHubJobClient $client,
        private AgentHubNetwork $network,
        private AsyncOperationRepository $operations,
        private AnalysisRequestRepository $mapping,
        private RequestRepository $requests,
        private FinancialReservationRepository $finance,
        private ReceiptStore $receipts,
        private AgentHubWireCodec $codec,
    ) {}

    public function connection(AnalysisRunSnapshot $run): AgentHubConnection
    {
        $id = $run->recipe->llm->options['connection_id'] ?? null;
        if (! is_string($id)) {
            throw new OperationDenied('provider_configuration_hold');
        }
        $this->connections->for($run->recipe->llm);

        return AgentHubConnection::configured($id);
    }

    public function requireBudget(AgentHubConnection $connection): string
    {
        return $this->finance->currentPeriod($connection->account, 'USD');
    }

    public function uploadedFile(ExecutionContext $execution): ?string
    {
        $link = $this->mapping->active($execution->lease()->workId);

        return $link === null ? null : $this->operations->get($link->physicalCallId)?->nullableString('remote_file_id');
    }

    public function resume(AnalysisRunSnapshot $run, ExecutionContext $execution, ContentHash $inputHash): ?VerifiedReceipt
    {
        $lease = $execution->lease();
        $link = $this->mapping->active($lease->workId);
        if ($link === null) {
            return null;
        }
        $call = $this->requests->get($link->physicalCallId);
        if ($link->analysisRunId != $run->id || $link->expectedWorkInputHash != $lease->inputHash
            || $call->recipeHash !== $run->recipe->hash->hex || $call->inputHash !== $inputHash->hex || $call->context != $run->recipe->llm) {
            throw new OperationDenied('provider_receipt_identity_drift');
        }
        if (! $call->claimed || $call->outcome === 'not_sent') {
            $this->pinKnownRetry($execution, $call);

            return null;
        }
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null) {
            try {
                $receipt = $this->poll($execution, $this->connection($run), $call, $run);
            } catch (OperationDenied $denied) {
                if ($denied->getMessage() === 'provider_result_unknown') {
                    $this->coordinator->markAgentHubUnknown($execution->lease(), $call);
                }
                throw $denied;
            }
        }
        $this->coordinator->acceptAgentHubReceipt(
            $execution->lease(),
            $receipt,
            consumeLinkage: $receipt->assessment->outcome === ReceiptOutcome::BilledError,
        );

        return match ($receipt->assessment->outcome) {
            ReceiptOutcome::Success => $receipt,
            ReceiptOutcome::Unknown => throw new OperationDenied('provider_result_unknown'),
            ReceiptOutcome::BilledError => throw new OperationDenied($this->knownFailureReason($receipt)->value),
            ReceiptOutcome::NonbillableRetry => $this->pinKnownRetry($execution, $call),
            default => throw new OperationDenied('provider_error_review'),
        };
    }

    /** @param list<array{string,int,string}> $attachments */
    public function submit(AnalysisRunSnapshot $run, ExecutionContext $execution, ProviderWireRequest $wire, ?string $fileId = null, array $attachments = []): never
    {
        $hub = $this->connection($run);
        $period = $this->requireBudget($hub);
        $hash = $this->codec->requestHash($wire, $attachments);
        $gate = $this->network->gate($hub, $execution, $run);
        $operation = $this->coordinator->authorize(
            $execution->lease(), $run->id, $wire->operation, $period, $wire,
            function (AuthorizedProviderOperation $authorized) use ($hub, $hash, $fileId): void {
                $this->operations->create($authorized->physicalCallId, $hub->id, $hash, $fileId, $hub->maxWait);
            },
        );
        $response = $this->client->submitJob($operation, $wire, $gate);
        if ($response instanceof SendClaimResult) {
            $call = $this->requests->get($operation->physicalCallId);
            if (! $call->claimed && $call->outcome === 'not_sent') {
                $this->pinKnownRetry($execution, $call);
            }
            throw new AnalysisSendDenied($response);
        }
        $body = $response->body();
        if ($response->status !== null && $body !== null && AgentHubReceiptPolicy::isSubmitRejection($response->status, $body)) {
            $call = $this->requests->get($operation->physicalCallId);
            $receipt = $this->putReceipt($call, $response->status, $body);
            $this->coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, consumeLinkage: true);
            throw new OperationDenied($this->knownFailureReason($receipt)->value);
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
        $this->defer($this->operation($operation->physicalCallId));
    }

    private function poll(ExecutionContext $execution, AgentHubConnection $hub, ProviderCall $call, AnalysisRunSnapshot $run): VerifiedReceipt
    {
        $physical = $call->authorization->physicalCallId;
        $operation = $this->operation($physical);
        if ($operation->string('connection_id') !== $hub->id || $operation->string('idempotency_key') !== $physical) {
            throw new OperationDenied('provider_result_unknown');
        }
        if (! $this->operations->canRecoverInWork($operation)) {
            throw new OperationDenied('provider_result_unknown');
        }
        if ($operation->bool('waiting')) {
            $this->defer($operation);
        }
        $job = $operation->nullableString('remote_job_id');
        $status = AsyncOperationStatus::from($operation->string('remote_status'));
        $receiptSaved = $operation->nullableString('terminal_receipt_body') !== null;
        try {
            $exchange = $this->network->forExecution($hub, $execution, $run);
            if ($job !== null && $status->isTerminal()) {
                return $this->terminal($exchange, $hub, $call, $operation, $job, $status, $receiptSaved);
            }
            $response = $job === null
                ? $this->client->lookupByIdempotencyKey($exchange, $physical)
                : $this->client->getJob($exchange, $job);
            if ($job === null && $response->status() === 404) {
                // Hub can still be copying attachments before creating the idempotency record.
                $this->reschedule($operation, $hub, 404, 'registration_pending');
            }
            if ($response->status() !== 200) {
                $this->reschedule($operation, $hub, $response->status(), 'metadata_unavailable');
            }
            $metadata = CanonicalJson::decodeAssocObject($response->body());
            $ack = AsyncOperationAck::fromMetadata($metadata);
            if (($job !== null && $job !== $ack->jobId) || ($metadata['request_sha256'] ?? null) !== $operation->string('request_hash')) {
                throw new OperationDenied('provider_result_unknown');
            }
            $this->reschedule($operation, $hub, 200, ack: $ack);
        } catch (OutboundUnavailable|\InvalidArgumentException|\JsonException) {
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable');
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable');
        }
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    private function terminal(\Closure $exchange, AgentHubConnection $hub, ProviderCall $call, ProviderRow $operation,
        string $job, AsyncOperationStatus $status, bool &$receiptSaved): VerifiedReceipt
    {
        $raw = $operation->nullableString('terminal_receipt_body');
        if ($raw === null) {
            $response = $this->client->getReceipt($exchange, $job);
            if (! $this->isReceiptResponse($response)) {
                $this->reschedule($operation, $hub, $response->status(), 'terminal_receipt_unavailable');
            }
            $raw = $response->body();
        }
        $receipt = CanonicalJson::decodeAssocObject($raw);
        $this->assertTerminalIdentity($call, $operation, $receipt, $job, $status);
        $result = null;
        $resultRetriesExpired = $operation->bool('evidence_expired') && $operation->nullableString('last_error_code') === 'result_unavailable';
        if ($status === AsyncOperationStatus::Completed) {
            if ($resultRetriesExpired) {
                throw new OperationDenied('provider_result_unknown');
            }
            if (! $receiptSaved) {
                $this->operations->rememberTerminalReceipt($call->authorization->physicalCallId, $raw);
                $receiptSaved = true;
            }
            $output = $this->client->getResult($exchange, $job);
            if (! in_array($output->status(), [200, 410], true)) {
                $this->reschedule($operation, $hub, $output->status(), 'result_unavailable');
            }
            if ($output->status() === 200 && is_string($receipt['result_sha256'] ?? null)) {
                $result = $this->codec->verifiedResult($output->body(), $job, $receipt['result_sha256']);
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
        $hub = AgentHubConnection::configured($connectionId);
        $this->connections->for($call->context);
        $job = $operation->nullableString('remote_job_id');
        $raw = $operation->nullableString('terminal_receipt_body');
        if ($raw === null) {
            if ($operation->bool('recovery_expired')) {
                if ($operation->nullableString('last_error_code') !== 'recovery_ttl_expired') {
                    LogChannel::Process->warning('process.agenthub_recovery_ttl_expired', [
                        'physical_call_id' => $physical,
                        'connection_id' => $connectionId,
                        'remote_job_id' => $job,
                        'poll_attempts' => $operation->int('poll_attempts'),
                    ]);
                }
                $this->operations->markRecoveryTtlExpired($physical);

                return null;
            }
            $backoffDelay = $this->jitteredDelay(
                min(3600, max(30, $hub->pollInterval) * (1 << min(7, max(0, $operation->int('poll_attempts'))))),
                3600,
            );
            if (! $this->operations->scheduleFinancialPoll($physical, $backoffDelay)) {
                return null;
            }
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
            if (! $this->operations->scheduleFinancialPoll($physical, $this->jitteredDelay(max(30, $hub->pollInterval), 3600))) {
                return null;
            }
            $exchange = $this->network->forFinancialRecovery($hub, $physical, $job, result: true);
            $output = $this->client->getResult($exchange, $job);
            if (! in_array($output->status(), [200, 410], true)) {
                return null;
            }
            if ($output->status() === 200 && is_string($receipt['result_sha256'] ?? null)) {
                $result = $this->codec->verifiedResult($output->body(), $job, $receipt['result_sha256']);
            }
        }

        return $this->putReceipt($call, 200, $this->terminalBody($call, $raw, $result));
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
            || ($receipt['requested_effort'] ?? null) !== ($call->context->thinking['effort'] ?? null)
            || ($receipt['failover_policy'] ?? 'none') !== 'none') {
            throw new OperationDenied('provider_result_unknown');
        }
    }

    private function putReceipt(ProviderCall $call, int $status, string $body): VerifiedReceipt
    {
        try {
            return $this->receipts->put($call, $status, $body);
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
        return CanonicalJson::encode([
            'receipt' => $raw, 'result' => $result, 'failover_policy' => $call->context->options['failover_policy'],
        ]);
    }

    public function consumeSettledLinkage(ExecutionContext $execution, VerifiedReceipt $receipt): void
    {
        $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt);
    }

    public function knownFailureReason(VerifiedReceipt $receipt): BlockedReason
    {
        if ($receipt->status !== 200) {
            return BlockedReason::InvalidRecipeConfiguration;
        }
        $remote = $this->codec->remoteReceipt($receipt);

        return in_array($remote['status'] ?? null, ['COMPLETED', 'VALIDATION_FAILED'], true)
            ? BlockedReason::AiResponseInvalid : BlockedReason::PolicyReview;
    }

    private function pinKnownRetry(ExecutionContext $execution, ProviderCall $call): null
    {
        $hold = $this->coordinator->pinKnownRetry($execution->lease(), $call->authorization);
        if ($hold !== null) {
            throw new OperationDenied($hold);
        }

        return null;
    }

    private function operation(string $physical): ProviderRow
    {
        return $this->operations->get($physical) ?? throw new OperationDenied('provider_result_unknown');
    }

    private function reschedule(ProviderRow $operation, AgentHubConnection $hub, ?int $http, ?string $error = null, ?AsyncOperationAck $ack = null): never
    {
        $physical = $operation->string('physical_call_id');
        $delay = $this->jitteredDelay(
            $hub->pollInterval * min(3, $operation->int('poll_attempts') + 1),
            max(60, $hub->pollInterval * 3),
        );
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
}
