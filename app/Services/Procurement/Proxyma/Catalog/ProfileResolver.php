<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Network\OutboundPolicy;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

/** Читает identity профиля для consumer snapshot. Selection выполняет package. */
final readonly class ProfileResolver
{
    public function __construct(private OutboundPolicy $policy) {}

    public function profile(?ProcessUuid $id = null, bool $provider = false): ProfileBindings
    {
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

    public function profileByKey(string $profileKey): ProfileBindings
    {
        $snapshot = $this->packageSnapshot(null, $profileKey);
        if ($snapshot === null) {
            throw new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::ConfigurationHold));
        }

        return $this->profile(new ProcessUuid($snapshot->string('id')));
    }

    public function outboundRoutes(ProfileBindings $policy): ProfileBindings
    {
        return $policy;
    }

    /** Identity snapshot профиля; current membership/policy применяет package executor. */
    public function snapshot(?ProcessUuid $id = null, ?string $key = null): ?LedgerRow
    {
        return $this->packageSnapshot($id, $key ?? $this->policy->defaultRouteProfile);
    }

    private function packageSnapshot(?ProcessUuid $id, string $key): ?LedgerRow
    {
        $tables = PackageSchema::tables();
        $condition = $id === null ? 'p.profile_key = ?' : 'p.id = ?::uuid';

        return LedgerRow::one("SELECT p.id AS id, p.id AS profile_id, p.profile_key, p.revision AS policy_version
            FROM {$tables['route_profiles']} p
            WHERE p.tenant_key=? AND p.retired_at IS NULL AND {$condition}
            LIMIT 1", [TenantKey::SYSTEM, $id === null ? $key : $id->value]);
    }
}
