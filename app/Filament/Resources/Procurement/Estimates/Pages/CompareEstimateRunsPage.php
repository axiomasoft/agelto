<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Estimate\EstimateComparisonRepository;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

/** @extends ViewRecord<Estimate> */
final class CompareEstimateRunsPage extends ViewRecord
{
    use WithPagination;

    protected static string $resource = EstimateResource::class;

    protected string $view = 'filament.resources.estimates.compare-runs';

    #[Locked]
    public string $leftRun;

    #[Locked]
    public string $rightRun;

    #[Locked]
    public string $selectionToken;

    #[Locked]
    public int $selectionRevision;

    public function getTitle(): string
    {
        return 'Сравнение разборов сметы';
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $estimate = $this->getRecord();
        $this->selectionToken = ProcessUuid::random()->value;
        $this->selectionRevision = app(AnalysisPromotionRepository::class)->selectionRevision($estimate->document_version_id);
        $left = request()->query('left_run_id', $estimate->documentVersion?->published_analysis_run_id);
        $right = request()->query('right_run_id');
        abort_unless(is_string($left) && Str::isUuid($left) && is_string($right) && Str::isUuid($right) && $left !== $right, 404);
        abort_unless(app(EstimateComparisonRepository::class)->bothPublished($estimate, $left, $right), 404);
        $this->leftRun = $left;
        $this->rightRun = $right;
    }

    protected function getHeaderActions(): array
    {
        return [SelectPrimaryAction::make($this->getRecord(), $this->selectionRevision, $this->selectionToken, $this->rightRun, 'Сделать правый вариант основным')];
    }

    /** @return array<string,mixed> */
    protected function getViewData(): array
    {
        $version = $this->getRecord()->document_version_id;
        $runs = app(AnalysisRunReadRepository::class)->forComparison($version, $this->leftRun, $this->rightRun);
        $rows = app(EstimateComparisonRepository::class)->positions($version, $this->leftRun, $this->rightRun);
        $rawTotalsPage = $this->getPage('totalsPage');
        $totalsPage = is_numeric($rawTotalsPage) ? max(1, (int) $rawTotalsPage) : 1;

        /** @var Paginator<int, object> $totalsPaginator */
        $totalsPaginator = app(EstimateComparisonRepository::class)->totals($version, $this->leftRun, $this->rightRun, $totalsPage);
        $totals = $totalsPaginator->getCollection()->groupBy('analysis_run_id');

        return [
            'left' => $runs->get($this->leftRun),
            'right' => $runs->get($this->rightRun),
            'rows' => $rows,
            'totals' => $totals,
            'totalsPaginator' => $totalsPaginator,
        ];
    }
}
