<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Extraction\Tracks;

use App\Services\Procurement\Extraction\Legacy\AuthorizedRepairMerger;

test('исправление одноимённого раздела не меняет соседний раздел, итоги и другую смету', function (): void {
    $rows = [
        ['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Монтаж'],
        ['row_index' => 2, 'row_type' => 'item', 'name' => 'Насос'],
        ['row_index' => 3, 'row_type' => 'section_header', 'name' => 'Монтаж'],
        ['row_index' => 4, 'row_type' => 'item', 'name' => 'Труба'],
    ];
    $base = ['estimates' => [
        ['ordinal' => 1, 'rows' => $rows, 'totals' => [['value' => '42']]],
        ['ordinal' => 2, 'rows' => $rows],
    ]];
    $rows[1]['name'] = 'Лишняя правка';
    $rows[3]['name'] = 'Кран';
    $repair = ['estimates' => [
        ['ordinal' => 1, 'rows' => $rows, 'totals' => [['value' => '999']]],
        ['ordinal' => 2, 'rows' => $rows],
    ]];
    $targets = [['estimate_ordinal' => 1, 'section_identity' => 'estimate:1:section:3:МОНТАЖ', 'anomalous_row_indexes' => [4]]];
    $expected = $base;
    $expected['estimates'][0]['rows'][3]['name'] = 'Кран';
    $merger = new AuthorizedRepairMerger;
    expect($merger->merge($base, $repair, ['targets' => $targets]))->toBe($expected)
        ->and($merger->merge($base, $repair, []))->toBe($base);
});
