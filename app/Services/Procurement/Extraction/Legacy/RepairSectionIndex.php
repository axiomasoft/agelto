<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Legacy;

final readonly class RepairSectionIndex
{
    /**
     * Заголовки с одинаковым текстом различает row_index, закреплённый в EstimateArithmeticVerifier.
     * Подраздел заканчивается на его subtotal, последующие строки относятся к родительскому разделу.
     *
     * @param  list<array<mixed, mixed>>  $rows
     * @param  array<string, int>  $targets
     * @return array<int, string>
     */
    public static function indexedSectionKeys(array $rows, array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $keys = [];
        $key = null;
        $subsectionEnd = null;
        foreach ($rows as $offset => $row) {
            $index = $row['row_index'] ?? null;
            if (! is_int($index)) {
                continue;
            }
            if ($subsectionEnd !== null && $index > $subsectionEnd) {
                $key = null;
                $subsectionEnd = null;
            }
            $type = $row['row_type'] ?? null;
            if ($type === 'section_header' || ($type === 'subsection_header' && ($key === null || $subsectionEnd !== null))) {
                $name = is_string($row['name'] ?? null) ? self::normalizeSectionKey($row['name']) : '';
                $candidate = "section:{$index}:{$name}";
                if (isset($targets[$candidate])) {
                    $key = $candidate;
                    $subsectionEnd = $type === 'subsection_header' ? $targets[$candidate] : null;
                } else {
                    $key = null;
                    $subsectionEnd = null;
                }
            }
            if ($key !== null) {
                $keys[$offset] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  list<array<mixed, mixed>>  $rows
     */
    public static function rowsCarryExplicitSectionTitle(array $rows): bool
    {
        foreach ($rows as $row) {
            if (is_string($row['section_title'] ?? null) && trim($row['section_title']) !== '') {
                return true;
            }
            if (is_string($row['section_id'] ?? null) && trim($row['section_id']) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the normalized section key for a row, supporting both explicit `section_title`/`section_id`
     * and the canonical v2/v3 layout where sections begin at `row_type === 'section_header'` (`name`).
     *
     * @param  array<mixed, mixed>  $row
     */
    public static function resolveRowSectionNorm(array $row, string &$activeSectionNorm, bool $useHeaderFallback = true): string
    {
        foreach (['section_title', 'section_id'] as $explicitKey) {
            if (is_string($row[$explicitKey] ?? null) && trim($row[$explicitKey]) !== '') {
                $norm = self::normalizeSectionKey($row[$explicitKey]);
                if ($norm !== '') {
                    $activeSectionNorm = $norm;

                    return $norm;
                }
            }
        }

        if (! $useHeaderFallback) {
            return '';
        }

        $rowType = is_string($row['row_type'] ?? null) ? $row['row_type'] : null;
        if ($rowType === 'section_header') {
            $headerTitle = is_string($row['name'] ?? null) ? $row['name'] : '';
            $norm = self::normalizeSectionKey($headerTitle);
            if ($norm !== '') {
                $activeSectionNorm = $norm;
            }
        }

        return $activeSectionNorm;
    }

    public static function normalizeSectionKey(string $title): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }
}
