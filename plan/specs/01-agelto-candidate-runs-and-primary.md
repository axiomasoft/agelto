# Спецификация 01 — Параллельные candidate runs и выбор основной сметы в Agelto

Эта спецификация описывает точные изменения в Process Core, БД PostgreSQL и Filament-админке **Agelto**, позволяющие:
- запускать **параллельно** произвольное число экспериментальных переразборов (`run_role = 'candidate'`) для уже разобранного документа;
- сохранять неизменяемую историю всех комплектов смет (`prc_estimates` с `analysis_run_id`) без влияния на текущую основную смету;
- свободно перещёлкивать основную смету (`published_analysis_run_id`) в ручном режиме (`A → B → C → A`) с защитой от гонок и полным аудитом.

---

## 1. Модель данных (`prc_analysis_runs`, `prc_analysis_promotions`, `prc_ai_analyses`)

Эталонный DDL: [examples/migrations/agelto_01_candidate_runs_and_promotions.sql](../examples/migrations/agelto_01_candidate_runs_and_promotions.sql).

### 1.1. Новые неизменяемые поля в `prc_analysis_runs`
- `run_role text NOT NULL DEFAULT 'default' CHECK (run_role IN ('default', 'candidate'))`
- `input_mode text NOT NULL DEFAULT 'windowed_structured' CHECK (input_mode IN ('windowed_structured', 'attached_document_dialogue'))`
- `basis_run_id uuid NULL REFERENCES prc_analysis_runs(id)` — от какого прогона оператор нажал «Перепарсить другой моделью» (только для прослеживаемости; не участвует в fencing).
- Оба поля (`run_role`, `input_mode`, `basis_run_id`) защищены существующим триггером `prc_analysis_immutable_guard()` (не входят в allowlist изменяемых колонок!).
- Все существующие исторические строки получают `'default'` и `'windowed_structured'`.

### 1.2. Append-only журнал переключений `prc_analysis_promotions`
```sql
CREATE TABLE prc_analysis_promotions (
    id uuid PRIMARY KEY,
    document_version_id bigint NOT NULL REFERENCES prc_document_versions(id),
    selection_revision bigint NOT NULL CHECK (selection_revision >= 1),
    command_id uuid NOT NULL UNIQUE,
    from_run_id uuid NULL REFERENCES prc_analysis_runs(id),
    to_run_id uuid NOT NULL REFERENCES prc_analysis_runs(id),
    to_publication_digest bytea NOT NULL CHECK (octet_length(to_publication_digest) = 32),
    actor_id bigint NULL REFERENCES users(id) ON DELETE SET NULL,
    reason text NOT NULL DEFAULT 'manual_select_primary',
    occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (document_version_id, selection_revision),
    FOREIGN KEY (to_run_id, document_version_id) REFERENCES prc_analysis_runs(id, document_version_id)
);
```
**Зачем нужна `selection_revision`:**
- Защищает от ABA-гонки (`A → B → A`) при одновременном клике двух операторов: UI передаёт `expected_selection_revision`, а `SelectPrimaryEstimateAction` проверяет `COALESCE(MAX(selection_revision), 0) = expected_selection_revision` под блокировкой `prc_document_versions`.
- Не требует изменять существующий триггер-ограничитель на `prc_document_versions`.
- Автоматическая первичная активация `default`-прогона (когда `published_analysis_run_id IS NULL`) тоже может писать `selection_revision = 1` (`reason = 'auto_initial_publish'`, `actor_id = NULL`), задавая единую линейную историю выбора основной сметы.

---

## 2. Точные изменения в Process Core (6 файлов)

