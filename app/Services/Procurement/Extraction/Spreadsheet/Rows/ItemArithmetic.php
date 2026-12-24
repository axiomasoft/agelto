<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Rows;

use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;

final readonly class ItemArithmetic
{
    /** @var numeric-string */
    private const string DEFAULT_LINE_TOLERANCE_RUB = '0.05';

    /** @var numeric-string */
    private const string DEFAULT_LINE_TOLERANCE_RATIO = '0.001';

    public function validate(SheetContext $sheet, SheetState $state): void
    {
        $formVariant = $sheet->formVariant;
        $estimateType = $sheet->estimateType;
        $sheetName = $sheet->sheetName;
        $unitScaleRub = $sheet->unitScaleRub;

        // К концу листа позиции закрыты даже без явного итога (следующей расценкой
        // или границей раздела). Только теперь отсутствие суммы является ошибкой.
        $alreadyInvalid = array_fill_keys($state->anomalousRanges, true);
        foreach ($state->items as $item) {
            if ($item['row_type'] !== 'item' || ! $estimateType->hasCostTotals() || $formVariant === EstimateFormVariant::Vor301 || isset($alreadyInvalid[$item['row']])) {
                continue;
            }
            $reason = $this->missingRequiredOperandsReason($formVariant, $estimateType, $item['quantity'], $item['total_price_base'], $item['total_price_curr']);
            $targets = [$item['total_price_curr']];
            if (isset($item['total_anchor'], $item['total_price_curr'])) {
                $additions = bcadd($item['nr_amount'] ?? '0', $item['sp_amount'] ?? '0', 6);
                $extra = $state->resourcesAfterDirectCosts[$item['row']] ?? null;
                if ($extra !== null) {
                    $additions = bcadd($additions, $extra, 6);
                }
                $pz = $item['direct_costs_curr'] ?? null;
                if ($pz !== null && ! $this->withinLineTolerance(bcadd($pz, $additions, 6), $item['total_price_curr'], $unitScaleRub)) {
                    $reason ??= 'arithmetic_mismatch';
                }
                // Графа цены единицы может относиться к прямым затратам или ко всей позиции.
                // Не теряем проверку количества, даже если итог вынесен на отдельную строку.
                if ($extra !== null || isset($item['nr_amount']) || isset($item['sp_amount'])) {
                    $targets[] = $pz ?? bcsub($item['total_price_curr'], $additions, 6);
                }
            }
            if (array_all($targets, fn (?string $target): bool => $this->isItemArithmeticAnomalous(
                $formVariant, $item['quantity'], $item['unit_price_base'], $item['unit_price_curr'],
                $item['cost_coefficients'], $item['index_value'], $item['total_price_base'], $target, $unitScaleRub,
            ))) {
                $reason ??= 'arithmetic_mismatch';
            }
            if ($reason !== null) {
                $state->anomalousRanges[] = $item['row'];
                $state->rowDiagnostics[] = ['sheet' => $sheetName, 'row' => $item['row'], 'source_location' => $item['source_location'], 'reason' => $reason];
            }
        }
        sort($state->anomalousRanges);
    }

    /**
     * Strict BCMath item arithmetic check per form variant (zero floats!).
     *
     * @param  numeric-string|null  $quantity
     * @param  numeric-string|null  $unitPriceBase
     * @param  numeric-string|null  $unitPriceCurr
     * @param  numeric-string|null  $costCoeff
     * @param  numeric-string|null  $indexValue
     * @param  numeric-string|null  $totalPriceBase
     * @param  numeric-string|null  $totalPriceCurr
     */
    private function isItemArithmeticAnomalous(
        ?EstimateFormVariant $formVariant,
        ?string $quantity,
        ?string $unitPriceBase,
        ?string $unitPriceCurr,
        ?string $costCoeff,
        ?string $indexValue,
        ?string $totalPriceBase,
        ?string $totalPriceCurr,
        int $unitScaleRub = 1,
    ): bool {
        $coeff = $costCoeff ?? '1';

        if ($formVariant === EstimateFormVariant::Bim421_12Col) {
            if ($quantity !== null && $unitPriceBase !== null && $totalPriceBase !== null) {
                $expectedBase = bcmul(bcmul($quantity, $unitPriceBase, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedBase, $totalPriceBase, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceBase))) {
                    return true;
                }
            }
            if ($totalPriceBase !== null && $indexValue !== null && $totalPriceCurr !== null) {
                $expectedCurr = bcmul($totalPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedCurr, $totalPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($unitPriceBase !== null && $indexValue !== null && $unitPriceCurr !== null) {
                $expectedUnitCurr = bcmul($unitPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedUnitCurr, $unitPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
                $expectedTotalCurr = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedTotalCurr, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                    return true;
                }
            }

            return false;
        }

        if ($formVariant === EstimateFormVariant::Rim421_12Col) {
            if ($unitPriceBase !== null && $indexValue !== null && $unitPriceCurr !== null) {
                $expectedUnitCurr = bcmul($unitPriceBase, $indexValue, 6);
                if (! $this->withinLineTolerance($expectedUnitCurr, $unitPriceCurr, $unitScaleRub)) {
                    return true;
                }
            }
            if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
                $expectedTotalCurr = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
                if (! $this->withinLineTolerance($expectedTotalCurr, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                    return true;
                }
            }

            return false;
        }

        // 11-col MDS, 10-col Resource, KS-2, commercial: check whichever (unit, total) pair is present
        if ($quantity !== null && $unitPriceCurr !== null && $totalPriceCurr !== null) {
            $expected = bcmul(bcmul($quantity, $unitPriceCurr, 6), $coeff, 6);
            if (! $this->withinLineTolerance($expected, $totalPriceCurr, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceCurr))) {
                return true;
            }
        }
        if ($quantity !== null && $unitPriceBase !== null && $totalPriceBase !== null) {
            $expected = bcmul(bcmul($quantity, $unitPriceBase, 6), $coeff, 6);
            if (! $this->withinLineTolerance($expected, $totalPriceBase, $unitScaleRub, $this->priceRoundingSlack($quantity, $coeff, $unitPriceBase))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     * @param  numeric-string|null  $roundingSlack
     */
    private function withinLineTolerance(string $expected, string $actual, int $unitScaleRub = 1, ?string $roundingSlack = null): bool
    {
        $scale = $unitScaleRub > 1 ? 6 : 4;
        $diff = bcsub($expected, $actual, $scale);
        if (bccomp($diff, '0', $scale) < 0) {
            $diff = bcsub('0', $diff, $scale);
        }

        $absExpected = bccomp($expected, '0', $scale) < 0 ? bcsub('0', $expected, $scale) : $expected;
        $relative = bcmul($absExpected, self::DEFAULT_LINE_TOLERANCE_RATIO, $scale);
        $absFloor = $unitScaleRub > 1
            ? bcdiv(self::DEFAULT_LINE_TOLERANCE_RUB, (string) $unitScaleRub, $scale)
            : self::DEFAULT_LINE_TOLERANCE_RUB;
        $tolerance = bccomp($relative, $absFloor, $scale) > 0
            ? $relative
            : $absFloor;
        if ($roundingSlack !== null && bccomp($roundingSlack, $tolerance, $scale) > 0) {
            $tolerance = $roundingSlack;
        }

        return bccomp($diff, $tolerance, $scale) <= 0;
    }

    /**
     * Погрешность итога от округления напечатанной цены за единицу.
     *
     * Цена в смете показана с округлением (обычно до копеек), а итог посчитан от точной:
     * 1500 × 0,37 (точно 0,3705) даёт расхождение 0,75 ₽ при допуске 0,1 % = 0,555 ₽.
     * Допускаем |кол-во × коэффициент| × половину последнего разряда цены.
     *
     * @param  numeric-string  $quantity
     * @param  numeric-string  $coeff
     * @param  numeric-string  $unitPrice
     * @return numeric-string
     */
    private function priceRoundingSlack(string $quantity, string $coeff, string $unitPrice): string
    {
        $fraction = explode('.', $unitPrice, 2)[1] ?? '';
        // Не грубее копейки: целая цена после нормализации («370.00» → «370») не должна
        // раздувать допуск до половины рубля на единицу количества.
        $digits = max(2, min(6, strlen(rtrim($fraction, '0'))));
        $halfUnit = bcdiv('0.5', bcpow('10', (string) $digits, 0), 7);
        $magnitude = bcmul($quantity, $coeff, 6);
        if (bccomp($magnitude, '0', 6) < 0) {
            $magnitude = bcsub('0', $magnitude, 6);
        }

        return bcmul($magnitude, $halfUnit, 6);
    }

    /**
     * @param  numeric-string|null  $quantity
     * @param  numeric-string|null  $totalPriceBase
     * @param  numeric-string|null  $totalPriceCurr
     */
    private function missingRequiredOperandsReason(
        ?EstimateFormVariant $formVariant,
        EstimateType $estimateType,
        ?string $quantity,
        ?string $totalPriceBase,
        ?string $totalPriceCurr,
    ): ?string {
        if (! $estimateType->hasCostTotals()) {
            return $quantity === null ? 'missing_required_quantity' : null;
        }

        if ($estimateType === EstimateType::SummaryCertificate || $formVariant === EstimateFormVariant::Ks3Okud0322001) {
            return null;
        }

        if (in_array($estimateType, [EstimateType::ObjectEstimate, EstimateType::SummaryEstimate], true)
            || in_array($formVariant, [EstimateFormVariant::ObjectEstimate301, EstimateFormVariant::SummaryEstimate301], true)) {
            return ($totalPriceCurr === null && $totalPriceBase === null) ? 'missing_required_line_total' : null;
        }

        if ($quantity === null) {
            return 'missing_required_quantity';
        }

        if (in_array($formVariant, [EstimateFormVariant::Rim421_12Col, EstimateFormVariant::Resource421_10Col, EstimateFormVariant::Ks2Okud0322005], true)) {
            return $totalPriceCurr === null ? 'missing_required_line_total' : null;
        }

        return ($totalPriceCurr === null && $totalPriceBase === null) ? 'missing_required_line_total' : null;
    }
}
