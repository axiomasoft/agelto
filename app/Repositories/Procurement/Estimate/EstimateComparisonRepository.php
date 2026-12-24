<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Models\Procurement\Estimate\Estimate;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

final readonly class EstimateComparisonRepository
{
    /** @return Paginator<int, object> */
    public function positions(int $version, string $leftRun, string $rightRun): Paginator
    {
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

        return DB::query()->fromRaw("({$sql}) AS comparison", [$version, $leftRun, $rightRun, $leftRun, $rightRun])
            ->orderBy('sort_key')->orderBy('occurrence')->simplePaginate(50);
    }

    /** @return Paginator<int, object> */
    public function totals(int $version, string $leftRun, string $rightRun, int $totalsPage): Paginator
    {
        return DB::table('prc_estimate_totals as t')->join('prc_estimates as e', 'e.id', '=', 't.estimate_id')
            ->where('e.document_version_id', $version)->whereIn('e.analysis_run_id', [$leftRun, $rightRun])
            ->orderBy('e.ordinal')->orderBy('t.position')->orderBy('e.analysis_run_id')->orderBy('t.id')
            ->simplePaginate(
                perPage: 20,
                columns: ['e.analysis_run_id', 'e.ordinal', 't.label', 't.amount', 'e.currency'],
                pageName: 'totalsPage',
                page: $totalsPage,
            );
    }

    public function bothPublished(Estimate $estimate, string $left, string $right): bool
    {
        return $estimate->candidateRuns()->whereIn('id', [$left, $right])->where('publication_status', PublicationStatus::Published->value)->count() === 2;
    }
}
