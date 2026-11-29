# Спецификация 03 — Единый диалоговый API с вложениями (`POST /v1/jobs`) и строгий pinning в AgentHub

Эта спецификация унифицирует работу с текстом, структурированным JSON и вложенными файлами в **`axiomasoft/agenthub`** через единый контракт **«Диалог / Задача + вложения (`file_id`) + промпт + схема»**, устраняя разрыв между `/v1/chat/completions` и `/v1/documents/analyze`.

---

## 1. Единый жизненный цикл задачи в AgentHub

```text
[1] (Опционально) POST /v1/files  (multipart: file + purpose=user_data)  -> 201 {id: file_id, sha256}
[2] POST /v1/jobs                 (Header: Idempotency-Key: <K>)         -> 202 {job_id, status: "QUEUED"}  (при execution_mode=async)
                                                                         -> 200 {job_id, output, receipt}    (при execution_mode=sync)
                                                                         -> SSE progress -> 1 verified result (при execution_mode=sse)
[3] GET  /v1/jobs/{job_id}                                               -> метаданные + статус + usage
[4] GET  /v1/jobs/by-idempotency/{key}                                   -> восстановление job_id при потере ответа 202!
[5] GET  /v1/jobs/{job_id}/receipt                                       -> неизменяемая финансово-техническая квитанция (TTL 90d)
[6] GET  /v1/jobs/{job_id}/result                                        -> проверенный результат (TTL 24h)
[7] POST /v1/jobs/{job_id}/cancel                                        -> идемпотентная отмена
```

> **Обратная совместимость:** существующие `POST /v1/chat/completions`, `POST /v1/responses` и `POST /v1/documents/analyze` остаются работать поверх того же внутреннего `execution::submit()` и могут принимать `attachments` / `target` без поломки текущих тестов `phase6`.

---

## 2. Контракт `POST /v1/jobs`

Полная JSON Schema: [agenthub_job_request.v1.schema.json](../examples/schemas/agenthub_job_request.v1.schema.json).
Пример запроса: [job_submit_attached_estimate.json](../examples/api/job_submit_attached_estimate.json).

### 2.1. Поля запроса (`#[serde(deny_unknown_fields)]`)
- `messages`: непустой массив `{ "role": "system" | "developer" | "user" | "assistant", "content": string }`.
- `attachments` *(опционально, по умолчанию `[]`)*: массив `{ "file_id": "<uuid>", "role": "document" | "reference" }`:
  - Каждый `file_id` проверяется в `uploaded_files` по `(id, tenant_id, deleted_at IS NULL, expires_at > clock_timestamp())` и по `node_id`.
  - При `POST /v1/jobs` файлы копируются/жёстко линкуются в защищённый `uploads/<job_id>/` **до выдачи `202 Accepted`**, чтобы последующее истечение TTL в `/v1/files` не сломало уже принятую задачу!
  - Если `attachments` непуст — `execution::process()` автоматически запускает изолированный `ingest-worker` (`bwrap --unshare-net` + cgroup v2) и собирает неизменяемый RO `/workspace` (`raw/`, `normalized/`, `source_index.json`, `manifest.json`, `schema.json`, `task_instructions.md`).
  - Если `attachments` пуст — `ingest-worker` пропускается (быстрый путь для текстовых/оконных запросов), а сообщения + схема упаковываются в `/workspace/task_instructions.md` и `/workspace/schema.json`.
- `response_format` *(опционально)*:
  - `{ "type": "text" }`
  - `{ "type": "json_object" }`
  - `{ "type": "json_schema", "json_schema": { "name": "...", "strict": true|false, "schema": { ... } } }`
  - *Важно:* принимается `strict: true|false` (в отличие от прежнего `openai.rs`, который отвергал `strict`). Проверка схемы на запрет внешних `$ref` и `max_schema_bytes` сохраняется.
- `target` *(обязательно либо `pool/auto`)* — **строгий селектор исполнителя**:
  ```json
  {
    "account_id": "<uuid>",       // ровно одно из: account_id | route_id | pool_id
    "model": "gemini-4-neon",     // обязателен для account_id; сверяется с provider_models + account_model_policy
    "reasoning_effort": "high",   // проверяется на вхождение в effective allowed_efforts
    "failover_policy": "none"     // "none" (default для account_id) | "pool" | "pool_then_http"
  }
  ```
- `execution_mode`: `"async" | "sync" | "sse"` (по умолчанию `"async"` на `POST /v1/jobs`).
- `preset` *(опционально)*: slug пресета (если не задан — безопасный `agenthub-default` с `SandboxPolicy::DocRead` и без `enable_smeta_validator`).
- `max_repair_turns` *(опционально, `0..=2`, по умолчанию `0` при отсутствии пресета)*: позволяет Agelto отключить Hub-side repair (`0`) и полностью контролировать semantic reask самостоятельно.
- `allow_paid_fallback` *(опционально, `bool`, по умолчанию `false`)*: **отвязан** от `allow_external_egress`! Разрешает платный HTTP-фолбэк **только** если `failover_policy == "pool_then_http"` И `allow_paid_fallback == true` И `client.allow_external_egress == true`.
- `max_cost_usd` *(опционально, decimal-строка)*: не может превышать `client.max_cost_usd_per_job`; проверяется **до каждой физической попытки** (для Фазы 4).
- `previous_job_id` *(опционально, UUID)* и `session_id` *(опционально, string <= 128)*:
  - Если задан `previous_job_id`, Hub проверяет `(id, tenant_id, status = 'COMPLETED')` и прикрепляет в `/workspace/history/` предыдущий ход + наследование `attachments` (работает даже после завершения прежнего CLI-процесса!).

