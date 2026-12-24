<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperPassportCell;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\ClassificationRules;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\ParsingDictionaries;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Extraction\Spreadsheet\Input\TextGridCodec;
use App\Services\Procurement\Extraction\Spreadsheet\WorkbookParser;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\ODS\Writer as OdsWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as PhpSpreadsheetXlsxWriter;
use Tests\Fixtures\Procurement\Extraction\CompletenessFixture;

/** @param list<list<null|float|int|string>> $rows */
function estimateSpreadsheet(array $rows, string $extension): string
{
    $base = tempnam(sys_get_temp_dir(), 'estimate_sheet_');
    if ($base === false) {
        throw new RuntimeException('Не удалось создать временный файл.');
    }

    unlink($base);
    $path = $base.'.'.$extension;
    $writer = $extension === 'ods' ? new OdsWriter : new XlsxWriter;
    $writer->openToFile($path);

    try {
        foreach ($rows as $values) {
            $writer->addRow(Row::fromValues($values));
        }
    } finally {
        $writer->close();
    }

    return $path;
}

test('разбирает 12-графку БИМ (Прил. 2 421/пр) без PR-1 хардкода с BCMath, ресурсами, многострочным именем и итогами 2026', function (): void {
    $path = estimateSpreadsheet([
        ['Локальный сметный расчет № ЛСР-01'],
        ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'Кол-во на ед.', 'Коэфф.', 'Кол-во всего', 'Баз. цена на ед.', 'Коэффициенты', 'Всего в баз. ценах', 'Индексы', 'Всего в текущем уровне цен'],
        range(1, 12),
        ['Раздел 1', '', 'Земляные работы'],
        ['Подраздел 1.1', '', 'Разработка котлована'],
        // qty=2, unit_base=1 000,00, cost_coeff=1,15 -> total_base=2 300,00; index=8,50 -> total_curr=19 550,00
        [1, 'ФЕР01-01-001', 'Разработка грунта экскаватором', '100 м3', '2', '1', '2', "1\u{00A0}000,00", '1,15', '2 300,00', '8,50', '19 550,00'],
        // Multi-line wrapped continuation of item 1 name
        ['', '', 'с погрузкой на автомобили-самосвалы'],
        // Resource sub-row (material)
        ['', '04.1.02.05', 'Песок строительный', 'м3', '', '', '10', '150,00', '', '1 500,00', '2,00', '3 000,00'],
        // Equipment sub-row
        ['', 'ОБ-01', 'Насосное оборудование дренажное', 'шт', '', '', '1', '', '', '', '', '12 000,00'],
        // Deductible sub-row (negative quantity/amount)
        ['', '01.1.01', 'Исключение: грунт обратной засыпки', 'м3', '', '', '-2', '100,00', '', '-200,00', '2,00', '-400,00'],
        // Cost element
        ['', '', 'Накладные расходы 85%', '', '', '', '', '', '', '', '', '4 200,00'],
        // Item 2 with intentional arithmetic discrepancy (3 * 100 = 300 != 315)
        [2, 'ФЕР01-02-001', 'Вывоз грунта', 'м3', '3', '1', '3', '100,00', '', '315,00', '2,00', '630,00'],
        ['', '', 'Итого по разделу 1', '', '', '', '', '', '', '', '', '20 180,00'],
        ['', '', 'Итого без НДС', '', '', '', '', '', '', '', '', '20 180,00'],
        ['', '', 'НДС 22%', '', '', '', '', '', '', '', '', '4 439,60'],
        ['', '', 'Всего по смете с НДС', '', '', '', '', '', '', '', '', '24 619,60'],
        ['', '', 'Возвратные суммы', '', '', '', '', '', '', '', '', '500,00'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['grid'])->toBe('order_421_12')
            ->and($result['requires_header_fallback'])->toBeFalse()
            ->and($result['sections'])->toHaveCount(1)
            ->and($result['sections'][0]['name'])->toBe('Земляные работы')
            ->and($result['subsections'])->toHaveCount(1)
            ->and($result['subsections'][0]['name'])->toBe('Разработка котлована')
            ->and($result['items'])->toHaveCount(2)
            ->and($result['items'][0]['code'])->toBe('ФЕР01-01-001')
            ->and($result['items'][0]['name'])->toBe('Разработка грунта экскаватором с погрузкой на автомобили-самосвалы')
            ->and($result['items'][0]['quantity'])->toBe('2')
            ->and($result['items'][0]['unit_price_base'])->toBe('1000.00')
            ->and($result['items'][0]['cost_coefficients'])->toBe('1.15')
            ->and($result['items'][0]['total_price_base'])->toBe('2300.00')
            ->and($result['items'][0]['index_value'])->toBe('8.50')
            ->and($result['items'][0]['total_price_curr'])->toBe('19550.00')
            ->and($result['items'][0]['resources'])->toHaveCount(4)
            ->and($result['items'][0]['resources'][0]['resource_type'])->toBe('material')
            ->and($result['items'][0]['resources'][1]['resource_type'])->toBe('equipment')
            ->and($result['items'][0]['resources'][2]['is_deductible'])->toBeTrue()
            ->and($result['items'][0]['cost_elements'][0]['name'])->toBe('Накладные расходы 85%')
            ->and($result['items'][0]['resources'][3])->toMatchArray(['price_curr' => null, 'amount' => '4200.00'])
            ->and($result['anomalous_ranges'])->toBe([12])
            ->and($result['totals'])->toHaveCount(5)
            ->and(array_column($result['totals'], 'total_kind'))->toBe([
                TotalKind::SubtotalNoVat->value,
                TotalKind::SubtotalNoVat->value,
                TotalKind::Vat->value,
                TotalKind::GrandTotal->value,
                TotalKind::ReturnableInformational->value,
            ])
            ->and($result['totals'][2]['rate'])->toBe('22');
    } finally {
        @unlink($path);
    }
});

