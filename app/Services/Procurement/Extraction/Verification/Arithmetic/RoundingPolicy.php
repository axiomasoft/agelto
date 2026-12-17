<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Arithmetic;

use App\Dto\Procurement\Ai\Verification\VerifiableModifier;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class RoundingPolicy
{
    /** @var numeric-string */
    public const string QUANTITY_TOLERANCE = '0.0001';

    /**
     * Автодетекция целорублевого режима (`04 §5.0`):
     * `>= 90%` итоговых строк оканчиваются на `.00` и их количество `>= 5`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public static function detectWholeRubleMode(array $rows): bool
    {
        $totalCount = 0;
        $wholeCount = 0;

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || $row->totalPriceCurr === null) {
                continue;
            }
            $parsed = EstimateBcMath::parse($row->totalPriceCurr);
            if ($parsed === null) {
                continue;
            }
            $totalCount++;
            if (EstimateBcMath::isWholeNumber($parsed, EstimateBcMath::MONEY_PRECISION)) {
                $wholeCount++;
            }
        }

        return $totalCount >= 5 && ($wholeCount * 100) >= ($totalCount * 90);
    }

    /**
     * Двойная проверка уравнения строки (Вариант A `bcround(Q*P*K, 2)` vs Вариант B `bcround(Q*bcround(P*K, 2), 2)`),
     * с поддержкой кратности `UnitNormalizer` (`unit_multiplier_mismatch`), оборудования (`+transport+zsr`) и индекса БИМ.
     *
     * @param  numeric-string  $quantity
     * @param  numeric-string  $price
     * @param  numeric-string  $actualTotal
     * @param  list<numeric-string>  $factors
     * @param  numeric-string  $lineToleranceRub
     * @param  numeric-string  $lineTolerancePct
     * @param  numeric-string|null  $extraAddon  e.g. `transport_cost + zsr_cost` for equipment
     * @param  numeric-string|null  $indexedExpected  optional `total_base * index_value`
     * @param  numeric-string|null  $coeffToleranceOverride
     * @return array{matched: bool, unit_multiplier_mismatch: bool, expected: numeric-string, delta: numeric-string}
     */
    public static function checkDualRoundingEquation(
        string $quantity,
        string $price,
        string $actualTotal,
        array $factors,
        ?string $unit,
        string $lineToleranceRub,
        string $lineTolerancePct,
        ?string $extraAddon = null,
        ?string $indexedExpected = null,
        ?string $coeffToleranceOverride = null,
        bool $allowDirectWithoutAddon = false,
    ): array {
        $actual = EstimateBcMath::roundMoney($actualTotal);
        $addon = $extraAddon ?? '0.00';
        $hasFactors = $factors !== [];
        $kRes = EstimateBcMath::multiplyCoefficients($factors);

        /**
         * @return array{0: numeric-string, 1: numeric-string}
         */
        $evalPair = static function (string $qty, string $unitPrice, string $k, string $add): array {
            $qNum = EstimateBcMath::requireNumeric($qty);
            $pNum = EstimateBcMath::requireNumeric($unitPrice);
            $kNum = EstimateBcMath::requireNumeric($k);
            $aNum = EstimateBcMath::requireNumeric($add);

            $rawA = EstimateBcMath::mul(EstimateBcMath::mul($qNum, $pNum), $kNum);
            $variantA = EstimateBcMath::add(EstimateBcMath::roundMoney($rawA), $aNum, EstimateBcMath::MONEY_PRECISION);

            $unitScaled = EstimateBcMath::roundMoney(EstimateBcMath::mul($pNum, $kNum));
            $variantB = EstimateBcMath::add(
                EstimateBcMath::roundMoney(EstimateBcMath::mul($qNum, $unitScaled)),
                $aNum,
                EstimateBcMath::MONEY_PRECISION,
            );

            return [$variantA, $variantB];
        };

        /**
         * @return numeric-string
         */
        $toleranceFor = static function (string $expected, bool $useCoeffTolerance) use ($lineToleranceRub, $lineTolerancePct, $coeffToleranceOverride): string {
            if ($useCoeffTolerance && $coeffToleranceOverride !== null) {
                return $coeffToleranceOverride;
            }
            $expNum = EstimateBcMath::requireNumeric($expected);
            $pctTol = EstimateBcMath::mul(EstimateBcMath::abs($expNum), $lineTolerancePct);

            return EstimateBcMath::max($lineToleranceRub, $pctTol);
        };

        // 1. Primary check with K_res (and addon if equipment).
        [$expectedA, $expectedB] = $evalPair($quantity, $price, $kRes, $addon);
        $tol = $toleranceFor($expectedA, $hasFactors);

        if (EstimateBcMath::withinTolerance($expectedA, $actual, $tol, EstimateBcMath::MONEY_PRECISION)
            || EstimateBcMath::withinTolerance($expectedB, $actual, $tol, EstimateBcMath::MONEY_PRECISION)) {
            return [
                'matched' => true,
                'unit_multiplier_mismatch' => false,
                'expected' => $expectedA,
                'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
            ];
        }

        // 2. Direct Q * P without coefficients (when modifiers are informational / already baked into unit_price_curr).
        if ($hasFactors || ($allowDirectWithoutAddon && bccomp($addon, '0', EstimateBcMath::MONEY_PRECISION) !== 0)) {
            $directRaw = EstimateBcMath::roundMoney(EstimateBcMath::mul($quantity, $price));
            $directWithAddon = EstimateBcMath::add($directRaw, $addon, EstimateBcMath::MONEY_PRECISION);
            $directTol = $toleranceFor($directRaw, false);
            if (EstimateBcMath::withinTolerance($directWithAddon, $actual, $directTol, EstimateBcMath::MONEY_PRECISION)
                || ($allowDirectWithoutAddon && EstimateBcMath::withinTolerance($directRaw, $actual, $directTol, EstimateBcMath::MONEY_PRECISION))) {
                return [
                    'matched' => true,
                    'unit_multiplier_mismatch' => false,
                    'expected' => $allowDirectWithoutAddon ? $directRaw : $directWithAddon,
                    'delta' => EstimateBcMath::sub($actual, $allowDirectWithoutAddon ? $directRaw : $directWithAddon, EstimateBcMath::MONEY_PRECISION),
                ];
            }
        }

        // 3. BIM indexed total: total_base * index_value.
        if ($indexedExpected !== null) {
            $indexedRounded = EstimateBcMath::roundMoney($indexedExpected);
            $idxTol = $toleranceFor($indexedRounded, true);
            if (EstimateBcMath::withinTolerance($indexedRounded, $actual, $idxTol, EstimateBcMath::MONEY_PRECISION)) {
                return [
                    'matched' => true,
                    'unit_multiplier_mismatch' => false,
                    'expected' => $indexedRounded,
                    'delta' => EstimateBcMath::sub($actual, $indexedRounded, EstimateBcMath::MONEY_PRECISION),
                ];
            }
        }

        // 4. Unit multiplier mismatch check: (Q / unit_multiplier) * P * K.
        $normalizedUnit = UnitNormalizer::normalize($unit);
        $multiplier = $normalizedUnit['unit_multiplier'];
        if (bccomp($multiplier, '1', 8) !== 0) {
            $scaledQty = EstimateBcMath::div($quantity, $multiplier);
            [$scaledA, $scaledB] = $evalPair($scaledQty, $price, $kRes, $addon);
            $scaledTol = $toleranceFor($scaledA, $hasFactors);
            if (EstimateBcMath::withinTolerance($scaledA, $actual, $scaledTol, EstimateBcMath::MONEY_PRECISION)
                || EstimateBcMath::withinTolerance($scaledB, $actual, $scaledTol, EstimateBcMath::MONEY_PRECISION)) {
                return [
                    'matched' => false,
                    'unit_multiplier_mismatch' => true,
                    'expected' => $scaledA,
                    'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
                ];
            }
            if ($hasFactors) {
                $scaledDirect = EstimateBcMath::add(
                    EstimateBcMath::roundMoney(EstimateBcMath::mul($scaledQty, $price)),
                    $addon,
                    EstimateBcMath::MONEY_PRECISION,
                );
                if (EstimateBcMath::withinTolerance($scaledDirect, $actual, $toleranceFor($scaledDirect, false), EstimateBcMath::MONEY_PRECISION)) {
                    return [
                        'matched' => false,
                        'unit_multiplier_mismatch' => true,
                        'expected' => $scaledDirect,
                        'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
                    ];
                }
            }
        }

        return [
            'matched' => false,
            'unit_multiplier_mismatch' => false,
            'expected' => $expectedA,
            'delta' => EstimateBcMath::sub($actual, $expectedA, EstimateBcMath::MONEY_PRECISION),
        ];
    }

    /**
     * @param  list<VerifiableModifier>  $modifiers
     * @return list<numeric-string>
     */
    public static function extractModifierValues(array $modifiers, bool $includeQty = true, bool $includeCost = true): array
    {
        $factors = [];
        foreach ($modifiers as $modifier) {
            $isQty = $modifier->kind === ModifierKind::Qty;
            if (($isQty && ! $includeQty) || (! $isQty && ! $includeCost)) {
                continue;
            }
            $val = EstimateBcMath::parse($modifier->value);
            if ($val !== null) {
                $factors[] = $val;
            }
        }

        return $factors;
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     * @return numeric-string
     */
    public static function sectionTolerance(int $itemCount, string $declared, array $cfg): string
    {
        if ($cfg['override_section_tol_rub'] !== null) {
            return $cfg['override_section_tol_rub'];
        }

        $base = bcmul('0.05', (string) max(1, $itemCount), 2);
        $pct = EstimateBcMath::mul(EstimateBcMath::abs($declared), $cfg['section_tolerance_pct']);

        return EstimateBcMath::max($base, $pct);
    }

    /**
     * @param  numeric-string  $declared
     * @param  VerifierConfig  $cfg
     * @return numeric-string
     */
    public static function totalTolerance(string $declared, int $rowCount, array $cfg): string
    {
        if ($cfg['override_section_tol_rub'] !== null) {
            return $cfg['override_section_tol_rub'];
        }

        $base = EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, $rowCount), 2), 2);
        $pct = EstimateBcMath::mul(EstimateBcMath::abs($declared), $cfg['section_tolerance_pct']);

        return EstimateBcMath::max($base, $pct);
    }
}
