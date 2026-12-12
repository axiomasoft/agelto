<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Health;

use App\Models\Procurement\Estimate\Estimate;
use App\Models\Procurement\Estimate\Item;
use App\Models\Procurement\Platform\Platform;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

final readonly class EstimateSampleRepository
{
    /** @return Collection<int,Estimate> */
    public function recent(Platform $platform, CarbonInterface $from, CarbonInterface $to, int $minSample): Collection
    {
        return Estimate::query()
            ->where('platform_id', $platform->id)
            ->whereBetween('updated_at', [$from, $to])
            ->orderByDesc('updated_at')
            ->limit($minSample)
            ->get(['id', 'validation_status']);
    }

    /** @param Collection<int,Estimate> $estimates
     * @return Collection<int,Item> */
    public function items(Collection $estimates): Collection
    {
        return Item::query()
            ->whereIn('estimate_id', $estimates->modelKeys())
            ->get(['id', 'estimate_id', 'code', 'name', 'unit', 'quantity']);
    }
}
