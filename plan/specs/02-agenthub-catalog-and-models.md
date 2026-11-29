# Спецификация 02 — Каталог моделей/efforts и учётных записей в `axiomasoft/agenthub`

Эта спецификация определяет схему БД PostgreSQL 17, клиентский endpoint `GET /v1/catalog`, расширение `EligibilityMatrix` и контрактные требования к CLI-адаптерам (`agy 1.5.19`, `grok 1.0.92`, `codex 0.172.0`) внутри **`axiomasoft/agenthub`**.

---

## 1. Минимальная схема PostgreSQL в AgentHub

Эталонные DDL:
- Фаза 2: [examples/migrations/agenthub_0006_provider_models_and_policy.sql](../examples/migrations/agenthub_0006_provider_models_and_policy.sql)
- Фаза 4: [examples/migrations/agenthub_0007_api_accounts.sql](../examples/migrations/agenthub_0007_api_accounts.sql)

### 1.1. Таблица `provider_models` (Фаза 2)
Единый справочник доступных моделей и поддерживаемых `reasoning_effort` для каждого провайдера:
- `provider TEXT NOT NULL` — `agy | grok | codex | claude | gemini | openai | openai_compatible`
- `model_id TEXT NOT NULL` — точный идентификатор модели, передаваемый в CLI/API (например, `gemini-4-neon`, `gemini-4-argon`, `gemini-4-carbon`, `grok-4.7`, `gpt-6.2-astra`, `gpt-6.1-sol`, `gpt-6.1-tera`)
- `display_name TEXT NOT NULL` — человекочитаемое имя для UI (`Neon`, `Argon`, `Carbon`, `Grok 4.7`, `GPT-6.2 Astra`, `GPT-6.1 Tera`)
- `allowed_efforts TEXT[] NOT NULL DEFAULT '{}'` — допустимые значения из `{'low','medium','high','xhigh','max'}`; пустой массив означает отсутствие управляемого effort
- `default_effort TEXT NULL` — обязан входить в `allowed_efforts` (проверяется SQL `CHECK`: `default_effort IS NULL OR default_effort = ANY(allowed_efforts)`)
- `capabilities JSONB NOT NULL DEFAULT '{}'::jsonb` — структурированные возможности:
  ```json
  {
    "schema_mode": "native_file | native_inline | post_validate",
    "max_native_schema_bytes": 262144,
    "normalized_files": true,
    "raw_pdf_vision": false,
    "supports_attachments": true,
    "enforces_output_token_cap": false
  }
  ```
- `pricing JSONB NULL` — тарифы USD за 1M токенов (только для `metered_api`; `NULL` для CLI-подписок)
- `quota_group TEXT NOT NULL` — корзина квот для `account_quota_windows` (например, `gemini`, `claude_gpt`, `codex`, `grok`, `api`). **Заменяет текущее угадывание группы по подстроке имени модели в `execution.rs:936`!**
- `enabled BOOLEAN NOT NULL DEFAULT true`
- `sort_order INT NOT NULL DEFAULT 100`
- `updated_at TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()`
- `PRIMARY KEY (provider, model_id)`

### 1.2. Таблица `account_model_policy` (Фаза 2, опциональное сужение на аккаунт)
Позволяет сузить модели или efforts для конкретного аккаунта (например, подписка Plus не даёт `max` effort или определённую модель):
- `account_id UUID NOT NULL REFERENCES cli_accounts(id) ON DELETE CASCADE`
- `provider TEXT NOT NULL`
- `model_id TEXT NOT NULL`
- `allowed_efforts TEXT[] NULL` — если `NOT NULL`, пересекается с `provider_models.allowed_efforts` (может **только сужать**, никогда расширять!)
- `enabled BOOLEAN NOT NULL DEFAULT true`
- `PRIMARY KEY (account_id, provider, model_id)`
- `FOREIGN KEY (provider, model_id) REFERENCES provider_models(provider, model_id) ON DELETE CASCADE`

### 1.3. Таблицы `accounts` и `api_accounts` (Фаза 4 — мульти-ключи HTTP API)
Чтобы платные HTTP API-ключи (несколько ключей OpenAI, Gemini, OpenAI-compatible) не нуждались в фиктивном `profile_dir` и могли управляться через тот же каталог и `account_id`:
- Выносим общую идентичность и tenant/eligibility-политику в `accounts` (сохраняя все существующие UUID из `cli_accounts` без поломки FK!).
- `cli_accounts` хранит CLI-специфичные поля (`node_id`, `profile_dir`, `auth_generation`, `lease_generation`, `max_concurrency = 1`).
- `api_accounts` (`account_id UUID PRIMARY KEY REFERENCES accounts(id) ON DELETE CASCADE`, `adapter TEXT CHECK (adapter IN ('openai','gemini','openai_compatible'))`, `origin TEXT NOT NULL`, `secret_ref TEXT NOT NULL`, `max_concurrency INT NOT NULL DEFAULT 8`, `timeout_secs INT NOT NULL DEFAULT 180`).
- `execution_jobs` и `attempt_usage_log` ссылаются на `accounts(id)` — единый биллинг и аудит для CLI и API!

### 1.4. Монотонный счётчик ревизии каталога
Таблица `catalog_state(id INT PRIMARY KEY CHECK (id = 1), revision BIGINT NOT NULL DEFAULT 1, updated_at TIMESTAMPTZ NOT NULL)` (инкрементируется триггером или в каждой админской мутации `provider_models`, `cli_accounts`, `account_model_policy`, `api_accounts`). Позволяет клиентам делать быстрый check `revision` и атомарно применять полный снимок каталога.

