<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Ai\Verification;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\TaxRegime;

/**
 * Полный результат 4-уровневой детерминированной верификации сметы (нормативы РФ 2026).
 */
final readonly class VerificationResult
{
    /**
     * @param  list<VerificationDiagnostic>  $diagnostics
     * @param  list<SectionRepairTarget>  $repairTargets
     * @param  list<int>  $anomalousRowIndexes
     * @param  array<int, list<RowQualityReason>>  $rowReasons
     * @param  array<int, list<string>>  $rowNotes
     * @param  list<string>  $notes
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public EstimateValidationStatus $status,
        public array $diagnostics = [],
        public array $repairTargets = [],
        public array $anomalousRowIndexes = [],
        public array $rowReasons = [],
        public array $rowNotes = [],
        public array $notes = [],
        public ?string $detectedNrSpRoundingMode = null,
        public bool $wholeRubleMode = false,
        public bool $scaleThousandDetected = false,
        public ?TaxRegime $detectedTaxRegime = null,
        public ?string $resolvedGrandTotal = null,
        public ?string $computedGrandTotal = null,
        public ?string $grandTotalDelta = null,
        public ?string $nmckVariancePct = null,
        public array $metadata = [],
    ) {}

    public function hasCode(string $code): bool
    {
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->code === $code) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<VerificationDiagnostic>
     */
    public function diagnosticsByCode(string $code): array
    {
        return array_values(array_filter(
            $this->diagnostics,
            static fn (VerificationDiagnostic $d): bool => $d->code === $code,
        ));
    }

    /**
     * @param  1|2|3|4  $level
     * @return list<VerificationDiagnostic>
     */
    public function diagnosticsByLevel(int $level): array
    {
        return array_values(array_filter(
            $this->diagnostics,
            static fn (VerificationDiagnostic $d): bool => $d->level === $level,
        ));
    }

    /** @var list<string> Диагностики, отражающие денежное/арифметическое расхождение (независимо от severity/reask). */
    public const array MONETARY_DISCREPANCY_CODES = [
        'vat_rate_inertia_20_vs_22',
        'vat_arithmetic_mismatch',
        'vat_transitional_recalc_error',
        'usn_compensation_mismatch',
        'usn_cascade_vat_mismatch',
        'row_arithmetic_mismatch',
        'resource_arithmetic_mismatch',
        'equipment_total_mismatch',
        'nr_arithmetic_mismatch',
        'sp_arithmetic_mismatch',
        'restoration_nr_sp_mismatch',
        'section_subtotal_mismatch',
        'subsection_subtotal_mismatch',
        'grand_total_mismatch',
        'returnable_included_in_total',
        'returnable_to_pay_mismatch',
        'bim_zpm_double_counted',
        'unaccounted_material_reverse_price_mismatch',
        'ks3_period_balance_violation',
        'ks3_ks2_reconciliation_mismatch',
        'ks3_monotonicity_violation',
        'invalid_numeric_value',
    ];

    public function hasErrors(): bool
    {
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->severity === 'error') {
                return true;
            }
        }

        return false;
    }

    public function hasMonetaryDiscrepancy(): bool
    {
        if ($this->repairTargets !== [] || $this->hasErrors() || $this->grandTotalDelta !== null) {
            return true;
        }

        foreach ($this->diagnostics as $diagnostic) {
            if (in_array($diagnostic->code, self::MONETARY_DISCREPANCY_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Структурированный payload для `prc_estimates.validation_notes` (в т.ч. для терминального
     * исхода `arithmetic_discrepancy_flagged` в Filament).
     *
     * @return array<string, mixed>
     */
    public function structuredValidationNotes(?string $reaskReason = null, ?int $reaskAttempts = null): array
    {
        $primaryDelta = $this->grandTotalDelta;
        if ($primaryDelta === null && $this->repairTargets !== []) {
            $primaryDelta = $this->repairTargets[0]->delta;
        }

        return array_filter([
            'status' => $this->status->value,
            'diagnostic_codes' => array_values(array_unique(array_map(
                static fn (VerificationDiagnostic $d): string => $d->code,
                $this->diagnostics,
            ))),
            'diagnostics' => array_map(
                static fn (VerificationDiagnostic $d): array => $d->toArray(),
                $this->diagnostics,
            ),
            'anomalous_row_indexes' => $this->anomalousRowIndexes,
            'delta' => $primaryDelta,
            'repair_targets' => array_map(
                static fn (SectionRepairTarget $t): array => $t->toArray(),
                $this->repairTargets,
            ),
            'nr_sp_rounding_mode' => $this->detectedNrSpRoundingMode,
            'tax_regime' => $this->detectedTaxRegime?->value,
            'scale_thousand_detected' => $this->scaleThousandDetected ? true : null,
            'whole_ruble_mode' => $this->wholeRubleMode ? true : null,
            'non_additive_with_estimates' => ($this->metadata['non_additive_with_estimates'] ?? false) === true ? true : null,
            'nmck_variance_pct' => $this->nmckVariancePct,
            'reask_reason' => $reaskReason,
            'reask_attempts' => $reaskAttempts,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
