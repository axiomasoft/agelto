<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Prepare\Spreadsheet\Column10SwapInspector;

final readonly class RimCosts
{
    public function consume(EstimateRow $row, SheetState $state): bool
    {
        $columns = $row->sheet->columns;

        // В РИМ затраты и итог идут ниже расценки. Сворачиваем их до общих итогов,
        // иначе ПЗ попадает в подитоги сметы, а НР и СП повторно учитываются как ресурсы.
        // Концовка сметы/раздела («Итого прямые затраты по смете») сюда не относится: если
        // последняя позиция не закрыта «Всего по позиции», она бы поглотила итоги сметы.
        if ($row->sheet->rim && $state->hasActiveItem() && $row->ordinal === null && ! $row->isSubOrdinal && ! $row->inTotalsBlock
            && preg_match('/\bпо\s+(?:смете|(?:под)?разделу|главе|акту|объекту)\b/iu', $row->label) !== 1) {
            $title = trim($row->rawName !== '' ? $row->rawName : $row->label);
            // В выгрузках встречаются и код «НР» с названием вида работ в соседней
            // графе, и шифр норматива с названием «НР ...» в графе наименования.
            if (preg_match('/^(?:НР|СП|ФОТ|ПЗ)$/iuD', $row->rawCode)) {
                $title = $row->label;
            }
            $kind = match (true) {
                preg_match('/^(?:всего|итого)\s+по\s+позици[иею]\b/iu', $title) === 1 => 'total',
                preg_match('/^(?:(?:итого|всего)\s+)?(?:прямые\s+затраты|ПЗ)\b/iu', $title) === 1 => 'direct_costs',
                preg_match('/^(?:ФОТ|фонд\s+оплаты\s+труда)\b/iu', $title) === 1 => 'fot',
                preg_match('/^(?:НР|накладные\s+расходы)\b/iu', $title) === 1 => 'nr',
                preg_match('/^(?:СП|сметная\s+прибыль)\b/iu', $title) === 1 => 'sp',
                $row->rawCode === '' && $row->rawUnit === '' && $row->rawPosNo === ''
                    && preg_match('/^(?:в\s+т\.?\s*ч\.?\s*)?(?:ОТ|ОТм|ЭМ|ЗП|ЗПМ|МР)$/iuD', $title) === 1 => 'group',
                default => null,
            };
            if ($kind !== null) {
                $base = $row->number($columns->total_price_base);
                $curr = $row->number($columns->total_price_curr);
                $item = $state->activeItem();
                if ($kind === 'total') {
                    // Цена может занимать объединение «коэффициенты — всего».
                    // Восстанавливать её по соседнему числу без описи нельзя.
                    $total = $columns->total_price_curr;
                    $start = $total !== null ? ($row->mergeAnchors[$total] ?? null) : null;
                    if ($start !== null && $start === $columns->cost_coefficients && $row->cell($total) === '') {
                        $curr = $row->number($start);
                    }
                    $existing = $item['total_price_curr'];
                    if ($curr === null || $row->hasFormulaError()
                        || ($existing !== null && bccomp($existing, $curr, max(strlen($existing), strlen($curr))) !== 0)) {
                        $state->reportAnomaly($row, 'ambiguous_item_total');
                        $state->closeItem();

                        return true;
                    }
                    $item['total_anchor'] = $row->anchor;
                    $item['total_price_curr'] ??= $curr;
                    $item['total_price_base'] ??= $base;
                    $item['amount'] = $item['total_price_curr'];
                    $item['is_deductible'] = $item['is_deductible'] || bccomp($curr, '0', 2) < 0;
                } else {
                    $rate = CellValue::extractPercent($title);
                    $item['cost_elements'][] = ['row' => $row->excelRow, 'source_location' => $row->anchor, 'name' => $title, 'amount' => $curr, 'rate' => $rate];
                    // Все исходные строки остаются в cost_elements. Единственное
                    // поле позиции заполняем только из первой достоверной статьи.
                    $duplicate = match ($kind) {
                        'direct_costs' => array_key_exists('direct_costs_curr', $item),
                        'fot' => array_key_exists('fot_curr', $item),
                        'nr', 'sp' => array_key_exists($kind.'_amount', $item),
                        default => false,
                    };
                    if ($row->hasFormulaError()) {
                        $state->reportAnomaly($row, 'formula_error_in_cost_element');
                    } elseif ($duplicate) {
                        $state->reportAnomaly($row, 'ambiguous_cost_element');
                    } elseif ($kind === 'direct_costs') {
                        $item['direct_costs_base'] = $base;
                        $item['direct_costs_curr'] = $curr;
                    } elseif ($kind === 'fot') {
                        $item['fot_curr'] = $curr;
                    } elseif ($kind !== 'group') {
                        // В процентных строках графы количества задают норматив, коэффициент
                        // и применённую ставку. Сумму берём только из денежной графы.
                        $norm = $row->number($columns->qty_per_unit) ?? $rate;
                        $rawCoeff = $row->cell($columns->qty_coefficients);
                        $coeff = Column10SwapInspector::parseMultiplier($rawCoeff);
                        if ($coeff === null && ! CellValue::isBlankOrDash($rawCoeff)) {
                            $state->reportAnomaly($row, 'invalid_multiplier');
                            $state->updateItem($item);

                            return true;
                        }
                        $applied = $row->number($columns->quantity)
                            ?? ($norm !== null && $coeff !== null ? bcmul($norm, $coeff, 6) : $norm);
                        $item[$kind.'_rate_base'] = $norm;
                        $item[$kind.'_coeff'] = $coeff;
                        $item[$kind.'_rate_applied'] = $applied;
                        $item[$kind.'_amount'] = $curr;
                    }
                }
                $state->updateItem($item);
                if ($kind === 'total') {
                    $state->closeItem();
                }

                return true;
            }
        }

        return false;
    }
}
