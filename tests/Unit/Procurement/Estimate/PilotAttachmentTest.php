<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;

test('дробный номер после прямых затрат и после закрытия позиции имеет разных владельцев', function (): void {
    // Структура вложений 41666 и 46333, вымышленные значения и названия.
    // Печатные графы 4–12 занимают H:P. В P8 есть стоимость P5, в P10 её нет.
    $rows = [
        ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего', 'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен'],
        range(1, 12),
        [4, 'ГЭСН01', 'Сборка стенда', 'шт', 1, 1, 1],
        ['', '', 'Итого прямые затраты', '', '', '', '', '', '', '', '', 100],
        ['4.1', 'ФСБЦ-01', 'Крепления', 'шт', 3, '', 3, '', '', 10, '', 30],
        ['', 'НР', 'Накладные расходы', '', '', '', '', '', '', '', '', 12],
        ['', 'СП', 'Сметная прибыль', '', '', '', '', '', '', '', '', 8],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', '', 150],
        ['4.2', 'ФСБЦ-02', 'Защитный экран', 'шт', 2, '', 2, '', '', 15, '', 30],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', '', 30],
    ];
    $grid = ['## SHEET: РИМ'];
    foreach ($rows as $index => $row) {
        array_splice($row, 3, 0, ['', '', '', '']);
        $grid[] = ($index + 1)."\t".implode("\t", $row);
    }
    $parser = new DeterministicSpreadsheetEstimateParser;
    $parsed = $parser->parseTextGrid(implode("\n", $grid));
    $items = $parsed['items'];
    expect(array_column($items, 'num'))->toBe(['4', '4.2'])
        ->and(array_column($items[0]['resources'], 'row'))->toBe([5])
        ->and($items[0]['resources'][0])->toMatchArray(['name' => 'Крепления', 'quantity' => '3', 'price_curr' => '10', 'amount' => '30'])
        ->and($items[0])->toMatchArray(['direct_costs_curr' => '100', 'nr_amount' => '12', 'sp_amount' => '8', 'total_anchor' => 'sheet:1:row:8'])
        ->and($items[1])->toMatchArray(['row' => 9, 'name' => 'Защитный экран', 'resources' => [], 'amount' => '30', 'total_anchor' => 'sheet:1:row:10']);

    $work = $items[0];
    $cost = bcadd($work['direct_costs_curr'], $work['resources'][0]['amount'], 2);
    $charges = bcadd($work['nr_amount'], $work['sp_amount'], 2);
    expect(bcadd($cost, $charges, 2))->toBe('150.00')
        ->and($work['amount'])->toBe('150')
        ->and($parsed['anomalous_ranges'])->toBe([]);

    // Пропуск материала и двойной учёт одинаково неверны.
    foreach (['120', '180'] as $wrong) {
        $invalid = $parser->parseTextGrid(str_replace("\t150", "\t".$wrong, implode("\n", $grid)));
        expect($invalid['anomalous_ranges'])->toBe([3]);
    }
    // Ресурс до строки прямых затрат уже учтён в её сумме.
    [$grid[4], $grid[5]] = ['4'.substr($grid[5], 1), '5'.substr($grid[4], 1)];
    $included = $parser->parseTextGrid(str_replace("\t150", "\t120", implode("\n", $grid)));
    expect($included['anomalous_ranges'])->toBe([]);
});
