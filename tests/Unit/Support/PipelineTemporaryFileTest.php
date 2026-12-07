<?php

declare(strict_types=1);

use App\Support\Files\PipelineTemporaryFile;

test('temporary file создаётся сразу с нужным расширением без base-file утечки', function (): void {
    $before = glob(sys_get_temp_dir().'/agelto-pipeline/f10_*') ?: [];
    $path = PipelineTemporaryFile::create(prefix: 'f10_', extension: 'pdf');

    try {
        expect($path)->toEndWith('.pdf')
            ->and(is_file($path))->toBeTrue();

        $after = glob(sys_get_temp_dir().'/agelto-pipeline/f10_*') ?: [];
        expect(array_values(array_diff($after, $before)))->toBe([$path]);
    } finally {
        @unlink($path);
    }
});

test('stale sweeper удаляет файлы и workspaces старше безопасного окна', function (): void {
    $old = PipelineTemporaryFile::create(prefix: 'f10_old_', extension: 'tmp');
    $fresh = PipelineTemporaryFile::create(prefix: 'f10_fresh_', extension: 'tmp');
    $oldWorkspace = PipelineTemporaryFile::createDirectory(prefix: 'f10_old_workspace_');
    $freshWorkspace = PipelineTemporaryFile::createDirectory(prefix: 'f10_fresh_workspace_');
    file_put_contents($oldWorkspace.'/orphan.bin', 'partial');
    touch($old, time() - 3600);
    touch($oldWorkspace, time() - 3600);

    try {
        expect(PipelineTemporaryFile::purgeOlderThan(seconds: 60))->toBeGreaterThanOrEqual(1)
            ->and(file_exists($old))->toBeFalse()
            ->and(file_exists($oldWorkspace))->toBeFalse()
            ->and(file_exists($fresh))->toBeTrue()
            ->and(file_exists($freshWorkspace))->toBeTrue();
    } finally {
        @unlink($old);
        @unlink($fresh);
        if (is_dir($oldWorkspace)) {
            PipelineTemporaryFile::deleteDirectory($oldWorkspace);
        }
        PipelineTemporaryFile::deleteDirectory($freshWorkspace);
    }
});

test('в testing-окружении PipelineTemporaryFile игнорирует внешний PIPELINE_TEMP_DIR и path traversal за пределы process temp root', function (): void {
    $previous = config('documents.temporary_directory');
    $sharedExternal = '/tmp/agelto-shared-external-'.bin2hex(random_bytes(6));
    mkdir($sharedExternal, 0700, true);
    $protectedFile = $sharedExternal.'/keep.txt';
    file_put_contents($protectedFile, 'must-survive');
    touch($protectedFile, time() - 7200);

    try {
        config(['documents.temporary_directory' => $sharedExternal]);
        $created = PipelineTemporaryFile::create(prefix: 'iso_', extension: 'tmp');

        expect(str_starts_with($created, rtrim(sys_get_temp_dir(), '/').'/'))->toBeTrue()
            ->and(str_starts_with($created, $sharedExternal.'/'))->toBeFalse();

        expect(PipelineTemporaryFile::purgeOlderThan(seconds: 60))->toBeGreaterThanOrEqual(0)
            ->and(is_file($protectedFile))->toBeTrue();

        @unlink($created);

        // Path traversal из testing temp root тоже должен отклоняться.
        config(['documents.temporary_directory' => sys_get_temp_dir().'/../../outside-escape']);
        $createdAfterTraversal = PipelineTemporaryFile::create(prefix: 'iso_trav_', extension: 'tmp');
        expect(str_starts_with($createdAfterTraversal, rtrim(sys_get_temp_dir(), '/').'/'))->toBeTrue();
        @unlink($createdAfterTraversal);
    } finally {
        config(['documents.temporary_directory' => $previous]);
        @unlink($protectedFile);
        @rmdir($sharedExternal);
    }
});
