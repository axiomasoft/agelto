<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Support\Numbers\DecimalNormalizer;

final readonly class NativeDecimal
{
    public const int MONEY_SCALE = 2;

    public const int COST4_SCALE = 4;

    public const int QUANTITY_SCALE = 6;

    public const int INTERMEDIATE_SCALE = 10;

    /**
     * @return numeric-string|null
     */
    public static function normalizeScale(?string $raw, int $scale): ?string
    {
        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true, maxExponent: 50);
        if ($normalized === null) {
            return null;
        }

        return bcround($normalized, $scale);
    }

    /**
     * Preserves unit rates at full source precision up to 6 fractional digits while
     * keeping at least 2 decimal places (e.g. `15000.00`, `1.2345`).
     *
     * @return numeric-string|null
     */
    public static function normalizeUnitRate(?string $raw): ?string
    {
        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true, maxExponent: 50);
        if ($normalized === null) {
            return null;
        }

        $rounded6 = bcround($normalized, self::QUANTITY_SCALE);
        $trimmed = rtrim(rtrim($rounded6, '0'), '.');
        if (! str_contains($trimmed, '.')) {
            $formatted = $trimmed.'.00';

            return is_numeric($formatted) ? $formatted : null;
        }
        $fracLen = strlen(substr($trimmed, strpos($trimmed, '.') + 1));
        $formatted = $fracLen < 2 ? $trimmed.str_repeat('0', 2 - $fracLen) : $trimmed;

        return is_numeric($formatted) ? $formatted : null;
    }

    public static function decimalPlaces(string $normalized): int
    {
        $dotPos = strpos($normalized, '.');

        return $dotPos === false ? 0 : strlen($normalized) - $dotPos - 1;
    }

    /**
     * @param  list<?string>  $candidates
     */
    public static function firstNonNull(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return numeric-string
     */
    public static function bcAddDecimal(string $left, string $right, int $scale): string
    {
        $a = DecimalNormalizer::normalize($left, allowLeadingDot: true, maxExponent: 50) ?? '0';
        $b = DecimalNormalizer::normalize($right, allowLeadingDot: true, maxExponent: 50) ?? '0';

        return bcadd($a, $b, $scale);
    }

    public static function bcCmpDecimal(string $left, string $right, int $scale): int
    {
        $a = DecimalNormalizer::normalize($left, allowLeadingDot: true, maxExponent: 50) ?? '0';
        $b = DecimalNormalizer::normalize($right, allowLeadingDot: true, maxExponent: 50) ?? '0';

        return bccomp($a, $b, $scale);
    }
}
