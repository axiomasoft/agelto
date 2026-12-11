<?php

declare(strict_types=1);

namespace App\Services\Procurement\Screening;

use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Screening\LegacyOptionalFieldsScreeningResult;
use App\Dto\Procurement\Ai\Screening\LegacyScreeningResult;
use App\Dto\Procurement\Ai\Screening\ScreeningResult;
use ControLlm\Application\Validation\SemanticValidator;
use Spatie\LaravelData\Data;

/** @implements SemanticValidator<ScreeningOutputV2|ScreeningResult|LegacyScreeningResult|LegacyOptionalFieldsScreeningResult> */
final class ScreeningSemanticValidator implements SemanticValidator
{
    public function errors(object $data): array
    {
        if (! $data instanceof Data) {
            return ['invalid_payload_type'];
        }
        $errors = [];
        if ($data->confidence < 0 || $data->confidence > 1 || ! is_finite($data->confidence)) {
            $errors[] = 'screening_confidence_out_of_bounds';
        }
        if (trim($data->summary) === '' || mb_strlen($data->summary) > 1000 || count($data->tags) > 12) {
            $errors[] = 'screening_text_out_of_bounds';
        }
        foreach ($data->tags as $tag) {
            if (trim($tag) === '' || mb_strlen($tag) > 64) {
                $errors[] = 'screening_tag_out_of_bounds';
            }
        }
        if ($data instanceof ScreeningOutputV2) {
            if (count($data->detected_signals) > 24) {
                $errors[] = 'screening_signal_out_of_bounds';
            }
            foreach ($data->detected_signals as $signal) {
                if (trim($signal) === '' || mb_strlen($signal) > 64) {
                    $errors[] = 'screening_signal_out_of_bounds';
                }
            }
        }
        if ($data->classification_note !== null && (trim($data->classification_note) === '' || mb_strlen($data->classification_note) > 500)) {
            $errors[] = 'screening_note_out_of_bounds';
        }
        if (($error = $data->structuralError()) !== null) {
            $errors[] = match (true) {
                str_contains($error, 'estimate_subtype') => 'screening_subtype_conflict',
                str_contains($error, 'is_estimate_candidate'),
                str_contains($error, 'estimate_form_variant'),
                str_contains($error, 'recommended_track') => 'screening_v2_metadata_conflict',
                default => 'screening_cardinality_conflict',
            };
        }

        return array_values(array_unique($errors));
    }
}
