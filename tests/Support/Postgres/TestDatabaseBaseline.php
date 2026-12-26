<?php

declare(strict_types=1);

namespace Tests\Support\Postgres;

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Pdo\Pgsql;
use Tests\Support\ReleaseTimings;

/**
 * Restores a freshly migrated PostgreSQL test database without re-running every migration.
 *
 * Tests that exercise code which refuses to run inside a transaction (object I/O, process
 * fences) roll back the RefreshDatabase wrapper and commit. Laravel then re-runs
 * migrate:fresh before the next test, which costs about a second per test. Instead the
 * migrated state is captured once per process: the schema fingerprint, the rows the
 * migrations seed and every sequence position. If the schema is unchanged, emptying the
 * non-empty tables, copying the seeded rows back and resetting the sequences reproduces
 * that state exactly. Any schema drift (a test that committed DDL) keeps migrate:fresh.
 */
final class TestDatabaseBaseline
{
    /** @var array<string, self> keyed by connection name and database */
    private static array $baselines = [];

    /**
     * @param  list<string>  $tables  every ordinary table of the schema
     * @param  array<string, list<string>>  $seeded  COPY text rows per table, parents before children
     * @param  array<string, array{value: int, called: bool}>  $sequences
     * @param  array<string, string>  $digests  content digest per seeded table
     * @param  array<string, list<string>>  $fkChildren  parent table => direct FK child tables
     */
    private function __construct(
        private readonly string $fingerprint,
        private readonly array $tables,
        private readonly array $seeded,
        private readonly array $sequences,
        private readonly array $digests,
        private readonly array $fkChildren,
    ) {}

    public static function capture(Connection $connection): void
    {
        $pdo = self::pdo($connection);
        if ($pdo === null) {
            return;
        }

        $tables = self::tables($connection);
        $nonEmpty = self::nonEmpty($connection, $tables);
        $triggered = self::column($connection->select(
            'SELECT DISTINCT c.relname FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid
            WHERE c.relnamespace = current_schema()::regnamespace AND NOT t.tgisinternal AND (t.tgtype & 4) <> 0'
        ));
        if (array_intersect($nonEmpty, $triggered) !== []) {
            // COPY would fire INSERT triggers and diverge from the migrated rows.
            return;
        }

        $seeded = [];
        foreach (self::parentsFirst($connection, $nonEmpty) as $table) {
            $rows = $pdo->copyToArray(self::quote($table));
            if ($rows === false) {
                throw new LogicException("Test database baseline could not capture {$table}.");
            }
            $seeded[$table] = array_values($rows);
        }

        self::$baselines[self::key($connection)] = new self(self::fingerprint($connection), $tables, $seeded, self::sequences($connection),
            self::digests($connection, array_keys($seeded)), self::fkChildren($connection));
    }

    /**
     * True only when both the schema and the migrated rows match the captured state. A test whose child
     * processes or autocommit statements wrote rows while the wrapping transaction stayed open is
     * never flagged by Laravel, so the next test of the worker would inherit those rows.
     *
     * @param  list<string>|null  $nonEmpty
     */
    public static function isPristine(
        Connection $connection,
        ?string &$fingerprint = null,
        ?array &$nonEmpty = null,
        ?bool &$seededPristine = null,
    ): bool {
        $nonEmpty = null;
        $seededPristine = null;
        $baseline = self::$baselines[self::key($connection)] ?? null;
        // Unwrapped tests can commit DDL without changing any rows. Verify the schema
        // before probing tables, which may themselves have been dropped or renamed.
        if ($baseline === null) {
            return false;
        }
        $fingerprint = self::fingerprint($connection);
        if ($fingerprint !== $baseline->fingerprint) {
            return false;
        }

        $nonEmpty = self::nonEmpty($connection, $baseline->tables);
        $seededPristine = self::digests($connection, array_keys($baseline->seeded)) === $baseline->digests;

        return array_diff($nonEmpty, array_keys($baseline->seeded)) === [] && $seededPristine;
    }

