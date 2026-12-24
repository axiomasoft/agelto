<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\RetryAt;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Health\CircuitState;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class OutboundAttemptRepository
{
    public function targetCooldown(OutboundRequestPlan $plan): ?RetryAt
    {
        $tables = PackageSchema::tables();
        $targetId = CallerEvidenceRepository::targetId($plan->targetId->value);
        if (! is_string($targetId)) {
            return null;
        }

        $deadlines = [];
        $targetDeadline = DB::table($tables[HealthScope::Target->value])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId)
            ->whereRaw("((state = '".CircuitState::Open->value."' AND open_until > clock_timestamp()) OR (state = '".CircuitState::HalfOpen->value."' AND probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN state = '".CircuitState::Open->value."' THEN open_until ELSE probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($targetDeadline)) {
            $deadlines[] = new \DateTimeImmutable($targetDeadline);
        }

        $routeTargetDeadline = DB::table($tables[HealthScope::RouteTarget->value])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('target_id', $targetId)
            ->whereRaw("((state = '".CircuitState::Open->value."' AND open_until > clock_timestamp()) OR (state = '".CircuitState::HalfOpen->value."' AND probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN state = '".CircuitState::Open->value."' THEN open_until ELSE probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($routeTargetDeadline)) {
            $deadlines[] = new \DateTimeImmutable($routeTargetDeadline);
        }

        $routeDeadline = DB::table($tables[HealthScope::Route->value].' as rh')
            ->join($tables[HealthScope::RouteTarget->value].' as rth', static function (JoinClause $join): void {
                $join->on('rth.route_id', '=', 'rh.route_id')->on('rth.tenant_key', '=', 'rh.tenant_key');
            })
            ->where('rh.tenant_key', TenantKey::SYSTEM)
            ->where('rth.target_id', $targetId)
            ->whereRaw("((rh.state = '".CircuitState::Open->value."' AND rh.open_until > clock_timestamp()) OR (rh.state = '".CircuitState::HalfOpen->value."' AND rh.probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN rh.state = '".CircuitState::Open->value."' THEN rh.open_until ELSE rh.probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($routeDeadline)) {
            $deadlines[] = new \DateTimeImmutable($routeDeadline);
        }

        $profileDeadline = DB::table($tables[HealthScope::Profile->value].' as ph')
            ->join($tables['operations'].' as o', static function (JoinClause $join): void {
                $join->on('o.profile_id', '=', 'ph.profile_id')->on('o.tenant_key', '=', 'ph.tenant_key');
            })
            ->where('o.tenant_key', TenantKey::SYSTEM)
            ->where('o.id', $plan->physicalRequestId->value)
            ->whereRaw("((ph.state = '".CircuitState::Open->value."' AND ph.open_until > clock_timestamp()) OR (ph.state = '".CircuitState::HalfOpen->value."' AND ph.probe_until > clock_timestamp()))")
            ->selectRaw("MIN(CASE WHEN ph.state = '".CircuitState::Open->value."' THEN ph.open_until ELSE ph.probe_until END) AS retry_at")
            ->value('retry_at');
        if (is_string($profileDeadline)) {
            $deadlines[] = new \DateTimeImmutable($profileDeadline);
        }

        if ($deadlines === []) {
            return null;
        }
        usort($deadlines, static fn (\DateTimeImmutable $a, \DateTimeImmutable $b): int => $a <=> $b);

        return new RetryAt($deadlines[0]);
    }

    public function cancelledBeforeSend(OutboundRequestPlan $plan): bool
    {
        $tables = PackageSchema::tables();
        $operation = DB::table($tables['operations'])->where('tenant_key', TenantKey::SYSTEM)
            ->where('id', $plan->physicalRequestId->value)->first(['id', 'authorized_attempts']);
        if ($operation === null || ! is_numeric($operation->authorized_attempts) || (int) $operation->authorized_attempts !== 0
            || DB::table($tables['attempts'])->where('tenant_key', TenantKey::SYSTEM)
                ->where('operation_id', $plan->physicalRequestId->value)->exists()) {
            return false;
        }

        $permits = DB::table($tables['permits'])->where('tenant_key', TenantKey::SYSTEM)
            ->where('operation_id', $plan->physicalRequestId->value)->get(['id', 'demand_id', 'state', 'authorized_at', 'claim_id']);
        if ($permits->isEmpty() || $permits->contains(static fn (object $permit): bool => $permit->state !== 'cancelled_before_send'
            || $permit->authorized_at !== null || $permit->claim_id !== null)) {
            return false;
        }

        $permitIds = $permits->pluck('id')->all();
        $demandIds = $permits->pluck('demand_id')->all();

        return DB::table($tables['demands'])->where('tenant_key', TenantKey::SYSTEM)->whereIn('id', $demandIds)
            ->where('state', 'cancelled')->count() === count($demandIds)
            && DB::table($tables['reservations'])->whereIn('permit_id', $permitIds)->exists()
            && ! DB::table($tables['reservations'])->whereIn('permit_id', $permitIds)->where('state', '!=', 'released')->exists()
            && ! DB::table($tables['quota_reservations'])->whereIn('permit_id', $permitIds)->where('state', '!=', 'released')->exists();
    }

    public function snapshot(ProcessUuid $physical): mixed
    {
        return DB::table(PackageSchema::tables()['attempts'])
            ->where('tenant_key', TenantKey::SYSTEM)
            ->where('physical_attempt_id', $physical->value)
            ->value('snapshot');
    }
}
