<?php

declare(strict_types=1);

use ControLlm\Database\SchemaSql;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Packman\Config\Data\TablePrefix;

return new class extends Migration
{
    public $withinTransaction = true;

    public function up(): void
    {
        $prefix = new TablePrefix('llm_');

        DB::unprepared(<<<'SQL'
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '15min';

-- Step 0: Fail-closed preconditions (local dev/test md5 verified against agelto & agelto_test; re-verify on prod before deploy).
DO $$
BEGIN
    IF md5(pg_get_functiondef('llm_request_identity_guard()'::regprocedure)) <> '7b5d1dc6b74eefdcc0bababaa9c25722' THEN
        RAISE EXCEPTION 'controllm adoption: guard_drift';
    END IF;

    IF 0 <> (
        SELECT count(*)
        FROM llm_provider_call_states s
        JOIN prc_analysis_llm_requests alr ON alr.physical_call_id = s.physical_call_id
        JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
        WHERE s.document_version_id IS NOT NULL
          AND ar.document_version_id IS NOT NULL
          AND s.document_version_id <> ar.document_version_id
    ) THEN
        RAISE EXCEPTION 'controllm adoption: scope_conflict';
    END IF;

    IF 0 <> (
        SELECT count(*)
        FROM (
            SELECT 1
            FROM llm_routing_policies
            GROUP BY document_type, purpose, complexity_tier, priority
            HAVING count(*) > 1
        ) d
    ) THEN
        RAISE EXCEPTION 'controllm adoption: policy_dupes';
    END IF;

    IF 0 <> (
        SELECT count(*)
        FROM llm_accounts
        WHERE billing_tier = 'free_noncommercial'
    ) THEN
        RAISE EXCEPTION 'controllm adoption: banned_tier';
    END IF;

    IF current_setting('server_version_num')::int < 150000 THEN
        RAISE EXCEPTION 'controllm adoption: pg_version';
    END IF;
END $$;

-- Step 1: Move prc_analysis_llm_requests onto its own host guard BEFORE replacing llm_request_identity_guard().
CREATE OR REPLACE FUNCTION prc_analysis_llm_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Financial provenance is immutable' USING ERRCODE = '23514';
    END IF;
    IF (to_jsonb(OLD) - 'recovery_active') IS DISTINCT FROM (to_jsonb(NEW) - 'recovery_active') THEN
        RAISE EXCEPTION 'Consumer linkage is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;

CREATE OR REPLACE TRIGGER prc_analysis_llm_identity
    BEFORE UPDATE OR DELETE ON prc_analysis_llm_requests
    FOR EACH ROW EXECUTE FUNCTION prc_analysis_llm_identity_guard();
SQL);

        DB::unprepared(SchemaSql::requestIdentityGuard($prefix));

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    IF (
        SELECT array_agg(c.relname || ':' || t.tgname || ':' || p.proname ORDER BY c.relname)
        FROM pg_trigger t
        JOIN pg_class c ON c.oid = t.tgrelid
        JOIN pg_proc p ON p.oid = t.tgfoid
        WHERE NOT t.tgisinternal
          AND p.proname IN ('llm_request_identity_guard', 'prc_analysis_llm_identity_guard')
    ) IS DISTINCT FROM ARRAY[
        'llm_budget_reservations:llm_reservation_immutable:llm_request_identity_guard',
        'llm_financial_actions:llm_financial_action_immutable:llm_request_identity_guard',
        'llm_provider_calls:llm_call_identity:llm_request_identity_guard',
        'llm_provider_requests:llm_request_identity:llm_request_identity_guard',
        'prc_analysis_llm_requests:prc_analysis_llm_identity:prc_analysis_llm_identity_guard'
    ] THEN
        RAISE EXCEPTION 'controllm adoption: trigger_map';
    END IF;
END $$;

-- Step 2: Idempotent additive columns/checks on llm_provider_calls & llm_accounts + parity constraint renames.
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'failure_code'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'failure_code'
              AND data_type = 'text' AND is_nullable = 'YES'
        ) THEN
            RAISE EXCEPTION 'controllm adoption: incompatible existing llm_provider_calls.failure_code';
        END IF;
    ELSE
        ALTER TABLE llm_provider_calls ADD COLUMN failure_code text NULL;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'timeout_phase'
    ) THEN
        IF NOT EXISTS (
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'timeout_phase'
              AND data_type = 'text' AND is_nullable = 'YES'
        ) THEN
            RAISE EXCEPTION 'controllm adoption: incompatible existing llm_provider_calls.timeout_phase';
        END IF;
    ELSE
        ALTER TABLE llm_provider_calls ADD COLUMN timeout_phase text NULL;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_provider_calls'::regclass AND conname = 'llm_provider_calls_failure_code_check'
    ) THEN
        ALTER TABLE llm_provider_calls
            ADD CONSTRAINT llm_provider_calls_failure_code_check
            CHECK (failure_code IS NULL OR failure_code ~ '^[a-z][a-z0-9_.]{0,63}$');
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_provider_calls'::regclass AND conname = 'llm_provider_calls_timeout_phase_check'
    ) THEN
        ALTER TABLE llm_provider_calls
            ADD CONSTRAINT llm_provider_calls_timeout_phase_check
            CHECK (timeout_phase IS NULL OR timeout_phase IN ('connect','tls','response','unknown'));
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_accounts'::regclass AND conname = 'llm_accounts_banned_tier_check'
    ) THEN
        ALTER TABLE llm_accounts
            ADD CONSTRAINT llm_accounts_banned_tier_check
            CHECK (billing_tier IS DISTINCT FROM 'free_noncommercial');
    END IF;
