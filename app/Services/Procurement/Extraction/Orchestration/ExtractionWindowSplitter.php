<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration;

use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use ControLlm\Domain\Enums\StructuredDisposition;

/** Деление первого незавершённого диапазона. Квитанцию текущей попытки принимает вызывающий обработчик. */
final class ExtractionWindowSplitter
{
    public static function split(AnalysisWindowSnapshot $window, ExtractionProgress $progress, bool $inlinePdf = false, ?StructuredDisposition $rejection = null): ExtractionProgress|BlockedReason
    {
        $checkpoint = $progress->checkpoint ?? new ExtractionCheckpoint([$window->range], []);
        $range = $checkpoint->pending[0] ?? null;
        if ($range === null || $progress->repairPayload !== null || $progress->blocked !== null) {
            throw new \InvalidArgumentException('Cannot split completed, blocked or repair work.');
        }

        $policy = $window->run->recipe->coverage;
        $depths = $progress->depths;
        $key = $window->subrangeKey($range)->hex;
        $depth = $depths[$key] ?? 0;
        $reasks = $progress->reasks;
        $position = $range instanceof PositionRange;
        if ($progress->calls >= $policy->maxCallsPerWindow) {
            return BlockedReason::ExtractionIncomplete;
        }
        $minSpan = $inlinePdf || $position ? 2 : 2 * $policy->minSpan;
        if ($range->end - $range->start < $minSpan || $checkpoint->splitCount >= $policy->maxSplits || $depth >= $policy->maxDepth) {
            // Для неделимого диапазона остаётся один повтор при ошибке формата.
            // Текущая квитанция ещё не учтена в calls.
            if (! $position || ($reasks[$key] ?? 0) !== 0 || $progress->calls + 1 >= $policy->maxCallsPerWindow
                || ! in_array($rejection, [StructuredDisposition::InvalidSchema, StructuredDisposition::InvalidSemantics], true)) {
                return $inlinePdf && ! $position ? BlockedReason::DocumentQuality : BlockedReason::ExtractionIncomplete;
            }
            $reasks[$key] = 1;
        } else {
            [$left, $right] = $range->split();
            $pending = [$left, $right, ...array_slice($checkpoint->pending, 1)];
            $depths[$window->subrangeKey($left)->hex] = $depth + 1;
            $depths[$window->subrangeKey($right)->hex] = $depth + 1;
            $checkpoint = new ExtractionCheckpoint($pending, $checkpoint->acceptedChunks, $checkpoint->splitCount + 1);
        }

        return new ExtractionProgress(
            calls: $progress->calls,
            checkpoint: $checkpoint,
            depths: $depths,
            reasks: $reasks,
            geminiContinuation: $progress->geminiContinuation,
            repairAttempts: $progress->repairAttempts,
            primaryCostUsd: $progress->primaryCostUsd,
            cumulativeRepairCostUsd: $progress->cumulativeRepairCostUsd,
            repairReason: $progress->repairReason,
        );
    }
}