### 2.1. `app/Repositories/Procurement/Ai/AnalysisRepository.php`
- Добавить `startCandidateLocked(int $documentId, AnalysisRunSnapshot $run): void`:
  - Требует открытую транзакцию (`CallerTransaction::require(...)`).
  - Блокирует в каноническом порядке: `prc_documents` (`FOR UPDATE`) → `prc_document_versions` (`FOR UPDATE`).
  - Проверяет:
    - `$document->current_version_id === $run->documentVersionId`
    - `$document->head_generation === $run->expectedDocumentHeadGeneration`
    - `prc_document_representations` принадлежит `document_version_id` и совпадает по `content_hash` / `preparation_recipe_hash` (для `windowed_structured`) или по исходному `document_blob_id` / `sha256` (для `attached_document_dialogue`).
  - Вставляет `prc_analysis_runs` с `run_role = 'candidate'`, `input_mode = ...`, `generation = 1`, `expected_analysis_generation = $version->analysis_generation` (снимок на момент старта, не инкрементируется!).
  - **НЕ обновляет** `prc_document_versions.current_analysis_run_id`, `prc_document_versions.analysis_generation` и `prc_document_versions.published_analysis_run_id`!
  - Не проходит через `rerunSourceLocked()` (поэтому не блокируется ни завершённым, ни активным другим кандидатом!).
- Обновить `getRun(ProcessUuid $id)` для чтения `run_role`, `input_mode`, `basis_run_id`.

### 2.2. `app/Services/Procurement/Process/Execution/SubjectLockResolver.php` и `SubjectRowLoader.php`
- В `SubjectRowLoader` для `SubjectKind::AnalysisRun` догружать `run_role` (и `input_mode`).
- В `SubjectLockResolver::inputInvalidated()` для `ExtractionWindowInput`, `DocumentExtractionInput` (Фаза 3) и `PublicationInput`:
  - Общие проверки для **обоих** ролей (`default` и `candidate`):
    - `$document->currentDocumentVersionId === $version->subject->id`
    - `$document->headGeneration === $run->expectedDocumentHeadGeneration`
    - `$run->recipeHash == $input->recipeHash`
    - для `PublicationInput`: `$input->resultGeneration === $run->headGeneration`
  - Дополнительные проверки **ТОЛЬКО для `run_role === AnalysisRunRole::Default`**:
    - `$version->analysisGeneration === $run->expectedAnalysisGeneration`
    - `$version->currentAnalysisRunId == $input->analysisRunId`
- Канонический порядок блокировок не меняется: `prc_control_scopes` → `prc_documents` → `prc_document_versions` → `prc_analysis_runs` → `prc_analysis_windows` → `prc_operation_intents` → `prc_process_work` / `prc_process_attempts`.

### 2.3. `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php`
**Критическое исправление для параллельности (находка GPT-6.2-Astra):**
- Изменить **оба** метода — `linkLocked()` и `current()`:
  - Для `default`-прогона сохраняются текущие проверки `v.current_analysis_run_id = r.id AND v.analysis_generation = r.expected_analysis_generation` и привязка `screening` по `document_version_id`.
  - Для `candidate`-прогона запрещена широкая проверка `w.document_version_id = r.document_version_id`! Разрешается **только** работа, напрямую принадлежащая этому `run_id`:
    - `w.analysis_run_id = r.id` (для `attached_document_dialogue` и `publication`), ЛИБО
    - `w.analysis_window_id IN (SELECT id FROM prc_analysis_windows WHERE run_id = r.id)` (для `windowed_structured`).
  - Сохраняются все проверки `physical_call_id`, `attempt_id`, `owner_work_generation`, `expected_input_hash`, `recipe_hash` и `recovery_active`.

