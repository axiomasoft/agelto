<?php

declare(strict_types=1);

namespace App\Dto\Llm\Routing;

use Carbon\CarbonImmutable;

/**
 * Returned when zero eligible LLM execution targets remain for a request.
 */
final readonly class AllTargetsExhausted
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public CarbonImmutable $nextRetryAt,
        public array $diagnostics = [],
    ) {}
}
