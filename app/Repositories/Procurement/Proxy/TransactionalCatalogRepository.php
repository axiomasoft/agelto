<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Предварительная запись на соединении вызывающей транзакции. DatabaseCatalogCommands
 * требует нулевую глубину транзакции и используется при обычной синхронизации.
 */
final readonly class TransactionalCatalogRepository
{
    public function initializeGlobalPolicy(): void
    {
        $tables = PackageSchema::tables();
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
    }

    /**
     * @param  list<LedgerRow>  $activeRoutes
     * @param  list<BudgetConstraint>  $missingBudgets
     */
    public function materializeTargetInTransaction(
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

        DB::table($tables[HealthScope::Target->value])->insertOrIgnore([
            'tenant_key' => TenantKey::SYSTEM,
            'target_id' => $targetId->value,
        ]);

        foreach ($activeRoutes as $route) {
            DB::table($tables[HealthScope::RouteTarget->value])->insertOrIgnore([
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

    public function retire(Uuid $targetId, LedgerRow $existingTarget): void
    {
        $tables = PackageSchema::tables();
        DB::table($tables['targets'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('id', $targetId->value)
            ->update([
                'retired_at' => DB::raw('clock_timestamp()'),
                'revision' => $existingTarget->int('revision') + 1,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
    }
}
