<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Spreadsheet\RawSpreadsheetNumericReader;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;

function checkpointWorkbook(string $rows, string $target = 'worksheets/one.xml'): string
{
    $path = tempnam(sys_get_temp_dir(), 'cell-index');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" state="hidden" r:id="s"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="s" Type="urn:test/worksheet" Target="'.$target.'"/></Relationships>');
    $zip->addFromString('xl/worksheets/one.xml', '<worksheet><sheetData>'.$rows.'</sheetData></worksheet>');
    $zip->close();

    return $path;
}

test('индекс сохраняет точные значения за пределами описи и возобновляет только остаток', function (): void {
    $rows = '';
    $expected = '';
    for ($i = 1; $i <= 8500; $i++) {
        $rows .= '<row><c r="A'.$i.'"><v>99999999999999.99</v></c></row>';
        $expected .= '[1,"A'.$i.'","n","0",null,"99999999999999.99",null]'."\n";
    }
    $path = checkpointWorkbook($rows.'<row hidden="1"><c r="A8501"><f si="2">A1/3</f></c><c r="B8501"><f si="2"/><v>0</v></c><c r="C8501"/></row>');
    $expected .= '[1,"A8501","n","0","A1/3",null,"2"]'."\n".'[1,"B8501","n","0","","0","2"]'."\n".'[1,"C8501","n","0",null,null,null]'."\n";
    $stream = tmpfile();
    try {
        $manifest = ['source_sheets' => [['name' => 'S']]];
        RawSpreadsheetNumericReader::supplementManifest($path, $manifest);
        expect($manifest['source_sheets'][0]['observations_incomplete'])->toBeTrue();
        XlsxCellIndex::attach($path, $manifest);
        $plan = XlsxCellIndex::build($path, static function (string $block) use ($stream): void {
            XlsxCellIndex::write($stream, $block);
        });
        $sha = hash_file('sha256', $path);
        expect($manifest['cell_index'])->toBe($plan)
            ->and($plan['cells'])->toBe(8503)
            ->and($plan['formulas'])->toBe(2)
            ->and($plan['digest'])->toBe(hash('sha256', $expected))
            ->and($plan['blocks'])->toHaveCount(5)
            ->and(json_encode($plan))->not->toContain('99999999999999.99');
        rewind($stream);
        $restored = iterator_to_array(XlsxCellIndex::restore($stream, $plan, $sha));
        expect(implode('', $restored))->toBe($expected);
        $output = [];
        $consume = static function (int $number, string $block) use (&$output): void {
            $output[$number] = $block;
        };
        XlsxCellIndex::replay($path, $sha, $plan, 3, $consume);
        expect($output)->toBe(array_slice($restored, 3, null, true));
        $output = [];
        expect(fn () => XlsxCellIndex::replay($path, str_repeat('f', 64), $plan, 0, $consume))->toThrow(UnexpectedValueException::class);
        $plan['blocks'][0][3] = str_repeat('f', 64);
        expect(fn () => XlsxCellIndex::replay($path, $sha, $plan, 0, $consume))->toThrow(UnexpectedValueException::class)
            ->and($output)->toBe([]);
        rewind($stream);
        expect(fn () => iterator_to_array(XlsxCellIndex::restore($stream, $plan, $sha)))->toThrow(UnexpectedValueException::class);
        rewind($stream);
        ftruncate($stream, 10);
        expect(fn () => iterator_to_array(XlsxCellIndex::restore($stream, $manifest['cell_index'], $sha)))->toThrow(UnexpectedValueException::class);
    } finally {
        fclose($stream);
        unlink($path);
    }
});

test('индекс не подтверждает неполный или неоднозначный лист', function (string $rows, string $target): void {
    $path = checkpointWorkbook($rows, $target);
    try {
        $manifest = ['source_sheets' => [['name' => 'S', 'observations_incomplete' => true]]];
        XlsxCellIndex::attach($path, $manifest);
        expect($manifest)->not->toHaveKey('cell_index')
            ->and($manifest['cell_index_unavailable'])->toBeTrue();
    } finally {
        unlink($path);
    }
})->with([
    ['<row><c r="A1"/><c r="A1"/></row>', 'worksheets/one.xml'],
    ['<row><c r="A1"><v>1</v><v>2</v></c></row>', 'worksheets/one.xml'],
    ['<row><c r="A1"/></row>', '../worksheets/one.xml'],
    ['<row><c r="A1"/></row>', 'https://example.invalid/external.xml'],
    ['<!DOCTYPE worksheet>', 'worksheets/one.xml'],
    ['<row>', 'worksheets/one.xml'],
]);
