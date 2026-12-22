<?php

declare(strict_types=1);

namespace Tests\Support\Tia;

use Closure;
use Pest\Plugins\Tia\ReadCapture;
use Pest\Plugins\Tia\Recorder;
use ReflectionProperty;

/**
 * Pest TIA при записи графа подменяет обёртку file:// пользовательской (ReadCapture), чтобы собирать чтения
 * файлов. Потоки такой обёртки не имеют настоящего файлового дескриптора: PHP не умеет fsync() по ним и не
 * передаёт их в proc_open() как 'file'-дескрипторы. Чтобы не терять чтения фикстур во всём тесте, нативные
 * дескрипторы включаются только на время конкретной операции (через `withNativeHandles()`).
 */
final class NativeFileHandles
{
    private static int $depth = 0;

    private static ?Recorder $suspendedRecorder = null;

    private static ?ReflectionProperty $activeRecorderProperty = null;

    public static function restore(): void
    {
        if (class_exists(ReadCapture::class)) {
            ReadCapture::stop();
        }
    }

    public static function isReadCaptureActive(): bool
    {
        return self::activeRecorder() instanceof Recorder;
    }

    /**
     * Выполняет операцию с нативными файловыми дескрипторами, сохраняя и гарантированно
     * восстанавливая активный `ReadCapture` даже при исключениях и вложенных вызовах.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function withNativeHandles(Closure $callback): mixed
    {
        if (! class_exists(ReadCapture::class)) {
            return $callback();
        }

        if (self::$depth === 0) {
            $recorder = self::activeRecorder();
            self::$suspendedRecorder = $recorder;
            if ($recorder instanceof Recorder) {
                ReadCapture::stop();
            }
        }

        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
            if (self::$depth === 0) {
                $recorder = self::$suspendedRecorder;
                self::$suspendedRecorder = null;
                if ($recorder instanceof Recorder) {
                    ReadCapture::start($recorder);
                }
            }
        }
    }

    private static function activeRecorder(): ?Recorder
    {
        if (! class_exists(ReadCapture::class)) {
            return null;
        }

        if (! self::$activeRecorderProperty instanceof ReflectionProperty) {
            if (! property_exists(ReadCapture::class, 'activeRecorder')) {
                throw new \LogicException('Pest ReadCapture API changed. Review the native stream shims.');
            }
            self::$activeRecorderProperty = new ReflectionProperty(ReadCapture::class, 'activeRecorder');
        }

        $value = self::$activeRecorderProperty->getValue();

        return $value instanceof Recorder ? $value : null;
    }
}
