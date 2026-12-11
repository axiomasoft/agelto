# Комплексный план: Оптимизация анализа документов, готовность к AgentHub (Grok & Antigravity), точный биллинг и защита баланса

Единый план реализации, объединяющий задачи:
- `ToDo/8.document-analysis-optimization` (радикальная оптимизация анализа документов, мульти-документная гибкость, AgentHub-готовность, Rust-тулкит `agelto-doc-kit`, улучшение схемы v3);
- `ToDo/6.accurate-llm-billing` (реальный учёт денег и токенов для Direct API и подписок AgentHub, освобождение зависших `reserved`);
- `ToDo/7.llm-balance-exhaustion-guard` (строгий `enum` ошибок для всех провайдеров, надёжная авто-деактивация и авто-пауза, возобновление из Filament);
- `ToDo/1.gsfx-summary-estimate.md` (исправление потери сумм в сводных GSFX).

---

## Этап 0 (Приоритет СЕГОДНЯ): Готовность к тестированию смет через AgentHub (Grok и Antigravity) — ВЫПОЛНЕНО

Цель этапа: уже сегодня надёжно, быстро и экономно прогонять реальные сметы через **AgentHub CLI** (модели **Grok** и **Antigravity**), гибко выбирая исполнителя (Direct API или AgentHub CLI / конкретная модель) на уровне правил и вручную на документе.

### 0.1. Исправление критических багов AgentHub-контура
- [x] **`AgentHubAsyncGeneration::notifySmartResolverFailure()`**: перевести разбор отказа терминальной квитанции на реальные поля `attempts[].status` и `attempts[].error_code` (вместо несуществующих `http_status`/`error`).
- [x] **Failover `persistFailoverState()`**: при переключении цели пересобирать/сохранять `AttachedEstimateContract::snapshot()` для AgentHub-целей и корректно ограничивать режим совместимости, чтобы работа не падала в `InvalidRecipeConfiguration`.
- [x] **`AttachedDocumentExtractionHandler::mergeAuthorizedRepairTargets()`**: заменить сломанную фильтрацию по несуществующему полю `$row['section_title']` на сопоставление по `section_id` / заголовкам `row_type = 'section_header'` и `row_index`.
- [x] **Срезы PDF > 120 стр. при ручном запуске/повторе**: перевести `AnalysisFeeder::activate()` и `RerunAnalysisAction::runFromRun()` на `AttachedDocumentWorkPlanner` (как в `ScreeningFinalizer` и `LaunchCandidateAnalysisAction`).
- [x] **Несогласованность `effort = 'none'` и `json_schema.name`**: выровнять `SmartTargetResolver` / `AgentHubWireCodec`, поддержать множественные вложения `attachments[]` (`document` + `reference`) в `AgentHubWireCodec` и `AgentHubJobClient`.
- [x] **Активация и выбор моделей `grok` и `agy` (Antigravity)**: `ReceiptPolicies` зарегистрированы для `agy`, `grok`, `codex`, `claude`, `agenthub`; выбор цели и effort поддерживается через `LaunchCandidateAnalysisAction`.

### 0.2. Rust-тулкит `tools/doc-kit` (`agelto-doc-kit`) и Pre-Extracted Workspace (с учётом `agenthub-ingest`)
- [x] Создать легковесный Rust-крейт `tools/doc-kit` (`agelto-doc-kit`, собран `--release` + `cargo test`):
  - `inspect <file>` — JSON-манифест (тип, страницы/листы, скрытые листы Smeta.ru, наличие текстового слоя, плотность текста, сметные маркеры).
  - `excel-dump <file>` — чтение `.xlsx`/`.xls`/`.xlsb`/`.ods` на `calamine 0.40` с координатами `sheet:S:row:R` и удалением пустых колонок.
  - `pdf-extract <file>` — извлечение текста и координат `page:P:line:L` с пагинацией `--pages A..B`.
  - `prepare-reference <file>` — сборка компактного `agelto_reference.txt` для AgentHub.
  - `validate-estimate <json>` — быстрая проверка канонической схемы v2/v3 и Compact Wire Format + построчная арифметика и итоги.
