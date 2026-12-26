<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\DocxStructure;

test('границы DOCX переживают перенос в PDF, а несовпадение слов отменяет всю привязку', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'word');
    try {
        file_put_contents($path, gzdecode(file_get_contents(dirname(__DIR__, 5).'/resources/corpus/common/sources/TERM-DOCX-001.docx.gz')));
        $shape = DocxStructure::read($path);
    } finally {
        unlink($path);
    }
    expect($shape)->not->toBeNull()
        ->and(json_encode($shape, JSON_UNESCAPED_UNICODE))->not->toContain('Заказчик');
    $rendered = <<<'TEXT'
[page:1]
Проект договора. Заказчик — Учебная лаборатория. Подрядчик — Мастерская
макетов.
Условие                         Сумма, руб.
Цена договора                     2400
Обеспечение исполнения            240
Срок выполнения работ: 14 календарных дней. Смета приложена отдельным
файлом.
TEXT;
    $build = fn (string $bytes) => (new DocumentIrBuilder)->build(RepresentationKind::Text, $bytes, 'docx', meta: ['docx_structure' => $shape]);
    $ir = $build($rendered);
    $rows = iterator_to_array($ir->sourceRows(0));
    expect($rows)->toHaveCount(5)
        ->and($rows[3])->toBe([1 => 'Цена договора', 2 => '2400'])
        ->and($rows[5][1])->toEndWith('отдельным файлом.')
        ->and(PreparedIrBytes::restore($ir, hash('sha256', $rendered)))->toBe($rendered);
    $missing = $build(str_replace('2400', '2490', $rendered));
    expect($missing->meta['gaps'])->toContain('docx_structure_unverified')
        ->and($missing->parts[0])->not->toHaveKey('word_rows');
    $split = $build(str_replace('макетов.', "[page:2]\nмакетов.", $rendered));
    expect($split->meta['gaps'])->toContain('docx_structure_unverified');
});

test('опись DOCX не исполняет поля, не читает внешние сущности и ограничивает объём', function (string $input): void {
    $path = tempnam(sys_get_temp_dir(), 'word');
    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $input);
        $zip->close();
        expect(DocxStructure::read($path))->toBeNull();
    } finally {
        unlink($path);
    }
})->with([
    'oversize' => fn () => str_repeat('0', 1048577),
    'entity' => '<!DOCTYPE x [<!ENTITY a SYSTEM "file:///nonexistent">]><x>&a;</x>',
    'field' => '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:fldSimple><w:t>Ссылка</w:t></w:fldSimple></w:p></w:body></w:document>',
]);
