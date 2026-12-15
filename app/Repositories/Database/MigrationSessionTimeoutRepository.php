<?php

declare(strict_types=1);

namespace App\Repositories\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

final readonly class MigrationSessionTimeoutRepository
{
    private const string TIMEOUT_PATTERN = '/^(?:0|\d+(?:ms|s|min))$/';

    public function applyForConnection(ConnectionInterface $connection): void
    {
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            return;
        }

        $lockTimeout = $this->resolveTimeout($connection, 'migration_lock_timeout', '5s');
        $statementTimeout = $this->resolveTimeout($connection, 'migration_statement_timeout', '60s');

        if ($lockTimeout !== '0') {
            $connection->statement("SET lock_timeout = '{$lockTimeout}'");
        }

        if ($statementTimeout !== '0') {
            $connection->statement("SET statement_timeout = '{$statementTimeout}'");
        }
    }

    public function resetForConnection(ConnectionInterface $connection): void
    {
        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            return;
        }

        $connection->statement('RESET lock_timeout');
        $connection->statement('RESET statement_timeout');
    }

    public static function validateTimeout(mixed $value, string $settingName): string
    {
        if ($value === 0) {
            return '0';
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("Invalid PostgreSQL migration timeout for {$settingName}: expected string.");
        }

        $trimmed = trim($value);
        if (preg_match(self::TIMEOUT_PATTERN, $trimmed) !== 1) {
            throw new InvalidArgumentException(
                "Invalid PostgreSQL migration timeout '{$value}' for {$settingName}; expected '0' or ^\\d+(?:ms|s|min)$."
            );
        }

        return $trimmed;
    }

    private function resolveTimeout(Connection $connection, string $key, string $default): string
    {
        $name = $connection->getName();
        $raw = is_string($name) && $name !== ''
            ? config("database.connections.{$name}.{$key}")
            : null;

        if ($raw === null) {
            $raw = $connection->getConfig($key);
        }

        return self::validateTimeout($raw ?? $default, $key);
    }
}
