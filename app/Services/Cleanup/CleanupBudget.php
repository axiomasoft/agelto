<?php

declare(strict_types=1);

namespace App\Services\Cleanup;

use App\Enums\Cleanup\CleanupReason;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Lock as LockContract;

final class CleanupBudget
{
    private readonly int $deadline;

    private ?string $stopped = null;

    public function __construct(private readonly ProcessClock $clock, int $seconds, private readonly ?LockContract $lock = null)
    {
        $this->deadline = $clock->monotonicNs() + $seconds * 1_000_000_000;
    }

    public function remainingMs(): int
    {
        return max(0, intdiv($this->deadline - $this->clock->monotonicNs(), 1_000_000));
    }

    /** @phpstan-impure */
    public function stopReason(): ?string
    {
        if ($this->stopped !== null) {
            return $this->stopped;
        }
        if ($this->remainingMs() === 0) {
            return $this->stopped = CleanupReason::PartialBudget->value;
        }
        // Redis сравнивает owner и продлевает TTL одной атомарной операцией.
        if ($this->lock !== null && (! $this->lock instanceof Lock || ! $this->lock->refresh())) {
            return $this->stopped = CleanupReason::Busy->value;
        }

        return null;
    }
}
