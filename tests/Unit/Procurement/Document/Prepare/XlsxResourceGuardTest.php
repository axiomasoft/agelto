<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\XlsxResourceGuard;
use App\Support\Files\PipelineTemporaryFile;

test('xlsx guard отклоняет compressed decoded-byte bomb до PhpSpreadsheet', function (): void {
    config(['ai.prepare.xlsx_max_decoded_mb' => 1, 'ai.prepare.xlsx_max_compression_ratio' => 10_000]);
    $path = hostileXlsx(['xl/worksheets/sheet1.xml' => str_repeat('A', 2 * 1024 * 1024)]);

    try {
        expect(app(XlsxResourceGuard::class)->accepts(path: $path, extension: 'xlsx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

test('xlsx guard считает cell nodes потоково до metadata и full load', function (): void {
    config([
        'ai.prepare.xlsx_max_cells' => 3,
        'ai.prepare.xlsx_max_compression_ratio' => 10_000,
    ]);
    $path = hostileXlsx([
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/><c r="B1"/><c r="C1"/><c r="D1"/></row></sheetData></worksheet>',
    ]);

    try {
        expect(app(XlsxResourceGuard::class)->accepts(path: $path, extension: 'xlsx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

test('xlsx guard не теряет cell tag на границе streaming chunk', function (): void {
    config([
        'ai.prepare.xlsx_max_cells' => 1,
        'ai.prepare.xlsx_max_compression_ratio' => 10_000,
    ]);
    $prefix = '<worksheet><sheetData>';
    $xml = $prefix.str_repeat(' ', 8191 - strlen($prefix))
        .'<c r="A1"/><c r="B1"/></sheetData></worksheet>';
    $path = hostileXlsx(['xl/worksheets/sheet1.xml' => $xml]);

    try {
        expect(strpos($xml, '<c'))->toBe(8191)
            ->and(app(XlsxResourceGuard::class)->accepts(path: $path, extension: 'xlsx'))->toBeFalse();
    } finally {
        @unlink($path);
    }
});

test('xlsx guard отклоняет DOCTYPE и ENTITY объявления в xml и rels записях в UTF-8 и UTF-16', function (string $entryName, string $payload): void {
    $path = hostileXlsx([$entryName => $payload]);

    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->accepts(path: $path, extension: 'xlsx'))->toBeFalse();
        expect(fn () => $guard->assertSafeXmlEntries($path))->toThrow(RuntimeException::class);
    } finally {
        @unlink($path);
    }
})->with([
    'utf8 doctype in worksheet' => [
        'xl/worksheets/sheet1.xml',
        '<?xml version="1.0"?><!DOCTYPE worksheet [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet/>',
    ],
    'utf8 bare doctype in worksheet' => [
        'xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE worksheet><worksheet/>',
    ],
    'utf8 entity in rels' => [
        '_rels/.rels',
        '<?xml version="1.0"?><!ENTITY lol "lol"><Relationships/>',
    ],
    'utf16le doctype in sharedStrings' => [
        'xl/sharedStrings.xml',
        "\xFF\xFE".mb_convert_encoding('<?xml version="1.0"?><!DOCTYPE sst><sst/>', 'UTF-16LE', 'UTF-8'),
    ],
]);

test('проверка XML отклоняет запись больше лимита и принимает запись ровно на границе', function (): void {
    config(['ai.prepare.xlsx_max_decoded_mb' => 1, 'ai.prepare.xlsx_max_compression_ratio' => 10_000]);
    $limit = 1024 * 1024;
    $maximalXml = '<xml>'.str_repeat(' ', $limit - strlen('<xml></xml>')).'</xml>';
    $valid = hostileXlsx(['content.xml' => $maximalXml]);
    $oversize = hostileXlsx(['content.xml' => $maximalXml."\n"]);

    try {
        $guard = app(XlsxResourceGuard::class);
        $guard->assertSafeXmlEntries($valid);
        expect(fn () => $guard->assertSafeXmlEntries($oversize))->toThrow(RuntimeException::class, 'превышает лимит размера');
    } finally {
        unlink($valid);
        unlink($oversize);
    }
});

test('проверка XML отклоняет повреждённый ZIP-контейнер', function (): void {
    $path = PipelineTemporaryFile::create(prefix: 'broken_zip_', extension: 'xlsx');
    file_put_contents($path, "PK\x03\x04");

    try {
        expect(fn () => app(XlsxResourceGuard::class)->assertSafeXmlEntries($path))
            ->toThrow(RuntimeException::class, 'Не удалось открыть ZIP-контейнер');
    } finally {
        unlink($path);
    }
});

test('xlsx guard разрешает и проверяет листы по workbook.xml + workbook.xml.rels (включая нестандартные пути)', function (): void {
    config([
        'ai.prepare.xlsx_max_cells' => 3,
        'ai.prepare.xlsx_max_compression_ratio' => 10_000,
    ]);
    $path = hostileXlsx([
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Custom" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="custom_sheets/part1.xml"/></Relationships>',
        'xl/custom_sheets/part1.xml' => '<worksheet><sheetData><row><c r="A1"/><c r="B1"/><c r="C1"/><c r="D1"/></row></sheetData></worksheet>',
    ]);

    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->accepts(path: $path, extension: 'xlsx'))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $path, extension: 'xlsx', maxCells: 3))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $path, extension: 'xlsx', maxCells: 4, maxDecodedBytes: 256 * 1024 * 1024))->toBeTrue();
    } finally {
        @unlink($path);
    }
});

test('xlsx guard отклоняет traversal и external target в workbook.xml.rels', function (string $attrs): void {
    $path = hostileXlsx([
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Evil" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '.$attrs.'/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData/></worksheet>',
    ]);

    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->accepts(path: $path, extension: 'xlsx'))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $path, extension: 'xlsx', maxCells: 100))->toBeFalse();
    } finally {
        @unlink($path);
    }
})->with([
    'traversal' => ['Target="../../etc/passwd"'],
    'external' => ['Target="https://evil.test/sheet.xml" TargetMode="External"'],
]);

