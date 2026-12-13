<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Repair;

use App\Dto\Procurement\Ai\Extraction\AttachedDocumentUpload;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Support\Numbers\EstimateBcMath;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;

/** Расчёт на одну квитанцию. Суммы документа уже включают учтённые вызовы других окон. */
final readonly class RepairBudget
{
    public int $attempts;

    public ?string $primaryCostUsd;

    public string $cumulativeCostUsd;

    /** @param numeric-string $documentRepairCostUsd */
    public function __construct(
        ExtractionProgress|AttachedDocumentUpload $progress,
        ?string $receiptCostUsd,
        ?string $settledPrimaryCostUsd,
        string $documentRepairCostUsd,
        int $documentAttempts,
    ) {
        $window = $progress instanceof ExtractionProgress;
        $attempts = $window ? $progress->repairAttempts : $progress->reaskCount;
        $isRepair = $window ? $progress->repairPayload !== null : $attempts > 0;
        $this->attempts = max($attempts, $documentAttempts);

        $receipt = EstimateBcMath::parse($receiptCostUsd);
        $receipt = $receipt !== null && bccomp($receipt, '0', 8) >= 0 ? bcadd($receipt, '0', 8) : null;
        $primary = $progress->primaryCostUsd === '0.00000000' ? null : EstimateBcMath::parse($progress->primaryCostUsd);
        if (! $isRepair && $receipt !== null) {
            // Окно набирает первичную стоимость по частям. У вложения один основной ответ.
            $primary = $window && $primary !== null ? EstimateBcMath::add($primary, $receipt, 8) : $receipt;
        }
        $this->primaryCostUsd = $settledPrimaryCostUsd ?? $primary;

        $cumulative = EstimateBcMath::parse($window ? $progress->cumulativeRepairCostUsd : $progress->cumulativeReaskCostUsd) ?? '0.00000000';
        if ($isRepair && $receipt !== null) {
            $cumulative = EstimateBcMath::add($cumulative, $receipt, 8);
        }
        $this->cumulativeCostUsd = bccomp($documentRepairCostUsd, $cumulative, 8) > 0 ? $documentRepairCostUsd : $cumulative;
    }

    public static function afterReceipt(
        AnalysisRequestRepository $requests,
        int $documentVersionId,
        ExtractionProgress|AttachedDocumentUpload $progress,
        VerifiedReceipt $receipt,
    ): self {
        $budget = $requests->documentRepairBudget($documentVersionId);

        return new self(
            $progress,
            $receipt->assessment->cost,
            $budget['primary_cost_usd'],
            $budget['cumulative_cost_usd'],
            $budget['attempts'],
        );
    }

    public function context(?string $upperBound, ?string $track, ?string $previousJobId = null): ReaskBudgetContext
    {
        return new ReaskBudgetContext(
            reaskCount: $this->attempts,
            primaryCostUsd: $this->primaryCostUsd,
            reaskEstimatedCostUsd: $upperBound,
            cumulativeReaskCostUsd: $this->cumulativeCostUsd,
            analysisTrack: $track,
            previousJobId: $previousJobId,
        );
    }
}
