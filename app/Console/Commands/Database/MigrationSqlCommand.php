<?php

declare(strict_types=1);

namespace App\Console\Commands\Database;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Prints the SQL that `up()` of each given migration would run, as a plain script that a
 * PostgreSQL migration linter (Squawk in CI preflight) can read. The connection only pretends,
 * so no database is needed: statements are recorded instead of executed, and schema reads
 * (Schema::hasColumn and the like) see an empty database.
 */
#[AsCommand(name: 'db:migration-sql')]
#[Description('Print the SQL a migration would run, without a database (input for Squawk)')]
#[Signature('db:migration-sql {paths* : Migration files to render}')]
final class MigrationSqlCommand extends Command
{
    public function handle(DatabaseManager $databases, Filesystem $files): int
    {
        /** @var list<string> $paths */
        $paths = $this->argument('paths');

        foreach ($paths as $path) {
            if (! $files->isFile($path)) {
                $this->components->error("Migration file [{$path}] does not exist.");

                return self::INVALID;
            }

            $migration = $files->getRequire($path);
            if (! $migration instanceof Migration) {
                $this->components->error("Migration file [{$path}] must return an anonymous Migration instance.");

                return self::INVALID;
            }

            $this->line('-- '.$path);
            foreach ($this->statements($databases, $migration) as $statement) {
                $this->line($statement);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Laravel runs a migration inside a transaction when the grammar supports transactional DDL
     * and the migration does not opt out; the script mirrors that, because whether a statement
     * runs inside a transaction decides what it locks (CREATE INDEX CONCURRENTLY cannot).
     *
     * @return list<string>
     */
    private function statements(DatabaseManager $databases, Migration $migration): array
    {
        $connectionName = $migration->getConnection() ?? $databases->getDefaultConnection();

        return $databases->usingConnection($connectionName, function () use ($databases, $migration): array {
            $connection = $databases->connection();
            // A migration with raw SQL only never builds a schema grammar; getSchemaBuilder() sets
            // the default one, as the Migrator does before it decides on the transaction.
            $grammar = $connection->getSchemaBuilder()->getConnection()->getSchemaGrammar();
            $transactional = $migration->withinTransaction && $grammar->supportsSchemaTransactions();

            // Inside a framework transaction nested calls only create savepoints.
            $original = $connection->getEventDispatcher();
            if (! $transactional) {
                $connection->setEventDispatcher($this->transactionEvents($connection));
            }
            try {
                $queries = $connection->pretend(static function () use ($migration): void {
                    if (method_exists($migration, 'up')) {
                        $migration->up();
                    }
                });
            } finally {
                if ($original === null) {
                    $connection->unsetEventDispatcher();
                } else {
                    $connection->setEventDispatcher($original);
                }
            }

            // Schema reads (Schema::hasColumn and the like) are recorded too; they take no locks
            // and are not part of what the migration changes, so the script leaves them out.
            $writes = array_filter($queries, static fn (array $query): bool => preg_match('/^\s*select\b/i', $query['query']) !== 1);
            $statements = array_values(array_map(
                fn (array $query): string => $this->terminated($connection, $query['query'], $query['bindings']),
                $writes,
            ));

            return $transactional && $statements !== [] ? ['BEGIN;', ...$statements, 'COMMIT;'] : $statements;
        });
    }

    /** PDO transaction boundaries are absent from pretend's query log. */
    private function transactionEvents(Connection $connection): Dispatcher
    {
        $events = new Dispatcher;
        $level = $connection->transactionLevel();
        foreach ([
            TransactionBeginning::class => ['BEGIN', $level + 1],
            TransactionCommitted::class => ['COMMIT', $level],
            TransactionRolledBack::class => ['ROLLBACK', $level],
        ] as $event => [$sql, $boundary]) {
            $events->listen($event, static function () use ($connection, $boundary, $sql): void {
                if ($connection->transactionLevel() === $boundary) {
                    $connection->logQuery($sql, []);
                }
            });
        }

        return $events;
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     */
    private function terminated(Connection $connection, string $sql, array $bindings): string
    {
        if ($bindings !== []) {
            $sql = $connection->getQueryGrammar()->substituteBindingsIntoRawSql($sql, $bindings);
        }

        $sql = rtrim($sql);

        return str_ends_with($sql, ';') ? $sql : $sql.';';
    }
}
