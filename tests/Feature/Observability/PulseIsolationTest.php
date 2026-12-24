<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Pulse\Contracts\Ingest;
use Laravel\Pulse\Contracts\Storage;
use Laravel\Pulse\Entry;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Pulse\Ingests\RedisIngest;
use Laravel\Pulse\Recorders\CacheInteractions;
use Laravel\Pulse\Recorders\SlowQueries;
use Laravel\Pulse\Recorders\UserRequests;
use Laravel\Pulse\Storage\DatabaseStorage;
use Laravel\Pulse\Value;
use Pdo\Pgsql;
use Tests\Support\ProcessCore\RedisFixtures;

/**
 * @param  array<string, string|null>  $overrides
 */
function withPulseEnv(array $overrides, callable $callback): mixed
{
    $previousGetEnv = [];
    $previousEnv = $_ENV;
    $previousServer = $_SERVER;

    foreach ($overrides as $key => $value) {
        $previousGetEnv[$key] = getenv($key);

        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    try {
        return $callback();
    } finally {
        foreach ($previousGetEnv as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }

        $_ENV = $previousEnv;
        $_SERVER = $previousServer;
    }
}

test('быстрая отправка параметров PostgreSQL ограничена изолированным стендом', function () {
    $rig = [
        'APP_ENV' => 'testing', 'PROCESS_CORE_TEST' => '1',
        'DB_HOST' => 'core-postgres', 'INTEL_DB_HOST' => 'core-postgres',
    ];
    $options = static fn () => require config_path('database.php');
    foreach (['pgsql', 'intel'] as $name) {
        $host = $name === 'pgsql' ? 'DB_HOST' : 'INTEL_DB_HOST';
        $connection = withPulseEnv($rig, $options)['connections'][$name];
        expect($connection['options'][Pgsql::ATTR_DISABLE_PREPARES])->toBeTrue()
            ->and(array_key_exists(PDO::ATTR_TIMEOUT, $connection['options']))->toBeTrue();
        foreach (['APP_ENV' => 'production', 'PROCESS_CORE_TEST' => null, $host => 'postgres'] as $key => $value) {
            $config = withPulseEnv([$key => $value] + $rig, $options);
            expect(array_key_exists(Pgsql::ATTR_DISABLE_PREPARES, $config['connections'][$name]['options']))->toBeFalse();
        }
    }
});

test('config/database.php определяет выделенное pgsql-подключение pulse через PULSE_DB_* и $secret', function (): void {
    $defaultConfig = withPulseEnv([
        'PULSE_DB_HOST' => null,
        'PULSE_DB_PORT' => null,
        'PULSE_DB_DATABASE' => null,
        'PULSE_DB_USERNAME' => null,
        'PULSE_DB_PASSWORD' => null,
        'PULSE_DB_PASSWORD_FILE' => null,
        'PULSE_DB_SSLMODE' => null,
    ], static fn (): array => require config_path('database.php'));

    expect($defaultConfig['connections'])->toHaveKey('pulse');

    $pulse = $defaultConfig['connections']['pulse'];

    expect($pulse['driver'])->toBe('pgsql')
        ->and($pulse['host'])->toBe('127.0.0.1')
        ->and($pulse['port'])->toBe('5432')
        ->and($pulse['database'])->toBe('agelto_pulse')
        ->and($pulse['username'])->toBe('agelto')
        ->and($pulse['password'])->toBe('')
        ->and($pulse['sslmode'])->toBe('prefer')
        ->and($pulse['database'])->not->toBe('agelto');

    $secretFile = tempnam(sys_get_temp_dir(), 'pulse-secret-');
    expect($secretFile)->toBeString();
    file_put_contents((string) $secretFile, "pulse-secret-from-file\n");

    try {
        $customConfig = withPulseEnv([
            'PULSE_DB_HOST' => 'pulse-postgres.internal',
            'PULSE_DB_PORT' => '5433',
            'PULSE_DB_DATABASE' => 'agelto_pulse_isolated',
            'PULSE_DB_USERNAME' => 'pulse_writer',
            'PULSE_DB_PASSWORD' => null,
            'PULSE_DB_PASSWORD_FILE' => (string) $secretFile,
            'PULSE_DB_SSLMODE' => 'require',
        ], static fn (): array => require config_path('database.php'));

        $customPulse = $customConfig['connections']['pulse'];

        expect($customPulse['host'])->toBe('pulse-postgres.internal')
            ->and($customPulse['port'])->toBe('5433')
            ->and($customPulse['database'])->toBe('agelto_pulse_isolated')
            ->and($customPulse['username'])->toBe('pulse_writer')
            ->and($customPulse['password'])->toBe('pulse-secret-from-file')
            ->and($customPulse['sslmode'])->toBe('require');
    } finally {
        @unlink((string) $secretFile);
    }
});

test('config/pulse.php по умолчанию использует Redis ingest, trim 24 hours и throttling шумных рекордеров', function (): void {
    $config = withPulseEnv([
        'APP_ENV' => 'local',
        'PULSE_ENABLED' => null,
        'PULSE_DB_CONNECTION' => null,
        'PULSE_INGEST_DRIVER' => null,
        'PULSE_TRIM_KEEP' => null,
        'PULSE_STORAGE_KEEP' => null,
        'PULSE_USER_REQUESTS_ENABLED' => null,
        'PULSE_CACHE_INTERACTIONS_ENABLED' => null,
        'PULSE_SLOW_QUERIES_ENABLED' => null,
        'PULSE_SLOW_QUERIES_THRESHOLD' => null,
        'PULSE_SLOW_QUERIES_SAMPLE_RATE' => null,
    ], static fn (): array => require config_path('pulse.php'));

    expect($config['ingest']['driver'])->toBe('redis')
        ->and($config['ingest']['trim']['keep'])->toBe('24 hours')
        ->and($config['storage']['trim']['keep'])->toBe('24 hours')
        ->and($config['storage']['database']['connection'])->toBeNull()
        ->and($config['recorders'][UserRequests::class]['enabled'])->toBeFalse()
        ->and($config['recorders'][CacheInteractions::class]['enabled'])->toBeFalse()
        ->and($config['recorders'][SlowQueries::class]['enabled'])->toBeTrue()
        ->and($config['recorders'][SlowQueries::class]['threshold'])->toBeGreaterThanOrEqual(1000)
        ->and($config['recorders'][SlowQueries::class]['sample_rate'])->toBeLessThanOrEqual(0.1)
        ->and($config['recorders'][SlowQueries::class]['sample_rate'])->toBe(0.1);

    $overridden = withPulseEnv([
        'PULSE_DB_CONNECTION' => 'pulse',
        'PULSE_TRIM_KEEP' => '48 hours',
        'PULSE_STORAGE_KEEP' => null,
    ], static fn (): array => require config_path('pulse.php'));

    expect($overridden['storage']['database']['connection'])->toBe('pulse')
        ->and($overridden['ingest']['trim']['keep'])->toBe('48 hours')
        ->and($overridden['storage']['trim']['keep'])->toBe('48 hours');
});

test('в production при отсутствии PULSE_ENABLED=true Pulse выключен по умолчанию', function (): void {
    $withoutFlag = withPulseEnv([
        'APP_ENV' => 'production',
        'PULSE_ENABLED' => null,
    ], static fn (): array => require config_path('pulse.php'));

    $explicitFalse = withPulseEnv([
        'APP_ENV' => 'production',
        'PULSE_ENABLED' => 'false',
    ], static fn (): array => require config_path('pulse.php'));

    $explicitTrue = withPulseEnv([
        'APP_ENV' => 'production',
        'PULSE_ENABLED' => 'true',
    ], static fn (): array => require config_path('pulse.php'));

    expect($withoutFlag['enabled'])->toBeFalse()
        ->and($withoutFlag['ingest']['trim']['lottery'])->toBe([0, 1])
        ->and($explicitFalse['enabled'])->toBeFalse()
        ->and($explicitTrue['enabled'])->toBeTrue();
});

test('при PULSE_DB_CONNECTION=pulse и PULSE_INGEST_DRIVER=redis запись буферизуется в Redis без синхронных вставок в pgsql', function (): void {
    RedisFixtures::reset();

    $previousDriver = config('pulse.ingest.driver');
    $previousConnection = config('pulse.storage.database.connection');

    config([
        'pulse.ingest.driver' => 'redis',
        'pulse.storage.database.connection' => 'pulse',
    ]);

    try {
        $ingest = app(Ingest::class);
        expect($ingest)->toBeInstanceOf(RedisIngest::class);

        $connectionMock = Mockery::mock(DatabaseManager::class);
        $connectionMock->shouldReceive('connection')
            ->once()
            ->with('pulse')
            ->andReturn(DB::connection('pgsql'));

        $storage = new DatabaseStorage($connectionMock, app('config'));
        $resolveConnection = new ReflectionMethod(DatabaseStorage::class, 'connection');
        $resolveConnection->invoke($storage);

        DB::connection('pgsql')->flushQueryLog();
        DB::connection('pgsql')->enableQueryLog();

        // Simulate concurrent worker ingest batches buffered into Redis stream without touching primary pgsql.
        $workers = 4;
        $entriesPerWorker = 15;
        $markerType = 'pulse_isolation_redis_batch';

        Pulse::startRecording();
        for ($worker = 0; $worker < $workers; $worker++) {
            for ($i = 0; $i < $entriesPerWorker; $i++) {
                Pulse::record(type: $markerType, key: "worker-{$worker}-item-{$i}", value: $i + 1);
            }
            Pulse::ingest();
        }
        Pulse::stopRecording();

        $pgsqlQueries = DB::connection('pgsql')->getQueryLog();
        DB::connection('pgsql')->disableQueryLog();

        $pulseWriteQueries = array_values(array_filter(
            $pgsqlQueries,
            static fn (array $query): bool => str_contains(strtolower((string) ($query['query'] ?? '')), 'pulse_'),
        ));

        expect($pulseWriteQueries)->toBe([])
            ->and(DB::connection('pgsql')->table('pulse_entries')->where('type', $markerType)->count())->toBe(0)
            ->and(DB::connection('pgsql')->table('pulse_aggregates')->where('type', $markerType)->count())->toBe(0);

        $captured = [];
        $sink = new class($captured) implements Storage
        {
            /** @param  list<Entry|Value>  $captured */
            public function __construct(public array &$captured) {}

            public function store(Collection $items): void
            {
                foreach ($items as $item) {
                    $this->captured[] = $item;
                }
            }

            public function trim(): void {}

            public function purge(?array $types = null): void {}

            public function values(string $type, ?array $keys = null): Collection
            {
                return collect();
            }

            public function graph(array $types, string $aggregate, CarbonInterval $interval): Collection
            {
                return collect();
            }

            public function aggregate(string $type, array|string $aggregates, CarbonInterval $interval, ?string $orderBy = null, string $direction = 'desc', int $limit = 101): Collection
            {
                return collect();
            }

            public function aggregateTypes(string|array $types, string $aggregate, CarbonInterval $interval, ?string $orderBy = null, string $direction = 'desc', int $limit = 101): Collection
            {
                return collect();
            }

            public function aggregateTotal(array|string $types, string $aggregate, CarbonInterval $interval): float|Collection
            {
                return 0.0;
            }
        };

        $digested = $ingest->digest($sink);
        $capturedKeys = array_values(array_filter(
            array_map(static fn (Entry|Value $item): ?string => $item->type === $markerType ? $item->key : null, $captured),
            is_string(...),
        ));

        expect($digested)->toBe($workers * $entriesPerWorker)
            ->and($capturedKeys)->toHaveCount($workers * $entriesPerWorker)
            ->and(array_unique($capturedKeys))->toHaveCount($workers * $entriesPerWorker);
    } finally {
        Pulse::stopRecording();
        DB::connection('pgsql')->disableQueryLog();
        Redis::connection(config('pulse.ingest.redis.connection'))->del('laravel:pulse:ingest');
        RedisFixtures::reset();
        config([
            'pulse.ingest.driver' => $previousDriver,
            'pulse.storage.database.connection' => $previousConnection,
        ]);
    }
});

test('повторная загрузка config/database.php и config/pulse.php идемпотентна и сериализуема для config:cache', function (): void {
    $databaseFirst = require config_path('database.php');
    $databaseSecond = require config_path('database.php');

    $pulseFirst = require config_path('pulse.php');
    $pulseSecond = require config_path('pulse.php');

    expect($databaseSecond)->toBe($databaseFirst)
        ->and($pulseSecond)->toBe($pulseFirst)
        ->and(var_export($databaseFirst, true))->toBe(var_export($databaseSecond, true))
        ->and(var_export($pulseFirst, true))->toBe(var_export($pulseSecond, true));
});
