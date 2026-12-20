# NEON-KNOWLEDGE-BASE · Полный справочник фактов для новой сессии

> **Назначение:** сохранить в репозитории 100% проверенных фактов из независимого аудита `procurement-intelligence` (`commit 48587d080d37ae88b2aaa08e3605a2fd9f1c5657`, `2026-12-20`), чтобы следующая сессия (координатор, воркеры или оператор) могла работать без повторного сканирования кодовой базы и без скрытых ловушек.

---

## 1. Подтверждённый стек, контейнеры и состояние рабочего дерева

- **Стек:** PHP `^8.6`, Laravel `^13.0`, Filament `^5.0`, Pest `^5.0`, PHPUnit `^13.0`, PostgreSQL `19` (`pg_partman 5.5.1`, `pgcrypto`, `pg_trgm`; `pg_textsearch`, `vector`, `pg_duckdb`, `pg_repack` в образе НЕ установлены — поэтому `IntelCapabilities` и fallback `search_tsv + pg_trgm` обязательны!), `ext-zstd` + `zstd` CLI установлены в `docker/php/Dockerfile:33,40`, `opis/json-schema: 2.6.0`, `phpoffice/phpspreadsheet: ^5.4`.
- **Контейнеры dev:** `agelto_dev-app-1`, `agelto_dev-postgres-1`, `agelto_dev-redis-1`, `agelto_dev-minio-1`, `agelto_dev-horizon-1`, `agelto_dev-horizon-prepare-1`, 4 демона `process-{relay,reconciler,feeder,projector}-1`.
  - **Имя контейнера для health-check:** `agelto_dev-app-1` (НЕ `agelto-app`!). Команда:
    ```bash
    for role in relay reconcile feed project; do docker exec agelto_dev-app-1 php artisan process:daemon "$role" --health; done
    ```
- **Блокеры окружения, которые нужно снять до старта исполнения (Ubuntu 24.04 хост):**
  1. **`shellcheck` отсутствует** на хосте и внутри `agelto_dev-app-1` / `agelto_core_test-app-1` → gate #2 в `S0` (`shellcheck scripts/supervisor/*.sh`) упадёт, пока пакет не установлен:
     ```bash
     sudo apt-get update && sudo apt-get install -y shellcheck && shellcheck --version
     ```
  2. **`agelto_core_test-app-1` сейчас `Up (unhealthy)`** → перед первым `rig-gate` выполнить:
     ```bash
     make core-test-up && make core-test-reset
     ```
- **Предсуществовавшие незакоммиченные файлы вне плана** (уже были в рабочем дереве до аудита `2026-12-20 14:01`, не трогались): `backlog/README.md`, `backlog/research/*`, `docker/scripts/vendor_manifest.py`, `docker/supervisor/supervisor.sidecar.toml`, `docker/tests/process-core/test_package_discovery.py`. В новой сессии не путать их с изменениями карточек!

---

## 2. Все жёсткие архитектурные гарды Agelto (частые причины провала карточек)

### 2.1 `DirectorySizeGuardTest` (`<= 25` прямых `*.php` файлов в любом каталоге `app/**`)
Точные счётчики «горячих» каталогов на коммите `48587d08`:

