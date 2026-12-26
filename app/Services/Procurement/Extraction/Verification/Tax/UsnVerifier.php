<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Tax;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Totals\ClassifiedTotals;
use App\Services\Procurement\Extraction\Verification\Totals\ReturnableVerifier;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 * @phpstan-import-type FooterComponents from ClassifiedTotals
 */
final readonly class UsnVerifier
{
    /**
     * @param  FooterComponents  $components
     * @param  VerifierConfig  $cfg
     * @param  numeric-string  $subtotal
     * @param  numeric-string|null  $declaredGrand
     * @param  numeric-string|null  $returnableVal
     * @param  numeric-string  $tol
     * @return array{computed_grand_total: numeric-string, delta: ?numeric-string}
     */
    public static function verify(
        TaxRegime $regime,
        VerifiablePassport $passport,
        ?CalcMethod $calcMethod,
        ClassifiedTotals $footer,
        array $components,
        array $cfg,
        string $subtotal,
        ?string $declaredGrand,
        ?string $returnableVal,
        string $tol,
        VerificationAccumulator $out,
    ): array {
        $delta = null;
        // Regime 4 (USN exempt + input VAT compensation) AND Regime 5 (USN 5% / 7% with cascade!).
        $declaredComp = $footer->compensationLine !== null
            ? EstimateBcMath::parse($footer->compensationLine->value)
            : EstimateBcMath::parse($passport->inputVatCompensationAmount);
        $effectiveComp = $declaredComp !== null ? EstimateBcMath::roundMoney($declaredComp) : '0.00';
        $cascadeComp = $effectiveComp;

        // Verify compensation formula whenever components (MAT / EM / OB / NR / SP) are provided (including zero declared compensation!).
        $hasCompComponents = $components['materials'] !== null
            || $components['machines'] !== null
            || $components['equipment'] !== null
            || $components['overhead'] !== null
            || $components['profit'] !== null;

        if ($hasCompComponents && $declaredComp !== null) {
            $bComp = UsnCalculator::computeUsnCompensationBase(
                materials: $components['materials'] ?? '0.00',
                machines: $components['machines'] ?? '0.00',
                machinistSalary: $components['machinist_salary'] ?? '0.00',
                equipment: $components['equipment'] ?? '0.00',
                overhead: $components['overhead'] ?? '0.00',
                profit: $components['profit'] ?? '0.00',
                calcMethod: $calcMethod ?? CalcMethod::BaseIndex,
                nrShareOverride: $cfg['usn_compensation_nr_share'],
                spShareOverride: $cfg['usn_compensation_sp_share'],
            );

            $inRatePrimary = $cfg['usn_input_vat_rate'];
            $expectedComp22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bComp, $inRatePrimary));
            $expectedComp20 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bComp, '0.20'));

            $compMatches = EstimateBcMath::withinTolerance($expectedComp22, $effectiveComp, $tol, 2)
                || EstimateBcMath::withinTolerance($expectedComp20, $effectiveComp, $tol, 2);

            if (! $compMatches) {
                $cascadeComp = $expectedComp22;
                $fot = EstimateBcMath::add($components['labor'] ?? '0.00', $components['machinist_salary'] ?? '0.00', 2);
                $bCompWithFot = EstimateBcMath::add($bComp, $fot, 2);
                $wrongWithFot22 = EstimateBcMath::roundMoney(EstimateBcMath::mul($bCompWithFot, $inRatePrimary));
                $fotIncluded = bccomp($fot, '0', 2) > 0
                    && EstimateBcMath::withinTolerance($wrongWithFot22, $effectiveComp, $tol, 2);

                $out->record(new VerificationDiagnostic(
                    code: 'usn_compensation_mismatch',
                    level: 3,
                    severity: 'error',
                    message: $fotIncluded
                        ? "Компенсация входного НДС при УСН ошибочно включает ФОТ ({$fot}): получено {$effectiveComp}, ожидалось {$expectedComp22} (база {$bComp})."
                        : "Компенсация входного НДС при УСН: от базы {$bComp} ожидалось {$expectedComp22} (22%) ≠ {$effectiveComp}.",
                    expected: $expectedComp22,
                    actual: $effectiveComp,
                    delta: EstimateBcMath::sub($effectiveComp, $expectedComp22, 2),
                    context: ['compensation_base' => $bComp],
                ));
            }
        }

        if ($regime === TaxRegime::UsnNoVatCompensation) {
            foreach ($footer->vatLines as $entry) {
                $vVal = EstimateBcMath::parse($entry['node']->value);
                if ($vVal !== null && ! EstimateBcMath::withinTolerance('0.00', $vVal, $tol, 2)) {
                    $out->record(new VerificationDiagnostic(
                        code: 'vat_arithmetic_mismatch',
                        level: 3,
                        severity: 'error',
                        message: "УСН без выходного НДС: строка «{$entry['node']->label}» должна быть 0.00 ≠ {$vVal}.",
                        expected: '0.00',
                        actual: $vVal,
                        delta: $vVal,
                    ));
                }
            }
            $expectedTotal = EstimateBcMath::roundMoney(EstimateBcMath::add($subtotal, $cascadeComp));
            if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($expectedTotal, $declaredGrand, $tol, 2)) {
                ReturnableVerifier::checkReturnableDeductedFromTotal($expectedTotal, $declaredGrand, $returnableVal, $tol, $out);
                $delta = EstimateBcMath::sub($declaredGrand, $expectedTotal, 2);
                $out->record(new VerificationDiagnostic(
                    code: 'usn_compensation_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "УСН без выходного НДС: S ({$subtotal}) + K_НДС ({$cascadeComp}) = {$expectedTotal} ≠ {$declaredGrand}.",
                    expected: $expectedTotal,
                    actual: $declaredGrand,
                    delta: $delta,
                ));
            }

            return ['computed_grand_total' => $expectedTotal, 'delta' => $delta];
        }

        // Regime 5: USN 5% / 7% with CASCADE (`B = S + K_НДС`, `V_УСН = bcround(B * r, 2)`, `T = B + V_УСН`).
        $cascade = UsnCalculator::computeUsnTaxCascade($subtotal, $cascadeComp, $regime);
        $rateFrac = $regime === TaxRegime::UsnVat5 ? '0.05' : '0.07';
        $ratePct = $regime === TaxRegime::UsnVat5 ? '5%' : '7%';

        // Check intermediate "Итого с учётом компенсации" (B) if present.
        if ($footer->subtotalWithCompLine !== null && $footer->subtotalWithCompLine->value !== null) {
            $declaredB = EstimateBcMath::parse($footer->subtotalWithCompLine->value);
            if ($declaredB !== null && ! EstimateBcMath::withinTolerance($cascade['base_with_compensation'], $declaredB, $tol, 2)) {
                $out->record(new VerificationDiagnostic(
                    code: 'usn_cascade_vat_mismatch',
                    level: 3,
                    severity: 'error',
                    message: "УСН {$ratePct}: база с компенсацией B = S + K_НДС = {$cascade['base_with_compensation']} ≠ {$declaredB}.",
                    expected: $cascade['base_with_compensation'],
                    actual: $declaredB,
                    delta: EstimateBcMath::sub($declaredB, $cascade['base_with_compensation'], 2),
                ));
            }
        }

        // Check cascade output VAT (V_УСН = bcround(B * r, 2)), summing multiple VAT lines if present.
        $declaredVat = null;
        if ($footer->vatLines !== []) {
            $vatAccum = '0.00';
            $hasAnyVat = false;
            foreach ($footer->vatLines as $entry) {
                $v = EstimateBcMath::parse($entry['node']->value);
                if ($v !== null) {
                    $vatAccum = EstimateBcMath::add($vatAccum, EstimateBcMath::roundMoney($v), 2);
                    $hasAnyVat = true;
                }
            }
            if ($hasAnyVat) {
                $declaredVat = $vatAccum;
            }
        }
        if ($declaredVat !== null && ! EstimateBcMath::withinTolerance($cascade['output_vat'], $declaredVat, $tol, 2)) {
            $nonCascadeVat = EstimateBcMath::roundMoney(EstimateBcMath::mul($subtotal, $rateFrac));
            $forgotCascade = bccomp($cascadeComp, '0', 2) > 0
                && EstimateBcMath::withinTolerance($nonCascadeVat, $declaredVat, $tol, 2);

            $message = $forgotCascade
                ? "УСН {$ratePct}: выходной НДС начислен только на S ({$declaredVat}) без каскада поверх компенсации K_НДС ({$cascadeComp}); ожидалось {$cascade['output_vat']}."
                : "Каскадный НДС УСН {$ratePct}: от базы B={$cascade['base_with_compensation']} ожидалось {$cascade['output_vat']} ≠ {$declaredVat}.";

            $out->record(new VerificationDiagnostic(
                code: 'usn_cascade_vat_mismatch',
                level: 3,
                severity: 'error',
                message: $message,
                expected: $cascade['output_vat'],
                actual: $declaredVat,
                delta: EstimateBcMath::sub($declaredVat, $cascade['output_vat'], 2),
            ));
        }

        // Check grand total T = B + V_УСН.
        if ($declaredGrand !== null && ! EstimateBcMath::withinTolerance($cascade['grand_total'], $declaredGrand, $tol, 2)) {
            ReturnableVerifier::checkReturnableDeductedFromTotal($cascade['grand_total'], $declaredGrand, $returnableVal, $tol, $out);
            $delta = EstimateBcMath::sub($declaredGrand, $cascade['grand_total'], 2);
            $out->record(new VerificationDiagnostic(
                code: 'usn_cascade_vat_mismatch',
                level: 3,
                severity: 'error',
                message: "Всего с НДС (УСН {$ratePct} каскад): B ({$cascade['base_with_compensation']}) + V ({$cascade['output_vat']}) = {$cascade['grand_total']} ≠ {$declaredGrand}.",
                expected: $cascade['grand_total'],
                actual: $declaredGrand,
                delta: $delta,
            ));
        }

        return ['computed_grand_total' => $cascade['grand_total'], 'delta' => $delta];
    }
}
