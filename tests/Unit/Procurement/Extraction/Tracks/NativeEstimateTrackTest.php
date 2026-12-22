<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Extraction\Tracks;

use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Tracks\NativeEstimateTrack;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;

test('ГГЭ выбирает цену для каждой ветви и учитывает позиции вне дерева один раз', function (): void {
    $payload = [
        'schema_family' => 'gge_object_estimate',
        'items' => [
            ['kind' => 'chapter', 'name' => 'А', 'node_seq' => 1, 'parent_seq' => null, 'depth' => 0, 'price_cur' => '100'],
            ['kind' => 'cost', 'name' => 'Без цены', 'node_seq' => 2, 'parent_seq' => 1, 'depth' => 1],
            ['kind' => 'chapter', 'name' => 'Б', 'node_seq' => 3, 'parent_seq' => null, 'depth' => 0, 'price_cur' => '80'],
            ['kind' => 'cost', 'name' => 'Работа', 'node_seq' => 4, 'parent_seq' => 3, 'depth' => 1, 'price_cur' => '50.005'],
            ['name' => 'Доставка', 'price_cur' => '4'],
        ],
    ];

    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    $estimate = $track->mapToAttachedResult('gge-xml-parser', json_encode($payload, JSON_THROW_ON_ERROR))['estimates'][0];

    expect($estimate['total_amount'])->toBe('154.01')
        ->and($estimate['passport']['rows_expected'])->toBe(3)
        ->and(array_column($estimate['rows'], 'source_location'))->toBe([
            'gge:chapter:0', 'gge:item:1', 'gge:chapter:2', 'gge:item:3', 'gge:item:4',
        ]);
});

test('ГГЭ сохраняет исходные предложения и точность цены без количества', function (): void {
    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    $json = json_encode([
        'schema_family' => 'gge_market_analysis',
        'items' => [[
            'name' => 'Насос',
            'supplier_name' => ' Завод ',
            'price_cur' => '12.3456784',
            'winner_offer_index' => 0,
            'offers' => [['price' => '12.3456784']],
            'raw_fields' => ['region' => '30'],
        ]],
    ], JSON_THROW_ON_ERROR);
    $row = $track->mapToAttachedResult('gge-xml-parser', $json)['estimates'][0]['rows'][0];

    expect($row['unit_price_curr'])->toBe('12.345678')
        ->and($row['total_price_curr'])->toBeNull()
        ->and($track->extractRowAttributes('gge-xml-parser', $json))->toBe([
            $row['source_location'] => [
                'supplier_name' => 'Завод',
                'winner_offer_index' => 0,
                'prices' => ['price_cur' => '12.345678'],
                'offers' => [['price' => '12.3456784']],
                'raw_fields' => ['region' => '30'],
            ],
        ]);
});

test('АРПС различает одноимённые разделы и сохраняет приоритет итога паспорта', function (): void {
    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    $item = ['name' => 'Труба', 'section_name' => 'Монтаж', 'quantity' => '2', 'direct_cost' => '1.234567', 'labor_workers' => '0.5'];
    $json = json_encode([
        'passport' => ['total_cost' => '6.5', 'period' => '2025'],
        'items' => [['section_index' => 2] + $item, ['section_index' => 3] + $item],
    ], JSON_THROW_ON_ERROR);
    $estimate = $track->mapToAttachedResult('arps-110-parser', $json)['estimates'][0];

    expect($estimate['total_amount'])->toBe('6.50')
        ->and($estimate['passport']['labor_hours_workers'])->toBe('2.000000')
        ->and($estimate['rows'][1]['total_price_curr'])->toBe('2.47')
        ->and(array_column($estimate['rows'], 'source_location'))->toBe([
            'arps:section:2', 'arps:item:0', 'arps:section:3', 'arps:item:1',
        ]);
});

test('GSFX округляет стоимость после суммирования ресурсов и сохраняет путь вложенной главы', function (): void {
    $doc = (new GsfxReader)->parse('DocType=sdtLocal', <<<'XML'
<Document><Chapters><Chapter Caption="Объект"><Chapters><Chapter Caption="Работы">
<Position Caption="Монтаж" Number="1" Units="шт" Quantity="1"><Resources>
<Mat Caption="А" Quantity="1.005001"><PriceCurr Value="2500.123456"/></Mat>
<Mat Caption="Б" Quantity="1.005001"><PriceCurr Value="2499.876544"/></Mat>
</Resources></Position>
</Chapter></Chapters></Chapter></Chapters></Document>
XML);
    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    $estimate = $track->mapToAttachedResult('gsfx-reader', json_encode($doc->toArray(), JSON_THROW_ON_ERROR))['estimates'][0];

    expect($estimate['total_amount'])->toBe('5025.01')
        ->and(array_column($estimate['rows'][2]['resources'], 'price_curr'))->toBe(['2500.123456', '2499.876544'])
        ->and($estimate['rows'][2]['source_location'])->toBe('gsfx:chapter:0.0:pos:0');
});

test('GSFX сохраняет точность объёма, ставок машины и вложенного труда', function (): void {
    $doc = (new GsfxReader)->parse('DocType=sdtLocal', <<<'XML'
<Document><Chapters><Chapter Caption="Работы">
<Position Caption="Демонтаж" Number="1" Units="шт"><Quantity Result="-0,0000001"/><Resources>
<Mch Caption="Кран" Quantity="1,0000001"><PriceBase Value="2,345678"/>
<PriceCurr Value="3,123456"/><Tzm2022 Quantity="0,1234567" Price="7,8521"/></Mch>
<Tzr Caption="А" Quantity="0,0000004"/><Tzr Caption="Б" Quantity="0,0000004"/>
</Resources></Position></Chapter></Chapters></Document>
XML);
    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    $estimate = $track->mapToAttachedResult('gsfx-reader', json_encode($doc->toArray(), JSON_THROW_ON_ERROR))['estimates'][0];
    $row = $estimate['rows'][1];

    expect($estimate['passport']['labor_hours_workers'])->toBe('0.000001')
        ->and($row['quantity'])->toBe('-0.0000001')
        ->and($row['is_deductible'])->toBeTrue()
        ->and($row['total_price_curr'])->toBe('3.12')
        ->and($row['resources'][0]['quantity'])->toBe('1.0000001')
        ->and($row['resources'][0]['price_base'])->toBe('2.345678')
        ->and($row['resources'][0]['price_curr'])->toBe('3.123456')
        ->and($row['resources'][1]['quantity'])->toBe('0.1234567')
        ->and($row['resources'][1]['price_curr'])->toBe('7.8521');
});

test('нативный трек сохраняет причины отказа', function (string $tool, string $json, string $reason): void {
    $track = new NativeEstimateTrack(new AnalysisRepresentation);
    expect(fn () => $track->mapToAttachedResult($tool, $json))
        ->toThrow(function (NativeParseException $failure) use ($reason): void {
            expect($failure->reasonCode)->toBe($reason);
        });
})->with([
    ['gsfx-reader', ' ', 'empty_representation'],
    ['gge-xml-parser', '{', 'invalid_native_json'],
    ['arps-110-parser', '{}', 'empty_native_items'],
    ['other', '{}', 'unsupported_native_tool'],
    ['gge-xml-parser', '{"schema_family":"gge_object_estimate","items":[{"kind":"chapter"}]}', 'legacy_gge_summary_without_hierarchy'],
]);
