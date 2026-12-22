<?php

declare(strict_types=1);
use Tests\Support\TestFilesystemIsolation;
use Tests\Support\TestIdentity;

require_once __DIR__.'/Support/TestFilesystemIsolation.php';
require_once __DIR__.'/Support/TestIdentity.php';

// ParaTest sets TEST_TOKEN before this bootstrap. PHP caches its temp directory
// during framework bootstrap, so its process root must be selected before autoload.
$identity = TestIdentity::fromEnvironment();
$parallelToken = $identity->filesystemProcess();

$testingRoot = dirname(__DIR__).'/storage/framework/testing/'.$parallelToken;
TestFilesystemIsolation::assertNoSymlinks(path: $testingRoot);

foreach (['disks', 'logs', 'tmp', 'auth', 'artifacts', 'views'] as $directory) {
    $path = $testingRoot.'/'.$directory;
    TestFilesystemIsolation::assertNoSymlinks(path: $path);

    if (! is_dir($path) && ! mkdir(directory: $path, permissions: 0755, recursive: true) && ! is_dir($path)) {
        throw new RuntimeException("Не удалось создать изолированный testing-root: {$path}");
    }
}

/**
 * PHPUnit подключает этот bootstrap ПОСЛЕ применения <php><env> из phpunit.xml,
 * но ДО vendor/autoload.php. Здесь дублируется изоляция окружения, чтобы Laravel
 * никогда не увидел dev-БД из $_SERVER, даже если порядок инструментов (CI,
 * IDE-раннер, локальный .env) изменится или сломается phpunit.xml.
 *
 * Ключевой инвариант: к моменту загрузки фреймворка имя БД равно `agelto_test`.
 *
 * @see https://github.com/laravel/framework/blob/master/src/Illuminate/Foundation/Testing/RefreshDatabase.php
 */
$isolate = static function () use ($testingRoot, $identity): void {
    $rig = getenv('PROCESS_CORE_TEST') === '1';
    $queue = $rig ? (getenv('PROCESS_CORE_QUEUE_MODE') ?: 'sync') : 'sync';

    if (! in_array($queue, ['sync', 'redis'], strict: true)) {
        throw new RuntimeException('ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА: неизвестный режим очереди process-core.');
    }

    $envDbHost = getenv('DB_HOST');
    $resolvedDbHost = is_string($envDbHost) && $envDbHost !== '' ? $envDbHost : 'postgres';
    $envIntelDbHost = getenv('INTEL_DB_HOST');
    $resolvedIntelDbHost = is_string($envIntelDbHost) && $envIntelDbHost !== '' ? $envIntelDbHost : $resolvedDbHost;

    $pairs = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'pgsql',
        'DB_HOST' => $rig ? 'core-postgres' : $resolvedDbHost,
        'DB_PORT' => '5432',
        // Bootstrap всегда начинает с canonical DB; worker token Laravel добавляет после boot.
        'DB_DATABASE' => 'agelto_test',
        'DB_URL' => '',
        'INTEL_DB_HOST' => $rig ? 'core-postgres' : $resolvedIntelDbHost,
        'INTEL_DB_PORT' => '5432',
        'INTEL_DB_DATABASE' => TestIdentity::INTEL_SERIAL_DATABASE,
        'INTEL_DB_SSLMODE' => 'prefer',
        'INTEL_PAYLOAD_STORAGE' => 'inline_only',
        'INTEL_PAYLOAD_DISK' => 'intel_s3',
        'INTEL_PAYLOAD_INLINE_MAX_BYTES' => '8192',
        'AWS_INTEL_BUCKET' => 'core-test-intel',
        'CACHE_STORE' => 'array',
        'SETTINGS_CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => $queue,
        'FILESYSTEM_DISK' => 'local',
        'LLM_MANIFEST_PATH' => 'resources/llm/list.example.json',
        'VIEW_COMPILED_PATH' => $testingRoot.'/views',
        'TMPDIR' => $testingRoot.'/tmp',
        'TMP' => $testingRoot.'/tmp',
        'TEMP' => $testingRoot.'/tmp',
    ];

    if ($rig) {
        $pairs = [...$pairs,
            'DB_USERNAME' => 'core_test',
            'DB_PASSWORD' => 'core-test-only',
            'INTEL_DB_USERNAME' => 'core_test',
            'INTEL_DB_PASSWORD' => 'core-test-only',
            'REDIS_HOST' => 'core-redis',
            'REDIS_PASSWORD' => 'core-test-only',
            'REDIS_URL' => '',
            'REDIS_PREFIX' => $identity->redisPrefix(),
            'HORIZON_PREFIX' => $identity->horizonPrefix(),
        ];
    }

    foreach ($pairs as $key => $value) {
        // Перезаписываем все три источника, которые читает Laravel env():
        // $_SERVER имеет приоритет над $_ENV, putenv() закрывает getenv().
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv("{$key}={$value}");
    }
};

$isolate();

require dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/Support/Tia/NativeStreamShims.php';

if ($parallelToken === 'serial' || str_starts_with($parallelToken, 'runtime-')) {
    register_shutdown_function(static function () use ($parallelToken): void {
        TestFilesystemIsolation::cleanup(process: $parallelToken);
    });
}
