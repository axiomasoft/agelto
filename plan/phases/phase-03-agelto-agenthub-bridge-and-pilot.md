# Фаза 3 — Мост Agelto ↔ AgentHub, Async-протокол и пилот на реальных сметах

- **Репозиторий:** `/home/vostrikov/projects/agelto/agelto`
- **Исполнитель:** `codex -m gpt-6.2-sol` (`model_reasoning_effort = "high"`)
- **Независимые ревьюеры:** `GPT-6.2-Astra` (`high`, `read-only`) **и** `Grok` (`high`, `--permission-mode plan`)
  *(При эскалации фикса на `gpt-6.2-astra` заменить ревьюера Astra на `Gemini 4 Neon`!)*
- **Цель фазы:** подключить `AgentHub` в Agelto как опциональный расширенный источник целей, синхронизировать каталог моделей и efforts в БД (`llm_execution_targets`), реализовать надёжный асинхронный разбор смет через `POST /v1/files` + `POST /v1/jobs` (`attached_document_dialogue`) с сохранением сырого receipt в `ReceiptStore` и общим `EstimateWriter` (provenance v2), и дать в Filament удобный выбор `(Учётка → Модель → Effort)`.

**Опорные спецификации и примеры:**
- [specs/04-agelto-agenthub-bridge-and-ledger.md](../specs/04-agelto-agenthub-bridge-and-ledger.md)
- [specs/05-testing-and-verification.md](../specs/05-testing-and-verification.md) (сценарии `S13..S15`)
- [examples/migrations/agelto_02_llm_execution_targets_and_async.sql](../examples/migrations/agelto_02_llm_execution_targets_and_async.sql)
- [examples/schemas/agelto_attached_estimate_result.v1.schema.json](../examples/schemas/agelto_attached_estimate_result.v1.schema.json)
- [examples/api/catalog_response.json](../examples/api/catalog_response.json)
- [examples/api/job_submit_attached_estimate.json](../examples/api/job_submit_attached_estimate.json)
- [examples/api/job_terminal_receipt.json](../examples/api/job_terminal_receipt.json)

---

## Задачи фазы

1. **Миграция БД и конфиг:**
   - Создать миграцию `database/migrations/2026_11_30_100000_create_llm_execution_targets_and_async.php` по эталону `examples/migrations/agelto_02_llm_execution_targets_and_async.sql`:
     - `llm_execution_targets` (кэш каталога AgentHub по `(connection_id, remote_account_id, model_id)`);
     - `llm_async_operations` (`physical_call_id PK`, `idempotency_key UNIQUE`, `remote_file_id`, `remote_job_id`, `remote_status`, `next_poll_at`, `deadline_at`);
     - `prc_analysis_document_results` (`analysis_run_id PK`, `physical_call_id`, `remote_job_id`, `source_blob_sha256`, `canonical_payload`, `output_hash`, `validation_summary`, `coverage_verified`) с immutable-триггером;
     - расширение `prc_process_work` / `SchemaSupportedStages` (разрешить `analysis_run_id` как владельца `stage = 'extraction'` для `attached_document_dialogue`).
   - Обновить `config/llm.php` (опциональная секция `agenthub`), сидер/provisioning одной записи `agenthub` в `llm_providers` и `tests/Support/ProcessCore/schema-inventory.json`.

2. **Синхронизация каталога AgentHub:**
   - `app/Models/Llm/ExecutionTarget.php` и `app/Repositories/Llm/Catalog/ExecutionTargetRepository.php`.
   - `app/Services/Llm/AgentHub/AgentHubCatalogSynchronizer.php`:
     - `GET /v1/catalog` через `SourceTlsTrust` / `Proxyma` (вне SQL-транзакции);
     - ошибка сети/HTTP != 200 не стирает существующий кэш;
     - успешный полный sync атомарно делает upsert и помечает исчезнувшие цели `is_available_for_new_runs = false` (без удаления!).
   - `app/Console/Commands/Llm/SyncAgentHubCatalogCommand.php` (`php artisan llm:agenthub:sync`).

