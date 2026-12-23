<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\Classification\RowClassifier;

final readonly class ItemResources
{
    public function __construct(private RowClassifier $classifier) {}

    public function costElement(EstimateRow $row, SheetState $state): bool
    {
        $columns = $row->sheet->columns;

        // Cost element (НР / СП / ФОТ) inside item or as summary total
        if ($row->ordinal === null && ! $row->isSubOrdinal
            && ($this->classifier->matchesPatternGroup($row->label, 'cost_element')
                || ($row->rawPosNo === '' && $this->classifier->matchesPatternGroup($row->rawName, 'cost_element')))) {
            $amountInfo = $row->totalAmount();
            $amount = $amountInfo['amount'];
            if ($state->hasActiveItem()) {
                $element = [
                    'row' => $row->excelRow,
                    'source_location' => $row->anchor,
                    'code' => $row->rawCode,
                    'name' => $row->title(),
                    'unit' => $row->rawUnit,
                    'quantity' => $row->number($columns->quantity),
                    'amount' => $amount,
                    'rate' => CellValue::extractPercent($row->title()),
                ];
                $item = $state->activeItem();
                $item['cost_elements'][] = $element;
                if ($row->sheet->estimateType === EstimateType::Act && isset($item['direct_costs_curr'])) {
                    $kind = match (true) {
                        preg_match('/^(?:НР|накладные\s+расходы)\b/iu', $row->rawName) === 1 || mb_strtoupper($row->rawCode) === 'НР' => 'nr_amount',
                        preg_match('/^(?:СП|сметная\s+прибыль)\b/iu', $row->rawName) === 1 || mb_strtoupper($row->rawCode) === 'СП' => 'sp_amount',
                        default => null,
                    };
                    if ($kind !== null) {
                        if ($amount === null || $row->hasFormulaError() || isset($item[$kind])) {
                            $state->reportAnomaly($row, 'ambiguous_cost_element');
                        } else {
                            $item[$kind] = $amount;
                        }
                    }
                }

                $item['resources'][] = [
                    'row' => $row->excelRow,
                    'source_location' => $row->anchor,
                    'resource_type' => $this->classifier->classifyResourceType($element['name'], $row->rawCode, $row->rawUnit)->value,
                    'code' => $row->rawCode,
                    'name' => $element['name'],
                    'unit' => $row->rawUnit,
                    'quantity' => $element['quantity'],
                    'price_base' => $row->number($columns->unit_price_base),
                    'price_curr' => $row->number($columns->unit_price_curr),
                    'amount' => $amount,
                    'index_code' => $row->cell($columns->index_code),
                    'index_value' => $row->number($columns->index_value),
                    'is_deductible' => $amount !== null && bccomp($amount, '0', 2) < 0,
                ];
                $state->updateItem($item);
            } else {
                $classified = $this->classifier->classifyTotalLabel($row->title(), $row->inTotalsBlock, $row->sheet->formVariant, $row->sheet->estimateType);
                $state->totals[] = [
                    'sheet' => $row->sheet->sheetName,
                    'row' => $row->excelRow,
                    'source_location' => $row->anchor,
                    'kind' => 'summary',
                    'total_kind' => $classified['total_kind']->value,
                    'rate' => $classified['rate'],
                    'name' => $row->title(),
                    'amount' => $amount,
                    'formula_error' => $amountInfo['formula_error'],
                    'section_index' => $state->currentSection,
                    'chapter_number' => null,
                    'ks3_amounts' => $row->ks3RowAmounts,
                    'is_section_subtotal' => false,
                ];
            }

            return true;
        }

        return false;
    }

    public function resource(EstimateRow $row, SheetState $state): bool
    {
        $columns = $row->sheet->columns;
        if ($row->sheet->estimateType === EstimateType::SummaryEstimate) {
            // Следующий объект или затрата не является ресурсом предыдущей сметы.
            return false;
        }

        // Строки ведомости с отдельными единицей и объёмом остаются работами,
        // даже когда на печати пропустили очередной номер.
        if (($row->sheet->estimateType === EstimateType::BillOfQuantities
                || $row->sheet->estimateType === EstimateType::DefectList
                || $row->sheet->formVariant === EstimateFormVariant::Vor301)
            && $row->rawPosNo === '' && $row->rawName !== '' && $row->rawUnit !== ''
            && ($row->quantity()['quantity'] !== null || $row->hasFormulaError())) {
            return false;
        }

        // Resource / Equipment / Deductible sub-row under current item (never swallows top-level integer ordinals!)
        // «N.k» — ресурс только под позицией N. В ВОР и коммерческих сметах «1.1, 1.2, 1.3» —
        // иерархическая нумерация самих позиций: без проверки префикса все позиции после
        // первой уходили в resources[] позиции 1.1. Позиция без номера сохраняет прежнее поведение.
        $parentNum = $state->hasActiveItem() ? trim($state->activeItem()['num']) : '';
        $parentPrefix = str_ends_with($parentNum, '.') ? $parentNum : $parentNum.'.';
        $isChildOrdinal = $row->isSubOrdinal
            && ! in_array($row->sheet->estimateType, [EstimateType::BillOfQuantities, EstimateType::DefectList], true)
            && $row->sheet->formVariant !== EstimateFormVariant::Vor301
            && ($parentNum === '' || str_starts_with($row->trimmedPosNo, $parentPrefix));
        $isResourceSubRow = $state->hasActiveItem()
            && $row->ordinal === null
            && (
                ($isChildOrdinal && ! preg_match('/^(?:ГЭСН|ФЕР|ТЕР)/iu', $row->rawCode))
                || ($row->sheet->rim && preg_match('/^(?:П\s*,\s*)?Н$/iuD', $row->trimmedPosNo)
                    && $row->rawCode !== '' && $row->rawName !== '' && ! preg_match('/^(?:ГЭСН|ФЕР|ТЕР)/iu', $row->rawCode))
                || (trim($row->rawPosNo) === '' && (
                    // В актах печатают и пустые статьи затрат. Они не продолжают название работы.
                    ($row->sheet->estimateType === EstimateType::Act
                        && preg_match('/^(?:в\s+т\.?\s*ч\.?\s*)?(?:ЗП|ОЗП|ЗПМ|ЭМ|МР|ОТ|ОТМ)$/iuD', trim($row->rawName)) === 1)
                    || $this->classifier->matchesPatternGroup($row->label, 'resource')
                    || $this->classifier->matchesPatternGroup($row->label, 'equipment_row')
                    || $this->classifier->matchesPatternGroup($row->label, 'deductible_row')
                    || ($row->rawCode !== '' && $row->displayName !== '')
                    || ($row->displayName !== '' && $row->hasNumericData())
                ))
            );

        if ($isResourceSubRow) {
            $resQty = $row->quantity();
            $resUnitBase = $row->number($columns->unit_price_base);
            if ($row->sheet->formVariant === EstimateFormVariant::Mds8135_11Col) {
                $resUnitBase = MappedCells::twoAmounts($row->cell($columns->unit_price_base))['top'] ?? $resUnitBase;
            }
            $resUnitCurr = $row->number($columns->unit_price_curr);
            $resTotalCurr = $row->number($columns->total_price_curr);
            $resTotalBase = $row->number($columns->total_price_base);
            $hasMappedTotalCol = $columns->total_price_curr !== null || $columns->total_price_base !== null;
            $resFormulaErr = $row->hasFormulaError();
            if ($resFormulaErr) {
                $state->reportAnomaly($row, 'formula_error_in_resource');
            }
            $resAmount = $resFormulaErr
                ? null
                : ($resTotalCurr ?? $resTotalBase ?? ($hasMappedTotalCol ? null : CellValue::lastNumber($row->cells)));
            $isDeductible = $this->classifier->matchesPatternGroup($row->label, 'deductible_row')
                || ($resQty['quantity'] !== null && bccomp($resQty['quantity'], '0', 6) < 0)
                || ($resAmount !== null && bccomp($resAmount, '0', 2) < 0);

            $item = $state->activeItem();
            // Учитываем отдельно только явно подчинённый ресурс в текущих ценах ниже ПЗ.
            // Состав самой расценки выше ПЗ уже включён в напечатанную сумму.
            if ($row->sheet->rim && $isChildOrdinal && $parentNum !== '' && isset($item['direct_costs_curr'])
                && ! $resFormulaErr && $resTotalCurr !== null) {
                $line = $item['row'];
                $state->resourcesAfterDirectCosts[$line] = bcadd($state->resourcesAfterDirectCosts[$line] ?? '0', $resTotalCurr, 6);
            }
            $item['resources'][] = [
                'row' => $row->excelRow,
                'source_location' => $row->anchor,
                'resource_type' => $this->classifier->classifyResourceType($row->displayName, $row->rawCode, $resQty['unit'] ?? '')->value,
                'code' => $row->rawCode,
                'name' => $row->displayName,
                'unit' => $resQty['unit'] ?? '',
                'quantity' => $resQty['quantity'],
                'price_base' => $resUnitBase,
                // Сумма за весь объём остаётся в amount, даже если нет цены за единицу.
                'price_curr' => $resUnitCurr,
                'amount' => $resAmount,
                'index_code' => $row->cell($columns->index_code),
                'index_value' => $row->number($columns->index_value),
                'is_deductible' => $isDeductible,
            ];
            $state->updateItem($item);

            return true;
        }

        return false;
    }

    public function continuation(EstimateRow $row, SheetState $state): bool
    {
        // Multi-line wrapped position name continuation (text ONLY in name column, all numbers/codes empty)
        if ($state->hasActiveItem()
            && $row->rawPosNo === ''
            && $row->rawCode === ''
            && $row->rawName !== ''
            && ! $row->hasNumericData()
            && ! $row->hasFormulaError()) {
            // Объединённая ячейка может повториться в графе единицы после развёртки сетки.
            $note = preg_match('/^примечани[ея](?:[.:№]|\s|$)/iu', $row->rawName) === 1;
            if ($row->rawUnit !== '' && (! $note || $row->rawUnit !== $row->rawName)) {
                return false;
            }
            $item = $state->activeItem();
            if ($note) {
                $item['notes'][] = ['source_location' => $row->anchor, 'text' => $row->rawName];
            } elseif (preg_match('/^(?:объ[её]м(?:\s+работ)?|количество|V)\s*[:=]\s*(.+)$/isuD', $row->rawName, $matches)
                && preg_match('/\d/', $matches[1])) {
                if ($item['vor_formula'] !== null && $item['vor_formula'] !== $matches[1]) {
                    $state->reportAnomaly($row, 'ambiguous_quantity_formula');

                    return true;
                }
                $item['vor_formula'] = $matches[1];
                $item['quantity_formula_anchor'] = $row->anchor;
            } else {
                $item['name'] = trim($item['name'].' '.$row->rawName);
            }
            $state->updateItem($item);

            return true;
        }

        return false;
    }
}
