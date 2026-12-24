<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\ScopeDefinition;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Dto\Procurement\Process\Provider\ProviderRecoveryPlan;
use App\Enums\Llm\AsyncPollError;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\Execution\RuntimeNamespace;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\RecoveryNamespace;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use ControLlm\Domain\Enums\LlmAccountStatus;

/**
 * Candidate selectors, bounded cursor pagination и read/hydration helpers для RecoveryRepository.
 */
final readonly class RecoveryQueryRepository
{
    public function __construct(
        private StageRegistry $registry,
        private ProcessPolicy $policy,
    ) {}

    /**
     * Expired running: lease истёк минимум 2 s назад; locked решение — lease_until <= now.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function expiredRunning(int $limit, ?array &$cursor = null): array
    {
        return $this->selectWorkIds(
            where: "state = '".WorkState::Running->value."' AND lease_until < clock_timestamp() - interval '2 seconds'",
            sortColumn: 'lease_until',
            bindings: [],
            limit: $limit,
            cursor: $cursor,
        );
    }

    /**
     * Admitted с истёкшей delivery либо под committed pause/held executing handler.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function admittedCandidates(int $limit, ?array &$cursor = null): array
    {
        [$control, $controlBindings] = $this->controlPredicate();
        [$groupDeadline, $deadlineBindings] = $this->groupDeadlineExpiredPredicate();

        return $this->selectWorkIds(
            where: "state = '".WorkState::Admitted->value."' AND (dispatch_claim_until <= clock_timestamp() OR {$groupDeadline} OR {$control})",
            sortColumn: 'dispatch_claim_until',
            bindings: [...$deadlineBindings, ...$controlBindings],
            limit: $limit,
            cursor: $cursor,
        );
    }

    /**
     * Blocked(paused|handler_hold), чьи scopes сейчас не paused и executing handler не held.
     * Pause/held-пары исключены в SQL, поэтому постоянно paused work не занимает batch.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function releasableBlocked(int $limit, ?array &$cursor = null): array
    {
        [$control, $bindings] = $this->controlPredicate();

        return $this->selectWorkIds(
            where: "state = '".WorkState::Blocked->value."' AND reason_code IN ('".BlockedReason::Paused->value."', '".BlockedReason::HandlerHold->value."') AND NOT ({$control}) AND NOT ({$this->unavailableCatalogAccountPredicate()})",
            sortColumn: 'updated_at',
            bindings: $bindings,
            limit: $limit,
            cursor: $cursor,
        );
    }

    public function blockedByUnavailableCatalogAccount(WorkId $workId): bool
    {
        return LedgerRow::one(
            "SELECT 1 AS blocked FROM prc_process_work WHERE id = ? AND state = '".WorkState::Blocked->value."' AND ({$this->unavailableCatalogAccountPredicate()})",
            [$workId->value->value],
        ) !== null;
    }

    private function unavailableCatalogAccountPredicate(): string
    {
        $llmAccountStatusActive = LlmAccountStatus::Active->value;
        $roleDefault = AnalysisRunRole::Default->value;
        $stageScreening = StageCode::Screening->value;
        $namespaceRunColumnMapperContext = RuntimeNamespace::LlmRunColumnMapperContext->value;
        $namespaceRunExtractionContext = RuntimeNamespace::LlmRunExtractionContext->value;
        $stageExtraction = StageCode::Extraction->value;
        $namespaceWorkEscalatedContext = RuntimeNamespace::LlmWorkEscalatedContext->value;
        $namespaceWorkFailover = RuntimeNamespace::LlmWorkFailover->value;
        $blockedPaused = BlockedReason::Paused->value;

        return "(prc_process_work.reason_code = '{$blockedPaused}'
            AND prc_process_work.stage IN ('{$stageScreening}', '{$stageExtraction}')
            AND EXISTS (
                WITH pinned AS (
                    SELECT ctx
                    FROM (
                        SELECT 1 AS ord, (wrs.payload->'context') AS ctx, wrs.updated_at AS ts
                        FROM prc_work_runtime_states wrs
                        WHERE wrs.work_id = prc_process_work.id
                          AND wrs.namespace = '{$namespaceWorkFailover}'
                        UNION ALL
                        SELECT 2 AS ord, wrs.payload AS ctx, wrs.updated_at AS ts
                        FROM prc_work_runtime_states wrs
                        WHERE wrs.work_id = prc_process_work.id
                          AND wrs.namespace = '{$namespaceWorkEscalatedContext}'
                        UNION ALL
                        SELECT 3 AS ord, q.context_json AS ctx, COALESCE(c.sent_at, c.send_claimed_at, to_timestamp(0)) AS ts
                        FROM prc_analysis_llm_requests alr
                        JOIN llm_provider_requests q ON q.logical_request_id = alr.logical_request_id
                        JOIN llm_provider_calls c ON c.physical_call_id = alr.physical_call_id
                        WHERE alr.work_id = prc_process_work.id
                        UNION ALL
                        SELECT 4 AS ord, ars.payload AS ctx, ars.updated_at AS ts
                        FROM prc_analysis_runs r
                        JOIN prc_analysis_run_states ars ON ars.analysis_run_id = r.id
                        WHERE (
                            r.id = prc_process_work.analysis_run_id
                            OR r.id = (SELECT aw.run_id FROM prc_analysis_windows aw WHERE aw.id = prc_process_work.analysis_window_id)
                            OR (prc_process_work.stage = '{$stageScreening}' AND r.run_role = '{$roleDefault}' AND r.document_version_id = prc_process_work.document_version_id
                                AND EXISTS (SELECT 1 FROM prc_document_versions v WHERE v.id = prc_process_work.document_version_id AND v.current_analysis_run_id = r.id))
                        )
                          AND ars.namespace = CASE WHEN prc_process_work.stage = '{$stageExtraction}' THEN '{$namespaceRunExtractionContext}' ELSE '{$namespaceRunColumnMapperContext}' END
                        UNION ALL
                        SELECT 5 AS ord, (d.recipe_json->'llm') AS ctx, to_timestamp(0) AS ts
                        FROM prc_analysis_runs r
                        JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
                        WHERE (
                            r.id = prc_process_work.analysis_run_id
                            OR r.id = (SELECT aw.run_id FROM prc_analysis_windows aw WHERE aw.id = prc_process_work.analysis_window_id)
                            OR (prc_process_work.stage = '{$stageScreening}' AND r.run_role = '{$roleDefault}' AND r.document_version_id = prc_process_work.document_version_id
                                AND EXISTS (SELECT 1 FROM prc_document_versions v WHERE v.id = prc_process_work.document_version_id AND v.current_analysis_run_id = r.id))
                        )
                    ) candidates
                    WHERE ctx IS NOT NULL
                    ORDER BY ord ASC, ts DESC
                    LIMIT 1
                )
                SELECT 1
                FROM pinned p
                JOIN llm_accounts a ON (
                    ((p.ctx->>'catalog_account_id') ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' AND a.id = (p.ctx->>'catalog_account_id')::uuid)
                    OR (COALESCE(p.ctx->>'catalog_account_id', '') = '' AND a.budget_account_id = (p.ctx->>'account')
                        AND EXISTS (SELECT 1 FROM llm_providers pr WHERE pr.id = a.provider_id AND pr.driver = (p.ctx->>'provider')))
                )
                WHERE (
                    NOT a.locally_enabled
                    OR NOT a.is_available_remote
                    OR a.status <> '{$llmAccountStatusActive}'
                    OR EXISTS (
                        SELECT 1
                        FROM llm_execution_targets t
                        JOIN llm_models m ON m.id = t.model_id
                        WHERE t.account_id = a.id
                          AND m.model_key = (p.ctx->>'model')
                          AND (NOT t.locally_enabled OR NOT t.is_available_remote)
                    )
                )
                AND NOT EXISTS (
                    SELECT 1
                    FROM llm_execution_targets t2
                    JOIN llm_accounts a2 ON a2.id = t2.account_id
                    JOIN llm_models m2 ON m2.id = t2.model_id
                    JOIN llm_providers pr2 ON pr2.id = a2.provider_id
                    WHERE m2.model_key = (p.ctx->>'model')
                      AND t2.account_id <> a.id
                      AND t2.locally_enabled
                      AND t2.is_available_remote
                      AND a2.locally_enabled
                      AND a2.is_available_remote
                      AND a2.status = '{$llmAccountStatusActive}'
                      AND pr2.is_active
                )
            ))";
    }

    /**
     * Terminal work с pinned provider plan. Due запрещён схемой, поэтому очередь — по
     * updated_at: reschedule переставляет в конец.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function cancelledProvider(int $limit, ?array &$cursor = null): array
    {
        $asyncPollErrorRecoveryTtlExpired = AsyncPollError::RecoveryTtlExpired->value;
        $recoveryNamespacePlan = RecoveryNamespace::ProviderRecoveryPlan->value;
        $workSuperseded = WorkState::Superseded->value;
        $workCancelled = WorkState::Cancelled->value;

        return $this->selectWorkIds(
            where: "state IN ('{$workCancelled}', '{$workSuperseded}')
                AND checkpoint->'{$recoveryNamespacePlan}'->>'variant' = 'provider'
                AND updated_at <= clock_timestamp()
                AND NOT EXISTS (
                    SELECT 1 FROM llm_async_operations op
                    WHERE op.physical_call_id::text = checkpoint->'{$recoveryNamespacePlan}'->>'physical_call_id'
                      AND op.last_error_code = '{$asyncPollErrorRecoveryTtlExpired}'
                      AND op.next_poll_at > clock_timestamp()
                )",
            sortColumn: 'updated_at',
            bindings: [],
            limit: $limit,
            cursor: $cursor,
        );
    }

    /**
     * selector: provider_recovery_due_at, а не lease_until/due_at; earliest-due fairness.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function blockedProvider(int $limit, ?array &$cursor = null): array
    {
        return $this->selectWorkIds(
            where: "state = '".WorkState::Blocked->value."' AND reason_code = '".BlockedReason::ProviderResultUnknown->value."' AND provider_recovery_due_at <= clock_timestamp()",
            sortColumn: 'provider_recovery_due_at',
            bindings: [],
            limit: $limit,
            cursor: $cursor,
        );
    }

    /**
     * Durable unchecked fault evidence: окно отсчитывается от finished_at кандидата, а не от now.
     *
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<array{attempt_id: string, work_id: string, handler_version: string, signature: string, finished_at: string, stage: StageCode}>
     */
    public function uncheckedFaults(int $limit, ?array &$cursor = null): array
    {
        $rows = $this->selectCursorRows(
            select: "SELECT a.id AS attempt_id, a.work_id::text AS work_id, a.handler_version, encode(a.fault_signature, 'hex') AS signature, a.finished_at::text AS finished_at, a.finished_at::text AS cursor_sort, w.stage
                     FROM prc_process_attempts a JOIN prc_process_work w ON w.id = a.work_id",
            where: 'a.fault_signature IS NOT NULL AND a.finished_at IS NOT NULL AND a.fault_policy_checked_at IS NULL',
            sortColumn: 'a.finished_at',
            idColumn: 'a.id',
            bindings: [],
            limit: $limit,
            cursor: $cursor,
        );
        $candidates = [];
        foreach ($rows as $row) {
            $candidates[] = [
                'attempt_id' => $row->string('attempt_id'),
                'work_id' => $row->string('work_id'),
                'handler_version' => $row->string('handler_version'),
                'signature' => $row->string('signature'),
                'finished_at' => $row->string('finished_at'),
                'stage' => StageCode::from($row->string('stage')),
            ];
        }

        return $candidates;
    }

    /**
     * Pinned provider plan и checkpoint_seq до locks: основа pre-read resolver. null — нет checkpoint.
     *
     * @return array{plan: ProviderRecoveryPlan|null, seq: int}|null
     */
    public function pinnedPlan(WorkId|LedgerRow $work): ?array
    {
        $row = $work instanceof LedgerRow ? $work : LedgerRow::one(
            'SELECT checkpoint::text AS checkpoint, checkpoint_schema_version, checkpoint_seq FROM prc_process_work WHERE id = ?',
            [$work->value->value],
        );
        if ($row === null) {
            return null;
        }
        $checkpoint = $row->nullableString('checkpoint');
        $seq = $row->int('checkpoint_seq');
        // Stage codec нужен только когда в envelope реально есть provider plan: reconcile process без
        // привязанных stage codecs не должен падать на обычном stage progress без provider recovery.
        $decoded = $checkpoint === null ? null : json_decode($checkpoint, true);
        $plan = is_array($decoded) && is_array($decoded[RecoveryNamespace::ProviderRecoveryPlan->value] ?? null) && ($decoded[RecoveryNamespace::ProviderRecoveryPlan->value]['variant'] ?? null) === 'provider'
            ? $this->registry->payloadCodec()->decodeCheckpoint(new VersionedPayload($checkpoint, $row->int('checkpoint_schema_version')))?->providerRecoveryPlan
            : null;

        return ['plan' => $plan instanceof ProviderRecoveryPlan ? $plan : null, 'seq' => $seq];
    }

    public function runningAttempt(WorkId $workId, int $generation): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id, handler_version FROM prc_process_attempts WHERE work_id = ? AND generation = ? AND finished_at IS NULL',
            [$workId->value->value, $generation],
        );
    }

    public function providerRecoveryDue(WorkId $workId): bool
    {
        $due = LedgerRow::one('SELECT provider_recovery_due_at <= clock_timestamp() AS due FROM prc_process_work WHERE id = ?', [$workId->value->value]);

        return $due !== null && $due->bool('due');
    }

    public function lockFaultAuthorities(StageCode $code, string $version): LedgerRow
    {
        $keys = array_map(static fn (ScopeDefinition $scope): string => $scope->key, $this->policy->stageScopes($code));
        sort($keys, SORT_STRING);
        $controls = LedgerRow::all(
            'SELECT id FROM prc_control_scopes WHERE scope_key IN ('.LedgerRow::placeholders(count($keys)).') ORDER BY scope_key COLLATE "C" FOR SHARE',
            $keys,
        );
        if (count($controls) !== count($keys)) {
            throw new \LogicException('Control scopes of the stage are not materialized: '.$code->value);
        }
        $hold = LedgerRow::one(
            'SELECT id, state FROM prc_process_handler_holds WHERE stage = ? AND handler_version = ? FOR UPDATE',
            [$code->value, $version],
        );
        if ($hold === null) {
            throw new \LogicException('Historical handler authority is missing: '.$code->value.':'.$version);
        }

        return $hold;
    }

    public function distinctFaultInputs(StageCode $code, string $version, string $signature, string $finishedAt, int $windowMinutes): int
    {
        return (LedgerRow::one(
            "SELECT count(DISTINCT w.input_hash) AS inputs
             FROM prc_process_attempts a JOIN prc_process_work w ON w.id = a.work_id
             WHERE w.stage = ? AND a.handler_version = ? AND a.fault_signature = decode(?, 'hex') AND a.finished_at IS NOT NULL
                AND a.finished_at <= ?::timestamptz AND a.finished_at >= ?::timestamptz - make_interval(mins => ?)",
            [$code->value, $version, $signature, $finishedAt, $finishedAt, $windowMinutes],
        ) ?? throw new \LogicException('Aggregate query always returns a row.'))->int('inputs');
    }

    public function holdReason(LockedPrefix $prefix): ?BlockedReason
    {
        return match (true) {
            ! $prefix->controlsEnabled => BlockedReason::Paused,
            ! $prefix->handlerHealthy => BlockedReason::HandlerHold,
            default => null,
        };
    }

    /** Metadata verified outside locks must still identify the exact pinned operation under locks. */
    public static function sameOperation(ProviderRecoveryPlan $pinned, ProviderRecoveryPlan $finding): bool
    {
        return $pinned->logicalRequestId->value === $finding->logicalRequestId->value
            && $pinned->physicalCallId->value === $finding->physicalCallId->value
            && $pinned->purpose === $finding->purpose
            && $pinned->expectedInputHash->hex === $finding->expectedInputHash->hex
            && $pinned->recipeHash->hex === $finding->recipeHash->hex
            && $pinned->requestEpoch === $finding->requestEpoch
            && $pinned->planVersion === $finding->planVersion;
    }

    /** Envelope сохраняет stage progress; работе без checkpoint даётся initial progress её codec. */
    public function envelope(AuthoritySnapshot $snapshot, ?WorkCheckpointEnvelope $current, ProviderRecoveryPlan|NoProviderRecovery $plan): VersionedPayload
    {
        $progress = $current->stageProgress ?? $this->registry->initialProgress($snapshot->handler->stage);

        return $this->registry->payloadCodec()->encodeCheckpoint(new WorkCheckpointEnvelope($progress, $plan));
    }

    /**
     * SQL-предикат work, чья control closure содержит paused scope либо чья executing handler
     * version held; 'FALSE' — если таких нет. Выводится из policy scope keys без сканирования prc_process_work.
     *
     * @return array{string, list<string>}
     */
    private function controlPredicate(): array
    {
        $paused = array_map(
            static fn (LedgerRow $row): string => $row->string('scope_key'),
            LedgerRow::all("SELECT scope_key FROM prc_control_scopes WHERE desired_mode = '".ControlMode::Paused->value."'"),
        );
        if (in_array(ScopeKind::System->value, $paused, true)) {
            return ['TRUE', []];
        }
        $pausedSet = array_fill_keys($paused, true);
        $held = $this->heldStages();
        $cohorts = $this->extractPausedCohorts($paused);
        $pairs = $this->collectPausedStageCohortPairs($pausedSet, $cohorts, $held);

        $conditions = [];
        $bindings = [];
        if ($held !== []) {
            $conditions[] = 'stage IN ('.LedgerRow::placeholders(count($held)).')';
            $bindings = [...$bindings, ...array_keys($held)];
        }
        if ($pairs !== []) {
            $conditions[] = '(stage, cohort_key) IN ('.implode(', ', array_fill(0, count($pairs), '(?, ?)')).')';
            foreach ($pairs as [$stage, $cohort]) {
                $bindings[] = $stage;
                $bindings[] = $cohort;
            }
        }

        return [$conditions === [] ? 'FALSE' : '('.implode(' OR ', $conditions).')', $bindings];
    }

    /** @return array<string, true> */
    private function heldStages(): array
    {
        $held = [];
        foreach (LedgerRow::all("SELECT stage, handler_version FROM prc_process_handler_holds WHERE state = '".HandlerEligibility::Held->value."'") as $row) {
            $code = StageCode::tryFrom($row->string('stage'));
            if ($code !== null && ($this->registry->handlerVersion($code) ?? $row->string('handler_version')) === $row->string('handler_version')) {
                $held[$code->value] = true;
            }
        }

        return $held;
    }

    /**
     * @param  list<string>  $paused
     * @return list<string>
     */
    private function extractPausedCohorts(array $paused): array
    {
        $cohorts = [];
        foreach ($paused as $scopeKey) {
            $cohort = $this->policy->cohortFromScopeKey($scopeKey);
            if ($cohort !== null) {
                $cohorts[] = $cohort;
            }
        }

        return array_values(array_unique($cohorts));
    }

    /**
     * @param  array<string, true>  $pausedSet
     * @param  list<string>  $cohorts
     * @param  array<string, true>  $held
     * @return list<array{0: string, 1: string}>
     */
    private function collectPausedStageCohortPairs(array $pausedSet, array $cohorts, array &$held): array
    {
        $pairs = [];
        foreach (StageCode::cases() as $code) {
            if ($this->hasPausedScope($this->policy->stageScopes($code), $pausedSet)) {
                $held[$code->value] = true;

                continue;
            }
            foreach ($cohorts as $cohort) {
                if ($this->hasPausedScope($this->policy->workScopes($code, $cohort), $pausedSet)) {
                    $pairs[] = [$code->value, $cohort];
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  list<ScopeDefinition>  $scopes
     * @param  array<string, true>  $pausedSet
     */
    private function hasPausedScope(array $scopes, array $pausedSet): bool
    {
        foreach ($scopes as $scope) {
            if (isset($pausedSet[$scope->key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * SQL-предикат admitted work, чей абсолютный capacity-wait deadline admission group
     * (admitted_at + 2 * claim_visibility_seconds) истёк, даже если dispatch_claim_until ещё в будущем.
     *
     * @return array{string, list<int|string>}
     */
    private function groupDeadlineExpiredPredicate(): array
    {
        $cases = [];
        $bindings = [];
        foreach (StageCode::cases() as $code) {
            $cases[] = 'WHEN ? THEN ?::int';
            $bindings[] = $code->value;
            $bindings[] = $this->policy->claimVisibilitySeconds($code) * 2;
        }
        $caseSql = 'CASE prc_process_work.stage '.implode(' ', $cases).' END';

        return [
            "EXISTS (SELECT 1 FROM prc_admission_groups g WHERE g.work_id = prc_process_work.id AND g.state = '".AdmissionGroupState::Admitted->value."' AND g.admitted_at + make_interval(secs => {$caseSql}) <= clock_timestamp())",
            $bindings,
        ];
    }

    /**
     * @param  list<int|string>  $bindings
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    private function selectWorkIds(string $where, string $sortColumn, array $bindings, int $limit, ?array &$cursor = null): array
    {
        return self::ids($this->selectCursorRows(
            select: "SELECT id, {$sortColumn}::text AS cursor_sort FROM prc_process_work",
            where: $where,
            sortColumn: $sortColumn,
            idColumn: 'id',
            bindings: $bindings,
            limit: $limit,
            cursor: $cursor,
        ));
    }

    /**
     * Bounded выборка с курсором и wrap-around: если выборка после курсора вернула меньше $limit
     * строк, в этом же вызове добирается начало очереди до $limit (без дублирования строк), чтобы
     * ни неразрешимый префикс не блокировал хвост, ни короткий хвост не скрывал ошибки префикса.
     *
     * @param  list<int|string>  $bindings
     * @param  array{sort: string, id: string}|null  $cursor
     * @return list<LedgerRow>
     */
    private function selectCursorRows(
        string $select,
        string $where,
        string $sortColumn,
        string $idColumn,
        array $bindings,
        int $limit,
        ?array &$cursor = null,
    ): array {
        $idKey = $idColumn === 'a.id' ? 'attempt_id' : 'id';
        if ($cursor === null) {
            $rows = LedgerRow::all(
                "{$select} WHERE {$where} ORDER BY {$sortColumn}, {$idColumn} LIMIT ?",
                [...$bindings, $limit],
            );
            if (count($rows) === $limit && $rows !== []) {
                $last = $rows[array_key_last($rows)];
                $cursor = ['sort' => $last->string('cursor_sort'), 'id' => $last->string($idKey)];
            }

            return $rows;
        }

        $tail = LedgerRow::all(
            "{$select} WHERE {$where} AND ({$sortColumn}, {$idColumn}) > (?::timestamptz, ?::uuid) ORDER BY {$sortColumn}, {$idColumn} LIMIT ?",
            [...$bindings, $cursor['sort'], $cursor['id'], $limit],
        );
        if (count($tail) === $limit && $tail !== []) {
            $last = $tail[array_key_last($tail)];
            $cursor = ['sort' => $last->string('cursor_sort'), 'id' => $last->string($idKey)];

            return $tail;
        }

        $remaining = $limit - count($tail);
        $head = $remaining > 0
            ? LedgerRow::all(
                "{$select} WHERE {$where} ORDER BY {$sortColumn}, {$idColumn} LIMIT ?",
                [...$bindings, $remaining],
            )
            : [];
        if (count($head) === $remaining && $head !== []) {
            $last = $head[array_key_last($head)];
            $cursor = ['sort' => $last->string('cursor_sort'), 'id' => $last->string($idKey)];
        } else {
            $cursor = null;
        }
        $seen = [];
        $combined = [];
        foreach ([...$tail, ...$head] as $row) {
            $id = $row->string($idKey);
            if (! isset($seen[$id])) {
                $seen[$id] = true;
                $combined[] = $row;
            }
        }

        return $combined;
    }

    /**
     * @param  list<LedgerRow>  $rows
     * @return list<WorkId>
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (LedgerRow $row): WorkId => new WorkId(new ProcessUuid($row->string('id'))), $rows);
    }
}
