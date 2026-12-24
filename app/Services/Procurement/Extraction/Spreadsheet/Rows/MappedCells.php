<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

final readonly class MappedCells
{
    /**
     * @param  list<string>  $cells
     * @return array{quantity: numeric-string|null, unit: ?string}
     */
    public static function parseQuantityCell(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
        string $rawUnit,
    ): array {
        $rawQty = CellValue::cellAt($cells, $columns->quantity);

        // 11-column МДС 81-35 combined col 4 ("Количество и ед. изм.")
        if (($columns->quantity !== null && $columns->quantity === $columns->unit)
            || ($formVariant === EstimateFormVariant::Mds8135_11Col && $rawUnit !== '' && $rawQty === $rawUnit)) {
            return Column10SwapInspector::splitQuantityAndUnit($rawQty !== '' ? $rawQty : $rawUnit);
        }

        $quantity = CellValue::number($rawQty);
        if ($quantity === null && $rawQty !== '' && ! CellValue::isFormulaError($rawQty)) {
            $split = Column10SwapInspector::splitQuantityAndUnit($rawQty);
            if ($split['quantity'] !== null) {
                return [
                    'quantity' => $split['quantity'],
                    'unit' => $rawUnit !== '' ? $rawUnit : $split['unit'],
                ];
            }
        }

        return [
            'quantity' => $quantity,
            'unit' => $rawUnit !== '' ? $rawUnit : null,
        ];
    }

    /**
     * @param  list<string>  $cells
     * @return array{amount: numeric-string|null, formula_error: ?string}
     */
    public static function extractTotalAmountInfo(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant = null,
        ?EstimateType $estimateType = null,
    ): array {
        $isKs3 = $estimateType === EstimateType::SummaryCertificate
            || $formVariant === EstimateFormVariant::Ks3Okud0322001;

        if ($isKs3) {
            if ($columns->ks3_period === null) {
                // KS-3 reporting-period totals require ks3_period exclusively; never fall back to cumulative columns.
                return ['amount' => null, 'formula_error' => null];
            }

            $raw = CellValue::cellAt($cells, $columns->ks3_period);
            if (CellValue::isFormulaError($raw)) {
                return ['amount' => null, 'formula_error' => trim($raw)];
            }

            return ['amount' => CellValue::number($raw), 'formula_error' => null];
        }

        $mappedCols = array_values(array_filter([
            $columns->total_price_curr,
            $columns->total_price_base,
            $columns->ks3_period,
            $columns->ks3_from_start,
        ], static fn (?int $col): bool => $col !== null));

        if ($mappedCols !== []) {
            foreach ($mappedCols as $col) {
                $raw = CellValue::cellAt($cells, $col);
                if (CellValue::isFormulaError($raw)) {
                    return ['amount' => null, 'formula_error' => trim($raw)];
                }
            }

            foreach ($mappedCols as $col) {
                $val = CellValue::number(CellValue::cellAt($cells, $col));
                if ($val !== null) {
                    return ['amount' => $val, 'formula_error' => null];
                }
            }

            // NEVER fall back to lastNumber() when total columns are explicitly mapped.
            return ['amount' => null, 'formula_error' => null];
        }

        foreach ($cells as $cell) {
            if (CellValue::isFormulaError($cell)) {
                return ['amount' => null, 'formula_error' => trim($cell)];
            }
        }

        return ['amount' => CellValue::lastNumber($cells), 'formula_error' => null];
    }

    /**
     * @param  list<string>  $cells
     */
    public static function hasAnyNumericData(array $cells, ColumnMapperColumns $columns): bool
    {
        foreach ([
            $columns->quantity,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ] as $col) {
            if ($col === null) {
                continue;
            }
            $raw = CellValue::cellAt($cells, $col);
            if ($raw === '') {
                continue;
            }
            if (CellValue::number($raw) !== null) {
                return true;
            }
            if ($col === $columns->quantity && $columns->quantity === $columns->unit) {
                if (Column10SwapInspector::splitQuantityAndUnit($raw)['quantity'] !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $cells
     */
    public static function hasFormulaErrorInMappedColumns(array $cells, ColumnMapperColumns $columns): bool
    {
        foreach ([
            $columns->quantity,
            $columns->qty_per_unit,
            $columns->qty_coefficients,
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->cost_coefficients,
            $columns->index_value,
            $columns->total_price_base,
            $columns->total_price_curr,
            $columns->ks3_from_start,
            $columns->ks3_ytd,
            $columns->ks3_period,
        ] as $col) {
            if ($col !== null && CellValue::isFormulaError(CellValue::cellAt($cells, $col))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{top:numeric-string,bottom:numeric-string}|null */
    public static function twoAmounts(string $raw): ?array
    {
        $lines = preg_split('/\R/u', trim($raw));
        if (! is_array($lines) || count($lines) !== 2) {
            return null;
        }
        $top = CellValue::number($lines[0]);
        $bottom = CellValue::number($lines[1]);

        return $top !== null && $bottom !== null ? ['top' => $top, 'bottom' => $bottom] : null;
    }

    /**
     * Detects corrupted non-numeric text sitting in strict money/price/total columns.
     *
     * @param  list<string>  $cells
     */
    public static function hasUnparseableTextInNumericColumns(
        array $cells,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): bool {
        $strictNumericCols = [
            $columns->unit_price_base,
            $columns->unit_price_curr,
            $columns->total_price_base,
            $columns->total_price_curr,
        ];

        if ($columns->quantity !== null && $columns->quantity !== $columns->unit && $formVariant !== EstimateFormVariant::Mds8135_11Col) {
            $strictNumericCols[] = $columns->quantity;
        }

        foreach ($strictNumericCols as $col) {
            if ($col === null) {
                continue;
            }
            $raw = CellValue::cellAt($cells, $col);
            if ($raw === '' || $raw === '-' || $raw === '—' || $raw === '–') {
                continue;
            }
            if ($formVariant === EstimateFormVariant::Mds8135_11Col && $col === $columns->unit_price_base
                && self::twoAmounts($raw) !== null) {
                continue;
            }
            if (CellValue::number($raw) === null) {
                return true;
            }
        }

        return false;
    }
}
