<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Input;

use App\Exceptions\Procurement\Prepare\OperationBudgetExceeded;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;
use App\Services\Procurement\Extraction\Spreadsheet\ParseLimits;

final readonly class TextGridCodec
{
    public const string TEXT_GRID_ESCAPED_MARKER = '## TEXT_GRID_FORMAT: escaped_v1';

    public static function escapeTextGridCell(string $cell): string
    {
        return str_replace(
            ['\\', "\r\n", "\r", "\n", "\t"],
            ['\\\\', '\\n', '\\n', '\\n', '\\t'],
            $cell,
        );
    }

    public static function unescapeTextGridCell(string $cell): string
    {
        if (! str_contains($cell, '\\')) {
            return $cell;
        }

        return (string) preg_replace_callback(
            '/\\\\([\\\\ntr])/',
            static fn (array $m): string => match ($m[1]) {
                '\\' => '\\',
                'n', 'r' => "\n",
                't' => "\t",
            },
            $cell,
        );
    }

    /**
     * Keep the merged anchor only for arithmetic. Never infer merges from equal values.
     * Each range is [first row, first grid column, last row, last grid column], 1-based.
     *
     * @param  list<array{excel_row:int,cells:list<string>}>  $rows
     * @return list<array{excel_row:int,cells:list<string>,merge_anchors?:array<int,int>}>
     */
    public static function withoutMergeCopies(array $rows, mixed $ranges): array
    {
        if (! is_array($ranges) || ! array_is_list($ranges)) {
            throw new \UnexpectedValueException('Invalid spreadsheet merge metadata.');
        }
        if ($ranges === []) {
            return $rows;
        }
        $byRow = array_flip(array_column($rows, 'excel_row'));
        if (count($byRow) !== count($rows)) {
            throw new \UnexpectedValueException('Ambiguous merged row.');
        }
        $horizontal = [];
        foreach ($ranges as $range) {
            if (! is_array($range) || ! array_is_list($range) || count($range) !== 4) {
                throw new \UnexpectedValueException('Invalid spreadsheet merge range.');
            }
            [$top, $left, $bottom, $right] = $range;
            if (! is_int($top) || ! is_int($left) || ! is_int($bottom) || ! is_int($right)
                || $top < 1 || $left < 1 || $top > $bottom || $left > $right || $bottom > 1_048_576 || $right > 16_384 || ! isset($byRow[$top])) {
                throw new \UnexpectedValueException('Spreadsheet merge outside grid.');
            }
            $anchor = $rows[$byRow[$top]]['cells'][$left - 1] ?? '';
            if ($anchor === '') {
                throw new \UnexpectedValueException('Missing spreadsheet merge anchor.');
            }
            if ($top === $bottom && $left < $right) {
                // Единственная копия значения остаётся слева. Запоминаем, где
                // заканчивается объединение, для проверки итоговых граф.
                $horizontal[$top][$right - 1] = $left - 1;
            }
            for ($row = $top; $row <= $bottom; $row++) {
                $index = $byRow[$row] ?? null;
                if ($index === null || ! isset($rows[$index]) || $right > count($rows[$index]['cells'])) {
                    throw new \UnexpectedValueException('Incomplete spreadsheet merge.');
                }
                for ($column = $left; $column <= $right; $column++) {
                    if ($row === $top && $column === $left) {
                        continue;
                    }
                    if (($rows[$index]['cells'][$column - 1] ?? null) !== $anchor) {
                        throw new \UnexpectedValueException('Conflicting spreadsheet merge value.');
                    }
                    $rows[$index]['cells'][$column - 1] = '';
                }
            }
        }

        $result = [];
        foreach ($rows as $entry) {
            $cells = $entry['cells'];
            if (! CellValue::isEmpty($cells)) {
                if (isset($horizontal[$entry['excel_row']])) {
                    $entry['merge_anchors'] = $horizontal[$entry['excel_row']];
                }
                $result[] = $entry;
            }
        }

        return $result;
    }

    /**
     * Decodes a `text_grid` string (`## SHEET: ...`, `[sheet:N:row:R]`, `<row>\t<c0>\t<c1>...`)
     * into structured sheet/row arrays with 1-based Excel row numbers preserved and embedded cell
     * newlines/tabs preserved without splitting rows or shifting columns.
     *
     * @return list<array{name: string, sheet_number: int, rows: list<array{excel_row: int, cells: list<string>}>, row_limit_exceeded: bool}>
     */
    public static function decodeTextGridSheets(
        string $textGrid,
        int $maxRowsPerSheet = ParseLimits::MAX_ROWS_PER_SHEET,
        ?float $deadlineAt = null,
    ): array {
        $normalized = str_replace("\r\n", "\n", $textGrid);
        $lines = explode("\n", $normalized);

        /** @var list<array{name: string, sheet_number: int, entries: list<array{anchor_row: ?int, raw: string}>, row_limit_exceeded: bool, has_anchors: bool}> $rawSheetBuckets */
        $rawSheetBuckets = [];
        $currentName = null;
        $currentNumber = 0;
        /** @var list<array{anchor_row: ?int, raw: string}> $currentEntries */
        $currentEntries = [];
        $currentLimitExceeded = false;
        $currentHasAnchors = false;
        $sheetNumber = 0;
        $pendingAnchorRow = null;
        $lineCounter = 0;
        $hasEscapedMarker = false;

        foreach ($lines as $rawLine) {
            $lineCounter++;
            if ($deadlineAt !== null && ($lineCounter % ParseLimits::DEADLINE_CHECK_INTERVAL) === 0 && microtime(true) >= $deadlineAt) {
                throw OperationBudgetExceeded::forOperation(operation: 'разбора текстовой сетки таблицы', availableSeconds: 0, requiredSeconds: 1);
            }

            if ($rawLine === '') {
                continue;
            }

            if (trim($rawLine) === self::TEXT_GRID_ESCAPED_MARKER) {
                $hasEscapedMarker = true;

                continue;
            }

            // Рендерер добавляет один разделитель. Остальные пробелы входят в имя,
            // иначе два разных листа могут получить одну карту столбцов.
            if (preg_match('/^##\s*SHEET:\h?(.+)$/u', $rawLine, $sheetMatch) === 1) {
                if ($currentName !== null) {
                    $rawSheetBuckets[] = [
                        'name' => $currentName,
                        'sheet_number' => $currentNumber,
                        'entries' => $currentEntries,
                        'row_limit_exceeded' => $currentLimitExceeded,
                        'has_anchors' => $currentHasAnchors,
                    ];
                }
                $sheetNumber++;
                $currentName = $sheetMatch[1];
                $currentNumber = $sheetNumber;
                $currentEntries = [];
                $currentLimitExceeded = false;
                $currentHasAnchors = false;
                $pendingAnchorRow = null;

                continue;
            }

            if (preg_match('/^\[sheet:(\d+):row:(\d+)\]$/', trim($rawLine), $anchorMatch) === 1) {
                if ($currentName === null) {
                    $sheetNumber++;
                    $currentName = 'Sheet1';
                    $currentNumber = $sheetNumber;
                }
                $currentHasAnchors = true;
                $pendingAnchorRow = (int) $anchorMatch[2];

                continue;
            }

            if ($currentName === null) {
                $sheetNumber++;
                $currentName = 'Sheet1';
                $currentNumber = $sheetNumber;
            }

            // Preserve embedded newlines in unescaped anchored text_grid rows: any continuation
            // line appearing after an anchored row (before the next [sheet:N:row:R] anchor)
            // belongs to the previous row rather than creating a spurious shifted row.
            if ($currentHasAnchors && $pendingAnchorRow === null && $currentEntries !== []) {
                $lastIdx = array_key_last($currentEntries);
                $currentEntries[$lastIdx]['raw'] .= "\n".$rawLine;

                continue;
            }

            if (count($currentEntries) >= $maxRowsPerSheet) {
                $currentLimitExceeded = true;
                $pendingAnchorRow = null;

                continue;
            }

            $currentEntries[] = [
                'anchor_row' => $pendingAnchorRow,
                'raw' => $rawLine,
            ];
            $pendingAnchorRow = null;
        }

        if ($currentName !== null) {
            $rawSheetBuckets[] = [
                'name' => $currentName,
                'sheet_number' => $currentNumber,
                'entries' => $currentEntries,
                'row_limit_exceeded' => $currentLimitExceeded,
                'has_anchors' => $currentHasAnchors,
            ];
        }

        $sheets = [];
        foreach ($rawSheetBuckets as $bucket) {
            $entries = array_map(
                static fn (array $entry): array => [
                    'anchor_row' => $entry['anchor_row'],
                    'parts' => explode("\t", $entry['raw']),
                ],
                $bucket['entries'],
            );
            $hasUniformRowPrefix = false;

            if (! $bucket['has_anchors'] && $entries !== []) {
                $hasUniformRowPrefix = true;
                $prevPrefix = 0;
                foreach ($entries as $entry) {
                    $first = trim($entry['parts'][0]);
                    if (count($entry['parts']) < 2 || ! ctype_digit($first)) {
                        $hasUniformRowPrefix = false;

                        break;
                    }
                    $num = (int) $first;
                    if ($num <= $prevPrefix) {
                        $hasUniformRowPrefix = false;

                        break;
                    }
                    $prevPrefix = $num;
                }
            }

            $rows = [];
            $autoRow = 0;
            foreach ($entries as $entry) {
                $parts = $entry['parts'];
                $excelRow = $entry['anchor_row'];

                if ($excelRow !== null) {
                    if (ctype_digit(trim($parts[0])) && (int) trim($parts[0]) === $excelRow) {
                        array_shift($parts);
                    }
                } elseif ($hasUniformRowPrefix) {
                    $excelRow = (int) trim((string) array_shift($parts));
                } else {
                    $excelRow = $autoRow + 1;
                }

                $autoRow = max($autoRow, $excelRow);
                $cells = array_map(
                    static fn (string $c): string => trim($hasEscapedMarker ? self::unescapeTextGridCell($c) : $c),
                    $parts,
                );
                if (CellValue::isEmpty($cells)) {
                    continue;
                }

                $rows[] = [
                    'excel_row' => $excelRow,
                    'cells' => $cells,
                ];
            }

            $sheets[] = [
                'name' => $bucket['name'],
                'sheet_number' => $bucket['sheet_number'],
                'rows' => $rows,
                'row_limit_exceeded' => $bucket['row_limit_exceeded'],
            ];
        }

        return $sheets;
    }
}
