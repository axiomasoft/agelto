<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Services\Procurement\Extraction\Pipeline\ScanPageReorderer;

function makeAnchoredRow(int $rowIndex, int $pageIndex, ?string $posNumber, string $name): AnchoredEstimateRow
{
    return AnchoredEstimateRow::from([
        'estimate_ordinal' => 1,
        'page_index' => $pageIndex,
        'source_anchor' => "p{$pageIndex}:r{$rowIndex}",
        'row' => [
            'row_index' => $rowIndex,
            'row_type' => 'item',
            'name' => $name,
            'source_location' => "p{$pageIndex}",
            'source_position_number' => $posNumber,
        ],
    ]);
}

test('ScanPageReorderer::reorderAuto восстанавливает порядок перепутанных страниц скана и перенумеровывает row_index', function (): void {
    // Физически в скане сначала идёт страница с позициями 3–4 (page 0), потом 1–2 (page 1).
    $rows = [
        makeAnchoredRow(1, 0, '3', 'Позиция 3'),
        makeAnchoredRow(2, 0, '4', 'Позиция 4'),
        makeAnchoredRow(3, 1, '1', 'Позиция 1'),
        makeAnchoredRow(4, 1, '2', 'Позиция 2'),
    ];

    $result = (new ScanPageReorderer)->reorderAuto($rows);

    expect($result['reordered'])->toBeTrue()
        ->and($result['page_order'])->toBe([1, 0])
        ->and(array_map(static fn (AnchoredEstimateRow $r): string => $r->row->name, $result['rows']))
        ->toBe(['Позиция 1', 'Позиция 2', 'Позиция 3', 'Позиция 4'])
        ->and(array_map(static fn (AnchoredEstimateRow $r): int => $r->row->row_index, $result['rows']))
        ->toBe([1, 2, 3, 4]);
});

test('ScanPageReorderer::reorderAuto не трогает страницы при пересекающихся или отсутствующих номерах позиций', function (): void {
    $rows = [
        makeAnchoredRow(1, 0, '1', 'Позиция 1'),
        makeAnchoredRow(2, 0, '5', 'Позиция 5'),
        makeAnchoredRow(3, 1, '3', 'Позиция 3'),
    ];

    $result = (new ScanPageReorderer)->reorderAuto($rows);

    expect($result['reordered'])->toBeFalse()
        ->and($result['page_order'])->toBe([0, 1]);
});

test('ScanPageReorderer::reorderByPageOrder применяет явный порядок страниц без новых вызовов ИИ', function (): void {
    $rows = [
        makeAnchoredRow(1, 0, null, 'Стр 0'),
        makeAnchoredRow(2, 1, null, 'Стр 1'),
        makeAnchoredRow(3, 2, null, 'Стр 2'),
    ];

    $reordered = (new ScanPageReorderer)->reorderByPageOrder($rows, [2, 0, 1]);

    expect(array_map(static fn (AnchoredEstimateRow $r): string => $r->row->name, $reordered))
        ->toBe(['Стр 2', 'Стр 0', 'Стр 1'])
        ->and(array_map(static fn (AnchoredEstimateRow $r): int => $r->row->row_index, $reordered))
        ->toBe([1, 2, 3]);
});
