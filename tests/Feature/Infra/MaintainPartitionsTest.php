<?php

declare(strict_types=1);

use App\Services\Storage\PartitionMaintenanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

trait UnwrappedMaintainPartitionsDatabase
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}

uses(UnwrappedMaintainPartitionsDatabase::class);

function restorePartmanExtensionForMaintainTests(): void
{
    Config::set('partitioning', require config_path('partitioning.php'));

    $installed = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
    if ($installed) {
        return;
    }

    /** @var object{up: callable} $migration */
    $migration = require database_path('migrations/2026_07_04_100047_setup_pg_partman.php');
    $migration->up();
}

test('команда partitions:maintain успешна через pg_partman (расширение установлено миграцией)', function () {
    expect(Artisan::call('partitions:maintain'))->toBe(0);
});

test('fallback-путь создаёт недостающие партиции сырым SQL идемпотентно, когда pg_partman недоступен', function () {
    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_partition_probe (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        Config::set('partitioning.tables', ['test_partition_probe' => 'created_at']);
        Config::set('partitioning.premake', 2);

        DB::statement('DROP EXTENSION IF EXISTS pg_partman CASCADE');

        expect(Artisan::call('partitions:maintain'))->toBe(0);

        $start = Carbon::now('UTC')->startOfMonth();

        for ($i = 0; $i <= 2; $i++) {
            $partition = 'test_partition_probe_'.$start->copy()->addMonthsNoOverflow($i)->format('Y_m');
            $exists = DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$partition]);

            expect($exists->exists)->toBeTrue();
        }

        // повторный запуск не должен падать на уже существующих партициях (idempotent).
        expect(Artisan::call('partitions:maintain'))->toBe(0);
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_partition_probe CASCADE');
        restorePartmanExtensionForMaintainTests();
    }
});

test('команда partitions:maintain пропускает выполнение без ошибки, когда 64-битный advisory lock занят другим процессом', function () {
    $armed = true;
    DB::beforeExecuting(function (string $query) use (&$armed): void {
        if (! $armed) {
            return;
        }
        if (str_contains($query, 'partman.run_maintenance') || str_contains($query, 'pg_extension')) {
            throw new RuntimeException('Maintenance body must not execute when advisory lock is not acquired');
        }
    });

    DB::shouldReceive('getDriverName')->once()->andReturn('pgsql');
    DB::shouldReceive('selectOne')
        ->once()
        ->with('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired', ['agelto:partitions:maintain'])
        ->andReturn((object) ['acquired' => false]);

    expect(Artisan::call('partitions:maintain'))->toBe(0);
    $armed = false;
});

test('PartitionMaintenanceService берёт и освобождает 64-битный hashtextextended advisory lock между двумя соединениями PostgreSQL', function () {
    $service = new PartitionMaintenanceService;
    $cfg = config('database.connections.pgsql');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'], $cfg['database']);
    $secondPdo = new PDO($dsn, (string) $cfg['username'], (string) $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    try {
        expect($service->acquireAdvisoryLock())->toBeTrue();

        $contendedStmt = $secondPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired');
        $contendedStmt->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);
        $contended = $contendedStmt->fetchColumn();
        expect((bool) $contended)->toBeFalse();

        $service->releaseAdvisoryLock();

        $reacquiredStmt = $secondPdo->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS acquired');
        $reacquiredStmt->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);
        $reacquired = $reacquiredStmt->fetchColumn();
        expect((bool) $reacquired)->toBeTrue();

        $unlockStmt = $secondPdo->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))');
        $unlockStmt->execute([PartitionMaintenanceService::ADVISORY_LOCK_KEY]);
    } finally {
        $service->releaseAdvisoryLock();
    }
});

