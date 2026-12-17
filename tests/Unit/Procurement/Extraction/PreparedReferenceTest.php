<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;
use App\Services\Procurement\Extraction\Provider\PreparedReference;

test('PreparedReference::compactStructuredXmlReference сжимает GSFX, GGE и fallback JSON без потери данных', function (): void {
    $gsfx = json_encode([
        'passport' => ['doc_type' => 'sdtSmeta', 'loc_num' => '02-01-01', 'total' => '12345.67', 'object_name' => null],
        'chapters' => [[
            'caption' => 'Раздел 1. Лестницы',
            'positions' => [[
                'number' => '1',
                'code' => 'ГЭСНр61-01-001-09',
                'name' => 'Штукатурка стен',
                'unit' => '100 м2',
                'quantity' => '0,35',
                'price_base' => null,
                'price_curr' => '12345.67',
                'work_type_id' => '10076',
                'index_code' => '_',
                'resources' => [[
                    'resource_type' => 'Mat',
                    'code' => '01.7.03.01-0001',
                    'name' => 'Вода',
                    'unit' => 'м3',
                    'quantity' => '0,5',
                    'price_base' => null,
                    'price_curr' => '28,57',
                ]],
            ]],
            'chapters' => [],
        ]],
        'work_type_groups' => [[
            'caption' => 'Ремонт',
            'work_types' => [
                ['id' => '10076', 'caption' => 'Штукатурные работы', 'nacl_curr' => '89', 'plan_curr' => '44'],
                ['id' => '99999', 'caption' => 'Неиспользуемый вид работ', 'nacl_curr' => '50', 'plan_curr' => '30'],
            ],
        ]],
        'unmapped' => ['NoiseTag' => 400],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $gsfxDigest = PreparedReference::compactStructuredXmlReference($gsfx);
    expect($gsfxDigest)->toContain('# STRUCTURED_XML_DIGEST format=gsfx')
        ->and($gsfxDigest)->toContain('total=12345.67')
        ->and($gsfxDigest)->toContain('10076')
        ->and($gsfxDigest)->not->toContain('Неиспользуемый вид работ')
        ->and($gsfxDigest)->not->toContain('NoiseTag')
        ->and($gsfxDigest)->toContain('ГЭСНр61-01-001-09')
        ->and($gsfxDigest)->toContain('Вода')
        ->and(strlen($gsfxDigest))->toBeLessThan(strlen($gsfx));

    $gge = json_encode([
        'schema_family' => 'gge_rim',
        'schema_version' => '1_01',
        'guid' => null,
        'sections' => [[
            'num' => null,
            'name' => 'Жилые комнаты',
            'section_price' => ['other' => '0', 'total' => '16849185.81'],
        ]],
        'items' => [[
            'kind' => 'item',
            'section_index' => 0,
            'section_num' => null,
            'section_name' => 'Жилые комнаты',
            'num' => '1',
            'prefix' => 'ГЭСНр',
            'code' => '57-01-002-01',
            'name' => 'Разборка покрытий полов',
            'unit' => '100 м2',
            'quantity' => '12.393',
            'quantity_formula' => '(4,25*2,7)/100',
            'quantity_total' => '12.393',
            'price_cur' => null,
            'price_base' => null,
            'overheads_price_cur' => '33935.5',
            'profits_price_cur' => '18683.59',
            'is_deductible' => false,
            'resources' => [[
                'resource_type' => 'material',
                'num' => null,
                'code' => '999-9900',
                'name' => 'Строительный мусор',
                'unit' => 'т',
                'price_cur' => '0',
                'price_per_unit_cur' => '0',
            ]],
        ]],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

    $ggeDigest = PreparedReference::compactStructuredXmlReference($gge);
    expect($ggeDigest)->toContain('# STRUCTURED_XML_DIGEST format=gge_rim schema_version=1_01')
        ->and($ggeDigest)->toContain('total=16849185.81')
        ->and($ggeDigest)->toContain('ГЭСНр 57-01-002-01')
        ->and($ggeDigest)->toContain('33935.5')
        ->and($ggeDigest)->toContain('Строительный мусор')
        ->and(strlen($ggeDigest))->toBeLessThan(strlen($gge));

    $genericJson = json_encode(['a' => '1', 'empty' => null, 'arr' => [], 'unmapped' => ['x' => 1]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    expect(PreparedReference::compactStructuredXmlReference($genericJson))->toBe('{"a":"1"}')
        ->and(PreparedReference::compactStructuredXmlReference("  обычный текст  \n"))->toBe('обычный текст');
});

test('ReferenceBundle::sliceOcrTextByPageRange вырезает диапазон страниц по [page:N], --- Page N ---, \\f и безопасно откатывается без маркеров', function (): void {
    // 1. Канонические маркеры [page:N]
    $anchored = "[page:1]\nТитул\n[page:2]\nПозиция 1\n[page:3]\nПозиция 2\n[page:4]\nПодписи\n";
    $sliced = ReferenceBundle::sliceOcrTextByPageRange($anchored, 2, 3);
    expect($sliced)->toContain('[page:2]')
        ->and($sliced)->toContain('Позиция 1')
        ->and($sliced)->toContain('[page:3]')
        ->and($sliced)->toContain('Позиция 2')
        ->and($sliced)->not->toContain('Титул')
        ->and($sliced)->not->toContain('Подписи');

    // 2. Альтернативные маркеры === Страница N === / --- Page N ---
    $alt = "=== Страница 1 ===\nШапка\n=== Страница 2 ===\nРаздел 1\n=== Страница 3 ===\nИтог\n";
    $altSliced = ReferenceBundle::sliceOcrTextByPageRange($alt, 2, 2);
    expect($altSliced)->toContain('Раздел 1')
        ->and($altSliced)->not->toContain('Шапка')
        ->and($altSliced)->not->toContain('Итог');

    // 3. Form-feed \f
    $ff = "Стр 1\fСтр 2\fСтр 3\fСтр 4";
    expect(ReferenceBundle::sliceOcrTextByPageRange($ff, 2, 3))->toBe("Стр 2\fСтр 3");

    // 4. Fallback на весь текст, если маркеров нет или диапазон вне файла
    $plain = "Обычный текст без маркеров страниц\nСтрока 2";
    expect(ReferenceBundle::sliceOcrTextByPageRange($plain, 1, 2))->toBe($plain)
        ->and(ReferenceBundle::sliceOcrTextByPageRange($anchored, 10, 20))->toBe($anchored);
});
