# NEON-PLAN-AUDIT · Независимый аудит плана `procurement-intelligence`

- **Дата аудита:** `2026-12-20`
- **Проверенный commit SHA:** `48587d080d37ae88b2aaa08e3605a2fd9f1c5657`
- **Отчёт и база знаний аудита:** этот файл ([`NEON-PLAN-AUDIT.md`](NEON-PLAN-AUDIT.md)) + справочник всех найденных фактов кода, каталогов, БД и рецептов разблокировки для новой сессии ([`NEON-KNOWLEDGE-BASE.md`](NEON-KNOWLEDGE-BASE.md)).
- **Итоговый статус плана:** **`PLAN_AUDIT=PLAN_GAP`** (`allow_execution=false` в [`PLAN_STATE.json`](PLAN_STATE.json))
- **Состав плана после аудита:** **`56` карточек** (`37` исходных → `14` разделены на `33` атомарные, `23` перепроверены и доукомплектованы) · **`56` 14-польных инвентарей** · **`47` `GREEN`** (`37` без `PLAN_GAP`-предков + `10` ждут только `H0`/`H2b`) · **`9` `PLAN_GAP`**

```text
PLAN_AUDIT=PLAN_GAP
CARDS=56
INVENTORIES=56
OPEN_GAPS=9
REPORT=backlog/plans/procurement-intelligence/NEON-PLAN-AUDIT.md
```

---

## 1. Глобальные гарды и инварианты репозитория (подтверждены кодом)

1. **`tests/Unit/Architecture/DirectorySizeGuardTest.php` (`<= 25` прямых `*.php` на каталог `app/**`):**
   - `app/Repositories/Procurement/Ai/`: **25/25 (0 свободных слотов!)** — любая карточка, добавляющая PHP-файл напрямую сюда, гарантированно падает. Исправлено: `M1.2` переносит `AnalysisRecipeRepository.php` в `Recipes/`, `03.1b` размещает синтез/публикацию в `Repositories/Procurement/Intelligence/Synthesis/`.
   - `app/Services/Procurement/Extraction/Orchestration/`: **24/25 (1 слот!)** — `03.2` размещает все новые обработчики ТЗ в `Analyzers/TechSpec/Pipeline/`.
   - `app/Repositories/Procurement/Document/`: **23/25 (2 слота)** — `H3-min` размещает репозиторий членства в `Repositories/Procurement/Intelligence/Membership/`.
   - `app/Enums/Procurement/Ai/`: **23/25 (2 слота)** — новые intelligence-перечисления вынесены в `Enums/Procurement/Intelligence/**`.
2. **`scripts/check-domain-boundaries.php`:** жёсткий запрет `DB::*` и Eloquent-запросов вне `app/Repositories/**` и `app/Models/**`. Добавлены обязательные репозитории в `M1.4b` (`PulseStorageRepository`), `M2.0` (`PartitionRepository`), `M3.1` (`ProjectionCheckpointRepository`), `04.1` (`IntelSynthesisRepository`), `05.1` (`DemandEstimateReadRepository`), `06.2` (`SavedSearchRepository`).
3. **`tests/Unit/Config/EnvExampleContractTest.php`:** строгая двусторонняя синхронизация `.env.example` ↔ `config/*.php`. Во все карточки, вводящие `env()`/`$secret()` (`I0.1`, `IR0.1`, `M1.4a`, `03.2`, `05.2b`), добавлены `.env.example` и `EnvExampleContractTest.php`.
4. **`tests/Support/ProcessCore/SchemaInventory.php` + `schema-inventory.json` + `docs/dev/process-schema.md` + `docker/tests/process-core/test_schema_inventory.py` (`make core-manifest-check`):**
   - `database/migrations/*.php` сканируется нерекурсивно: миграции `database/migrations/intel/*.php` не ломают `SchemaInventory`, а **каждая** миграция в `database/migrations/*.php` (`M1.2`, `M1.5a`, `M1.6`, `M1.7`, `H1a.1`, `M2.1`, `M2.4`, `M3.1`, плюс `M1.1`) обязана обновлять все 4 файла (`test_schema_inventory.py:128-134` хардкодит `190` таблиц и `2411` колонок!).
   - `tests/Fixtures/ProcessCore/Llm/acceptance-v1.json`, `runtime-inputs.json` и `manifest.json` пиннят SHA-256 PHP-файлов (`AnalysisRecipe.php`, `AnalysisCallCoordinator.php`, `AnalysisGeneration.php`) и промптов/схем — добавлены в `writeSet` карточек `03.1a`, `03.2`, `05.2a`, `05.2b`, `05.2c`.
