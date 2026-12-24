<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Enums\Llm\ProviderRequestState;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\Execution\PublicationStatus;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Models\Procurement\Ai\Analysis;
use App\Repositories\Procurement\Ai\Execution\WorkFailureSql;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Чтение `prc_ai_analyses`, рядом с `AnalysisStoreRepository`.
 */
final readonly class AnalysisReadRepository
{
    private const string PROBLEMATIC_WORK_PREDICATE = "(
        w.state IN ('".WorkState::Blocked->value."', '".WorkState::FailedItem->value."')
        OR (
            w.state = '".WorkState::Cancelled->value."'
            AND dv.published_analysis_run_id IS NULL
            AND r.publication_status = '".PublicationStatus::Unpublished->value."'
            AND NOT EXISTS (
                SELECT 1
                FROM prc_process_work w_active
                WHERE (w_active.analysis_run_id = r.id OR w_active.analysis_window_id = ANY(".WorkFailureSql::RUN_WINDOW_IDS."))
                  AND w_active.stage IN ('".StageCode::Extraction->value."', '".StageCode::Publication->value."')
                  AND w_active.state IN ('".WorkState::Ready->value."', '".WorkState::Admitted->value."', '".WorkState::Running->value."', '".WorkState::Deferred->value."', '".WorkState::Succeeded->value."')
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
     * Загружаем детали ошибок после пагинации, отдельно от фильтрации и подсчёта строк.
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function withProblemTelemetry(Builder $query): Builder
    {
        return $query->afterQuery(function (mixed $records): void {
            // pluck() также вызывает afterQuery, но возвращает коллекцию значений.
            if ($records instanceof Collection && $records->isNotEmpty()) {
                $this->loadProblemTelemetry($records);
            }
        });
    }

    /** @param Collection<int, Analysis> $records */
    private function loadProblemTelemetry(Collection $records): void
    {
        $work = DB::table('prc_document_versions as dv')
            ->join('prc_analysis_runs as r', 'r.id', '=', DB::raw('COALESCE(dv.current_analysis_run_id, prc_ai_analyses.analysis_run_id)'))
            ->join('prc_process_work as w', static function (JoinClause $join): void {
                $join->whereRaw(WorkFailureSql::WORK_RUN_LINK);
            })
            ->whereColumn('dv.id', 'prc_ai_analyses.document_version_id')
            ->whereNull('prc_ai_analyses.superseded_at')
            ->whereRaw(self::PROBLEMATIC_WORK_PREDICATE)
            ->orderByRaw("CASE w.state WHEN '".WorkState::Blocked->value."' THEN 0 WHEN '".WorkState::FailedItem->value."' THEN 1 ELSE 2 END")
            ->orderByDesc('w.updated_at')
            ->orderByDesc('w.id')
            ->limit(1)
            ->select(['w.id', 'w.stage', 'w.state', 'w.reason_code', 'w.last_error_code', 'w.updated_at', 'r.id as run_id']);

        // Только для выбранной задачи читаем попытки и ответы провайдера.
        $receiptOutcomeUnknown = ReceiptOutcome::Unknown->value;
        $requestUnknown = ProviderRequestState::Unknown->value;
        $requestSending = ProviderRequestState::Sending->value;
        $issueSub = WorkFailureSql::joinEvidence(DB::query()->fromSub($work, 'w'))
            ->selectRaw('
                w.id::text AS failed_work_id,
                w.stage AS failed_work_stage,
                w.state AS failed_work_state,
                w.reason_code AS failed_work_reason,
                w.last_error_code AS failed_work_last_error,
                w.updated_at AS failed_work_updated_at,
                w.run_id::text AS effective_run_id,
                '.WorkFailureSql::ERROR_CODE_EXPR." AS llm_error_detail,
                EXISTS (
                    SELECT 1
                    FROM prc_analysis_llm_requests m2
                    JOIN llm_provider_calls c2 ON c2.physical_call_id = m2.physical_call_id
                    JOIN llm_provider_requests q2 ON q2.logical_request_id = c2.logical_request_id
                    WHERE m2.analysis_run_id = w.run_id
                      AND (q2.state IN ('{$requestSending}', '{$requestUnknown}') OR c2.outcome = '{$receiptOutcomeUnknown}')
                ) AS has_unresolved_provider
            ");

        $issues = DB::table('prc_ai_analyses')
            ->whereIn('prc_ai_analyses.id', $records->modelKeys())
            ->leftJoinLateral($issueSub, 'exec_issue')
            ->get(['prc_ai_analyses.id', 'exec_issue.*'])
            ->keyBy('id');

        foreach ($records as $record) {
            $issue = $issues->get($record->id);
            if ($issue !== null) {
                $record->setRawAttributes($record->getAttributes() + (array) $issue, sync: true);
            }
        }
    }

    /**
     * Filters active analyses whose current/effective run has a blocked, failed_item, or cancelled unparsed work.
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function filterProblematic(Builder $query): Builder
    {
        return $this->filterWork($query, null);
    }

    /**
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    public function filterBlockedReason(Builder $query, string $reason): Builder
    {
        $reason = trim($reason);

        return $reason === '' ? $query : $this->filterWork($query, $reason);
    }

    /**
     * Для фильтра строим множество подходящих прогонов один раз на запрос.
     * Поиск начинается с проблемных задач и учитывает прямую связь, окно и входные данные screening.
     *
     * @param  Builder<Analysis>  $query
     * @return Builder<Analysis>
     */
    private function filterWork(Builder $query, ?string $reason): Builder
    {
        $links = DB::query()->selectRaw('w.analysis_run_id AS run_id')->whereNotNull('w.analysis_run_id')
            ->unionAll(DB::table('prc_analysis_windows as aw')->select('aw.run_id')->whereColumn('aw.id', 'w.analysis_window_id'))
            ->unionAll(DB::table('prc_analysis_runs as r')->select('r.id')->whereRaw(WorkFailureSql::SCREENING_LINK));

        $effective = DB::table('prc_ai_analyses as a')
            ->join('prc_document_versions as v', 'v.id', '=', 'a.document_version_id')
            ->whereNull('a.superseded_at')
            ->selectRaw('a.id, COALESCE(v.current_analysis_run_id, a.analysis_run_id) AS run_id, v.published_analysis_run_id');

        $matches = DB::table('prc_process_work as w')
            ->joinLateral($links, 'linked')
            ->join('prc_analysis_runs as r', 'r.id', '=', 'linked.run_id')
            ->joinSub($effective, 'dv', 'dv.run_id', '=', 'r.id')
            ->whereRaw("(w.analysis_run_id IS NOT NULL OR w.analysis_window_id IS NOT NULL OR w.stage = '".StageCode::Screening->value."')")
            ->select('dv.id')
            ->distinct();

        if ($reason === null) {
            $matches->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value, WorkState::Cancelled->value])
                ->whereRaw(self::PROBLEMATIC_WORK_PREDICATE);
        } else {
            $matches->whereIn('w.state', [WorkState::Blocked->value, WorkState::FailedItem->value]);
            AnalysisRunReadRepository::applyWorkReasonFilter($matches, $reason);
        }

        return $query->whereIn('prc_ai_analyses.id', $matches);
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
        $dispositionReview = ScreeningDisposition::Review->value;
        $analysisStepScreening = AnalysisStep::Screening->value;

        return $query
            ->whereNull('prc_ai_analyses.superseded_at')
            ->where('prc_ai_analyses.review_status', 'unreviewed')
            ->whereRaw("(
                (prc_ai_analyses.result->>'needs_review')::boolean IS TRUE
                OR (
                    prc_ai_analyses.step = '{$analysisStepScreening}'
                    AND (prc_ai_analyses.result->'decision'->>'disposition') = '{$dispositionReview}'
                )
                OR EXISTS (
                    SELECT 1
                    FROM prc_analysis_runs r
                    WHERE r.id = prc_ai_analyses.analysis_run_id
                      AND prc_ai_analyses.step = '{$analysisStepScreening}'
                      AND r.screening_disposition = '{$dispositionReview}'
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
