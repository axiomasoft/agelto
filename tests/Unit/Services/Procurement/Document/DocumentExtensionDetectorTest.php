<?php

declare(strict_types=1);

use App\Services\Procurement\Document\DocumentExtensionDetector;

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
