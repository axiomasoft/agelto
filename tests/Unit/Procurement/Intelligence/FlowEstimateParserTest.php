<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;
use App\Services\Procurement\Intelligence\Ir\LocalDocumentReview;
use App\Services\Procurement\Intelligence\Ir\Replay\EstimateIrReplayAdapter;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Prepare\Tools\PdfPageGeometry;

test('одинаковые цены соседних таблиц остаются у своих позиций при повторе', function (): void {
    $text = "[page:1]\n№ | Наименование | Ед. изм. | Количество | Цена | Сумма\n1 | Установка | шт | 1 | 1 250,00 | 1 250,00\nИтого | | | | | 1 250,00\n"
        ."[page:2]\n№ | Наименование | Ед. изм. | Количество | Сумма | Цена\n1 | Сборка | шт | 2 | 2 500,00 | 1 250,00";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'rtf');
    $result = (new FlowEstimateParser)->parse($ir);
    expect($result['issues'])->toBe(0)
        ->and(array_column($result['items'], 'name'))->toBe(['Установка', 'Сборка'])
        ->and(array_column($result['items'], 'unit_price_curr'))->toBe(['1250.00', '1250.00'])
        ->and($result['items'][1]['total_price_curr'])->toBe('2500.00')
        ->and($result['items'][1]['raw']['unit_price_curr'])->toBe('1 250,00')
        ->and($result['items'][1]['cells']['unit_price_curr'])->toBe([[1, 1, 5]]);
    $restored = DocumentIrEnvelope::fromDecoded(json_decode($ir->toCanonicalJson(), true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
    $candidate = new IrReplayCandidate(1, 2, null, hash('sha256', $text));
    $adapter = new EstimateIrReplayAdapter;
    $review = (new LocalDocumentReview)->review($ir);
    expect($adapter->supports($restored, $candidate))->toBeTrue()
        ->and($adapter->replay($restored, $candidate, true)->metrics['review'])->toBe($review)
        ->and($review['status'])->toBe('review')
        ->and($review['positions'])->toBe(2)
        ->and($review['digest'])->toBe(hash('sha256', json_encode($result, JSON_THROW_ON_ERROR)));
});

test('порядок листов и перенос восстанавливаются по двусторонним адресам с разрывом нумерации', function (): void {
    $text = "[page:1]\nЛист 2 из 2\n| плитки | | 17,50\n3 | Затирка | м2 | 17,50\n[page:2]\nЛист 1 из 2\n№ | Наименование работ | Ед. изм. | Объём\n1 | Укладка | м2 |";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'pdf');
    $result = (new FlowEstimateParser)->parse($ir);
    expect($result['issues'])->toBe(1)
        ->and(array_column($result['items'], 'name'))->toBe(['Укладка плитки', 'Затирка'])
        ->and($result['items'][0]['cells']['name'])->toBe([[1, 2, 1], [0, 1, 1]])
        ->and($result['items'][0]['cells']['quantity'])->toBe([[0, 1, 3]])
        ->and($result['items'][0]['quantity'])->toBe('17.50');
});

test('строка без шапки требует проверки и не получает неподписанную цену', function (): void {
    $text = "[page:1]\n1.   Укладка плитки   м2   17,50    123,00\n2 | Монтаж | шт | 1 | 23,00\n3 | Всего | шт | 1 | 23,00";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::PdfOcr, $text, 'pdf');
    $result = (new FlowEstimateParser)->parse($ir);
    expect($result['issues'])->toBeGreaterThanOrEqual(2)
        ->and(array_column($result['items'], 'quantity'))->toBe(['17.50', '1'])
        ->and(array_column($result['items'], 'unit_price_curr'))->toBe([]);
    [$i,$j,$offset,$len] = $result['items'][0]['spans']['quantity'];
    expect(substr($ir->parts[$i]['blocks'][$j]['text'], $offset, $len))->toBe('17,50');
});

