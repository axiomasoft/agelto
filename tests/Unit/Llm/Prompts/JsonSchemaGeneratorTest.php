<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Analyzers\Estimate\PassportResponse;
use App\Dto\Procurement\Analyzers\Estimate\RowsChunkResponse;
use App\Dto\Procurement\Analyzers\Estimate\TotalsResponse;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Attributes\Description;
use Spatie\LaravelData\Data;

final class JsonSchemaGeneratorFixtureNested extends Data
{
    public function __construct(
        #[Description('вложенное строковое поле фикстуры.')]
        public string $label,
    ) {}
}

final class JsonSchemaGeneratorFixtureRoot extends Data
{
    /**
     * @param  JsonSchemaGeneratorFixtureNested[]  $items
     */
    public function __construct(
        #[Description('обязательное булево поле корня.')]
        public bool $flag,
        #[Description('вложенный объект корня.')]
        public JsonSchemaGeneratorFixtureNested $nested,
        #[Description('массив вложенных объектов.')]
        public array $items,
        #[Description('nullable-ссылка на вложенный объект.')]
        public ?JsonSchemaGeneratorFixtureNested $optionalNested = null,
        public ?string $bare = null,
    ) {}
}

final class JsonSchemaGeneratorFixtureNoAttributes extends Data
{
    public function __construct(
        public string $zeta,
        public string $alpha,
    ) {}
}

test('description доезжает до корня, вложенного объекта, элемента массива и nullable-свойства', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(JsonSchemaGeneratorFixtureRoot::class);

    expect($schema['properties']['flag'])->toBe(['description' => 'обязательное булево поле корня.', 'type' => 'boolean'])
        ->and($schema['properties']['nested'])->toBe(['description' => 'вложенный объект корня.', '$ref' => '#/$defs/JsonSchemaGeneratorFixtureNested'])
        ->and($schema['$defs']['JsonSchemaGeneratorFixtureNested']['properties']['label'])->toBe(['description' => 'вложенное строковое поле фикстуры.', 'type' => 'string'])
        ->and($schema['properties']['items'])->toBe(['description' => 'массив вложенных объектов.', 'type' => 'array', 'items' => ['$ref' => '#/$defs/JsonSchemaGeneratorFixtureNested']])
        ->and($schema['properties']['optionalNested'])->toBe([
            'description' => 'nullable-ссылка на вложенный объект.',
            'anyOf' => [['$ref' => '#/$defs/JsonSchemaGeneratorFixtureNested'], ['type' => 'null']],
        ])
        ->and($schema['properties']['bare'])->toBe(['type' => ['string', 'null']]);
});

test('порядок свойств и required — порядок конструктора, не алфавит', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(JsonSchemaGeneratorFixtureRoot::class);

    // Алфавитный порядок дал бы bare, flag, items, nested, optionalNested — фикстура намеренно
    // расходится с ним (bare — последний параметр конструктора, но первый по алфавиту).
    expect(array_keys($schema['properties']))->toBe(['flag', 'nested', 'items', 'optionalNested', 'bare'])
        ->and($schema['required'])->toBe(['flag', 'nested', 'items'])
        ->and($schema)->not->toHaveKey('propertyOrdering');
});

test('контракт без атрибутов даёт схему без ключей description, с точностью до порядка свойств', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(JsonSchemaGeneratorFixtureNoAttributes::class);

    expect($schema)->toBe([
        'type' => 'object',
        'properties' => [
            'zeta' => ['type' => 'string'],
            'alpha' => ['type' => 'string'],
        ],
        'required' => ['zeta', 'alpha'],
        'additionalProperties' => false,
    ]);
});

test('схема ScreeningResult валидна и содержит обязательные ключи', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(ScreeningResult::class);
    $json = json_encode($schema, JSON_THROW_ON_ERROR);
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($decoded)->toBe($schema)
        ->and($schema['type'])->toBe('object')
        ->and($schema['properties'])->toHaveKeys(['document_type', 'confidence', 'summary', 'estimate_cardinality', 'tags', 'complexity_tier', 'complexity_signals', 'estimate_subtype', 'classification_note'])
        ->and(array_keys($schema['properties']))->toBe(['document_type', 'confidence', 'summary', 'estimate_cardinality', 'tags', 'complexity_tier', 'complexity_signals', 'estimate_subtype', 'classification_note'])
        ->and($schema['required'])->toBe(['document_type', 'confidence', 'summary', 'estimate_cardinality', 'tags', 'complexity_tier', 'complexity_signals'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['document_type'])->toBe([
            'description' => 'тип документа — estimate/tech_spec/contract_draft/protocol/unknown.',
            'type' => 'string',
            'enum' => ['estimate', 'tech_spec', 'contract_draft', 'protocol', 'unknown'],
        ])
        ->and($schema['properties']['confidence']['type'])->toBe('number')
        ->and($schema['properties']['summary']['type'])->toBe('string')
        ->and($schema['properties']['estimate_cardinality']['enum'])->toBe(['none', 'single', 'multiple', 'unknown'])
        ->and($schema['properties']['tags']['type'])->toBe('array')
        ->and($schema['properties']['complexity_tier'])->toBe([
            'description' => 'уровень сложности документа: строго low, medium или high.',
            'type' => 'string',
            'enum' => ['low', 'medium', 'high'],
        ])
        ->and($schema['properties']['complexity_signals'])->toBe([
            'description' => '6 сигналов сложности документа (has_two_level_pricing, has_multi_row_headers, has_multiple_estimates, ocr_degraded, requires_raw_pdf_vision, estimated_positions_bucket).',
            '$ref' => '#/$defs/App_Dto_Procurement_Ai_Screening_ScreeningComplexitySignals',
        ])
        ->and($schema['properties']['classification_note']['type'])->toBe(['string', 'null']);
});

