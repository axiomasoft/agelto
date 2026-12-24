<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Work;

use App\Dto\Procurement\Process\Authority\AdmissionResult;
use App\Dto\Procurement\Process\Authority\AuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\CohortKey;
use App\Dto\Procurement\Process\Authority\ControlSnapshot;
use App\Dto\Procurement\Process\Authority\FairnessCursor;
use App\Dto\Procurement\Process\Authority\HandlerAuthoritySnapshot;
use App\Dto\Procurement\Process\Authority\LockedSubject;
use App\Dto\Procurement\Process\Governance\TransitionData;
use App\Dto\Procurement\Process\Primitives\DeliveryGeneration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Process\Core\AdmissionGroupState;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ActorKind;
use App\Enums\Procurement\Process\Governance\AuthorityGap;
use App\Enums\Procurement\Process\Governance\CapacityKind;
use App\Enums\Procurement\Process\Governance\HandlerEligibility;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\AdmissionStatus;
use App\Enums\Procurement\Process\Outcomes\PrefixFailure;
use App\Repositories\Procurement\Process\Authority\AuthorityRepository;
use App\Repositories\Procurement\Process\Authority\IncidentRepository;
use App\Repositories\Procurement\Process\Projection\TransitionRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Process\Support\LockedPrefix;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\SubjectLockResolver;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Process\Infrastructure\ProcessPolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Settings\PipelineConcurrencySettings;
use Illuminate\Support\Facades\DB;

/**
 * Admission ready/due work в admitted. Одна короткая
 * ProcessTransaction на work: полный prefix с SKIP LOCKED только на work, authoritative COUNT
 * active reservation rows после всех capacity locks, cohort cap и fairness cursor parent lane
 * повторно сверяются под теми же locks. Grant атомарно вставляет group + точный набор members,
 * увеличивает dispatch_generation, пишет transition + projection intent, work_wake и cursor.
 *
 * @phpstan-import-type EligibilityPair from AuthorityRepository
 * @phpstan-import-type EligibilityAuthority from AuthorityRepository
 */
