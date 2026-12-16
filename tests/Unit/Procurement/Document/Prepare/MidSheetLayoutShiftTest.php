<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;

/**
 * @param  list<list<string>>  $rows
 */
function buildLayoutShiftTextGrid(array $rows, string $sheetName = 'ЛСР'): string
{
    $lines = ["## SHEET: {$sheetName}"];
    foreach ($rows as $idx => $cells) {
        $excelRow = $idx + 1;
        $lines[] = "[sheet:1:row:{$excelRow}]";
        $lines[] = $excelRow."\t".implode("\t", $cells);
    }

    return implode("\n", $lines);
}

function buildBim12ColumnMap(
    string $sheetName = 'ЛСР',
    int $headerRowStart = 0,
    int $headerRowEnd = 1,
    int $dataRowStart = 2,
    ?int $totalsRowStart = null,
): ColumnMapperOutput {
    return new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: $sheetName,
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: $headerRowStart,
            header_row_end: $headerRowEnd,
            data_row_start: $dataRowStart,
            data_row_end: $totalsRowStart !== null ? $totalsRowStart - 1 : null,
            totals_row_start: $totalsRowStart,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [],
        ),
    ]);
}

test('идентичный повтор шапки и строки нумерации на разрыве страницы не считается смещением раскладки', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,
        $numbering,
        ['1', 'ФЕР01-01-001', 'Разработка грунта', '100 м3', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        // Harmless page-break repeat at exact same column positions
        $header,
        $numbering,
        ['2', 'ФЕР01-02-001', 'Уплотнение грунта', '100 м3', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
    ];

    $grid = buildLayoutShiftTextGrid($rows);
    $parser = new DeterministicSpreadsheetEstimateParser;

    $standalone = $parser->parseTextGrid($grid);
    expect($standalone['sheets'][0]['layout_shift_detected'])->toBeFalse()
        ->and($standalone['sheets'][0]['layout_shift_rows'])->toBe([])
        ->and($standalone['items'])->toHaveCount(2);

    $guided = $parser->parseTextGrid($grid, buildBim12ColumnMap());
    expect($guided['sheets'][0]['layout_shift_detected'])->toBeFalse()
        ->and($guided['sheets'][0]['layout_shift_rows'])->toBe([])
        ->and($guided['items'])->toHaveCount(2);
});

test('фиксирует горизонтально смещённый повтор шапки в середине листа (Signal B)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,
        $numbering,
    ];
    for ($i = 1; $i <= 58; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }

    // Excel row 61: same header shifted right by +1 column
    $rows[] = ['', ...$header];
    $rows[] = ['', '59', 'ФЕР01-59', 'Смещённая работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    $rows[] = ['', '60', 'ФЕР01-60', 'Смещённая работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];

    $grid = buildLayoutShiftTextGrid($rows);
    $parser = new DeterministicSpreadsheetEstimateParser;

    foreach ([$parser->parseTextGrid($grid), $parser->parseTextGrid($grid, buildBim12ColumnMap())] as $result) {
        $sheet = $result['sheets'][0];
        $shiftDiagnostics = array_values(array_filter(
            $sheet['row_diagnostics'],
            static fn (array $diag): bool => ($diag['reason'] ?? null) === 'mid_sheet_layout_shift',
        ));

        expect($sheet['layout_shift_detected'])->toBeTrue()
            ->and($sheet['layout_shift_rows'])->toBe([61])
            ->and($shiftDiagnostics)->toHaveCount(1)
            ->and($shiftDiagnostics[0])->toMatchArray([
                'sheet' => 'ЛСР',
                'excel_row' => 61,
                'source_location' => 'sheet:1:row:61',
                'reason' => 'mid_sheet_layout_shift',
                'kind' => 'shifted_repeated_header',
            ]);
    }
});

