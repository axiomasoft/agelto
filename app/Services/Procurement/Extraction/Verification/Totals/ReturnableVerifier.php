<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Totals;

use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class ReturnableVerifier
{
    /**
     * @param  numeric-string|null  $resolvedGrandTotal
     * @param  VerifierConfig  $cfg
     */
    public static function verify(ClassifiedTotals $footer, ?string $resolvedGrandTotal, array $cfg, VerificationAccumulator $out): void
    {
        // Class 5: Returnable sums — verify they were NOT deducted from GrandTotal, and verify "К оплате = Всего - Возврат" if present.
        if ($footer->returnableLine !== null && $footer->returnableLine->value !== null && $resolvedGrandTotal !== null) {
            $retVal = EstimateBcMath::parse($footer->returnableLine->value);
            if ($retVal !== null && bccomp($retVal, '0', 2) > 0) {
                if ($footer->subtotalNoVatLine !== null && $footer->grandTotalLine !== null && $footer->vatLines === [] && $footer->compensationLine === null) {
                    $subVal = EstimateBcMath::parse($footer->subtotalNoVatLine->value);
                    if ($subVal !== null) {
                        self::checkReturnableDeductedFromTotal(
                            EstimateBcMath::roundMoney($subVal),
                            $resolvedGrandTotal,
                            $retVal,
                            EstimateBcMath::max($cfg['line_rounding_tolerance_rub'], '0.02'),
                            $out,
                        );
                    }
                }
                if ($footer->toPayLine !== null && $footer->toPayLine->value !== null) {
                    $toPayVal = EstimateBcMath::parse($footer->toPayLine->value);
                    if ($toPayVal !== null) {
                        $expectedToPay = EstimateBcMath::roundMoney(EstimateBcMath::sub($resolvedGrandTotal, $retVal));
                        if (! EstimateBcMath::withinTolerance($expectedToPay, $toPayVal, '0.02', 2)) {
                            $out->record(new VerificationDiagnostic(
                                code: 'returnable_to_pay_mismatch',
                                level: 3,
                                severity: 'error',
                                message: "Давальческие/возвратные суммы: К оплате ({$toPayVal}) ≠ Всего ({$resolvedGrandTotal}) − Возврат ({$retVal}) = {$expectedToPay}.",
                                expected: $expectedToPay,
                                actual: $toPayVal,
                                delta: EstimateBcMath::sub($toPayVal, $expectedToPay, 2),
                            ));
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  numeric-string  $expectedTotal
     * @param  numeric-string  $declaredGrand
     * @param  numeric-string|null  $returnableVal
     * @param  numeric-string  $tol
     */
    public static function checkReturnableDeductedFromTotal(
        string $expectedTotal,
        string $declaredGrand,
        ?string $returnableVal,
        string $tol,
        VerificationAccumulator $out,
    ): void {
        if ($returnableVal === null || bccomp($returnableVal, '0', 2) <= 0) {
            return;
        }

        $minusReturnable = EstimateBcMath::roundMoney(EstimateBcMath::sub($expectedTotal, $returnableVal));
        if (EstimateBcMath::withinTolerance($minusReturnable, $declaredGrand, $tol, 2)) {
            $out->record(new VerificationDiagnostic(
                code: 'returnable_included_in_total',
                level: 3,
                severity: 'error',
                message: "Справочные возвратные суммы ({$returnableVal}) ошибочно вычтены из «Всего по смете» ({$declaredGrand} вместо {$expectedTotal}).",
                expected: $expectedTotal,
                actual: $declaredGrand,
                delta: EstimateBcMath::sub($declaredGrand, $expectedTotal, 2),
            ));
        }
    }
}
