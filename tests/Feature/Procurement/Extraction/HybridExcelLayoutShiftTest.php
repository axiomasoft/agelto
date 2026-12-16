<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use Database\Seeders\ParsingDictionarySeeder;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;

beforeEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    app(ParsingDictionarySeeder::class)->run();
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

/**
 * @param  list<list<string>>  $rows
 */
function buildHybridLayoutShiftGrid(array $rows, string $sheetName = 'ЛСР'): string
{
    $lines = ["## SHEET: {$sheetName}"];
    foreach ($rows as $idx => $cells) {
        $excelRow = $idx + 1;
        $lines[] = "[sheet:1:row:{$excelRow}]";
        $lines[] = $excelRow."\t".implode("\t", $cells);
    }

    return implode("\n", $lines);
}

function buildHybridBim12Map(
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

test('HybridExcelTrack успешно проходит при идентичном повторе шапки и нумерации на разрыве страницы', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [$header, $numbering];
    for ($i = 1; $i <= 30; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    // Identical page-break header + numbering repeat
    $rows[] = $header;
    $rows[] = $numbering;
    for ($i = 31; $i <= 60; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    $totalsRowStart = count($rows);
    $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '12 000,00'];
    $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 640,00'];
    $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 640,00'];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: $totalsRowStart),
        filename: 'page_break_repeat.xlsx',
    );

    expect($outcome->escalated)->toBeFalse()
        ->and($outcome->attachedResult)->not->toBeNull()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeFalse()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([])
        ->and($outcome->attachedResult['estimates'][0]['total_amount'])->toBe('14640.00');
});

test('HybridExcelTrack эскалирует при горизонтально смещённом повторе шапки (<5% строк, итоги сходятся)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [$header, $numbering];
    for ($i = 1; $i <= 58; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    // Shifted repeated header (+1 column) + 2 shifted rows (<5% of 60 rows)
    $shiftExcelRow = count($rows) + 1;
    $rows[] = ['', ...$header];
    $rows[] = ['', '59', 'ФЕР01-59', 'Смещённая позиция 1', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    $rows[] = ['', '60', 'ФЕР01-60', 'Смещённая позиция 2', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];

    $totalsRowStart = count($rows);
    $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '11 600,00'];
    $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 552,00'];
    $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 152,00'];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: $totalsRowStart),
        filename: 'shifted_header.xlsx',
    );

    expect($outcome->escalated)->toBeTrue()
        ->and($outcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($outcome->escalationTriggers)->toBe(['mid_sheet_layout_shift'])
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeTrue()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftExcelRow])
        ->and(bccomp((string) $outcome->telemetry['sheets']['ЛСР']['error_rate'], HybridExcelTrack::ESCALATION_ERROR_THRESHOLD, 6))->toBeLessThanOrEqual(0);
});

test('HybridExcelTrack эскалирует при смещённой строке нумерации или смене ширины сетки в середине листа', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering12 = array_map('strval', range(1, 12));
    $numbering10 = array_map('strval', range(1, 10));

    $track = new HybridExcelTrack(new AnalysisRepresentation);

    foreach ([[['', ...$numbering12], 'shifted_num_plus1.xlsx'], [$numbering10, 'changed_width_10.xlsx']] as [$midNumberingRow, $file]) {
        $rows = [$header, $numbering12];
        for ($i = 1; $i <= 58; $i++) {
            $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
        }
        $shiftExcelRow = count($rows) + 1;
        $rows[] = $midNumberingRow;
        for ($i = 59; $i <= 60; $i++) {
            $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
        }
        $totalsRowStart = count($rows);
        $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '12 000,00'];
        $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 640,00'];
        $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 640,00'];

        $outcome = $track->extractFromTextGrid(
            buildHybridLayoutShiftGrid($rows),
            buildHybridBim12Map(totalsRowStart: $totalsRowStart),
            filename: $file,
        );

        expect($outcome->escalated)->toBeTrue()
            ->and($outcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
            ->and($outcome->escalationTriggers)->toBe(['mid_sheet_layout_shift'])
            ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeTrue()
            ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftExcelRow])
            ->and($outcome->telemetry['sheets']['ЛСР']['error_rate'])->toBe('0.000000');
    }
});

