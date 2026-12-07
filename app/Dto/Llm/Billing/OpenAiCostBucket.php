<?php

declare(strict_types=1);

namespace App\Dto\Llm\Billing;

use Carbon\CarbonImmutable;

final readonly class OpenAiCostBucket
{
    /**
     * @param  list<OpenAiCostLineItem>  $results
     */
    public function __construct(
        public CarbonImmutable $startTime,
        public CarbonImmutable $endTime,
        public string $dayUtc,
        public array $results,
        public int $bucketCostMicros,
    ) {}
}
