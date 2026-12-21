<?php

declare(strict_types=1);

namespace App\Services\Procurement\Process\Projection;

use Illuminate\Contracts\Config\Repository;

/**
 * Boot-validated policy `process.retention`: сроки горячего хранения ledger history в PostgreSQL.
 * По утверждённому ADR 0012 горячее окно transitions и operator audit в БД — минимум 90 дней;
 * операторский аудит минимум 365 дней обеспечивается холодным архивом S3.
 */
final readonly class RetentionPolicy
{
    public const int MINIMUM_DAYS = 90;

    public int $transitionDays;

    public int $auditDays;

    public function __construct(Repository $config)
    {
        $retention = $config->get('process.retention');
        if (! is_array($retention) || array_keys($retention) !== ['transition_days', 'audit_days']) {
            throw new \InvalidArgumentException('Invalid retention policy: process.retention');
        }
        $this->transitionDays = self::days($retention['transition_days'] ?? null, 'transition_days');
        $this->auditDays = self::days($retention['audit_days'] ?? null, 'audit_days');
    }

    private static function days(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < self::MINIMUM_DAYS) {
            throw new \InvalidArgumentException('Invalid retention policy: process.retention.'.$key);
        }

        return $value;
    }
}
