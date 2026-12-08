<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Proxyma\Domain\Catalog\Events\EndpointCredentialsRotated;
use Proxyma\Domain\Catalog\Events\EndpointRetired;
use Proxyma\Domain\Catalog\Events\EndpointUpserted;
use Proxyma\Domain\Catalog\Events\RouteEnabledChanged;
use Proxyma\Domain\Catalog\Events\RouteProfileUpserted;
use Proxyma\Domain\Catalog\Events\RouteUpserted;
use Proxyma\Infrastructure\Database\PackageSchema;

/**
 * Автоматически синхронизирует изменения каталога Proxyma с привязками браузерных профилей
 * рабочих станций (prc_desktop_profile_bindings):
 * - при добавлении маршрутов в профиль рабочей станции сразу создаются привязки браузерных профилей;
 * - при изменении/ротации/выводе узла или маршрута привязки переводятся в pending_sync / pending_drain.
 */
final readonly class SyncBrowserProfileOnCatalogMutation
{
    public function __construct(
        private DesktopWorkstationSyncService $workstationSync,
    ) {}

    public function handleEndpointUpserted(EndpointUpserted $event): void
    {
        if ($event->wasCreated) {
            return;
        }

        $this->markEndpointBindingsPending($event->endpoint->id->value, 'pending_sync');
    }

    public function handleEndpointCredentialsRotated(EndpointCredentialsRotated $event): void
    {
        $this->markEndpointBindingsPending($event->endpoint->id->value, 'pending_sync');
    }

    public function handleEndpointRetired(EndpointRetired $event): void
    {
        $this->markEndpointBindingsPending($event->endpoint->id->value, 'pending_drain');
    }

    public function handleRouteUpserted(RouteUpserted $event): void
    {
        $status = $event->route->enabled ? 'pending_sync' : 'pending_drain';
        $this->markRouteBindingsPending([$event->route->id->value], $status);
    }

    public function handleRouteEnabledChanged(RouteEnabledChanged $event): void
    {
        $status = $event->route->enabled ? 'pending_sync' : 'pending_drain';
        $this->markRouteBindingsPending([$event->route->id->value], $status);
    }

    public function handleRouteProfileUpserted(RouteProfileUpserted $event): void
    {
        if (! Schema::hasTable('prc_desktop_workstations')) {
            return;
        }

        $workstationIds = DB::table('prc_desktop_workstations')
            ->where('route_profile_key', $event->profile->profileKey)
            ->where('enabled', true)
            ->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->values()
            ->all();

        foreach ($workstationIds as $workstationId) {
            try {
                $this->workstationSync->reconcileBindingsForWorkstation($workstationId);
            } catch (\Throwable $e) {
                Log::channel('network')->warning('Failed to reconcile desktop workstation bindings on RouteProfileUpserted', [
                    'workstation_id' => $workstationId,
                    'profile_key' => $event->profile->profileKey,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function markEndpointBindingsPending(string $endpointId, string $status): void
    {
        /** @var list<string> $routeIds */
        $routeIds = array_values(DB::table(PackageSchema::table('routes'))
            ->where('endpoint_id', $endpointId)
            ->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->all());

        $this->markRouteBindingsPending($routeIds, $status);
    }

    /** @param list<string> $routeIds */
    private function markRouteBindingsPending(array $routeIds, string $status): void
    {
        if ($routeIds === [] || ! Schema::hasTable('prc_desktop_profile_bindings')) {
            return;
        }

        DB::table('prc_desktop_profile_bindings')
            ->whereIn('route_id', $routeIds)
            ->update([
                'apply_status' => $status,
                'updated_at' => now(),
            ]);
    }
}
