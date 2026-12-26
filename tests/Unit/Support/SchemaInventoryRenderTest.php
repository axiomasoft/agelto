<?php

declare(strict_types=1);

use Tests\Support\ProcessCore\SchemaInventory;

test('сгенерированный блок process-schema.md не содержит ссылок на пункты плана и якоря спецификаций', function (): void {
    $inventory = json_decode(
        (string) file_get_contents(dirname(__DIR__, 3).'/tests/Support/ProcessCore/schema-inventory.json'),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    $rendered = SchemaInventory::render(inventory: $inventory);

    preg_match_all('/\bP\d+(?:\.\d+)+\b|PLAN\d+:|[a-z-]+#(?:s\d+|bp-[a-z-]+)/u', $rendered, $matches);

    expect($matches[0])->toBe([])
        ->and(file_get_contents(dirname(__DIR__, 3).'/docs/dev/process-schema.md'))->toContain($rendered);
});
