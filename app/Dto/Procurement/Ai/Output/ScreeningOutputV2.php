<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use App\Dto\Procurement\Ai\Screening\ScreeningComplexitySignals;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningValueNormalizer;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\EstimateSubtype;
use App\Enums\Procurement\Ai\ScreeningComplexityTier;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\TaxRegime;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use Illuminate\Contracts\Support\Arrayable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * Screening v2 structured output contract (04 §2.2, screening_result_schema_version = 2).
 * 100% OpenAI strict:true and Gemini responseJsonSchema compatible.
 */
final class ScreeningOutputV2 extends Data implements StructurallyValidatable
{
    /**
     * @param  list<string>  $tags
     * @param  list<string>  $detected_signals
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
        #[Description('уровень сложности документа: строго low, medium или high.')]
        public ScreeningComplexityTier $complexity_tier,
        #[Description('6 сигналов сложности документа (has_two_level_pricing, has_multi_row_headers, has_multiple_estimates, ocr_degraded, requires_raw_pdf_vision, estimated_positions_bucket).')]
        public ScreeningComplexitySignals $complexity_signals,
        #[Description('признак, что документ является кандидатом на извлечение сметы (true для estimate, допустимо true для спорного unknown, false для не-смет).')]
        public bool $is_estimate_candidate,
        #[Description('обнаруженные в превью маркеры/сигналы структуры и налогообложения: 0–24 непустых значений, до 64 символов каждое.')]
        public array $detected_signals,
        #[Description('подтип сметы для document_type=estimate: lsr_bim/lsr_rim/lsr_resource/ks2/ks3/vor/market_analysis/os_ssrss/commercial/other; для не-смет — null.')]
        public ?EstimateSubtype $estimate_subtype = null,
        #[Description('вариант печатной/табличной формы сметы (421/пр, МДС, ОКУД, ГГЭ); для не-смет или неразличимой формы — null.')]
        public ?EstimateFormVariant $estimate_form_variant = null,
        #[Description('налоговый режим сметы (ОСНО 22%/20%/10%, УСН, без НДС); для не-смет или неясного режима — null.')]
        public ?TaxRegime $tax_regime = null,
        #[Description('предварительная рекомендация трека анализа (track_1_native/track_2a_hybrid_excel/track_2a_smeta_ru_structured/track_2b_excel_llm/track_3_llm/non_estimate); не является авторитетным backend-решением.')]
        public ?AnalysisTrack $recommended_track = null,
        #[Description('необязательное пояснение классификации по видимому содержанию; не является backend-решением.')]
        public ?string $classification_note = null,
    ) {}

    /**
     * @param  Arrayable<array-key, mixed>|array<string, mixed>  $payload
     */
    public static function validateAndCreate(Arrayable|array $payload): static
    {
        $data = $payload instanceof Arrayable ? $payload->toArray() : $payload;

        if (array_key_exists('summary', $data)) {
            $data['summary'] = ScreeningValueNormalizer::requiredText($data['summary'], maximumLength: 1000, field: 'summary');
        }

        if (array_key_exists('tags', $data)) {
            $data['tags'] = ScreeningValueNormalizer::tags($data['tags']);
        }

        if (array_key_exists('detected_signals', $data)) {
            $data['detected_signals'] = ScreeningValueNormalizer::signals($data['detected_signals']);
        }

        if (array_key_exists('classification_note', $data)) {
            $data['classification_note'] = ScreeningValueNormalizer::optionalText($data['classification_note'], maximumLength: 500, field: 'classification note');
        }

        return parent::validateAndCreate($data);
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(ValidationContext $context): array
    {
        return [
            ...ScreeningResult::rules($context),
            'is_estimate_candidate' => ['required', 'boolean'],
            'detected_signals' => ['present', 'array', 'max:24'],
            'detected_signals.*' => ['required', 'string', 'min:1', 'max:64'],
            'estimate_form_variant' => ['nullable'],
            'tax_regime' => ['nullable'],
            'recommended_track' => ['nullable'],
        ];
    }

    public function structuralError(): ?string
    {
        if (($v1Error = $this->toScreeningResult()->structuralError()) !== null) {
            return $v1Error;
        }

        if ($this->document_type === AiDocumentType::Estimate && ! $this->is_estimate_candidate) {
            return 'Screening estimate must have is_estimate_candidate=true.';
        }

        if (! in_array($this->document_type, [AiDocumentType::Estimate, AiDocumentType::Unknown], true) && $this->is_estimate_candidate) {
            return 'Known non-estimate screening types must have is_estimate_candidate=false.';
        }

        if ($this->document_type !== AiDocumentType::Estimate && ($this->estimate_form_variant !== null || $this->tax_regime !== null)) {
            return 'Screening estimate_form_variant and tax_regime are only allowed when document_type=estimate.';
        }

        if ($this->document_type !== AiDocumentType::Estimate && $this->recommended_track !== null && $this->recommended_track !== AnalysisTrack::NonEstimate) {
            return 'Non-estimate screening types cannot recommend an estimate extraction track.';
        }

        return null;
    }

    public function toScreeningResult(): ScreeningResult
    {
        return new ScreeningResult(
            document_type: $this->document_type,
            confidence: $this->confidence,
            summary: $this->summary,
            estimate_cardinality: $this->estimate_cardinality,
            tags: $this->tags,
            complexity_tier: $this->complexity_tier,
            complexity_signals: $this->complexity_signals,
            estimate_subtype: $this->estimate_subtype,
            classification_note: $this->classification_note,
        );
    }

    public static function fromScreeningResult(ScreeningResult $result): self
    {
        return new self(
            document_type: $result->document_type,
            confidence: $result->confidence,
            summary: $result->summary,
            estimate_cardinality: $result->estimate_cardinality,
            tags: $result->tags,
            complexity_tier: $result->complexity_tier,
            complexity_signals: $result->complexity_signals,
            is_estimate_candidate: $result->document_type === AiDocumentType::Estimate,
            detected_signals: [],
            estimate_subtype: $result->estimate_subtype,
            estimate_form_variant: null,
            tax_regime: null,
            recommended_track: null,
            classification_note: $result->classification_note,
        );
    }
}
