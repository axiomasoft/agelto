<?php

declare(strict_types=1);

namespace Tests\Support\Postgres;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestEnvironmentGuard;

final class FixtureTables
{
    /** @param  non-empty-list<string>  $tables */
    public static function truncateCascade(array $tables): void
    {
        TestEnvironmentGuard::assertActiveTestDatabase(app());
        $connection = DB::connection();
        $names = implode(', ', array_map($connection->getQueryGrammar()->wrap(...), $tables));
        $truncate = 'TRUNCATE '.$names.' CASCADE';

        // A fresh baseline usually emptied the entire fixture graph already. Avoid rewriting
        // all heaps and indexes again. Keep the original operation inside test transactions.
        if ($connection->transactionLevel() !== 0) {
            $connection->statement($truncate);

            return;
        }

        $connection->transaction(static function () use ($connection, $tables, $truncate): void {
            $empty = self::emptyTargets($connection, $tables);
            if ($empty !== null) {
                // Preserve TRUNCATE's concurrency barrier. A writer may have committed while
                // we waited, or DDL may have changed the set of dependent tables.
                $connection->statement('LOCK TABLE '.$empty.' IN ACCESS EXCLUSIVE MODE');
                if (self::emptyTargets($connection, $tables) === $empty) {
                    return;
                }
            }

            $connection->statement($truncate);
        });
    }

    /**
     * A nonzero heap, a foreign table or a TRUNCATE trigger requires native CASCADE.
     * Include nullable FK dependants even when every referenced table is empty.
     *
     * @param  non-empty-list<string>  $tables
     */
    private static function emptyTargets(Connection $connection, array $tables): ?string
    {
        return $connection->scalar(<<<'SQL'
            WITH RECURSIVE edges AS (
                SELECT confrelid AS parent, conrelid AS child FROM pg_constraint WHERE contype = 'f'
                UNION ALL SELECT inhparent, inhrelid FROM pg_inherits
            ), targets(oid) AS (
                SELECT quote_ident(name)::regclass::oid FROM json_array_elements_text(?::json) AS roots(name)
                UNION
                SELECT e.child FROM edges e JOIN targets t ON t.oid = e.parent
            )
            SELECT string_agg(format('%I.%I', n.nspname, c.relname), ', ' ORDER BY c.oid)
            FROM targets JOIN pg_class c USING (oid) JOIN pg_namespace n ON n.oid = c.relnamespace
            HAVING bool_and(c.relkind IN ('r', 'p') AND n.nspname = current_schema()
                AND has_table_privilege(c.oid, 'TRUNCATE')
                AND pg_relation_size(c.oid) IS NOT DISTINCT FROM 0
                AND NOT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid = c.oid AND (tgtype & 32) <> 0))
            SQL, [json_encode($tables, JSON_THROW_ON_ERROR)]);
    }
}
