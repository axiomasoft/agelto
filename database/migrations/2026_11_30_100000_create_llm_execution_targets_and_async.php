<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE llm_execution_targets (
    id uuid PRIMARY KEY,
    connection_id text NOT NULL CHECK (length(connection_id) > 0),
    remote_account_id uuid NOT NULL,
    remote_kind text NOT NULL CHECK (remote_kind IN ('cli', 'api')),
    remote_provider text NOT NULL CHECK (remote_provider IN ('agy', 'grok', 'codex', 'claude', 'gemini', 'openai', 'openai_compatible')),
    account_label text NOT NULL,
    model_id text NOT NULL CHECK (length(model_id) > 0),
    display_name text NOT NULL,
    allowed_efforts jsonb NOT NULL DEFAULT '[]'::jsonb,
    default_effort text NULL,
    capabilities jsonb NOT NULL DEFAULT '{}'::jsonb,
    pricing jsonb NULL,
    quota_group text NOT NULL,
    billing_mode text NOT NULL CHECK (billing_mode IN ('subscription_quota', 'metered_api')),
    availability text NOT NULL CHECK (availability IN ('ready', 'cooldown', 'auth_expired', 'disabled', 'busy')),
    cooldown_until timestamptz NULL,
    catalog_revision bigint NOT NULL CHECK (catalog_revision >= 1),
    synced_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    is_available_for_new_runs boolean NOT NULL DEFAULT true,
    locally_enabled boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (connection_id, remote_account_id, model_id)
);

CREATE INDEX llm_execution_targets_selectable_idx
    ON llm_execution_targets (connection_id, is_available_for_new_runs, locally_enabled, remote_provider);

-- Промежуточный трекер асинхронной операции AgentHub (Submit -> 202 -> Poll/Lookup -> Terminal Receipt).
CREATE TABLE llm_async_operations (
    physical_call_id uuid PRIMARY KEY REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT,
    connection_id text NOT NULL,
    idempotency_key text NOT NULL UNIQUE,
    request_sha256 bytea NOT NULL CHECK (octet_length(request_sha256) = 32),
    remote_file_id uuid NULL,
    remote_job_id uuid NULL,
    remote_status text NOT NULL DEFAULT 'submitting'
        CHECK (remote_status IN ('uploading', 'submitting', 'queued', 'ingesting', 'running', 'validating', 'repairing', 'completed', 'failed', 'validation_failed', 'cancelled', 'unknown_outcome')),
    poll_attempts integer NOT NULL DEFAULT 0 CHECK (poll_attempts >= 0),
    next_poll_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline_at timestamptz NOT NULL,
    last_http_status smallint NULL,
    last_error_code text NULL,
    terminal_receipt_body text NULL CHECK (octet_length(terminal_receipt_body) <= 1048576),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE INDEX llm_async_operations_poll_idx
    ON llm_async_operations (remote_status, next_poll_at)
    WHERE remote_status IN ('submitting', 'queued', 'ingesting', 'running', 'validating', 'repairing');

-- Неизменяемый канонический результат разбора целого прикреплённого документа (attached_document_dialogue).
CREATE TABLE prc_analysis_document_results (
    analysis_run_id uuid PRIMARY KEY REFERENCES prc_analysis_runs(id) ON DELETE RESTRICT,
    recipe_hash bytea NOT NULL CHECK (octet_length(recipe_hash) = 32),
    physical_call_id uuid NOT NULL UNIQUE REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT,
    remote_job_id uuid NOT NULL,
    source_blob_sha256 bytea NOT NULL CHECK (octet_length(source_blob_sha256) = 32),
    output_hash bytea NOT NULL CHECK (octet_length(output_hash) = 32),
    canonical_payload jsonb NOT NULL,
    canonical_payload_schema_version smallint NOT NULL CHECK (canonical_payload_schema_version = 1),
    validation_summary jsonb NOT NULL DEFAULT '{}'::jsonb,
    coverage_verified boolean NOT NULL DEFAULT false,
    completed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY (analysis_run_id, recipe_hash) REFERENCES prc_analysis_runs(id, recipe_hash)
);

CREATE OR REPLACE FUNCTION prc_analysis_document_results_immutable_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Accepted document analysis result is immutable' USING ERRCODE = '23514';
END $$;

CREATE TRIGGER prc_analysis_document_results_immutable
    BEFORE UPDATE OR DELETE ON prc_analysis_document_results
    FOR EACH ROW EXECUTE FUNCTION prc_analysis_document_results_immutable_guard();
ALTER TABLE prc_process_work DROP CONSTRAINT prc_process_work_owner_check,
    ADD CONSTRAINT prc_process_work_owner_check CHECK (
                   (stage = 'listing' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND crawl_block_id IS NOT NULL)
                OR (stage IN ('detail','status_refresh') AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND procurement_id IS NOT NULL)
                OR (stage IN ('prepare','screening') AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND document_version_id IS NOT NULL)
                OR (stage = 'extraction' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND (analysis_window_id IS NOT NULL OR analysis_run_id IS NOT NULL))
                OR (stage = 'publication' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND analysis_run_id IS NOT NULL)
                OR (stage = 'download' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND document_id IS NOT NULL)
              );
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
ALTER TABLE prc_process_work DROP CONSTRAINT prc_process_work_owner_check,
    ADD CONSTRAINT prc_process_work_owner_check CHECK (
                   (stage = 'listing' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND crawl_block_id IS NOT NULL)
                OR (stage IN ('detail','status_refresh') AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND procurement_id IS NOT NULL)
                OR (stage IN ('prepare','screening') AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND document_version_id IS NOT NULL)
                OR (stage = 'extraction' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND analysis_window_id IS NOT NULL)
                OR (stage = 'publication' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND analysis_run_id IS NOT NULL)
                OR (stage = 'download' AND num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1 AND document_id IS NOT NULL)
              );
DROP TABLE prc_analysis_document_results;
DROP FUNCTION prc_analysis_document_results_immutable_guard();
DROP TABLE llm_async_operations;
DROP TABLE llm_execution_targets;
SQL);
    }
};
