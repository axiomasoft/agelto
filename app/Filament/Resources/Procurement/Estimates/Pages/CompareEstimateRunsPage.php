<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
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
        abort_unless($estimate->candidateRuns()->whereIn('id', [$left, $right])->where('publication_status', 'published')->count() === 2, 404);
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
        $runs = app(AnalysisRunReadRepository::class)->estimateSummary(AnalysisRun::query())
            ->where('document_version_id', $version)->whereIn('id', [$this->leftRun, $this->rightRun])->get()->keyBy('id');
        // Rank repeated positions within their semantic key so duplicate rows do not multiply at the join.
        $sql = "WITH positions AS (
            SELECT e.analysis_run_id, i.id, i.row_index, concat_ws(' / ',p.title,s.title) AS section,
                i.code,i.name,i.unit,i.quantity,i.total_price_curr,i.quality,
                ARRAY[coalesce(e.estimate_number,e.source_sheet_name,e.ordinal::text),coalesce(p.title,''),coalesce(s.title,''),
                    coalesce(nullif(i.code,''),i.name),i.name] AS match_key
            FROM prc_estimates e JOIN prc_estimate_items i ON i.estimate_id=e.id
            LEFT JOIN prc_estimate_sections s ON s.id=i.section_id LEFT JOIN prc_estimate_sections p ON p.id=s.parent_id
            WHERE e.document_version_id=? AND e.analysis_run_id IN (?,?)
        ), ranked AS (
            SELECT *, row_number() OVER (PARTITION BY analysis_run_id,match_key ORDER BY row_index,id) AS occurrence FROM positions
        )
        SELECT coalesce(l.section,r.section) AS section,coalesce(l.code,r.code) AS code,coalesce(l.name,r.name) AS name,
            coalesce(l.match_key,r.match_key) AS sort_key,coalesce(l.occurrence,r.occurrence) AS occurrence,
            l.quantity AS left_quantity,l.unit AS left_unit,l.total_price_curr AS left_amount,l.quality AS left_quality,
            r.quantity AS right_quantity,r.unit AS right_unit,r.total_price_curr AS right_amount,r.quality AS right_quality
        FROM (SELECT * FROM ranked WHERE analysis_run_id=?) l FULL JOIN (SELECT * FROM ranked WHERE analysis_run_id=?) r USING(match_key,occurrence)";
        $rows = DB::query()->fromRaw("({$sql}) AS comparison", [$version, $this->leftRun, $this->rightRun, $this->leftRun, $this->rightRun])
            ->orderBy('sort_key')->orderBy('occurrence')->simplePaginate(50);
        $rawTotalsPage = $this->getPage('totalsPage');
        $totalsPage = is_numeric($rawTotalsPage) ? max(1, (int) $rawTotalsPage) : 1;

        /** @var Paginator<int, object> $totalsPaginator */
        $totalsPaginator = DB::table('prc_estimate_totals as t')->join('prc_estimates as e', 'e.id', '=', 't.estimate_id')
            ->where('e.document_version_id', $version)->whereIn('e.analysis_run_id', [$this->leftRun, $this->rightRun])
            ->orderBy('e.ordinal')->orderBy('t.position')->orderBy('e.analysis_run_id')->orderBy('t.id')
            ->simplePaginate(
                perPage: 20,
                columns: ['e.analysis_run_id', 'e.ordinal', 't.label', 't.amount', 'e.currency'],
                pageName: 'totalsPage',
                page: $totalsPage,
            );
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
