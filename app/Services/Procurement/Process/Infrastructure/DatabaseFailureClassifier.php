<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Infrastructure;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;

/**
 * Transient DB failures: connection (08*), resources (53*), admin shutdown/statement timeout
 * (57P01–57P03, 57014), contention that outlived ProcessTransaction retries (40001 serialization,
 * 40P01 deadlock, 55P03 lock_not_available) and a lost connection that the driver reports as a
 * generic HY000 (detected by message, as Laravel's reconnect logic does).
 * Constraint/schema/programming SQL errors are not masked as an outage and propagate visibly.
 */
final class DatabaseFailureClassifier
{
    private const array TRANSIENT = ['25P04', '40P01', '40001', '55P03', '57P01', '57P02', '57P03', '57014'];

    private const array CONTENTION = ['40001', '40P01', '55P03'];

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
        if (str_starts_with($state, '08') || str_starts_with($state, '53') || in_array($state, self::TRANSIENT, true)
            || in_array($state, self::CONTENTION, true)) {
            return true;
        }

        // QueryException appends SQL and bindings. Only the driver diagnostic identifies a disconnect.
        $driver = $failure instanceof QueryException ? $failure->getPrevious() : $failure;

        return $state === 'HY000' && $driver !== null && (new LostConnectionDetector)->causedByLostConnection($driver);
    }

    /** Contention (serialization, deadlock, lock timeout): the database answered, only a lock was lost. */
    public static function isContention(\Throwable $failure): bool
    {
        return $failure instanceof \PDOException
            && in_array($failure->errorInfo[0] ?? $failure->getCode(), self::CONTENTION, true);
    }
}
