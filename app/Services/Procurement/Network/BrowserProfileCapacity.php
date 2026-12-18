<?php

declare(strict_types=1);

namespace App\Services\Procurement\Network;

use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use BrowseHub\Application\Sync\WorkstationSyncService;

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
        foreach ($tasks->appliedProfiles($platform) as $binding) {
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
