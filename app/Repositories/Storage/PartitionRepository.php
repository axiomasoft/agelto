<?php

declare(strict_types=1);

namespace App\Repositories\Storage;

use App\Repositories\Procurement\Process\Support\CallerTransaction;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Репозиторий низкоуровневых SQL-операций партиционирования PostgreSQL:
 * session-level advisory lock, pg_partman, чтение каталога pg_inherits/pg_class,
 * создание дневных/месячных партиций и снятие через DETACH PARTITION ... CONCURRENTLY строго вне TX.
 */
final readonly class PartitionRepository
{
    public const string TABLE_IDENTIFIER_PATTERN = '/^(?:[a-z][a-z0-9_]*\.)?[a-z][a-z0-9_]*$/D';

    public function tryAdvisoryLock(string $key): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return true;
        }

        /** @var object{acquired?: bool}|null $row */
        $row = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired', [$key]);

        return (bool) ($row->acquired ?? false);
    }

    public function releaseAdvisoryLock(string $key): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0)) AS released', [$key]);
    }

    public function isPgPartmanAvailable(): bool
    {
        return (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
    }

    /**
     * @return object{parent_table: string, retention: ?string, retention_keep_table: ?bool}|null
     */
    public function partmanConfig(string $partmanParent): ?object
    {
        /** @var object{parent_table?: mixed, retention?: mixed, retention_keep_table?: mixed}|null $row */
        $row = DB::selectOne(
            'SELECT parent_table, retention, retention_keep_table FROM partman.part_config WHERE parent_table = ?',
            [$partmanParent],
        );

        if ($row === null || ! is_string($row->parent_table ?? null)) {
            return null;
        }

        return (object) [
            'parent_table' => $row->parent_table,
            'retention' => is_string($row->retention ?? null) ? $row->retention : null,
            'retention_keep_table' => is_bool($row->retention_keep_table ?? null) ? $row->retention_keep_table : null,
        ];
    }

    public function runPartmanMaintenance(string $partmanParent): void
    {
        DB::transaction(static function () use ($partmanParent): void {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            DB::statement('SELECT partman.run_maintenance(?)', [$partmanParent]);
        });
    }

    /** @return object{oid: int, schema_name: string, table_name: string}|null */
    public function resolveParentTable(string $table): ?object
    {
        /** @var object{oid?: mixed, schema_name?: mixed, table_name?: mixed}|null $row */
        $row = DB::selectOne(
            'SELECT c.oid AS oid, n.nspname AS schema_name, c.relname AS table_name
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE c.oid = to_regclass(?)',
            [$table],
        );

        if ($row === null
            || ! is_numeric($row->oid ?? null)
            || ! is_string($row->schema_name ?? null)
            || ! is_string($row->table_name ?? null)) {
            return null;
        }

        return (object) [
            'oid' => (int) $row->oid,
            'schema_name' => $row->schema_name,
            'table_name' => $row->table_name,
        ];
    }

    public function isPartitionAttached(string $parentTable, string $partitionTable): bool
    {
        $this->assertValidIdentifier($parentTable);
        $this->assertValidIdentifier($partitionTable, 'Invalid partition identifier.');

        return DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM pg_inherits WHERE inhparent = to_regclass(?) AND inhrelid = to_regclass(?))',
            [$parentTable, $partitionTable],
        ) === true;
    }

    /** @return list<string> */
    public function attachedPartitionBounds(string $table): array
    {
        $this->assertValidIdentifier($table);

        $rows = DB::select(
            'SELECT pg_get_expr(c.relpartbound, c.oid) AS bounds FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = to_regclass(?)',
            [$table],
        );

        return $this->extractBoundsList($rows);
    }

    /**
     * Захватывает короткую SHARE UPDATE EXCLUSIVE блокировку на родительской таблице
     * с lock_timeout = 3s, читает текущие границы партиций и передаёт их в callback внутри той же TX.
     *
     * @param  callable(list<string>): void  $callback
     */
    public function withLockedParentBounds(string $table, callable $callback): void
    {
        $this->assertValidIdentifier($table);
        $lockSqlTarget = $this->formatTableSql($table);

        DB::transaction(function () use ($table, $lockSqlTarget, $callback): void {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            DB::statement("LOCK TABLE {$lockSqlTarget} IN SHARE UPDATE EXCLUSIVE MODE");

            $rows = DB::select(
                'SELECT pg_get_expr(c.relpartbound, c.oid) AS bounds FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = to_regclass(?)',
                [$table],
            );

            $callback($this->extractBoundsList($rows));
        });
    }

    public function createDailyPartition(string $parentTable, DateTimeImmutable $day): string
    {
        $utcDay = $day->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0, 0);
        $nextDay = $utcDay->modify('+1 day');
        $partitionName = $parentTable.'_'.$utcDay->format('Y_m_d');

        $this->createPartitionRange(
            parentTable: $parentTable,
            partitionName: $partitionName,
            fromIso: $utcDay->format(DateTimeImmutable::ATOM),
            toIso: $nextDay->format(DateTimeImmutable::ATOM),
        );

        return $partitionName;
    }

    public function createMonthlyPartition(string $parentTable, DateTimeImmutable $month): string
    {
        $utcMonth = $month->setTimezone(new DateTimeZone('UTC'))->modify('first day of this month')->setTime(0, 0, 0);
        $nextMonth = $utcMonth->modify('first day of next month')->setTime(0, 0, 0);
        $partitionName = $parentTable.'_'.$utcMonth->format('Y_m');

        $this->createPartitionRange(
            parentTable: $parentTable,
            partitionName: $partitionName,
            fromIso: $utcMonth->format(DateTimeImmutable::ATOM),
            toIso: $nextMonth->format(DateTimeImmutable::ATOM),
        );

        return $partitionName;
    }

    public function createPartitionRange(
        string $parentTable,
        string $partitionName,
        string $fromIso,
        string $toIso,
    ): void {
        $this->assertValidIdentifier($parentTable);
        $this->assertValidIdentifier($partitionName, 'Invalid partition identifier.');

        $parentSql = $this->formatTableSql($parentTable);
        $partitionSql = $this->formatTableSql($partitionName);

        // Deliberately no IF NOT EXISTS: an unrelated same-name table is a configuration error.
        DB::statement("CREATE TABLE {$partitionSql} PARTITION OF {$parentSql} FOR VALUES FROM ('{$fromIso}') TO ('{$toIso}')");
    }

    /**
     * Короткая транзакция: блокирует родительскую таблицу (lock_timeout = 3s), перепроверяет её OID
     * после получения блокировки и возвращает снимок прикреплённых дочерних партиций.
     *
     * @return array{
     *     parent_oid: int,
     *     parent_schema: string,
     *     parent_name: string,
     *     partitions: list<array{child_schema: string, child_name: string, bounds: string}>
     * }|null
     */
    public function listAttachedPartitionsLocked(string $table): ?array
    {
        $this->assertValidIdentifier($table);

        return DB::transaction(function () use ($table): ?array {
            DB::statement("SET LOCAL lock_timeout = '3s'");

            $parent = $this->resolveParentTable($table);
            if ($parent === null) {
                return null;
            }

            $quotedParent = $this->quoteQualifiedIdentifier($parent->schema_name, $parent->table_name);
            DB::statement("LOCK TABLE {$quotedParent} IN SHARE UPDATE EXCLUSIVE MODE");

            $lockedParent = $this->resolveParentTable($table);
            if ($lockedParent === null
                || $lockedParent->oid !== $parent->oid
                || $lockedParent->schema_name !== $parent->schema_name
                || $lockedParent->table_name !== $parent->table_name) {
                throw new RuntimeException("Parent table OID mismatch after acquiring lock for {$table}.");
            }

            $rows = DB::select(
                'SELECT cn.nspname AS child_schema, c.relname AS child_name, pg_get_expr(c.relpartbound, c.oid) AS bounds
                    FROM pg_inherits i
                    JOIN pg_class c ON c.oid = i.inhrelid
                    JOIN pg_namespace cn ON cn.oid = c.relnamespace
                    WHERE i.inhparent = ?
                    ORDER BY c.relname',
                [$lockedParent->oid],
            );

            $partitions = [];
            foreach ($rows as $row) {
                $attributes = is_object($row) ? get_object_vars($row) : [];
                $childSchema = $attributes['child_schema'] ?? null;
                $childName = $attributes['child_name'] ?? null;
                $bounds = $attributes['bounds'] ?? null;

                if (! is_string($childSchema) || $childSchema === ''
                    || ! is_string($childName) || $childName === ''
                    || ! is_string($bounds) || $bounds === '') {
                    continue;
                }

                $partitions[] = [
                    'child_schema' => $childSchema,
                    'child_name' => $childName,
                    'bounds' => $bounds,
                ];
            }

            return [
                'parent_oid' => $lockedParent->oid,
                'parent_schema' => $lockedParent->schema_name,
                'parent_name' => $lockedParent->table_name,
                'partitions' => $partitions,
            ];
        });
    }

    /**
     * Идемпотентный поиск уже отцепленных (detached) дочерних партиций данного родителя,
     * оставшихся после прерванного прогона между DETACH CONCURRENTLY и DROP TABLE.
     *
     * @return list<array{child_schema: string, child_name: string, qualified: string, from: DateTimeImmutable, to: DateTimeImmutable}>
     */
    public function findDetachedExpiredPartitions(
        string $parentSchema,
        string $parentName,
        string $interval,
        Carbon $cutoff,
    ): array {
        $rows = DB::select(
            "SELECT n.nspname AS child_schema, c.relname AS child_name
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = ?
                  AND c.relkind = 'r'
                  AND NOT c.relispartition
                  AND c.relname LIKE ? ESCAPE '\\'
                  AND NOT EXISTS (SELECT 1 FROM pg_inherits i WHERE i.inhrelid = c.oid)
                ORDER BY c.relname",
            [$parentSchema, str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $parentName).'\\_%'],
        );

        $prefix = preg_quote($parentName, '/');
        $pattern = $interval === 'daily'
            ? "/^{$prefix}_(?:(?P<y1>\d{4})_(?P<m1>\d{2})_(?P<d1>\d{2})|p(?P<y2>\d{4})_?(?P<m2>\d{2})_?(?P<d2>\d{2}))$/"
            : "/^{$prefix}_(?:(?P<y1>\d{4})_(?P<m1>\d{2})|p(?P<y2>\d{4})_?(?P<m2>\d{2})(?:_?01)?)$/";

        $matches = [];
        foreach ($rows as $row) {
            $childSchema = is_object($row) && is_string($row->child_schema ?? null) ? $row->child_schema : '';
            $childName = is_object($row) && is_string($row->child_name ?? null) ? $row->child_name : '';

            if ($childSchema === '' || $childName === '' || preg_match($pattern, $childName, $groups) !== 1) {
                continue;
            }

            $year = (int) (($groups['y1'] ?? '') !== '' ? $groups['y1'] : ($groups['y2'] ?? '0'));
            $month = (int) (($groups['m1'] ?? '') !== '' ? $groups['m1'] : ($groups['m2'] ?? '0'));

            if ($interval === 'daily') {
                $day = (int) (($groups['d1'] ?? '') !== '' ? $groups['d1'] : ($groups['d2'] ?? '0'));
                if (! checkdate($month, $day, $year)) {
                    continue;
                }
                $from = Carbon::createFromDate($year, $month, $day, 'UTC')->startOfDay();
                $to = $from->copy()->addDay();
            } else {
                if (! checkdate($month, 1, $year)) {
                    continue;
                }
                $from = Carbon::createFromDate($year, $month, 1, 'UTC')->startOfDay();
                $to = $from->copy()->addMonthNoOverflow();
            }

            if ($to->lte($cutoff)) {
                $matches[] = [
                    'child_schema' => $childSchema,
                    'child_name' => $childName,
                    'qualified' => $childSchema.'.'.$childName,
                    'from' => $from->toDateTimeImmutable(),
                    'to' => $to->toDateTimeImmutable(),
                ];
            }
        }

        return $matches;
    }

    /**
     * Отцепляет партицию без долгой ACCESS EXCLUSIVE блокировки строго вне транзакции БД.
     * В PostgreSQL 19 DETACH CONCURRENTLY внутри BEGIN..COMMIT запрещён (SQLSTATE 25001).
     */
    public function detachPartitionConcurrently(string $parentTable, string $partitionName): void
    {
        CallerTransaction::forbid('ALTER TABLE DETACH PARTITION CONCURRENTLY');

        $this->assertValidIdentifier($parentTable);
        $this->assertValidIdentifier($partitionName, 'Invalid partition identifier.');

        [$parentSchema, $parentRel] = $this->resolveQualifiedPair($parentTable);
        [$childSchema, $childRel] = $this->resolveQualifiedPair($partitionName);

        if ($parentSchema === null || $parentRel === null || $childSchema === null || $childRel === null) {
            return;
        }

        if (! $this->isChildAttachedToParent($parentSchema, $parentRel, $childSchema, $childRel)) {
            return;
        }

        $quotedParent = $this->quoteQualifiedIdentifier($parentSchema, $parentRel);
        $quotedChild = $this->quoteQualifiedIdentifier($childSchema, $childRel);

        DB::statement("ALTER TABLE {$quotedParent} DETACH PARTITION {$quotedChild} CONCURRENTLY");
    }

    /**
     * Удаляет уже отцепленную партицию строго вне транзакции БД.
     */
    public function dropDetachedPartition(string $partitionName): void
    {
        CallerTransaction::forbid('DROP detached partition');

        $this->assertValidIdentifier($partitionName, 'Invalid partition identifier.');

        [$childSchema, $childRel] = $this->resolveQualifiedPair($partitionName);
        if ($childSchema === null || $childRel === null) {
            return;
        }

        if ($this->isRelationPartition($childSchema, $childRel)) {
            throw new RuntimeException("Refusing to drop attached partition {$childSchema}.{$childRel} before DETACH CONCURRENTLY.");
        }

        $quotedChild = $this->quoteQualifiedIdentifier($childSchema, $childRel);
        DB::statement("DROP TABLE IF EXISTS {$quotedChild}");
    }

    public function assertValidIdentifier(string $identifier, string $message = 'Invalid partition parent identifier.'): void
    {
        if (preg_match(self::TABLE_IDENTIFIER_PATTERN, $identifier) !== 1) {
            throw new RuntimeException($message);
        }
    }

    public function quoteQualifiedIdentifier(string $schema, string $name): string
    {
        $escapedSchema = str_replace('"', '""', $schema);
        $escapedName = str_replace('"', '""', $name);

        return "\"{$escapedSchema}\".\"{$escapedName}\"";
    }

    public function formatTableSql(string $identifier): string
    {
        if (! str_contains($identifier, '.')) {
            return $identifier;
        }

        [$schema, $name] = explode('.', $identifier, 2);

        return $this->quoteQualifiedIdentifier($schema, $name);
    }

    /**
     * @param  array<mixed, mixed>  $rows
     * @return list<string>
     */
    private function extractBoundsList(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $bounds = is_object($row) ? ($row->bounds ?? null) : null;
            if (is_string($bounds) && $bounds !== '') {
                $result[] = $bounds;
            }
        }

        return $result;
    }

    /** @return array{0: ?string, 1: ?string} */
    private function resolveQualifiedPair(string $identifier): array
    {
        if (str_contains($identifier, '.')) {
            [$schema, $name] = explode('.', $identifier, 2);

            return [$schema, $name];
        }

        $resolved = $this->resolveParentTable($identifier);
        if ($resolved === null) {
            return [null, null];
        }

        return [$resolved->schema_name, $resolved->table_name];
    }

    private function isChildAttachedToParent(
        string $parentSchema,
        string $parentName,
        string $childSchema,
        string $childName,
    ): bool {
        return DB::scalar(
            'SELECT EXISTS (
                SELECT 1
                FROM pg_inherits i
                JOIN pg_class p ON p.oid = i.inhparent
                JOIN pg_namespace pn ON pn.oid = p.relnamespace
                JOIN pg_class c ON c.oid = i.inhrelid
                JOIN pg_namespace cn ON cn.oid = c.relnamespace
                WHERE pn.nspname = ? AND p.relname = ?
                  AND cn.nspname = ? AND c.relname = ?
            )',
            [$parentSchema, $parentName, $childSchema, $childName],
        ) === true;
    }

    private function isRelationPartition(string $schema, string $name): bool
    {
        return DB::scalar(
            'SELECT EXISTS (
                SELECT 1
                FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = ? AND c.relname = ? AND c.relispartition
            )',
            [$schema, $name],
        ) === true;
    }
}
