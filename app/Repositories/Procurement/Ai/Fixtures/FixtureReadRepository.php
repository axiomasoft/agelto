<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Fixtures;

use App\Models\Procurement\Ai\Fixture;
use Illuminate\Database\Eloquent\Builder;

final readonly class FixtureReadRepository
{
    /** @param Builder<Fixture> $query
     * @return Builder<Fixture>
     */
    public function filterProfile(Builder $query, mixed $key, mixed $value): Builder
    {
        return $query->whereRaw('type_profile ->> ? = ?', [$key, $value]);
    }
}
