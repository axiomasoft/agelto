<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;
use ControLlm\Attributes\Description;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use Illuminate\Contracts\Support\Arrayable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Support\Validation\ValidationContext;

/**
 * Legacy 6-field screening contract retained exclusively for resuming runs sealed before P4.3.
 */
final class LegacyScreeningResult extends Data implements StructurallyValidatable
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
        ];
    }

    public function structuralError(): ?string
    {
        return ScreeningBaseRulesV1::cardinalityError($this->document_type, $this->estimate_cardinality);
    }
}
