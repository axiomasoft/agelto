<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PromptSnapshot;
use App\Dto\Llm\Requests\StructuredResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Enums\Llm\StructuredDisposition;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimatedPositionsBucket;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Services\Llm\Schema\CanonicalSchemaValidator;
use App\Services\Llm\Validation\StructuredTaskValidator;
use App\Services\Procurement\Screening\ScreeningContract;
use Illuminate\Validation\ValidationException;

/** @return array<string, mixed> */
function validScreeningResultPayload(array $overrides = []): array
{
    return [...[
        'document_type' => 'estimate',
        'confidence' => 0.92,
        'summary' => 'Локальный сметный расчёт на ремонт кровли, 12 страниц',
        'estimate_cardinality' => 'single',
        'tags' => ['Москва', 'ОС', 'ФЕР', 'Кровельные работы'],
        'classification_note' => null,
    ], ...$overrides];
}

/**
 * @param  array<string, mixed>  $payload
 * @return StructuredResult<ScreeningResult>
 */
function screeningValidationOutcome(array $payload): StructuredResult
{
    $task = (new ScreeningContract)->task(new PromptSnapshot('Screening validation.', 1));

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
        ['document_type' => 'protocol', 'estimate_cardinality' => 'multiple'],
        ['document_type' => 'tech_spec', 'estimate_cardinality' => 'unknown'],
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

    $task = (new ScreeningContract)->task(new PromptSnapshot('Classify document.', 1));
    $taskValidator = app(StructuredTaskValidator::class);

    $accepted = $taskValidator->validate($task, json_encode($vorPayload, JSON_THROW_ON_ERROR), 'STOP');
    expect($accepted->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($accepted->data)->toBeInstanceOf(ScreeningResult::class)
        ->and($accepted->data->estimate_subtype)->toBe(EstimateSubtype::Vor)
        ->and($accepted->data->complexity_tier)->toBe(ScreeningComplexityTier::Low)
        ->and($accepted->data->complexity_signals?->has_multi_row_headers)->toBeTrue()
        ->and($accepted->data->complexity_signals?->requires_raw_pdf_vision)->toBeFalse()
        ->and($accepted->data->complexity_signals?->estimated_positions_bucket)->toBe(EstimatedPositionsBucket::Medium);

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

    // Неполный объект complexity_signals (отсутствует один из 6 сигналов) отклоняется схемой.
    $incompleteSignals = $vorPayload;
    unset($incompleteSignals['complexity_signals']['requires_raw_pdf_vision']);
    expect($taskValidator->validate($task, json_encode($incompleteSignals, JSON_THROW_ON_ERROR), 'STOP')->disposition)
        ->toBe(StructuredDisposition::InvalidSchema);
});
