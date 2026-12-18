<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

final readonly class Work
{
    /** @param array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>} $policy */
    public function __construct(
        public string $job, public string $lease, public string $key, public string $inputHash,
        public string $text, public array $policy, public bool $complete, public bool $capture,
    ) {}
}
