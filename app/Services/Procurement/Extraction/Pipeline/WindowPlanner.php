<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Process\PublicationBlocked;

/** Pure planning from sealed coverage policy and an independently declared source range. */
final class WindowPlanner
{
    /** @param array<string,int> $sourceAnchors */
    public function plan(AnalysisRunSnapshot $run, int $estimateOrdinal, RowRange|PageRange|PositionRange $required, array $sourceAnchors): AnalysisWindowPlan
    {
        if ($required instanceof PositionRange) {
            return $this->positions($run, $estimateOrdinal, $required);
        }
        if ($required instanceof RowRange && $run->source !== null) {
            $windows = [];
            for ($start = $required->start; $start < $required->end; $start = $range->end) {
                $range = new RowRange($start, min($start + $run->source->logicalPageLines, $required->end));
                $key = "estimate:{$estimateOrdinal}:grid:{$start}:{$range->end}";
                $windows[] = new AnalysisWindowSnapshot(ProcessUuid::derived('analysis-window:'.$run->id->value.':'.$key),
                    $run, $key, $range, $estimateOrdinal, $run->source->gridAnchors($range));
            }

            return new AnalysisWindowPlan($run, $estimateOrdinal, $required, $windows);
        }
        $policy = $run->recipe->coverage;
        $windows = [];
        for ($start = $required->start; $start < $required->end;) {
            if (count($windows) >= 4096) {
                throw new \InvalidArgumentException('Window plan exceeds its bounded size.');
            }
            $end = min($required->end, $start + ($run->usesPositionPlan() && $required instanceof PageRange ? 1 : $policy->windowSpan));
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

    private function positions(AnalysisRunSnapshot $run, int $ordinal, PositionRange $required): AnalysisWindowPlan
    {
        $source = $run->source ?? throw new \InvalidArgumentException('Missing source.');
        $manifest = $source->positions ?? throw new \InvalidArgumentException('Missing manifest.');
        if ($manifest->confidence === 'unknown' || $required->end > count($manifest->entries)) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        // Даже на одной странице PDF бывает сотня позиций. Ограничиваем объём
        // ответа по позициям, иначе модель может пропустить середину таблицы.
        // Бюджет в токенах переносим между транспортами. Без известного
        // потолка оставляем запас на ресурсы и служебные поля ответа.
        $tokens = $run->recipe->llm->options['max_output_tokens'] ?? null;
        $limit = is_int($tokens) ? min(30, max(1, intdiv($tokens, 512))) : 20;
        $windows = [];
        for ($start = $required->start; $start < $required->end; $start = $end) {
            $head = $manifest->entries[$start];
            $end = $start;
            $capacity = $limit;
            while ($end < $required->end) {
                $entry = $manifest->entries[$end];
                if ($entry->containerKey !== $head->containerKey || $entry->sectionHint !== $head->sectionHint) {
                    break;
                }
                if ($entry->hasResourcesHint) {
                    $capacity = min($capacity, 15);
                }
                if ($end - $start >= $capacity) {
                    break;
                }
                $end++;
            }
            do {
                $range = new PositionRange($start, $end);
                $anchors = $source->positionAnchors($range);
                if (count($anchors) <= 4096) {
                    break;
                }
                $end = $start + intdiv($end - $start, 2);
            } while ($end > $start);
            if ($end <= $start || count($windows) >= 4096) {
                throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
            }
            $key = "estimate:{$ordinal}:positions:{$start}:{$end}";
            $windows[] = new AnalysisWindowSnapshot(ProcessUuid::derived('analysis-window:'.$run->id->value.':'.$key),
                $run, $key, $range, $ordinal, $anchors);
        }

        return new AnalysisWindowPlan($run, $ordinal, $required, $windows);
    }
}
