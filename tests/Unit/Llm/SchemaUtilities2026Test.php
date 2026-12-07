<?php

declare(strict_types=1);

use App\Dto\Llm\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\DiscoveredPage;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow as ProductionEstimateRow;
use App\Services\Llm\Schema\CanonicalJson;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use App\Services\Llm\Schema\DataTypeGraph;
use App\Services\Llm\Schema\JsonSchemaGenerator;
use Spatie\LaravelData\Data;

enum SchemaUtilitiesIntBackedFixture: int
{
    case One = 1;
    case Thousand = 1000;
}

enum SchemaUtilitiesStringBackedFixture: string
{
    case Alpha = 'alpha';
    case Beta = 'beta';
}

final class SchemaUtilitiesCollectionsFixture extends Data
{
    /**
     * @param  array<int, ProductionEstimateRow>  $mappedRows
     * @param  ?list<DiscoveredPage>  $maybePages
     * @param  non-empty-list<FlatTotalNode>  $nonEmptyTotals
     */
    public function __construct(
        public array $mappedRows,
        public ?array $maybePages,
        public array $nonEmptyTotals,
        public ?SchemaUtilitiesStringBackedFixture $nullableEnum = null,
        public SchemaUtilitiesIntBackedFixture $intEnum = SchemaUtilitiesIntBackedFixture::One,
    ) {}
}

test('JsonSchemaGenerator исправляет nullable enum, nullable array, int-backed enum и строит FQCN-ключи $defs без коллизий', function (): void {
    $schema = (new JsonSchemaGenerator)->generate(SchemaUtilitiesCollectionsFixture::class);

    expect($schema['properties']['nullableEnum'])->toBe([
        'anyOf' => [
            ['type' => 'string', 'enum' => ['alpha', 'beta']],
            ['type' => 'null'],
        ],
    ])->and($schema['properties']['intEnum'])->toBe([
        'type' => 'integer',
        'enum' => [1, 1000],
    ])->and($schema['properties']['maybePages'])->toBe([
        'type' => ['array', 'null'],
        'items' => ['$ref' => '#/$defs/App_Dto_Procurement_Ai_Output_DiscoveredPage'],
    ])->and($schema['$defs'])->toHaveKeys([
        'App_Dto_Procurement_Ai_Output_DiscoveredPage',
        'App_Dto_Procurement_Ai_Output_FlatTotalNode',
        'App_Dto_Procurement_Analyzers_Estimate_EstimateRow',
    ]);

    // Валидность итоговой схемы подтверждается CanonicalSchemaValidator.
    (new CanonicalSchemaValidator)->assertSchema(new CanonicalSchema($schema));
});

test('DataTypeGraph резолвит use-импорты, array<int, T>, ?list<T> и non-empty-list<T>', function (): void {
    $graph = new DataTypeGraph;
    $nested = $graph->nestedTypes(SchemaUtilitiesCollectionsFixture::class);

    expect($nested)->toContain(ProductionEstimateRow::class)
        ->and($nested)->toContain(DiscoveredPage::class)
        ->and($nested)->toContain(FlatTotalNode::class)
        ->and($nested)->toContain(SchemaUtilitiesStringBackedFixture::class)
        ->and($nested)->toContain(SchemaUtilitiesIntBackedFixture::class);
});

test('все live wrapper DTO в Ai/Output имеют #[Description] на каждом свойстве', function (string $dtoClass): void {
    $schema = (new JsonSchemaGenerator)->generate($dtoClass);
    foreach ($schema['properties'] as $propSchema) {
        expect($propSchema)->toHaveKey('description')
            ->and($propSchema['description'])->toBeString()->not->toBe('');
    }
})->with([
    ExtractionOutput::class,
    PageDiscoveryOutput::class,
    PageExtractionOutput::class,
    AnchoredEstimateRow::class,
    DiscoveredPage::class,
    FlatTotalNode::class,
]);

test('CanonicalJson::decodeObject принимает строковые числовые ключи и сохраняет пустые объекты {}', function (): void {
    $numericKeys = CanonicalJson::decodeObject('{"0":"a","10":"b"}');
    expect($numericKeys)->toBe([0 => 'a', 10 => 'b']);

    $withEmptyObject = CanonicalJson::decodeObject('{"empty":{},"list":[],"nested":{"k":"v"}}');
    expect($withEmptyObject['empty'])->toBeInstanceOf(stdClass::class)
        ->and($withEmptyObject['list'])->toBe([])
        ->and($withEmptyObject['nested'])->toBe(['k' => 'v'])
        ->and(CanonicalJson::encode($withEmptyObject))->toBe('{"empty":{},"list":[],"nested":{"k":"v"}}');
});
