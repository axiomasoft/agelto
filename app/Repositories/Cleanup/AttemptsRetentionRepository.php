<?php

declare(strict_types=1);

namespace App\Repositories\Cleanup;

use App\Repositories\Procurement\Process\Infrastructure\ProcessTransactionTimeoutRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Cleanup\CleanupContext;
use App\Services\Cleanup\CleanupResult;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use DateTimeImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * FK-safe retention для prc_process_attempts по ADR 0013 (Вариант A):
 * 1) идемпотентный перенос сбойных завершённых попыток старше TTL в prc_process_failures;
 * 2) обнуление last_failure_attempt_id только у завершённых работ вне карантина;
 * 3) ограниченное батч-удаление терминальных попыток без оставшихся ссылок по всем 8 FK.
 */
final readonly class AttemptsRetentionRepository
{
    public const string TABLE_ATTEMPTS = 'prc_process_attempts';

    public const string TABLE_FAILURES = 'prc_process_failures';

    public const int DEFAULT_TTL_HOURS = 720;

    public const int DEFAULT_BATCH_LIMIT = 5000;

    private const string TERMINAL_WORK_STATES_SQL = "'succeeded', 'failed_item', 'cancelled', 'superseded'";

    private const string FAILURE_PREDICATE_SQL = <<<'SQL'
        (
            a.fault_signature IS NOT NULL
            OR a.failure_class IS NOT NULL
            OR a.error_code IS NOT NULL
            OR a.terminal_kind IN ('blocked', 'failed_item', 'interrupted', 'handler_fault', 'fault')
        )
        SQL;

    /**
     * Проверяет все 8 входящих FK на prc_process_attempts:
     * 1. prc_process_work.last_failure_attempt_id
     * 2. prc_admission_groups.attempt_id
     * 3. prc_analysis_llm_requests.attempt_id
     * 4. prc_observations.attempt_id
     * 5. prc_outbound_operations.parent_attempt_id
     * 6. prc_storage_reservations.attempt_id
     * 7. prc_storage_reservations.(attempt_id, work_id) — строго покрыто условием sr.attempt_id = a.id
     * 8. prc_storage_reservations.repair_attempt_id
     */
    private const string UNREFERENCED_NON_WORK_FKS_SQL = <<<'SQL'
        NOT EXISTS (
            SELECT 1 FROM prc_admission_groups g WHERE g.attempt_id = a.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM prc_analysis_llm_requests r WHERE r.attempt_id = a.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM prc_observations o WHERE o.attempt_id = a.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM prc_outbound_operations op WHERE op.parent_attempt_id = a.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM prc_storage_reservations sr WHERE sr.attempt_id = a.id
        )
        AND NOT EXISTS (
            SELECT 1 FROM prc_storage_reservations sr WHERE sr.repair_attempt_id = a.id
        )
        SQL;

    private const string ARCHIVED_OR_NON_FAILURE_SQL = '((NOT '.self::FAILURE_PREDICATE_SQL.') OR EXISTS (SELECT 1 FROM prc_process_failures f WHERE f.attempt_id = a.id))';

    public function __construct(
        private ProcessTransactionTimeoutRepository $timeouts,
        private ProcessClock $clock,
    ) {}

    public function runRetention(CleanupContext $context): CleanupResult
    {
        $this->assertBounds($context);

        if ($context->dryRun) {
            return $this->preview($context);
        }

        $archived = $this->archiveFailures($context);
        if ($archived['reason'] !== null) {
            return new CleanupResult(
                eligible: 0,
                deleted: 0,
                archived: $archived['count'],
                reason: $archived['reason'],
            );
        }

        $cleared = $this->clearTerminalLastFailureAttemptIds($context);
        if ($cleared['reason'] !== null) {
            return new CleanupResult(
                eligible: 0,
                deleted: 0,
                archived: $archived['count'],
                reason: $cleared['reason'],
            );
        }

        $deleted = $this->deleteUnreferencedTerminalAttempts($context);

        return new CleanupResult(
            eligible: $deleted['eligible'],
            deleted: $deleted['count'],
            archived: $archived['count'],
            reason: $deleted['reason'],
        );
    }

    /** @return array{count: int, reason: ?string} */
    public function archiveFailures(CleanupContext $context): array
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $isFailure = self::FAILURE_PREDICATE_SQL;

        $selectSql = <<<SQL
            SELECT a.id
            FROM prc_process_attempts a
            WHERE a.finished_at IS NOT NULL
              AND a.terminal_kind IS NOT NULL
              AND a.finished_at < ?::timestamptz
              AND {$isFailure}
              AND NOT EXISTS (
                  SELECT 1 FROM prc_process_failures f WHERE f.attempt_id = a.id
              )
            ORDER BY a.finished_at, a.id
            LIMIT ?
            SQL;

        $insertSql = <<<SQL
            WITH picked AS (
                SELECT a.id, a.work_id, a.generation, a.handler_version, a.terminal_kind,
                       a.fault_signature, a.failure_class, a.error_code, a.error_summary,
                       a.peak_memory_bytes, a.failure_context, a.failure_context_schema_version,
                       a.started_at, a.finished_at
                FROM prc_process_attempts a
                WHERE a.finished_at IS NOT NULL
                  AND a.terminal_kind IS NOT NULL
                  AND a.finished_at < ?::timestamptz
                  AND {$isFailure}
                  AND NOT EXISTS (
                      SELECT 1 FROM prc_process_failures f WHERE f.attempt_id = a.id
                  )
                ORDER BY a.finished_at, a.id
                LIMIT ?
            )
            INSERT INTO prc_process_failures (
                attempt_id, work_id, generation, handler_version, terminal_kind,
                fault_signature, failure_class, error_code, error_summary,
                peak_memory_bytes, failure_context, failure_context_schema_version,
                started_at, finished_at
            )
            SELECT id, work_id, generation, handler_version, terminal_kind,
                   fault_signature, failure_class, error_code, error_summary,
                   peak_memory_bytes, failure_context, failure_context_schema_version,
                   started_at, finished_at
            FROM picked
            ON CONFLICT (attempt_id) DO NOTHING
            RETURNING attempt_id
            SQL;

        $result = $this->runBoundedStep(
            $context,
            $context->dryRun ? $selectSql : $insertSql,
            [$cutoff, $context->limit],
            readOnly: $context->dryRun,
        );

        return ['count' => $result['count'], 'reason' => $result['reason']];
    }

    /** @return array{count: int, reason: ?string} */
    public function clearTerminalLastFailureAttemptIds(CleanupContext $context): array
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $terminalStates = self::TERMINAL_WORK_STATES_SQL;
        $archivedOrNonFailure = self::ARCHIVED_OR_NON_FAILURE_SQL;

        $selectSql = <<<SQL
            SELECT w.id
            FROM prc_process_work w
            JOIN prc_process_attempts a ON a.id = w.last_failure_attempt_id
            WHERE w.last_failure_attempt_id IS NOT NULL
              AND w.state IN ({$terminalStates})
              AND w.quarantine_tier IS NULL
              AND a.finished_at IS NOT NULL
              AND a.terminal_kind IS NOT NULL
              AND a.finished_at < ?::timestamptz
              AND {$archivedOrNonFailure}
            ORDER BY a.finished_at, w.id
            LIMIT ?
            SQL;

        $updateSql = <<<SQL
            WITH picked AS (
                {$selectSql}
                FOR UPDATE OF w SKIP LOCKED
            )
            UPDATE prc_process_work w
            SET last_failure_attempt_id = NULL
            FROM picked
            WHERE w.id = picked.id
              AND w.last_failure_attempt_id IS NOT NULL
              AND w.state IN ({$terminalStates})
              AND w.quarantine_tier IS NULL
            RETURNING w.id
            SQL;

        $result = $this->runBoundedStep(
            $context,
            $context->dryRun ? $selectSql : $updateSql,
            [$cutoff, $context->limit],
            readOnly: $context->dryRun,
        );

        return ['count' => $result['count'], 'reason' => $result['reason']];
    }

    /** @return array{eligible: int, count: int, reason: ?string} */
    public function deleteUnreferencedTerminalAttempts(CleanupContext $context): array
    {
        $this->assertBounds($context);
        $cutoff = $this->formatCutoff($context->now, $context->ttlHours);
        $terminalStates = self::TERMINAL_WORK_STATES_SQL;
        $nonWorkFks = self::UNREFERENCED_NON_WORK_FKS_SQL;
        $archivedOrNonFailure = self::ARCHIVED_OR_NON_FAILURE_SQL;

        if ($context->dryRun) {
            $previewSql = <<<SQL
                SELECT a.id
                FROM prc_process_attempts a
                JOIN prc_process_work w ON w.id = a.work_id
                WHERE w.state IN ({$terminalStates})
                  AND w.quarantine_tier IS NULL
                  AND a.finished_at IS NOT NULL
                  AND a.terminal_kind IS NOT NULL
                  AND a.finished_at < ?::timestamptz
                  AND NOT EXISTS (
                      SELECT 1
                      FROM prc_process_work pw
                      WHERE pw.last_failure_attempt_id = a.id
                        AND (pw.state NOT IN ({$terminalStates}) OR pw.quarantine_tier IS NOT NULL)
                  )
                  AND {$nonWorkFks}
                ORDER BY a.finished_at, a.id
                LIMIT ?
                SQL;

            $result = $this->runBoundedStep($context, $previewSql, [$cutoff, $context->limit], readOnly: true);

            return ['eligible' => $result['count'], 'count' => 0, 'reason' => $result['reason']];
        }

        $deleteSql = <<<SQL
            WITH picked AS (
                SELECT a.id
                FROM prc_process_attempts a
                JOIN prc_process_work w ON w.id = a.work_id
                WHERE w.state IN ({$terminalStates})
                  AND w.quarantine_tier IS NULL
                  AND a.finished_at IS NOT NULL
                  AND a.terminal_kind IS NOT NULL
                  AND a.finished_at < ?::timestamptz
                  AND {$archivedOrNonFailure}
                  AND NOT EXISTS (
                      SELECT 1 FROM prc_process_work pw WHERE pw.last_failure_attempt_id = a.id
                  )
                  AND {$nonWorkFks}
                ORDER BY a.finished_at, a.id
                LIMIT ?
                FOR UPDATE OF w, a SKIP LOCKED
            )
            DELETE FROM prc_process_attempts a
            USING picked
            WHERE a.id = picked.id
              AND a.finished_at IS NOT NULL
              AND a.terminal_kind IS NOT NULL
              AND a.finished_at < ?::timestamptz
              AND {$archivedOrNonFailure}
              AND NOT EXISTS (
                  SELECT 1 FROM prc_process_work pw WHERE pw.last_failure_attempt_id = a.id
              )
              AND {$nonWorkFks}
            RETURNING a.id
            SQL;

        $result = $this->runBoundedStep($context, $deleteSql, [$cutoff, $context->limit, $cutoff], readOnly: false);

        return ['eligible' => $result['count'], 'count' => $result['count'], 'reason' => $result['reason']];
    }

    /**
     * @return array{
     *     lag_seconds: int,
     *     saturated: bool,
     *     oldest_row_age_seconds: int,
     *     table_bytes: int,
     *     failures_count: int,
     *     failures_bytes: int
     * }
     */
    public function collectMetrics(
        ?DateTimeImmutable $now = null,
        int $ttlHours = self::DEFAULT_TTL_HOURS,
        int $batchLimit = self::DEFAULT_BATCH_LIMIT,
    ): array {
        $at = $now ?? $this->clock->dbNow()->value;
        $cutoff = $at->modify("-{$ttlHours} hours");
        $terminalStates = self::TERMINAL_WORK_STATES_SQL;
        $nonWorkFks = self::UNREFERENCED_NON_WORK_FKS_SQL;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                (SELECT a.finished_at
                 FROM prc_process_attempts a
                 JOIN prc_process_work w ON w.id = a.work_id
                 WHERE w.state IN ({$terminalStates})
                   AND w.quarantine_tier IS NULL
                   AND a.finished_at IS NOT NULL
                   AND a.terminal_kind IS NOT NULL
                   AND NOT EXISTS (
                       SELECT 1
                       FROM prc_process_work pw
                       WHERE pw.last_failure_attempt_id = a.id
                         AND (pw.state NOT IN ({$terminalStates}) OR pw.quarantine_tier IS NOT NULL)
                   )
                   AND {$nonWorkFks}
                 ORDER BY a.finished_at, a.id
                 LIMIT 1) AS oldest,
                (SELECT count(*)
                 FROM (
                     SELECT 1
                     FROM prc_process_attempts a
                     JOIN prc_process_work w ON w.id = a.work_id
                     WHERE w.state IN ({$terminalStates})
                       AND w.quarantine_tier IS NULL
                       AND a.finished_at IS NOT NULL
                       AND a.terminal_kind IS NOT NULL
                       AND a.finished_at < ?::timestamptz
                       AND NOT EXISTS (
                           SELECT 1
                           FROM prc_process_work pw
                           WHERE pw.last_failure_attempt_id = a.id
                             AND (pw.state NOT IN ({$terminalStates}) OR pw.quarantine_tier IS NOT NULL)
                       )
                       AND {$nonWorkFks}
                     ORDER BY a.finished_at, a.id
                     LIMIT ?
                 ) bounded) AS backlog,
                (SELECT pg_total_relation_size('public.prc_process_attempts'::regclass)::bigint) AS table_bytes,
                (SELECT count(*)::bigint FROM prc_process_failures) AS failures_count,
                (SELECT pg_total_relation_size('public.prc_process_failures'::regclass)::bigint) AS failures_bytes
            SQL,
            [$cutoff->format('Y-m-d H:i:s.uP'), $batchLimit],
        ) ?? throw new \LogicException('Missing process attempts retention metrics.');

        $oldest = $row->nullableString('oldest');
        $lagSeconds = 0;
        $oldestAgeSeconds = 0;
        if ($oldest !== null) {
            $oldestTs = (new DateTimeImmutable($oldest))->getTimestamp();
            $lagSeconds = max(0, $cutoff->getTimestamp() - $oldestTs);
            $oldestAgeSeconds = max(0, $at->getTimestamp() - $oldestTs);
        }

        return [
            'lag_seconds' => $lagSeconds,
            'saturated' => $row->int('backlog') >= $batchLimit,
            'oldest_row_age_seconds' => $oldestAgeSeconds,
            'table_bytes' => max(0, $row->int('table_bytes')),
            'failures_count' => max(0, $row->int('failures_count')),
            'failures_bytes' => max(0, $row->int('failures_bytes')),
        ];
    }

    private function preview(CleanupContext $context): CleanupResult
    {
        $deleted = $this->deleteUnreferencedTerminalAttempts($context);

        return new CleanupResult(
            eligible: $deleted['eligible'],
            deleted: 0,
            archived: 0,
            reason: $deleted['reason'],
        );
    }

    /**
     * @param  list<int|string>  $bindings
     * @return array{count: int, reason: ?string}
     */
    private function runBoundedStep(CleanupContext $context, string $sql, array $bindings, bool $readOnly): array
    {
        $nested = DB::transactionLevel() > 0;

        return DB::transaction(function () use ($context, $nested, $sql, $bindings, $readOnly): array {
            $saved = $nested ? $this->timeouts->readLocalTimeouts() : null;
            try {
                if (($stop = $context->budget?->stopReason()) !== null) {
                    return ['count' => 0, 'reason' => $stop];
                }
                $remaining = $context->budget?->remainingMs() ?? 50_000;
                if ($remaining < 101) {
                    return ['count' => 0, 'reason' => 'partial_budget'];
                }
                $timeout = max(1, min(10_000, $remaining - 100));
                $this->timeouts->restoreLocalTimeouts([
                    'lock_timeout' => min(1000, $timeout).'ms',
                    'statement_timeout' => $timeout.'ms',
                ]);

                $rows = $readOnly
                    ? DB::select($sql, $bindings)
                    : DB::select($sql, $bindings, useReadPdo: false);

                return ['count' => count($rows), 'reason' => null];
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
            throw new InvalidArgumentException('Invalid process attempts retention bounds.');
        }
    }

    private function formatCutoff(DateTimeImmutable $now, int $ttlHours): string
    {
        return $now->modify("-{$ttlHours} hours")->format('Y-m-d H:i:s.uP');
    }
}
