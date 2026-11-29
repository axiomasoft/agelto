# Спецификация 04 — Мост Agelto ↔ AgentHub, финансовый леджер и общий `EstimateWriter`

Эта спецификация описывает интеграцию **Agelto** с **AgentHub** (Фаза 3) без нарушения инвариантов `RequestLedger`, `AnalysisProviderSendGate`, `Proxyma`, `ReceiptStore` и без дублирования логики записи смет.

---

## 1. Конфигурация, кэш каталога и `PinnedLlmContext`

Эталонный DDL: [examples/migrations/agelto_02_llm_execution_targets_and_async.sql](../examples/migrations/agelto_02_llm_execution_targets_and_async.sql).

### 1.1. Конфигурация `config/llm.php` (опциональная секция `agenthub`)
```php
'agenthub' => [
    'enabled' => (bool) env('AGENTHUB_ENABLED', false),
    'connections' => [
        'default' => [
            'origin' => env('AGENTHUB_BASE_URL', ''),
            'credential_key' => 'agenthub_default',
            'budget_account' => env('AGENTHUB_BUDGET_ACCOUNT', 'agenthub-default'),
            'request_timeout_seconds' => (int) env('AGENTHUB_REQUEST_TIMEOUT', 60),
            'poll_interval_seconds' => (int) env('AGENTHUB_POLL_INTERVAL', 5),
            'max_wait_seconds' => (int) env('AGENTHUB_MAX_WAIT_SECONDS', 540),
        ],
    ],
],
```
В `config('llm.credentials')` добавляется `'agenthub_default' => env('AGENTHUB_CLIENT_TOKEN', '')`.
- При `AGENTHUB_ENABLED=false` (или пустом токене) Agelto работает 100% автономно на локальных ENV-профилях (`gemini` / `openai` / `openai_compatible`).

### 1.2. Отношение к `llm_providers` и `llm_budget_accounts`
- **`llm_providers`:** ровно **одна** активная запись с `code = 'agenthub'`, `driver = 'agenthub'`. Отдельные записи на каждую модель или CLI-провайдера (`agy`, `grok`, `codex`) сюда **не** добавляются — это атрибуты удалённой цели!
- **`llm_budget_accounts`:** локальный бюджетный счёт на соединение (например, `agenthub-default`, `currency = 'USD'`) с явно открытым периодом (через `process:sync-analysis` или отдельную команду `llm:agenthub:provision`). **Синхронизация каталога сама по себе никогда не открывает бюджет и не создаёт `llm_budget_periods`!**
- **Нулевая добавочная стоимость для CLI-подписок:** для целей с `billing_mode = 'subscription_quota'` и `failover_policy = 'none'` допускается `PricingSnapshot` с `upperBound = 0` (`bound_evidence = 'agenthub:subscription_quota:strict'`), тогда как для `billing_mode = 'metered_api'` (Фаза 4) обязательна доказуемо положительная верхняя граница всей job!

### 1.3. Таблица кэша `llm_execution_targets` и синхронизация
- Уникальный ключ: `(connection_id, remote_account_id, model_id)`.
- Хранит: `remote_kind` (`cli | api`), `remote_provider` (`agy | grok | codex | claude | gemini | openai | openai_compatible`), `account_label`, `display_name`, `allowed_efforts` (jsonb), `default_effort`, `capabilities` (jsonb), `pricing` (jsonb nullable), `quota_group`, `billing_mode`, `availability`, `cooldown_until`, `catalog_revision`, `synced_at`, `is_available_for_new_runs` (`bool`), `locally_enabled` (`bool`).
- **Инвариант `AgentHubCatalogSynchronizer`:**
  1. Делает `GET /v1/catalog` вне транзакции (через `SourceTlsTrust` / `Proxyma`).
  2. При сетевой ошибке или HTTP != 200 **НЕ очищает** таблицу (оставляет прежний кэш и фиксирует ошибку синхронизации).
  3. При успешном получении полного снимка с `revision`: в одной транзакции делает upsert пришедших целей и ставит `is_available_for_new_runs = false` всем целям этого `connection_id`, которые исчезли из снимка (записи **не удаляются**, чтобы сохранялась история!).

### 1.4. `PinnedLlmContext` и восстановление старых прогонов
- Как заполняется `PinnedLlmContext` при создании candidate run для цели AgentHub:
  - `provider = 'agenthub'`
  - `account = 'agenthub-default'` *(локальный `llm_budget_accounts.account_id`)*
  - `apiVersion = 'v1'`
  - `model = '<точное model_id, напр. gemini-4-neon>'`
  - `routePolicyVersion = 'agenthub/catalog:<revision>'`
  - `options = ['connection_id' => 'default', 'remote_account_id' => '<uuid>', 'remote_provider' => 'agy', 'billing_mode' => 'subscription_quota', 'failover_policy' => 'none', 'input_mode' => 'attached_document_dialogue']`
  - `thinking = ['effort' => 'high']`
