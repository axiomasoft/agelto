<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Pipeline;

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;

/**
 * Восстанавливает логический порядок перепутанных страниц скана по уже сохранённым
 * строкам чанков (`prc_analysis_chunks`) без повторных вызовов ИИ.
 *
 * Поддерживает два режима:
 * - автоматический (`reorderAuto`): переставляет страницы только при однозначных
 *   непересекающихся диапазонах порядковых номеров позиций (`source_position_number`),
 *   идущих в нарушенном порядке между физическими страницами;
 * - явный (`reorderByPageOrder`): применяет заданный порядок физических страниц и
 *   перенумеровывает `row_index` последовательно (`1..N`).
 */
final readonly class ScanPageReorderer
{
    /**
     * @param  list<AnchoredEstimateRow>  $rows
     * @return array{rows: list<AnchoredEstimateRow>, reordered: bool, page_order: list<int>}
     */
    public function reorderAuto(array $rows): array
    {
        $byPage = $this->groupByPage($rows);
        $physicalPages = array_keys($byPage);

        if (count($physicalPages) < 2) {
            return ['rows' => $rows, 'reordered' => false, 'page_order' => $physicalPages];
        }

        /** @var array<int, array{min: int, max: int}> $ranges */
        $ranges = [];
        foreach ($byPage as $pageIndex => $pageRows) {
            $positions = $this->extractNumericPositions($pageRows);
            if ($positions === []) {
                // Не хватает однозначного сигнала для страницы — не рискуем переставлять автоматически.
                return ['rows' => $rows, 'reordered' => false, 'page_order' => $physicalPages];
            }
            $ranges[$pageIndex] = ['min' => min($positions), 'max' => max($positions)];
        }

        $sortedPages = $physicalPages;
        usort($sortedPages, static function (int $a, int $b) use ($ranges): int {
            $rangeA = $ranges[$a] ?? throw new \LogicException("Missing range for page {$a}.");
            $rangeB = $ranges[$b] ?? throw new \LogicException("Missing range for page {$b}.");

            return ($rangeA['min'] <=> $rangeB['min']) ?: ($a <=> $b);
        });

        // Проверяем строгую непересекаемость диапазонов после сортировки.
        $prevMax = null;
        foreach ($sortedPages as $pageIndex) {
            $range = $ranges[$pageIndex] ?? throw new \LogicException("Missing range for page {$pageIndex}.");
            if ($prevMax !== null && $range['min'] <= $prevMax) {
                return ['rows' => $rows, 'reordered' => false, 'page_order' => $physicalPages];
            }
            $prevMax = $range['max'];
        }

        if ($sortedPages === $physicalPages) {
            return ['rows' => $rows, 'reordered' => false, 'page_order' => $physicalPages];
        }

        return [
            'rows' => $this->assembleAndReindex($byPage, $sortedPages),
            'reordered' => true,
            'page_order' => $sortedPages,
        ];
    }

    /**
     * @param  list<AnchoredEstimateRow>  $rows
     * @param  list<int>  $pageOrder
     * @return list<AnchoredEstimateRow>
     */
    public function reorderByPageOrder(array $rows, array $pageOrder): array
    {
        $byPage = $this->groupByPage($rows);
        $orderedPages = [];
        $seen = [];

        foreach ($pageOrder as $pageIndex) {
            if (isset($byPage[$pageIndex]) && ! isset($seen[$pageIndex])) {
                $orderedPages[] = $pageIndex;
                $seen[$pageIndex] = true;
            }
        }

        foreach (array_keys($byPage) as $pageIndex) {
            if (! isset($seen[$pageIndex])) {
                $orderedPages[] = $pageIndex;
            }
        }

        return $this->assembleAndReindex($byPage, $orderedPages);
    }

    /**
     * @param  list<AnchoredEstimateRow>  $rows
     * @return array<int, list<AnchoredEstimateRow>>
     */
    private function groupByPage(array $rows): array
    {
        $byPage = [];
        foreach ($rows as $row) {
            $byPage[$row->page_index][] = $row;
        }
        ksort($byPage, SORT_NUMERIC);

        return $byPage;
    }

    /**
     * @param  list<AnchoredEstimateRow>  $pageRows
     * @return list<int>
     */
    private function extractNumericPositions(array $pageRows): array
    {
        $positions = [];
        foreach ($pageRows as $anchored) {
            $pos = $anchored->row->source_position_number;
            if ($pos === null) {
                continue;
            }
            $trimmed = trim($pos);
            if (preg_match('/^(\d+)(?:[.,]\d+)?$/', $trimmed, $match) === 1) {
                $positions[] = (int) $match[1];
            }
        }

        return $positions;
    }

    /**
     * @param  array<int, list<AnchoredEstimateRow>>  $byPage
     * @param  list<int>  $pageOrder
     * @return list<AnchoredEstimateRow>
     */
    private function assembleAndReindex(array $byPage, array $pageOrder): array
    {
        $result = [];
        $nextIndex = 1;

        foreach ($pageOrder as $pageIndex) {
            foreach ($byPage[$pageIndex] ?? [] as $anchored) {
                $payload = $anchored->toArray();
                if (is_array($payload['row'] ?? null)) {
                    $payload['row']['row_index'] = $nextIndex++;
                }

                $result[] = AnchoredEstimateRow::from($payload);
            }
        }

        return $result;
    }
}
