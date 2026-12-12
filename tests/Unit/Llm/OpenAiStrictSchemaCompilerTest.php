<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageDiscoveryOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Errors\InvalidSchemaException;
use Illuminate\Support\Facades\Log;

/**
 * @param  array<string, mixed>  $node
 */
function assertEveryObjectNodeIsStrict(array $node, string $path = '#'): void
{
    if (($node['type'] ?? null) === 'object' || isset($node['properties'])) {
        expect($node['additionalProperties'] ?? null)->toBeFalse("Ожидался additionalProperties=false в {$path}");
        $properties = $node['properties'] ?? [];
        expect($properties)->toBeArray("Ожидался массив properties в {$path}");
        $propertyKeys = array_map(static fn (int|string $k): string => (string) $k, array_keys($properties));
        $required = $node['required'] ?? null;
        expect($required)->toBeArray("Ожидался список required в {$path}");
        sort($propertyKeys);
        $sortedRequired = $required;
        sort($sortedRequired);
        expect($sortedRequired)->toBe($propertyKeys, "required должен содержать 100% ключей properties в {$path}");

        foreach ($properties as $name => $propertySchema) {
            if (is_array($propertySchema)) {
                assertEveryObjectNodeIsStrict($propertySchema, "{$path}.{$name}");
            }
        }
    }

    if (isset($node['items']) && is_array($node['items'])) {
        assertEveryObjectNodeIsStrict($node['items'], "{$path}[]");
    }

    if (isset($node['anyOf']) && is_array($node['anyOf'])) {
        foreach ($node['anyOf'] as $idx => $branch) {
            if (is_array($branch)) {
                assertEveryObjectNodeIsStrict($branch, "{$path}|anyOf[{$idx}]");
            }
        }
    }
}

test('все схемы пайплайна смет компилируются в строгий формат с additionalProperties=false и полным required', function (string $dtoClass): void {
    $canonical = new CanonicalSchema((new JsonSchemaGenerator)->generate($dtoClass, canonical: true));
    $providerCompiled = (new ProviderSchemaCompiler)->compile($canonical);
    $strictified = (new OpenAiStrictSchemaCompiler)->strictify($providerCompiled->definition);

    assertEveryObjectNodeIsStrict($strictified);
})->with([
    'ScreeningResult' => [ScreeningResult::class],
    'PageDiscoveryOutput' => [PageDiscoveryOutput::class],
    'PageExtractionOutput' => [PageExtractionOutput::class],
    'ExtractionOutput' => [ExtractionOutput::class],
]);

test('канонический валидатор и Spatie Data принимают ответ с явным null для необязательных полей с дефолтом', function (): void {
    $canonical = new CanonicalSchema((new JsonSchemaGenerator)->generate(ScreeningResult::class, canonical: true));
    $payload = [
        'document_type' => 'estimate',
        'confidence' => 0.94,
        'summary' => 'Локальный сметный расчёт на строительные работы.',
        'estimate_cardinality' => 'single',
        'tags' => ['сметный расчёт'],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'estimate_subtype' => 'lsr_bim',
        'classification_note' => null,
    ];
    $rawJson = CanonicalJson::encode($payload);

    $validation = (new CanonicalSchemaValidator)->validate($rawJson, $canonical);
    $dto = ScreeningResult::from($payload);

    expect($validation->errors)->toBe([])
        ->and($dto->classification_note)->toBeNull()
        ->and($dto->document_type->value)->toBe('estimate')
        ->and($dto->estimate_cardinality->value)->toBe('single');
});

test('strictify сохраняет не-nullable поля с дефолтами (resources = [], is_deductible = false) без превращения в nullable', function (): void {
    $canonical = new CanonicalSchema((new JsonSchemaGenerator)->generate(ExtractionOutput::class, canonical: true));
    $providerCompiled = (new ProviderSchemaCompiler)->compile($canonical);
    $strictified = (new OpenAiStrictSchemaCompiler)->strictify($providerCompiled->definition);

    $rowProps = $strictified['properties']['rows']['items']['properties']['row']['properties'];
    $resourceProps = $rowProps['resources']['items']['properties'];

    expect($rowProps['resources']['type'])->toBe('array')
        ->and($rowProps['resources'])->not->toHaveKey('anyOf')
        ->and($strictified['properties']['rows']['items']['properties']['row']['required'])->toContain('resources')
        ->and($resourceProps['is_deductible']['type'])->toBe('boolean')
        ->and($rowProps['resources']['items']['required'])->toContain('is_deductible');
});

