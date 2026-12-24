<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\RepresentationKind;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Regions\CurrentPriceEstimate;
use App\Services\Procurement\Intelligence\Regions\RegionEstimates;
use App\Services\Procurement\Intelligence\Regions\RegionPlanner;
use App\Services\Procurement\Intelligence\Regions\RegionRequirements;

test('текущие цены проверяются по работе, позиции, разделу и оплате с разными адресами', function (): void {
    $data = [
        2 => [1 => '№ позиции', 2 => 'Обоснование', 3 => 'Наименование работ и затрат', 4 => 'Ед. изм.', 5 => 'Количество', 8 => 'Сметная стоимость, руб.'],
        3 => [7 => 'Всего с учётом коэффициента', 10 => 'На единицу в текущих ценах', 12 => 'Всего в текущих ценах'],
        4 => array_combine(range(1, 12), range(1, 12)),
        9 => [1 => 'Раздел 3. Монтаж'],
        10 => [1 => 1, 2 => 'АБ-12', 3 => 'Сборка', 4 => 'м', 7 => '2,5', 10 => '7', 12 => '17,50'],
        11 => [3 => 'Всего по позиции', 10 => '7', 12 => '17,50'],
        14 => [3 => 'Итого по разделу', 12 => '17,50'],
        17 => [3 => 'Всего к оплате', 12 => '17,50', 22 => 'Всего к оплате'],
        18 => [3 => 'Таблица сверки', 12 => '17,50'],
    ];
    $build = static function (array $rows) {
        $text = "[sheet:Лист]\n";
        foreach ($rows as $n => $cells) {
            $text .= "[sheet:1:row:$n]\n$n\t".implode("\t", array_replace(array_fill(1, 22, ''), $cells))."\n";
        }

        return (new DocumentIrBuilder)->build(RepresentationKind::TextGrid, $text, 'xlsx');
    };
    $ir = $build($data);
    $plan = (new RegionPlanner)->plan($ir);
    expect(array_column($plan, 'analyzer'))->toBe(['estimate', 'unknown'])
        ->and($plan[0]['addresses'])->toBe(['sheet:1!A2:L4', 'sheet:1!A9:L17'])
        ->and($plan[0]['text'])->not->toContain('сверки');
    $table = CurrentPriceEstimate::read($ir, 0)['table'];
    expect($table['total_address'])->toBe('sheet:1!L17')
        ->and($table['rows'])->toHaveCount(1)
        ->and($table['rows'][0]['amount'])->toBe('17.50')
        ->and($table['rows'][0]['address'])->toBe('sheet:1!A10:L10')
        ->and((new RegionEstimates)->parse($ir))->toBe([]); // Нет описи книги.
    foreach ([10, 11, 14, 17] as $n) {
        $bad = $data;
        $bad[$n][12] = '17,51';
        expect(CurrentPriceEstimate::read($build($bad), 0))->toBeNull();
    }
});

test('условия с исключением не теряют границы, неизвестная строка остаётся с адресом', function (): void {
    $ir = (new DocumentIrBuilder)->build(RepresentationKind::Text, "[page:1]\nТехническое задание\nШирина от 1,5 до 4 м, кроме 3 м.\nТолщина от 4 до 2 мм.\nПоставка 11 шт креплений.\nПример ошибки: неверный тип.\nДоговор\nПоставка 12 шт креплений.", 'txt');
    $result = RegionRequirements::inspect($ir);
    expect($result)->toHaveCount(1)
        ->and($result[0]['unresolved'])->toBe(['page:1/block:3'])
        ->and($result[0]['rows'])->toBe([
            ['address' => 'page:1/block:2', 'name' => 'Ширина', 'unit' => 'м', 'min' => '1.5', 'max' => '4', 'except' => ['3']],
            ['address' => 'page:1/block:4', 'name' => 'креплений', 'quantity' => '11', 'unit' => 'шт'],
            ['address' => 'page:1/block:5', 'name' => 'неверный тип', 'kind' => 'negative_example'],
        ]);
});
