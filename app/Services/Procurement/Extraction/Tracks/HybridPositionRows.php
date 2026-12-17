<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\FlatTotalNode;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\PageSourceManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionRange;

/** Доказательство локального разбора хранится вместе с принятой квитанцией ColumnMapper. */
final class HybridPositionRows
{
    /** @param list<array<string,mixed>> $sheets
     * @return array<string,mixed>
     */
    public static function index(array $sheets, string $grid): array
    {
        $coordinates = [];
        foreach (explode("\n", $grid) as $line => $value) {
            if (preg_match('/^\[(sheet:\d+:row:\d+)\]$/D', $value, $m)) {
                $coordinates[$m[1]] = intdiv($line, PageSourceManifest::LOGICAL_PAGE_LINES) * 100000 + $line % PageSourceManifest::LOGICAL_PAGE_LINES;
            }
        }
        $indexed = $passports = [];
        foreach ($sheets as $sheet) {
            $sheetName = $sheet['source_sheet_name'] ?? null;
            if (is_string($sheetName) && is_array($sheet['passport'] ?? null)) {
                $passports['sheet:'.$sheetName] = $sheet['passport'];
            }
            foreach (['rows', 'totals'] as $key) {
                if (! is_array($sheet[$key] ?? null)) {
                    continue;
                }
                foreach ($sheet[$key] as $row) {
                    if (! is_array($row) || ! is_string($row['source_location'] ?? null)) {
                        continue;
                    }
                    $coordinate = $coordinates[$row['source_location']] ?? null;
                    if ($coordinate !== null) {
                        $anchor = PositionManifest::anchor($coordinate);
                        $indexed[$anchor][$key][] = $row;
                    }
                }
            }
        }

        return $indexed + $passports;
    }

    /** @param array<string,mixed>|null $evidence */
    public static function output(AnalysisWindowSnapshot $window, ?array $evidence): ?PageExtractionOutputV2
    {
        $manifest = $window->run->source?->positions;
        $index = $evidence['local_rows'] ?? null;
        if (! $window->range instanceof PositionRange || $manifest?->confidence !== 'exact' || ! is_array($index)
            || ($evidence['analysis_run_id'] ?? null) !== $window->run->id->value || ! is_string($evidence['physical_call_id'] ?? null)) {
            return null;
        }
        $rows = $totals = [];
        $pages = [];
        $sheet = $manifest->entries[$window->range->start]->containerKey;
        $fields = $index[$sheet] ?? null;
        $passport = is_array($fields) ? [...$fields, 'type' => $fields['estimate_type'] ?? null] : null;
        foreach ($window->sourceAnchors as $anchor => $page) {
            if (! isset($index[$anchor]) || ! is_array($index[$anchor]) || ! preg_match('/line:(\d+)$/D', $anchor, $match)) {
                continue;
            }
            $coordinate = $page * 100000 + (int) $match[1];
            $values = $index[$anchor];
            foreach (is_array($values['rows'] ?? null) ? $values['rows'] : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (($row['row_type'] ?? null) === 'item' && $manifest->locate($coordinate) === null) {
                    continue;
                }
                $row['row_index'] = $coordinate;
                $row['attributes'] = array_intersect_key($row, array_flip(['is_deductible', 'modifiers', 'vor_formula', 'vor_project_link']));
                $rows[] = AnchoredEstimateRow::from([...$row, 'row' => $row, 'estimate_ordinal' => $window->estimateOrdinal, 'source_anchor' => $anchor, 'page_index' => $page]);
                $pages[$page] = true;
            }
            foreach (is_array($values['totals'] ?? null) ? $values['totals'] : [] as $total) {
                if (is_array($total)) {
                    $totals[] = FlatTotalNode::from([...$total, 'estimate_ordinal' => $window->estimateOrdinal, 'source_anchor' => $anchor]);
                }
            }
        }
        if ($rows === []) {
            return null;
        }
        usort($rows, static fn (AnchoredEstimateRow $a, AnchoredEstimateRow $b): int => $a->row->row_index <=> $b->row->row_index);
        ksort($pages);

        return PageExtractionOutputV2::from([
            'rows' => $rows, 'totals' => $totals, 'covered_pages' => array_keys($pages), 'passport' => $passport,
        ]);
    }
}