| Занято / 25 | Каталог | Правило размещения для карточек |
|---:|---|---|
| **25 / 25** | `app/Repositories/Procurement/Ai` | **0 СЛОТОВ!** Никогда не добавлять PHP-файлы сюда. `M1.2` → `Recipes/`, `03.1b` → `Repositories/Procurement/Intelligence/Synthesis/`. |
| **25 / 25** | `app/Services/Procurement/Platform/Contracts` | **0 СЛОТОВ!** |
| **24 / 25** | `app/Services/Procurement/Extraction/Orchestration` | **1 слот!** Все новые классы ТЗ (`03.2`) → `Analyzers/TechSpec/Pipeline/`. |
| **23 / 25** | `app/Repositories/Procurement/Document` | **2 слота.** `H3-min` → `Repositories/Procurement/Intelligence/Membership/`. |
| **23 / 25** | `app/Enums/Procurement/Ai` | **2 слота.** Редактировать `TaskPurpose.php`/`CorrectionReason.php` на месте; новые enum'ы → `Enums/Procurement/Intelligence/**`. |
| **22 / 25** | `app/Services/Procurement/Document` | **3 слота.** Новые сервисы раскладывать по подкаталогам. |
| **20 / 25** | `app/Guards/Admin/Permissions/Procurement` | `AdminGuardDiscoveryTest` пиннит ровно `32` enum / `252` определения → `app/Guards/**` в плане НЕ меняется (D01). |
| **19 / 25** | `app/Dto/Procurement/Ai/Execution` | Новые DTO анализа класть в `Dto/Procurement/Ai/Extraction/` (`12/25`) или `Dto/Procurement/Intelligence/**`. |
| **18 / 25** | `app/Services/Procurement/Prepare/Tools` | Подкаталоги для новых утилит `H2b`/`H2c`. |

### 2.2 `scripts/check-domain-boundaries.php` (входит в `make ci-fast` / `core-quality`)
- Запрещает `DB::*`, `$db->select/insert/update/delete/table`, `Model::query/where/find/create/...` в `app/**` **везде, кроме `app/Repositories/**` и `app/Models/**`** (жёсткий baseline-список исключений со счётчиками; после переноса SQL из `PartitionMaintenanceService` и `PartitionCoverage` в `PartitionRepository` в `M2.0` нужно обновить счётчики в `scripts/check-domain-boundaries.php`).
- Все карточки с чтением/записью БД уже получили собственные репозитории в `writeSet`: `M1.4b` (`PulseStorageRepository`), `M2.0` (`PartitionRepository`), `M3.1` (`ProjectionCheckpointRepository`), `01.1`/`01.2` (`PackageReadRepository`), `01.3` (`BaselineSearchQueryRepository`), `03.1b`/`04.1` (`IntelSynthesisRepository`), `05.1` (`DemandEstimateReadRepository`), `06.2` (`SavedSearchRepository`).

### 2.3 `SchemaInventory`, `acceptance-v1.json`, `runtime-inputs.json`, `manifest.json` (`make core-manifest-check`)
- `database/migrations/*.php` сканируется **нерекурсивно**:
  - Миграции `agelto_intel` в `database/migrations/intel/*.php` (`I0.1`, `H3-min`, `H1b.2`, `IR0.1`, `04.2`, `05.3`, `06.1a`, `06.1b`, `06.2`) **НЕ затрагивают** `SchemaInventory` и `make core-manifest-check`.
  - Каждая миграция основной БД `agelto` в `database/migrations/*.php` (`M1.2`, `M1.5a`, `M1.6`, `M1.7`, `H1a.1`, `M2.1`, `M2.4`, `M3.1`, а также `M1.1`) **ОБЯЗАНА** синхронизировать все 4 файла:
    1. `tests/Support/ProcessCore/SchemaInventory.php` *(L42 хардкодит `'recipe_json'` в `REQUIRED_COLUMNS['prc_analysis_runs']`; L488 `strstr(..., 'WITH (')` падает на партиционированном `prc_process_outbox` `relkind='p'`!)*
    2. `tests/Support/ProcessCore/schema-inventory.json`
    3. `docs/dev/process-schema.md`
    4. `docker/tests/process-core/test_schema_inventory.py` *(L128-134 хардкодит `190` таблиц и `2411` колонок!)*
- `tests/Fixtures/ProcessCore/Llm/acceptance-v1.json` хэширует SHA-256 PHP-файлов (`AnalysisRecipe.php`, `AnalysisCallCoordinator.php`, `AnalysisGeneration.php`, `AnalysisProviderSendGate.php`, `ExtractionHandler.php`), а `manifest.json:68-95` хэширует `acceptance-v1.json`. Любая правка этих файлов требует `make core-manifest-sync` + наличия `acceptance-v1.json` и `manifest.json` в `writeSet` (уже добавлены в `03.1a` и `03.2`).
- `tests/Fixtures/ProcessCore/runtime-inputs.json` хэширует промпты и JSON-схемы (уже добавлен в `03.2`, `05.2a`, `05.2b`, `05.2c`).
- `tests/Support/IsolatedPromptCanon.php:18` сейчас копирует только `['ai/prompts', 'estimates/ai/prompts']` → `03.2` добавляет `'tech_specs/ai/prompts'`, `05.2b` добавляет `'contract_drafts/ai/prompts'`.
- `local/vendors/controllm/.../PromptCanonReader.php:22-25` сканирует строго `ai/prompts/*/*.md` и `*/ai/prompts/*/*.md` (ровно 1 уровень под `resources/` и 1 уровень под `ai/prompts/`!).