    /**
     * Returns false when no baseline matches the current schema; the caller migrates instead.
     *
     * @param  list<string>|null  $verifiedNonEmpty
     */
    public static function restore(
        Connection $connection,
        ?string $verifiedFingerprint = null,
        ?array $verifiedNonEmpty = null,
        ?bool $seededPristine = null,
    ): bool {
        $baseline = self::$baselines[self::key($connection)] ?? null;
        $pdo = self::pdo($connection);
        if ($baseline === null || $pdo === null) {
            return false;
        }
        if ($connection->transactionLevel() !== 0) {
            throw new LogicException('Test database baseline is restored only outside transactions.');
        }
        $fingerprint = $verifiedFingerprint ?? self::fingerprint($connection);
        if ($fingerprint !== $baseline->fingerprint) {
            unset(self::$baselines[self::key($connection)]);

            return false;
        }

        $nonEmpty = $verifiedNonEmpty ?? self::nonEmpty($connection, $baseline->tables);
        $seededTables = array_keys($baseline->seeded);
        $dirtyNonSeeded = array_values(array_diff($nonEmpty, $seededTables));
        $seededAffected = $baseline->seededAffectedBy($dirtyNonSeeded);
        if ($seededPristine === null && ! $seededAffected) {
            $seededPristine = self::digests($connection, $seededTables) === $baseline->digests;
        }
        $restoreSeeded = $seededPristine !== true || $seededAffected;
        $dirty = $restoreSeeded ? array_values(array_unique([...$nonEmpty, ...$seededTables])) : $dirtyNonSeeded;

        $connection->transaction(function () use ($connection, $pdo, $baseline, $dirty, $restoreSeeded): void {
            if ($dirty !== []) {
                // Keep TRUNCATE (~130 ms for ~30 tables): DELETE leaves dead tuples that slow every later EXISTS probe and
                // the heap-page filter in nonEmpty().
                $started = hrtime(true);
                $connection->statement('TRUNCATE '.implode(', ', array_map(self::quote(...), $dirty)).' CASCADE');
                ReleaseTimings::record('truncate', $started);
            }
            if ($restoreSeeded) {
                $started = hrtime(true);
                foreach ($baseline->seeded as $table => $rows) {
                    if (! $pdo->copyFromArray(self::quote($table), $rows)) {
                        throw new LogicException("Test database baseline could not restore {$table}.");
                    }
                }
                ReleaseTimings::record('copy', $started);
            }
            // One round trip for all sequence positions, including uncalled sequences.
            if ($baseline->sequences !== []) {
                $values = [];
                $bindings = [];
                foreach ($baseline->sequences as $sequence => $position) {
                    $values[] = '(?::regclass, ?::bigint, ?::boolean)';
                    array_push($bindings, self::quote($sequence), $position['value'], $position['called']);
                }
                $connection->select('SELECT setval(seq, position_value, called) FROM (VALUES '
                    .implode(', ', $values).') AS positions(seq, position_value, called)', $bindings);
            }
        });

        return true;
    }

    /** @param list<string> $dirtyTables */
    private function seededAffectedBy(array $dirtyTables): bool
    {
        if ($dirtyTables === [] || $this->seeded === []) {
            return false;
        }
        $visited = [];
        $queue = $dirtyTables;
        while ($queue !== []) {
            $table = array_pop($queue);
            if (isset($visited[$table])) {
                continue;
            }
            if (isset($this->seeded[$table])) {
                return true;
            }
            $visited[$table] = true;
            foreach ($this->fkChildren[$table] ?? [] as $child) {
                if (! isset($visited[$child])) {
                    $queue[] = $child;
                }
            }
        }

        return false;
    }

