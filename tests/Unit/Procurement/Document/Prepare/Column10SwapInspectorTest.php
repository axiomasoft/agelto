<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

test('Column10SwapInspector распознаёт 12-гр. БИМ (Прил. 2) и 12-гр. РИМ (Прил. 3) по заголовкам и BCMath-инварианту', function (): void {
    $inspector = new Column10SwapInspector;

    $bimHeaders = Column10SwapInspector::flattenMergedHeaders([
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость в базисном уровне цен, руб.', 'Сметная стоимость в базисном уровне цен, руб.', 'Сметная стоимость в базисном уровне цен, руб.', 'Индексы', 'Сметная стоимость в текущем уровне цен, руб.'],
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'на единицу', 'коэффициенты', 'всего с учетом коэффициентов', 'на единицу измерения', 'коэффициенты', 'всего', 'Индексы', 'всего'],
    ]);

    $bimRows = [
        ['1', 'ФЕР01', 'Работа 1', 'м3', '5', '1', '5', '200,00', '1,15', '1 150,00', '8,50', '9 775,00'],
        ['2', 'ФЕР02', 'Работа 2', 'м2', '10', '1', '10', '50,00', '', '500,00', '9,20', '4 600,00'],
        ['3', 'ФЕР03', 'Работа 3', 'шт', '4', '1', '4', '125,00', '1,20', '600,00', '7,00', '4 200,00'],
    ];

    $bimResult = $inspector->inspect12ColumnGrid($bimHeaders, $bimRows);
    expect($bimResult->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($bimResult->detectedCalcMethod)->toBe(CalcMethod::BaseIndex)
        ->and($bimResult->ambiguous)->toBeFalse()
        ->and($bimResult->sampledRows)->toBe(3)
        ->and($bimResult->bimMatches)->toBe(3)
        ->and($bimResult->rimMatches)->toBe(0)
        ->and($bimResult->headerVoteCol9)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($bimResult->headerVoteCol10)->toBe(EstimateFormVariant::Bim421_12Col);

    $rimHeaders = Column10SwapInspector::flattenMergedHeaders([
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость, руб.', 'Сметная стоимость, руб.', 'Сметная стоимость, руб.', 'Сметная стоимость, руб.', 'Сметная стоимость, руб.'],
        ['', '', '', '', 'на единицу', 'коэффициенты', 'всего', 'на единицу в баз. ур. цен', 'индекс (ГОСР)', 'на единицу в текущем ур. цен', 'коэффициенты', 'всего в текущем ур. цен'],
    ]);

    $rimRows = [
        ['1', 'ГЭСН01', 'Работа РИМ 1', 'м3', '5', '1', '5', '100,00', '2,50', '250,00', '1,10', '1 375,00'],
        ['2', 'ГЭСН02', 'Работа РИМ 2', 'м2', '10', '1', '10', '80,00', '3,00', '240,00', '', '2 400,00'],
        // ФГИС ЦС direct-current-price row (blank col 8 & col 9)
        ['3', 'ФСБЦ-01', 'Бетон B25', 'м3', '8', '1', '8', '', '', '4 500,00', '1,00', '36 000,00'],
    ];

    $rimResult = $inspector->inspect12ColumnGrid($rimHeaders, $rimRows);
    expect($rimResult->detectedVariant)->toBe(EstimateFormVariant::Rim421_12Col)
        ->and($rimResult->detectedCalcMethod)->toBe(CalcMethod::ResourceIndex)
        ->and($rimResult->ambiguous)->toBeFalse()
        ->and($rimResult->sampledRows)->toBe(3)
        ->and($rimResult->rimMatches)->toBe(3)
        ->and($rimResult->bimMatches)->toBe(0)
        ->and($rimResult->headerVoteCol9)->toBe(EstimateFormVariant::Rim421_12Col)
        ->and($rimResult->headerVoteCol10)->toBe(EstimateFormVariant::Rim421_12Col);
});

