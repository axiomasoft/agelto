<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Infrastructure;

use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;

/**
 * Transient DB failures: connection (08*), resources (53*), admin shutdown/statement timeout
 * (57P01–57P03, 57014), contention that outlived ProcessTransaction retries (40001 serialization,
 * 40P01 deadlock, 55P03 lock_not_available) and a lost connection that the driver reports as a
 * generic HY000 or raw pdo_pgsql code=7 outage (detected by SQLSTATE/message on the driver
 * exception, as Laravel's reconnect logic does).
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

        $driver = self::driverFailure($failure);
        $state = self::sqlState($failure, $driver);
        if ($state !== null) {
            if (str_starts_with($state, '08') || str_starts_with($state, '53') || in_array($state, self::TRANSIENT, true)) {
                return true;
            }
            if ($state !== 'HY000') {
                return false;
            }
        }

        return $driver !== null && self::isLostConnection($driver);
    }

    /** Contention (serialization, deadlock, lock timeout): the database answered, only a lock was lost. */
    public static function isContention(\Throwable $failure): bool
    {
        return $failure instanceof \PDOException
            && in_array(self::sqlState($failure, self::driverFailure($failure)), self::CONTENTION, true);
    }

    // QueryException appends SQL and bindings. Only the driver diagnostic identifies a disconnect.
    private static function driverFailure(\PDOException $failure): ?\Throwable
    {
        return $failure instanceof QueryException ? $failure->getPrevious() : $failure;
    }

    private static function sqlState(\PDOException $failure, ?\Throwable $driver): ?string
    {
        $state = $failure->errorInfo[0] ?? $failure->getCode();
        if (is_string($state) && strlen($state) === 5) {
            return $state;
        }
        if ($driver !== null && preg_match('/\bSQLSTATE\[([0-9A-Z]{5})]/', $driver->getMessage(), $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    private static function isLostConnection(\Throwable $driver): bool
    {
        if ((new LostConnectionDetector)->causedByLostConnection($driver)) {
            return true;
        }
        $message = strtolower($driver->getMessage());

        return str_contains($message, 'could not connect to server')
            || str_contains($message, 'connection refused');
    }
}
