<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;

final readonly class EstimateRow
{
    public string $rawPosNo;

    public string $rawName;

    public string $rawUnit;

    public string $rawCode;

    public string $label;

    public string $displayName;

    public bool $isSubOrdinal;

    public ?string $ordinal;

    public string $anchor;

    public string $trimmedPosNo;

    /** @var array{since_start: ?numeric-string, since_year_start: ?numeric-string, reporting_period: ?numeric-string}|null */
    public ?array $ks3RowAmounts;

    /**
     * @param  list<string>  $cells
     * @param  array<int,int>  $mergeAnchors  Последняя графа объединения → первая, с нуля.
     */
    public function __construct(
        public SheetContext $sheet,
        public int $excelRow,
        public array $cells,
        public bool $inTotalsBlock,
        public array $mergeAnchors = [],
    ) {
        $columns = $sheet->columns;
        $this->anchor = $sheet->anchor($excelRow);
        $this->rawPosNo = CellValue::cellAt($cells, $columns->position_no);
        $this->rawCode = CellValue::cellAt($cells, $columns->code);
        $this->rawName = CellValue::cellAt($cells, $columns->name);
        $this->rawUnit = CellValue::cellAt($cells, $columns->unit);

        // Classify hierarchical dotted sub-ordinals (1.1, 1.2) BEFORE decimal normalization
        // so resource sub-rows never get misparsed as top-level numeric ordinals.
        $this->trimmedPosNo = trim($this->rawPosNo);
        $this->isSubOrdinal = preg_match('/^\d+(?:\.\d+)+$/', $this->trimmedPosNo) === 1;
        $this->ordinal = $this->isSubOrdinal ? null : CellValue::number($this->rawPosNo);
        $this->label = $this->buildRowLabel($cells, $columns, $this->rawPosNo, $this->rawCode, $this->rawName);
        $this->displayName = $this->resolveDisplayName($this->rawName, $cells, $columns);

        $this->ks3RowAmounts = ($sheet->estimateType === EstimateType::SummaryCertificate || $sheet->formVariant === EstimateFormVariant::Ks3Okud0322001)
            ? [
                'since_start' => $this->number($columns->ks3_from_start),
                'since_year_start' => $this->number($columns->ks3_ytd),
                'reporting_period' => $this->number($columns->ks3_period),
            ]
            : null;
    }

    public function title(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->label;
    }

    public function cell(?int $column): string
    {
        return CellValue::cellAt($this->cells, $column);
    }

    /** @return numeric-string|null */
    public function number(?int $column): ?string
    {
        return CellValue::number($this->cell($column));
    }

    public function hasFormulaError(): bool
    {
        return MappedCells::hasFormulaErrorInMappedColumns($this->cells, $this->sheet->columns);
    }

    public function hasNumericData(): bool
    {
        return MappedCells::hasAnyNumericData($this->cells, $this->sheet->columns);
    }

    /** @return array{quantity: numeric-string|null, unit: ?string} */
    public function quantity(): array
    {
        return MappedCells::parseQuantityCell($this->cells, $this->sheet->columns, $this->sheet->formVariant, $this->rawUnit);
    }

    /** @return array{amount: numeric-string|null, formula_error: ?string} */
    public function totalAmount(): array
    {
        return MappedCells::extractTotalAmountInfo($this->cells, $this->sheet->columns, $this->sheet->formVariant, $this->sheet->estimateType);
    }

    /**
     * @param  list<string>  $cells
     */
    private function buildRowLabel(array $cells, ColumnMapperColumns $columns, string $posNo, string $code, string $name): string
    {
        $parts = array_filter([$posNo, $code, $name], static fn (string $v): bool => $v !== '');
        if ($parts !== []) {
            return implode(' ', $parts);
        }

        $fallback = [];
        foreach (array_slice($cells, 0, 5) as $cell) {
            if ($cell !== '' && CellValue::number($cell) === null) {
                $fallback[] = $cell;
            }
        }

        return implode(' ', $fallback);
    }

    /**
     * @param  list<string>  $cells
     */
    private function resolveDisplayName(string $rawName, array $cells, ColumnMapperColumns $columns): string
    {
        if ($rawName !== '') {
            return $rawName;
        }

        $excludedCols = array_filter([
            $columns->position_no,
            $columns->estimate_position_no,
            $columns->code,
            $columns->unit,
            $columns->qty_per_unit,
            $columns->qty_coefficients,
            $columns->quantity,
            $columns->qty_formula,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->cost_coefficients,
            $columns->index_code,
            $columns->index_value,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->labor_hours,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
            $columns->vor_project_link,
        ], static fn (?int $idx): bool => $idx !== null);

        foreach ($cells as $idx => $cell) {
            if ($cell !== '' && ! in_array($idx, $excludedCols, true) && CellValue::number($cell) === null && ! CellValue::isFormulaError($cell)) {
                return $cell;
            }
        }

        return '';
    }
}
