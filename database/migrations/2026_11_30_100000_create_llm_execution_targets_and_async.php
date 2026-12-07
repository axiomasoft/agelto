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
    id                          uuid PRIMARY KEY,
    account_id                  uuid NOT NULL REFERENCES llm_accounts(id) ON DELETE CASCADE,
    model_id                    bigint NOT NULL REFERENCES llm_models(id) ON DELETE RESTRICT,
    remote_model_id             text NOT NULL CHECK (length(remote_model_id) BETWEEN 1 AND 128),
    quota_group                 text NOT NULL CHECK (length(quota_group) BETWEEN 1 AND 64),
    allowed_efforts             jsonb NOT NULL DEFAULT '[]'::jsonb,
    default_effort              text NULL,
    context_window_override     integer NULL CHECK (context_window_override IS NULL OR context_window_override > 0),
    capabilities_override       jsonb NOT NULL DEFAULT '{}'::jsonb,
    pricing_override            jsonb NULL,
    availability                text NOT NULL DEFAULT 'ready' CHECK (length(availability) BETWEEN 1 AND 32),
    cooldown_until              timestamptz NULL,
    priority                    integer NOT NULL DEFAULT 100,
    catalog_revision            bigint NULL,
    is_available_remote         boolean NOT NULL DEFAULT true,
    locally_enabled             boolean NOT NULL DEFAULT true,
    synced_at                   timestamptz NOT NULL DEFAULT clock_timestamp(),
    created_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, model_id)
);

CREATE INDEX llm_execution_targets_route_idx
    ON llm_execution_targets (model_id, locally_enabled, is_available_remote, availability, priority);

CREATE TABLE llm_routing_policies (
    id                          bigserial PRIMARY KEY,
    document_type               text NOT NULL CHECK (length(document_type) BETWEEN 1 AND 64),
    purpose                     text NOT NULL CHECK (length(purpose) BETWEEN 1 AND 64),
    complexity_tier             text NOT NULL DEFAULT 'any' CHECK (length(complexity_tier) BETWEEN 1 AND 32),
    priority                    integer NOT NULL DEFAULT 0,
    model_id                    bigint NOT NULL REFERENCES llm_models(id) ON DELETE RESTRICT,
    preferred_execution_via     text NULL,
    pinned_account_id           uuid NULL REFERENCES llm_accounts(id) ON DELETE SET NULL,
    input_mode                  text NOT NULL CHECK (length(input_mode) BETWEEN 1 AND 64),
    service_tier                text NOT NULL DEFAULT 'standard',
    effort                      text NULL,
    max_output_tokens           integer NULL CHECK (max_output_tokens IS NULL OR max_output_tokens > 0),
    max_cost_usd_micros         bigint NULL CHECK (max_cost_usd_micros IS NULL OR max_cost_usd_micros > 0),
    min_pages                   integer NULL CHECK (min_pages IS NULL OR min_pages >= 1),
    max_pages                   integer NULL CHECK (max_pages IS NULL OR max_pages >= 1),
    requires_raw_pdf_vision     boolean NOT NULL DEFAULT false,
    is_active                   boolean NOT NULL DEFAULT true,
    created_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK (min_pages IS NULL OR max_pages IS NULL OR min_pages <= max_pages),
    UNIQUE (document_type, purpose, complexity_tier, priority)
);

CREATE INDEX llm_routing_policies_lookup_idx
    ON llm_routing_policies (document_type, purpose, complexity_tier, is_active, priority);

-- Промежуточный трекер асинхронной операции (Submit -> 202 -> Webhook/Poll/Lookup -> Terminal Receipt).
CREATE TABLE llm_async_operations (
    physical_call_id uuid PRIMARY KEY REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT,
    connection_id text NOT NULL,
    operation_kind text NOT NULL DEFAULT 'agenthub_job',
    idempotency_key text NOT NULL UNIQUE,
    request_sha256 bytea NOT NULL CHECK (octet_length(request_sha256) = 32),
    remote_file_id uuid NULL,
    remote_job_id text NULL,
    remote_status text NOT NULL DEFAULT 'submitting',
    poll_attempts integer NOT NULL DEFAULT 0 CHECK (poll_attempts >= 0),
    next_poll_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline_at timestamptz NOT NULL,
    last_http_status smallint NULL,
    last_error_code text NULL,
    webhook_received_at timestamptz NULL,
    last_webhook_event_id uuid NULL,
    terminal_receipt_body text NULL CHECK (octet_length(terminal_receipt_body) <= 1048576),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE INDEX llm_async_operations_poll_idx
    ON llm_async_operations (remote_status, next_poll_at)
    WHERE remote_status IN ('submitting', 'queued', 'ingesting', 'running', 'validating', 'repairing');

CREATE UNIQUE INDEX llm_async_operations_remote_job_unique
    ON llm_async_operations (connection_id, remote_job_id)
    WHERE remote_job_id IS NOT NULL;

-- Неизменяемый канонический результат разбора целого прикреплённого документа (attached_document_dialogue).
CREATE TABLE prc_analysis_document_results (
    analysis_run_id uuid PRIMARY KEY REFERENCES prc_analysis_runs(id) ON DELETE RESTRICT,
    recipe_hash bytea NOT NULL CHECK (octet_length(recipe_hash) = 32),
    physical_call_id uuid NOT NULL UNIQUE REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT,
    remote_job_id text NOT NULL,
    source_blob_sha256 bytea NOT NULL CHECK (octet_length(source_blob_sha256) = 32),
    output_hash bytea NOT NULL CHECK (octet_length(output_hash) = 32),
    canonical_payload jsonb NOT NULL,
    canonical_payload_schema_version smallint NOT NULL CHECK (canonical_payload_schema_version >= 1),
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
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE IF EXISTS prc_analysis_document_results;
DROP FUNCTION IF EXISTS prc_analysis_document_results_immutable_guard();
DROP TABLE IF EXISTS llm_async_operations;
DROP TABLE IF EXISTS llm_routing_policies;
DROP TABLE IF EXISTS llm_execution_targets;
SQL);
    }
};
