<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Procurements\ProcurementResource;
use App\Filament\Support\Widgets\WeeklyCountChart;
use App\Models\Procurement\Estimate\Estimate;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Schema;
use Filament\Widgets\ChartWidget\Concerns\HasFiltersForm;
use Illuminate\Database\Eloquent\Builder;

/** @extends WeeklyCountChart<Estimate> */
final class WeeklyEstimates extends WeeklyCountChart
{
    use HasFiltersForm;

    private const array DATE_BASES = [
        'procurement' => 'По дате публикации закупки',
        'parsing' => 'По дате парсинга сметы',
    ];

    protected ?string $heading = 'Сметы по неделям';

    protected ?string $description = 'Количество основных смет за неделю.';

    protected string $seriesLabel = 'Сметы';

    protected static ?int $sort = -3;

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Radio::make('date_basis')->label('Группировать сметы')->options(self::DATE_BASES)->default('procurement'),
        ]);
    }

    public function getFiltersTriggerAction(): Action
    {
        return Action::make('filter')
            ->label(self::DATE_BASES[$this->dateBasis()])
            ->icon('heroicon-m-chevron-down')->iconPosition('after')->button()->color('gray')
            ->livewireClickHandlerEnabled(false);
    }

    /** @return 'parsing'|'procurement' */
    private function dateBasis(): string
    {
        return ($this->filters['date_basis'] ?? null) === 'parsing' ? 'parsing' : 'procurement';
    }

    protected function dateColumn(): string
    {
        return $this->dateBasis() === 'parsing' ? 'prc_estimates.created_at' : 'procurement_dates.published_at';
    }

    /** @return Builder<Estimate> */
    protected function records(): Builder
    {
        $estimates = EstimateResource::ownerVisibilityQuery()->primary()->nonDuplicate();
        if ($this->dateBasis() === 'procurement') {
            $published = ProcurementResource::ownerVisibilityQuery()->select('id', 'published_at')->whereNotNull('published_at');
            $estimates->joinSub($published, 'procurement_dates', 'procurement_dates.id', '=', 'prc_estimates.procurement_id');
        }

        return $estimates;
    }
}