- [x] Интеграция с реальным `/workspace` AgentHub (`DocKitRunner` + `AttachedDocumentExtractionHandler`, включается флагом `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`).

### 0.3. Улучшение единой схемы (Compact Wire Format v3) и адаптация инструкций
- [x] **Compact Wire Format (`agelto_compact_estimate_result.v3.schema.json`) + `WireToCanonicalHydrator`:** детерминированная гидратация Short-Key Sparse JSON (−61% output) в канонический формат v2 (100% обратная совместимость).
- [x] **Разделение инструкций: Direct API vs AgentHub CLI:** `extraction:attached_full` (v2) и `extraction:repair` (v2) переписаны под реальный `/workspace` (`manifest.json`, `/workspace/normalized/*`, `agelto_reference.txt`, `/scratch`, `agelto-doc-kit`).

---

## Этап 1: Точный биллинг (`ToDo/6`) и доведение защиты баланса (`ToDo/7`) — ВЫПОЛНЕНО

### 1.1. Доведение `ToDo/7` (строгие enum ошибок + надёжная авто-пауза)
- [x] `GeminiAssetReceiptPolicy` и `AgentHubReceiptPolicy` переведены на `HeaderAwareReceiptPolicy` + строгий `ProviderErrorCode`; `agy`/`grok`/`codex`/`claude`/`agenthub` зарегистрированы в `ReceiptPolicies`.
- [x] Введён строгий PHP `enum LlmAccountStatus`.
- [x] Исправлена проверка `hasSelectableActiveAccounts()` в `SmartTargetResolver` (`selectable()` + активный провайдер + `cooldown_until`).
- [x] Подключена авто-пауза `prc_control_scopes` + инцидент в `ProviderBillingSyncService::runSpendGuard()`.
- [x] В `ActivateLlmAccountAction` и `ActivateLlmAccountUiAction` добавлено снятие авто-паузы со стадий `screening`/`extraction`.

### 1.2. Реализация `ToDo/6` (честные токены, отказ от фейковых локальных тарифов, режим подписок)
- [x] Реализована команда `php artisan llm:reservations:reconcile` и `RequestRepository::releaseStaleUnknownReservations()` для безопасного освобождения зависших `unknown`-резервов с аудитом в `llm_financial_actions`.
- [x] Исправлен `AnalysisRunReadRepository`: токены (`prompt`, `cached`, `completion`, `thinking`, `total`) больше не обнуляются при `cost_actual IS NULL`, добавлен признак `is_subscription`.
- [x] В Filament (`LlmAccountsTable`, `LlmAccountInfolist`, `CandidateRunsRelationManager`, `RunsRelationManager`) подписки отображаются как `— (подписка)` со счётчиками вызовов и токенов, а для `metered_api` выделен фактический расход по API провайдера и `balance_exhausted_at`.

---

## Этап 2: Гибкая мульти-документная архитектура и $0-детерминизм — ОСНОВНАЯ ЧАСТЬ ВЫПОЛНЕНА

### 2.1. Плагинизация конвейера под разные типы документов
- [x] Создан эталонный плагин **`TechSpecAnalyzer`** (`app/Services/Procurement/Analyzers/TechSpec/`, `TechSpecPromptStep`, `TechSpecLlmPurpose`, промпт `resources/tech_specs/ai/prompts/extraction-tech-spec/`, схема `agelto_tech_spec_summary.v1.schema.json`), зарегистрирован в `config/ai.php`, подключён к `ScreeningPolicy` (`AI_TECH_SPEC_EXTRACTION_ENABLED`, по умолчанию `false`).
- [ ] Довести полное разделение `AnalysisRecipeFactory` / `ExtractionHandler` / `PublicationHandler` на динамический диспатч по `document_type` после скрининга и перенести сметный фильтр листов Excel из `SpreadsheetPrepareStrategy`.

