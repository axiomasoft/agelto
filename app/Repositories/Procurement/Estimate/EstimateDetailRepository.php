<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Database\Eloquent\Collection;

final readonly class EstimateDetailRepository
{
    /** @return Collection<int,Estimate> */
    public function byOrdinal(Analysis $analysis): Collection
    {
        return $analysis->estimates()->orderBy('ordinal')->get();
    }

    public function loadForWorkbook(Estimate $estimate): void
    {
        $estimate->loadMissing(['sections', 'items.resources', 'items.workType', 'totals']);
    }

    public function loadForContract(Estimate $estimate): void
    {
        $estimate->loadMissing(['sections', 'items.resources', 'totals']);
        if ($estimate->exists) {
            $estimate->loadMissing(['items.workType']);
        }
    }
}
