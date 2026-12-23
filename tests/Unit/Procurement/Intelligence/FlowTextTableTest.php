<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\FlowEstimateParser;

test('пробелы между подписанными графами сохраняют цены, коды и сводные строки без координат слов', function (string $ext): void {
    // Синтетические таблицы разработки. Разметка задана по исходным строкам до извлечения.
    $text = <<<'TEXT'
[page:1]
Локальная смета
№   Наименование работ     Ед. изм.   Объём     Цена, руб.   Сумма, руб.
1   Разметка коридора      м          12,5      90,00        1 125,00
2   Окраска стен           м2         4         1 200,00     4 800,00
Итого                                                        5 925,00
№ п/п   Обоснование     Вид работ         Общая стоимость, руб.
1       ЛС-3            Бытовка           2 000,05
2       ЛС-4            Инструменты       800
TEXT;
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, $ext);
    $parser = new FlowEstimateParser;
    $result = $parser->parse($ir);
    $items = $result['items'];
    expect($result['issues'])->toBeGreaterThan(0)
        ->and(array_column($items, 'name'))->toBe(['Разметка коридора', 'Окраска стен', 'Бытовка', 'Инструменты'])
        ->and(array_column($items, 'code'))->toBe(['ЛС-3', 'ЛС-4'])
        ->and(array_column($items, 'quantity'))->toBe(['12.5', '4'])
        ->and(array_column($items, 'unit_price_curr'))->toBe(['90.00', '1200.00'])
        ->and(array_column($items, 'total_price_curr'))->toBe(['1125.00', '4800.00', '2000.05', '800']);
    foreach ($items as $item) {
        expect($item['column_source'])->toBe('layout');
        foreach ($item['raw'] as $field => $value) {
            [$i, $j, $offset, $length] = $item['geometry_spans'][$field][0];
            [$hi, $hj, $start, $len] = $item['geometry_header'][$field][0];
            $label = substr($ir->parts[$hi]['blocks'][$hj]['text'], $start, $len);
            expect(substr($ir->parts[$i]['blocks'][$j]['text'], $offset, $length))->toBe($value)
                ->and(FlowEstimateParser::field($label))->toBe($field);
        }
    }
    $restored = DocumentIrEnvelope::fromDecoded(json_decode($ir->toCanonicalJson(), true, flags: JSON_THROW_ON_ERROR),
        $ir->structuralFingerprint, $ir->piiState, $ir->redactorVersion, $ir->kindFlags, $ir->ocrQuality, $ir->builderVersion, $ir->sourceExt);
    expect($parser->parse($restored))->toBe($result);
})->with(['pdf', 'rtf']);

test('текстовая таблица не заимствует отсутствующую цену, чужую графу или строку соседней страницы', function (): void {
    $text = <<<'TEXT'
[page:1]
№  Наименование  Сумма  Сумма
1  Плита         12     23
№  Наименование  Цена  Сумма
2  Брус                23
№  Наименование  Цена  Сумма
3  Труба         12    23
[page:2]
4  Трап          12    23
№  Работа  Сумма
1  Монтаж  800
[page:3]
Продолжение сметы
2  Сборка  420
[page:4]
Продолжение сметы
9  Лишняя  90
TEXT;
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, $text, 'pdf');
    $rows = (new FlowEstimateParser)->parse($ir)['items'];
    expect(array_column($rows, 'name'))->toBe(['Труба', 'Монтаж', 'Сборка'])
        ->and($rows[2]['geometry_header']['total_price_curr'][0][0])->toBe(1)
        ->and($rows[2]['geometry_spans']['total_price_curr'][0][0])->toBe(2)
        ->and($rows[2]['total_price_curr'])->toBe('420');
});
