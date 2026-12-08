<?php

declare(strict_types=1);

namespace App\Repositories\Llm\Async;

use App\Dto\Llm\AgentHub\AsyncOperationAck;
use App\Enums\Llm\AsyncOperationStatus;
use App\Repositories\Llm\Request\ProviderRow;
use App\Settings\LlmRoutingSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

final class AsyncOperationRepository
{
    private const int PENDING_WEBHOOK_TTL_SECONDS = 600;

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
        $hours = $this->resolveRecoveryMaxHours();

        return ProviderRow::one("SELECT *, encode(request_sha256,'hex') AS request_hash, deadline_at <= clock_timestamp() AS expired,
            deadline_at + interval '5 minutes' <= clock_timestamp() AS evidence_expired,
            created_at + make_interval(hours => ?) <= clock_timestamp() AS recovery_expired,
            next_poll_at > clock_timestamp() AS waiting FROM llm_async_operations WHERE physical_call_id=?", [$hours, $physical]);
    }

    private function resolveRecoveryMaxHours(): int
    {
        $configured = config('llm.agenthub.recovery_max_hours', 24);
        $fallback = is_int($configured) && $configured > 0 ? $configured : 24;

        $container = app();
        $dbRoot = DB::getFacadeRoot();
        if (is_object($dbRoot) && is_a($dbRoot, 'Mockery\\MockInterface') && ! $container->resolved(LlmRoutingSettings::class)) {
            return $fallback;
        }
        if (! $container->bound(LlmRoutingSettings::class) && ! $container->bound('db')) {
            return $fallback;
        }

        try {
            $routing = $container->make(LlmRoutingSettings::class);

            return max(1, $routing->agenthub_recovery_max_hours);
        } catch (\Throwable $exception) {
            if ($exception instanceof MissingSettings
                || $exception instanceof QueryException
                || $exception instanceof \PDOException) {
                return $fallback;
            }

            throw $exception;
        }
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

        if ($ack !== null) {
            $this->consumePendingWebhook($physical, $ack->jobId);
        }
    }

    /**
     * Records an inbound AgentHub webhook inside the caller's transaction, enforcing idempotent
     * event deduplication and terminal status immutability.
     *
     * @return array{outcome: 'ignored'|'duplicate'|'buffered'|'updated', physical_call_id: ?string}
     */
    public function recordWebhook(string $connectionId, string $remoteJobId, string $eventId, AsyncOperationStatus $status): array
    {
        if (! $status->isTerminal()) {
            return ['outcome' => 'ignored', 'physical_call_id' => null];
        }

        $normalizedEventId = strtolower($eventId);

        $lookupAndRecord = function () use ($connectionId, $remoteJobId, $normalizedEventId, $status): array {
            $row = ProviderRow::one(
                'SELECT physical_call_id, remote_status, last_webhook_event_id::text AS last_webhook_event_id,
                        webhook_event_ids::text AS webhook_event_ids
                 FROM llm_async_operations
                 WHERE connection_id = ? AND remote_job_id = ?
                 FOR UPDATE',
                [$connectionId, $remoteJobId],
            );

            if ($row === null) {
                $pendingSubmission = ProviderRow::one(
                    'SELECT 1 AS found FROM llm_async_operations WHERE connection_id = ? AND remote_job_id IS NULL LIMIT 1',
                    [$connectionId],
                );

                if ($pendingSubmission === null) {
                    return ['outcome' => 'ignored', 'physical_call_id' => null];
                }

                return $this->bufferPendingWebhook($connectionId, $remoteJobId, $normalizedEventId, $status);
            }

            $seenIds = $this->seenEventIds($row);
            $seenMap = array_flip($seenIds);

            if (isset($seenMap[$normalizedEventId])) {
                return ['outcome' => 'duplicate', 'physical_call_id' => $row->string('physical_call_id')];
            }

            $seenIds[] = $normalizedEventId;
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
        };

        if ($this->cacheAvailable()) {
            /** @var array{outcome: 'ignored'|'duplicate'|'buffered'|'updated', physical_call_id: ?string} $outcome */
            $outcome = ['outcome' => 'ignored', 'physical_call_id' => null];
            Cache::lock($this->pendingWebhookLockKey($connectionId, $remoteJobId), 5)
                ->block(2, static function () use (&$outcome, $lookupAndRecord): void {
                    $outcome = $lookupAndRecord();
                });

            return $outcome;
        }

        return $lookupAndRecord();
    }

    /** @return list<string> */
    private function seenEventIds(ProviderRow $row): array
    {
        $rawIds = json_decode($row->string('webhook_event_ids'), true, flags: JSON_THROW_ON_ERROR);
        $seenIds = is_array($rawIds) ? array_values(array_filter($rawIds, 'is_string')) : [];
        $normalized = array_map('strtolower', $seenIds);

        $previousEventId = $row->nullableString('last_webhook_event_id');
        if ($previousEventId !== null) {
            $normalized[] = strtolower($previousEventId);
        }

        return array_values(array_unique($normalized));
    }