3. **Провайдер `agenthub` в LLM-слое Agelto:**
   - `app/Services/Llm/Providers/AgentHubWireCodec.php` и `AgentHubReceiptPolicy.php`:
     - компиляция `POST /v1/jobs` (`messages`, `attachments: [{file_id}]`, `response_format` с `agelto_attached_estimate_result.v1.schema.json`, `target: {account_id, model, reasoning_effort, failover_policy: "none"}`, `execution_mode: "async"`);
     - оценка `terminal_receipt` (`subscription_quota` → `$0` при `cost_confirmed=true && failover_policy=none`; `metered_api` → точный расчёт по `total_cost_usd` и `attempts[]`; `UNKNOWN_OUTCOME` → `ReceiptOutcome::Unknown`).
   - `app/Services/Llm/Execution/ProviderCodecs.php`: зарегистрировать `'agenthub'`.
   - `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php`:
     - добавить ветку `$context->provider === 'agenthub'` в `for(PinnedLlmContext $context)`, собирающую соединение по `options['connection_id']` и сохранённому снимку (восстановление вчерашних прогонов после обновления каталога!).
   - `app/Repositories/Llm/Async/AsyncOperationRepository.php` и `app/Services/Llm/AgentHub/AgentHubJobClient.php`:
     - `uploadFile()`, `submitJob()`, `getJob()`, `lookupByIdempotencyKey()`, `getReceipt()`, `getResult()`, `cancelJob()` — строго через `Proxyma` / `SourceTlsTrust`, вне DB-транзакций!

4. **Обработчик `AttachedDocumentExtractionHandler` и Recovery:**
   - `app/Dto/Procurement/Process/Inputs/DocumentExtractionInput.php` + регистрация в `SchemaSupportedStages` и `WorkStoreRepository` (владелец `SubjectKind::AnalysisRun`).
   - `app/Services/Procurement/Extraction/Orchestration/AttachedDocumentExtractionHandler.php`:
     - реализует машину состояний из `specs/04` (`Upload → Authorize + Joint Claim + Submit(202) → Poll/Lookup → ReceiptStore.put + acceptReceiptLocked → Валидация → prc_analysis_document_results → PublicationInput`);
     - между опросами освобождает воркер (`StageDeferred`), не держа HTTP-сокет;
     - при потере ответа `202` вызывает `GET /v1/jobs/by-idempotency/{physical_call_id}` без создания нового резерва;
     - проверяет `sha256(result) == receipt.result_sha256`, сохраняет сырой receipt локально до парсинга.
   - `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php`: поддержка восстановления `llm_async_operations` при краше воркера.
   - `app/Services/Procurement/Extraction/Publication/EstimatePublisher.php` & `EstimateWriter.php`:
     - добавить ветку чтения `prc_analysis_document_results` для `input_mode = attached_document_dialogue` и запись через общий `EstimateWriter` с `analysis_provenance_schema_version = 2` и честным `rows_expected = NULL` + отметкой покрытия.

5. **Filament Admin UI:**
   - `app/Filament/Resources/Procurement/Ai/ExecutionTargets/ExecutionTargetResource.php`: список синхронизированных целей AgentHub (учётка, провайдер, модель, efforts, availability, `synced_at`), кнопка «Синхронизировать с AgentHub», локальный переключатель `locally_enabled`.
   - Расширить форму «Прогнать другой моделью / агентом» в `ViewEstimate`:
     - выбор источника: локальный ENV-профиль **или** цель AgentHub (`Учётка → Модель → Effort` каскадно из `llm_execution_targets` с `is_available_for_new_runs = true && locally_enabled = true`);
     - для целей AgentHub по умолчанию используется `attached_document_dialogue` (оригинал документа уходит как вложение `file_id`), с опцией оконного режима (`windowed_structured`).

6. **Тесты (`S13..S15`):**
   - `tests/Feature/ProcessCore/Llm/AgentHubCatalogSyncTest.php` (`S13`)
   - `tests/Feature/ProcessCore/Llm/AgentHubAsyncDialogueExtractionTest.php` (`S14`, `S15` — с детерминированным локальным fake-AgentHub HTTP-сервером в `agelto_core_test`, включая сценарии потери `202`, `by-idempotency` lookup, `410 Gone` после локального receipt, невалидный JSON, provenance v2 и неизменность primary).

---

## Гейт приёмки Фазы 3

```bash
make core-test-up
make core-quality
make core-test-file TEST_FILE=tests/Feature/ProcessCore/Llm/AgentHubCatalogSyncTest.php
make core-test-file TEST_FILE=tests/Feature/ProcessCore/Llm/AgentHubAsyncDialogueExtractionTest.php
make core-test-ai
make core-test-network
make core-test-regression
```
- Все проверки выходят с `exit 0`, `DomainLayoutTest` и `CoreKnowsNoDocumentTypeTest` зелёные.
- Ручной пилот на реальных файлах (`.xlsx`, `.xls`, `.gge`, `.pdf`) с подключённым локальным AgentHub (`agy` Neon/Argon/Carbon, `grok`, `codex` GPT-6.2/6.1 Tera): кандидаты появляются рядом с дефолтной сметой, сравниваются и перещёлкиваются в основную смету.
- Получен вердикт `APPROVED` от **GPT-6.2-Astra** (или **Gemini 4 Neon** при эскалации) и **Grok**.