### 2.4 `EnvExampleContractTest` и приватные пакеты `local/vendors/**`
- `tests/Unit/Config/EnvExampleContractTest.php` требует 100% двусторонней синхронизации `.env.example` ↔ всех `env()`/`$secret()` в `config/*.php`.
- `local/vendors/{proxyma,controllm,azguard,browsehub,packman}`:
  - находятся в `.gitignore` (`L42-46`);
  - в `composer.json` подключены с `"symlink": false` (PHP исполняет копию в `vendor/axiomasoft/*`, не `local/vendors/*`!);
  - `docker/scripts/vendor_manifest.py:161-167` (`bash docker/tests/vendor-contract.sh`) запрещает dirty checkout и проверяет точный SHA в `docker/private-vendors.lock.json`.
  - **Вывод:** менять `local/vendors/**` внутри карточек Agelto нельзя; изменения `proxyma` (`M2.2`, `M1.5c`) и `controllm` (`M1.5c`) идут только через отдельный upstream-релиз + сервисное окно обновления `vendor/` (остановив все живые процессы по `AGENTS.md`).

### 2.5 Ловушки существующих тестов (правило S14)
- `tests/Feature/Procurement/History/ProcurementHistoryTest.php:105-119`: читает исходник `RevisionsRelationManager.php` как строку и **ЗАПРЕЩАЕТ** `'CreateAction'`, `'EditAction'`, `'DeleteAction'`, `'DeleteBulkAction'`, **`'->form('`**! В `05.4` использовать только `modalContent()` → `HtmlString` + `e()`.
- `tests/Feature/Procurement/Extraction/AnalysisResourceTest.php:250-355`: ждёт точную фразу `'Результат сохранён в неподдерживаемом или повреждённом формате.'` для битого JSON и имена экшенов `approve` / `rejectWithCorrection`.
- `tests/Feature/Llm/Prompts/PromptSeederTest.php`: автоматически подхватывает новые кейсы `TechSpecPromptStep::cases()` и проверяет 11 версий промптов (`'extraction:tech_spec_summary' => 1`) → в `03.2` править тест НЕ нужно, а в `05.2b` (новый enum `ContractDraftPromptStep`) нужно расширить список enum'ов по S14.
- `tests/Unit/Support/EnumPresentationTest.php` и `tests/Feature/Admin/Panel/EnumPresentationTest.php`: каждый новый case `TaskPurpose`, `CorrectionReason`, `*PromptStep`, `*LlmPurpose` обязан иметь непустой русский `label()`.
- `tests/Unit/Cleanup/CleanupPipelineTest.php:174-205`: жёстко проверяет ровно 2 расписания `cleanup:run` в `routes/console.php`.
- `tests/Unit/Contracts/BuiltinKeysTest.php:22-30`: жёстко проверяет список ключей `CleanupHandlerKey` (включён в `writeSet` `M1.5a`/`M1.5b`).
- `tests/Feature/Observability/PulseCardsTest.php` и `PulseIngestTest.php`: требуют сохранности 3 read-only дашборд-карточек Pulse и `PULSE_INGEST_DRIVER=storage` в `phpunit.xml` (`M1.4a`).
- `docker/scripts/ci/plan.py:44-45`: любые правки `scripts/**` (кроме `scripts/documentation/`) триггерят полный PHP CI; `progress.json` нельзя хранить внутри git-репо (`rig.py` хэширует дерево, поэтому `S0` хранит `progress.json` в `$SUPERVISOR_STATE_DIR`).

