<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Services\Procurement\Proxyma\Transport\ProviderNetwork;
use Proxyma\Application\Policy\PolicyResolver as Resolver;
use Proxyma\Contracts\Policy\PolicyResolver;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\EffectivePolicySnapshot;
use Proxyma\Domain\Policy\PolicyExplanation;
use Proxyma\Domain\Policy\SubjectChain;

/** Передаёт panel/slot consumer в штатный package resolver. */
final readonly class CallerPolicyResolver implements PolicyResolver
{
    public function __construct(private Resolver $resolver, private string $panel) {}

    public function resolve(SubjectChain $subjects, Uuid $targetId, string $trafficKey = 'default'): EffectivePolicySnapshot
    {
        $policy = $this->resolver->resolveEffective($subjects, $targetId, $trafficKey, panelKey: $this->panel, bypassCache: true);
        if ($this->panel === 'agelto.provider') {
            $policy = ProviderNetwork::withoutProbeBudgets($policy);
        }

        return $policy->snapshot();
    }

    public function explain(SubjectChain $subjects, Uuid $targetId, string $trafficKey = 'default'): PolicyExplanation
    {
        return $this->resolver->explain($subjects, $targetId, $trafficKey, panelKey: $this->panel);
    }
}
