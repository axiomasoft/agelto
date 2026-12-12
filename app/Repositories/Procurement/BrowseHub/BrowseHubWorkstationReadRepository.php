<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\BrowseHub;

use App\Repositories\Procurement\Process\Support\TelemetryValue;
use BrowseHub\Database\SchemaTables;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final readonly class BrowseHubWorkstationReadRepository
{
    /** @return LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}> */
    public function workstations(int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = DB::table(SchemaTables::table('workstations'))
            ->selectRaw("id, name, route_pool_key AS route_profile_key, enabled, last_seen_at, (enabled AND last_seen_at IS NOT NULL AND last_seen_at >= clock_timestamp() - interval '5 minutes') AS is_online")
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $perPage, pageName: 'workstationsPage', page: $page);

        $mapped = $paginator->getCollection()->map(static function (mixed $row): array {
            /** @var object{id: mixed, name: mixed, route_profile_key: mixed, enabled: mixed, is_online: mixed, last_seen_at: mixed} $row */
            return [
                'id' => TelemetryValue::text($row->id),
                'name' => TelemetryValue::text($row->name),
                'route_profile_key' => is_string($row->route_profile_key) ? $row->route_profile_key : null,
                'enabled' => (bool) $row->enabled,
                'is_online' => (bool) $row->is_online,
                'last_seen_at' => $row->last_seen_at !== null ? TelemetryValue::text($row->last_seen_at) : null,
            ];
        });

        /** @var LengthAwarePaginator<int, array{id: string, name: string, route_profile_key: ?string, enabled: bool, is_online: bool, last_seen_at: ?string}> $typedPaginator */
        $typedPaginator = new LengthAwarePaginator(
            $mapped,
            $paginator->total(),
            $paginator->perPage(),
            $paginator->currentPage(),
            ['pageName' => 'workstationsPage'],
        );

        return $typedPaginator;
    }
}
