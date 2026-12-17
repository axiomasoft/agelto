<?php

declare(strict_types=1);

use App\Services\Procurement\Document\DocumentExtensionDetector;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

test('определяет расширение по названию и URL, отсекая числа и веб-скрипты', function (): void {
    expect(DocumentExtensionDetector::fromName('Локальная смета.xlsx'))->toBe('xlsx')
        ->and(DocumentExtensionDetector::fromName('Проект контракта.DOCX '))->toBe('docx')
        ->and(DocumentExtensionDetector::fromName('Архив.7z'))->toBe('7z')
        ->and(DocumentExtensionDetector::fromName('Смета.gsfx'))->toBe('gsfx')
        ->and(DocumentExtensionDetector::fromName('Смета № 1 от 01.01.2026'))->toBeNull()
        ->and(DocumentExtensionDetector::fromName('Приложение 01.02'))->toBeNull()
        ->and(DocumentExtensionDetector::fromName('Документ без расширения', 'https://zakupki.gov.ru/files/spec.pdf?id=10'))->toBe('pdf')
        ->and(DocumentExtensionDetector::fromName('Электронный документ', 'https://zakupki.gov.ru/filestore/download.html?id=42'))->toBeNull()
        ->and(DocumentExtensionDetector::fromName('Электронный документ', 'https://zakupki.gov.ru/download.php?id=42'))->toBeNull();
});

test('определяет реальное расширение по сигнатуре байтов и MIME и исправляет ошибочное имя', function (): void {
    expect(DocumentExtensionDetector::fromContent('application/pdf', "%PDF-1.7\n...", 'document.docx'))->toBe('pdf')
        ->and(DocumentExtensionDetector::fromContent('image/png', "\x89PNG\r\n\x1a\n...", 'scan.bin'))->toBe('png')
        ->and(DocumentExtensionDetector::fromContent('image/jpeg', "\xff\xd8\xff\xe0...", 'photo.png'))->toBe('jpg')
        ->and(DocumentExtensionDetector::fromContent('application/rtf', '{\\rtf1\\ansi...', 'note.doc'))->toBe('rtf')
        ->and(DocumentExtensionDetector::fromContent('application/x-7z-compressed', "7z\xbc\xaf'\x1c...", 'archive'))->toBe('7z')
        ->and(DocumentExtensionDetector::fromContent('application/vnd.rar', "Rar!\x1a\x07\x01\0...", 'archive'))->toBe('rar')
        ->and(DocumentExtensionDetector::fromContent(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            "PK\x03\x04...",
            'estimate.zip',
        ))->toBe('xlsx')
        ->and(DocumentExtensionDetector::fromContent(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            "PK\x03\x04...",
            'contract.zip',
        ))->toBe('docx')
        ->and(DocumentExtensionDetector::fromContent('application/zip', "PK\x03\x04...", 'smeta.gsfx'))->toBe('gsfx')
        ->and(DocumentExtensionDetector::fromContent('application/zip', "PK\x03\x04...", 'bundle.pdf'))->toBe('zip')
        ->and(DocumentExtensionDetector::fromContent('application/vnd.ms-excel', "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1...", 'table.doc'))->toBe('xls')
        ->and(DocumentExtensionDetector::fromContent('application/msword', "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1...", 'document'))->toBe('doc');
});

