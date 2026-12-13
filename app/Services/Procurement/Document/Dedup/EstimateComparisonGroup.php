<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document\Dedup;

use Closure;
use Generator;

/**
 * @phpstan-import-type EstimateCandidate from EstimateSiblingMatcher
 */
final readonly class EstimateComparisonGroup
{
    /** @param  non-empty-list<EstimateCandidate>  $candidates  Сортировка по сумме. */
    private function __construct(public array $candidates, public bool $allWithinTolerance) {}

    /**
     * Разрыв между соседями больше допуска исключает все пары по разные стороны разрыва.
     * Для неотрицательного числа строк доля разницы растёт при удалении границ друг от друга.
     *
     * @param  list<EstimateCandidate>  $candidates
     * @return Generator<int, self>
     */
    public static function partition(array $candidates): Generator
    {
        foreach ($candidates as $candidate) {
            if ($candidate['rows'] < 0) {
                throw new \InvalidArgumentException('Estimate row count must be non-negative.');
            }
        }

        usort($candidates, static fn (array $a, array $b): int => $a['rows'] <=> $b['rows']);
        foreach (self::segments($candidates, self::rowsMatch(...)) as $byRows) {
            // Сортируем с полной точностью дроби: усечение до 4 знаков при сортировке
            // может поменять местами крайние суммы, чья разность по-разному усекается в bcsub(..., 4).
            usort($byRows, static fn (array $a, array $b): int => self::compareDecimals($a['total_amount'], $b['total_amount']));
            foreach (self::segments($byRows, self::amountsMatch(...)) as $group) {
                // Соседство нетранзитивно. Только совпадение крайних значений гарантирует все пары.
                $rows = array_column($group, 'rows');
                yield new self($group, self::amountsMatch($group[0], $group[array_key_last($group)])
                    && self::rowCountsMatch(min($rows), max($rows)));
            }
        }
    }

    /**
     * @param  list<EstimateCandidate>  $sorted
     * @param  Closure(EstimateCandidate, EstimateCandidate): bool  $withinTolerance
     * @return Generator<int, non-empty-list<EstimateCandidate>>
     */
    private static function segments(array $sorted, Closure $withinTolerance): Generator
    {
        $start = 0;
        $count = count($sorted);
        for ($end = 1; $end <= $count; $end++) {
            if ($end < $count && $withinTolerance($sorted[$end - 1], $sorted[$end])) {
                continue;
            }

            if ($end - $start > 1) {
                $part = array_slice($sorted, $start, $end - $start);
                if ($part !== [] && array_any($part, static fn (array $item): bool => $item['document_id'] !== $part[0]['document_id'])) {
                    yield $part;
                }
            }
            $start = $end;
        }
    }

    /**
     * @param  EstimateCandidate  $a
     * @param  EstimateCandidate  $b
     */
    public static function amountsMatch(array $a, array $b): bool
    {
        $diff = bcsub($a['total_amount'], $b['total_amount'], 4);

        return bccomp($diff, '-0.0500', 4) >= 0 && bccomp($diff, '0.0500', 4) <= 0;
    }

    /**
     * @param  EstimateCandidate  $a
     * @param  EstimateCandidate  $b
     */
    public static function rowsMatch(array $a, array $b): bool
    {
        return self::rowCountsMatch($a['rows'], $b['rows']);
    }

    private static function rowCountsMatch(int $left, int $right): bool
    {
        $ratio = bcdiv((string) abs($left - $right), (string) max($left, $right, 1), 6);

        return bccomp($ratio, '0.020000', 6) <= 0;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     */
    private static function compareDecimals(string $left, string $right): int
    {
        return bccomp($left, $right, max(self::decimalScale($left), self::decimalScale($right), 4));
    }

    /** @return int<0, max> */
    private static function decimalScale(string $value): int
    {
        $dot = strpos($value, '.');

        return $dot === false ? 0 : max(0, strlen($value) - $dot - 1);
    }
}
