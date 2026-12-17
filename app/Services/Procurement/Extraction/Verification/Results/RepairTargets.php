<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Results;

use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;

final readonly class RepairTargets
{
    /** @param  list<VerifiableRow>  $rows */
    public static function addRootFallback(VerifiableEstimate $estimate, array $rows, VerificationAccumulator $out): void
    {
        // When no section headers produced a SectionRepairTarget, attach a root target for reaskable Level 1/3 monetary errors
        // so ReaskPolicy can repair single-section / headerless estimates instead of prematurely skipping with no_repair_target.
        if ($out->repairTargets === []) {
            $fallbackDiag = null;
            foreach ($out->diagnostics as $diag) {
                if (! $diag->nonReaskable && in_array($diag->code, [
                    'grand_total_mismatch',
                    'vat_arithmetic_mismatch',
                    'usn_vat_mismatch',
                    'usn_cascade_vat_mismatch',
                    'usn_compensation_mismatch',
                    'row_arithmetic_mismatch',
                    'equipment_total_mismatch',
                    'nr_arithmetic_mismatch',
                    'sp_arithmetic_mismatch',
                ], true)) {
                    $fallbackDiag = $diag;
                    break;
                }
            }
            if ($fallbackDiag !== null) {
                $pages = array_values(array_filter(array_map(static fn (VerifiableRow $r): ?int => $r->pageNumber, $rows), static fn (?int $p): bool => $p !== null));
                [$pageStart, $pageEnd] = self::resolvePageBounds($pages);
                $out->repairTargets[] = new SectionRepairTarget(
                    sectionId: 'Итого по смете',
                    pageRange: self::formatPageRange($pages),
                    missingPositionNumbers: [],
                    declaredSubtotal: $fallbackDiag->actual ?? ($out->resolvedGrandTotal ?? '0.00'),
                    computedSubtotal: $fallbackDiag->expected ?? ($out->computedGrandTotal ?? '0.00'),
                    delta: $fallbackDiag->delta ?? ($out->grandTotalDelta ?? '0.00'),
                    anomalousRowIndexes: array_values(array_unique($out->anomalousRowIndexes)),
                    reason: $fallbackDiag->code,
                    estimateOrdinal: $estimate->ordinal,
                    sectionIdentity: "estimate:{$estimate->ordinal}:root",
                    pageStart: $pageStart,
                    pageEnd: $pageEnd,
                );
            }
        }
    }

    /**
     * @param  list<int>  $pages
     */
    public static function formatPageRange(array $pages): ?string
    {
        if ($pages === []) {
            return null;
        }
        $min = min($pages);
        $max = max($pages);

        return $min === $max ? (string) $min : "{$min}-{$max}";
    }

    /**
     * @param  list<int>  $pages
     * @return array{0: int|null, 1: int|null}
     */
    public static function resolvePageBounds(array $pages): array
    {
        if ($pages === []) {
            return [null, null];
        }

        return [min($pages), max($pages)];
    }
}
