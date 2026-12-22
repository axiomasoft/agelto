<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Services\Procurement\Prepare\Tools\SubprocessCoverageBridge;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\File;

test('SubprocessCoverageBridge выключен без явных переменных окружения', function (): void {
    putenv('AGELTO_SUBPROCESS_COVERAGE_DIR');
    putenv('AGELTO_SUBPROCESS_COVERAGE_RUN_ID');

    expect(SubprocessCoverageBridge::prepare(sys_get_temp_dir(), 'exit(0);'))->toBeNull();
});

test('IsolatedPhpRunner собирает покрытие дочерних процессов в отдельные файлы и не затирает параллельные записи', function (): void {
    if (! extension_loaded('pcov')) {
        $this->markTestSkipped('PCOV extension is required to verify subprocess coverage capture.');
    }

    $dir = storage_path('app/testing/subproc-cov-test-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($dir);
    $runId = 'unit-'.bin2hex(random_bytes(4));
    $sha = str_repeat('a', 40);

    putenv("AGELTO_SUBPROCESS_COVERAGE_DIR={$dir}");
    putenv("AGELTO_SUBPROCESS_COVERAGE_RUN_ID={$runId}");
    putenv('AGELTO_SUBPROCESS_COVERAGE_SHARD=coverage-1');
    putenv("AGELTO_SUBPROCESS_COVERAGE_SHA={$sha}");

    try {
        $runner = new IsolatedPhpRunner;
        $workspace1 = $dir.'/ws1';
        $workspace2 = $dir.'/ws2';
        File::ensureDirectoryExists($workspace1);
        File::ensureDirectoryExists($workspace2);

        $runner->run(
            script: 'require $argv[1]; new \\App\\Services\\Procurement\\Prepare\\Archive\\ZipArchiveAdapter();',
            arguments: [],
            directory: $workspace1,
            deadline: Monotonic::seconds() + 15.0,
        );
        $runner->run(
            script: 'require $argv[1]; new \\App\\Services\\Procurement\\Prepare\\Archive\\ZipArchiveAdapter();',
            arguments: [],
            directory: $workspace2,
            deadline: Monotonic::seconds() + 15.0,
        );

        $files = glob($dir.'/*.json') ?: [];
        expect($files)->toHaveCount(2);

        $target = realpath(base_path('app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php'));
        expect($target)->toBeString();
        foreach ($files as $file) {
            $payload = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            expect($payload['format'])->toBe(SubprocessCoverageBridge::FORMAT)
                ->and($payload['run_id'])->toBe($runId)
                ->and($payload['shard'])->toBe('coverage-1')
                ->and($payload['sha'])->toBe($sha)
                ->and($payload['files'])->toHaveKey($target);
        }

        // Битые, несовпадающие или чужие файлы не переносятся.
        $badWorkspace = $dir.'/ws-bad';
        File::ensureDirectoryExists($badWorkspace);
        $ctx = SubprocessCoverageBridge::prepare($badWorkspace, 'exit(0);');
        assert($ctx !== null);
        file_put_contents($ctx['workspace_file'], json_encode([
            'format' => SubprocessCoverageBridge::FORMAT,
            'run_id' => 'foreign-run',
            'shard' => 'coverage-1',
            'sha' => $sha,
            'pid' => 1,
            'files' => [],
        ], JSON_THROW_ON_ERROR));
        SubprocessCoverageBridge::collect($ctx);
        expect(glob($dir.'/*.json') ?: [])->toHaveCount(2);
        expect(is_file($ctx['workspace_file']))->toBeFalse();
    } finally {
        putenv('AGELTO_SUBPROCESS_COVERAGE_DIR');
        putenv('AGELTO_SUBPROCESS_COVERAGE_RUN_ID');
        putenv('AGELTO_SUBPROCESS_COVERAGE_SHARD');
        putenv('AGELTO_SUBPROCESS_COVERAGE_SHA');
        File::deleteDirectory($dir);
    }
});
