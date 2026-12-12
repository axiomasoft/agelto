<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Support;

/** Lenient conversion for dashboard projections only. Ledger writes use strict typed values. */
final readonly class TelemetryValue
{
    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    public static function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
