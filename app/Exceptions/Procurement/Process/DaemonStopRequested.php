<?php

declare(strict_types=1);

namespace App\Exceptions\Procurement\Process;

use Closure;
use RuntimeException;

/** Graceful control transfer only between completed transactions, never from a heartbeat in flight. */
final class DaemonStopRequested extends RuntimeException
{
    /** @param (Closure(bool=): void)|null $heartbeat */
    public static function checkpoint(?Closure $heartbeat): void
    {
        $heartbeat?->__invoke(true);
    }
}
