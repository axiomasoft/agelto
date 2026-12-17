<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use ControLlm\Application\Validation\SemanticValidator;

/**
 * Semantic validation for Track 2a `column_mapper` v2 LLM responses.
 *
 * @implements SemanticValidator<ColumnMapperOutput>
 */
final readonly class ColumnMapperSemanticValidator implements SemanticValidator
{
    /** @return list<string> */
    public function errors(object $data): array
    {
        $errors = [];

        if ($data->sheets === []) {
            $errors[] = 'empty_required_output';

            return $errors;
        }

        if (($structural = $data->structuralError()) !== null) {
            $errors[] = 'structural:'.$structural;
        }

        foreach ($data->sheets as $sheet) {
            if (! $sheet->is_estimate_sheet) {
                continue;
            }

            if ($sheet->data_row_start === null && $sheet->header_row_end === null) {
                $errors[] = 'missing_row_bounds:'.$sheet->sheet_name;
            }

            // В РИМ итог часто находится ниже расценки. Без его графы парсер
            // не отличит незакрытую позицию от стоимости отдельных ресурсов.
            if ($sheet->form_variant === EstimateFormVariant::Rim421_12Col && $sheet->columns->total_price_curr === null) {
                $errors[] = 'missing_rim_total_column:'.$sheet->sheet_name;
            }
            if ($sheet->columns->name === null) {
                $errors[] = 'missing_name_column:'.$sheet->sheet_name;
            }
        }

        return array_values(array_unique($errors));
    }
}