test('разбирает 12-графку РИМ (Прил. 3 421/пр) с индексами ГОСР в гр. 9 и текущей ценой за ед. в гр. 10', function (): void {
    $path = estimateSpreadsheet([
        ['Локальный сметный расчет (РИМ)'],
        ['№ п/п', 'Обоснование', 'Наименование работ и затрат', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего', 'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен'],
        range(1, 12),
        ['Раздел 1', '', 'Монолитные конструкции'],
        // RIM: qty=10, unit_base=100, index(col9)=2.50 -> unit_curr(col10)=250, coeff(col11)=1.10 -> total_curr(col12)=2750
        [1, 'ГЭСН06-01-001', 'Устройство монолитных фундаментов', 'м3', '10', '1', '10', '100,00', '2,50', '250,00', '1,10', '2 750,00'],
        // Scientific notation cell value normalized before BCMath (1.0E+02 = 100)
        [2, 'ГЭСН06-01-002', 'Бетонирование стен', 'м3', '1.0E+02', '1', '1.0E+02', '50,00', '3,00', '150,00', '', '1.5E+04'],
        ['', '', 'Всего по смете', '', '', '', '', '', '', '', '', '17 750,00'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['grid'])->toBe('order_421_12_rim')
            ->and($result['sheets'][0]['form_variant'])->toBe(EstimateFormVariant::Rim421_12Col->value)
            ->and($result['sheets'][0]['calc_method'])->toBe(CalcMethod::ResourceIndex->value)
            ->and($result['anomalous_ranges'])->toBe([])
            ->and($result['items'])->toHaveCount(2)
            ->and($result['items'][0]['index_value'])->toBe('2.50')
            ->and($result['items'][0]['unit_price_curr'])->toBe('250.00')
            ->and($result['items'][0]['cost_coefficients'])->toBe('1.10')
            ->and($result['items'][0]['total_price_curr'])->toBe('2750.00')
            ->and($result['items'][1]['quantity'])->toBe('100')
            ->and($result['items'][1]['total_price_curr'])->toBe('15000');
    } finally {
        @unlink($path);
    }
});

test('разбирает 11-графку МДС 81-35 в файле ODS с совмещённой гр. 4, 2-этажными ячейками и перестановкой гр. 6/7', function (): void {
    $path = estimateSpreadsheet([
        ['Локальный сметный расчёт (МДС 81-35)'],
        ['№ п/п', 'Шифр', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость ед., руб.', 'Стоимость ед., руб.', 'Стоимость ед., руб.', 'Общая стоимость, руб.', 'Общая стоимость, руб.', 'Общая стоимость, руб.', 'Затраты труда рабочих, чел.-ч'],
        ['', '', '', '', 'всего', 'оплаты труда', 'эксплуатации машин / в т.ч. ОТм', 'всего', 'оплаты труда', 'эксплуатации машин / в т.ч. ОТм', 'на ед. / всего'],
        range(1, 11),
        ['Раздел 1', '', 'Монтаж'],
        [1, 'ТЕР01', 'Монтаж оборудования', "2,5\n100 м2", '100,00', '40,00', "60,00\n15,00", '250,00', '100,00', "150,00\n37,50", "12,0\n30,0"],
        ['', '', 'Всего по смете', '', '', '', '', '250,00', '', '', ''],
    ], 'ods');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'ods');

        expect($result['grid'])->toBe('mds_81_35_11')
            ->and($result['sheets'][0]['mds_cols6_col7_swapped'])->toBeTrue()
            ->and($result['sections'][0]['name'])->toBe('Монтаж')
            ->and($result['items'][0]['quantity'])->toBe('2.5')
            ->and($result['items'][0]['unit'])->toBe('100 м2')
            ->and($result['items'][0]['unit_price_base'])->toBe('100.00')
            ->and($result['items'][0]['total_price_base'])->toBe('250.00')
            ->and($result['items'][0]['labor_hours'])->toBe('30.0')
            ->and($result['items'][0]['mds_breakdown'])->toBe([
                'unit_labor' => '40.00',
                'unit_machines' => '60.00',
                'unit_machinist_salary' => '15.00',
                'total_labor' => '100.00',
                'total_machines' => '150.00',
                'total_machinist_salary' => '37.50',
            ])
            ->and($result['totals'][0]['amount'])->toBe('250.00')
            ->and($result['anomalous_ranges'])->toBe([]);
    } finally {
        @unlink($path);
    }
});

test('распознаёт 10-графку ресурсного метода 421/пр после пустых строк', function (): void {
    $path = estimateSpreadsheet([
        [],
        ['Ресурсная локальная смета'],
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Цена текущ.', 'Коэф. стоим.', 'Всего текущ.'],
        range(1, 10),
        [1, 'ГЭСН01', 'Работа по монтажу', 'м2', '4', '1', '4', '125,00', '1', '500,00'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['grid'])->toBe('order_421_resource_10')
            ->and($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['row'])->toBe(5)
            ->and($result['items'][0]['quantity'])->toBe('4')
            ->and($result['items'][0]['unit_price_curr'])->toBe('125.00')
            ->and($result['items'][0]['total_price_curr'])->toBe('500.00')
            ->and($result['anomalous_ranges'])->toBe([]);
    } finally {
        @unlink($path);
    }
});

test('возвращает только 40 строк образца для нестандартной таблицы без ColumnMapperOutput', function (): void {
    $rows = [];
    for ($index = 1; $index <= 45; $index++) {
        $rows[] = ["Коммерческая строка {$index}"];
    }

    $path = estimateSpreadsheet($rows, 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['grid'])->toBeNull()
            ->and($result['requires_header_fallback'])->toBeTrue()
            ->and($result['header_sample_rows'])->toBe(array_slice($rows, 0, 40))
            ->and($result['items'])->toBe([])
            ->and($result['totals'])->toBe([]);
    } finally {
        @unlink($path);
    }
});

test('не считает расхождение ровно в 5 копеек аномалией, но фиксирует ошибки формул (#REF!, #DIV/0!)', function (): void {
    $path = estimateSpreadsheet([
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
        [1, 'ФЕР01', 'Работа в допуске', 'шт', '1', '1', '1', '10,00', '', '10,05', '1', '10,05'],
        [2, 'ФЕР02', 'Работа с битой формулой', 'шт', '2', '1', '2', '10,00', '', '#REF!', '1', '#DIV/0!'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['anomalous_ranges'])->toBe([4]);
    } finally {
        @unlink($path);
    }
});

test('не принимает позицию с названием материала за подчинённый ресурс', function (): void {
    $path = estimateSpreadsheet([
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
        [1, 'ФЕР01', 'Материалы для монтажа', 'шт', '2', '1', '2', '5,00', '', '10,00', '1', '10,00'],
        ['', 'М-1', 'Кабель силовой', 'м', '', '', '3', '1,00', '', '3,00', '1', '3,00'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['name'])->toBe('Материалы для монтажа')
            ->and($result['items'][0]['resources'])->toHaveCount(1)
            ->and($result['items'][0]['resources'][0]['name'])->toBe('Кабель силовой');
    } finally {
        @unlink($path);
    }
});

test('отклоняет потоковый путь, повреждённый XLSX и небезопасный ODS (XlsxResourceGuard для ODS)', function (): void {
    $badPath = tempnam(sys_get_temp_dir(), 'estimate_bad_');
    $xxeOds = tempnam(sys_get_temp_dir(), 'estimate_xxe_').'.ods';

    if ($badPath === false) {
        throw new RuntimeException('Не удалось создать временный файл.');
    }

    try {
        file_put_contents($badPath, 'broken');

        $zip = new ZipArchive;
        $zip->open($xxeOds, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('content.xml', '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><office:document-content/>');
        $zip->close();

        $parser = new DeterministicSpreadsheetEstimateParser;

        expect(fn () => $parser->parse('phar://'.$badPath, 'xlsx'))->toThrow(RuntimeException::class)
            ->and(fn () => $parser->parse($badPath, 'xlsx'))->toThrow(RuntimeException::class)
            ->and(fn () => $parser->parse($badPath, 'ods'))->toThrow(RuntimeException::class)
            ->and(fn () => $parser->parse($xxeOds, 'ods'))->toThrow(RuntimeException::class);
    } finally {
        @unlink($badPath);
        @unlink($xxeOds);
    }
});

test('применяет 2-ступенчатую фильтрацию листов: пропускает служебные/скрытые и сохраняет Smeta.ru Source fallback', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'smeta_filter_').'.xlsx';
    $spreadsheet = new Spreadsheet;

    $serviceSheet = $spreadsheet->getActiveSheet();
    $serviceSheet->setTitle('RV_DATA');
    $serviceSheet->fromArray([['Service param', '123']]);

    $hiddenJunk = $spreadsheet->createSheet();
    $hiddenJunk->setTitle('HiddenJunk');
    $hiddenJunk->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    $hiddenJunk->fromArray([['Junk', '999']]);

    $smetaSource = $spreadsheet->createSheet();
    $smetaSource->setTitle('Source');
    $smetaSource->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);
    $smetaSource->fromArray([
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
        [1, 'ФЕР01', 'Работа из скрытого листа Smeta.ru', 'шт', '2', '1', '2', '50,00', '', '100,00', '3,00', '300,00'],
    ]);

    (new PhpSpreadsheetXlsxWriter($spreadsheet))->save($path);

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['preserved_smeta_ru_fallback'])->toBeTrue()
            ->and($result['hidden_structured_sheets'])->toBe(['Source'])
            ->and($result['filtered_service_sheets'])->toContain('RV_DATA', 'HiddenJunk')
            ->and($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['sheet'])->toBe('Source')
            ->and($result['items'][0]['total_price_curr'])->toBe('300.00');
    } finally {
        @unlink($path);
    }
});

