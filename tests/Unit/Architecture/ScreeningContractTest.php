<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Document\DocumentFormat;
use App\Enums\Procurement\Document\PreparationResult;
use App\Services\Procurement\Screening\ScreeningContract;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Enums\StructuredDisposition;
use Tests\Support\Documents\DocumentFormatContract;

test('contract has a vector for every taxonomy and format family', function (): void {
    $formats = DocumentFormatContract::cases();

    expect(array_keys($formats))->toEqualCanonicalizing(array_map(
        static fn (DocumentFormat $format): string => $format->value,
        DocumentFormat::cases(),
    ))
        ->and(collect($formats)->where('result', PreparationResult::ReadyForScreening)->keys()->all())->not->toBeEmpty()
        ->and(collect($formats)->where('result', PreparationResult::ExpandedContainer)->keys()->all())->toEqualCanonicalizing(['zip', '7z', 'rar'])
        ->and(AiDocumentType::values())->toEqualCanonicalizing(['estimate', 'tech_spec', 'contract_draft', 'protocol', 'unknown']);
});

test('rejects cardinality combinations that would lie about visible estimate evidence', function (string $type, string $cardinality): void {
    $raw = json_encode([
        'document_type' => $type,
        'confidence' => 0.9,
        'summary' => 'Некорректная комбинация матрицы',
        'estimate_cardinality' => $cardinality,
        'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => [
            'has_two_level_pricing' => false,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => false,
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'small',
        ],
        'is_estimate_candidate' => $type === AiDocumentType::Estimate->value,
        'detected_signals' => [],
        'estimate_subtype' => $type === AiDocumentType::Estimate->value ? 'lsr_bim' : null,
        'estimate_form_variant' => null,
        'tax_regime' => null,
        'recommended_track' => null,
        'classification_note' => null,
    ], JSON_THROW_ON_ERROR);

    $task = (new ScreeningContract)->task(new PromptSnapshot('Screening contract check.', 1));
    $result = (new StructuredTaskValidator(new CanonicalSchemaValidator))->validate($task, $raw, 'STOP');

    expect($result->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and($result->errors)->toContain('screening_cardinality_conflict');
})->with([
    'estimate cannot claim none' => [AiDocumentType::Estimate->value, EstimateCardinality::None->value],
    'known non-estimate cannot claim one' => [AiDocumentType::TechSpec->value, EstimateCardinality::Single->value],
    'known non-estimate cannot claim many' => [AiDocumentType::ContractDraft->value, EstimateCardinality::Multiple->value],
    'known non-estimate cannot claim unknown count' => [AiDocumentType::Protocol->value, EstimateCardinality::Unknown->value],
]);
