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
