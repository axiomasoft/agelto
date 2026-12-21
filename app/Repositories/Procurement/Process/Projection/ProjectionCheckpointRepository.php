<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Projection;

use App\Dto\Procurement\Process\Projection\MetricTotalRow;
use App\Enums\Procurement\Process\Core\OutboxKind;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Единственный writer/reader таблицы `prc_process_projection_checkpoints` и SQL-инвариантов
 * закрытости окна переходов (ADR 0012). Строки checkpoint неизменяемы: допускается только INSERT.
 */
final readonly class ProjectionCheckpointRepository
{
    private const string INITIAL_DIGEST_SEED = 'projection-digest:v1';

    /**
     * Выполняет операцию в одном REPEATABLE READ снимке (в outermost tx); во вложенной тестовой
     * транзакции использует уже открытый снимок вызывающего.
     *
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    public function inRepeatableReadTransaction(Closure $operation): mixed
    {
        $outermost = DB::connection()->transactionLevel() === 0;

        return DB::transaction(static function () use ($operation, $outermost): mixed {
            if ($outermost) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                DB::statement("SET LOCAL lock_timeout = '2s'");
                DB::statement("SET LOCAL statement_timeout = '30s'");
            }

            return $operation();
        }, attempts: 1);
    }

    /**
     * Возвращает последний неизменяемый checkpoint проектора или null, если checkpoint ещё не снимался.
     *
     * @return array{
     *     projector_key: string,
     *     checkpoint_generation: int,
     *     covered_until: string,
     *     totals: list<MetricTotalRow>,
     *     event_count: int,
     *     digest: string,
     *     created_at: string,
     * }|null
     */
    public function latestCheckpoint(string $projectorKey): ?array
    {
        $row = LedgerRow::one(
            'SELECT projector_key, checkpoint_generation, covered_until::text AS covered_until,
                    totals_json::text AS totals_json, event_count, digest, created_at::text AS created_at
             FROM prc_process_projection_checkpoints
             WHERE projector_key = ?
             ORDER BY checkpoint_generation DESC
             LIMIT 1',
            [$projectorKey],
        );

        return $row === null ? null : self::hydrateCheckpoint($row);
    }

    /**
     * Минимальная граница `covered_until` среди последних checkpoint всех указанных проекторов.
     * Возвращает null, если хотя бы у одного проектора checkpoint отсутствует.
     *
     * @param  list<string>  $projectorKeys
     */
    public function minCoveredUntil(array $projectorKeys): ?string
    {
        $uniqueKeys = array_values(array_unique($projectorKeys));
        if ($uniqueKeys === []) {
            return null;
        }
        $placeholders = LedgerRow::placeholders(count($uniqueKeys));
        $row = LedgerRow::one(
            <<<SQL
            SELECT
                count(DISTINCT projector_key) AS covered_count,
                min(covered_until)::text AS min_covered_until
            FROM (
                SELECT DISTINCT ON (projector_key)
                    projector_key,
                    covered_until
                FROM prc_process_projection_checkpoints
                WHERE projector_key IN ({$placeholders})
                ORDER BY projector_key, checkpoint_generation DESC
            ) latest
            SQL,
            $uniqueKeys,
        );
        if ($row === null || $row->int('covered_count') !== count($uniqueKeys)) {
            return null;
        }

        return $row->nullableString('min_covered_until');
    }

    /**
     * Проверяет, что событие с `occurred_at` уже закрыто последним checkpoint проектора:
     * `occurred_at < latest_checkpoint.covered_until`.
     */
    public function isCoveredByCheckpoint(string $projectorKey, string $occurredAt): bool
    {
        return (LedgerRow::one(
            <<<'SQL'
            SELECT EXISTS (
                SELECT 1
                FROM (
                    SELECT covered_until
                    FROM prc_process_projection_checkpoints
                    WHERE projector_key = ?
                    ORDER BY checkpoint_generation DESC
                    LIMIT 1
                ) cp
                WHERE ?::timestamptz < cp.covered_until
            ) AS covered
            SQL,
            [$projectorKey, $occurredAt],
        ) ?? throw new \LogicException('Checkpoint coverage query always returns a row.'))->bool('covered');
    }

    /**
     * Проверяет, что окно `(-inf, coveredUntil)` закрыто для проектора: нет pending projection
     * outbox в окне и нет неприменённых projection-required переходов в окне.
     *
     * @param  list<string>  $entityKinds
     */
    public function verifyWindowClosed(string $projectorKey, array $entityKinds, string $coveredUntil): bool
    {
        return $this->windowClosureStatus($projectorKey, $entityKinds, $coveredUntil)['closed'];
    }

    /**
     * Детальный вердикт закрытости окна: разделяет pending projection outbox и unapplied transitions.
     *
     * @param  list<string>  $entityKinds
     * @return array{closed: bool, pending_outbox: bool, unapplied_transitions: bool}
     */
    public function windowClosureStatus(string $projectorKey, array $entityKinds, string $coveredUntil, ?string $coveredFrom = null): array
    {
        $kindPlaceholders = LedgerRow::placeholders(count($entityKinds));
        $coveredFromClause = $coveredFrom !== null ? 'AND t.occurred_at >= ?::timestamptz' : '';
        $bindings = [
            OutboxKind::Projection->value,
            ...$entityKinds,
            $coveredUntil,
            $coveredUntil,
            $projectorKey,
            ...$entityKinds,
        ];
        if ($coveredFrom !== null) {
            $bindings[] = $coveredFrom;
        }
        $bindings[] = $coveredUntil;

        $row = LedgerRow::one(
            <<<SQL
            SELECT
                EXISTS (
                    SELECT 1
                    FROM prc_process_outbox o
                    LEFT JOIN prc_process_transitions t
                      ON t.event_id = CASE
                          WHEN o.dedup_key ~ '^project:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                          THEN substring(o.dedup_key FROM 9)::uuid
                      END
                    WHERE o.kind = ?
                      AND o.published_at IS NULL
                      AND (
                          t.event_id IS NULL
                          OR t.entity_kind IN ({$kindPlaceholders})
                      )
                      AND (
                          o.created_at <= ?::timestamptz
                          OR (t.event_id IS NOT NULL AND t.occurred_at < ?::timestamptz)
                      )
                ) AS pending_outbox,
                EXISTS (
                    SELECT 1
                    FROM prc_process_transitions t
                    LEFT JOIN prc_process_projection_receipts r
                      ON r.projector_key = ?
                     AND r.event_occurred_at = t.occurred_at
                     AND r.event_id = t.event_id
                    WHERE t.entity_kind IN ({$kindPlaceholders})
                      AND NOT (
                          t.entity_kind = 'work'
                          AND t.previous_state = 'admitted'
                          AND t.new_state = 'admitted'
                          AND t.reason_code = 'capacity_wait'
                      )
                      {$coveredFromClause}
                      AND t.occurred_at < ?::timestamptz
                      AND r.event_id IS NULL
                ) AS unapplied_transitions
            SQL,
            $bindings,
        ) ?? throw new \LogicException('Window closure query always returns a row.');

        $pendingOutbox = $row->bool('pending_outbox');
        $unapplied = $row->bool('unapplied_transitions');

        return [
            'closed' => ! $pendingOutbox && ! $unapplied,
            'pending_outbox' => $pendingOutbox,
            'unapplied_transitions' => $unapplied,
        ];
    }

    /** Проверяет `covered_until <= clock_timestamp() - safety_margin` по часам PostgreSQL. */
    public function isWithinSafetyMargin(string $coveredUntil, int $safetyMarginSeconds): bool
    {
        if ($safetyMarginSeconds < 1) {
            return false;
        }

        return (LedgerRow::one(
            'SELECT (?::timestamptz <= clock_timestamp() - make_interval(secs => ?)) AS ok',
            [$coveredUntil, $safetyMarginSeconds],
        ) ?? throw new \LogicException('Safety margin query always returns a row.'))->bool('ok');
    }

    /** Верхняя граница окна по умолчанию: `date_trunc('second', clock_timestamp()) - safety_margin`. */
    public function defaultCoveredUntil(int $safetyMarginSeconds): string
    {
        if ($safetyMarginSeconds < 1) {
            throw new \InvalidArgumentException('Safety margin must be a positive number of seconds.');
        }

        return (LedgerRow::one(
            "SELECT (date_trunc('second', clock_timestamp()) - make_interval(secs => ?))::text AS covered_until",
            [$safetyMarginSeconds],
        ) ?? throw new \LogicException('Default covered_until query always returns a row.'))->string('covered_until');
    }

    /** Точное сравнение двух timestamptz в PostgreSQL (-1, 0, 1) независимо от текстового формата. */
    public function compareTimestamps(string $left, string $right): int
    {
        return (LedgerRow::one(
            'SELECT CASE WHEN ?::timestamptz < ?::timestamptz THEN -1 WHEN ?::timestamptz > ?::timestamptz THEN 1 ELSE 0 END AS cmp',
            [$left, $right, $left, $right],
        ) ?? throw new \LogicException('Timestamp comparison query always returns a row.'))->int('cmp');
    }

    /**
     * Вставляет неизменяемую строку checkpoint под caller transaction + FOR UPDATE state.
     *
     * @param  list<MetricTotalRow>  $totals
     * @return array{
     *     projector_key: string,
     *     checkpoint_generation: int,
     *     covered_until: string,
     *     totals: list<MetricTotalRow>,
     *     event_count: int,
     *     digest: string,
     *     created_at: string,
     * }
     */
    public function storeCheckpoint(
        string $projectorKey,
        int $checkpointGeneration,
        string $coveredUntil,
        array $totals,
        int $eventCount,
        string $digest,
    ): array {
        CallerTransaction::require('Projection checkpoint insert');
        if ($checkpointGeneration < 1) {
            throw new \InvalidArgumentException('Checkpoint generation must be positive.');
        }
        if ($eventCount < 0) {
            throw new \InvalidArgumentException('Checkpoint event_count cannot be negative.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
            throw new \InvalidArgumentException('Checkpoint digest must be a 64-char lowercase hex string.');
        }

        $serializedTotals = self::encodeTotals($totals);
        $row = LedgerRow::one(
            'INSERT INTO prc_process_projection_checkpoints
                (projector_key, checkpoint_generation, covered_until, totals_json, event_count, digest, created_at)
             VALUES (?, ?, ?::timestamptz, ?::jsonb, ?, ?, clock_timestamp())
             RETURNING projector_key, checkpoint_generation, covered_until::text AS covered_until,
                       totals_json::text AS totals_json, event_count, digest, created_at::text AS created_at',
            [$projectorKey, $checkpointGeneration, $coveredUntil, $serializedTotals, $eventCount, $digest],
        ) ?? throw new \LogicException('Checkpoint insert must return stored row.');

        return self::hydrateCheckpoint($row);
    }

    /** Начальный 32-байтный аккумулятор коммутативного digest пустого множества событий. */
    public static function initialDigestBytes(): string
    {
        return hash('sha256', self::INITIAL_DIGEST_SEED, true);
    }

    /** Восстанавливает 32-байтный аккумулятор из 64-символьного hex digest checkpoint. */
    public static function digestBytesFromHex(string $hex): string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $hex) !== 1) {
            throw new \InvalidArgumentException('Invalid checkpoint digest hex.');
        }
        $bytes = hex2bin($hex);
        if ($bytes === false || strlen($bytes) !== 32) {
            throw new \LogicException('Failed to decode 32-byte digest hex.');
        }

        return $bytes;
    }

    /**
     * Коммутативное и ассоциативное сложение `(acc + SHA256(event_id)) mod 2^256`:
     * даёт побитово идентичный digest при полном rebuild, инкрементальном checkpoint и
     * checkpoint-rebuild независимо от порядка обхода событий.
     */
    public static function addEventToDigest(string $accBytes, string $eventId): string
    {
        $eventBytes = hash('sha256', $eventId, true);
        /** @var array<int, int>|false $a */
        $a = unpack('N8', $accBytes);
        /** @var array<int, int>|false $b */
        $b = unpack('N8', $eventBytes);
        if ($a === false || $b === false) {
            throw new \LogicException('Failed to unpack 256-bit digest accumulator.');
        }

        $out = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0, 8 => 0];
        $carry = 0;
        for ($i = 8; $i >= 1; $i--) {
            $sum = ($a[$i] ?? 0) + ($b[$i] ?? 0) + $carry;
            $out[$i] = $sum & 0xFFFFFFFF;
            $carry = $sum >> 32;
        }

        return pack('N8', $out[1], $out[2], $out[3], $out[4], $out[5], $out[6], $out[7], $out[8]);
    }

    public static function digestHex(string $accBytes): string
    {
        return bin2hex($accBytes);
    }

    /**
     * @param  list<MetricTotalRow>  $totals
     */
    private static function encodeTotals(array $totals): string
    {
        usort(
            $totals,
            static fn (MetricTotalRow $left, MetricTotalRow $right): int => ($left->metricKey <=> $right->metricKey)
                ?: ($left->dimensionKey <=> $right->dimensionKey),
        );

        $payload = array_map(
            static fn (MetricTotalRow $row): array => [
                'metric_key' => $row->metricKey,
                'dimension_key' => $row->dimensionKey,
                'value' => $row->value,
            ],
            $totals,
        );

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{
     *     projector_key: string,
     *     checkpoint_generation: int,
     *     covered_until: string,
     *     totals: list<MetricTotalRow>,
     *     event_count: int,
     *     digest: string,
     *     created_at: string,
     * }
     */
    private static function hydrateCheckpoint(LedgerRow $row): array
    {
        $decoded = json_decode($row->string('totals_json'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new \LogicException('Malformed totals_json in projection checkpoint.');
        }

        $totals = [];
        foreach ($decoded as $entry) {
            if (! is_array($entry)
                || ! is_string($entry['metric_key'] ?? null)
                || ! is_string($entry['dimension_key'] ?? null)
                || ! is_int($entry['value'] ?? null)) {
                throw new \LogicException('Malformed total entry in projection checkpoint.');
            }
            $totals[] = new MetricTotalRow($entry['metric_key'], $entry['dimension_key'], $entry['value']);
        }

        return [
            'projector_key' => $row->string('projector_key'),
            'checkpoint_generation' => $row->int('checkpoint_generation'),
            'covered_until' => $row->string('covered_until'),
            'totals' => $totals,
            'event_count' => $row->int('event_count'),
            'digest' => $row->string('digest'),
            'created_at' => $row->string('created_at'),
        ];
    }
}
