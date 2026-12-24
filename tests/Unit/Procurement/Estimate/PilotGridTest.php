<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;

test('пустой бланк акта с нумерацией граф и подписью итога не содержит работ', function (): void {
    // Пилот 12024. Номера граф в A29, B29, E29, F29, U29. Пять строк для заполнения.
    $grid = implode("\n", [
        '## SHEET: Бланк',
        "28\t№\tРабота\t\t\tЕд. изм.\tКоличество".str_repeat("\t", 15).'Стоимость',
        "29\t1\t2\t\t\t3\t4".str_repeat("\t", 15).'5',
        ...array_map(static fn (int $line) => $line.str_repeat("\t", 21), range(30, 34)),
        "35\t\tИтого",
    ]);
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'Бланк', is_estimate_sheet: true, estimate_type: EstimateType::Act,
            form_variant: null, calc_method: null, unit_scale_rub: 1,
            header_row_start: 27, header_row_end: 28, data_row_start: 29, data_row_end: 33,
            totals_row_start: 34, columns: ColumnMapperColumns::fromPartial([
                'source_position_number' => 0, 'name' => 1, 'unit' => 4, 'quantity' => 5, 'total_price_curr' => 20,
            ]), passport_cells: [],
        ),
    ]);
    $parser = new DeterministicSpreadsheetEstimateParser;
    expect($parser->parseTextGrid($grid, $map)['items'])->toBe([]);
    $filled = str_replace("31\t", "31\t1\tПокраска\t\t\tм²\t2".str_repeat("\t", 15).'200', $grid);
    $items = $parser->parseTextGrid($filled, $map)['items'];
    expect(array_column($items, 'row'))->toBe([31])
        ->and($items[0]['amount'])->toBe('200');
});

test('пять работ с повтором каждой суммы и шестью подытогами учитываются один раз', function (): void {
    // Пилот 28232. Вариант со своими названиями и ценами. Координаты исходной таблицы.
    $lines = ['## SHEET: Расчёт', "34\t\t\tСтоимость, тыс. руб.\t1,50", "45\t№\tКод\tРабота"];
    foreach ([46, 49, 52, 55, 58] as $i => $line) {
        $n = $i + 1;
        $cells = array_fill(0, 239, '');
        $cells[0] = (string) $n;
        $cells[1] = "ФЕР01-01-00{$n}";
        $cells[2] = $cells[233] = $cells[238] = "Монтаж узла {$n}";
        $cells[3] = 'шт';
        $cells[10] = (string) $n;
        $cells[13] = '100';
        $cells[15] = (string) ($n * 100);
        $lines[] = $line."\t".implode("\t", $cells);
        $lines[] = ($line + 1)."\t\t\tВсего по позиции".str_repeat("\t", 13).$cells[15];
    }
    foreach ([61, 64, 66, 67, 69, 70] as $line) {
        $lines[] = $line."\t\t\tИтого по разделу".str_repeat("\t", 13).'1500';
    }
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'Расчёт', is_estimate_sheet: true, estimate_type: EstimateType::LocalEstimate,
            form_variant: null, calc_method: null, unit_scale_rub: 1,
            header_row_start: 44, header_row_end: 44, data_row_start: 45, data_row_end: 59,
            totals_row_start: 60, columns: ColumnMapperColumns::fromPartial([
                'source_position_number' => 0, 'code' => 1, 'name' => 2, 'unit' => 3, 'quantity' => 10,
                'unit_price_curr' => 13, 'total_price_curr' => 15,
            ]), passport_cells: [],
        ),
    ]);
    $items = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid(implode("\n", $lines), $map)['items'];
    expect(array_column($items, 'row'))->toBe([46, 49, 52, 55, 58])
        ->and(array_column($items, 'amount'))->toBe(['100', '200', '300', '400', '500'])
        ->and(array_column($items, 'resources'))->toBe(array_fill(0, 5, []));
});