---

## 2. Клиентский endpoint `GET /v1/catalog`

- **Авторизация:** стандартный клиентский Bearer-токен (`sk-agenthub-<key_id>.<secret>`) со scope **`catalog:read`** (админский токен `/admin/*` в Agelto **никогда не передаётся**!).
- **Фильтрация:** использует тот же `EligibilityMatrix`, что и исполнение! В выдачу попадают **только** аккаунты, разрешённые текущему `tenant_id` (`owner_tenant_id = tenant` ИЛИ `tenant IN allowed_tenants` ИЛИ `allow_shared_tenants AND contract_tier != personal_subscription`), с `enabled = true` моделями, не входящими в `denied_models` (и входящими в `allowed_models`, если список не пуст).
- **Вычисление `allowed_efforts`:** `provider_models.allowed_efforts ∩ account_model_policy.allowed_efforts ∩ [..=account.max_reasoning_effort]`.
- **Безопасность выдачи:** **ЗАПРЕЩЕНО** отдавать `profile_dir`, `secret_ref`, `owner_tenant_id`, чужие `allowed_tenants` и детальные показания квот чужих тенантов. Отдаются только `availability` (`ready | cooldown | auth_expired | disabled | busy`) и `cooldown_until`.
- **Эталонная JSON-схема и пример:** [agenthub_catalog.v1.schema.json](../examples/schemas/agenthub_catalog.v1.schema.json) и [catalog_response.json](../examples/api/catalog_response.json).

---

## 3. Админское управление каталогом в AgentHub

Расширяем `/admin/api/*` (плюс CLI `agenthub-server models ...` и конфиг `[[provider_models]]` для декларативного seed при старте):
- `GET /admin/api/models` — список всех `provider_models`
- `PUT /admin/api/models/{provider}/{model_id}` — идемпотентное создание/обновление модели (display_name, allowed_efforts, default_effort, capabilities, pricing, quota_group, enabled) + `revision++`
- `PUT /admin/api/accounts/{id}/models/{model_id}` — настройка `account_model_policy` + `revision++`
- В Фазе 4: `POST/GET/PATCH/DELETE /admin/api/api-accounts` для динамического управления HTTP API-ключами (с `secret_ref` и атомарным обновлением runtime-реестра без накопления старых имён маршрутов).

---

## 4. Проверенные CLI-контракты (`agy 1.5.19`, `grok 1.0.92`, `codex 0.172.0`)

На основе проверки реальных бинарников и `crates/agenthub-core/src/preset_compiler.rs`:

| Провайдер | Флаги модели/effort | Передача JSON Schema | Файлы вложения (`/workspace`) | Обязательное правило в Фазе 2 |
|---|---|---|---|---|
| **`agy`** | `--model <id>`, `--effort <e>` | `--json-schema /workspace/schema.json` (файл, без 32 КиБ лимита) | `--add-dir /workspace` (RO) | В `PresetCompiler` проверять точную пару `(model, effort)` по `provider_models`. Поддерживает `raw_pdf_vision: true`. |
| **`grok`** | `-m <id>`, `--reasoning-effort <e>` | `--json-schema <json-string>` (**строгий лимит <= 32 КиБ!**) | `--cwd /workspace` (RO) | Если `schema_bytes <= 32768`: передавать нативно (`schema_mode = "native_inline"`). Если `schema_bytes > 32768`: передавать схему через `/workspace/schema.json` + промпт и проверять ответ локально `ResponseValidator` (`schema_mode = "post_validate"`). Если клиент явно потребовал `require_native_schema: true` при размере > 32 КиБ — отказ `422` до запуска! |
| **`codex`** | Cold: `-m <id>`, `-c model_reasoning_effort="<e>"`<br>Warm: `turn/start {model, effort, outputSchema}` | Cold: `--output-schema /workspace/schema.json`, ответ в `/out/result.json` | `--sandbox read-only` (`/workspace` RO) | 1) В `doc_read` отключается shell tool — **обязательный smoke-тест Фазы 2** на реальном bundle: подтвердить, что `codex` читает контрольное значение из `/workspace/normalized/*` и `/workspace/raw/*`.<br>2) `codex.rs` не получает имя модели от CLI — в `CliInvokeOutput` и `terminal_receipt` разделить `requested_model` (always non-null) и `reported_model` (nullable для `codex`). |

---

## 5. Стартовый набор моделей для пилота (seed в Фазе 2)

Точные ID моделей привязаны к реальным CLI (при первом запуске в окружении владельца проверяются через `agy` / `grok models` / `codex` и при необходимости дополняются через `PUT /admin/api/models/...` или TOML):
- **`agy`:** `gemini-4-neon` (`Neon`), `gemini-4-argon` (`Argon`), `gemini-4-carbon` (`Carbon`), `gemini-4-hydrogen` (`Hydrogen`) — `allowed_efforts: ['low', 'medium', 'high']`, `quota_group: 'gemini'`.
- **`grok`:** `grok-4.7` (`Grok 4.7`), `grok-4.7-build-fast` (`Grok 4.7 Fast`), `grok-4.6` (`Grok 4.6`) — `allowed_efforts: ['low', 'medium', 'high']`, `quota_group: 'grok'`.
- **`codex`:** `gpt-6.2-astra` (`GPT-6.2 Astra`), `gpt-6.1-sol` (`GPT-6.1 Sol`), `gpt-6.1-tera` (`GPT-6.1 Tera`) — `allowed_efforts: ['low', 'medium', 'high', 'xhigh', 'max']`, `quota_group: 'codex'`.