test('контролирует потолок строк листа, deadline и ПК РИК 250-символьное префиксное сравнение', function (): void {
    $rows = [
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
    ];
    for ($i = 1; $i <= 10; $i++) {
        $rows[] = [$i, "ФЕР0{$i}", "Позиция {$i}", 'шт', '1', '1', '1', '100', '', '100', '2', '200'];
    }
    $path = estimateSpreadsheet($rows, 'xlsx');

    try {
        $parser = new DeterministicSpreadsheetEstimateParser;
        $capped = $parser->parse($path, 'xlsx', maxRowsPerSheet: 5);

        expect($capped['row_limit_exceeded'])->toBeTrue()
            ->and(count($capped['items']))->toBeLessThan(10);

        // Deadline enforcement check (at row 500 interval)
        $bigLines = ['## SHEET: ЛСР', '[sheet:1:row:1]', "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tВсего\tБаз.\tКоэфф.\tВсего баз.\tИндекс\tВсего тек."];
        for ($r = 2; $r <= 600; $r++) {
            $bigLines[] = "[sheet:1:row:{$r}]";
            $bigLines[] = "{$r}\t{$r}\tФЕР\tРабота {$r}\tшт\t1\t1\t1\t10\t\t10\t2\t20";
        }
        $bigGrid = implode("\n", $bigLines);

        expect(fn () => $parser->parseTextGrid($bigGrid, deadlineAt: microtime(true) - 1.0))
            ->toThrow(OperationBudgetExceeded::class);

        // ПК «РИК» 255-char truncation prefix match
        $prefix250 = str_repeat('А', 250);
        expect(DeterministicSpreadsheetEstimateParser::namesMatchRikPrefix($prefix250.'БВГДЕЖ', $prefix250.'12345'))->toBeTrue()
            ->and(DeterministicSpreadsheetEstimateParser::namesMatchRikPrefix('Короткое имя А', 'Короткое имя Б'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

test('читает произвольные 0-based колонки через ColumnMapperOutput v2 без хардкода смещений', function (): void {
    // Non-standard commercial layout: col 0=code, col 1=name, col 2=unit, col 3=quantity, col 4=unit_price_curr, col 5=total_price_curr
    $grid = implode("\n", [
        '## SHEET: КП',
        '[sheet:1:row:1]',
        "1\tАртикул\tПозиция\tЕд.\tКол-во\tЦена\tСумма",
        '[sheet:1:row:2]',
        "2\tКП-01\tМонтаж светильника\tшт\t5\t1 200,50\t6 002,50",
        '[sheet:1:row:3]',
        "3\t\tИтого без НДС\t\t\t\t6 002,50",
        '[sheet:1:row:4]',
        "4\t\tНДС 22%\t\t\t\t1 320,55",
        '[sheet:1:row:5]',
        "5\t\tВсего с НДС\t\t\t\t7 323,05",
    ]);

    $map = new ColumnMapperOutput([
        new ColumnMapperSheet(
            sheet_name: 'КП',
            is_estimate_sheet: true,
            estimate_type: EstimateType::CommercialProposal,
            form_variant: EstimateFormVariant::CommercialFreeform,
            calc_method: CalcMethod::Resource,
            unit_scale_rub: 1,
            header_row_start: 0,
            header_row_end: 0,
            data_row_start: 1,
            data_row_end: 1,
            totals_row_start: 2,
            columns: ColumnMapperColumns::fromPartial([
                'code' => 0,
                'name' => 1,
                'unit' => 2,
                'quantity' => 3,
                'unit_price_curr' => 4,
                'total_price_curr' => 5,
            ]),
            passport_cells: [
                new ColumnMapperPassportCell('estimate_number', 'КП-2026-01'),
            ],
        ),
    ]);

    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid, $map);

    expect($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['code'])->toBe('КП-01')
        ->and($result['items'][0]['quantity'])->toBe('5')
        ->and($result['items'][0]['unit_price_curr'])->toBe('1200.50')
        ->and($result['items'][0]['total_price_curr'])->toBe('6002.50')
        ->and($result['anomalous_ranges'])->toBe([])
        ->and($result['totals'])->toHaveCount(3)
        ->and($result['totals'][1]['total_kind'])->toBe(TotalKind::Vat->value)
        ->and($result['totals'][1]['rate'])->toBe('22')
        ->and($result['totals'][2]['total_kind'])->toBe(TotalKind::GrandTotal->value)
        ->and($result['totals'][2]['amount'])->toBe('7323.05');
});

test('разбирает каноническую 12-графку БИМ (qty=2, гр.9-12 = 100, 3, 300, 600) без ложных аномалий', function (): void {
    $path = estimateSpreadsheet([
        ['№ п/п', 'Обоснование', 'Наименование', 'Ед. изм.', 'На ед.', 'Коэф.', 'Кол-во', 'Коэф. стоим.', 'Баз. цена на ед.', 'Индекс', 'Тек. цена на ед.', 'Всего в текущем ур. цен'],
        range(1, 12),
        [1, 'ФЕР01-01', 'Монтаж рамы', 'т', '2', '1', '2', '', '100,00', '3,00', '300,00', '600,00'],
    ], 'xlsx');

    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');

        expect($result['grid'])->toBe('order_421_12')
            ->and($result['sheets'][0]['form_variant'])->toBe(EstimateFormVariant::Bim421_12Col->value)
            ->and($result['anomalous_ranges'])->toBe([])
            ->and($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['unit_price_base'])->toBe('100.00')
            ->and($result['items'][0]['index_value'])->toBe('3.00')
            ->and($result['items'][0]['unit_price_curr'])->toBe('300.00')
            ->and($result['items'][0]['total_price_curr'])->toBe('600.00');
    } finally {
        @unlink($path);
    }
});

test('сохраняет многострочные ячейки МДС 81-35 в TextGridRenderer и decodeTextGridSheets без сдвига колонок и разбиения строки 5', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'mds_multiline_').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('ЛСР-МДС');
    $sheet->fromArray([
        ['№ п/п', 'Шифр', 'Наименование работ', 'Количество и ед. изм.', 'Стоимость ед., руб. | всего', 'Стоимость ед., руб. | ЭМ / ЗПМ', 'Стоимость ед., руб. | ОТ', 'Общая стоимость, руб. | всего', 'Общая стоимость, руб. | ОТ', 'Общая стоимость, руб. | ЭМ / ЗПМ', 'Затраты труда, чел.-ч'],
        range(1, 11),
        ['Раздел 1', '', 'Монтажные работы'],
        [1, 'ТЕР01', "Монтаж\nоборудования\nщитового", "2,5\n100 м2", '100,00', "60,00\n15,00", '40,00', '250,00', '100,00', "150,00\n37,50", "12,0\n30,0"],
    ]);
    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    try {
        $renderer = new TextGridRenderer(new XlsxResourceGuard);
        $rendered = $renderer->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse();

        $map = new ColumnMapperOutput([
            new ColumnMapperSheet('ЛСР-МДС', true, EstimateType::LocalEstimate, EstimateFormVariant::Mds8135_11Col, CalcMethod::BaseIndex, 1, 0, 1, 2, 3, null, ColumnMapperColumns::forMds8135_11Col(), []),
        ]);

        $parser = new DeterministicSpreadsheetEstimateParser;
        $parsedFromRenderer = $parser->parseTextGrid($rendered['text'], $map);
        expect($parsedFromRenderer['items'])->toHaveCount(1)
            ->and($parsedFromRenderer['unparsed_rows'])->toBe(0)
            ->and($parsedFromRenderer['anomalous_ranges'])->toBe([])
            ->and($parsedFromRenderer['items'][0]['row'])->toBe(4)
            ->and($parsedFromRenderer['items'][0]['name'])->toContain('Монтаж', 'оборудования', 'щитового')
            ->and($parsedFromRenderer['items'][0]['quantity'])->toBe('2.5')
            ->and($parsedFromRenderer['items'][0]['unit'])->toBe('100 м2')
            ->and($parsedFromRenderer['items'][0]['total_price_base'])->toBe('250.00')
            ->and($parsedFromRenderer['items'][0]['labor_hours'])->toBe('30.0')
            ->and($parsedFromRenderer['items'][0]['mds_breakdown'])->toBe([
                'unit_labor' => '40.00',
                'unit_machines' => '60.00',
                'unit_machinist_salary' => '15.00',
                'total_labor' => '100.00',
                'total_machines' => '150.00',
                'total_machinist_salary' => '37.50',
            ]);

        // Unescaped anchor-bounded multiline text_grid must also stay on row 5 without splitting into row 6
        $rawUnescapedAnchored = implode("\n", [
            '## SHEET: ЛСР-МДС',
            '[sheet:1:row:1]',
            "1\t№\tШифр\tНаименование\tКол-во и ед.\tВсего ед.\tЭМ ед.\tОТ ед.\tВсего\tОТ всего\tЭМ всего\tЧел-ч",
            '[sheet:1:row:2]',
            "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11",
            '[sheet:1:row:5]',
            "5\t1\tТЕР01\tМонтаж\nоборудования\t2,5\n100 м2\t100,00\t60,00\n15,00\t40,00\t250,00\t100,00\t150,00\n37,50\t12,0\n30,0",
        ]);
        $parsedUnescaped = $parser->parseTextGrid($rawUnescapedAnchored, $map);
        expect($parsedUnescaped['items'])->toHaveCount(1)
            ->and($parsedUnescaped['items'][0]['row'])->toBe(5)
            ->and($parsedUnescaped['items'][0]['quantity'])->toBe('2.5')
            ->and($parsedUnescaped['items'][0]['unit'])->toBe('100 м2')
            ->and($parsedUnescaped['items'][0]['total_price_base'])->toBe('250.00')
            ->and($parsedUnescaped['items'][0]['mds_breakdown']['unit_machinist_salary'])->toBe('15.00');
    } finally {
        @unlink($path);
    }
});

test('сохраняет точные десятичные строки (99999999999999.99) без потери точности float в XML и TextGridRenderer', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'exact_decimal_').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('ЛСР');
    $sheet->fromArray([
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Всего', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
        [1, 'ФЕР01', 'Крупный объект', 'шт', '1', '1', '1', '99999999999999.99', '', '99999999999999.99', '1', '99999999999999.99'],
    ]);
    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    // Inject exact literal <v>99999999999999.99</v> into sheet1.xml so PHP float encoding cannot alter it at write time
    $zip = new ZipArchive;
    $zip->open($path);
    $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $patchedXml = (string) preg_replace('/<v>(?:9\.?9+|1\.0E\+14).*?<\/v>/i', '<v>99999999999999.99</v>', $sheetXml);
    expect($patchedXml)->toContain('<v>99999999999999.99</v>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $patchedXml);
    $zip->close();

    try {
        $parser = new DeterministicSpreadsheetEstimateParser;
        $direct = $parser->parse($path, 'xlsx');

        expect($direct['items'][0]['unit_price_base'])->toBe('99999999999999.99')
            ->and($direct['items'][0]['total_price_base'])->toBe('99999999999999.99')
            ->and($direct['items'][0]['total_price_curr'])->toBe('99999999999999.99');

        $rendered = (new TextGridRenderer(new XlsxResourceGuard))->render($path, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['text'])->toContain('99999999999999.99');

        $viaGrid = $parser->parseTextGrid($rendered['text']);
        expect($viaGrid['items'][0]['total_price_curr'])->toBe('99999999999999.99');
    } finally {
        @unlink($path);
    }
});

test('классифицирует подчинённые дробные номера 1.1/1.2 как ресурсы, распознаёт заголовки «Глава 2» с chapter_number, не делает fallback на lastNumber при #REF! и отклоняет 1,2*unknown/=A1', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР',
        '[sheet:1:row:1]',
        "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tВсего\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
        '[sheet:1:row:2]',
        "2\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:3]',
        "3\t1\tФЕР01-01\tУстройство основания\tм3\t2\t1\t2\t100,00\t1\t200,00\t2,00\t400,00",
        '[sheet:1:row:4]',
        "4\t1.1\t04.1.02\tПесок строительный\tм3\t\t\t3\t50,00\t\t150,00\t2,00\t300,00",
        '[sheet:1:row:5]',
        "5\t1.2\t04.1.03\tЩебень гранитный\tм3\t\t\t1\t80,00\t\t80,00\t2,00\t160,00",
        '[sheet:1:row:6]',
        "6\t\t\tГлава 2. Наружные сети\t\t\t\t\t\t\t\t\t",
        '[sheet:1:row:7]',
        "7\t2\tФЕР02-01\tПрокладка труб с битым коэф.\tм\t2\t1\t2\t100,00\t1,2*unknown\t200,00\t2,00\t400,00",
        '[sheet:1:row:8]',
        "8\t3\tФЕР02-02\tРабота с формулой в коэф.\tм\t2\t1\t2\t100,00\t=A1\t200,00\t2,00\t400,00",
        '[sheet:1:row:9]',
        "9\t\t\tИтого по главе 2\t\t\t\t\t\t\t\t\t800,00",
        '[sheet:1:row:10]',
        "10\t\t\tИтого по смете\t\t\t\t\t\t\t100,00\t\t#REF!",
    ]);

    $map = new ColumnMapperOutput([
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
            data_row_end: 7,
            totals_row_start: 8,
            columns: ColumnMapperColumns::forBim421_12Col(),
            passport_cells: [],
        ),
    ]);

    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid, $map);

    expect($result['items'])->toHaveCount(3)
        ->and($result['items'][0]['name'])->toBe('Устройство основания')
        ->and($result['items'][0]['resources'])->toHaveCount(2)
        ->and($result['items'][0]['resources'][0]['name'])->toBe('Песок строительный')
        ->and($result['items'][0]['resources'][0]['source_location'])->toBe('sheet:1:row:4')
        ->and($result['items'][0]['resources'][1]['name'])->toBe('Щебень гранитный')
        ->and($result['sections'])->toHaveCount(1)
        ->and($result['sections'][0]['name'])->toBe('Глава 2. Наружные сети')
        ->and($result['sections'][0]['chapter_number'])->toBe(2)
        ->and($result['anomalous_ranges'])->toContain(7, 8)
        ->and(array_column($result['sheets'][0]['row_diagnostics'], 'reason'))->toContain('invalid_multiplier')
        ->and($result['totals'])->toHaveCount(2)
        ->and($result['totals'][0]['chapter_number'])->toBe(2)
        ->and($result['totals'][0]['amount'])->toBe('800.00')
        ->and($result['totals'][1]['amount'])->toBeNull()
        ->and($result['totals'][1]['formula_error'])->toBe('#REF!');
});