test('HybridExcelTrack эскалирует при дивергентной вторичной таблице с переставленными колонками (<5% строк)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [$header, $numbering];
    for ($i = 1; $i <= 58; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    // Divergent secondary table mid-sheet (swapped total / qty / unit_price) affecting 2 rows (<5%)
    $shiftExcelRow = count($rows) + 1;
    $rows[] = ['№ п/п', 'Шифр', 'Наименование оборудования', 'Ед. изм.', 'Всего, руб', 'Количество', 'Цена за единицу'];
    $rows[] = ['1', 'ОБ-01', 'Насос 1', 'шт', '200,00', '1', '200,00'];
    $rows[] = ['2', 'ОБ-02', 'Насос 2', 'шт', '200,00', '1', '200,00'];

    $totalsRowStart = count($rows);
    $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '11 600,00'];
    $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 552,00'];
    $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 152,00'];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: $totalsRowStart),
        filename: 'divergent_secondary_table.xlsx',
    );

    expect($outcome->escalated)->toBeTrue()
        ->and($outcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($outcome->escalationTriggers)->toBe(['mid_sheet_layout_shift'])
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeTrue()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftExcelRow])
        ->and(bccomp((string) $outcome->telemetry['sheets']['ЛСР']['error_rate'], HybridExcelTrack::ESCALATION_ERROR_THRESHOLD, 6))->toBeLessThanOrEqual(0);
});

test('HybridExcelTrack не эскалирует на обычных разделах и наименованиях с ключевыми словами шапки', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [
        $header,
        $numbering,
        ['Раздел 1', '', 'Наименование работ, количество и цена всего оборудования'],
        ['1', 'ФЕР01-01', 'Наименование: монтаж, количество и цена всего комплекса', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        ['2', 'ФЕР01-02', 'Цена за единицу, количество и всего затрат по спецификации', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
        ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '2 500,00'],
        ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '550,00'],
        ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '3 050,00'],
    ];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: 5),
        filename: 'ordinary_keywords.xlsx',
    );

    expect($outcome->escalated)->toBeFalse()
        ->and($outcome->attachedResult)->not->toBeNull()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeFalse()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([])
        ->and($outcome->attachedResult['estimates'][0]['total_amount'])->toBe('3050.00');
});

test('HybridExcelTrack эскалирует при переходе БИМ -> РИМ в середине листа (P1 #1)', function (): void {
    $bimHeader = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'На ед. баз.', 'Коэффициенты', 'Всего в баз. ценах', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $rimHeader = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'На ед. баз.', 'Индекс ГОСР', 'На ед. в текущем ур. цен', 'Коэффициенты', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));

    $rows = [$bimHeader, $numbering];
    for ($i = 1; $i <= 58; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    $shiftExcelRow = count($rows) + 1;
    $rows[] = $rimHeader;
    $rows[] = ['59', 'ГЭСН16-01', 'Трубопровод', 'м', '1', '1', '1', '100,00', '2,00', '200,00', '1,00', '200,00'];
    $rows[] = ['60', 'ГЭСН16-02', 'Задвижка', 'шт', '1', '1', '1', '100,00', '2,00', '200,00', '1,00', '200,00'];

    $totalsRowStart = count($rows);
    $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '12 000,00'];
    $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 640,00'];
    $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 640,00'];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: $totalsRowStart),
        filename: 'bim_to_rim_mid_sheet.xlsx',
    );

    expect($outcome->escalated)->toBeTrue()
        ->and($outcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($outcome->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeTrue()
        ->and($outcome->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftExcelRow]);
});

