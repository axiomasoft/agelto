<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;

final class ProxyPoolRepository
{
    /** Слот принадлежит поколению work. После передачи браузеру слот удерживает задача BrowseHub. */
    private static function pool(): string
    {
        $tasks = SchemaTables::table('tasks');

        $deferProxyWait = DeferralReason::ProxyWait->value;
        $workDeferred = WorkState::Deferred->value;
        $workAdmitted = WorkState::Admitted->value;
        $workRunning = WorkState::Running->value;
        $taskLeased = TaskStatus::Leased->value;
        $taskPending = TaskStatus::Pending->value;

        return <<<SQL
            WITH held AS MATERIALIZED (
                SELECT id, stage FROM prc_process_work
                WHERE proxy_owner_generation IS NOT NULL AND proxy_owner_generation=generation
                  AND state='{$workRunning}' AND lease_until>clock_timestamp()
                UNION
                SELECT w.id, w.stage FROM prc_browsehub_task_links l
                JOIN {$tasks} t ON t.id=l.task_id
                JOIN prc_process_work w ON w.id=l.work_id
                WHERE l.is_active AND (t.status='{$taskPending}' OR (t.status='{$taskLeased}' AND t.lease_until>clock_timestamp()))
            ), waiting AS (
                SELECT w.id, w.stage, w.proxy_wait_since, w.updated_at FROM prc_process_work w
                WHERE w.proxy_wait_since IS NOT NULL
                  AND ((w.state='{$workRunning}' AND w.lease_until>clock_timestamp())
                    OR (w.state='{$workAdmitted}' AND w.dispatch_claim_until>clock_timestamp())
                    OR (w.state='{$workDeferred}' AND w.reason_code='{$deferProxyWait}'))
                  AND NOT EXISTS (SELECT 1 FROM held h WHERE h.id=w.id)
            )
            SQL;
    }

    /** @param array<string,int> $weights */
    public function acquire(ExecutionLease $lease, int $capacity, array $weights, int $agingSeconds): bool
    {
        CallerTransaction::require('Proxy admission');
        $id = $lease->workId->value->value;
        $work = LedgerRow::one("SELECT proxy_owner_generation, proxy_wait_since FROM prc_process_work
            WHERE id=? AND generation=? AND owner_token=? AND state='".WorkState::Running->value."' AND lease_until>clock_timestamp()
            FOR NO KEY UPDATE", [$id, $lease->generation, $lease->token->value]) ?? throw LeaseLost::forWork($id);
        if ($work->nullableInt('proxy_owner_generation') === $lease->generation) {
            return true;
        }
        if ($work->nullableString('proxy_wait_since') === null) {
            DB::update('UPDATE prc_process_work SET proxy_wait_since=clock_timestamp() WHERE id=?', [$id]);
        }
        // Сериализуем только решение о выдаче. Сеть и ожидание слота выполняются вне транзакции.
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('prc_proxy_pool',0))");
        $pool = self::pool();
        $decision = LedgerRow::one(<<<SQL
            {$pool}, eligible AS (
                SELECT w.id FROM waiting w
                WHERE w.id=? OR w.updated_at > clock_timestamp() - interval '30 seconds'
                ORDER BY w.proxy_wait_since - coalesce((?::jsonb ->> w.stage)::integer,0)
                    * ?::integer * interval '1 second', w.proxy_wait_since, w.id
                LIMIT greatest(0, ?::integer - (SELECT count(*) FROM held))
            ), granted AS (
                UPDATE prc_process_work SET proxy_owner_generation=generation, proxy_wait_since=NULL
                WHERE id=? AND (id IN (SELECT id FROM eligible) OR id IN (SELECT id FROM held))
                RETURNING id
            )
            SELECT g.id IS NOT NULL AS granted, w.lease_until>clock_timestamp() AS live
            FROM prc_process_work w LEFT JOIN granted g ON g.id=w.id WHERE w.id=?
            SQL, [$id, json_encode($weights, JSON_THROW_ON_ERROR), $agingSeconds, $capacity, $id, $id]);
        // Пока ждали общий lock, срок аренды мог истечь даже у заблокированной нами строки.
        if ($decision === null || ! $decision->bool('live')) {
            throw LeaseLost::forWork($id);
        }

        return $decision->bool('granted');
    }

    /** @return list<LedgerRow> */
    public function status(): array
    {
        $pool = self::pool();

        return LedgerRow::all("{$pool}, pool AS (
            SELECT stage, NULL::timestamptz AS queued FROM held
            UNION ALL
            SELECT stage, proxy_wait_since FROM waiting
            WHERE updated_at > clock_timestamp() - interval '30 seconds'
        ) SELECT stage, count(*) FILTER (WHERE queued IS NULL) AS occupied,
            count(queued) AS waiting, coalesce(extract(epoch FROM clock_timestamp()-min(queued))::bigint,0) AS oldest_seconds
            FROM pool GROUP BY stage ORDER BY stage");
    }
}
