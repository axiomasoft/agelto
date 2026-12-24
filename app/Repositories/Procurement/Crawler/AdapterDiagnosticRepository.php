<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Crawler;

use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Procurement;
use App\Models\User;
use App\Repositories\Procurement\Process\Support\LedgerRow;

final readonly class AdapterDiagnosticRepository
{
    public function platform(string $platformArg): Platform
    {
        return Platform::query()->where('code', $platformArg)->firstOrFail();
    }

    public function actor(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    public function crawler(int $id, int $platformId): Crawler
    {
        return Crawler::query()->whereKey($id)
            ->whereHas('registry', fn ($query) => $query->where('platform_id', $platformId))->firstOrFail();
    }

    public function procurement(int $id, int $platformId): Procurement
    {
        return Procurement::query()->whereKey($id)
            ->where('platform_id', $platformId)->firstOrFail();
    }

    public function latestDetailRequest(int $procurementId): LedgerRow
    {
        return LedgerRow::one(
            "SELECT w.id,w.transition_seq,w.input_payload::text AS input,w.input_schema_version,
                r.configuration_snapshot::text AS configuration,r.configuration_schema_version
             FROM prc_process_work w JOIN prc_process_runs r ON r.id=w.origin_run_id
             WHERE w.stage='".StageCode::Detail->value."' AND w.input_payload->>'procurement_id'=? ORDER BY w.created_at DESC,w.id DESC LIMIT 1",
            [(string) $procurementId],
        ) ?? throw new \InvalidArgumentException('No immutable acquisition detail request exists for this procurement.');
    }

    public function firstFreshProfile(int $platformId): ?Crawler
    {
        return Crawler::query()->where('listing_kind', AcquisitionKind::Fresh->value)
            ->where('is_active', true)->whereHas('registry', fn ($query) => $query->where('platform_id', $platformId))
            ->with('registry.platform')->orderBy('id')->first();
    }

    public function findPlatform(string $platformOption): ?Platform
    {
        return Platform::query()->where('code', $platformOption)->first();
    }
}
