<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Models\Procurement\Proxyma\NetworkAuthority;
use App\Models\Procurement\Proxyma\ProfileLink;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Network\OutboundPolicy;
use App\Services\Procurement\Proxyma\Migration\HistoricalCatalog;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

/** Читает identity перенесённого профиля для consumer snapshot. Selection выполняет package. */
final readonly class ProfileResolver
{
    public function __construct(private OutboundPolicy $policy) {}

    public function profile(?ProcessUuid $id = null, bool $provider = false): ProfileBindings
    {
        if (DB::table((new NetworkAuthority)->getTable())->where('id', 'network')->value('authority') !== 'proxyma') {
            $historical = HistoricalCatalog::profile($id,
                $provider ? $this->policy->providerRouteProfile : $this->policy->defaultRouteProfile);
            if ($historical === null) {
                throw new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::ConfigurationHold));
            }
            $source = new ProcessUuid($historical->string('id'));

            return new ProfileBindings(HistoricalCatalog::bindings($source), $source);
        }
        $tables = PackageSchema::tables();
        $snapshot = $this->packageSnapshot($id, $provider ? $this->policy->providerRouteProfile : $this->policy->defaultRouteProfile);
        if ($snapshot === null) {
            throw new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::ConfigurationHold));
        }
        $bindings = [];
        /** @var object{id: string}&\stdClass $route */
        foreach (DB::table($tables['route_profile_members'].' as m')->join($tables['routes'].' as r', 'r.id', '=', 'm.route_id')
            ->where('m.profile_id', $snapshot->string('profile_id'))->where('m.tenant_key', TenantKey::SYSTEM)
            ->where('r.tenant_key', TenantKey::SYSTEM)->whereNull('r.retired_at')->orderBy('r.id')
            ->get(['r.id']) as $route) {
            $bindings[] = new HttpRouteBinding(new ProcessUuid($route->id));
        }

        return new ProfileBindings($bindings, new ProcessUuid($snapshot->string('id')));
    }

    public function outboundRoutes(ProfileBindings $policy): ProfileBindings
    {
        return $policy;
    }

    /** Историческая identity snapshot; current membership/policy применяет package executor. */
    public function snapshot(?ProcessUuid $id = null, ?string $key = null): ?LedgerRow
    {
        if (DB::table((new NetworkAuthority)->getTable())->where('id', 'network')->value('authority') !== 'proxyma') {
            return HistoricalCatalog::profile($id, $key ?? $this->policy->defaultRouteProfile);
        }

        return $this->packageSnapshot($id, $key ?? $this->policy->defaultRouteProfile);
    }

    private function packageSnapshot(?ProcessUuid $id, string $key): ?LedgerRow
    {
        $links = (new ProfileLink)->getTable();
        $tables = PackageSchema::tables();
        $condition = $id === null ? 'p.profile_key = ?' : 'COALESCE(l.source_profile_id, p.id) = ?::uuid';

        $row = LedgerRow::one("SELECT l.source_profile_id, COALESCE(l.source_profile_id, p.id) AS id, p.id AS profile_id,
                p.profile_key, COALESCE(l.source_version, p.revision) AS policy_version
            FROM {$tables['route_profiles']} p LEFT JOIN {$links} l ON p.id=l.profile_id AND p.tenant_key=l.tenant_key
            WHERE p.tenant_key=? AND p.retired_at IS NULL AND {$condition}
            ORDER BY l.source_version DESC LIMIT 1", [TenantKey::SYSTEM, $id === null ? $key : $id->value]);
        if ($row !== null && $row->nullableString('source_profile_id') === null
            && HistoricalCatalog::profile(new ProcessUuid($row->string('id')), '') !== null) {
            return null;
        }

        return $row;
    }
}
