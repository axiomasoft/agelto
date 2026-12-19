<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use ControLlm\Attributes\Description;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use Illuminate\Contracts\Support\Arrayable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * Legacy P4.3 round-1 screening contract with nullable subtype/complexity fields retained for
 * resuming runs sealed before those fields became mandatory.
 */
final class LegacyOptionalFieldsScreeningResult extends Data implements StructurallyValidatable
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        #[Description('тип документа — estimate/tech_spec/contract_draft/protocol/unknown.')]
        public AiDocumentType $document_type,
        #[Description('уверенность модели в классификации, от 0 (совсем не уверена) до 1 (полностью уверена).')]
        public float $confidence,
        #[Description('краткое обязательное резюме видимого содержания документа; 1–1000 символов.')]
        public string $summary,
        #[Description('сколько логических смет видно в одном документе: none/single/multiple/unknown.')]
        public EstimateCardinality $estimate_cardinality,
        #[Description('нормализованные метки видимого содержания: 0–12 непустых значений, до 64 символов каждое.')]
        public array $tags,
        #[Description('необязательное пояснение классификации по видимому содержанию; не является backend-решением.')]
        public ?string $classification_note = null,
        #[Description('подтип сметы для document_type=estimate: lsr_bim/lsr_rim/lsr_resource/ks2/ks3/vor/market_analysis/os_ssrss/commercial/other; для не-смет — null.')]
        public ?EstimateSubtype $estimate_subtype = null,
        #[Description('уровень сложности документа: строго low, medium или high.')]
        public ?ScreeningComplexityTier $complexity_tier = null,
        #[Description('6 сигналов сложности документа (has_two_level_pricing, has_multi_row_headers, has_multiple_estimates, ocr_degraded, requires_raw_pdf_vision, estimated_positions_bucket).')]
        public ?ScreeningComplexitySignals $complexity_signals = null,
    ) {}

    /**
     * @param  Arrayable<array-key, mixed>|array<string, mixed>  $payload
     */
    public static function validateAndCreate(Arrayable|array $payload): static
    {
        $data = $payload instanceof Arrayable ? $payload->toArray() : $payload;

        $data = ScreeningValueNormalizer::commonFields($data);

        return parent::validateAndCreate(ScreeningValueNormalizer::classificationNote($data));
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...ScreeningBaseRulesV1::RULES,
            'classification_note' => ['nullable', 'string', 'min:1', 'max:500'],
            'estimate_subtype' => ['nullable'],
            'complexity_tier' => ['nullable'],
            'complexity_signals' => ['nullable'],
        ];
    }

    public function structuralError(): ?string
    {
        if (($error = ScreeningBaseRulesV1::cardinalityError($this->document_type, $this->estimate_cardinality)) !== null) {
            return $error;
        }

        if ($this->document_type !== AiDocumentType::Estimate && $this->estimate_subtype !== null) {
            return 'Screening estimate_subtype is only allowed when document_type=estimate.';
        }

        return null;
    }
}
