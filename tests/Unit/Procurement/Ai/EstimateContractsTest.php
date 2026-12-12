<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Analyzers\Estimate\EstimatePassport;
use App\Dto\Procurement\Analyzers\Estimate\PassportResponse;
use App\Dto\Procurement\Analyzers\Estimate\RowsChunkResponse;
use App\Dto\Procurement\Analyzers\Estimate\TotalsResponse;
use App\Enums\Procurement\Estimate\EstimateTarget;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\IncompleteReason;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TotalKind;
use ControLlm\Application\Schema\ContractAttributeReader;

test('гидрирует паспорт сметы из спеки 08 §1.1', function (): void {
    $passport = EstimatePassport::from([
        'type' => 'local_estimate',
        'reference' => 'МДС 81-35.2004',
        'target' => 'construction',
        'address' => 'г. Москва, ул. Ленина, д. 1',
        'generator' => 'Гранд-Смета',
    ]);

    expect($passport->type)->toBe(EstimateType::LocalEstimate)
        ->and($passport->reference)->toBe('МДС 81-35.2004')
        ->and($passport->target)->toBe(EstimateTarget::Construction)
        ->and($passport->address)->toBe('г. Москва, ул. Ленина, д. 1')
        ->and($passport->generator)->toBe('Гранд-Смета');
});

test('гидрирует паспортный блок нормативной базы', function (): void {
    $response = PassportResponse::from([
        'passport' => [
            'reference' => 'проектная документация шифр 17-СМ-0042',
            'regulatory_amendments' => 'Приказ Минстроя России от 18 мая 2022 г. № 378/пр',
            'index_letter' => 'Письмо Минстроя России от 25.11.2024 № 69894-ИФ/09',
        ],
        'regulatory_base' => 'Приказ Минстроя России от 30.12.2021 № 1046/пр',
    ]);

    expect($response->regulatory_base)->toBe('Приказ Минстроя России от 30.12.2021 № 1046/пр')
        ->and($response->passport->reference)->toBe('проектная документация шифр 17-СМ-0042')
        ->and($response->passport->regulatory_amendments)->toBe('Приказ Минстроя России от 18 мая 2022 г. № 378/пр')
        ->and($response->passport->index_letter)->toBe('Письмо Минстроя России от 25.11.2024 № 69894-ИФ/09');
});

test('гидрирует полный ответ extract_passport из спеки 08 §3.1', function (): void {
    $response = PassportResponse::from([
        'estimate_number' => 'ЛСР-01-01',
        'passport' => [
            'type' => 'act',
            'reference' => null,
            'target' => 'renovation',
            'address' => null,
            'generator' => null,
        ],
        'currency' => 'RUB',
        'base_year' => 2001,
        'price_level' => 'текущие цены на 2026 год',
        'rows_expected' => 42,
        'totals' => [
            'footer' => [
                ['label' => 'Итого', 'value' => '150000.00', 'kind' => null, 'children' => [
                    ['label' => 'в т.ч. НДС 20%', 'value' => '25000.00', 'kind' => 'vat', 'children' => []],
                ]],
            ],
        ],
    ]);

    expect($response->estimate_number)->toBe('ЛСР-01-01')
        ->and($response->passport->type)->toBe(EstimateType::Act)
        ->and($response->passport->target)->toBe(EstimateTarget::Renovation)
        ->and($response->rows_expected)->toBe(42)
        ->and($response->totals?->footer)->toHaveCount(1)
        ->and($response->totals?->footer[0]->label)->toBe('Итого')
        ->and($response->totals?->footer[0]->value)->toBe('150000.00')
        ->and($response->totals?->footer[0]->children)->toHaveCount(1)
        ->and($response->totals?->footer[0]->children[0]->kind)->toBe(TotalKind::Vat);
});

test('гидрирует минимальный ответ extract_passport без итогов', function (): void {
    $response = PassportResponse::from([
        'passport' => [],
    ]);

    expect($response->estimate_number)->toBeNull()
        ->and($response->passport->type)->toBeNull()
        ->and($response->currency)->toBe('RUB')
        ->and($response->rows_expected)->toBe(0)
        ->and($response->totals)->toBeNull();
});

