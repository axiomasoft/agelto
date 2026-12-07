<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use Proxyma\Contracts\Catalog\CandidateSnapshots;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\EffectivePolicy;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Domain\Routing\Candidate;
use Proxyma\Domain\Routing\CandidateSnapshot;

/**
 * Excludes previously failed egresses/endpoints from candidate selection when alternatives exist.
 */
final readonly class EgressExcludingSnapshots implements CandidateSnapshots
{
    /** @param list<string> $excludedEgressIds */
    public function __construct(
        private CandidateSnapshots $inner,
        private array $excludedEgressIds,
    ) {}

    public function load(TenantKey $tenant, Uuid $profileId, Uuid $targetId, EffectivePolicy $policy): CandidateSnapshot
    {
        return $this->filterSnapshot($this->inner->load($tenant, $profileId, $targetId, $policy));
    }

    /** @param list<string> $excludedEgressIds */
    public static function matchesRoute(Route $route, array $excludedEgressIds): bool
    {
        if ($excludedEgressIds === []) {
            return false;
        }

        return in_array($route->egress->key, $excludedEgressIds, true)
            || ($route->endpointId !== null && in_array($route->endpointId->value, $excludedEgressIds, true))
            || in_array($route->id->value, $excludedEgressIds, true);
    }

    private function filterSnapshot(CandidateSnapshot $snapshot): CandidateSnapshot
    {
        if ($this->excludedEgressIds === []) {
            return $snapshot;
        }

        $hasNonExcludedEligible = false;
        foreach ($snapshot->candidates as $candidate) {
            if ($candidate->eligible()
                && $candidate->route !== null
                && ! self::matchesRoute($candidate->route, $this->excludedEgressIds)) {
                $hasNonExcludedEligible = true;
                break;
            }
        }

        if (! $hasNonExcludedEligible) {
            return $snapshot;
        }

        $filtered = [];
        foreach ($snapshot->candidates as $candidate) {
            if ($candidate->eligible()
                && $candidate->route !== null
                && self::matchesRoute($candidate->route, $this->excludedEgressIds)) {
                $filtered[] = new Candidate(
                    routeId: $candidate->routeId,
                    route: $candidate->route,
                    exclusions: [...$candidate->exclusions, 'egress_excluded'],
                    healthEpochs: $candidate->healthEpochs,
                    healthVersions: $candidate->healthVersions,
                    budgetRevisions: $candidate->budgetRevisions,
                    budgetScopes: $candidate->budgetScopes,
                    budgetReady: $candidate->budgetReady,
                    lastAuthorizedAt: $candidate->lastAuthorizedAt,
                );
            } else {
                $filtered[] = $candidate;
            }
        }

        return new CandidateSnapshot(
            tenant: $snapshot->tenant,
            profile: $snapshot->profile,
            target: $snapshot->target,
            policyRevision: $snapshot->policyRevision,
            observedAt: $snapshot->observedAt,
            candidates: $filtered,
            holds: $snapshot->holds,
        );
    }
}