test('RawSpreadsheetNumericReader: self-closing ODS table:number-rows-repeated и кэшированные <v> формульных ячеек XLSX (99999999999999.99)', function (): void {
    // 1. Self-closing <table:table-row table:number-rows-repeated="5"/> in ODS content.xml
    $odsPath = tempnam(sys_get_temp_dir(), 'ods_self_closing_').'.ods';
    $zip = new ZipArchive;
    expect($zip->open($odsPath, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.spreadsheet');
    $zip->addFromString('content.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">
  <office:body>
    <office:spreadsheet>
      <table:table table:name="ODS лист">
        <table:table-row>
          <table:table-cell office:value-type="float" office:value="10"><text:p>10</text:p></table:table-cell>
        </table:table-row>
        <table:table-row table:number-rows-repeated="5"/>
        <table:table-row>
          <table:table-cell office:value-type="float" office:value="99999999999999.99"><text:p>99999999999999.99</text:p></table:table-cell>
        </table:table-row>
      </table:table>
    </office:spreadsheet>
  </office:body>
</office:document-content>
XML);
    $zip->close();

    try {
        $odsNumerics = RawSpreadsheetNumericReader::extract($odsPath, 'ods');
        expect($odsNumerics['ODS лист'][1][1] ?? null)->toBe('10')
            ->and($odsNumerics['ODS лист'][7][1] ?? null)->toBe('99999999999999.99');
    } finally {
        @unlink($odsPath);
    }

    // 2. XLSX formula cell with exact cached <v>99999999999999.99</v>
    $xlsxPath = tempnam(sys_get_temp_dir(), 'xlsx_formula_v_').'.xlsx';
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('XLSX формула');
    $sheet->fromArray([
        ['№', 'Шифр', 'Наименование', 'Ед.', 'На ед.', 'Коэф.', 'Кол-во', 'Баз. цена', 'Коэфф.', 'Всего баз.', 'Индекс', 'Всего тек.'],
        range(1, 12),
        [1, 'ФЕР01', 'Позиция с формулой', 'шт', 1, 1, 1, '=1', 1, '=1', 1, '=1'],
    ]);
    (new PhpSpreadsheetXlsxWriter($spreadsheet))->save($xlsxPath);

    // Patch <v> of L3 (col 12, row 3) in xl/worksheets/sheet1.xml to exact 99999999999999.99
    $xZip = new ZipArchive;
    expect($xZip->open($xlsxPath))->toBeTrue();
    $sheetXml = (string) $xZip->getFromName('xl/worksheets/sheet1.xml');
    $patchedXml = str_replace('<c r="L3"><f>1</f><v>1</v></c>', '<c r="L3"><f>1</f><v>99999999999999.99</v></c>', $sheetXml);
    expect($patchedXml)->toContain('99999999999999.99');
    $xZip->addFromString('xl/worksheets/sheet1.xml', $patchedXml);
    $xZip->close();

    try {
        $rawXlsx = RawSpreadsheetNumericReader::extract($xlsxPath, 'xlsx');
        expect($rawXlsx['XLSX формула'][3][12] ?? null)->toBe('99999999999999.99');

        $parser = new DeterministicSpreadsheetEstimateParser;
        $direct = $parser->parse($xlsxPath, 'xlsx');
        expect($direct['items'][0]['total_price_curr'])->toBe('99999999999999.99');

        $rendered = (new TextGridRenderer(new XlsxResourceGuard))->render($xlsxPath, 'xlsx');
        expect($rendered)->not->toBeFalse()
            ->and($rendered['text'])->toContain(DeterministicSpreadsheetEstimateParser::TEXT_GRID_ESCAPED_MARKER)
            ->and($rendered['text'])->toContain('99999999999999.99');
    } finally {
        @unlink($xlsxPath);
    }
});

test('decodeTextGridSheets не искажает обратные слэши (C:\\new\\test) в legacy text_grid без маркера экранирования', function (): void {
    $legacyGrid = implode("\n", [
        '## SHEET: Легаси ВОР',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tЕд.\tКоличество",
        '[sheet:1:row:2]',
        "2\t1\tСхема C:\\new\\test\\rack\tшт\t5",
    ]);

    $decoded = DeterministicSpreadsheetEstimateParser::decodeTextGridSheets($legacyGrid);
    expect($decoded[0]['rows'][1]['cells'][1])->toBe('Схема C:\\new\\test\\rack');

    $escapedGrid = implode("\n", [
        DeterministicSpreadsheetEstimateParser::TEXT_GRID_ESCAPED_MARKER,
        '## SHEET: Версионированная ВОР',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tЕд.\tКоличество",
        '[sheet:1:row:2]',
        "2\t1\tМонтаж\\nщита\\\\панели\\tряд 1\tшт\t5",
    ]);

    $decodedEscaped = DeterministicSpreadsheetEstimateParser::decodeTextGridSheets($escapedGrid);
    expect($decodedEscaped[0]['rows'][1]['cells'][1])->toBe("Монтаж\nщита\\панели\tряд 1");
});

test('КС-3: две ненумерованные именованные строки не схлопываются в позицию+ресурс, а пустой ks3_period не делает fallback на ks3_from_start', function (): void {
    $parser = new DeterministicSpreadsheetEstimateParser;
    $cols = ColumnMapperColumns::fromPartial([
        'position_no' => 0,
        'name' => 1,
        'ks3_from_start' => 2,
        'ks3_ytd' => 3,
        'ks3_period' => 4,
    ]);
    $map = new ColumnMapperOutput([
        new ColumnMapperSheet('КС-3', true, EstimateType::SummaryCertificate, EstimateFormVariant::Ks3Okud0322001, null, 1, 0, 0, 1, 2, 3, $cols, []),
    ]);

    $twoUnnumberedGrid = implode("\n", [
        '## SHEET: КС-3',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tС начала\tС начала года\tЗа отчетный период",
        '[sheet:1:row:2]',
        "2\t\tСтроительные работы\t1000\t500\t100",
        '[sheet:1:row:3]',
        "3\t\tМонтажные работы\t2000\t800\t200",
        '[sheet:1:row:4]',
        "4\t\tВсего за отчетный период\t3000\t1300\t300",
    ]);

    $parsed = $parser->parseTextGrid($twoUnnumberedGrid, $map);
    expect($parsed['items'])->toHaveCount(2)
        ->and($parsed['items'][0]['row_type'])->toBe('summary_row')
        ->and($parsed['items'][0]['name'])->toBe('Строительные работы')
        ->and($parsed['items'][0]['total_price_curr'])->toBe('100')
        ->and($parsed['items'][0]['resources'])->toBe([])
        ->and($parsed['items'][1]['row_type'])->toBe('summary_row')
        ->and($parsed['items'][1]['name'])->toBe('Монтажные работы')
        ->and($parsed['items'][1]['total_price_curr'])->toBe('200')
        ->and($parsed['totals'][0]['total_kind'])->toBe('grand_total')
        ->and($parsed['totals'][0]['amount'])->toBe('300');

    // Blank ks3_period MUST NOT fall back to ks3_from_start (50000)
    $blankPeriodGrid = implode("\n", [
        '## SHEET: КС-3',
        '[sheet:1:row:1]',
        "1\t№\tНаименование\tС начала\tС начала года\tЗа отчетный период",
        '[sheet:1:row:2]',
        "2\t1\tРаботы этапа 1\t50000\t25000\t",
        '[sheet:1:row:3]',
        "3\t\tВсего\t50000\t25000\t",
    ]);

    $blankParsed = $parser->parseTextGrid($blankPeriodGrid, $map);
    expect($blankParsed['items'][0]['total_price_curr'])->toBeNull()
        ->and($blankParsed['items'][0]['ks3_amounts']['since_start'])->toBe('50000')
        ->and($blankParsed['items'][0]['ks3_amounts']['reporting_period'])->toBeNull()
        ->and($blankParsed['anomalous_ranges'])->toContain(2)
        ->and($blankParsed['totals'][0]['total_kind'])->toBe('grand_total')
        ->and($blankParsed['totals'][0]['amount'])->toBeNull();
});

test('РИМ #600 и #602 проходят excel-prepare и Track 2a без эскалации', function (int $case, int $rows, int $count, int $sections, string $total): void {
    $prepared = CompletenessFixture::prepare($case);
    $manifest = PositionManifest::fromMeta($prepared, hash('sha256', $prepared['text']));
    expect($prepared['rows'])->toBe($rows)
        ->and($manifest->confidence)->toBe('exact')
        ->and($manifest->entries)->toHaveCount($count)
        ->and(PositionManifestBuilder::grid($prepared['text'])->fields())->toEqual($manifest->fields());
    $parser = new DeterministicSpreadsheetEstimateParser;
    $map = new ColumnMapperOutput([new ColumnMapperSheet('ЛСР', true, EstimateType::LocalEstimate, EstimateFormVariant::Rim421_12Col, CalcMethod::ResourceIndex, 1, 36, 37, 38, null, null, ColumnMapperColumns::forRim421_12Col(), [])]);
    $parsed = $parser->parseTextGrid($prepared['text'], $map);
    expect($parsed['items'])->toHaveCount($count)
        ->and($parsed['sections'])->toHaveCount($sections)
        ->and($parsed['totals'])->toHaveCount(1)
        ->and($parsed['anomalous_ranges'])->toBe([])
        ->and($parsed['items'][0]['total_anchor'])->toBe($manifest->entries[0]->fields()['total_anchor'])
        ->and($parsed['items'][0]['resources'])->toHaveCount($case === 600 ? 10 : 5);
    $track = new HybridExcelTrack(new AnalysisRepresentation, $parser);
    $preview = $track->buildMapperPreview($prepared['text'], $prepared);
    expect($preview)->toContain("row=37\t1\t2\t3", "row=39\t1", 'row='.($manifest->entries[2]->end - 1)."\t", 'Всего по смете');
    $outcome = $track->extractFromTextGrid($prepared['text'], $map, $prepared);
    expect($outcome->escalated)->toBeFalse(json_encode($outcome->telemetry, JSON_UNESCAPED_UNICODE));
    $estimate = $outcome->attachedResult['estimates'][0];
    $items = array_values(array_filter($estimate['rows'], fn ($row) => $row['row_type'] === 'item'));
    expect($estimate['passport']['rows_expected'])->toBe($count)
        ->and($estimate['total_amount'])->toBe($total)
        ->and(array_reduce($items, fn ($sum, $row) => bcadd($sum, $row['total_price_curr'], 2), '0'))->toBe($total)
        ->and($items[0]['fot_curr'])->toBe('100.00')
        ->and($items[0]['nr_amount'])->toBe('90.00')
        ->and($items[0]['sp_amount'])->toBe('60.00')
        ->and($manifest->missing(array_column($items, 'source_location')))->toBe([]);
})->with([[600, 561, 34, 4, '16436442.21'], [602, 1295, 118, 3, '52756334.52']]);

test('РИМ проверяет ПЗ плюс НР и СП после закрытия, включая последнюю незакрытую позицию', function (): void {
    $rows = [
        ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего', 'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен'],
        range(1, 12),
        [1, 'ГЭСН06', 'Монтаж', 'м3', 1, 1, 1, '', '', 100],
        ['', '', 'Итого прямые затраты', '', '', '', '', '', '', '', '', 100],
        ['', '', 'ФОТ', '', '', '', '', '', '', '', '', 10],
        ['', 'НР', 'Монтаж', '%', 100, '0,9', 90, '', '', '', '', 9],
        ['', '', 'СП 60%', '', '', '', '', '', '', '', '', 6],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', '', 115],
        [2, 'ГЭСН07', 'Работы', 'м3', 1, 1, 1],
        ['', '', 'Итого прямые затраты', '', '', '', '', '', '', '', '', 100],
        ['', '', 'Итого по позиции', '', '', '', '', '', '', '', '', 115],
        [3, 'ГЭСН08', 'Работы', 'м3', 1, 1, 1, '', '', 50],
        ['', '', 'Итого по позиции', '', '', '', '', '', '', '', '', 100],
        [4, 'ГЭСН09', 'Работы', 'м3', 1, 1, 1],
    ];
    $path = estimateSpreadsheet($rows, 'xlsx');
    try {
        $parsed = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($parsed['anomalous_ranges'])->toBe([9, 12, 14])
            ->and($parsed['items'][0]['nr_coeff'])->toBe('0.9')
            ->and($parsed['items'][0]['nr_rate_base'])->toBe('100')
            ->and($parsed['items'][0]['nr_rate_applied'])->toBe('90')
            ->and($parsed['items'][0]['resources'])->toBe([])
            ->and($parsed['totals'])->toBe([]);
    } finally {
        unlink($path);
    }
});

test('повторная нумерация граф сдвигает колонку номера и попадает в превью', function (): void {
    $grid = "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: ЛСР\n1\t1\t2\t3\t4";
    for ($i = 1; $i <= 100; $i++) {
        $offset = '';
        if ($i === 50) {
            $grid .= "\n51\t\t1\t2\t3\t4";
        }
        if ($i >= 50) {
            $offset = "\t";
        }
        $grid .= "\n".($i + ($i >= 50 ? 2 : 1))."\t{$offset}{$i}\tРаботы\t2";
    }
    $manifest = PositionManifestBuilder::grid($grid);
    $preview = (new HybridExcelTrack(new AnalysisRepresentation))->buildMapperPreview($grid, []);
    expect($manifest->confidence)->toBe('exact')
        ->and($manifest->entries)->toHaveCount(100)
        ->and($preview)->toContain("row=50\t\t1\t2\t3\t4", "row=51\t\t50\tРаботы");
});

test('сохраняет локальные индексы листов и пересчитывает связи разделов в общей смете', function (): void {
    $grid = '';
    foreach (['Север', 'Юг'] as $name) {
        $grid .= implode("\n", [
            "## SHEET: {$name}",
            "1\t".implode("\t", range(1, 12)),
            "2\tРаздел 1\t\tМонтаж",
            "3\tПодраздел 1.1\t\tОборудование",
            "4\t1\tФЕР01\tУстановка\tшт\t1\t1\t1\t100\t1\t100\t1\t100",
            "5\t\t\tИтого по разделу 1\t\t\t\t\t\t\t\t\t100",
        ])."\n";
    }

    $parser = new WorkbookParser(new RowClassifier(new ParsingDictionaries));
    $parsed = $parser->parse(
        rawSheets: TextGridCodec::decodeTextGridSheets($grid),
        columnMap: null,
        filteredServiceSheets: [],
        hiddenStructuredSheets: [],
        preservedSmetaRuFallback: false,
        deadlineAt: null,
    );

    expect(array_column($parsed['items'], 'source_location'))->toBe(['sheet:1:row:4', 'sheet:2:row:4'])
        ->and(array_column($parsed['items'], 'section_index'))->toBe([0, 1])
        ->and(array_column($parsed['items'], 'subsection_index'))->toBe([0, 1])
        ->and(array_column($parsed['subsections'], 'parent_section_index'))->toBe([0, 1])
        ->and(array_column($parsed['totals'], 'section_index'))->toBe([0, 1])
        ->and($parsed['sheets'][1]['items'][0]['section_index'])->toBe(0)
        ->and($parsed['sheets'][1]['items'][0]['subsection_index'])->toBe(0);
});

test('сортирует строки аномалий и сохраняет порядок диагностики до и после проверки арифметики', function (): void {
    $grid = implode("\n", [
        '## SHEET: Смета',
        "1\t".implode("\t", range(1, 12)),
        "2\t1\tФЕР01\tРаботы\tшт\t2\t1\t2\t100\t1\t400\t1\t400",
        "3\t2\tФЕР02\tМонтаж\tшт\t1\t1\t1\t100\t1\t100\t1\t#REF!",
        "4\t2.1\t04.1\tПесок\tм3\t\t\t2\t100\t\t200\t1\t#DIV/0!",
        "5\tПримечание",
    ]);

    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    $diagnostics = $parsed['sheets'][0]['row_diagnostics'];

    expect($parsed['anomalous_ranges'])->toBe([2, 3, 4])
        ->and(array_column($diagnostics, 'row'))->toBe([3, 4, 2])
        ->and(array_column($diagnostics, 'reason'))->toBe(['formula_error', 'formula_error_in_resource', 'arithmetic_mismatch'])
        ->and($parsed['items'][1]['resources'][0]['amount'])->toBeNull()
        ->and($parsed['unparsed_row_indexes'])->toBe([5])
        ->and($parsed['total_candidate_rows'])->toBe(3)
        ->and($parsed['error_rate'])->toBe('1.333333');
});

test('выбирает самый длинный синоним итога и учитывает приоритет словаря при равенстве', function (): void {
    $rules = new class implements ClassificationRules
    {
        public function compiledRowPatterns(): array
        {
            return [];
        }

        public function totalLabels(): array
        {
            return [
                ['canonical_key' => 'grand_total', 'sort_order' => 1, 'aliases' => ['Итого']],
                ['canonical_key' => 'labor', 'sort_order' => 20, 'aliases' => ['Итого по затратам']],
                ['canonical_key' => 'direct_costs', 'sort_order' => 10, 'aliases' => ['Итого по затратам']],
            ];
        }

        public function resourceTypes(): array
        {
            return [];
        }
    };

    $classifier = new RowClassifier($rules);
    expect($classifier->classifyTotalLabel('ИТОГО ПО ЗАТРАТАМ')['total_kind'])->toBe(TotalKind::DirectCosts)
        ->and($classifier->classifyTotalLabel('Итого')['total_kind'])->toBe(TotalKind::GrandTotal);
});

test('карта двухстрочной шапки акта использует физические адреса, включая разрыв нумерации и итог в отдельной строке', function (): void {
    $rows = [
        ['Номер', '', 'Обоснование', 'Наименование работ и затрат', '', 'Единица измерения', 'Количество'],
        ['по порядку', 'позиции по смете', '', '', '', '', 'на единицу', 'всего в текущем уровне цен'],
        [1, 2, 3, 4, '', 5, 6, 13],
        ['Раздел 1. Прокладка'],
        ['Монтажные работы'],
        [1, '2.1', 'ФЕР', 'Провод', '', 'м', '17,50'],
        ['', '', '', 'Всего по позиции', '', '', '', '1250,00'],
        [2, '2.2', 'ФЕР', 'Розетка', '', 'шт', 1, 99],
        ['', '', '', 'Всего по позиции', '', '', '', 100],
    ];
    $path = estimateSpreadsheet($rows, 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['requires_header_fallback'])->toBeFalse()
            ->and($result['sheets'][0]['estimate_type'])->toBe('act')
            ->and($result['items'])->toHaveCount(2)
            ->and($result['items'][0])->toMatchArray([
                'source_location' => 'sheet:1:row:6', 'num' => '1', 'estimate_position_no' => '2.1',
                'name' => 'Провод', 'quantity' => '17.50', 'unit' => 'м', 'total_price_curr' => '1250.00',
                'total_anchor' => 'sheet:1:row:7', 'subsection_index' => 0,
            ])
            ->and($result['items'][1]['total_price_curr'])->toBe('99')
            ->and($result['anomalous_ranges'])->toBe([9])
            ->and($result['totals'])->toBe([])
            ->and($result['sheets'][0]['row_diagnostics'][0]['reason'])->toBe('ambiguous_item_total');
    } finally {
        unlink($path);
    }
    $rows[1][7] = 'Цена за единицу в текущем уровне цен';
    $path = estimateSpreadsheet($rows, 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['requires_header_fallback'])->toBeTrue()->and($result['items'])->toBe([]);
    } finally {
        unlink($path);
    }
});

