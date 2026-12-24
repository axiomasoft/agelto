<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\IrFrames;
use App\Services\Procurement\Intelligence\Storage\PayloadIntegrityException;

test('старые и групповые кадры читаются полностью и по адресу с проверкой повреждения', function (bool $grouped): void {
    $text = '';
    foreach (range(1, 11) as $i) {
        $text .= "[page:$i]\nСтрока $i | Проверка | 12,50\n";
    }
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'pdf');
    $blob = IrFrames::pack($ir, gzencode(...), $grouped);
    $read = static function (?int $index = null) use (&$blob): ?string {
        return IrFrames::read(static fn (int $at, int $size): string => substr($blob, $at, $size), gzdecode(...), strlen($blob), $index);
    };
    expect(substr($blob, 0, 4))->toBe($grouped ? 'IRF2' : 'IRF1')
        ->and($read())->toBe($ir->toCanonicalJson())
        ->and($read(11))->toBeNull();
    foreach ($ir->parts as $index => $part) {
        expect(json_decode($read($index), true))->toBe($part);
    }
    $blob[3] = $grouped ? '1' : '2';
    expect(fn () => $read(0))->toThrow(PayloadIntegrityException::class)
        ->and(fn () => $read())->toThrow(PayloadIntegrityException::class);
    $blob[3] = $grouped ? '2' : '1';
    $blob[-1] = chr(ord($blob[-1]) ^ 1);
    expect(json_decode($read(0), true))->toBe($ir->parts[0])
        ->and(fn () => $read(10))->toThrow(PayloadIntegrityException::class)
        ->and(fn () => $read())->toThrow(PayloadIntegrityException::class);
    $blob = substr($blob, 0, 7);
    expect(fn () => $read(0))->toThrow(PayloadIntegrityException::class);
})->with([false, true]);