test('отвергает конкурирующие графы, неполный OCR и обезличенные страницы', function (): void {
    $text = "[page:1]\n№ | Работа | Количество | Количество\n1 | Подготовка | 1 | 2";
    $builder = new DocumentIrBuilder;
    $valid = "[page:1]\n1 | Подготовка | шт | 1";
    foreach ([
        $builder->build(RepresentationKind::Text, $text, 'rtf'),
        $builder->build(RepresentationKind::Text, $valid, 'pdf', meta: ['ocr_quality' => 'ocr_low']),
        $builder->build(RepresentationKind::Text, $valid."\nalice@example.org", 'pdf'),
    ] as $ir) {
        expect((new FlowEstimateParser)->parse($ir))->toBe(['items' => [], 'issues' => 1]);
    }
});

function decodeFlowTestPage(string $text, array $boxes): array
{
    $stream = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, "1\t1\t0\t0\t0\t0\t0\t0\t500\t500\t0\tpage\n");
        foreach ($boxes as [$value, $x, $y]) {
            fwrite($stream, "5\t1\t1\t1\t1\t1\t$x\t$y\t20\t10\t100\t$value\n");
        }
        rewind($stream);

        return PdfPageGeometry::decode(
            $stream, [$text], ['native'], [1 => 0], 0, static function (): void {}
        )[0];
    } finally {
        fclose($stream);
    }
}

test('координаты равных чисел из двух разных строк при чтении TSV по столбцам', function (): void {
    $text = "1 Монтаж шт 17\n2 Замена шт 17";
    $geo = decodeFlowTestPage($text, [
        ['1', 1, 10], ['2', 1, 30],
        ['Монтаж', 40, 11], ['Замена', 40, 30],
        ['шт', 80, 10], ['шт', 80, 29],
        ['17', 120, 10], ['17', 120, 30],
    ]);
    expect($geo['unmapped'])->toBe(0);
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\n".$text, 'pdf', meta: ['page_geometry' => [$geo]]);
    $result = (new FlowEstimateParser)->parse($ir);
    expect($result['items'])->toHaveCount(2);
    foreach ($result['items'] as $index => $item) {
        [$i,$j,$offset,$length] = $item['spans']['quantity'];
        $box = $ir->parts[$i]['geometry']['words'][$index * 4 + 3];
        expect($box)->toBe([$j, $offset, $length, 120, 10 + $index * 20, 140, 20 + $index * 20]);
    }
});

test('повторы строк, наложения и неполные строки TSV не определяют координаты равных чисел', function (): void {
    foreach ([
        ["Монтаж 17\nМонтаж 17", [['Монтаж', 1, 10], ['Монтаж', 1, 30], ['17', 100, 10], ['17', 100, 30]], 4],
        ["Монтаж 17\nЗамена 17", [['Монтаж', 1, 10], ['Замена', 1, 30], ['17', 10, 10], ['17', 10, 30]], 2],
        ["Монтаж 17\nЗамена 17", [['Монтаж', 1, 10], ['Замена', 1, 30], ['17', 100, 30]], 2],
    ] as [$text,$boxes,$expected]) {
        expect(decodeFlowTestPage($text, $boxes)['unmapped'])->toBe($expected);
    }
});

/** @param list<list<list<array{string,int}>>> $pages */
function geometricFlowDocument(array $pages, string $source = 'native', int $angle = 0): DocumentIrEnvelope
{
    $content = '';
    $geometry = [];
    foreach ($pages as $index => $lines) {
        $boxes = [];
        $text = [];
        foreach ($lines as $row => $words) {
            $text[] = implode(' ', array_column($words, 0));
            foreach ($words as [$value, $x]) {
                $boxes[] = [$value, $x, 10 + 18 * $row];
            }
        }
        $body = implode("\n", $text);
        $page = decodeFlowTestPage($body, $boxes);
        $page['page'] = $index + 1;
        $page['source'] = $source;
        $page['rotation'] = $angle;
        $geometry[] = $page;
        $content .= '[page:'.($index + 1)."]\n".$body."\n";
    }

    return (new DocumentIrBuilder)->build(
        $source === 'ocr' ? RepresentationKind::PdfOcr : RepresentationKind::Text,
        rtrim($content),
        'pdf',
        meta: ['page_geometry' => $geometry],
    );
}