END $$;

ALTER TABLE llm_account_quota_snapshots
    RENAME CONSTRAINT llm_account_quota_snapshots_daily_budget_limit_micros_check TO llm_quota_snapshots_daily_limit_check;
ALTER TABLE llm_budget_periods
    RENAME CONSTRAINT llm_budget_periods_account_id_currency_period_start_period__key TO llm_budget_periods_acct_cur_win_uq;
ALTER TABLE llm_budget_reservations
    RENAME CONSTRAINT llm_budget_reservations_pricing_snapshot_schema_version_check TO llm_budget_res_pricing_ver_check;
ALTER TABLE llm_file_assets
    RENAME CONSTRAINT llm_file_assets_provider_id_account_id_api_surface_content__key TO llm_file_assets_identity_uq;
ALTER TABLE llm_context_caches
    RENAME CONSTRAINT llm_context_caches_provider_id_account_id_api_surface_model_key TO llm_context_caches_identity_uq;

-- Step 3: llm_routing_policies -> scope_key + criteria jsonb + revision + NULLS NOT DISTINCT unique.
ALTER TABLE llm_routing_policies
    ADD COLUMN criteria jsonb NOT NULL DEFAULT '{}'::jsonb,
    ADD COLUMN criteria_schema_version smallint NOT NULL DEFAULT 1,
    ADD COLUMN revision bigint NOT NULL DEFAULT 1;

UPDATE llm_routing_policies
SET criteria = jsonb_strip_nulls(jsonb_build_object(
    'min_pages', min_pages,
    'max_pages', max_pages,
    'requires_raw_pdf_vision', requires_raw_pdf_vision
));

DO $$
BEGIN
    IF 0 <> (
        SELECT count(*)
        FROM llm_routing_policies
        WHERE (criteria->>'min_pages')::int IS DISTINCT FROM min_pages
           OR (criteria->>'max_pages')::int IS DISTINCT FROM max_pages
           OR (criteria->>'requires_raw_pdf_vision')::boolean IS DISTINCT FROM requires_raw_pdf_vision
    ) THEN
        RAISE EXCEPTION 'controllm adoption: criteria_roundtrip';
    END IF;
END $$;

ALTER TABLE llm_routing_policies
    DROP COLUMN min_pages,
    DROP COLUMN max_pages,
    DROP COLUMN requires_raw_pdf_vision;

ALTER TABLE llm_routing_policies RENAME COLUMN document_type TO scope_key;
ALTER TABLE llm_routing_policies
    RENAME CONSTRAINT llm_routing_policies_document_type_check TO llm_routing_policies_scope_key_check;

ALTER TABLE llm_routing_policies
    ADD CONSTRAINT llm_routing_policies_criteria_schema_version_check CHECK (criteria_schema_version = 1),
    ADD CONSTRAINT llm_routing_policies_criteria_check CHECK (
        jsonb_typeof(criteria) = 'object'
        AND CASE WHEN criteria ? 'min_pages' THEN jsonb_typeof(criteria->'min_pages') = 'number' AND (criteria->>'min_pages') ~ '^[0-9]{1,9}$' ELSE true END
        AND CASE WHEN criteria ? 'max_pages' THEN jsonb_typeof(criteria->'max_pages') = 'number' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$' ELSE true END
        AND CASE WHEN criteria ? 'requires_raw_pdf_vision' THEN jsonb_typeof(criteria->'requires_raw_pdf_vision') = 'boolean' ELSE true END
        AND CASE WHEN (criteria->>'min_pages') ~ '^[0-9]{1,9}$' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$'
                 THEN (criteria->>'min_pages')::int <= (criteria->>'max_pages')::int ELSE true END
    );

DO $$
DECLARE
    v_uq_count int;
    v_uq_name text;
BEGIN
    SELECT count(*), min(conname)
    INTO v_uq_count, v_uq_name
    FROM pg_constraint
    WHERE conrelid = 'llm_routing_policies'::regclass AND contype = 'u';

    IF v_uq_count <> 1 THEN
        RAISE EXCEPTION 'controllm adoption: expected 1 unique constraint on llm_routing_policies, found %', v_uq_count;
    END IF;

    EXECUTE format('ALTER TABLE llm_routing_policies DROP CONSTRAINT %I', v_uq_name);
END $$;

ALTER TABLE llm_routing_policies
    ADD CONSTRAINT llm_routing_policies_scope_uq UNIQUE NULLS NOT DISTINCT (scope_key, purpose, complexity_tier, priority);