5. **`docker/scripts/vendor_manifest.py` + `composer.json` (`symlink: false`) + `.gitignore`:** `local/vendors/{proxyma,controllm,azguard,browsehub,packman}` — отдельные заблокированные git-репозитории (`docker/private-vendors.lock.json`). Их нельзя редактировать внутри Agelto-карточки (ключевая причина `PLAN_GAP` для `M2.2` и `M1.5c`).
6. **S14-инварианты существующих тестов:**
   - `tests/Unit/Architecture/AdminGuardDiscoveryTest.php` фиксирует ровно 32 enum / 252 определения → `01.1`, `06.1a`, `06.1b`, `06.2` переиспользуют существующие права AzGuard (0 правок `app/Guards/**`).
   - `tests/Feature/Procurement/History/ProcurementHistoryTest.php:105-119` жёстко запрещает `->form(` и write-actions в `RevisionsRelationManager.php` → `05.4` использует строго read-only `modalContent()` + `HtmlString` + `e()`.
   - `tests/Feature/Llm/Prompts/PromptSeederTest.php` авто-проверяет `TechSpecPromptStep::cases()` и версии 11 промптов (`03.2` оставляет тест нетронутым, `05.2b` расширяет список enum'ов по S14 под ревью Astra `r5`).
   - `tests/Feature/Cleanup/CleanupPipelineTest.php` требует ровно 2 расписания `cleanup:run` в `routes/console.php` → `M1.5a` реализует `ops:retention` как фасад без дублирования cron-записей.

---

## 2. Полная таблица вердиктов по всем 56 карточкам

| ID | Исх. ID | Волна | Фаза | Статус | Вердикт аудита | Ключевые правки / причина `PLAN_GAP` |
|---|---|---:|---|---|---|---|
| [`S0`](cards/S0.md) | `S0` | W01 | `00` | `GREEN` | `REVISED` | Вынес `progress.json` из git в `$SUPERVISOR_STATE_DIR`, фикс `--card` + `gemini-4-neon-high`, добавлен `test_supervisor.py` (блокер окружения: нет `shellcheck` на хосте). |
| [`01.1`](cards/01.1.md) | `01.1` | W02 | `01` | `GREEN` | `REVISED` | Добавлен `SubjectRef.php`, курсор `limit/cursor` для `01.2`, формализована 5-бакетная формула Zero Silent Loss, 0 правок `app/Guards/**`, добавлен `AzGuardAndNPlusOneTest`. |
| [`I0.1`](cards/I0.1.md) | `I0` | W02 | `00c` | `GREEN` | `SPLIT (1/2)` | Изоляция `DB::connection('intel')`, 4 таблицы (`intel_document_syntheses`, `intel_document_sections`, `intel_archive_takedowns`, `intel_ir_schema_versions`), `IntelCapabilities`, авто-дискавери `IntelPartitionManager`, rig `agelto_intel_test` + `RefreshesIntelDatabase`. |
| [`01.2`](cards/01.2.md) | `01.2` | W03 | `01` | `GREEN` | `REVISED` | Удалены несуществующие пути (`ProcurementResource.php` на 30 строк -> `ProcurementInfolist.php`), чтение через курсор `PackageReadRepository` (0 нарушений `check-domain-boundaries`), добавлены `AzGuardAndNPlusOneTest` и `FilamentPerformanceAndRerunTest`. |
| [`01.3`](cards/01.3.md) | `01.3` | W03 | `01` | `GREEN` | `REVISED` | Убран широкий `app/Filament/**`, оставлен `ProcurementsTable.php` + `BaselineSearchQueryRepository.php`, зафиксирован предикат живой связи `prc_procurement_documents` и тест на GIN/tsvector-индексы. |
| [`02.1`](cards/02.1.md) | `02.1` | W03 | `02` | `GREEN` | `REVISED` | Фиксирован `FragmentManifest` с явным `DocumentVersionId`/`RepresentationHash`, защитой от `text_grid`-only и границей памяти без чтения всего blob в RAM. |
| [`I0.2`](cards/I0.2.md) | `I0` | W03 | `00c` | `GREEN` | `SPLIT (2/2)` | `AnalysisPayloadStore` (`inline_only` по умолчанию / `hybrid_s3` zstd, отдельный bucket `intel_s3`), fail-closed проверки SHA-256 и квот; отделена от DDL `I0.1`. |
| [`02.2a`](cards/02.2a.md) | `02.2` | W04 | `02` | `GREEN` | `SPLIT (1/2)` | Детерминированные `CanonicalUnit` (поверх BCMath `UnitNormalizer`) и `PiiRedactor` (версионированный, 152-ФЗ, 0 ложного затирания ОКПД2/КТРУ/ИНН заказчика). |
| [`M1.1`](cards/M1.1.md) | `M1.1` | W04 | `00e` | `GREEN` | `REVISED` | Учёт `relispartition = false` в `SchemaInventory.php` + синхронизация `test_schema_inventory.py` и `catalog.sql`. |
| [`M1.2`](cards/M1.2.md) | `M1.2` | W04 | `00e` | `GREEN` | `REVISED` | **Критично:** перенесён `AnalysisRecipeRepository.php` в `Repositories/Procurement/Ai/Recipes/` (обход стены 25/25!), добавлены переходный sync-триггер, idempotent backfill и `SchemaInventory`. |
| [`M1.3`](cards/M1.3.md) | `M1.3` | W04 | `00e` | `GREEN` | `REVISED` | 47-файловый glob заменён на все **10** проверенных production-читателей (вкл. найденные аудитом `AnalysisRun.php` и `EstimatesTable.php`), исправлено `touches_migrations: false`, добавлен `preventLazyLoading(true)`. |
| [`M1.4a`](cards/M1.4a.md) | `M1.4` | W04 | `00e` | `GREEN` | `SPLIT (1/2)` | Устранено противоречие с S13 и `PulseCardsTest`: 3 дашборд-карточки сохранены, добавлено подключение `'pulse'`, `PULSE_INGEST_DRIVER=redis`, throttling рекордеров, `phpunit.xml` и `.env.example`. |
| [`M1.4b`](cards/M1.4b.md) | `M1.4` | W04 | `00e` | `GREEN` | `SPLIT (2/2)` | `pulse-work` под `profiles: [observability]` в `docker-compose.yml`, `02-pulse-db.sql`, `PulseStorageRepository` + `pulse:ensure-unlogged` с guard от основной БД `agelto`. |
| [`M1.5a`](cards/M1.5a.md) | `M1.5` | W04 | `00e` | `GREEN` | `SPLIT (1/3)` | Только 4 FK-свободные таблицы (`prc_admission_groups`, `prc_storage_reservations`, `bh_tasks`, `prc_detail_snapshots`), `config/retention.php`, фасад `ops:retention` (без поломки `CleanupPipelineTest`), хэндлеры в `Handlers/Operational/`, `BuiltinKeysTest`. |
| [`M1.6`](cards/M1.6.md) | `M1.6` | W04 | `00e` | `GREEN` | `REVISED` | Убрана несуществующая `prc_listing_snapshots`, добавлен `StatusFinalizer.php`, миграция `payload_hash` + `SET COMPRESSION lz4` и сохранение deterministic ID `:reference` (`ListingStoreRepository::detailReference`). |
| [`M1.7`](cards/M1.7.md) | `M1.7` | W04 | `00e` | `GREEN` | `REVISED` | Закрыт полный 29-файловый impact inventory по `recipe_json` (вкл. 17 raw-SQL тестов по S14, `DISABLE/ENABLE TRIGGER prc_analysis_runs_immutable` в `down()`, Eloquent accessor для `DocumentResourceTest`). |
| [`H0`](cards/H0.md) | `H0` | W05 | `00b` | **`PLAN_GAP`** | `BLOCKED` | `zakupki.gov.ru` за antibot/challenge; в репо и dev-БД 0 фикстур 223-ФЗ / 615-ПП / Реестра контрактов / многолотов. Нужен операторский сбор через штатный BrowseHub. |
| [`H2b`](cards/H2b.md) | `H2b` | W05 | `00b` | **`PLAN_GAP`** | `BLOCKED` | В репо нет 2–3 обезличенных `.doc`-образцов из dev-БД, воспроизводящих Signal 11 (`antiword`/`wv`/`libreoffice`), и не подтверждён scope HTML-as-`.doc`. |
| [`02.2b`](cards/02.2b.md) | `02.2` | W05 | `02` | `GREEN` | `SPLIT (2/2)` | JSON-схемы (`tech-spec-proposal`, `document-extraction/1`) + `TechSpecProposalValidator` (проверка `evidence` по `FragmentManifest` + `PiiRedactor` + `CanonicalUnit`). |
| [`H2a.1`](cards/H2a.1.md) | `H2a` | W06 | `00b` | `GREEN` | `SPLIT (1/2)` | Унификация retryable HTTP/TLS ошибок, классификация HTML/antibot-страниц (не писать как битый PDF/DOCX), строгая проверка magic bytes на скачивании и подготовка фикстур. |
| [`H2c.1`](cards/H2c.1.md) | `H2c` | W06 | `00b` | `GREEN` | `SPLIT (1/2)` | Безопасная распаковка однотомных архивов: `7zz` (RAR5/ZIP/7z), нормализация имён CP866/UTF-8, защита от zip-slip/zip-bomb/nested depth, `ArchiveMemberVerification`. |
| [`H2a.2`](cards/H2a.2.md) | `H2a` | W06 | `00b` | **`PLAN_GAP`** | `BLOCKED` | Нет точной обезличенной схемы и HTTP-статуса для 2 457 ответов ЕИС 121–141 Б `.json` filestore из dev-БД. |
| [`02.3`](cards/02.3.md) | `02.3` | W06 | `02` | `GREEN` | `REVISED` | Договор ручной проверки ТЗ, детерминированный `TechSpecGoldenFixtureEvaluator` на офлайн-фикстурах без платного LLM, строгая изоляция от сметных eval-таблиц. |
| [`H3-min`](cards/H3-min.md) | `H3-min` | W07 | `00b` | `GREEN` | `REVISED` | `intel_package_membership_events` в `agelto_intel` + `PackageMembershipRepository` в `Repositories/Procurement/Intelligence/Membership/` (обход `Document/` 23/25), хуки `DownloadFinalizer`/`DetailFinalizer` с мягкой деградацией при отказе `intel`. |
| [`H2c.2`](cards/H2c.2.md) | `H2c` | W08 | `00b` | **`PLAN_GAP`** | `BLOCKED` | Многотомные архивы (`partN.rar`/`.z01`) пересекают 6 одно-версионных слоёв Prepare/Retention; нет контракта companion-volume lifecycle и GC. |
| [`H1a.1`](cards/H1a.1.md) | `H1a` | W08 | `00b` | `GREEN` | `SPLIT (1/2)` | Миграция `prc_eis_details` (nullable булевы вместо ложных `false`), `EisDetailExtension`, `CommonInfoParser`/`EisIkzParser`/`EisXmlNoticeParser`, `SchemaInventory`. |
| [`H1a.2`](cards/H1a.2.md) | `H1a` | W09 | `00b` | `GREEN` | `SPLIT (2/2)` | Расширение парсеров протоколов/поставщиков/участников (`SupplierResultsProcessor`, `ProtocolAwardTest`, `EisAlternativeSourcesTest`, `EisParsersHardeningTest`). |
| [`H1b.1`](cards/H1b.1.md) | `H1b` | W09 | `00b` | `GREEN` | `SPLIT (1/2)` | Детерминированный `LotSplitService` и многолотовая модель поверх `prc_lots`/`prc_items` (совместимая с 44-ФЗ single-lot). |
| [`03.1a`](cards/03.1a.md) | `03.1` | W10 | `03` | `GREEN` | `SPLIT (1/2)` | `TaskPurpose::ExtractTechSpecProposal`, `DocumentExtractionProgress` v6 в `ExtractionStageCodec`, `DocumentExtractionEnvelope`, разделение `DocumentAnalyzerRegistry::pipeline()` vs `registeredPipeline()` (спасает in-flight работы при выключении флага!), `acceptance-v1.json`/`manifest.json`. |
| [`03.1b`](cards/03.1b.md) | `03.1` | W10 | `03` | `GREEN` | `SPLIT (2/2)` | D03 публикация в `agelto_intel` (`Repositories/Procurement/Intelligence/Synthesis/`, 0 новых файлов в `Repositories/Procurement/Ai/` 25/25!), `PublicationDeferred(DependencyUnavailable)`, `intel-pointer/1` (<1 КБ), закрыты все 3 риска D04 (`AnalysisResultProjectionRepository`, `AnalysisReuseService`, `SelectPrimaryEstimateAction`). |
| [`03.2`](cards/03.2.md) | `03.2` | W10 | `03` | `GREEN` | `REVISED` | 220-файловый glob заменён точными файлами; закрыты все 8 утечек (`acceptance-v1.json`/`runtime-inputs.json`/`manifest.json`, `ScreeningFinalizer`, `TechSpecPromptStep`, `config/ai.php`+`.env.example`, `ExtractionQueueGroup` после смет, `AgeltoPurposeAliasResolver`, `AgentHubWireCodec`, `IsolatedPromptCanon`); Вариант A для `AnalysisRecipeFactory` (0 дрейфа сметных хэшей!), переиспользование `KnownTypeNoAnalyzer`. |
| [`H1b.2`](cards/H1b.2.md) | `H1b` | W10 | `00b` | `GREEN` | `SPLIT (2/2)` | `intel_lot_profiles` в `agelto_intel` + `IntelLotProfileRepository` + парсеры 223-ФЗ/615-ПП/Реестра контрактов (опирается на фикстуры `H0`). |
| [`05.1`](cards/05.1.md) | `05.1` | W11 | `05` | `GREEN` | `REVISED` | Добавлен `DemandEstimateReadRepository` (соблюдение `check-domain-boundaries`), вывод `source_format`/`estimate_level` из реальных колонок, осиротевший `duplicate_of_estimate_id` -> «Нужно уточнить», добавлен `EstimateWriterRoundTripTest`. |
| [`IR0.1`](cards/IR0.1.md) | `IR0` | W11 | `00d` | `GREEN` | `SPLIT (1/2)` | Таблицы `intel_document_ir*`, dual-write из `PrepareHandler`/`RepresentationWriter` под флагом `INTEL_IR_DUAL_WRITE_ENABLED=false`, мягкая деградация при отказе `intel`. |
| [`03.3`](cards/03.3.md) | `03.3` | W11 | `03` | `GREEN` | `REVISED` | 251-файловый glob заменён на 7 точных файлов; добавлены 4 пропущенных регрессии (`ScreeningRetentionTest`, `AnalysisReuseIntegrityTest`, `RepresentationRetentionTest`, `BlobRetentionGcTest`) + `make core-manifest-check`, доказаны все 4 гонки GC и 548 случаев D02. |
| [`04.1`](cards/04.1.md) | `04.1` | W12 | `04` | `GREEN` | `REVISED` | Исправлены `after` (+`I0.2`, `03.1b`, `03.2`), добавлены `AnalysisReviewRepository`, `CorrectionReason` (3 новых причины без миграции — колонка без CHECK!), `IntelSynthesisRepository`, 4 пропущенных регрессии и S14-сохранение `unreadableResult()`. |
| [`IR0.2`](cards/IR0.2.md) | `IR0` | W12 | `00d` | `GREEN` | `SPLIT (2/2)` | Read-parity и переключение чтения `FragmentManifest`/ТЗ на IR с контролем расхождений и мгновенным откатом по флагу. |
| [`05.2a`](cards/05.2a.md) | `05.2` | W12 | `05` | `GREEN` | `SPLIT (1/3)` | Секция `specification` (`section_role_id=2`) в `document-extraction/1` + ВОР/дефектовка (`BillOfQuantities`/`DefectList`) в `DemandLine` без нового `AiDocumentType` и без миграции `agelto`. |
| [`04.2`](cards/04.2.md) | `04.2` | W13 | `04` | `GREEN` | `REVISED` | Исправлен разрыв DAG (+`I0.2`, `H1b.2`, `01.3`, `02.2a`, `03.1b`, `03.2`), перенесён `Taxonomy/**`, добавлены FK на `intel_lot_profiles`, обе ветки `IntelCapabilities` (BM25/fallback), `CHECK (pii_state IN (1,2))` и `BaselineSearchTest`. |
| [`05.2b`](cards/05.2b.md) | `05.2` | W13 | `05` | `GREEN` | `SPLIT (2/3)` | `ContractDraftAnalyzer` (поверх существующего `AiDocumentType::ContractDraft`!) + секция `schedule` (`role=5`); закрыты все 9 скрытых точек реестра (`config/ai.php`, `.env.example`, `TaskPurpose`, `LlmPresentation`, `AgeltoPromptScopePresentation`, `ScreeningPolicy`, `PromptSeederTest`, `EnumPresentationTest`, `IsolatedPromptCanon`). |
| [`04.3`](cards/04.3.md) | `04.3` | W14 | `04` | `GREEN` | `REVISED` | Добавлены `I0.2` в `after`, `TechSpecReviewViewTest.php` и `AnalysisResourceTest.php` в `gate_commands`, неотвратимый 152-ФЗ `intel_archive_takedowns` + зачистка S3 + `tenant_id IS NULL`. |
| [`05.2c`](cards/05.2c.md) | `05.2` | W14 | `05` | `GREEN` | `SPLIT (3/3)` | Секции `kac` (`role=6`) и `marketplace_offer` (`role=7`, `source_channel_id=1..4`) в смешанных файлах строго как `DemandKind::OfferExample` без искажения сметных итогов. |
| [`05.3`](cards/05.3.md) | `05.3` | W15 | `05` | `GREEN` | `REVISED` | Исправлен разрыв DAG (+`I0.2`, `H1b.2`, `04.3`, `05.1`, `05.2c`), добавлен `Lots/**` (обновление `intel_lot_profiles`), `intel_review_sentences` (`level_id=2`), порог 500 строк -> `AnalysisPayloadStore` zstd S3. |
| [`M2.0`](cards/M2.0.md) | `M2` | W16 | `00e` | `GREEN` | `SPLIT (1/5)` | Движок партиционирования: `PartitionRepository` (`check-domain-boundaries`), daily+monthly, `DETACH CONCURRENTLY` строго вне TX, `PartitionPreDropHook`, interval-aware `/ready`. |
| [`M2.1`](cards/M2.1.md) | `M2` | W16 | `00e` | `GREEN` | `SPLIT (2/5)` | Дневные партиции `prc_process_outbox` + `prc_process_outbox_dedup` + DLQ `prc_process_outbox_dead` + частичный `(dedup_key) WHERE published_at IS NULL`, фикс `deadTuples()` и `SchemaInventory:488`, сохранение bounded `PublishedOutbox`. |
| [`05.4`](cards/05.4.md) | `05.4` | W16 | `05` | `GREEN` | `REVISED` | Добавлены `H3-min` в `after`, `Membership/**` в `writeSet`, `ProcurementHistoryTest` + `RevisionDiffServiceTest` в gates, явный S14-запрет `->form(` в `RevisionsRelationManager.php`. |
| [`06.1a`](cards/06.1a.md) | `06.1` | W17 | `06` | `GREEN` | `SPLIT (1/2)` | Разорван цикл с `06.2` и исправлен DAG (+`I0.2`, `H1b.2`, `04.3`); единый слой AzGuard (`0` правок `app/Guards/**`), `intel_agent_selections`, операции `search`/`package`/`evidence`/`compare`. |
| [`06.1b`](cards/06.1b.md) | `06.1` | W18 | `06` | `GREEN` | `SPLIT (2/2)` | 3 детерминированные метрики (`coverage/1`, `requirement_share/1`, `confirmed_supply_qty/1`), `aggregate`/`contributors`, `intel_agent_calculations`, бюджет <=8 вызовов / 45 с и adversarial-тесты. |
| [`06.2`](cards/06.2.md) | `06.2` | W19 | `06` | `GREEN` | `REVISED` | Отделена от метрик; добавлен `Repositories/Procurement/Intelligence/SavedSearch/**` (фикс `check-domain-boundaries`), `intel_saved_searches` с повторной проверкой AzGuard и retraction. |
| [`M2.4`](cards/M2.4.md) | `M2` | W20 | `00e` | `GREEN` | `SPLIT (5/5)` | Дневная витрина `llm_cost_daily` (`cost_micros=NULL` для `subscription_quota`) **без** партиционирования `llm_provider_calls` (111 МБ, vendor `controllm`, 11 FK, триггер `identity_guard`). |
| [`M3.1`](cards/M3.1.md) | `M3` | W21 | `00e` | `GREEN` | `SPLIT (1/2)` | ADR 0012 (обоснование отказа от скалярного watermark), `prc_process_projection_checkpoints`, checkpoint-rebuild, немедленная экономия `-234 МБ` на partial `run_time_idx` при 0 конфликтах со старыми тестами. |
| [`M3.2`](cards/M3.2.md) | `M3` | W22 | `00e` | **`PLAN_GAP`** | `SPLIT (2/2)` | Дизайн receipts исправлен на партиционированные `PK(projector_key, event_occurred_at, event_id)`; ждёт 3 политических решения владельца в ADR 0012 (`audit_days`, tombstone waiver >90д, cold-archive S3 диск и cutover window). |
| [`M2.2`](cards/M2.2.md) | `M2` | W23 | `00e` | **`PLAN_GAP`** | `SPLIT (3/5)` | Внешний блокер: `local/vendors/proxyma` в `.gitignore` и пиннится на `v1.2.0` (`symlink: false`). 99.9967% из 3.6 ГБ `pxm_audit_events` — `CatalogAudit::read()`. Нужен upstream-релиз `axiomasoft/proxyma` `v1.3.0`. |
| [`M2.3`](cards/M2.3.md) | `M2` | W24 | `00e` | **`PLAN_GAP`** | `SPLIT (4/5)` | `prc_process_attempts` имеет 8 входящих FK и fencing `UNIQUE(work_id, generation)` (несовместимо с партиционированием по `started_at`). Ждёт выбор владельца ADR 0013 (Вариант A vs B). |
| [`M1.5b`](cards/M1.5b.md) | `M1.5` | W25 | `00e` | **`PLAN_GAP`** | `SPLIT (2/3)` | `prc_process_work` (9 входящих FK, вкл. финансовые `prc_analysis_llm_requests` и `prc_direct_batch_items` `RESTRICT`) + `prc_operation_intents` (нет `finished_at`, `PlatformMetricsReadRepository::dueLag()` читает terminal intents). |
| [`M1.5c`](cards/M1.5c.md) | `M1.5` | W26 | `00e` | **`PLAN_GAP`** | `SPLIT (3/3)` | `llm_budget_reservations` не имеет timestamp и связан взаимным `NOT NULL` FK с постоянной `llm_provider_calls` (vendor `controllm`); `pxm_*` заблокированы vendor `proxyma` `RetentionPruner`. |

---

## 3. Список 14 разделённых карточек (`37 → 56`)

1. **`I0` → `I0.1` + `I0.2`:** отделены DDL/подключение/партиции/rig (`I0.1`) от хранилища payload `AnalysisPayloadStore` (`I0.2`).
2. **`IR0` → `IR0.1` + `IR0.2`:** отделены схема+dual-write (`IR0.1`) от read-parity и переключения чтения (`IR0.2`).
3. **`M1.4` → `M1.4a` + `M1.4b`:** отделены PHP-конфиг/Redis/throttling (`M1.4a`) от Docker/инфры `pulse-work` + `UNLOGGED` (`M1.4b`).
4. **`M1.5` → `M1.5a` *(GREEN)* + `M1.5b` *(GAP)* + `M1.5c` *(GAP)*:** 4 безопасные FK-свободные таблицы отделены от FK-заблокированных `work/intents` и vendor/финансовых таблиц `controllm`/`proxyma`.
5. **`M2` → `M2.0` + `M2.1` + `M2.4` *(GREEN)* + `M2.2` + `M2.3` *(GAP)*:** разделены 5 независимых систем с принципиально разными инвариантами: движок партиционирования (`M2.0`), `prc_process_outbox` daily+dedup+DLQ (`M2.1`), `llm_cost_daily` без ломки `llm_provider_calls` (`M2.4`), внешний upstream `proxyma v1.3.0` (`M2.2`), и `prc_process_attempts` + ADR 0013 (`M2.3`).
6. **`M3` → `M3.1` *(GREEN)* + `M3.2` *(GAP)*:** отделён безопасный фундамент (ADR 0012, `prc_process_projection_checkpoints`, checkpoint-rebuild, `-234 МБ` на partial `run_time_idx` при 0 S14-конфликтах) от рискованной миграции партиционирования `transitions` + `receipts` и отмены 365д (`M3.2`).
7. **`H2a` → `H2a.1` *(GREEN)* + `H2a.2` *(GAP)*:** отделены HTTP/TLS/HTML-классификация и magic bytes (`H2a.1`) от 2 457 неизученных `.json` filestore-ответов ЕИС (`H2a.2`).
8. **`H2c` → `H2c.1` *(GREEN)* + `H2c.2` *(GAP)*:** отделена безопасная распаковка однотомных архивов `7zz` (`H2c.1`) от многотомных `partN.rar`/`.z01` (`H2c.2`).
9. **`H1a` → `H1a.1` + `H1a.2`:** отделены миграция `prc_eis_details` и базовые парсеры (`H1a.1`) от парсеров протоколов/участников (`H1a.2`).
10. **`H1b` → `H1b.1` + `H1b.2`:** отделены чистая многолотовая модель (`H1b.1`) от `intel_lot_profiles` и парсеров 223-ФЗ/615-ПП/Реестра контрактов (`H1b.2`).
11. **`02.2` → `02.2a` + `02.2b`:** отделены чистые утилиты `CanonicalUnit`+`PiiRedactor` (`02.2a`, нужны уже в `05.1` и `IR0.1`!) от JSON-схем и `TechSpecProposalValidator` (`02.2b`).
12. **`03.1` → `03.1a` + `03.1b`:** отделены `TaskPurpose`/`ExtractionStageCodec` v6/`DocumentAnalyzerRegistry` (`03.1a`) от D03 публикации в `agelto_intel` + всех 3 пунктов D04 (`03.1b`).
13. **`05.2` → `05.2a` + `05.2b` + `05.2c`:** выполнено правило S05 («одно изменение на одно семейство»): `specification`+ВОР (`05.2a`), `ContractDraftAnalyzer`+`schedule` (`05.2b`), `marketplace_offer`+`kac` (`05.2c`).
14. **`06.1` (+ `06.2`) → `06.1a` + `06.1b` + `06.2`:** разорвана цикличность между `06.1` (`aggregate`/`contributors`) и `06.2` (`Metrics/**`): базовый AzGuard-слой + 4 операции (`06.1a`), 3 метрики + `aggregate`/`contributors` + бюджет (`06.1b`), и чистая `06.2` (`intel_saved_searches` + `SavedSearchRepository`).

---

## 4. Детальный разбор 9 блокеров `PLAN_GAP` и приоритет разблокировки

### Топ-2 наиболее приоритетных действия оператора (разблокируют сразу 10 `GREEN`-карточек!)

1. **`H0` (разблокирует 8 `GREEN`-карточек: `H1b.2 → 04.2 → 04.3 → 05.3 → 05.4 → 06.1a → 06.1b / 06.2`):**
   - **Причина:** `zakupki.gov.ru` защищён antibot/challenge; в репо и dev-БД 0 образцов 223-ФЗ / 615-ПП / Реестра контрактов / многолотов.
   - **Действие:** оператор через штатный `browsehub-worker daemon` выгружает и обезличивает фикстуры (XML/HTML 44-ФЗ, 223-ФЗ, 615-ПП, Реестр контрактов, многолот) в `tests/Fixtures/Platforms/Eis/field-audit/` и заполняет матрицу `backlog/plans/procurement-intelligence/evidence/eis-lots-and-fields-audit.md`, после чего `H0` переводится в `GREEN`.
2. **`H2b` (разблокирует 2 `GREEN`-карточки: `IR0.1 → IR0.2`):**
   - **Причина:** нет 2–3 обезличенных `.doc`-образцов Signal 11 из dev-БД/MinIO в репо-фикстурах; не подтверждён scope HTML-as-`.doc`.
   - **Действие:** оператор выгружает 2–3 обезличенных `.doc` из dev MinIO в `tests/Fixtures/Documents/Prepare/` (подтвердив reproducer Signal 11 на `libreoffice_export.py`) и подтверждает scope HTML-as-`.doc`.

### Остальные 7 локализованных `PLAN_GAP` (не блокируют Фазы 01–06!)

3. **`H2a.2`:** выгрузить 2–3 обезличенных образца 121–141 Б `.json` filestore-ответов ЕИС с HTTP-статусом и заголовками из dev-БД/логов.
4. **`H2c.2`:** утвердить спецификацию жизненного цикла companion-томов (`partN.rar`/`.z01`) across 6 слоёв Prepare/Retention (привязка к parent/versions/GC).
5. **`M3.2`:** утвердить 3 пункта в ADR 0012: (a) судьба `audit_days` (`actor_kind='operator'`) — отдельная таблица или 30–90д + S3; (b) подтверждение tombstone waiver >90д; (c) S3-диск cold archive и согласованное maintenance-окно cutover для 2.4 ГБ `prc_process_transitions`.
6. **`M2.2`:** выпустить upstream-тег `axiomasoft/proxyma` `v1.3.0` (подавление `CatalogAudit::read()`, снятие FK `pxm_catalog_command_receipts`, дневные партиции `pxm_audit_events` + `pxm_audit_rollups`) и обновить `docker/private-vendors.lock.json` в согласованном сервисном окне.
7. **`M2.3`:** утвердить ADR 0013 для `prc_process_attempts` (528 МБ): **Вариант A (рекомендовано)** — без партиционирования, сохранить `UNIQUE(work_id, generation)` и 8 FK, добавить `prc_process_failures` + FK-safe батч-очистку >30д ИЛИ **Вариант B** — снять 8 FK и вынести fencing-уникальность.
8. **`M1.5b`:** решить судьбу 9 входящих FK на `prc_process_work` (финансовые `prc_analysis_llm_requests` и `prc_direct_batch_items` с `RESTRICT`: оставлять через `NOT EXISTS` или мягкая ссылка по ADR) и критерий возраста + защиту `PlatformMetricsReadRepository::dueLag()` для `prc_operation_intents`.
9. **`M1.5c`:** решить для `llm_budget_reservations` (142 МБ): ограничиться витриной `llm_budget_daily` без удаления резервов (рекомендовано, т.к. нет timestamp и взаимный `NOT NULL` FK с `llm_provider_calls`) или менять схему в upstream `axiomasoft/controllm`, а также включить расширение `RetentionPruner` в `axiomasoft/proxyma v1.3.0`.

> **Автономные `GREEN`-ветки (37 карточек с 0 `PLAN_GAP`-предков):** `S0`, `01.1`, `01.2`, `01.3`, `I0.1`, `I0.2`, `02.1`, `02.2a`, `02.2b`, `02.3`, `M1.1`, `M1.2`, `M1.3`, `M1.4a`, `M1.4b`, `M1.5a`, `M1.6`, `M1.7`, `H2a.1`, `H2c.1`, `H3-min`, `H1a.1`, `H1a.2`, `H1b.1`, `03.1a`, `03.1b`, `03.2`, `03.3`, `04.1`, `05.1`, `05.2a`, `05.2b`, `05.2c`, `M2.0`, `M2.1`, `M2.4`, `M3.1`. При желании владелец может отдельно разрешить их поэтапный запуск, не дожидаясь закрытия `M3.2`/`M2.2`/`M2.3`/`M1.5b`/`M1.5c`. Протокол поведения супервизора и исполнителя при `PLAN_GAP` и непредвиденных сбоях (fail-fast без перерасхода токенов и без R2-циклов) закреплён в [`EXECUTION.md`](EXECUTION.md) и [`PLAN-CONTRACT.md`](PLAN-CONTRACT.md).

---

## 5. Блокеры окружения (выявлены проверкой стенда)

1. **`shellcheck` отсутствует** на хосте (Ubuntu 24.04) и в контейнерах `agelto_dev-app-1` / `agelto_core_test-app-1` — обязателен для gate #2 в `S0` (`shellcheck scripts/supervisor/*.sh`). **Команда установки на хосте:**
   ```bash
   sudo apt-get update && sudo apt-get install -y shellcheck && shellcheck --version
   ```
2. **`agelto_core_test-app-1` в статусе `Up (unhealthy)`** (остаточное состояние стенда). **Команда восстановления перед первым `rig-gate`:**
   ```bash
   make core-test-up && make core-test-reset
   ```
3. **Antibot/challenge на `zakupki.gov.ru`:** автономный сбор для `H0` запрещён; нужен штатный BrowseHub.
4. **Нет доступа isolated rig к dev MinIO:** для `H2b` и `H2a.2` требуется операторская выгрузка обезличенных образцов в `tests/Fixtures/**`.
5. **Живой dev-стенд (проверено до и после аудита):** `agelto_dev-app-1`, `agelto_dev-postgres-1`, `agelto_dev-redis-1`, `agelto_dev-minio-1` работают штатно; все 4 демона `process:daemon {relay,reconcile,feed,project} --health` — `healthy`.

---

## 6. Команды финальной проверки плана

```bash
python3 backlog/plans/procurement-intelligence/validate-plan.py
# Ожидаемо: PLAN_OK tasks=56 cards=56

python3 -m json.tool backlog/plans/procurement-intelligence/tasks.json > /dev/null
python3 -m json.tool backlog/plans/procurement-intelligence/PLAN_STATE.json > /dev/null

# Проверка всех 56 14-польных инвентарей и соответствия Rule 8 (GREEN <=> open_questions == [])
python3 -c '
import json, pathlib
root = pathlib.Path("backlog/plans/procurement-intelligence")
req = ["id","status","exact_starting_reads","symbols_to_change_or_verify","readers","writers","direct_sql_references","migrations_and_indexes","tests_and_gates","negative_cases","concurrency_cases","rollback_and_idempotency","write_set_closure","open_questions"]
tasks = json.loads((root / "tasks.json").read_text())
invs = sorted((root / "context-inventory").glob("*.json"))
assert len(tasks) == 56 and len(invs) == 56
g = b = 0
for p in invs:
    d = json.loads(p.read_text())
    assert list(d.keys()) == req, (p.name, list(d.keys()))
    if d["status"] == "GREEN":
        assert d["open_questions"] == [] and d["write_set_closure"]["closed"] is True
        g += 1
    else:
        assert d["status"] == "PLAN_GAP" and len(d["open_questions"]) >= 1
        b += 1
print(f"INVENTORIES_OK total={len(invs)} green={g} plan_gap={b}")
'
```