test('strictify и audit отклоняют нарушения OpenAI/Gemini FSM-лимитов через InvalidSchemaException', function (): void {
    $compiler = new OpenAiStrictSchemaCompiler;

    // 1. Запрещённый корневой anyOf
    expect(fn () => $compiler->strictify([
        'anyOf' => [
            ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
            ['type' => 'null'],
        ],
    ]))->toThrow(InvalidSchemaException::class, 'root must be {"type": "object"}');

    // 2. Запрещённые ключевые слова (oneOf / allOf / not / format / default / $id)
    foreach (['oneOf' => [['type' => 'string']], 'allOf' => [['type' => 'string']], 'not' => ['type' => 'null'], 'format' => 'date', 'default' => 'x', '$id' => 'https://x'] as $kw => $val) {
        expect(fn () => $compiler->strictify([
            'type' => 'object',
            'properties' => ['f' => ['type' => 'string', $kw => $val]],
        ]))->toThrow(InvalidSchemaException::class, $kw);
    }

    // 3. Глубина > 10
    $deep = ['type' => 'string'];
    for ($i = 0; $i < 11; $i++) {
        $deep = ['type' => 'object', 'properties' => ['nested' => $deep]];
    }
    expect(fn () => $compiler->strictify($deep))
        ->toThrow(InvalidSchemaException::class, 'nesting depth');

    // 4. Свыше 5000 properties
    $manyProps = [];
    for ($i = 0; $i < 5001; $i++) {
        $manyProps["p{$i}"] = ['type' => 'string'];
    }
    expect(fn () => $compiler->strictify(['type' => 'object', 'properties' => $manyProps]))
        ->toThrow(InvalidSchemaException::class, 'property count');

    // 5. Свыше 1000 enum-значений
    $tooManyEnums = array_map(static fn (int $i): string => "v{$i}", range(1, 1001));
    expect(fn () => $compiler->strictify([
        'type' => 'object',
        'properties' => ['e' => ['type' => 'string', 'enum' => $tooManyEnums]],
    ]))->toThrow(InvalidSchemaException::class, 'enum value count');

    // 6. Превышение бюджета байтов Gemini FSM (14 KiB) в audit()
    $largeProps = [];
    for ($i = 0; $i < 250; $i++) {
        $largeProps["field_with_long_name_{$i}"] = ['type' => 'string', 'description' => str_repeat('а', 40)];
    }
    $largeStrict = $compiler->strictify(['type' => 'object', 'properties' => $largeProps]);
    expect(fn () => $compiler->audit($largeStrict, OpenAiStrictSchemaCompiler::GEMINI_FSM_WARN_BYTES))
        ->toThrow(InvalidSchemaException::class, 'FSM budget');
});

test('strictify логирует warning при превышении порога 14 336 байт', function (): void {
    $logger = Log::spy();

    $largeProps = [];
    for ($i = 0; $i < 250; $i++) {
        $largeProps["field_with_long_name_{$i}"] = ['type' => 'string', 'description' => str_repeat('a', 40)];
    }

    (new OpenAiStrictSchemaCompiler(logger: $logger))->strictify(['type' => 'object', 'properties' => $largeProps]);

    Log::shouldHaveReceived('warning')->once();
});

