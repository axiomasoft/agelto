<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

interface Transport
{
    public function target(): string;

    /** @param array{dictionary:list<array<string,mixed>>,blacklist:list<array<string,mixed>>} $policy */
    public function receipt(string $key, string $text, array $policy): Receipt;
}
