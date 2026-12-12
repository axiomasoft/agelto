<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

final class ProxyPoolRepository
{
    /** Слот принадлежит поколению work. После передачи браузеру слот удерживает задача BrowseHub. */
    private static function holders(): string
    {
        $tasks = SchemaTables::table('tasks');

        return "SELECT id, stage FROM prc_process_work
            WHERE proxy_owner_generation IS NOT NULL AND proxy_owner_generation=generation
              AND state='running' AND lease_until>clock_timestamp()
            UNION
            SELECT w.id, w.stage FROM prc_browsehub_task_links l
            JOIN {$tasks} t ON t.id=l.task_id
            JOIN prc_process_work w ON w.id=l.work_id
            WHERE l.is_active AND (t.status='pending' OR (t.status='leased' AND t.lease_until>clock_timestamp()))";
    }

    /** @param array<string,int> $weights */
    public function acquire(ExecutionLease $lease, int $capacity, array $weights, int $agingSeconds): bool
    {
        CallerTransaction::require('Proxy admission');
        $id = $lease->workId->value->value;
        $work = LedgerRow::one("SELECT proxy_owner_generation, proxy_wait_since FROM prc_process_work
            WHERE id=? AND generation=? AND owner_token=? AND state='running' AND lease_until>clock_timestamp()
            FOR NO KEY UPDATE", [$id, $lease->generation, $lease->token->value]) ?? throw LeaseLost::forWork($id);
        if ($work->nullableInt('proxy_owner_generation') === $lease->generation) {
            return true;
        }
        if ($work->nullableString('proxy_wait_since') === null) {
            DB::update('UPDATE prc_process_work SET proxy_wait_since=clock_timestamp() WHERE id=?', [$id]);
        }
        // Сериализуем только решение о выдаче. Сеть и ожидание слота выполняются вне транзакции.
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('prc_proxy_pool',0))");
        $holders = self::holders();
        $granted = LedgerRow::one(<<<SQL
            WITH held AS MATERIALIZED ({$holders}), eligible AS (
                SELECT w.id FROM prc_process_work w
                WHERE w.proxy_wait_since IS NOT NULL
                  AND (w.id=? OR w.updated_at > clock_timestamp() - interval '30 seconds')
                  AND NOT EXISTS (SELECT 1 FROM held h WHERE h.id=w.id)
                ORDER BY w.proxy_wait_since - coalesce((?::jsonb ->> w.stage)::integer,0)
                    * ?::integer * interval '1 second', w.proxy_wait_since, w.id
                LIMIT greatest(0, ?::integer - (SELECT count(*) FROM held))
            )
            UPDATE prc_process_work SET proxy_owner_generation=generation, proxy_wait_since=NULL
            WHERE id=? AND (id IN (SELECT id FROM eligible) OR id IN (SELECT id FROM held))
            RETURNING id
            SQL, [$id, json_encode($weights, JSON_THROW_ON_ERROR), $agingSeconds, $capacity, $id]);

        return $granted !== null;
    }

    /** @return list<LedgerRow> */
    public function status(): array
    {
        $holders = self::holders();

        return LedgerRow::all("WITH held AS ({$holders}), pool AS (
            SELECT stage, NULL::timestamptz AS queued FROM held
            UNION ALL
            SELECT stage, proxy_wait_since FROM prc_process_work WHERE proxy_wait_since IS NOT NULL
        ) SELECT stage, count(*) FILTER (WHERE queued IS NULL) AS occupied,
            count(queued) AS waiting, coalesce(extract(epoch FROM clock_timestamp()-min(queued))::bigint,0) AS oldest_seconds
            FROM pool GROUP BY stage ORDER BY stage");
    }
}