test('таблица без разделителей использует адреса слов, поворот, повтор шапки и перенос описания', function (string $source, int $angle): void {
    $heading = [['№', 5], ['Наименование', 70], ['Ед.', 170], ['Кол-во', 250], ['Цена', 320], ['Сумма', 400]];
    $ir = geometricFlowDocument([
        [$heading, [['1.', 4], ['Монтаж', 65], ['шт', 175], ['2', 260], ['1', 312], ['550,00', 336], ['3100,00', 400]], [['панелей', 74]]],
        [$heading, [['2.', 4], ['Покраска', 65], ['м2', 175], ['2', 260], ['3100,00', 320], ['6200,00', 400]]],
    ], $source, $angle);
    $parser = new FlowEstimateParser;
    $result = $parser->parse($ir);
    expect($result['issues'])->toBe(0)
        ->and(array_column($result['items'], 'name'))->toBe(['Монтаж панелей', 'Покраска'])
        ->and(array_column($result['items'], 'unit_price_curr'))->toBe(['1550.00', '3100.00'])
        ->and(array_column($result['items'], 'total_price_curr'))->toBe(['3100.00', '6200.00'])
        ->and($result['items'][1]['geometry_header']['name'][0][0])->toBe(1);
    foreach ($result['items'] as $item) {
        foreach ($item['geometry_spans'] as $field => $spans) {
            $values = [];
            foreach ($spans as [$i, $j, $offset, $length]) {
                $values[] = substr($ir->parts[$i]['blocks'][$j]['text'], $offset, $length);
            }
            expect(implode(' ', $values))->toBe($item['raw'][$field]);
        }
    }
    $restored = DocumentIrEnvelope::fromDecoded(json_decode($ir->toCanonicalJson(), true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
    expect($parser->parse($restored))->toBe($result);
})->with([['native', 0], ['ocr', 90], ['native', 180], ['ocr', 270]]);

test('двухстрочная шапка переходит на следующие листы по напечатанным номерам', function (): void {
    $pages = [];
    for ($i = 1; $i <= 5; $i++) {
        $lines = [[['Лист', 10], [(string) $i, 40], ['из', 70], ['5', 100]]];
        if ($i === 1) {
            $lines[] = [['№', 5], ['Наименование', 75], ['Единица', 180], ['Количество', 290]];
            $lines[] = [['п/п', 5], ['работ', 75], ['измерения', 180]];
        }
        $lines[] = [[(string) $i, 5], ['Замена', 75], ['шт', 180], ['2,50', 290]];
        $pages[] = $lines;
    }
    [$pages[0], $pages[4]] = [$pages[4], $pages[0]];
    $analysis = (new FlowEstimateParser)->parse(geometricFlowDocument($pages));
    expect($analysis['issues'])->toBe(0)
        ->and(array_column($analysis['items'], 'source_position_number'))->toBe(['1', '2', '3', '4', '5'])
        ->and($analysis['items'][4]['geometry_header']['unit'])->toHaveCount(2)
        ->and($analysis['items'][4]['geometry_header']['name'][0][0])->toBe(4)
        ->and($analysis['items'][4]['geometry_spans']['quantity'][0][0])->toBe(0);
});

test('сводная смета без количества распознаёт сумму, соседняя таблица не наследует цену', function (): void {
    $ir = geometricFlowDocument([[
        [['№', 5], ['Наименование', 90], ['Сумма', 270]],
        [['1', 5], ['Фундамент', 90], ['12,30', 270]],
        [['Итого', 5], ['12,30', 270]],
        [['2', 5], ['Прочее', 90], ['12,30', 270]],
    ]]);
    $analysis = (new FlowEstimateParser)->parse($ir);
    expect(array_column($analysis['items'], 'name'))->toBe(['Фундамент'])
        ->and($analysis['items'][0]['total_price_curr'])->toBe('12.30')
        ->and($analysis['items'][0])->not->toHaveKey('quantity');
});

test('не присваивает суммы при конфликте слоёв, дублирующихся графах и пересечении границ', function (): void {
    $header = [['№', 5], ['Наименование', 90], ['Сумма', 270]];
    foreach ([
        [$header, [['1', 5], ['Фундамент', 90], ['10', 270], ['20', 275]]],
        [[...$header, ['Сумма', 340]], [['1', 5], ['Фундамент', 90], ['10', 270], ['20', 340]]],
        [$header, [['1', 5], ['Фундамент', 90], ['10', 180]]],
    ] as $page) {
        expect((new FlowEstimateParser)->parse(geometricFlowDocument([$page]))['items'])->toBe([]);
    }
});

test('округление Poppler на один пункт не объединяет строки с одинаковыми числами в RTF', function (): void {
    $body = "№ Наименование Количество Сумма\n1 Монтаж 2 50\n2 Замена 2 50";
    $page = decodeFlowTestPage($body, [
        ['№', 75, 72.38], ['1', 75, 82.73], ['2', 75, 93.08],
        ['Наименование', 110, 72.38], ['Монтаж', 110, 82.73], ['Замена', 110, 93.08],
        ['Количество', 285, 72.38], ['2', 285, 82.73], ['2', 285, 93.08],
        ['Сумма', 400, 72.38], ['50', 400, 82.73], ['50', 400, 93.08],
    ]);
    expect($page['unmapped'])->toBe(0);
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\n".$body, 'rtf', meta: ['page_geometry' => [$page]]);
    $rows = (new FlowEstimateParser)->parse($ir)['items'];
    expect(array_column($rows, 'name'))->toBe(['Монтаж', 'Замена'])
        ->and(array_column($rows, 'total_price_curr'))->toBe(['50', '50'])
        ->and($rows[0]['geometry_spans']['quantity'][0][1])->toBe(1)
        ->and($rows[1]['geometry_spans']['quantity'][0][1])->toBe(2);
});

test('продолжение по координатам дополняет пропуски, конкурирующее число не заменяет значение', function (): void {
    $ir = geometricFlowDocument([
        [
            [['Лист', 10], ['1', 40], ['из', 70], ['2', 100]],
            [['№', 5], ['Наименование', 75], ['Количество', 250], ['Сумма', 350]],
            [['1', 5], ['Ремонт', 75], ['3', 250]],
        ],
        [
            [['Лист', 10], ['2', 40], ['из', 70], ['2', 100]],
            [['кровли', 75], ['61,25', 350]],
            [['10', 250]],
        ],
    ]);
    $analysis = (new FlowEstimateParser)->parse($ir);
    expect($analysis['issues'])->toBe(1)
        ->and($analysis['items'])->toHaveCount(1)
        ->and($analysis['items'][0]['name'])->toBe('Ремонт кровли')
        ->and($analysis['items'][0]['quantity'])->toBe('3')
        ->and($analysis['items'][0]['total_price_curr'])->toBe('61.25')
        ->and($analysis['items'][0]['geometry_spans']['quantity'][0][0])->toBe(0)
        ->and($analysis['items'][0]['geometry_spans']['total_price_curr'][0][0])->toBe(1);
});

test('явная сводная таблица допускает подписанную сумму без вымышленного объёма', function (): void {
    $body = "№ | Наименование затрат | Общая стоимость, руб.\n1 | Обустройство | 234,50";
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\n".$body, 'rtf');
    $analysis = (new FlowEstimateParser)->parse($ir);
    expect($analysis['items'][0]['total_price_curr'])->toBe('234.50')
        ->and($analysis['items'][0]['cells']['total_price_curr'])->toBe([[0, 1, 2]])
        ->and($analysis['items'][0])->not->toHaveKey('quantity');
});
