<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\SpreadsheetSheetHeaderReader;
use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;

/** @param array<string, string> $entries */
function spreadsheetArchive(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'sheet-headers-');
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    return $path;
}

function bundleSheetRecord(int $state, string $name, int $relChars = 0xFFFFFFFF): string
{
    $utf16 = mb_convert_encoding($name, 'UTF-16LE', 'UTF-8');
    $payload = pack('VVV', $state, 1, $relChars).($relChars === 0xFFFFFFFF ? '' : str_repeat("\0\0", $relChars)).pack('V', intdiv(strlen($utf16), 2)).$utf16;

    return "\x9C\x01".chr(strlen($payload)).$payload;
}

beforeEach(function (): void {
    $this->reader = new SpreadsheetSheetHeaderReader(new XlsxResourceGuard);
    $this->files = [];
});

afterEach(function (): void {
    array_map('unlink', array_filter($this->files, 'is_file'));
});

test('xlsx: имена и видимость листов читаются из workbook.xml, в том числе по relationship', function (): void {
    $sheets = '<sheets><sheet name="Смета" sheetId="1" r:id="rId1"/><sheet name="Скрытый" sheetId="2" state="hidden" r:id="rId2"/><sheet name="" sheetId="3"/><sheet sheetId="4"/></sheets>';
    $workbook = '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.$sheets.'</workbook>';
    $rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="/xl/custom.xml"/></Relationships>';

    $byDefault = $this->files[] = spreadsheetArchive(['xl/workbook.xml' => $workbook]);
    $byRels = $this->files[] = spreadsheetArchive(['_rels/.rels' => $rels, 'xl/custom.xml' => $workbook]);
    $expected = [['name' => 'Смета', 'state' => 'visible'], ['name' => 'Скрытый', 'state' => 'hidden']];

    expect($this->reader->listXlsxSheetHeaders($byDefault))->toBe($expected)
        ->and($this->reader->listXlsxSheetHeaders($byRels, 1_000_000))->toBe($expected);
});

test('xlsx: недоступный файл, не архив, отсутствующий workbook и DOCTYPE дают null', function (): void {
    $relsToMissing = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://x/officeDocument" Target="missing.xml"/></Relationships>';
    $relsExternal = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://x/officeDocument" Target="http://evil/x.xml" TargetMode="External"/></Relationships>';
    $notZip = $this->files[] = tempnam(sys_get_temp_dir(), 'not-zip-');
    file_put_contents($notZip, 'plain text');
    $noWorkbook = $this->files[] = spreadsheetArchive(['other.txt' => 'x']);
    $missingTarget = $this->files[] = spreadsheetArchive(['_rels/.rels' => $relsToMissing]);
    $external = $this->files[] = spreadsheetArchive(['_rels/.rels' => $relsExternal, 'xl/workbook.xml' => '<workbook/>']);
    $doctype = $this->files[] = spreadsheetArchive(['xl/workbook.xml' => '<?xml version="1.0"?><!DOCTYPE workbook [<!ENTITY a "b">]><workbook/>']);

    foreach ([$this->reader->listXlsxSheetHeaders('/nonexistent/file.xlsx'), $this->reader->listXlsxSheetHeaders($notZip), $this->reader->listXlsxSheetHeaders($noWorkbook),
        $this->reader->listXlsxSheetHeaders($missingTarget), $this->reader->listXlsxSheetHeaders($external), $this->reader->listXlsxSheetHeaders($doctype)] as $result) {
        expect($result)->toBeNull();
    }
});

test('ods: скрытые таблицы определяются по стилям из styles.xml и content.xml', function (): void {
    $ns = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"';
    $styles = '<?xml version="1.0"?><office:document-styles '.$ns.'><office:styles><style:style style:name="ta-hidden" style:family="table"><style:table-properties table:display="false"/></style:style>'
        .'<style:style style:name="ta-shown" style:family="table"><style:table-properties table:display="true"/></style:style><style:style style:name="empty" style:family="table"/></office:styles></office:document-styles>';
    $content = '<?xml version="1.0"?><office:document-content '.$ns.'><office:automatic-styles><style:style style:name="ta-local" style:family="table"><style:table-properties table:display="false"/></style:style>'
        .'<style:style style:name="co1" style:family="column"><style:table-properties table:display="false"/></style:style></office:automatic-styles><office:body><office:spreadsheet>'
        .'<table:table table:name="Смета" table:style-name="ta-shown"/><table:table table:name="Скрытая" table:style-name="ta-hidden"/><table:table table:name="Локальная" table:style-name="ta-local"/><table:table table:name="Без стиля"/><table:table table:name=""/>'
        .'</office:spreadsheet></office:body></office:document-content>';

    $withStyles = $this->files[] = spreadsheetArchive(['content.xml' => $content, 'styles.xml' => $styles]);
    $contentOnly = $this->files[] = spreadsheetArchive(['content.xml' => $content]);

    expect($this->reader->listOdsSheetHeaders($withStyles))->toBe([
        ['name' => 'Смета', 'state' => 'visible'], ['name' => 'Скрытая', 'state' => 'hidden'],
        ['name' => 'Локальная', 'state' => 'hidden'], ['name' => 'Без стиля', 'state' => 'visible'],
    ])->and($this->reader->listOdsSheetHeaders($contentOnly))->toBe([
        ['name' => 'Смета', 'state' => 'visible'], ['name' => 'Скрытая', 'state' => 'visible'],
        ['name' => 'Локальная', 'state' => 'hidden'], ['name' => 'Без стиля', 'state' => 'visible'],
    ]);
});

