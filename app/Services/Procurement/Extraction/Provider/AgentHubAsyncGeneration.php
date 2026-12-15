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
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\ControLlm\Settings\SafeLlmSettings;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Response;

final readonly class AgentHubAsyncGeneration
{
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
    ) {}

    public function connection(AnalysisRunSnapshot $run, ?WorkId $workId = null): AgeltoAgentHubConnection
    {
        $context = $this->mapping->effectiveContext($run, $workId);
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

    public function resume(AnalysisRunSnapshot $run, ExecutionContext $execution, ContentHash $inputHash): ?VerifiedReceipt
    {
        $lease = $execution->lease();
        $link = $this->mapping->active($lease->workId);
        if ($link === null) {
            return null;
        }
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId);
        $call = $this->requests->get($link->physicalCallId);
        if ($link->analysisRunId != $run->id || $link->expectedWorkInputHash != $lease->inputHash
            || $call->recipeHash !== $run->recipe->hash->hex || $call->inputHash !== $inputHash->hex || $call->context != $llmContext) {
            throw new OperationDenied('provider_receipt_identity_drift');
        }
        if (! $call->claimed || in_array($call->outcome, ['not_sent', 'known_retryable_nonbillable'], true)) {
            $this->pinKnownRetry($execution, $call);

            return null;
        }
        $receipt = $this->receipts->inspect($call);
        if ($receipt === null) {
            try {
                $receipt = $this->poll($execution, $this->connection($run, $lease->workId), $call, $run);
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
            execution: $execution,
        );

        if ($receipt->assessment->outcome === ReceiptOutcome::Success) {
            $this->confirmSmartResolverSuccess($llmContext);
        } elseif (in_array($receipt->assessment->outcome, [ReceiptOutcome::BilledError, ReceiptOutcome::NonbillableRetry], true)) {
            $this->notifySmartResolverFailure(
                context: $llmContext,
                run: $run,
                execution: $execution,
                receipt: $receipt,
                linkageAlreadyConsumed: $receipt->assessment->outcome === ReceiptOutcome::BilledError,
            );
        }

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
        $lease = $execution->lease();
        $llmContext = $this->mapping->effectiveContext($run, $lease->workId);
        $hub = $this->connection($run, $lease->workId);
        $period = $this->requireBudget($hub);
        $hash = $this->codec->requestHash($wire, $attachments);
        $gate = $this->network->gate($hub, $execution, $run);
        $operation = $this->coordinator->authorize(
            $lease, $run->id, $wire->operation, $period, $wire,
            function (AuthorizedProviderOperation $authorized) use ($hub, $hash, $fileId): void {
                $this->operations->create($authorized->physicalCallId, $hub->id, $hash, $fileId, $hub->maxWait);
            },
            execution: $execution,
        );
        $response = $this->client->submitJob($operation, $wire, $gate);
        if ($response instanceof SendClaimResult) {
            $call = $this->requests->get($operation->physicalCallId);
            if ($call->outcome === 'not_sent') {
                $this->pinKnownRetry($execution, $call);
            }
            throw new AnalysisSendDenied($response);
        }
        $body = $response->body();
        if ($response->status !== null && $body !== null && AgentHubReceiptPolicy::isSubmitRejection($response->status, $body)) {
            $call = $this->requests->get($operation->physicalCallId);
            $receipt = $this->putReceipt($call, $response->status, $body, $response->headers);
            $isNonbillableRetry = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry;
            $this->coordinator->acceptAgentHubReceipt($execution->lease(), $receipt, consumeLinkage: ! $isNonbillableRetry, execution: $execution);
            $this->notifySmartResolverFailure(
                context: $llmContext,
                run: $run,
                execution: $execution,
                receipt: $receipt,
                headers: $response->headers,
                linkageAlreadyConsumed: ! $isNonbillableRetry,
            );
            if ($isNonbillableRetry) {
                $this->pinKnownRetry($execution, $call);

                throw new OperationDenied('provider_unavailable', retryAfterSeconds: $receipt->assessment->retryAfterSeconds);
            }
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

    private function poll(ExecutionContext $execution, AgeltoAgentHubConnection $hub, ProviderCall $call, AnalysisRunSnapshot $run): VerifiedReceipt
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
                // Hub can still be copying attachments before creating the idempotency record;
                // canRecoverInWork() above enforces the DB-clock recovery deadline.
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
        } catch (OutboundUnavailable $unavailable) {
            if ($unavailable->outcome instanceof TransportBlocked) {
                throw $unavailable;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable');
        } catch (\InvalidArgumentException|\JsonException) {
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable');
        } catch (OperationDenied $denied) {
            if ($denied->getMessage() !== 'provider_unavailable') {
                throw $denied;
            }
            $this->reschedule($operation, $hub, null, $receiptSaved ? 'result_unavailable' : 'remote_poll_unavailable');
        }
    }

    /** @param \Closure(string, string, ?string=, ?string=): Response $exchange */
    private function terminal(\Closure $exchange, AgeltoAgentHubConnection $hub, ProviderCall $call, ProviderRow $operation,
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
            if ($output->status() === 410) {
                $result = null;
            } elseif ($output->status() === 200) {
                $expectedSha = is_string($receipt['result_sha256'] ?? null) ? $receipt['result_sha256'] : null;
                $result = $expectedSha !== null
                    ? $this->codec->verifiedResult($output->body(), $job, $expectedSha)
                    : null;
                if ($result === null) {
                    $this->reschedule($operation, $hub, 200, 'result_unavailable', exponentialBackoff: true);
                }
            } else {
                $this->reschedule($operation, $hub, $output->status(), 'result_unavailable', exponentialBackoff: true);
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
                }
                $this->operations->markRecoveryTtlExpired($physical);

                return null;
            }
            if ($raw === null) {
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
                $resultBackoff = $this->jitteredDelay(
                    min(3600, max(30, $hub->pollInterval) * (1 << min(7, max(0, $operation->int('poll_attempts'))))),
                    3600,
                );
                if (! $this->operations->scheduleFinancialPoll($physical, $resultBackoff)) {
                    return null;
                }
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

            return $this->putReceipt($call, 200, $this->terminalBody($call, $raw, $result));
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
            || ($receipt['requested_effort'] ?? null) !== ($call->context->thinking['effort'] ?? null)
            || ($receipt['failover_policy'] ?? 'none') !== 'none') {
            throw new OperationDenied('provider_result_unknown');
        }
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
        if ($receipt->status !== 200) {
            return BlockedReason::InvalidRecipeConfiguration;
        }
        $remote = $this->codec->remoteReceipt($receipt);

        return in_array($remote['status'] ?? null, ['COMPLETED', 'VALIDATION_FAILED'], true)
            ? BlockedReason::AiResponseInvalid : BlockedReason::PolicyReview;
    }

    private function pinKnownRetry(ExecutionContext $execution, ProviderCall $call): null
    {
        $hold = $this->coordinator->pinKnownRetry($execution->lease(), $call->authorization, execution: $execution);
        if ($hold !== null) {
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
    ): never {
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
    private function notifySmartResolverFailure(
        PinnedLlmContext $context,
        AnalysisRunSnapshot $run,
        ExecutionContext $execution,
        VerifiedReceipt $receipt,
        array $headers = [],
        bool $linkageAlreadyConsumed = false,
    ): void {
        $container = Container::getInstance();
        if (! $container->bound(SmartTargetResolver::class)) {
            return;
        }
        $account = $this->findCatalogAccount($context);
        if ($account === null) {
            return;
        }

        $status = $receipt->status;
        $body = $receipt->body;
        $providerCode = is_string($context->options['remote_provider'] ?? null)
            ? $context->options['remote_provider']
            : $context->provider;

        if ($status === 200) {
            try {
                $remote = $this->codec->remoteReceipt($receipt);
                $attempts = is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [];
                $lastKey = array_key_last($attempts);
                $lastAttempt = $lastKey !== null ? ($attempts[$lastKey] ?? null) : null;
                $attemptErrorCode = is_array($lastAttempt) && is_string($lastAttempt['error_code'] ?? null)
                    ? trim($lastAttempt['error_code'])
                    : null;
                $remoteErrorCode = is_string($remote['error_code'] ?? null) ? trim($remote['error_code']) : null;
                $resolvedCode = ($attemptErrorCode !== null && $attemptErrorCode !== '')
                    ? $attemptErrorCode
                    : (($remoteErrorCode !== null && $remoteErrorCode !== '') ? $remoteErrorCode : null);

                if (is_array($lastAttempt) && is_int($lastAttempt['http_status'] ?? null)) {
                    $status = $lastAttempt['http_status'];
                    $body = is_string($lastAttempt['error'] ?? null) ? $lastAttempt['error'] : $body;
                } elseif ($resolvedCode !== null) {
                    $status = self::httpStatusForHubErrorCode($resolvedCode);
                    $body = CanonicalJson::encode([
                        'error_code' => $resolvedCode,
                        'status' => is_string($remote['status'] ?? null) ? $remote['status'] : 'FAILED',
                        'attempts' => is_array($remote['attempts'] ?? null) ? $remote['attempts'] : [],
                    ]);
                } else {
                    return;
                }
            } catch (\Throwable) {
                return;
            }
        }

        $workId = $execution->lease()->workId;
        $provenSafeFailure = $receipt->assessment->outcome === ReceiptOutcome::NonbillableRetry
            || ($receipt->assessment->outcome === ReceiptOutcome::BilledError
                && $receipt->assessment->cost !== null
                && bccomp($receipt->assessment->cost, '0', 8) === 0);

        $priorState = $this->mapping->failoverState($workId);
        $hopCount = $priorState['hop_count'] ?? 0;
        $excludedIds = array_values(array_unique([...($priorState['excluded_account_ids'] ?? []), $account->id]));
        $maxHops = (new SafeLlmSettings)->routing()['max_failover_hops'];

        $failoverRequest = null;
        if ($provenSafeFailure && $hopCount < $maxHops) {
            $stored = $this->mapping->readDocumentRoutingInputs($run->documentVersionId);
            $preferredMode = $run->inputMode === AnalysisInputMode::AttachedDocumentDialogue
                ? AnalysisInputMode::AttachedDocumentDialogue->value
                : ($stored['preferred_mode'] ?? null);
            $failoverRequest = new TargetSelectionRequest(
                docType: $stored['doc_type'] ?? 'any',
                purpose: TaskPurpose::Rows,
                tier: $stored['tier'] ?? ComplexityTier::Any,
                requiresRawPdfVision: $stored['requires_raw_pdf_vision'] ?? false,
                estimatedInputTokens: $stored['estimated_input_tokens'] ?? 0,
                pageCount: $stored['page_count'] ?? 1,
                isScanned: $stored['is_scanned'] ?? false,
                expectedPrefixReuses: $stored['expected_prefix_reuses'] ?? 0,
                preferredMode: $preferredMode,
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

        if ($provenSafeFailure && $hopCount >= $maxHops) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }

            throw new OperationDenied('max_failover_hops_reached');
        }

        if ($failoverOutcome instanceof ResolvedExecutionTarget) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            $nextContext = AnalysisContextFactory::fromTarget($failoverOutcome);
            if ($nextContext->provider === 'agenthub'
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
            );

            throw new OperationDenied('provider_failover_retry', retryAfterSeconds: 1);
        }

        if ($failoverOutcome instanceof AllTargetsExhausted) {
            if (! $linkageAlreadyConsumed) {
                $this->coordinator->consumeAgentHubLinkage($execution->lease(), $receipt, execution: $execution);
            }
            $retryAfterSeconds = max(1, $failoverOutcome->nextRetryAt->getTimestamp() - time());

            throw new OperationDenied('llm_all_routes_exhausted', retryAfterSeconds: $retryAfterSeconds);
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

    private static function httpStatusForHubErrorCode(string $errorCode): int
    {
        return match (strtolower(trim($errorCode))) {
            'quota_budget_exceeded', 'billing_hard_limit_reached', 'payment_required', 'credit_balance_exhausted', 'insufficient_quota' => 402,
            'auth_required', 'invalid_token', 'unauthorized', 'invalid_api_key' => 401,
            'policy_denied' => 403,
            'quota_exhausted', 'rate_limit', 'rate_limit_exceeded', 'too_many_requests' => 429,
            'timeout', 'gateway_timeout', 'print_timeout' => 504,
            'pool_busy', 'route_unavailable', 'no_eligible_route', 'node_unavailable', 'service_unavailable' => 503,
            'validation_failed', 'invalid_request', 'ingest_invalid_input' => 422,
            default => 502,
        };
    }
}
