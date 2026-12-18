<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analysis\Recovery;

/** Scheduling only. Neither a closed reservation nor a timeout authorizes another send. */
final readonly class MissingLinkage
{
    public const string REASON = 'missing_linkage';

    public const int VERSION = 1;

    public function __construct(
        public int $checks,
        public int $age,
        public ?int $responseWindow,
    ) {}

    public function cold(): bool
    {
        return $this->checks >= 3 && $this->responseWindow !== null && $this->age >= $this->responseWindow;
    }

    public function delay(string $workId): int
    {
        $base = match ($this->checks) {
            1 => 30,
            2 => 120,
            3 => 600,
            4 => 3600,
            default => 21600,
        };
        $jitter = crc32($workId) % (1 + intdiv($base, 5));
        $delay = $base === 21600 ? $base - $jitter : $base + $jitter;
        if ($this->responseWindow !== null && $this->age < $this->responseWindow) {
            return min($delay, $this->responseWindow - $this->age);
        }

        return $delay;
    }
}
