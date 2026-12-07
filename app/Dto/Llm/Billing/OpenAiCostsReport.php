<?php

declare(strict_types=1);

namespace App\Dto\Llm\Billing;

final readonly class OpenAiCostsReport
{
    /**
     * @param  list<OpenAiCostBucket>  $buckets
     * @param  numeric-string  $totalCostUsd
     * @param  array<string, int>  $byDayMicros
     * @param  array<string, int>  $byProjectMicros
     * @param  array<string, int>  $byApiKeyMicros
     */
    public function __construct(
        public int $startUnix,
        public int $endUnix,
        public array $buckets,
        public int $totalCostMicros,
        public string $totalCostUsd,
        public array $byDayMicros,
        public array $byProjectMicros,
        public array $byApiKeyMicros,
        public int $pagesFetched,
    ) {}
}
