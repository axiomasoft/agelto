<?php

declare(strict_types=1);

namespace Tests\Support;

/** Nested timings for one Pest process. Never include queries, payloads or test arguments. */
final class ReleaseTimings
{
    /** @var array<string, array{int, int}> */
    private static array $totals = [];

    public static function record(string $phase, int $started): void
    {
        if (getenv('AGELTO_RELEASE_TIMINGS') !== '1') {
            return;
        }

        $elapsed = hrtime(true) - $started;
        if (self::$totals === []) {
            $pid = getmypid();
            register_shutdown_function(static function () use ($pid): void {
                if (getmypid() === $pid) {
                    fwrite(STDERR, "\nAGELTO_PHASES_NS ".json_encode(self::$totals)."\n");
                }
            });
        }
        self::$totals[$phase] ??= [0, 0];
        self::$totals[$phase][0]++;
        self::$totals[$phase][1] += $elapsed;
    }
}
