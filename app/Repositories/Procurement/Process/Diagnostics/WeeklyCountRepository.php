<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final readonly class WeeklyCountRepository
{
    /** @template T of Model
     * @param  Builder<T>  $query
     * @param  literal-string  $dateColumn
     * @return Collection<string,int>
     */
    public function weekly(Builder $query, string $dateColumn, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        /** @var Collection<string,int> $totals */
        $totals = $query
            ->where($dateColumn, '>=', $start)->where($dateColumn, '<', $end)
            ->selectRaw("date_trunc('week', {$dateColumn})::date AS week, count(*) AS total")
            ->groupBy('week')->pluck('total', 'week');

        return $totals;
    }
}
