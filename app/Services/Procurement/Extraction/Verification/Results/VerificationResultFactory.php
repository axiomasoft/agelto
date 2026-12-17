<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification\Results;

use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;

final readonly class VerificationResultFactory
{
    public static function create(VerificationAccumulator $out): VerificationResult
    {
        $hasSuspiciousDiagnostic = false;
        foreach ($out->diagnostics as $diag) {
            if ($diag->severity === 'error') {
                $hasSuspiciousDiagnostic = true;
                break;
            }
            if ($diag->severity === 'warning' && ! in_array($diag->code, ['audit_209_pr_banned_coeff', 'audit_210_pr_sp_range'], true)) {
                $hasSuspiciousDiagnostic = true;
                break;
            }
        }

        $status = match (true) {
            $out->severeCompleteness => EstimateValidationStatus::Invalid,
            $out->repairTargets !== [] || $hasSuspiciousDiagnostic => EstimateValidationStatus::Suspicious,
            default => EstimateValidationStatus::Valid,
        };

        return new VerificationResult(
            status: $status,
            diagnostics: $out->diagnostics,
            repairTargets: $out->repairTargets,
            anomalousRowIndexes: array_values(array_unique($out->anomalousRowIndexes)),
            rowReasons: $out->rowReasons,
            rowNotes: $out->rowNotes,
            notes: $out->notes,
            detectedNrSpRoundingMode: $out->detectedNrSpRoundingMode,
            wholeRubleMode: $out->wholeRubleMode,
            scaleThousandDetected: $out->scaleThousandDetected,
            detectedTaxRegime: $out->detectedTaxRegime,
            resolvedGrandTotal: $out->resolvedGrandTotal,
            computedGrandTotal: $out->computedGrandTotal,
            grandTotalDelta: $out->grandTotalDelta,
            nmckVariancePct: $out->nmckVariancePct,
            metadata: $out->metadata,
        );
    }
}
