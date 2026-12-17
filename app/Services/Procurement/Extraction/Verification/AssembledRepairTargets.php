<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Planning\AnalysisWindowPlan;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;

/** Resolve only the owned pages of immutable fragments, excluding read-only context. */
final readonly class AssembledRepairTargets
{
    /** @param array<string, RowRange|PageRange> $pages */
    private function __construct(private array $pages) {}

    /** @param array<int, array<string, mixed>> $receipts */
    public static function slices(array $receipts, int $ordinal): ?self
    {
        if ($receipts === []) {
            return null;
        }
        $pages = [];
        foreach ($receipts as $index => $receipt) {
            if (($receipt['estimate_ordinal'] ?? $ordinal) !== $ordinal) {
                continue;
            }
            $start = $receipt['target_start_page'] ?? null;
            $end = $receipt['target_end_page'] ?? null;
            if (is_int($start) && is_int($end) && $start > 0 && $end >= $start) {
                $pages['slice:'.$index] = new PageRange($start - 1, $end);
            }
        }

        return new self($pages);
    }

    public static function windows(AnalysisWindowPlan $plan): ?self
    {
        if (count($plan->windows) < 2) {
            return null;
        }
        $pages = [];
        foreach ($plan->windows as $window) {
            $range = $window->range;
            if ($range instanceof PositionRange) {
                $manifest = $window->run->source->positions ?? throw new \LogicException('Missing position source.');
                $range = new RowRange($manifest->span($range->start)[0], $manifest->span($range->end - 1)[1] + 1);
            } elseif ($range instanceof RowRange && $window->run->source !== null) {
                // Проверка арифметики сообщает координаты row_index, даже если
                // физический срез TextGrid измеряется строками представления.
                $size = $window->run->source->logicalPageLines;
                $offset = static fn (int $i): int => intdiv($i, $size) * 100000 + $i % $size;
                $range = new RowRange($offset($range->start), $offset($range->end - 1) + 1);
            }
            $pages['window:'.$window->id->value] = $range;
        }

        return new self($pages);
    }

    /**
     * @param  list<SectionRepairTarget>  $targets
     * @return list<list<string>>
     */
    public function fragments(array $targets): array
    {
        $matches = [];
        foreach ($targets as $target) {
            $range = $target->toZeroBasedPageRange();
            $ids = [];
            foreach ($this->pages as $id => $pages) {
                if ($pages instanceof RowRange) {
                    if ($target->anomalousRowIndexes !== [] && min($target->anomalousRowIndexes) >= $pages->start
                        && max($target->anomalousRowIndexes) < $pages->end) {
                        $ids[] = $id;
                    }

                    continue;
                }
                if ($range !== null && $range->start < $pages->end && $range->end > $pages->start) {
                    $ids[] = $id;
                }
            }
            sort($ids, SORT_STRING);
            $matches[] = $ids;
        }

        return $matches;
    }
}
