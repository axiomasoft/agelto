<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\BudgetReservationState;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ProviderReceiptState;
use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Process\Core\RecoveryNamespace;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryState;
use App\Enums\Procurement\Process\Outcomes\RecoveryOutcome;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Projection\RecoveryQueryRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\ReceiptUnavailable;
use Illuminate\Support\Facades\DB;

/** Runtime rows are keyed by work and exact physical call, without an expiry. */
final readonly class ProviderRecoverySchedule
{
    private const string EVIDENCE = <<<'SQL'
        encode(sha256(convert_to(jsonb_build_array(
            w.generation,w.checkpoint_seq,w.checkpoint->'provider_recovery_plan',
            m.physical_call_id,m.attempt_id,q.logical_request_id,q.state,q.request_epoch,q.consumer_correlation_id,
            c.outcome,c.receipt_state,c.receipt_id,c.cost_actual,c.charge_evidence,b.id,b.state,b.upper_bound,b.settled_amount
        )::text,'UTF8')),'hex')
        SQL;

    private const string JOINS = <<<'SQL'
        LEFT JOIN prc_analysis_llm_requests m ON m.work_id=w.id AND m.recovery_active
        LEFT JOIN llm_provider_calls c ON c.physical_call_id=m.physical_call_id
        LEFT JOIN llm_provider_requests q ON q.logical_request_id=m.logical_request_id
        LEFT JOIN llm_budget_reservations b ON b.id=c.reservation_id AND b.operation_id=c.physical_call_id
        LEFT JOIN llm_async_operations a ON a.physical_call_id=c.physical_call_id
        LEFT JOIN prc_direct_batch_items i ON i.physical_call_id=c.physical_call_id
        SQL;

    public function __construct(
        private AuthorityRepository $authority,
        private RecoveryQueryRepository $queries,
        private ProcessPolicy $policy,
    ) {}

    /**
     * An unchanged missing-linkage row owns its deadline. New evidence bypasses that deadline.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function blocked(int $limit, ?array &$cursor): array
    {
        $joins = self::JOINS;
        $missing = self::missingPredicate();
        $hash = self::EVIDENCE;
        $recoveryCold = ProviderRecoveryState::Cold->value;
        $blockedProviderResultUnknown = BlockedReason::ProviderResultUnknown->value;
        $workBlocked = WorkState::Blocked->value;
        $recoveryNamespacePlan = RecoveryNamespace::ProviderRecoveryPlan->value;
        $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;
        $missingLinkageReason = MissingLinkage::REASON;
        $rows = LedgerRow::all(<<<SQL
            WITH candidates AS (
                SELECT w.id, w.provider_recovery_due_at, s.payload,
                    CASE WHEN s.payload->>'reason_code'='{$missingLinkageReason}'
                        AND (s.payload->>'resolver_version')::int=?
                        AND {$missing} AND s.payload->>'evidence_hash'={$hash}
                    THEN (s.payload->>'next_check_at')::timestamptz END AS scheduled
                FROM prc_process_work w
                LEFT JOIN prc_work_runtime_states s ON s.work_id=w.id AND s.namespace='{$recoveryNamespace}'
                    AND s.state_key=w.checkpoint->'{$recoveryNamespacePlan}'->>'physical_call_id'
                {$joins}
                WHERE w.state='{$workBlocked}' AND w.reason_code='{$blockedProviderResultUnknown}'
                    AND w.provider_recovery_due_at<=clock_timestamp()
            ), due AS (
                SELECT id, coalesce(scheduled,provider_recovery_due_at) AS deadline,
                    coalesce(scheduled IS NOT NULL AND payload->>'mode'='{$recoveryCold}',false) AS cold
                FROM candidates WHERE scheduled IS NULL OR scheduled<=clock_timestamp()
            ), ranked AS (
                SELECT *, row_number() OVER (PARTITION BY cold ORDER BY
                    NOT cold AND coalesce((deadline,id)<=(?::timestamptz,?::uuid),false),deadline,id) AS position
                FROM due
            )
            SELECT id,deadline::text AS cursor_sort,cold FROM ranked
            ORDER BY CASE WHEN NOT cold AND position<=20 THEN 0 WHEN cold AND position<=5 THEN 1
                WHEN NOT cold THEN 2 ELSE 3 END,position LIMIT ?
            SQL, [MissingLinkage::VERSION, $cursor['sort'] ?? null, $cursor['id'] ?? null, $limit]);

        $cursor = null;
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = new WorkId(new ProcessUuid($row->string('id')));
            if (count($rows) === $limit && ! $row->bool('cold')) {
                $cursor = ['sort' => $row->string('cursor_sort'), 'id' => $row->string('id')];
            }
        }

        return $ids;
    }

    /** Caller owns the recovery transaction. Only handle a matching, still-due unresolved call. */
    public function deferLocked(AuthoritySnapshot $snapshot, ProviderRecoveryPlan $finding, int $seq): bool
    {
        if ($finding->mode !== ProviderRecoveryMode::BlockedUnknown || $finding->receipt !== null || $finding->recoveryExpired) {
            return false;
        }
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: true);
        if (! $prefix instanceof LockedPrefix || $prefix->group !== null || $prefix->members !== []
            || $prefix->work->string('state') !== WorkState::Blocked->value || $prefix->work->int('checkpoint_seq') !== $seq) {
            return false;
        }
        $pinned = $this->queries->pinnedPlan($prefix->work)['plan'] ?? null;
        if ($pinned === null || $pinned->mode !== ProviderRecoveryMode::BlockedUnknown || $pinned->receipt !== null
            || ! RecoveryQueryRepository::sameOperation($pinned, $finding) || $finding->expectedInputHash != $snapshot->inputHash) {
            return false;
        }
        $row = $this->evidence($snapshot->workId, $finding);
        if ($row === null) {
            return false;
        }
        ProviderEvidenceRetention::protectLocked($finding->physicalCallId->value);
        if ($row->bool('waiting')) {
            return true;
        }

        // A synchronous wire must fit into the stage slice, and has no webhook delivery window.
        $slice = $this->policy->sliceSeconds($snapshot->handler->stage);
        $policy = new MissingLinkage($row->int('stable') + 1, $row->int('age'),
            max(900, 2 * $slice));
        $mode = $policy->cold() ? ProviderRecoveryState::Cold->value : ProviderRecoveryState::Active->value;
        $id = $snapshot->workId->value->value;
        $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;
        DB::statement(<<<SQL
            INSERT INTO prc_work_runtime_states(work_id,namespace,state_key,payload,created_at,updated_at)
            VALUES (?,'{$recoveryNamespace}',?,jsonb_build_object(
                'first_unknown_at',?::timestamptz,'first_unknown_estimated',?::boolean,
                'observed_at',?::timestamptz,'last_progress_at',?::timestamptz,
                'last_checked_at',clock_timestamp(),'resolver_version',?::int,
                'evidence_hash',?::text,'mode',?::text,'reason_code',?::text,
                'checks_total',?::int,'checks_since_progress',?::int,
                'next_check_at',clock_timestamp()+make_interval(secs=>?)),
                clock_timestamp(),clock_timestamp())
            ON CONFLICT(work_id,namespace,state_key) DO UPDATE SET
                payload=excluded.payload || jsonb_build_object('history',
                    coalesce(prc_work_runtime_states.payload->'history','[]'::jsonb) ||
                    CASE WHEN prc_work_runtime_states.payload->>'mode' IS DISTINCT FROM excluded.payload->>'mode'
                        THEN jsonb_build_array(jsonb_build_object('mode',excluded.payload->>'mode',
                            'reason',excluded.payload->>'reason_code','at',clock_timestamp()))
                        ELSE '[]'::jsonb END),updated_at=clock_timestamp()
            SQL, [$id, $finding->physicalCallId->value, $row->string('first_unknown'), $row->bool('estimated'),
            $row->string('observed'), $row->string('progress'), MissingLinkage::VERSION, $row->string('hash'),
            $mode, MissingLinkage::REASON, $row->int('total') + 1, $policy->checks, $policy->delay($id)]);

        return true;
    }

    public function recordOutcomeLocked(WorkId $work, ProviderRecoveryPlan $plan, int $seq, RecoveryOutcome $outcome, ?DependencyUnavailable $failure): void
    {
        $physical = $plan->physicalCallId->value;
        if ($outcome === RecoveryOutcome::Recovered) {
            $recoveryLost = ProviderRecoveryState::Lost->value;
            $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;
            DB::update(<<<SQL
                UPDATE prc_work_runtime_states SET payload=payload || jsonb_build_object(
                    'mode','resolved','next_check_at',NULL,'last_progress_at',clock_timestamp()),
                    updated_at=clock_timestamp()
                WHERE work_id=? AND namespace='{$recoveryNamespace}' AND state_key=? AND payload->>'mode'<>'{$recoveryLost}'
                SQL, [$work->value->value, $physical]);

            return;
        }
        if ($outcome !== RecoveryOutcome::Skipped) {
            return;
        }
        // Never change a newer plan or a concurrently closed call, even when inspection failed.
        $blockedProviderResultUnknown = BlockedReason::ProviderResultUnknown->value;
        $workBlocked = WorkState::Blocked->value;
        $recoveryNamespacePlan = RecoveryNamespace::ProviderRecoveryPlan->value;
        $workSuperseded = WorkState::Superseded->value;
        $workCancelled = WorkState::Cancelled->value;
        $owner = LedgerRow::one(<<<SQL
            SELECT w.id FROM prc_process_work w JOIN prc_analysis_llm_requests m ON m.work_id=w.id
            WHERE w.id=? AND w.checkpoint_seq=? AND w.state IN ('{$workBlocked}','{$workCancelled}','{$workSuperseded}')
                AND m.recovery_active AND m.physical_call_id=?
                AND w.checkpoint->'{$recoveryNamespacePlan}'->>'physical_call_id'=m.physical_call_id::text
                AND (w.state<>'{$workBlocked}' OR w.reason_code='{$blockedProviderResultUnknown}')
            FOR NO KEY UPDATE OF w SKIP LOCKED
            SQL, [$work->value->value, $seq, $physical]);
        if ($owner === null) {
            return;
        }
        ProviderEvidenceRetention::protectLocked($physical);
        if ($failure === null) {
            $joins = self::JOINS;
            $missing = self::missingPredicate();
            $hash = self::EVIDENCE;
            $missingLinkageReason = MissingLinkage::REASON;
            $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;
            $recoveryActive = ProviderRecoveryState::Active->value;
            DB::update(<<<SQL
                UPDATE prc_work_runtime_states s SET payload=payload || jsonb_build_object(
                    'mode','{$recoveryActive}','reason_code','evidence_changed','checks_since_progress',0,
                    'last_progress_at',clock_timestamp()),updated_at=clock_timestamp()
                WHERE work_id=? AND namespace='{$recoveryNamespace}' AND state_key=? AND payload->>'reason_code'='{$missingLinkageReason}'
                    AND NOT EXISTS (SELECT FROM prc_process_work w {$joins}
                        WHERE w.id=s.work_id AND {$missing} AND s.payload->>'evidence_hash'={$hash})
                SQL, [$work->value->value, $physical]);

            return;
        }
        $cause = $failure->getPrevious();
        $reason = $cause instanceof ReceiptUnavailable && $cause->getMessage() === 'Pinned receipt object missing.'
            ? 'payload_lost' : 'inspect_failed';
        $recoveryActive = ProviderRecoveryState::Active->value;
        $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;
        DB::statement(<<<SQL
            INSERT INTO prc_work_runtime_states(work_id,namespace,state_key,payload,created_at,updated_at)
            VALUES (?,'{$recoveryNamespace}',?,jsonb_build_object('mode','{$recoveryActive}','reason_code',?::text,
                'last_checked_at',clock_timestamp()),clock_timestamp(),clock_timestamp())
            ON CONFLICT(work_id,namespace,state_key) DO UPDATE SET
                payload=prc_work_runtime_states.payload || excluded.payload,updated_at=clock_timestamp()
            SQL, [$work->value->value, $physical, $reason]);
    }

    public function evidence(WorkId $work, ProviderRecoveryPlan $plan): ?LedgerRow
    {
        $joins = self::JOINS;
        $missing = self::missingPredicate();
        $hash = self::EVIDENCE;

        $missingLinkageReason = MissingLinkage::REASON;
        $blockedProviderResultUnknown = BlockedReason::ProviderResultUnknown->value;
        $workBlocked = WorkState::Blocked->value;
        $recoveryNamespace = RecoveryNamespace::ProviderRecovery->value;

        return LedgerRow::one(<<<SQL
            WITH facts AS (
                SELECT s.payload AS p, {$hash} AS hash, c.send_claimed_at, t.occurred_at,
                    clock_timestamp() AS checked
                FROM prc_process_work w
                {$joins}
                LEFT JOIN prc_work_runtime_states s ON s.work_id=w.id AND s.namespace='{$recoveryNamespace}'
                    AND s.state_key=c.physical_call_id::text
                LEFT JOIN prc_process_transitions t ON t.work_id=w.id AND t.entity_seq=w.transition_seq
                    AND t.reason_code='{$blockedProviderResultUnknown}' AND t.occurred_at>=c.send_claimed_at
                WHERE w.id=? AND c.physical_call_id=? AND q.logical_request_id=? AND q.request_epoch=?
                    AND w.state='{$workBlocked}' AND w.reason_code='{$blockedProviderResultUnknown}'
                    AND w.provider_recovery_due_at<=clock_timestamp() AND {$missing}
            ), observation AS (
                SELECT *, coalesce((p->>'observed_at')::timestamptz,occurred_at,checked) AS observed,
                    coalesce(p->>'evidence_hash'=hash AND (p->>'resolver_version')::int=?
                        AND p->>'reason_code'='{$missingLinkageReason}',false) AS unchanged FROM facts
            )
            SELECT hash,coalesce((p->>'first_unknown_at')::timestamptz,occurred_at,send_claimed_at)::text AS first_unknown,
                coalesce((p->>'first_unknown_estimated')::boolean,occurred_at IS NULL) AS estimated,
                observed::text, floor(extract(epoch FROM checked-observed))::int AS age,
                coalesce((p->>'checks_total')::int,0) AS total,
                CASE WHEN unchanged THEN (p->>'checks_since_progress')::int ELSE 0 END AS stable,
                CASE WHEN unchanged THEN p->>'last_progress_at' ELSE checked::text END AS progress,
                unchanged AND (p->>'next_check_at')::timestamptz>checked AS waiting
            FROM observation
            SQL, [$work->value->value, $plan->physicalCallId->value, $plan->logicalRequestId->value,
            $plan->requestEpoch, MissingLinkage::VERSION]);
    }

    // AgentHub can look up a job by physical id. Never infer absence of that key from a missing async row.
    private static function missingPredicate(): string
    {
        $agentHub = BuiltinProvider::AgentHub->value;
        $recoveryPlan = RecoveryNamespace::ProviderRecoveryPlan->value;
        $outcomeUnknown = ReceiptOutcome::Unknown->value;
        $receiptUnknown = ProviderReceiptState::Unknown->value;
        $requestUnknown = ProviderRequestState::Unknown->value;
        $abandoned = ProviderRequestState::AbandonedUnknown->value;
        $settled = BudgetReservationState::Settled->value;
        $released = BudgetReservationState::Released->value;

        return <<<SQL
            m.recovery_active AND m.expected_input_hash=w.input_hash
            AND m.physical_call_id::text=w.checkpoint->'{$recoveryPlan}'->>'physical_call_id'
            AND c.logical_request_id=m.logical_request_id AND c.owner_attempt_id=m.attempt_id
            AND c.request_epoch=q.request_epoch AND m.recipe_hash=q.recipe_hash
            AND c.send_claimed_at IS NOT NULL AND c.outcome='{$outcomeUnknown}'
            AND c.receipt_state='{$receiptUnknown}' AND c.receipt_hash IS NULL
            AND q.state IN ('{$requestUnknown}','{$abandoned}') AND q.idempotency_key IS NULL
            AND q.consumer_correlation_id=w.id::text
            AND q.context_json->>'provider'<>'{$agentHub}'
            AND a.physical_call_id IS NULL AND i.physical_call_id IS NULL
            AND b.state IN ('{$settled}','{$released}')
            AND (b.upper_bound=0 OR b.settled_amount>0 OR c.cost_actual=0)
            SQL;
    }
}
