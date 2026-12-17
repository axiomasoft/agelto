<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Regulations;

use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\RowType;
use App\Services\Procurement\Extraction\Verification\EstimateRowName;
use App\Services\Procurement\Extraction\Verification\Results\RepairTargets;
use App\Services\Procurement\Extraction\Verification\Results\VerificationAccumulator;
use App\Services\Procurement\Extraction\Verification\Totals\TotalClassifier;
use App\Support\Numbers\EstimateBcMath;

final readonly class Ks3Verifier
{
    /**
     * Уровень 4 (КС-3, ОКУД 0322001):
     * 1. Монотонность `гр.4 >= гр.5 >= гр.6 >= 0` (при отсутствии сторно).
     * 2. Рекуррентный баланс периодов: `гр.4_t = гр.4_{t-1} + гр.6_t` и внутри года `гр.5_t = гр.5_{t-1} + гр.6_t`.
     * 3. Кросс-инвариант КС-3 ↔ КС-2: `гр.6 КС-3 (без НДС) = ∑ КС-2 (без НДС) + прямые затраты`.
     *
     * @param  list<VerifiableRow>  $rows
     * @param  array<string, list<string>>  $aliases
     */
    public static function verify(
        VerifiableEstimate $estimate,
        array $rows,
        VerificationContext $ctx,
        array $aliases,
        VerificationAccumulator $out,
    ): void {
        $ks3Rows = array_values(array_filter(
            $rows,
            static fn (VerifiableRow $r): bool => $r->ks3SinceStart !== null
                || $r->ks3SinceYearStart !== null
                || $r->ks3ReportingPeriod !== null,
        ));

        // 1. Monotonicity check: col4 >= col5 >= col6 >= 0 (unless deductible/storno).
        foreach ($ks3Rows as $row) {
            if ($row->isDeductible) {
                continue;
            }
            $col4 = EstimateBcMath::parse($row->ks3SinceStart);
            $col5 = EstimateBcMath::parse($row->ks3SinceYearStart);
            $col6 = EstimateBcMath::parse($row->ks3ReportingPeriod);

            $violated = false;
            if ($col6 !== null && bccomp($col6, '0', 2) < 0) {
                $violated = true;
            }
            if ($col5 !== null && $col6 !== null && bccomp($col5, $col6, 2) < 0) {
                $violated = true;
            }
            if ($col4 !== null && $col5 !== null && bccomp($col4, $col5, 2) < 0) {
                $violated = true;
            }
            if ($col4 !== null && $col6 !== null && bccomp($col4, $col6, 2) < 0) {
                $violated = true;
            }

            if ($violated) {
                $msg = "КС-3 (row_index={$row->rowIndex}): нарушена монотонность гр.4 ({$col4}) >= гр.5 ({$col5}) >= гр.6 ({$col6}) >= 0.";
                $out->record(new VerificationDiagnostic(
                    code: 'ks3_monotonicity_violation',
                    level: 4,
                    severity: 'error',
                    message: $msg,
                    rowIndex: $row->rowIndex,
                    context: ['since_start' => $col4, 'since_year_start' => $col5, 'reporting_period' => $col6],
                ));
                $out->anomalousRowIndexes[] = $row->rowIndex;
                $out->repairTargets[] = new SectionRepairTarget(
                    sectionId: "КС-3:{$row->name}",
                    pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                    missingPositionNumbers: [],
                    declaredSubtotal: $col4 ?? '0.00',
                    computedSubtotal: $col5 ?? ($col6 ?? '0.00'),
                    delta: EstimateBcMath::sub($col4 ?? '0.00', $col5 ?? ($col6 ?? '0.00'), 2),
                    anomalousRowIndexes: [$row->rowIndex],
                    reason: 'ks3_invariant_break',
                    estimateOrdinal: $estimate->ordinal,
                    sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                    pageStart: $row->pageNumber,
                    pageEnd: $row->pageNumber,
                );
            }
        }

        // 2. Recurrent period balance against previous KS-3 (t-1).
        if ($ctx->previousKs3 !== null) {
            /** @var array<string, VerifiableRow> $prevMap */
            $prevMap = [];
            foreach ($ctx->previousKs3->rows as $prevRow) {
                if ($prevRow->ks3SinceStart === null && $prevRow->ks3SinceYearStart === null) {
                    continue;
                }
                $prevMap[self::ks3RowMatchKey($prevRow)] = $prevRow;
            }

            $sameYear = self::ks3SameCalendarYear($ctx->previousKs3->passport, $estimate->passport);

            foreach ($ks3Rows as $row) {
                $prevRow = $prevMap[self::ks3RowMatchKey($row)]
                    ?? (count($ks3Rows) === 1 && count($prevMap) === 1 ? array_values($prevMap)[0] : null);
                if ($prevRow === null) {
                    continue;
                }

                $col4 = EstimateBcMath::parse($row->ks3SinceStart);
                $col5 = EstimateBcMath::parse($row->ks3SinceYearStart);
                $col6 = EstimateBcMath::parse($row->ks3ReportingPeriod);
                $prev4 = EstimateBcMath::parse($prevRow->ks3SinceStart);
                $prev5 = EstimateBcMath::parse($prevRow->ks3SinceYearStart);

                if ($col4 !== null && $prev4 !== null && $col6 !== null) {
                    $expected4 = EstimateBcMath::roundMoney(EstimateBcMath::add($prev4, $col6));
                    if (! EstimateBcMath::withinTolerance($expected4, $col4, '0.02', 2)) {
                        $delta = EstimateBcMath::sub($col4, $expected4, 2);
                        $out->record(new VerificationDiagnostic(
                            code: 'ks3_period_balance_violation',
                            level: 4,
                            severity: 'error',
                            message: "КС-3 баланс с начала работ (row_index={$row->rowIndex}): гр.4_t ({$col4}) ≠ гр.4_{t-1} ({$prev4}) + гр.6_t ({$col6}) = {$expected4}.",
                            rowIndex: $row->rowIndex,
                            expected: $expected4,
                            actual: $col4,
                            delta: $delta,
                        ));
                        $out->anomalousRowIndexes[] = $row->rowIndex;
                        $out->repairTargets[] = new SectionRepairTarget(
                            sectionId: "КС-3:{$row->name}",
                            pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                            missingPositionNumbers: [],
                            declaredSubtotal: $col4,
                            computedSubtotal: $expected4,
                            delta: $delta,
                            anomalousRowIndexes: [$row->rowIndex],
                            reason: 'ks3_invariant_break',
                            estimateOrdinal: $estimate->ordinal,
                            sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                            pageStart: $row->pageNumber,
                            pageEnd: $row->pageNumber,
                        );
                    }
                }

                if ($sameYear && $col5 !== null && $prev5 !== null && $col6 !== null) {
                    $expected5 = EstimateBcMath::roundMoney(EstimateBcMath::add($prev5, $col6));
                    if (! EstimateBcMath::withinTolerance($expected5, $col5, '0.02', 2)) {
                        $delta = EstimateBcMath::sub($col5, $expected5, 2);
                        $out->record(new VerificationDiagnostic(
                            code: 'ks3_period_balance_violation',
                            level: 4,
                            severity: 'error',
                            message: "КС-3 баланс с начала года (row_index={$row->rowIndex}): гр.5_t ({$col5}) ≠ гр.5_{t-1} ({$prev5}) + гр.6_t ({$col6}) = {$expected5}.",
                            rowIndex: $row->rowIndex,
                            expected: $expected5,
                            actual: $col5,
                            delta: $delta,
                        ));
                        $out->anomalousRowIndexes[] = $row->rowIndex;
                        $out->repairTargets[] = new SectionRepairTarget(
                            sectionId: "КС-3:{$row->name}",
                            pageRange: $row->pageNumber !== null ? (string) $row->pageNumber : null,
                            missingPositionNumbers: [],
                            declaredSubtotal: $col5,
                            computedSubtotal: $expected5,
                            delta: $delta,
                            anomalousRowIndexes: [$row->rowIndex],
                            reason: 'ks3_invariant_break',
                            estimateOrdinal: $estimate->ordinal,
                            sectionIdentity: "estimate:{$estimate->ordinal}:ks3:{$row->rowIndex}",
                            pageStart: $row->pageNumber,
                            pageEnd: $row->pageNumber,
                        );
                    }
                }
            }
        }

        // 3. Reconcile KS-3 column 6 (summary rows FIRST) against footer subtotal AND paired KS-2 acts.
        $ks3RowsCol6Total = self::resolveKs3ReportingPeriodTotal($estimate, $ks3Rows, $aliases);
        $ks3FooterNoVat = self::resolveKs3FooterSubtotalNoVat($estimate, $aliases);

        if ($ks3RowsCol6Total !== null && $ks3FooterNoVat !== null && ! EstimateBcMath::withinTolerance($ks3RowsCol6Total, $ks3FooterNoVat, '0.05', 2)) {
            $delta = EstimateBcMath::sub($ks3FooterNoVat, $ks3RowsCol6Total, 2);
            $out->record(new VerificationDiagnostic(
                code: 'ks3_period_balance_violation',
                level: 4,
                severity: 'error',
                message: "Сверка КС-3: итог гр.6 по строкам ({$ks3RowsCol6Total}) ≠ итогу без НДС в концовке ({$ks3FooterNoVat}).",
                expected: $ks3RowsCol6Total,
                actual: $ks3FooterNoVat,
                delta: $delta,
            ));
            $ks3Pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $ks3Rows), static fn (?int $p): bool => $p !== null));
            [$ks3Start, $ks3End] = RepairTargets::resolvePageBounds($ks3Pages);
            $out->repairTargets[] = new SectionRepairTarget(
                sectionId: 'КС-3:итог_отчётного_периода',
                pageRange: RepairTargets::formatPageRange($ks3Pages),
                missingPositionNumbers: [],
                declaredSubtotal: $ks3FooterNoVat,
                computedSubtotal: $ks3RowsCol6Total,
                delta: $delta,
                anomalousRowIndexes: array_map(static fn (VerifiableRow $r): int => $r->rowIndex, $ks3Rows),
                reason: 'ks3_invariant_break',
                estimateOrdinal: $estimate->ordinal,
                sectionIdentity: "estimate:{$estimate->ordinal}:ks3:footer",
                pageStart: $ks3Start,
                pageEnd: $ks3End,
            );
        }

        if ($ctx->pairedKs2Acts !== []) {
            $ks2Sum = '0.00';
            foreach ($ctx->pairedKs2Acts as $act) {
                $actSubtotal = self::resolveEstimateSubtotalNoVat($act, $aliases);
                if ($actSubtotal !== null) {
                    $ks2Sum = EstimateBcMath::add($ks2Sum, $actSubtotal, 2);
                }
            }
            $direct = EstimateBcMath::parse($ctx->ks3DirectCostsWithoutKs2) ?? '0.00';
            $expectedCol6 = EstimateBcMath::roundMoney(EstimateBcMath::add($ks2Sum, $direct));

            $ks3Col6Total = $ks3RowsCol6Total ?? $ks3FooterNoVat;
            if ($ks3Col6Total !== null) {
                $tol = EstimateBcMath::max('0.05', bcmul('0.01', (string) max(1, count($ctx->pairedKs2Acts)), 2), 2);
                if (! EstimateBcMath::withinTolerance($expectedCol6, $ks3Col6Total, $tol, 2)) {
                    $delta = EstimateBcMath::sub($ks3Col6Total, $expectedCol6, 2);
                    $out->record(new VerificationDiagnostic(
                        code: 'ks3_ks2_reconciliation_mismatch',
                        level: 4,
                        severity: 'error',
                        message: "Сверка КС-3↔КС-2: итог гр.6 КС-3 ({$ks3Col6Total}) ≠ ∑КС-2 ({$ks2Sum}) + прямые ({$direct}) = {$expectedCol6}.",
                        expected: $expectedCol6,
                        actual: $ks3Col6Total,
                        delta: $delta,
                    ));
                    $ks3Pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $ks3Rows), static fn (?int $p): bool => $p !== null));
                    [$ks3Start, $ks3End] = RepairTargets::resolvePageBounds($ks3Pages);
                    $out->repairTargets[] = new SectionRepairTarget(
                        sectionId: 'КС-3:итог_отчётного_периода',
                        pageRange: RepairTargets::formatPageRange($ks3Pages),
                        missingPositionNumbers: [],
                        declaredSubtotal: $ks3Col6Total,
                        computedSubtotal: $expectedCol6,
                        delta: $delta,
                        anomalousRowIndexes: array_map(static fn (VerifiableRow $r): int => $r->rowIndex, $ks3Rows),
                        reason: 'ks3_invariant_break',
                        estimateOrdinal: $estimate->ordinal,
                        sectionIdentity: "estimate:{$estimate->ordinal}:ks3:footer",
                        pageStart: $ks3Start,
                        pageEnd: $ks3End,
                    );
                }
            }
        }
    }

    private static function ks3RowMatchKey(VerifiableRow $row): string
    {
        $code = mb_strtolower(trim($row->code ?? ''));
        if ($code !== '') {
            return 'code:'.$code;
        }
        $pos = trim($row->sourcePositionNumber ?? '');
        if ($pos !== '') {
            return 'pos:'.$pos;
        }

        return 'name:'.EstimateRowName::prefix($row->name);
    }

    private static function ks3SameCalendarYear(VerifiablePassport $prev, VerifiablePassport $curr): bool
    {
        $prevDate = $prev->periodEnd ?? $prev->documentDate;
        $currDate = $curr->periodEnd ?? $curr->documentDate;
        if ($prevDate === null || $currDate === null || strlen($prevDate) < 4 || strlen($currDate) < 4) {
            return true;
        }

        return substr($prevDate, 0, 4) === substr($currDate, 0, 4);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private static function resolveEstimateSubtotalNoVat(VerifiableEstimate $estimate, array $aliases): ?string
    {
        foreach ($estimate->totals as $node) {
            if (TotalClassifier::classify($node, $aliases) === 'subtotal_no_vat') {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    return EstimateBcMath::roundMoney($val);
                }
            }
        }

        $sum = '0.00';
        $hasItems = false;
        foreach ($estimate->rows as $row) {
            if ($row->rowType === RowType::Item && $row->totalPriceCurr !== null) {
                $val = EstimateBcMath::parse($row->totalPriceCurr);
                if ($val !== null) {
                    $sum = EstimateBcMath::add($sum, EstimateBcMath::roundMoney($val), 2);
                    $hasItems = true;
                }
            }
        }

        return $hasItems ? $sum : EstimateBcMath::parse($estimate->totalAmount);
    }

    /**
     * Computes KS-3 reporting period (col 6) FIRST from summary rows / KS-3 rows before footer fallback.
     *
     * @param  list<VerifiableRow>  $ks3Rows
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private static function resolveKs3ReportingPeriodTotal(VerifiableEstimate $estimate, array $ks3Rows, array $aliases): ?string
    {
        $summaryRows = array_values(array_filter(
            $ks3Rows,
            static fn (VerifiableRow $r): bool => $r->rowType === RowType::SummaryRow && $r->ks3ReportingPeriod !== null,
        ));
        $sourceRows = $summaryRows !== [] ? $summaryRows : $ks3Rows;

        if (count($sourceRows) === 1 && $sourceRows[0]->ks3ReportingPeriod !== null) {
            $val = EstimateBcMath::parse($sourceRows[0]->ks3ReportingPeriod);

            return $val !== null ? EstimateBcMath::roundMoney($val) : null;
        }

        $sum = '0.00';
        $hasAny = false;
        foreach ($sourceRows as $row) {
            $val = EstimateBcMath::parse($row->ks3ReportingPeriod);
            if ($val !== null) {
                $sum = EstimateBcMath::add($sum, EstimateBcMath::roundMoney($val), 2);
                $hasAny = true;
            }
        }

        if ($hasAny) {
            return $sum;
        }

        return self::resolveKs3FooterSubtotalNoVat($estimate, $aliases);
    }

    /**
     * @param  array<string, list<string>>  $aliases
     * @return numeric-string|null
     */
    private static function resolveKs3FooterSubtotalNoVat(VerifiableEstimate $estimate, array $aliases): ?string
    {
        foreach ($estimate->totals as $node) {
            if (TotalClassifier::classify($node, $aliases) === 'subtotal_no_vat') {
                $val = EstimateBcMath::parse($node->value);
                if ($val !== null) {
                    return EstimateBcMath::roundMoney($val);
                }
            }
        }

        return null;
    }
}
