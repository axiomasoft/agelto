<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\Support\Postgres\TestDatabaseBaseline;

/**
 * RefreshDatabase that restores the migrated baseline instead of re-running migrate:fresh
 * after a test committed outside the wrapping transaction (see TestDatabaseBaseline).
 *
 * Before each test the default and transacted connections are compared with the captured state
 * and restored if a test left rows behind: Laravel cannot notice rows written by child processes,
 * autocommit statements or tests that opt out of the wrapper (an empty connectionsToTransact,
 * e.g. the Proxyma package replay).
 */
trait RefreshTestDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as private migrateAndBeginTransaction;
    }

    protected function refreshTestDatabase(): void
    {
        if (RefreshDatabaseState::$migrated && ! $this->databaseIsPristine()) {
            RefreshDatabaseState::$migrated = false;
        }
        if (! RefreshDatabaseState::$migrated && $this->restoreDatabaseBaselines()) {
            RefreshDatabaseState::$migrated = true;
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        $this->migrateAndBeginTransaction();

        if ($migrating) {
            foreach ($this->baselineConnections() as $connection) {
                TestDatabaseBaseline::capture($connection);
            }
        }
    }

    private function databaseIsPristine(): bool
    {
        foreach ($this->baselineConnections() as $connection) {
            if (! TestDatabaseBaseline::isPristine($connection)) {
                return false;
            }
        }

        return true;
    }

    private function restoreDatabaseBaselines(): bool
    {
        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        foreach ($this->baselineConnections() as $connection) {
            if (! TestDatabaseBaseline::restore($connection)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The transacted connections plus the default one, which a test without a wrapper still writes to.
     *
     * @return list<Connection>
     */
    private function baselineConnections(): array
    {
        $database = $this->app->make('db');
        $connections = [];
        foreach (array_unique([...$this->connectionsToTransact(), $database->getDefaultConnection()]) as $name) {
            $connection = $database->connection($name);
            if ($connection instanceof Connection) {
                $connections[] = $connection;
            }
        }

        return $connections;
    }
}
