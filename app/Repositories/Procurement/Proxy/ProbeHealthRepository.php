<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Enums\Procurement\Proxy\ProbeState;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Execution as X;
use Proxyma\Domain\Health\CircuitState;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Health\TargetAvailability;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class ProbeHealthRepository
{
    private function probeHealth(Builder $health, bool $target = false): string
    {
        $initialAvailability = $target ? "WHEN state = '".CircuitState::Closed->value."' AND availability = '".TargetAvailability::Unknown->value."' THEN '".ProbeState::Unknown->value."'" : '';
        $probeStateBlocked = ProbeState::Blocked->value;
        $circuitStateUnknown = CircuitState::Unknown->value;
        $circuitStateClosed = CircuitState::Closed->value;
        $probeStateDue = ProbeState::Due->value;
        $circuitStateHalfOpen = CircuitState::HalfOpen->value;
        $circuitStateOpen = CircuitState::Open->value;
        $state = $health->whereRaw("NOT starts_with(COALESCE(reason_code, ''), 'credential_hold')")
            ->selectRaw("CASE
                WHEN (state = '{$circuitStateOpen}' AND open_until <= clock_timestamp())
                    OR (state = '{$circuitStateHalfOpen}' AND probe_until <= clock_timestamp()) THEN '{$probeStateDue}'
                {$initialAvailability}
                WHEN state IN ('{$circuitStateClosed}', '{$circuitStateUnknown}') THEN state
                ELSE '{$probeStateBlocked}' END AS probe_state")
            ->first()?->probe_state;

        return is_string($state) ? $state : ProbeState::Blocked->value;
    }

    /** @return array{string,string} */
    public function targetAndProfile(Connection $db, X\Uuid $target, X\Uuid $profileId): array
    {
        $tables = PackageSchema::tables();
        $targetState = $this->probeHealth($db->table($tables[HealthScope::Target->value])
            ->where('tenant_key', TenantKey::SYSTEM)->where('target_id', $target->value), target: true);
        $profileState = $this->probeHealth($db->table($tables[HealthScope::Profile->value])
            ->where('tenant_key', TenantKey::SYSTEM)->where('profile_id', $profileId->value));

        return [$targetState, $profileState];
    }

    /** @return array{string,string} */
    public function routeAndTarget(Connection $db, X\Uuid $target, Route $route): array
    {
        $tables = PackageSchema::tables();
        $routeState = $this->probeHealth($db->table($tables[HealthScope::Route->value])->where('tenant_key', $route->tenantKey->value)
            ->where('route_id', $route->id->value)->whereNull('credential_endpoint_id'));
        $pairState = $this->probeHealth($db->table($tables[HealthScope::RouteTarget->value])->where('tenant_key', $route->tenantKey->value)
            ->where('route_id', $route->id->value)->where('target_id', $target->value));

        return [$routeState, $pairState];
    }

    public function prepareUnknownHealth(X\Uuid $targetId, Route $route): void
    {
        $tables = PackageSchema::tables();
        foreach ([HealthScope::Target->value => ['tenant_key' => TenantKey::SYSTEM, 'target_id' => $targetId->value],
            HealthScope::Route->value => ['tenant_key' => $route->tenantKey->value, 'route_id' => $route->id->value],
            HealthScope::RouteTarget->value => ['tenant_key' => $route->tenantKey->value, 'route_id' => $route->id->value, 'target_id' => $targetId->value]] as $name => $identity) {
            $patch = ['state' => CircuitState::Open->value, 'open_until' => DB::raw("clock_timestamp() - interval '1 second'")];
            $health = DB::table($tables[$name])->where($identity);
            if ($name === HealthScope::Target->value) {
                $patch['availability'] = TargetAvailability::Unavailable->value;
                $health->where(fn (Builder $query) => $query->where('state', CircuitState::Unknown->value)
                    ->orWhere(fn (Builder $query) => $query->where('state', CircuitState::Closed->value)->where('availability', CircuitState::Unknown->value)));
            } else {
                $health->where('state', CircuitState::Unknown->value);
            }
            $health->update($patch);
        }
    }
}
