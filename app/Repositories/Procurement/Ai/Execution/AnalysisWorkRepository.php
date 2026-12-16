<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Repositories\Procurement\Process\Support\LedgerRow;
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
        return LedgerRow::one(
            "UPDATE prc_process_work
             SET state = 'ready', reason_code = NULL, due_at = NULL,
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state = 'deferred' AND reason_code = 'waiting_remote_job'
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
        return LedgerRow::one(
            "UPDATE prc_process_work
             SET state = 'ready',
                 reason_code = NULL,
                 due_at = NULL,
                 checkpoint = ?::jsonb,
                 checkpoint_schema_version = ?::smallint,
                 checkpoint_seq = checkpoint_seq + 1,
                 transition_seq = transition_seq + 1,
                 updated_at = clock_timestamp()
             WHERE id = ?
               AND state = 'deferred'
               AND reason_code = 'waiting_remote_job'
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
             WHERE id = ? AND state = 'blocked' AND reason_code = 'provider_result_unknown'",
            [$workId],
        ) === 1;
    }

    public function state(string $id): ?LedgerRow
    {
        return LedgerRow::one('SELECT state, reason_code FROM prc_process_work WHERE id=?', [$id]);
    }
}
