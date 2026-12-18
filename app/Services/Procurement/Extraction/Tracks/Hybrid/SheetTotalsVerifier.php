<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Support\Numbers\DecimalNormalizer;

final readonly class SheetTotalsVerifier
{
    /** @var numeric-string */
    private const string TAX_TOLERANCE_MIN_RUB = '1.00';

    /** @var numeric-string */
    private const string TAX_TOLERANCE_RATIO = '0.01';

    /**
     * Verifies sheet totals and infers/validates 425-FZ (2026) 5 tax regimes strictly in BCMath.
     * Returnables (`returnable_informational`) are NEVER subtracted from subtotal, VAT base, or grand total.
     *
     * @param  array<string, mixed>  $sheetData
     */
    public function verify(array $sheetData, ColumnMapperSheet $mappedSheet): SheetTaxResult
    {
        $declared = DeclaredSheetTotals::read($sheetData, $mappedSheet);
        if ($declared instanceof SheetTaxResult) {
            return $declared;
        }

        $subtotalNoVat = $declared->subtotalNoVat;
        $inputVatComp = $declared->inputVatComp;
        $subtotalWithComp = $declared->subtotalWithComp;
        $vatAmount = $declared->vatAmount;
        $vatRate = $declared->vatRate;
        $grandTotal = $declared->grandTotal;

        // Verify USN compensation cascade: subtotal_no_vat + input_vat_compensation ≈ subtotal_with_compensation
        if ($subtotalNoVat !== null && $inputVatComp !== null && $subtotalWithComp !== null) {
            $expectedCompSub = bcadd($subtotalNoVat, $inputVatComp, SheetDecimal::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedCompSub, $subtotalWithComp)) {
                return new SheetTaxResult(
                    taxRegime: null,
                    vatRate: $vatRate,
                    compensationAmount: $inputVatComp,
                    totalAmount: $grandTotal ?? $subtotalWithComp,
                    reason: 'usn_compensation_subtotal_mismatch',
                );
            }
        }

        // Determine VAT base (for USN 5%/7% cascade: subtotal_with_compensation or subtotal_no_vat + comp; else subtotal_no_vat)
        $vatBase = $subtotalWithComp;
        if ($vatBase === null && $subtotalNoVat !== null) {
            $vatBase = $inputVatComp !== null
                ? bcadd($subtotalNoVat, $inputVatComp, SheetDecimal::MONEY_SCALE)
                : $subtotalNoVat;
        }

        // Verify base + VAT ≈ grand_total
        if ($vatBase !== null && $vatAmount !== null && $grandTotal !== null) {
            $expectedGrand = bcadd($vatBase, $vatAmount, SheetDecimal::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedGrand, $grandTotal)) {
                return new SheetTaxResult(
                    taxRegime: null,
                    vatRate: $vatRate,
                    compensationAmount: $inputVatComp,
                    totalAmount: $grandTotal,
                    reason: 'grand_total_vat_sum_mismatch',
                );
            }
        }

        // Verify VAT rate arithmetic when base, rate, and VAT amount are all known
        if ($vatBase !== null && $vatRate !== null && $vatAmount !== null && bccomp($vatRate, '0', 2) > 0) {
            $expectedVat = bcround(bcdiv(bcmul($vatBase, $vatRate, 6), '100', 6), SheetDecimal::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedVat, $vatAmount)) {
                return new SheetTaxResult(
                    taxRegime: null,
                    vatRate: $vatRate,
                    compensationAmount: $inputVatComp,
                    totalAmount: $grandTotal ?? $vatBase,
                    reason: 'vat_rate_amount_mismatch',
                );
            }
        }

        // Verify USN without output VAT: subtotal_no_vat + input_vat_compensation ≈ grand_total
        if ($vatAmount === null && $subtotalNoVat !== null && $inputVatComp !== null && $grandTotal !== null) {
            $expectedGrand = bcadd($subtotalNoVat, $inputVatComp, SheetDecimal::MONEY_SCALE);
            if (! $this->withinTaxTolerance($expectedGrand, $grandTotal)) {
                return new SheetTaxResult(
                    taxRegime: null,
                    vatRate: null,
                    compensationAmount: $inputVatComp,
                    totalAmount: $grandTotal,
                    reason: 'usn_grand_total_mismatch',
                );
            }
        }

        $taxRegime = $this->inferTaxRegime($vatRate, $declared->hasUsnSignal, $declared->hasVatExemptSignal || ($vatAmount === null && $grandTotal !== null && $subtotalNoVat !== null && bccomp($grandTotal, $subtotalNoVat, 2) === 0));
        $effectiveTotal = $grandTotal ?? $subtotalWithComp ?? $subtotalNoVat;

        // Always compute sum of item totals (scaled by unit_scale_rub BEFORE rounding) and reconcile
        // explicit subtotals/grand totals against item sums + identified adjustments/taxes.
        $estimateType = $mappedSheet->estimate_type ?? EstimateType::LocalEstimate;
        if ($estimateType->hasCostTotals()) {
            $itemsSum = $this->itemSum($sheetData, $mappedSheet->unit_scale_rub);
            if ($itemsSum !== null) {
                $itemsWithAdjustments = bcadd($itemsSum, $declared->additiveBeforeVat, SheetDecimal::MONEY_SCALE);

                if ($subtotalNoVat !== null) {
                    $matchesSubtotal = $this->withinTaxTolerance($itemsSum, $subtotalNoVat)
                        || (bccomp($declared->additiveBeforeVat, '0.00', 2) !== 0 && $this->withinTaxTolerance($itemsWithAdjustments, $subtotalNoVat));
                    if (! $matchesSubtotal) {
                        return new SheetTaxResult(
                            taxRegime: null,
                            vatRate: $vatRate,
                            compensationAmount: $inputVatComp,
                            totalAmount: $effectiveTotal,
                            reason: 'items_sum_subtotal_mismatch',
                        );
                    }
                }

                if ($subtotalWithComp !== null) {
                    $expectedWithComp = bcadd($itemsWithAdjustments, $inputVatComp ?? '0.00', SheetDecimal::MONEY_SCALE);
                    $matchesSubComp = $this->withinTaxTolerance($expectedWithComp, $subtotalWithComp)
                        || ($subtotalNoVat !== null
                            && $this->withinTaxTolerance(bcadd($subtotalNoVat, $inputVatComp ?? '0.00', SheetDecimal::MONEY_SCALE), $subtotalWithComp)
                            && ($this->withinTaxTolerance($itemsSum, $subtotalNoVat) || $this->withinTaxTolerance($itemsWithAdjustments, $subtotalNoVat)));
                    if (! $matchesSubComp) {
                        return new SheetTaxResult(
                            taxRegime: null,
                            vatRate: $vatRate,
                            compensationAmount: $inputVatComp,
                            totalAmount: $grandTotal ?? $subtotalWithComp,
                            reason: 'items_sum_subtotal_with_compensation_mismatch',
                        );
                    }
                }

                // Reconcile EVERY explicit grand total against items + applicable adjustments/taxes
                // INDEPENDENTLY of subtotal validation (subtotal=100 + item=100 + grand=9999 MUST fail!).
                if ($declared->grandTotals !== []) {
                    $expectedFromItems = $itemsWithAdjustments;
                    if ($inputVatComp !== null) {
                        $expectedFromItems = bcadd($expectedFromItems, $inputVatComp, SheetDecimal::MONEY_SCALE);
                    }
                    if ($vatAmount !== null) {
                        $expectedFromItems = bcadd($expectedFromItems, $vatAmount, SheetDecimal::MONEY_SCALE);
                    }
                    foreach ($declared->grandTotals as $declaredGrandTotal) {
                        if (! $this->withinTaxTolerance($expectedFromItems, $declaredGrandTotal)) {
                            return new SheetTaxResult(
                                taxRegime: null,
                                vatRate: $vatRate,
                                compensationAmount: $inputVatComp,
                                totalAmount: $declaredGrandTotal,
                                reason: 'items_sum_grand_total_mismatch',
                            );
                        }
                    }
                } elseif ($subtotalNoVat === null && $subtotalWithComp === null) {
                    $effectiveTotal = $itemsSum;
                }
            }
        }

        return new SheetTaxResult(
            taxRegime: $taxRegime,
            vatRate: $vatRate ?? $taxRegime?->vatRate(),
            compensationAmount: $inputVatComp,
            totalAmount: $effectiveTotal,
        );
    }

    /**
     * @param  numeric-string  $expected
     * @param  numeric-string  $actual
     */
    private function withinTaxTolerance(string $expected, string $actual): bool
    {
        $diff = bcsub($expected, $actual, SheetDecimal::MONEY_SCALE);
        if (bccomp($diff, '0', SheetDecimal::MONEY_SCALE) < 0) {
            $diff = bcsub('0', $diff, SheetDecimal::MONEY_SCALE);
        }

        $absActual = bccomp($actual, '0', SheetDecimal::MONEY_SCALE) < 0
            ? bcsub('0', $actual, SheetDecimal::MONEY_SCALE)
            : $actual;
        $relative = bcmul($absActual, self::TAX_TOLERANCE_RATIO, SheetDecimal::MONEY_SCALE);
        $tolerance = bccomp($relative, self::TAX_TOLERANCE_MIN_RUB, SheetDecimal::MONEY_SCALE) > 0
            ? $relative
            : self::TAX_TOLERANCE_MIN_RUB;

        return bccomp($diff, $tolerance, SheetDecimal::MONEY_SCALE) <= 0;
    }

    private function inferTaxRegime(?string $vatRate, bool $hasUsnSignal, bool $hasVatExemptSignal): ?TaxRegime
    {
        if ($vatRate !== null && ($norm = DecimalNormalizer::normalize($vatRate, allowLeadingDot: true)) !== null) {
            if (bccomp($norm, '22', 2) === 0) {
                return TaxRegime::OsnoVat22;
            }
            if (bccomp($norm, '20', 2) === 0) {
                return TaxRegime::TransitionalVat20;
            }
            if (bccomp($norm, '10', 2) === 0) {
                return TaxRegime::ReducedVat10;
            }
            if (bccomp($norm, '5', 2) === 0) {
                return TaxRegime::UsnVat5;
            }
            if (bccomp($norm, '7', 2) === 0) {
                return TaxRegime::UsnVat7;
            }
            if (bccomp($norm, '0', 2) === 0) {
                return $hasUsnSignal ? TaxRegime::UsnNoVatCompensation : TaxRegime::VatExemptNoCompensation;
            }
        }

        if ($hasUsnSignal) {
            return TaxRegime::UsnNoVatCompensation;
        }

        if ($hasVatExemptSignal) {
            return TaxRegime::VatExemptNoCompensation;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $sheetData
     * @return numeric-string|null
     */
    private function itemSum(array $sheetData, int $unitScaleRub): ?string
    {
        $itemsCurrSum = '0.00';
        $hasAnyCurr = false;
        $itemsBaseSum = '0.00';
        $hasAnyBase = false;
        $items = is_array($sheetData['items'] ?? null) ? $sheetData['items'] : [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (is_string($item['total_price_curr'] ?? null)
                && ($scaledCurr = SheetDecimal::scaleMoney($item['total_price_curr'], $unitScaleRub, SheetDecimal::MONEY_SCALE)) !== null) {
                $itemsCurrSum = bcadd($itemsCurrSum, $scaledCurr, SheetDecimal::MONEY_SCALE);
                $hasAnyCurr = true;
            }
            if (is_string($item['total_price_base'] ?? null)
                && ($scaledBase = SheetDecimal::scaleMoney($item['total_price_base'], $unitScaleRub, SheetDecimal::MONEY_SCALE)) !== null) {
                $itemsBaseSum = bcadd($itemsBaseSum, $scaledBase, SheetDecimal::MONEY_SCALE);
                $hasAnyBase = true;
            }
        }

        return $hasAnyCurr ? $itemsCurrSum : ($hasAnyBase ? $itemsBaseSum : null);
    }
}