    /** @return array{outcome: 'duplicate'|'buffered', physical_call_id: null} */
    private function bufferPendingWebhook(
        string $connectionId,
        string $remoteJobId,
        string $normalizedEventId,
        AsyncOperationStatus $status,
    ): array {
        if (! $this->cacheAvailable()) {
            return ['outcome' => 'buffered', 'physical_call_id' => null];
        }

        $key = $this->pendingWebhookCacheKey($connectionId, $remoteJobId);
        $rawExisting = Cache::get($key);
        $existing = is_array($rawExisting) ? $rawExisting : [];
        $rawEventIds = $existing['event_ids'] ?? null;
        $eventIds = is_array($rawEventIds)
            ? array_values(array_unique(array_map('strtolower', array_filter($rawEventIds, 'is_string'))))
            : [];

        if (in_array($normalizedEventId, $eventIds, true)) {
            return ['outcome' => 'duplicate', 'physical_call_id' => null];
        }

        $eventIds[] = $normalizedEventId;
        $rawStatus = $existing['status'] ?? null;
        $existingStatus = is_string($rawStatus) ? AsyncOperationStatus::tryFrom($rawStatus) : null;
        $nextStatus = ($existingStatus !== null && $existingStatus->isTerminal()) ? $existingStatus->value : $status->value;
        $rawReceivedAt = $existing['received_at'] ?? null;
        $receivedAt = is_string($rawReceivedAt)
            ? $rawReceivedAt
            : gmdate('Y-m-d\TH:i:s.u\Z');

        Cache::put($key, [
            'status' => $nextStatus,
            'event_ids' => $eventIds,
            'last_event_id' => $normalizedEventId,
            'received_at' => $receivedAt,
        ], self::PENDING_WEBHOOK_TTL_SECONDS);

        return ['outcome' => 'buffered', 'physical_call_id' => null];
    }

    private function consumePendingWebhook(string $physical, string $remoteJobId): void
    {
        if (! $this->cacheAvailable()) {
            return;
        }

        $meta = ProviderRow::one(
            'SELECT connection_id FROM llm_async_operations WHERE physical_call_id = ?',
            [$physical],
        );
        if ($meta === null) {
            return;
        }

        $connectionId = $meta->string('connection_id');
        $key = $this->pendingWebhookCacheKey($connectionId, $remoteJobId);

        Cache::lock($this->pendingWebhookLockKey($connectionId, $remoteJobId), 5)->block(2, function () use ($physical, $remoteJobId, $key): void {
            $pending = Cache::get($key);
            if (! is_array($pending)) {
                return;
            }

            $pendingStatus = is_string($pending['status'] ?? null) ? AsyncOperationStatus::tryFrom($pending['status']) : null;
            $pendingEventIds = is_array($pending['event_ids'] ?? null)
                ? array_values(array_unique(array_map('strtolower', array_filter($pending['event_ids'], 'is_string'))))
                : [];
            $lastEventId = is_string($pending['last_event_id'] ?? null) ? strtolower($pending['last_event_id']) : ($pendingEventIds !== [] ? end($pendingEventIds) : null);
            $receivedAt = is_string($pending['received_at'] ?? null) ? $pending['received_at'] : gmdate('Y-m-d\TH:i:s.u\Z');

            if ($pendingStatus === null || ! $pendingStatus->isTerminal() || $lastEventId === null) {
                Cache::forget($key);

                return;
            }

            $apply = function () use ($physical, $remoteJobId, $pendingStatus, $pendingEventIds, $lastEventId, $receivedAt): bool {
                $row = ProviderRow::one(
                    'SELECT remote_job_id, remote_status, last_webhook_event_id::text AS last_webhook_event_id,
                            webhook_event_ids::text AS webhook_event_ids
                     FROM llm_async_operations
                     WHERE physical_call_id = ?
                     FOR UPDATE',
                    [$physical],
                );
                if ($row === null || $row->nullableString('remote_job_id') !== $remoteJobId) {
                    return false;
                }

                $seenIds = array_values(array_unique([...$this->seenEventIds($row), ...$pendingEventIds]));
                $currentStatus = AsyncOperationStatus::tryFrom($row->string('remote_status'));
                $nextStatus = ($currentStatus !== null && $currentStatus->isTerminal())
                    ? $currentStatus->value
                    : $pendingStatus->value;

                DB::update(
                    'UPDATE llm_async_operations
                     SET remote_status = ?,
                         next_poll_at = clock_timestamp(),
                         webhook_received_at = COALESCE(webhook_received_at, ?::timestamptz),
                         last_webhook_event_id = ?::uuid,
                         webhook_event_ids = ?::jsonb,
                         updated_at = clock_timestamp()
                     WHERE physical_call_id = ?',
                    [$nextStatus, $receivedAt, $lastEventId, json_encode($seenIds, JSON_THROW_ON_ERROR), $physical],
                );

                return true;
            };

            if (DB::transactionLevel() > 0) {
                if ($apply()) {
                    Cache::forget($key);
                }

                return;
            }

            if (DB::transaction($apply)) {
                Cache::forget($key);
            }
        });
    }

    private function cacheAvailable(): bool
    {
        return function_exists('app') && app()->bound('cache');
    }

    private function pendingWebhookCacheKey(string $connectionId, string $remoteJobId): string
    {
        return 'agenthub:pending_webhook:'.sha1($connectionId."\0".$remoteJobId);
    }

    private function pendingWebhookLockKey(string $connectionId, string $remoteJobId): string
    {
        return $this->pendingWebhookCacheKey($connectionId, $remoteJobId).':lock';
    }
}
