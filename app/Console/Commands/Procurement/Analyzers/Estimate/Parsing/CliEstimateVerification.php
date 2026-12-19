<?php

declare(strict_types=1);

namespace App\Console\Commands\Procurement\Analyzers\Estimate\Parsing;

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Support\Numbers\EstimateBcMath;

final readonly class CliEstimateVerification
{
    public function __construct(
        private EstimateArithmeticVerifier $arithmeticVerifier,
        private ReaskPolicy $reaskPolicy,
        private CliEstimateStitcher $stitching,
    ) {}

    /**
     * Сшивает перекрывающиеся окна через `ChunkStitcher`, маппит все типизированные поля
     * в `VerifiableEstimate` / `VerifiableRow`, запускает 4-уровневый `EstimateArithmeticVerifier`
     * и возвращает решение `ReaskPolicy`.
     *
     * @param  list<array<string, mixed>>  $chunks
     * @param  array<string, mixed>|null  $passportMetadata
     * @param  list<PageRange>|null  $windowRanges
     * @return array<string, mixed>
     */
    public function verifyExtractedChunks(
        array $chunks,
        ?array $passportMetadata = null,
        ?PageSourceManifest $manifest = null,
        ?array $windowRanges = null,
        ?AnalysisRecipe $recipe = null,
        string $primaryCostUsd = '0.00000000',
        int $reaskCount = 0,
        string $cumulativeReaskCostUsd = '0.00000000',
        ?string $reaskEstimatedCostUsd = null,
        ?string $analysisTrack = null,
    ): array {
        [$anchoredRows, $totalNodes, $mergedPassport, $totalAmount, $currency, $estimateNumber] = $this->stitching->stitchChunksForVerification(
            chunks: $chunks,
            manifest: $manifest,
            windowRanges: $windowRanges,
            recipe: $recipe,
            passportMetadata: $passportMetadata,
        );

        $effectivePassport = array_merge($mergedPassport, $passportMetadata ?? []);
        $resolvedTotalAmount = $totalAmount ?? (is_string($effectivePassport['total_amount'] ?? null) ? $effectivePassport['total_amount'] : null);

        $estimate = VerifiableEstimate::fromAnchored(
            anchoredRows: $anchoredRows,
            totalNodes: $totalNodes,
            passportInput: $effectivePassport,
            totalAmount: $resolvedTotalAmount,
            ordinal: 1,
            currency: $currency,
            estimateNumber: $estimateNumber,
            analysisTrack: $analysisTrack,
        );

        $policy = $recipe?->arithmetic;
        $ctx = $policy !== null
            ? new VerificationContext(
                overrideLineToleranceRub: $policy->roundingTolerance,
                overrideCoefficientToleranceRub: $policy->coefficientTolerance,
            )
            : new VerificationContext;

        $result = $this->arithmeticVerifier->verify($estimate, $ctx);
        $nextCost = $reaskEstimatedCostUsd ?? $this->estimateLiveRepairCostUsd($primaryCostUsd, count($result->repairTargets), count($estimate->rows));
        $decision = $this->reaskPolicy->decide($result, new ReaskBudgetContext(
            reaskCount: $reaskCount,
            primaryCostUsd: $primaryCostUsd,
            reaskEstimatedCostUsd: $nextCost,
            cumulativeReaskCostUsd: $cumulativeReaskCostUsd,
            analysisTrack: $analysisTrack,
        ));

        $notes = $decision->structuredValidationNotes ?? $result->structuredValidationNotes(
            reaskReason: $decision->reason,
            reaskAttempts: $reaskCount,
        );
        if ($decision->terminalStatus !== null) {
            $notes['status'] = $decision->terminalStatus->value;
        }
        $notes['rows_count'] = count($estimate->rows);
        $notes['reask_decision'] = [
            'should_reask' => $decision->shouldReask,
            'reason' => $decision->reason,
            'purpose' => $decision->purpose,
            'prompt_step' => $decision->promptStep,
            'escalation_model' => $decision->escalationModel,
            'escalation_effort' => $decision->escalationEffort,
            'targets' => array_map(static fn ($t): array => $t->toArray(), $decision->targets),
            'repair_payload' => $decision->repairPayload,
        ];

        return $notes;
    }

    /**
     * Finalizes the CLI decision summary on every non-reverification exit path
     * so `should_reask` is never left stale `true`.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    public function finalizeTerminalCliSummary(
        array $summary,
        int $reaskAttempts,
        string $cumulativeRepairCost,
        string $reason,
    ): array {
        $summary['status'] = EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value;
        $summary['reask_attempts'] = $reaskAttempts;
        $summary['reask_reason'] = $reason;
        $summary['cumulative_reask_cost_usd'] = bcadd(EstimateBcMath::parse($cumulativeRepairCost) ?? '0', '0', 8);
        $decision = is_array($summary['reask_decision'] ?? null) ? $summary['reask_decision'] : [];
        $decision['should_reask'] = false;
        $decision['reason'] = $reason;
        $summary['reask_decision'] = $decision;

        return $summary;
    }

    /**
     * @param  list<array<string, mixed>>  $targets
     * @param  list<PageRange>  $extractedRanges
     */
    public function resolveRepairRange(array $targets, array $extractedRanges): PageRange
    {
        $first = $targets[0] ?? null;
        if (is_array($first)) {
            $zeroBased = SectionRepairTarget::resolveZeroBasedPageRange($first);
            if ($zeroBased !== null) {
                foreach ($extractedRanges as $range) {
                    if ($zeroBased->start >= $range->start && $zeroBased->end <= $range->end) {
                        return $range;
                    }
                }
                foreach ($extractedRanges as $range) {
                    if ($zeroBased->start < $range->end && $zeroBased->end > $range->start) {
                        return $range;
                    }
                }

                return $zeroBased;
            }
        }

        return $extractedRanges[0] ?? new PageRange(0, 1);
    }

    /** @return numeric-string */
    private function estimateLiveRepairCostUsd(string $primaryCostUsd, int $targetCount, int $totalRows): string
    {
        $parsedPrimary = EstimateBcMath::parse($primaryCostUsd);
        if ($parsedPrimary === null || bccomp($parsedPrimary, '0', 8) <= 0 || $targetCount <= 0) {
            return '0.00000000';
        }
        $denominator = max(4, $totalRows);
        $numStr = (string) min($denominator, $targetCount);
        $denStr = (string) $denominator;
        $ratio = EstimateBcMath::div($numStr, $denStr, 8);
        if (bccomp($ratio, '0.25000000', 8) > 0) {
            $ratio = '0.25000000';
        }

        return EstimateBcMath::mul($parsedPrimary, $ratio, 8);
    }
}
