<?php

declare(strict_types=1);

use App\Repositories\Observability\PulseStorageRepository;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;

/**
 * @return array<string, string>
 */
function pulseTablePersistence(string $connection): array
{
    $rows = DB::connection($connection)->select(
        "SELECT c.relname, c.relpersistence
        FROM pg_catalog.pg_class AS c
        INNER JOIN pg_catalog.pg_namespace AS n ON n.oid = c.relnamespace
        WHERE n.nspname = current_schema()
          AND c.relkind IN ('r', 'p')
          AND c.relname IN ('pulse_values', 'pulse_entries', 'pulse_aggregates')"
    );

    $result = [];
    foreach ($rows as $row) {
        $result[(string) $row->relname] = (string) $row->relpersistence;
    }

    ksort($result);

    return $result;
}

/**
 * @param  array<int, array<string, mixed>>  $queries
 * @return list<string>
 */
function alterTableQueries(array $queries): array
{
    $matched = [];
    foreach ($queries as $query) {
        $sql = (string) ($query['query'] ?? '');
        if (str_contains(strtoupper($sql), 'ALTER TABLE')) {
            $matched[] = $sql;
        }
    }

    return $matched;
}

function pulseAdminPdo(): PDO
{
    $pgsql = config('database.connections.pgsql');
    $host = (string) ($pgsql['host'] ?? '127.0.0.1');
    $port = (string) ($pgsql['port'] ?? '5432');
    $username = (string) ($pgsql['username'] ?? 'postgres');
    $password = (string) ($pgsql['password'] ?? '');

    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=postgres', $host, $port),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('docker-compose.yml объявляет pulse-work под profile observability со штатным SIGTERM и без новых портов', function (): void {
    $compose = Yaml::parseFile(base_path('docker-compose.yml'));

    expect($compose)->toBeArray()
        ->and($compose['services'] ?? null)->toBeArray()
        ->and($compose['services'])->toHaveKey('pulse-work');

    $service = $compose['services']['pulse-work'];

    expect($service['profiles'] ?? [])->toContain('observability')
        ->and($service['command'] ?? null)->toBe(['php', 'artisan', 'pulse:work'])
        ->and($service['stop_signal'] ?? null)->toBe('SIGTERM')
        ->and($service['stop_grace_period'] ?? null)->toBeString()->not->toBe('')
        ->and($service)->not->toHaveKey('ports')
        ->and($service)->not->toHaveKey('container_name')
        ->and($service['depends_on']['postgres']['condition'] ?? null)->toBe('service_healthy')
        ->and($service['depends_on']['redis']['condition'] ?? null)->toBe('service_healthy')
        ->and($service['environment'] ?? [])->toHaveKey('PULSE_DB_CONNECTION')
        ->and($service['environment'] ?? [])->toHaveKey('PULSE_DB_DATABASE');
});

test('docker/postgres/init/02-pulse-db.sql идемпотентно создаёт БД agelto_pulse', function (): void {
    $path = base_path('docker/postgres/init/02-pulse-db.sql');
    expect($path)->toBeFile();

    $sql = file_get_contents($path);
    expect($sql)->toBeString()
        ->and($sql)->toContain("SELECT 'CREATE DATABASE agelto_pulse'")
        ->and($sql)->toContain("WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'agelto_pulse')\\gexec");
});

test('pulse:ensure-unlogged отказывается работать при пустом PULSE_DB_CONNECTION, pgsql или совпадении базы с основной БД', function (): void {
    $previousPulseConnection = config('pulse.storage.database.connection');
    $previousPulseConfig = config('database.connections.pulse');
    $primaryDatabase = (string) config('database.connections.pgsql.database');

    $scenarios = [
        'null connection' => [
            'pulse.storage.database.connection' => null,
        ],
        'empty connection' => [
            'pulse.storage.database.connection' => '',
        ],
        'explicit pgsql connection' => [
            'pulse.storage.database.connection' => 'pgsql',
        ],
        'pulse pointing to primary database' => [
            'pulse.storage.database.connection' => 'pulse',
            'database.connections.pulse.driver' => 'pgsql',
            'database.connections.pulse.database' => $primaryDatabase,
        ],
        'pulse pointing to hardcoded agelto database' => [
            'pulse.storage.database.connection' => 'pulse',
            'database.connections.pulse.driver' => 'pgsql',
            'database.connections.pulse.database' => 'agelto',
        ],
        'pulse with non-pgsql driver' => [
            'pulse.storage.database.connection' => 'pulse',
            'database.connections.pulse.driver' => 'sqlite',
            'database.connections.pulse.database' => ':memory:',
        ],
        'undefined connection' => [
            'pulse.storage.database.connection' => 'missing_pulse_connection',
        ],
    ];

    try {
        foreach ($scenarios as $label => $override) {
            config($override);
            DB::purge('pulse');
            DB::connection('pgsql')->flushQueryLog();
            DB::connection('pgsql')->enableQueryLog();

            $this->artisan('pulse:ensure-unlogged')->assertExitCode(1);

            $queries = DB::connection('pgsql')->getQueryLog();
            DB::connection('pgsql')->disableQueryLog();

            expect(alterTableQueries($queries))->toBe([], "Scenario [{$label}] must not run ALTER TABLE on pgsql");
        }

        expect(pulseTablePersistence('pgsql'))->toBe([
            'pulse_aggregates' => 'p',
            'pulse_entries' => 'p',
            'pulse_values' => 'p',
        ]);
    } finally {
        DB::connection('pgsql')->disableQueryLog();
        DB::purge('pulse');
        config([
            'pulse.storage.database.connection' => $previousPulseConnection,
            'database.connections.pulse' => $previousPulseConfig,
        ]);
    }
});

