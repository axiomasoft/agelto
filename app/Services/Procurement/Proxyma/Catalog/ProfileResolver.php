<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Network\Control\HttpRouteBinding;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Repositories\Procurement\Proxy\RouteProfileReadRepository;
use App\Services\Procurement\Network\OutboundPolicy;

/** Читает identity профиля для consumer snapshot. Selection выполняет package. */
final readonly class ProfileResolver
{
    public function __construct(private OutboundPolicy $policy,
        private RouteProfileReadRepository $records = new RouteProfileReadRepository,
    ) {}

    public function profile(?ProcessUuid $id = null, bool $provider = false): ProfileBindings
    {
        $snapshot = $this->records->packageSnapshot($id, $provider ? $this->policy->providerRouteProfile : $this->policy->defaultRouteProfile);
        if ($snapshot === null) {
            throw new OutboundUnavailable(new TransportBlocked(NetworkBlockedReason::ConfigurationHold));
        }
        $bindings = [];
        /** @var object{id: string}&\stdClass $route */
        foreach ($this->records->members($snapshot->string('profile_id')) as $route) {
            $bindings[] = new HttpRouteBinding(new ProcessUuid($route->id));
        }

        return new ProfileBindings($bindings, new ProcessUuid($snapshot->string('id')));
    }

    public function profileByKey(string $profileKey): ProfileBindings
    {
        $snapshot = $this->records->packageSnapshot(null, $profileKey);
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
        return $this->records->packageSnapshot($id, $key ?? $this->policy->defaultRouteProfile);
    }
}
