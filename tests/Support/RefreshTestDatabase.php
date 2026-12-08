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
 */
trait RefreshTestDatabase
{
    use RefreshDatabase {
        refreshTestDatabase as private migrateAndBeginTransaction;
    }

    protected function refreshTestDatabase(): void
    {
        if (! RefreshDatabaseState::$migrated && $this->restoreDatabaseBaselines()) {
            RefreshDatabaseState::$migrated = true;
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        $this->migrateAndBeginTransaction();

        if ($migrating) {
            foreach ($this->transactedConnections() as $connection) {
                TestDatabaseBaseline::capture($connection);
            }
        }
    }

    private function restoreDatabaseBaselines(): bool
    {
        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        foreach ($this->transactedConnections() as $connection) {
            if (! TestDatabaseBaseline::restore($connection)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<Connection> */
    private function transactedConnections(): array
    {
        $database = $this->app->make('db');
        $connections = [];
        foreach ($this->connectionsToTransact() as $name) {
            $connection = $database->connection($name);
            if ($connection instanceof Connection) {
                $connections[] = $connection;
            }
        }

        return $connections;
    }
}
