<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Enums\Procurement\Network\CallerOwnerType;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Health\CircuitState;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class CallerEvidenceRepository
{
    /** @phpstan-impure Читает изменяемый SQL health после каждого физического send. */
    public static function needsProbe(ProfileBindings $routes, string $sourceTarget, ?string $profile = null): bool
    {
        $t = PackageSchema::tables();
        $target = self::targetId($sourceTarget);
        if ($target === null) {
            return false;
        }
        if ($routes->profileId !== null) {
            $profile ??= $routes->profileId->value;
            if (DB::table($t[HealthScope::Profile->value])->where('tenant_key', TenantKey::SYSTEM)
                ->where('profile_id', $profile)->where('state', '!=', CircuitState::Closed->value)->exists()) {
                return true;
            }
        }
        if (DB::table($t[HealthScope::Target->value])->where('tenant_key', TenantKey::SYSTEM)->where('target_id', $target)
            ->where(fn (Builder $query) => $query->where('state', '!=', CircuitState::Closed->value)->orWhere('availability', CircuitState::Unknown->value))->exists()) {
            return true;
        }
        foreach ($routes->bindings as $binding) {
            if (DB::table($t[HealthScope::Route->value])->where('tenant_key', TenantKey::SYSTEM)->where('route_id', $binding->id->value)->where('state', CircuitState::Closed->value)->exists()
                && DB::table($t[HealthScope::RouteTarget->value])->where('tenant_key', TenantKey::SYSTEM)->where('route_id', $binding->id->value)
                    ->where('target_id', $target)->where('state', CircuitState::Closed->value)->exists()) {
                return false;
            }
        }

        return true;
    }

    /** @return list<LedgerRow> */
    public static function probeCandidates(?string $after, int $limit): array
    {
        $t = PackageSchema::tables();
        $due = "((h.state='".CircuitState::Open->value."' AND h.open_until <= clock_timestamp()) OR (h.state='".CircuitState::HalfOpen->value."' AND h.probe_until <= clock_timestamp()))";

        return LedgerRow::all("SELECT s.*, s.endpoint_policy->>'probe_url' AS probe_url FROM prc_source_targets s
            JOIN prc_proxyma_target_links l ON l.source_target_id=s.id AND l.tenant_key=?
            WHERE s.retired_at IS NULL AND s.endpoint_policy->>'probe_url' IS NOT NULL AND (?::uuid IS NULL OR s.id > ?::uuid)
            AND (EXISTS (SELECT 1 FROM {$t[HealthScope::Target->value]} h WHERE h.target_id=l.target_id AND h.tenant_key=l.tenant_key AND {$due})
              OR EXISTS (SELECT 1 FROM {$t[HealthScope::RouteTarget->value]} h WHERE h.target_id=l.target_id AND h.tenant_key=l.tenant_key AND {$due})
              OR EXISTS (SELECT 1 FROM {$t[HealthScope::Route->value]} h JOIN {$t[HealthScope::RouteTarget->value]} p ON p.route_id=h.route_id AND p.tenant_key=h.tenant_key
                  WHERE p.target_id=l.target_id AND h.tenant_key=l.tenant_key AND {$due}))
            ORDER BY s.id LIMIT ?", [TenantKey::SYSTEM, $after, $after, max(1, min(64, $limit))]);
    }

    public static function completed(string $physical, string $ownerType, string $owner, int $generation): bool
    {
        $t = PackageSchema::tables();
        if (! DB::getSchemaBuilder()->hasTable($t['attempts'])) {
            return false;
        }

        return DB::table($t['attempts'].' as a')->join($t['operations'].' as o', 'o.id', '=', 'a.operation_id')
            ->where('a.tenant_key', TenantKey::SYSTEM)->where('o.tenant_key', TenantKey::SYSTEM)
            ->where('a.physical_attempt_id', $physical)->where('a.status', 'completed')->whereNotNull('a.receipt_id')
            ->where('o.owner_type', $ownerType)->where('o.owner_id', $owner)->where('o.owner_generation', $generation)->exists();
    }

    public static function operationSends(string $owner): int
    {
        $t = PackageSchema::tables();
        if (! DB::getSchemaBuilder()->hasTable($t['attempts'])) {
            return 0;
        }

        return DB::table($t['attempts'].' as a')->join($t['operations'].' as o', 'o.id', '=', 'a.operation_id')
            ->where('a.tenant_key', TenantKey::SYSTEM)->where('o.tenant_key', TenantKey::SYSTEM)
            ->where('o.owner_type', CallerOwnerType::OutboundOperation->value)->where('o.owner_id', $owner)->count();
    }

    public static function targetId(string $source): mixed
    {
        return DB::table((new TargetLink)->getTable())->where('tenant_key', TenantKey::SYSTEM)->where('source_target_id', $source)->value('target_id');
    }
}
