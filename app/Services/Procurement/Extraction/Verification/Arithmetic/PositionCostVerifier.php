<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Arithmetic;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Verification\Regulations\RegulatoryAudit2026;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class PositionCostVerifier
{
    /**
     * Проверяет уравнения ПЗ/ФОТ (БИМ vs РИМ) и НР/СП (3 гипотезы + реставрация) на позиции.
     *
     * @param  array{has_resources: bool, count: int, ozp: numeric-string, zpm: numeric-string, em: numeric-string, mat: numeric-string, equipment: numeric-string, has_deductible_material: bool}  $resAgg
     * @param  array{deductible: bool, unaccounted_material: bool, equipment: bool, transport_prr: bool, restoration: bool, pnr: bool}  $exceptions
     * @param  VerifierConfig  $cfg
     */
    public static function verify(
        VerifiableRow $row,
        VerifiablePassport $passport,
        array $resAgg,
        ?CalcMethod $calcMethod,
        array $exceptions,
        bool $wholeRubleMode,
        array $cfg,
        VerificationAccumulator $out,
    ): void {
        $hasLaborSplit = $row->ozpCurr !== null
            || $row->zpmCurr !== null
            || ($resAgg['has_resources'] && (bccomp($resAgg['ozp'], '0', 2) !== 0 || bccomp($resAgg['zpm'], '0', 2) !== 0));

        $hasResourceAmounts = $resAgg['has_resources'] && (
            bccomp($resAgg['ozp'], '0', 2) !== 0
            || bccomp($resAgg['zpm'], '0', 2) !== 0
            || bccomp($resAgg['em'], '0', 2) !== 0
            || bccomp($resAgg['mat'], '0', 2) !== 0
            || bccomp($resAgg['equipment'], '0', 2) !== 0
        );

        $hasComponentBreakdown = $row->ozpCurr !== null
            || $row->emCurr !== null
            || $row->zpmCurr !== null
            || $row->matCurr !== null
            || $hasResourceAmounts;

        $ozp = EstimateBcMath::parse($row->ozpCurr) ?? ($hasResourceAmounts ? $resAgg['ozp'] : '0.00');
        $zpm = EstimateBcMath::parse($row->zpmCurr) ?? ($hasResourceAmounts ? $resAgg['zpm'] : '0.00');
        $em = EstimateBcMath::parse($row->emCurr) ?? ($hasResourceAmounts ? $resAgg['em'] : '0.00');
        $mat = EstimateBcMath::parse($row->matCurr) ?? ($hasResourceAmounts ? $resAgg['mat'] : '0.00');
        $equip = $hasResourceAmounts ? $resAgg['equipment'] : '0.00';

        $nComp = max(1, $resAgg['count'], 4);
        $tolPos = $wholeRubleMode
            ? bcmul('1.00', (string) $nComp, 2)
            : EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, $resAgg['count']), 2), 2);

        $computedPz = null;
        $computedFot = null;

        if ($hasLaborSplit) {
            $computedFot = EstimateBcMath::roundMoney(EstimateBcMath::add($ozp, $zpm));

            // Reconcile declared FOT only when ОЗП/ЗПМ split is present.
            $declaredFot = EstimateBcMath::parse($row->fotCurr);
            if ($declaredFot !== null && ! EstimateBcMath::withinTolerance($computedFot, $declaredFot, $tolPos, 2)) {
                $msg = "ФОТ позиции (row_index={$row->rowIndex}): ОЗП ({$ozp}) + ЗПМ ({$zpm}) = {$computedFot} ≠ {$declaredFot}.";
                $out->record(new VerificationDiagnostic(
                    code: 'row_arithmetic_mismatch',
                    level: 1,
                    severity: 'error',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    expected: $computedFot,
                    actual: $declaredFot,
                    delta: EstimateBcMath::sub($declaredFot, $computedFot, 2),
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
            }
        }

        if ($hasComponentBreakdown) {
            // BIM: ZPM (ОТм) is INSIDE EM — NEVER add ZPM again!
            // RIM: ZPM (4-100-xxx) is EXCLUDED from EM — PZ = OZP + EM_no_ZPM + ZPM + MAT.
            $effectiveMethod = $calcMethod ?? CalcMethod::ResourceIndex;
            if ($effectiveMethod === CalcMethod::BaseIndex) {
                $computedPz = EstimateBcMath::roundMoney(
                    EstimateBcMath::add(
                        EstimateBcMath::add($ozp, $em),
                        EstimateBcMath::add($mat, $equip),
                    ),
                );
            } else {
                $computedPz = EstimateBcMath::roundMoney(
                    EstimateBcMath::add(
                        EstimateBcMath::add($ozp, $em),
                        EstimateBcMath::add($zpm, EstimateBcMath::add($mat, $equip)),
                    ),
                );
            }

            // Reconcile declared direct costs (PZ), with dedicated BIM double-counted ZPM detector!
            $declaredPz = EstimateBcMath::parse($row->directCostsCurr);
            if ($declaredPz !== null && ! EstimateBcMath::withinTolerance($computedPz, $declaredPz, $tolPos, 2)) {
                if ($effectiveMethod === CalcMethod::BaseIndex
                    && bccomp($zpm, '0', 2) > 0
                    && EstimateBcMath::withinTolerance(EstimateBcMath::add($computedPz, $zpm, 2), $declaredPz, $tolPos, 2)
                ) {
                    $msg = "БИМ (row_index={$row->rowIndex}): ЗПМ ({$zpm}) повторно прибавлена к ПЗ (ОТм уже входит в ЭМ)! Ожидалось ПЗ={$computedPz}, получено {$declaredPz}.";
                    $out->record(new VerificationDiagnostic(
                        code: 'bim_zpm_double_counted',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $computedPz,
                        actual: $declaredPz,
                        delta: EstimateBcMath::sub($declaredPz, $computedPz, 2),
                    ));
                } else {
                    $msg = "Прямые затраты позиции (row_index={$row->rowIndex}): расчётное ПЗ={$computedPz} ≠ {$declaredPz}.";
                    $out->record(new VerificationDiagnostic(
                        code: 'row_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $computedPz,
                        actual: $declaredPz,
                        delta: EstimateBcMath::sub($declaredPz, $computedPz, 2),
                    ));
                }
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        }

        // Verify NR / SP (Level 2 math on position: 3-hypothesis autodetector + Class 6 restoration override).
        $effectiveFot = EstimateBcMath::parse($row->fotCurr) ?? $computedFot;
        $effectivePz = EstimateBcMath::parse($row->directCostsCurr) ?? $computedPz;
        $nrAmount = EstimateBcMath::parse($row->nrAmount);
        $spAmount = EstimateBcMath::parse($row->spAmount);

        if ($exceptions['restoration']) {
            NrSpVerifier::verifyRestoration($row, $effectivePz, $ozp, $nrAmount, $spAmount, $cfg, $out);
        } elseif ($exceptions['equipment'] || $exceptions['unaccounted_material']) {
            // Classes 2 & 3: Equipment and unaccounted materials MUST have zero NR/SP even when FOT is absent.
            $zeroTol = $cfg['line_rounding_tolerance_rub'];
            if ($nrAmount !== null && ! EstimateBcMath::withinTolerance('0.00', $nrAmount, $zeroTol, 2)) {
                $msg = "НУЛь НР (row_index={$row->rowIndex}): для оборудования и неучтённых материалов НР должны быть 0.00 ≠ {$nrAmount}.";
                $out->record(new VerificationDiagnostic(
                    code: 'nr_arithmetic_mismatch',
                    level: 2,
                    severity: 'error',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    expected: '0.00',
                    actual: $nrAmount,
                    delta: $nrAmount,
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
            if ($spAmount !== null && ! EstimateBcMath::withinTolerance('0.00', $spAmount, $zeroTol, 2)) {
                $msg = "Нуль СП (row_index={$row->rowIndex}): для оборудования и неучтённых материалов СП должна быть 0.00 ≠ {$spAmount}.";
                $out->record(new VerificationDiagnostic(
                    code: 'sp_arithmetic_mismatch',
                    level: 2,
                    severity: 'error',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    expected: '0.00',
                    actual: $spAmount,
                    delta: $spAmount,
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        } else {
            $order209Active = $passport->frsnDate === null || strcmp($passport->frsnDate, RegulatoryAudit2026::ORDER_209_210_EFFECTIVE_DATE) >= 0;
            $ban209NrCoeffs = $order209Active
                && $row->nrTableItem !== null
                && in_array($row->nrTableItem, RegulatoryAudit2026::BANNED_NR_TABLE_ITEMS_209_PR, true);
            $isUsmRegime = in_array($passport->taxRegime, [
                TaxRegime::UsnNoVatCompensation,
                TaxRegime::UsnVat5,
                TaxRegime::UsnVat7,
            ], true);

            if ($nrAmount !== null && $effectiveFot !== null && ($row->nrRateBase !== null || $row->nrRateApplied !== null)) {
                NrSpVerifier::verifyLine(
                    kind: 'nr',
                    rowIndex: $row->rowIndex,
                    base: $effectiveFot,
                    rateBase: $row->nrRateBase,
                    coeff: $row->nrCoeff,
                    rateApplied: $row->nrRateApplied,
                    declaredAmount: $nrAmount,
                    cfg: $cfg,
                    out: $out,
                    banProhibited209Coeffs: $ban209NrCoeffs,
                    usmRequiredCoeff: $isUsmRegime ? '0.85' : null,
                );
            }

            if ($spAmount !== null && $effectiveFot !== null && ($row->spRateBase !== null || $row->spRateApplied !== null)) {
                NrSpVerifier::verifyLine(
                    kind: 'sp',
                    rowIndex: $row->rowIndex,
                    base: $effectiveFot,
                    rateBase: $row->spRateBase,
                    coeff: $row->spCoeff,
                    rateApplied: $row->spRateApplied,
                    declaredAmount: $spAmount,
                    cfg: $cfg,
                    out: $out,
                    usmRequiredCoeff: $isUsmRegime ? '0.80' : null,
                );
            }
        }

        // Reconcile Position Total = PZ + NR + SP (when PZ and NR/SP are present).
        $declaredTotal = EstimateBcMath::parse($row->totalPriceCurr);
        if ($declaredTotal !== null && $effectivePz !== null && ($nrAmount !== null || $spAmount !== null)) {
            $expectedTotal = EstimateBcMath::roundMoney(
                EstimateBcMath::add(
                    $effectivePz,
                    EstimateBcMath::add($nrAmount ?? '0.00', $spAmount ?? '0.00'),
                ),
            );
            if (! EstimateBcMath::withinTolerance($expectedTotal, $declaredTotal, $tolPos, 2)) {
                $msg = "Итого позиции (row_index={$row->rowIndex}): ПЗ + НР + СП = {$expectedTotal} ≠ {$declaredTotal}.";
                $out->record(new VerificationDiagnostic(
                    code: 'row_arithmetic_mismatch',
                    level: 1,
                    severity: 'error',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    expected: $expectedTotal,
                    actual: $declaredTotal,
                    delta: EstimateBcMath::sub($declaredTotal, $expectedTotal, 2),
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
            }
        }
    }
}
