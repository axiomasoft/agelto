<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Process\Governance;

/** Сводка по всем когортам одной стадии с учётом административных пауз. */
final readonly class StageWorkload
{
    public function __construct(
        public int $eligible = 0,
        public int $paused = 0,
        public int $waitingRemote = 0,
        public int $storageUnavailable = 0,
        public int $noRoute = 0,
        public int $oldestEligibleSeconds = 0,
    ) {}
}
