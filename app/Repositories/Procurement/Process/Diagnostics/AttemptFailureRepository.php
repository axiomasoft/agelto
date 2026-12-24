<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Process\Execution\ExecutionLease;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Outcomes\AttemptTerminalKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Diagnostics\AnalysisDiagnosticsSandbox;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Process\FailureClassifier;
use App\Support\Telemetry\TraceId;
use Illuminate\Support\Facades\DB;

final class AttemptFailureRepository
{
    /** Число завершённых отсрочек этого конвертера. Другие зависимости не расходуют его бюджет. */
    public static function recordConverterFailure(ExecutionLease $lease, string $tool, string $reason, ?int $exitCode): int
    {
        $workId = $lease->workId->value->value;
        DB::update(<<<'SQL'
            UPDATE prc_process_attempts SET failure_context_schema_version = 1,
                failure_context = coalesce(failure_context, '{}'::jsonb) || ?::jsonb
            WHERE id = ? AND work_id = ? AND generation = ? AND finished_at IS NULL
            SQL, [json_encode(['tool' => $tool, 'phase' => 'conversion', 'reason' => $reason, 'exit_code' => $exitCode], JSON_THROW_ON_ERROR),
            $lease->attemptId->value, $workId, $lease->generation]);

        return DB::table('prc_process_attempts')
            ->where('work_id', $workId)
            ->where('terminal_kind', AttemptTerminalKind::Deferred->value)
            ->where('error_code', DeferralReason::ConverterUnavailable->value)
            ->where('failure_context->tool', $tool)
            ->count();
    }