test('акт с 13 графами отличает количество с коэффициентом, индекс и цену от итогов', function (): void {
    $path = estimateSpreadsheet([
        ['Номер', '', 'Обоснование', 'Наименование работ и затрат', '', 'Единица измерения', 'Количество', '', '', 'Сметная стоимость, руб.'],
        ['по порядку', 'позиции по смете', '', '', '', '', 'на единицу', 'коэффициенты', 'всего с учетом коэффициентов',
            'на единицу в базисном уровне цен', 'индекс', 'на единицу в текущем уровне цен', 'коэффициенты', 'всего в текущем уровне цен'],
        [1, 2, 3, 4, '', 5, 6, 7, 8, 9, 10, 11, 12, 13],
        [1, 2, 'ФЕР', 'Окно', '', 'шт', 2, 3, 6, 7, 2, 14, '', 84],
        ['', '', '', 'Итоги по акту:'],
        ['', '', '', 'Оплата труда рабочих', '', '', '', '', '', '', '', '', '', 30],
        ['', '', '', 'Затраты труда рабочих', '', '', '', '', 12],
        ['Раздел 2. Двери'],
        [2, 3, 'ФЕР', 'Дверь', '', 'шт', 1, 1, 1, 10, 2, 20, '', 20],
    ], 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['items'])->toHaveCount(2)
            ->and($result['items'][0])->toMatchArray(['quantity' => '6', 'unit_price_base' => '7', 'index_value' => '2', 'unit_price_curr' => '14', 'amount' => '84'])
            ->and($result['items'][1]['name'])->toBe('Дверь')
            ->and($result['totals'][0])->toMatchArray(['row' => 6, 'name' => 'Оплата труда рабочих', 'amount' => '30'])
            ->and($result['unparsed_row_indexes'])->toBe([7]);
    } finally {
        unlink($path);
    }
});

test('восьмиграфный акт сохраняет номер, цену и сигнал об отсутствующей сумме', function (): void {
    $path = estimateSpreadsheet([
        ['№ п/п', 'Шифр расценки и коды ресурсов', 'Наименование работ и затрат', 'Единица измерения', 'Кол-во единиц', 'Цена на ед. изм., руб.', 'Коэф. поправочные к позиции', 'Всего в текущих ценах, руб.'],
        range(1, 8),
        [6, 'ФЕР', 'Стяжка', 'м2', 3, 100],
        ['', '', 'ЭМ', '', '', 20, '1.1', 66],
        ['', '', 'МР'],
    ], 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['items'][0])->toMatchArray(['num' => '6', 'name' => 'Стяжка', 'unit_price_curr' => '100', 'total_price_curr' => null])
            ->and($result['items'][0]['resources'][1])->toMatchArray(['name' => 'МР', 'amount' => null])
            ->and($result['items'][0]['resources'][0]['amount'])->toBe('66')
            ->and($result['anomalous_ranges'])->toBe([3]);
    } finally {
        unlink($path);
    }
});

