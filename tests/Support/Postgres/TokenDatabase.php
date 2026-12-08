<?php

declare(strict_types=1);

namespace Tests\Support\Postgres;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\TestEnvironmentGuard;
use Tests\Support\TestIdentity;

/**
 * Gives a process that is not a RefreshDatabase test case its worker's own PostgreSQL database.
 *
 * Laravel switches to agelto_test_test_{token} only for test cases that use a database trait, and
 * Integration scenarios deliberately do not: they commit, and the OS processes they start must see the
 * rows. Without this, a parallel worker running them would share agelto_test with every other runner.
 * The serial runner (no token) keeps agelto_test, so nothing changes for it.
 */
final class TokenDatabase
{
    private const string MAINTENANCE_CONNECTION = 'pgsql_token_maintenance';

    /** Test process: create the worker database when missing and leave it at the migrated baseline. */
    public static function prepare(Application $app): void
    {
        $identity = TestIdentity::fromEnvironment();
        if (! $identity->isParallel()) {
            return;
        }

        self::ensureExists($app, $identity->database());
        self::switchTo($app, $identity);
        $connection = DB::connection();
        if (! TestDatabaseBaseline::restore($connection)) {
            // First use in this process, or the schema drifted: install the schema the migrations define.
            Artisan::call('migrate:fresh', ['--drop-types' => true, '--force' => true]);
            TestDatabaseBaseline::capture($connection);
        }
    }

    /** Process the tests spawn (Horizon, daemons): follow the database its parent prepared. */
    public static function follow(Application $app): void
    {
        $identity = TestIdentity::fromEnvironment();
        if (! $identity->isParallel()) {
            return;
        }

        self::assertExists($app, $identity->database());
        self::switchTo($app, $identity);
    }

    /** Leave committed rows behind no test: later tests in this worker start from the baseline. */
    public static function restore(): void
    {
        if (! TestIdentity::fromEnvironment()->isParallel()) {
            return;
        }

        $connection = DB::connection();
        if ($connection->transactionLevel() === 0) {
            TestDatabaseBaseline::restore($connection);
        }
    }

    private static function switchTo(Application $app, TestIdentity $identity): void
    {
        $default = (string) $app->make('config')->get('database.default');
        $app->make('config')->set("database.connections.{$default}.database", $identity->database());
        DB::purge();
        // Services resolved while booting hold the connection to the canonical database.
        $app->forgetScopedInstances();
        TestEnvironmentGuard::assertParallelTestDatabase($app, $identity->database(), (string) $identity->token);
    }

    private static function ensureExists(Application $app, string $database): void
    {
        if (self::exists($app, $database)) {
            return;
        }

        $maintenance = self::maintenance($app);
        try {
            $maintenance->statement('CREATE DATABASE '.$maintenance->getQueryGrammar()->wrap($database));
        } finally {
            DB::purge(self::MAINTENANCE_CONNECTION);
        }
    }

    private static function assertExists(Application $app, string $database): void
    {
        if (! self::exists($app, $database)) {
            throw new RuntimeException("Test database {$database} was not prepared by the process that started this one.");
        }
    }

    private static function exists(Application $app, string $database): bool
    {
        try {
            return self::maintenance($app)->scalar('SELECT 1 FROM pg_database WHERE datname = ?', [$database]) !== null;
        } finally {
            DB::purge(self::MAINTENANCE_CONNECTION);
        }
    }

    /** The same server and credentials as the test connection, on the postgres maintenance database. */
    private static function maintenance(Application $app): Connection
    {
        $config = $app->make('config');
        $default = (string) $config->get('database.default');
        $connection = $config->get("database.connections.{$default}");
        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException('Token database routing needs a pgsql default connection.');
        }
        $config->set('database.connections.'.self::MAINTENANCE_CONNECTION, [...$connection, 'database' => 'postgres']);

        return DB::connection(self::MAINTENANCE_CONNECTION);
    }
}
