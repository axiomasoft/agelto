-- Эталон DDL для Фазы 4 (axiomasoft/agenthub): migrations/0007_accounts_and_api_accounts.sql
-- Выделяем общую таблицу accounts (сохраняя все существующие UUID cli_accounts)
-- и добавляем api_accounts для динамического управления несколькими OpenAI / Gemini / OpenAI-compatible ключами.

CREATE TABLE accounts (
    id                          UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    kind                        TEXT NOT NULL CHECK (kind IN ('cli', 'api')),
    provider                    TEXT NOT NULL CHECK (provider IN ('agy', 'grok', 'codex', 'claude', 'gemini', 'openai', 'openai_compatible')),
    contract_tier               TEXT NOT NULL CHECK (contract_tier IN ('personal_subscription', 'workspace_enterprise', 'api_key_paid', 'local_self_hosted')),
    label                       TEXT NOT NULL UNIQUE,
    status                      TEXT NOT NULL DEFAULT 'ACTIVE'
                                CHECK (status IN ('PENDING_AUTH', 'ACTIVE', 'COOLDOWN', 'AUTH_EXPIRED', 'DISABLED')),
    owner_tenant_id             UUID NULL,
    allowed_tenants             JSONB NOT NULL DEFAULT '[]'::jsonb,
    allow_shared_tenants        BOOLEAN NOT NULL DEFAULT false,
    allow_external_data_egress  BOOLEAN NOT NULL DEFAULT true,
    allowed_models              JSONB NOT NULL DEFAULT '[]'::jsonb,
    denied_models               JSONB NOT NULL DEFAULT '[]'::jsonb,
    cooldown_until              TIMESTAMPTZ NULL,
    created_at                  TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    updated_at                  TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

-- Переносим существующие CLI-аккаунты с сохранением их UUID.
INSERT INTO accounts (id, kind, provider, contract_tier, label, status, owner_tenant_id, allowed_tenants, allow_shared_tenants, allow_external_data_egress, allowed_models, denied_models, cooldown_until, created_at, updated_at)
SELECT id, 'cli', provider, contract_tier, email_label, status, owner_tenant_id, allowed_tenants, allow_shared_tenants, allow_external_data_egress, allowed_models, denied_models, cooldown_until, created_at, updated_at
FROM cli_accounts
ON CONFLICT (id) DO NOTHING;

ALTER TABLE cli_accounts
    ADD CONSTRAINT fk_cli_accounts_account FOREIGN KEY (id) REFERENCES accounts(id) ON DELETE CASCADE;

-- Динамические платные HTTP API-аккаунты (без фиктивного profile_dir!).
CREATE TABLE api_accounts (
    account_id                  UUID PRIMARY KEY REFERENCES accounts(id) ON DELETE CASCADE,
    adapter                     TEXT NOT NULL CHECK (adapter IN ('openai', 'gemini', 'openai_compatible')),
    origin                      TEXT NOT NULL CHECK (origin LIKE 'https://%' OR origin LIKE 'http://127.0.0.1%' OR origin LIKE 'http://localhost%'),
    secret_ref                  TEXT NOT NULL CHECK (secret_ref LIKE 'env:%' OR secret_ref LIKE 'file:%'),
    max_concurrency             INT NOT NULL DEFAULT 8 CHECK (max_concurrency BETWEEN 1 AND 256),
    timeout_secs                INT NOT NULL DEFAULT 180 CHECK (timeout_secs BETWEEN 5 AND 600),
    max_cost_usd_per_job        NUMERIC(12, 6) NOT NULL DEFAULT 5.000000 CHECK (max_cost_usd_per_job > 0),
    daily_budget_usd            NUMERIC(12, 6) NULL CHECK (daily_budget_usd IS NULL OR daily_budget_usd > 0),
    active_inflight             INT NOT NULL DEFAULT 0 CHECK (active_inflight >= 0 AND active_inflight <= max_concurrency),
    updated_at                  TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

-- Перепривязываем requested_account_id на общую таблицу accounts, чтобы POST /v1/jobs принимал и CLI, и API account_id.
ALTER TABLE execution_jobs
    DROP CONSTRAINT IF EXISTS execution_jobs_requested_account_id_fkey,
    ADD CONSTRAINT execution_jobs_requested_account_id_fkey
        FOREIGN KEY (requested_account_id) REFERENCES accounts(id) ON DELETE RESTRICT;
