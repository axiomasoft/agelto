<?php

declare(strict_types=1);

namespace Database\Seeders;

use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Infrastructure\Eloquent\ProfileBinding;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use BrowseHub\ProxymaBridge\Contracts\CatalogAuthRunner;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Policy\TenantKey;
use RuntimeException;

/** Explicit bootstrap after the Proxyma catalog. Never inherit live state or start profiles. */
final class BrowseHubCatalogSeeder extends Seeder
{
    public function run(): void
    {
        $path = '/run/secrets/browsehub.json';
        if (! is_readable($path) || ! is_file($path) || filesize($path) > 1048576) {
            throw new RuntimeException('Mount the private BrowseHub catalog at '.$path);
        }
        $this->import((string) file_get_contents($path));
    }

    public function import(string $json): void
    {
        $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['version'] ?? null) !== 1 || array_diff(array_keys($data), ['version', 'stations'])) {
            throw new RuntimeException('Invalid BrowseHub catalog format.');
        }
        Validator::make($data, [
            'stations' => 'required|array|list|min:1',
            'stations.*' => 'array:id,name,enabled,pool,token_hash,profiles',
            'stations.*.id' => 'required|uuid|distinct',
            'stations.*.name' => 'required|string|max:128|distinct',
            'stations.*.enabled' => 'required|boolean:strict',
            'stations.*.pool' => 'required|string|max:128',
            'stations.*.token_hash' => ['required', 'string', 'distinct:strict', 'regex:/^[0-9a-f]{64}$/D'],
            'stations.*.profiles' => 'required|array|list|min:1',
            'stations.*.profiles.*' => 'array:name,namespace,route,driver',
            'stations.*.profiles.*.name' => 'required|string|max:48',
            'stations.*.profiles.*.namespace' => 'required|in:'.BrowseHubProfilesSeeder::PROFILE_NAMESPACE,
            'stations.*.profiles.*.route' => 'required|string|max:191',
            'stations.*.profiles.*.driver' => 'required|in:chromium_cdp,yandex_mv3',
        ])->validate();

        /** @var list<array{id:string,name:string,pool:string,enabled:bool,token_hash:string,profiles:list<array{name:string,namespace:string,route:string,driver:string}>}> $stations */
        $stations = $data['stations'];
        DB::transaction(function () use ($stations): void {
            foreach ($stations as $station) {
                $ws = Workstation::query()->firstOrCreate(['id' => $station['id']], [
                    'name' => $station['name'], 'route_pool_key' => $station['pool'],
                    'token_hash' => $station['token_hash'], 'enabled' => $station['enabled'],
                ]);
                if ($ws->name !== $station['name'] || $ws->route_pool_key !== $station['pool']
                    || $ws->enabled !== $station['enabled'] || ! hash_equals($ws->token_hash, $station['token_hash'])) {
                    throw new RuntimeException('BrowseHub station conflicts with existing settings.');
                }
                $routes = $this->routes($station['pool']);
                $seen = [];
                foreach ($station['profiles'] as $profile) {
                    $name = $profile['name'];
                    $ref = $routes[$profile['route']] ?? null;
                    if ($ref === null || isset($seen[$name]) || in_array($ref, $seen, true)) {
                        throw new RuntimeException('Duplicate profile or missing, disabled or repeated proxy in the station pool.');
                    }
                    $seen[$name] = $ref;
                    $binding = ProfileBinding::query()->where('workstation_id', $ws->id)->where('profile_name', $name)->first();
                    if ($binding !== null) {
                        if ($binding->namespace !== $profile['namespace'] || $binding->route_ref !== $ref
                            || $binding->auto_managed || $binding->allowDirect() || ($binding->metadata['driver_kind'] ?? null) !== $profile['driver']) {
                            throw new RuntimeException('BrowseHub binding conflicts with existing settings.');
                        }

                        continue;
                    }
                    app(WorkstationSyncService::class)->bindProfile($ws->id, $name, $ref, $profile['namespace'], [
                        'driver_kind' => $profile['driver'], 'desired_running' => false,
                    ]);
                }
            }
        });
    }

    /** @return array<string,string> */
    private function routes(string $pool): array
    {
        return app(CatalogAuthRunner::class)->runWithCatalogReadAccess(static function () use ($pool): array {
            $catalog = app(CatalogQueries::class);
            $tenant = TenantKey::system();
            $profile = $catalog->findProfileByKey($tenant, $pool);
            if ($profile === null || $profile->draftOnly) {
                throw new RuntimeException('Missing or draft Proxyma pool.');
            }
            $result = [];
            foreach ($catalog->routesForProfile($tenant, $profile->id) as $route) {
                if ($profile->allowsRoute($route)) {
                    $result[$route->routeKey] = $route->id->value;
                }
            }

            return $result;
        });
    }
}
