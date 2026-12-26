<?php

declare(strict_types=1);

use Pest\Plugins\Tia\ReadCapture;
use Pest\Plugins\Tia\Recorder;
use Tests\Support\Tia\NativeFileHandles;

test('withNativeHandles даёт нативные дескрипторы для fsync и proc_open и сохраняет ReadCapture до и после', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'native_handles_');
    $beforeFixture = dirname(__DIR__, 3).'/tests/Fixtures/Tia/alpha.json';
    $afterFixture = dirname(__DIR__, 3).'/tests/Fixtures/Tia/beta.json';
    assert(is_string($path));

    $wasActive = NativeFileHandles::isReadCaptureActive();
    $recorder = null;
    if (! $wasActive) {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();
        $ref = new ReflectionProperty(Recorder::class, 'currentTestFile');
        $ref->setValue($recorder, __FILE__);
        ReadCapture::start($recorder);
    }

    try {
        expect(NativeFileHandles::isReadCaptureActive())->toBeTrue();
        file_get_contents($beforeFixture);

        $exitCode = NativeFileHandles::withNativeHandles(static function () use ($path): int {
            $stream = fopen($path, 'wb');
            assert(is_resource($stream));
            fwrite($stream, 'durable');

            expect(stream_get_meta_data($stream)['wrapper_type'])->toBe('plainfile')
                ->and(fflush($stream) && fsync($stream))->toBeTrue();
            fclose($stream);

            $process = proc_open(
                [PHP_BINARY, '-r', 'exit(0);'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w']],
                $pipes,
            );

            return is_resource($process) ? proc_close($process) : -1;
        });

        expect($exitCode)->toBe(0)
            ->and(NativeFileHandles::isReadCaptureActive())->toBeTrue();

        file_get_contents($afterFixture);

        if ($recorder instanceof Recorder) {
            $linked = $recorder->perTestFiles()[__FILE__] ?? [];
            expect($linked)->toContain((string) realpath($beforeFixture), (string) realpath($afterFixture));
        }
    } finally {
        if ($recorder instanceof Recorder) {
            $recorder->reset();
        }
        @unlink($path);
    }
});

test('withNativeHandles восстанавливает ReadCapture при исключении и вложенных вызовах', function (): void {
    $wasActive = NativeFileHandles::isReadCaptureActive();
    $recorder = null;
    if (! $wasActive) {
        $recorder = new Recorder;
        $recorder->activateLinkTracking();
        ReadCapture::start($recorder);
    }

    try {
        expect(static function (): void {
            NativeFileHandles::withNativeHandles(static function (): void {
                expect(NativeFileHandles::isReadCaptureActive())->toBeFalse();
                NativeFileHandles::withNativeHandles(static function (): void {
                    expect(NativeFileHandles::isReadCaptureActive())->toBeFalse();

                    throw new RuntimeException('boom inside nested native call');
                });
            });
        })->toThrow(RuntimeException::class, 'boom inside nested native call');

        expect(NativeFileHandles::isReadCaptureActive())->toBeTrue();
    } finally {
        if ($recorder instanceof Recorder) {
            $recorder->reset();
        }
    }
});

test('восстановление нативных дескрипторов идемпотентно вне записи TIA', function (): void {
    $active = NativeFileHandles::isReadCaptureActive();
    NativeFileHandles::withNativeHandles(static function (): void {
        NativeFileHandles::restore();
        NativeFileHandles::restore();
        expect(stream_get_wrappers())->toContain('file');
    });
    expect(NativeFileHandles::isReadCaptureActive())->toBe($active);
});

test('обёртки потоков сохраняют параметры PHP и выходные каналы процесса', function (): void {
    $context = stream_context_create();
    $file = \ControLlm\Application\Execution\fopen(filename: __FILE__, mode: 'rb', use_include_path: true, context: $context);
    expect(is_resource($file))->toBeTrue();
    fclose($file);
    $pipes = false;
    $process = \App\Services\Health\proc_open(
        command: [PHP_BINARY, '-r', 'echo getcwd().getenv("CHECK_SHIM");'],
        descriptor_spec: [1 => ['pipe', 'w']],
        pipes: $pipes,
        cwd: dirname(__DIR__, 3).'/tests',
        env_vars: ['CHECK_SHIM' => 'ok', 'PHP_MEMORY_LIMIT' => '256M'],
        options: ['bypass_shell' => true],
    );
    expect(stream_get_contents($pipes[1]))->toBe(dirname(__DIR__, 3).'/tests'.'ok');
    fclose($pipes[1]);
    expect(proc_close($process))->toBe(0);
});