test('определяет OOXML/ODS/GSFX/XLSB по структуре ZIP, OLE2 по UTF-16LE потокам, XML/GGE/ARPS и ЭЦП CMS', function (): void {
    // ZIP local header inspection for xl/workbook.xml even with misleading filename and generic MIME
    $buildZipLocal = static function (string $entryName, string $payload = ''): string {
        return "PK\x03\x04".str_repeat("\0", 14).pack('VV', strlen($payload), strlen($payload))
            .pack('vv', strlen($entryName), 0).$entryName.$payload;
    };

    expect(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('xl/workbook.xml'), 'fake.pdf'))->toBe('xlsx')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('xl/workbook.bin'), 'fake.bin'))->toBe('xlsb')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('word/document.xml'), 'fake.pdf'))->toBe('docx')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('ppt/presentation.xml'), 'fake.bin'))->toBe('pptx')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('mimetype', 'application/vnd.oasis.opendocument.spreadsheet'), 'fake.zip'))->toBe('ods')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('mimetype', 'application/vnd.oasis.opendocument.text'), 'fake.zip'))->toBe('odt')
        ->and(DocumentExtensionDetector::fromContent('application/download', $buildZipLocal('Properties.txt').$buildZipLocal('Data.xml'), 'smeta.bin'))->toBe('gsfx');

    // Real ZipArchive central directory check via temporary file
    $zipPath = tempnam(sys_get_temp_dir(), 'det-zip-');
    assert(is_string($zipPath));
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('Properties.txt', '1');
    $zip->addFromString('Data.xml', '<root/>');
    $zip->close();
    try {
        expect(DocumentExtensionDetector::fromContent('application/download', "PK\x03\x04", 'unknown.bin', $zipPath))->toBe('gsfx');
    } finally {
        @unlink($zipPath);
    }

    // Seekable php://temp stream with > 8 KiB padding before Properties.txt and Data.xml
    $paddedZipPath = tempnam(sys_get_temp_dir(), 'det-pad-');
    assert(is_string($paddedZipPath));
    $paddedZip = new ZipArchive;
    $paddedZip->open($paddedZipPath, ZipArchive::OVERWRITE);
    $paddedZip->addFromString('00-padding.bin', str_repeat('P', 12_288));
    $paddedZip->addFromString('Properties.txt', '1');
    $paddedZip->addFromString('Data.xml', '<root/>');
    $paddedZip->close();
    $zipBytes = file_get_contents($paddedZipPath);
    @unlink($paddedZipPath);
    assert(is_string($zipBytes));
    $memStream = fopen('php://temp/maxmemory:2097152', 'r+b');
    assert(is_resource($memStream));
    fwrite($memStream, $zipBytes);
    rewind($memStream);
    try {
        expect(DocumentExtensionDetector::fromContent('application/pdf', substr($zipBytes, 0, 8192), 'wrong.pdf', stream: $memStream))->toBe('gsfx');
    } finally {
        fclose($memStream);
    }

    // OLE2 UTF-16LE directory stream inspection (overrides wrong filename .pdf or .doc)
    $oleHeader = "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1";
    $workbookUtf16 = "W\x00o\x00r\x00k\x00b\x00o\x00o\x00k\x00";
    $wordDocUtf16 = "W\x00o\x00r\x00d\x00D\x00o\x00c\x00u\x00m\x00e\x00n\x00t\x00";
    $pptUtf16 = "P\x00o\x00w\x00e\x00r\x00P\x00o\x00i\x00n\x00t\x00 \x00D\x00o\x00c\x00u\x00m\x00e\x00n\x00t\x00";
    expect(DocumentExtensionDetector::fromContent('application/download', $oleHeader.$workbookUtf16, 'wrong.pdf'))->toBe('xls')
        ->and(DocumentExtensionDetector::fromContent('application/download', $oleHeader.str_repeat("\0", 512).$workbookUtf16, 'wrong.pdf'))->toBe('xls')
        ->and(DocumentExtensionDetector::fromContent('application/download', $oleHeader.$wordDocUtf16, 'wrong.xls'))->toBe('doc')
        ->and(DocumentExtensionDetector::fromContent('application/download', $oleHeader.$pptUtf16, 'wrong.bin'))->toBe('ppt')
        ->and(DocumentExtensionDetector::fromContent('application/download', $oleHeader, 'estimate.xls'))->toBe('xls');

    // XML / GGE / ARPS / CMS
    $ggeXml = "\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?><?xml-stylesheet type=\"text/xsl\" href=\"style.xsl\"?><LocalEstimate><Name>1</Name></LocalEstimate>";
    $gsXml = '<?xml version="1.0"?><Document ProgramVersion="GRAND 2026"></Document>';
    $arpsWin1251 = mb_convert_encoding("0#comment\n1#АРПС 1.10#\n", 'Windows-1251', 'UTF-8');
    $cmsDer = "\x30\x82\x01\x00\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x07\x02".str_repeat("\0", 16);
    $cmsPem = "-----BEGIN CMS-----\nMII...\n-----END CMS-----";

    expect(DocumentExtensionDetector::fromContent('application/download', $ggeXml, 'smeta.bin'))->toBe('gge')
        ->and(DocumentExtensionDetector::fromContent('application/download', $gsXml, 'smeta.bin'))->toBe('xml')
        ->and(DocumentExtensionDetector::fromContent('text/plain', "1#АРПС 1.10#\n", 'smeta.txt'))->toBe('arps')
        ->and(DocumentExtensionDetector::fromContent('text/plain', $arpsWin1251, 'smeta.txt'))->toBe('arps')
        ->and(DocumentExtensionDetector::fromContent('application/octet-stream', $cmsDer, 'sign.p7s'))->toBe('p7s')
        ->and(DocumentExtensionDetector::fromContent('application/octet-stream', $cmsPem, 'sign.bin'))->toBe('sig');
});

