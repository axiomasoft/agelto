<?php

declare(strict_types=1);

use Database\Migrations\Support\ConcurrentIndexes;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/support/ConcurrentIndexes.php';

/**
 * ADR 0013 (Вариант A): сохранить непартиционированную prc_process_attempts со всеми 8 FK
 * и глобальным UNIQUE (work_id, generation), вынести компактную сводку сбоев в
 * prc_process_failures и добавить индексы для FK-safe батч-очистки >30д.
 */
return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        return [
            'prc_process_attempts_retention_finished_idx' => 'prc_process_attempts (finished_at, id) WHERE finished_at IS NOT NULL AND terminal_kind IS NOT NULL',
            'prc_process_work_last_failure_attempt_idx' => 'prc_process_work (last_failure_attempt_id) WHERE last_failure_attempt_id IS NOT NULL',
            'prc_admission_groups_attempt_idx' => 'prc_admission_groups (attempt_id) WHERE attempt_id IS NOT NULL',
            'prc_analysis_llm_requests_attempt_idx' => 'prc_analysis_llm_requests (attempt_id)',
            'prc_outbound_operations_parent_attempt_idx' => 'prc_outbound_operations (parent_attempt_id) WHERE parent_attempt_id IS NOT NULL',
            'prc_storage_reservations_attempt_idx' => 'prc_storage_reservations (attempt_id)',
            'prc_storage_reservations_repair_attempt_idx' => 'prc_storage_reservations (repair_attempt_id) WHERE repair_attempt_id IS NOT NULL',
        ];
    }

    public function up(): void
    {
        parent::up();
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '1s'");

            DB::statement(<<<'SQL'
                CREATE TABLE prc_process_failures (
                  attempt_id uuid PRIMARY KEY,
                  work_id uuid NOT NULL,
                  generation bigint NOT NULL CHECK (generation >= 1),
                  handler_version text NOT NULL,
                  terminal_kind text NULL,
                  fault_signature bytea NULL CHECK (fault_signature IS NULL OR octet_length(fault_signature) = 32),
                  failure_class text NULL,
                  error_code text NULL,
                  error_summary varchar(512) NULL,
                  peak_memory_bytes bigint NULL CHECK (peak_memory_bytes >= 0),
                  failure_context jsonb NULL,
                  failure_context_schema_version smallint NULL,
                  started_at timestamptz NOT NULL,
                  finished_at timestamptz NOT NULL,
                  archived_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                  CONSTRAINT prc_process_failures_context_version_check CHECK (
                    ((failure_context IS NULL) = (failure_context_schema_version IS NULL))
                    AND (failure_context_schema_version IS NULL OR (failure_context_schema_version = 1 AND jsonb_typeof(failure_context) = 'object'::text))
                  )
                )
                SQL);
            DB::statement('CREATE INDEX prc_process_failures_work_gen_idx ON prc_process_failures (work_id, generation)');
            DB::statement('CREATE INDEX prc_process_failures_finished_idx ON prc_process_failures (finished_at DESC, attempt_id)');
            DB::statement('CREATE INDEX prc_process_failures_error_code_idx ON prc_process_failures (error_code, finished_at DESC) WHERE error_code IS NOT NULL');

            DB::statement('ALTER TABLE prc_process_attempts SET (autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_cost_limit = 2000)');
        });
    }

    public function down(): void
    {
        parent::down();
        DB::transaction(static function (): void {
            DB::statement("SET LOCAL lock_timeout = '1s'");

            DB::statement('ALTER TABLE prc_process_attempts RESET (autovacuum_vacuum_scale_factor, autovacuum_vacuum_cost_limit)');

            DB::statement('DROP TABLE IF EXISTS prc_process_failures');
        });
    }
};
