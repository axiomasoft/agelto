<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Procurement\Ai\AnalysisStep;
use App\Models\Procurement\Ai\Analysis;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Чтение `prc_ai_analyses`, рядом с `AnalysisStoreRepository`.
 */
final readonly class AnalysisReadRepository
{
    private const string EFFECTIVE_RUN_WORK_LINK = "(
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

    private const string PROBLEMATIC_WORK_PREDICATE = "(
        w.state IN ('blocked', 'failed_item')
        OR (
            w.state = 'cancelled'
            AND dv.published_analysis_run_id IS NULL
            AND r.publication_status = 'unpublished'
            AND NOT EXISTS (
                SELECT 1
                FROM prc_process_work w_active
                WHERE (w_active.analysis_run_id = r.id OR EXISTS (SELECT 1 FROM prc_analysis_windows aw2 WHERE aw2.id = w_active.analysis_window_id AND aw2.run_id = r.id))
                  AND w_active.stage IN ('extraction', 'publication')
                  AND w_active.state IN ('ready', 'admitted', 'running', 'deferred', 'succeeded')
            )
        )
    )";

    public function find(int $id): ?Analysis
    {
        return Analysis::query()->find($id);
    }

    public function findByIdAndStep(int $id, AnalysisStep $step): ?Analysis
    {
        return Analysis::query()->where('step', $step)->find($id);
    }

    public function activeForVersion(int $documentVersionId, AnalysisStep $step): ?Analysis
    {
        return Analysis::query()
            ->active()
            ->where('document_version_id', $documentVersionId)
            ->where('step', $step)
            ->first();
    }

    public function parentOf(Analysis $analysis): ?Analysis
    {
        return $analysis->parent_analysis_id !== null
            ? Analysis::query()->find($analysis->parent_analysis_id)
            : null;
    }

    public function lastForRun(string $runId): ?Analysis
    {
        return Analysis::query()->where('analysis_run_id', $runId)->orderByDesc('id')->first();
    }

    /** @return Builder<Analysis> */
    public function publicAnalyses(): Builder
    {
        return Analysis::query()->publicPlatform();
    }

    /**
     * Enriches `prc_ai_analyses` rows with the active/latest blocked/failed execution state
     * and provider/AgentHub error detail in a single lateral join (zero N+1 queries).
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function withProblemTelemetry(Builder $query): Builder
    {
        $issueSub = DB::table('prc_document_versions as dv')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_ai_analyses.analysis_run_id)'))
            ->join('prc_process_work as w', static function (JoinClause $join): void {
                $join->on(DB::raw('1'), '=', DB::raw('1'))
                    ->whereRaw(self::EFFECTIVE_RUN_WORK_LINK);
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
            ->whereColumn('dv.id', 'prc_ai_analyses.document_version_id')
            ->whereNull('prc_ai_analyses.superseded_at')
            ->whereRaw(self::PROBLEMATIC_WORK_PREDICATE)
            ->orderByRaw("CASE w.state WHEN 'blocked' THEN 0 WHEN 'failed_item' THEN 1 ELSE 2 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->selectRaw("
                w.id::text AS failed_work_id,
                w.stage AS failed_work_stage,
                w.state AS failed_work_state,
                w.reason_code AS failed_work_reason,
                w.last_error_code AS failed_work_last_error,
                w.updated_at AS failed_work_updated_at,
                r.id::text AS effective_run_id,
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
                ) AS llm_error_detail,
                EXISTS (
                    SELECT 1
                    FROM prc_analysis_llm_requests m2
                    JOIN llm_provider_calls c2 ON c2.physical_call_id = m2.physical_call_id
                    JOIN llm_provider_requests q2 ON q2.logical_request_id = c2.logical_request_id
                    WHERE m2.analysis_run_id = r.id
                      AND (q2.state IN ('sending', 'unknown') OR c2.outcome = 'unknown')
                ) AS has_unresolved_provider
            ");

        if ($query->getQuery()->columns === null) {
            $query->select('prc_ai_analyses.*');
        }

        return $query
            ->leftJoinLateral($issueSub, 'exec_issue')
            ->addSelect([
                'exec_issue.failed_work_id',
                'exec_issue.failed_work_stage',
                'exec_issue.failed_work_state',
                'exec_issue.failed_work_reason',
                'exec_issue.failed_work_last_error',
                'exec_issue.failed_work_updated_at',
                'exec_issue.effective_run_id',
                'exec_issue.llm_error_detail',
                'exec_issue.has_unresolved_provider',
            ]);
    }

    /**
     * Filters active analyses whose current/effective run has a blocked, failed_item, or cancelled unparsed work.
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function filterProblematic(Builder $query): Builder
    {
        return $query
            ->whereNull('prc_ai_analyses.superseded_at')
            ->whereExists(static function (QueryBuilder $sub): void {
                $sub->selectRaw('1')
                    ->from('prc_document_versions as dv')
                    ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_ai_analyses.analysis_run_id)'))
                    ->join('prc_process_work as w', static function (JoinClause $join): void {
                        $join->on(DB::raw('1'), '=', DB::raw('1'))
                            ->whereRaw(self::EFFECTIVE_RUN_WORK_LINK);
                    })
                    ->whereColumn('dv.id', 'prc_ai_analyses.document_version_id')
                    ->whereRaw(self::PROBLEMATIC_WORK_PREDICATE);
            });
    }

    /**
     * Filters active problematic analyses by blocked reason or hub error detail (`ingest_invalid_input`, etc.).
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function filterBlockedReason(Builder $query, string $reason): Builder
    {
        $normalized = trim($reason);
        if ($normalized === '') {
            return $query;
        }

        return $query
            ->whereNull('prc_ai_analyses.superseded_at')
            ->whereExists(static function (QueryBuilder $sub) use ($normalized): void {
                $sub->selectRaw('1')
                    ->from('prc_document_versions as dv')
                    ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_ai_analyses.analysis_run_id)'))
                    ->join('prc_process_work as w', static function (JoinClause $join): void {
                        $join->on(DB::raw('1'), '=', DB::raw('1'))
                            ->whereRaw(self::EFFECTIVE_RUN_WORK_LINK);
                    })
                    ->whereColumn('dv.id', 'prc_ai_analyses.document_version_id')
                    ->whereIn('w.state', ['blocked', 'failed_item']);

                AnalysisRunReadRepository::applyWorkReasonFilter($sub, $normalized);
            });
    }

    /**
     * Фильтрует активные анализы (`prc_ai_analyses`), требующие проверки оператором
     * из-за низкой/пограничной уверенности, расхождений второго мнения или ошибок сметы.
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function filterNeedsReview(Builder $query): Builder
    {
        return $query
            ->whereNull('prc_ai_analyses.superseded_at')
            ->where('prc_ai_analyses.review_status', 'unreviewed')
            ->whereRaw("(
                (prc_ai_analyses.result->>'needs_review')::boolean IS TRUE
                OR (
                    prc_ai_analyses.step = 'screening'
                    AND (prc_ai_analyses.result->'decision'->>'disposition') = 'review'
                )
                OR EXISTS (
                    SELECT 1
                    FROM prc_analysis_runs r
                    WHERE r.id = prc_ai_analyses.analysis_run_id
                      AND prc_ai_analyses.step = 'screening'
                      AND r.screening_disposition = 'review'
                )
                OR EXISTS (
                    SELECT 1
                    FROM prc_estimates e
                    WHERE (
                        e.analysis_run_id = prc_ai_analyses.analysis_run_id
                        OR e.analysis_id = prc_ai_analyses.id
                    )
                      AND e.verified_at IS NULL
                      AND (
                          e.validation_status IN ('suspicious', 'invalid', 'arithmetic_discrepancy_flagged')
                          OR (
                              e.validation_notes IS NOT NULL
                              AND jsonb_typeof(e.validation_notes) = 'object'
                              AND (e.validation_notes->>'needs_review')::boolean IS TRUE
                          )
                      )
                )
            )");
    }
}
