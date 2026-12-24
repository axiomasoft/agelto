<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class SourceTargetRepository
{
    /** @return list<LedgerRow> */
    public function ownedSources(?int $platformId, ?string $providerKey): array
    {
        return LedgerRow::all(
            'SELECT id, capability, canonical_origin, endpoint_policy::text AS endpoint_policy, policy_version, retired_at::text AS retired_at
             FROM prc_source_targets
             WHERE platform_id IS NOT DISTINCT FROM ?::bigint
               AND provider_key IS NOT DISTINCT FROM ?::text
             ORDER BY id',
            [$platformId, $providerKey],
        );
    }

    public function source(ProcessUuid $sourceTargetId): ?LedgerRow
    {
        return LedgerRow::one(
            'SELECT id, policy_version, retired_at::text AS retired_at FROM prc_source_targets WHERE id = ?',
            [$sourceTargetId->value],
        );
    }

    public function hasGlobalPolicy(): bool
    {
        return DB::table(PackageSchema::table('policy_heads'))
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('scope_key', 'global:'.TenantKey::SYSTEM)
            ->exists();
    }

    public function sourceLink(string $sourceId): ?LedgerRow
    {
        $linkTable = (new TargetLink)->getTable();

        return LedgerRow::one(
            "SELECT target_id, source_revision FROM {$linkTable} WHERE source_target_id = ? AND tenant_key = ?",
            [$sourceId, TenantKey::SYSTEM],
        );
    }

    public function activeTarget(Uuid $targetId): ?LedgerRow
    {
        $tables = PackageSchema::tables();

        return LedgerRow::one(
            "SELECT id, canonical_origin, revision, retired_at FROM {$tables['targets']} WHERE tenant_key = ? AND id = ?",
            [TenantKey::SYSTEM, $targetId->value],
        );
    }

    /** @return list<LedgerRow> */
    public function routes(): array
    {
        $tables = PackageSchema::tables();

        return LedgerRow::all(
            "SELECT id, egress_key, conservative_pool FROM {$tables['routes']} WHERE tenant_key = ? AND retired_at IS NULL ORDER BY id",
            [TenantKey::SYSTEM],
        );
    }

    public function missingHealth(Uuid $targetId): bool
    {
        return ! DB::table(PackageSchema::table(HealthScope::Target->value))
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId->value)
            ->exists();
    }

    /** @param list<string> $activeRouteIds */
    public function healthPairCount(Uuid $targetId, array $activeRouteIds): int
    {
        return DB::table(PackageSchema::table(HealthScope::RouteTarget->value))
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId->value)
            ->whereIn('route_id', $activeRouteIds)
            ->count();
    }

    public function retirementTarget(Uuid $targetId): ?LedgerRow
    {
        $tables = PackageSchema::tables();

        return LedgerRow::one(
            "SELECT revision, retired_at FROM {$tables['targets']} WHERE tenant_key = ? AND id = ?",
            [TenantKey::SYSTEM, $targetId->value],
        );
    }

    public function link(string $sourceId, Uuid $targetId, int $policyVersion): void
    {
        DB::table((new TargetLink)->getTable())->upsert(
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

    public function revise(string $sourceId, int $policyVersion): void
    {
        DB::table((new TargetLink)->getTable())
            ->where('source_target_id', $sourceId)
            ->where('tenant_key', TenantKey::SYSTEM)
            ->update(['source_revision' => $policyVersion]);
    }

    /** @param list<string> $keys
     * @return array<int,string>
     */
    public function budgetScopes(array $keys): array
    {
        return DB::table(PackageSchema::table('budgets'))
            ->where('tenant_key', TenantKey::SYSTEM)
            ->whereIn('scope_key', $keys)
            ->pluck('scope_key')
            ->filter(static fn (mixed $v): bool => is_string($v))
            ->values()
            ->all();
    }
}
