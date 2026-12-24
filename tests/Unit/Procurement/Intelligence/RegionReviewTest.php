<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\Vision\RegionReview;

function visionRegionFixture(int $rows = 1, string $prefix = '', int $width = 230): DocumentIrEnvelope
{
    $body = $prefix;
    $words = [];
    for ($i = 0; $i < $rows; $i++) {
        $row = '1 | Плитка | 1 250,00';
        $y = 10 + $i * 20;
        $words[] = [strlen($body), 1, 10, $y, 20, $y + 12];
        $words[] = [strlen($body) + strlen($row) - 8, 8, 100, $y, $width, $y + 12];
        $body .= $row."\n";
    }

    return (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\n".$body, 'pdf', meta: [
        'page_geometry' => [['page' => 1, 'width' => 2000, 'height' => 900, 'rotation' => 90, 'source' => 'ocr', 'words' => $words, 'unmapped' => 0]],
    ]);
}

test('планирует ограниченные адресные задания и не включает содержимое документа', function (): void {
    $ir = visionRegionFixture(20);
    $sha = hash('sha256', 'source');
    $batch = RegionReview::pending($ir, 3, $sha);
    expect($batch)->toHaveCount(16);
    $first = $batch[0];
    $keys = array_column($batch, 'key');
    expect($first->request())->toMatchArray(['status' => 'pending', 'part' => 0, 'block' => 0, 'rotation' => 90, 'bbox' => [10, 10, 230, 22]])
        ->and(json_encode($first->request(), JSON_UNESCAPED_UNICODE))->not->toContain('Плитка')
        ->and(RegionReview::pending($ir, 3, $sha)[0]->key)->toBe($first->key)
        ->and(RegionReview::pending($ir, 4, $sha)[0]->key)->not->toBe($first->key)
        ->and(RegionReview::pending($ir, 3, $sha, $keys))->toHaveCount(4)
        ->and(RegionReview::pending(visionRegionFixture(1, "alice@example.org\n"), 3, $sha))->toBe([])
        ->and(RegionReview::pending(visionRegionFixture(width: 2000), 3, $sha))->toBe([]);
});

test('проверяет офлайн ответ по схеме, привязке, координатам, ПДн и написанию числа', function (): void {
    $ir = visionRegionFixture();
    $task = RegionReview::pending($ir, 3, hash('sha256', 'source'))[0];
    $cell = ['column' => 1, 'bbox' => [10, 10, 230, 22], 'raw' => '1 250,00', 'decimal' => '1250.00'];
    $response = ['key' => $task->key, 'cells' => [$cell]];
    $unknown = array_replace($cell, ['raw' => null, 'decimal' => null]);
    expect($task->validate(json_encode($response)))->toBe([$cell])
        ->and($task->validate(json_encode(['key' => $task->key, 'cells' => [$unknown]])))->toBe([$unknown]);
    foreach ([
        $response + ['publish' => true],
        ['key' => str_repeat('a', 64), 'cells' => [$cell]],
        ['key' => $task->key, 'cells' => [$cell, $cell]],
        ['key' => $task->key, 'cells' => [$cell, array_replace($cell, ['column' => 2])]],
        ...array_map(static fn (array $override): array => ['key' => $task->key, 'cells' => [array_replace($cell, $override)]], [
            ['raw' => 'alice@example.org', 'decimal' => null], ['raw' => '1 250,01'], ['decimal' => 1250], ['bbox' => [0, 10, 230, 22]],
            ['bbox' => [10, 10, 15, 24]], ['column' => 0], ['decimal' => null], ['raw' => null], ['url' => 'file:///tmp/original'],
        ]),
    ] as $invalid) {
        expect(fn () => $task->validate(json_encode($invalid)))->toThrow(UnexpectedValueException::class);
    }
    expect(fn () => $task->validate(str_repeat(' ', 16385)))->toThrow(UnexpectedValueException::class);
    expect($ir->meta['gaps'])->toBe(['unlinked_row:0:0']);
});
