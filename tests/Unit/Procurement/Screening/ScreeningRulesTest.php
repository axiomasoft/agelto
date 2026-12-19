<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use Spatie\LaravelData\Support\Validation\ValidationContext;
use Spatie\LaravelData\Support\Validation\ValidationPath;

test('полные снимки правил скрининга сохраняют порядок полей и ограничений', function (): void {
    $context = new ValidationContext([], [], new ValidationPath);
    $base = [
        'document_type' => ['required'],
        'confidence' => ['required', 'numeric', 'between:0,1'],
        'summary' => ['required', 'string', 'min:1', 'max:1000'],
        'estimate_cardinality' => ['required'],
        'tags' => ['present', 'array', 'max:12'],
        'tags.*' => ['required', 'string', 'min:1', 'max:64'],
    ];
    $note = ['classification_note' => ['nullable', 'string', 'min:1', 'max:500']];
    $v1 = [
        ...$base,
        'complexity_tier' => ['required'],
        'complexity_signals' => ['required', 'array'],
        'estimate_subtype' => ['nullable', 'required_if:document_type,estimate'],
        ...$note,
    ];

    expect(LegacyScreeningResult::rules($context))->toBe([...$base, ...$note])
        ->and(LegacyOptionalFieldsScreeningResult::rules($context))->toBe([
            ...$base,
            ...$note,
            'estimate_subtype' => ['nullable'],
            'complexity_tier' => ['nullable'],
            'complexity_signals' => ['nullable'],
        ])
        ->and(ScreeningResult::rules($context))->toBe($v1)
        ->and(ScreeningOutputV2::rules($context))->toBe([
            ...$v1,
            'is_estimate_candidate' => ['required', 'boolean'],
            'detected_signals' => ['present', 'array', 'max:24'],
            'detected_signals.*' => ['required', 'string', 'min:1', 'max:64'],
            'estimate_form_variant' => ['nullable'],
            'tax_regime' => ['nullable'],
            'recommended_track' => ['nullable'],
        ]);
});

test('ранний формат принимает смету без подтипа, переходный допускает явный null', function (): void {
    $payload = [
        'document_type' => 'estimate', 'confidence' => 1, 'estimate_cardinality' => 'single',
        'summary' => '  Смета  ', 'tags' => ['  смета '], 'classification_note' => null,
    ];

    $early = LegacyScreeningResult::validateAndCreate($payload);
    $optional = LegacyOptionalFieldsScreeningResult::validateAndCreate([...$payload, 'estimate_subtype' => null]);

    foreach ([$early, $optional] as $dto) {
        expect($dto->structuralError())->toBeNull()
            ->and($dto->summary)->toBe('Смета')
            ->and($dto->tags)->toBe(['смета'])
            ->and($dto->classification_note)->toBeNull();
    }
});

test('скрининг V2 сообщает первую ошибку нормализации в порядке контракта', function (): void {
    $payload = ['summary' => null, 'tags' => null, 'detected_signals' => null, 'classification_note' => []];
    foreach (['summary', 'tags', 'detected_signals', 'classification_note'] as $field) {
        expect(fn () => ScreeningOutputV2::validateAndCreate($payload))
            ->toThrow(InvalidArgumentException::class, 'Screening '.str_replace('classification_note', 'classification note', $field));
        unset($payload[$field]);
    }
});
