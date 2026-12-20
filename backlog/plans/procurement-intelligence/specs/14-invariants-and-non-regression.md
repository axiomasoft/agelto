# S14. Неприкосновенные инварианты Agelto и карта защиты от регрессий

[Старт](../README.md) · [Все спецификации](README.md) · [Исполнение](../EXECUTION.md) · [Протокол живого стенда](../../../../docs/dev/runbooks/live-development.md)

**Зачем этот документ.** В Agelto уже вложены десятки точных исправлений конкурентности, анти-голодания, памяти, производительности, сметного конвейера, очистки и безопасности (подтверждены историей коммитов `main` по `48587d080`). Этот файл — **обязательный контракт «НЕ СЛОМАТЬ»**, который:
1. передаётся **каждому воркеру** в `run-slice.sh` перед написанием кода;
2. вкладывается в read-only пакет **каждого ревью GPT-6.3 Astra** (`run-review.sh`) как чеклист проверки диффа;
3. привязан к конкретным существующим регрессионным тестам в [tasks.json](../tasks.json).

Любое изменение, нарушающее хотя бы один пункт ниже, отклоняется на L0/L1 или на ревью Astra.

---

## 10 неприкосновенных инвариантов (по реальным коммитам `main`)

| # | Инвариант и опорные коммиты | Что КАТЕГОРИЧЕСКИ нельзя сломать | Кто может задеть | Обязательный guard-тест |
|---|---|---|---|---|
| **I1** | **Анти-голодание слотов Proxyma** (`67f75a1a3`, `ce1eb5329`) | В `ProxySlotLedger::ranked` конкурируют только `running` с активным lease; старые `deferred(proxy_wait)` не вытесняют download/screening/extraction; `proxy_wait_since` сохраняется. | `M2`, `M3`, `H1a`/`H1b` | `PipelineConcurrencyInvariantsTest.php` |
| **I2** | **Буфер загрузок и `pool_busy`** (`760e3e774`, `21176dbc1`) | `AutomaticDownloadPolicy` и `AdmissionSnapshot` разделяют `download_max_parallel` и `DOCUMENTS_INITIAL_SOURCE_BUFFER`; заблокированные download/screening не занимают `outstandingSources`; `pool_busy` не создаёт `handler_hold`. | `H2a`, `03.1, 03.2, 03.3`, `M2` | `PipelineConcurrencyInvariantsTest.php`, `FeederSelectionTest.php` |
| **I3** | **Нет ложного `handler_hold` и `DailyLogFallback`** (`166b355a9`, `48587d080`) | Истечение окна Proxyma до отправки (`final_send_cas_denied`) → `not_sent` + нулевой расчёт резерва + `deferred(provider_unavailable)` без расхода `handler_fault`; `DailyLogFallback` сохранён на всех дневных логах (защита от полуночного `Permission denied`). | `03.1, 03.2, 03.3`, `M2`, `M3` | `PipelineConcurrencyInvariantsTest.php` |
| **I4** | **Временный диск и `ToolCleanupUnconfirmed`** (`ab6fae377`, `d681635e7`, `c738b541a`) | Не обнулять резервы `documents.temporary` вручную; сохранять резерв при `tool-*.active = unconfirmed`; возвращать байты только после подтверждённого удаления; сохранять pre-check супервизора и `python3/7zip/unar` в `app-base`. | `H2b`, `H2c`, `M1.1–M1.7` | `ToolCleanupUnconfirmedTest.php`, `PrepareSandboxTest.php` |
| **I5** | **Быстрый `process-feeder` без Seq Scan** (`2c935a588`, `2c48bd3b3`) | Никакого возврата `auto_download_enabled` и Seq Scan (`39.1s → 77ms`); сохранять индексы выборки, heartbeat и лимиты `DocumentBackpressure` (выгрузка через screening/extraction/GC не блокируется). | `M1.1–M1.7`, `M2`, `M3`, `03.1, 03.2, 03.3` | `FeederSelectionTest.php`, `PipelineLivenessTest.php` |
| **I6** | **Быстрый Filament `/admin/procurement/ai/analyses` без 504** (`76b4f9c8a`, `f383c3bbe`) | Телеметрия проблем грузится строго **post-pagination** (`512s → 50ms`), 4 partial-индекса неприкосновенны; тяжёлый SQL живёт строго в репозиториях, а не в ресурсах Filament. | `01.2`, `04.1`, `05.3, 05.4` | `AnalysisResourceTest.php`, `ViewProcurementSummaryTest.php` |
| **I7** | **Священный конвейер смет и приоритет `extraction > screening`** (`ee7093b9d`, `3c275d139`, `18d94f60c`, `924202cad`, `675cfb9a4`, `99169b616`, `3be64c9ae`, `469187af8`) | `PositionManifest` (ADR 0011): только `exact` задаёт `rows_expected`; окна ≤40 логических позиций; строгий completeness gate; `HybridExcelTrack` + `NativeEstimateTrack` + Rust `agelto-estimates-kit` + layout-shift guard; неполный OCR даёт `StageBlocked(DocumentQuality)`, а не `InvalidArgumentException`; сквозной приоритет `extraction > screening` (WorkFeeder, Horizon `balance => 'off'`, AgentHub 100/50/0); сметы остаются в `agelto.prc_estimates*` и их денежная сводка неизменна. | `03.1, 03.2, 03.3`, `H2a`, `IR0`, `05.1`, `05.2`, `M1.1–M1.7` | `NativeEstimateTrackTest.php`, `SecondDocumentTypeTest.php`, `PublicationFinalizationTest.php`, `AnalysisRecipeTest.php`, `CandidateRunsAndPrimarySelectionTest.php` |
| **I8** | **Защита оригиналов и представлений в `CleanupPipeline`** (`31ab25e3f`, `af52a434a`, `04c7122c9`, `6fc99dffc`) | Политики Spatie в `prc_settings`, бюджет 50 с, `FOR UPDATE SKIP LOCKED`, удаление из S3 строго **вне транзакции БД** с проверкой отсутствия; оригиналы смет (`prc_estimates`), `retention_pinned_at`, активные работы и архивы с неудалёнными вложениями **всегда защищены**. | `IR0`, `03.1, 03.2, 03.3`, `M1.1–M1.7`, `M2`, `M3` | `CleanupIntegrationTest.php`, `CleanupOutsideTransactionTest.php`, `BlobSweepTest.php`, `RepresentationRetentionTest.php`, `OutboxAndHistoryRetentionTest.php` |
| **I9** | **Границы AzGuard и `tenant_id IS NULL`** (`c0e2ae042`, `238b19436`) | Каждая страница (`AuthorizesPage`), ресурс, действие и операция агента проверяют AzGuard; скрытые закупки/площадки/документы не влияют даже на счётчики; в v1 все запросы к `agelto_intel` жёстко фильтруют `tenant_id IS NULL`; `PiiRedactor` обязателен до записи в `agelto_intel` и `intel_document_ir`. | `01.1`, `01.2`, `04.1`, `04.2, 04.3`, `06.1`, `IR0` | `AzGuardEnforceAndHeadersTest.php`, `ProcurementPackageReadTest.php`, `ProcurementSearchTest.php`, `AgentReadContractTest.php` |
| **I10** | **Архитектурная гигиена, типизация и CI-контракт** (`b6bf1fa95`, `1c89c781b`, `348b60a43`, `4f3ac3e22`, `356728514`) | В любом каталоге `app/**` **≤ 25 прямых PHP-файлов** (никаких новых исключений!); **PHPStan max = 0**, **Pint PASS**; использовать BackedEnums вместо магических строк; не раздувать god-classes; при правках промптов — `make core-manifest-sync` + `make core-manifest-check`; при правках Process Core DDL — синхронизация `SchemaInventory.php`, `schema-inventory.json`, `docs/dev/process-schema.md` и `ModularSchemaParityTest`; при правках CI/rig — `bash docker/tests/ci-contract.sh` и `test_rig.py`; никаких `profile-open`, никаких прямых `SQL UPDATE/DELETE` операционных таблиц, никаких правок живого checkout/vendor. | **Все 37 карточек** | `DirectorySizeGuardTest.php`, `test_schema_inventory.py`, `make core-manifest-check`, `ci-contract.sh`, финальный `make core-quality` |

---

## Правило эскалации при конфликте с инвариантом

Если реализация новой карточки требует **осознанно изменить** любой из инвариантов I1–I10 (например, отмена 365-дневного минимума `transitions` в `M3` или замена `recipe_json` в `M1`):
1. Воркеру **запрещено** «тихо» ослаблять или удалять существующий тест.
2. Изменение допустимо только при явном ADR/спеке (`S13`), синхронном обновлении `SchemaInventory`/документации и прохождении выделенного ревью **GPT-6.3 Astra** (`astra_r7a`/`r7b`/`r7c`, `astra_r3`).
3. Если новый код ломает любой тест из таблицы выше без явного основания в спеке — задача переводится в `BLOCKED` до исправления причины, а не теста.
