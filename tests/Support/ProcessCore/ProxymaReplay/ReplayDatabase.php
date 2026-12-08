<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore\ProxymaReplay;

/**
 * Replay fixtures run only against the isolated test database: `agelto_test` in a serial run,
 * `agelto_test_test_<token>` in a Laravel parallel worker. Each replay test owns its own schema.
 */
final class ReplayDatabase
{
    private const string IsolatedName = '/\Aagelto_test(?:_test_[A-Za-z0-9_-]+)?\z/';

    public static function isIsolated(string $database): bool
    {
        return preg_match(self::IsolatedName, $database) === 1;
    }

    /** Returns the isolated database named by a replay worker DSN, or null for any other DSN. */
    public static function fromDsn(string $dsn): ?string
    {
        if (preg_match('/;dbname=([^;]+)\z/', $dsn, $match) !== 1 || ! self::isIsolated($match[1])) {
            return null;
        }

        return $match[1];
    }
}