    /** @return array<string,int|string> */
    public static function record(string $workId, string $attemptId, WorkState $state, ?string $reason,
        string $code, WorkInput $input, ?StageCheckpoint $progress = null, bool $interrupted = false): array
    {
        CallerTransaction::require('Attempt diagnostics');
        // При локальном лимите конвертера сохраняем ту же причину, что и при общем лимите отсрочек.
        if ($code === BlockedReason::DeferralLimit->value && DB::table('prc_process_attempts')
            ->where('id', $attemptId)
            ->where('work_id', $workId)
            ->where('failure_context->phase', 'conversion')
            ->exists()) {
            $code = DeferralReason::ConverterUnavailable->value;
        }
        $tier = FailurePolicy::tier($state, $reason, $code);
        $class = $interrupted ? 'interrupted' : ($tier ?? ($state === WorkState::Deferred ? 'transient' : 'blocked'));
        $action = FailurePolicy::action($code, $tier);
        $details = ['attempt_id' => $attemptId, 'failure_class' => $class, 'error_code' => $code, 'next_action' => $action];
        if (($classified = FailureClassifier::resolveForAttempt($code)) !== null) {
            $details += $classified;
        }
        if ($tier !== null) {
            $details['quarantine_tier'] = $tier;
        }
        if (($traceId = TraceId::current()) !== null) {
            $details['trace_id'] = $traceId;
        }
        $details += self::progressDetails($input, $progress);
        $screening = $input instanceof ScreeningInput ? $input : null;
        // window_key непрозрачен. Для первого сбоя до checkpoint границы лежат в input_range.
        // Повреждённые числовые поля рецепта не должны срывать завершение попытки.
        $row = LedgerRow::one(<<<'SQL'
            WITH source AS (
                SELECT v.id, v.size_bytes, p.page_count,
                    coalesce(v.document_id, w.document_id) AS document_id,
                    r.id::text AS analysis_run_id,
                    rs.payload->>'diagnostics_rel_path' AS diagnostics_rel_path,
                    coalesce(d.recipe_json #>> '{coverage,minSpan}', '1') AS min_span,
                    coalesce(?::numeric, CASE WHEN aw.input_range_schema_version = 1
                        AND aw.input_range->>'start' ~ '^[0-9]{1,18}$' AND aw.input_range->>'end' ~ '^[0-9]{1,18}$'
                        THEN (aw.input_range->>'end')::numeric - (aw.input_range->>'start')::numeric END) AS span
                FROM prc_process_work w
                LEFT JOIN prc_analysis_windows aw ON aw.id = w.analysis_window_id
                LEFT JOIN prc_document_versions sv ON w.stage = 'screening' AND sv.id = w.document_version_id
                LEFT JOIN prc_analysis_runs r ON r.id = coalesce(w.analysis_run_id, aw.run_id, sv.current_analysis_run_id)
                    AND (sv.id IS NULL OR (r.document_version_id = sv.id AND r.expected_analysis_generation = sv.analysis_generation
                        AND r.representation_hash = decode(?, 'hex') AND r.recipe_hash = decode(?, 'hex')))
                LEFT JOIN prc_analysis_recipes d ON d.recipe_hash = r.recipe_hash
                LEFT JOIN prc_analysis_run_states rs ON rs.analysis_run_id = r.id AND rs.namespace = ? AND rs.state_key = ''
                LEFT JOIN prc_document_versions v ON v.id = coalesce(w.document_version_id, r.document_version_id)
                LEFT JOIN prc_document_representations p ON p.id = r.representation_id
                WHERE w.id = ?
            )
            UPDATE prc_process_attempts a SET failure_class = ?, error_code = ?, error_summary = ?,
                failure_context_schema_version = 1,
                failure_context = coalesce(a.failure_context, '{}'::jsonb) || ?::jsonb ||
                    jsonb_strip_nulls(jsonb_build_object('document_id', s.document_id, 'document_version_id', s.id,
                        'analysis_run_id', s.analysis_run_id, 'diagnostics_rel_path', s.diagnostics_rel_path,
                        'file_size_bytes', s.size_bytes, 'page_count', s.page_count,
                        'window_span', CASE WHEN s.span > 0 THEN s.span END,
                        'minimum_chunk_reached', CASE WHEN s.span > 0 AND s.min_span ~ '^[1-9][0-9]{0,18}$'
                            THEN s.span < 2 * s.min_span::numeric END))
            FROM source s WHERE a.id = ? AND a.work_id = ? AND a.finished_at IS NOT NULL
            RETURNING a.failure_context::text AS context, a.failure_context->>'window_span' AS span
            SQL, [
            $details['window_span'] ?? null, $screening?->representationHash->hex, $screening?->screeningRecipeHash->hex,
            AnalysisDiagnosticsSandbox::RUN_STATE_NAMESPACE,
            $workId, $class, $code, $code.' — '.$action, json_encode($details, JSON_THROW_ON_ERROR), $attemptId, $workId,
        ])
            ?? throw new \LogicException('Missing finished attempt.');
        if (($span = $row->nullableInt('span')) !== null) {
            $details['window_span'] = $span;
        }
        DB::update('UPDATE prc_process_work SET last_error_code = ?, last_failure_attempt_id = ?, quarantine_tier = ?,
            quarantined_at = CASE WHEN ?::text IS NULL THEN NULL ELSE clock_timestamp() END WHERE id = ?',
            [$code, $attemptId, $tier, $tier, $workId]);
        if ($tier !== null) {
            $context = $row->string('context');
            DB::afterCommit(static fn () => ProcessLog::quarantined($code, ['work_id' => $workId, 'context' => $context]));
        }

        return $details;
    }

    /** @return array<string,int> */
    private static function progressDetails(WorkInput $input, ?StageCheckpoint $progress): array
    {
        $details = [];
        $checkpoint = match (true) {
            $progress instanceof ExtractionProgress => $progress->checkpoint,
            $progress instanceof ScreeningProgress => $progress->discovery,
            default => null,
        };
        if ($checkpoint !== null) {
            $details['split_count'] = $checkpoint->splitCount;
        }
        $range = $checkpoint->pending[0] ?? null;
        if ($range !== null) {
            $details['window_span'] = $range->end - $range->start;
        } elseif ($input instanceof DocumentExtractionInput && $input->targetStartPage !== null && $input->targetEndPage !== null) {
            $details['window_span'] = $input->targetEndPage - $input->targetStartPage + 1;
        } elseif ($progress instanceof PrepareOcrCheckpoint) {
            $details['page_count'] = $progress->originalPages;
            $details['resource_failures'] = $progress->resourceFailures;
            if (isset($progress->pending[0])) {
                $details['window_span'] = $progress->pending[0]->length();
            }
        }

        return $details;
    }
}
