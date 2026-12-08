<?php

declare(strict_types=1);

namespace App\Support\Runtime;

/**
 * Raises the CLI memory_limit for one command without ever lowering it: PHP refuses a limit below the
 * memory already in use, which a command run inside a long test process would hit with "Failed to set
 * memory limit", and `-1` (unlimited) must stay unlimited.
 */
final class MemoryLimit
{
    /**
     * @param  string  $wanted  php.ini size notation, e.g. "512M" or "-1"
     * @return string|null the previous limit to hand to {@see self::restore()}, or null when nothing changed
     */
    public static function raiseTo(string $wanted): ?string
    {
        $current = (string) ini_get('memory_limit');
        if (self::bytes($current) >= self::bytes($wanted)) {
            return null;
        }
        ini_set('memory_limit', $wanted);

        return $current;
    }

    /** Puts the previous limit back unless the memory used meanwhile no longer fits under it. */
    public static function restore(?string $previous): void
    {
        if ($previous === null) {
            return;
        }
        if (self::bytes($previous) === PHP_INT_MAX || memory_get_usage(true) < self::bytes($previous)) {
            ini_set('memory_limit', $previous);
        }
    }

    private static function bytes(string $limit): int
    {
        $bytes = ini_parse_quantity($limit);

        return $bytes === -1 ? PHP_INT_MAX : $bytes;
    }
}
