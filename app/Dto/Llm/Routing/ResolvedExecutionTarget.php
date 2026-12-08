<?php

declare(strict_types=1);

namespace App\Dto\Llm\Routing;

use App\Dto\Llm\Requests\PricingSnapshot;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\LlmRoutingPolicy;

/**
 * Resolved execution target, policy, pricing snapshot, and call configuration.
 */
final readonly class ResolvedExecutionTarget
{
    public function __construct(
        public LlmAccount $account,
        public LlmModel $model,
        public ExecutionTarget $target,
        public LlmRoutingPolicy $policy,
        public PricingSnapshot $pricing,
        public string $inputMode,
        public string $plannedCacheTtl,
        public ?string $resolvedEffort,
        public float $score,
        public string $serviceTier = 'standard',
        public int $expectedPrefixReuses = 1,
        public ?string $apiSurface = null,
    ) {}
}