test('xlsx guard отклоняет некорректные workbook/sheet relationships и не откатывается к conventional путям', function (array $entries): void {
    $path = hostileXlsx($entries);

    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->accepts(path: $path, extension: 'xlsx'))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $path, extension: 'xlsx', maxCells: 100))->toBeFalse();
    } finally {
        @unlink($path);
    }
})->with([
    'external workbook target in _rels/.rels' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="https://evil.test/workbook.xml" TargetMode="External"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
    'traversing workbook target in _rels/.rels' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="../../etc/passwd"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
    'missing workbook target in _rels/.rels' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/missing-workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
    'unresolved sheet rId in workbook.xml' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rIdMissing"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
    'missing workbook.xml.rels when workbook.xml references sheet rId' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
    'missing referenced worksheet part in workbook.xml.rels' => [[
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/missing-sheet.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/></row></sheetData></worksheet>',
    ]],
]);

test('xlsx guard разрешает case-variant _rels/.rels, workbook.xml и workbook.xml.rels и не дедуплицирует дубликаты <sheet>', function (): void {
    config([
        'ai.prepare.xlsx_max_cells' => 5,
        'ai.prepare.xlsx_max_compression_ratio' => 10_000,
    ]);

    $casePath = hostileXlsx([
        '_RELS/.RELS' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/Workbook.xml"/></Relationships>',
        'xl/Workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/Workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/Sheet1.xml"/></Relationships>',
        'xl/worksheets/Sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/><c r="B1"/><c r="C1"/></row></sheetData></worksheet>',
    ]);

    $dupSheetPath = hostileXlsx([
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S1" sheetId="1" r:id="rId1"/><sheet name="S2" sheetId="2" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row><c r="A1"/><c r="B1"/><c r="C1"/></row></sheetData></worksheet>',
    ]);

    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->accepts(path: $casePath, extension: 'xlsx'))->toBeTrue()
            ->and($guard->withinCellBudgetInProcess(path: $casePath, extension: 'xlsx', maxCells: 3))->toBeTrue()
            ->and($guard->accepts(path: $dupSheetPath, extension: 'xlsx'))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $dupSheetPath, extension: 'xlsx', maxCells: 5))->toBeFalse()
            ->and($guard->withinCellBudgetInProcess(path: $dupSheetPath, extension: 'xlsx', maxCells: 6))->toBeTrue();
    } finally {
        @unlink($casePath);
        @unlink($dupSheetPath);
    }
});

/** @param array<string, string> $entries */
function hostileXlsx(array $entries): string
{
    $path = PipelineTemporaryFile::create(prefix: 'xlsx_guard_', extension: 'xlsx');
    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::OVERWRITE))->toBeTrue();

    foreach ($entries as $name => $content) {
        expect($zip->addFromString($name, $content))->toBeTrue();
    }

    $zip->close();

    return $path;
}

test('ширина диапазонов строки XLSX проверяется до чтения книги', function (string $ranges, bool $ok): void {
    $path = hostileXlsx(['xl/worksheets/sheet1.xml' => '<worksheet><sheetData><row spans="'.$ranges.'"/></sheetData></worksheet>']);
    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->withinCellBudgetInProcess($path, 'xlsx', 10))->toBe($ok)
            ->and($guard->accepts($path, 'xlsx'))->toBe($ok);
    } finally {
        unlink($path);
    }
})->with([['1:16384', true], ['1:3 7:12', true], ['7:6', false], ['1:16385', false]]);

test('повторы пробелов ODS ограничены суммарно в пределах строки', function (bool $nextRow): void {
    $xml = '<doc xmlns:t="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><table-row>'
        .'<table-cell><t:s t:c="32767"/></table-cell>'.($nextRow ? '</table-row><table-row>' : '')
        .'<table-cell><t:s/></table-cell></table-row></doc>';
    $path = hostileXlsx(['content.xml' => $xml]);
    try {
        $guard = app(XlsxResourceGuard::class);
        expect($guard->withinCellBudgetInProcess($path, 'ods', 10))->toBe($nextRow)
            ->and($guard->accepts($path, 'ods'))->toBe($nextRow);
    } finally {
        unlink($path);
    }
})->with([true, false]);