---

## 3. Точные факты живой БД `agelto` и FK-граф (для трека M и `PLAN_GAP`)

### 3.1 Полный 29-файловый impact inventory по `prc_analysis_runs.recipe_json` (`M1.2`, `M1.3`, `M1.7`)
- **Все 10 production-читателей** (0 других в `app/**`):
  1. `app/Models/Procurement/Ai/AnalysisRun.php` (L22, L51 — связь `recipe()` + accessor `recipe_json` для `DocumentResourceTest`!)
  2. `app/Repositories/Procurement/Ai/AnalysisRepository.php` (`screenedType` L488-490, `getRun` L503-505)
  3. `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php` (`decorate` L337-338, `estimateSummary` L369-370)
  4. `app/Repositories/Procurement/Ai/Reuse/AnalysisReuseRepository.php` (`findSource` L42-50)
  5. `app/Repositories/Procurement/Process/Diagnostics/AttemptFailureRepository.php` (`record` L84)
  6. `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php` (`unavailableCatalogAccountPredicate` L132)
  7. `app/Filament/Resources/Procurement/Documents/RelationManagers/AnalysisHistoryRelationManager.php` (L86 — eager-load `recipe` против `Model::preventLazyLoading`!)
  8. `app/Filament/Resources/Procurement/Estimates/Tables/EstimatesTable.php` (L141 `analysisRun?->recipe_json` — **10-й читатель, пропущенный в старом плане!**)
  *(плюс 2 писателя в `AnalysisRepository`: `insertRunLocked`, `startReusedRunLocked`)*.
- **17 raw-SQL тестов**, адаптируемых в `M1.7` по S14 (все внесены в `writeSet` `M1.7`): `AdminSafetyRegressionTest`, `AzGuardAndNPlusOneTest`, `DirectBatchRepositoryTest`, `EstimateSiblingBatchTest`, `PrepareAndAnalysisReuseTest`, `ProcurementSiblingDeduplicatorTest`, `DocumentRuntimeTest`, `BlobRetentionGcTest`, `ChildDocumentsRelationManagerTest`, `EstimatePipelineControlPageTest`, `EstimateResourceTest`, `AnalysisRecipeTest`, `PageSourceFinalizationTest`, `PipelineRunStateRepositoryTest`, `ProcessDiagnoseChainTest`, `ViewProcurementSummaryTest`, `LaunchCandidateFallbackTest`.
- **Ловушка `down()` в `M1.7`:** триггер `prc_analysis_runs_immutable` (`2026_11_02_100000:103-139`) кидает `SQLSTATE 23514` на `UPDATE prc_analysis_runs SET recipe_json = ...` → в `down()` обязательно `DISABLE TRIGGER` → `UPDATE` → `SET NOT NULL` → `ENABLE TRIGGER` внутри транзакции.

### 3.2 Точные замеры и FK-блокеры крупных таблиц (`M1.5`, `M2`, `M3`)
- **`pxm_audit_events` (`3 602 МБ`, `5.19M` строк — `M2.2` `PLAN_GAP`):**
  - **99.9967%** строк — `event_kind = 'read'` (`catalog.profile.select` 56.7%, `catalog.route.read` 21.2%, `catalog.target.read` 9.6%, `catalog.endpoint.read` 9.2%, `catalog.profile.read` 3.3%).
  - Входящий FK: `pxm_catalog_command_receipts(tenant_key, audit_event_id) -> pxm_audit_events(tenant_key, id)`; триггер `pxm_audit_events_immutable`.
  - Цепочка `pxm_attempts -> pxm_observations -> pxm_observation_applications` (`650 МБ`, `ON DELETE RESTRICT`, по 3–5 UNIQUE-индексов) принадлежит `axiomasoft/proxyma v1.2.0`.
