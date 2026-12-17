<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Regulations;

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;

final readonly class Ks2Verifier
{
    /**
     * Уровень 4 (КС-2 ↔ ЛСР): накопленный объём по актам КС-2 `∑ Q_KS2 <= Q_LSR` по `(estimate_position_no, code)`.
     *
     * @param  list<VerifiableRow>  $rows
     */
    public static function verify(
        VerifiableEstimate $estimate,
        array $rows,
        VerificationContext $ctx,
        VerificationAccumulator $out,
    ): void {
        if ($ctx->pairedLsr === null) {
            return;
        }

        /** @var array<string, array{qty: numeric-string, base_unit: string}> $lsrVolumes */
        $lsrVolumes = [];
        foreach ($ctx->pairedLsr->rows as $lsrRow) {
            if ($lsrRow->rowType !== RowType::Item || $lsrRow->quantity === null) {
                continue;
            }
            $qty = EstimateBcMath::parse($lsrRow->quantity);
            if ($qty === null) {
                continue;
            }
            $key = self::ks2PositionKey($lsrRow->sourcePositionNumber, $lsrRow->code);
            if ($key === null) {
                continue;
            }
            $norm = UnitNormalizer::normalize($lsrRow->unit);
            $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
            $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
            if (! isset($lsrVolumes[$key])) {
                $lsrVolumes[$key] = ['qty' => $scaled, 'base_unit' => $baseUnit];
            } else {
                $lsrVolumes[$key]['qty'] = EstimateBcMath::add($lsrVolumes[$key]['qty'], $scaled, EstimateBcMath::QUANTITY_PRECISION);
            }
        }

        // Accumulate cumulative KS-2 volumes from paired prior acts + current act, tracking canonical base unit.
        /** @var array<string, numeric-string> $cumulativeKs2 */
        $cumulativeKs2 = [];
        /** @var array<string, string> $ks2BaseUnits */
        $ks2BaseUnits = [];
        /** @var array<string, bool> $unitMismatchKeys */
        $unitMismatchKeys = [];
        /** @var array<string, int> $rowIndexByKey */
        $rowIndexByKey = [];

        foreach ($ctx->pairedKs2Acts as $priorAct) {
            foreach ($priorAct->rows as $actRow) {
                if ($actRow->rowType !== RowType::Item || $actRow->quantity === null) {
                    continue;
                }
                $qty = EstimateBcMath::parse($actRow->quantity);
                $key = self::ks2PositionKey($actRow->estimatePositionNo ?? $actRow->sourcePositionNumber, $actRow->code);
                if ($qty === null || $key === null) {
                    continue;
                }
                $norm = UnitNormalizer::normalize($actRow->unit);
                $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
                if (isset($lsrVolumes[$key]) && $baseUnit !== '' && $lsrVolumes[$key]['base_unit'] !== '' && $baseUnit !== $lsrVolumes[$key]['base_unit']) {
                    $unitMismatchKeys[$key] = true;
                    $ks2BaseUnits[$key] ??= $baseUnit;
                }
                $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
                $cumulativeKs2[$key] = isset($cumulativeKs2[$key])
                    ? EstimateBcMath::add($cumulativeKs2[$key], $scaled, EstimateBcMath::QUANTITY_PRECISION)
                    : $scaled;
            }
        }

        foreach ($rows as $row) {
            if ($row->rowType !== RowType::Item || $row->quantity === null) {
                continue;
            }
            $qty = EstimateBcMath::parse($row->quantity);
            $key = self::ks2PositionKey($row->estimatePositionNo ?? $row->sourcePositionNumber, $row->code);
            if ($qty === null || $key === null) {
                continue;
            }
            $norm = UnitNormalizer::normalize($row->unit);
            $baseUnit = UnitNormalizer::canonicalBase($norm['unit_base']);
            if (isset($lsrVolumes[$key]) && $baseUnit !== '' && $lsrVolumes[$key]['base_unit'] !== '' && $baseUnit !== $lsrVolumes[$key]['base_unit']) {
                $unitMismatchKeys[$key] = true;
                $ks2BaseUnits[$key] = $baseUnit;
            }
            $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($qty, $norm['unit_multiplier']));
            $cumulativeKs2[$key] = isset($cumulativeKs2[$key])
                ? EstimateBcMath::add($cumulativeKs2[$key], $scaled, EstimateBcMath::QUANTITY_PRECISION)
                : $scaled;
            $rowIndexByKey[$key] = $row->rowIndex;
        }

        foreach ($cumulativeKs2 as $key => $cumQty) {
            if (! isset($lsrVolumes[$key])) {
                continue;
            }
            $rowIdx = $rowIndexByKey[$key] ?? null;
            if (isset($unitMismatchKeys[$key])) {
                $lsrBase = $lsrVolumes[$key]['base_unit'];
                $ks2Base = $ks2BaseUnits[$key] ?? '';
                $out->record(new VerificationDiagnostic(
                    code: 'ks2_lsr_unit_mismatch',
                    level: 4,
                    severity: 'error',
                    message: "КС-2 ({$key}): несовместимые единицы измерения «{$ks2Base}» (КС-2) и «{$lsrBase}» (ЛСР).",
                    rowIndex: $rowIdx,
                    expected: $lsrBase,
                    actual: $ks2Base,
                ));
                if ($rowIdx !== null) {
                    $out->anomalousRowIndexes[] = $rowIdx;
                }

                continue;
            }
            $lsrQty = $lsrVolumes[$key]['qty'];
            $excess = EstimateBcMath::sub($cumQty, $lsrQty, EstimateBcMath::QUANTITY_PRECISION);
            if (bccomp($excess, RoundingPolicy::QUANTITY_TOLERANCE, EstimateBcMath::QUANTITY_PRECISION) > 0) {
                $out->record(new VerificationDiagnostic(
                    code: 'ks2_cumulative_exceeds_lsr',
                    level: 4,
                    severity: 'error',
                    message: "КС-2 ({$key}): накопленный объём ∑Q_КС2 ({$cumQty}) превышает объём ЛСР ({$lsrQty}) на {$excess}.",
                    rowIndex: $rowIdx,
                    expected: $lsrQty,
                    actual: $cumQty,
                    delta: $excess,
                ));
                if ($rowIdx !== null) {
                    $out->anomalousRowIndexes[] = $rowIdx;
                }
            }
        }
    }

    private static function ks2PositionKey(?string $posNo, ?string $code): ?string
    {
        $p = trim($posNo ?? '');
        $c = mb_strtolower(trim($code ?? ''));
        if ($p === '' && $c === '') {
            return null;
        }

        return "{$p}|{$c}";
    }
}
