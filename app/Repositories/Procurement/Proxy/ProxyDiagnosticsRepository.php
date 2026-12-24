<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Health\CircuitState;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class ProxyDiagnosticsRepository
{
    /** @return Collection<int, \stdClass> */
    public function systemBudgets(): Collection
    {
        return DB::table(PackageSchema::table('budgets'))->where('tenant_key', 'system')
            ->orderBy('scope_key')->limit(100)->get(['scope_key', 'emission_interval_us', 'burst', 'max_inflight', 'cooldown_until']);
    }

    public function activeProfileId(string $key): mixed
    {
        return DB::table(PackageSchema::table('route_profiles'))
            ->where('tenant_key', 'system')
            ->where('profile_key', $key)
            ->whereNull('retired_at')
            ->value('id');
    }

    public function enabledMembers(string $profileId): int
    {
        return DB::table(PackageSchema::table('route_profile_members').' as m')
            ->join(PackageSchema::table('routes').' as r', 'r.id', '=', 'm.route_id')
            ->where('m.tenant_key', 'system')
            ->where('m.profile_id', $profileId)
            ->whereNull('r.retired_at')
            ->where('r.enabled', true)
            ->count();
    }

    /** @return Collection<int, \stdClass> */
    public function unhealthyRoutes(): Collection
    {
        return DB::table(PackageSchema::table(HealthScope::Route->value))
            ->where('tenant_key', 'system')
            ->whereIn('state', [CircuitState::Open->value, CircuitState::HalfOpen->value])
            ->orderBy('route_id')
            ->limit(50)
            ->get(['route_id', 'state', 'reason_code', 'open_until']);
    }

    public function attemptLoad(): ?object
    {
        $attemptsTable = PackageSchema::table('attempts');

        $row = DB::selectOne("
            SELECT
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes') AS req_5m,
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes' AND (result_summary->>'status')::integer = 403) AS http_403_5m,
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '5 minutes' AND (result_summary->>'status')::integer = 429) AS http_429_5m,
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes') AS req_60m,
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes' AND (result_summary->>'status')::integer = 403) AS http_403_60m,
                COUNT(*) FILTER (WHERE completed_at >= clock_timestamp() - interval '60 minutes' AND (result_summary->>'status')::integer = 429) AS http_429_60m
            FROM {$attemptsTable}
            WHERE tenant_key = 'system'
              AND completed_at >= clock_timestamp() - interval '60 minutes'
        ");
        if ($row !== null && ! is_object($row)) {
            throw new \LogicException('Invalid proxy load projection.');
        }

        return $row;
    }
}
