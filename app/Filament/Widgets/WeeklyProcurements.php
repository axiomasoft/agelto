<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\Widgets\WeeklyCountChart;
use App\Models\Procurement\Procurement;
use Illuminate\Database\Eloquent\Builder;

/** @extends WeeklyCountChart<Procurement> */
final class WeeklyProcurements extends WeeklyCountChart
{
    protected ?string $heading = 'Закупки по неделям';

    protected ?string $description = 'Количество закупок по дате публикации.';

    protected string $seriesLabel = 'Опубликовано закупок';

    protected static ?int $sort = -2;

    protected function dateColumn(): string
    {
        return 'published_at';
    }

    /** @return Builder<Procurement> */
    protected function records(): Builder
    {
        return ProcurementResource::ownerVisibilityQuery()->whereNotNull('published_at');
    }
}
