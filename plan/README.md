# План реализации: мульти-разбор смет в Agelto и единый шлюз моделей/агентов `AgentHub`

Этот каталог содержит **полностью самодостаточный, пофазный план реализации** параллельного экспериментального переразбора смет разными ИИ-моделями и CLI-агентами в **Agelto**, ручного выбора основной сметы и интеграции с **`axiomasoft/agenthub`** (единый каталог моделей/efforts, строгий выбор исполнителя, диалоговый API с вложениями `file_id`, а в Фазе 4 — дополнительные HTTP API-ключи).

> **Архитектурный консенсус:** совместно проработано и согласовано с **GPT-6.2-Astra** (2 раунда ревью) и подтверждено независимым ревью.
> **Без нового репозитория:** Agelto сохраняет существующий `config/llm.php` (ENV) как автономный базовый режим; всё расширенное (CLI-учётки `agy`, `grok`, `codex`, `claude`, `gemini`, каталог моделей/efforts и доп. API-ключи) живёт в **`axiomasoft/agenthub`**. При появлении второго Laravel-потребителя тонкий клиент из Agelto выносится в `agenthub/packages/laravel`.

---

## 1. Железные правила для исполнителей (не нарушать ни в одной фазе)

1. **Дефолтный пайплайн Agelto не ломаем:** автоматический разбор через `config/llm.php` (`AnalysisProviderConnections::preferred()`) и автоматическая публикация `run_role = 'default'` продолжают работать точно так же, как до этого плана, в том числе при полностью отключённом AgentHub.
2. **Один источник истины для «Основной сметы»:** единственным указателем основной сметы версии документа является `prc_document_versions.published_analysis_run_id`. Запрещено добавлять дублирующий булев флаг `is_primary` на `prc_estimates` — статус primary выводится из `published_analysis_run_id`.
3. **Изоляция кандидатов:** запуск `run_role = 'candidate'` **НИКОГДА** не меняет `prc_document_versions.current_analysis_run_id`, `analysis_generation`, `published_analysis_run_id` и не вытесняет активную строку `prc_ai_analyses` (и её `review_status`). Кандидаты могут выполняться параллельно на одной версии документа и материализуют свои неизменяемые комплекты `prc_estimates` независимо от порядка завершения.
4. **Канонический порядок блокировок и zero-I/O в транзакциях (Agelto):**
   - Process prefix: `prc_control_scopes` → `prc_documents` → `prc_document_versions` → `prc_analysis_runs` → `prc_analysis_windows` → `prc_operation_intents` → `prc_process_work` / `prc_process_attempts`.
   - LLM ledger: `llm_budget_accounts` → `llm_budget_periods` → `llm_provider_requests` → `llm_provider_calls` → `llm_file_assets` / `llm_context_caches`.
   - Никаких HTTP-запросов и `Storage::disk(...)` внутри SQL-транзакций (`DB::transactionLevel() === 0`). Для всех lease/deadlines — только `clock_timestamp()`.
