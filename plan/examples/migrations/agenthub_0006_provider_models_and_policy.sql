-- Эталон DDL для Фазы 2 (axiomasoft/agenthub): migrations/0006_provider_models_and_policy.sql
-- Каталог моделей и допустимых reasoning efforts, сужение политик на аккаунт,
-- ревизия каталога, неизменяемый клиентский pin (отдельно от внутреннего pinned_account_id)
-- и разделение requested_model / reported_model.

CREATE TABLE provider_models (
    provider            TEXT NOT NULL
                        CHECK (provider IN ('agy', 'grok', 'codex', 'claude', 'gemini', 'openai', 'openai_compatible')),
    model_id            TEXT NOT NULL CHECK (length(trim(model_id)) > 0 AND left(model_id, 1) <> '-'),
    display_name        TEXT NOT NULL CHECK (length(trim(display_name)) > 0),
    allowed_efforts     TEXT[] NOT NULL DEFAULT '{}'
                        CHECK (allowed_efforts <@ ARRAY['low', 'medium', 'high', 'xhigh', 'max']::text[]),
    default_effort      TEXT NULL
                        CHECK (default_effort IS NULL OR default_effort = ANY(allowed_efforts)),
    capabilities        JSONB NOT NULL DEFAULT '{}'::jsonb,
    pricing             JSONB NULL,
    quota_group         TEXT NOT NULL CHECK (length(trim(quota_group)) > 0),
    enabled             BOOLEAN NOT NULL DEFAULT true,
    sort_order          INT NOT NULL DEFAULT 100,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (provider, model_id)
);

CREATE TABLE account_model_policy (
    account_id          UUID NOT NULL REFERENCES cli_accounts(id) ON DELETE CASCADE,
    provider            TEXT NOT NULL,
    model_id            TEXT NOT NULL,
    allowed_efforts     TEXT[] NULL
                        CHECK (allowed_efforts IS NULL OR allowed_efforts <@ ARRAY['low', 'medium', 'high', 'xhigh', 'max']::text[]),
    enabled             BOOLEAN NOT NULL DEFAULT true,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, provider, model_id),
    FOREIGN KEY (provider, model_id) REFERENCES provider_models(provider, model_id) ON DELETE CASCADE
);

-- Монотонный счётчик ревизии клиентского каталога (GET /v1/catalog).
CREATE TABLE catalog_state (
    id                  INT PRIMARY KEY CHECK (id = 1),
    revision            BIGINT NOT NULL DEFAULT 1 CHECK (revision >= 1),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
);

INSERT INTO catalog_state (id, revision) VALUES (1, 1) ON CONFLICT (id) DO NOTHING;

-- Неизменяемый клиентский выбор цели на execution_jobs (НЕ путать с внутренним lease pinned_account_id!).
ALTER TABLE execution_jobs
    ADD COLUMN requested_account_id UUID NULL REFERENCES cli_accounts(id) ON DELETE RESTRICT,
    ADD COLUMN requested_model      TEXT NULL,
    ADD COLUMN requested_effort     TEXT NULL
               CHECK (requested_effort IS NULL OR requested_effort IN ('low', 'medium', 'high', 'xhigh', 'max')),
    ADD COLUMN failover_policy      TEXT NOT NULL DEFAULT 'none'
               CHECK (failover_policy IN ('none', 'pool', 'pool_then_http')),
    ADD COLUMN previous_job_id      UUID NULL REFERENCES execution_jobs(id) ON DELETE RESTRICT,
    ADD COLUMN session_id           TEXT NULL CHECK (session_id IS NULL OR length(session_id) <= 128),
    ADD COLUMN result_sha256        TEXT NULL;

CREATE INDEX idx_execution_jobs_session
    ON execution_jobs (tenant_id, session_id, created_at DESC)
    WHERE session_id IS NOT NULL;

-- Разделяем запрошенную модель и фактически сообщённую CLI (для codex reported_model может быть NULL).
ALTER TABLE execution_attempts
    ADD COLUMN reported_model       TEXT NULL;

-- Стартовый seed пилотных моделей (Antigravity, Grok, Codex).
INSERT INTO provider_models (provider, model_id, display_name, allowed_efforts, default_effort, capabilities, quota_group, sort_order) VALUES
    ('agy',   'gemini-4-neon',       'Neon',          ARRAY['low','medium','high'],                   'high',   '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":true,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'gemini', 10),
    ('agy',   'gemini-4-argon',      'Argon',         ARRAY['low','medium','high'],                   'medium', '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":true,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'gemini', 20),
    ('agy',   'gemini-4-carbon',     'Carbon',        ARRAY['low','medium','high'],                   'medium', '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":true,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'gemini', 30),
    ('agy',   'gemini-4-hydrogen',   'Hydrogen',      ARRAY['low','medium','high'],                   'medium', '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":true,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'gemini', 40),
    ('grok',  'grok-4.7',            'Grok 4.7',      ARRAY['low','medium','high'],                   'high',   '{"schema_mode":"native_inline","max_native_schema_bytes":32768,"fallback_schema_mode":"post_validate","normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'grok',   10),
    ('grok',  'grok-4.7-build-fast', 'Grok 4.7 Fast', ARRAY['low','medium','high'],                   'medium', '{"schema_mode":"native_inline","max_native_schema_bytes":32768,"fallback_schema_mode":"post_validate","normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'grok',   20),
    ('grok',  'grok-4.6',            'Grok 4.6',      ARRAY['low','medium','high'],                   'medium', '{"schema_mode":"native_inline","max_native_schema_bytes":32768,"fallback_schema_mode":"post_validate","normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'grok',   30),
    ('codex', 'gpt-6.2-astra',       'GPT-6.2 Astra', ARRAY['low','medium','high','xhigh','max'],     'high',   '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'codex',  10),
    ('codex', 'gpt-6.1-sol',         'GPT-6.1 Sol',   ARRAY['low','medium','high','xhigh'],           'high',   '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'codex',  20),
    ('codex', 'gpt-6.1-tera',        'GPT-6.1 Tera',  ARRAY['low','medium','high','xhigh'],           'high',   '{"schema_mode":"native_file","max_native_schema_bytes":262144,"normalized_files":true,"raw_pdf_vision":false,"supports_attachments":true,"enforces_output_token_cap":false}'::jsonb, 'codex',  30)
ON CONFLICT (provider, model_id) DO NOTHING;