test('схема RowsChunkResponse раскладывает вложенные Data-классы в $defs со ссылками $ref', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(RowsChunkResponse::class);
    $rowDef = 'App_Dto_Procurement_Analyzers_Estimate_EstimateRow';
    $resourceDef = 'App_Dto_Procurement_Analyzers_Estimate_RowResource';
    $modifierDef = 'App_Dto_Procurement_Analyzers_Estimate_RowModifier';
    $incompleteDef = 'App_Dto_Procurement_Analyzers_Estimate_IncompleteRow';

    expect($schema['properties']['rows']['type'])->toBe('array')
        ->and($schema['properties']['rows']['items'])->toBe(['$ref' => '#/$defs/'.$rowDef])
        ->and($schema['properties']['incomplete_items']['items'])->toBe(['$ref' => '#/$defs/'.$incompleteDef])
        ->and($schema['$defs'])->toHaveKeys([$rowDef, $resourceDef, $modifierDef, $incompleteDef])
        ->and($schema['$defs'][$rowDef]['properties']['row_type'])->toBe([
            'description' => 'section_header/subsection_header/item/subtotal/summary_row.',
            'type' => 'string',
            'enum' => ['section_header', 'subsection_header', 'item', 'subtotal', 'summary_row'],
        ])
        ->and($schema['$defs'][$rowDef]['properties']['resources']['items'])->toBe(['$ref' => '#/$defs/'.$resourceDef]);
});

test('схема RowsChunkResponse несёт EstimateRow.quality как необязательное поле с description и RowQuality в $defs', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(RowsChunkResponse::class);
    $rowDef = 'App_Dto_Procurement_Analyzers_Estimate_EstimateRow';
    $qualityDef = 'App_Dto_Procurement_Analyzers_Estimate_RowQuality';

    expect($schema['$defs'][$rowDef]['required'])->not->toContain('quality')
        ->and($schema['$defs'][$rowDef]['properties']['quality'])->toBe([
            'description' => 'носитель неопределённости строки — причина, по которой перечисленные в нём поля этой строки нельзя считать надёжными; отсутствует/null на строке, прочитанной полностью.',
            'anyOf' => [['$ref' => '#/$defs/'.$qualityDef], ['type' => 'null']],
        ])
        ->and($schema['$defs'][$qualityDef]['properties']['reason']['enum'])->toBe(['unreadable'])
        ->and($schema['$defs'][$qualityDef]['required'])->toBe(['reason', 'fields']);
});

test('схема PassportResponse несёт regulatory_base и вложенные regulatory_amendments/index_letter EstimatePassport', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(PassportResponse::class);

    expect($schema['properties'])->toHaveKey('regulatory_base')
        ->and($schema['$defs']['App_Dto_Procurement_Analyzers_Estimate_EstimatePassport']['properties'])->toHaveKeys([
            'regulatory_amendments',
            'index_letter',
            'form_variant',
            'tax_regime',
            'vat_rate',
            'input_vat_compensation_amount',
            'frsn_date',
            'estimate_guid',
            'unit_scale_rub',
        ])
        ->and($schema['$defs']['App_Dto_Procurement_Analyzers_Estimate_EstimatePassport']['properties']['tax_regime'])->toHaveKey('anyOf');
});

test('рекурсивный TotalLine.children резолвится через $ref без бесконечной рекурсии', function (): void {
    $generator = new JsonSchemaGenerator;

    $schema = $generator->generate(TotalsResponse::class);
    $totalsBlockDef = 'App_Dto_Procurement_Analyzers_Estimate_EstimateTotalsBlock';
    $totalLineDef = 'App_Dto_Procurement_Analyzers_Estimate_TotalLine';

    expect($schema['$defs'])->toHaveKeys([$totalsBlockDef, $totalLineDef])
        ->and($schema['$defs'][$totalLineDef]['properties']['children']['items'])->toBe(['$ref' => '#/$defs/'.$totalLineDef])
        ->and($schema['$defs'][$totalLineDef]['required'])->toBe(['label']);

    // Сериализация не должна зацикливаться — само выполнение теста является гарантией.
    json_encode($schema, JSON_THROW_ON_ERROR);
});

test('генерация детерминирована между запусками', function (): void {
    $generator = new JsonSchemaGenerator;

    expect($generator->generate(RowsChunkResponse::class))->toBe($generator->generate(RowsChunkResponse::class));
});

test('схемы Response-классов всех шагов извлечения и скрининга совпадают с golden-фикстурой', function (): void {
    $generator = new JsonSchemaGenerator;

    $classes = [
        'PageDiscoveryOutput' => PageDiscoveryOutput::class,
        'PassportResponse' => PassportResponse::class,
        'RowsChunkResponse' => RowsChunkResponse::class,
        'ScreeningResult' => ScreeningResult::class,
        'TotalsResponse' => TotalsResponse::class,
    ];

    $actual = [];

    foreach ($classes as $shortName => $class) {
        $actual[$shortName] = $generator->generate($class);
    }

    $golden = json_decode(
        (string) file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/Llm/step-json-schemas.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    // Схема — контракт structured output провайдера: её молчаливое изменение ломает разбор
    // ответа, а не тест (Implementation Rule 2). Фикстура пересобрана в (эмиссия
    // description + порядок конструктора) — байты снова снимаются здесь до следующего шага.
    expect($actual)->toBe($golden);
});
