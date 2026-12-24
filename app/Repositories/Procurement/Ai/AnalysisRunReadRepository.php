<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Llm\AgentHubErrorCode;
use App\Enums\Llm\BillingMode;
use App\Enums\Llm\BudgetReservationState;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Document\Document;
use App\Repositories\Procurement\Ai\Execution\WorkFailureSql;
use App\Repositories\Procurement\Process\Support\WorkStateSql;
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
    private const string WORK_LINK = "(prc_analysis_runs.run_role='".AnalysisRunRole::Default->value."' AND w.stage='".StageCode::Screening->value."' AND w.document_version_id=prc_analysis_runs.document_version_id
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
        return DB::table('prc_process_work as w')->whereIn('w.state', [WorkState::FailedItem->value, WorkState::Blocked->value])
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

        $work = DB::table('prc_process_work as w')
            ->whereRaw('('.self::WORK_LINK.')')
            ->whereIn('w.state', [WorkState::FailedItem->value, WorkState::Blocked->value]);

        $failedSub = WorkFailureSql::joinEvidence($work)
            ->orderByRaw("CASE w.state WHEN '".WorkState::Blocked->value."' THEN 0 ELSE 1 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->selectRaw('
                w.id::text AS failed_work_id,
                w.stage AS failed_work_stage,
                w.state AS failed_work_state,
                w.reason_code AS failed_work_reason,
                w.last_error_code AS failed_work_last_error,
                '.WorkFailureSql::ERROR_CODE_EXPR.' AS llm_error_detail
            ');

        $needsReviewSql = "(
            (
                prc_analysis_runs.screening_disposition = '".ScreeningDisposition::Review->value."'
                AND NOT EXISTS (
                    SELECT 1
                    FROM prc_ai_analyses a_rev
                    WHERE a_rev.analysis_run_id = prc_analysis_runs.id
                      AND a_rev.step = '".AnalysisStep::Screening->value."'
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
                        r.screening_disposition = '".ScreeningDisposition::Review->value."'
                        AND NOT EXISTS (
                            SELECT 1
                            FROM prc_ai_analyses a_rev
                            WHERE a_rev.analysis_run_id = r.id
                              AND a_rev.step = '".AnalysisStep::Screening->value."'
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
            $outer->where('prc_documents.status', DocumentStatus::Unprocessable->value)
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
                        ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);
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
                ->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);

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

        if ($normalized === WorkState::FailedItem->value) {
            $query->where("{$alias}.state", WorkState::FailedItem->value);

            return;
        }

        if ($normalized === AgentHubErrorCode::IngestInvalidInput->value) {
            $invalidCalls = DB::table('llm_provider_calls')
                ->select('physical_call_id')
                ->where('failure_code', AgentHubErrorCode::IngestInvalidInput->value)
                ->unionAll(DB::table('llm_async_operations as op')
                    ->select('op.physical_call_id')
                    ->where('op.last_error_code', AgentHubErrorCode::IngestInvalidInput->value)
                    ->orWhereRaw(WorkFailureSql::RECEIPT_ERROR_EXPR." = '".AgentHubErrorCode::IngestInvalidInput->value."'"));

            $invalidWork = DB::table('prc_analysis_llm_requests')
                ->select('work_id')
                ->whereIn('physical_call_id', $invalidCalls);

            $query->where(static function (Builder|QueryBuilder $nested) use ($alias, $invalidWork): void {
                $nested->where("{$alias}.last_error_code", AgentHubErrorCode::IngestInvalidInput->value)
                    ->orWhereIn("{$alias}.id", DB::table('prc_process_attempts')
                        ->select('work_id')
                        ->where('error_code', AgentHubErrorCode::IngestInvalidInput->value))
                    ->orWhereIn("{$alias}.id", $invalidWork);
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
        $workRunning = WorkState::Running->value;
        $workDeferred = WorkState::Deferred->value;
        $workBlocked = WorkState::Blocked->value;
        $workSuperseded = WorkState::Superseded->value;
        $workCancelled = WorkState::Cancelled->value;
        $workFailedItem = WorkState::FailedItem->value;
        $workAdmitted = WorkState::Admitted->value;
        $workReady = WorkState::Ready->value;
        $workStateOutstanding = WorkStateSql::OUTSTANDING;
        $work = DB::table('prc_process_work as w')->whereRaw('('.self::WORK_LINK.')')
            ->selectRaw("min(w.created_at) AS started_at,max(w.updated_at) AS last_updated_at,
                count(*) FILTER (WHERE w.state IN ({$workStateOutstanding})) AS active_count,
                count(*) FILTER (WHERE w.state IN ('{$workReady}','{$workAdmitted}','{$workRunning}','{$workDeferred}')) AS in_flight_count,
                bool_or(w.state='{$workFailedItem}') AS failed,bool_or(w.state='{$workCancelled}') AS cancelled,
                bool_or(w.state='{$workSuperseded}') AS superseded,bool_or(w.state='{$workBlocked}') AS blocked,
                bool_or(w.state='{$workDeferred}') AS deferred,bool_or(w.state='{$workRunning}') AS running,
                string_agg(DISTINCT w.reason_code,', ' ORDER BY w.reason_code) AS reasons");
        $billingModeExpr = "COALESCE(q.context_json->>'billing_mode', q.context_json->'options'->>'billing_mode', a.billing_mode)";
        $meteredFilter = "COALESCE({$billingModeExpr}, '') <> '".BillingMode::SubscriptionQuota->value."'";
        $budgetReserved = BudgetReservationState::Reserved->value;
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
                    ceil(coalesce(sum(b.upper_bound) FILTER (WHERE b.state='{$budgetReserved}' AND {$meteredFilter}),0)*1000000)::bigint END AS reserved_micros,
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

        $recipeJson = 'd.recipe_json';
        $subscription = BillingMode::SubscriptionQuota->value;

        $workReady = WorkState::Ready->value;
        $workSucceeded = WorkState::Succeeded->value;
        $workRunning = WorkState::Running->value;
        $workDeferred = WorkState::Deferred->value;
        $workBlocked = WorkState::Blocked->value;
        $workSuperseded = WorkState::Superseded->value;
        $workCancelled = WorkState::Cancelled->value;
        $workFailedItem = WorkState::FailedItem->value;
        $roleCandidate = AnalysisRunRole::Candidate->value;
        $dispositionReview = ScreeningDisposition::Review->value;
        $dispositionRetain = ScreeningDisposition::Retain->value;
        $dispositionIgnore = ScreeningDisposition::Ignore->value;
        $publishedStatus = PublicationStatus::Published->value;

        return $query
            ->leftJoin('prc_analysis_recipes as d', 'd.recipe_hash', '=', 'prc_analysis_runs.recipe_hash')
            ->leftJoinLateral($work, 'execution')->leftJoinLateral($usage, 'usage')
            ->select('prc_analysis_runs.*', 'execution.started_at', 'execution.reasons', 'usage.calls', 'usage.unknown_calls',
                'usage.cost_micros', 'usage.cost_currency', 'usage.reserved_micros', 'usage.prompt_tokens', 'usage.cached_tokens', 'usage.completion_tokens', 'usage.thinking_tokens', 'usage.total_tokens')
            ->selectRaw("CASE WHEN coalesce(usage.calls, 0) > 0 THEN coalesce(usage.all_calls_subscription, false)
                ELSE (coalesce({$recipeJson}#>>'{llm,billing_mode}', {$recipeJson}#>>'{llm,options,billing_mode}') = '{$subscription}'
                    OR ({$recipeJson}#>>'{llm,provider}' = ? AND coalesce({$recipeJson}#>>'{llm,billing_mode}', {$recipeJson}#>>'{llm,options,billing_mode}', '{$subscription}') = '{$subscription}'))
                END AS is_subscription", [BuiltinProvider::AgentHub->value])
            ->selectRaw("CASE WHEN prc_analysis_runs.publication_status='{$publishedStatus}' OR prc_analysis_runs.screening_disposition IN ('{$dispositionIgnore}','{$dispositionRetain}','{$dispositionReview}') THEN '{$workSucceeded}'
                WHEN NOT EXISTS (SELECT 1 FROM prc_document_versions v JOIN prc_documents d ON d.id=v.document_id
                    WHERE v.id=prc_analysis_runs.document_version_id AND (prc_analysis_runs.run_role='{$roleCandidate}' OR v.current_analysis_run_id=prc_analysis_runs.id) AND d.current_version_id=v.id AND d.head_generation=prc_analysis_runs.expected_document_head_generation) THEN '{$workSuperseded}'
                WHEN execution.failed THEN '{$workFailedItem}' WHEN execution.cancelled THEN '{$workCancelled}' WHEN execution.superseded THEN '{$workSuperseded}'
                WHEN execution.blocked THEN '{$workBlocked}' WHEN execution.deferred THEN '{$workDeferred}' WHEN execution.running THEN '{$workRunning}'
                WHEN execution.active_count=0 AND execution.started_at IS NOT NULL THEN '{$workSucceeded}' ELSE '{$workReady}' END AS execution_state")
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
        $recipeJson = 'd.recipe_json';

        return $this->decorate($query)->leftJoinLateral($summary, 'summary')
            ->addSelect('summary.*')->selectRaw("concat_ws(' / ',{$recipeJson}#>>'{llm,provider}',{$recipeJson}#>>'{llm,model}',
                coalesce({$recipeJson}#>>'{llm,thinking,effort}',{$recipeJson}#>>'{llm,thinking,level}')) AS model_label");
    }

    /** @return Builder<AnalysisRun> */
    private function active(bool $includeBlocked = true): Builder
    {
        return $this->query()
            ->where($includeBlocked ? 'execution.active_count' : 'execution.in_flight_count', '>', 0)
            ->whereExists(static fn (QueryBuilder $query) => $query->selectRaw('1')->from('prc_document_versions as v')
                ->join('prc_documents as d', 'd.current_version_id', '=', 'v.id')->whereColumn('v.id', 'prc_analysis_runs.document_version_id')
                ->whereColumn('d.head_generation', 'prc_analysis_runs.expected_document_head_generation')
                ->whereRaw("(prc_analysis_runs.run_role='".AnalysisRunRole::Candidate->value."' OR v.current_analysis_run_id=prc_analysis_runs.id)"));
    }

    public function activeDefault(int $versionId): ?AnalysisRun
    {
        return $this->active()->where('document_version_id', $versionId)->where('run_role', AnalysisRunRole::Default->value)->first();
    }

    /** @return Builder<AnalysisRun> */
    public function activeCandidates(int $versionId): Builder
    {
        return $this->active(includeBlocked: false)->where('document_version_id', $versionId)->where('run_role', AnalysisRunRole::Candidate->value);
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
                ->where('w.stage', StageCode::Screening->value)->whereIn('w.state', [WorkState::Ready->value, WorkState::Admitted->value, WorkState::Running->value, WorkState::Deferred->value])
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