test('ods: без content.xml, с DOCTYPE в стилях и недоступный файл дают null', function (): void {
    $noContent = $this->files[] = spreadsheetArchive(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet']);
    $badStyles = $this->files[] = spreadsheetArchive(['content.xml' => '<doc/>', 'styles.xml' => '<?xml version="1.0"?><!DOCTYPE s [<!ENTITY a "b">]><s/>']);
    $badContent = $this->files[] = spreadsheetArchive(['content.xml' => '<?xml version="1.0"?><!DOCTYPE s [<!ENTITY a "b">]><s/>']);
    $notZip = $this->files[] = tempnam(sys_get_temp_dir(), 'not-zip-');

    expect($this->reader->listOdsSheetHeaders($noContent))->toBeNull()->and($this->reader->listOdsSheetHeaders($badStyles))->toBeNull()
        ->and($this->reader->listOdsSheetHeaders($badContent))->toBeNull()->and($this->reader->listOdsSheetHeaders($notZip))->toBeNull()
        ->and($this->reader->listOdsSheetHeaders('/nonexistent/file.ods'))->toBeNull();
});

test('xlsb: листы читаются из workbook.bin, повреждённый или отсутствующий поток даёт null', function (): void {
    $binary = "\x83\x01\x00".bundleSheetRecord(0, 'Смета').bundleSheetRecord(2, 'Служебный');
    $good = $this->files[] = spreadsheetArchive(['xl/workbook.bin' => $binary]);
    $broken = $this->files[] = spreadsheetArchive(['xl/workbook.bin' => 'garbage']);
    $none = $this->files[] = spreadsheetArchive(['x.txt' => 'x']);
    $notZip = $this->files[] = tempnam(sys_get_temp_dir(), 'not-zip-');

    expect($this->reader->listXlsbSheetHeaders($good))->toBe([['name' => 'Смета', 'state' => 'visible'], ['name' => 'Служебный', 'state' => 'veryHidden']])
        ->and($this->reader->listXlsbSheetHeaders($broken))->toBeNull()->and($this->reader->listXlsbSheetHeaders($none))->toBeNull()
        ->and($this->reader->listXlsbSheetHeaders($notZip))->toBeNull()->and($this->reader->listXlsbSheetHeaders('/nonexistent/file.xlsb'))->toBeNull();
});

test('разбор BIFF12: пропускает чужие записи и пустые имена, отвергает усечённые и неизвестные состояния', function (): void {
    $begin = "\x83\x01\x00";
    $foreign = "\x01\x02ab";

    expect($this->reader->parseXlsbWorkbookSheets($begin))->toBe([])
        ->and($this->reader->parseXlsbWorkbookSheets($begin.$foreign.bundleSheetRecord(1, 'Лист', relChars: 2).bundleSheetRecord(0, '')))->toBe([['name' => 'Лист', 'state' => 'hidden']]);

    foreach ([
        '' => '',
        'нет BrtBeginBook' => "\x01\x00",
        'усечённый заголовок размера' => "\x83",
        'размер выходит за поток' => "\x83\x05\x00",
        'неизвестное состояние' => $begin.bundleSheetRecord(7, 'Лист'),
        'усечённая запись' => $begin."\x9C\x01\x40\x00",
        'слишком короткая запись' => $begin."\x9C\x01\x04".str_repeat("\0", 4),
        'rel длиннее записи' => $begin.bundleSheetRecord(0, 'Лист', relChars: 0).substr(bundleSheetRecord(0, 'Лист'), 0, 3).pack('VVV', 0, 1, 500)."\0\0\0\0",
        'длина имени за пределами записи' => $begin."\x9C\x01\x10".pack('VVVV', 0, 1, 0xFFFFFFFF, 99),
        'размер из 5 байт' => $begin."\x01\x80\x80\x80\x80\x01",
    ] as $case => $input) {
        expect($this->reader->parseXlsbWorkbookSheets($input))->toBeNull($case);
    }
});
