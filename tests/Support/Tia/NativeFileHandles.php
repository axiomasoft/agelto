<?php

declare(strict_types=1);

namespace Tests\Support\Tia;

use Pest\Plugins\Tia\ReadCapture;

/**
 * Pest TIA при записи графа подменяет обёртку file:// пользовательской (ReadCapture), чтобы собирать чтения
 * файлов. Потоки такой обёртки не имеют настоящего файлового дескриптора: PHP не умеет fsync() по ним и не
 * передаёт их в proc_open() как 'file'-дескрипторы. Долговечная запись ReceiptStore и изолированные
 * readiness-процессы без этого падают только в TIA baseline. Продакшен-код не подстраивается под инструмент
 * записи, поэтому тесты работают с нативными дескрипторами, а граф строится по покрытию и watch-паттернам.
 */
final class NativeFileHandles
{
    public static function restore(): void
    {
        if (class_exists(ReadCapture::class)) {
            ReadCapture::stop();
        }
    }
}
