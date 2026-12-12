<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Platform;

use App\Enums\Procurement\StatusMappingApplicability;
use App\Models\Procurement\Platform\Registry;
use App\Models\Procurement\Platform\StatusMapping;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class StatusMappingReadRepository
{
    public function findExactRegistryMapping(int $registryId, string $sourceStage): ?StatusMapping
    {
        return StatusMapping::query()
            ->where('registry_id', $registryId)
            ->where('source_stage', $sourceStage)
            ->first();
    }

    public function findPlatformDefaultForRegistry(int $registryId, string $sourceStage): ?StatusMapping
    {
        $platformId = Registry::query()
            ->whereKey($registryId)
            ->soleValue('platform_id');

        return StatusMapping::query()
            ->where('platform_id', $platformId)
            ->where('source_stage', $sourceStage)
            ->first();
    }

    public function uniqueScope(QueryBuilder $query, mixed $scope, mixed $platformId, mixed $registryId): QueryBuilder
    {
        return match ($scope) {
            StatusMappingApplicability::Platform, StatusMappingApplicability::Platform->value => $query->where('platform_id', $platformId),
            StatusMappingApplicability::Registry, StatusMappingApplicability::Registry->value => $query->where('registry_id', $registryId),
            default => $query->whereRaw('false'),
        };
    }
}
