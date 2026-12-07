<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Async;

use App\Dto\Llm\AgentHub\AsyncOperationAck;
use App\Enums\Llm\AsyncOperationStatus;
use App\Repositories\Llm\Request\ProviderRow;
use Illuminate\Support\Facades\DB;

final class AsyncOperationRepository
{
    private const int MAX_WEBHOOK_EVENT_IDS = 64;

    public function create(string $physical, string $connection, string $hash, ?string $file, int $maxWait): void
    {
        DB::insert("INSERT INTO llm_async_operations(physical_call_id,connection_id,idempotency_key,request_sha256,remote_file_id,deadline_at)
            VALUES (?,?,?,decode(?,'hex'),?,clock_timestamp()+make_interval(secs => ?)) ON CONFLICT (physical_call_id) DO NOTHING",
            [$physical, $connection, $physical, $hash, $file, $maxWait]);
        $row = $this->get($physical);
        if ($row === null || $row->string('connection_id') !== $connection || $row->string('request_hash') !== $hash
            || $row->nullableString('remote_file_id') !== $file) {
            throw new \LogicException('Immutable AgentHub operation binding drift.');
        }
    }

    public function get(string $physical): ?ProviderRow
    {
        $maxHours = config('llm.agenthub.recovery_max_hours', 24);
        $hours = is_int($maxHours) && $maxHours > 0 ? $maxHours : 24;

        return ProviderRow::one("SELECT *, encode(request_sha256,'hex') AS request_hash, deadline_at <= clock_timestamp() AS expired,
            deadline_at + interval '5 minutes' <= clock_timestamp() AS evidence_expired,
            created_at + make_interval(hours => ?) <= clock_timestamp() AS recovery_expired,
            next_poll_at > clock_timestamp() AS waiting FROM llm_async_operations WHERE physical_call_id=?", [$hours, $physical]);
    }

    public function canRecoverInWork(ProviderRow $operation): bool
    {
        if (AsyncOperationStatus::from($operation->string('remote_status'))->isTerminal()) {
            return ! $operation->bool('evidence_expired') || $operation->nullableString('terminal_receipt_body') !== null;
        }

        return ! $operation->bool('expired');
    }

    public function scheduleFinancialPoll(string $physical, int $delay): bool
    {
        return DB::update('UPDATE llm_async_operations SET next_poll_at=clock_timestamp()+make_interval(secs => ?),
            poll_attempts=poll_attempts+1,updated_at=clock_timestamp()
            WHERE physical_call_id=? AND next_poll_at <= clock_timestamp()', [$delay, $physical]) === 1;
    }

    public function recordRegistrationPending(string $physical): void
    {
        DB::update("UPDATE llm_async_operations SET last_http_status=404,last_error_code='registration_pending',updated_at=clock_timestamp()
            WHERE physical_call_id=? AND remote_job_id IS NULL", [$physical]);
    }

    public function markRecoveryTtlExpired(string $physical): void
    {
        DB::update("UPDATE llm_async_operations SET last_error_code='recovery_ttl_expired',
            next_poll_at=clock_timestamp()+interval '1 day',updated_at=clock_timestamp()
            WHERE physical_call_id=?", [$physical]);
    }

    public function rememberTerminalReceipt(string $physical, string $bytes): void
    {
        DB::update('UPDATE llm_async_operations SET terminal_receipt_body=?,updated_at=clock_timestamp()
            WHERE physical_call_id=? AND terminal_receipt_body IS NULL', [$bytes, $physical]);
    }

    public function observe(string $physical, ?AsyncOperationAck $ack, ?int $httpStatus, int $delay, ?string $error = null): void
    {
        // A terminal status is final: a later poll may refresh timing and errors but never
        // replace it with a different status.
        $status = $ack?->status->value;
        DB::update('UPDATE llm_async_operations SET remote_job_id=coalesce(remote_job_id,?::text),remote_status=coalesce(?,remote_status),
            poll_attempts=poll_attempts+1,next_poll_at=clock_timestamp()+make_interval(secs => ?),
            last_http_status=?,last_error_code=?,updated_at=clock_timestamp()
            WHERE physical_call_id=? AND (?::text IS NULL OR remote_job_id IS NULL OR remote_job_id=?::text)
                AND (NOT (remote_status::text = ANY(?::text[])) OR ?::text IS NULL OR remote_status=?)',
            [$ack?->jobId, $status, $delay, $httpStatus, $error, $physical, $ack?->jobId, $ack?->jobId,
                '{'.implode(',', AsyncOperationStatus::terminalValues()).'}', $status, $status]);
    }

    /**
     * Records an inbound AgentHub webhook inside the caller's transaction, enforcing idempotent
     * event deduplication and terminal status immutability.
     *
     * @return array{outcome: 'ignored'|'duplicate'|'updated', physical_call_id: ?string}
     */
    public function recordWebhook(string $connectionId, string $remoteJobId, string $eventId, AsyncOperationStatus $status): array
    {
        if (! $status->isTerminal()) {
            return ['outcome' => 'ignored', 'physical_call_id' => null];
        }

        $row = ProviderRow::one(
            'SELECT physical_call_id, remote_status, last_webhook_event_id::text AS last_webhook_event_id,
                    webhook_event_ids::text AS webhook_event_ids
             FROM llm_async_operations
             WHERE connection_id = ? AND remote_job_id = ?
             FOR UPDATE',
            [$connectionId, $remoteJobId],
        );

        if ($row === null) {
            return ['outcome' => 'ignored', 'physical_call_id' => null];
        }

        $normalizedEventId = strtolower($eventId);
        $rawIds = json_decode($row->string('webhook_event_ids'), true, flags: JSON_THROW_ON_ERROR);
        $seenIds = is_array($rawIds) ? array_values(array_filter($rawIds, 'is_string')) : [];
        $seenMap = array_flip(array_map('strtolower', $seenIds));
        $previousEventId = $row->nullableString('last_webhook_event_id');

        if (isset($seenMap[$normalizedEventId])
            || ($previousEventId !== null && strcasecmp($previousEventId, $normalizedEventId) === 0)) {
            return ['outcome' => 'duplicate', 'physical_call_id' => $row->string('physical_call_id')];
        }

        $seenIds[] = $normalizedEventId;
        if (count($seenIds) > self::MAX_WEBHOOK_EVENT_IDS) {
            $seenIds = array_slice($seenIds, -self::MAX_WEBHOOK_EVENT_IDS);
        }

        $physical = $row->string('physical_call_id');
        $currentStatus = AsyncOperationStatus::tryFrom($row->string('remote_status'));
        $nextStatus = ($currentStatus !== null && $currentStatus->isTerminal())
            ? $currentStatus->value
            : $status->value;

        DB::update(
            'UPDATE llm_async_operations
             SET remote_status = ?,
                 next_poll_at = clock_timestamp(),
                 webhook_received_at = clock_timestamp(),
                 last_webhook_event_id = ?::uuid,
                 webhook_event_ids = ?::jsonb,
                 updated_at = clock_timestamp()
             WHERE physical_call_id = ?',
            [$nextStatus, $normalizedEventId, json_encode($seenIds, JSON_THROW_ON_ERROR), $physical],
        );

        return ['outcome' => 'updated', 'physical_call_id' => $physical];
    }
}
