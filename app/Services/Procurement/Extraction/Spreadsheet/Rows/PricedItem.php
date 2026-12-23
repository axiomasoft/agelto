<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

final readonly class PricedItem
{
    public function __construct(private RowClassifier $classifier) {}

    public function consume(EstimateRow $row, SheetState $state): bool
    {
        $columns = $row->sheet->columns;

        if ($row->ordinal === null && ! $row->isSubOrdinal
            && ($row->displayName === '' || ($row->rawCode === '' && ! $row->hasNumericData()))) {
            return false;
        }

        $hasCellFormulaError = $row->hasFormulaError();
        $hasUnparseableNumericCell = MappedCells::hasUnparseableTextInNumericColumns($row->cells, $columns, $row->sheet->formVariant);
        $qtyParsed = $row->quantity();
        $quantity = $qtyParsed['quantity'];
        $unit = $qtyParsed['unit'] ?? '';

        $unitPriceBase = $row->number($columns->unit_price_base);
        $unitPriceCurr = $row->number($columns->unit_price_curr);
        $totalPriceBase = $row->number($columns->total_price_base);
        $totalPriceCurr = $row->number($columns->total_price_curr);

        $rawCostCoeff = $row->cell($columns->cost_coefficients);
        $costCoeff = Column10SwapInspector::parseMultiplier($rawCostCoeff);
        $invalidCostCoeff = ! CellValue::isBlankOrDash($rawCostCoeff) && $costCoeff === null;

        $rawQtyCoeff = $row->cell($columns->qty_coefficients);
        $qtyCoeff = Column10SwapInspector::parseMultiplier($rawQtyCoeff);
        $invalidQtyCoeff = ! CellValue::isBlankOrDash($rawQtyCoeff) && $qtyCoeff === null;

        $rawIndex = $row->cell($columns->index_value);
        $indexValue = CellValue::number($rawIndex);
        $indexCode = $row->cell($columns->index_code);
        if ($indexCode === '' && $indexValue === null && $rawIndex !== '' && ! CellValue::isFormulaError($rawIndex)) {
            $indexCode = $rawIndex;
        }

        $rawLabor = $row->cell($columns->labor_hours);
        $laborHours = null;
        if ($rawLabor !== '') {
            $splitLabor = Column10SwapInspector::splitTwoStoryCell($rawLabor);
            $laborHours = $splitLabor['bottom'] ?? $splitLabor['top'];
        }

        $name = $row->displayName;
        $mdsBreakdown = null;
        $mdsRates = [];
        if ($row->sheet->formVariant === EstimateFormVariant::Mds8135_11Col) {
            $offset = $columns->position_no ?? 0;
            $col6 = $row->cell($offset + 5);
            $col7 = $row->cell($offset + 6);
            $compact = $columns->total_price_base === $offset + 6;
            $price = MappedCells::twoAmounts($row->cell($columns->unit_price_base));
            $unitPriceBase = $price['top'] ?? $unitPriceBase;
            if ($unit === '' && preg_match('/^(.+?)\s*\(((?:\d+\h*)?(?:м[²³23]?|шт\.?|кг|т|л|км|га|компл\.?|чел\.-ч|маш\.-ч))\)(?:\s*(?:НР|СП)\b.*)?$/isuD', $name, $parts)) {
                $name = trim($parts[1]);
                $unit = $parts[2];
            }
            // Одиночная напечатанная ставка не доказывает базовую ставку
            // и коэффициент. Для составных выражений сохраняем исходный текст.
            if ($name !== $row->displayName) {
                foreach (['НР' => 'nr_rate_applied', 'СП' => 'sp_rate_applied'] as $marker => $field) {
                    if (preg_match_all('/^\h*'.$marker.'\h*[:=]?\h*(\d+(?:[.,]\d+)?)\h*%\h*$/ium', $row->displayName, $matches) === 1
                        && preg_match_all('/\b'.$marker.'\b/iu', $row->displayName) === 1) {
                        $mdsRates[$field] = CellValue::number($matches[1][0]);
                    }
                }
            }
            $machineTotal = $row->cell($offset + ($compact ? 8 : 9));
            $emUnit = Column10SwapInspector::splitTwoStoryCell($row->sheet->mdsCols6And7Swapped ? $col7 : $col6);
            $emTotal = Column10SwapInspector::splitTwoStoryCell($machineTotal);
            $mdsBreakdown = [
                'unit_labor' => $compact ? ($price['bottom'] ?? null) : CellValue::number($row->sheet->mdsCols6And7Swapped ? $col6 : $col7),
                'unit_machines' => $emUnit['top'],
                'unit_machinist_salary' => $emUnit['bottom'],
                'total_labor' => $row->number($offset + ($compact ? 7 : 8)),
                'total_machines' => $emTotal['top'],
                'total_machinist_salary' => $emTotal['bottom'],
            ];
        }

        // «Замена» в имени позиции — вид работ («Замена оконных блоков»), а не вычет:
        // для позиций учитываем только явные маркеры исключения и отрицательные значения.
        $isDeductible = $this->classifier->matchesPatternGroup((string) preg_replace('/\bзамена\b/iu', ' ', $row->label), 'deductible_row')
            || ($quantity !== null && bccomp($quantity, '0', 6) < 0)
            || ($totalPriceCurr !== null && bccomp($totalPriceCurr, '0', 2) < 0)
            || ($totalPriceBase !== null && bccomp($totalPriceBase, '0', 2) < 0);

        if ($hasCellFormulaError || $hasUnparseableNumericCell || $invalidCostCoeff || $invalidQtyCoeff) {
            $state->reportAnomaly($row, match (true) {
                $hasCellFormulaError => 'formula_error',
                $invalidCostCoeff || $invalidQtyCoeff => 'invalid_multiplier',
                default => 'unparseable_numeric',
            });
        }

        $state->appendItem([
            'sheet' => $row->sheet->sheetName,
            'row' => $row->excelRow,
            'source_location' => $row->anchor,
            'row_type' => 'item',
            'section_index' => $state->currentSection,
            'subsection_index' => $state->currentSubsection,
            'num' => $row->rawPosNo,
            'estimate_position_no' => CellValue::nullableNonEmpty($row->cell($columns->estimate_position_no)),
            'code' => $row->rawCode,
            'name' => $name,
            'unit' => $unit,
            'quantity' => $quantity,
            'unit_price' => $unitPriceCurr ?? $unitPriceBase,
            'unit_price_base' => $unitPriceBase,
            'unit_price_curr' => $unitPriceCurr,
            'total_price_base' => $totalPriceBase,
            'total_price_curr' => $totalPriceCurr,
            'amount' => $totalPriceCurr ?? $totalPriceBase,
            'index_code' => $indexCode,
            'index_value' => $indexValue,
            'cost_coefficients' => $costCoeff,
            'cost_coefficients_raw' => $rawCostCoeff !== '' ? $rawCostCoeff : null,
            'labor_hours' => $laborHours,
            'is_deductible' => $isDeductible,
            'vor_formula' => CellValue::nullableNonEmpty($row->cell($columns->qty_formula)),
            'vor_project_link' => CellValue::nullableNonEmpty($row->cell($columns->vor_project_link)),
            'ks3_amounts' => null,
            'mds_breakdown' => $mdsBreakdown,
            ...$mdsRates,
            ...($name === $row->displayName ? [] : ['mds_source_name' => $row->displayName]),
            'resources' => [],
            'cost_elements' => [],
        ]);

        return true;
    }
}
