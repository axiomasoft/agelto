<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Storage;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * SQL-репозиторий обслуживания помесячных партиций `intel_*` во внешней БД `agelto_intel` (S11 §2).
 *
 * Все партиционированные таблицы обнаруживаются динамически через `pg_partitioned_table`,
 * поэтому будущие таблицы (`H3-min`, `04.2`) подхватываются автоматически без реестра.
 */
final readonly class IntelPartitionRepository
{
    private const string TABLE_NAME_PATTERN = '/^intel_[a-z][a-z0-9_]*$/D';

    private const string IDENTIFIER_PATTERN = '/^[a-z_][a-z0-9_]*$/D';

    private const int MAX_PARENT_TABLE_LENGTH = 55;

    private const int MAX_PG_IDENTIFIER_LENGTH = 63;

    public function __construct(
        private string $connection = 'intel',
    ) {}

    /**
     * @return list<string>
     */
    public function discoverPartitionedTables(): array
    {
        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT c.relname
            FROM pg_partitioned_table pt
            JOIN pg_class c ON c.oid = pt.partrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public'
              AND c.relname LIKE 'intel_%'
            ORDER BY c.relname
            SQL);

        $tables = [];
        foreach ($rows as $row) {
            $name = is_object($row) ? (get_object_vars($row)['relname'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $this->assertValidTableName($name);
                $tables[] = $name;
            }
        }

        return $tables;
    }

    /**
     * Создаёт помесячную партицию для `$table` на месяц `$month` (`[YYYY-MM-01, next_month)`).
     *
     * @return bool `true`, если партиция была создана; `false`, если уже существовала.
     */
    public function ensureMonthlyPartition(string $table, CarbonImmutable $month): bool
    {
        $this->assertValidTableName($table);

        $from = $month->utc()->startOfMonth();
        $to = $from->addMonthsNoOverflow(1);
        $partition = sprintf('%s_%s', $table, $from->format('Y_m'));
        $this->assertValidIdentifier($partition, 'имя партиции');

        $connection = DB::connection($this->connection);
        $exists = $connection->selectOne(<<<'SQL'
            SELECT 1 AS present
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public'
              AND c.relname = ?
            LIMIT 1
            SQL, [$partition]);

        if ($exists !== null) {
            return false;
        }

        $fromLiteral = $from->format('Y-m-d');
        $toLiteral = $to->format('Y-m-d');
        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS "public"."%s" PARTITION OF "public"."%s" FOR VALUES FROM (\'%s\') TO (\'%s\')',
            $partition,
            $table,
            $fromLiteral,
            $toLiteral,
        );

        try {
            if ($connection->transactionLevel() > 0) {
                $connection->transaction(static function () use ($connection, $sql): void {
                    $connection->statement($sql);
                });
            } else {
                $connection->statement($sql);
            }
        } catch (QueryException $exception) {
            if ($this->isDuplicateTableRace($exception)) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function listChildPartitions(string $table): array
    {
        $this->assertValidTableName($table);

        $rows = DB::connection($this->connection)->select(<<<'SQL'
            SELECT child.relname AS partition_name
            FROM pg_inherits i
            JOIN pg_class parent ON parent.oid = i.inhparent
            JOIN pg_namespace parent_ns ON parent_ns.oid = parent.relnamespace
            JOIN pg_class child ON child.oid = i.inhrelid
            JOIN pg_namespace child_ns ON child_ns.oid = child.relnamespace
            WHERE parent_ns.nspname = 'public'
              AND parent.relname = ?
              AND child_ns.nspname = 'public'
            ORDER BY child.relname
            SQL, [$table]);

        $partitions = [];
        foreach ($rows as $row) {
            $name = is_object($row) ? (get_object_vars($row)['partition_name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $partitions[] = $name;
            }
        }

        return $partitions;
    }

    /**
     * Переводит GIN-индексы партиций `$table`, чей верхний предел диапазона `<= $olderThanMonth`,
     * в режим `fastupdate = off` и сбрасывает pending list через `gin_clean_pending_list()`.
     *
     * @return list<string> имена GIN-индексов, переведённых в `fastupdate = off` за этот вызов
     */
    public function freezeOldGinIndexes(string $table, CarbonImmutable $olderThanMonth): array
    {
        $this->assertValidTableName($table);

        $cutoff = $olderThanMonth->utc()->startOfMonth();
        $connection = DB::connection($this->connection);

        $partitions = $connection->select(<<<'SQL'
            SELECT child.relname AS partition_name,
                   pg_get_expr(child.relpartbound, child.oid) AS bounds
            FROM pg_inherits i
            JOIN pg_class parent ON parent.oid = i.inhparent
            JOIN pg_namespace parent_ns ON parent_ns.oid = parent.relnamespace
            JOIN pg_class child ON child.oid = i.inhrelid
            JOIN pg_namespace child_ns ON child_ns.oid = child.relnamespace
            WHERE parent_ns.nspname = 'public'
              AND parent.relname = ?
              AND child_ns.nspname = 'public'
            ORDER BY child.relname
            SQL, [$table]);

        $frozenIndexes = [];

        foreach ($partitions as $partition) {
            $attrs = is_object($partition) ? get_object_vars($partition) : [];
            $partitionName = $attrs['partition_name'] ?? null;
            $bounds = $attrs['bounds'] ?? null;

            if (! is_string($partitionName) || ! is_string($bounds)) {
                continue;
            }

            if (preg_match("/TO \('(\d{4}-\d{2}-\d{2})'\)/", $bounds, $matches) !== 1) {
                continue;
            }

            $upperBound = CarbonImmutable::createFromFormat('!Y-m-d', $matches[1], 'UTC');
            if ($upperBound === null || $upperBound->gt($cutoff)) {
                continue;
            }

            $ginIndexes = $connection->select(<<<'SQL'
                SELECT idx.relname AS index_name,
                       COALESCE(array_to_string(idx.reloptions, ','), '') AS options_csv
                FROM pg_index i
                JOIN pg_class tbl ON tbl.oid = i.indrelid
                JOIN pg_namespace tbl_ns ON tbl_ns.oid = tbl.relnamespace
                JOIN pg_class idx ON idx.oid = i.indexrelid
                JOIN pg_namespace idx_ns ON idx_ns.oid = idx.relnamespace
                JOIN pg_am am ON am.oid = idx.relam
                WHERE tbl_ns.nspname = 'public'
                  AND tbl.relname = ?
                  AND idx_ns.nspname = 'public'
                  AND am.amname = 'gin'
                ORDER BY idx.relname
                SQL, [$partitionName]);

            foreach ($ginIndexes as $ginIndex) {
                $idxAttrs = is_object($ginIndex) ? get_object_vars($ginIndex) : [];
                $indexName = $idxAttrs['index_name'] ?? null;
                $optionsCsv = $idxAttrs['options_csv'] ?? '';

                if (! is_string($indexName) || ! is_string($optionsCsv)) {
                    continue;
                }

                if (preg_match('/(?:^|,)fastupdate=(?:off|false|0)(?:,|$)/i', $optionsCsv) === 1) {
                    continue;
                }

                $this->assertValidIdentifier($indexName, 'имя индекса');

                $qualified = sprintf('"public"."%s"', $indexName);
                $connection->statement("ALTER INDEX {$qualified} SET (fastupdate = off)");
                $connection->selectOne('SELECT gin_clean_pending_list(?::regclass)', [$qualified]);

                $frozenIndexes[] = $indexName;
            }
        }

        return $frozenIndexes;
    }

    private function assertValidTableName(string $table): void
    {
        if (preg_match(self::TABLE_NAME_PATTERN, $table) !== 1 || strlen($table) > self::MAX_PARENT_TABLE_LENGTH) {
            throw new InvalidArgumentException("Некорректное имя партиционированной таблицы intel_*: '{$table}'.");
        }
    }

    private function assertValidIdentifier(string $identifier, string $kind): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $identifier) !== 1 || strlen($identifier) > self::MAX_PG_IDENTIFIER_LENGTH) {
            throw new InvalidArgumentException("Некорректное {$kind}: '{$identifier}'.");
        }
    }

    private function isDuplicateTableRace(QueryException $exception): bool
    {
        $sqlState = isset($exception->errorInfo[0]) && is_string($exception->errorInfo[0])
            ? $exception->errorInfo[0]
            : (string) $exception->getCode();

        return in_array($sqlState, ['42P07', '23505'], true);
    }
}
