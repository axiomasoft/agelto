<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Enums\Telemetry\LogChannel;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Provider\AgentHubNetwork;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;

final readonly class AgentHubReceiptRecovery
{
    public function __construct(
        private AnalysisProviderConnections $connections,
        private AgeltoAgentHubClient $client,
        private AgentHubNetwork $network,
        private AsyncOperationRepository $operations,
        private AgentHubWireCodec $codec,
        private AgentHubTerminalReceipts $terminalReceipts,
        private AgentHubAttemptEvents $events,
        private AgentHubRecoveryState $state,
    ) {}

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
                    $this->events->recordRecoveryTtlExpired($call, $physical, $job);
                }
                $this->operations->markRecoveryTtlExpired($physical);

                return null;
            }
            if ($raw === null) {
                $backoffDelay = $this->state->nextRecoveryBackoffDelay($physical);
                if (! $this->operations->scheduleFinancialPoll($physical, $backoffDelay)) {
                    return null;
                }
                $this->state->recordRecoveryState($physical, incrementAttempts: true);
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
                if (! $this->terminalReceipts->isReceiptResponse($response)) {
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
            $this->terminalReceipts->assertTerminalIdentity($call, $operation, $receipt, $job, $status);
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
                $resultBackoff = $this->state->nextRecoveryBackoffDelay($physical);
                if (! $this->operations->scheduleFinancialPoll($physical, $resultBackoff)) {
                    return null;
                }
                $this->state->recordRecoveryState($physical, incrementAttempts: true);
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

            $verified = $this->terminalReceipts->putReceipt($call, 200, $this->terminalReceipts->terminalBody($call, $raw, $result));
            $this->events->recordRecoveredReceipt($call, $verified);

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
}