---

## 3. Неизменяемость `requested_target` и Fencing в PostgreSQL

**Критическая находка GPT-6.2-Astra:** сейчас колонка `execution_jobs.pinned_account_id` записывается при захвате `account_lease` и может очищаться при возврате задачи в очередь (`jobs.rs:257`, `lease.rs:217`). Использовать её для хранения клиентского выбора **НЕЛЬЗЯ**!

**Правильное разделение:**
1. В `execution_jobs` добавляются неизменяемые колонки (и включаются в `request_manifest.json` + `request_sha256`!):
   - `requested_account_id UUID NULL REFERENCES cli_accounts(id) ON DELETE RESTRICT` (в Ф4 — `REFERENCES accounts(id)`)
   - `requested_model TEXT NULL`
   - `requested_effort TEXT NULL`
   - `failover_policy TEXT NOT NULL DEFAULT 'none' CHECK (failover_policy IN ('none', 'pool', 'pool_then_http'))`
2. В `EligibilityMatrix::evaluate_candidate()` добавляется проверка:
   - если `job.routing_policy.requested_account_id == Some(id)` и `account.account_id != id` → `Err(PolicyDenyReason::AccountNotRequested)`.
   - если `failover_policy == FailoverPolicy::None`:
     - внутри `PoolTierProvider` запрещён перебор других аккаунтов при `429` или `AuthRequired`;
     - во внешнем `FallbackProvider` HTTP-эшелон **не добавляется вообще**!
3. В `lease::acquire_account_lease()` (SQL-транзакция `execution_jobs → cli_accounts`):
   - `AND (j.requested_account_id IS NULL OR j.requested_account_id = $account_id)` — защита на уровне БД!
   - Если `requested_account_id` в статусе `COOLDOWN`, `AUTH_EXPIRED` или `DISABLED` при `failover_policy = 'none'` → задача не уходит в другой аккаунт, а завершается явным `error_code` (`quota_exhausted` / `auth_required` / `route_unavailable`) либо ждёт освобождения слота до `deadline_at`, если аккаунт просто занят (`LeaseConflict` / `PoolBusy`).

---

## 4. Lookup по `Idempotency-Key` и `terminal_receipt`

### 4.1. `GET /v1/jobs/by-idempotency/{key}`
- Требует scope `jobs:read`.
- Ищет `SELECT ... FROM execution_jobs WHERE tenant_id = $1 AND idempotency_key = $2`.
- Возвращает `200 OK` с полным `job.metadata()` (включая `job_id`, `request_sha256`, `status`) либо `404 Not Found`.
- **Зачем нужен:** если Agelto отправил `POST /v1/jobs` с `Idempotency-Key = physical_call_id` и сеть оборвалась до получения `202`, Agelto делает read-only `GET /v1/jobs/by-idempotency/{physical_call_id}`:
  - Если `200` + `request_sha256` совпадает → сохраняет `remote_job_id` и продолжает штатный `Poll` (ноль повторного submit, ноль `provider_result_unknown`!).
  - Если `404` → доказано, что Hub задачу не принял (`not_sent` / `KnownRetryEligible`)!

### 4.2. `GET /v1/jobs/{id}/receipt` (долговременная финансово-техническая квитанция)
Схема: [agenthub_terminal_receipt.v1.schema.json](../examples/schemas/agenthub_terminal_receipt.v1.schema.json).
Пример: [job_terminal_receipt.json](../examples/api/job_terminal_receipt.json).
- Доступна **даже после очистки** `results/<job_id>` (т.е. когда `/result` уже возвращает `410 Gone` после 24h TTL, квитанция `/receipt` живёт весь `job_metadata_ttl_days = 90`!).
- Содержит:
  - `job_id`, `idempotency_key`, `request_sha256`, `status` (терминальный статус: `COMPLETED | FAILED | VALIDATION_FAILED | CANCELLED | UNKNOWN_OUTCOME`)
  - `actual_account_id`, `resolved_route`, `provider`, `requested_model`, `reported_model` (nullable для `codex`!), `requested_effort`
  - `billing_mode`: `"subscription_quota" | "metered_api"`
  - `cost_confirmed: bool`, `total_cost_usd` (decimal-строка), `usage` (`input_tokens`, `cached_read_tokens`, `output_tokens`, `reasoning_tokens`)
  - `result_sha256` (nullable при ошибке)
  - `attempts[]`: массив всех физических строк `execution_attempts` (`attempt_id`, `attempt_number`, `call_index`, `is_repair`, `account_id`, `dispatched_at`, `status`, `error_code`, `usage`, `cost_usd`, `duration_ms`).

### 4.3. Устранение старых несовместимостей wire-протокола (`openai.rs` / `execution.rs`)
- В `execution.rs`: убрать безусловное отбрасывание всех CLI-маршрутов при наличии `max_tokens` / `max_completion_tokens`. Вместо этого проверять capability `enforces_output_token_cap` цели: если цель CLI (не поддерживает жёсткий cap токенов на стороне CLI), то на `/v1/jobs` ограничение токенов либо не передаётся, либо при явном `strict_token_cap: true` возвращает `422 UnsupportedParameter` до запуска.
- В `/v1/chat/completions`: поддержать `response_format.json_schema.strict`, `max_completion_tokens`, `reasoning_effort` (верхнеуровневый alias к `agenthub.reasoning_effort`) и `agenthub.target` (единый с `POST /v1/jobs`), сохраняя строгую валидацию неизвестных полей.
