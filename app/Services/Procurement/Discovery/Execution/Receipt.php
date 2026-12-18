<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

final readonly class Receipt
{
    public function __construct(public string $requestKey, public string $body, public int $promptTokens = 0, public int $completionTokens = 0, public ?string $reference = null) {}
}