test('OLE2 не принимает текст Word за таблицу', function (string $text): void {
    $head = hex2bin('d0cf11e0a1b11ae1').mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    expect(DocumentExtensionDetector::fromContent('application/x-ole-storage', $head, 'contract.doc'))->toBe('doc');
})->with(['WordDocument Bookmark', 'Workbook WordDocument', 'WordDocument Workbook', 'Bookmark', 'Workbook']);

test('OLE2 определяет формат по корневому потоку и не заходит во вложенное хранилище', function (string $main, string $nested, string $expected, string $wrong): void {
    $entry = static function (string $name, int $type, int $right = -1, int $child = -1): string {
        $bytes = mb_convert_encoding($name."\0", 'UTF-16LE', 'UTF-8');

        return str_pad(str_pad($bytes, 64, "\0").pack('vCCVVV', strlen($bytes), $type, 1, -1, $right, $child), 128, "\0");
    };
    $header = str_pad(hex2bin('d0cf11e0a1b11ae1'), 26, "\0").pack('vvvv', 3, 0xFFFE, 9, 6);
    $header = str_pad($header, 44, "\0").pack('VV', 1, 1);
    $header = str_pad($header, 76, "\0").pack('V', 0);
    $cfb = str_pad($header, 512, "\xff").str_pad(pack('VV', -3, -2), 512, "\xff")
        .$entry('Root Entry', 5, child: 1).$entry('ObjectPool', 1, right: 3, child: 2)
        .$entry($nested, 2).$entry($main, 2);
    expect(DocumentExtensionDetector::fromContent('application/x-ole-storage', $cfb, $wrong))->toBe($expected);
})->with([
    ['WordDocument', 'Workbook', 'doc', 'wrong.xls'],
    ['Workbook', 'WordDocument', 'xls', 'wrong.doc'],
    ['Book', 'WordDocument', 'xls', 'wrong.doc'],
    ['PowerPoint Document', 'Workbook', 'ppt', 'wrong.xls'],
]);

test('OLE2 читает каталог XLS из файла за пределами префикса', function (): void {
    $book = new Spreadsheet;
    $book->getActiveSheet()->setCellValue('A1', 'WordDocument');
    $path = tempnam(sys_get_temp_dir(), 'det-xls-');
    try {
        (new Xls($book))->save($path);
        $head = file_get_contents($path, length: 512);
        expect(DocumentExtensionDetector::fromContent('application/msword', $head, 'contract.doc', $path))->toBe('xls');
    } finally {
        $book->disconnectWorksheets();
        unlink($path);
    }
});
