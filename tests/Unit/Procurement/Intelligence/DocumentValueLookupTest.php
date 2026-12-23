<?php

declare(strict_types=1);

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentValueLookup;

test('поиск ограничивает число адресов и исключает закрытые данные и неуверенный OCR', function (): void {
    $make = static fn (int $count, PiiState $pii = PiiState::Clean, int $quality = DocumentIrEnvelope::OCR_NATIVE) => new DocumentIrEnvelope(
        DocumentIrEnvelope::SCHEMA, ['extra' => 'Закрыто'], [],
        [['kind' => 'flow', 'page' => 3, 'blocks' => array_fill(0, $count, ['text' => 'Высота 3 м'])]],
        DocumentIrEnvelope::KIND_FLOW, $quality, $pii, 1, str_repeat('a', 64)
    );
    $hits = DocumentValueLookup::locate($make(41), 'высота');
    expect($hits['truncated'])->toBeTrue()
        ->and($hits['addresses'])->toHaveCount(40)
        ->and($hits['addresses'][39])->toBe('page:3/block:40')
        ->and(DocumentValueLookup::locate($make(40), 'ВЫСОТА')['truncated'])->toBeFalse()
        ->and(DocumentValueLookup::locate($make(1), 'Закрыто')['addresses'])->toBe([]);
    foreach ([$make(1, PiiState::Redacted), $make(1, quality: DocumentIrEnvelope::OCR_LOW)] as $ir) {
        expect(fn () => DocumentValueLookup::locate($ir, 'высота'))->toThrow(InvalidArgumentException::class);
    }
    foreach ([' ', "а\nб", str_repeat('a', 513), "\xff"] as $query) {
        expect(DocumentValueLookup::valid($query))->toBeFalse();
    }
});
