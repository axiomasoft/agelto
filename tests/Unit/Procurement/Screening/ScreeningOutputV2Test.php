<?php

declare(strict_types=1);

use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use ControLlm\Domain\Enums\StructuredDisposition;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\TaxRegime;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use App\Services\Procurement\Screening\ScreeningContract;

test('ScreeningOutputV2 гидрирует, нормализует, конвертируется в ScreeningResult и совместим с strict JSON-схемой и OpenAI strict', function (string $docType, string $cardinality, ?string $subtype, ?string $formVariant, ?string $taxRegime, ?string $recommendedTrack): void {
    $isEstimate = $docType === 'estimate';
    $payload = [
        'document_type' => $docType,
        'confidence' => 0.91,
        'summary' => "  Документ типа {$docType}  ",
        'estimate_cardinality' => $cardinality,
        'tags' => [' Смета ', '2026'],
        'complexity_tier' => 'medium',
        'complexity_signals' => [
            'has_two_level_pricing' => $isEstimate,
            'has_multi_row_headers' => false,
            'has_multiple_estimates' => $cardinality === 'multiple',
            'ocr_degraded' => false,
            'requires_raw_pdf_vision' => false,
            'estimated_positions_bucket' => 'medium',
        ],
        'is_estimate_candidate' => $isEstimate,
        'detected_signals' => $isEstimate ? ['  fer_gesn_codes  ', 'vat_22'] : ['  contract_preamble  '],
        'estimate_subtype' => $subtype,
        'estimate_form_variant' => $formVariant,
        'tax_regime' => $taxRegime,
        'recommended_track' => $recommendedTrack,
        'classification_note' => '  note  ',
    ];

    $dto = ScreeningOutputV2::validateAndCreate($payload);
    expect($dto)->toBeInstanceOf(ScreeningOutputV2::class)
        ->and($dto->document_type)->toBe(AiDocumentType::from($docType))
        ->and($dto->estimate_cardinality)->toBe(EstimateCardinality::from($cardinality))
        ->and($dto->estimate_subtype)->toBe($subtype !== null ? EstimateSubtype::from($subtype) : null)
        ->and($dto->estimate_form_variant)->toBe($formVariant !== null ? EstimateFormVariant::from($formVariant) : null)
        ->and($dto->tax_regime)->toBe($taxRegime !== null ? TaxRegime::from($taxRegime) : null)
        ->and($dto->recommended_track)->toBe($recommendedTrack !== null ? AnalysisTrack::from($recommendedTrack) : null)
        ->and($dto->is_estimate_candidate)->toBe($isEstimate)
        ->and($dto->detected_signals)->toBe($isEstimate ? ['fer_gesn_codes', 'vat_22'] : ['contract_preamble'])
        ->and($dto->complexity_tier)->toBe(ScreeningComplexityTier::Medium)
        ->and($dto->structuralError())->toBeNull();

    $roundTripFromV1 = ScreeningOutputV2::fromScreeningResult($dto->toScreeningResult());
    expect($roundTripFromV1->toScreeningResult()->toArray())->toBe($dto->toScreeningResult()->toArray());

    $schema = new CanonicalSchema((new JsonSchemaGenerator)->generate(ScreeningOutputV2::class));
    $validator = new CanonicalSchemaValidator;
    $validator->assertSchema($schema);
    expect($validator->validate(json_encode($payload, JSON_THROW_ON_ERROR), $schema)->valid())->toBeTrue();

    // OpenAI strict + Gemini ProviderSchemaCompiler compatibility
    $compiled = (new ProviderSchemaCompiler)->compile($schema);
    $strict = (new OpenAiStrictSchemaCompiler)->strictify($compiled->definition);
    expect($strict['required'])->toContain(
        'is_estimate_candidate',
        'detected_signals',
        'estimate_form_variant',
        'tax_regime',
        'recommended_track',
    );

    $task = (new ScreeningContract)->task(new PromptSnapshot('Classify.', 1));
    expect($task->responseType)->toBe(ScreeningOutputV2::class);
    $result = app(StructuredTaskValidator::class)->validate($task, json_encode($payload, JSON_THROW_ON_ERROR), 'STOP');
    expect($result->disposition)->toBe(StructuredDisposition::Accepted)
        ->and($result->data)->toBeInstanceOf(ScreeningOutputV2::class);
})->with([
    ['estimate', 'single', 'vor', 'vor_3_01', null, 'track_3_llm'],
    ['estimate', 'single', 'ks2', 'ks2_okud_0322005', 'osno_vat_22', 'track_3_llm'],
    ['estimate', 'single', 'ks3', 'ks3_okud_0322001', 'usn_vat_5', 'track_2a_hybrid_excel'],
    ['estimate', 'single', 'market_analysis', 'market_analysis_4_02', null, 'track_1_native'],
    ['estimate', 'multiple', 'lsr_rim', 'rim_421_12col', 'osno_vat_22', 'track_2b_excel_llm'],
    ['tech_spec', 'none', null, null, null, 'non_estimate'],
    ['contract_draft', 'none', null, null, null, null],
    ['protocol', 'none', null, null, null, 'non_estimate'],
]);

test('ScreeningOutputV2 отклоняет противоречия между document_type и v2 полями', function (): void {
    $task = (new ScreeningContract)->task(new PromptSnapshot('Classify.', 1));
    $validator = app(StructuredTaskValidator::class);

    $base = [
        'document_type' => 'estimate',
        'confidence' => 0.91,
        'summary' => 'Смета',
        'estimate_cardinality' => 'single',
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
        'is_estimate_candidate' => false,
        'detected_signals' => [],
        'estimate_subtype' => 'lsr_bim',
        'estimate_form_variant' => 'bim_421_12col',
        'tax_regime' => 'osno_vat_22',
        'recommended_track' => 'track_3_llm',
        'classification_note' => null,
    ];

    $badCandidate = $validator->validate($task, json_encode($base, JSON_THROW_ON_ERROR), 'STOP');
    expect($badCandidate->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and($badCandidate->errors)->toContain('screening_v2_metadata_conflict');

    $nonEstimateWithTax = [...$base, 'document_type' => 'tech_spec', 'estimate_cardinality' => 'none', 'estimate_subtype' => null, 'estimate_form_variant' => null, 'recommended_track' => 'non_estimate'];
    $badNonEst = $validator->validate($task, json_encode($nonEstimateWithTax, JSON_THROW_ON_ERROR), 'STOP');
    expect($badNonEst->disposition)->toBe(StructuredDisposition::InvalidSemantics)
        ->and($badNonEst->errors)->toContain('screening_v2_metadata_conflict');

    // Legacy v1 ScreeningResult task still works via v1Task() & ScreeningContract::restore()
    $v1Payload = [
        'document_type' => 'estimate',
        'confidence' => 0.90,
        'summary' => 'Смета v1',
        'estimate_cardinality' => 'single',
        'tags' => [],
        'complexity_tier' => 'low',
        'complexity_signals' => $base['complexity_signals'],
        'estimate_subtype' => 'lsr_bim',
        'classification_note' => null,
    ];
    $v1Task = (new ScreeningContract)->v1Task(new PromptSnapshot('Classify v1.', 1));
    $restored = (new ScreeningContract)->restore(json_encode($v1Payload, JSON_THROW_ON_ERROR), $v1Task->schema->hash);
    expect($restored)->toBeInstanceOf(ScreeningResult::class);
});
