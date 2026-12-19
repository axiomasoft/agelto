<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Requests;

use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use ControLlm\Domain\Dto\Requests\FinancialAmount;

final readonly class GenerationCapacityRepository
{
    /** Counts attempted non-capacity generation calls for a work item and logical input across retries and failover hops. */
    public function countAttemptedGenerationCalls(WorkId $workId, string $inputHashHex, string $logicalRequestId): int
    {
        $rows = LedgerRow::all(
            "SELECT c.outcome, c.cost_actual::text AS cost_actual, c.failure_code, a.terminal_receipt_body
             FROM prc_analysis_llm_requests m
             JOIN llm_provider_calls c ON c.physical_call_id = m.physical_call_id
             JOIN llm_provider_requests q ON q.logical_request_id = c.logical_request_id
             LEFT JOIN llm_async_operations a ON a.physical_call_id = c.physical_call_id
             WHERE m.work_id = ?
               AND q.purpose = 'generate'
               AND q.input_hash = decode(?, 'hex')
               AND COALESCE(c.outcome, '') <> 'not_sent'
               AND q.semantic_reask_ordinal = COALESCE(
                   (SELECT q2.semantic_reask_ordinal FROM llm_provider_requests q2 WHERE q2.logical_request_id = ?),
                   q.semantic_reask_ordinal
               )",
            [$workId->value->value, $inputHashHex, $logicalRequestId],
        );

        $count = 0;
        foreach ($rows as $row) {
            if (! $this->isTransientCapacityCall($row)) {
                $count++;
            }
        }

        return $count;
    }

    public function logicalRequestIdForKey(string $logicalKeyHex): ?string
    {
        return LedgerRow::one(
            "SELECT logical_request_id::text AS id
             FROM llm_provider_requests
             WHERE logical_key = decode(?, 'hex')
             LIMIT 1",
            [$logicalKeyHex],
        )?->nullableString('id');
    }

    /**
     * @return array{spent_attempts: int, max_physical_attempts: int, has_capacity_rejection: bool, last_capacity_code: ?string}
     */
    public function logicalRequestCapacityState(string $logicalRequestId): array
    {
        $maxAttempts = LedgerRow::one(
            'SELECT max_physical_attempts FROM llm_provider_requests WHERE logical_request_id = ? LIMIT 1',
            [$logicalRequestId],
        )?->int('max_physical_attempts') ?? 3;

        $rows = LedgerRow::all(
            'SELECT c.outcome, c.receipt_state, c.charge_evidence, c.send_claimed_at, c.sent_at, c.response_at,
                    c.http_status, c.receipt_hash, c.cost_actual::text AS cost_actual, c.failure_code,
                    r.operation_id, r.state AS reservation_state, r.settled_amount::text AS settled_amount,
                    a.terminal_receipt_body
             FROM llm_provider_calls c
             LEFT JOIN llm_budget_reservations r ON r.id = c.reservation_id
             LEFT JOIN llm_async_operations a ON a.physical_call_id = c.physical_call_id
             WHERE c.logical_request_id = ?
             ORDER BY c.ordinal ASC',
            [$logicalRequestId],
        );

        $spentAttempts = 0;
        $hasCapacityRejection = false;
        $lastCapacityCode = null;

        foreach ($rows as $row) {
            $costActual = $row->nullableString('cost_actual');
            $settledAmount = $row->nullableString('settled_amount');
            $isUnclaimedRevoked = $row->nullableString('outcome') === 'not_sent'
                && $row->nullableString('receipt_state') === 'not_sent'
                && $row->nullableString('charge_evidence') === 'unclaimed_authorization_revoked'
                && $row->nullableString('send_claimed_at') === null
                && $row->nullableString('sent_at') === null
                && $row->nullableString('response_at') === null
                && $row->nullableInt('http_status') === null
                && $row->nullableString('receipt_hash') === null
                && $costActual !== null
                && bccomp(FinancialAmount::normalize($costActual), '0', 8) === 0
                && $row->nullableString('operation_id') !== null
                && $row->nullableString('reservation_state') === 'settled'
                && $settledAmount !== null
                && bccomp(FinancialAmount::normalize($settledAmount), '0', 8) === 0;

            if (! $isUnclaimedRevoked) {
                $spentAttempts++;
            }

            $capacityCode = $this->transientCapacityDeferralCodeForCall($row);
            if ($capacityCode !== null) {
                $hasCapacityRejection = true;
                $lastCapacityCode = $capacityCode;
            }
        }

        return [
            'spent_attempts' => $spentAttempts,
            'max_physical_attempts' => $maxAttempts,
            'has_capacity_rejection' => $hasCapacityRejection,
            'last_capacity_code' => $lastCapacityCode,
        ];
    }

    private function isTransientCapacityCall(LedgerRow $row): bool
    {
        return $this->transientCapacityDeferralCodeForCall($row) !== null;
    }

    private function transientCapacityDeferralCodeForCall(LedgerRow $row): ?string
    {
        if ($row->nullableString('outcome') !== 'known_retryable_nonbillable') {
            return null;
        }
        $cost = $row->nullableString('cost_actual');
        if ($cost !== null && bccomp(FinancialAmount::normalize($cost), '0', 8) !== 0) {
            return null;
        }

        $signal = $row->nullableString('failure_code');
        if ($signal === null || trim($signal) === '') {
            $body = $row->nullableString('terminal_receipt_body');
            $signal = is_string($body) ? AgentHubReceiptPolicy::extractHubErrorCode($body) : null;
        }

        return AgentHubReceiptPolicy::transientCapacityDeferralCode($signal);
    }
}
