<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;

final readonly class MapperPreview
{
    public const int MAX_PREVIEW_CHARS = 32_768;

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array{name: string, sheet_number: int, rows: non-empty-list<array{excel_row: int, cells: list<string>}>, row_limit_exceeded: bool}>  $candidateSheets
     * @param  list<string>  $filteredOut
     */
    public function build(string $textGrid, array $meta, array $candidateSheets, array $filteredOut, int $head, int $tail): string
    {
        $manifestMeta = TrackMetadata::toStringMap($meta['workbook_manifest'] ?? null);
        $headerMeta = [
            'filename' => is_string($meta['filename'] ?? null) ? $meta['filename'] : 'workbook.xlsx',
            'sheets_total' => count($candidateSheets),
            'filtered_service_sheets' => array_values(array_unique([
                ...$this->stringList($manifestMeta['filtered_service_sheets'] ?? []),
                ...$filteredOut,
            ])),
            'hidden_structured_sheets' => $this->stringList($manifestMeta['hidden_structured_sheets'] ?? $meta['hidden_structured_sheets'] ?? []),
            'preserved_smeta_ru_fallback' => ($manifestMeta['preserved_smeta_ru_fallback'] ?? false) === true,
            'row_index_base' => 0,
            'sheets' => array_map(static fn (array $s): array => [
                'sheet_name' => $s['name'],
                'non_empty_rows' => count($s['rows']),
                'max_cols' => max(array_map(static fn (array $r): int => count($r['cells']), $s['rows'])),
            ], $candidateSheets),
        ];

        $metaJson = json_encode($headerMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (! is_string($metaJson)) {
            $metaJson = '{}';
        }

        $manifest = PositionManifest::fromMeta($meta, hash('sha256', $textGrid)) ?? PositionManifestBuilder::grid($textGrid);
        $samples = [];
        foreach ($manifest->entries as $entry) {
            if (count($samples[$entry->containerKey] ?? []) < 3) {
                $samples[$entry->containerKey][] = $entry;
            }
        }

        $sections = [];
        foreach ($candidateSheets as $sheet) {
            $rows = $sheet['rows'];
            $count = count($rows);
            $lines = ['## SHEET: '.$sheet['name']." (non_empty_rows={$count})"];

            // Нумерация граф и целые позиции показывают мапперу разницу между
            // ценой расценки и суммой на последней строке многострочного блока.
            $ranges = $samples['sheet:'.$sheet['name']] ?? [];
            $include = [];
            foreach ($rows as $i => $row) {
                if ($i < $head || $i >= $count - $tail) {
                    $include[$i] = true;
                }
                foreach ($ranges as $entry) {
                    if ($row['excel_row'] >= $entry->start - 1 && $row['excel_row'] <= $entry->end) {
                        $include[$i] = true;
                    }
                }
                if (preg_match('/^\s*1\s+2\s+3\s+4\b/u', implode(' ', $row['cells']))
                    || preg_match('/наименование.*(?:кол-во|количество|ед\.\s*изм)/iu', implode(' ', $row['cells']))) {
                    // Повторная шапка в середине листа может менять смещение граф.
                    for ($h = max(0, $i - 3); $h <= min($count - 1, $i + 2); $h++) {
                        $include[$h] = true;
                    }
                }
            }
            $prev = -1;
            foreach ($rows as $i => $row) {
                if (! isset($include[$i])) {
                    continue;
                }
                $skipped = $i - $prev - 1;
                if ($skipped > 0) {
                    $lines[] = "... [{$skipped} middle rows omitted for deterministic PHP parser] ...";
                }
                $prev = $i;
                $zeroRow = $row['excel_row'] - 1;
                $escapedCells = array_map(DeterministicSpreadsheetEstimateParser::escapeTextGridCell(...), $row['cells']);
                $lines[] = "row={$zeroRow}\t".implode("\t", $escapedCells);
            }

            $sections[] = $lines;
        }

        $prefix = "### COLUMN_MAPPER_METADATA\n".$metaJson."\n\n### SHEETS_SAMPLE\n";

        return (new PreviewBudget)->assemble($prefix, $sections, self::MAX_PREVIEW_CHARS);
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $v): bool => is_string($v) && $v !== ''));
    }
}
