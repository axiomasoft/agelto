<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Arithmetic;

use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class RowEquationVerifier
{
    /** @var numeric-string */
    private const string REVERSE_BIM_MIN_TOLERANCE = '0.02';

    /**
     * @param  list<VerifiableRow>  $rows
     * @param  VerifierConfig  $cfg
     */
    public static function verify(
        array $rows,
        VerifiablePassport $passport,
        ?CalcMethod $calcMethod,
        bool $wholeRubleMode,
        array $cfg,
        VerificationAccumulator $out,
    ): void {
        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item) {
                continue;
            }

            // Detect the 6 mandatory exception classes (§5.1).
            $exceptions = self::classifyRowExceptions($row, $passport);

            // Validate numeric well-formedness without ever throwing UnexpectedValueException (EV-1).
            $qty = self::parseRowDecimal($row->quantity, 'quantity', $row->rowIndex, $out);
            $unitBase = self::parseRowDecimal($row->unitPriceBase, 'unit_price_base', $row->rowIndex, $out);
            $unitCurr = self::parseRowDecimal($row->unitPriceCurr, 'unit_price_curr', $row->rowIndex, $out);
            $totalBase = self::parseRowDecimal($row->totalPriceBase, 'total_price_base', $row->rowIndex, $out);
            $totalCurr = self::parseRowDecimal($row->totalPriceCurr, 'total_price_curr', $row->rowIndex, $out);
            $indexVal = self::parseRowDecimal($row->indexValue, 'index_value', $row->rowIndex, $out);

            $factors = RoundingPolicy::extractModifierValues($row->modifiers, includeQty: false);

            // Equipment addon: transport_cost + zsr_cost (Class 3; MarketAnalysis quotes transport/storage separately).
            $transport = EstimateBcMath::parse($row->equipmentTransportCost) ?? '0.00';
            $zsr = EstimateBcMath::parse($row->equipmentZsrCost) ?? '0.00';
            $equipmentAddon = $exceptions['equipment'] && $passport->estimateType !== EstimateType::MarketAnalysis
                ? EstimateBcMath::roundMoney(EstimateBcMath::add($transport, $zsr))
                : '0.00';

            // Class 4: Extra haul distance > 30 km rounded to 0 digits.
            if ($row->haulDistanceKm !== null) {
                $haulKm = EstimateBcMath::parse($row->haulDistanceKm);
                if ($haulKm !== null && bccomp($haulKm, '30', 4) > 0) {
                    $extraKm = EstimateBcMath::sub($haulKm, '30', 4);
                    $roundedExtra = EstimateBcMath::roundHaulDistance($extraKm);
                    if (bccomp($extraKm, $roundedExtra, 4) !== 0) {
                        $out->record(new VerificationDiagnostic(
                            code: 'haul_distance_not_integer',
                            level: 1,
                            severity: 'warning',
                            message: "Доп. расстояние перевозки сверх 30 км ({$extraKm} км) не округлено до целых километров ({$roundedExtra} км).",
                            rowIndex: $row->rowIndex,
                            expected: $roundedExtra,
                            actual: $extraKm,
                            nonReaskable: true,
                        ));
                    }
                }
            }

            // Class 6: PNR LoadPercent + IdlePercent == 100.
            if ($row->loadPercent !== null && $row->idlePercent !== null) {
                $load = EstimateBcMath::parse($row->loadPercent);
                $idle = EstimateBcMath::parse($row->idlePercent);
                if ($load !== null && $idle !== null) {
                    $sumPct = EstimateBcMath::add($load, $idle, 2);
                    if (! EstimateBcMath::withinTolerance('100.00', $sumPct, '0.01', 2)) {
                        $out->record(new VerificationDiagnostic(
                            code: 'pnr_percent_mismatch',
                            level: 1,
                            severity: 'warning',
                            message: "ПНР (row_index={$row->rowIndex}): сумма долей вхолостую ({$idle}%) и под нагрузкой ({$load}%) ≠ 100%.",
                            rowIndex: $row->rowIndex,
                            expected: '100.00',
                            actual: $sumPct,
                            nonReaskable: true,
                        ));
                    }
                }
            }

            // Class 2: Unaccounted materials reverse calculation in BIM (P_base = bcround(P_curr / I, 2) ± 0.02).
            if ($exceptions['unaccounted_material']
                && $calcMethod === CalcMethod::BaseIndex
                && $unitBase !== null
                && $unitCurr !== null
                && $indexVal !== null
                && bccomp($indexVal, '0', 8) > 0
            ) {
                $expectedBase = EstimateBcMath::roundMoney(EstimateBcMath::div($unitCurr, $indexVal));
                $reverseTol = EstimateBcMath::max(self::REVERSE_BIM_MIN_TOLERANCE, $cfg['line_rounding_tolerance_rub']);
                if (! EstimateBcMath::withinTolerance($expectedBase, $unitBase, $reverseTol, EstimateBcMath::MONEY_PRECISION)) {
                    $out->record(new VerificationDiagnostic(
                        code: 'unaccounted_material_reverse_price_mismatch',
                        level: 1,
                        severity: 'warning',
                        message: "Неучтённый материал (row_index={$row->rowIndex}): обратный счёт БИМ P_баз={$expectedBase} ≠ {$unitBase}.",
                        rowIndex: $row->rowIndex,
                        expected: $expectedBase,
                        actual: $unitBase,
                        delta: EstimateBcMath::sub($unitBase, $expectedBase, 2),
                        nonReaskable: true,
                    ));
                }
            }

            // Row base-level price equation: Q * P_base * K ≈ total_price_base.
            if ($qty !== null && $unitBase !== null && $totalBase !== null) {
                $checkBase = RoundingPolicy::checkDualRoundingEquation(
                    quantity: $qty,
                    price: $unitBase,
                    actualTotal: $totalBase,
                    factors: $factors,
                    unit: $row->unit,
                    lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                    lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                    extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                    coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                );
                self::applyRowEquationOutcome(
                    outcome: $checkBase,
                    row: $row,
                    levelLabel: 'базисный уровень',
                    isEquipment: $exceptions['equipment'],
                    out: $out,
                );
            }

            // Row current-level price equation (skip if BIM single-SMR index left total_price_curr === null,
            // or if unit_price_curr is unit direct cost matching directCostsCurr while total_price_curr includes NR+SP).
            $indexedExpected = ($totalBase !== null && $indexVal !== null)
                ? EstimateBcMath::mul($totalBase, $indexVal)
                : null;
            $directTarget = EstimateBcMath::parse($row->directCostsCurr);
            $hasRowNrSp = $row->nrAmount !== null || $row->spAmount !== null;

            // В РИМ цена единицы может относиться к ПЗ, а итог уже включает НР и СП.
            // Проверяем обе трактовки даже для attached v2, где нет отдельного поля ПЗ.
            if ($calcMethod === CalcMethod::ResourceIndex && $directTarget === null && $totalCurr !== null && $hasRowNrSp) {
                $directTarget = EstimateBcMath::sub(EstimateBcMath::sub($totalCurr, EstimateBcMath::parse($row->nrAmount) ?? '0', 2),
                    EstimateBcMath::parse($row->spAmount) ?? '0', 2);
            }
            if ($qty !== null && $unitCurr !== null && $totalCurr !== null) {
                $targetAmount = $totalCurr;
                if ($directTarget !== null && $hasRowNrSp) {
                    $directProbe = RoundingPolicy::checkDualRoundingEquation(
                        quantity: $qty,
                        price: $unitCurr,
                        actualTotal: $directTarget,
                        factors: $factors,
                        unit: $row->unit,
                        lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                        lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                        extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                        indexedExpected: $indexedExpected,
                        coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                    );
                    if ($directProbe['matched']) {
                        $targetAmount = $directTarget;
                    }
                }
                $checkCurr = RoundingPolicy::checkDualRoundingEquation(
                    quantity: $qty,
                    price: $unitCurr,
                    actualTotal: $targetAmount,
                    factors: $factors,
                    unit: $row->unit,
                    lineToleranceRub: $cfg['line_rounding_tolerance_rub'],
                    lineTolerancePct: $cfg['line_rounding_tolerance_pct'],
                    extraAddon: $exceptions['equipment'] ? $equipmentAddon : null,
                    indexedExpected: $indexedExpected,
                    coeffToleranceOverride: $cfg['override_coeff_tol_rub'],
                );
                self::applyRowEquationOutcome(
                    outcome: $checkCurr,
                    row: $row,
                    levelLabel: 'текущий уровень',
                    isEquipment: $exceptions['equipment'],
                    out: $out,
                );
            } elseif ($totalBase !== null && $indexVal !== null && $totalCurr !== null && $unitCurr === null) {
                // BIM indexation without unit_price_curr: C_curr = bcround(C_base * I, 2).
                $expectedIndexed = EstimateBcMath::roundMoney(EstimateBcMath::mul($totalBase, $indexVal));
                $tol = EstimateBcMath::max(
                    $cfg['line_rounding_tolerance_rub'],
                    EstimateBcMath::mul(EstimateBcMath::abs($expectedIndexed), $cfg['line_rounding_tolerance_pct']),
                );
                if (! EstimateBcMath::withinTolerance($expectedIndexed, $totalCurr, $tol, EstimateBcMath::MONEY_PRECISION)) {
                    $delta = EstimateBcMath::sub($totalCurr, $expectedIndexed, 2);
                    $msg = "Индексация позиции (row_index={$row->rowIndex}): C_баз × I = {$expectedIndexed} ≠ {$totalCurr}.";
                    $out->record(new VerificationDiagnostic(
                        code: 'row_arithmetic_mismatch',
                        level: 1,
                        severity: 'error',
                        message: $msg,
                        rowIndex: $row->rowIndex,
                        expected: $expectedIndexed,
                        actual: $totalCurr,
                        delta: $delta,
                    ));
                    $out->anomalousRowIndexes[] = $row->rowIndex;
                    $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
                }
            }

            // Resource-level verification & BIM vs RIM component reconciliation.
            $resAgg = ResourceVerifier::verifyAndAggregate(
                row: $row,
                rowQty: $qty,
                calcMethod: $calcMethod,
                estimateType: $passport->estimateType,
                cfg: $cfg,
                out: $out,
            );

            PositionCostVerifier::verify(
                row: $row,
                passport: $passport,
                resAgg: $resAgg,
                calcMethod: $calcMethod,
                exceptions: $exceptions,
                wholeRubleMode: $wholeRubleMode,
                cfg: $cfg,
                out: $out,
            );
        }
    }

    /**
     * @param  array{matched: bool, unit_multiplier_mismatch: bool, expected: numeric-string, delta: numeric-string}  $outcome
     */
    private static function applyRowEquationOutcome(
        array $outcome,
        VerifiableRow $row,
        string $levelLabel,
        bool $isEquipment,
        VerificationAccumulator $out,
    ): void {
        if ($outcome['matched']) {
            return;
        }

        if ($outcome['unit_multiplier_mismatch']) {
            $out->record(new VerificationDiagnostic(
                code: 'unit_multiplier_mismatch',
                level: 1,
                severity: 'warning',
                message: "Кратность ед. изм. «{$row->unit}» (row_index={$row->rowIndex}, {$levelLabel}): сумма сходится при делении количества на множитель.",
                rowIndex: $row->rowIndex,
                expected: $outcome['expected'],
                actual: $levelLabel === 'базисный уровень' ? $row->totalPriceBase : $row->totalPriceCurr,
                delta: $outcome['delta'],
                nonReaskable: true,
                context: ['unit' => $row->unit],
            ));

            return;
        }

        $code = $isEquipment ? 'equipment_total_mismatch' : 'row_arithmetic_mismatch';
        $actual = $levelLabel === 'базисный уровень' ? $row->totalPriceBase : $row->totalPriceCurr;
        $msg = "Арифметика строки (row_index={$row->rowIndex}, {$levelLabel}): ожидалось {$outcome['expected']} ≠ {$actual}.";

        $out->record(new VerificationDiagnostic(
            code: $code,
            level: 1,
            severity: 'error',
            message: $msg,
            rowIndex: $row->rowIndex,
            expected: $outcome['expected'],
            actual: $actual,
            delta: $outcome['delta'],
        ));
        $out->anomalousRowIndexes[] = $row->rowIndex;
        $out->addRowIssue($row->rowIndex, RowQualityReason::ArithmeticMismatch, $msg);
    }

    /**
     * @return array{deductible: bool, unaccounted_material: bool, equipment: bool, transport_prr: bool, restoration: bool, pnr: bool}
     */
    private static function classifyRowExceptions(VerifiableRow $row, VerifiablePassport $passport): array
    {
        $code = trim($row->code ?? '');
        $name = mb_strtolower($row->name);
        $qty = EstimateBcMath::parse($row->quantity);
        $totalCurr = EstimateBcMath::parse($row->totalPriceCurr);
        $totalBase = EstimateBcMath::parse($row->totalPriceBase);

        $deductible = $row->isDeductible
            || $passport->isCorrectionEstimate
            || ($qty !== null && bccomp($qty, '0', 7) < 0)
            || ($totalCurr !== null && bccomp($totalCurr, '0', 2) < 0)
            || ($totalBase !== null && bccomp($totalBase, '0', 2) < 0)
            || preg_match('/\b(исключить|замена|за\s+минусом|вычет)\b/iu', $name) === 1;

        $unaccounted = $row->isUnaccountedMaterial ?? (
            str_starts_with($code, 'ТЦ_')
            || preg_match('/^ТЦ[_\-\s]/u', $code) === 1
        );

        $allEquipmentResources = $row->resources !== []
            && count(array_filter($row->resources, static fn (VerifiableResource $r): bool => $r->resourceType === ResourceType::Equipment)) === count($row->resources);

        $equipment = $row->isEquipment ?? (
            $passport->estimateType !== EstimateType::MarketAnalysis && (
                $row->equipmentTransportCost !== null
                || $row->equipmentZsrCost !== null
                || $allEquipmentResources
                || preg_match('/^(ОБ[\s\-_]|ФСБЦ)/iu', $code) === 1
            )
        );

        $transportPrr = $row->isTransportOrPrr ?? (
            $row->haulDistanceKm !== null
            || preg_match('/ФССЦпг|ПРР/iu', $code) === 1
            || preg_match('/перевозк|погрузочно-разгрузочн|\bпрр\b/iu', $name) === 1
        );

        $regBase = mb_strtolower($passport->regulatoryBase ?? '');
        $restoration = $row->isRestoration ?? (
            preg_match('/^(ССН|РЭСН|ГЭСНр-84)/iu', $code) === 1
            || str_contains($regBase, '1984')
            || str_contains($regBase, 'ссн-84')
            || str_contains($regBase, 'реставр')
        );

        $pnr = $row->isPnr ?? (
            $row->loadPercent !== null
            || $row->idlePercent !== null
            || preg_match('/^(ГЭСНп|ФЕРп|ТЕРп)/iu', $code) === 1
        );

        return [
            'deductible' => $deductible,
            'unaccounted_material' => $unaccounted,
            'equipment' => $equipment,
            'transport_prr' => $transportPrr,
            'restoration' => $restoration,
            'pnr' => $pnr,
        ];
    }

    /**
     * @param  list<VerifiableRow>  $rows
     */
    public static function inferCalcMethod(array $rows): ?CalcMethod
    {
        $hasBase = false;
        $hasIndex = false;
        $hasResources = false;
        foreach ($rows as $row) {
            if ($row->unitPriceBase !== null || $row->totalPriceBase !== null || $row->ozpBase !== null) {
                $hasBase = true;
            }
            if ($row->indexValue !== null || $row->indexCode !== null) {
                $hasIndex = true;
            }
            if ($row->resources !== []) {
                $hasResources = true;
            }
        }

        if ($hasBase && $hasResources) {
            return CalcMethod::ResourceIndex;
        }
        if ($hasBase || $hasIndex) {
            return CalcMethod::BaseIndex;
        }
        if ($hasResources) {
            return CalcMethod::Resource;
        }

        return null;
    }

    /**
     * @return numeric-string|null
     */
    private static function parseRowDecimal(
        ?string $raw,
        string $fieldName,
        int $rowIndex,
        VerificationAccumulator $out,
    ): ?string {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $parsed = EstimateBcMath::parse($raw);
        if ($parsed === null) {
            $out->record(new VerificationDiagnostic(
                code: 'invalid_numeric_value',
                level: 1,
                severity: 'error',
                message: "Нечисловое значение поля {$fieldName} «{$raw}» в строке row_index={$rowIndex}.",
                rowIndex: $rowIndex,
                actual: $raw,
            ));
            $out->anomalousRowIndexes[] = $rowIndex;

            return null;
        }

        return $parsed;
    }
}
