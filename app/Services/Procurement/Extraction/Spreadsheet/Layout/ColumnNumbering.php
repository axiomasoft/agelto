<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet\Layout;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Services\Procurement\Extraction\Spreadsheet\CellValue;

final readonly class ColumnNumbering
{
    /**
     * @param  list<array{excel_row: int, cells: list<string>}>  $rows
     * @return array{start: int, width: int}|null
     */
    public static function findInitialNumbering(array $rows, int $dataStartPosition): ?array
    {
        $limit = min($dataStartPosition, count($rows));
        for ($i = $limit - 1; $i >= 0; $i--) {
            $entry = $rows[$i] ?? null;
            if ($entry === null) {
                continue;
            }
            $span = self::numberingSpan($entry['cells']);
            if ($span !== null) {
                return $span;
            }
        }

        return null;
    }

    public static function isNumberingSpanAlignedWithSheet(
        int $start,
        int $width,
        ?string $sheetGrid,
        ?EstimateFormVariant $formVariant,
        ColumnMapperColumns $columns,
        ?int $initialHeaderMaxCol,
    ): bool {
        $expectedWidth = match ($formVariant) {
            EstimateFormVariant::Bim421_12Col, EstimateFormVariant::Rim421_12Col => 12,
            EstimateFormVariant::Mds8135_11Col => 11,
            EstimateFormVariant::Resource421_10Col => 10,
            EstimateFormVariant::Ks2Okud0322005 => 8,
            EstimateFormVariant::Ks3Okud0322001 => 6,
            default => match ($sheetGrid) {
                'order_421_12', 'order_421_12_rim' => 12,
                'mds_81_35_11' => 11,
                'order_421_resource_10' => 10,
                default => null,
            },
        };

        if ($expectedWidth !== null && $width !== $expectedWidth) {
            return false;
        }

        if ($columns->position_no !== null) {
            if ($columns->position_no !== $start) {
                return false;
            }
        } elseif ($start > 0) {
            return false;
        }

        $spanEnd = $start + $width - 1;
        foreach ($columns->asMap() as $mappedIdx) {
            if ($mappedIdx !== null && ($mappedIdx < $start || $mappedIdx > $spanEnd)) {
                return false;
            }
        }

        if ($initialHeaderMaxCol !== null && $spanEnd > $initialHeaderMaxCol) {
            return false;
        }

        if ($expectedWidth === 12) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 6)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 11);
        }

        if ($expectedWidth === 11) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 3)
                && ($columns->total_price_base === null || in_array($columns->total_price_base, [$start + 6, $start + 7], true));
        }

        if ($expectedWidth === 10) {
            return ($columns->code === null || $columns->code === $start + 1)
                && ($columns->name === null || $columns->name === $start + 2)
                && ($columns->unit === null || $columns->unit === $start + 3)
                && ($columns->quantity === null || $columns->quantity === $start + 6)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 9);
        }

        if ($expectedWidth === 8) {
            return ($columns->estimate_position_no === null || $columns->estimate_position_no === $start + 1)
                && ($columns->total_price_curr === null || $columns->total_price_curr === $start + 7);
        }

        if ($expectedWidth === 6) {
            return $columns->ks3_period === null || $columns->ks3_period === $start + 5;
        }

        return true;
    }

    /**
     * Detects a maximal contiguous integer column-numbering run `1, 2, ..., W` (W >= 6).
     *
     * @param  list<string>  $cells
     * @return array{start: int, width: int}|null
     */
    public static function numberingSpan(array $cells): ?array
    {
        $count = count($cells);
        if ($count < 6) {
            return null;
        }

        /** @var array{start: int, width: int}|null $best */
        $best = null;
        for ($start = 0; $start <= $count - 6; $start++) {
            $first = $cells[$start] ?? '';
            if (CellValue::number($first) !== '1') {
                continue;
            }

            $width = 1;
            while ($start + $width < $count) {
                $next = $cells[$start + $width] ?? '';
                if (CellValue::number($next) !== (string) ($width + 1)) {
                    break;
                }
                $width++;
            }

            if ($width >= 6 && ($best === null || $width > $best['width'])) {
                $best = ['start' => $start, 'width' => $width];
            }
        }

        return $best;
    }

    /**
     * Строка нумерации граф, в которой объединённые ячейки дали подряд идущие дубли
     * («1 2 3 3 3 4 5 6»). Возвращает логический пролёт без дублей или null, если дублей
     * нет (тогда строку уже обрабатывает {@see numberingSpan()}). Позиции колонок из него
     * брать нельзя: физические индексы смещены объединениями.
     *
     * @param  list<string>  $cells
     * @return array{start: int, width: int}|null
     */
    public static function mergedNumberingSpan(array $cells): ?array
    {
        $deduped = [];
        $previous = null;
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed !== '' && $trimmed === $previous) {
                continue;
            }
            $deduped[] = $cell;
            $previous = $trimmed === '' ? null : $trimmed;
        }

        return count($deduped) === count($cells) ? null : self::numberingSpan($deduped);
    }

    /**
     * Номера граф — адреса якорей. Допустимы только пустые промежутки.
     * Дубли без описи объединений, пропуски и перестановки не исправляем.
     *
     * @param  list<string>  $cells
     * @return non-empty-list<int>|null
     */
    public static function spacedTwelve(array $cells): ?array
    {
        if (count($cells) <= 12) {
            return null;
        }
        $indexes = [];
        foreach ($cells as $column => $value) {
            if ($value === '') {
                continue;
            }
            if ($value !== (string) (count($indexes) + 1)) {
                return null;
            }
            $indexes[] = $column;
        }

        return count($indexes) === 12 && $indexes[11] > $indexes[0] + 11 ? $indexes : null;
    }

    /**
     * @param  list<string>  $cells
     * @return array{0: string, 1: int}|null
     */
    public static function numbering(array $cells): ?array
    {
        $span = self::numberingSpan($cells);
        if ($span === null) {
            return null;
        }

        $grid = match ($span['width']) {
            12 => 'order_421_12',
            11 => 'mds_81_35_11',
            10 => 'order_421_resource_10',
            default => null,
        };

        return $grid !== null ? [$grid, $span['start']] : null;
    }
}