5. **Никакого обхода финансового и сетевого контура Agelto:** все вызовы в AgentHub (upload файла, submit job, poll/lookup, получение результата) проходят через `AnalysisProviderSendGate` + `Proxyma` + `RequestLedger` (одна запись `agenthub` в `llm_providers`), с `SourceTlsTrust` (`verify => false` запрещён) и сохранением сырой квитанции в `ReceiptStore`.
6. **Неизменяемость `202 Accepted` ≠ финальный receipt:** `202 Accepted` сохраняется в `llm_async_operations` как `AsyncOperationAck` (`remote_job_id`), а не передаётся в `RequestLedger::capture()` как финальная финансовая квитанция. Восстановление потерянного `202` идёт через `GET /v1/jobs/by-idempotency/{key}` без нового резерва и без повторной отправки.
7. **Строгий выбор исполнителя в AgentHub:** запрошенная клиентом цель `target: {account_id | route_id | pool_id, model, reasoning_effort, failover_policy}` фиксируется **неизменяемо** в `request_manifest` и `request_sha256` (отдельно от внутреннего `execution_jobs.pinned_account_id`) и перепроверяется при допуске, захвате `account_leases`, dispatch и repair. При `failover_policy = "none"` запрещены любые скрытые переключения аккаунта или платные HTTP-фолбэки.
8. **Честная валидация полноты сметы:** для `attached_document_dialogue` запрещено подставлять число строк из ответа модели в `rows_expected` или безусловно ставить `validation_status = 'valid'`. Если независимого подсчёта позиций нет — `rows_expected = NULL` и явная отметка непроверенного покрытия; ответ с нарушенной схемой не создаёт частичную смету.
9. **Правила тестов и контрактов Agelto:** все тесты запускаются строго в изолированном стенде `agelto_core_test` (`make core-quality`, `make core-test-ai`, `make core-test-concurrency`, `make core-test-network`, `make core-test-regression`). Запрещены живые платные LLM-вызовы в тестах. При изменении миграций обновлять `tests/Support/ProcessCore/schema-inventory.json`; при изменении core-классов проверять `DomainLayoutTest` и `CoreKnowsNoDocumentTypeTest`; имена тестов — на русском, описывают поведение без привязки к номерам планов.
10. **Верификация и независимое ревью перед переходом к следующей фазе:** исполнитель фазы **НИКОГДА** не ревьюит собственный код. Переход к фазе `N+1` разрешён только после зелёных локальных гейтов и вердикта `APPROVED` от независимого ревьюера.

---

## 2. Навигация по плану

### Порядок исполнения фаз

| Фаза | Файл | Репозиторий | Область | Главный гейт приёмки |
|---|---|---|---|---|
| **1** | [phase-01-agelto-candidates-and-primary.md](phases/phase-01-agelto-candidates-and-primary.md) | `agelto` | Параллельные candidate runs, разделение materialize/activate, `selectPrimary` (A→B→C→A), Filament UI сравнения и выбора основной | `make core-quality && make core-test-ai && make core-test-concurrency` + сквозные тесты параллельных кандидатов и A→B→C→A |
| **2** | [phase-02-agenthub-catalog-and-dialogue-api.md](phases/phase-02-agenthub-catalog-and-dialogue-api.md) | `axiomasoft/agenthub` | `provider_models` + `account_model_policy`, `GET /v1/catalog`, строгий `target` pin, единый `POST /v1/jobs` (`messages` + `attachments:[file_id]` + `json_schema` + `async`), `by-idempotency`, `terminal_receipt`, контракты `agy`/`grok`/`codex` | `cargo fmt/clippy/test --workspace` + `postgres_integration` + CLI-контракты (`agy`, `grok` > 32 КиБ, `codex` `/workspace` read) |
| **3** | [phase-03-agelto-agenthub-bridge-and-pilot.md](phases/phase-03-agelto-agenthub-bridge-and-pilot.md) | `agelto` | `llm_execution_targets` sync, `agenthub` provider/adapter, async `upload → submit (202) → poll/reconcile → receipt`, `attached_document_dialogue` + `prc_analysis_document_results` + общий `EstimateWriter` (provenance v2), Filament селектор `(Учётка → Модель → Effort)` | `make core-quality && make core-test-ai && make core-test-network && make core-test-regression` + fake-AgentHub E2E + пилот на `.xlsx`/`.xls`/`.gge`/`.pdf` |
| **4** | [phase-04-agenthub-http-accounts-and-routing.md](phases/phase-04-agenthub-http-accounts-and-routing.md) | `agenthub` + `agelto` | `accounts` + `api_accounts` (несколько OpenAI/Gemini/OpenAI-compatible ключей в AgentHub), тарифы и лимиты стоимости на job, точки расширения для будущего smart routing, опциональный вынос клиента в `agenthub/packages/laravel` | `cargo test --workspace` + `make core-test-ai` + межпроектный тест общего лимита ключа и расхода на попытки |

