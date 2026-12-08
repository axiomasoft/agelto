<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;

/** Pure planning from sealed coverage policy and an independently declared source range. */
final class WindowPlanner
{
    /** @param array<string,int> $sourceAnchors */
    public function plan(AnalysisRunSnapshot $run, int $estimateOrdinal, RowRange|PageRange $required, array $sourceAnchors): AnalysisWindowPlan
    {
        $policy = $run->recipe->coverage;
        $windows = [];
        for ($start = $required->start; $start < $required->end;) {
            if (count($windows) >= 4096) {
                throw new \InvalidArgumentException('Window plan exceeds its bounded size.');
            }
            $end = min($required->end, $start + $policy->windowSpan);
            if ($required instanceof PageRange) {
                $countLineAnchors = static fn (int $sliceStart, int $sliceEnd): int => count(array_filter(
                    $sourceAnchors,
                    static fn (int $page, string $anchor): bool => $page >= $sliceStart && $page < $sliceEnd && preg_match('/^page:[0-9]+$/D', $anchor) !== 1,
                    ARRAY_FILTER_USE_BOTH,
                ));
                while ($end > $start + 1 && $countLineAnchors($start, $end) > 4096) {
                    $end--;
                }
                if ($countLineAnchors($start, $end) > 4096) {
                    throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
                }
            }
            $key = 'estimate:'.$estimateOrdinal.':'.($required instanceof PageRange ? 'pages' : 'rows').':'.$start.':'.$end;
            $windows[] = new AnalysisWindowSnapshot(ProcessUuid::derived('analysis-window:'.$run->id->value.':'.$key),
                $run, $key, ($required instanceof PageRange ? new PageRange($start, $end) : new RowRange($start, $end)), $estimateOrdinal,
                $required instanceof PageRange ? array_filter($sourceAnchors, static fn (int $page): bool => $page >= $start && $page < $end) : $sourceAnchors);
            if ($end === $required->end) {
                break;
            }
            $start = $required instanceof PageRange
                ? $end
                : $end - $policy->overlap;
        }

        return new AnalysisWindowPlan($run, $estimateOrdinal, $required, $windows);
    }
}
