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
