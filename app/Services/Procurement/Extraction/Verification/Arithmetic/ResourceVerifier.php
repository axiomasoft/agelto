<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Arithmetic;

use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class ResourceVerifier
{
    /**
     * Проверяет ресурсы позиции (вкл. `Q_r = bcround(Q_поз * N_r * K_q, 7)`, индекс ГОСР, вычитаемые ресурсы)
     * и агрегирует составляющие (ОЗП, ЗПМ, ЭМ без ЗПМ, МАТ, ОБ).
     *
     * @param  numeric-string|null  $rowQty
     * @param  VerifierConfig  $cfg
     * @return array{has_resources: bool, count: int, ozp: numeric-string, zpm: numeric-string, em: numeric-string, mat: numeric-string, equipment: numeric-string, has_deductible_material: bool}
     */
    public static function verifyAndAggregate(
        VerifiableRow $row,
        ?string $rowQty,
        ?CalcMethod $calcMethod,
        ?EstimateType $estimateType,
        array $cfg,
        VerificationAccumulator $out,
    ): array {
        $ozp = '0.00';
        $zpm = '0.00';
        $em = '0.00';
        $mat = '0.00';
        $equipment = '0.00';
        $hasDeductibleMaterial = false;
        $count = count($row->resources);

        foreach ($row->resources as $res) {
            $resQty = EstimateBcMath::parse($res->quantity);
            $resNorm = EstimateBcMath::parse($res->normConsumption);
            $resPriceBase = EstimateBcMath::parse($res->priceBase);
            $resPriceCurr = EstimateBcMath::parse($res->priceCurr);
            $resTotalCurr = EstimateBcMath::parse($res->totalCurr);
            $resIndex = EstimateBcMath::parse($res->indexValue);
            $resQtyFactors = RoundingPolicy::extractModifierValues($res->modifiers, includeQty: true, includeCost: false);
            $resCostFactors = RoundingPolicy::extractModifierValues($res->modifiers, includeQty: false, includeCost: true);
            $resAddon = $res->resourceType === ResourceType::Equipment && $estimateType !== EstimateType::MarketAnalysis
                ? EstimateBcMath::roundMoney(EstimateBcMath::add(
                    EstimateBcMath::parse($res->transportCost) ?? '0.00',
                    EstimateBcMath::parse($res->zsrCost) ?? '0.00',
                ))
                : '0.00';

            // 421/пр 7-digit resource consumption Q_r = bcround(Q_pos * N_r * K_q, 7).
            if ($rowQty !== null && $resNorm !== null && $resQty !== null) {
                $kQ = EstimateBcMath::multiplyCoefficients($resQtyFactors);
                $expectedQr = EstimateBcMath::roundQuantity(EstimateBcMath::mul(EstimateBcMath::mul($rowQty, $resNorm), $kQ));
                if (! EstimateBcMath::withinTolerance($expectedQr, $resQty, RoundingPolicy::QUANTITY_TOLERANCE, EstimateBcMath::QUANTITY_PRECISION)) {
                    $msg = "Расход ресурса «{$res->name}» (row_index={$row->rowIndex}): Q_r={$expectedQr} ≠ {$resQty}.";
                    $out->record(new VerificationDiagnostic(
                        code: 'resource_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $expectedQr,
                        actual: $resQty,
                        delta: EstimateBcMath::sub($resQty, $expectedQr, EstimateBcMath::QUANTITY_PRECISION),
                    ));
                    $out->anomalousRowIndexes[] = $row->rowIndex;
                }
            }

            // RIM GOSR index check: P_curr = bcround(P_base * I_GOSR, 2).
            if ($calcMethod === CalcMethod::ResourceIndex && $resPriceBase !== null && $resIndex !== null && $resPriceCurr !== null) {
                $expectedPrice = EstimateBcMath::roundMoney(EstimateBcMath::mul($resPriceBase, $resIndex));
                $tolPrice = EstimateBcMath::max(
                    $cfg['line_rounding_tolerance_rub'],
                    EstimateBcMath::mul(EstimateBcMath::abs($expectedPrice), $cfg['line_rounding_tolerance_pct']),
                );
                if (! EstimateBcMath::withinTolerance($expectedPrice, $resPriceCurr, $tolPrice, EstimateBcMath::MONEY_PRECISION)) {
                    $msg = "Цена ресурса «{$res->name}» (row_index={$row->rowIndex}): P_баз × I_ГОСР = {$expectedPrice} ≠ {$resPriceCurr}.";
                    $out->record(new VerificationDiagnostic(
                        code: 'resource_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $expectedPrice,
                        actual: $resPriceCurr,
                        delta: EstimateBcMath::sub($resPriceCurr, $expectedPrice, 2),
                    ));
                    $out->anomalousRowIndexes[] = $row->rowIndex;
                }
            }

            // Resource line total check: C_curr = bcround(Q_r * P_curr * K_c, 2) (+ addon).
            $lineAmount = $resTotalCurr;
            if ($resQty !== null && $resPriceCurr !== null) {
                if ($resTotalCurr !== null) {
                    $resCheck = RoundingPolicy::checkDualRoundingEquation(
                        quantity: $resQty,
                        price: $resPriceCurr,
                        actualTotal: $resTotalCurr,
                        factors: $resCostFactors,
                        unit: $res->unit,
                        lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                        lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                        extraAddon: $res->resourceType === ResourceType::Equipment ? $resAddon : null,
                        coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                    );
                    if (! $resCheck['matched']) {
                        if ($resCheck['unit_multiplier_mismatch']) {
                            $out->record(new VerificationDiagnostic(
                                code: 'unit_multiplier_mismatch',
                                level: 1,
                                severity: 'warning',
                                message: "Кратность ресурса «{$res->name}» ({$res->unit}, row_index={$row->rowIndex}): сходится при делении на множитель.",
                                rowIndex: $row->rowIndex,
                                expected: $resCheck['expected'],
                                actual: $resTotalCurr,
                                delta: $resCheck['delta'],
                                nonReaskable: true,
                            ));
                        } else {
                            $msg = "Арифметика ресурса «{$res->name}» (row_index={$row->rowIndex}): ожидалось {$resCheck['expected']} ≠ {$resTotalCurr}.";
                            $out->record(new VerificationDiagnostic(
                                code: 'resource_arithmetic_mismatch',
                                level: 1,
                                severity: 'error',
                                message: $msg,
                                rowIndex: $row->rowIndex,
                                expected: $resCheck['expected'],
                                actual: $resTotalCurr,
                                delta: $resCheck['delta'],
                            ));
                            $out->anomalousRowIndexes[] = $row->rowIndex;
                            $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
                        }
                    }
                } else {
                    $kRes = EstimateBcMath::multiplyCoefficients($resCostFactors);
                    $lineAmount = EstimateBcMath::add(
                        EstimateBcMath::roundMoney(EstimateBcMath::mul(EstimateBcMath::mul($resQty, $resPriceCurr), $kRes)),
                        $resAddon,
                        EstimateBcMath::MONEY_PRECISION,
                    );
                }
            }

            if ($lineAmount === null) {
                continue;
            }

            // Deductible resource (Class 1): ensure negative sign without double-negating.
            $signedAmount = EstimateBcMath::roundMoney($lineAmount);
            if ($res->isDeductible && bccomp($signedAmount, '0', EstimateBcMath::MONEY_PRECISION) > 0) {
                $signedAmount = EstimateBcMath::mul($signedAmount, '-1', EstimateBcMath::MONEY_PRECISION);
            }

            $isZpm = self::isMachinistSalaryResource($res);
            if ($isZpm) {
                $zpm = EstimateBcMath::add($zpm, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Labor) {
                $ozp = EstimateBcMath::add($ozp, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Machine) {
                $em = EstimateBcMath::add($em, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Material) {
                if ($res->isDeductible || bccomp($signedAmount, '0', EstimateBcMath::MONEY_PRECISION) < 0) {
                    $hasDeductibleMaterial = true;
                }
                $mat = EstimateBcMath::add($mat, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            } elseif ($res->resourceType === ResourceType::Equipment) {
                $equipment = EstimateBcMath::add($equipment, $signedAmount, EstimateBcMath::MONEY_PRECISION);
            }
        }

        return [
            'has_resources' => $count > 0,
            'count' => $count,
            'ozp' => $ozp,
            'zpm' => $zpm,
            'em' => $em,
            'mat' => $mat,
            'equipment' => $equipment,
            'has_deductible_material' => $hasDeductibleMaterial,
        ];
    }

    private static function isMachinistSalaryResource(VerifiableResource $res): bool
    {
        if ($res->isMachinistSalary) {
            return true;
        }
        $code = trim($res->code ?? '');
        if (str_starts_with($code, '4-100-') || preg_match('/^4[\-.]100[\-.]/u', $code) === 1) {
            return true;
        }

        return $res->resourceType === ResourceType::Labor
            && preg_match('/машинист|\bзпм\b|\bотм\b|тзм/iu', $res->name) === 1;
    }
}
