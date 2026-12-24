<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Llm\AsyncPollError;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

final readonly class AnalysisWorkRepository
{
    public function lockForRecovery(string $physicalCallId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT w.id, w.stage, w.state, w.reason_code, w.generation
             FROM prc_analysis_llm_requests r
             JOIN prc_process_work w ON w.id = r.work_id
             WHERE r.physical_call_id = ? AND r.recovery_active = true
             FOR UPDATE OF w',
            [$physicalCallId],
        );
    }

    public function lockForDirectBatchRecovery(string $physicalCallId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT w.id, w.stage, w.state, w.reason_code, w.generation,
                    encode(w.input_hash, 'hex') AS work_input_hash,
                    w.intent_id,
                    i.state AS intent_state,
                    w.checkpoint::text AS checkpoint,
                    w.checkpoint_schema_version,
                    w.checkpoint_seq,
                    encode(r.expected_input_hash, 'hex') AS expected_input_hash,
                    encode(r.recipe_hash, 'hex') AS recipe_hash
             FROM prc_analysis_llm_requests r
             JOIN prc_process_work w ON w.id = r.work_id
             LEFT JOIN prc_operation_intents i ON i.id = w.intent_id
             WHERE r.physical_call_id = ? AND r.recovery_active = true
             FOR UPDATE OF w",
            [$physicalCallId],
        );
    }

    public function lockWorkStateForRevoke(string $workId): ?LedgerRow
    {
        return LedgerRow::one(
            "SELECT w.id, w.state, w.reason_code,
                    encode(w.input_hash, 'hex') AS work_input_hash,
                    w.intent_id,
                    i.state AS intent_state
             FROM prc_process_work w
             LEFT JOIN prc_operation_intents i ON i.id = w.intent_id
             WHERE w.id = ?
             FOR NO KEY UPDATE OF w",
            [$workId],
        );
    }

    public function wakeRemoteWait(string $workId): ?LedgerRow
    {
        $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;
        $workDeferred = WorkState::Deferred->value;
        $workReady = WorkState::Ready->value;

        return LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '{$workReady}', reason_code = NULL, due_at = NULL,
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = '{$workDeferred}' AND reason_code = '{$deferWaitingRemoteJob}'
             RETURNING transition_seq",
            [$workId],
        );
    }

    public function wakeDirectBatchWait(
        string $workId,
        int $expectedCheckpointSeq,
        string $checkpointJson,
        int $checkpointSchemaVersion,
    ): ?LedgerRow {
        $deferWaitingRemoteJob = DeferralReason::WaitingRemoteJob->value;
        $workDeferred = WorkState::Deferred->value;
        $workReady = WorkState::Ready->value;

        return LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '{$workReady}',
                 reason_code = NULL,
                 due_at = NULL,
                 checkpoint = ?::jsonb,
                 checkpoint_schema_version = ?::smallint,
                 checkpoint_seq = checkpoint_seq + 1,
                 transition_seq = transition_seq + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?
               AND state = '{$workDeferred}'
               AND reason_code = '{$deferWaitingRemoteJob}'
               AND checkpoint_seq = ?
             RETURNING transition_seq",
            [$checkpointJson, $checkpointSchemaVersion, $workId, $expectedCheckpointSeq],
        );
    }

    public function scheduleProviderRecovery(string $workId): bool
    {
        return DB::update(
            "UPDATE prc_process_work
             SET provider_recovery_due_at = clock_timestamp(), updated_at = clock_timestamp()
             WHERE id = ? AND state = '".WorkState::Blocked->value."' AND reason_code = '".BlockedReason::ProviderResultUnknown->value."'",
            [$workId],
        ) === 1;
    }

    /**
     * Immediately wakes a blocked(provider_result_unknown) work AND clears async poll backoff
     * when a terminal AgentHub webhook arrives so recovery fetches the receipt without delay.
     */
    public function wakeAsyncProviderRecovery(string $workId, string $physicalCallId): bool
    {
        if (! $this->scheduleProviderRecovery($workId)) {
            return false;
        }

        $asyncTable = SchemaTables::table('async_operations');
        DB::update(
            "UPDATE {$asyncTable}
             SET next_poll_at = clock_timestamp(),
                 last_error_code = CASE WHEN last_error_code = '".AsyncPollError::RecoveryTtlExpired->value."' THEN NULL ELSE last_error_code END,
                 updated_at = clock_timestamp()
             WHERE physical_call_id = ?",
            [$physicalCallId],
        );

        $callScopesTable = SchemaTables::table('call_scopes');
        DB::update(
            "UPDATE {$callScopesTable}
             SET provider_state = jsonb_set(COALESCE(provider_state, '{}'::jsonb), '{recovery_attempts}', '0'::jsonb, true),
                 updated_at = clock_timestamp()
             WHERE physical_call_id = ?",
            [$physicalCallId],
        );

        return true;
    }

    public function state(string $id): ?LedgerRow
    {
        return LedgerRow::one('SELECT state, reason_code FROM prc_process_work WHERE id=?', [$id]);
    }
}