test('PulseStorageRepository отклоняет основное подключение и защищённую БД на уровне репозитория', function (): void {
    $repository = app(PulseStorageRepository::class);
    $primaryDatabase = (string) config('database.connections.pgsql.database');

    expect(fn () => $repository->ensureUnlogged('pgsql', [$primaryDatabase]))
        ->toThrow(InvalidArgumentException::class);

    $previousPulseConfig = config('database.connections.pulse');
    config([
        'database.connections.pulse' => [
            ...config('database.connections.pgsql'),
            'database' => $primaryDatabase,
        ],
    ]);
    DB::purge('pulse');

    try {
        expect(fn () => $repository->ensureUnlogged('pulse', [$primaryDatabase]))
            ->toThrow(RuntimeException::class);
    } finally {
        DB::purge('pulse');
        config(['database.connections.pulse' => $previousPulseConfig]);
    }
});

test('pulse:ensure-unlogged переводит pulse-таблицы в UNLOGGED на выделенной БД и идемпотентен при повторе', function (): void {
    $previousPulseConnection = config('pulse.storage.database.connection');
    $previousPulseConfig = config('database.connections.pulse');

    $isolatedDatabase = 'agelto_pulse_test_'.bin2hex(random_bytes(6));
    $admin = pulseAdminPdo();

    try {
        $admin->exec(sprintf('CREATE DATABASE "%s"', $isolatedDatabase));

        config([
            'pulse.storage.database.connection' => 'pulse',
            'database.connections.pulse' => [
                ...config('database.connections.pgsql'),
                'database' => $isolatedDatabase,
            ],
        ]);
        DB::purge('pulse');

        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_07_09_000001_create_pulse_tables.php');
        DB::usingConnection('pulse', static function () use ($migration): void {
            if (method_exists($migration, 'up')) {
                $migration->up();
            }
        });

        expect(pulseTablePersistence('pulse'))->toBe([
            'pulse_aggregates' => 'p',
            'pulse_entries' => 'p',
            'pulse_values' => 'p',
        ]);

        // First run converts all three Pulse tables on the dedicated database to UNLOGGED.
        $this->artisan('pulse:ensure-unlogged')
            ->assertExitCode(0);

        expect(pulseTablePersistence('pulse'))->toBe([
            'pulse_aggregates' => 'u',
            'pulse_entries' => 'u',
            'pulse_values' => 'u',
        ]);

        // Primary database remains strictly LOGGED ('p').
        expect(pulseTablePersistence('pgsql'))->toBe([
            'pulse_aggregates' => 'p',
            'pulse_entries' => 'p',
            'pulse_values' => 'p',
        ]);

        // Second run is idempotent and executes 0 ALTER TABLE statements.
        DB::connection('pulse')->flushQueryLog();
        DB::connection('pulse')->enableQueryLog();

        $this->artisan('pulse:ensure-unlogged')
            ->assertExitCode(0);

        $secondRunQueries = DB::connection('pulse')->getQueryLog();
        DB::connection('pulse')->disableQueryLog();

        expect(alterTableQueries($secondRunQueries))->toBe([])
            ->and(pulseTablePersistence('pulse'))->toBe([
                'pulse_aggregates' => 'u',
                'pulse_entries' => 'u',
                'pulse_values' => 'u',
            ]);
    } finally {
        DB::connection('pulse')->disableQueryLog();
        DB::purge('pulse');
        $admin->exec(sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $isolatedDatabase));
        config([
            'pulse.storage.database.connection' => $previousPulseConnection,
            'database.connections.pulse' => $previousPulseConfig,
        ]);
    }
});
