<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Repositories\Procurement\Estimate\EstimateTableRepository;
use AzGuard\Filament\Concerns\AuthorizesWidget;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Collection;

final class EstimateValidationChart extends ChartWidget
{
    use AuthorizesWidget;

    protected ?string $heading = 'Результаты проверки смет';

    protected ?string $description = 'Основные варианты за всё время';

    protected ?string $pollingInterval = null;

    protected static ?int $sort = -1;

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getData(): array
    {
        /** @var Collection<string,int> $counts */
        $counts = app(EstimateTableRepository::class)->validationCounts(EstimateResource::ownerVisibilityQuery());
        $labels = $data = [];
        foreach (EstimateValidationStatus::cases() as $status) {
            $labels[] = $status->label();
            $data[] = (int) ($counts[$status->value] ?? 0);
        }

        return ['labels' => $labels, 'datasets' => [['label' => 'Сметы', 'data' => $data]]];
    }
}
