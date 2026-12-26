<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;
use Tests\Support\Postgres\TestDatabaseBaseline;

/**
 * Изолирует внешнюю тестовую БД `agelto_intel_test` (и `agelto_intel_test_test_{token}` при TEST_TOKEN)
 * между запусками тестов, включая быстрые прогоны `make core-test-file` без `rig.py reset()`.
 */
trait RefreshesIntelDatabase
{
    private const string INTEL_MAINTENANCE_CONNECTION = 'intel_token_maintenance';

    /** @var array<string, bool> */
    private static array $intelDatabaseMigrated = [];

    protected function setUpRefreshesIntelDatabase(): void
    {
        $this->refreshIntelDatabase();
    }

    protected function tearDownRefreshesIntelDatabase(): void
    {
        $this->cleanupIntelDatabaseAfterTest();
    }

    protected function refreshIntelDatabase(): void
    {
        $token = $this->resolveIntelParallelToken();
        $identity = TestIdentity::forToken($token);
        $targetDatabase = $identity->intelDatabase();

        if ($identity->isParallel()) {
            $this->ensureIntelTokenDatabaseExists($targetDatabase);
            $this->app->make('config')->set('database.connections.intel.database', $targetDatabase);
            DB::purge('intel');
        }

        TestEnvironmentGuard::assertActiveIntelDatabase($this->app);

        $connection = DB::connection('intel');
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        if (! (self::$intelDatabaseMigrated[$targetDatabase] ?? false)) {
            $this->migrateFreshIntelDatabase($connection);
            self::$intelDatabaseMigrated[$targetDatabase] = true;

            return;
        }

        $fingerprint = null;
        $nonEmpty = null;
        $seededPristine = null;
        if (! TestDatabaseBaseline::isPristine($connection, $fingerprint, $nonEmpty, $seededPristine)
            && ! TestDatabaseBaseline::restore($connection, $fingerprint, $nonEmpty, $seededPristine)) {
            $this->migrateFreshIntelDatabase($connection);
        }
    }

    private function cleanupIntelDatabaseAfterTest(): void
    {
        if (! isset($this->app)) {
            return;
        }

        try {
            TestEnvironmentGuard::assertActiveIntelDatabase($this->app);
        } catch (RuntimeException) {
            return;
        }

        $connection = DB::connection('intel');
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $fingerprint = null;
        $nonEmpty = null;
        $seededPristine = null;
        if (! TestDatabaseBaseline::isPristine($connection, $fingerprint, $nonEmpty, $seededPristine)) {
            if (! TestDatabaseBaseline::restore($connection, $fingerprint, $nonEmpty, $seededPristine)) {
                unset(self::$intelDatabaseMigrated[$connection->getDatabaseName()]);
            }
        }
    }

    private function migrateFreshIntelDatabase(Connection $connection): void
    {
        $exitCode = Artisan::call('migrate:fresh', [
            '--database' => 'intel',
            '--path' => 'database/migrations/intel',
            '--drop-types' => true,
            '--force' => true,
            '--no-interaction' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Не удалось выполнить migrate:fresh для подключения intel: '.Artisan::output());
        }

        TestDatabaseBaseline::capture($connection);
    }

    private function resolveIntelParallelToken(): ?string
    {
        $parallelToken = ParallelTesting::token();
        if (is_string($parallelToken) && $parallelToken !== '') {
            return TestIdentity::forToken($parallelToken)->token;
        }

        return TestIdentity::fromEnvironment()->token;
    }

    private function ensureIntelTokenDatabaseExists(string $database): void
    {
        if ($this->app->environment() !== 'testing') {
            throw new RuntimeException('ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА: создание token-БД intel разрешено только в APP_ENV=testing.');
        }

        if (getenv('PROCESS_CORE_TEST') === '1') {
            TestEnvironmentGuard::assertProcessCoreIdentity($this->app);
        }

        $maintenance = $this->intelMaintenanceConnection();

        try {
            $exists = $maintenance->scalar('SELECT 1 FROM pg_database WHERE datname = ?', [$database]) !== null;
            if (! $exists) {
                $maintenance->statement('CREATE DATABASE '.$maintenance->getQueryGrammar()->wrap($database));
            }
        } finally {
            DB::purge(self::INTEL_MAINTENANCE_CONNECTION);
        }
    }

    private function intelMaintenanceConnection(): Connection
    {
        $config = $this->app->make('config');
        $connection = $config->get('database.connections.intel');

        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql' || filled($connection['url'] ?? null)) {
            throw new RuntimeException('ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА: для token-БД intel требуется pgsql-подключение без URL.');
        }

        $config->set('database.connections.'.self::INTEL_MAINTENANCE_CONNECTION, [
            ...$connection,
            'database' => 'postgres',
        ]);

        return DB::connection(self::INTEL_MAINTENANCE_CONNECTION);
    }
}