test('не интерпретирует усечённый акт как двенадцатиграфный ЛСР', function (): void {
    $path = estimateSpreadsheet([
        ['Номер', '', 'Обоснование', 'Наименование работ и затрат', 'Единица измерения', 'Количество'],
        ['по порядку', 'позиции по смете', '', '', '', 'на единицу'],
        range(1, 12),
        [1, 2, 'ФЕР', 'Окно', 'шт', 3],
    ], 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['requires_header_fallback'])->toBeTrue()->and($result['items'])->toBe([]);
    } finally {
        unlink($path);
    }
});

test('концевик ЛСР не порождает позиции или ресурсы предыдущей расценки', function (): void {
    $path = estimateSpreadsheet([
        ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего', 'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен'],
        range(1, 12),
        [1, 'ГЭСН01', 'Монтаж', 'шт', 1, 1, 1, '', '', 100, '', 100],
        ['', '', 'Итоги по смете:'],
        ['', '', 'Оплата труда рабочих', '', '', '', '', '', '', '', '', 50],
        ['', '', 'Эксплуатация машин', '', '', '', '', '', '', '', '', 50],
    ], 'xlsx');
    try {
        $result = (new DeterministicSpreadsheetEstimateParser)->parse($path, 'xlsx');
        expect($result['items'])->toHaveCount(1)
            ->and($result['items'][0]['resources'])->toBe([])
            ->and($result['totals'])->toHaveCount(2)
            ->and(array_column($result['totals'], 'amount'))->toBe(['50', '50']);
    } finally {
        unlink($path);
    }
});

test('сопоставляет ведомость объёмов без ряда номеров по физическим столбцам и сохраняет дробные позиции', function (): void {
    $rows = array_fill(0, 85, ['Пояснение']);
    $rows[] = ['№ п/п', 'Наименование работ', '', 'Ед. изм.', 'Объём работ', 'Формула расчета'];
    $rows[] = ['1', 'Провод', '', 'м', '3,0020', '3 + 0,002'];
    $rows[] = ['1.1', 'Короб', '', 'шт', '3'];
    $path = estimateSpreadsheet($rows, 'xlsx');
    try {
        $parser = new DeterministicSpreadsheetEstimateParser;
        $result = $parser->parse($path, 'xlsx');
        $text = (new TextGridRenderer(new XlsxResourceGuard))->render($path, 'xlsx', allowRust: false)['text'];
        $grid = $parser->parseTextGrid($text);
        expect($result['items'])->toHaveCount(2)->toBe($grid['items'])
            ->and($result['sheets'][0]['estimate_type'])->toBe('vor')
            ->and($result['items'][0])->toMatchArray([
                'source_location' => 'sheet:1:row:87', 'quantity' => '3.0020', 'vor_formula' => '3 + 0,002',
                'total_price_curr' => null, 'resources' => [],
            ])
            ->and($result['items'][1]['num'])->toBe('1.1');
    } finally {
        unlink($path);
    }
});

test('распознаёт короткую таблицу с пропусками и повтором шапки, не путая одинаковые числа', function (): void {
    $header = "№\tШифр\tНаименование работ\t\tЕд.изм.\tКол-во\tЦена, руб.\tСумма, руб.";
    $numbers = "1\t2\t3\t\t4\t6\t7\t9";
    $grid = implode("\n", [
        '## SHEET: Стоимость',
        "3\t".$header,
        "4\t".$numbers,
        "5\t1\tФЕР\tУкладка\t\tм\t2\t2\t4",
        "6\t".$header,
        "7\t".$numbers,
        "8\t2\tФЕР\tРазборка\t\tм\t1\t2\t2",
    ]);
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect(array_column($parsed['items'], 'row'))->toBe([5, 8])
        ->and($parsed['items'][0])->toMatchArray(['quantity' => '2', 'unit_price_curr' => '2', 'amount' => '4'])
        ->and($parsed['items'][1])->toMatchArray(['quantity' => '1', 'unit_price_curr' => '2', 'amount' => '2'])
        ->and($parsed['anomalous_ranges'])->toBe([])
        ->and($parsed['sheets'][0]['layout_shift_detected'])->toBeFalse();
});

test('не выбирает произвольную графу из двух количеств и не принимает цену за сумму', function (string $columns): void {
    $grid = "## SHEET: Стоимость\n1\t№\tНаименование\tЕд. изм.\tКоличество\t".$columns."\n2\t1\tГрунт\tм3\t10\t12";
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($parsed['requires_header_fallback'])->toBeTrue()->and($parsed['items'])->toBe([]);
})->with(['Объём', 'Цена за единицу']);

test('в акте НР и СП после прямых затрат принадлежат работе до итоговой строки', function (): void {
    $grid = implode("\n", [
        '## SHEET: Акт',
        "1\t№ п/п\tШифр\tНаименование\tЕд. изм.\tКол-во\tЦена за единицу\tКоэффициент\tВсего в текущих ценах",
        "2\t".implode("\t", range(1, 8)),
        "3\t1\tФЕР\tМонтаж\tшт\t2\t50",
        "4\t\t\tИтого прямые затраты\t\t\t\t\t100",
        "5\t\tПриказ\tНР работы\t%\t10\t\t\t10",
        "6\t\tСП\tМонтаж\t%\t5\t\t\t5",
        "7\t\t\tВсего по позиции\t\t\t\t\t115",
        "8\t\t\tИтого прямые затраты по разделу\t\t\t\t\t100",
    ]);
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($parsed['items'])->toHaveCount(1)
        ->and($parsed['items'][0])->toMatchArray(['amount' => '115', 'total_anchor' => 'sheet:1:row:7', 'direct_costs_curr' => '100', 'nr_amount' => '10', 'sp_amount' => '5'])
        ->and(array_column($parsed['items'][0]['resources'], 'row'))->toBe([5, 6])
        ->and(array_column($parsed['items'][0]['cost_elements'], 'row'))->toBe([4, 5, 6])
        ->and(array_column($parsed['totals'], 'row'))->toBe([8])
        ->and($parsed['anomalous_ranges'])->toBe([]);
});

test('разрыв за десятой графой не обрезает цену и итог, а количество и деньги имеют свои подписи', function (): void {
    $grid = implode("\n", [
        '## SHEET: Расчёт',
        "1\t№\tКод ресурса\tНаименование\tЕдиница измерения\tКоличество\t\t\tСтоимость в текущих ценах",
        "2\t\t\t\t\tна единицу\tкоэффициент\tвсего\tна единицу\tкоэффициент\t\t\tвсего",
        "3\t".implode("\t", range(1, 10))."\t\t11",
        "4\t1\tФЕР\tМонтаж\tшт\t2\t3\t6\t100\t1,5\t\t\t900",
    ]);
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($parsed['items'])->toHaveCount(1)
        ->and($parsed['items'][0])->toMatchArray(['quantity' => '6', 'unit_price_curr' => '100', 'cost_coefficients' => '1.5', 'total_price_curr' => '900'])
        ->and($parsed['sheets'][0]['columns'])->toMatchArray(['qty_coefficients' => 5, 'cost_coefficients' => 8, 'total_price_curr' => 11])
        ->and($parsed['anomalous_ranges'])->toBe([]);
});

test('сохраняет пробелы в имени листа после единственного разделителя TextGrid', function (): void {
    $grid = implode("\r\n", [
        '## TEXT_GRID_FORMAT: escaped_v1',
        '## SHEET: Смета', "1\tПервая",
        '## SHEET: Смета ', "1\tВторая",
        '## SHEET:  Смета ', "1\tТретья",
    ]);
    $sheets = DeterministicSpreadsheetEstimateParser::decodeTextGridSheets($grid);
    expect(array_column($sheets, 'name'))->toBe(['Смета', 'Смета ', ' Смета '])
        ->and(array_column($sheets, 'sheet_number'))->toBe([1, 2, 3]);
});

test('по совпадению двух подписей и цене в два этажа отличает короткий блок МДС от трёх граф цены', function (): void {
    $grid = implode("\n", [
        '## TEXT_GRID_FORMAT: escaped_v1',
        '## SHEET: Смещение',
        "1\t\t№ п/п\tШифр\tНаименование\tКоличество\tСтоимость ед.\tЭксплуатация машин\tОбщая стоимость, руб.\tОплата труда\tЭкспл. машин\tНа ед.\tВсего",
        "2\t\t".implode("\t", range(1, 11)),
        "3\t\t1\tТЕР\tКладка (100 м3)\\nНР 20%\t0,25\t400,40\\n60,20\t140\\n50\t100,10\t15,05\t35\\n12,5\t12\t3",
        "4\t\t2\tТЕР\tУкладка (по месту)\t1\t25\\nн/д\t\t25\t5",
        "5\t\t\t\tИтого по разделу\t\t\t\t125,10\t20,05",
    ]);
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($parsed['sheets'][0]['columns']['total_price_base'])->toBe(7)
        ->and($parsed['items'][0])->toMatchArray([
            'quantity' => '0.25', 'name' => 'Кладка', 'unit' => '100 м3', 'unit_price_base' => '400.40', 'total_price_base' => '100.10',
            'mds_source_name' => "Кладка (100 м3)\nНР 20%",
            'mds_breakdown' => ['unit_labor' => '60.20', 'unit_machines' => '140', 'unit_machinist_salary' => '50', 'total_labor' => '15.05', 'total_machines' => '35', 'total_machinist_salary' => '12.5'],
        ])
        ->and($parsed['items'][1]['name'])->toBe('Укладка (по месту)')
        ->and($parsed['items'][1]['unit_price_base'])->toBeNull()
        ->and($parsed['totals'][0]['amount'])->toBe('125.10')
        ->and($parsed['anomalous_ranges'])->toBe([4]);
});

