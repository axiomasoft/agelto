<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\SourceCapability;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Proxy\SourceTargetRepository;
use App\Repositories\Procurement\Proxy\TransactionalCatalogRepository;
use App\Services\Procurement\Proxyma\Budget\ProxymaBudgetGuard;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Policy\PolicyCommands;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\RetireCatalogEntityCommand;
use Proxyma\Domain\Catalog\UpsertTargetCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\PolicyConflict;
use Proxyma\Domain\Policy\PolicyScope;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Domain\Policy\UpdatePolicyCommand;

/**
 * Идемпотентно материализует в Proxyma (`pxm_targets`, `prc_proxyma_target_links`,
 * `pxm_target_health`, `pxm_route_target_health`, `pxm_budgets`, `pxm_policy_heads` `global:system`)
 * состояние `prc_source_targets` после `platform:sync-catalog` и `retireTarget`.
 */
final readonly class SourceTargetProxymaSynchronizer
{
    public function __construct(
        private CatalogCommands $catalog,
        private PolicyCommands $policies,
        private TenantContextResolver $tenants,
        private ProxymaMaintenanceContext $maintenance,
        private SourceTargetRepository $links = new SourceTargetRepository,
        private TransactionalCatalogRepository $transactionalCatalog = new TransactionalCatalogRepository,
    ) {}

    public function syncOwner(?int $platformId, ?string $providerKey): void
    {
        $this->ensureGlobalSystemPolicy();

        $sources = $this->links->ownedSources($platformId, $providerKey);

        foreach ($sources as $source) {
            if ($source->nullableString('retired_at') === null) {
                $this->syncActiveSourceTarget($source);
            } else {
                $this->retireLinkedTarget($source->string('id'), $source->int('policy_version'));
            }
        }
    }

    public function retireSourceTarget(ProcessUuid $sourceTargetId): void
    {
        $source = $this->links->source($sourceTargetId);
        if ($source === null || $source->nullableString('retired_at') === null) {
            return;
        }

        $this->retireLinkedTarget($source->string('id'), $source->int('policy_version'));
    }

    private function ensureGlobalSystemPolicy(): void
    {
        $exists = $this->links->hasGlobalPolicy();

        if ($exists) {
            return;
        }

        if (DB::transactionLevel() > 0) {
            $this->transactionalCatalog->initializeGlobalPolicy();

            return;
        }

        try {
            $this->maintenance->run(ProxymaMaintenanceContext::CATALOG_POLICY_INIT, function (): void {
                $tenant = TenantKey::system();
                $actor = new CatalogMutationActor(
                    $this->tenants->resolve()->actor,
                    'Materialize global:system Proxyma policy head',
                    expectedRevision: 0,
                    idempotencyKey: 'source-catalog-sync:policy:global:'.TenantKey::SYSTEM.':'.Uuid::random()->value,
                );

                $this->policies->update(new UpdatePolicyCommand(
                    headId: Uuid::random(),
                    tenant: $tenant,
                    scope: PolicyScope::Global,
                    scopeId: TenantKey::SYSTEM,
                    serializedPatch: '{"schema_version":1,"operations":{}}',
                    actor: $actor,
                ));
            });
        } catch (PolicyConflict) {
            $stillMissing = ! $this->links->hasGlobalPolicy();
            if ($stillMissing) {
                throw new \LogicException('Unable to materialize global:system Proxyma policy head.');
            }
        }
    }

    private function syncActiveSourceTarget(LedgerRow $source): void
    {
        $sourceId = $source->string('id');
        $policyVersion = $source->int('policy_version');
        $origin = CanonicalOrigin::fromUrl($source->string('canonical_origin'));

        $link = $this->links->sourceLink($sourceId);

        $targetId = new Uuid($link !== null ? $link->string('target_id') : $sourceId);
        $existingTarget = $this->links->activeTarget($targetId);

        if ($existingTarget !== null && $existingTarget->nullableString('retired_at') !== null) {
            return;
        }

        $activeRoutes = $this->links->routes();

        $missingBudgets = $this->missingBudgetsForTarget($source, $origin, $activeRoutes);
        $targetHealthMissing = $this->links->missingHealth($targetId);

        $routeTargetHealthMissing = false;
        if ($activeRoutes !== []) {
            $activeRouteIds = array_map(static fn (LedgerRow $r): string => $r->string('id'), $activeRoutes);
            $presentPairs = $this->links->healthPairCount($targetId, $activeRouteIds);
            $routeTargetHealthMissing = $presentPairs < count($activeRouteIds);
        }

        $needsUpsert = $existingTarget === null
            || $existingTarget->string('canonical_origin') !== $origin->value()
            || $targetHealthMissing
            || $routeTargetHealthMissing
            || $missingBudgets !== [];

        if ($needsUpsert) {
            if (DB::transactionLevel() > 0) {
                $this->transactionalCatalog->materializeTargetInTransaction(
                    targetId: $targetId,
                    sourceId: $sourceId,
                    origin: $origin,
                    existingTarget: $existingTarget,
                    activeRoutes: $activeRoutes,
                    missingBudgets: $missingBudgets,
                );
            } else {
                $expectedRevision = $existingTarget === null ? 0 : $existingTarget->int('revision');
                $this->maintenance->run(ProxymaMaintenanceContext::CATALOG_TARGET_UPSERT, function () use (
                    $targetId,
                    $sourceId,
                    $origin,
                    $expectedRevision,
                    $missingBudgets,
                ): void {
                    $actor = new CatalogMutationActor(
                        $this->tenants->resolve()->actor,
                        'Synchronize source target into Proxyma catalog',
                        expectedRevision: $expectedRevision,
                        idempotencyKey: 'source-catalog-sync:target:'.$sourceId.':'.Uuid::random()->value,
                    );

                    $this->catalog->upsertTarget(new UpsertTargetCommand(
                        targetId: $targetId,
                        tenantKey: TenantKey::system(),
                        targetKey: 'source:'.$sourceId,
                        origin: $origin,
                        destinationPolicyKey: 'default',
                        actor: $actor,
                        budgets: $missingBudgets,
                    ));
                });
            }
        }

        $needsLinkWrite = $link === null
            || $link->string('target_id') !== $targetId->value
            || $link->int('source_revision') !== $policyVersion;

        if ($needsLinkWrite) {
            $this->links->link($sourceId, $targetId, $policyVersion);
        }
    }

    private function retireLinkedTarget(string $sourceId, int $policyVersion): void
    {

        $link = $this->links->sourceLink($sourceId);

        if ($link === null || $link->nullableString('target_id') === null) {
            return;
        }

        $targetId = new Uuid($link->string('target_id'));
        $existingTarget = $this->links->retirementTarget($targetId);

        if ($existingTarget !== null && $existingTarget->nullableString('retired_at') === null) {
            if (DB::transactionLevel() > 0) {
                $this->transactionalCatalog->retire($targetId, $existingTarget);
            } else {
                $expectedRevision = $existingTarget->int('revision');
                $this->maintenance->run(ProxymaMaintenanceContext::CATALOG_TARGET_RETIRE, function () use ($targetId, $sourceId, $expectedRevision): void {
                    $actor = new CatalogMutationActor(
                        $this->tenants->resolve()->actor,
                        'Retire source target in Proxyma catalog',
                        expectedRevision: $expectedRevision,
                        idempotencyKey: 'source-catalog-sync:retire:'.$sourceId.':'.Uuid::random()->value,
                    );

                    $this->catalog->retireTarget(new RetireCatalogEntityCommand(
                        entityId: $targetId,
                        tenantKey: TenantKey::system(),
                        actor: $actor,
                    ));
                });
            }
        }

        if ($link->int('source_revision') !== $policyVersion) {
            $this->links->revise($sourceId, $policyVersion);
        }
    }

    /**
     * Строит только отсутствующие в `pxm_budgets` ограничения, чтобы не затирать операторские overrides.
     *
     * @param  list<LedgerRow>  $activeRoutes
     * @return list<BudgetConstraint>
     */
    private function missingBudgetsForTarget(LedgerRow $source, CanonicalOrigin $origin, array $activeRoutes): array
    {
        $policy = json_decode($source->string('endpoint_policy'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($policy)) {
            return [];
        }

        $desired = [];
        $isLocalProvider = $source->string('capability') === SourceCapability::Provider->value
            && ProxymaBudgetGuard::isLocalHost($origin->host);
        $egressPolicy = $policy['egress_origin_budget'] ?? $policy['route_origin_budget']
            ?? ($isLocalProvider ? ($policy['origin_budget'] ?? null) : null)
            ?? ($source->string('capability') === SourceCapability::Provider->value ? config('outbound.egress_origin_budget') : null);
        $originBudget = self::constraintFromArray($origin->budgetScopeKey(), $policy['origin_budget'] ?? null);
        if ($originBudget !== null) {
            $desired[$originBudget->scopeKey] = $originBudget;
        }

        $probeConfig = config('outbound.probe_budget');
        $probeBudget = self::constraintFromArray($origin->probeScopeKey(), $probeConfig);
        if ($probeBudget !== null) {
            $desired[$probeBudget->scopeKey] = $probeBudget;
        }

        foreach ($activeRoutes as $route) {
            $routeId = new Uuid($route->string('id'));
            $routeBudget = self::constraintFromArray($origin->routeScopeKey($routeId), $policy['route_origin_budget'] ?? null);
            if ($routeBudget !== null) {
                $desired[$routeBudget->scopeKey] = $routeBudget;
            }

            $egressKey = $route->nullableString('egress_key') ?? '';
            if ($egressKey !== '') {
                $egress = new EgressIdentity($egressKey, $route->bool('conservative_pool'));
                $egressBudget = self::constraintFromArray(
                    $origin->egressScopeKey($egress),
                    $egressPolicy,
                );
                if ($egressBudget !== null) {
                    $scopeKey = $egressBudget->scopeKey;
                    $desired[$scopeKey] = isset($desired[$scopeKey])
                        ? $desired[$scopeKey]->intersect($egressBudget)
                        : $egressBudget;
                }
            }
        }

        if ($desired === []) {
            return [];
        }

        $existingScopes = $this->links->budgetScopes(array_keys($desired));

        $existingLookup = array_flip($existingScopes);
        $missing = [];
        foreach ($desired as $scopeKey => $constraint) {
            if (! isset($existingLookup[$scopeKey])) {
                $missing[] = $constraint;
            }
        }

        return $missing;
    }

    private static function constraintFromArray(string $scopeKey, mixed $raw): ?BudgetConstraint
    {
        if (! is_array($raw)) {
            return null;
        }
        $rpm = $raw['rate_per_minute'] ?? null;
        $burst = $raw['burst'] ?? null;
        $maxInflight = $raw['max_inflight'] ?? null;
        if (! is_int($rpm) || $rpm < 1 || ! is_int($burst) || $burst < 1 || ! is_int($maxInflight) || $maxInflight < 1) {
            return null;
        }

        return new BudgetConstraint(
            scopeKey: $scopeKey,
            emissionIntervalUs: (int) ceil(60_000_000 / $rpm),
            burst: $burst,
            maxInflight: $maxInflight,
            mandatory: true,
        );
    }
}