test('MaintainPartitions не оборачивает все таблицы в единую внешнюю транзакцию и идемпотентно обслуживает несколько таблиц', function () {
    $old = Carbon::now('UTC')->startOfMonth()->subMonths(8);
    $oldPartition = 'test_partition_iso_a_'.$old->format('Y_m');

    try {
        foreach (['test_partition_iso_a', 'test_partition_iso_b'] as $table) {
            DB::statement(<<<SQL
                CREATE TABLE {$table} (
                    id bigint GENERATED ALWAYS AS IDENTITY,
                    created_at timestamptz NOT NULL,
                    PRIMARY KEY (id, created_at)
                ) PARTITION BY RANGE (created_at)
                SQL);
        }

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_partition_iso_a FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $old->toIso8601String(),
            $old->copy()->addMonthNoOverflow()->toIso8601String(),
        ));

        Config::set('partitioning.tables', [
            'test_partition_iso_a' => 'created_at',
            'test_partition_iso_b' => 'created_at',
        ]);
        Config::set('partitioning.premake', 1);
        Config::set('partitioning.retention', [
            'test_partition_iso_a' => ['months' => 6, 'keep_table' => false],
        ]);

        DB::statement('DROP EXTENSION IF EXISTS pg_partman CASCADE');

        $baselineLevel = DB::transactionLevel();
        $levelsSeenOnTableEnsure = [];
        $levelsSeenOnDetach = [];
        DB::beforeExecuting(function (string $query) use (&$levelsSeenOnTableEnsure, &$levelsSeenOnDetach): void {
            if (str_contains($query, 'LOCK TABLE test_partition_iso_')) {
                $levelsSeenOnTableEnsure[] = DB::transactionLevel();
            }
            if (str_contains($query, 'DETACH PARTITION')) {
                $levelsSeenOnDetach[] = DB::transactionLevel();
            }
        });

        expect($baselineLevel)->toBe(0)
            ->and(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::transactionLevel())->toBe($baselineLevel)
            ->and($levelsSeenOnTableEnsure)->not->toBeEmpty()
            ->and(array_unique($levelsSeenOnTableEnsure))->toBe([$baselineLevel + 1])
            ->and($levelsSeenOnDetach)->toBe([0])
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse();

        // Idempotent second pass with the dropped partition already absent
        expect(Artisan::call('partitions:maintain'))->toBe(0);
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_partition_iso_a CASCADE');
        DB::statement('DROP TABLE IF EXISTS test_partition_iso_b CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
        restorePartmanExtensionForMaintainTests();
    }
});

test('PartitionMaintenanceService изолирует одноимённые таблицы в двух схемах по OID родителя и дропает через schema-qualified quoted SQL', function () {
    $old = Carbon::now('UTC')->startOfMonth()->subMonths(8);
    $childName = 'dup_events_'.$old->format('Y_m');

    try {
        DB::statement('CREATE SCHEMA test_schema_a');
        DB::statement('CREATE SCHEMA test_schema_b');

        foreach (['test_schema_a', 'test_schema_b'] as $schema) {
            DB::statement(<<<SQL
                CREATE TABLE {$schema}.dup_events (
                    id bigint GENERATED ALWAYS AS IDENTITY,
                    created_at timestamptz NOT NULL,
                    PRIMARY KEY (id, created_at)
                ) PARTITION BY RANGE (created_at)
                SQL);
        }

        foreach (['test_schema_a', 'test_schema_b'] as $schema) {
            DB::statement(sprintf(
                "CREATE TABLE %s.%s PARTITION OF %s.dup_events FOR VALUES FROM ('%s') TO ('%s')",
                $schema,
                $childName,
                $schema,
                $old->toIso8601String(),
                $old->copy()->addMonthNoOverflow()->toIso8601String(),
            ));
        }

        // Put test_schema_b ahead in search_path to prove unqualified relname / search_path cannot mislead OID lookup or DROP.
        DB::statement('SET search_path TO test_schema_b, test_schema_a, public');

        Config::set('partitioning.tables', ['test_schema_a.dup_events' => 'created_at']);
        Config::set('partitioning.premake', 1);
        Config::set('partitioning.retention', [
            'test_schema_a.dup_events' => ['months' => 6, 'keep_table' => false],
        ]);

        $droppedQueries = [];
        $detachedQueries = [];
        DB::beforeExecuting(function (string $query) use (&$droppedQueries, &$detachedQueries): void {
            if (str_contains($query, 'DROP TABLE IF EXISTS')) {
                $droppedQueries[] = $query;
            }
            if (str_contains($query, 'DETACH PARTITION')) {
                $detachedQueries[] = $query;
            }
        });

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and($detachedQueries)->toBe(["ALTER TABLE \"test_schema_a\".\"dup_events\" DETACH PARTITION \"test_schema_a\".\"{$childName}\" CONCURRENTLY"])
            ->and($droppedQueries)->toBe(["DROP TABLE IF EXISTS \"test_schema_a\".\"{$childName}\""])
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', ["test_schema_a.{$childName}"])->exists)->toBeFalse()
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', ["test_schema_b.{$childName}"])->exists)->toBeTrue();

        $currentChild = 'dup_events_'.Carbon::now('UTC')->startOfMonth()->format('Y_m');
        expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', ["test_schema_a.{$currentChild}"])->exists)->toBeTrue()
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', ["test_schema_b.{$currentChild}"])->exists)->toBeFalse();
    } finally {
        DB::statement('SET search_path TO public');
        DB::statement('DROP SCHEMA IF EXISTS test_schema_a CASCADE');
        DB::statement('DROP SCHEMA IF EXISTS test_schema_b CASCADE');
    }
});

