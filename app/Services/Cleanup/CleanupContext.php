<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use Closure;
use DateTimeImmutable;

final readonly class CleanupContext
{
    public function __construct(
        public DateTimeImmutable $now,
        public int $ttlHours,
        public int $limit,
        public bool $dryRun,
        public ?CleanupBudget $budget = null,
        public int $intervalMinutes = 1,
    ) {}

    /** @param Closure(): int $removeOne */
    public function removeIndividually(int $maxObjects, Closure $removeOne): CleanupResult
    {
        if ($this->dryRun) {
            throw new \LogicException('Cannot delete in preview.');
        }

        $count = 0;
        for ($i = 0; $i < min($maxObjects, $this->limit); $i++) {
            if (($stop = $this->budget?->stopReason()) !== null) {
                return new CleanupResult($count, $count, reason: $stop);
            }
            $removed = $removeOne();
            if ($removed === 0) {
                break;
            }
            $count += $removed;
        }

        return CleanupResult::counted($count, false);
    }
}
