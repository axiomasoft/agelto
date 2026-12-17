<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array INDEXES = [
        'prc_chunks_output_gc_idx' => "prc_analysis_chunks ((output_ref->>'key'), (output_ref->>'disk'))",
        'prc_estimates_raw_gc_idx' => 'prc_estimates (raw_result_ref, raw_result_disk) WHERE raw_result_ref IS NOT NULL',
        'prc_fixtures_storage_gc_idx' => 'prc_ai_fixtures (storage_path, disk)',
        'prc_blobs_verified_gc_idx' => 'prc_document_blobs (verified_at, id) WHERE evicted_at IS NULL',
        'prc_bh_artifact_gc_idx' => 'bh_tasks (artifact_ref) WHERE artifact_ref IS NOT NULL',
        'prc_runs_reuse_gc_idx' => 'prc_analysis_runs (reused_from_run_id) WHERE reused_from_run_id IS NOT NULL',
        'prc_runs_manual_gc_idx' => "prc_process_runs ((configuration_snapshot->>'document_id')) WHERE trigger_key LIKE 'document-analysis:%' AND discovery_outcome='collecting'",
        'prc_intents_active_gc_idx' => "prc_operation_intents (subject_kind, subject_id) WHERE state<>'terminal'",
        'prc_work_retry_gc_idx' => "prc_process_work ((work_identity->'manual_retry'->>'retry_of_work_id')) WHERE work_identity->'manual_retry'->>'retry_of_work_id' IS NOT NULL",
    ];

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("CREATE INDEX {$name} ON {$definition}");
        }
    }

    public function down(): void
    {
        DB::statement("SET LOCAL lock_timeout = '5s'");
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX {$name}");
        }
    }
};
