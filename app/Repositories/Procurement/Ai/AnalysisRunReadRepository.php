<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** Current execution and financial facts are derived; this reader cannot advance a run. */
final readonly class AnalysisRunReadRepository
{
    private const string WORK_LINK = "(prc_analysis_runs.run_role='default' AND w.stage='screening' AND w.document_version_id=prc_analysis_runs.document_version_id
        AND w.input_revision=prc_analysis_runs.expected_analysis_generation
        AND w.input_payload->>'screening_recipe_hash'=encode(prc_analysis_runs.recipe_hash,'hex')
        AND w.input_payload->>'representation_hash'=encode(prc_analysis_runs.representation_hash,'hex'))
        OR w.analysis_run_id=prc_analysis_runs.id
        OR EXISTS (SELECT 1 FROM prc_analysis_windows a WHERE a.id=w.analysis_window_id AND a.run_id=prc_analysis_runs.id)";

    /** @return Builder<AnalysisRun> */
    public function query(): Builder
    {
        return $this->decorate(AnalysisRun::query());
    }

    public function failedWorkSubquery(): QueryBuilder
    {
        return DB::table('prc_process_work as w')->whereIn('w.state', ['failed_item', 'blocked'])
            ->whereRaw('('.self::WORK_LINK.')')->selectRaw('1')->limit(1);
    }

    /**
     * Attaches the latest blocked/failed execution work and provider/AgentHub error detail
     * to `AnalysisRun` queries in a single lateral join (used by `DocumentsTable`).
     *
     * @param  Builder<AnalysisRun>|Relation<AnalysisRun, covariant Model, covariant mixed>  $query
     * @return Builder<AnalysisRun>
     */
    public function withFailureTelemetry(Builder|Relation $query): Builder
    {
        $builder = $query instanceof Relation ? $query->getQuery() : $query;

        $failedSub = DB::table('prc_process_work as w')
            ->whereRaw('('.self::WORK_LINK.')')
            ->whereIn('w.state', ['failed_item', 'blocked'])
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
            ->orderByRaw("CASE w.state WHEN 'blocked' THEN 0 ELSE 1 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->selectRaw("
                w.id::text AS failed_work_id,
                w.stage AS failed_work_stage,
                w.state AS failed_work_state,
                w.reason_code AS failed_work_reason,
                w.last_error_code AS failed_work_last_error,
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
                ) AS llm_error_detail
            ");

        $needsReviewSql = "(
            (
                prc_analysis_runs.screening_disposition = 'review'
                AND NOT EXISTS (
                    SELECT 1
                    FROM prc_ai_analyses a_rev
                    WHERE a_rev.analysis_run_id = prc_analysis_runs.id
                      AND a_rev.step = 'screening'
                      AND a_rev.superseded_at IS NULL
                      AND a_rev.review_status <> 'unreviewed'
                )
            )
            OR EXISTS (
                SELECT 1
                FROM prc_ai_analyses a
                WHERE a.analysis_run_id = prc_analysis_runs.id
                  AND a.superseded_at IS NULL
                  AND a.review_status = 'unreviewed'
                  AND (a.result->>'needs_review')::boolean IS TRUE
            )
            OR EXISTS (
                SELECT 1
                FROM prc_estimates e
                WHERE e.analysis_run_id = prc_analysis_runs.id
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
        ) AS needs_operator_review";

        if ($builder->getQuery()->columns === null) {
            $builder->select('prc_analysis_runs.*');
        }

        return $builder
            ->leftJoinLateral($failedSub, 'failed_exec')
            ->addSelect([
                'failed_exec.failed_work_id',
                'failed_exec.failed_work_stage',
                'failed_exec.failed_work_state',
                'failed_exec.failed_work_reason',
                'failed_exec.failed_work_last_error',
                'failed_exec.llm_error_detail',
                DB::raw('(failed_exec.failed_work_id IS NOT NULL) AS has_failed_work'),
                DB::raw($needsReviewSql),
            ])
            ->withCasts([
                'has_failed_work' => 'boolean',
                'needs_operator_review' => 'boolean',
            ]);
    }

    /**
     * Фильтрует `prc_documents`, у текущей версии которых есть сомнительный скрининг,
     * флаг `needs_review` в результате анализа/сметы или замечания валидатора без подтверждения оператором.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function filterDocumentsNeedsReview(Builder $query): Builder
    {
        return $query->whereExists(static function (QueryBuilder $sub): void {
            $sub->selectRaw('1')
                ->from('prc_document_versions as dv')
                ->join('prc_analysis_runs as r', 'r.id', '=', 'dv.current_analysis_run_id')
                ->whereColumn('dv.id', 'prc_documents.current_version_id')
                ->whereRaw("(
                    (
                        r.screening_disposition = 'review'
                        AND NOT EXISTS (
                            SELECT 1
                            FROM prc_ai_analyses a_rev
                            WHERE a_rev.analysis_run_id = r.id
                              AND a_rev.step = 'screening'
                              AND a_rev.superseded_at IS NULL
                              AND a_rev.review_status <> 'unreviewed'
                        )
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM prc_ai_analyses a
                        WHERE a.analysis_run_id = r.id
                          AND a.superseded_at IS NULL
                          AND a.review_status = 'unreviewed'
                          AND (a.result->>'needs_review')::boolean IS TRUE
                    )
                    OR EXISTS (
                        SELECT 1
                        FROM prc_estimates e
                        WHERE e.analysis_run_id = r.id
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
        });
    }

    /**
     * Filters `prc_documents` to unprocessable/failed/blocked documents (including runs
     * that blocked on screening or AttachedDocumentDialogue before creating `prc_ai_analyses`).
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function filterDocumentsProblematic(Builder $query): Builder
    {
        return $query->where(function (Builder $outer): void {
            $outer->where('prc_documents.status', 'unprocessable')
                ->orWhere(static function (Builder $errQuery): void {
                    $errQuery->whereNotNull('prc_documents.last_error')
                        ->where('prc_documents.last_error', '<>', '');
                })
                ->orWhereExists(static function (QueryBuilder $sub): void {
                    $sub->selectRaw('1')
                        ->from('prc_document_versions as dv')
                        ->join('prc_analysis_runs', 'prc_analysis_runs.id', '=', 'dv.current_analysis_run_id')
                        ->join('prc_process_work as w', static function (JoinClause $join): void {
                            $join->on(DB::raw('1'), '=', DB::raw('1'))
                                ->whereRaw('('.self::WORK_LINK.')');
                        })
                        ->whereColumn('dv.id', 'prc_documents.current_version_id')
                        ->whereIn('w.state', ['blocked', 'failed_item']);
                });
        });
    }

    /**
     * Filters `prc_documents` whose current analysis run blocked/failed with a specific reason or hub error.
     *
     * @param  Builder<Document>  $query
     * @return Builder<Document>
     */
    public function filterDocumentsBlockedReason(Builder $query, string $reason): Builder
    {
        $normalized = trim($reason);
        if ($normalized === '') {
            return $query;
        }

        return $query->whereExists(function (QueryBuilder $sub) use ($normalized): void {
            $sub->selectRaw('1')
                ->from('prc_document_versions as dv')
                ->join('prc_analysis_runs', 'prc_analysis_runs.id', '=', 'dv.current_analysis_run_id')
                ->join('prc_process_work as w', static function (JoinClause $join): void {
                    $join->on(DB::raw('1'), '=', DB::raw('1'))
                        ->whereRaw('('.self::WORK_LINK.')');
                })
                ->whereColumn('dv.id', 'prc_documents.current_version_id')
                ->whereIn('w.state', ['blocked', 'failed_item']);

            self::applyWorkReasonFilter($sub, $normalized);
        });
    }

    /**
     * Shared blocked/hub reason predicate for a `prc_process_work` alias inside table filters.
     *
     * @param  Builder<covariant Model>|QueryBuilder  $query
     */
    public static function applyWorkReasonFilter(Builder|QueryBuilder $query, string $reason, string $alias = 'w'): void
    {
        $normalized = trim($reason);
        if ($normalized === '') {
            return;
        }

        if ($normalized === 'failed_item') {
            $query->where("{$alias}.state", 'failed_item');

            return;
        }

        if ($normalized === 'ingest_invalid_input') {
            $query->where(static function (Builder|QueryBuilder $nested) use ($alias): void {
                $nested->where("{$alias}.last_error_code", 'ingest_invalid_input')
                    ->orWhereExists(static function (QueryBuilder $attemptQuery) use ($alias): void {
                        $attemptQuery->selectRaw('1')
                            ->from('prc_process_attempts as pa')
                            ->whereColumn('pa.work_id', "{$alias}.id")
                            ->where('pa.error_code', 'ingest_invalid_input');
                    })
                    ->orWhereExists(static function (QueryBuilder $callQuery) use ($alias): void {
                        $callQuery->selectRaw('1')
                            ->from('prc_analysis_llm_requests as m')
                            ->join('llm_provider_calls as c', 'c.physical_call_id', '=', 'm.physical_call_id')
                            ->leftJoin('llm_async_operations as op', 'op.physical_call_id', '=', 'm.physical_call_id')
                            ->whereColumn('m.work_id', "{$alias}.id")
                            ->whereRaw("
                                c.failure_code = 'ingest_invalid_input'
                                OR op.last_error_code = 'ingest_invalid_input'
                                OR (
                                    op.terminal_receipt_body IS NOT NULL
                                    AND op.terminal_receipt_body IS JSON OBJECT
                                    AND COALESCE(
                                        NULLIF(op.terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
                                        NULLIF(op.terminal_receipt_body::jsonb->>'error_code', '')
                                    ) = 'ingest_invalid_input'
                                )
                            ");
                    });
            });

            return;
        }

        $query->where("{$alias}.reason_code", $normalized);
    }

    /**
     * @param  Builder<AnalysisRun>  $query
     * @return Builder<AnalysisRun>
     */
    public function decorate(Builder $query): Builder
    {
        $work = DB::table('prc_process_work as w')->whereRaw('('.self::WORK_LINK.')')
            ->selectRaw("min(w.created_at) AS started_at,max(w.updated_at) AS last_updated_at,
                count(*) FILTER (WHERE w.state IN ('ready','admitted','running','deferred','blocked')) AS active_count,
                count(*) FILTER (WHERE w.state IN ('ready','admitted','running','deferred')) AS in_flight_count,
                bool_or(w.state='failed_item') AS failed,bool_or(w.state='cancelled') AS cancelled,
                bool_or(w.state='superseded') AS superseded,bool_or(w.state='blocked') AS blocked,
                bool_or(w.state='deferred') AS deferred,bool_or(w.state='running') AS running,
                string_agg(DISTINCT w.reason_code,', ' ORDER BY w.reason_code) AS reasons");
        $billingModeExpr = "COALESCE(q.context_json->>'billing_mode', q.context_json->'options'->>'billing_mode', a.billing_mode)";
        $meteredFilter = "COALESCE({$billingModeExpr}, '') <> 'subscription_quota'";
        $usage = DB::table('prc_analysis_llm_requests as m')
            ->join('llm_provider_calls as c', 'c.physical_call_id', '=', 'm.physical_call_id')
            ->join('llm_provider_requests as q', 'q.logical_request_id', '=', 'c.logical_request_id')
            ->join('llm_budget_reservations as b', 'b.id', '=', 'c.reservation_id')
            ->join('llm_budget_periods as p', 'p.id', '=', 'b.period_id')
            ->leftJoin(
                'llm_accounts as a',
                'a.id',
                '=',
                DB::raw("CASE WHEN (q.context_json->>'catalog_account_id') ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$' THEN (q.context_json->>'catalog_account_id')::uuid END"),
            )
            ->whereColumn('m.analysis_run_id', 'prc_analysis_runs.id')
            ->selectRaw("count(*) AS calls,
                count(*) FILTER (WHERE c.cost_actual IS NULL OR c.usage_status='unknown') AS unknown_calls,
                (count(*) FILTER (WHERE {$meteredFilter}) = 0) AS all_calls_subscription,
                CASE WHEN count(*) FILTER (WHERE {$meteredFilter})=0
                        OR bool_or(c.cost_actual IS NULL) FILTER (WHERE {$meteredFilter})
                        OR count(DISTINCT p.currency) FILTER (WHERE {$meteredFilter})<>1 THEN NULL
                    ELSE round(sum(c.cost_actual) FILTER (WHERE {$meteredFilter})*1000000)::bigint END AS cost_micros,
                CASE WHEN count(DISTINCT p.currency) FILTER (WHERE {$meteredFilter})=1
                    THEN min(p.currency) FILTER (WHERE {$meteredFilter}) END AS cost_currency,
                CASE WHEN count(DISTINCT p.currency) FILTER (WHERE {$meteredFilter})>1 THEN NULL ELSE
                    ceil(coalesce(sum(b.upper_bound) FILTER (WHERE b.state='reserved' AND {$meteredFilter}),0)*1000000)::bigint END AS reserved_micros,
                CASE WHEN count(*) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown')=0 THEN NULL
                    ELSE sum((c.usage->>'uncached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown') END AS prompt_tokens,
                CASE WHEN count(*) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown')=0 THEN NULL
                    ELSE sum((c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown') END AS cached_tokens,
                CASE WHEN count(*) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown')=0 THEN NULL
                    ELSE sum((c.usage->>'output')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown') END AS completion_tokens,
                CASE WHEN count(*) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown')=0 THEN NULL
                    ELSE sum(coalesce((c.usage->>'thinking')::bigint,0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown') END AS thinking_tokens,
                CASE WHEN count(*) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown')=0 THEN NULL
                    ELSE sum((c.usage->>'uncached_input')::bigint+(c.usage->>'cached_input')::bigint+(c.usage->>'output')::bigint+coalesce((c.usage->>'thinking')::bigint,0))
                        FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown') END AS total_tokens");

        return $query->leftJoinLateral($work, 'execution')->leftJoinLateral($usage, 'usage')
            ->select('prc_analysis_runs.*', 'execution.started_at', 'execution.reasons', 'usage.calls', 'usage.unknown_calls',
                'usage.cost_micros', 'usage.cost_currency', 'usage.reserved_micros', 'usage.prompt_tokens', 'usage.cached_tokens', 'usage.completion_tokens', 'usage.thinking_tokens', 'usage.total_tokens')
            ->selectRaw("CASE WHEN coalesce(usage.calls, 0) > 0 THEN coalesce(usage.all_calls_subscription, false)
                ELSE (coalesce(recipe_json#>>'{llm,billing_mode}', recipe_json#>>'{llm,options,billing_mode}') = 'subscription_quota'
                    OR (recipe_json#>>'{llm,provider}' = 'agenthub' AND coalesce(recipe_json#>>'{llm,billing_mode}', recipe_json#>>'{llm,options,billing_mode}', 'subscription_quota') = 'subscription_quota'))
                END AS is_subscription")
            ->selectRaw("CASE WHEN prc_analysis_runs.publication_status='published' OR prc_analysis_runs.screening_disposition IN ('ignore','retain','review') THEN 'succeeded'
                WHEN NOT EXISTS (SELECT 1 FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
                    WHERE v.id=prc_analysis_runs.document_version_id AND (prc_analysis_runs.run_role='candidate' OR v.current_analysis_run_id=prc_analysis_runs.id) AND d.current_version_id=v.id AND d.head_generation=prc_analysis_runs.expected_document_head_generation) THEN 'superseded'
                WHEN execution.failed THEN 'failed_item' WHEN execution.cancelled THEN 'cancelled' WHEN execution.superseded THEN 'superseded'
                WHEN execution.blocked THEN 'blocked' WHEN execution.deferred THEN 'deferred' WHEN execution.running THEN 'running'
                WHEN execution.active_count=0 AND execution.started_at IS NOT NULL THEN 'succeeded' ELSE 'ready' END AS execution_state")
            ->selectRaw('EXISTS (SELECT 1 FROM prc_document_versions v WHERE v.id=prc_analysis_runs.document_version_id AND v.published_analysis_run_id=prc_analysis_runs.id) AS is_primary')
            ->selectRaw('CASE WHEN execution.active_count=0 THEN execution.last_updated_at END AS finished_at');
    }

    /**
     * @param  Builder<AnalysisRun>  $query
     * @return Builder<AnalysisRun>
     */
    public function estimateSummary(Builder $query): Builder
    {
        $summary = DB::table('prc_estimates as e')->whereColumn('e.analysis_run_id', 'prc_analysis_runs.id')
            ->leftJoinLateral(DB::table('prc_estimate_totals as t')->whereColumn('t.estimate_id', 'e.id')->whereNull('t.parent_id')
                ->selectRaw('CASE WHEN count(*)=1 THEN min(t.amount) END AS amount'), 'root')
            ->selectRaw("count(*) AS estimate_count, sum(rows_extracted) AS extracted,
                CASE WHEN count(rows_expected)=count(*) THEN sum(rows_expected) END AS expected,
                CASE WHEN count(coalesce(e.total_amount, root.amount))=count(*) AND count(DISTINCT currency)=1
                    THEN sum(coalesce(e.total_amount, root.amount))::text || ' ' || min(currency) END AS total,
                string_agg(DISTINCT validation_status, ', ') AS validation,
                string_agg(nullif(validation_notes::text,'[]'), ', ') AS notes,
                sum((SELECT count(*) FROM prc_estimate_sections s WHERE s.estimate_id=e.id)) AS sections,
                sum((SELECT count(*) FROM prc_estimate_items i WHERE i.estimate_id=e.id AND i.quality IS NOT NULL)) AS marked");

        return $this->decorate($query)->leftJoinLateral($summary, 'summary')
            ->addSelect('summary.*')->selectRaw("concat_ws(' / ',recipe_json#>>'{llm,provider}',recipe_json#>>'{llm,model}',
                coalesce(recipe_json#>>'{llm,thinking,effort}',recipe_json#>>'{llm,thinking,level}')) AS model_label");
    }

    /** @return Builder<AnalysisRun> */
    private function active(bool $includeBlocked = true): Builder
    {
        return $this->query()
            ->where($includeBlocked ? 'execution.active_count' : 'execution.in_flight_count', '>', 0)
            ->whereExists(static fn (QueryBuilder $query) => $query->selectRaw('1')->from('prc_document_versions as v')
                ->join('prc_documents as d', 'd.current_version_id', '=', 'v.id')->whereColumn('v.id', 'prc_analysis_runs.document_version_id')
                ->whereColumn('d.head_generation', 'prc_analysis_runs.expected_document_head_generation')
                ->whereRaw("(prc_analysis_runs.run_role='candidate' OR v.current_analysis_run_id=prc_analysis_runs.id)"));
    }

    public function activeDefault(int $versionId): ?AnalysisRun
    {
        return $this->active()->where('document_version_id', $versionId)->where('run_role', 'default')->first();
    }

    /** @return Builder<AnalysisRun> */
    public function activeCandidates(int $versionId): Builder
    {
        return $this->active(includeBlocked: false)->where('document_version_id', $versionId)->where('run_role', 'candidate');
    }

    public function findActive(int $versionId): ?AnalysisRun
    {
        return $this->activeDefault($versionId) ?? $this->activeCandidates($versionId)->first();
    }

    public function hasActiveForDocument(int $documentId): bool
    {
        return $this->active()->whereIn('document_version_id', DB::table('prc_document_versions')->select('id')->where('document_id', $documentId))->exists();
    }

    public function stuckScreeningRuns(int $minutes): int
    {
        return $this->query()
            ->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')->from('prc_process_work as w')
                ->whereColumn('w.document_version_id', 'prc_analysis_runs.document_version_id')
                ->whereColumn('w.input_revision', 'prc_analysis_runs.expected_analysis_generation')
                ->where('w.stage', 'screening')->whereIn('w.state', ['ready', 'admitted', 'running', 'deferred'])
                ->whereRaw("w.updated_at<clock_timestamp()-(? * interval '1 minute')", [$minutes]))->count();
    }

    /** @param list<int> $versionIds
     * @return Collection<int, AnalysisRun>
     */
    public function benchmarkRuns(array $versionIds): Collection
    {
        return $this->estimateSummary(
            AnalysisRun::query()->whereIn('prc_analysis_runs.document_version_id', $versionIds)
        )->orderByRaw('execution.started_at DESC NULLS LAST')->orderBy('prc_analysis_runs.id')->get();
    }

    /** @return Collection<string, AnalysisRun> */
    public function forComparison(int $version, string $leftRun, string $rightRun): Collection
    {
        return $this->estimateSummary(AnalysisRun::query())
            ->where('document_version_id', $version)->whereIn('id', [$leftRun, $rightRun])->get()->keyBy('id');
    }
}
