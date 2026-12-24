<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;

// Только доверенный синтетический образец. Входы пилота здесь не открываются.
test('разреженный ODS пилота кодирует полный лист и скрытые служебные колонки', function (): void {
    $path = resource_path('corpus/estimates/samples/EST-ODS-PILOT-001.ods');
    expect(hash_file('sha256', $path))->toBe('8cb141bdc4f28635560a0926a39fbfeccc0c4e37c4d9ca3914911351466be2e5');
    $table = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
    $doc = new DOMDocument;
    $doc->loadXML(file_get_contents('zip://'.$path.'#content.xml'), LIBXML_NONET);
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('t', $table);
    $hidden = 0;
    foreach ($xpath->query('//t:table-column[@t:visibility="collapse"]') as $column) {
        $hidden += (int) $column->getAttributeNS($table, 'number-columns-repeated');
    }
    expect($hidden)->toBe(266);

    $rows = 0;
    $labels = [];
    foreach ($xpath->query('//t:table-row') as $row) {
        $width = 0;
        foreach ($xpath->query('t:table-cell | t:covered-table-cell', $row) as $cell) {
            if ($rows === 51 && $cell->textContent !== '') {
                $labels[$width + 1] = $cell->textContent;
            }
            $width += max(1, (int) $cell->getAttributeNS($table, 'number-columns-repeated'));
        }
        expect($width)->toBe(16384);
        $rows += max(1, (int) $row->getAttributeNS($table, 'number-rows-repeated'));
    }
    expect($rows)->toBe(1048576)
        ->and($labels[3])->toBe('Пресс')
        ->and($labels[241])->toBe('Машина')
        ->and(app(XlsxResourceGuard::class)->withinCellBudgetInProcess($path, 'ods', 2_000_000, true))->toBeFalse();
});

test('числа ODS после объединённых и повторяющихся ячеек сохраняют адреса без разворачивания пустого хвоста', function (): void {
    $path = resource_path('corpus/estimates/samples/EST-ODS-PILOT-001.ods');
    $raw = RawSpreadsheetNumericReader::extract($path, 'ods')['Стенд'];
    expect(array_keys($raw))->toBe([44, 46, 48, 49, 50, 51, 52, 53, 54])
        ->and($raw[44][8])->toBe('4')
        ->and($raw[44][16])->toBe('12')
        ->and($raw[46])->toBe([9 => '2', 10 => '1.5', 11 => '3'])
        ->and($raw[52])->toBe([9 => '1', 11 => '3', 12 => '15', 13 => '2', 14 => '30', 16 => '90'])
        ->and($raw[53][16])->toBe('30')
        ->and($raw[54][16])->toBe('120')
        ->and(bcadd($raw[52][16], $raw[54][16], 0))->toBe($raw[50][16]);
});
