<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Hybrid;

use App\Support\Numbers\DecimalNormalizer;
use RoundingMode;

final readonly class SheetDecimal
{
    public const int MONEY_SCALE = 2;

    public const int UNIT_PRICE_SCALE = 6;

    public const int QUANTITY_SCALE = 6;

    /**
     * Scales monetary strings by unit_scale_rub (1 or 1000) via BCMath BEFORE rounding.
     *
     * @return numeric-string|null
     */
    public static function scaleMoney(?string $raw, int $unitScaleRub, int $scale): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true);
        if ($normalized === null) {
            return null;
        }

        $scaled = $unitScaleRub > 1
            ? bcmul($normalized, (string) $unitScaleRub, max(6, $scale + 4))
            : $normalized;

        return bcround($scaled, $scale, RoundingMode::HalfAwayFromZero);
    }

    /**
     * Scales unit and resource prices by unit_scale_rub while preserving fractional precision up to UNIT_PRICE_SCALE (6),
     * trimming excess trailing zeros down to MONEY_SCALE (2) so exact kopeks keep `.00` and sub-kopek prices stay exact.
     *
     * @return numeric-string|null
     */
    public static function scaleUnitPrice(?string $raw, int $unitScaleRub): ?string
    {
        $rounded = self::scaleMoney($raw, $unitScaleRub, self::UNIT_PRICE_SCALE);
        if ($rounded === null) {
            return null;
        }

        $fraction = explode('.', $rounded, 2)[1] ?? '';
        $scale = max(self::MONEY_SCALE, strlen(rtrim($fraction, '0')));

        return bcround($rounded, $scale, RoundingMode::HalfAwayFromZero);
    }

    /** @return numeric-string|null */
    public static function roundScale(?string $raw, int $scale): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $normalized = DecimalNormalizer::normalize($raw, allowLeadingDot: true);
        if ($normalized === null) {
            return null;
        }

        return bcround($normalized, $scale);
    }
}