- **`prc_process_transitions` (`2.4 ГБ` — `M3.1` `GREEN` + `M3.2` `PLAN_GAP`):**
  - Немедленная экономия в `M3.1`: `run_time_idx` (`-234 МБ` при `WHERE run_id IS NOT NULL`), в `M3.2` удаление дубля `occurred_idx` (`-196 МБ`).
  - **Почему скалярный watermark невозможен:** `MetricProjector.php:22` принимает события out-of-order (нет гарантии монотонности доставки), поэтому `M3.2` переводит `prc_process_projection_receipts` на партиционированную таблицу `PK (projector_key, event_occurred_at, event_id)` + отсечку `occurred_at < checkpoint.covered_until`.
- **`prc_process_attempts` (`528 МБ` — `M2.3` `PLAN_GAP`):**
  - **8 входящих FK из 6 таблиц:** `prc_admission_groups.attempt_id`, `prc_analysis_llm_requests.attempt_id`, `prc_observations.attempt_id`, `prc_outbound_operations.parent_attempt_id`, `prc_process_work.last_failure_attempt_id`, `prc_storage_reservations.(attempt_id | (attempt_id, work_id) | repair_attempt_id)`.
  - Глобальный fencing-инвариант `UNIQUE (work_id, generation)` не может включать `started_at` без потери кросс-месячного fencing → рекомендован **Вариант A** (без партиционирования, `prc_process_failures` + FK-safe батч-очистка >30д).
- **`prc_process_work` & `prc_operation_intents` (`M1.5b` `PLAN_GAP`):**
  - 9 входящих FK на `prc_process_work` (вкл. финансовые `prc_analysis_llm_requests` и `prc_direct_batch_items` с `ON DELETE RESTRICT`).
  - 2 входящих FK на `prc_operation_intents` (`prc_process_work.intent_id`, `prc_status_refreshes.intent_id NOT NULL UNIQUE`); нет колонки `finished_at`/`updated_at`; `PlatformMetricsReadRepository::dueLag():207` читает `terminal` detail intents с `next_due_at IS NOT NULL`.
- **`llm_provider_calls` (`111 МБ` — `M2.4` `GREEN`, НЕ партиционируется!) & `llm_budget_reservations` (`142 МБ`, `119K` строк — `M1.5c` `PLAN_GAP`):**
  - `llm_provider_calls` (<100K/сут, vendor `controllm`, 11 входящих FK, нет NOT NULL timestamp, триггер `llm_request_identity_guard` падает на дочерних партициях, `config/partitioning.php:39` permanent) → в `M2.4` создаётся только `llm_cost_daily` (`cost_micros=NULL` для `subscription_quota` по `.agents/guidelines.md` §2).
  - `llm_budget_reservations` не имеет timestamp-колонки и имеет взаимный `NOT NULL` FK с `llm_provider_calls(reservation_id, physical_call_id)` + `RESTRICT` от `prc_direct_batch_items`.
- **`prc_detail_snapshots` (`482K` строк — `M1.6` `GREEN`):**
  - Таблицы `prc_listing_snapshots` **не существует**! Все 3 ветки (`DetailSnapshotRepository`, `ListingStoreRepository::storeDetailReference`, `StatusFinalizer`) пишут в `prc_detail_snapshots`; важно сохранить deterministic ID `self::id('reference:'.$intentId)` для `ListingStoreRepository::detailReference():99-119`.
- **PostgreSQL 19 `DETACH CONCURRENTLY` (`M2.0`):** запрещён внутри `DB::transaction()` (`SQLSTATE 25001`), требует session-level `pg_try_advisory_lock` вне транзакции; `ApplicationReadiness.php:129-144` сейчас жёстко проверяет следующий месяц (`addMonthNoOverflow()`), что сломает `/ready` 1-го числа месяца для дневных таблиц (`premake=4`), поэтому в `M2.0` переводится на interval-aware проверку.

---

## 4. Ключевые доменные ловушки Фаз 01–06 (уже зашиты в карточки)

