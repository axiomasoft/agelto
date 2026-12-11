<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Output;

use ControLlm\Attributes\Description;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use Spatie\LaravelData\Data;

/**
 * ColumnMapperOutput v2 structured output contract (04 §3.2.3).
 * 100% OpenAI strict:true and Gemini 4 responseJsonSchema compatible.
 */
final class ColumnMapperOutput extends Data implements StructurallyValidatable
{
    /**
     * @param  ColumnMapperSheet[]  $sheets
     */
    public function __construct(
        #[Description('разметка колонок, диапазонов строк и реквизитов паспорта для каждого переданного листа книги.')]
        public array $sheets,
    ) {}

    public function sheetByName(string $sheetName): ?ColumnMapperSheet
    {
        $needle = mb_strtolower(trim($sheetName), 'UTF-8');

        foreach ($this->sheets as $sheet) {
            if ($sheet->sheet_name === $sheetName) {
                return $sheet;
            }
        }

        foreach ($this->sheets as $sheet) {
            if (mb_strtolower(trim($sheet->sheet_name), 'UTF-8') === $needle) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * @return list<ColumnMapperSheet>
     */
    public function estimateSheets(): array
    {
        return array_values(array_filter(
            $this->sheets,
            static fn (ColumnMapperSheet $sheet): bool => $sheet->is_estimate_sheet,
        ));
    }

    public function structuralError(): ?string
    {
        $seenNames = [];

        foreach ($this->sheets as $sheet) {
            if (($error = $sheet->structuralError()) !== null) {
                return $error;
            }

            $key = mb_strtolower(trim($sheet->sheet_name), 'UTF-8');
            if (isset($seenNames[$key])) {
                return "Duplicate sheet_name '{$sheet->sheet_name}' in column mapper output.";
            }
            $seenNames[$key] = true;
        }

        return null;
    }
}
