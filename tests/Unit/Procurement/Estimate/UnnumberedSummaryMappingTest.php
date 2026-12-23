<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;

test('в сводной таблице по адресам ненумерованные работы с одинаковыми названиями остаются отдельными позициями', function (): void {
    // Синтетический вариант структуры 8489. В первой графе нет номеров позиций.
    $grid = implode("\n", [
        '## SHEET: Сводка',
        "1\tСводный сметный расчёт",
        "2\tАдрес объекта\tВид работ\tНатуральный показатель\tЕд. изм.\tСтоимость",
        "3\tМакет А\tРазметка\t2,5\tм\t25",
        "4\tМакет Б\tРазметка\t3\tм\t30",
        "5\tМакет Б\tОкраска\t4\tм²\t80",
        "6\tМакет В\tРазметка\t5\tм\t50",
        "7\tМакет В\tОкраска\t3\tм²\t60",
    ]);
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'Сводка',
            is_estimate_sheet: true,
            estimate_type: EstimateType::SummaryEstimate,
            form_variant: null,
            calc_method: null,
            unit_scale_rub: 1,
            header_row_start: 1,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: 6,
            totals_row_start: null,
            columns: ColumnMapperColumns::fromPartial([
                'name' => 1, 'quantity' => 2, 'unit' => 3, 'total_price_curr' => 4,
            ]),
            passport_cells: [],
        ),
    ]);

    $items = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid, $map)['items'];
    expect(array_column($items, 'row'))->toBe([3, 4, 5, 6, 7])
        ->and(array_column($items, 'num'))->toBe(array_fill(0, 5, ''))
        ->and(array_column($items, 'resources'))->toBe(array_fill(0, 5, []))
        ->and(array_column($items, 'name'))->toBe(['Разметка', 'Разметка', 'Окраска', 'Разметка', 'Окраска'])
        ->and(array_column($items, 'quantity'))->toBe(['2.5', '3', '4', '5', '3'])
        ->and(array_column($items, 'unit'))->toBe(['м', 'м', 'м²', 'м', 'м²'])
        ->and(array_column($items, 'amount'))->toBe(['25', '30', '80', '50', '60']);
});
