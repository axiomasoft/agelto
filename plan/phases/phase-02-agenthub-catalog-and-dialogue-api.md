# Фаза 2 — Каталог моделей/efforts, строгий pin и единый диалоговый API (`POST /v1/jobs`) в `AgentHub`

- **Репозиторий:** `/home/vostrikov/projects/packages/agenthub` (предварительно синхронизировать с `origin/main`)
- **Исполнитель:** `codex -m gpt-6.2-astra` (`model_reasoning_effort = "high"`)
- **Независимые ревьюеры:** `Gemini 4 Neon` (`high`, `--mode plan`) **и** `Grok` (`high`, `--permission-mode plan`)
- **Цель фазы:** добавить в **`axiomasoft/agenthub`** БД-каталог моделей и `reasoning_effort` (для `agy`, `grok`, `codex` и остальных провайдеров), клиентский endpoint `GET /v1/catalog`, неизменяемый строгий выбор `(account_id, model, effort, failover_policy)`, единый диалоговый API `POST /v1/jobs` с вложениями `attachments: [{file_id}]` и `json_schema`, `GET /v1/jobs/by-idempotency/{key}` и долговременную квитанцию `GET /v1/jobs/{id}/receipt`.

**Опорные спецификации и примеры:**
- [specs/02-agenthub-catalog-and-models.md](../specs/02-agenthub-catalog-and-models.md)
- [specs/03-agenthub-dialogue-attachments-api.md](../specs/03-agenthub-dialogue-attachments-api.md)
- [specs/05-testing-and-verification.md](../specs/05-testing-and-verification.md) (сценарии `S7..S12`)
- [examples/migrations/agenthub_0006_provider_models_and_policy.sql](../examples/migrations/agenthub_0006_provider_models_and_policy.sql)
- [examples/schemas/agenthub_catalog.v1.schema.json](../examples/schemas/agenthub_catalog.v1.schema.json)
- [examples/schemas/agenthub_job_request.v1.schema.json](../examples/schemas/agenthub_job_request.v1.schema.json)
- [examples/schemas/agenthub_terminal_receipt.v1.schema.json](../examples/schemas/agenthub_terminal_receipt.v1.schema.json)
- [examples/rust/catalog_and_pinning_types.rs](../examples/rust/catalog_and_pinning_types.rs)

---

## Задачи фазы

1. **Миграция PostgreSQL 17 (`migrations/0006_provider_models_and_policy.sql`):**
   - Создать по эталону `examples/migrations/agenthub_0006_provider_models_and_policy.sql`:
     - `provider_models(provider, model_id PK, display_name, allowed_efforts, default_effort, capabilities, pricing, quota_group, enabled, sort_order, updated_at)` + стартовый seed для `agy` (`gemini-4-neon`, `gemini-4-argon`, `gemini-4-carbon`, `gemini-4-hydrogen`), `grok` (`grok-4.7`, `grok-4.7-build-fast`, `grok-4.6`), `codex` (`gpt-6.2-astra`, `gpt-6.1-sol`, `gpt-6.1-tera`);
     - `account_model_policy(account_id, provider, model_id PK, allowed_efforts, enabled)`;
     - `catalog_state(id=1, revision, updated_at)` с функцией инкремента;
     - неизменяемые колонки `requested_account_id`, `requested_model`, `requested_effort`, `failover_policy`, `previous_job_id`, `session_id`, `result_sha256` на `execution_jobs`;
     - `reported_model TEXT NULL` на `execution_attempts`.

2. **Доменное ядро (`agenthub-core`):**
   - `models.rs`: добавить `ProviderModel`, `ModelCapabilities`, `SchemaMode` (`NativeFile | NativeInline | PostValidate`), `TargetSelector` (`Account { account_id, model, reasoning_effort } | Route { route_id, model, reasoning_effort } | Pool { pool_id, model, reasoning_effort }`), `FailoverPolicy` (`None | Pool | PoolThenHttp`), `CatalogTarget`.
   - Расширить `RoutingPolicy`: добавить `requested_account_id: Option<AccountId>`, `failover_policy: FailoverPolicy`, строго отделить `allow_paid_fallback` от `allow_external_egress`!
   - `eligibility.rs`:
     - добавить `PolicyDenyReason::AccountNotRequested`, `PolicyDenyReason::EffortNotAllowed`;
     - проверять `requested_account_id` и точную допустимость пары `(model, effort)` по эффективному пересечению `provider_models ∩ account_model_policy`.
   - `preset_compiler.rs`:
     - разрешить явный выбор `(model, reasoning_effort)` из `TargetSelector` (с валидацией по каталогу);
     - для `grok`: если `schema_bytes > 32_768` — не передавать `--json-schema` в argv, а класть схему в `/workspace/schema.json` + инструкцию в `task_instructions.md` (`post_validate`), либо возвращать `DomainError::UnsupportedParameter` если клиент потребовал `require_native_schema = true`.

