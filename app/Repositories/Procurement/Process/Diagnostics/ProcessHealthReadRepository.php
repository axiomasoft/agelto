<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use ControLlm\Domain\Enums\AsyncOperationStatus;

final readonly class ProcessHealthReadRepository
{
    /** @return list<LedgerRow> */
    public function workCounts(): array
    {
        return LedgerRow::all("SELECT stage,state,reason_code,count(*) AS total
            FROM prc_process_work WHERE state NOT IN ('succeeded','failed_item','cancelled','superseded')
            GROUP BY stage,state,reason_code ORDER BY stage::text,state::text,reason_code");
    }

    /** @param list<array{string,string}> $lanes
     * @return list<LedgerRow>
     */
    public function waitingByLane(array $lanes): array
    {
        $stageLanes = [];
        $bindings = [];
        foreach ($lanes as [$stage, $lane]) {
            $stageLanes[] = '(?::text, ?)';
            $bindings[] = $stage;
            $bindings[] = $lane;
        }

        return LedgerRow::all('WITH stage_lanes(stage, lane_key) AS (VALUES '.implode(', ', $stageLanes).')
            SELECT l.id AS lane_id, l.lane_key,
                   COALESCE(EXTRACT(EPOCH FROM (clock_timestamp() - MIN(w.created_at))), 0) AS oldest_waiting_seconds,
                   COUNT(*) AS waiting_count
            FROM prc_process_work w
            JOIN stage_lanes m ON m.stage = w.stage
            JOIN prc_process_lanes l ON l.lane_key = m.lane_key
            WHERE w.state IN (\'ready\', \'deferred\')
            GROUP BY l.id, l.lane_key ORDER BY l.lane_key', $bindings);
    }

    public function leases(): ?LedgerRow
    {
        return LedgerRow::one("SELECT COUNT(*) FILTER (WHERE state = 'running') AS running_total,
                   COUNT(*) FILTER (WHERE state = 'running' AND lease_until < clock_timestamp()) AS stale_running
            FROM prc_process_work");
    }

    /** @return list<LedgerRow> */
    public function deadTuples(): array
    {
        return LedgerRow::all("SELECT relname, COALESCE(n_dead_tup, 0) AS n_dead_tup, last_autovacuum, last_vacuum
            FROM pg_stat_user_tables WHERE relname IN ('prc_process_work', 'prc_process_outbox') ORDER BY relname");
    }

    public function estimates(): ?LedgerRow
    {
        return LedgerRow::one("SELECT COUNT(*) AS total_estimates,
                   COUNT(*) FILTER (WHERE validation_status = 'valid') AS valid_estimates FROM prc_estimates");
    }

    public function unknownCalls(): ?LedgerRow
    {
        return LedgerRow::one("SELECT COUNT(*) FILTER (WHERE outcome = 'unknown') AS unknown_calls FROM llm_provider_calls");
    }

    public function asyncOperations(): ?LedgerRow
    {
        $terminalStatuses = '{'.implode(',', AsyncOperationStatus::terminalValues()).'}';

        return LedgerRow::one(
            "SELECT COUNT(*) FILTER (WHERE NOT (remote_status::text = ANY(?::text[]))) AS active_async_ops,
                    COUNT(*) FILTER (WHERE last_error_code = 'registration_pending' AND NOT (remote_status::text = ANY(?::text[]))) AS registration_pending_ops,
                    COUNT(*) FILTER (WHERE last_error_code = 'recovery_ttl_expired') AS recovery_expired_ops
             FROM llm_async_operations",
            [$terminalStatuses, $terminalStatuses],
        );
    }
}