1. **Фаза 03 (`03.1a`, `03.1b`, `03.2`, `03.3`):**
   - `DocumentAnalyzerRegistry::pipeline()` с `hasExtraction()` при выключении `AI_TECH_SPEC_EXTRACTION_ENABLED` убивает in-flight работы → в `03.1a` разделён на `pipeline()` (admission) и `registeredPipeline()` (`AnalysisStageRouter`).
   - `AnalysisRecipeFactory::manifest():52-57` при добавлении TechSpec в общий список меняет `$recipe->hash` для **всех смет** → в `03.2` закреплён **Вариант A** (сметные рецепты включают только `Screening + Estimate` → 0 дрейфа estimate reuse).
   - `ScreeningFinalizer.php:253-255` для `!usesWindowPlan()` пропускает `resolveAndStoreExtractionContext()`, оставляя модель скрининга → исправлено в `03.2`.
   - `ExtractionQueueGroup::queues()` ставил `DEFAULT_QUEUE` (`process-ai-extraction`) на индекс 0, впереди сметных очередей при `balance='off'` в `config/horizon.php:321-323` → в `03.2` выделена `process-ai-tech-spec` строго **после** всех `EstimatePromptPack` очередей.
   - `BlobRetentionPolicy::agreeOnNonEstimate():63` хардкодит `known_type_no_analyzer` → в `03.2` отклонённые ТЗ (`outside_pilot`, `grid_only`, `text_too_large`) переиспользуют `ScreeningDecisionReason::KnownTypeNoAnalyzer` с детальной заметкой (0 правок `BlobRetentionPolicy`).
   - `WorkFinalizer.php:83-147` УЖЕ вызывает `preparePublication()` вне TX и ловит `PublicationDeferred(DeferralReason::DependencyUnavailable)` → в `03.1b` `WorkFinalizer`/`WorkRunner` НЕ меняются!
   - **548 документов D02 («текст без оригинала»):** триггер `prc_versions_blob_gate` (`2026_11_01_100000:89-99`) физически блокирует любой `UPDATE prc_document_versions` при `b.deletion_marked_at IS NOT NULL`, а `PreparedAnalysisQuery.php:141` (`app/Repositories/Procurement/Ai/Execution/PreparedAnalysisQuery.php`), `AnalysisRepository` и `DocumentWorkRepository` исключают `evicted_at IS NOT NULL` — проверяется регрессией в `03.3`.
2. **Фаза 04 (`04.1`–`04.3`):**
   - `prc_ai_corrections.reason` (`2026_07_09_100052`) — `text` без DB CHECK → 3 новых `CorrectionReason` (`SourceError`, `UnitError`, `WrongProduct`) в `04.1` не требуют миграции; триггер `prc_ai_accepted_result_immutable` (`2026_07_04_100025:97-109`) запрещает менять `result`/`document_type`.
   - `GoldExampleRecorder.php:34-54` безопасно делает no-op для не-смет.
   - `IntelPartitionManager` (`I0.1`) использует авто-дискавери по `pg_partitioned_table`, поэтому 3 новые партиционированные таблицы `04.2` подхватываются автоматически.
3. **Фаза 05 (`05.1`–`05.4`):**
   - В `prc_estimates` НЕТ колонок `source_format` и `estimate_level` (выводятся в `DemandEstimateReadRepository` из `prc_documents.extension`, `prc_document_representations.kind/meta`, `prc_analysis_runs.analysis_track/screening_result`, `passport->>'type'/'form_variant'`).
   - В `ProcurementEstimateSummaryService.php:253-260` осиротевший `duplicate_of_estimate_id` молча включался в сумму → в `05.1` выносится в спорный статус «Нужно уточнить».
   - Ни одна карточка Фазы 05 (`05.2a`/`05.2b`/`05.2c`) НЕ требует нового `AiDocumentType` и миграции 6 DB CHECK `agelto` (`2026_12_12_010100`): `specification`/`schedule`/`kac`/`marketplace_offer` — секции `document-extraction/1` (`intel_document_sections`), `vor` — существующий `AiDocumentType::Estimate`, `contract_draft` — уже существующий `AiDocumentType::ContractDraft`!
