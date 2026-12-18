<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;

final readonly class SpecialFormItems
{
    public function certificate(EstimateRow $row, SheetState $state): bool
    {
        // KS-3 summary_row MUST run BEFORE generic child-resource fallback so unnumbered named KS-3 rows
        // are never collapsed into parent + resource; reporting_period is required exclusively.
        if ($row->ks3RowAmounts !== null) {
            $fromStart = $row->ks3RowAmounts['since_start'];
            $ytd = $row->ks3RowAmounts['since_year_start'];
            $period = $row->ks3RowAmounts['reporting_period'];
            $hasKs3FormulaError = $row->hasFormulaError();
            if ($row->displayName !== '' && ($fromStart !== null || $ytd !== null || $period !== null || $hasKs3FormulaError)) {
                if ($hasKs3FormulaError || $period === null) {
                    $state->reportAnomaly($row, $hasKs3FormulaError ? 'formula_error_in_ks3_row' : 'missing_ks3_reporting_period');
                }
                $state->appendItem([
                    'sheet' => $row->sheet->sheetName,
                    'row' => $row->excelRow,
                    'source_location' => $row->anchor,
                    'row_type' => 'summary_row',
                    'section_index' => $state->currentSection,
                    'subsection_index' => $state->currentSubsection,
                    'num' => $row->rawPosNo,
                    'code' => $row->rawCode,
                    'name' => $row->displayName,
                    'unit' => $row->rawUnit,
                    'quantity' => null,
                    'unit_price' => null,
                    'unit_price_base' => null,
                    'unit_price_curr' => null,
                    'total_price_base' => null,
                    'total_price_curr' => $period,
                    'amount' => $period,
                    'index_code' => '',
                    'index_value' => null,
                    'cost_coefficients' => null,
                    'labor_hours' => null,
                    'is_deductible' => false,
                    'vor_formula' => null,
                    'vor_project_link' => null,
                    'ks3_amounts' => $row->ks3RowAmounts,
                    'resources' => [],
                    'cost_elements' => [],
                ]);

                return true;
            }
        }

        return false;
    }

    public function quantities(EstimateRow $row, SheetState $state): bool
    {
        $columns = $row->sheet->columns;

        // ВОР item (no price columns)
        if ($row->sheet->estimateType === EstimateType::BillOfQuantities || $row->sheet->formVariant === EstimateFormVariant::Vor301 || $row->sheet->estimateType === EstimateType::DefectList) {
            $qtyParsed = $row->quantity();
            $hasVorFormulaError = $row->hasFormulaError();
            if ($row->displayName !== '' && ($row->ordinal !== null || $row->isSubOrdinal || $qtyParsed['quantity'] !== null || $hasVorFormulaError)) {
                if ($hasVorFormulaError || $qtyParsed['quantity'] === null) {
                    $state->reportAnomaly($row, $hasVorFormulaError ? 'formula_error_in_vor_row' : 'missing_required_quantity');
                }
                $state->appendItem([
                    'sheet' => $row->sheet->sheetName,
                    'row' => $row->excelRow,
                    'source_location' => $row->anchor,
                    'row_type' => 'item',
                    'section_index' => $state->currentSection,
                    'subsection_index' => $state->currentSubsection,
                    'num' => $row->rawPosNo,
                    'code' => $row->rawCode,
                    'name' => $row->displayName,
                    'unit' => $qtyParsed['unit'] ?? '',
                    'quantity' => $qtyParsed['quantity'],
                    'unit_price' => null,
                    'unit_price_base' => null,
                    'unit_price_curr' => null,
                    'total_price_base' => null,
                    'total_price_curr' => null,
                    'amount' => null,
                    'index_code' => '',
                    'index_value' => null,
                    'cost_coefficients' => null,
                    'labor_hours' => null,
                    'is_deductible' => $qtyParsed['quantity'] !== null && bccomp($qtyParsed['quantity'], '0', 6) < 0,
                    'vor_formula' => CellValue::nullableNonEmpty($row->cell($columns->qty_formula)),
                    'vor_project_link' => CellValue::nullableNonEmpty($row->cell($columns->vor_project_link)),
                    'ks3_amounts' => null,
                    'resources' => [],
                    'cost_elements' => [],
                ]);

                return true;
            }
        }

        return false;
    }
}
