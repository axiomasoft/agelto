<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Estimate;

use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisRunReadRepository;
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

    private const string EXECUTION_WORK_LINK = "(
        w.analysis_run_id = r.id
        OR EXISTS (SELECT 1 FROM prc_analysis_windows aw WHERE aw.id = w.analysis_window_id AND aw.run_id = r.id)
        OR (
            r.run_role = 'default'
            AND w.stage = 'screening'
            AND w.document_version_id = r.document_version_id
            AND w.input_revision = r.expected_analysis_generation
            AND w.input_payload->>'screening_recipe_hash' = encode(r.recipe_hash, 'hex')
            AND w.input_payload->>'representation_hash' = encode(r.representation_hash, 'hex')
        )
    )";

    /**
     * Enriches estimate rows with blocked/failed execution telemetry for either the estimate's own
     * run or the latest run of its document version (zero N+1 queries).
     *
     * @param  Builder<Estimate>  $query
     * @return Builder<Estimate>
     */
    public function withExecutionProblems(Builder $query): Builder
    {
        $issueSub = DB::table('prc_document_versions as dv')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_estimates.analysis_run_id)'))
            ->join('prc_process_work as w', static function (JoinClause $join): void {
                $join->on(DB::raw('1'), '=', DB::raw('1'))
                    ->whereRaw(self::EXECUTION_WORK_LINK);
            })
            ->leftJoinLateral(
                DB::table('prc_analysis_llm_requests as m')
                    ->whereColumn('m.work_id', 'w.id')
                    ->orderByDesc('m.id')
                    ->limit(1)
                    ->select('m.physical_call_id'),
                'last_req',
            )
            ->leftJoin('llm_provider_calls as c', 'c.physical_call_id', '=', 'last_req.physical_call_id')
            ->leftJoin('llm_async_operations as op', 'op.physical_call_id', '=', 'last_req.physical_call_id')
            ->leftJoinLateral(
                DB::table('prc_process_attempts as att_fail')
                    ->whereColumn('att_fail.work_id', 'w.id')
                    ->whereNotNull('att_fail.error_code')
                    ->orderByDesc('att_fail.finished_at')
                    ->orderByDesc('att_fail.id')
                    ->limit(1)
                    ->select('att_fail.error_code'),
                'att',
            )
            ->whereColumn('dv.id', 'prc_estimates.document_version_id')
            ->whereIn('w.state', ['blocked', 'failed_item'])
            ->orderByRaw("CASE w.state WHEN 'blocked' THEN 0 ELSE 1 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->selectRaw("
                w.id::text AS exec_failed_work_id,
                w.stage AS exec_failed_work_stage,
                w.state AS exec_failed_work_state,
                w.reason_code AS exec_failed_work_reason,
                w.last_error_code AS exec_failed_work_last_error,
                COALESCE(
                    NULLIF(c.failure_code, ''),
                    CASE WHEN op.terminal_receipt_body IS NOT NULL AND op.terminal_receipt_body IS JSON OBJECT THEN
                        COALESCE(
                            NULLIF(op.terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
                            NULLIF(op.terminal_receipt_body::jsonb->>'error_code', '')
                        )
                    END,
                    NULLIF(op.last_error_code, ''),
                    NULLIF(att.error_code, '')
                ) AS exec_llm_error_detail
            ");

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
                            ->whereRaw(self::EXECUTION_WORK_LINK);
                    })
                    ->whereColumn('dv.id', 'prc_estimates.document_version_id')
                    ->whereIn('w.state', ['blocked', 'failed_item']);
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
                        ->whereRaw(self::EXECUTION_WORK_LINK);
                })
                ->whereColumn('dv.id', 'prc_estimates.document_version_id')
                ->whereIn('w.state', ['blocked', 'failed_item']);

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
