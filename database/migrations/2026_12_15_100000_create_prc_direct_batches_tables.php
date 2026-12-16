<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Таблицы партий DirectBatch (OpenAI/Gemini) и подтверждений биллинга провайдеров. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE prc_direct_batches (
                id uuid PRIMARY KEY,
                compatibility_key char(64) NOT NULL,
                provider text NOT NULL CHECK (provider IN ('openai', 'gemini')),
                account_id text NOT NULL,
                catalog_account_id uuid NULL,
                model text NOT NULL,
                api_version text NOT NULL,
                origin text NOT NULL,
                context_json jsonb NOT NULL,
                prompt_family text NOT NULL,
                state text NOT NULL CHECK (state IN (
                    'collecting',
                    'sealed',
                    'uploading',
                    'uploaded',
                    'submitting',
                    'submit_reconciling',
                    'polling',
                    'downloading',
                    'settling',
                    'completed',
                    'failed',
                    'expired',
                    'cancelled_before_submit',
                    'ambiguous_unknown'
                )),
                revision bigint NOT NULL DEFAULT 1 CHECK (revision >= 1),
                processor_token uuid NULL,
                processor_lease_until timestamptz NULL,
                manifest_hash char(64) NULL,
                submit_attempt_id uuid NULL,
                item_count integer NOT NULL DEFAULT 0 CHECK (item_count >= 0 AND item_count <= 1000),
                total_wire_bytes bigint NOT NULL DEFAULT 0 CHECK (total_wire_bytes >= 0),
                remote_input_file_id text NULL,
                remote_job_id text NULL,
                remote_status text NULL,
                remote_output_file_id text NULL,
                remote_error_file_id text NULL,
                remote_job_artifact_disk text NULL,
                remote_job_artifact_key text NULL,
                remote_job_artifact_sha256 char(64) NULL,
                remote_output_artifact_disk text NULL,
                remote_output_artifact_key text NULL,
                remote_output_artifact_sha256 char(64) NULL,
                remote_error_artifact_disk text NULL,
                remote_error_artifact_key text NULL,
                remote_error_artifact_sha256 char(64) NULL,
                submit_started_at timestamptz NULL,
                submitted_at timestamptz NULL,
                next_poll_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                provider_deadline_at timestamptz NOT NULL,
                work_wait_deadline_at timestamptz NOT NULL,
                financial_recovery_deadline_at timestamptz NOT NULL,
                poll_attempts integer NOT NULL DEFAULT 0 CHECK (poll_attempts >= 0),
                reconcile_attempts integer NOT NULL DEFAULT 0 CHECK (reconcile_attempts >= 0),
                last_http_status smallint NULL,
                last_error_code text NULL,
                sealed_at timestamptz NULL,
                completed_at timestamptz NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
            );

            CREATE UNIQUE INDEX prc_direct_batches_collecting_unique
                ON prc_direct_batches (compatibility_key)
                WHERE state = 'collecting';

            CREATE UNIQUE INDEX prc_direct_batches_remote_job_unique
                ON prc_direct_batches (provider, account_id, remote_job_id)
                WHERE remote_job_id IS NOT NULL;

            CREATE INDEX prc_direct_batches_poll_idx
                ON prc_direct_batches (state, next_poll_at);

            CREATE INDEX prc_direct_batches_account_state_idx
                ON prc_direct_batches (provider, account_id, state);

            CREATE TABLE prc_direct_batch_items (
                id uuid PRIMARY KEY,
                batch_id uuid NOT NULL REFERENCES prc_direct_batches(id) ON DELETE RESTRICT,
                physical_call_id uuid NOT NULL UNIQUE REFERENCES prc_analysis_llm_requests(physical_call_id) ON DELETE RESTRICT,
                logical_request_id uuid NOT NULL REFERENCES llm_provider_requests(logical_request_id) ON DELETE RESTRICT,
                reservation_id uuid NOT NULL UNIQUE REFERENCES llm_budget_reservations(id) ON DELETE RESTRICT,
                work_id uuid NOT NULL REFERENCES prc_process_work(id) ON DELETE RESTRICT,
                analysis_run_id uuid NOT NULL REFERENCES prc_analysis_runs(id) ON DELETE RESTRICT,
                owner_attempt_id uuid NOT NULL,
                authorized_work_generation bigint NOT NULL CHECK (authorized_work_generation >= 1),
                request_epoch bigint NOT NULL CHECK (request_epoch >= 1),
                recipe_hash bytea NOT NULL CHECK (octet_length(recipe_hash) = 32),
                expected_input_hash bytea NOT NULL CHECK (octet_length(expected_input_hash) = 32),
                logical_key char(64) NOT NULL,
                wire_fingerprint char(64) NOT NULL,
                wire_disk text NOT NULL,
                wire_key text NOT NULL,
                wire_sha256 char(64) NOT NULL,
                wire_bytes integer NOT NULL CHECK (wire_bytes > 0),
                wire_meta_json jsonb NOT NULL,
                financial_state text NOT NULL CHECK (financial_state IN (
                    'queued',
                    'claimed',
                    'receipt_recorded',
                    'not_sent',
                    'unknown_unresolved'
                )),
                consumer_state text NOT NULL CHECK (consumer_state IN (
                    'waiting',
                    'woken',
                    'consumed',
                    'superseded',
                    'cancelled'
                )),
                receipt_outcome text NULL,
                settled_at timestamptz NULL,
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                FOREIGN KEY (physical_call_id, logical_request_id) REFERENCES llm_provider_calls(physical_call_id, logical_request_id),
                UNIQUE (batch_id, logical_key)
            );

            CREATE INDEX prc_direct_batch_items_work_consumer_idx
                ON prc_direct_batch_items (work_id, consumer_state);

            CREATE INDEX prc_direct_batch_items_batch_financial_idx
                ON prc_direct_batch_items (batch_id, financial_state);

            CREATE TABLE prc_llm_billing_confirmations (
                id uuid PRIMARY KEY,
                source text NOT NULL CHECK (source IN ('openai_costs_api', 'billing_csv_export', 'gemini_billing_export')),
                provider text NOT NULL,
                account_id text NOT NULL,
                project_id text NULL,
                period_start timestamptz NOT NULL,
                period_end timestamptz NOT NULL,
                currency text NOT NULL,
                confirmed_micros bigint NOT NULL CHECK (confirmed_micros >= 0),
                import_version integer NOT NULL DEFAULT 1 CHECK (import_version >= 1),
                import_fingerprint char(64) NOT NULL,
                details_json jsonb NOT NULL DEFAULT '{}'::jsonb,
                confirmed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                CHECK (period_end > period_start)
            );

            CREATE UNIQUE INDEX prc_llm_billing_confirmations_dedup_unique
                ON prc_llm_billing_confirmations (
                    source,
                    provider,
                    account_id,
                    COALESCE(project_id, ''),
                    period_start,
                    period_end,
                    currency,
                    import_fingerprint
                );

            CREATE INDEX prc_llm_billing_confirmations_lookup_idx
                ON prc_llm_billing_confirmations (provider, account_id, period_start, period_end);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS prc_llm_billing_confirmations, prc_direct_batch_items, prc_direct_batches;
            SQL);
    }
};
