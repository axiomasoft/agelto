<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\ParallelTesting;
use Symfony\Component\Process\Process;
use Tests\Support\TestFilesystemIsolation;

test('все app-owned диски переписаны в process-scoped local root', function () {
    $root = config('testing.filesystem_root');
    $disks = config('filesystems.disks');

    expect($root)
        ->toBeString()
        ->toStartWith(storage_path('framework/testing/'));

    foreach ($disks as $disk) {
        expect($disk['driver'])->toBe('local')
            ->and($disk['root'])->toStartWith($root.'/disks/');
    }
});

test('log, temp, auth и artifact roots принадлежат process-root', function () {
    $root = config('testing.process_root');

    foreach (['log_root', 'temp_root', 'auth_root', 'artifact_root'] as $name) {
        expect(config("testing.{$name}"))->toStartWith($root.'/');
    }

    expect(sys_get_temp_dir())->toBe(config('testing.temp_root'));

    Log::info('P11 process-scoped log contract');

    expect(file_get_contents(config('testing.log_root').'/laravel.log'))
        ->toContain('P11 process-scoped log contract');
});

test('teardown удаляет только named process-root', function () {
    $root = TestFilesystemIsolation::prepare(process: 'p11_owned_cleanup');
    file_put_contents($root.'/artifacts/marker.txt', 'owned');

    TestFilesystemIsolation::cleanup(process: 'p11_owned_cleanup');

    expect(is_dir($root))->toBeFalse();
});

test('runtime-процесс под parallel token берёт свой process-root, а не root родителя', function (): void {
    $token = ParallelTesting::token();
    if (! is_string($token)) {
        $this->markTestSkipped('Нужен parallel token: именно он делает root родителя и ребёнка разными.');
    }

    // The child inherits LARAVEL_PARALLEL_TESTING/TEST_TOKEN (they name its database) but must still
    // isolate its filesystem under its own runtime-<pid> root, the one tests/bootstrap.php selected.
    $child = new Process([PHP_BINARY, 'tests/Support/ProcessCore/artisan.php', '--version'], base_path());
    $child->setTimeout(60)->run();

    $output = $child->getOutput().$child->getErrorOutput();
    expect($output)->not->toContain('ИЗОЛЯЦИЯ ТЕСТОВ НАРУШЕНА')
        ->and($child->getExitCode())->toBe(0, $output)
        ->and($output)->toContain('Laravel Framework');
});
