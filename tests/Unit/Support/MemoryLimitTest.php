<?php

declare(strict_types=1);

use App\Support\Runtime\MemoryLimit;

test('MemoryLimit поднимает лимит, не опускает его ниже текущего и возвращает прежний', function (): void {
    $original = (string) ini_get('memory_limit');

    try {
        ini_set('memory_limit', '2G');
        expect(MemoryLimit::raiseTo('512M'))->toBeNull()
            ->and(ini_get('memory_limit'))->toBe('2G');

        $previous = MemoryLimit::raiseTo('3G');
        expect($previous)->toBe('2G')
            ->and(ini_get('memory_limit'))->toBe('3G');

        MemoryLimit::restore($previous);
        expect(ini_get('memory_limit'))->toBe('2G');

        ini_set('memory_limit', '-1');
        expect(MemoryLimit::raiseTo('3G'))->toBeNull()
            ->and(ini_get('memory_limit'))->toBe('-1');
    } finally {
        ini_set('memory_limit', $original);
    }
});