    /** @return array<string, list<string>> */
    private static function fkChildren(Connection $connection): array
    {
        $children = [];
        foreach ($connection->select(
            "SELECT c.relname AS child, p.relname AS parent FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class p ON p.oid = k.confrelid
            WHERE k.contype = 'f' AND c.relnamespace = current_schema()::regnamespace
                AND p.relnamespace = current_schema()::regnamespace AND c.oid <> p.oid"
        ) as $edge) {
            $children[(string) $edge->parent][] = (string) $edge->child;
        }

        return $children;
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, string>
     */
    private static function digests(Connection $connection, array $tables): array
    {
        if ($tables === []) {
            return [];
        }

        // Use the same row ordering and digest as the per-table queries, in one snapshot.
        $queries = array_map(
            static fn (string $table): string => 'SELECT ?::text AS relname, md5(coalesce(string_agg(t::text, \'\' ORDER BY t::text), \'\')) AS digest FROM '.self::quote($table).' t',
            $tables,
        );
        $digests = [];
        foreach ($connection->select(implode(' UNION ALL ', $queries), $tables) as $row) {
            if (! is_object($row) || ! is_string($row->relname ?? null) || ! is_string($row->digest ?? null)) {
                throw new LogicException('Invalid seed digest returned by PostgreSQL.');
            }
            $digests[$row->relname] = $row->digest;
        }
        ksort($digests);

        return $digests;
    }

    private static function pdo(Connection $connection): ?Pgsql
    {
        $pdo = $connection instanceof PostgresConnection ? $connection->getPdo() : null;

        return $pdo instanceof Pgsql ? $pdo : null;
    }

    private static function key(Connection $connection): string
    {
        return $connection->getName().'/'.$connection->getDatabaseName();
    }

    /** @return list<string> */
    private static function tables(Connection $connection): array
    {
        return self::column($connection->select(
            "SELECT relname FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relkind = 'r' ORDER BY relname"
        ));
    }

    /**
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function nonEmpty(Connection $connection, array $tables): array
    {
        if ($tables === []) {
            return [];
        }
        // A table holding a committed row always has heap pages, so only tables with a non-empty main fork
        // need the EXISTS probe; probing all ~200 tables one by one was the slowest part of the check.
        $tables = array_values(array_intersect($tables, self::column($connection->select(
            "SELECT relname FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relkind = 'r' AND pg_relation_size(oid, 'main') > 0"
        ))));
        if ($tables === []) {
            return [];
        }
        $probes = array_map(
            static fn (string $table): string => 'SELECT '.$connection->getPdo()->quote($table).' AS relname WHERE EXISTS (SELECT 1 FROM '.self::quote($table).')',
            $tables,
        );

        return self::column($connection->select(implode(' UNION ALL ', $probes)));
    }

    /**
     * Orders tables so that COPY never inserts a row before the row it references.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private static function parentsFirst(Connection $connection, array $tables): array
    {
        $parents = array_fill_keys($tables, []);
        foreach ($connection->select(
            "SELECT c.relname AS child, p.relname AS parent FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class p ON p.oid = k.confrelid
            WHERE k.contype = 'f' AND c.relnamespace = current_schema()::regnamespace AND c.oid <> p.oid"
        ) as $edge) {
            $child = (string) $edge->child;
            $parent = (string) $edge->parent;
            if (isset($parents[$child], $parents[$parent])) {
                $parents[$child][] = $parent;
            }
        }

        $ordered = [];
        while ($parents !== []) {
            $ready = array_keys(array_filter($parents, static fn (array $needs): bool => array_diff($needs, $ordered) === []));
            if ($ready === []) {
                throw new LogicException('Seeded test tables reference each other in a cycle: '.implode(', ', array_keys($parents)));
            }
            foreach ($ready as $table) {
                $ordered[] = (string) $table;
                unset($parents[$table]);
            }
        }

        return $ordered;
    }

    /** @return array<string, array{value: int, called: bool}> */
    private static function sequences(Connection $connection): array
    {
        // pg_sequences.last_value is NULL for setval(..., false), even away from START.
        $names = self::column($connection->select(
            "SELECT relname FROM pg_class WHERE relnamespace = current_schema()::regnamespace AND relkind = 'S' ORDER BY relname"
        ));
        if ($names === []) {
            return [];
        }

        $queries = array_map(
            static fn (string $name): string => 'SELECT ?::text AS name, last_value, is_called FROM '.self::quote($name),
            $names,
        );
        $positions = [];
        foreach ($connection->select(implode(' UNION ALL ', $queries), $names) as $row) {
            $positions[(string) $row->name] = ['value' => (int) $row->last_value, 'called' => (bool) $row->is_called];
        }

        return $positions;
    }

    /**
     * Compare the catalog definitions themselves within this database. OIDs and column ordinals
     * are stable across TRUNCATE, unlike physical storage identifiers and planner statistics.
     * Read every time, including after child processes and DDL that left no rows behind.
     */
    private static function fingerprint(Connection $connection): string
    {
        $started = hrtime(true);
        $result = (string) $connection->scalar(<<<'SQL'
            WITH relations AS (
                SELECT oid, relname, relkind, relpersistence, relam, reloptions, relispartition, relpartbound
                FROM pg_class WHERE relnamespace = current_schema()::regnamespace
            )
            SELECT md5(concat_ws('|',
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(c::text, 0)), 0),
                        coalesce(sum(hashtextextended(c::text, 1)::numeric), 0))
                    FROM relations c),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', a.attrelid, a.attnum, a.xmin, a.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', a.attrelid, a.attnum, a.xmin, a.ctid), 1)::numeric), 0))
                    FROM pg_attribute a JOIN relations c ON c.oid = a.attrelid
                    WHERE a.attnum > 0 AND NOT a.attisdropped),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', d.oid, d.xmin, d.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', d.oid, d.xmin, d.ctid), 1)::numeric), 0))
                    FROM pg_attrdef d JOIN relations c ON c.oid = d.adrelid),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', k.oid, k.xmin, k.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', k.oid, k.xmin, k.ctid), 1)::numeric), 0))
                    FROM pg_constraint k WHERE connamespace = current_schema()::regnamespace),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', i.indexrelid, i.xmin, i.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', i.indexrelid, i.xmin, i.ctid), 1)::numeric), 0))
                    FROM pg_index i JOIN relations c ON c.oid = i.indrelid),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', t.oid, t.xmin, t.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', t.oid, t.xmin, t.ctid), 1)::numeric), 0))
                    FROM pg_trigger t JOIN relations c ON c.oid = t.tgrelid WHERE NOT t.tgisinternal),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', p.oid, p.xmin, p.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', p.oid, p.xmin, p.ctid), 1)::numeric), 0))
                    FROM pg_proc p WHERE pronamespace = current_schema()::regnamespace),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', t.oid, t.xmin, t.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', t.oid, t.xmin, t.ctid), 1)::numeric), 0))
                    FROM pg_type t WHERE typnamespace = current_schema()::regnamespace),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', e.oid, e.xmin, e.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', e.oid, e.xmin, e.ctid), 1)::numeric), 0))
                    FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid
                    WHERE t.typnamespace = current_schema()::regnamespace),
                (SELECT concat_ws(':', count(*), coalesce(bit_xor(hashtextextended(concat_ws(':', s.seqrelid, s.xmin, s.ctid), 0)), 0),
                        coalesce(sum(hashtextextended(concat_ws(':', s.seqrelid, s.xmin, s.ctid), 1)::numeric), 0))
                    FROM pg_sequence s JOIN relations c ON c.oid = s.seqrelid)
            ))
            SQL);
        ReleaseTimings::record('fingerprint', $started);

        return $result;
    }

    /**
     * @param  array<int, object>  $rows
     * @return list<string>
     */
    private static function column(array $rows): array
    {
        return array_values(array_map(static fn (object $row): string => (string) $row->relname, $rows));
    }

    private static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