test('HybridExcelTrack эскалирует при расширении нумерации 1..13 и смещении КС-2 1..8 (P1 #2)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering12 = array_map('strval', range(1, 12));
    $numbering13 = array_map('strval', range(1, 13));

    $rows = [$header, $numbering12];
    for ($i = 1; $i <= 58; $i++) {
        $rows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    $shiftExcelRow = count($rows) + 1;
    $rows[] = $numbering13;
    $rows[] = ['59', 'ФЕР01-59', 'Работа 59', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    $rows[] = ['60', 'ФЕР01-60', 'Работа 60', 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    $totalsRowStart = count($rows);
    $rows[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '12 000,00'];
    $rows[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '2 640,00'];
    $rows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '14 640,00'];

    $track = new HybridExcelTrack(new AnalysisRepresentation);
    $outcome13 = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows),
        buildHybridBim12Map(totalsRowStart: $totalsRowStart),
        filename: 'expanded_13col.xlsx',
    );

    expect($outcome13->escalated)->toBeTrue()
        ->and($outcome13->escalationTriggers)->toBe(['mid_sheet_layout_shift'])
        ->and($outcome13->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftExcelRow]);

    // KS-2 1..8 shifted mid-sheet
    $ks2Header = ['№ п/п', '№ поз. по смете', 'Наименование работ и затрат', 'Расценка', 'Ед. изм.', 'Количество', 'Цена за единицу', 'Стоимость, руб.'];
    $ks2Rows = [$ks2Header, array_map('strval', range(1, 8))];
    for ($i = 1; $i <= 30; $i++) {
        $ks2Rows[] = [(string) $i, (string) $i, "Работа {$i}", "ФЕР01-{$i}", 'шт', '1', '100,00', '100,00'];
    }
    $ks2ShiftRow = count($ks2Rows) + 1;
    $ks2Rows[] = ['', ...array_map('strval', range(1, 8))];
    $ks2Rows[] = ['31', '31', 'Работа 31', 'ФЕР01-31', 'шт', '1', '100,00', '100,00'];
    $ks2Totals = count($ks2Rows);
    $ks2Rows[] = ['', '', 'Итого без НДС', '', '', '', '', '3 100,00'];
    $ks2Rows[] = ['', '', 'НДС 22%', '', '', '', '', '682,00'];
    $ks2Rows[] = ['', '', 'Всего с НДС', '', '', '', '', '3 782,00'];

    $ks2Map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'КС-2',
            is_estimate_sheet: true,
            estimate_type: EstimateType::Act,
            form_variant: EstimateFormVariant::Ks2Okud0322005,
            calc_method: CalcMethod::BaseIndex,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 1,
            data_row_start: 2,
            data_row_end: $ks2Totals - 1,
            totals_row_start: $ks2Totals,
            columns: ColumnMapperColumns::fromPartial([
                'position_no' => 0,
                'estimate_position_no' => 1,
                'name' => 2,
                'code' => 3,
                'unit' => 4,
                'quantity' => 5,
                'unit_price_curr' => 6,
                'total_price_curr' => 7,
            ]),
            passport_cells: [],
        ),
    ]);

    $ks2Outcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($ks2Rows, sheetName: 'КС-2'),
        $ks2Map,
        filename: 'ks2_shifted_8col.xlsx',
    );

    expect($ks2Outcome->escalated)->toBeTrue()
        ->and($ks2Outcome->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($ks2Outcome->telemetry['sheets']['КС-2']['layout_shift_rows'])->toBe([$ks2ShiftRow]);
});

