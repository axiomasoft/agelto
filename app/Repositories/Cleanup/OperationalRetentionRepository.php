<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Enums\Cleanup\CleanupHandlerKey;
use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Support\Database\SqlRow;
use DateTimeImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class OperationalRetentionRepository
{
    public const string TABLE_ADMISSION_GROUPS = 'prc_admission_groups';

    public const string TABLE_STORAGE_RESERVATIONS = 'prc_storage_reservations';

    public const string TABLE_BROWSEHUB_TASKS = 'bh_tasks';

    public const string TABLE_DETAIL_SNAPSHOTS = 'prc_detail_snapshots';

    public const string TABLE_PROCESS_WORK = 'prc_process_work';

    public const string TABLE_OPERATION_INTENTS = 'prc_operation_intents';

    /** @var array<string, CleanupHandlerKey> */
    private const array TABLE_HANDLERS = [
        self::TABLE_ADMISSION_GROUPS => CleanupHandlerKey::OperationalAdmissionGroups,
        self::TABLE_STORAGE_RESERVATIONS => CleanupHandlerKey::OperationalStorageReservations,
        self::TABLE_BROWSEHUB_TASKS => CleanupHandlerKey::OperationalBrowseHubTasks,
        self::TABLE_DETAIL_SNAPSHOTS => CleanupHandlerKey::OperationalDetailSnapshots,
    ];

    /** @var array<string, CleanupHandlerKey> */
    private const array PROCESS_CORE_TABLE_HANDLERS = [
        self::TABLE_PROCESS_WORK => CleanupHandlerKey::OperationalProcessWork,
        self::TABLE_OPERATION_INTENTS => CleanupHandlerKey::OperationalOperationIntents,
    ];

    private const string TERMINAL_WORK_STATES_SQL = "'succeeded', 'failed_item', 'cancelled', 'superseded'";

    /**
     * Все 11 входящих FK на prc_process_work (включая финансовые RESTRICT FK
     * prc_analysis_llm_requests и prc_direct_batch_items, а также prc_work_runtime_states
     * с ON DELETE CASCADE, чтобы не удалять доказательства восстановления).
     */
    private const string PROCESS_WORK_UNREFERENCED_SQL = <<<'SQL'
        NOT EXISTS (SELECT 1 FROM prc_process_attempts a WHERE a.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_process_transitions t WHERE t.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_admission_groups g WHERE g.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_process_reservations r WHERE r.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_process_run_work rw WHERE rw.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_storage_reservations sr WHERE sr.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_storage_reservations sr WHERE sr.repair_restore_work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_analysis_llm_requests lr WHERE lr.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_browsehub_task_links bl WHERE bl.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_direct_batch_items bi WHERE bi.work_id = w.id)
        AND NOT EXISTS (SELECT 1 FROM prc_work_runtime_states wrs WHERE wrs.work_id = w.id)
        SQL;

    /**
     * Оба входящих FK на prc_operation_intents.
     */
    private const string OPERATION_INTENT_UNREFERENCED_SQL = <<<'SQL'
        NOT EXISTS (SELECT 1 FROM prc_process_work w WHERE w.intent_id = i.id)
        AND NOT EXISTS (SELECT 1 FROM prc_status_refreshes sr WHERE sr.intent_id = i.id)
        SQL;

    private const string STORAGE_RESERVATION_ELIGIBLE_SQL = <<<'SQL'
        s.status NOT IN ('reserved', 'writing', 'staged', 'cleaning')
        AND s.repair_attempt_id IS NULL
        AND NOT EXISTS (
            SELECT 1
            FROM prc_document_blobs b
            WHERE b.id = s.id
               OR (b.disk = s.disk AND b.object_key = s.object_key)
        )
        SQL;

    private const string BROWSEHUB_TASK_NO_ACTIVE_LINK_SQL = <<<'SQL'
        NOT EXISTS (
            SELECT 1
            FROM prc_browsehub_task_links l
            WHERE l.task_id = t.id
              AND l.is_active
        )
        SQL;

    private const string DETAIL_SNAPSHOT_DELETABLE_SQL = <<<'SQL'
        NOT (
            s.completeness = 'complete'
            AND s.part_key LIKE '%:published'
            AND s.id = (
                SELECT latest.id
                FROM prc_detail_snapshots latest
                WHERE latest.procurement_id = s.procurement_id
                  AND latest.completeness = 'complete'
                  AND latest.part_key LIKE '%:published'
                ORDER BY latest.created_at DESC, latest.id DESC
                LIMIT 1
            )
        )
        AND NOT EXISTS (
            SELECT 1
            FROM prc_operation_intents i
            WHERE i.state <> 'terminal'
              AND i.subject_kind = 'prc_procurements'
              AND i.subject_id = s.procurement_id::text
              AND split_part(s.part_key, ':', 1) = i.id::text
        )
        AND NOT EXISTS (
            SELECT 1
            FROM prc_process_work w
            WHERE w.stage = 'detail'
              AND w.procurement_id = s.procurement_id
              AND w.state NOT IN ('succeeded', 'failed_item', 'cancelled', 'superseded')
              AND (
                  w.intent_id::text = split_part(s.part_key, ':', 1)
                  OR w.work_identity->'input'->>'intent_id' = split_part(s.part_key, ':', 1)
              )
        )
        SQL;

    public function __construct(
        private ProcessTransactionTimeoutRepository $timeouts,
        private CleanupPolicyRepository $policies,
        private CleanupSignals $signals,
        private ProcessClock $clock,
    ) {}

    public function batchDeleteAdmissionGroups(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);

        $selectSql = <<<'SQL'
            SELECT g.id
            FROM prc_admission_groups g
            WHERE g.released_at IS NOT NULL
              AND g.state = 'released'
              AND g.released_at < ?::timestamptz
            ORDER BY g.released_at, g.id
            LIMIT ?
            SQL;

        $deleteSql = <<<SQL
            WITH picked AS (
                {$selectSql}
                FOR UPDATE OF g SKIP LOCKED
            )
            DELETE FROM prc_admission_groups g
            USING picked
            WHERE g.id = picked.id
              AND g.released_at IS NOT NULL
              AND g.state = 'released'
              AND g.released_at < ?::timestamptz
            RETURNING g.id
            SQL;

        return $this->runBoundedBatch(
            $context,
            $selectSql,
            [$cutoff, $context->limit],
            $deleteSql,
            [$cutoff, $context->limit, $cutoff],
        );
    }

    public function batchDeleteStorageReservations(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $eligible = self::STORAGE_RESERVATION_ELIGIBLE_SQL;

        $selectSql = <<<SQL
            SELECT s.id
            FROM prc_storage_reservations s
            WHERE {$eligible}
              AND s.created_at < ?::timestamptz
            ORDER BY s.created_at, s.id
            LIMIT ?
            SQL;

        $deleteSql = <<<SQL
            WITH picked AS (
                {$selectSql}
                FOR UPDATE OF s SKIP LOCKED
            )
            DELETE FROM prc_storage_reservations s
            USING picked
            WHERE s.id = picked.id
              AND {$eligible}
              AND s.created_at < ?::timestamptz
            RETURNING s.id
            SQL;

        return $this->runBoundedBatch(
            $context,
            $selectSql,
            [$cutoff, $context->limit],
            $deleteSql,
            [$cutoff, $context->limit, $cutoff],
        );
    }

    public function batchDeleteBrowseHubTasks(CleanupContext $context, int $failedTtlHours): CleanupResult
    {
        $this->assertBounds($context);
        if ($failedTtlHours < 0) {
            throw new InvalidArgumentException('Invalid BrowseHub failed retention TTL.');
        }

        $consumedCutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $failedCutoff = $this->formatCutoff($context->now, $failedTtlHours);
        $noActiveLink = self::BROWSEHUB_TASK_NO_ACTIVE_LINK_SQL;

        $selectSql = <<<SQL
            SELECT t.id
            FROM bh_tasks t
            WHERE t.status IN ('consumed', 'failed')
              AND (
                  (t.status = 'consumed' AND t.updated_at < ?::timestamptz)
                  OR (t.status = 'failed' AND t.updated_at < ?::timestamptz)
              )
              AND {$noActiveLink}
            ORDER BY t.status, t.updated_at, t.id
            LIMIT ?
            SQL;

        $deleteSql = <<<SQL
            WITH picked AS (
                {$selectSql}
                FOR UPDATE OF t SKIP LOCKED
            )
            DELETE FROM bh_tasks t
            USING picked
            WHERE t.id = picked.id
              AND t.status IN ('consumed', 'failed')
              AND (
                  (t.status = 'consumed' AND t.updated_at < ?::timestamptz)
                  OR (t.status = 'failed' AND t.updated_at < ?::timestamptz)
              )
              AND {$noActiveLink}
            RETURNING t.id
            SQL;

        return $this->runBoundedBatch(
            $context,
            $selectSql,
            [$consumedCutoff, $failedCutoff, $context->limit],
            $deleteSql,
            [$consumedCutoff, $failedCutoff, $context->limit, $consumedCutoff, $failedCutoff],
        );
    }

    public function batchDeleteDetailSnapshots(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $deletable = self::DETAIL_SNAPSHOT_DELETABLE_SQL;

        $selectSql = <<<SQL
            SELECT s.id
            FROM prc_detail_snapshots s
            WHERE s.created_at < ?::timestamptz
              AND {$deletable}
            ORDER BY s.created_at, s.id
            LIMIT ?
            SQL;

        $deleteSql = <<<SQL
            WITH picked AS (
                {$selectSql}
                FOR UPDATE OF s SKIP LOCKED
            )
            DELETE FROM prc_detail_snapshots s
            USING picked
            WHERE s.id = picked.id
              AND s.created_at < ?::timestamptz
              AND {$deletable}
            RETURNING s.id
            SQL;

        return $this->runBoundedBatch(
            $context,
            $selectSql,
            [$cutoff, $context->limit],
            $deleteSql,
            [$cutoff, $context->limit, $cutoff],
        );
    }

    /**
     * Двухшаговое удаление терминальных prc_process_work старше TTL без всех 11 входящих FK:
     * 1) SELECT ... FOR UPDATE OF w SKIP LOCKED берёт блокировку строки;
     * 2) отдельный DELETE в READ COMMITTED с новым снимком повторно проверяет состояние,
     *    возраст и все NOT EXISTS под блокировкой строки (защита от конкурентных ссылок и 23503).
     */
    public function batchDeleteProcessWork(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $terminalStates = self::TERMINAL_WORK_STATES_SQL;
        $unreferenced = self::PROCESS_WORK_UNREFERENCED_SQL;

        $selectSql = <<<SQL
            SELECT w.id::text AS id
            FROM prc_process_work w
            WHERE w.state IN ({$terminalStates})
              AND w.updated_at < ?::timestamptz
              AND {$unreferenced}
            ORDER BY w.updated_at, w.id
            LIMIT ?
            SQL;

        $lockSql = $selectSql."\nFOR UPDATE OF w SKIP LOCKED";

        $deleteSqlBuilder = static fn (string $placeholders): string => <<<SQL
            DELETE FROM prc_process_work w
            WHERE w.id IN ({$placeholders})
              AND w.state IN ({$terminalStates})
              AND w.updated_at < ?::timestamptz
              AND {$unreferenced}
            RETURNING w.id
            SQL;

        return $this->runLockedRecheckedBatch(
            $context,
            $selectSql,
            [$cutoff, $context->limit],
            $lockSql,
            $deleteSqlBuilder,
            [$cutoff],
        );
    }

    /**
     * Двухшаговое удаление терминальных prc_operation_intents старше TTL с next_due_at IS NULL
     * и без ссылок из prc_process_work и prc_status_refreshes:
     * 1) SELECT ... FOR UPDATE OF i SKIP LOCKED защищает от конкурентного StatusFinalizer;
     * 2) отдельный DELETE в READ COMMITTED с новым снимком повторно проверяет state='terminal',
     *    next_due_at IS NULL, requested_at и NOT EXISTS (защита dueLag() и отсутствие 23503).
     */
    public function batchDeleteOperationIntents(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $unreferenced = self::OPERATION_INTENT_UNREFERENCED_SQL;

        $selectSql = <<<SQL
            SELECT i.id::text AS id
            FROM prc_operation_intents i
            WHERE i.state = 'terminal'
              AND i.next_due_at IS NULL
              AND i.requested_at < ?::timestamptz
              AND {$unreferenced}
            ORDER BY i.requested_at, i.id
            LIMIT ?
            SQL;

        $lockSql = $selectSql."\nFOR UPDATE OF i SKIP LOCKED";

        $deleteSqlBuilder = static fn (string $placeholders): string => <<<SQL
            DELETE FROM prc_operation_intents i
            WHERE i.id IN ({$placeholders})
              AND i.state = 'terminal'
              AND i.next_due_at IS NULL
              AND i.requested_at < ?::timestamptz
              AND {$unreferenced}
            RETURNING i.id
            SQL;

        return $this->runLockedRecheckedBatch(
            $context,
            $selectSql,
            [$cutoff, $context->limit],
            $lockSql,
            $deleteSqlBuilder,
            [$cutoff],
        );
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, array{
     *     handler: string,
     *     lag_seconds: int,
     *     saturated: bool,
     *     oldest_row_age_seconds: int,
     *     table_bytes: int
     * }>
     */
    public function collectProcessCoreMetrics(array $tables = [], ?DateTimeImmutable $now = null): array
    {
        $selected = $tables === [] ? array_keys(self::PROCESS_CORE_TABLE_HANDLERS) : array_values(array_unique($tables));
        foreach ($selected as $table) {
            if (! isset(self::PROCESS_CORE_TABLE_HANDLERS[$table])) {
                throw new InvalidArgumentException("Unsupported Process Core retention table: {$table}");
            }
        }

        $at = $now ?? $this->clock->dbNow()->value;
        $overrides = $this->policies->overrides();
        $metrics = [];

        foreach ($selected as $table) {
            $handler = self::PROCESS_CORE_TABLE_HANDLERS[$table]->value;
            $policy = $this->policies->get($handler, $overrides);
            $signal = $this->signals->read($handler, $policy, $at->getTimestamp());
            $tableBytes = $this->tableBytes($table);
            $stats = match ($table) {
                self::TABLE_PROCESS_WORK => $this->processWorkMetrics($at, $policy->hours(), $policy->batch_limit),
                self::TABLE_OPERATION_INTENTS => $this->operationIntentMetrics($at, $policy->hours(), $policy->batch_limit),
            };

            $metrics[$table] = [
                'handler' => $handler,
                'lag_seconds' => $stats['lag_seconds'],
                'saturated' => $signal['state'] === 'saturated' || $stats['backlog'] >= $policy->batch_limit,
                'oldest_row_age_seconds' => $stats['oldest_row_age_seconds'],
                'table_bytes' => $tableBytes,
            ];
        }

        return $metrics;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, array{
     *     handler: string,
     *     lag_seconds: int,
     *     saturated: bool,
     *     oldest_row_age_seconds: int,
     *     table_bytes: int
     * }>
     */
    public function collectMetrics(array $tables = [], ?DateTimeImmutable $now = null): array
    {
        $selected = $tables === [] ? array_keys(self::TABLE_HANDLERS) : array_values(array_unique($tables));
        foreach ($selected as $table) {
            if (! isset(self::TABLE_HANDLERS[$table])) {
                throw new InvalidArgumentException("Unsupported operational retention table: {$table}");
            }
        }

        $at = $now ?? $this->clock->dbNow()->value;
        $overrides = $this->policies->overrides();
        $metrics = [];

        foreach ($selected as $table) {
            $handler = self::TABLE_HANDLERS[$table]->value;
            $policy = $this->policies->get($handler, $overrides);
            $signal = $this->signals->read($handler, $policy, $at->getTimestamp());
            $tableBytes = $this->tableBytes($table);
            $stats = match ($table) {
                self::TABLE_ADMISSION_GROUPS => $this->admissionGroupMetrics($at, $policy->hours(), $policy->batch_limit),
                self::TABLE_STORAGE_RESERVATIONS => $this->storageReservationMetrics($at, $policy->hours(), $policy->batch_limit),
                self::TABLE_BROWSEHUB_TASKS => $this->browseHubTaskMetrics($at, $policy->hours(), $policy->batch_limit),
                self::TABLE_DETAIL_SNAPSHOTS => $this->detailSnapshotMetrics($at, $policy->hours(), $policy->batch_limit),
            };

            $metrics[$table] = [
                'handler' => $handler,
                'lag_seconds' => $stats['lag_seconds'],
                'saturated' => $signal['state'] === 'saturated' || $stats['backlog'] >= $policy->batch_limit,
                'oldest_row_age_seconds' => $stats['oldest_row_age_seconds'],
                'table_bytes' => $tableBytes,
            ];
        }

        return $metrics;
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function admissionGroupMetrics(DateTimeImmutable $now, int $ttlHours, int $batchLimit): array
    {
        $cutoff = $now->modify("-{$ttlHours} hours");
        $row = LedgerRow::one(
            <<<'SQL'
            SELECT
                (SELECT g.released_at
                 FROM prc_admission_groups g
                 WHERE g.released_at IS NOT NULL
                   AND g.state = 'released'
                 ORDER BY g.released_at, g.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_admission_groups g
                     WHERE g.released_at IS NOT NULL
                       AND g.state = 'released'
                       AND g.released_at < ?::timestamptz
                     ORDER BY g.released_at, g.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing admission group retention metrics.');

        return $this->ageAndLag($row->nullableString('oldest'), $now, $cutoff, $row->int('backlog'));
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function storageReservationMetrics(DateTimeImmutable $now, int $ttlHours, int $batchLimit): array
    {
        $cutoff = $now->modify("-{$ttlHours} hours");
        $eligible = self::STORAGE_RESERVATION_ELIGIBLE_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT s.created_at
                 FROM prc_storage_reservations s
                 WHERE {$eligible}
                 ORDER BY s.created_at, s.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_storage_reservations s
                     WHERE {$eligible}
                       AND s.created_at < ?::timestamptz
                     ORDER BY s.created_at, s.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing storage reservation retention metrics.');

        return $this->ageAndLag($row->nullableString('oldest'), $now, $cutoff, $row->int('backlog'));
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function browseHubTaskMetrics(DateTimeImmutable $now, int $consumedTtlHours, int $batchLimit): array
    {
        $failedTtlHours = $this->effectiveBrowseHubFailedTtlHours($consumedTtlHours);
        $consumedCutoff = $now->modify("-{$consumedTtlHours} hours");
        $failedCutoff = $now->modify("-{$failedTtlHours} hours");
        $noActiveLink = self::BROWSEHUB_TASK_NO_ACTIVE_LINK_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT t.updated_at
                 FROM bh_tasks t
                 WHERE t.status = 'consumed'
                   AND {$noActiveLink}
                 ORDER BY t.updated_at, t.id
                 LIMIT 1) AS oldest_consumed,
                (SELECT t.updated_at
                 FROM bh_tasks t
                 WHERE t.status = 'failed'
                   AND {$noActiveLink}
                 ORDER BY t.updated_at, t.id
                 LIMIT 1) AS oldest_failed,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM bh_tasks t
                     WHERE t.status IN ('consumed', 'failed')
                       AND (
                           (t.status = 'consumed' AND t.updated_at < ?::timestamptz)
                           OR (t.status = 'failed' AND t.updated_at < ?::timestamptz)
                       )
                       AND {$noActiveLink}
                     ORDER BY t.status, t.updated_at, t.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$consumedCutoff->format('Y-m-d H:i:s.uP'), $failedCutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing BrowseHub task retention metrics.');

        $consumed = $this->ageAndLag($row->nullableString('oldest_consumed'), $now, $consumedCutoff, 0);
        $failed = $this->ageAndLag($row->nullableString('oldest_failed'), $now, $failedCutoff, 0);

        return [
            'lag_seconds' => max($consumed['lag_seconds'], $failed['lag_seconds']),
            'oldest_row_age_seconds' => max($consumed['oldest_row_age_seconds'], $failed['oldest_row_age_seconds']),
            'backlog' => $row->int('backlog'),
        ];
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function detailSnapshotMetrics(DateTimeImmutable $now, int $ttlHours, int $batchLimit): array
    {
        $cutoff = $now->modify("-{$ttlHours} hours");
        $deletable = self::DETAIL_SNAPSHOT_DELETABLE_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT s.created_at
                 FROM prc_detail_snapshots s
                 WHERE {$deletable}
                 ORDER BY s.created_at, s.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_detail_snapshots s
                     WHERE s.created_at < ?::timestamptz
                       AND {$deletable}
                     ORDER BY s.created_at, s.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing detail snapshot retention metrics.');

        return $this->ageAndLag($row->nullableString('oldest'), $now, $cutoff, $row->int('backlog'));
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function processWorkMetrics(DateTimeImmutable $now, int $ttlHours, int $batchLimit): array
    {
        $cutoff = $now->modify("-{$ttlHours} hours");
        $terminalStates = self::TERMINAL_WORK_STATES_SQL;
        $unreferenced = self::PROCESS_WORK_UNREFERENCED_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT w.updated_at
                 FROM prc_process_work w
                 WHERE w.state IN ({$terminalStates})
                   AND {$unreferenced}
                 ORDER BY w.updated_at, w.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_process_work w
                     WHERE w.state IN ({$terminalStates})
                       AND w.updated_at < ?::timestamptz
                       AND {$unreferenced}
                     ORDER BY w.updated_at, w.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing process work retention metrics.');

        return $this->ageAndLag($row->nullableString('oldest'), $now, $cutoff, $row->int('backlog'));
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function operationIntentMetrics(DateTimeImmutable $now, int $ttlHours, int $batchLimit): array
    {
        $cutoff = $now->modify("-{$ttlHours} hours");
        $unreferenced = self::OPERATION_INTENT_UNREFERENCED_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT i.requested_at
                 FROM prc_operation_intents i
                 WHERE i.state = 'terminal'
                   AND i.next_due_at IS NULL
                   AND {$unreferenced}
                 ORDER BY i.requested_at, i.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_operation_intents i
                     WHERE i.state = 'terminal'
                       AND i.next_due_at IS NULL
                       AND i.requested_at < ?::timestamptz
                       AND {$unreferenced}
                     ORDER BY i.requested_at, i.id
                     LIMIT ?
                 ) bounded) AS backlog
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing operation intent retention metrics.');

        return $this->ageAndLag($row->nullableString('oldest'), $now, $cutoff, $row->int('backlog'));
    }

    public function effectiveBrowseHubFailedTtlHours(int $consumedTtlHours): int
    {
        if ($consumedTtlHours === 0) {
            return 0;
        }

        return max($consumedTtlHours, Config::integer('retention.tables.bh_tasks.failed_ttl_hours', 720));
    }

    /**
     * @param  list<int|string>  $selectBindings
     * @param  list<int|string>  $deleteBindings
     */
    private function runBoundedBatch(
        CleanupContext $context,
        string $selectSql,
        array $selectBindings,
        string $deleteSql,
        array $deleteBindings,
    ): CleanupResult {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($context, $nested, $selectSql, $selectBindings, $deleteSql, $deleteBindings): CleanupResult {
            $saved = $nested ? $this->timeouts->readLocalTimeouts() : null;
            try {
                if (($stop = $context->budget?->stopReason()) !== null) {
                    return new CleanupResult(reason: $stop);
                }
                $remaining = $context->budget?->remainingMs() ?? 50_000;
                if ($remaining < 101) {
                    return new CleanupResult(reason: 'partial_budget');
                }
                $this->boundTimeouts($remaining);

                $rows = $context->dryRun
                    ? DB::select($selectSql, $selectBindings)
                    : DB::select($deleteSql, $deleteBindings, useReadPdo: false);

                return CleanupResult::counted(count($rows), $context->dryRun);
            } finally {
                if ($saved !== null) {
                    $this->timeouts->restoreLocalTimeouts($saved);
                }
            }
        });
    }

    /**
     * Выполняет dry-run через SELECT либо двухшаговое удаление (FOR UPDATE SKIP LOCKED + DELETE с новым снимком READ COMMITTED).
     *
     * @param  list<int|string>  $selectBindings
     * @param  callable(string): string  $deleteSqlBuilder
     * @param  list<int|string>  $deleteExtraBindings
     */
    private function runLockedRecheckedBatch(
        CleanupContext $context,
        string $selectSql,
        array $selectBindings,
        string $lockSql,
        callable $deleteSqlBuilder,
        array $deleteExtraBindings,
    ): CleanupResult {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($context, $nested, $selectSql, $selectBindings, $lockSql, $deleteSqlBuilder, $deleteExtraBindings): CleanupResult {
            $saved = $nested ? $this->timeouts->readLocalTimeouts() : null;
            try {
                if (($stop = $context->budget?->stopReason()) !== null) {
                    return new CleanupResult(reason: $stop);
                }
                $remaining = $context->budget?->remainingMs() ?? 50_000;
                if ($remaining < 101) {
                    return new CleanupResult(reason: 'partial_budget');
                }
                $this->boundTimeouts($remaining);

                if ($context->dryRun) {
                    $rows = DB::select($selectSql, $selectBindings);

                    return CleanupResult::counted(count($rows), true);
                }

                $lockedRows = DB::select($lockSql, $selectBindings, useReadPdo: false);
                if ($lockedRows === []) {
                    return CleanupResult::counted(0, false);
                }

                $ids = array_map(static fn (mixed $row): string => SqlRow::from($row)->string('id'), $lockedRows);
                $placeholders = implode(', ', array_fill(0, count($ids), '?::uuid'));
                $deletedRows = DB::select(
                    $deleteSqlBuilder($placeholders),
                    [...$ids, ...$deleteExtraBindings],
                    useReadPdo: false,
                );

                return CleanupResult::counted(count($deletedRows), false);
            } finally {
                if ($saved !== null) {
                    $this->timeouts->restoreLocalTimeouts($saved);
                }
            }
        });
    }

    private function assertBounds(CleanupContext $context): void
    {
        $maxBatch = max(1, Config::integer('retention.max_batch_size', 10_000));
        if ($context->ttlHours < 0 || $context->limit < 1 || $context->limit > $maxBatch) {
            throw new InvalidArgumentException('Invalid operational retention bounds.');
        }
    }

    private function formatCutoff(DateTimeImmutable $now, int $ttlHours): string
    {
        return $now->modify("-{$ttlHours} hours")->format('Y-m-d H:i:s.uP');
    }

    private function boundTimeouts(int $remainingMs): void
    {
        $timeout = max(1, min(10_000, $remainingMs - 100));
        $this->timeouts->restoreLocalTimeouts([
            'lock_timeout' => min(1000, $timeout).'ms',
            'statement_timeout' => $timeout.'ms',
        ]);
    }

    private function tableBytes(string $table): int
    {
        $qualified = match ($table) {
            self::TABLE_ADMISSION_GROUPS => 'public.prc_admission_groups',
            self::TABLE_STORAGE_RESERVATIONS => 'public.prc_storage_reservations',
            self::TABLE_BROWSEHUB_TASKS => 'public.bh_tasks',
            self::TABLE_DETAIL_SNAPSHOTS => 'public.prc_detail_snapshots',
            self::TABLE_PROCESS_WORK => 'public.prc_process_work',
            self::TABLE_OPERATION_INTENTS => 'public.prc_operation_intents',
            default => throw new InvalidArgumentException("Unsupported operational retention table: {$table}"),
        };

        $row = LedgerRow::one('SELECT pg_total_relation_size(?::regclass)::bigint AS table_bytes', [$qualified]);

        return max(0, $row?->int('table_bytes') ?? 0);
    }

    /** @return array{lag_seconds: int, oldest_row_age_seconds: int, backlog: int} */
    private function ageAndLag(?string $oldest, DateTimeImmutable $now, DateTimeImmutable $cutoff, int $backlog): array
    {
        if ($oldest === null) {
            return [
                'lag_seconds' => 0,
                'oldest_row_age_seconds' => 0,
                'backlog' => $backlog,
            ];
        }

        $oldestTs = (new DateTimeImmutable($oldest))->getTimestamp();

        return [
            'lag_seconds' => max(0, $cutoff->getTimestamp() - $oldestTs),
            'oldest_row_age_seconds' => max(0, $now->getTimestamp() - $oldestTs),
            'backlog' => $backlog,
        ];
    }
}
