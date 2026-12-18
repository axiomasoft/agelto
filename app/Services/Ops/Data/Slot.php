<?php

declare(strict_types=1);

namespace App\Services\Ops\Data;

use Carbon\CarbonImmutable;

final readonly class Slot
{
    /** @param array<string, mixed> $previous */
    public function __construct(
        public string $environment,
        public Checker $checker,
        public CarbonImmutable $asOf,
        public CarbonImmutable $scheduledFor,
        public Policy $policy,
        public array $previous,
        public ?string $token,
    ) {}

    public function expectedSince(): ?int
    {
        $since = data_get($this->previous, '*.metrics.expected_since');

        return is_array($since) && is_int($since[0] ?? null) ? $since[0] : null;
    }
}
