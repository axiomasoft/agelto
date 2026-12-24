<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\ReaskDecision;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Dto\Procurement\Ai\Verification\VerificationResult;
use App\Enums\Procurement\Ai\AnalysisTrack;
use App\Enums\Procurement\Ai\Execution\RepairDeclineReason;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Estimate\DiscrepancyTriageClass;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Settings\EstimateParsingSettings;
use App\Support\Json\StringKeyMap;
use App\Support\Numbers\EstimateBcMath;
use InvalidArgumentException;
use Throwable;

/**
 * Бюджетный контроллер точечного переспроса (`04 §6`): заменяет мгновенный `AiResponseInvalid`
 * на управляемый ремонт проблемного раздела с жёстким лимитом попыток (`max 1` на документ) и
 * бюджетным потолком (`<= 35%`). При исчерпании бюджета/попыток смета публикуется со статусом
 * `arithmetic_discrepancy_flagged` и структурированными диагностиками (никогда не выбрасывается).
 */
final readonly class ReaskPolicy
{
    public const string REPAIR_PURPOSE = TaskPurpose::Repair->value;

    public const string REPAIR_PROMPT_STEP = 'extraction:repair';

    public const string DEFAULT_ESCALATION_MODEL = 'gpt-6.2-sol';

    public const string DEFAULT_ESCALATION_EFFORT = 'medium';

    public const int DEFAULT_MAX_REASKS = EstimateParsingSettings::MAX_REASKS_PER_DOCUMENT_CEILING;

    /** @var numeric-string */
    public const string DEFAULT_BUDGET_CAP_RATIO = '0.35';

    /** @var list<string> Детерминированные треки без LLM-галлюцинаций чисел (reask запрещён). */
    public const array DETERMINISTIC_TRACKS = [
        AnalysisTrack::Track1Native->value,
        AnalysisTrack::Track2aHybridExcel->value,
        AnalysisTrack::Track2aSmetaRuStructured->value,
    ];

    /** @var list<string> Диагностики, на которые строго запрещено тратить токены переспроса. */
    public const array NON_REASKABLE_CODES = [
        'scale_thousand_detected',
        'vat_rate_inertia_20_vs_22',
        'unit_multiplier_mismatch',
        'incomplete_arps_resources',
        'vor_formula_mismatch',
        'vor_formula_invalid',
        'vor_missing_quantity',
        'vor_lsr_volume_mismatch',
        'vor_lsr_unit_mismatch',
        'vor_unexpected_price',
        'missing_prices',
        'audit_209_pr_banned_coeff',
        'audit_210_pr_sp_range',
        'nmck_variance_recorded',
        'model_unreadable_fields',
    ];

    /** @var list<string> Запрещённые модели эскалации (02 / R1 policy). */
    private const array BANNED_ESCALATION_MODELS = [
        'gemini-4-argon',
    ];

    public function __construct(
        private ?EstimateParsingSettings $settings = null,
    ) {}

    /**
     * ReaskPolicy v2: 5-class deterministic discrepancy triage prior to spending repair tokens.
     */
    public function triage(
        VerificationResult $result,
        ?string $analysisTrack = null,
        ?float $ocrPageRatio = null,
    ): DiscrepancyTriageClass {
        if ($analysisTrack !== null && in_array($analysisTrack, self::DETERMINISTIC_TRACKS, true)) {
            return DiscrepancyTriageClass::ProbableAuthorError;
        }

        $codes = array_map(static fn (VerificationDiagnostic $d): string => $d->code, $result->diagnostics);
        foreach ($codes as $code) {
            if (str_contains($code, 'column_swap') || str_contains($code, 'scale_thousand')) {
                return DiscrepancyTriageClass::SystematicColSwap;
            }
            if (str_contains($code, 'deductible') || str_contains($code, 'returnable')) {
                return DiscrepancyTriageClass::SignOrReturnable;
            }
        }

        $maxAbsDelta = '0.00';
        foreach ($result->repairTargets as $target) {
            $parsed = EstimateBcMath::parse($target->delta);
            if ($parsed === null) {
                continue;
            }
            $abs = EstimateBcMath::abs($parsed, 8);
            if (bccomp($abs, $maxAbsDelta, 8) > 0) {
                $maxAbsDelta = $abs;
            }
        }

        if ($result->repairTargets !== [] && bccomp($maxAbsDelta, '0.05', 8) <= 0) {
            return DiscrepancyTriageClass::RoundingDrift;
        }

        // Pure digital vector/Excel source with zero OCR pages and only isolated arithmetic mismatches:
        // classify as probable author discrepancy unless rows are missing.
        $hasMissingRows = false;
        foreach ($result->repairTargets as $target) {
            if ($target->missingPositionNumbers !== []) {
                $hasMissingRows = true;
                break;
            }
        }
        if ($ocrPageRatio !== null && $ocrPageRatio <= 0.0001 && ! $hasMissingRows && $result->repairTargets !== []) {
            return DiscrepancyTriageClass::ProbableAuthorError;
        }

        return DiscrepancyTriageClass::LikelyExtractionError;
    }

    public function decide(VerificationResult $result, ReaskBudgetContext $budget): ReaskDecision
    {
        if ($budget->reaskCount < 0) {
            throw new InvalidArgumentException('ReaskPolicy reaskCount must be non-negative.');
        }

        // Validate every supplied cost input as a well-formed non-negative decimal string before any decision.
        $primaryCost = $budget->primaryCostUsd !== null
            ? $this->requireNonNegativeCost($budget->primaryCostUsd, 'primaryCostUsd')
            : null;
        $nextCost = $budget->reaskEstimatedCostUsd !== null
            ? $this->requireNonNegativeCost($budget->reaskEstimatedCostUsd, 'reaskEstimatedCostUsd')
            : null;
        $cumulativeCost = $this->requireNonNegativeCost($budget->cumulativeReaskCostUsd, 'cumulativeReaskCostUsd');

        if ($budget->discrepancyRatio !== null) {
            $explicitRatio = EstimateBcMath::parse($budget->discrepancyRatio);
            if ($explicitRatio === null || bccomp($explicitRatio, '0', 8) < 0) {
                throw new InvalidArgumentException('ReaskPolicy discrepancyRatio must be a non-negative numeric decimal.');
            }
        }

        $maxReasks = $this->resolveMaxReasks();
        $capRatio = $this->resolveBudgetCapRatio();

        // 1. Track 1 (XML/GSFX/ARPS) & Track 2a (deterministic Excel/Smeta.ru cells): confirmed source error — NEVER reask!
        if ($budget->analysisTrack !== null && in_array($budget->analysisTrack, self::DETERMINISTIC_TRACKS, true)) {
            return $this->terminalDecision($result, $budget, 'deterministic_track_source_error');
        }

        // 2. No repair target (or only non-reaskable deterministic diagnostics): NEVER spend tokens on reask!
        if ($result->repairTargets === []) {
            $reason = $this->hasOnlyNonReaskableDiagnostics($result)
                ? 'only_non_reaskable_diagnostics'
                : 'no_repair_target';

            return $this->terminalDecision($result, $budget, $reason);
        }

        // 3. Hard attempt cap (max 1 targeted arithmetic re-ask per document — NEVER infinite loop!).
        if ($budget->reaskCount >= $maxReasks) {
            return $this->terminalDecision($result, $budget, RepairDeclineReason::ReaskExhausted->value);
        }

        // 4. Hard discrepancy ratio cap (<= 35%, derived from repair target amounts when omitted).
        $effectiveRatio = $this->resolveDiscrepancyRatio($result, $budget->discrepancyRatio);
        if ($effectiveRatio === null || bccomp($effectiveRatio, $capRatio, 8) > 0) {
            return $this->terminalDecision($result, $budget, 'discrepancy_ratio_exceeded');
        }

        // 5. Missing/unavailable/zero pricing is ALWAYS a terminal budget decision (NEVER approve primary=0 & estimated=0).
        if ($primaryCost === null || $nextCost === null || bccomp($nextCost, '0', 8) <= 0) {
            return $this->terminalDecision($result, $budget, RepairDeclineReason::BudgetPricingUnavailable->value);
        }

        if (bccomp($primaryCost, '0', 8) <= 0) {
            return $this->terminalDecision($result, $budget, RepairDeclineReason::BudgetCapExceeded->value);
        }

        // 6. Hard budget ceiling (BCMath, scale = 8): cumulative + next <= primary_cost * 0.35.
        $projectedTotal = EstimateBcMath::add($cumulativeCost, $nextCost, 8);
        $budgetLimit = EstimateBcMath::mul($primaryCost, $capRatio, 8);

        if (bccomp($projectedTotal, $budgetLimit, 8) > 0) {
            return $this->terminalDecision($result, $budget, RepairDeclineReason::BudgetCapExceeded->value);
        }

        // 6. Approved targeted repair on ONLY the problematic section(s)/page(s).
        $model = $this->resolveEscalationModel($budget->escalationModel);
        $effort = $this->resolveEscalationEffort($model, $budget->escalationEffort);

        return new ReaskDecision(
            shouldReask: true,
            reason: 'repair_target_approved',
            targets: $result->repairTargets,
            purpose: self::REPAIR_PURPOSE,
            promptStep: self::REPAIR_PROMPT_STEP,
            escalationModel: $model,
            escalationEffort: $effort,
            repairPayload: $this->buildRepairPayload($result->repairTargets, $budget),
            terminalStatus: null,
            structuredValidationNotes: null,
        );
    }

    private function terminalDecision(VerificationResult $result, ReaskBudgetContext $budget, string $reason): ReaskDecision
    {
        // Track unresolved monetary arithmetic discrepancies independently of reask eligibility or warning severity.
        $hasUnresolvedDiscrepancy = $result->hasMonetaryDiscrepancy();

        // Потеря позиций приоритетнее общей пометки об арифметическом расхождении.
        $terminalStatus = match (true) {
            $result->status === EstimateValidationStatus::Invalid => EstimateValidationStatus::Invalid,
            $result->hasCode('cost_coverage_shortfall') => EstimateValidationStatus::Suspicious,
            $hasUnresolvedDiscrepancy => EstimateValidationStatus::ArithmeticDiscrepancyFlagged,
            default => $result->status,
        };

        $structuredNotes = null;
        if ($hasUnresolvedDiscrepancy || $result->diagnostics !== []) {
            $structuredNotes = $result->structuredValidationNotes(
                reaskReason: $reason,
                reaskAttempts: $budget->reaskCount,
            );
            $structuredNotes['status'] = $terminalStatus->value;
        }

        return new ReaskDecision(
            shouldReask: false,
            reason: $reason,
            targets: $result->repairTargets,
            purpose: null,
            promptStep: null,
            escalationModel: null,
            escalationEffort: null,
            repairPayload: null,
            terminalStatus: $terminalStatus,
            structuredValidationNotes: $structuredNotes,
        );
    }

    private function hasOnlyNonReaskableDiagnostics(VerificationResult $result): bool
    {
        if ($result->diagnostics === []) {
            return false;
        }

        foreach ($result->diagnostics as $diag) {
            if (! $this->isNonReaskableDiagnostic($diag)) {
                return false;
            }
        }

        return true;
    }

    private function isNonReaskableDiagnostic(VerificationDiagnostic $diagnostic): bool
    {
        return $diagnostic->nonReaskable
            || in_array($diagnostic->code, self::NON_REASKABLE_CODES, true);
    }

    /**
     * @param  list<SectionRepairTarget>  $targets
     * @return array<string, mixed>
     */
    private function buildRepairPayload(array $targets, ReaskBudgetContext $budget): array
    {
        return array_filter([
            'attempt' => $budget->reaskCount + 1,
            'previous_job_id' => $budget->previousJobId,
            'targets' => array_map(static fn (SectionRepairTarget $t): array => $t->toArray(), $targets),
        ], static fn (mixed $v): bool => $v !== null);
    }

    private function resolveEscalationModel(?string $requested): string
    {
        $candidate = $requested !== null && trim($requested) !== '' ? trim($requested) : self::DEFAULT_ESCALATION_MODEL;

        if (in_array(strtolower($candidate), self::BANNED_ESCALATION_MODELS, true)) {
            throw new InvalidArgumentException("Escalation model '{$candidate}' is banned by 2026 policy.");
        }

        return $candidate;
    }

    private function resolveEscalationEffort(string $model, ?string $requested): string
    {
        if ($requested !== null && trim($requested) !== '') {
            return trim($requested);
        }

        return str_starts_with(strtolower($model), 'gemini-') ? 'MEDIUM' : self::DEFAULT_ESCALATION_EFFORT;
    }

    private function resolveMaxReasks(): int
    {
        $snapshot = $this->readSettingsArray();
        $max = $snapshot['max_reasks_per_document'] ?? null;
        if (! is_int($max)) {
            return self::DEFAULT_MAX_REASKS;
        }
        if ($max < 0) {
            throw new InvalidArgumentException('max_reasks_per_document must be non-negative.');
        }

        return min($max, self::DEFAULT_MAX_REASKS);
    }

    /**
     * @return numeric-string
     */
    private function resolveBudgetCapRatio(): string
    {
        $snapshot = $this->readSettingsArray();
        $raw = $snapshot['reask_budget_cap_ratio'] ?? null;
        $fromSettings = (is_int($raw) || is_float($raw) || is_string($raw))
            ? EstimateBcMath::fromScalar($raw)
            : null;

        if ($fromSettings === null) {
            return self::DEFAULT_BUDGET_CAP_RATIO;
        }
        if (bccomp($fromSettings, '0', 8) < 0) {
            throw new InvalidArgumentException('reask_budget_cap_ratio must be non-negative.');
        }

        return EstimateBcMath::min($fromSettings, self::DEFAULT_BUDGET_CAP_RATIO, 8);
    }

    /**
     * @return numeric-string
     */
    private function requireNonNegativeCost(string $raw, string $field): string
    {
        $parsed = EstimateBcMath::parse($raw);
        if ($parsed === null || bccomp($parsed, '0', 8) < 0) {
            throw new InvalidArgumentException("ReaskPolicy {$field} must be a non-negative decimal string.");
        }

        return $parsed;
    }

    /**
     * Derives |declared - computed| / |declared| directly from repair targets when omitted.
     * Returns null when a target has a zero declared denominator and non-zero discrepancy.
     *
     * @return numeric-string|null
     */
    private function resolveDiscrepancyRatio(VerificationResult $result, ?string $explicitRatio): ?string
    {
        if ($explicitRatio !== null) {
            return EstimateBcMath::parse($explicitRatio);
        }

        $maxRatio = '0.00000000';
        foreach ($result->repairTargets as $target) {
            $declared = EstimateBcMath::parse($target->declaredSubtotal);
            $computed = EstimateBcMath::parse($target->computedSubtotal);
            if ($declared === null || $computed === null) {
                continue;
            }

            $diff = EstimateBcMath::diffAbs($declared, $computed, 8);
            $absDeclared = EstimateBcMath::abs($declared, 8);
            if (bccomp($absDeclared, '0', 8) === 0) {
                if (bccomp($diff, '0', 8) > 0) {
                    return null;
                }

                continue;
            }

            $ratio = EstimateBcMath::div($diff, $absDeclared, 8);
            $maxRatio = EstimateBcMath::max($maxRatio, $ratio, 8);
        }

        return $maxRatio;
    }

    /**
     * @return array<string, mixed>
     */
    private function readSettingsArray(): array
    {
        $settings = $this->resolveSettings();
        if ($settings === null) {
            return [];
        }

        try {
            $raw = $settings->toArray();
        } catch (Throwable) {
            return [];
        }

        return StringKeyMap::from($raw);
    }

    private function resolveSettings(): ?EstimateParsingSettings
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        if (! function_exists('app')) {
            return null;
        }

        try {
            return app(EstimateParsingSettings::class);
        } catch (Throwable) {
            return null;
        }
    }
}
