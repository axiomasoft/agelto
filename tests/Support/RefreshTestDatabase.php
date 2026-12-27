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
        $state = [];
        if (RefreshDatabaseState::$migrated && ! $this->databaseIsPristine($state)) {
            RefreshDatabaseState::$migrated = false;
        }
        if (! RefreshDatabaseState::$migrated && $this->restoreDatabaseBaselines($state)) {
            RefreshDatabaseState::$migrated = true;
        }

        $migrating = ! RefreshDatabaseState::$migrated;
        if ($migrating) {
            foreach ($this->baselineConnections() as $connection) {
                TestDatabaseBaseline::prepareWatcher($connection);
            }
        }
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

    /** @param array<int, array{fingerprint: ?string, nonEmpty: ?list<string>, seededPristine: ?bool}> $state */
    private function databaseIsPristine(array &$state): bool
    {
        foreach ($this->baselineConnections() as $connection) {
            $before = hrtime(true);
            $fingerprint = null;
            $nonEmpty = null;
            $seededPristine = null;
            $ok = TestDatabaseBaseline::isPristine($connection, $fingerprint, $nonEmpty, $seededPristine);
            ReleaseTimings::record('pristine', $before);
            $state[spl_object_id($connection)] = [
                'fingerprint' => $fingerprint,
                'nonEmpty' => $nonEmpty,
                'seededPristine' => $seededPristine,
            ];
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, array{fingerprint: ?string, nonEmpty: ?list<string>, seededPristine: ?bool}> $state */
    private function restoreDatabaseBaselines(array $state): bool
    {
        TestEnvironmentGuard::assertActiveTestDatabase($this->app);
        foreach ($this->baselineConnections() as $connection) {
            $before = hrtime(true);
            $cached = $state[spl_object_id($connection)] ?? null;
            $ok = TestDatabaseBaseline::restore(
                $connection,
                $cached['fingerprint'] ?? null,
                $cached['nonEmpty'] ?? null,
                $cached['seededPristine'] ?? null,
            );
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
