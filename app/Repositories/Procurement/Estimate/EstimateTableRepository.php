<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
use App\Repositories\Procurement\Ai\Execution\WorkFailureSql;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final readonly class EstimateTableRepository
{
    /** @return Builder<Estimate> */
    public function publicEstimates(): Builder
    {
        return Estimate::query()->publicPlatform();
    }

    private const string FORMAT = "COALESCE(NULLIF(lower(ltrim(trim(v.extension), '.')), ''), NULLIF(lower(ltrim(trim(d.extension), '.')), ''))";

    /**
     * Enriches estimate rows with blocked/failed execution telemetry for either the estimate's own
     * run or the latest run of its document version (zero N+1 queries).
     *
     * @param  Builder<Estimate>  $query
     * @return Builder<Estimate>
     */
    public function withExecutionProblems(Builder $query): Builder
    {
        $work = DB::table('prc_document_versions as dv')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_estimates.analysis_run_id)'))
            ->join('prc_process_work as w', static function (JoinClause $join): void {
                $join->on(DB::raw('1'), '=', DB::raw('1'))
                    ->whereRaw(WorkFailureSql::WORK_RUN_LINK);
            });

        $issueSub = WorkFailureSql::joinEvidence($work)
            ->whereColumn('dv.id', 'prc_estimates.document_version_id')
            ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value])
            ->orderByRaw("CASE w.state WHEN '".WorkState::Blocked->value."' THEN 0 ELSE 1 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->selectRaw('
                w.id::text AS exec_failed_work_id,
                w.stage AS exec_failed_work_stage,
                w.state AS exec_failed_work_state,
                w.reason_code AS exec_failed_work_reason,
                w.last_error_code AS exec_failed_work_last_error,
                '.WorkFailureSql::ERROR_CODE_EXPR.' AS exec_llm_error_detail
            ');

        if ($query->getQuery()->columns === null) {
            $query->select('prc_estimates.*');
        }

        return $query
            ->leftJoinLateral($issueSub, 'exec_issue')
            ->addSelect([
                'exec_issue.exec_failed_work_id',
                'exec_issue.exec_failed_work_stage',
                'exec_issue.exec_failed_work_state',
                'exec_issue.exec_failed_work_reason',
                'exec_issue.exec_failed_work_last_error',
                'exec_issue.exec_llm_error_detail',
            ]);
    }

    /**
     * Filters estimates with validation problems or blocked/failed latest/current analysis execution.
     *
     * @param  Builder<Estimate>  $query
     * @return Builder<Estimate>
     */
    public function filterProblematic(Builder $query): Builder
    {
        return $query->where(static function (Builder $outer): void {
            $outer->whereIn('prc_estimates.validation_status', [
                EstimateValidationStatus::Invalid->value,
                EstimateValidationStatus::Suspicious->value,
                EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
            ])->orWhereExists(static function (QueryBuilder $sub): void {
                $sub->selectRaw('1')
                    ->from('prc_document_versions as dv')
                    ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_estimates.analysis_run_id)'))
                    ->join('prc_process_work as w', static function (JoinClause $join): void {
                        $join->on(DB::raw('1'), '=', DB::raw('1'))
                            ->whereRaw(WorkFailureSql::WORK_RUN_LINK);
                    })
                    ->whereColumn('dv.id', 'prc_estimates.document_version_id')
                    ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);
            });
        });
    }

    /**
     * Filters estimates whose latest/current analysis run failed with the specified blocked/hub reason.
     *
     * @param  Builder<Estimate>  $query
     * @return Builder<Estimate>
     */
    public function filterBlockedReason(Builder $query, string $reason): Builder
    {
        $normalized = trim($reason);
        if ($normalized === '') {
            return $query;
        }

        return $query->whereExists(static function (QueryBuilder $sub) use ($normalized): void {
            $sub->selectRaw('1')
                ->from('prc_document_versions as dv')
                ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_estimates.analysis_run_id)'))
                ->join('prc_process_work as w', static function (JoinClause $join): void {
                    $join->on(DB::raw('1'), '=', DB::raw('1'))
                        ->whereRaw(WorkFailureSql::WORK_RUN_LINK);
                })
                ->whereColumn('dv.id', 'prc_estimates.document_version_id')
                ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);

            AnalysisRunReadRepository::applyWorkReasonFilter($sub, $normalized);
        });
    }

    /** @param Builder<Estimate> $query
     * @return array<int|string,string>
     */
    public function formats(Builder $query): array
    {
        $extensionExpr = self::FORMAT;

        return $query
            ->toBase()
            ->join('prc_document_versions as v', 'v.id', '=', 'prc_estimates.document_version_id')
            ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
            ->selectRaw("{$extensionExpr} as format_key, upper({$extensionExpr}) as format_label")
            ->whereRaw("{$extensionExpr} IS NOT NULL")
            ->distinct()
            ->orderBy('format_key')
            ->pluck('format_label', 'format_key')
            ->map(static fn (mixed $label): string => is_string($label)
                ? $label
                : throw new \UnexpectedValueException('Ожидалось строковое название варианта.'))
            ->all();
    }

    /** @param Builder<Estimate> $query
     * @param  array<array-key,mixed>  $formats
     */
    public function filterFormats(Builder $query, array $formats): void
    {
        $extensionExpr = self::FORMAT;
        $query->whereExists(static function (QueryBuilder $sub) use ($extensionExpr, $formats): void {
            $sub->selectRaw('1')
                ->from('prc_document_versions as v')
                ->join('prc_documents as d', 'd.id', '=', 'v.document_id')
                ->whereColumn('v.id', 'prc_estimates.document_version_id')
                ->whereIn(DB::raw($extensionExpr), $formats);
        });
    }

    public function promoted(Estimate $owner, string $targetRunId): ?Estimate
    {
        return Estimate::query()
            ->where('document_version_id', $owner->document_version_id)
            ->where('analysis_run_id', $targetRunId)
            ->orderByRaw('CASE WHEN ordinal = ? THEN 0 ELSE 1 END', [$owner->ordinal])
            ->orderBy('ordinal')
            ->orderBy('id')
            ->first();
    }

    /** @param Builder<Estimate> $query
     * @return Collection<string,int>
     */
    public function validationCounts(Builder $query): Collection
    {
        return $query->primary()->nonDuplicate()
            ->selectRaw('validation_status, count(*) AS total')
            ->groupBy('validation_status')
            ->pluck('total', 'validation_status')
            ->mapWithKeys(static function (mixed $total, int|string $status): array {
                if (! is_string($status) || ! is_numeric($total)) {
                    throw new \UnexpectedValueException('Некорректный агрегат статусов проверки смет.');
                }

                return [$status => (int) $total];
            });
    }

    /** @param Builder<Estimate> $visible */
    public function requireVisible(Builder $visible, int $id): Estimate
    {
        return $visible->findOrFail($id);
    }

    /**
     * @param  Builder<Estimate>  $query
     * @return Builder<Estimate>
     */
    public function needsReview(Builder $query): Builder
    {
        return $query
            ->whereNull('prc_estimates.verified_at')
            ->where(static function (Builder $nested): void {
                $nested->whereIn('prc_estimates.validation_status', [
                    EstimateValidationStatus::Suspicious->value,
                    EstimateValidationStatus::Invalid->value,
                    EstimateValidationStatus::ArithmeticDiscrepancyFlagged->value,
                ])
                    ->orWhereRaw("(prc_estimates.validation_notes IS NOT NULL AND jsonb_typeof(prc_estimates.validation_notes) = 'object' AND (prc_estimates.validation_notes->>'needs_review')::boolean IS TRUE)")
                    ->orWhereRelation('items', 'quality', '!=', null);
            });
    }
}
