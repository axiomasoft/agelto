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
        $started = hrtime(true);
        $fingerprints = [];
        if (RefreshDatabaseState::$migrated && ! $this->databaseIsPristine($fingerprints)) {
            RefreshDatabaseState::$migrated = false;
        }
        if (! RefreshDatabaseState::$migrated && $this->restoreDatabaseBaselines($fingerprints)) {
            RefreshDatabaseState::$migrated = true;
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        $begin = hrtime(true);
        $this->migrateAndBeginTransaction();
        ReleaseTimings::record($migrating ? 'migration_begin' : 'begin', $begin);

        if ($migrating) {
            foreach ($this->baselineConnections() as $connection) {
                TestDatabaseBaseline::capture($connection);
            }
        }
        ReleaseTimings::record('refresh', $started);
    }

    /** @param array<int, string> $fingerprints */
    private function databaseIsPristine(array &$fingerprints): bool
    {
        foreach ($this->baselineConnections() as $connection) {
            $before = hrtime(true);
            $fingerprint = null;
            $ok = TestDatabaseBaseline::isPristine($connection, $fingerprint);
            ReleaseTimings::record('pristine', $before);
            if ($fingerprint !== null) {
                $fingerprints[spl_object_id($connection)] = $fingerprint;
            }
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, string> $fingerprints */
    private function restoreDatabaseBaselines(array $fingerprints): bool
    {
        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        foreach ($this->baselineConnections() as $connection) {
            $before = hrtime(true);
            $ok = TestDatabaseBaseline::restore($connection, $fingerprints[spl_object_id($connection)] ?? null);
            ReleaseTimings::record('restore', $before);
            if (! $ok) {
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