- **`AnalysisProviderConnections::for(PinnedLlmContext $context)`:**
  - Если `$context->provider === 'agenthub'`: не ищет хеш всего `PinnedLlmContext` в boot-time массиве! Вместо этого находит стабильную конфигурацию соединения по `$context->options['connection_id']`, динамически собирает `AnalysisProviderConnection` с привязанным `PricingSnapshot` и читает секрет (`credential_key`) в момент обращения.
  - **Результат:** изменение или обновление каталога AgentHub **никогда** не ломает восстановление или чтение вчерашнего `AnalysisRun`! Если удалённый аккаунт отозван, новая отправка получит явный отказ от Hub, а уже отправленная job останется доступной для poll/сверки по `job_id`.

---

## 2. Async-протокол `Submit → 202 → Poll / Lookup → ReceiptStore`

### 2.1. Почему нельзя передавать `202 Accepted` в `RequestLedger::capture()`
`RequestLedger::capture()` финализирует физический вызов `llm_provider_calls` и запечатывает неизменяемую квитанцию (`receipt_state = 'verified'`). Но `202 Accepted` — это лишь подтверждение постановки в очередь Hub, а не результат!

### 2.2. Таблица `llm_async_operations`
Хранит промежуточное состояние асинхронной операции до получения терминального `terminal_receipt`:
- `physical_call_id UUID PRIMARY KEY REFERENCES llm_provider_calls(physical_call_id)`
- `connection_id TEXT NOT NULL`
- `idempotency_key TEXT NOT NULL UNIQUE` (`= physical_call_id`)
- `request_sha256 BYTEA NOT NULL`
- `remote_file_id UUID NULL` *(загруженный через `POST /v1/files` файл сметы)*
- `remote_job_id UUID NULL` *(заполняется при получении `202` или при `by-idempotency` lookup)*
- `remote_status TEXT NOT NULL` (`uploading | submitted | queued | ingesting | running | validating | repairing | completed | failed | cancelled | unknown_outcome`)
- `next_poll_at TIMESTAMPTZ NOT NULL`
- `deadline_at TIMESTAMPTZ NOT NULL`
- `poll_attempts INT NOT NULL DEFAULT 0`
- `updated_at TIMESTAMPTZ NOT NULL`

### 2.3. Машина состояний `AttachedDocumentExtractionHandler` (владелец — `SubjectKind::AnalysisRun`)
Каждый шаг исполняется в коротком slice Process Core, **освобождая Horizon-воркер между опросами** (через `StageDeferred` + долговечную запись в `llm_async_operations` и ссылку в `WorkCheckpointEnvelope`):

1. **Шаг A — Upload файла при отсутствии сохранённого `file_id`:**
   - Читает исходный файл документа (`prc_document_blobs`) вне SQL-транзакции.
   - Шлёт `POST /v1/files` через `Proxyma` (служебная сетевая операция с `SourceTlsTrust`).
   - Сохраняет `file_id` и SHA-256 исходного blob в checkpoint под текущей lease, затем переходит к Шагу B.
2. **Шаг B — Authorize + Joint Claim + Submit (`POST /v1/jobs`):**
   - Под каноническими locks через `AnalysisCallCoordinator::authorize()` создаётся `physical_call_id` (= `Idempotency-Key`) и резерв бюджета.
   - Через `AnalysisProviderSendGate::claimSend()` атомарно фиксируется financial + network claim.
   - Вне транзакции уходит `POST /v1/jobs` (`execution_mode = "async"`, `attachments: [{file_id}]`, каноническая схема сметы Agelto, `target: {account_id, model, reasoning_effort, failover_policy: "none"}`).
   - При **`202 Accepted`**: пишется `llm_async_operations.remote_job_id`, work возвращается как `StageDeferred(WaitingRemoteJob, now + 5s)` — воркер освобождается!
   - При **обрыве сети / таймауте до получения `202`**: `remote_job_id` остаётся `NULL`, work переходит в `RecoveryReconciler` / следующий тик, который вызывает **`GET /v1/jobs/by-idempotency/{physical_call_id}`** на том же Hub:
     - `200 OK` + совпадение `request_sha256` → записываем `remote_job_id`, продолжаем Шаг C!
     - `404 Not Found` → регистрация может ещё продолжаться. Сохраняем исходный резерв и опрашиваем тот же ключ до подтверждения исхода.
