<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Proxy;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

final readonly class RouteProfileReadRepository
{
    /** @return Collection<int, Crawler> */
    public function activeCrawlers(?int $procurementId): Collection
    {
        return Crawler::query()
            ->join('prc_procurements', 'prc_procurements.registry_id', '=', 'prc_crawlers.registry_id')
            ->where('prc_procurements.id', $procurementId)
            ->where('prc_crawlers.is_active', true)->get(['prc_crawlers.*']);
    }

    public function packageSnapshot(?ProcessUuid $id, string $key): ?LedgerRow
    {
        $tables = PackageSchema::tables();
        $condition = $id === null ? 'p.profile_key = ?' : 'p.id = ?::uuid';

        return LedgerRow::one("SELECT p.id AS id, p.id AS profile_id, p.profile_key, p.revision AS policy_version
            FROM {$tables['route_profiles']} p
            WHERE p.tenant_key=? AND p.retired_at IS NULL AND {$condition}
            LIMIT 1", [TenantKey::SYSTEM, $id === null ? $key : $id->value]);
    }

    /** @return Collection<int, \stdClass> */
    public function members(string $profileId): Collection
    {
        $tables = PackageSchema::tables();

        return DB::table($tables['route_profile_members'].' as m')->join($tables['routes'].' as r', 'r.id', '=', 'm.route_id')
            ->where('m.profile_id', $profileId)->where('m.tenant_key', TenantKey::SYSTEM)
            ->where('r.tenant_key', TenantKey::SYSTEM)->whereNull('r.retired_at')->orderBy('r.id')
            ->get(['r.id']);
    }
}
