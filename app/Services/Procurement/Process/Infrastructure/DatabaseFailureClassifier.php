<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Infrastructure;

use Illuminate\Database\LostConnectionDetector;

/**
 * Transient DB failures: connection (08*), resources (53*), admin shutdown/statement timeout
 * (57P01–57P03, 57014), contention that outlived ProcessTransaction retries (40001 serialization,
 * 40P01 deadlock, 55P03 lock_not_available) and a lost connection that the driver reports as a
 * generic HY000 (detected by message, as Laravel's reconnect logic does).
 * Constraint/schema/programming SQL errors are not masked as an outage and propagate visibly.
 */
final class DatabaseFailureClassifier
{
    private const array TRANSIENT = ['57P01', '57P02', '57P03', '57014', '40001', '40P01', '55P03'];

    public static function isTransient(\Throwable $failure): bool
    {
        // QueryException extends PDOException: SQLSTATE lives in errorInfo[0], otherwise in code.
        if (! $failure instanceof \PDOException) {
            return false;
        }
        $state = $failure->errorInfo[0] ?? $failure->getCode();
        if (! is_string($state) || strlen($state) !== 5) {
            return false;
        }
        if (str_starts_with($state, '08') || str_starts_with($state, '53') || in_array($state, self::TRANSIENT, true)) {
            return true;
        }

        // Only the generic HY000 is matched by message: a specific SQLSTATE always wins.
        return $state === 'HY000' && (new LostConnectionDetector)->causedByLostConnection($failure);
    }
}
