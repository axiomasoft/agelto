<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Services\Procurement\Prepare\Tools\SpreadsheetSheetHeaderReader;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;

test('IsolatedPhpRunner::readJsonFile безопасно читает JSON, отвергает симлинки и превышение лимита', function (): void {
    $dir = sys_get_temp_dir().'/iso_runner_'.bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);

    try {
        $valid = $dir.'/ok.json';
        file_put_contents($valid, '{"ok":true,"count":3}');
        expect(IsolatedPhpRunner::readJsonFile($valid))->toBe(['ok' => true, 'count' => 3])
            ->and(IsolatedPhpRunner::readJsonFile($valid, maxBytes: 5))->toBeNull();

        $link = $dir.'/link.json';
        symlink($valid, $link);
        expect(IsolatedPhpRunner::readJsonFile($link))->toBeNull();

        $invalid = $dir.'/bad.json';
        file_put_contents($invalid, '{broken');
        expect(IsolatedPhpRunner::readJsonFile($invalid))->toBeNull();
    } finally {
        @unlink($dir.'/link.json');
        @unlink($dir.'/ok.json');
        @unlink($dir.'/bad.json');
        @rmdir($dir);
    }
});

test('SpreadsheetSheetHeaderReader и XlsxResourceGuard::resolveMaxDecodedBytes работают согласованно', function (): void {
    $guard = new XlsxResourceGuard;
    $reader = new SpreadsheetSheetHeaderReader($guard);

    expect($guard->resolveMaxDecodedBytes(4096))->toBe(4096)
        ->and($guard->resolveMaxDecodedBytes(0))->toBeGreaterThan(0);

    // Минимальный валидный BIFF12 поток: BrtBeginBook (0x0083) + BrtBundleSh (0x009C) "Смета 1" (visible) + "Черновик" (hidden)
    $buildBrtBundleSh = static function (int $state, string $name): string {
        $utf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8');
        $chars = intdiv(strlen($utf16), 2);
        $payload = pack('VVVV', $state, 1, 0xFFFFFFFF, $chars).$utf16;
        $len = strlen($payload);

        // 0x009C в variable-length BIFF12: low 7 bits = 0x1C | 0x80 = 0x9C, high = 0x01
        return "\x9C\x01".chr($len).$payload;
    };

    $binary = "\x83\x01\x00".$buildBrtBundleSh(0, 'Смета 1').$buildBrtBundleSh(1, 'Черновик');

    expect($reader->parseXlsbWorkbookSheets($binary))->toBe([
        ['name' => 'Смета 1', 'state' => 'visible'],
        ['name' => 'Черновик', 'state' => 'hidden'],
    ]);
});