### 2.4. `app/Repositories/Procurement/Ai/PublicationRepository.php` и `EstimateWriter.php`
- Разделить `PublicationRepository::storeResult()` на два чётких шага:
  1. **Материализация (`materializeLocked`)** — выполняется для **обоих** ролей (`default` и `candidate`):
     - Проверяет идемпотентность: если `publication_status === 'published'` и `publication_digest` совпадает → return `[]`; если digest отличается → `PublicationBlocked(ChunkConflict)`.
     - Вызывает общий **`EstimateWriter::writeEstimate(...)`** (bulk insert `prc_estimates`, `prc_estimate_sections`, `prc_estimate_work_types`, `prc_estimate_items`, `prc_estimate_resources`, `prc_estimate_totals` с `UNIQUE(analysis_run_id, ordinal)`).
     - Ставит `UPDATE prc_analysis_runs SET publication_status = 'published', publication_digest = decode(?, 'hex') WHERE id = ? AND publication_status = 'unpublished' AND generation = ?`.
  2. **Активация (`activatePrimaryLocked`)** — выполняется автоматически **ТОЛЬКО для `run_role === 'default'`**:
     - Если оператор уже вручную переключил primary (`prc_analysis_promotions` содержит ручное переключение после старта этого `default`-прогона), автоматическая активация **уважает ручной выбор** и не перезатирает его; иначе (включая первичный авто-парсинг при `published_analysis_run_id IS NULL`) обновляет `prc_document_versions.published_analysis_run_id`, вызывает `AnalysisResultProjectionRepository::activateExtractionLocked(...)` и пишет запись в `prc_analysis_promotions`.
  - Для **`run_role === 'candidate'`** на шаге 1 (материализация) публикация завершается — `published_analysis_run_id` и активная строка `prc_ai_analyses` **не изменяются**!

### 2.5. `app/Repositories/Procurement/Ai/AnalysisResultProjectionRepository.php`
- Вынести метод `activateExtractionLocked(AnalysisRunSnapshot $run, ContentHash $digest, ProcessUuid $activationCommandId): int`:
  - UUID строки проекции выводится из `$activationCommandId` (`ProcessUuid::derived('activated-analysis:'.$activationCommandId->value)`), а не только из `(run_id, step)`!
  - Под блокировкой `prc_document_versions` закрывает прежнюю активную строку (`SET superseded_at = clock_timestamp()`) и вставляет новую активную строку `prc_ai_analyses` (`analysis_run_id = $run->id`, `step = 'extraction'`, `is_shadow = false`, `parent_analysis_id = $previousId`).
  - **Почему это решает A→B→C→A:** триггер `prc_ai_analyses` запрещает сбрасывать `superseded_at`, а новый UUID активации позволяет вернуть `A` обратно без копирования смет и без нарушения триггеров.
  - Проекция `screening` при переключении сметы не меняется.

### 2.6. `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php`
- Исправить SQL-вычисление `execution_state` и `WORK_LINK`:
  - Для `run_role = 'candidate'` статус вычисляется **только** по его собственной работе (`w.analysis_run_id = r.id` или `w.analysis_window_id IN (windows of r.id)`), **без** связи со `screening` по `document_version_id` и **без** пометки `superseded` из-за того, что `v.current_analysis_run_id != r.id`!
  - Добавить вычисляемое поле `is_primary = (v.published_analysis_run_id = prc_analysis_runs.id)`.
  - `findActive()` / `hasActiveForDocument()` учитывают активную работу как `current_analysis_run_id`, так и активных кандидатов (с раздельными методами `activeDefault()` и `activeCandidates()`).

---

## 3. Команды приложения (`LaunchCandidateAnalysisAction` и `SelectPrimaryEstimateAction`)

### 3.1. `LaunchCandidateAnalysisAction::launch(...)`
- Вход: `documentVersionId`, `targetSpec` (в Фазе 1 — именованный профиль из `AnalysisProviderConnections`; в Фазе 3 — выбранная цель AgentHub `account_id + model_id + effort`), `inputMode`, `basisRunId`, `commandId` (UUID идемпотентности), `actorId`.
- Идемпотентность: `runId = ProcessUuid::derived('candidate-run:'.$commandId->value)`. Повтор того же `commandId` с теми же параметрами возвращает существующий `runId`; с другими параметрами — конфликт (`InvalidArgumentException` / `409`).
- Для `windowed_structured`: переиспользует уже запечатанный `PageSourceManifest` + план смет/окон из `basisRunId` (или `published_analysis_run_id`), создаёт собственные `prc_analysis_windows` для нового `runId` и ставит готовые `ExtractionWindowInput` работы в `prc_process_work`!
  - *Важно:* `screening` повторно не запускается (дефолтный документ уже прошёл screening и признан сметой); каждый кандидат получает собственные независимые окна и запускается параллельно.
