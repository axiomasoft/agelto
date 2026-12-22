<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Contracts\Proxy\ProxyProvider;

/** Профиль может обслуживать несколько пулов. Считаем его один раз, до блокировки work. */
final readonly class BrowserProfileCapacity
{
    /** @param list<string> $poolKeys */
    public function __construct(public int $profiles, public array $poolKeys) {}

    public static function forRoute(
        BrowseHubTaskReadRepository $tasks,
        WorkstationSyncService $workstations,
        string $platform,
        string $route,
        bool $allowDirect,
    ): self {
        $profiles = 0;
        $keys = [];
        // Один снимок на расчёт ёмкости. При выдаче сам BrowseHub повторно проверяет
        // полномочия, состав пула, здоровье и поколение. Между расчётами ничего не хранится.
        $provider = app(ProxyProvider::class);
        $pools = [];
        foreach ($tasks->appliedProfiles($platform) as $binding) {
            $pool = $binding->nullableString('route_pool_key');
            $ref = $binding->nullableString('route_ref');
            if ($pool !== null && $pool !== '' && $ref !== null && ! $binding->bool('allows_direct')) {
                if (! isset($pools[$pool])) {
                    $pools[$pool] = [];
                    foreach ($provider->listActiveRoutesForPool($pool, includeDirect: false) as $member) {
                        $pools[$pool][$member->routeRef] = $member;
                    }
                }
                $member = $pools[$pool][$ref] ?? null;
                if ($member === null) {
                    continue;
                }
                $descriptor = $workstations->computeDesiredDescriptor($binding->int('binding_revision'), $ref, $member);
                if ($descriptor['mode'] !== 'proxy'
                    || $descriptor['generation'] !== $binding->nullableString('desired_generation')
                    || $descriptor['generation'] !== $binding->nullableString('applied_generation')) {
                    continue;
                }
                $memberships = $provider->listPoolKeysForRoute($ref);
                if (in_array($pool, $memberships, true) && in_array($route, $memberships, true)) {
                    $profiles++;
                    array_push($keys, $pool, ...$memberships);
                }

                continue;
            }

            // Прямые подключения и станции без пула остаются на полном пути пакета.
            $claim = $workstations->checkClaimEligibility(
                $binding->string('workstation_id'),
                $binding->string('profile_name'),
                $binding->nullableString('route_pool_key'),
            );
            if ($claim['eligible'] && in_array($route, $claim['pool_keys'], true)
                && in_array($claim['namespace'], [null, '', $platform], true)
                && ($allowDirect || ! $claim['direct_only'])) {
                $profiles++;
                array_push($keys, ...$claim['pool_keys']);
            }
        }

        return new self($profiles, array_values(array_unique($keys)));
    }
}
