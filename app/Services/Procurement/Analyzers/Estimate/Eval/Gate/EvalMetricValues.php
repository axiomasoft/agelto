<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\Estimate\Eval\Gate;

use App\Services\Procurement\Analyzers\Estimate\Core\DecimalNormalizer;

final readonly class EvalMetricValues
{
    public const int METRIC_SCALE = 4;

    private const int RESULT_DB_SCALE = 6;

    /**
     * @return numeric-string|null
     */
    public function nullableNumericString(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $str = (string) $value;

            return is_numeric($str) ? $str : null;
        }

        if (is_string($value) && trim($value) !== '') {
            return DecimalNormalizer::normalize($value);
        }

        return null;
    }

    /**
     * @param  numeric-string  $value
     * @return numeric-string
     */
    public function bcRoundScale(string $value): string
    {
        return bcround($value, self::METRIC_SCALE, \RoundingMode::HalfAwayFromZero);
    }

    public function intFromMixed(mixed $value): int
    {
        return is_int($value) || is_numeric($value) ? (int) $value : 0;
    }

    public function formatDbDecimal(string $value): string
    {
        $norm = DecimalNormalizer::normalize($value) ?? '0';

        return bcround($norm, self::RESULT_DB_SCALE, \RoundingMode::HalfAwayFromZero);
    }
}