test('РИМ восстанавливает итог строго по объединению с коэффициентом и различает пустое поле и конфликт', function (): void {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->fromArray([
        ['№ п/п', 'Обоснование', 'Наименование работ', 'Ед. изм.', 'На ед.', 'Коэфф.', 'Всего', 'На ед. в баз. ценах', 'Индекс (ГОСР)', 'На ед. в текущем уровне цен', 'Коэффициенты', 'Всего в текущем уровне цен'],
        range(1, 12),
        [1, 'ГЭСН01', 'Кладка', 'м3', 1, 1, 1],
        ['', '', 'Объём = 4/4'],
        ['', '', 'ОТ', '', '', '', '', '', '', '', '', 10],
        ['Н', '01.02', 'Раствор', 'т', '', '', 1, '', '', 20, '', 20],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', 30],
        [2, 'ГЭСН02', 'Сборка', 'м3', 1, 1, 1, '', '', '', '', 42],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', 43],
        [3, 'ГЭСН03', 'Ремонт', 'м3', 1, 1, 1, '', '', '', '', 50],
        ['', '', 'Всего по позиции', '', '', '', '', '', '', '', 1],
    ]);
    $sheet->mergeCells('K7:L7')->mergeCells('K9:L9');
    $path = tempnam(sys_get_temp_dir(), 'merged_rim_');
    try {
        (new Xlsx($book))->save($path);
        $parser = new DeterministicSpreadsheetEstimateParser;
        $direct = $parser->parse($path, 'xlsx');
        $render = (new TextGridRenderer(new XlsxResourceGuard))->render($path, 'xlsx', allowRust: false);
        $grid = $parser->parseTextGrid($render['text'], gridMerges: $render['workbook_manifest']['grid_merges']);
        expect($direct['items'])->toHaveCount(3)->toBe($grid['items'])
            ->and($direct['items'][0])->toMatchArray([
                'name' => 'Кладка', 'amount' => '30', 'total_anchor' => 'sheet:1:row:7', 'vor_formula' => '4/4', 'quantity_formula_anchor' => 'sheet:1:row:4',
            ])
            ->and(array_column($direct['items'][0]['resources'], 'name'))->toBe(['Раствор'])
            ->and(array_column($direct['items'][0]['cost_elements'], 'name'))->toBe(['ОТ'])
            ->and(array_column($direct['items'], 'total_price_curr'))->toBe(['30', '42', '50'])
            ->and($direct['anomalous_ranges'])->toBe([9, 11])->toBe($grid['anomalous_ranges'])
            ->and(array_column($direct['sheets'][0]['row_diagnostics'], 'reason'))->toBe(['ambiguous_item_total', 'ambiguous_item_total']);
    } finally {
        unlink($path);
    }
});

test('сводная смета читает только общую стоимость в тысячах, не делает соседние объекты ресурсами', function (): void {
    $grid = implode("\n", [
        '## SHEET: Сводная',
        "1\t№ п/п\tНомера смет\tНаименование глав, объектов, работ и затрат\tСметная стоимость, тыс. руб.\t\t\t\tОбщая сметная стоимость, тыс. руб.",
        "2\t\t\t\tстроительных работ\tмонтажных работ\tоборудования\tпрочих затрат",
        "3\t".implode("\t", range(1, 8)),
        "4\t\t\tГлава 1. Подготовка",
        "5\t1\t01-01\tПлощадка\t1\t2\t3\t4\t10,0000",
        "6\t\t01-02\tВременные здания\t2\t3\t4\t5\t14",
        "7\t\t\tИтого по главе 1\t3\t5\t7\t9\t24",
    ]);
    $parser = new DeterministicSpreadsheetEstimateParser;
    $parsed = $parser->parseTextGrid($grid);
    expect($parsed['sheets'][0])->toMatchArray(['estimate_type' => 'summary_estimate', 'unit_scale_rub' => 1000])
        ->and(array_column($parsed['items'], 'amount'))->toBe(['10.0000', '14'])
        ->and($parsed['items'][1])->toMatchArray(['name' => 'Временные здания', 'code' => '01-02', 'quantity' => null, 'source_location' => 'sheet:1:row:6'])
        ->and($parsed['totals'][0]['amount'])->toBe('24')
        ->and($parsed['anomalous_ranges'])->toBe([]);
    $ambiguous = str_replace('прочих затрат', 'Всего', $grid);
    expect($parser->parseTextGrid($ambiguous)['requires_header_fallback'])->toBeTrue();
});

test('в ведомости различает единицу и количество с сокращениями, пропускает повтор шапки', function (): void {
    $title = "№ п.п.\tВиды работ\tЕд. измер.\tКол. во\tФормула подсчёта";
    $grid = implode("\n", ['## SHEET: Перечень', "1\t".$title, "2\t1\tВыемка\tм³\t4\t2*2", "3\t".$title, "4\t2\tНасыпь\tм³\t6"]);
    $parsed = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect(array_column($parsed['items'], 'name'))->toBe(['Выемка', 'Насыпь'])
        ->and($parsed['items'][0])->toMatchArray(['quantity' => '4', 'unit' => 'м³', 'vor_formula' => '2*2'])
        ->and($parsed['anomalous_ranges'])->toBe([]);
});

test('коммерческая таблица с ценой за штуку и отдельным НДС не путает итог с ценой, две суммы требуют карты', function (): void {
    $grid = implode("\n", [
        '## SHEET: Предложение',
        "1\t№\tНаименование товара\tЕд. измерения\tКол-во\tЦена за 1 шт., руб.\tНДС, руб.\tСтоимость товара с НДС, руб.",
        "2\t1\tПанель\tшт\t2\t100\t20\t200",
    ]);
    $parser = new DeterministicSpreadsheetEstimateParser;
    $parsed = $parser->parseTextGrid($grid);
    expect($parsed['items'][0])->toMatchArray(['name' => 'Панель', 'quantity' => '2', 'unit_price_curr' => '100', 'amount' => '200'])
        ->and($parsed['anomalous_ranges'])->toBe([]);
    $duplicate = str_replace("\tНДС, руб.", "\tСтоимость без НДС, руб.", $grid);
    expect($parser->parseTextGrid($duplicate)['requires_header_fallback'])->toBeTrue();
});

test('номерная сетка ведомости с десятью графами не превращает примечание в стоимость', function (): void {
    $header = "№ п/п\tНаименование работ\tЕд. изм.\tКоличество\tРасчёт объёма\tСсылка на проект\tЛист\tПримечание\tЧасть\tСтатус";
    $grid = implode("\n", [
        '## SHEET: Перечень', "1\t".$header, "2\t".implode("\t", range(1, 10)),
        "3\t1\tКладка\tм³\t15,20\t2*7,60\tАС\t3\t\t1\t3",
        "4\t\tУстановка\tшт\t2\t1+1\tКЖ\t4",
        "5\t2\tРазборка\tм³\t1,3",
    ]);
    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($result['grid'])->toBe('quantities')
        ->and(array_column($result['items'], 'name'))->toBe(['Кладка', 'Установка', 'Разборка'])
        ->and($result['items'][0])->toMatchArray(['quantity' => '15.20', 'vor_formula' => '2*7,60', 'amount' => null, 'resources' => []])
        ->and($result['items'][1])->toMatchArray(['num' => '', 'quantity' => '2', 'source_location' => 'sheet:1:row:4'])
        ->and($result['anomalous_ranges'])->toBe([]);
});

test('сводный расчёт различает номера смет и порядковые номера, читает три уровня шапки', function (): void {
    $grid = implode("\n", [
        '## SHEET: ССР',
        "1\t№№ п/п\t№№ сметных расчетов и смет\tНаименование глав, объектов, работ и затрат\tСметная стоимость\t\t\t\tОбщая",
        "2\t\t\t\tв базисных ценах, тыс. руб.\t\t\t\tсметная стоимость",
        "3\t\t\t\tстроительных работ\tмонтажных работ\tоборудования\tпрочих затрат\tтыс. руб.",
        "4\t".implode("\t", range(1, 8)),
        "5\t\t\tГлава 1. Наружные сети",
        "6\t\tОСР № 01-01\tНасосная\t3\t2\t1\t4\t10,000",
        "7\t\t01-02\tКанализация\t6\t2\t1\t4\t13,010",
        "8\t\t\tИтого по главе 1\t9\t4\t2\t8\t23,010",
    ]);
    $parser = new DeterministicSpreadsheetEstimateParser;
    $result = $parser->parseTextGrid($grid);
    expect($result['grid'])->toBe('summary')
        ->and($result['sheets'][0]['unit_scale_rub'])->toBe(1000)
        ->and(array_column($result['items'], 'code'))->toBe(['ОСР № 01-01', '01-02'])
        ->and(array_column($result['items'], 'total_price_base'))->toBe(['10.000', '13.010'])
        ->and($result['items'][0]['total_price_curr'])->toBeNull()
        ->and($result['totals'][0]['amount'])->toBe('23.010')
        ->and($result['anomalous_ranges'])->toBe([]);
    foreach (['в текущих ценах, тыс. руб.', 'млн руб.'] as $conflict) {
        expect($parser->parseTextGrid(str_replace("затрат\tтыс. руб.", "затрат\t".$conflict, $grid))['requires_header_fallback'])->toBeTrue();
    }
});

test('РИМ относит стоимость и ставку НР к одной позиции и не перезаписывает повторную статью', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР',
        "1\t№ п/п\tОбоснование\tНаименование работ\tЕд. изм.\tНа ед.\tКоэфф.\tВсего\tНа ед. в баз. ценах\tИндекс (ГОСР)\tНа ед. в текущем уровне цен\tКоэффициенты\tВсего в текущем уровне цен",
        "2\t".implode("\t", range(1, 12)),
        "3\t1\tГЭСН01\tКладка\tм3\t1\t1\t1",
        "4\t\t\tИтого прямые затраты\t\t\t\t\t\t\t\t\t100",
        "5\t\t\tФОТ\t\t\t\t\t\t\t\t\t50",
        "6\t\tНР\tУсловия работ\t%\t120\t0,8\t96\t\t\t\t\t48",
        "7\t\tНР\tРаботы\t%\t100\t\t100\t\t\t\t\t50",
        "8\t\t\tВсего по позиции\t\t\t\t\t\t\t\t\t148",
        "9\t2\tГЭСН02\tРазборка\tм3\t1\t1\t1",
        "10\t\t\tНР\t%\t120\t#REF!\t96\t\t\t\t\t54",
        "11\t\t\tВсего по позиции\t\t\t\t\t\t\t\t\t200",
    ]);
    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($result['items'])->toHaveCount(2)
        ->and($result['items'][0])->toMatchArray(['nr_rate_applied' => '96', 'nr_coeff' => '0.8', 'nr_amount' => '48', 'amount' => '148'])
        ->and(array_column($result['items'][0]['cost_elements'], 'amount'))->toBe(['100', '50', '48', '50'])
        ->and($result['items'][1]['nr_amount'] ?? null)->toBeNull()
        ->and($result['anomalous_ranges'])->toBe([7, 10])
        ->and(array_column($result['sheets'][0]['row_diagnostics'], 'reason'))->toBe(['ambiguous_cost_element', 'formula_error_in_cost_element']);
});