- Лимит параллельности на документ (защита от случайного спама): настраиваемый `config('llm.max_concurrent_candidates_per_document', 5)`.

### 3.2. `SelectPrimaryEstimateAction::selectPrimary(...)`
- Вход: `documentVersionId`, `targetRunId`, `expectedSelectionRevision`, `commandId`, `actorId`, `reason`.
- Одна короткая транзакция (канонический порядок: `prc_documents` → `prc_document_versions` → `prc_analysis_runs`):
  1. Проверка идемпотентности по `prc_analysis_promotions.command_id`: если уже применена с теми же `(document_version_id, to_run_id)` → вернуть `alreadyApplied = true`.
  2. Проверка, что `$document->current_version_id === $documentVersionId`.
  3. Проверка, что `$run->document_version_id === $documentVersionId` и `$run->publication_status === 'published'` и есть хотя бы одна материализованная смета в `prc_estimates`.
  4. Проверка `COALESCE(MAX(selection_revision), 0) === $expectedSelectionRevision` (при расхождении → `PrimarySelectionConflict` с актуальной ревизией).
  5. `UPDATE prc_document_versions SET published_analysis_run_id = ? WHERE id = ?`.
  6. `AnalysisResultProjectionRepository::activateExtractionLocked($run, $digest, $commandId)`.
  7. `INSERT INTO prc_analysis_promotions(...)`.
- **Никаких** LLM-вызовов, никакого копирования строк `prc_estimates`, никаких блокирующих требований предварительной верификации (`verified_at` остаётся привязанным к проверенной смете/run и не переносится на другой run).

---

## 4. Изменения в Filament UI (Фаза 1)

1. **`Estimate` модель и `EstimateResource`:**
   - Добавить `Estimate::scopePrimary()`:
     - для канонических смет (`analysis_run_id IS NOT NULL`): `EXISTS (SELECT 1 FROM prc_document_versions v WHERE v.id = prc_estimates.document_version_id AND v.published_analysis_run_id = prc_estimates.analysis_run_id)`;
     - для legacy-смет (`analysis_run_id IS NULL AND analysis_id IS NOT NULL`): сохраняется обратная совместимость (считаются видимыми, если у версии нет `published_analysis_run_id`).
   - В `EstimatesTable`: фильтр по умолчанию **«Только основные»** (с переключателем «Все варианты разборов») + бейдж `Основная` / `Кандидат` + колонка «Модель / Агент».
2. **`ViewEstimate` + `CandidateRunsRelationManager`:**
   - В шапке `ViewEstimate`: кнопка **«Прогнать другой моделью / агентом»** (в Фазе 1 выбирается из доступных профилей; в Фазе 3 — каскадный выбор `Учётка → Модель → Effort` из `llm_execution_targets`) и кнопка **«Сделать основной»** (если открыта смета кандидата).
   - Вкладка/таблица **«Все разборы этого документа»** (`CandidateRunsRelationManager`): показывает все `prc_analysis_runs` этой версии документа — роль (`Основная` / `Кандидат`), источник/модель/effort, режим (`Оконный` / `Диалог с файлом`), статус выполнения (`Выполняется` / `Готова` / `Ошибка`), кол-во смет и строк, итоговая сумма, замечания валидатора, стоимость/токены, кнопки **«Сравнить с основной»** и **«Сделать основной»**.
3. **`CompareEstimateRunsPage`:**
   - Принимает `left_run_id` (по умолчанию `published_analysis_run_id`) и `right_run_id` (выбранный кандидат).
   - Показывает сводную таблицу (кол-во смет, строк, ожидалось/извлечено, статус покрытия, итоговая сумма, разделы, пометки неопределённости, стоимость) и построчное сопоставление смет по разделам/кодам/наименованиям (не только по `ordinal`!) + прямую кнопку **«Сделать правый вариант основным»**.