test('HybridExcelTrack эскалирует при 2-ячеечной подшапке (P1 #3), зазоре после data_row_end (P1 #4) и перестановке ВОР (P1 #5)', function (): void {
    $header = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $numbering = array_map('strval', range(1, 12));
    $track = new HybridExcelTrack(new AnalysisRepresentation);

    // P1 #3: 2-cell subheader swap (both "Всего, руб. / Цена за единицу" and short "Всего / На единицу")
    foreach ([['Всего, руб.', 'Цена за единицу'], ['Всего', 'На единицу']] as [$colH, $colJ]) {
        $rows3 = [$header, $numbering];
        for ($i = 1; $i <= 40; $i++) {
            $rows3[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
        }
        $shiftRow3 = count($rows3) + 1;
        $rows3[] = ['', '', '', '', '', '', '', $colH, '', $colJ, '', ''];
        $rows3[] = ['41', 'ФЕР01-41', 'Работа 41', 'шт', '2', '1', '2', '100,00', '', '50,00', '2,00', '200,00'];
        $totals3 = count($rows3);
        $rows3[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '8 200,00'];
        $rows3[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '1 804,00'];
        $rows3[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '10 004,00'];

        $outcome3 = $track->extractFromTextGrid(
            buildHybridLayoutShiftGrid($rows3),
            buildHybridBim12Map(totalsRowStart: $totals3),
            filename: 'two_cell_swap.xlsx',
        );
        expect($outcome3->escalated)->toBeTrue()
            ->and($outcome3->escalationTriggers)->toContain('mid_sheet_layout_shift')
            ->and($outcome3->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftRow3]);
    }

    // P1 #3b: 2-cell subheader swap under multi-row BIM header with merged "Стоимость в базисных ценах" across cols 8..10
    // (both repeated-text and standard OpenSpout/TextGrid anchor-only layout where $row[8]='' and $row[9]='')
    $multiTop3 = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Стоимость в базисных ценах', 'Стоимость в базисных ценах', 'Стоимость в базисных ценах', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $multiTop3Anchor = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', '', '', 'Стоимость в базисных ценах', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $multiSub3 = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На единицу', 'Коэффициенты', 'Всего', '', ''];
    $multiSub3SparseH = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', '', 'Коэффициенты', 'Всего', '', ''];

    $multiVariants3 = [
        [$multiTop3, $multiSub3, 'two_cell_swap_multirow.xlsx'],
        [$multiTop3Anchor, $multiSub3, 'two_cell_swap_multirow_anchor.xlsx'],
        [$multiTop3Anchor, $multiSub3SparseH, 'two_cell_swap_multirow_anchor_sparse.xlsx'],
    ];

    foreach ($multiVariants3 as [$topRow3, $subRow3, $filename3]) {
        $rows3Multi = [$topRow3, $subRow3, $numbering];
        for ($i = 1; $i <= 40; $i++) {
            $rows3Multi[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
        }
        $shiftRow3Multi = count($rows3Multi) + 1;
        $rows3Multi[] = ['', '', '', '', '', '', '', 'Всего', '', 'На единицу', '', ''];
        $rows3Multi[] = ['41', 'ФЕР01-41', 'Работа 41', 'шт', '2', '1', '2', '100,00', '', '50,00', '2,00', '200,00'];
        $totals3Multi = count($rows3Multi);
        $rows3Multi[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '8 200,00'];
        $rows3Multi[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '1 804,00'];
        $rows3Multi[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '10 004,00'];

        $outcome3Multi = $track->extractFromTextGrid(
            buildHybridLayoutShiftGrid($rows3Multi),
            buildHybridBim12Map(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3, totalsRowStart: $totals3Multi),
            filename: $filename3,
        );
        expect($outcome3Multi->escalated)->toBeTrue()
            ->and($outcome3Multi->escalationTriggers)->toContain('mid_sheet_layout_shift')
            ->and($outcome3Multi->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftRow3Multi]);
    }

    // P1 #4: Secondary table in gap between data_row_end and totals_row_start
    $rows4 = [$header, $numbering];
    for ($i = 1; $i <= 40; $i++) {
        $rows4[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", 'шт', '1', '1', '1', '100,00', '', '100,00', '2,00', '200,00'];
    }
    $dataRowEnd4 = count($rows4) - 1;
    $shiftRow4 = count($rows4) + 1;
    $rows4[] = ['№ п/п', 'Шифр', 'Наименование оборудования', 'Ед. изм.', 'Всего, руб', 'Количество', 'Цена за единицу'];
    $rows4[] = ['41', 'ОБ-01', 'Насос', 'шт', '200,00', '1', '200,00'];
    $totals4 = count($rows4);
    $rows4[] = ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '8 000,00'];
    $rows4[] = ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '1 760,00'];
    $rows4[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '9 760,00'];

    $map4 = new ColumnMapperOutput([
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
            data_row_end: $dataRowEnd4,
            totals_row_start: $totals4,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [],
        ),
    ]);
    $outcome4 = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($rows4),
        $map4,
        filename: 'data_end_gap.xlsx',
    );
    expect($outcome4->escalated)->toBeTrue()
        ->and($outcome4->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($outcome4->telemetry['sheets']['ЛСР']['layout_shift_rows'])->toBe([$shiftRow4]);

    // P1 #5: VOR swaps quantity (D) <-> qty_formula (E)
    $vorRows = [
        ['№ п/п', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Формула расчёта', 'Ссылка на чертежи'],
        ['1', 'Кладка стен', 'м3', '12,5', '5*2,5', 'АР-01'],
        ['№ п/п', 'Наименование работ и затрат', 'Ед. изм.', 'Формула расчёта', 'Количество', 'Ссылка на чертежи'],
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
    $outcome5 = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($vorRows, sheetName: 'ВОР'),
        $vorMap,
        filename: 'vor_qty_formula_swap.xlsx',
    );
    expect($outcome5->escalated)->toBeTrue()
        ->and($outcome5->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($outcome5->telemetry['sheets']['ВОР']['layout_shift_rows'])->toBe([3]);
});

test('HybridExcelTrack не эскалирует на валидных многострочных шапках (P2 #6) и эскалирует при swap гр. 6/7 МДС 81-35 (P2 #7)', function (): void {
    $track = new HybridExcelTrack(new AnalysisRepresentation);

    // P2 #6a: valid multi-row BIM header with "На единицу" in col 5
    $bimRow1 = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimRow2 = ['', '', '', '', 'На единицу', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На единицу', 'Коэффициенты', 'Всего', '', ''];
    $bimRow1Variant = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', 'Количество', 'Количество', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Сметная стоимость в базисном уровне цен', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimRows = [
        $bimRow1,
        $bimRow2,
        array_map('strval', range(1, 12)),
        ['1', 'ФЕР01-01', 'Работа 1', 'шт', '2', '1', '2', '100,00', '', '200,00', '5,00', '1 000,00'],
        $bimRow1Variant,
        $bimRow2,
        array_map('strval', range(1, 12)),
        ['2', 'ФЕР01-02', 'Работа 2', 'шт', '3', '1', '3', '100,00', '', '300,00', '5,00', '1 500,00'],
        ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '2 500,00'],
        ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '550,00'],
        ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '3 050,00'],
    ];
    $bimOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($bimRows),
        buildHybridBim12Map(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3, totalsRowStart: 8),
        filename: 'valid_multirow_bim.xlsx',
    );
    expect($bimOutcome->escalated)->toBeFalse()
        ->and($bimOutcome->escalationTriggers)->toBe([])
        ->and($bimOutcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeFalse();

    // P2 #6a reverse: reversed ordering of valid multi-row BIM headers ("Баз. цена на ед." / "На ед." initial -> "На единицу" repeated)
    $bimRow2Verbose = ['', '', '', '', 'На единицу измерения', 'Коэф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'];
    $bimRow2Short = ['', '', '', '', 'На ед.', 'Коэффициенты', 'Всего с учетом коэффициентов', 'На ед.', 'Коэффициенты', 'Всего', '', ''];

    foreach ([[$bimRow2Verbose, $bimRow2], [$bimRow2Short, $bimRow2], [$bimRow2, $bimRow2Short]] as [$initSub, $repSub]) {
        $bimRevRows = $bimRows;
        $bimRevRows[1] = $initSub;
        $bimRevRows[5] = $repSub;

        $bimRevOutcome = $track->extractFromTextGrid(
            buildHybridLayoutShiftGrid($bimRevRows),
            buildHybridBim12Map(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3, totalsRowStart: 8),
            filename: 'valid_multirow_bim_reverse.xlsx',
        );
        expect($bimRevOutcome->escalated)->toBeFalse()
            ->and($bimRevOutcome->escalationTriggers)->toBe([])
            ->and($bimRevOutcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeFalse();
    }

    // P2 #6a anchor-only merged parent variant: standard OpenSpout/TextGrid layout
    $bimAnchorRows = $bimRows;
    $bimAnchorRows[0] = ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'Количество', '', '', 'Сметная стоимость в базисном уровне цен', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimAnchorRows[4] = ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Количество', '', '', 'Сметная стоимость в базисном уровне цен', '', '', 'Индекс пересчета', 'Всего в текущем уровне цен'];
    $bimAnchorOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($bimAnchorRows),
        buildHybridBim12Map(headerRowStart: 0, headerRowEnd: 2, dataRowStart: 3, totalsRowStart: 8),
        filename: 'valid_multirow_bim_anchor.xlsx',
    );
    expect($bimAnchorOutcome->escalated)->toBeFalse()
        ->and($bimAnchorOutcome->escalationTriggers)->toBe([])
        ->and($bimAnchorOutcome->telemetry['sheets']['ЛСР']['layout_shift_detected'])->toBeFalse();

    // P2 #6b: valid multi-row MDS 81-35 header with "Наименование работ и затрат" + merged "Общая стоимость"
    $mdsRow1 = ['№ п/п', 'Шифр', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость единицы', 'Стоимость единицы', 'Стоимость единицы', 'Общая стоимость', 'Общая стоимость', 'Общая стоимость', 'Затраты труда'];
    $mdsRow2 = ['', '', '', '', 'Всего', 'Эксплуатация машин', 'Оплата труда', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];
    $mdsRow1Variant = ['№ п/п', 'Шифр', 'Наименование работ и затрат', 'Количество и ед. изм.', 'Стоимость единицы', 'Стоимость единицы', 'Стоимость единицы', 'Общая стоимость', 'Общая стоимость', 'Общая стоимость', 'Затраты труда'];
    $mdsRows = [
        $mdsRow1,
        $mdsRow2,
        array_map('strval', range(1, 11)),
        ['1', 'ФЕР01-01', 'Работа 1', '10 м3', '100,00', '30,00', '50,00', '1 000,00', '500,00', '300,00', '12,5'],
        $mdsRow1Variant,
        $mdsRow2,
        array_map('strval', range(1, 11)),
        ['2', 'ФЕР01-02', 'Работа 2', '5 м3', '100,00', '30,00', '50,00', '500,00', '250,00', '150,00', '6,0'],
        ['', '', 'Итого без НДС', '', '', '', '', '1 500,00', '', '', ''],
        ['', '', 'НДС 22%', '', '', '', '', '330,00', '', '', ''],
        ['', '', 'Всего по смете с НДС', '', '', '', '', '1 830,00', '', '', ''],
    ];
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
            data_row_end: 7,
            totals_row_start: 8,
            columns: ColumnMapperColumns::forMds8135_11Col(),
            passport_cells: [],
        ),
    ]);
    $mdsValidOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($mdsRows, sheetName: 'МДС'),
        $mdsMap,
        filename: 'valid_multirow_mds.xlsx',
    );
    expect($mdsValidOutcome->escalated)->toBeFalse()
        ->and($mdsValidOutcome->escalationTriggers)->toBe([])
        ->and($mdsValidOutcome->telemetry['sheets']['МДС']['layout_shift_detected'])->toBeFalse();

    // P2 #6b anchor-only merged parent variant for MDS 81-35
    $mdsAnchorRows = $mdsRows;
    $mdsAnchorRows[0] = ['№ п/п', 'Шифр', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость единицы', '', '', 'Общая стоимость', '', '', 'Затраты труда'];
    $mdsAnchorRows[4] = ['№ п/п', 'Шифр', 'Наименование работ и затрат', 'Количество и ед. изм.', 'Стоимость единицы', '', '', 'Общая стоимость', '', '', 'Затраты труда'];
    $mdsAnchorValidOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($mdsAnchorRows, sheetName: 'МДС'),
        $mdsMap,
        filename: 'valid_multirow_mds_anchor.xlsx',
    );
    expect($mdsAnchorValidOutcome->escalated)->toBeFalse()
        ->and($mdsAnchorValidOutcome->escalationTriggers)->toBe([])
        ->and($mdsAnchorValidOutcome->telemetry['sheets']['МДС']['layout_shift_detected'])->toBeFalse();

    // P2 #7: MDS 81-35 mid-sheet col 6 <-> col 7 swap (ОТ <-> ЭМ) MUST escalate
    $mdsSwappedRows = [
        $mdsRow1,
        $mdsRow2,
        array_map('strval', range(1, 11)),
        ['1', 'ФЕР01-01', 'Работа 1', '10 м3', '100,00', '30,00', '50,00', '1 000,00', '500,00', '300,00', '12,5'],
        ['', '', '', '', '', 'Оплата труда', 'Эксплуатация машин', '', '', '', ''],
        ['2', 'ФЕР01-02', 'Работа 2', '5 м3', '100,00', '50,00', '30,00', '500,00', '250,00', '150,00', '6,0'],
        ['', '', 'Итого без НДС', '', '', '', '', '1 500,00', '', '', ''],
        ['', '', 'НДС 22%', '', '', '', '', '330,00', '', '', ''],
        ['', '', 'Всего по смете с НДС', '', '', '', '', '1 830,00', '', '', ''],
    ];
    $mdsSwapMap = new ColumnMapperOutput([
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
            data_row_end: 5,
            totals_row_start: 6,
            columns: ColumnMapperColumns::forMds8135_11Col(),
            passport_cells: [],
        ),
    ]);
    $mdsSwapOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($mdsSwappedRows, sheetName: 'МДС'),
        $mdsSwapMap,
        filename: 'mds_col6_col7_swap_mid_sheet.xlsx',
    );
    expect($mdsSwapOutcome->escalated)->toBeTrue()
        ->and($mdsSwapOutcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($mdsSwapOutcome->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($mdsSwapOutcome->telemetry['sheets']['МДС']['layout_shift_rows'])->toBe([5]);

    // P2 #7 reverse (long 20+ row sheet): initial col 6 = "З/п рабочих", col 7 = "В т.ч. ЗПМ" swapping mid-sheet to "В т.ч. ЗПМ" / "З/п рабочих" MUST escalate
    $mdsRow2ZpmSwapped = ['', '', '', '', 'Всего', 'З/п рабочих', 'В т.ч. ЗПМ', 'Всего', 'Оплата труда', 'Эксплуатация машин', 'чел.-ч'];
    $mdsLongReverseRows = [
        $mdsRow1,
        $mdsRow2ZpmSwapped,
        array_map('strval', range(1, 11)),
    ];
    for ($i = 1; $i <= 20; $i++) {
        $mdsLongReverseRows[] = [(string) $i, "ФЕР01-{$i}", "Работа {$i}", '10 м3', '100,00', '50,00', '30,00', '1 000,00', '500,00', '300,00', '12,5'];
    }
    $mdsLongShiftRow = count($mdsLongReverseRows) + 1;
    $mdsLongReverseRows[] = ['', '', '', '', '', 'В т.ч. ЗПМ', 'З/п рабочих', '', '', '', ''];
    $mdsLongReverseRows[] = ['21', 'ФЕР01-21', 'Работа 21', '5 м3', '100,00', '30,00', '50,00', '500,00', '250,00', '150,00', '6,0'];
    $mdsLongTotals = count($mdsLongReverseRows);
    $mdsLongReverseRows[] = ['', '', 'Итого без НДС', '', '', '', '', '20 500,00', '', '', ''];
    $mdsLongReverseRows[] = ['', '', 'НДС 22%', '', '', '', '', '4 510,00', '', '', ''];
    $mdsLongReverseRows[] = ['', '', 'Всего по смете с НДС', '', '', '', '', '25 010,00', '', '', ''];

    $mdsLongReverseMap = new ColumnMapperOutput([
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
            data_row_end: $mdsLongTotals - 1,
            totals_row_start: $mdsLongTotals,
            columns: ColumnMapperColumns::forMds8135_11Col(),
            passport_cells: [],
        ),
    ]);
    $mdsLongReverseOutcome = $track->extractFromTextGrid(
        buildHybridLayoutShiftGrid($mdsLongReverseRows, sheetName: 'МДС'),
        $mdsLongReverseMap,
        filename: 'mds_zpm_reverse_long.xlsx',
    );
    expect($mdsLongReverseOutcome->escalated)->toBeTrue()
        ->and($mdsLongReverseOutcome->escalationReason)->toBe(HybridExcelTrack::ESCALATION_REASON)
        ->and($mdsLongReverseOutcome->escalationTriggers)->toContain('mid_sheet_layout_shift')
        ->and($mdsLongReverseOutcome->telemetry['sheets']['МДС']['layout_shift_rows'])->toBe([$mdsLongShiftRow]);
});
