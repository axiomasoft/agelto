<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Dto\Procurement\Process\Authority\CohortKey;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Process\LeaseLost;
use App\Exceptions\Procurement\Process\ProxySlotUnavailable;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use BrowseHub\Database\SchemaTables;
use BrowseHub\Domain\Enums\TaskStatus;
use Illuminate\Support\Facades\DB;

/** Один снимок владельцев и очереди для допуска и диагностики. */
final class ProxySlotLedger
{
    private static function snapshot(): string
    {
        $tasks = SchemaTables::table('tasks');

        $cohortKeyManual = CohortKey::MANUAL;
        $scopeSystem = ScopeKind::System->value;
        $controlModePaused = ControlMode::Paused->value;
        $intentActive = IntentState::Active->value;
        $deferProxyWait = DeferralReason::ProxyWait->value;
        $workDeferred = WorkState::Deferred->value;
        $workAdmitted = WorkState::Admitted->value;
        $workRunning = WorkState::Running->value;
        $scopeDocuments = ScopeKind::Documents->value;
        $scopeAcquisition = ScopeKind::Acquisition->value;
        $stageStatusRefresh = StageCode::StatusRefresh->value;
        $stageDetail = StageCode::Detail->value;
        $stageListing = StageCode::Listing->value;
        $taskLeased = TaskStatus::Leased->value;
        $taskPending = TaskStatus::Pending->value;

        return <<<SQL
            WITH observed AS MATERIALIZED (SELECT clock_timestamp() AS at),
            browser AS MATERIALIZED (
                SELECT l.work_id AS id, w.stage, 'bh_' || t.status AS holder, t.route_pool_key
                FROM prc_browsehub_task_links l
                JOIN {$tasks} t ON t.id=l.task_id
                JOIN prc_process_work w ON w.id=l.work_id
                WHERE l.is_active AND (t.status='{$taskPending}'
                    OR (t.status='{$taskLeased}' AND t.lease_until>(SELECT at FROM observed)))
            ), held AS MATERIALIZED (
                SELECT * FROM browser
                UNION ALL
                SELECT w.id, w.stage, 'running_attempt', NULL FROM prc_process_work w
                WHERE w.proxy_owner_generation IS NOT NULL AND w.proxy_owner_generation=w.generation
                  AND w.state='{$workRunning}' AND w.lease_until>(SELECT at FROM observed)
                  AND NOT EXISTS (SELECT FROM browser b WHERE b.id=w.id)
            ), waiting AS (
                SELECT w.id,w.stage,w.state,w.proxy_wait_since,w.cohort_key,p.code AS platform
                FROM prc_process_work w
                LEFT JOIN prc_platforms p ON p.id=w.platform_id
                CROSS JOIN LATERAL (SELECT CASE WHEN w.stage IN ('{$stageListing}','{$stageDetail}','{$stageStatusRefresh}')
                    THEN '{$scopeAcquisition}' ELSE '{$scopeDocuments}' END AS purpose) scope
                WHERE w.proxy_wait_since IS NOT NULL
                  AND ((w.state='{$workRunning}' AND w.lease_until>(SELECT at FROM observed))
                    OR (w.state='{$workAdmitted}' AND w.dispatch_claim_until>(SELECT at FROM observed))
                    OR (w.state='{$workDeferred}' AND w.reason_code='{$deferProxyWait}'))
                  AND NOT EXISTS (SELECT FROM held h WHERE h.id=w.id)
                  AND (w.intent_id IS NULL OR EXISTS (SELECT FROM prc_operation_intents i WHERE i.id=w.intent_id AND i.state='{$intentActive}'))
                  AND NOT EXISTS (SELECT FROM prc_control_scopes c WHERE c.desired_mode='{$controlModePaused}'
                    AND c.scope_key IN ('{$scopeSystem}',scope.purpose,scope.purpose||':stage:'||w.stage,
                        scope.purpose||':'||CASE WHEN w.cohort_key='{$cohortKeyManual}' THEN 'cohort:manual' ELSE w.cohort_key END))
            )
            SQL;
    }

