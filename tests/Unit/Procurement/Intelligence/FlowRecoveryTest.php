<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\PreparedIrBytes;
use App\Services\Procurement\Prepare\DocxStructure;

/** Геометрия задана отдельно от разметки полей. */
function flowRecoverySnapshot(array $pages, string $ext, ?array $shape = null): DocumentIrEnvelope
{
    $geometry = [];
    $content = '';
    foreach ($pages as $i => [$angle, $lines]) {
        $words = [];
        $body = '';
        foreach ($lines as $j => $cells) {
            if ($body !== '') {
                $body .= "\n";
            }
            $y = 20 + 12 * $j;
            foreach ($cells as $k => [$text, $x, $width]) {
                if ($k !== 0) {
                    $body .= '   ';
                }
                $words[] = [strlen($body), strlen($text), $x, $y, $x + $width, $y + 10];
                $body .= $text;
            }
        }
        $geometry[] = ['page' => $i + 1, 'rotation' => $angle, 'source' => 'native', 'width' => 500, 'height' => 650, 'words' => $words, 'unmapped' => 0];
        $content .= '[page:'.($i + 1)."]\n".$body."\n";
    }

    return (new DocumentIrBuilder)->build(RepresentationKind::Text, $content, $ext, meta: ['page_geometry' => $geometry, 'docx_structure' => $shape]);
}

function restoreFlowSnapshot(DocumentIrEnvelope $ir): DocumentIrEnvelope
{
    return DocumentIrEnvelope::fromDecoded(json_decode($ir->toCanonicalJson(), true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
}

test('короткая подпись не обрезает описание, повёрнутая страница наследует только доказанную шапку', function (): void {
    $first = [0, [
        [['№', 5, 10], ['Работа', 50, 40], ['Ед.', 220, 18], ['Объем', 280, 40], ['Цена', 350, 30], ['Сумма', 424, 40]],
        [['8', 5, 8], ['Грунтование', 50, 80], ['потолка', 133, 59], ['м2', 220, 12], ['5', 280, 10], ['7', 350, 10], ['35', 424, 18]],
    ]];
    $second = [90, [
        [['Продолжение', 5, 60], ['таблицы', 72, 38]],
        [['9', 5, 8], ['Покрытие', 50, 62], ['м2', 220, 12], ['5', 280, 10], ['7', 350, 10], ['35', 424, 18]],
        [['Итого', 5, 42], ['70', 424, 18]],
    ]];
    $parser = new FlowEstimateParser;
    $ir = flowRecoverySnapshot([$first, $second], 'pdf');
    $result = $parser->parse($ir);
    expect($result['issues'])->toBe(0)
        ->and(array_column($result['items'], 'name'))->toBe(['Грунтование потолка', 'Покрытие'])
        ->and(array_column($result['items'], 'total_price_curr'))->toBe(['35', '35'])
        ->and($result['items'][1]['geometry_header']['name'][0])->toBe([0, 0, 6, 12])
        ->and($result['items'][1]['geometry_spans']['total_price_curr'][0][0])->toBe(1)
        ->and($parser->parse(restoreFlowSnapshot($ir)))->toBe($result);

    foreach (['number', 'caption'] as $reason) {
        $bad = $second;
        if ($reason === 'number') {
            $bad[1][1][0][0] = '11';
        } else {
            $bad[1][0][0][0] = 'Форма';
        }
        $items = $parser->parse(flowRecoverySnapshot([$first, $bad], 'pdf'))['items'];
        expect(array_column($items, 'total_price_curr'))->toBe(['35']);
    }
});

test('блок с отрицательным примером сохраняется без записи работы из него', function (): void {
    $text = <<<'TEXT'
[page:1]
Неверный образец заполнения
№ | Работа | Количество | Цена | Сумма
1 | Проверка | 2 | 8 | 16
Итого | | | | 16
Смета
№ | Работа | Количество | Цена | Сумма
1 | Замена | 2 | 8 | 16
TEXT;
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'rtf');
    $result = (new FlowEstimateParser)->parse(restoreFlowSnapshot($ir));
    expect(array_column($result['items'], 'name'))->toBe(['Замена'])
        ->and($result['items'][0]['cells']['total_price_curr'])->toBe([[0, 6, 4]])
        ->and($result['issues'])->toBeGreaterThan(0)
        ->and(PreparedIrBytes::restore($ir, hash('sha256', $text)))->toBe($text);
});

test('нативные ячейки Word сохраняют порядок, цену и ноль при переносе слова в заголовке', function (): void {
    $expected = [
        ['№', 'Работа', 'Количество', 'Цена', 'Сумма'],
        ['1', 'Замер', '0', '14,50', '0,00'],
    ];
    $table = '';
    foreach ($expected as $row) {
        $table .= '<w:tr>';
        foreach ($row as $value) {
            $table .= '<w:tc><w:p><w:r><w:t>'.$value.'</w:t></w:r></w:p></w:tc>';
        }
        $table .= '</w:tr>';
    }
    $path = tempnam(sys_get_temp_dir(), 'native-word-');
    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:tbl>'.$table.'</w:tbl></w:body></w:document>');
        $zip->close();
        $shape = DocxStructure::read($path);
    } finally {
        unlink($path);
    }
    $page = [0, [
        [['№', 10, 8], ['Работа', 55, 50], ['Коли', 225, 30], ['Цена', 330, 40], ['Сумма', 400, 40]],
        [['чество', 225, 45]],
        [['1', 10, 8], ['Замер', 55, 42], ['0', 225, 8], ['14,50', 330, 40], ['0,00', 400, 34]],
    ]];
    $ir = flowRecoverySnapshot([$page], 'docx', $shape);
    $restored = restoreFlowSnapshot($ir);
    $parser = new FlowEstimateParser;
    $result = $parser->parse($restored);
    expect(array_map('array_values', iterator_to_array($restored->sourceRows(0), false)))->toBe($expected)
        ->and($result['issues'])->toBe(0)
        ->and($result['items'])->toHaveCount(1)
        ->and($result['items'][0]['quantity'])->toBe('0')
        ->and($result['items'][0]['unit_price_curr'])->toBe('14.50')
        ->and($result['items'][0]['total_price_curr'])->toBe('0.00')
        ->and($result['items'][0]['word_cells']['unit_price_curr'])->toBe([[0, 1, 3]])
        ->and($parser->parse($ir))->toBe($result);

    $page[1][2][3][0] = '15,50';
    $changed = flowRecoverySnapshot([$page], 'docx', $shape);
    expect($changed->meta['gaps'])->toContain('docx_structure_unverified')
        ->and($changed->parts[0])->not->toHaveKey('word_rows_v2');
    $corrupt = $restored->parts[0];
    $corrupt['word_map'][1] = [0];
    expect(fn () => iterator_to_array(DocxStructure::rows($corrupt)))->toThrow(UnexpectedValueException::class);
    $corrupt = $restored->parts[0];
    $corrupt['word_rows_v2'][1][2][2] = 0;
    expect(fn () => iterator_to_array(DocxStructure::rows($corrupt)))->toThrow(UnexpectedValueException::class);
});
