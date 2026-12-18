<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Enums\Procurement\Estimate\TotalKind;

/** Итоги листа в рублях. Информационные возвраты не уменьшают налоговую базу. */
final readonly class DeclaredSheetTotals
{
    /**
     * @param  numeric-string|null  $subtotalNoVat
     * @param  numeric-string|null  $inputVatComp
     * @param  numeric-string|null  $subtotalWithComp
     * @param  numeric-string|null  $vatAmount
     * @param  numeric-string|null  $vatRate
     * @param  numeric-string|null  $grandTotal
     * @param  list<numeric-string>  $grandTotals
     * @param  numeric-string  $additiveBeforeVat
     */
    private function __construct(
        public ?string $subtotalNoVat,
        public ?string $inputVatComp,
        public ?string $subtotalWithComp,
        public ?string $vatAmount,
        public ?string $vatRate,
        public ?string $grandTotal,
        public array $grandTotals,
        public string $additiveBeforeVat,
        public bool $hasUsnSignal,
        public bool $hasVatExemptSignal,
    ) {}

    /** @param array<string,mixed> $sheetData */
    public static function read(array $sheetData, ColumnMapperSheet $mappedSheet): self|SheetTaxResult
    {
        $totals = is_array($sheetData['totals'] ?? null) ? $sheetData['totals'] : [];
        $passport = $mappedSheet->passportMap();
        $unitScaleRub = $mappedSheet->unit_scale_rub;
        $sheetNumber = is_int($sheetData['sheet_number'] ?? null) ? $sheetData['sheet_number'] : 1;

        $subtotalNoVat = null;
        $inputVatComp = null;
        $subtotalWithComp = null;
        $vatAmount = null;
        $vatRate = null;
        $grandTotal = null;
        /** @var list<numeric-string> $grandTotals */
        $grandTotals = [];
        $additiveBeforeVat = '0.00';
        $hasUsnSignal = false;
        $hasVatExemptSignal = false;

        foreach ($totals as $idx => $total) {
            if (! is_array($total)) {
                continue;
            }
            $tKind = is_string($total['total_kind'] ?? null) ? $total['total_kind'] : 'other';
            $isSectionSubtotal = ($total['is_section_subtotal'] ?? false) === true;
            $rawAmount = is_string($total['amount'] ?? null) ? $total['amount'] : null;
            $formulaError = is_string($total['formula_error'] ?? null) ? $total['formula_error'] : null;
            $totalLocation = is_string($total['source_location'] ?? null)
                ? $total['source_location']
                : "sheet:{$sheetNumber}:row:".(is_int($total['row'] ?? null) ? $total['row'] : ($idx + 1));
            $amount = $rawAmount !== null ? SheetDecimal::scaleMoney($rawAmount, $unitScaleRub, SheetDecimal::MONEY_SCALE) : null;
            $labelLower = mb_strtolower(is_string($total['name'] ?? null) ? $total['name'] : '', 'UTF-8');

            if (str_contains($labelLower, 'усн') || str_contains($labelLower, 'упрощен')) {
                $hasUsnSignal = true;
            }
            if (str_contains($labelLower, 'без ндс') || str_contains($labelLower, 'ндс не облагается')) {
                $hasVatExemptSignal = true;
            }

            if ($tKind === TotalKind::ReturnableInformational->value) {
                // Informational only: never part of tax base or grand total verification
                continue;
            }

            if ($isSectionSubtotal) {
                continue;
            }

            // Missing numeric amount or formula error on critical summary total line indicates broken column mapping/formula
            if ($amount === null && ($formulaError !== null || in_array($tKind, [
                TotalKind::GrandTotal->value,
                TotalKind::SubtotalNoVat->value,
                TotalKind::Vat->value,
                TotalKind::InputVatCompensation->value,
                TotalKind::SubtotalWithCompensation->value,
            ], true))) {
                $reason = $formulaError !== null
                    ? "formula_error_in_total:{$tKind}:{$formulaError}:{$totalLocation}"
                    : "unparseable_total_amount:{$tKind}:{$totalLocation}";

                return new SheetTaxResult(
                    taxRegime: null,
                    vatRate: null,
                    compensationAmount: null,
                    totalAmount: null,
                    reason: $reason,
                    errorLocation: $totalLocation,
                );
            }

            if ($tKind === TotalKind::SubtotalNoVat->value) {
                $subtotalNoVat = $amount;
            } elseif ($tKind === TotalKind::InputVatCompensation->value) {
                $inputVatComp = $amount;
                $hasUsnSignal = true;
            } elseif ($tKind === TotalKind::SubtotalWithCompensation->value) {
                $subtotalWithComp = $amount;
                $hasUsnSignal = true;
            } elseif ($tKind === TotalKind::Vat->value) {
                $vatAmount = $amount;
                if (is_string($total['rate'] ?? null) && $total['rate'] !== '') {
                    $vatRate = SheetDecimal::roundScale($total['rate'], SheetDecimal::MONEY_SCALE);
                }
            } elseif ($tKind === TotalKind::GrandTotal->value) {
                $grandTotal = $amount;
                if ($amount !== null) {
                    $grandTotals[] = $amount;
                }
            } elseif ($amount !== null && in_array($tKind, [
                TotalKind::Limited->value,
                TotalKind::ContingencyReserve->value,
                TotalKind::Additional->value,
            ], true)) {
                $additiveBeforeVat = bcadd($additiveBeforeVat, $amount, SheetDecimal::MONEY_SCALE);
            }
        }

        // Check passport tax_regime hint if totals lacked explicit rate
        $passportTax = mb_strtolower($passport['tax_regime'] ?? '', 'UTF-8');
        if ($passportTax !== '') {
            if (str_contains($passportTax, 'усн') || str_contains($passportTax, 'упрощен')) {
                $hasUsnSignal = true;
            }
            // Паспорт может нести не только ставку НДС («УСН 6%», «УСН 15%»): такие
            // проценты не являются НДС и ломали бы проверку суммы налога и режим.
            if ($vatRate === null && preg_match_all('/(\d+(?:[.,]\d+)?)\s*%/u', $passportTax, $matches) > 0) {
                foreach ($matches[1] as $candidate) {
                    $rate = SheetDecimal::roundScale($candidate, SheetDecimal::MONEY_SCALE);
                    if ($rate !== null && in_array($rate, ['0.00', '5.00', '7.00', '10.00', '20.00', '22.00'], true)) {
                        $vatRate = $rate;

                        break;
                    }
                }
            }
            if (str_contains($passportTax, 'не облагается') || str_contains($passportTax, 'без ндс')) {
                $hasVatExemptSignal = true;
            }
        }

        return new self(
            subtotalNoVat: $subtotalNoVat,
            inputVatComp: $inputVatComp,
            subtotalWithComp: $subtotalWithComp,
            vatAmount: $vatAmount,
            vatRate: $vatRate,
            grandTotal: $grandTotal,
            grandTotals: $grandTotals,
            additiveBeforeVat: $additiveBeforeVat,
            hasUsnSignal: $hasUsnSignal,
            hasVatExemptSignal: $hasVatExemptSignal,
        );
    }
}
