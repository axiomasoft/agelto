<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Document;

use App\Repositories\Procurement\Process\Support\CallerTransaction;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;

/** Сигнал сверки состояния в той же транзакции, что и изменение. */
final class DesktopCentrifugoOutbox
{
    public static function enabled(): bool
    {
        return config('services.desktop_centrifugo.push_enabled') === true;
    }

    public static function channel(string $stationId): string
    {
        return 'desktop:#'.$stationId;
    }

    public static function configurationChanged(string $stationId): void
    {
        if (self::enabled()) {
            self::publish([$stationId]);
        }
    }

    public static function credentialsRevoked(string $stationId): void
    {
        if (self::enabled()) {
            self::write('disconnect', [['user' => $stationId]]);
        }
    }

    public static function workAvailable(string $pool): void
    {
        if (! self::enabled()) {
            return;
        }

        $tables = PackageSchema::tables();
        $stations = DB::table('prc_desktop_workstations as station')
            ->join('prc_desktop_profile_bindings as binding', 'binding.workstation_id', '=', 'station.id')
            ->where('station.enabled', true)
            ->where(function (Builder $query) use ($pool, $tables): void {
                $query->where('station.route_profile_key', $pool)
                    ->orWhereExists(static function (Builder $members) use ($pool, $tables): void {
                        $members->selectRaw('1')
                            ->from($tables['route_profile_members'].' as member')
                            ->join($tables['route_profiles'].' as pool', 'pool.id', '=', 'member.profile_id')
                            ->whereColumn('member.route_id', 'binding.route_id')
                            ->where('pool.tenant_key', TenantKey::SYSTEM)
                            ->where('member.tenant_key', TenantKey::SYSTEM)
                            ->where('pool.profile_key', $pool);
                    });
                if ($pool === 'direct') {
                    $query->orWhere(static function (Builder $direct): void {
                        $direct->whereNull('binding.route_id')->whereRaw("binding.metadata->'allow_direct' = 'true'::jsonb");
                    });
                }
            })
            ->distinct()
            ->pluck('station.id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->all();

        self::publish(array_values($stations));
    }

    /** @param list<string> $stations */
    private static function publish(array $stations): void
    {
        self::write('publish', array_map(static fn (string $id): array => [
            'channel' => self::channel($id),
            'data' => ['type' => 'sync_required'],
        ], $stations));
    }

    /** @param list<array<string, mixed>> $payloads */
    private static function write(string $method, array $payloads): void
    {
        if ($payloads === []) {
            return;
        }

        CallerTransaction::require('Desktop Centrifugo outbox');
        DB::table('prc_desktop_centrifugo_outbox')->insert(array_map(static fn (array $payload): array => [
            'method' => $method,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ], $payloads));
        DB::select("SELECT pg_notify('agelto_desktop_outbox', '0')");
    }
}