test('гидрирует чанк extract_rows с ресурсами, модификаторами и буфером incomplete_items (спека 08 §3.2)', function (): void {
    $response = RowsChunkResponse::from([
        'rows' => [
            [
                'row_index' => 1,
                'row_type' => 'section_header',
                'name' => 'Раздел 1. Земляные работы',
            ],
            [
                'row_index' => 2,
                'row_type' => 'item',
                'section_title' => 'Раздел 1. Земляные работы',
                'code' => 'ФЕР01-01-001-01',
                'name' => 'Разработка грунта',
                'unit' => 'м3',
                'quantity' => '120.500000',
                'unit_price_curr' => '350.00',
                'total_price_curr' => '42175.00',
                'resources' => [
                    [
                        'resource_type' => 'labor',
                        'name' => 'Затраты труда рабочих',
                        'code' => null,
                        'unit' => 'чел.час',
                        'quantity' => '18.400000',
                        'price_curr' => '210.50',
                    ],
                ],
                'attributes' => [
                    'modifiers' => [
                        ['name' => 'К=1.15', 'kind' => 'winter', 'value' => '1.15'],
                    ],
                ],
            ],
            [
                'row_index' => 3,
                'row_type' => 'subtotal',
                'name' => 'Итого по разделу 1',
                'total_price_curr' => '42175.00',
            ],
        ],
        'incomplete_items' => [
            [
                'reason' => 'split_by_page_end',
                'raw_text' => 'ФЕР01-01-002-01 Устройство корыта...',
                'last_known_code' => 'ФЕР01-01-002-01',
                'page_number' => 4,
            ],
        ],
    ]);

    expect($response->rows)->toHaveCount(3)
        ->and($response->rows[0]->row_type)->toBe(RowType::SectionHeader)
        ->and($response->rows[1]->row_type)->toBe(RowType::Item)
        ->and($response->rows[1]->resources[0]->resource_type)->toBe(ResourceType::Labor)
        ->and($response->rows[1]->attributes?->modifiers[0]->value)->toBe('1.15')
        ->and($response->rows[2]->row_type)->toBe(RowType::Subtotal)
        ->and($response->incomplete_items)->toHaveCount(1)
        ->and($response->incomplete_items[0]->reason)->toBe(IncompleteReason::SplitByPageEnd)
        ->and($response->incomplete_items[0]->page_number)->toBe(4);
});

test('гидрирует пустой чанк extract_rows без строк', function (): void {
    $response = RowsChunkResponse::from([]);

    expect($response->rows)->toBe([])
        ->and($response->incomplete_items)->toBe([]);
});

test('RowsChunkResponse::structuralError() ловит дубликат row_index', function (): void {
    $response = RowsChunkResponse::from([
        'rows' => [
            ['row_index' => 1, 'row_type' => 'item', 'name' => 'Позиция 1'],
            ['row_index' => 1, 'row_type' => 'item', 'name' => 'Позиция 1 дубль'],
        ],
    ]);

    expect($response->structuralError())->toContain('Дубликат row_index');
});

test('RowsChunkResponse::structuralError() ловит немонотонный row_index', function (): void {
    $response = RowsChunkResponse::from([
        'rows' => [
            ['row_index' => 5, 'row_type' => 'item', 'name' => 'Позиция 5'],
            ['row_index' => 3, 'row_type' => 'item', 'name' => 'Позиция 3'],
        ],
    ]);

    expect($response->structuralError())->toContain('монотонность');
});

test('RowsChunkResponse::structuralError() возвращает null для валидного построчного диапазона', function (): void {
    $response = RowsChunkResponse::from([
        'rows' => [
            ['row_index' => 1, 'row_type' => 'section_header', 'name' => 'Раздел 1'],
            ['row_index' => 2, 'row_type' => 'item', 'name' => 'Позиция 1'],
            ['row_index' => 3, 'row_type' => 'subtotal', 'name' => 'Итого по разделу'],
        ],
    ]);

    expect($response->structuralError())->toBeNull();
});

test('гидрирует ответ extract_totals (спека 08 §3.3)', function (): void {
    $response = TotalsResponse::from([
        'totals' => [
            'footer' => [
                ['label' => 'Всего по смете', 'value' => '1000000.00', 'kind' => null, 'children' => []],
            ],
        ],
    ]);

    expect($response->totals->footer)->toHaveCount(1)
        ->and($response->totals->footer[0]->label)->toBe('Всего по смете');
});

test('гидрирует ответ discovery-прохода с номерами смет по страницам и неоднозначными страницами', function (): void {
    $response = PageDiscoveryOutput::from([
        'pages' => [
            ['page_index' => 0, 'estimate_ordinal' => 1],
            ['page_index' => 1, 'estimate_ordinal' => 1],
            ['page_index' => 2, 'estimate_ordinal' => 2],
        ],
        'ambiguous_pages' => [2],
    ]);

    expect($response->pages)->toHaveCount(3)
        ->and($response->pages[2]->estimate_ordinal)->toBe(2)
        ->and($response->ambiguous_pages)->toBe([2]);
});

test('карта заголовков сохраняет нулевой индекс, пропущенную единицу и индекс итога', function (): void {
    $columns = ColumnMapperColumns::fromPartial([
        'position_no' => 0, 'code' => 1, 'name' => 2, 'unit' => null, 'quantity' => 4, 'total_price_curr' => 5,
    ]);
    $map = ColumnMapperColumns::from($columns->toArray());
    $descriptions = (new ContractAttributeReader)->descriptions(ColumnMapperColumns::class);
    expect($descriptions['position_no'])->toContain('№ п/п')
        ->and($descriptions['code'])->toContain('Шифр расценки')
        ->and($map->position_no)->toBe(0)
        ->and($map->code)->toBe(1)
        ->and($map->unit)->toBeNull()
        ->and($map->total_price_curr)->toBe(5);
});