test('Column10SwapInspector принудительно переставляет колонки 9/10/11 (column10_swap_corrected), если column_mapper перепутал БИМ и РИМ', function (): void {
    $inspector = new Column10SwapInspector;

    // LLM wrongly mapped a real RIM sheet as BIM!
    $wrongBimSheet = new ColumnMapperSheet(
        sheet_name: 'ЛСР РИМ',
        is_estimate_sheet: true,
        estimate_type: EstimateType::LocalEstimate,
        form_variant: EstimateFormVariant::Bim421_12Col,
        calc_method: CalcMethod::BaseIndex,
        unit_scale_rub: 1,
        header_row_start: 0,
        header_row_end: 1,
        data_row_start: 2,
        data_row_end: 6,
        totals_row_start: 7,
        columns: ColumnMapperColumns::forBim421_12Col(),
        passport_cells: [],
    );

    $realRimRows = [
        ['1', 'ГЭСН01', 'Позиция 1', 'м3', '4', '1', '4', '100', '2,50', '250', '1,15', '1 150,00'],
        ['2', 'ГЭСН02', 'Позиция 2', 'м3', '6', '1', '6', '200', '3,00', '600', '', '3 600,00'],
        ['3', 'ГЭСН03', 'Позиция 3', 'м3', '10', '1', '10', '50', '4,00', '200', '1,05', '2 100,00'],
        ['4', 'ГЭСН04', 'Позиция 4', 'м3', '2', '1', '2', '300', '2,00', '600', '1,10', '1 320,00'],
        ['5', 'ГЭСН05', 'Позиция 5', 'м3', '8', '1', '8', '150', '2,20', '330', '', '2 640,00'],
    ];

    $corrected = $inspector->inspectAndCorrectSheet($wrongBimSheet, [], $realRimRows);

    expect($corrected->swapCorrected)->toBeTrue()
        ->and($corrected->ambiguous)->toBeFalse()
        ->and($corrected->reason)->toBe(Column10SwapInspector::REASON_SWAP_CORRECTED)
        ->and($corrected->detectedVariant)->toBe(EstimateFormVariant::Rim421_12Col)
        ->and($corrected->detectedCalcMethod)->toBe(CalcMethod::ResourceIndex)
        ->and($corrected->correctedSheet)->not->toBeNull()
        ->and($corrected->correctedSheet->form_variant)->toBe(EstimateFormVariant::Rim421_12Col)
        ->and($corrected->correctedSheet->calc_method)->toBe(CalcMethod::ResourceIndex)
        ->and($corrected->correctedSheet->columns->index_value)->toBe(8)
        ->and($corrected->correctedSheet->columns->unit_price_curr)->toBe(9)
        ->and($corrected->correctedSheet->columns->cost_coefficients)->toBe(10)
        ->and($corrected->correctedSheet->columns->total_price_base)->toBeNull();

    // Reverse direction: LLM wrongly mapped a real BIM sheet as RIM!
    $wrongRimSheet = new ColumnMapperSheet(
        sheet_name: 'ЛСР БИМ',
        is_estimate_sheet: true,
        estimate_type: EstimateType::LocalEstimate,
        form_variant: EstimateFormVariant::Rim421_12Col,
        calc_method: CalcMethod::ResourceIndex,
        unit_scale_rub: 1,
        header_row_start: 0,
        header_row_end: 1,
        data_row_start: 2,
        data_row_end: 5,
        totals_row_start: 6,
        columns: ColumnMapperColumns::forRim421_12Col(),
        passport_cells: [],
    );

    $realBimRows = [
        ['1', 'ФЕР01', 'Позиция 1', 'м3', '5', '1', '5', '100', '1,20', '600,00', '8,50', '5 100,00'],
        ['2', 'ФЕР02', 'Позиция 2', 'м3', '10', '1', '10', '40', '', '400,00', '9,00', '3 600,00'],
        ['3', 'ФЕР03', 'Позиция 3', 'м3', '4', '1', '4', '250', '1,10', '1 100,00', '7,50', '8 250,00'],
    ];

    $correctedBim = $inspector->inspectAndCorrectSheet($wrongRimSheet, [], $realBimRows);

    expect($correctedBim->swapCorrected)->toBeTrue()
        ->and($correctedBim->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($correctedBim->correctedSheet->columns->cost_coefficients)->toBe(8)
        ->and($correctedBim->correctedSheet->columns->total_price_base)->toBe(9)
        ->and($correctedBim->correctedSheet->columns->index_value)->toBe(10)
        ->and($correctedBim->correctedSheet->columns->unit_price_curr)->toBeNull();
});

test('Column10SwapInspector помечает ambiguous=true при <50% совпадений на обеих схемах для эскалации', function (): void {
    $inspector = new Column10SwapInspector;

    $garbledRows = [
        ['1', 'ФЕР01', 'Строка 1', 'м3', '5', '1', '5', '100', '1,5', '999', '2,0', '7777'],
        ['2', 'ФЕР02', 'Строка 2', 'м3', '3', '1', '3', '200', '2,0', '888', '3,0', '5555'],
        ['3', 'ФЕР03', 'Строка 3', 'м3', '4', '1', '4', '50', '1,2', '444', '4,0', '9999'],
    ];

    $result = $inspector->inspect12ColumnGrid([], $garbledRows);

    expect($result->ambiguous)->toBeTrue()
        ->and($result->detectedVariant)->toBeNull()
        ->and($result->reason)->toBe(Column10SwapInspector::REASON_AMBIGUOUS_ARITHMETIC)
        ->and($result->bimMatches)->toBe(0)
        ->and($result->rimMatches)->toBe(0);
});

test('Column10SwapInspector корректно разбирает составные коэффициенты BCMath, 2-этажные ячейки и гр. 4/6/7 МДС 81-35', function (): void {
    $inspector = new Column10SwapInspector;

    expect(Column10SwapInspector::parseMultiplier('1,15 * 1,20'))->toBe('1.380000')
        ->and(Column10SwapInspector::parseMultiplier("К=1,15\nК=1,25"))->toBe('1.437500')
        ->and(Column10SwapInspector::splitTwoStoryCell("120,50\n34,25"))->toBe(['top' => '120.50', 'bottom' => '34.25'])
        ->and(Column10SwapInspector::splitQuantityAndUnit("100 м2\n2,5"))->toBe(['quantity' => '2.5', 'unit' => '100 м2'])
        ->and(Column10SwapInspector::splitQuantityAndUnit('1 250,5 м3'))->toBe(['quantity' => '1250.5', 'unit' => 'м3']);

    $swappedHeaders = [
        '№ п/п', 'Шифр', 'Наименование', 'Кол-во и ед.',
        'Стоимость ед. | всего',
        'Стоимость ед. | оплаты труда',
        'Стоимость ед. | эксплуатации машин | в т.ч. оплаты труда',
        'Общая стоимость | всего',
        'Общая стоимость | оплаты труда',
        'Общая стоимость | эксплуатации машин',
        'Затраты труда рабочих, чел.-ч',
    ];
    $mds = $inspector->inspectMds11ColHeaders($swappedHeaders);

    expect($mds['swapped'])->toBeTrue()
        ->and($mds['col6_role'])->toBe('unit_labor')
        ->and($mds['col7_role'])->toBe('unit_machines_and_machinist');

    $swappedZpmHeaders = [
        '№ п/п', 'Шифр', 'Наименование', 'Кол-во и ед.',
        'Стоимость ед. | Всего',
        'Стоимость ед. | З/п рабочих',
        'Стоимость ед. | В т.ч. ЗПМ',
        'Общая стоимость | Всего',
        'Общая стоимость | Оплата труда',
        'Общая стоимость | Эксплуатация машин',
        'Затраты труда рабочих, чел.-ч',
    ];
    $mdsZpm = $inspector->inspectMds11ColHeaders($swappedZpmHeaders);

    expect($mdsZpm['swapped'])->toBeTrue()
        ->and($mdsZpm['col6_role'])->toBe('unit_labor')
        ->and($mdsZpm['col7_role'])->toBe('unit_machines_and_machinist');
});

test('Column10SwapInspector поддерживает каноническую 12-графку БИМ (qty=2, гр.9-12: 100, 3, 300, 600) и авто-исправляет перестановку', function (): void {
    $inspector = new Column10SwapInspector;

    $canonicalBimHeaders = Column10SwapInspector::flattenMergedHeaders([
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во', 'Коэф. стоим.', 'Базисная цена на ед.', 'Индекс пересчёта', 'Текущая цена на ед.', 'Всего в текущем уровне цен'],
    ]);

    // qty=2, col9=100 (unit base), col10=3 (conversion index), col11=300 (unit current = 100*3), col12=600 (total current = 2*300 = 2*100*3)
    $canonicalBimRows = [
        ['1', 'ФЕР01-01', 'Монтаж металлоконструкций', 'т', '2', '1', '2', '', '100,00', '3,00', '300,00', '600,00'],
        ['2', 'ФЕР01-02', 'Окраска конструкций', 'м2', '5', '1', '5', '', '40,00', '4,00', '160,00', '800,00'],
    ];

    $gridResult = $inspector->inspect12ColumnGrid($canonicalBimHeaders, $canonicalBimRows);
    expect($gridResult->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($gridResult->detectedCalcMethod)->toBe(CalcMethod::BaseIndex)
        ->and($gridResult->detectedBimLayout)->toBe('unit_indexed')
        ->and($gridResult->ambiguous)->toBeFalse()
        ->and($gridResult->bimMatches)->toBe(2)
        ->and($gridResult->rimMatches)->toBe(0);

    // Mislabelled as RIM -> must force-correct to canonical unit-indexed BIM (col9=unit_price_base, col10=index_value, col11=unit_price_curr)
    $wrongRimSheet = new ColumnMapperSheet(
        sheet_name: 'Канон БИМ',
        is_estimate_sheet: true,
        estimate_type: EstimateType::LocalEstimate,
        form_variant: EstimateFormVariant::Rim421_12Col,
        calc_method: CalcMethod::ResourceIndex,
        unit_scale_rub: 1,
        header_row_start: 0,
        header_row_end: 0,
        data_row_start: 1,
        data_row_end: 2,
        totals_row_start: null,
        columns: ColumnMapperColumns::forRim421_12Col(),
        passport_cells: [],
    );

    $corrected = $inspector->inspectAndCorrectSheet($wrongRimSheet, $canonicalBimHeaders, $canonicalBimRows);
    expect($corrected->swapCorrected)->toBeTrue()
        ->and($corrected->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($corrected->detectedBimLayout)->toBe('unit_indexed')
        ->and($corrected->correctedSheet->columns->unit_price_base)->toBe(8)
        ->and($corrected->correctedSheet->columns->index_value)->toBe(9)
        ->and($corrected->correctedSheet->columns->unit_price_curr)->toBe(10)
        ->and($corrected->correctedSheet->columns->total_price_curr)->toBe(11);
});

test('Column10SwapInspector::parseMultiplier строго отклоняет мусорные токены и формулы (=A1, 1,2*unknown)', function (): void {
    expect(Column10SwapInspector::parseMultiplier('1,2*unknown'))->toBeNull()
        ->and(Column10SwapInspector::parseMultiplier('=A1'))->toBeNull()
        ->and(Column10SwapInspector::parseMultiplier('=1,2*1,5'))->toBeNull()
        ->and(Column10SwapInspector::parseMultiplier('К=abc'))->toBeNull()
        ->and(Column10SwapInspector::parseMultiplier('1,2 * '))->toBeNull()
        ->and(Column10SwapInspector::parseMultiplier('К1=1,2 * К2=1,5'))->toBe('1.800000');
});

test('Column10SwapInspector применяет col 8 cost_coefficients в канонической 12-графке БИМ (qty=2, coeff=1.2, 100, 3, 300, 720)', function (): void {
    $inspector = new Column10SwapInspector;

    $headers = Column10SwapInspector::flattenMergedHeaders([
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во', 'Коэф. стоим.', 'Базисная цена на ед.', 'Индекс пересчёта', 'Текущая цена на ед.', 'Всего в текущем уровне цен'],
    ]);
    $rows = [
        ['1', 'ФЕР01-01', 'Монтаж оборудования', 'шт', '2', '1', '2', '1,2', '100,00', '3,00', '300,00', '720,00'],
    ];

    $gridResult = $inspector->inspect12ColumnGrid($headers, $rows);
    expect($gridResult->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($gridResult->detectedCalcMethod)->toBe(CalcMethod::BaseIndex)
        ->and($gridResult->detectedBimLayout)->toBe('unit_indexed')
        ->and($gridResult->ambiguous)->toBeFalse()
        ->and($gridResult->bimMatches)->toBe(1)
        ->and($gridResult->rimMatches)->toBe(0);

    // Mislabelled as RIM -> must correct to unit_indexed BIM AND preserve cost_coefficients at col 8 (index 7).
    $wrongRimSheet = new ColumnMapperSheet(
        sheet_name: 'БИМ с коэф. в гр.8',
        is_estimate_sheet: true,
        estimate_type: EstimateType::LocalEstimate,
        form_variant: EstimateFormVariant::Rim421_12Col,
        calc_method: CalcMethod::ResourceIndex,
        unit_scale_rub: 1,
        header_row_start: 0,
        header_row_end: 0,
        data_row_start: 1,
        data_row_end: 1,
        totals_row_start: null,
        columns: ColumnMapperColumns::forRim421_12Col(),
        passport_cells: [],
    );

    $corrected = $inspector->inspectAndCorrectSheet($wrongRimSheet, $headers, $rows);
    expect($corrected->swapCorrected)->toBeTrue()
        ->and($corrected->detectedVariant)->toBe(EstimateFormVariant::Bim421_12Col)
        ->and($corrected->detectedBimLayout)->toBe('unit_indexed')
        ->and($corrected->correctedSheet->columns->cost_coefficients)->toBe(7)
        ->and($corrected->correctedSheet->columns->unit_price_base)->toBe(8)
        ->and($corrected->correctedSheet->columns->index_value)->toBe(9)
        ->and($corrected->correctedSheet->columns->unit_price_curr)->toBe(10)
        ->and($corrected->correctedSheet->columns->total_price_curr)->toBe(11);
});