test('audit и strictify учитывают union-контейнеры ["array", "null"] и ["object", "null"] в лимите глубины 10', function (): void {
    $compiler = new OpenAiStrictSchemaCompiler;

    $wrapArrays = static function (int $levels): array {
        $node = ['type' => 'string'];
        for ($i = 0; $i < $levels; $i++) {
            $node = ['type' => ['array', 'null'], 'items' => $node];
        }

        return [
            'type' => 'object',
            'properties' => ['nested' => $node],
            'required' => ['nested'],
            'additionalProperties' => false,
        ];
    };

    // Корень (1) + 9 вложенных ["array", "null"] = глубина 10 (принимается).
    $depth10 = $wrapArrays(9);
    $strict10 = $compiler->strictify($depth10);
    expect($compiler->audit($strict10)['depth'])->toBe(10);

    // Корень (1) + 10 вложенных ["array", "null"] = глубина 11 (отклоняется > 10).
    $depth11 = $wrapArrays(10);
    expect(fn () => $compiler->audit($depth11))
        ->toThrow(InvalidSchemaException::class, 'nesting depth 11 exceeds OpenAI limit of 10')
        ->and(fn () => $compiler->strictify($depth11))
        ->toThrow(InvalidSchemaException::class, 'nesting depth 11 exceeds OpenAI limit of 10');

    // То же для union ["object", "null"]: 10 уровней внутри корня = глубина 11 (отклоняется).
    $nullableObj = ['type' => 'string'];
    for ($i = 0; $i < 10; $i++) {
        $nullableObj = [
            'type' => ['object', 'null'],
            'properties' => ['child' => $nullableObj],
            'required' => ['child'],
            'additionalProperties' => false,
        ];
    }
    $rootWithNullableObj = [
        'type' => 'object',
        'properties' => ['nested' => $nullableObj],
        'required' => ['nested'],
        'additionalProperties' => false,
    ];
    expect(fn () => $compiler->audit($rootWithNullableObj))
        ->toThrow(InvalidSchemaException::class, 'nesting depth 11 exceeds OpenAI limit of 10');
});

test('audit и strictify вычисляют глубину через $ref (#/$defs/...) в точках использования и отслеживают циклы', function (): void {
    $compiler = new OpenAiStrictSchemaCompiler;

    $makeChain = static function (int $levels, array $leaf): array {
        $node = $leaf;
        for ($i = 0; $i < $levels; $i++) {
            $node = ['type' => ['array', 'null'], 'items' => $node];
        }

        return $node;
    };

    $buildSchemaWithRefDepth = static function (int $rootArrayLevels, int $defArrayLevels) use ($makeChain): array {
        return [
            '$defs' => [
                'FiveArrays' => $makeChain($defArrayLevels, ['type' => 'string']),
            ],
            'type' => 'object',
            'properties' => [
                'nested' => $makeChain($rootArrayLevels, ['$ref' => '#/$defs/FiveArrays']),
            ],
            'required' => ['nested'],
            'additionalProperties' => false,
        ];
    };

    // Корень (1) + 4 ["array","null"] + $ref -> 5 ["array","null"] = глубина 10 (принимается).
    $depth10ViaRef = $buildSchemaWithRefDepth(4, 5);
    $strict10 = $compiler->strictify($depth10ViaRef);
    expect($compiler->audit($strict10)['depth'])->toBe(10);

    // Корень (1) + 5 ["array","null"] + $ref -> 5 ["array","null"] = глубина 11 (отклоняется > 10).
    $depth11ViaRef = $buildSchemaWithRefDepth(5, 5);
    expect(fn () => $compiler->audit($depth11ViaRef))
        ->toThrow(InvalidSchemaException::class, 'nesting depth 11 exceeds OpenAI limit of 10')
        ->and(fn () => $compiler->strictify($depth11ViaRef))
        ->toThrow(InvalidSchemaException::class, 'nesting depth 11 exceeds OpenAI limit of 10');

    // Циклическая $ref-ссылка (как TotalLine.children) не зацикливается и проходит аудит.
    $cyclic = [
        '$defs' => [
            'Node' => [
                'type' => 'object',
                'properties' => [
                    'children' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/$defs/Node'],
                    ],
                ],
                'required' => ['children'],
                'additionalProperties' => false,
            ],
        ],
        'type' => 'object',
        'properties' => [
            'root' => ['$ref' => '#/$defs/Node'],
        ],
        'required' => ['root'],
        'additionalProperties' => false,
    ];
    expect($compiler->audit($cyclic)['depth'])->toBe(3);
});
