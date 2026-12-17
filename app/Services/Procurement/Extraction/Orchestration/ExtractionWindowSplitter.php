<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;

/** Деление первого незавершённого диапазона. Квитанцию текущей попытки принимает вызывающий обработчик. */
final class ExtractionWindowSplitter
{
    public static function split(AnalysisWindowSnapshot $window, ExtractionProgress $progress, bool $inlinePdf = false): ExtractionProgress|BlockedReason
    {
        $checkpoint = $progress->checkpoint ?? new ExtractionCheckpoint([$window->range], []);
        $range = $checkpoint->pending[0] ?? null;
        if ($range === null || $progress->repairPayload !== null || $progress->blocked !== null) {
            throw new \InvalidArgumentException('Cannot split completed, blocked or repair work.');
        }

        $policy = $window->run->recipe->coverage;
        $depths = $progress->depths;
        $depth = $depths[$window->subrangeKey($range)->hex] ?? 0;
        $position = $range instanceof PositionRange;
        if ($progress->calls >= $policy->maxCallsPerWindow) {
            return BlockedReason::ExtractionIncomplete;
        }
        $minSpan = $inlinePdf || $position ? 2 : 2 * $policy->minSpan;
        if ($range->end - $range->start < $minSpan || $checkpoint->splitCount >= $policy->maxSplits || $depth >= $policy->maxDepth) {
            return $inlinePdf && ! $position ? BlockedReason::DocumentQuality : BlockedReason::ExtractionIncomplete;
        }

        [$left, $right] = $range->split();
        $pending = [$left, $right, ...array_slice($checkpoint->pending, 1)];
        $depths[$window->subrangeKey($left)->hex] = $depth + 1;
        $depths[$window->subrangeKey($right)->hex] = $depth + 1;

        return new ExtractionProgress(
            calls: $progress->calls,
            checkpoint: new ExtractionCheckpoint($pending, $checkpoint->acceptedChunks, $checkpoint->splitCount + 1),
            depths: $depths,
            reasks: $progress->reasks,
            geminiContinuation: $progress->geminiContinuation,
            repairAttempts: $progress->repairAttempts,
            primaryCostUsd: $progress->primaryCostUsd,
            cumulativeRepairCostUsd: $progress->cumulativeRepairCostUsd,
            repairReason: $progress->repairReason,
        );
    }
}