4. **Фаза 06 (`06.1a`, `06.1b`, `06.2`):**
   - `ProcurementPolicy` и `DocumentPolicy` в кодовой базе нет (используются `ProcurementResource`/`DocumentResource` + `FilamentGate::visible` + `ProcurementPermission`/`DocumentPermission`, а `AnalysisPolicy`/`EstimatePolicy` реализуют `FiltersAccessQueries`).
   - `intel_agent_selections` / `intel_agent_calculations` / `intel_saved_searches` — строго private per owner + обязательная повторная проверка живых прав AzGuard, `tenant_id IS NULL`, `removed_at` и 152-ФЗ `intel_archive_takedowns` на каждом вызове.

---

## 5. Пошаговый порядок действий для новой сессии

### Шаг 0 — Снятие блокеров окружения (до запуска любых воркеров)
```bash
sudo apt-get update && sudo apt-get install -y shellcheck && shellcheck --version
make core-test-up && make core-test-reset
python3 backlog/plans/procurement-intelligence/validate-plan.py
for role in relay reconcile feed project; do docker exec agelto_dev-app-1 php artisan process:daemon "$role" --health; done
```

### Шаг 0.5 — Анти-перерасход при `PLAN_GAP` и сбоях (обязательно для новой сессии)
- Подробная матрица реакций закреплена в [`EXECUTION.md`](EXECUTION.md) и [`PLAN-CONTRACT.md`](PLAN-CONTRACT.md):
  - `PLAN_GAP`-карточки (`context-inventory/<ID>.json -> status == "PLAN_GAP"`) **не передаются воркеру вообще** (0 токенов, 0 worktree), паркуются вместе с зависимыми потомками.
  - Любая непредвиденная нехватка `writeSet`, S14-конфликт, antibot/challenge, правка `local/vendors/**` или сбой хоста/rig на `GREEN`-карточке → немедленная остановка без коммита с `STATUS=PLAN_GAP` или `STATUS=ENVIRONMENT` (с полями `REASON`, `AFFECTED_AC`, `MISSING_OR_BLOCKER`, `UNBLOCK_ACTION`), **без повтора в R2**.
  - R2 тратится только на локальные дефекты реализации (`IMPLEMENTATION`) внутри `writeSet` и строго 1 раз.

### Шаг 1 — Закрытие `PLAN_GAP` (или решение владельца по поэтапному запуску `GREEN`-веток)
- **Вариант 1 (закрыть приоритетные `H0` и `H2b` первыми):**
  - Для **`H0`**: оператор через штатный `browsehub-worker daemon` собирает 12–15 карточек ЕИС (5 классов) в `tests/Fixtures/Platforms/Eis/field-audit/` (без ПДн) + матрицу `evidence/eis-lots-and-fields-audit.md` → разблокирует **8 `GREEN`-карточек** (`H1b.2`, `04.2`, `04.3`, `05.3`, `05.4`, `06.1a`, `06.1b`, `06.2`).
  - Для **`H2b`**: оператор кладёт 2–3 обезличенных `.doc` Signal-11 из dev MinIO в `tests/Fixtures/Documents/Prepare/` и подтверждает scope HTML-as-`.doc` → разблокирует **2 `GREEN`-карточки** (`IR0.1`, `IR0.2`).
- **Вариант 2 (быстрый старт автономного `GREEN`-контура):** 37 карточек (`S0`, `01.1`–`01.3`, `I0.1`–`I0.2`, `02.1`–`02.3`, `M1.1`–`M1.7`, `H2a.1`, `H2c.1`, `H3-min`, `H1a.1`–`H1b.1`, `03.1a`–`03.3`, `04.1`, `05.1`–`05.2c`, `M2.0`–`M2.1`, `M2.4`, `M3.1`) имеют **0 `PLAN_GAP`-предков** и готовы к немедленному механическому выполнению, если владелец явно разрешит запуск только `GREEN`-подмножества.
- **Остальные 7 `PLAN_GAP`** (`H2a.2`, `H2c.2`, `M3.2`, `M2.2`, `M2.3`, `M1.5b`, `M1.5c`) не блокируют Фазы 01–06 и закрываются по мере готовности образцов, ADR 0012/0013 и upstream-релизов `axiomasoft/proxyma v1.3.0` / `controllm`.