### 2.2. Исправление GSFX и усиление $0-эшелона
- [x] **Исправлен `ToDo/1.gsfx-summary-estimate.md`**: разбор `Position/Total/@Total`, `Obosn`, `Chapter/Total`, `Chapter/Summary`, пропуск пустых `<Chapter />`, распознавание `DocType=sdtConsCalc` как `summary_estimate` (`summary_estimate_3_01`) + регрессионный тест (`PipelineOptimizationPhase2Test`, `NativeEstimateTrackTest`).
- [x] **$0 Excel Template Fingerprinter** добавлен в `tools/doc-kit` (`smeta_ru`, `grand_smeta`, `rik`, `gss`, `vor_p11`).
- [x] **Расширение `ProcurementSiblingDeduplicator`**: добавлен структурно-числовой отпечаток `structuralEstimateFingerprint()` (сумма + первые 3 шифра + число строк) для переименованных PDF-дублей.
- [x] **$0 Pre-Screener (`DeterministicPreScreener`)** с `100% Recall Guardrail` для сметных/ВОР/КС/КАЦ маркеров и числовых таблиц.

---

## Этап 3: Оптимизация Direct API, двухслойное хранилище и Eval-контур — ЧАСТИЧНО ВЫПОЛНЕНО

### 3.1. Cache-First промпты, Batch API и ReaskPolicy v2
- [x] Создан `SubtypePromptPack` (6 компактных подтиповых пакетов `lsr_rim`, `lsr_bim`, `ks2_ks3`, `vor_p11`, `os_ssrss`, `kac_comm`) и `CarryOverContext` DTO (~80 токенов вместо целой overlap-страницы).
- [x] Реализован **ReaskPolicy v2** (`DiscrepancyTriageClass` — 5-классовый детерминированный триаж: `RoundingDrift`, `SystematicColSwap`, `SignOrReturnable`, `ProbableAuthorError`, `LikelyExtractionError`).
- [ ] Реализовать **Batch API** (−50% стоимости) для OpenAI (`/v1/batches`) и Gemini Batch и подключить группировку очередей Horizon по подтипам.

### 3.2. Двухслойное хранилище, современный OCR и Eval / Benchmark
- [x] **Layer 2 RFC 6902 Overlay движок**: создан `EstimatePatchOverlayService` (атомарное применение `test`/`replace`/`add`/`remove` без мутации Layer 1).
- [x] **Eval & Benchmark-инструменты**: созданы `EstimateBenchmarkEvaluator` + команды `php artisan ai:benchmark:select-hard` и `php artisan ai:benchmark:report` + ранбук [ToDo/10.agenthub-hard-estimates-benchmark/runbook.md](../10.agenthub-hard-estimates-benchmark/runbook.md) для прогона топ-50 сложных смет и пополнения Golden Dataset.
- [ ] Persistence-таблица `prc_estimate_patches` + Split-Screen Exception UX в Filament.
- [ ] Внешний OCR/Layout-стек для убитых сканов (`PP-LCNet_x1_0_doc_ori` + `PaddleOCR-VL-1.8`).

---

## Порядок выполнения и верификация

Все изменения проверяются в изолированном тестовом контуре (`make core-test-file`, `make core-quality`), Rust-тулкит — через `cargo test` и прогон на реальных сметных фикстурах (`.xlsx`, `.pdf`, `.gsfx`).

**Рекомендуемый порядок старта прямо сейчас:**
1. **Этап 0** (фикс багов AgentHub + `agelto-doc-kit` + `reference`-вложения + схема v3/Compact + Agent-First промпт + выбор `grok`/`agy` на документе) — чтобы сегодня тестировать сметы через Grok и Antigravity.
2. **Этап 1** (`ToDo/7` + `ToDo/6`) — чтобы на сегодняшних же тестах сразу видеть точные токены/подписки в Filament и защититься от сбоев/зависших резервов.
3. **Этапы 2 и 3** — пошагово после валидации Этапов 0–1 на живых сметах.