3. **Слой БД (`agenthub-db`):**
   - Новый модуль `crates/agenthub-db/src/catalog.rs`:
     - `list_tenant_catalog(pool, tenant_id, node_id)` — возвращает `(revision, Vec<CatalogTarget>)`, применяя те же правила tenant-доступа и пересечения `allowed_efforts` (без `profile_dir`, `secret_ref` и чужих квот);
     - `resolve_model_for_account(pool, account_id, model_id, effort)` — используется и на submit, и на dispatch;
     - CRUD для `provider_models` и `account_model_policy` с инкрементом `catalog_state.revision`.
   - `jobs.rs`:
     - сохранять `requested_account_id`, `requested_model`, `requested_effort`, `failover_policy`, `previous_job_id`, `session_id` при `create_job_idempotent()`;
     - добавить `find_by_idempotency_key(pool, tenant_id, key)`;
     - добавить `load_terminal_receipt(pool, tenant_id, job_id)` (читает `execution_jobs` + все строки `execution_attempts` независимо от `artifact_purged_at`!).
   - `lease.rs`:
     - в `acquire_account_lease()` проверять на уровне SQL `AND (j.requested_account_id IS NULL OR j.requested_account_id = $account_id)` — защита от перехвата чужим аккаунтом даже при возврате job в очередь!

4. **Раннеры и планировщик (`agenthub-runners`):**
   - `pool_tier.rs`: при `failover_policy == FailoverPolicy::None` полностью отключить перебор других аккаунтов внутри пула на 429/AuthRequired; пробрасывать `quota_group` из `provider_models` вместо строковой эвристики в `execution.rs:936`.
   - `codex.rs` и `types.rs`: разделить `requested_model: String` и `reported_model: Option<String>` (у `codex` `reported_model = None`, пока CLI сам не вернёт имя модели; у `agy` и `grok` заполняется из JSON-ответа).
   - `orchestrator.rs`: при `failover_policy != FailoverPolicy::PoolThenHttp || !allow_paid_fallback` вообще не добавлять `HttpFallbackTier` в per-job `FallbackProvider`.

5. **HTTP API сервера (`agenthub-server`):**
   - `routes/catalog.rs` — `GET /v1/catalog` (scope `catalog:read`), ответ строго по `agenthub_catalog.v1.schema.json`.
   - `routes/jobs.rs`:
     - `POST /v1/jobs` (scopes `chat:write`, а при непустых `attachments` также `files:read` или `documents:analyze`):
       - принимает `messages`, `attachments: [{file_id, role}]`, `response_format` (включая `strict: true|false`), `target`, `execution_mode` (`async | sync | sse`), `preset`, `max_repair_turns`, `allow_paid_fallback`, `max_cost_usd`, `previous_job_id`, `session_id`;
       - копирует/линкирует валидированные `uploaded_files` (с проверкой `tenant_id`, `expires_at`, `deleted_at`) в `uploads/<job_id>/` **до выдачи `202 Accepted`**;
       - при наличии `previous_job_id` проверяет `(id, tenant_id, status = 'COMPLETED')` и фиксирует историю/вложения в manifest;
       - в `request_sha256` входят роли/сообщения, SHA-256 вложений, схема, `target`, `previous_job_id`;
     - `GET /v1/jobs/by-idempotency/{key}` (scope `jobs:read`);
     - `GET /v1/jobs/{id}/receipt` (scope `jobs:read`, работает и после `artifact_purged_at IS NOT NULL`).
   - `routes/openai.rs` & `execution.rs`:
     - убрать безусловное исключение CLI при `max_tokens` (проверять capability `enforces_output_token_cap`);
     - принять `strict` в `response_format.json_schema` и `max_completion_tokens`.
   - `routes/admin.rs`: `GET /admin/api/models`, `PUT /admin/api/models/{provider}/{model_id}`, `PUT /admin/api/accounts/{id}/models/{model_id}`.

6. **Тесты (`S7..S12`):**
   - Интеграционные тесты PostgreSQL: `catalog`, строгий `requested_account_id` в `acquire_account_lease`, `by-idempotency`, `terminal_receipt` после очистки артефакта.
   - E2E-тесты `agenthub-server`: `S7..S11` (вкл. удаление файла `/v1/files/{id}` после `202` — задача всё равно видит свой snapshot!).
   - Контрактные тесты CLI (`S12`): `agy`, `grok` (схема <= 32 КиБ и > 32 КиБ), `codex` (контрольное чтение файла из `/workspace` и `reported_model = null`).

---

## Гейт приёмки Фазы 2

```bash
cargo fmt --all --check
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace --locked --exclude agenthub-db
cargo test -p agenthub-db --lib --locked
TEST_DATABASE_URL=postgres://agenthub:password@127.0.0.1:5432/agenthub_test \
  cargo test -p agenthub-db --test postgres_integration --locked
TEST_DATABASE_URL=postgres://agenthub:password@127.0.0.1:5432/agenthub_test \
  cargo test -p agenthub-server --test phase6 --locked -- --include-ignored --test-threads=1
```
- Все проверки выходят с `exit 0` и 0 предупреждений.
- Получен вердикт `APPROVED` от **Gemini 4 Neon** и **Grok** (read-only ревью).
