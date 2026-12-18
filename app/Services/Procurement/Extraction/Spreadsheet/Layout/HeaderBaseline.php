<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;

final readonly class HeaderBaseline
{
    /**
     * @param  list<list<string>>  $headerRows
     * @return array<string, true>
     */
    public static function buildHeaderRepeatSignatures(array $headerRows): array
    {
        $signatures = [];
        foreach ($headerRows as $row) {
            $sig = self::rowSignature($row);
            if ($sig !== '') {
                $signatures[$sig] = true;
            }
        }

        return $signatures;
    }

    /**
     * @param  list<string>  $cells
     * @param  array<string, true>  $headerSignatures
     */
    public static function isRepeatedHeaderRow(array $cells, array $headerSignatures): bool
    {
        if ($headerSignatures === []) {
            return false;
        }

        $sig = self::rowSignature($cells);

        return $sig !== '' && isset($headerSignatures[$sig]);
    }

    /**
     * @param  list<string>  $cells
     */
    private static function rowSignature(array $cells): string
    {
        $nonEmpty = array_values(array_filter(
            array_map(static fn (string $c): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $c)), 'UTF-8'), $cells),
            static fn (string $c): bool => $c !== '',
        ));

        return count($nonEmpty) >= 3 ? implode('|', $nonEmpty) : '';
    }

    /**
     * @param  list<list<string>>  $headerRows
     * @return array<string, true>
     */
    public static function buildHeaderPositionalSignatures(array $headerRows): array
    {
        $signatures = [];
        foreach ($headerRows as $row) {
            $sig = self::rowPositionalSignature($row);
            if ($sig !== '') {
                $signatures[$sig] = true;
            }
        }

        return $signatures;
    }

    /**
     * Preserves 0-based column indices so horizontally shifted header repeats do not collide.
     *
     * @param  list<string>  $cells
     */
    public static function rowPositionalSignature(array $cells): string
    {
        $parts = [];
        foreach ($cells as $idx => $cell) {
            $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $cell)), 'UTF-8');
            if ($normalized !== '') {
                $parts[] = "{$idx}:{$normalized}";
            }
        }

        return count($parts) >= 3 ? implode('|', $parts) : '';
    }

    /**
     * Captures normalized header texts, classified roles per 0-based column, and the rightmost
     * non-empty header column index from initial table header rows (>= 2 non-empty cells).
     *
     * @param  list<list<string>>  $headerRows
     * @return array{
     *     cells_by_col: array<int, array<string, true>>,
     *     roles_by_col: array<int, array<string, true>>,
     *     max_col: ?int
     * }
     */
    public static function buildInitialHeaderBaseline(
        array $headerRows,
        ColumnMapperColumns $columns,
        ?EstimateFormVariant $formVariant,
    ): array {
        $cellsByCol = [];
        $rolesByCol = [];
        $maxCol = null;

        /** @var list<array<int, string>> $normalizedRows */
        $normalizedRows = [];
        foreach ($headerRows as $row) {
            /** @var array<int, string> $rowNormalized */
            $rowNormalized = [];
            foreach ($row as $idx => $rawCell) {
                $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $rawCell)), 'UTF-8');
                if ($text !== '') {
                    $rowNormalized[$idx] = $text;
                }
            }

            // Skip single-cell title banners above the table header.
            if (count($rowNormalized) < 2) {
                continue;
            }

            $normalizedRows[] = $rowNormalized;
            foreach (array_keys($rowNormalized) as $idx) {
                $maxCol = $maxCol === null ? $idx : max($maxCol, $idx);
            }
        }

        foreach ($normalizedRows as $rowIdx => $rowNormalized) {
            foreach ($rowNormalized as $idx => $text) {
                $cellsByCol[$idx][$text] = true;

                // Horizontally merged parent headers (repeated text across neighbors OR
                // anchor-only parent cell above sub-row leaf headers) should allow exact repeat
                // text without polluting leaf-column role baselines.
                $isMergedHorizontalSpan = ($rowNormalized[$idx - 1] ?? null) === $text
                    || ($rowNormalized[$idx + 1] ?? null) === $text;
                if (
                    $isMergedHorizontalSpan
                    || self::hasSubHeaderChildBelow($normalizedRows, $rowIdx, $rowNormalized, $idx, $maxCol)
                ) {
                    continue;
                }

                $role = HeaderRoles::resolveContextualHeaderCellRole($text, $idx, $columns, $formVariant);
                if ($role !== null) {
                    $rolesByCol[$idx][$role] = true;
                }
            }
        }

        return [
            'cells_by_col' => $cellsByCol,
            'roles_by_col' => $rolesByCol,
            'max_col' => $maxCol,
        ];
    }

    /**
     * Checks whether a header cell at ($rowIdx, $colIdx) acts as a parent group header above
     * at least one lower header row — either directly above a non-empty child in $colIdx, or as
     * an anchor-only merged cell whose empty right neighbor(s) have non-empty child cell(s) below.
     *
     * @param  list<array<int, string>>  $normalizedRows
     * @param  array<int, string>  $currentRow
     */
    private static function hasSubHeaderChildBelow(
        array $normalizedRows,
        int $rowIdx,
        array $currentRow,
        int $colIdx,
        ?int $maxCol,
    ): bool {
        $rowCount = count($normalizedRows);
        if ($rowIdx >= $rowCount - 1) {
            return false;
        }

        for ($subRowIdx = $rowIdx + 1; $subRowIdx < $rowCount; $subRowIdx++) {
            if (isset($normalizedRows[$subRowIdx][$colIdx])) {
                return true;
            }
        }

        if ($maxCol === null) {
            return false;
        }

        for ($probeCol = $colIdx + 1; $probeCol <= $maxCol; $probeCol++) {
            if (isset($currentRow[$probeCol])) {
                break;
            }

            for ($subRowIdx = $rowIdx + 1; $subRowIdx < $rowCount; $subRowIdx++) {
                if (isset($normalizedRows[$subRowIdx][$probeCol])) {
                    return true;
                }
            }
        }

        return false;
    }
}
