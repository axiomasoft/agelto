<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Process\Support\LedgerRow;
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
use Proxyma\Infrastructure\Database\PackageSchema;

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
    ) {}

    public function syncOwner(?int $platformId, ?string $providerKey): void
    {
        $this->ensureGlobalSystemPolicy();

        $sources = LedgerRow::all(
            'SELECT id, capability, canonical_origin, endpoint_policy::text AS endpoint_policy, policy_version, retired_at::text AS retired_at
             FROM prc_source_targets
             WHERE platform_id IS NOT DISTINCT FROM ?::bigint
               AND provider_key IS NOT DISTINCT FROM ?::text
             ORDER BY id',
            [$platformId, $providerKey],
        );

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
        $source = LedgerRow::one(
            'SELECT id, policy_version, retired_at::text AS retired_at FROM prc_source_targets WHERE id = ?',
            [$sourceTargetId->value],
        );
        if ($source === null || $source->nullableString('retired_at') === null) {
            return;
        }

        $this->retireLinkedTarget($source->string('id'), $source->int('policy_version'));
    }

    private function ensureGlobalSystemPolicy(): void
    {
        $tables = PackageSchema::tables();
        $exists = DB::table($tables['policy_heads'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('scope_key', 'global:'.TenantKey::SYSTEM)
            ->exists();

        if ($exists) {
            return;
        }

        if (DB::transactionLevel() > 0) {
            $headId = Uuid::random()->value;
            $revisionId = Uuid::random()->value;
            DB::table($tables['policy_heads'])->insertOrIgnore([
                'id' => $headId,
                'tenant_key' => TenantKey::SYSTEM,
                'scope_key' => 'global:'.TenantKey::SYSTEM,
                'revision' => 1,
            ]);
            $head = DB::table($tables['policy_heads'])
                ->where('tenant_key', TenantKey::SYSTEM)
                ->where('scope_key', 'global:'.TenantKey::SYSTEM)
                ->first(['id', 'current_revision_id']);
            if ($head !== null && $head->current_revision_id === null) {
                DB::table($tables['policy_revisions'])->insertOrIgnore([
                    'id' => $revisionId,
                    'tenant_key' => TenantKey::SYSTEM,
                    'head_id' => $head->id,
                    'revision' => 1,
                    'definition' => '{"schema_version":1,"operations":{}}',
                ]);
                DB::table($tables['policy_heads'])
                    ->where('id', $head->id)
                    ->whereNull('current_revision_id')
                    ->update([
                        'current_revision_id' => $revisionId,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
            }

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
            $stillMissing = ! DB::table($tables['policy_heads'])
                ->where('tenant_key', TenantKey::SYSTEM)
                ->where('scope_key', 'global:'.TenantKey::SYSTEM)
                ->exists();
            if ($stillMissing) {
                throw new \LogicException('Unable to materialize global:system Proxyma policy head.');
            }
        }
    }

    private function syncActiveSourceTarget(LedgerRow $source): void
    {
        $tables = PackageSchema::tables();
        $linkTable = (new TargetLink)->getTable();
        $sourceId = $source->string('id');
        $policyVersion = $source->int('policy_version');
        $origin = CanonicalOrigin::fromUrl($source->string('canonical_origin'));

        $link = LedgerRow::one(
            "SELECT target_id, source_revision FROM {$linkTable} WHERE source_target_id = ? AND tenant_key = ?",
            [$sourceId, TenantKey::SYSTEM],
        );

        $targetId = new Uuid($link !== null ? $link->string('target_id') : $sourceId);
        $existingTarget = LedgerRow::one(
            "SELECT id, canonical_origin, revision, retired_at FROM {$tables['targets']} WHERE tenant_key = ? AND id = ?",
            [TenantKey::SYSTEM, $targetId->value],
        );

        if ($existingTarget !== null && $existingTarget->nullableString('retired_at') !== null) {
            return;
        }

        $activeRoutes = LedgerRow::all(
            "SELECT id, egress_key, conservative_pool FROM {$tables['routes']} WHERE tenant_key = ? AND retired_at IS NULL ORDER BY id",
            [TenantKey::SYSTEM],
        );

        $missingBudgets = $this->missingBudgetsForTarget($source, $origin, $activeRoutes);
        $targetHealthMissing = ! DB::table($tables['target_health'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId->value)
            ->exists();

        $routeTargetHealthMissing = false;
        if ($activeRoutes !== []) {
            $activeRouteIds = array_map(static fn (LedgerRow $r): string => $r->string('id'), $activeRoutes);
            $presentPairs = DB::table($tables['route_target_health'])
                ->where('tenant_key', TenantKey::SYSTEM)
                ->where('target_id', $targetId->value)
                ->whereIn('route_id', $activeRouteIds)
                ->count();
            $routeTargetHealthMissing = $presentPairs < count($activeRouteIds);
        }

        $needsUpsert = $existingTarget === null
            || $existingTarget->string('canonical_origin') !== $origin->value()
            || $targetHealthMissing
            || $routeTargetHealthMissing
            || $missingBudgets !== [];

        if ($needsUpsert) {
            if (DB::transactionLevel() > 0) {
                $this->materializeTargetInTransaction(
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
            DB::table($linkTable)->upsert(
                [[
                    'source_target_id' => $sourceId,
                    'tenant_key' => TenantKey::SYSTEM,
                    'target_id' => $targetId->value,
                    'source_revision' => $policyVersion,
                ]],
                ['source_target_id'],
                ['tenant_key', 'target_id', 'source_revision'],
            );
        }
    }

    /**
     * @param  list<LedgerRow>  $activeRoutes
     * @param  list<BudgetConstraint>  $missingBudgets
     */
    private function materializeTargetInTransaction(
        Uuid $targetId,
        string $sourceId,
        CanonicalOrigin $origin,
        ?LedgerRow $existingTarget,
        array $activeRoutes,
        array $missingBudgets,
    ): void {
        $tables = PackageSchema::tables();
        if ($existingTarget === null) {
            DB::table($tables['targets'])->insert([
                'id' => $targetId->value,
                'tenant_key' => TenantKey::SYSTEM,
                'target_key' => 'source:'.$sourceId,
                'canonical_origin' => $origin->value(),
                'destination_policy_key' => 'default',
                'revision' => 1,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
        } elseif ($existingTarget->string('canonical_origin') !== $origin->value()) {
            DB::table($tables['targets'])
                ->where('tenant_key', TenantKey::SYSTEM)
                ->where('id', $targetId->value)
                ->update([
                    'canonical_origin' => $origin->value(),
                    'revision' => $existingTarget->int('revision') + 1,
                    'updated_at' => DB::raw('clock_timestamp()'),
                ]);
        }

        DB::table($tables['target_health'])->insertOrIgnore([
            'tenant_key' => TenantKey::SYSTEM,
            'target_id' => $targetId->value,
        ]);

        foreach ($activeRoutes as $route) {
            DB::table($tables['route_target_health'])->insertOrIgnore([
                'tenant_key' => TenantKey::SYSTEM,
                'route_id' => $route->string('id'),
                'target_id' => $targetId->value,
            ]);
        }

        foreach ($missingBudgets as $budget) {
            DB::table($tables['budgets'])->insertOrIgnore([
                'tenant_key' => TenantKey::SYSTEM,
                'scope_key' => $budget->scopeKey,
                'emission_interval_us' => $budget->emissionIntervalUs,
                'burst' => $budget->burst,
                'max_inflight' => $budget->maxInflight,
                'mandatory' => $budget->mandatory,
                'hour_limit' => $budget->hourLimit,
                'day_limit' => $budget->dayLimit,
            ]);
        }
    }

    private function retireLinkedTarget(string $sourceId, int $policyVersion): void
    {
        $tables = PackageSchema::tables();
        $linkTable = (new TargetLink)->getTable();

        $link = LedgerRow::one(
            "SELECT target_id, source_revision FROM {$linkTable} WHERE source_target_id = ? AND tenant_key = ?",
            [$sourceId, TenantKey::SYSTEM],
        );

        if ($link === null || $link->nullableString('target_id') === null) {
            return;
        }

        $targetId = new Uuid($link->string('target_id'));
        $existingTarget = LedgerRow::one(
            "SELECT revision, retired_at FROM {$tables['targets']} WHERE tenant_key = ? AND id = ?",
            [TenantKey::SYSTEM, $targetId->value],
        );

        if ($existingTarget !== null && $existingTarget->nullableString('retired_at') === null) {
            if (DB::transactionLevel() > 0) {
                DB::table($tables['targets'])
                    ->where('tenant_key', TenantKey::SYSTEM)
                    ->where('id', $targetId->value)
                    ->update([
                        'retired_at' => DB::raw('clock_timestamp()'),
                        'revision' => $existingTarget->int('revision') + 1,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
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
            DB::table($linkTable)
                ->where('source_target_id', $sourceId)
                ->where('tenant_key', TenantKey::SYSTEM)
                ->update(['source_revision' => $policyVersion]);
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
        $egressPolicy = $policy['egress_origin_budget'] ?? $policy['route_origin_budget']
            ?? ($source->string('capability') === 'provider' ? config('outbound.egress_origin_budget') : null);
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

        $tables = PackageSchema::tables();
        $existingScopes = DB::table($tables['budgets'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->whereIn('scope_key', array_keys($desired))
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->all();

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