### Технические спецификации (`plan/specs/`)
- [00-MASTER-PLAN.md](00-MASTER-PLAN.md) — системные диаграммы (Mermaid), сквозные sequence/state-потоки, полная карта файлов в обоих репозиториях, Global DoD.
- [09-EXECUTION-ROSTER-AND-GOAL-PROMPT.md](09-EXECUTION-ROSTER-AND-GOAL-PROMPT.md) — матрица исполнителей (`gpt-6.2-sol`, `gpt-6.2-astra`) и независимых ревьюеров (`GPT-6.2-Astra`, `Gemini 4 Neon`, `Grok`), шаблоны CLI-команд и готовый `/goal`-промпт для супервизора **Gemini 4 Hydrogen**.
- [01-agelto-candidate-runs-and-primary.md](specs/01-agelto-candidate-runs-and-primary.md) — Process Core fencing для параллельных кандидатов, `SubjectLockResolver`, `AnalysisRepository`, `AnalysisRequestRepository`, `PublicationRepository`, `AnalysisResultProjectionRepository`, `selectPrimary`, `AnalysisRunReadRepository`, Filament UI.
- [02-agenthub-catalog-and-models.md](specs/02-agenthub-catalog-and-models.md) — DDL `provider_models` / `account_model_policy` / `api_accounts`, `GET /v1/catalog`, `EligibilityMatrix`, матрица CLI-ограничений (`agy 1.5.19`, `grok 1.0.92`, `codex 0.172.0`).
- [03-agenthub-dialogue-attachments-api.md](specs/03-agenthub-dialogue-attachments-api.md) — единый диалоговый API `POST /v1/jobs` с вложениями `file_id`, строгий `target` pinning, `failover_policy`, `Idempotency-Key` + `GET /v1/jobs/by-idempotency/{key}`, `terminal_receipt`, multi-turn `previous_job_id`.
- [04-agelto-agenthub-bridge-and-ledger.md](specs/04-agelto-agenthub-bridge-and-ledger.md) — `llm_execution_targets`, `llm_providers('agenthub')`, `llm_budget_accounts`, `PinnedLlmContext`, `llm_async_operations`, `Submit → 202 → Poll/Lookup → ReceiptStore`, `prc_analysis_document_results`, общий `EstimateWriter` и provenance v2.
- [05-testing-and-verification.md](specs/05-testing-and-verification.md) — пирамида тестов, матрица сценариев `S1..S16` (concurrency, fencing, recovery, security, CLI contracts), обязательные проверки `agelto_core_test` и `cargo test`.

### Эталонные артефакты и примеры (`plan/examples/`)
- SQL-миграции Agelto: [agelto_01_candidate_runs_and_promotions.sql](examples/migrations/agelto_01_candidate_runs_and_promotions.sql), [agelto_02_llm_execution_targets_and_async.sql](examples/migrations/agelto_02_llm_execution_targets_and_async.sql)
- SQL-миграции AgentHub: [agenthub_0006_provider_models_and_policy.sql](examples/migrations/agenthub_0006_provider_models_and_policy.sql), [agenthub_0007_api_accounts.sql](examples/migrations/agenthub_0007_api_accounts.sql)
- JSON-схемы: [agenthub_catalog.v1.schema.json](examples/schemas/agenthub_catalog.v1.schema.json), [agenthub_job_request.v1.schema.json](examples/schemas/agenthub_job_request.v1.schema.json), [agenthub_terminal_receipt.v1.schema.json](examples/schemas/agenthub_terminal_receipt.v1.schema.json), [agelto_attached_estimate_result.v1.schema.json](examples/schemas/agelto_attached_estimate_result.v1.schema.json)
- Примеры HTTP-запросов и ответов: [catalog_response.json](examples/api/catalog_response.json), [job_submit_attached_estimate.json](examples/api/job_submit_attached_estimate.json), [job_terminal_receipt.json](examples/api/job_terminal_receipt.json)
- Эталонные контракты кода: [candidate_and_primary_contracts.php](examples/php/candidate_and_primary_contracts.php), [catalog_and_pinning_types.rs](examples/rust/catalog_and_pinning_types.rs)
