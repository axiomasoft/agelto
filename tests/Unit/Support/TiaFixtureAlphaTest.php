<?php

declare(strict_types=1);

test('читает только фикстуру alpha для проверки точного графа TIA', function (): void {
    $raw = file_get_contents(dirname(__DIR__, 3).'/tests/Fixtures/Tia/alpha.json');
    expect($raw)->toBeString();

    $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    expect($decoded['fixture'])->toBe('alpha')
        ->and($decoded['version'])->toBe(1);
});
