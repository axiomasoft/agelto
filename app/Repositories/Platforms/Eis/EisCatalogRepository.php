<?php

declare(strict_types=1);

namespace App\Repositories\Platforms\Eis;

use App\Models\Platforms\Eis\EisDetails;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Platform;
use App\Models\Procurement\Platform\Registry;
use App\Services\Platforms\Eis\EisDefinition;
use Illuminate\Database\Eloquent\Collection;

final readonly class EisCatalogRepository
{
    public function registry44(): Registry
    {
        return Registry::query()
            ->where('code', 'fz44')
            ->whereHas('platform', static fn ($query) => $query->where('code', EisDefinition::CODE))
            ->firstOrFail();
    }

    /** @return Collection<int,Crawler> */
    public function activeCrawlers(): Collection
    {
        return Crawler::query()->where('is_active', true)
            ->whereHas('registry.platform', fn ($query) => $query->where('code', EisDefinition::CODE))
            ->with('registry.platform')->get();
    }

    public function registry(int $id): ?Registry
    {
        return Registry::query()->find($id);
    }

    public function details(int $id): ?EisDetails
    {
        return EisDetails::query()->find($id);
    }

    public function platform(string $code): ?Platform
    {
        return Platform::query()->where('code', $code)->first();
    }

    public function registryPlatform(Registry $registry): Platform
    {
        return $registry->platform()->firstOrFail();
    }
}
