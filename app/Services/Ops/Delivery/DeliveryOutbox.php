<?php

declare(strict_types=1);

namespace App\Services\Ops\Delivery;

use App\Services\Ops\Data\Channel;
use App\Services\Ops\Data\DeliveryState;
use App\Services\Ops\Data\LeaseBudget;
use App\Services\Ops\Data\Severity;
use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeliveryOutbox
{
    public function oldestCriticalSeconds(string $environment): int
    {
        $severityCritical = Severity::Critical->value;
        $deliveryStateSending = DeliveryState::Sending->value;
        $deliveryStateRetryWait = DeliveryState::RetryWait->value;
        $deliveryStatePending = DeliveryState::Pending->value;
        $row = SqlRow::one(<<<SQL
            SELECT greatest(0, floor(extract(epoch FROM clock_timestamp() - min(e.occurred_at))))::bigint AS age
            FROM prc_ops_deliveries d JOIN prc_ops_events e ON e.id = d.event_id
            WHERE d.environment = ? AND d.state IN ('{$deliveryStatePending}','{$deliveryStateRetryWait}','{$deliveryStateSending}')
                AND e.snapshot->>'severity' = '{$severityCritical}'
            SQL, [$environment]);

        return $row?->int('age') ?? 0;
    }

    /** Lease one message at a time so other workers can immediately take the backup channel. */
    public function claim(string $environment): DeliveryLease|DeliveryResult|null
    {
        return DB::transaction(function () use ($environment): DeliveryLease|DeliveryResult|null {
            $severityCritical = Severity::Critical->value;
            $deliveryStateSending = DeliveryState::Sending->value;
            $deliveryStateRetryWait = DeliveryState::RetryWait->value;
            $deliveryStatePending = DeliveryState::Pending->value;
            $row = SqlRow::one(<<<SQL
                SELECT d.id, d.event_id, d.recipient_id, d.channel, d.attempts, d.state, d.lease_token
                FROM prc_ops_deliveries d JOIN prc_ops_events e ON e.id = d.event_id
                WHERE d.environment = ? AND (
                    (d.state = '{$deliveryStateSending}' AND d.lease_until <= clock_timestamp())
                    OR (d.state IN ('{$deliveryStatePending}','{$deliveryStateRetryWait}') AND d.next_attempt_at <= clock_timestamp()
                        AND NOT EXISTS (
                            SELECT 1 FROM prc_ops_deliveries p JOIN prc_ops_events pe ON pe.id = p.event_id
                            WHERE p.recipient_id = d.recipient_id AND p.channel = d.channel
                                AND pe.incident_id = e.incident_id AND pe.incident_version < e.incident_version
                                AND p.state IN ('{$deliveryStatePending}','{$deliveryStateRetryWait}','{$deliveryStateSending}')
                        ))
                )
                ORDER BY (e.snapshot->>'severity' = '{$severityCritical}') DESC, d.next_attempt_at, d.id
                LIMIT 1 FOR UPDATE OF d SKIP LOCKED
                SQL, [$environment]);
            if ($row === null) {
                return null;
            }

            $id = $row->string('id');
            if ($row->string('state') === DeliveryState::Sending->value) {
                $expired = new DeliveryResult(DeliveryState::Ambiguous, 'lease_expired');
                $this->record($id, $row->string('lease_token'), $expired, expired: true);

                return $expired;
            }

            $seconds = LeaseBudget::delivery();
            $token = (string) Str::uuid();
            $attempt = $row->int('attempts') + 1;
            DB::update("UPDATE prc_ops_deliveries SET state='".DeliveryState::Sending->value."', attempts=?, lease_token=?,
                lease_until=clock_timestamp() + make_interval(secs => ?) WHERE id=?", [$attempt, $token, $seconds, $id]);

            return new DeliveryLease($id, $token, $attempt, $row->string('event_id'),
                $row->string('recipient_id'), Channel::from($row->string('channel')));
        });
    }

    public function finish(DeliveryLease $lease, DeliveryResult $result): DeliveryResult
    {
        $result = $result->forAttempt($lease->attempt);

        return $this->record($lease->id, $lease->token, $result)
            ? $result : new DeliveryResult(DeliveryState::Ambiguous, 'lease_lost');
    }

    private function record(string $id, string $token, DeliveryResult $result, bool $expired = false): bool
    {
        $receipt = json_encode(['outcome' => $result->outcome(), 'reason' => $result->reason], JSON_THROW_ON_ERROR);

        $deliveryStateSending = DeliveryState::Sending->value;

        return DB::update(<<<SQL
            UPDATE prc_ops_deliveries SET state = ?, lease_token = NULL, lease_until = NULL,
                next_attempt_at = CASE WHEN ?::int > 0 THEN clock_timestamp() + make_interval(secs => ?)
                    ELSE next_attempt_at END,
                receipt = ?::jsonb || jsonb_build_object('history',
                    coalesce(receipt->'history', '[]'::jsonb) || jsonb_build_array(
                        ?::jsonb || jsonb_build_object('attempt', attempts, 'at', clock_timestamp())))
            WHERE id = ? AND state = '{$deliveryStateSending}' AND lease_token = ? AND (lease_until <= clock_timestamp()) = ?::boolean
            SQL, [$result->state->value, $result->retryAfter, $result->retryAfter, $receipt, $receipt, $id, $token, $expired]) === 1;
    }
}
