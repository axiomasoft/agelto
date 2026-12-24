<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\TextGridRenderer;
use App\Support\Files\PipelineTemporaryFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Структурный случай пилота 27393. Обе таблицы с shared-формулами видимы.
// Единственный скрытый лист сводит их данные и участвует в итоговой формуле.
// Все имена, адреса, выражения и значения ниже синтетические.
test('одинаковый si на разных листах XLSX сохраняет отдельные формулы и скрытые промежуточные значения', function (): void {
    $path = PipelineTemporaryFile::create(prefix: 'formula_', extension: 'xlsx');
    $book = new Spreadsheet;
    try {
        $book->getActiveSheet()->setTitle('Price');
        $book->createSheet()->setTitle('Rate');
        $book->createSheet()->setTitle('Bridge')->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $book->createSheet()->setTitle('Summary');
        (new Xlsx($book))->save($path);

        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $sheets = [
            '<row r="1"><c r="A1"><v>4</v></c><c r="B1"><f t="shared" si="0" ref="B1:B2">A1*2</f><v>8</v></c></row>'
            .'<row r="2"><c r="A2"><v>5</v></c><c r="B2"><f t="shared" si="0"/><v>10</v></c></row>',
            '<row r="1"><c r="A1"><v>6</v></c><c r="B1"><f t="shared" si="0" ref="B1:B2">A1+7</f><v>13</v></c></row>'
            .'<row r="2"><c r="A2"><v>8</v></c><c r="B2"><f t="shared" si="0"/><v>15</v></c></row>',
            '<row r="1"><c r="A1"><f>Price!B2+Rate!B2</f><v>25</v></c></row>'
            .'<row r="2"><c r="A2"><f>A1*3</f><v>75</v></c></row>',
            '<row r="1"><c r="A1"><f>Bridge!A2</f><v>75</v></c></row>',
        ];
        foreach ($sheets as $i => $rows) {
            $xml = '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rows.'</sheetData></worksheet>';
            expect($zip->addFromString('xl/worksheets/sheet'.($i + 1).'.xml', $xml))->toBeTrue();
        }
        expect($zip->close())->toBeTrue();

        $rendered = app(TextGridRenderer::class)->render($path, 'xlsx', allowRust: false);
        expect($rendered)->not->toBeFalse();
        $inventory = $rendered['workbook_manifest']['source_sheets'];
        expect(array_column($inventory, 'grid'))->toBe([1, 2, null, 3])
            ->and($inventory[0]['formulas'])->toBe([[1, 2, '=A1*2'], [2, 2, '=A2*2']])
            ->and($inventory[1]['formulas'])->toBe([[1, 2, '=A1+7'], [2, 2, '=A2+7']])
            ->and($inventory[2]['state'])->toBe('hidden')
            ->and($inventory[2]['formulas'])->toBe([[1, 1, '=Price!B2+Rate!B2'], [2, 1, '=A1*3']])
            ->and($inventory[2]['extra'])->toBe([[1, 1, '25'], [2, 1, '75']])
            ->and($inventory[3]['formulas'])->toBe([[1, 1, '=Bridge!A2']])
            ->and($rendered['text'])->toContain("2\t5\t10", "2\t8\t15", "1\t75")
            ->not->toContain('## SHEET: Bridge');
    } finally {
        $book->disconnectWorksheets();
        unlink($path);
    }
});
