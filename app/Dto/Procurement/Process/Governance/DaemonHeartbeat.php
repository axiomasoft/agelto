<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Governance;

use App\Enums\Procurement\Process\Governance\DaemonHealth;

/** Состояние всей роли и данные её последнего экземпляра из одного снимка БД. */
final readonly class DaemonHeartbeat
{
    public function __construct(
        public DaemonHealth $health,
        public string $instanceId,
        public string $host,
        public int $pid,
        public string $lastTickAt,
        public ?string $lastErrorCode,
    ) {}
}