test('когда pg_partman установлен, но родительская таблица отсутствует в part_config, выполняется полный fallback retention и premake', function () {
    $old = Carbon::now('UTC')->startOfMonth()->subMonths(8);
    $oldPartition = 'test_unregistered_partman_parent_'.$old->format('Y_m');

    try {
        $hasPartman = (bool) DB::selectOne("SELECT 1 AS installed FROM pg_extension WHERE extname = 'pg_partman'");
        expect($hasPartman)->toBeTrue();

        DB::statement(<<<'SQL'
            CREATE TABLE test_unregistered_partman_parent (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_unregistered_partman_parent FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $old->toIso8601String(),
            $old->copy()->addMonthNoOverflow()->toIso8601String(),
        ));

        expect(DB::selectOne('SELECT 1 AS registered FROM partman.part_config WHERE parent_table = ?', ['public.test_unregistered_partman_parent']))->toBeNull();

        Config::set('partitioning.tables', ['test_unregistered_partman_parent' => 'created_at']);
        Config::set('partitioning.premake', 2);
        Config::set('partitioning.retention', [
            'test_unregistered_partman_parent' => ['months' => 6, 'keep_table' => false],
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse();

        $start = Carbon::now('UTC')->startOfMonth();
        for ($i = 0; $i <= 2; $i++) {
            $future = 'test_unregistered_partman_parent_'.$start->copy()->addMonthsNoOverflow($i)->format('Y_m');
            expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$future])->exists)->toBeTrue();
        }
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_unregistered_partman_parent CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});

test('PartitionMaintenanceService повторно проверяет OID родителя строго после LOCK TABLE и прерывает транзакцию при несовпадении', function () {
    $swapped = false;
    $executedAfterLock = [];

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_oid_race (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement('DROP EXTENSION IF EXISTS pg_partman CASCADE');

        Config::set('partitioning.tables', ['test_oid_race' => 'created_at']);
        Config::set('partitioning.premake', 0);
        Config::set('partitioning.retention', [
            'test_oid_race' => ['months' => 6, 'keep_table' => false],
        ]);

        DB::beforeExecuting(function (string $query) use (&$swapped, &$executedAfterLock): void {
            if (! $swapped && str_contains($query, 'LOCK TABLE "public"."test_oid_race"')) {
                $swapped = true;
                DB::statement('DROP TABLE test_oid_race');
                DB::statement(<<<'SQL'
                    CREATE TABLE test_oid_race (
                        id bigint GENERATED ALWAYS AS IDENTITY,
                        created_at timestamptz NOT NULL,
                        PRIMARY KEY (id, created_at)
                    ) PARTITION BY RANGE (created_at)
                    SQL);
            } elseif ($swapped) {
                $executedAfterLock[] = $query;
            }
        });

        expect(fn () => Artisan::call('partitions:maintain'))
            ->toThrow(RuntimeException::class, 'Parent table OID mismatch after acquiring lock for test_oid_race.');

        expect($executedAfterLock)->not->toBeEmpty()
            ->and(collect($executedAfterLock)->contains(fn (string $q): bool => str_contains($q, 'FROM pg_inherits')))->toBeFalse()
            ->and(collect($executedAfterLock)->contains(fn (string $q): bool => str_contains($q, 'DETACH PARTITION')))->toBeFalse()
            ->and(collect($executedAfterLock)->contains(fn (string $q): bool => str_contains($q, 'DROP TABLE IF EXISTS')))->toBeFalse();
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_oid_race CASCADE');
        restorePartmanExtensionForMaintainTests();
    }
});

test('per-table daily конфигурация создаёт premake >= 4 дневных партиций и снимает просроченные через DETACH CONCURRENTLY', function () {
    $today = Carbon::now('UTC')->startOfDay();
    $oldDay = $today->copy()->subDays(5);
    $oldPartition = 'test_daily_maintain_probe_'.$oldDay->format('Y_m_d');

    try {
        DB::statement(<<<'SQL'
            CREATE TABLE test_daily_maintain_probe (
                id bigint GENERATED ALWAYS AS IDENTITY,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF test_daily_maintain_probe FOR VALUES FROM ('%s') TO ('%s')",
            $oldPartition,
            $oldDay->toIso8601String(),
            $oldDay->copy()->addDay()->toIso8601String(),
        ));

        Config::set('partitioning.tables', [
            'test_daily_maintain_probe' => [
                'column' => 'created_at',
                'interval' => 'daily',
                'premake' => 4,
                'retention_days' => 3,
                'keep_table' => false,
            ],
        ]);

        expect(Artisan::call('partitions:maintain'))->toBe(0)
            ->and(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$oldPartition])->exists)->toBeFalse();

        for ($i = 0; $i <= 4; $i++) {
            $dayPartition = 'test_daily_maintain_probe_'.$today->copy()->addDays($i)->format('Y_m_d');
            expect(DB::selectOne('SELECT to_regclass(?) IS NOT NULL AS exists', [$dayPartition])->exists)->toBeTrue();
        }
    } finally {
        DB::statement('DROP TABLE IF EXISTS test_daily_maintain_probe CASCADE');
        DB::statement("DROP TABLE IF EXISTS {$oldPartition} CASCADE");
    }
});
