<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Execution as X;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class ProbeHealthRepository
{
    public function unclaimedDemand(TenantKey $tenant, X\OperationCorrelation $operation, X\Uuid $physicalAttempt): mixed
    {
        $tables = PackageSchema::tables();

        return DB::table($tables['demands'].' as demand')
            ->where('demand.tenant_key', $tenant->value)
            ->where('demand.operation_id', $operation->operationId->value)
            ->where('demand.physical_attempt_id', $physicalAttempt->value)
            ->whereIn('demand.state', ['active', 'admitted'])
            ->whereNotExists(function (Builder $query) use ($tables): void {
                $query->selectRaw('1')->from($tables['permits'].' as permit')
                    ->whereColumn('permit.demand_id', 'demand.id');
            })
            ->value('demand.id');
    }

    private function probeHealth(Builder $health, bool $target = false): string
    {
        $initialAvailability = $target ? "WHEN state = 'closed' AND availability = 'unknown' THEN 'unknown'" : '';
        $state = $health->whereRaw("NOT starts_with(COALESCE(reason_code, ''), 'credential_hold')")
            ->selectRaw("CASE
                WHEN (state = 'open' AND open_until <= clock_timestamp())
                    OR (state = 'half_open' AND probe_until <= clock_timestamp()) THEN 'due'
                {$initialAvailability}
                WHEN state IN ('closed', 'unknown') THEN state
                ELSE 'blocked' END AS probe_state")
            ->first()?->probe_state;

        return is_string($state) ? $state : 'blocked';
    }

    /** @return array{string,string} */
    public function targetAndProfile(Connection $db, X\Uuid $target, X\Uuid $profileId): array
    {
        $tables = PackageSchema::tables();
        $targetState = $this->probeHealth($db->table($tables['target_health'])
            ->where('tenant_key', TenantKey::SYSTEM)->where('target_id', $target->value), target: true);
        $profileState = $this->probeHealth($db->table($tables['profile_health'])
            ->where('tenant_key', TenantKey::SYSTEM)->where('profile_id', $profileId->value));

        return [$targetState, $profileState];
    }

    /** @return array{string,string} */
    public function routeAndTarget(Connection $db, X\Uuid $target, Route $route): array
    {
        $tables = PackageSchema::tables();
        $routeState = $this->probeHealth($db->table($tables['route_health'])->where('tenant_key', $route->tenantKey->value)
            ->where('route_id', $route->id->value)->whereNull('credential_endpoint_id'));
        $pairState = $this->probeHealth($db->table($tables['route_target_health'])->where('tenant_key', $route->tenantKey->value)
            ->where('route_id', $route->id->value)->where('target_id', $target->value));

        return [$routeState, $pairState];
    }

    public function prepareUnknownHealth(X\Uuid $targetId, Route $route): void
    {
        $tables = PackageSchema::tables();
        foreach (['target_health' => ['tenant_key' => TenantKey::SYSTEM, 'target_id' => $targetId->value],
            'route_health' => ['tenant_key' => $route->tenantKey->value, 'route_id' => $route->id->value],
            'route_target_health' => ['tenant_key' => $route->tenantKey->value, 'route_id' => $route->id->value, 'target_id' => $targetId->value]] as $name => $identity) {
            $patch = ['state' => 'open', 'open_until' => DB::raw("clock_timestamp() - interval '1 second'")];
            $health = DB::table($tables[$name])->where($identity);
            if ($name === 'target_health') {
                $patch['availability'] = 'unavailable';
                $health->where(fn (Builder $query) => $query->where('state', 'unknown')
                    ->orWhere(fn (Builder $query) => $query->where('state', 'closed')->where('availability', 'unknown')));
            } else {
                $health->where('state', 'unknown');
            }
            $health->update($patch);
        }
    }
}
