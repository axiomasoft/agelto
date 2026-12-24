<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Enums\Llm\AsyncPollError;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\ReceiptOutcome;

final readonly class ProcessHealthReadRepository
{
    /** @return list<LedgerRow> */
    public function workCounts(): array
    {
        $workStateTerminal = WorkStateSql::TERMINAL;

        return LedgerRow::all("SELECT stage,state,reason_code,count(*) AS total
            FROM prc_process_work WHERE state NOT IN ({$workStateTerminal})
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
        return LedgerRow::one("SELECT COUNT(*) AS running_total,
                   COUNT(*) FILTER (WHERE lease_until < clock_timestamp()) AS stale_running
            FROM prc_process_work
            WHERE state = '".WorkState::Running->value."'");
    }

    /** @return list<LedgerRow> */
    public function deadTuples(): array
    {
        return LedgerRow::all(<<<'SQL'
            WITH targets(relname) AS (
                VALUES ('prc_process_outbox'), ('prc_process_work')
            ),
            members AS (
                SELECT t.relname AS parent_relname,
                       COALESCE(i.inhrelid, c.oid) AS leaf_oid
                FROM targets t
                JOIN pg_class c ON c.relname = t.relname
                JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
                LEFT JOIN pg_inherits i ON i.inhparent = c.oid
            )
            SELECT m.parent_relname AS relname,
                   COALESCE(SUM(s.n_dead_tup), 0)::bigint AS n_dead_tup,
                   MAX(s.last_autovacuum) AS last_autovacuum,
                   MAX(s.last_vacuum) AS last_vacuum
            FROM members m
            LEFT JOIN pg_stat_user_tables s ON s.relid = m.leaf_oid
            GROUP BY m.parent_relname
            ORDER BY m.parent_relname
            SQL);
    }

    public function estimates(): ?LedgerRow
    {
        return LedgerRow::one("SELECT COUNT(*) AS total_estimates,
                   COUNT(*) FILTER (WHERE validation_status = 'valid') AS valid_estimates FROM prc_estimates");
    }

    public function unknownCalls(): ?LedgerRow
    {
        return LedgerRow::one("SELECT COUNT(*) FILTER (WHERE outcome = '".ReceiptOutcome::Unknown->value."') AS unknown_calls FROM llm_provider_calls");
    }

    public function asyncOperations(): ?LedgerRow
    {
        $terminalStatuses = '{'.implode(',', AsyncOperationStatus::terminalValues()).'}';

        $asyncPollErrorRegistrationPending = AsyncPollError::RegistrationPending->value;

        return LedgerRow::one(
            "SELECT COUNT(*) FILTER (WHERE NOT (remote_status::text = ANY(?::text[]))) AS active_async_ops,
                    COUNT(*) FILTER (WHERE last_error_code = '{$asyncPollErrorRegistrationPending}' AND NOT (remote_status::text = ANY(?::text[]))) AS registration_pending_ops,
                    COUNT(*) FILTER (WHERE last_error_code = '".AsyncPollError::RecoveryTtlExpired->value."') AS recovery_expired_ops
             FROM llm_async_operations",
            [$terminalStatuses, $terminalStatuses],
        );
    }
}
