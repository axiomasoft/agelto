# Спецификация 05 — Стратегия тестирования, матрица сценариев `S1..S16` и верификация

Все проверки выполняются **детерминированно, без живых платных LLM API** (в Agelto — через изолированный стенд `agelto_core_test` и локальный HTTP fake-server; в AgentHub — через `cargo test` + PostgreSQL 17 + `mock_cli_harness.sh`).

---

## 1. Команды гейтов

### Agelto (`/home/vostrikov/projects/agelto/agelto`)
```bash
make core-test-up
make core-quality                                  # Pint + Larastan/PHPStan
make core-test-ai                                  # Все AI/LLM/Extraction/Publication тесты
make core-test-concurrency                         # Реальные PG barriers / locking / races
make core-test-network                             # Proxyma / Outbound / TLS trust
make core-test-regression                          # Полная регрессия (вкл. DomainLayoutTest, CoreKnowsNoDocumentTypeTest)
```
При изменениях миграций обязательно синхронизировать `tests/Support/ProcessCore/schema-inventory.json`. При изменении tracked contract fixtures — `make core-manifest-sync` и `tests/Fixtures/ProcessCore/runtime-inputs.json`.

### AgentHub (`/home/vostrikov/projects/packages/agenthub`)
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

---

## 2. Матрица обязательных приёмочных и негативных сценариев (`S1..S16`)

### Фаза 1 — Agelto (Candidate runs & Primary selection)
| ID | Сценарий | Ожидаемое поведение |
|---|---|---|
| **S1** | **Параллельные кандидаты завершаются в обратном порядке** | При основной смете A запущены кандидаты B и C; C завершается раньше B → оба материализованы в `prc_estimates`, основная смета всё ещё A, её `prc_ai_analyses` и `review_status` не тронуты. |
| **S2** | **Цикл переключений A → B → C → A** | Последовательные вызовы `selectPrimary()` меняют `published_analysis_run_id`, создают новые строки активации в `prc_ai_analyses` без нарушения триггера `superseded_at` и без дублирования строк `prc_estimates`; возврат к A сохраняет исходную верификацию A. |
| **S3** | **Двойной клик и конкурентный race promotion (ABA)** | Повтор `selectPrimary` с тем же `command_id` идемпотентен; конкурентный запрос с устаревшим `expected_selection_revision` (даже после A→B→A) получает `PrimarySelectionConflict`. |
| **S4** | **Смена `head_generation` / новой версии документа в полёте** | Пока кандидат B исполняется, на документ приходит новая версия (v2) → кандидат B не может принять/опубликовать результат на устаревшую версию; оплаченный receipt всё равно фиксируется в леджере. |
| **S5** | **Изоляция `AnalysisRequestRepository` для параллельных кандидатов** | Одновременные физические вызовы кандидатов B и C на одной `document_version_id` не конфликтуют по `linkLocked()` / `current()` и восстанавливаются строго в свои `run_id`. |
| **S6** | **Совместимость `EstimateResource` с legacy-сметами** | Смета со старым `analysis_id` (где `analysis_run_id IS NULL`) не исчезает из витрины при включённом фильтре «Только основные», если у версии нет `published_analysis_run_id`. |

### Фаза 2 — AgentHub (Catalog, Strict Pin, Unified Dialogue + Attachments API)
| ID | Сценарий | Ожидаемое поведение |
|---|---|---|
| **S7** | **Изоляция `GET /v1/catalog` по tenant и запрет утечек** | Клиент без scope `catalog:read` получает `403`; клиент A видит только разрешённые ему аккаунты и пересечённые `allowed_efforts`; в JSON отсутствуют `profile_dir`, `secret_ref`, чужие `tenant_id` и чужие квоты. |
| **S8** | **Строгий pin (`failover_policy = "none"`) при 429 и занятости** | Запрос с `target.account_id = acc_1, failover_policy = "none"`: при 429 на `acc_1` **не переключается** на `acc_2` и **не уходит** в HTTP-резерв; при возврате job в очередь и повторном захвате lease `requested_account_id` сохраняется неизменно. |
| **S9** | **Отказ на недопустимую пару `(model, effort)`** | Запрос с моделью вне `provider_models` / `account_model_policy` или с `reasoning_effort` вне `allowed_efforts` отклоняется `403/422` до постановки в очередь. |
| **S10** | **Единый `POST /v1/jobs` с `file_id` и изоляция tenant** | Загрузка файла через `POST /v1/files`, передача `attachments: [{file_id}]` в `POST /v1/jobs`: чужой `file_id` даёт `404`; собственный файл копируется в `uploads/<job_id>` до `202` и монтируется RO в `/workspace` даже после `DELETE /v1/files/{id}`. |
| **S11** | **Потеря ответа `202` + `GET /v1/jobs/by-idempotency/{key}`** | Повтор `POST /v1/jobs` с тем же `(Idempotency-Key, request_sha256)` возвращает исходный `job_id`, с другим хешем — `409 Conflict`; `GET /v1/jobs/by-idempotency/{key}` возвращает `job_id` и `status`. |
| **S12** | **Контрактные проверки 3 CLI (`agy`, `grok`, `codex`)** | 1) `agy` передаёт `--model`, `--effort`, `--json-schema /workspace/schema.json` и читает файл из `/workspace`.<br>2) `grok` с большой схемой (> 32 КиБ) не падает с ошибкой длины аргумента, а переключается в `post_validate` со схемой в `/workspace/schema.json` (либо `422` при `require_native_schema=true`).<br>3) `codex` читает контрольное значение из прикреплённого файла в `/workspace`, а `terminal_receipt` честно отдаёт `requested_model` и `reported_model = null`. |

### Фаза 3 — Мост Agelto ↔ AgentHub
| ID | Сценарий | Ожидаемое поведение |
|---|---|---|
| **S13** | **Устойчивость `AgentHubCatalogSynchronizer` и старых рецептов** | Ошибка HTTP 503 на sync не очищает `llm_execution_targets`; исчезнувшая при успешном sync цель помечается `is_available_for_new_runs = false`, но старый `AnalysisRun` с её `PinnedLlmContext` продолжает корректно восстанавливаться и сверяться. |
| **S14** | **Полный async-цикл с потерей `202` и `410 Gone` после TTL** | Fake AgentHub: тест обрыва на `202` → `by-idempotency` lookup восстанавливает `remote_job_id` без нового резерва; после `COMPLETED` сырой receipt сохраняется в `ReceiptStore` и переживает последующий `410 Gone` от Hub `/result`. |
| **S15** | **Общий `EstimateWriter` и честное покрытие** | Ответ `attached_document_dialogue` валидируется, пишет `prc_analysis_document_results` + `prc_estimates` с provenance v2 (`rows_expected = NULL`, заметка о непроверенном покрытии), не меняет `published_analysis_run_id`, доступен в сравнении и переключается в primary; невалидный JSON не создаёт частичную смету. |

### Фаза 4 — Мульти-ключи HTTP API в AgentHub
| ID | Сценарий | Ожидаемое поведение |
|---|---|---|
| **S16** | **Межпроектный лимит `api_accounts` и запрет скрытого paid fallback** | Два клиента одновременно упираются в лимит `max_concurrency` / `max_cost_usd` одного HTTP-ключа на Hub — лишний платный вызов не уходит; `terminal_receipt.attempts[]` содержит все попытки (включая failed); `subscription_quota`-задача никогда не проваливается в платный `api_account`. |
