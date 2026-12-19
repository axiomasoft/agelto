<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WorkFailureSql
{
    public const string WORK_RUN_LINK = "(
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

    public const string ERROR_CODE_EXPR = "COALESCE(
                    NULLIF(c.failure_code, ''),
                    CASE WHEN op.terminal_receipt_body IS NOT NULL AND op.terminal_receipt_body IS JSON OBJECT THEN
                        COALESCE(
                            NULLIF(op.terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
                            NULLIF(op.terminal_receipt_body::jsonb->>'error_code', '')
                        )
                    END,
                    NULLIF(op.last_error_code, ''),
                    NULLIF(att.error_code, '')
                )";

    /** Requires work alias w. Reserves m, last_req, c, op, att_fail and att. */
    public static function joinEvidence(Builder $work): Builder
    {
        return $work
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
            );
    }
}
