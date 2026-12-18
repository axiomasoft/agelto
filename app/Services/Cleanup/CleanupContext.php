<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use DateTimeImmutable;

final readonly class CleanupContext
{
    public function __construct(
        public DateTimeImmutable $now,
        public int $ttlHours,
        public int $limit,
        public bool $dryRun,
    ) {}
}
