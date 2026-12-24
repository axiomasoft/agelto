<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Caller;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Proxy\AdmissionReason;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Proxy\CallerEvidenceRepository;
use App\Services\Procurement\Proxyma\Catalog\BindingAdapter;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use Proxyma\Application\Policy\PolicyResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

/** Consumer projections читают package facts, не создавая второй attempt journal. */
final class CallerSendFacts
{
    /** @return array{routes: ProfileBindings, profile: string|null} */
    public static function probeRoutes(ProfileBindings $routes, OutboundRequestPlan $plan, ExecutionContext $context): array
    {
        if ($routes->profileId === null) {
            return ['routes' => $routes, 'profile' => null];
        }

        return app(RuntimeCaller::class)->run($plan, $context, function () use ($routes, $plan, $context): array {
            $target = CallerEvidenceRepository::targetId($plan->targetId->value);
            if (! is_string($target)) {
                throw new AdmissionRejected(AdmissionReason::TargetMissing->value);
            }
            $settings = CallerPolicyContext::resolve($plan, $context);
            $policy = app(PolicyResolver::class)->resolveEffective($settings->subjects, new Uuid($target), $settings->slot, panelKey: $settings->panel, bypassCache: true);
            $profile = $policy->routeProfileId ?? app(BindingAdapter::class)->activeProfile($routes->profileId)->id;
            $all = [];
            $filtered = [];
            foreach (app(CatalogQueries::class)->routesForProfile(TenantKey::system(), $profile) as $route) {
                if ($route->enabled && ! $route->isRetired()) {
                    $binding = new HttpRouteBinding(new ProcessUuid($route->id->value), credentialVersion: $route->credentialVersion);
                    $all[] = $binding;
                    if (! EgressExcludingSnapshots::matchesRoute($route, $plan->excludedEgressIds)) {
                        $filtered[] = $binding;
                    }
                }
            }
            $bindings = $filtered !== [] ? $filtered : $all;

            return ['routes' => new ProfileBindings($bindings, $routes->profileId, $routes->random), 'profile' => $profile->value];
        });
    }

    /** @phpstan-impure Читает изменяемый SQL health после каждого физического send. */
    public static function needsProbe(ProfileBindings $routes, string $sourceTarget, ?string $profile = null): bool
    {
        return CallerEvidenceRepository::needsProbe($routes, $sourceTarget, $profile);
    }

    /** @return list<LedgerRow> */
    public static function probeCandidates(?string $after, int $limit): array
    {
        return CallerEvidenceRepository::probeCandidates($after, $limit);
    }

    public static function completed(string $physical, string $ownerType, string $owner, int $generation): bool
    {
        return CallerEvidenceRepository::completed($physical, $ownerType, $owner, $generation);
    }

    public static function operationSends(string $owner): int
    {
        return CallerEvidenceRepository::operationSends($owner);
    }
}
