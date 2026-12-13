<?php

declare(strict_types=1);

namespace App\Services\Storage;

use App\Services\PartitionCoverage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final readonly class PartitionMaintenanceService
{
    public const string ADVISORY_LOCK_KEY = 'agelto:partitions:maintain';

    private const string TABLE_IDENTIFIER_PATTERN = '/^(?:[a-z][a-z0-9_]*\.)?[a-z][a-z0-9_]*$/D';

    public function acquireAdvisoryLock(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return true;
        }

        /** @var object{acquired?: bool}|null $row */
        $row = DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired', [self::ADVISORY_LOCK_KEY]);

        return (bool) ($row->acquired ?? false);
    }

    public function releaseAdvisoryLock(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::selectOne('SELECT pg_advisory_unlock(hashtextextended(?, 0)) AS released', [self::ADVISORY_LOCK_KEY]);
    }

    /**
     * @return bool true when maintained via pg_partman, false when maintained via SQL fallback
     */
    public function maintain(): bool
    {
        $tables = $this->partitionedTables();

        if ($this->pgPartmanIsAvailable()) {
            foreach ($tables as $table) {
                $this->maintainPartmanTable($table);
            }

            return true;
        }

        foreach ($tables as $table) {
            $this->maintainFallback($table);
        }

        return false;
    }

    private function pgPartmanIsAvailable(): bool
    {
        return (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
    }

    private function maintainPartmanTable(string $table): void
    {
        $partmanParent = $this->partmanParentName($table);

        if ($this->isRegisteredInPartman($partmanParent)) {
            DB::transaction(static function () use ($partmanParent): void {
                DB::statement("SET LOCAL lock_timeout = '3s'");
                DB::statement('SELECT partman.run_maintenance(?)', [$partmanParent]);
            });

            $this->ensureTableCoverage($table);

            return;
        }

        $this->maintainFallback($table);
    }

    private function isRegisteredInPartman(string $partmanParent): bool
    {
        return (bool) DB::selectOne('SELECT 1 AS registered FROM partman.part_config WHERE parent_table = ?', [$partmanParent]);
    }

    private function partmanParentName(string $table): string
    {
        $parent = $this->resolveParentTable($table);
        if ($parent !== null) {
            return $parent->schema_name.'.'.$parent->table_name;
        }

        return str_contains($table, '.') ? $table : 'public.'.$table;
    }

    private function maintainFallback(string $table): void
    {
        $this->ensureTableCoverage($table);
        $this->dropExpiredFallback($table);
        $this->ensureTableCoverage($table);
    }

    /**
     * Fallback-эквивалент pg_partman retention: дропает партиции `$table`, чей верхний
     * рубеж диапазона старше `config('partitioning.retention')[$table]['months']`.
     * `keep_table=true` (зарезервировано) — партиции не дропаем; таблиц вне
     * `partitioning.retention` (в т.ч. `prc_revisions`) эта функция не касается.
     */
    private function dropExpiredFallback(string $table): void
    {
        $eternal = config('partitioning.eternal');
        if (is_array($eternal) && in_array($table, $eternal, true)) {
            return;
        }

        $retentionMap = config('partitioning.retention');
        $rule = is_array($retentionMap) ? ($retentionMap[$table] ?? null) : null;

        if ($rule === null) {
            return;
        }

        if (! is_array($rule) || ! is_bool($rule['keep_table'] ?? null)) {
            throw new \RuntimeException("partitioning.retention.{$table} содержит невалидное правило.");
        }

        if ($rule['keep_table']) {
            return;
        }

        $cutoff = Carbon::now('UTC')->startOfMonth()->subMonths($this->nonNegativeInt($rule['months'] ?? null, "partitioning.retention.{$table}.months"));

        DB::transaction(function () use ($table, $cutoff): void {
            DB::statement("SET LOCAL lock_timeout = '3s'");
            $parent = $this->resolveParentTable($table);
            if ($parent === null) {
                return;
            }

            $quotedParent = $this->quoteQualifiedIdentifier($parent->schema_name, $parent->table_name);
            DB::statement("LOCK TABLE {$quotedParent} IN SHARE UPDATE EXCLUSIVE MODE");

            $lockedParent = $this->resolveParentTable($table);
            if ($lockedParent === null
                || $lockedParent->oid !== $parent->oid
                || $lockedParent->schema_name !== $parent->schema_name
                || $lockedParent->table_name !== $parent->table_name) {
                throw new \RuntimeException("Parent table OID mismatch after acquiring lock for {$table}.");
            }

            $partitions = DB::select(
                'SELECT cn.nspname AS child_schema, c.relname AS child_name, pg_get_expr(c.relpartbound, c.oid) AS bounds
                    FROM pg_inherits i
                    JOIN pg_class c ON c.oid = i.inhrelid
                    JOIN pg_namespace cn ON cn.oid = c.relnamespace
                    WHERE i.inhparent = ?',
                [$lockedParent->oid],
            );

            foreach ($partitions as $partition) {
                $attributes = is_object($partition) ? get_object_vars($partition) : [];
                $childSchema = $attributes['child_schema'] ?? null;
                $childName = $attributes['child_name'] ?? null;

                if (! is_string($childSchema) || $childSchema === '' || ! is_string($childName) || $childName === '') {
                    continue;
                }

                $bounds = $attributes['bounds'] ?? null;
                if (! is_string($bounds) || preg_match("/TO \('([^']+)'\)/", $bounds, $groups) !== 1) {
                    continue;
                }
                $upper = Carbon::parse($groups[1])->utc();
                if ($upper->lte($cutoff)) {
                    DB::statement('DROP TABLE IF EXISTS '.$this->quoteQualifiedIdentifier($childSchema, $childName));
                }
            }
        });
    }

    /** @return object{oid: int, schema_name: string, table_name: string}|null */
    private function resolveParentTable(string $table): ?object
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

    private function quoteQualifiedIdentifier(string $schema, string $name): string
    {
        $escapedSchema = str_replace('"', '""', $schema);
        $escapedName = str_replace('"', '""', $name);

        return "\"{$escapedSchema}\".\"{$escapedName}\"";
    }

    private function ensureTableCoverage(string $table): void
    {
        $premake = $this->nonNegativeInt(config('partitioning.premake'), 'partitioning.premake');
        $start = Carbon::now('UTC')->startOfMonth();

        app(PartitionCoverage::class)->ensure(
            table: $table,
            from: $start,
            to: $start->copy()->addMonthsNoOverflow($premake + 1),
        );
    }

    /** @return list<string> */
    private function partitionedTables(): array
    {
        $tables = config('partitioning.tables');

        if (! is_array($tables)) {
            throw new \RuntimeException('partitioning.tables должен быть массивом.');
        }

        $result = [];

        foreach (array_keys($tables) as $table) {
            if (! is_string($table) || preg_match(self::TABLE_IDENTIFIER_PATTERN, $table) !== 1) {
                throw new \RuntimeException('partitioning.tables содержит невалидное имя таблицы.');
            }

            $result[] = $table;
        }

        return $result;
    }

    private function nonNegativeInt(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 0) {
            throw new \RuntimeException("{$key} должен быть неотрицательным целым числом.");
        }

        return $value;
    }
}
