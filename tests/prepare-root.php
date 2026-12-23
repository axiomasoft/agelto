<?php

declare(strict_types=1);
use Tests\Support\TestFilesystemIsolation;
use Tests\Support\TestIdentity;

require_once __DIR__.'/Support/TestFilesystemIsolation.php';
require_once __DIR__.'/Support/TestIdentity.php';

// Pest lists a whole shard before PHPUnit starts. Its output can spill to a temporary
// file, caching PHP's temp directory before the PHPUnit bootstrap runs.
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

putenv("TMPDIR={$testingRoot}/tmp");

return $testingRoot;
