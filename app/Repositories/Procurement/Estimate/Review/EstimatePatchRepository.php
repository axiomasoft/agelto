<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate\Review;

use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use Illuminate\Support\Facades\DB;

final class EstimatePatchRepository
{
    public function get(int $id, bool $lock = false): Estimate
    {
        $query = Estimate::query();
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    /** @return list<LedgerRow> */
    public function history(int $id): array
    {
        return LedgerRow::all('SELECT revision, actor_id, reason, created_at, base_hash, operations::text AS operations
            FROM prc_estimate_patches WHERE estimate_id = ? ORDER BY revision', [$id]);
    }

    public function append(int $id, int $revision, int $actorId, string $reason, string $hash, string $json): void
    {
        DB::insert('INSERT INTO prc_estimate_patches (estimate_id, revision, actor_id, reason, base_hash, operations)
            VALUES (?, ?, ?, ?, ?, ?::jsonb)', [$id, $revision, $actorId, $reason, $hash, $json]);
    }
}
