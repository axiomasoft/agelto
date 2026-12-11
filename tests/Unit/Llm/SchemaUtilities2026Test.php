<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\DiscoveredPage;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow as ProductionEstimateRow;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\DataTypeGraph;
use ControLlm\Application\Schema\JsonSchemaGenerator;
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

test('CanonicalJson::decodeObject сохраняет stdClass для объектов и array для списков на всех уровнях', function (): void {
    $emptyObject = CanonicalJson::decodeObject('{}');
    expect($emptyObject)->toBeInstanceOf(stdClass::class)
        ->and(CanonicalJson::encode($emptyObject))->toBe('{}')
        ->and(CanonicalJson::encode([]))->toBe('[]');

    $singleNumericKey = CanonicalJson::decodeObject('{"0":"a"}');
    expect($singleNumericKey)->toBeInstanceOf(stdClass::class)
        ->and($singleNumericKey->{'0'})->toBe('a')
        ->and(CanonicalJson::encode($singleNumericKey))->toBe('{"0":"a"}')
        ->and(CanonicalJson::encode(['a']))->toBe('["a"]');

    $numericKeys = CanonicalJson::decodeObject('{"10":"b","0":"a"}');
    expect($numericKeys)->toBeInstanceOf(stdClass::class)
        ->and(CanonicalJson::encode($numericKeys))->toBe('{"0":"a","10":"b"}');

    $nested = CanonicalJson::decodeObject('{"z":{"0":"a"},"a":[],"b":{},"c":["a"],"0":"root0"}');
    expect($nested)->toBeInstanceOf(stdClass::class)
        ->and($nested->z)->toBeInstanceOf(stdClass::class)
        ->and($nested->z->{'0'})->toBe('a')
        ->and($nested->a)->toBe([])
        ->and($nested->b)->toBeInstanceOf(stdClass::class)
        ->and($nested->c)->toBe(['a'])
        ->and(CanonicalJson::encode($nested))->toBe('{"0":"root0","a":[],"b":{},"c":["a"],"z":{"0":"a"}}');
});