3. **Шаг C — Poll (`GET /v1/jobs/{remote_job_id}`):**
   - Выполняется с backoff + jitter (`5s → 10s → 15s`) до `deadline_at`.
   - Пока статус нетерминальный (`QUEUED | INGESTING | RUNNING | VALIDATING | REPAIRING`) → обновляем `remote_status` и возвращаем `StageDeferred`.
   - При терминальном статусе (`COMPLETED | FAILED | VALIDATION_FAILED | CANCELLED | UNKNOWN_OUTCOME`):
     - Забираем `GET /v1/jobs/{remote_job_id}/receipt` (обязательно!).
     - Для актуального разбора при `COMPLETED` запрашиваем `GET /v1/jobs/{remote_job_id}/result` и сверяем SHA-256 точных байтов `raw_output` с `receipt.result_sha256`. Поздний подтверждённый результат возобновляет разбор. Для отменённой или вытесненной работы достаточно финансовой сверки.
     - Собираем канонический raw receipt JSON (`{receipt, result}`), сохраняем его в **`ReceiptStore::put()`** (переживает 24h TTL результата в Hub!), затем в короткой транзакции вызываем **`RequestRepository::acceptReceiptLocked()`** (урегулирование `llm_budget_reservations` по `receipt.total_cost_usd` и `receipt.cost_confirmed`!).
     - Если статус `UNKNOWN_OUTCOME` (Hub↔provider неизвестен) → резерв остаётся удержанным, work переходит в `blocked(provider_result_unknown)`.
4. **Шаг D — Валидация и сохранение `prc_analysis_document_results`:**
   - Декодируем JSON-ответ через `CanonicalSchemaValidator` + доменный валидатор смет (ordinals, уникальность строк, принадлежность секций/ресурсов, дерево итогов без циклов, `decimal`-строки, координаты источника, арифметика вычислимых сумм с допуском рецепта).
   - При нарушении схемы или арифметики → `blocked(ai_response_invalid)` (частичная смета **не создаётся**!).
   - При валидной структуре → записываем неизменяемую строку в `prc_analysis_document_results(analysis_run_id PK, physical_call_id, remote_job_id, source_blob_sha256, canonical_payload jsonb, output_hash bytea, validation_summary jsonb, coverage_verified boolean)` и переводим run на стадию `Publication` (`PublicationInput`)!

---

## 3. Общий `EstimateWriter` и Provenance v2

Чтобы `windowed_structured` и `attached_document_dialogue` не дублировали запись в 6 таблиц смет:
1. Выносим из `PublicationRepository::storeEstimate()` класс **`App\Services\Procurement\Extraction\Publication\EstimateWriter`**, принимающий единый неизменяемый DTO `CanonicalEstimateDocument`:
   - `analysisRunId`, `documentVersionId`, `procurementId`, `platformId`, `ordinal`, `currency`, `estimateNumber`, `passport`, `rowsExpected` (`?int`), `validationStatus`, `validationNotes`, `sections`, `workTypes`, `items` (с ресурсами), `totals` (плоское дерево `node_id`/`parent_id`), `provenanceBuilder`.
2. **Расширение `analysis_provenance_schema_version` (`1` или `2`)** на 5 таблицах (`prc_estimates`, `prc_estimate_items`, `prc_estimate_sections`, `prc_estimate_resources`, `prc_estimate_totals`):
   - **v1 (текущий оконный режим — без изменений):** `{analysis_run_id, document_version_id, recipe_hash, representation_hash, chunk_ids, source_anchor}`.
   - **v2 (диалог с прикреплённым файлом):** `{analysis_run_id, document_version_id, recipe_hash, source_blob_sha256, remote_job_id, output_hash, source_location}` (где `source_location` — лист/ячейка, страница/строка или XML-путь).
3. **Разделение структурной валидности и доказанной полноты:**
   - В оконном режиме (`windowed_structured`) как и раньше `EstimatePublisher` проверяет `coverage_manifest` подготовки и ставит `rows_expected` + `validation_status = 'valid'`.
   - В режиме `attached_document_dialogue`, если независимого подсчёта строк по файлу нет: `rows_expected = NULL`, `validation_status = 'valid_unverified_coverage'` (или `'valid'` с явной заметкой в `validation_notes`: `"Полнота покрытия не подтверждена независимым манифестом"`). В UI сравнения это подсвечивается бейджем, но оператор свободно может выбрать эту смету основной.
