<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * How long a test waits for another process (worker, Horizon, fixture server) to reach a state it
 * asserts on. A passing run returns at the first sign, so the bound only matters when something hangs;
 * it comes from the rig (PROCESS_CORE_BARRIER_SECONDS in compose.core-test.yml) because a loaded
 * host starts a PHP process in many seconds rather than the milliseconds a bare-metal run needs.
 */
final class Barrier
{
    public const string ENV = 'PROCESS_CORE_BARRIER_SECONDS';

    private const int DEFAULT_SECONDS = 30;

    public static function seconds(): int
    {
        $raw = getenv(self::ENV);
        if ($raw === false || $raw === '') {
            return self::DEFAULT_SECONDS;
        }
        if (preg_match('/^[1-9][0-9]{0,3}$/D', $raw) !== 1) {
            throw new \InvalidArgumentException(self::ENV.' must be a positive number of seconds.');
        }

        return (int) $raw;
    }

    public static function nanoseconds(): int
    {
        return self::seconds() * 1_000_000_000;
    }
}