test('фиксирует смещённую строку нумерации или смену ширины сетки в середине листа (Signal A)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering12 = array_map('strval', range(1, 12));
    $numbering10 = array_map('strval', range(1, 10));

    // Case 1: 1..12 shifted right by +1 col mid-sheet
    $shiftedGrid = buildLayoutShiftTextGrid([
        $header,
        $numbering12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        ['', ...$numbering12],
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);

    $parser = new DeterministicSpreadsheetEstimateParser;
    $shiftedResult = $parser->parseTextGrid($shiftedGrid, buildBim12ColumnMap());
    expect($shiftedResult['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($shiftedResult['sheets'][0]['layout_shift_rows'])->toBe([4])
        ->and($shiftedResult['sheets'][0]['row_diagnostics'][0])->toMatchArray([
            'excel_row' => 4,
            'reason' => 'mid_sheet_layout_shift',
            'kind' => 'shifted_numbering_row',
        ]);

    // Case 2: changed grid width (1..10 in a 12-col sheet)
    $widthChangedGrid = buildLayoutShiftTextGrid([
        $header,
        $numbering12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        $numbering10,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);

    $widthResult = $parser->parseTextGrid($widthChangedGrid);
    expect($widthResult['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($widthResult['sheets'][0]['layout_shift_rows'])->toBe([4])
        ->and($widthResult['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('shifted_numbering_row');

    // Case 3: mapped sheet without initial numbering row; shifted numbering row still detected, aligned row ignored
    $noInitialAligned = buildLayoutShiftTextGrid([
        $header,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        $numbering12,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);
    $alignedMap = buildBim12ColumnMap(headerRowStart: 0, headerRowEnd: 0, dataRowStart: 1);
    expect($parser->parseTextGrid($noInitialAligned, $alignedMap)['sheets'][0]['layout_shift_detected'])->toBeFalse();

    $noInitialShifted = buildLayoutShiftTextGrid([
        $header,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        ['', ...$numbering12],
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);
    $noInitialShiftedResult = $parser->parseTextGrid($noInitialShifted, $alignedMap);
    expect($noInitialShiftedResult['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($noInitialShiftedResult['sheets'][0]['layout_shift_rows'])->toBe([3])
        ->and($noInitialShiftedResult['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('shifted_numbering_row');
});

test('фиксирует дивергентную шапку вторичной таблицы с переставленными колонками (Signal C)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,
        $numbering,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        // Divergent secondary table mid-sheet with swapped qty / total / unit_price columns
        ['№ п/п', 'Шифр', 'Наименование оборудования', 'Ед. изм.', 'Всего, руб', 'Количество', 'Цена за единицу'],
        ['1', 'ОБ-01', 'Насос центробежный', 'шт', '50 000,00', '2', '25 000,00'],
    ];

    $grid = buildLayoutShiftTextGrid($rows);
    $parser = new DeterministicSpreadsheetEstimateParser;

    foreach ([$parser->parseTextGrid($grid), $parser->parseTextGrid($grid, buildBim12ColumnMap())] as $result) {
        $sheet = $result['sheets'][0];
        $shiftDiagnostics = array_values(array_filter(
            $sheet['row_diagnostics'],
            static fn (array $diag): bool => ($diag['reason'] ?? null) === 'mid_sheet_layout_shift',
        ));

        expect($sheet['layout_shift_detected'])->toBeTrue()
            ->and($sheet['layout_shift_rows'])->toBe([4])
            ->and($shiftDiagnostics)->toHaveCount(1)
            ->and($shiftDiagnostics[0])->toMatchArray([
                'sheet' => 'ЛСР',
                'excel_row' => 4,
                'source_location' => 'sheet:1:row:4',
                'reason' => 'mid_sheet_layout_shift',
                'kind' => 'divergent_mid_sheet_header',
            ]);
    }
});

test('не даёт ложных срабатываний на обычных разделах, наименованиях позиций и ресурсах со словами-маркерами шапки', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,
        $numbering,
        ['Раздел 1', '', 'Наименование работ, количество и цена всего оборудования'],
        ['Подраздел 1.1', '', 'Уточнение: наименование, количество, ед. изм., цена за единицу, всего'],
        ['1', 'ФЕР01-01', 'Наименование: проверка количества и цены всего комплекса', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        ['', '', 'уточнить наименование, количество и стоимость единицы по спецификации'],
        ['', 'ТЦ_01', 'Наименование ресурса, цена за единицу и количество по прайсу', 'шт', '', '', '1', '50,00', '', '50,00', '2,00', '100,00'],
        ['2', 'ФЕР01-02', 'Цена за единицу и всего затрат по договору', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
        ['', '', 'Итого по разделу 1', '', '', '', '', '', '', '', '', '2 500,00'],
        ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '2 500,00'],
        ['', '', 'Всего по смете', '', '', '', '', '', '', '', '', '2 500,00'],
    ];

    $grid = buildLayoutShiftTextGrid($rows);
    $parser = new DeterministicSpreadsheetEstimateParser;

    foreach ([$parser->parseTextGrid($grid), $parser->parseTextGrid($grid, buildBim12ColumnMap(totalsRowStart: 9))] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
            ->and($result['items'])->toHaveCount(2);
    }
});

test('P1 #1: фиксирует переход БИМ -> РИМ и РИМ -> БИМ в середине листа по fine-grained ролям колонок', function (): void {
    $bimHeader = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'На ед. баз.', 'Коэффициенты', 'Всего в баз. ценах', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $rimHeader = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'На ед. баз.', 'Индекс ГОСР', 'На ед. в текущем ур. цен', 'Коэффициенты', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $bimToRimGrid = buildLayoutShiftTextGrid([
        $bimHeader,
        $numbering,
        ['1', 'ФЕР01-01-001', 'Разработка грунта', '100 м3', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        // Mid-sheet switch to canonical RIM 12-col header (cols 9/10/11 swap roles)
        $rimHeader,
        ['2', 'ГЭСН16-01-001', 'Прокладка трубопровода', 'м', '10', '1', '10', '100,00', '2,50', '250,00', '1,20', '3 000,00'],
    ]);

    $parser = new DeterministicSpreadsheetEstimateParser;
    foreach ([$parser->parseTextGrid($bimToRimGrid), $parser->parseTextGrid($bimToRimGrid, buildBim12ColumnMap())] as $result) {
        $sheet = $result['sheets'][0];
        expect($sheet['layout_shift_detected'])->toBeTrue()
            ->and($sheet['layout_shift_rows'])->toBe([4])
            ->and($sheet['row_diagnostics'][0])->toMatchArray([
                'excel_row' => 4,
                'reason' => 'mid_sheet_layout_shift',
                'kind' => 'divergent_mid_sheet_header',
            ]);
    }

    // Reverse: RIM -> BIM transition
    $rimToBimGrid = buildLayoutShiftTextGrid([
        $rimHeader,
        $numbering,
        ['1', 'ГЭСН16-01-001', 'Прокладка трубопровода', 'м', '10', '1', '10', '100,00', '2,50', '250,00', '1,20', '3 000,00'],
        $bimHeader,
        ['2', 'ФЕР01-01-001', 'Разработка грунта', '100 м3', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
    ]);
    $rimMap = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ЛСР',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Rim421_12Col,
            calc_method: CalcMethod::ResourceIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::forRim421_12Col(),
            passport_cells: [],
        ),
    ]);

    foreach ([$parser->parseTextGrid($rimToBimGrid), $parser->parseTextGrid($rimToBimGrid, $rimMap)] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([4])
            ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
    }
});

test('P1 #2: фиксирует расширение сетки 1..13 в 12-графке и смещение/расширение короткой нумерации 1..8 (КС-2)', function (): void {
    $header12 = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering12 = array_map('strval', range(1, 12));
    $numbering13 = array_map('strval', range(1, 13));
    $parser = new DeterministicSpreadsheetEstimateParser;

    // 1..13 expansion in a 12-col sheet (with initial 1..12 numbering)
    $expandedWithInit = buildLayoutShiftTextGrid([
        $header12,
        $numbering12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        $numbering13,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);
    foreach ([$parser->parseTextGrid($expandedWithInit), $parser->parseTextGrid($expandedWithInit, buildBim12ColumnMap())] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([4])
            ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('shifted_numbering_row');
    }

    // 1..13 expansion in a 12-col mapped sheet WITHOUT initial numbering row
    $expandedNoInit = buildLayoutShiftTextGrid([
        $header12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
        $numbering13,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'],
    ]);
    $noInitBimMap = buildBim12ColumnMap(headerRowStart: 0, headerRowEnd: 0, dataRowStart: 1);
    expect($parser->parseTextGrid($expandedNoInit, $noInitBimMap)['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($parser->parseTextGrid($expandedNoInit, $noInitBimMap)['sheets'][0]['layout_shift_rows'])->toBe([3]);

    // KS-2 8-column numbering (1..8) without initial numbering: aligned ok, shifted +1 or expanded 1..9 caught
    $ks2Header = ['№ п/п', '№ поз. по смете', 'Наименование работ и затрат', 'Номер единичной расценки', 'Ед. изм.', 'Количество', 'Цена за единицу', 'Стоимость, руб.'];
    $ks2Columns = ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'estimate_position_no' => 1,
        'name' => 2,
        'code' => 3,
        'unit' => 4,
        'quantity' => 5,
        'unit_price_curr' => 6,
        'total_price_curr' => 7,
    ]);
    $ks2MapNoInit = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'КС-2',
            is_estimate_sheet: true,
            estimate_type: EstimateType::Act,
            form_variant: EstimateFormVariant::Ks2Okud0322005,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 0,
            data_row_start: 1,
            data_row_end: null,
            totals_row_start: null,
            columns: $ks2Columns,
            passport_cells: [],
        ),
    ]);

    $numbering8 = array_map('strval', range(1, 8));
    $numbering9 = array_map('strval', range(1, 9));

    $ks2Aligned = buildLayoutShiftTextGrid([
        $ks2Header,
        ['1', '1', 'Монтаж трубопровода', 'ФЕР16-01-001', 'м', '10', '100,00', '1 000,00'],
        $numbering8,
        ['2', '2', 'Монтаж задвижки', 'ФЕР16-01-002', 'шт', '2', '500,00', '1 000,00'],
    ], sheetName: 'КС-2');
    expect($parser->parseTextGrid($ks2Aligned, $ks2MapNoInit)['sheets'][0]['layout_shift_detected'])->toBeFalse();

    $ks2Shifted = buildLayoutShiftTextGrid([
        $ks2Header,
        ['1', '1', 'Монтаж трубопровода', 'ФЕР16-01-001', 'м', '10', '100,00', '1 000,00'],
        ['', ...$numbering8],
        ['2', '2', 'Монтаж задвижки', 'ФЕР16-01-002', 'шт', '2', '500,00', '1 000,00'],
    ], sheetName: 'КС-2');
    $ks2ShiftedRes = $parser->parseTextGrid($ks2Shifted, $ks2MapNoInit);
    expect($ks2ShiftedRes['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($ks2ShiftedRes['sheets'][0]['layout_shift_rows'])->toBe([3])
        ->and($ks2ShiftedRes['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('shifted_numbering_row');

    $ks2Expanded = buildLayoutShiftTextGrid([
        $ks2Header,
        ['1', '1', 'Монтаж трубопровода', 'ФЕР16-01-001', 'м', '10', '100,00', '1 000,00'],
        $numbering9,
        ['2', '2', 'Монтаж задвижки', 'ФЕР16-01-002', 'шт', '2', '500,00', '1 000,00'],
    ], sheetName: 'КС-2');
    $ks2ExpandedRes = $parser->parseTextGrid($ks2Expanded, $ks2MapNoInit);
    expect($ks2ExpandedRes['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($ks2ExpandedRes['sheets'][0]['layout_shift_rows'])->toBe([3])
        ->and($ks2ExpandedRes['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('shifted_numbering_row');
});

test('P1 #3: фиксирует короткую 2-ячеечную подшапку с перестановкой цены и суммы (Всего / На единицу / Цена за единицу)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));
    $parser = new DeterministicSpreadsheetEstimateParser;

    $twoCellSwaps = [
        ['Всего, руб.', 'Цена за единицу'],
        ['Всего', 'На единицу'],
        ['Всего', 'На ед.'],
        ['Всего', 'Цена за единицу'],
    ];

    foreach ($twoCellSwaps as [$colH, $colJ]) {
        $rows = [
            $header,
            $numbering,
            ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
            // 2-cell subheader swap: H (idx 7 = unit_price_base) <-> J (idx 9 = total_price_base)
            ['', '', '', '', '', '', '', $colH, '', $colJ, '', ''],
            ['2', 'ФЕР01-02', 'Работа 2', 'шт', '2', '1', '2', '200,00', '', '100,00', '5,00', '1 000,00'],
        ];

        $grid = buildLayoutShiftTextGrid($rows);

        foreach ([$parser->parseTextGrid($grid), $parser->parseTextGrid($grid, buildBim12ColumnMap())] as $result) {
            expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
                ->and($result['sheets'][0]['layout_shift_rows'])->toBe([4])
                ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
        }
    }

    // Multi-row BIM header with merged parent "Стоимость в базисных ценах" across cols 8..10
    // (both repeated-text and standard OpenSpout/TextGrid anchor-only layout) must NOT mask 2-cell swap
    $multiRow1 = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Стоимость в базисных ценах', 'Стоимость в базисных ценах', 'Стоимость в базисных ценах', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $multiRow1Anchor = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', '', '', 'Стоимость в базисных ценах', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $multiRow2 = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На единицу', 'Коэффициенты', 'Всего', '', ''];
    $multiRow2SparseH = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', '', 'Коэффициенты', 'Всего', '', ''];
    $multiMap = buildBim12ColumnMap(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3);

    $multiHeaderVariants = [
        [$multiRow1, $multiRow2],
        [$multiRow1Anchor, $multiRow2],
        [$multiRow1Anchor, $multiRow2SparseH],
    ];

    foreach ($multiHeaderVariants as [$topRow, $subRow]) {
        foreach ([['Всего', 'На единицу'], ['Всего, руб.', 'Цена за единицу']] as [$colH, $colJ]) {
            $multiGrid = buildLayoutShiftTextGrid([
                $topRow,
                $subRow,
                $numbering,
                ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
                ['', '', '', '', '', '', '', $colH, '', $colJ, '', ''],
                ['2', 'ФЕР01-02', 'Работа 2', 'шт', '2', '1', '2', '200,00', '', '100,00', '5,00', '1 000,00'],
            ]);

            foreach ([$parser->parseTextGrid($multiGrid), $parser->parseTextGrid($multiGrid, $multiMap)] as $result) {
                expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
                    ->and($result['sheets'][0]['layout_shift_rows'])->toBe([5])
                    ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
            }
        }
    }
});

test('P1 #4: не отключает Signal C в зазоре после data_row_end до totals_row_start', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,                                                                                           // zeroRow 0 (Excel 1)
        $numbering,                                                                                        // zeroRow 1 (Excel 2)
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],   // zeroRow 2 (Excel 3)
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],   // zeroRow 3 (Excel 4) -> data_row_end = 3
        // Secondary divergent table placed AFTER data_row_end=3 and BEFORE totals_row_start=7
        ['№ п/п', 'Шифр', 'Наименование оборудования', 'Ед. изм.', 'Всего, руб', 'Количество', 'Цена за единицу'], // zeroRow 4 (Excel 5)
        ['3', 'ОБ-01', 'Насос', 'шт', '500,00', '1', '500,00'],                                           // zeroRow 5 (Excel 6)
        ['4', 'ОБ-02', 'Клапан', 'шт', '500,00', '1', '500,00'],                                          // zeroRow 6 (Excel 7)
        ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '2 500,00'],                             // zeroRow 7 (Excel 8) -> totals_row_start = 7
    ];

    $mapWithGap = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ЛСР',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Bim421_12Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: 3,
            totals_row_start: 7,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [],
        ),
    ]);

    $parser = new DeterministicSpreadsheetEstimateParser;
    $result = $parser->parseTextGrid(buildLayoutShiftTextGrid($rows), $mapWithGap);

    expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($result['sheets'][0]['layout_shift_rows'])->toBe([5])
        ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
});

test('P1 #5: фиксирует перестановку колонок Количество и Формула расчёта в ВОР', function (): void {
    $vorHeader = ['№ п/п', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Формула расчёта', 'Ссылка на чертежи'];
    $vorSwapped = ['№ п/п', 'Наименование работ и затрат', 'Ед. изм.', 'Формула расчёта', 'Количество', 'Ссылка на чертежи'];

    $rows = [
        $vorHeader,
        ['1', 'Кладка стен из кирпича', 'м3', '12,5', '5*2,5', 'АР-01'],
        $vorSwapped,
        ['2', 'Штукатурка стен', 'м2', '10*3', '30', 'АР-02'],
    ];

    $vorMap = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'ВОР',
            is_estimate_sheet: true,
            estimate_type: EstimateType::BillOfQuantities,
            form_variant: EstimateFormVariant::Vor301,
            calc_method: null,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 0,
            data_row_start: 1,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::forVor(),
            passport_cells: [],
        ),
    ]);

    $parser = new DeterministicSpreadsheetEstimateParser;
    $result = $parser->parseTextGrid(buildLayoutShiftTextGrid($rows, sheetName: 'ВОР'), $vorMap);

    expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
        ->and($result['sheets'][0]['layout_shift_rows'])->toBe([3])
        ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
});

test('P2 #6: не даёт ложных срабатываний на валидных многострочных шапках (БИМ «На единицу» в гр. 5 и МДС 81-35 с объединённой «Общая стоимость»)', function (): void {
    $parser = new DeterministicSpreadsheetEstimateParser;

    // Case 6a: BIM 12-col multi-row header with "На единицу" in col 5 (idx 4, qty_per_unit) and slight wording tweak in col 3
    $bimRow1 = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimRow2 = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На единицу', 'Коэффициенты', 'Всего', '', ''];
    $bimRow1RepeatVariant = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimRow2RepeatVariant = ['', '', '', '', 'На единицу измерения', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering12 = array_map('strval', range(1, 12));

    $bimGrid = buildLayoutShiftTextGrid([
        $bimRow1,
        $bimRow2,
        $numbering12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        $bimRow1RepeatVariant,
        $bimRow2RepeatVariant,
        $numbering12,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
    ]);
    $bimMap = buildBim12ColumnMap(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3);

    foreach ([$parser->parseTextGrid($bimGrid), $parser->parseTextGrid($bimGrid, $bimMap)] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
            ->and($result['items'])->toHaveCount(2);
    }

    // Case 6a reverse: reversed ordering ($bimRow2RepeatVariant initial -> $bimRow2 repeated, and "На ед." <-> "На единицу")
    $bimRow2Short = ['', '', '', '', 'На ед.', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На ед.', 'Коэффициенты', 'Всего', '', ''];
    $bimReverseVariants = [
        [$bimRow2RepeatVariant, $bimRow2],
        [$bimRow2Short, $bimRow2],
        [$bimRow2, $bimRow2Short],
        [array_replace($bimRow2, [7 => 'Баз. цена на ед.']), $bimRow2],
    ];

    foreach ($bimReverseVariants as [$initialSubheader, $repeatedSubheader]) {
        $bimReverseGrid = buildLayoutShiftTextGrid([
            $bimRow1,
            $initialSubheader,
            $numbering12,
            ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
            $bimRow1RepeatVariant,
            $repeatedSubheader,
            $numbering12,
            ['2', 'ФЕР01-02', 'Работа 2', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
        ]);

        foreach ([$parser->parseTextGrid($bimReverseGrid), $parser->parseTextGrid($bimReverseGrid, $bimMap)] as $result) {
            expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
                ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
                ->and($result['items'])->toHaveCount(2);
        }
    }

    // Case 6a anchor-only merged parent variant: standard OpenSpout/TextGrid anchor layout ($row[5..6]='', $row[8..9]='')
    $bimRow1Anchor = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', '', '', 'Сметная стоимость в базисном уровне цен', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimRow1AnchorRepeatVariant = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', '', '', 'Сметная стоимость в базисном уровне цен', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimAnchorGrid = buildLayoutShiftTextGrid([
        $bimRow1Anchor,
        $bimRow2,
        $numbering12,
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        $bimRow1AnchorRepeatVariant,
        $bimRow2RepeatVariant,
        $numbering12,
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
    ]);
    foreach ([$parser->parseTextGrid($bimAnchorGrid), $parser->parseTextGrid($bimAnchorGrid, $bimMap)] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
            ->and($result['items'])->toHaveCount(2);
    }

    // Case 6b: MDS 81-35 11-col multi-row header repeat with "Наименование работ и затрат" + merged "Общая стоимость" across cols 8-10
    $mdsRow1 = ['№ п/п', 'Шифр и номер позиции норматива', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость единицы', 'Стоимость единицы', 'Стоимость единицы', 'Общая стоимость', 'Общая стоимость', 'Общая стоимость', 'Затраты труда рабочих'];
    $mdsRow2 = ['', '', '', '', 'Всего', 'Эксплуатация машин', 'Оплата труда', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];
    $mdsRow1Variant = ['№ п/п', 'Шифр и номер позиции норматива', 'Наименование работ и затрат', 'Количество и ед. изм.', 'Стоимость единицы', 'Стоимость единицы', 'Стоимость единицы', 'Общая стоимость', 'Общая стоимость', 'Общая стоимость', 'Затраты труда рабочих'];
    $numbering11 = array_map('strval', range(1, 11));

    $mdsGrid = buildLayoutShiftTextGrid([
        $mdsRow1,
        $mdsRow2,
        $numbering11,
        ['1', 'ФЕР01-01-001', 'Разработка грунта', '10 м3', '100,00', '30,00', '50,00', '1 000,00', '500,00', '300,00', '12,5'],
        $mdsRow1Variant,
        $mdsRow2,
        $numbering11,
        ['2', 'ФЕР01-02-001', 'Засыпка траншей', '5 м3', '80,00', '20,00', '40,00', '400,00', '200,00', '100,00', '6,0'],
    ], sheetName: 'МДС');
    $mdsMap = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'МДС',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Mds8135_11Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 2,
            data_row_start: 3,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::forMds8135_11Col(),
            passport_cells: [],
        ),
    ]);

    foreach ([$parser->parseTextGrid($mdsGrid), $parser->parseTextGrid($mdsGrid, $mdsMap)] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
            ->and($result['items'])->toHaveCount(2);
    }

    // Case 6b anchor-only merged parent variant for MDS 81-35
    $mdsRow1Anchor = ['№ п/п', 'Шифр и номер позиции норматива', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость единицы', '', '', 'Общая стоимость', '', '', 'Затраты труда рабочих'];
    $mdsRow1AnchorVariant = ['№ п/п', 'Шифр и номер позиции норматива', 'Наименование работ и затрат', 'Количество и ед. изм.', 'Стоимость единицы', '', '', 'Общая стоимость', '', '', 'Затраты труда рабочих'];
    $mdsAnchorGrid = buildLayoutShiftTextGrid([
        $mdsRow1Anchor,
        $mdsRow2,
        $numbering11,
        ['1', 'ФЕР01-01-001', 'Разработка грунта', '10 м3', '100,00', '30,00', '50,00', '1 000,00', '500,00', '300,00', '12,5'],
        $mdsRow1AnchorVariant,
        $mdsRow2,
        $numbering11,
        ['2', 'ФЕР01-02-001', 'Засыпка траншей', '5 м3', '80,00', '20,00', '40,00', '400,00', '200,00', '100,00', '6,0'],
    ], sheetName: 'МДС');
    foreach ([$parser->parseTextGrid($mdsAnchorGrid), $parser->parseTextGrid($mdsAnchorGrid, $mdsMap)] as $result) {
        expect($result['sheets'][0]['layout_shift_detected'])->toBeFalse()
            ->and($result['sheets'][0]['layout_shift_rows'])->toBe([])
            ->and($result['items'])->toHaveCount(2);
    }
});

test('P2 #7: фиксирует перестановку гр. 6 <-> гр. 7 (ОТ / ЭМ / В т.ч. ЗПМ) в середине листа МДС 81-35', function (): void {
    $mdsRow1 = ['№ п/п', 'Шифр и номер позиции норматива', 'Наименование работ и затрат', 'Количество и ед. изм.', 'Стоимость единицы', 'Стоимость единицы', 'Стоимость единицы', 'Общая стоимость', 'Общая стоимость', 'Общая стоимость', 'Затраты труда рабочих'];
    $mdsRow2Standard = ['', '', '', '', 'Всего', 'Эксплуатация машин', 'Оплата труда', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];
    $mdsRow2Swapped = ['', '', '', '', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];
    $mdsRow2ShortSwapped = ['', '', '', '', '', 'ОТ', 'ЭМ', '', '', '', ''];
    $numbering11 = array_map('strval', range(1, 11));

    $mdsMap = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'МДС',
            is_estimate_sheet: true,
            estimate_type: EstimateType::LocalEstimate,
            form_variant: EstimateFormVariant::Mds8135_11Col,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 2,
            data_row_start: 3,
            data_row_end: null,
            totals_row_start: null,
            columns: ColumnMapperColumns::forMds8135_11Col(),
            passport_cells: [],
        ),
    ]);

    $parser = new DeterministicSpreadsheetEstimateParser;

    foreach ([$mdsRow2Swapped, $mdsRow2ShortSwapped] as $midSubheader) {
        $grid = buildLayoutShiftTextGrid([
            $mdsRow1,
            $mdsRow2Standard,
            $numbering11,
            ['1', 'ФЕР01-01-001', 'Разработка грунта', '10 м3', '100,00', '30,00', '50,00', '1 000,00', '500,00', '300,00', '12,5'],
            $midSubheader,
            ['2', 'ФЕР01-02-001', 'Засыпка траншей', '5 м3', '80,00', '40,00', '20,00', '400,00', '200,00', '100,00', '6,0'],
        ], sheetName: 'МДС');

        foreach ([$parser->parseTextGrid($grid), $parser->parseTextGrid($grid, $mdsMap)] as $result) {
            expect($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
                ->and($result['sheets'][0]['layout_shift_rows'])->toBe([5])
                ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
        }
    }

    // Reverse: initially swapped MDS (col 6 = ОТ or З/п рабочих, col 7 = ЭМ or В т.ч. ЗПМ) reverting mid-sheet to standard
    $mdsRow2SwappedZpm = ['', '', '', '', 'Всего', 'З/п рабочих', 'В т.ч. ЗПМ', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];

    foreach ([$mdsRow2Swapped, $mdsRow2SwappedZpm] as $initialSwappedSubheader) {
        $reverseGrid = buildLayoutShiftTextGrid([
            $mdsRow1,
            $initialSwappedSubheader,
            $numbering11,
            ['1', 'ФЕР01-01-001', 'Разработка грунта', '10 м3', '100,00', '50,00', '30,00', '1 000,00', '500,00', '300,00', '12,5'],
            ['', '', '', '', '', 'В т.ч. ЗПМ', 'З/п рабочих', '', '', '', ''],
            ['2', 'ФЕР01-02-001', 'Засыпка траншей', '5 м3', '80,00', '20,00', '40,00', '400,00', '200,00', '100,00', '6,0'],
        ], sheetName: 'МДС');

        foreach ([$parser->parseTextGrid($reverseGrid), $parser->parseTextGrid($reverseGrid, $mdsMap)] as $result) {
            expect($result['sheets'][0]['mds_cols6_col7_swapped'])->toBeTrue()
                ->and($result['sheets'][0]['layout_shift_detected'])->toBeTrue()
                ->and($result['sheets'][0]['layout_shift_rows'])->toBe([5])
                ->and($result['sheets'][0]['row_diagnostics'][0]['kind'])->toBe('divergent_mid_sheet_header');
        }
    }
});
