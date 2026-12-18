<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Spreadsheet;

use App\Support\Numbers\DecimalNormalizer;

final readonly class CellValue
{
    /** @var list<string> */
    private const array FORMULA_ERROR_TOKENS = [
        '#REF!', '#DIV/0!', '#VALUE!', '#NAME?', '#N/A', '#NUM!', '#NULL!', '#CALC!', '#SPILL!',
    ];

    public static function isBlankOrDash(string $raw): bool
    {
        $trimmed = trim($raw);

        return $trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–';
    }

    /**
     * @param  list<string>  $cells
     */
    public static function cellAt(array $cells, ?int $index): string
    {
        if ($index === null || $index < 0) {
            return '';
        }

        return $cells[$index] ?? '';
    }

    public static function nullableNonEmpty(string $value): ?string
    {
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return numeric-string|null
     */
    public static function extractPercent(string $text): ?string
    {
        if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $text, $matches) === 1) {
            return DecimalNormalizer::normalize($matches[1], allowLeadingDot: true);
        }

        return null;
    }

    /** @param list<string> $cells */
    public static function isZeroOrBlankRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            $trimmed = trim($cell);
            if ($trimmed === '' || $trimmed === '-' || $trimmed === '—' || $trimmed === '–') {
                continue;
            }
            $num = self::number($trimmed);
            if ($num === null || bccomp($num, '0', 4) !== 0) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $cells */
    public static function isEmpty(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== '') {
                return false;
            }
        }

        return true;
    }

    public static function isFormulaError(string $value): bool
    {
        $upper = strtoupper(trim($value));

        return $upper !== '' && in_array($upper, self::FORMULA_ERROR_TOKENS, true);
    }

    /** @return numeric-string|null */
    public static function number(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || self::isFormulaError($trimmed)) {
            return null;
        }

        return DecimalNormalizer::normalize($trimmed, allowLeadingDot: true);
    }

    /**
     * @param  list<string>  $cells
     * @return numeric-string|null
     */
    public static function lastNumber(array $cells): ?string
    {
        foreach (array_reverse($cells) as $cell) {
            $number = self::number($cell);
            if ($number !== null) {
                return $number;
            }
        }

        return null;
    }
}
