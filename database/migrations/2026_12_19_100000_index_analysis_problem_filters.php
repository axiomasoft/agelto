<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;

require_once __DIR__.'/support/ConcurrentIndexes.php';

return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_work_analysis_problem_idx' => "prc_process_work (state, reason_code)
                WHERE state IN ('blocked', 'failed_item', 'cancelled')
                  AND (analysis_run_id IS NOT NULL OR analysis_window_id IS NOT NULL OR stage = 'screening')",
            'prc_attempts_error_work_idx' => 'prc_process_attempts (error_code, work_id) WHERE error_code IS NOT NULL',
            'llm_calls_failure_call_idx' => 'llm_provider_calls (failure_code, physical_call_id) WHERE failure_code IS NOT NULL',
            'llm_async_ingest_invalid_idx' => "llm_async_operations (physical_call_id)
                WHERE last_error_code = 'ingest_invalid_input'
                   OR CASE WHEN terminal_receipt_body IS JSON OBJECT THEN
                       COALESCE(
                           NULLIF(terminal_receipt_body::jsonb->'attempts'->-1->>'error_code', ''),
                           NULLIF(terminal_receipt_body::jsonb->>'error_code', '')
                       )
                   END = 'ingest_invalid_input'",
        ];
    }
};
