<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Authority;

use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final readonly class LaneSettingsRepository
{
    public static function lockSettings(): void
    {
        DB::selectOne("SELECT pg_advisory_xact_lock(hashtextextended('agelto.process_lanes_settings_sync', 0))");
    }

    public static function hasSettingsGroup(string $group): bool
    {
        return DB::table('prc_settings')->where('group', $group)->exists();
    }

    /** @param list<string> $keys
     * @return list<LedgerRow>
     */
    public function lockLanes(array $keys): array
    {
        $placeholders = LedgerRow::placeholders(count($keys));

        return LedgerRow::all(
            "SELECT id, lane_key, max_running, max_outstanding, low_watermark, refill_max
             FROM prc_process_lanes
             WHERE lane_key IN ({$placeholders})
             ORDER BY id FOR UPDATE",
            $keys,
        );
    }

    /** @param list<string> $laneIds
     * @return list<LedgerRow>
     */
    public function reservations(array $laneIds): array
    {
        $idPlaceholders = LedgerRow::placeholders(count($laneIds));

        return LedgerRow::all(
            "SELECT lane_id,
                    count(*) AS outstanding,
                    count(*) FILTER (WHERE state = 'running') AS running
             FROM prc_process_reservations
             WHERE lane_id IN ({$idPlaceholders})
             GROUP BY lane_id",
            $laneIds,
        );
    }

    public function updateLimits(string $id, int $maxRunning, int $maxOutstanding, int $lowWatermark): void
    {
        DB::update(
            'UPDATE prc_process_lanes
             SET max_running = ?,
                 max_outstanding = ?,
                 low_watermark = ?,
                 refill_max = ?,
                 policy_version = policy_version + 1
             WHERE id = ?',
            [$maxRunning, $maxOutstanding, $lowWatermark, $maxRunning, $id],
        );
    }

    /** @param list<string> $groups */
    public function lockSettingsGroups(array $groups): void
    {
        DB::table('prc_settings')->whereIn('group', $groups)->lockForUpdate()->get();
    }
}
