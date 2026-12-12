<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Process\Diagnostics;

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Process\Inputs\DocumentExtractionInput;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\WorkInput;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Process\Execution\FailurePolicy;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\DB;

final class AttemptFailureRepository
{
    /** @return array<string,int|string> */
    public static function record(string $workId, string $attemptId, WorkState $state, ?string $reason,
        string $code, WorkInput $input, ?StageCheckpoint $progress = null, bool $interrupted = false): array
    {
        CallerTransaction::require('Attempt diagnostics');
        $tier = FailurePolicy::tier($state, $reason, $code);
        $class = $interrupted ? 'interrupted' : ($tier ?? ($state === WorkState::Deferred ? 'transient' : 'blocked'));
        $action = FailurePolicy::action($code, $tier);
        $details = ['attempt_id' => $attemptId, 'failure_class' => $class, 'error_code' => $code, 'next_action' => $action];
        if ($tier !== null) {
            $details['quarantine_tier'] = $tier;
        }
        $span = null;
        if ($input instanceof DocumentExtractionInput && $input->targetStartPage !== null && $input->targetEndPage !== null) {
            $span = 1 + $input->targetEndPage - $input->targetStartPage;
        } elseif ($input instanceof ExtractionWindowInput && preg_match('/:(pages|rows):(\\d+):(\\d+)$/D', $input->windowKey, $match)) {
            $span = (int) $match[3] - (int) $match[2];
        }
        if ($progress instanceof ExtractionProgress && $progress->checkpoint !== null) {
            $range = $progress->checkpoint->pending[0] ?? null;
            $details['split_count'] = $progress->checkpoint->splitCount;
            if ($range !== null) {
                $span = $range->end - $range->start;
            }
        }
        if ($progress instanceof PrepareOcrCheckpoint) {
            $details['page_count'] = $progress->originalPages;
            $details['resource_failures'] = $progress->resourceFailures;
            $span = ($progress->pending[0] ?? null)?->length();
        }
        if ($span !== null && $span > 0) {
            $details['window_span'] = $span;

        }
        $row = LedgerRow::one(<<<'SQL'
            WITH source AS (
                SELECT v.id, v.size_bytes, p.page_count,
                    coalesce((r.recipe_json #>> '{coverage,minSpan}')::int, 1) AS min_span, coalesce(v.document_id, w.document_id) AS document_id
                FROM prc_process_work w
                LEFT JOIN prc_analysis_windows aw ON aw.id = w.analysis_window_id
                LEFT JOIN prc_analysis_runs r ON r.id = coalesce(w.analysis_run_id, aw.run_id)
                LEFT JOIN prc_document_versions v ON v.id = coalesce(w.document_version_id, r.document_version_id)
                LEFT JOIN prc_document_representations p ON p.id = r.representation_id
                WHERE w.id = ?
            )
            UPDATE prc_process_attempts a SET failure_class = ?, error_code = ?, error_summary = ?,
                failure_context_schema_version = 1,
                failure_context = coalesce(a.failure_context, '{}'::jsonb) || ?::jsonb ||
                    jsonb_strip_nulls(jsonb_build_object('document_id', s.document_id, 'document_version_id', s.id,
                        'file_size_bytes', s.size_bytes, 'page_count', s.page_count,
                        'minimum_chunk_reached', ?::int < 2 * s.min_span))
            FROM source s WHERE a.id = ? AND a.work_id = ? AND a.finished_at IS NOT NULL
            RETURNING a.failure_context::text AS context
            SQL, [$workId, $class, $code, $code.' — '.$action, json_encode($details, JSON_THROW_ON_ERROR), $span, $attemptId, $workId])
            ?? throw new \LogicException('Missing finished attempt.');
        DB::update('UPDATE prc_process_work SET last_error_code = ?, last_failure_attempt_id = ?, quarantine_tier = ?,
            quarantined_at = CASE WHEN ?::text IS NULL THEN NULL ELSE clock_timestamp() END WHERE id = ?',
            [$code, $attemptId, $tier, $tier, $workId]);
        if ($tier !== null) {
            $context = $row->string('context');
            DB::afterCommit(static fn () => ProcessLog::quarantined($code, ['work_id' => $workId, 'context' => $context]));
        }

        return $details;
    }
}
