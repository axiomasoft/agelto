<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningSemanticValidator;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\StructuredDisposition;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Assert;
use Tests\Support\ProcessCore\AiFixtures;

/** @return StructuredTask<ScreeningResult|ScreeningOutputV2|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult> */
function screeningV1Task(string $prompt): StructuredTask
{
    $snapshot = new TaskSnapshot(TaskPurpose::Screening, new PromptSnapshot($prompt, 1), AiFixtures::schema(ScreeningResult::class));

    return (new ScreeningContract)->taskForSnapshot($snapshot) ?? throw new LogicException('Missing v1 screening task.');
}

/** @return array<string, mixed> */
function validScreeningResultPayload(array $overrides = []): array
{
    return [...[
        'document_type' => 'estimate',
        'confidence' => 0.92,
        'summary' => 'Локальный сметный расчёт на ремонт кровли, 12 страниц',
        'estimate_cardinality' => 'single',
        'tags' => ['Москва', 'ОС', 'ФЕР', 'Кровельные работы'],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => true,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'estimate_subtype' => 'lsr_bim',
        'classification_note' => null,
    ], ...$overrides];
}

/**
 * @param  array<string, mixed>  $payload
 * @return StructuredResult<ScreeningResult|ScreeningOutputV2|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult>
 */
function screeningValidationOutcome(array $payload): StructuredResult
{
    $task = screeningV1Task('Screening validation.');

    return (new StructuredTaskValidator(new CanonicalSchemaValidator))
        ->validate($task, json_encode($payload, JSON_THROW_ON_ERROR), 'STOP');
}

test('гидрирует и нормализует полный v2 JSON-ответ скрининга', function (): void {
    $result = ScreeningResult::validateAndCreate(validScreeningResultPayload([
        'summary' => "  Локальный\nсметный расчёт  ",
        'tags' => [' Москва ', 'ОС'],
        'classification_note' => '  видна только первая часть  ',
    ]));

    expect($result->document_type)->toBe(AiDocumentType::Estimate)
        ->and($result->confidence)->toBe(0.92)
        ->and($result->summary)->toBe('Локальный сметный расчёт')
        ->and($result->estimate_cardinality)->toBe(EstimateCardinality::Single)
        ->and($result->tags)->toBe(['Москва', 'ОС'])
        ->and($result->classification_note)->toBe('видна только первая часть');
});

test('summary, tags и cardinality обязательны, а legacy description отклоняется', function (): void {
    foreach (['summary', 'tags', 'estimate_cardinality'] as $missing) {
        $payload = validScreeningResultPayload();
        unset($payload[$missing]);

        expect(fn () => ScreeningResult::validateAndCreate($payload))->toThrow(ValidationException::class);
    }

    $legacy = validScreeningResultPayload(['description' => 'старое поле']);
    unset($legacy['summary']);

    expect(screeningValidationOutcome($legacy)->disposition)->not->toBe(StructuredDisposition::Accepted);
});

test('отклоняет пустое или слишком длинное summary и confidence вне диапазона', function (): void {
    foreach ([
        ['summary' => '   '],
        ['summary' => str_repeat('а', 1001)],
        ['confidence' => -0.01],
        ['confidence' => 1.01],
    ] as $overrides) {
        expect(screeningValidationOutcome(validScreeningResultPayload($overrides))->disposition)->not->toBe(StructuredDisposition::Accepted);
    }
});

test('отклоняет невалидную пару document type и estimate cardinality', function (): void {
    foreach ([
        ['document_type' => 'estimate', 'estimate_cardinality' => 'none'],
        ['document_type' => 'protocol', 'estimate_cardinality' => 'multiple', 'estimate_subtype' => null],
        ['document_type' => 'tech_spec', 'estimate_cardinality' => 'unknown', 'estimate_subtype' => null],
    ] as $overrides) {
        expect(screeningValidationOutcome(validScreeningResultPayload($overrides))->disposition)->not->toBe(StructuredDisposition::Accepted);
    }
});

