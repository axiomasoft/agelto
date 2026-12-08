<?php

declare(strict_types=1);

namespace App\Dto\Llm\Routing;

use App\Dto\Llm\Requests\ProviderErrorClassification;

/**
 * Explicit terminal or deferred failure returned by SmartTargetResolver::resolveWithFailover()
 * when max_failover_hops is exhausted or failover is prohibited (Unknown / FileProcessing / split).
 */
final readonly class FailoverExecutionFailure
{
    /**
     * @param  array<string, mixed>  $lastOutcome
     */
    public function __construct(
        public string $reason,
        public ?ProviderErrorClassification $classification = null,
        public ?ResolvedExecutionTarget $lastTarget = null,
        public array $lastOutcome = [],
        public ?int $retryAfterSeconds = null,
        public int $attemptsExecuted = 0,
        public bool $preserveReservation = false,
    ) {}
}
