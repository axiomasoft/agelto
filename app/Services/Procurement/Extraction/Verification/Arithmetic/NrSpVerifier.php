<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Arithmetic;

use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Services\Procurement\Extraction\Verification\Regulations\RegulatoryAudit2026;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\VerificationSettings;
use App\Support\Numbers\EstimateBcMath;

/**
 * @phpstan-import-type VerifierConfig from VerificationSettings
 */
final readonly class NrSpVerifier
{
    /**
     * Вычисляет все 3 гипотезы округления итогового процента НР/СП (`04 §5.2`):
     * - (a) `integer`: `bcround(FOT * bcround(R_base * K, 0) / 100, 2)`
     * - (b) `two_decimals`: `bcround(FOT * bcround(R_base * K, 2) / 100, 2)`
     * - (c) `unrounded`: `bcround(FOT * (R_base * bcround(K, 7)) / 100, 2)`
     *
     * @param  numeric-string  $base
     * @param  numeric-string  $rateBase
     * @param  numeric-string  $coeff
     * @return array{integer: numeric-string, two_decimals: numeric-string, unrounded: numeric-string}
     */
    public static function evaluateNrSpHypotheses(string $base, string $rateBase, string $coeff = '1'): array
    {
        $kRounded7 = EstimateBcMath::roundCoefficient($coeff);
        $rawRate = EstimateBcMath::mul($rateBase, $kRounded7, EstimateBcMath::INTERMEDIATE_SCALE);

        $rateInt = EstimateBcMath::round($rawRate, 0);
        $rateTwo = EstimateBcMath::round($rawRate, 2);

        $compute = static function (string $effectiveRate) use ($base): string {
            $rateNum = EstimateBcMath::requireNumeric($effectiveRate);
            $product = EstimateBcMath::mul($base, $rateNum, EstimateBcMath::INTERMEDIATE_SCALE);

            return EstimateBcMath::roundMoney(EstimateBcMath::div($product, '100', EstimateBcMath::INTERMEDIATE_SCALE));
        };

        return [
            'integer' => $compute($rateInt),
            'two_decimals' => $compute($rateTwo),
            'unrounded' => $compute($rawRate),
        ];
    }

    /**
     * Class 6: Ремонтно-реставрационные работы (база 1984 г.) — отключаем инвариант «база = ФОТ»:
     * `НР = 21.9% от ПЗ` (или `85% от ОТ`), `СП = 8% от (ПЗ + НР)`.
     *
     * @param  numeric-string|null  $pz
     * @param  numeric-string  $ozp
     * @param  numeric-string|null  $nrAmount
     * @param  numeric-string|null  $spAmount
     * @param  VerifierConfig  $cfg
     */
    public static function verifyRestoration(
        VerifiableRow $row,
        ?string $pz,
        string $ozp,
        ?string $nrAmount,
        ?string $spAmount,
        array $cfg,
        VerificationAccumulator $out,
    ): void {
        if ($nrAmount !== null && $pz !== null) {
            $nrFromPz = EstimateBcMath::roundMoney(EstimateBcMath::mul($pz, '0.219'));
            $nrFromOzp = EstimateBcMath::roundMoney(EstimateBcMath::mul($ozp, '0.85'));
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($nrFromPz), $cfg['line_rounding_tolerance_pct']),
            );

            $matches = EstimateBcMath::withinTolerance($nrFromPz, $nrAmount, $tol, 2)
                || EstimateBcMath::withinTolerance($nrFromOzp, $nrAmount, $tol, 2);

            if (! $matches && $row->nrRateApplied !== null) {
                $rate = EstimateBcMath::parse($row->nrRateApplied);
                if ($rate !== null) {
                    $base = $row->nrSpBaseOverride === 'ozp' ? $ozp : $pz;
                    $custom = EstimateBcMath::roundMoney(EstimateBcMath::div(EstimateBcMath::mul($base, $rate), '100'));
                    $matches = EstimateBcMath::withinTolerance($custom, $nrAmount, $tol, 2);
                }
            }

            if (! $matches) {
                $out->record(new VerificationDiagnostic(
                    code: 'restoration_nr_sp_mismatch',
                    level: 2,
                    severity: 'error',
                    message: "Реставрация НР (row_index={$row->rowIndex}): ожидалось {$nrFromPz} (21.9% ПЗ) или {$nrFromOzp} (85% ОТ), получено {$nrAmount}.",
                    rowIndex: $row->rowIndex,
                    expected: $nrFromPz,
                    actual: $nrAmount,
                    delta: EstimateBcMath::sub($nrAmount, $nrFromPz, 2),
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
            }
        }

        if ($spAmount !== null && $pz !== null) {
            $spBase = EstimateBcMath::add($pz, $nrAmount ?? '0.00', 2);
            $expectedSp = EstimateBcMath::roundMoney(EstimateBcMath::mul($spBase, '0.08'));
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($expectedSp), $cfg['line_rounding_tolerance_pct']),
            );

            $matches = EstimateBcMath::withinTolerance($expectedSp, $spAmount, $tol, 2);
            if (! $matches && $row->spRateApplied !== null) {
                $rate = EstimateBcMath::parse($row->spRateApplied);
                if ($rate !== null) {
                    $custom = EstimateBcMath::roundMoney(EstimateBcMath::div(EstimateBcMath::mul($spBase, $rate), '100'));
                    $matches = EstimateBcMath::withinTolerance($custom, $spAmount, $tol, 2);
                }
            }

            if (! $matches) {
                $out->record(new VerificationDiagnostic(
                    code: 'restoration_nr_sp_mismatch',
                    level: 2,
                    severity: 'error',
                    message: "Реставрация СП (row_index={$row->rowIndex}): ожидалось {$expectedSp} (8% от ПЗ+НР), получено {$spAmount}.",
                    rowIndex: $row->rowIndex,
                    expected: $expectedSp,
                    actual: $spAmount,
                    delta: EstimateBcMath::sub($spAmount, $expectedSp, 2),
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
            }
        }
    }

    /**
     * Проверяет НР или СП по 3-гипотезному автодетектору округления процента (`04 §5.2`)
     * и независимому понижающему коэффициенту УСН (`0.85` для НР, `0.80` для СП).
     *
     * @param  'nr'|'sp'  $kind
     * @param  numeric-string  $base
     * @param  numeric-string  $declaredAmount
     * @param  numeric-string|null  $usmRequiredCoeff
     * @param  VerifierConfig  $cfg
     */
    public static function verifyLine(
        string $kind,
        int $rowIndex,
        string $base,
        ?string $rateBase,
        ?string $coeff,
        ?string $rateApplied,
        string $declaredAmount,
        array $cfg,
        VerificationAccumulator $out,
        bool $banProhibited209Coeffs = false,
        ?string $usmRequiredCoeff = null,
    ): void {
        $rBase = EstimateBcMath::parse($rateBase);
        $k = EstimateBcMath::parse($coeff) ?? '1';
        $rApplied = EstimateBcMath::parse($rateApplied);
        $mode = $cfg['nr_sp_rate_rounding_mode'];

        // Ban K=1.03 and K=1.15 from establishing valid NR arithmetic on applicable post-effective-date items (209/пр).
        $effectiveK = $k;
        $coeffWasBanned = false;
        if ($banProhibited209Coeffs) {
            foreach (RegulatoryAudit2026::BANNED_NR_COEFFS_209_PR as $banned) {
                if (bccomp($k, $banned, 4) === 0) {
                    $effectiveK = '1';
                    $coeffWasBanned = true;
                    break;
                }
            }
        }

        // Build candidate coefficients respecting independent USM NR (0.85) / SP (0.80) reduction.
        /** @var list<numeric-string> $candidateKs */
        $candidateKs = [$effectiveK];
        if ($usmRequiredCoeff !== null) {
            $swappedUsmCoeff = $usmRequiredCoeff === '0.85' ? '0.80' : '0.85';
            if ($coeff === null || $coeffWasBanned || bccomp($effectiveK, '1', 4) === 0) {
                $candidateKs = [$usmRequiredCoeff];
            } elseif (bccomp($effectiveK, $usmRequiredCoeff, 4) === 0) {
                $candidateKs = [$usmRequiredCoeff];
            } elseif (bccomp($effectiveK, $swappedUsmCoeff, 4) === 0 || bccomp($effectiveK, $usmRequiredCoeff, 4) > 0) {
                $candidateKs = [EstimateBcMath::multiplyCoefficients([$effectiveK, $usmRequiredCoeff])];
            } else {
                // When K < usmRequiredCoeff (e.g. 0.765 = 0.9 * 0.85), allow either K*usm or already-combined K.
                $candidateKs = [
                    EstimateBcMath::multiplyCoefficients([$effectiveK, $usmRequiredCoeff]),
                    $effectiveK,
                ];
            }
        }

        $matched = false;
        $referenceExpected = $declaredAmount;

        if ($rBase !== null) {
            $modesToTest = $mode === 'auto' ? ['integer', 'two_decimals', 'unrounded'] : [$mode];
            foreach ($candidateKs as $candIdx => $candidateK) {
                $hypotheses = self::evaluateNrSpHypotheses($base, $rBase, $candidateK);
                if ($candIdx === 0) {
                    $referenceExpected = $hypotheses[$mode === 'auto' ? 'two_decimals' : $mode] ?? $hypotheses['two_decimals'];
                }

                $exactMatches = [];
                $tolerantMatches = [];

                foreach ($modesToTest as $candidateMode) {
                    if (! isset($hypotheses[$candidateMode])) {
                        continue;
                    }
                    $expected = $hypotheses[$candidateMode];
                    if (EstimateBcMath::withinTolerance($expected, $declaredAmount, $cfg['line_rounding_tolerance_rub'], 2)) {
                        $exactMatches[] = $candidateMode;
                    } else {
                        $tol = EstimateBcMath::max(
                            $cfg['line_rounding_tolerance_rub'],
                            EstimateBcMath::mul(EstimateBcMath::abs($expected), $cfg['line_rounding_tolerance_pct']),
                        );
                        if (EstimateBcMath::withinTolerance($expected, $declaredAmount, $tol, 2)) {
                            $tolerantMatches[] = $candidateMode;
                        }
                    }
                }

                $winningModes = $exactMatches !== [] ? $exactMatches : $tolerantMatches;

                // When BOTH base rate and applied rate are supplied, applied_rate MUST agree with reconstructed rate(s).
                if ($rApplied !== null) {
                    $kRounded7 = EstimateBcMath::roundCoefficient($candidateK);
                    $rawRate = EstimateBcMath::mul($rBase, $kRounded7, EstimateBcMath::INTERMEDIATE_SCALE);
                    $allowedRates = [
                        'integer' => EstimateBcMath::round($rawRate, 0),
                        'two_decimals' => EstimateBcMath::round($rawRate, 2),
                        'unrounded' => $rawRate,
                    ];
                    $modesToCheckRate = $winningModes !== [] ? $winningModes : $modesToTest;
                    $rateAgrees = false;
                    foreach ($modesToCheckRate as $m) {
                        if (isset($allowedRates[$m]) && EstimateBcMath::withinTolerance($allowedRates[$m], $rApplied, '0.01', 4)) {
                            $rateAgrees = true;
                            break;
                        }
                    }
                    if (! $rateAgrees) {
                        $winningModes = [];
                    }
                }

                if ($winningModes !== []) {
                    foreach ($winningModes as $winningMode) {
                        $out->nrSpHits[$winningMode]++;
                        $matched = true;
                    }
                    break;
                }
            }
        } elseif ($rApplied !== null) {
            // Use printed applied_rate ONLY as fallback when base calculation cannot be reconstructed.
            $directExpected = EstimateBcMath::roundMoney(
                EstimateBcMath::div(EstimateBcMath::mul($base, $rApplied), '100'),
            );
            $referenceExpected = $directExpected;
            $tol = EstimateBcMath::max(
                $cfg['line_rounding_tolerance_rub'],
                EstimateBcMath::mul(EstimateBcMath::abs($directExpected), $cfg['line_rounding_tolerance_pct']),
            );
            if (EstimateBcMath::withinTolerance($directExpected, $declaredAmount, $tol, 2)) {
                $matched = true;
            }
        }

        if (! $matched) {
            $label = $kind === 'nr' ? 'НР' : 'СП';
            $code = $kind === 'nr' ? 'nr_arithmetic_mismatch' : 'sp_arithmetic_mismatch';
            $usmSuffix = $usmRequiredCoeff !== null ? " (УСН K={$usmRequiredCoeff})" : '';
            $out->record(new VerificationDiagnostic(
                code: $code,
                level: 2,
                severity: 'error',
                message: "Расчёт {$label}{$usmSuffix} (row_index={$rowIndex}): ФОТ={$base}, ожидалось {$referenceExpected} ≠ {$declaredAmount}.",
                rowIndex: $rowIndex,
                expected: $referenceExpected,
                actual: $declaredAmount,
                delta: EstimateBcMath::sub($declaredAmount, $referenceExpected, 2),
            ));
            $out->anomalousRowIndexes[] = $rowIndex;
        }
    }

    /**
     * @param  array{integer: int, two_decimals: int, unrounded: int}  $hits
     */
    public static function dominantMode(array $hits, string $configuredMode): ?string
    {
        if ($configuredMode !== 'auto') {
            return $configuredMode;
        }

        $max = max($hits);
        if ($max === 0) {
            return null;
        }

        // Prefer two_decimals -> integer -> unrounded on ties (most specific 421/пр / software convention).
        foreach (['two_decimals', 'integer', 'unrounded'] as $candidate) {
            if ($hits[$candidate] === $max) {
                return $candidate;
            }
        }

        return null;
    }
}
