<?php

declare(strict_types=1);

namespace App\Repositories\Observability;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;

final readonly class PulseStorageRepository
{
    /** @var list<string> */
    public const array PULSE_TABLES = [
        'pulse_values',
        'pulse_entries',
        'pulse_aggregates',
    ];

    public function __construct(private DatabaseManager $databases) {}

    /**
     * Converts existing Laravel Pulse tables on a dedicated PostgreSQL connection to UNLOGGED.
     *
     * @param  list<string>  $forbiddenDatabases
     * @return array{database: string, converted: list<string>, already_unlogged: list<string>, missing: list<string>}
     */
    public function ensureUnlogged(string $connectionName, array $forbiddenDatabases): array
    {
        if ($connectionName === '' || $connectionName === 'pgsql') {
            throw new InvalidArgumentException("Refusing to alter Pulse tables on forbidden connection [{$connectionName}].");
        }

        $connection = $this->databases->connection($connectionName);
        if ($connection->getDriverName() !== 'pgsql') {
            throw new InvalidArgumentException("Pulse connection [{$connectionName}] must use the pgsql driver.");
        }

        $databaseRow = $connection->selectOne('SELECT current_database() AS database_name');
        $currentDatabase = is_object($databaseRow) && isset($databaseRow->database_name) && is_string($databaseRow->database_name)
            ? trim($databaseRow->database_name)
            : '';

        if ($currentDatabase === '') {
            throw new RuntimeException("Unable to resolve current PostgreSQL database for connection [{$connectionName}].");
        }

        $blocked = array_values(array_unique(array_filter(
            ['agelto', ...$forbiddenDatabases],
            static fn (string $name): bool => $name !== '',
        )));

        if (in_array($currentDatabase, $blocked, true)) {
            throw new RuntimeException(
                "Refusing to run SET UNLOGGED on protected database [{$currentDatabase}] via connection [{$connectionName}]."
            );
        }

        $persistence = $this->readTablePersistence($connection);

        $converted = [];
        $alreadyUnlogged = [];
        $missing = [];

        foreach (self::PULSE_TABLES as $table) {
            if (! array_key_exists($table, $persistence)) {
                $missing[] = $table;

                continue;
            }

            if ($persistence[$table] === 'u') {
                $alreadyUnlogged[] = $table;

                continue;
            }

            $connection->statement(sprintf('ALTER TABLE "%s" SET UNLOGGED', $table));
            $converted[] = $table;
        }

        return [
            'database' => $currentDatabase,
            'converted' => $converted,
            'already_unlogged' => $alreadyUnlogged,
            'missing' => $missing,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function readTablePersistence(Connection $connection): array
    {
        $placeholders = implode(', ', array_fill(0, count(self::PULSE_TABLES), '?'));
        $rows = $connection->select(
            "SELECT c.relname, c.relpersistence
            FROM pg_catalog.pg_class AS c
            INNER JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema()
              AND c.relkind IN ('r', 'p')
              AND c.relname IN ({$placeholders})",
            self::PULSE_TABLES,
        );

        $persistence = [];
        foreach ($rows as $row) {
            if (is_object($row)
                && isset($row->relname, $row->relpersistence)
                && is_string($row->relname)
                && is_string($row->relpersistence)) {
                $persistence[$row->relname] = $row->relpersistence;
            }
        }

        return $persistence;
    }
}
