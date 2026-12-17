<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Arithmetic\NrSpVerifier;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Tax\TaxRegimeResolver;
use App\Services\Procurement\Extraction\Verification\Tax\VatVerifier;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 * @phpstan-import-type FooterComponents from ClassifiedTotals
 */
final readonly class TotalsVerifier
{
    /**
     * Уровень 3: приоритетный поиск итога (словарь `estimate_total_labels`), масштаб `×1000`,
     * исключение возвратных сумм и полная матрица ВСЕХ 5 налоговых режимов 2026 (ФЗ № 425-ФЗ).
     *
     * @param  list<VerifiableRow>  $rows
     * @param  array<string, list<string>>  $aliases
     * @param  VerifierConfig  $cfg
     */
    public static function verify(
        VerifiableEstimate $estimate,
        array $rows,
        ?CalcMethod $calcMethod,
        array $aliases,
        array $cfg,
        VerificationAccumulator $out,
    ): void {
        $coverage = CostCoverageVerifier::fromRows($rows);
        $itemSum = $coverage->itemSum;
        $hasItemsWithPrice = $coverage->hasItemsWithPrice;
        $footer = ClassifiedTotals::fromNodes($estimate->totals, $aliases);
        $declaredCompRaw = $footer->compensationLine !== null
            ? EstimateBcMath::parse($footer->compensationLine->value)
            : EstimateBcMath::parse($estimate->passport->inputVatCompensationAmount);
        $components = self::compensationComponents($footer->components, $declaredCompRaw, $rows);

        $resolvedTotalNode = $footer->authoritativeTotal();
        $resolvedGrandTotal = $resolvedTotalNode !== null ? EstimateBcMath::parse($resolvedTotalNode->value) : EstimateBcMath::parse($estimate->totalAmount);
        if ($resolvedGrandTotal !== null) {
            $resolvedGrandTotal = EstimateBcMath::roundMoney($resolvedGrandTotal);
        }

        $scaleThousandDetected = false;
        $computedGrandTotal = $hasItemsWithPrice ? $itemSum : null;
        $grandTotalDelta = null;

        // Compare item sum against pre-tax subtotal (or resolved total / header totalAmount when no VAT/compensation lines exist).
        $preTaxTargetNode = $footer->subtotalNoVatLine
            ?? (($footer->vatLines === [] && $footer->compensationLine === null) ? ($footer->grandTotalLine ?? $footer->legacyTotalLine) : null);

        $preTaxValueRaw = $preTaxTargetNode?->value;
        $preTaxLabel = $preTaxTargetNode !== null ? $preTaxTargetNode->label : 'Итого по смете (header total_amount)';
        if ($preTaxValueRaw === null
            && $preTaxTargetNode === null
            && $footer->vatLines === []
            && $footer->compensationLine === null
            && $footer->grandTotalLine === null
            && $footer->legacyTotalLine === null
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && $estimate->totalAmount !== null
        ) {
            $preTaxValueRaw = $estimate->totalAmount;
        }

        if ($hasItemsWithPrice && $preTaxValueRaw !== null) {
            $declaredPreTax = EstimateBcMath::parse($preTaxValueRaw);
            if ($declaredPreTax !== null) {
                $declaredPreTax = EstimateBcMath::roundMoney($declaredPreTax);
                $tol = RoundingPolicy::totalTolerance($declaredPreTax, count($rows), $cfg);

                if (! EstimateBcMath::withinTolerance($itemSum, $declaredPreTax, $tol, EstimateBcMath::MONEY_PRECISION)) {
                    // Check ×1000 scale ONLY when passport does not forbid it (unitScaleRub === 1000).
                    $scaledDiv = EstimateBcMath::roundMoney(EstimateBcMath::div($itemSum, '1000'));
                    $scaledMul = EstimateBcMath::roundMoney(EstimateBcMath::mul($itemSum, '1000'));
                    $tolThousand = EstimateBcMath::max('0.05', EstimateBcMath::mul(EstimateBcMath::abs($declaredPreTax), $cfg['section_tolerance_pct']));

                    if ($estimate->passport->unitScaleRub === 1000
                        && (EstimateBcMath::withinTolerance($scaledDiv, $declaredPreTax, $tolThousand, EstimateBcMath::MONEY_PRECISION)
                            || EstimateBcMath::withinTolerance($scaledMul, $declaredPreTax, $tolThousand, EstimateBcMath::MONEY_PRECISION))
                    ) {
                        $scaleThousandDetected = true;
                        $out->record(new VerificationDiagnostic(
                            code: 'scale_thousand_detected',
                            level: 3,
                            severity: 'info',
                            message: "Обнаружен масштаб тыс. руб. (×1000): сумма позиций {$itemSum} соответствует итогу {$declaredPreTax} тыс. руб.",
                            expected: $scaledDiv,
                            actual: $declaredPreTax,
                            nonReaskable: true,
                        ));
                    } else {
                        $delta = EstimateBcMath::sub($declaredPreTax, $itemSum, EstimateBcMath::MONEY_PRECISION);
                        $grandTotalDelta = $delta;
                        $msg = "итог: сумма позиций {$itemSum} ≠ «{$preTaxLabel}» {$declaredPreTax} (best-effort сверка)";
                        $out->record(new VerificationDiagnostic(
                            code: 'grand_total_mismatch',
                            level: 3,
                            severity: 'error',
                            message: $msg,
                            expected: $itemSum,
                            actual: $declaredPreTax,
                            delta: $delta,
                        ));
                    }
                }
            }
        }

        $coverage->verify($estimate, $calcMethod, $footer, $preTaxValueRaw, $resolvedGrandTotal, $declaredCompRaw, $scaleThousandDetected, $out);

        if ($resolvedTotalNode !== null
            && $resolvedGrandTotal !== null
            && ! $scaleThousandDetected
            && $estimate->passport->estimateType !== EstimateType::SummaryCertificate
            && $estimate->totalAmount !== null
        ) {
            $headerTotal = EstimateBcMath::parse($estimate->totalAmount);
            if ($headerTotal !== null) {
                $headerTotal = EstimateBcMath::roundMoney($headerTotal);
                $headerTol = RoundingPolicy::totalTolerance($resolvedGrandTotal, count($rows), $cfg);
                if (! EstimateBcMath::withinTolerance($headerTotal, $resolvedGrandTotal, $headerTol, EstimateBcMath::MONEY_PRECISION)) {
                    $delta = EstimateBcMath::sub($headerTotal, $resolvedGrandTotal, EstimateBcMath::MONEY_PRECISION);
                    $grandTotalDelta ??= $delta;
                    $out->record(new VerificationDiagnostic(
                        code: 'grand_total_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "итог в заголовке (total_amount={$headerTotal}) ≠ итоговой строке сметы ({$resolvedGrandTotal}).",
                        expected: $resolvedGrandTotal,
                        actual: $headerTotal,
                        delta: $delta,
                    ));
                }
            }
        }

        ReturnableVerifier::verify($footer, $resolvedGrandTotal, $cfg, $out);

        // Fill missing footer component aggregates from rows if present (enables USN compensation check from row data too).
        $components = self::backfillComponentsFromRows($components, $rows);

        self::verifyFooterRates($footer, $components, $cfg, $out);

        // Tax regime classification and verification across ALL 5 regimes of 425-FZ 2026!
        $detectedRegime = TaxRegimeResolver::resolve($estimate->passport, $footer->vatLines, $footer->compensationLine);

        if ($detectedRegime !== null && ($footer->vatLines !== [] || $footer->compensationLine !== null || $footer->grandTotalLine !== null)) {
            $taxSummary = VatVerifier::verify(
                regime: $detectedRegime,
                passport: $estimate->passport,
                calcMethod: $calcMethod,
                footer: $footer,
                components: $components,
                fallbackSubtotal: $hasItemsWithPrice ? $itemSum : null,
                cfg: $cfg,
                out: $out,
            );
            if ($taxSummary['computed_grand_total'] !== null) {
                $computedGrandTotal = $taxSummary['computed_grand_total'];
            }
            if ($taxSummary['delta'] !== null) {
                $grandTotalDelta = $taxSummary['delta'];
            }
        }

        $out->scaleThousandDetected = $scaleThousandDetected;
        $out->detectedTaxRegime = $detectedRegime;
        $out->resolvedGrandTotal = $resolvedGrandTotal;
        $out->computedGrandTotal = $computedGrandTotal;
        $out->grandTotalDelta = $grandTotalDelta;
    }

    /**
     * @param  FooterComponents  $components
     * @param  VerifierConfig  $cfg
     */
    private static function verifyFooterRates(ClassifiedTotals $footer, array $components, array $cfg, VerificationAccumulator $out): void
    {
        $fot = EstimateBcMath::add($components['labor'] ?? '0.00', $components['machinist_salary'] ?? '0.00', 2);
        if (bccomp($fot, '0', 2) <= 0) {
            return;
        }

        foreach (['nr' => $footer->overheadNode, 'sp' => $footer->profitNode] as $kind => $node) {
            if ($node === null || $node->rate === null || ($value = EstimateBcMath::parse($node->value)) === null) {
                continue;
            }

            NrSpVerifier::verifyLine(
                kind: $kind,
                rowIndex: 0,
                base: $fot,
                rateBase: $node->rate,
                coeff: null,
                rateApplied: $node->rate,
                declaredAmount: EstimateBcMath::roundMoney($value),
                cfg: $cfg,
                out: $out,
            );
        }
    }

    /**
     * При явно нулевой компенсации проверяем её базу даже при частично заполненных итогах.
     *
     * @param  FooterComponents  $components
     * @param  numeric-string|null  $declaredCompRaw
     * @param  list<VerifiableRow>  $rows
     * @return FooterComponents
     */
    private static function compensationComponents(array $components, ?string $declaredCompRaw, array $rows): array
    {
        $isZeroCompensation = $declaredCompRaw !== null && bccomp(EstimateBcMath::roundMoney($declaredCompRaw), '0', 2) === 0;
        $hasFooterMaterials = $components['materials'] !== null;
        $hasFooterMachines = $components['machines'] !== null;
        $hasFooterOverhead = $components['overhead'] !== null;
        $hasFooterProfit = $components['profit'] !== null;
        if ($isZeroCompensation) {
            foreach ($rows as $row) {
                if ($row->rowType !== RowType::Item || TotalClassifier::isReturnableLabel($row->name)) {
                    continue;
                }
                if (! $hasFooterMaterials && $row->matCurr !== null && ($m = EstimateBcMath::parse($row->matCurr)) !== null) {
                    $components['materials'] = EstimateBcMath::add($components['materials'] ?? '0.00', EstimateBcMath::roundMoney($m), 2);
                }
                if (! $hasFooterMachines && $row->emCurr !== null && ($em = EstimateBcMath::parse($row->emCurr)) !== null) {
                    $components['machines'] = EstimateBcMath::add($components['machines'] ?? '0.00', EstimateBcMath::roundMoney($em), 2);
                }
                if (! $hasFooterOverhead && $row->nrAmount !== null && ($nr = EstimateBcMath::parse($row->nrAmount)) !== null) {
                    $components['overhead'] = EstimateBcMath::add($components['overhead'] ?? '0.00', EstimateBcMath::roundMoney($nr), 2);
                }
                if (! $hasFooterProfit && $row->spAmount !== null && ($sp = EstimateBcMath::parse($row->spAmount)) !== null) {
                    $components['profit'] = EstimateBcMath::add($components['profit'] ?? '0.00', EstimateBcMath::roundMoney($sp), 2);
                }
            }
        }

        return $components;
    }

    /**
     * @param  FooterComponents  $components
     * @param  list<VerifiableRow>  $rows
     * @return FooterComponents
     */
    private static function backfillComponentsFromRows(array $components, array $rows): array
    {
        if ($components['materials'] !== null
            || $components['machines'] !== null
            || $components['equipment'] !== null
            || $components['overhead'] !== null
            || $components['profit'] !== null
        ) {
            return $components;
        }

        $rowSums = [
            'labor' => '0.00',
            'machinist_salary' => '0.00',
            'machines' => '0.00',
            'materials' => '0.00',
            'equipment' => '0.00',
            'overhead' => '0.00',
            'profit' => '0.00',
        ];
        $hasAny = false;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }
            foreach ([
                'labor' => $row->ozpCurr,
                'machinist_salary' => $row->zpmCurr,
                'machines' => $row->emCurr,
                'materials' => $row->matCurr,
                'overhead' => $row->nrAmount,
                'profit' => $row->spAmount,
            ] as $key => $raw) {
                $val = EstimateBcMath::parse($raw);
                if ($val !== null) {
                    $rowSums[$key] = EstimateBcMath::add($rowSums[$key], EstimateBcMath::roundMoney($val), 2);
                    $hasAny = true;
                }
            }
            if (($row->isEquipment === true || $row->equipmentTransportCost !== null || $row->equipmentZsrCost !== null) && $row->totalPriceCurr !== null) {
                $eqVal = EstimateBcMath::parse($row->totalPriceCurr);
                if ($eqVal !== null) {
                    $rowSums['equipment'] = EstimateBcMath::add($rowSums['equipment'], EstimateBcMath::roundMoney($eqVal), 2);
                    $hasAny = true;
                }
            }
        }

        if (! $hasAny) {
            return $components;
        }

        foreach ($rowSums as $key => $val) {
            $components[$key] ??= $val;
        }

        return $components;
    }
}