test('отклоняет пустые, повторные и чрезмерные tags', function (): void {
    foreach ([
        ['tags' => ['']],
        ['tags' => ['Москва', 'москва']],
        ['tags' => array_fill(0, 13, 'tag')],
        ['tags' => array_fill(0, 9, str_repeat('я', 64))],
    ] as $overrides) {
        expect(fn () => ScreeningResult::validateAndCreate(validScreeningResultPayload($overrides)))
            ->toThrow(InvalidArgumentException::class);
    }
});

test('structured-валидация принимает ВОР (estimate/vor) с complexity_tier и всеми 6 complexity_signals, но отвергает triage', function (): void {
    $vorPayload = validScreeningResultPayload([
        'document_type' => 'estimate',
        'estimate_cardinality' => 'single',
        'estimate_subtype' => 'vor',
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => true,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'tags' => ['ВОР', 'П11.1'],
    ]);

    $task = screeningV1Task('Classify document.');
    $taskValidator = app(StructuredTaskValidator::class);

    $accepted = $taskValidator->validate($task, json_encode($vorPayload, JSON_THROW_ON_ERROR), 'STOP');
    Assert::assertInstanceOf(ScreeningResult::class, $accepted->data);
    expect($accepted->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($accepted->data->estimate_subtype)->toBe(EstimateSubtype::Vor)
        ->and($accepted->data->complexity_tier)->toBe(ScreeningComplexityTier::Low)
        ->and($accepted->data->complexity_signals->has_multi_row_headers)->toBeTrue()
        ->and($accepted->data->complexity_signals->requires_raw_pdf_vision)->toBeFalse()
        ->and($accepted->data->complexity_signals->estimated_positions_bucket)->toBe(EstimatedPositionsBucket::Medium);

    expect(screeningValidationOutcome($vorPayload)->disposition)->toBe(StructuredDisposition::Accepted);

    // Значение `triage` строго запрещено для complexity_tier на этапе screening.
    $triagePayload = [...$vorPayload, 'complexity_tier' => 'triage'];
    expect($taskValidator->validate($task, json_encode($triagePayload, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSchema)
        ->and(screeningValidationOutcome($triagePayload)->disposition)->toBe(StructuredDisposition::InvalidSchema);

    // Подтип сметы не допускается для не-смет.
    $nonEstimateSubtype = [...$vorPayload, 'document_type' => 'tech_spec', 'estimate_cardinality' => 'none'];
    expect($taskValidator->validate($task, json_encode($nonEstimateSubtype, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSemantics);

    // Для не-смет estimate_subtype = null и пропуск estimate_subtype принимаются схемой и семантикой.
    $nonEstimateNullSubtype = [...$vorPayload, 'document_type' => 'tech_spec', 'estimate_cardinality' => 'none', 'estimate_subtype' => null];
    expect($taskValidator->validate($task, json_encode($nonEstimateNullSubtype, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::Accepted);
    $nonEstimateOmittedSubtype = $nonEstimateNullSubtype;
    unset($nonEstimateOmittedSubtype['estimate_subtype']);
    expect($taskValidator->validate($task, json_encode($nonEstimateOmittedSubtype, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::Accepted);

    // Неполный объект complexity_signals (отсутствует один из 6 сигналов) отклоняется схемой.
    $incompleteSignals = $vorPayload;
    unset($incompleteSignals['complexity_signals']['requires_raw_pdf_vision']);
    expect($taskValidator->validate($task, json_encode($incompleteSignals, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSchema);
});

test('complexity_tier и complexity_signals обязательны и не-null в JSON-схеме, а estimate_subtype обязателен для сметовых документов', function (): void {
    $task = screeningV1Task('Classify document.');
    $schemaValidator = app(CanonicalSchemaValidator::class);
    $semanticValidator = new ScreeningSemanticValidator;
    $taskValidator = app(StructuredTaskValidator::class);

    $schemaProps = $task->schema->object()->properties;
    expect($task->schema->object()->required)->toContain('complexity_tier', 'complexity_signals')
        ->and($schemaProps->complexity_tier->type)->toBe('string')
        ->and($schemaProps->complexity_signals->{'$ref'})->toBe('#/$defs/App_Dto_Procurement_Ai_Screening_ScreeningComplexitySignals');

    $base = validScreeningResultPayload();

    foreach (['complexity_tier', 'complexity_signals'] as $requiredField) {
        // Explicit null fails JSON schema & validateAndCreate.
        $explicitNull = [...$base, $requiredField => null];
        $explicitJson = json_encode($explicitNull, JSON_THROW_ON_ERROR);
        expect($schemaValidator->validate($explicitJson, $task->schema)->valid())->toBeFalse()
            ->and($taskValidator->validate($task, $explicitJson, 'STOP')->disposition)->toBe(StructuredDisposition::InvalidSchema)
            ->and(fn () => ScreeningResult::validateAndCreate($explicitNull))->toThrow(ValidationException::class);

        // Omitted fails JSON schema & validateAndCreate.
        $omitted = $base;
        unset($omitted[$requiredField]);
        $omittedJson = json_encode($omitted, JSON_THROW_ON_ERROR);
        expect($schemaValidator->validate($omittedJson, $task->schema)->valid())->toBeFalse()
            ->and($taskValidator->validate($task, $omittedJson, 'STOP')->disposition)->toBe(StructuredDisposition::InvalidSchema)
            ->and(fn () => ScreeningResult::validateAndCreate($omitted))->toThrow(ValidationException::class);
    }

    // For document_type=estimate, both explicit null and omitted estimate_subtype fail ScreeningSemanticValidator & StructuredTaskValidator.
    $estimateExplicitNull = [...$base, 'estimate_subtype' => null];
    $estimateExplicitJson = json_encode($estimateExplicitNull, JSON_THROW_ON_ERROR);
    expect($schemaValidator->validate($estimateExplicitJson, $task->schema)->valid())->toBeTrue()
        ->and($semanticValidator->errors(ScreeningResult::from($estimateExplicitNull)))->toBe(['screening_subtype_conflict'])
        ->and($taskValidator->validate($task, $estimateExplicitJson, 'STOP')->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and(fn () => ScreeningResult::validateAndCreate($estimateExplicitNull))->toThrow(ValidationException::class);

    $estimateOmitted = $base;
    unset($estimateOmitted['estimate_subtype']);
    $estimateOmittedJson = json_encode($estimateOmitted, JSON_THROW_ON_ERROR);
    expect($schemaValidator->validate($estimateOmittedJson, $task->schema)->valid())->toBeTrue()
        ->and($semanticValidator->errors(ScreeningResult::from($estimateOmitted)))->toBe(['screening_subtype_conflict'])
        ->and($taskValidator->validate($task, $estimateOmittedJson, 'STOP')->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and(fn () => ScreeningResult::validateAndCreate($estimateOmitted))->toThrow(ValidationException::class);

    // Non-estimate documents allow both null and omitted estimate_subtype.
    $nonEstimateNull = [...$base, 'document_type' => 'tech_spec', 'estimate_cardinality' => 'none', 'estimate_subtype' => null];
    $nonEstimateOmitted = $nonEstimateNull;
    unset($nonEstimateOmitted['estimate_subtype']);
    foreach ([$nonEstimateNull, $nonEstimateOmitted] as $payload) {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        expect($schemaValidator->validate($json, $task->schema)->valid())->toBeTrue()
            ->and($semanticValidator->errors(ScreeningResult::from($payload)))->toBe([])
            ->and($taskValidator->validate($task, $json, 'STOP')->disposition)->toBe(StructuredDisposition::Accepted);
    }
});
