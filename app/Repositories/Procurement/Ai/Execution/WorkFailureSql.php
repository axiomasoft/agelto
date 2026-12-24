<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Execution;

use App\Enums\Procurement\Ai\AnalysisRunRole;
use App\Enums\Procurement\Process\Core\StageCode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WorkFailureSql
{
    // PostgreSQL может объединить три индекса задач через BitmapOr, если сначала получить окна прогона.
    public const string RUN_WINDOW_IDS = 'ARRAY(SELECT aw.id FROM prc_analysis_windows aw WHERE aw.run_id = r.id)';

    public const string SCREENING_LINK = "(
        r.run_role = '".AnalysisRunRole::Default->value."'
        AND w.stage = '".StageCode::Screening->value."'
        AND w.document_version_id = r.document_version_id
        AND w.input_revision = r.expected_analysis_generation
        AND w.input_payload->>'screening_recipe_hash' = encode(r.recipe_hash, 'hex')
        AND w.input_payload->>'representation_hash' = encode(r.representation_hash, 'hex')
    )";

    public const string WORK_RUN_LINK = '(
        w.analysis_run_id = r.id
        OR w.analysis_window_id = ANY('.self::RUN_WINDOW_IDS.')
        OR '.self::SCREENING_LINK.'
    )';

    public const string RECEIPT_ERROR_EXPR = "CASE WHEN op.terminal_receipt_body IS JSON OBJECT THEN
        COALESCE(
            NULLIF(op.terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
            NULLIF(op.terminal_receipt_body::jsonb->>'error_code', '')
        )
    END";

    public const string ERROR_CODE_EXPR = "COALESCE(
        NULLIF(c.failure_code, ''),
        ".self::RECEIPT_ERROR_EXPR.",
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
