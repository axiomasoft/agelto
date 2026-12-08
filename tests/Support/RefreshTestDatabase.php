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
 * A test that opts out of the wrapping transaction (an empty connectionsToTransact, e.g. the
 * Proxyma package replay whose workers must see its schema) writes to the default connection
 * in autocommit. Laravel cannot notice that, so the next test would inherit its rows; such a
 * test therefore always hands a restored database to the next one. The restore costs about
 * 0.1-0.2 s per such test; skipping it is what let rows leak, so it is not an optimisation target.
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
        if ($this->connectionsToTransact() === []) {
            $this->beforeApplicationDestroyed(static function (): void {
                RefreshDatabaseState::$migrated = false;
            });
        }
    }

    private function databaseIsPristine(): bool
    {
        foreach ($this->transactedConnections() as $connection) {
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