    /** Возвращает true при повторном чтении той же попыткой. */
    public function lock(ExecutionLease $lease): bool
    {
        CallerTransaction::require('Proxy admission');
        $id = $lease->workId->value->value;
        $row = LedgerRow::one("SELECT proxy_owner_generation, proxy_wait_since FROM prc_process_work
            WHERE id=? AND generation=? AND owner_token=? AND stage=? AND state='".WorkState::Running->value."'
              AND lease_until>clock_timestamp() FOR NO KEY UPDATE",
            [$id, $lease->generation, $lease->token->value, $lease->stage->value]) ?? throw LeaseLost::forWork($id);
        if ($row->nullableInt('proxy_owner_generation') === $lease->generation) {
            // До финализации старого адаптера ссылка уже может владеть передачей.
            $this->assertLive($lease);
            if (LedgerRow::one('SELECT task_id FROM prc_browsehub_task_links WHERE work_id=? AND is_active', [$id]) !== null) {
                throw new ProxySlotUnavailable;
            }

            return true;
        }
        if ($row->nullableString('proxy_wait_since') === null) {
            DB::update('UPDATE prc_process_work SET proxy_wait_since=clock_timestamp() WHERE id=?', [$id]);
        }
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('prc_proxy_pool',0))");

        return false;
    }

    public function assertLive(ExecutionLease $lease): void
    {
        $id = $lease->workId->value->value;
        LedgerRow::one("SELECT id FROM prc_process_work WHERE id=? AND generation=? AND owner_token=?
            AND state='".WorkState::Running->value."' AND lease_until>clock_timestamp()",
            [$id, $lease->generation, $lease->token->value]) ?? throw LeaseLost::forWork($id);
    }

    /**
     * @param  array<string,int>  $weights
     * @return \Generator<int, LedgerRow>
     */
    public function ranked(array $weights, int $aging): \Generator
    {
        $pool = self::snapshot();

        // Только работа с действующей арендой может запросить слот. Для deferred и admitted
        // сохраняем возраст в status и учитываем его при ранжировании после claim.
        $workRunning = WorkState::Running->value;

        return LedgerRow::cursor(<<<SQL
            {$pool}, demand AS (
                SELECT id,stage,holder,route_pool_key,NULL AS platform,NULL::timestamptz AS queued FROM held
                UNION ALL
                SELECT id,stage,NULL,NULL,coalesce(platform,split_part(cohort_key,':',2)),proxy_wait_since
                FROM waiting WHERE state='{$workRunning}'
            )
            SELECT * FROM demand ORDER BY queued - coalesce((?::jsonb ->> stage)::integer,0)
                * ?::integer * interval '1 second' NULLS FIRST, queued, id
            SQL, [json_encode($weights, JSON_THROW_ON_ERROR), $aging]);
    }

    public function grant(ExecutionLease $lease): void
    {
        $id = $lease->workId->value->value;
        if (DB::update("UPDATE prc_process_work SET proxy_owner_generation=generation,proxy_wait_since=NULL
            WHERE id=? AND generation=? AND owner_token=? AND state='".WorkState::Running->value."' AND lease_until>clock_timestamp()",
            [$id, $lease->generation, $lease->token->value]) !== 1) {
            throw LeaseLost::forWork($id);
        }
    }

    public function handOff(ExecutionLease $lease, string $taskId): void
    {
        $id = $lease->workId->value->value;
        if (DB::update("UPDATE prc_process_work w SET proxy_owner_generation=NULL
            WHERE w.id=? AND w.proxy_owner_generation=w.generation AND w.generation=? AND w.owner_token=?
              AND w.state='".WorkState::Running->value."' AND w.lease_until>clock_timestamp()
              AND EXISTS (SELECT FROM prc_browsehub_task_links l WHERE l.work_id=w.id AND l.is_active AND l.task_id=?)",
            [$id, $lease->generation, $lease->token->value, $taskId]) !== 1) {
            throw LeaseLost::forWork($id);
        }
    }

    /** @return list<LedgerRow> */
    public function status(): array
    {
        $pool = self::snapshot();

        return LedgerRow::all(<<<SQL
            {$pool}, demand AS (
                SELECT stage,holder,NULL::timestamptz AS queued FROM held
                UNION ALL SELECT stage,NULL,proxy_wait_since FROM waiting
            )
            SELECT stage,count(holder) AS occupied,
                count(*) FILTER (WHERE holder='running_attempt') AS running_attempt,
                count(*) FILTER (WHERE holder='bh_pending') AS bh_pending,
                count(*) FILTER (WHERE holder='bh_leased') AS bh_leased,
                count(queued) AS waiting,coalesce(extract(epoch FROM (SELECT at FROM observed)-min(queued))::bigint,0) AS oldest_seconds
            FROM demand GROUP BY stage ORDER BY stage
            SQL);
    }
}
