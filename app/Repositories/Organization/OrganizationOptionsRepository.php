<?php

declare(strict_types=1);

namespace App\Repositories\Organization;

use App\Models\Organization\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final readonly class OrganizationOptionsRepository
{
    /** @param Builder<Organization> $query
     * @return Collection<int,Organization> */
    public function search(Builder $query, string $term, string $pattern, int $limit): Collection
    {
        if (ctype_digit($term)) {
            $query->where('inn', 'like', $term.'%');
        } else {
            $query->where(static fn (Builder $names): Builder => $names
                ->where('full_name', 'ilike', $pattern)->orWhere('short_name', 'ilike', $pattern));
        }

        return $query->orderBy('full_name')->orderBy('id')->limit($limit)
            ->get(['id', 'full_name', 'short_name', 'inn', 'kpp']);
    }

    /** @param Builder<Organization> $query */
    public function byId(Builder $query, int $id): ?Organization
    {
        return $query->whereKey($id)
            ->first(['id', 'full_name', 'short_name', 'inn', 'kpp']);
    }

    /** @template T of Model
     * @param Builder<T> $query
     * @return array<int|string,mixed> */
    public function regions(Builder $query): array
    {
        return $query
            ->whereNotNull('region_code')->where('region_code', '<>', '')
            ->distinct()->orderBy('region_code')->pluck('region_code', 'region_code')->all();
    }
}
