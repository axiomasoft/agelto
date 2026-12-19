<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Screening;

use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\EstimateCardinality;

/** Замороженная часть контракта для чтения исторических ответов скрининга. */
final class ScreeningBaseRulesV1
{
    public const array RULES = [
        'document_type' => ['required'],
        'confidence' => ['required', 'numeric', 'between:0,1'],
        'summary' => ['required', 'string', 'min:1', 'max:1000'],
        'estimate_cardinality' => ['required'],
        'tags' => ['present', 'array', 'max:12'],
        'tags.*' => ['required', 'string', 'min:1', 'max:64'],
    ];

    public static function cardinalityError(AiDocumentType $type, EstimateCardinality $cardinality): ?string
    {
        if ($type === AiDocumentType::Estimate && $cardinality === EstimateCardinality::None) {
            return 'Screening estimate must have single, multiple, or unknown estimate cardinality.';
        }

        if ($type !== AiDocumentType::Estimate && in_array($cardinality, [EstimateCardinality::Single, EstimateCardinality::Multiple], strict: true)) {
            return 'Screening single or multiple estimate cardinality requires document_type=estimate.';
        }

        if ($type !== AiDocumentType::Unknown && $type !== AiDocumentType::Estimate && $cardinality !== EstimateCardinality::None) {
            return 'Known non-estimate screening types must have estimate_cardinality=none.';
        }

        return null;
    }
}
