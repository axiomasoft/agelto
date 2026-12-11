<?php

declare(strict_types=1);

use Tests\Support\Tia\NativeFileHandles;

test('тест получает нативные файловые дескрипторы даже при записи TIA графа', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'native_handles_');
    assert(is_string($path));

    try {
        $stream = fopen($path, 'wb');
        assert(is_resource($stream));
        fwrite($stream, 'durable');

        expect(stream_get_meta_data($stream)['wrapper_type'])->toBe('plainfile')
            ->and(fflush($stream) && fsync($stream))->toBeTrue();
        fclose($stream);

        $process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w']], $pipes);
        expect(is_resource($process) ? proc_close($process) : null)->toBe(0);
    } finally {
        @unlink($path);
    }
});

test('восстановление нативных дескрипторов идемпотентно вне записи TIA', function (): void {
    NativeFileHandles::restore();
    NativeFileHandles::restore();

    expect(stream_get_wrappers())->toContain('file');
});