final readonly class AdmissionRepository
{
    private const int MAX_RELOADS = 3;

    private const int DEFAULT_MAX_CONCURRENT_WINDOWS_PER_DOCUMENT = 2;

    private const string ELIGIBLE_WORK = 'w.state IN ('.WorkStateSql::RUNNABLE.")
        AND (w.state = '".WorkState::Ready->value."' OR (w.state = '".WorkState::Deferred->value."' AND w.due_at <= clock_timestamp()))
        AND NOT EXISTS (SELECT 1 FROM prc_operation_intents i WHERE i.id = w.intent_id AND i.state = '".IntentState::Pending->value."')";

    public function __construct(
        private AuthorityRepository $authority,
        private WorkStoreRepository $works,
        private TransitionRepository $transitions,
        private OutboxRepository $outbox,
        private IncidentRepository $incidents,
        private ProcessPayloadCodec $codec,
        private ProcessPolicy $policy,
        private ProcessTransaction $transaction,
        private SubjectLockResolver $resolver,
        private StageRegistry $registry,
    ) {}

    /**
     * @param  FairnessCursor  $expectedCursor  cursor parent lane, по которому сделан выбор cohort/stage
     * @param  int  $eligibleCohorts  unlocked selection count; под locks пересчитывается, drift требует нового выбора
     */
    public function admit(WorkId $workId, FairnessCursor $expectedCursor, int $eligibleCohorts, ?int $bufferCeiling = null): AdmissionResult
    {
        $ids = [
            'group' => ProcessUuid::random(), 'event' => ProcessUuid::random(), 'projection' => ProcessUuid::random(), 'wake' => ProcessUuid::random(),
            'incident' => ProcessUuid::random(), 'incident_event' => ProcessUuid::random(), 'incident_projection' => ProcessUuid::random(),
        ];
        for ($reload = 0; $reload < self::MAX_RELOADS; $reload++) {
            $snapshot = $this->authority->readAuthoritySnapshot($workId);
            if ($snapshot instanceof AuthorityGap) {
                return AdmissionResult::refused(in_array($snapshot, [AuthorityGap::HandlerUnregistered, AuthorityGap::HandlerAuthorityMissing], true)
                    ? AdmissionStatus::HandlerUnavailable
                    : AdmissionStatus::NotEligible);
            }
            $eligibility = $this->authority->readEligibilityAuthority($this->parentEligiblePairs($snapshot));
            $result = $this->transaction->run(fn (): AdmissionResult => $this->admitLocked($snapshot, $expectedCursor, $eligibleCohorts, $ids, $eligibility, $bufferCeiling));
            if ($result->status === AdmissionStatus::InvariantViolation) {
                $this->transaction->run(fn () => $this->incidents->openMembershipIncident(
                    $snapshot->workId, 'lane:'.$this->policy->parentLane($snapshot->handler->stage), 'admit',
                    $ids['incident'], $ids['incident_event'], $ids['incident_projection'],
                ));
            }
            if ($result->status !== AdmissionStatus::SnapshotChanged) {
                return $result;
            }
        }

        return AdmissionResult::refused(AdmissionStatus::SnapshotChanged);
    }

    /**
     * Unlocked выбор: (stage, cohort) с eligible work = ready либо deferred с наступившим due;
     * work pending intent не eligible до активации intent.
     *
     * @param  list<StageCode>  $stages
     * @return list<array{stage: StageCode, cohort: string}>
     */
    public function eligiblePairs(array $stages): array
    {
        if ($stages === []) {
            return [];
        }
        $values = array_map(static fn (StageCode $code): string => $code->value, $stages);
        $stageValues = implode(', ', array_fill(0, count($values), '(?::text)'));
        $bindings = $values;
        $documentFilter = $this->documentCapFilterSql($stages, 'w.stage', $bindings);

        $workStateRunnable = WorkStateSql::RUNNABLE;

        return array_map(static fn (LedgerRow $row): array => ['stage' => StageCode::from($row->string('stage')), 'cohort' => $row->string('cohort_key')], LedgerRow::all(
            "WITH RECURSIVE requested(stage) AS (VALUES {$stageValues}),
             stage_cohorts(stage, cohort_key) AS (
                 SELECT req.stage, first_row.cohort_key
                 FROM requested req
                 CROSS JOIN LATERAL (
                     SELECT w.cohort_key
                     FROM prc_process_work w
                     WHERE w.stage = req.stage AND w.state IN ({$workStateRunnable})
                     ORDER BY w.cohort_key ASC
                     LIMIT 1
                 ) first_row
                 UNION ALL
                 SELECT sc.stage, next_row.cohort_key
                 FROM stage_cohorts sc
                 CROSS JOIN LATERAL (
                     SELECT w.cohort_key
                     FROM prc_process_work w
                     WHERE w.stage = sc.stage AND w.state IN ({$workStateRunnable})
                       AND w.cohort_key > sc.cohort_key
                     ORDER BY w.cohort_key ASC
                     LIMIT 1
                 ) next_row
             )
             SELECT sc.stage, sc.cohort_key
             FROM stage_cohorts sc
             WHERE EXISTS (
                 SELECT 1 FROM prc_process_work w
                 WHERE w.stage = sc.stage AND w.cohort_key = sc.cohort_key AND ".self::ELIGIBLE_WORK."{$documentFilter}
                 LIMIT 1
             )
             ORDER BY sc.cohort_key COLLATE \"C\", sc.stage::text COLLATE \"C\"",
            $bindings,
        ));
    }

    /** @param array<string, list<StageCode>> $eligible */
    public function hasAgedCandidate(StageCode $code, array $eligible): bool
    {
        $cohorts = array_keys(array_filter($eligible, static fn (array $stages): bool => in_array($code, $stages, true)));
        if ($cohorts === []) {
            return false;
        }
        $keys = LedgerRow::placeholders(count($cohorts));

        return LedgerRow::one("SELECT 1 FROM prc_process_work w
            WHERE w.stage=? AND w.cohort_key IN ($keys)
              AND w.created_at <= now() - make_interval(secs => ?) AND ".self::ELIGIBLE_WORK.' LIMIT 1',
            [$code->value, ...$cohorts, $this->policy->ageSeconds]) !== null;
    }

    /**
     * Distinct active admission groups каждого cohort через reservation parent lane (не сумма
     * дублирующих child members).
     *
     * @return array<string, int>
     */
    public function activeByCohort(string $parentLaneId): array
    {
        $active = [];
        foreach (LedgerRow::all(
            'SELECT w.cohort_key, count(*) AS active FROM prc_process_reservations r
             JOIN prc_process_work w ON w.id = r.work_id WHERE r.lane_id = ? GROUP BY w.cohort_key',
            [$parentLaneId],
        ) as $row) {
            $active[$row->string('cohort_key')] = $row->int('active');
        }

        return $active;
    }

    /**
     * Bounded candidates внутри уже выбранных cohort и stage: aged (immutable created_at старше
     * age900) первыми по возрасту без priority override; non-aged platform — priority, created_at,
     * id; manual non-aged — FIFO. due_at только predicate, не sort key.
     * Поддерживает keyset cursor пагинацию мимо пропущенных задач и anti-monopoly фильтр для extraction.
     *
     * @param  array{aged_before: string, bucket: int, priority: int, created_at: string, id: string}|null  $cursor
     * @return list<WorkId>
     */
    public function candidates(StageCode $code, string $cohort, ?array &$cursor = null): array
    {
        $cutoffSql = $cursor === null
            ? 'WITH cutoff AS (SELECT clock_timestamp() - make_interval(secs => ?) AS aged_before)'
            : 'WITH cutoff AS (SELECT ?::timestamptz AS aged_before)';
        // A single cutoff and snapshot for both index scans. Only the remainder of the page
        // needs priority ordering. Sorting CASE expressions here used to read the entire cohort.
        $bindings = [$cursor === null ? $this->policy->ageSeconds : $cursor['aged_before']];
        $limit = $this->policy->candidateLimit;
        $capBindings = [];
        $capFilter = $this->documentCapFilterSql([$code], 'w.stage', $capBindings);
        $aged = $this->candidateBucket($code, $cohort, $cursor, true, $capFilter, $bindings);
        array_push($bindings, ...$capBindings);
        $bindings[] = $limit;
        $recent = $this->candidateBucket($code, $cohort, $cursor, false, $capFilter, $bindings);
        array_push($bindings, ...$capBindings);
        $bindings[] = $limit;
        $rows = LedgerRow::all(
            "{$cutoffSql},
             aged AS MATERIALIZED ({$aged} LIMIT ?),
             recent AS ({$recent} LIMIT (? - (SELECT count(*) FROM aged)))
             SELECT * FROM aged UNION ALL SELECT * FROM recent
             ORDER BY bucket, effective_priority, sort_time, id",
            $bindings,
        );

        if (count($rows) === $this->policy->candidateLimit && $rows !== []) {
            $last = $rows[array_key_last($rows)];
            $cursor = [
                'aged_before' => $last->string('aged_before'),
                'bucket' => $last->int('bucket'),
                'priority' => $last->int('effective_priority'),
                'created_at' => $last->string('created_at'),
                'id' => $last->string('id'),
            ];
        } else {
            $cursor = null;
        }

        return array_map(static fn (LedgerRow $row): WorkId => new WorkId(new ProcessUuid($row->string('id'))), $rows);
    }

    /**
     * @param  array{aged_before: string, bucket: int, priority: int, created_at: string, id: string}|null  $cursor
     * @param  list<mixed>  $bindings
     */
    private function candidateBucket(StageCode $code, string $cohort, ?array $cursor, bool $aged, string $capFilter, array &$bindings): string
    {
        $bucket = $aged ? 0 : 1;
        $byPriority = ! $aged && $cohort !== CohortKey::MANUAL;
        $priority = $byPriority ? 'w.priority' : ($aged ? '0' : '100');
        $order = ($byPriority ? 'w.priority, ' : '').'w.created_at, w.id';
        // Scalar initplan keeps the time bound in Index Cond even if no work has aged yet.
        $comparison = $aged ? '<=' : '>';
        $filter = "w.created_at {$comparison} (SELECT aged_before FROM cutoff)";
        array_push($bindings, $code->value, $cohort);
        if ($cursor !== null && $cursor['bucket'] > $bucket) {
            $filter = 'FALSE';
        } elseif ($cursor !== null && $cursor['bucket'] === $bucket) {
            $keys = $byPriority ? '?::smallint, ' : '';
            $filter .= " AND ({$order}) > ({$keys}?::timestamptz, ?::uuid)";
            if ($byPriority) {
                $bindings[] = $cursor['priority'];
            }
            array_push($bindings, $cursor['created_at'], $cursor['id']);
        }
        if ($byPriority) {
            $filter .= " AND w.cohort_key <> '".CohortKey::MANUAL."'";
        }

        return "SELECT w.id, c.aged_before::text AS aged_before, {$bucket} AS bucket,
                       {$priority} AS effective_priority, w.created_at AS sort_time, w.created_at::text AS created_at
                FROM prc_process_work w CROSS JOIN cutoff c
                WHERE w.stage = ? AND w.cohort_key = ? AND {$filter}{$capFilter} AND ".self::ELIGIBLE_WORK."
                ORDER BY {$order}";
    }

    /**
     * @param  array{group: ProcessUuid, event: ProcessUuid, projection: ProcessUuid, wake: ProcessUuid}  $ids
     * @param  array<string, EligibilityAuthority|AuthorityGap>  $eligibility
     */
    private function admitLocked(AuthoritySnapshot $snapshot, FairnessCursor $expectedCursor, int $eligibleCohorts, array $ids, array $eligibility, ?int $bufferCeiling): AdmissionResult
    {
        $eligibilitySnapshots = array_values(array_filter(
            $eligibility,
            static fn (array|AuthorityGap $item): bool => is_array($item),
        ));
        $prefix = $this->authority->lockPrefix($snapshot, skipLockedWork: true, eligibilitySnapshots: $eligibilitySnapshots);
        if ($prefix instanceof PrefixFailure) {
            return AdmissionResult::refused(match ($prefix) {
                PrefixFailure::WorkLocked => AdmissionStatus::WorkLocked,
                PrefixFailure::WorkMissing => AdmissionStatus::NotEligible,
                PrefixFailure::SnapshotChanged => AdmissionStatus::SnapshotChanged,
            });
        }
        $work = $prefix->work;
        $state = WorkState::from($work->string('state'));
        if ($state !== WorkState::Ready && ! $work->bool('due')) {
            return AdmissionResult::refused(AdmissionStatus::NotEligible);
        }
        if ($prefix->group !== null) {
            return AdmissionResult::refused(AdmissionStatus::InvariantViolation);
        }
        if ($prefix->intentPending) {
            // Pending intent ждёт завершения active intent того же subject; не supersede.
            return AdmissionResult::refused(AdmissionStatus::NotEligible);
        }
        if (! $prefix->intentActive || $this->resolver->inputInvalidated($snapshot->input, $snapshot->inputRevision, $prefix->subjects)) {
            $this->works->supersedeLocked($snapshot, $prefix, $ids['event'], $ids['projection'], ActorKind::System);

            return AdmissionResult::refused(AdmissionStatus::Superseded);
        }
        if (! $prefix->controlsEnabled) {
            return AdmissionResult::refused(AdmissionStatus::Paused);
        }
        if (! $prefix->handlerHealthy) {
            return AdmissionResult::refused(AdmissionStatus::HandlerUnavailable);
        }
        $stage = $snapshot->handler->stage;
        $requiredLanes = $this->policy->requiredLanes($stage);
        foreach ($prefix->lanes as $lane) {
            if (in_array($lane->key, $requiredLanes, true) && $lane->outstanding >= $lane->maxOutstanding) {
                return AdmissionResult::refused(AdmissionStatus::CapacityFull);
            }
        }
        $parent = $prefix->lane($this->policy->parentLane($stage));
        // A competing tick may have consumed the same buffer headroom after the pre-read.
        if ($bufferCeiling !== null && $parent->outstanding >= $bufferCeiling) {
            return AdmissionResult::refused(AdmissionStatus::CapacityFull);
        }
        $cursor = $this->codec->decodeFairnessCursor(new VersionedPayload($parent->fairnessCursor, $parent->fairnessCursorSchemaVersion));
        if ($cursor != $expectedCursor) {
            return AdmissionResult::refused(AdmissionStatus::CursorMoved);
        }
        $documentVersionId = self::lockedDocumentVersionId($prefix->subjects);
        if ($documentVersionId !== null) {
            foreach ($this->policy->documentCappedStages([$stage]) as ['leafLaneKey' => $leafLaneKey]) {
                $maxPerDocument ??= $this->maxConcurrentWindowsPerDocument();
                $leafLane = $prefix->lane($leafLaneKey);
                if ($this->activeForDocumentVersion($leafLane->id, $documentVersionId) >= $maxPerDocument) {
                    return AdmissionResult::refused(AdmissionStatus::DocumentCapped);
                }
            }
        }
        $currentCohorts = $this->lockedEligibleCohorts($snapshot, $prefix, $eligibility);
        if ($currentCohorts === null) {
            // Новая pair требует более ранних authorities: никакого late lock после work.
            return AdmissionResult::refused(AdmissionStatus::SnapshotChanged);
        }
        if ($currentCohorts !== $eligibleCohorts) {
            return AdmissionResult::refused(AdmissionStatus::CursorMoved);
        }
        $cohort = $work->string('cohort_key');
        if ($currentCohorts >= 2 && ($this->activeByCohort($parent->id)[$cohort] ?? 0) >= (int) ceil($parent->maxOutstanding / 2)) {
            return AdmissionResult::refused(AdmissionStatus::CohortCapped);
        }

        return $this->grantLocked($snapshot, $prefix, $cursor->advance($cohort, $stage), $ids);
    }

    /**
     * Fresh ready/due pairs + early-locked controls/handlers/capacity; caller count is never authority.
     *
     * @param  array<string, EligibilityAuthority|AuthorityGap>  $eligibility
     */
    private function lockedEligibleCohorts(AuthoritySnapshot $candidate, LockedPrefix $prefix, array $eligibility): ?int
    {
        $cohorts = [];
        foreach ($this->parentEligiblePairs($candidate) as ['cohort' => $cohort, 'handler' => $handler]) {
            $snapshot = $eligibility[$handler->stage->value.':'.$cohort] ?? null;
            if ($snapshot === null) {
                return null;
            }
            if ($snapshot instanceof AuthorityGap) {
                continue;
            }
            if ($snapshot['handler']->id->value !== $handler->id->value) {
                return null;
            }
            $keys = array_map(static fn (ControlSnapshot $scope): string => $scope->scopeKey, $snapshot['controls']);
            if (array_diff($keys, $prefix->enabledScopeKeys) !== [] || ! in_array($handler->id->value, $prefix->healthyHandlerIds, true)) {
                continue;
            }
            foreach ($this->policy->requiredLanes($handler->stage) as $key) {
                $lane = $prefix->lane($key);
                if ($lane->outstanding >= $lane->maxOutstanding) {
                    continue 2;
                }
            }
            $cohorts[$cohort] = true;
        }

        return count($cohorts);
    }

    /** @return list<EligibilityPair> Same installed-handler boundary as feeder selection. */
    private function parentEligiblePairs(AuthoritySnapshot $candidate): array
    {
        $stages = [];
        $versions = [];
        $bindings = [];
        foreach ($this->policy->stagesOfParentLane($this->policy->parentLane($candidate->handler->stage)) as $stage) {
            $version = $this->registry->handlerVersion($stage);
            if ($version !== null) {
                $stages[] = $stage;
                $versions[] = '(?::text, ?::text)';
                array_push($bindings, $stage->value, $version);
            }
        }
        if ($versions === []) {
            return [];
        }
        $documentFilter = $this->documentCapFilterSql($stages, 'w.stage', $bindings);

        $workStateRunnable = WorkStateSql::RUNNABLE;

        return array_map(static fn (LedgerRow $row): array => [
            'cohort' => $row->string('cohort_key'),
            'handler' => new HandlerAuthoritySnapshot(
                id: new ProcessUuid($row->string('id')),
                stage: StageCode::from($row->string('stage')),
                handlerVersion: $row->string('handler_version'),
                eligibility: HandlerEligibility::from($row->string('state')),
                version: $row->int('version'),
            ),
        ], LedgerRow::all(
            'WITH RECURSIVE installed(stage, handler_version) AS (
                 VALUES '.implode(', ', $versions)."
             ),
             active_handlers AS MATERIALIZED (
                 SELECT h.id, h.stage, h.handler_version, h.state, h.version
                 FROM installed
                 JOIN prc_process_handler_holds h USING (stage, handler_version)
             ),
             stage_cohorts(stage, cohort_key) AS (
                 SELECT ah.stage, first_row.cohort_key
                 FROM active_handlers ah
                 CROSS JOIN LATERAL (
                     SELECT w.cohort_key
                     FROM prc_process_work w
                     WHERE w.stage = ah.stage AND w.state IN ({$workStateRunnable})
                     ORDER BY w.cohort_key ASC
                     LIMIT 1
                 ) first_row
                 UNION ALL
                 SELECT sc.stage, next_row.cohort_key
                 FROM stage_cohorts sc
                 CROSS JOIN LATERAL (
                     SELECT w.cohort_key
                     FROM prc_process_work w
                     WHERE w.stage = sc.stage AND w.state IN ({$workStateRunnable})
                       AND w.cohort_key > sc.cohort_key
                     ORDER BY w.cohort_key ASC
                     LIMIT 1
                 ) next_row
             )
             SELECT ah.stage, sc.cohort_key, ah.id, ah.handler_version, ah.state, ah.version
             FROM stage_cohorts sc
             JOIN active_handlers ah ON ah.stage = sc.stage
             WHERE EXISTS (
                 SELECT 1 FROM prc_process_work w
                 WHERE w.stage = sc.stage AND w.cohort_key = sc.cohort_key AND ".self::ELIGIBLE_WORK."{$documentFilter}
                 LIMIT 1
             )",
            $bindings,
        ));
    }

    /**
     * @param  list<StageCode>  $stages
     * @param  list<mixed>  $bindings
     */
    private function documentCapFilterSql(array $stages, string $stageColumn, array &$bindings): string
    {
        $capped = $this->policy->documentCappedStages($stages);
        if ($capped === []) {
            return '';
        }
        $maxPerDocument = $this->maxConcurrentWindowsPerDocument();
        $clauses = [];
        foreach ($capped as ['stage' => $stage, 'leafLaneKey' => $leafLaneKey]) {
            $cappedVersions = $this->cappedDocumentVersionIds($leafLaneKey, $maxPerDocument);
            if ($cappedVersions === []) {
                continue;
            }
            $clauses[] = "({$stageColumn} = ? AND COALESCE(
                (SELECT ar_cap.document_version_id FROM prc_analysis_runs ar_cap WHERE ar_cap.id = w.analysis_run_id),
                (SELECT ar_cap.document_version_id FROM prc_analysis_windows aw_cap JOIN prc_analysis_runs ar_cap ON ar_cap.id = aw_cap.run_id WHERE aw_cap.id = w.analysis_window_id),
                -1
            ) = ANY(?::bigint[]))";
            $bindings[] = $stage->value;
            $bindings[] = '{'.implode(',', $cappedVersions).'}';
        }

        return $clauses === [] ? '' : ' AND NOT ('.implode(' OR ', $clauses).')';
    }

    /**
     * Число активных (admitted/running) задач данного document_version_id в leaf-lane extraction
     * (под уже захваченным lock на lane). Учитывает и оконные (analysis_window_id), и цельнодокументные
     * (analysis_run_id) задачи.
     */
    private function activeForDocumentVersion(string $leafLaneId, int $documentVersionId): int
    {
        return (LedgerRow::one(
            "SELECT count(*) AS active
             FROM prc_process_reservations r
             JOIN prc_process_work w ON w.id = r.work_id
             LEFT JOIN prc_analysis_windows aw ON aw.id = w.analysis_window_id
             JOIN prc_analysis_runs ar ON ar.id = COALESCE(w.analysis_run_id, aw.run_id)
             WHERE r.lane_id = ?
               AND w.state IN ('".WorkState::Admitted->value."', '".WorkState::Running->value."')
               AND ar.document_version_id = ?",
            [$leafLaneId, $documentVersionId],
        ) ?? throw new \LogicException('Aggregate query always returns a row.'))->int('active');
    }

    /** @return list<int> */
    private function cappedDocumentVersionIds(string $leafLaneKey, int $maxPerDocument): array
    {
        return array_map(
            static fn (LedgerRow $row): int => $row->int('document_version_id'),
            LedgerRow::all(
                "SELECT ar.document_version_id
                 FROM prc_process_reservations r
                 JOIN prc_process_lanes l ON l.id = r.lane_id
                 JOIN prc_process_work w ON w.id = r.work_id
                 LEFT JOIN prc_analysis_windows aw ON aw.id = w.analysis_window_id
                 JOIN prc_analysis_runs ar ON ar.id = COALESCE(w.analysis_run_id, aw.run_id)
                 WHERE l.lane_key = ?
                   AND w.state IN ('".WorkState::Admitted->value."', '".WorkState::Running->value."')
                 GROUP BY ar.document_version_id
                 HAVING count(*) >= ?",
                [$leafLaneKey, $maxPerDocument],
            ),
        );
    }

    /** Reads committed per-document cap directly from DB, bypassing stale in-memory/Redis cache. */
    private function maxConcurrentWindowsPerDocument(): int
    {
        $row = LedgerRow::one(
            'SELECT payload::text AS payload
             FROM prc_settings
             WHERE "group" = ? AND name = ?',
            [PipelineConcurrencySettings::group(), 'max_concurrent_windows_per_document'],
        );
        if ($row === null) {
            return self::DEFAULT_MAX_CONCURRENT_WINDOWS_PER_DOCUMENT;
        }
        $decoded = json_decode($row->string('payload'), true);

        return is_int($decoded) || is_numeric($decoded)
            ? max(1, (int) $decoded)
            : self::DEFAULT_MAX_CONCURRENT_WINDOWS_PER_DOCUMENT;
    }

    /** @param array<string, LockedSubject> $subjects */
    private static function lockedDocumentVersionId(array $subjects): ?int
    {
        foreach ($subjects as $locked) {
            if ($locked->subject->kind === SubjectKind::DocumentVersion && is_int($locked->subject->id)) {
                return $locked->subject->id;
            }
        }

        return null;
    }

    /** @param array{group: ProcessUuid, event: ProcessUuid, projection: ProcessUuid, wake: ProcessUuid} $ids */
    private function grantLocked(AuthoritySnapshot $snapshot, LockedPrefix $prefix, FairnessCursor $cursor, array $ids): AdmissionResult
    {
        $code = $snapshot->handler->stage;
        $workId = $snapshot->workId->value->value;
        $dispatchGeneration = $prefix->work->int('dispatch_generation') + 1;
        DB::insert(
            "INSERT INTO prc_admission_groups (id, work_id, dispatch_generation, required_lane_set_hash, state, admitted_at)
             VALUES (?, ?, ?, decode(?, 'hex'), '".AdmissionGroupState::Admitted->value."', clock_timestamp())",
            [$ids['group']->value, $workId, $dispatchGeneration, $this->policy->requiredLaneSetHash($code)->hex],
        );
        foreach ($snapshot->capacity as $authority) {
            if ($authority->kind !== CapacityKind::Lane) {
                continue;
            }
            DB::insert(
                "INSERT INTO prc_process_reservations (admission_group_id, lane_id, work_id, stage, state) VALUES (?, ?, ?, ?, '".AdmissionGroupState::Admitted->value."')",
                [$ids['group']->value, $authority->id->value, $workId, $code->value],
            );
        }
        $workAdmitted = WorkState::Admitted->value;
        $workStateRunnable = WorkStateSql::RUNNABLE;
        $row = LedgerRow::one(
            "UPDATE prc_process_work
             SET state = '{$workAdmitted}', due_at = NULL, reason_code = NULL, dispatch_generation = ?,
                 dispatch_claim_until = clock_timestamp() + make_interval(secs => ?),
                 transition_seq = transition_seq + 1, updated_at = clock_timestamp()
             WHERE id = ? AND state IN ({$workStateRunnable}) AND dispatch_generation = ?
             RETURNING transition_seq",
            [$dispatchGeneration, $this->policy->claimVisibilitySeconds($code), $workId, $dispatchGeneration - 1],
        ) ?? throw new \LogicException('Admission fence did not match the locked work.');
        $parent = $prefix->lane($this->policy->parentLane($code));
        $encoded = $this->codec->encodeFairnessCursor($cursor);
        $cursorUpdated = DB::update(
            'UPDATE prc_process_lanes SET fairness_cursor = ?::jsonb, fairness_cursor_schema_version = ? WHERE id = ?',
            [$encoded->json, $encoded->schemaVersion, $parent->id],
        );
        if ($cursorUpdated !== 1) {
            throw new \LogicException('Parent fairness cursor must change with the admission.');
        }
        $this->transitions->recordWork(new TransitionData(
            eventId: $ids['event'],
            projectionMessageId: $ids['projection'],
            entityId: $snapshot->workId->value,
            entitySeq: $row->int('transition_seq'),
            previousState: $prefix->work->string('state'),
            newState: WorkState::Admitted->value,
            reasonCode: null,
            actor: ActorKind::System,
            generation: $prefix->work->int('generation'),
        ));
        $generation = new DeliveryGeneration($dispatchGeneration);
        $this->outbox->enqueueWorkWake($ids['wake'], $snapshot->workId, $generation, $code);

        return AdmissionResult::admitted($generation, $ids['wake']);
    }
}