test('КС-3 по подписи сохраняет переставленные периоды и не присваивает накопительную сумму текущему месяцу', function (): void {
    $grid = implode("\n", [
        '## SHEET: Справка',
        "1\tНомер по порядку\tНаименование пусковых комплексов, объектов, видов выполненных работ\tКод\tСтоимость выполненных работ и затрат, тыс. руб.",
        "2\t\t\t\tза отчётный период\tс начала проведения работ\tс начала года",
        "3\t1\t2\t3\t4\t5\t6",
        "4\t1\tУстройство дорог\t15\t1,250\t54,32\t24,5",
        "5\t\tОсвещение\t16\t\t9\t3",
        "6\t\tИтого\t\t1,250\t63,32\t27,5",
    ]);
    $parser = new DeterministicSpreadsheetEstimateParser;
    $result = $parser->parseTextGrid($grid);
    expect($result['grid'])->toBe('ks3')
        ->and($result['sheets'][0])->toMatchArray(['unit_scale_rub' => 1000, 'estimate_type' => 'ks3'])
        ->and($result['items'])->toHaveCount(2)
        ->and($result['items'][0]['ks3_amounts'])->toBe(['since_start' => '54.32', 'since_year_start' => '24.5', 'reporting_period' => '1.250'])
        ->and($result['items'][1]['amount'])->toBeNull()
        ->and($result['anomalous_ranges'])->toBe([5])
        ->and($result['totals'][0]['amount'])->toBe('1.250');
    expect($parser->parseTextGrid(str_replace('с начала года', 'за отчётный период', $grid))['requires_header_fallback'])->toBeTrue();
});

test('РИМ с объединёнными физическими ячейками использует номера граф и проверяет все адреса при повторе', function (): void {
    $numbers = "\t1\t2\t3\t\t4\t5\t6\t7\t8\t9\t\t10\t11\t12";
    $grid = implode("\n", [
        '## SHEET: ЛСР',
        "1\t\t№ п/п\tОбоснование\tНаименование работ\t\tЕд. изм.\tНа ед.\tКоэфф.\tВсего\tНа ед. в баз. ценах\tИндекс (ГОСР)\t\tНа ед. в текущем уровне цен\tКоэффициенты\tВсего в текущем уровне цен",
        "2\t".$numbers,
        "3\t\t1\tГЭСН01\tМонтаж\t\tшт\t1\t1\t1\t10\t2\t\t20\t1\t20",
        "4\t".$numbers,
        "5\t\t1.1\t01.02\tПанели\t\tшт\t\t\t1\t3\t2\t\t6\t\t6",
        "6\t\t\t\tВсего по позиции\t\t\t\t\t\t\t\t\t\t\t20",
        "7\t".str_replace(["3\t\t4", "7\t8"], ["3\t4", "7\t\t8"], $numbers),
    ]);
    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($result['grid'])->toBe('order_421_12_rim')
        ->and($result['sheets'][0]['columns'])->toMatchArray(['unit' => 5, 'index_value' => 10, 'unit_price_curr' => 12, 'total_price_curr' => 14])
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0])->toMatchArray(['quantity' => '1', 'unit_price_curr' => '20', 'total_anchor' => 'sheet:1:row:6'])
        ->and($result['items'][0]['resources'][0])->toMatchArray(['name' => 'Панели', 'amount' => '6', 'source_location' => 'sheet:1:row:5'])
        ->and($result['sheets'][0]['layout_shift_rows'])->toBe([7])
        ->and($result['anomalous_ranges'])->toBe([]);
});

test('в двухэтажной МДС простые ставки из названия отделены от составных выражений', function (): void {
    $grid = implode("\n", [
        '## TEXT_GRID_FORMAT: escaped_v1',
        '## SHEET: МДС',
        "1\t№ п/п\tШифр\tНаименование\tКоличество\tСтоимость ед.\tЭксплуатация машин\tОбщая стоимость, руб.\tОплата труда\tЭкспл. машин\tНа ед.\tВсего",
        "2\t".implode("\t", range(1, 11)),
        "3\t1\tТЕР\tПрокладка (м)\\nНР 100%\\nСП: 63,25 %\t2\t10\\n2\t3\t20",
        "4\t2\tТЕР\tУстановка (шт)\\nНР 100% * 0,8\\nСП 60%\\nСП 61%\t1\t20\t\t20",
    ]);
    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect($result['items'][0])->toMatchArray([
        'nr_rate_applied' => '100', 'sp_rate_applied' => '63.25', 'name' => 'Прокладка', 'unit' => 'м',
        'mds_source_name' => "Прокладка (м)\nНР 100%\nСП: 63,25 %",
    ])->not->toHaveKeys(['nr_rate_base', 'sp_coeff'])
        ->and($result['items'][1])->not->toHaveKeys(['nr_rate_applied', 'sp_rate_applied']);
});

test('точка в конце печатного номера не меняет владельца ресурса и сохраняется у позиции', function (): void {
    $grid = implode("\n", [
        '## SHEET: БИМ',
        "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tВсего\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
        "2\t".implode("\t", range(1, 12)),
        "3\t7.\tФЕР01-01\tУстройство основания\tм3\t2\t1\t2\t100\t1\t200\t2\t400",
        "4\t7.1.\t04.1.02\tПесок\tм3\t\t\t3\t20\t\t60\t2\t120",
        "5\t7.2\t91.01.01\tКаток\tмаш.-ч\t\t\t2\t25\t\t50\t2\t100",
        "6\t8\tФЕР02-01\tПрокладка труб\tм\t3\t1\t3\t50\t1\t150\t2\t300",
        "7\t8.1.\t01.1.01\tТрубы\tм\t\t\t3\t20\t\t60\t2\t120",
        "8\t8.2.\tГЭСН02-02\tМонтаж\tшт\t2\t1\t2\t30\t1\t60\t2\t120",
        "9\t8.3.\tСЧЕТ-1\tБлок\tшт\t1\t1\t1\t10\t1\t10\t2\t20",
    ]);
    $items = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid)['items'];

    expect(array_column($items, 'num'))->toBe(['7.', '8', '8.2.', '8.3.'])
        ->and(array_column($items[0]['resources'], 'source_location'))->toBe(['sheet:1:row:4', 'sheet:1:row:5'])
        ->and(array_column($items[1]['resources'], 'name'))->toBe(['Трубы'])
        ->and($items[1]['resources'][0]['source_location'])->toBe('sheet:1:row:7');
});

test('сумма ресурса не заменяет отсутствующую текущую цену за единицу', function (): void {
    $grid = implode("\n", [
        '## SHEET: РИМ',
        "1\t№ п/п\tОбоснование\tНаименование работ\tЕд. изм.\tНа ед.\tКоэфф.\tВсего\tНа ед. в баз. ценах\tИндекс (ГОСР)\tНа ед. в текущем уровне цен\tКоэффициенты\tВсего в текущем уровне цен",
        "2\t".implode("\t", range(1, 12)),
        "3\t1\tГЭСН01\tУкладка плитки\tм2\t5\t1\t5\t100\t2\t200\t1\t1000",
        "4\t1.1\t01.02\tПлитка\tм2\t\t\t5\t40\t2\t\t\t400",
        "5\t1.2\t01.03\tКлей\tкг\t\t\t3\t20\t2\t40\t\t120",
    ]);
    $resources = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid)['items'][0]['resources'];

    expect($resources[0])->toMatchArray(['price_base' => '40', 'price_curr' => null, 'amount' => '400'])
        ->and($resources[1])->toMatchArray(['price_base' => '20', 'price_curr' => '40', 'amount' => '120']);
});

test('перенос продолжает название работы, явные примечания с адресами хранятся отдельно', function (): void {
    $grid = implode("\n", [
        '## SHEET: БИМ',
        "1\t№\tШифр\tНаименование\tЕд.\tНа ед.\tКоэф.\tВсего\tБаз. цена\tКоэфф.\tВсего баз.\tИндекс\tВсего тек.",
        "2\t".implode("\t", range(1, 12)),
        "3\t7\tФЕР01-01\tУстройство основания\tм3\t2\t1\t2\t100\t1\t200\t2\t400",
        "4\t\t\tиз песка",
        "5\t\t\tПримечание: слой 50 мм",
        "6\t\t\tПРИМЕЧАНИЯ к монтажу\tПРИМЕЧАНИЯ к монтажу",
    ]);
    $items = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid)['items'];

    expect($items)->toHaveCount(1)
        ->and($items[0]['name'])->toBe('Устройство основания из песка')
        ->and($items[0]['notes'])->toBe([
            ['source_location' => 'sheet:1:row:5', 'text' => 'Примечание: слой 50 мм'],
            ['source_location' => 'sheet:1:row:6', 'text' => 'ПРИМЕЧАНИЯ к монтажу'],
        ]);
});

test('расшифровка подытога РИМ сохраняет суммы до следующей работы без номера', function (): void {
    $grid = implode("\n", [
        '## SHEET: РИМ',
        "1\t№ п/п\tОбоснование\tНаименование работ\tЕд. изм.\tНа ед.\tКоэфф.\tВсего\tНа ед. в баз. ценах\tИндекс (ГОСР)\tНа ед. в текущем уровне цен\tКоэффициенты\tВсего в текущем уровне цен",
        "2\t".implode("\t", range(1, 12)),
        "3\t1\tГЭСН01\tУкладка плитки\tм2\t5\t1\t5\t100\t2\t200\t1\t1000",
        "4\t\t\tИтого по разделу".str_repeat("\t", 9).'1000',
        "5\t\t\tСостав затрат",
        "6\t\t\tДоставка\tДоставка".str_repeat("\t", 8).'500',
        "7\t\t\tПогрузка\tт\t2\t1\t2\t100\t2\t200\t1\t400",
    ]);
    $result = (new DeterministicSpreadsheetEstimateParser)->parseTextGrid($grid);
    expect(array_column($result['items'], 'row'))->toBe([3, 7])
        ->and(array_column($result['totals'], 'amount', 'row')[6])->toBe('500');
});