SQL);

        DB::unprepared(SchemaSql::routingPolicyRevision($prefix));

        DB::unprepared(<<<'SQL'
DO $$
BEGIN
    -- Baseline prod/dev indexdef verified on llm_routing_policies:
    --   llm_routing_policies_lookup_idx: btree (document_type, purpose, complexity_tier, is_active, priority) -> auto-renamed column to scope_key.
    IF (
        SELECT array_agg(indexname::text ORDER BY indexname)
        FROM pg_indexes
        WHERE schemaname = current_schema() AND tablename = 'llm_routing_policies'
    ) IS DISTINCT FROM ARRAY[
        'llm_routing_policies_lookup_idx',
        'llm_routing_policies_pkey',
        'llm_routing_policies_scope_uq'
    ] THEN
        RAISE EXCEPTION 'controllm adoption: policy_indexes';
    END IF;
END $$;

-- Step 4: llm_prompts -> scope_key.
ALTER TABLE llm_prompts RENAME COLUMN document_type TO scope_key;
ALTER TABLE llm_prompts
    RENAME CONSTRAINT llm_prompts_document_type_key_version_unique TO llm_prompts_scope_key_key_version_unique;

-- Step 5: llm_provider_call_states -> llm_call_scopes + historical spend scope backfill.
ALTER TABLE llm_provider_call_states RENAME TO llm_call_scopes;
ALTER TABLE llm_call_scopes RENAME CONSTRAINT llm_provider_call_states_pkey TO llm_call_scopes_pkey;
ALTER TABLE llm_call_scopes RENAME CONSTRAINT llm_provider_call_states_physical_call_id_foreign TO llm_call_scopes_physical_call_id_foreign;
ALTER INDEX llm_provider_call_states_expires_at_idx RENAME TO llm_call_scopes_expires_at_idx;
ALTER TABLE llm_call_scopes RENAME COLUMN gemini_interaction TO provider_state;
ALTER TABLE llm_call_scopes ADD COLUMN spend_scope_key text NULL;

UPDATE llm_call_scopes
SET spend_scope_key = 'doc_ver:' || document_version_id::text
WHERE document_version_id IS NOT NULL;

INSERT INTO llm_call_scopes (physical_call_id, spend_scope_key, created_at, updated_at)
SELECT alr.physical_call_id, 'doc_ver:' || ar.document_version_id::text, clock_timestamp(), clock_timestamp()
FROM prc_analysis_llm_requests alr
JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
WHERE ar.document_version_id IS NOT NULL
ON CONFLICT (physical_call_id) DO UPDATE
SET spend_scope_key = COALESCE(llm_call_scopes.spend_scope_key, EXCLUDED.spend_scope_key);

UPDATE llm_call_scopes
SET expires_at = NULL
WHERE provider_state IS NULL AND expires_at IS NOT NULL;

DELETE FROM llm_call_scopes
WHERE spend_scope_key IS NULL AND provider_state IS NULL;

DO $$
BEGIN
    IF 0 <> (
        WITH old AS (
            SELECT alr.physical_call_id, ar.document_version_id AS dv
            FROM prc_analysis_llm_requests alr
            JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
            WHERE ar.document_version_id IS NOT NULL
            UNION
            SELECT physical_call_id, document_version_id
            FROM llm_call_scopes
            WHERE document_version_id IS NOT NULL
        ),
        new AS (
            SELECT physical_call_id, substr(spend_scope_key, 9)::bigint AS dv
            FROM llm_call_scopes
            WHERE spend_scope_key LIKE 'doc\_ver:%'
        )
        SELECT count(*)
        FROM (
            (SELECT * FROM old EXCEPT SELECT * FROM new)
            UNION ALL
            (SELECT * FROM new EXCEPT SELECT * FROM old)
        ) x
    ) THEN
        RAISE EXCEPTION 'controllm adoption: scope_parity';
    END IF;
END $$;

ALTER TABLE llm_call_scopes DROP COLUMN document_version_id;

ALTER TABLE llm_call_scopes
    ALTER COLUMN expires_at TYPE timestamptz(6),
    ALTER COLUMN created_at TYPE timestamptz(6),
    ALTER COLUMN updated_at TYPE timestamptz(6);

CREATE INDEX llm_call_scopes_spend_scope_key_idx
    ON llm_call_scopes (spend_scope_key)
    WHERE spend_scope_key IS NOT NULL;

ALTER TABLE llm_call_scopes
    ADD CONSTRAINT llm_call_scopes_spend_scope_key_check
        CHECK (spend_scope_key IS NULL OR char_length(spend_scope_key) BETWEEN 1 AND 255),
    ADD CONSTRAINT llm_call_scopes_expiry_check
        CHECK (expires_at IS NULL OR provider_state IS NOT NULL);

ALTER TABLE llm_async_operations
    ALTER COLUMN operation_kind SET DEFAULT 'async_job';
SQL);

        DB::unprepared(SchemaSql::callScopeGuard($prefix));
    }

    public function down(): void
    {
        throw new LogicException('controllm adoption is irreversible: restore pg_dump');
    }
};
