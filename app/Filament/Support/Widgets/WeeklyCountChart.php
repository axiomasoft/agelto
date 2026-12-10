<?php

declare(strict_types=1);

namespace App\Filament\Support\Widgets;

use AzGuard\Filament\Concerns\AuthorizesWidget;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** @template TModel of \Illuminate\Database\Eloquent\Model */
abstract class WeeklyCountChart extends ChartWidget
{
    use AuthorizesWidget;

    protected ?string $pollingInterval = null;

    /** @return literal-string */
    abstract protected function dateColumn(): string;

    protected string $seriesLabel;

    /** @return Builder<TModel> */
    abstract protected function records(): Builder;

    protected function getType(): string
    {
        return 'bar';
    }

    public function mount(): void
    {
        $this->filter = (string) now()->year;
        parent::mount();
    }

    protected function getFilters(): array
    {
        $current = now()->year;
        $first = $this->records()->min($this->dateColumn());
        $firstYear = is_string($first) ? CarbonImmutable::parse($first)->year : $current;
        $selectedYear = (int) $this->filter;
        $years = range($current, min($current - 1, $firstYear, $selectedYear > 0 ? $selectedYear : $current));

        return array_combine($years, $years);
    }

    protected function getData(): array
    {
        $year = (int) $this->filter;
        $start = CarbonImmutable::createMidnightDate($year >= 1 && $year <= 9999 ? $year : now()->year, 1, 1);
        $end = $start->addYear();
        $dateColumn = $this->dateColumn();
        /** @var Collection<string,int> $counts */
        $counts = $this->records()
            ->where($dateColumn, '>=', $start)->where($dateColumn, '<', $end)
            ->selectRaw("date_trunc('week', {$dateColumn})::date AS week, count(*) AS total")
            ->groupBy('week')->pluck('total', 'week');
        $labels = $data = [];
        for ($week = $start->startOfWeek(1); $week < $end; $week = $week->addWeek()) {
            $labels[] = $week->max($start)->format('d.m');
            $data[] = (int) ($counts[$week->toDateString()] ?? 0);
        }

        return ['labels' => $labels, 'datasets' => [['label' => $this->seriesLabel, 'data' => $data]]];
    }
}
