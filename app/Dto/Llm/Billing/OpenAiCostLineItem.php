<?php

declare(strict_types=1);

namespace App\Dto\Llm\Billing;

final readonly class OpenAiCostLineItem
{
    /**
     * @param  numeric-string  $amountUsd
     */
    public function __construct(
        public string $amountUsd,
        public int $amountMicros,
        public string $currency,
        public ?string $projectId,
        public ?string $apiKeyId,
        public ?string $lineItem,
    ) {}
}
