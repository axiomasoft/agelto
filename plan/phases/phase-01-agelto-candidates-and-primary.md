# Фаза 1 — Параллельные candidate runs и ручной выбор основной сметы в Agelto

- **Репозиторий:** `/home/vostrikov/projects/agelto/agelto`
- **Исполнитель:** `codex -m gpt-6.2-astra` (`model_reasoning_effort = "high"`)
- **Независимые ревьюеры:** `Gemini 4 Neon` (`high`, `--mode plan`) **и** `Grok` (`high`, `--permission-mode plan`)
- **Цель фазы:** дать оператору Agelto возможность запускать **параллельные** экспериментальные переразборы сметы на уже разобранной версии документа (пока используя существующие/тестовые профили `AnalysisProviderConnections`), сравнивать полученные комплекты смет с основной сметой и свободно перещёлкивать основную смету (`A → B → C → A`) без влияния на дефолтный авто-пайплайн.

**Опорные спецификации и примеры:**
- [specs/01-agelto-candidate-runs-and-primary.md](../specs/01-agelto-candidate-runs-and-primary.md)
- [specs/05-testing-and-verification.md](../specs/05-testing-and-verification.md) (сценарии `S1..S6`)
- [examples/migrations/agelto_01_candidate_runs_and_promotions.sql](../examples/migrations/agelto_01_candidate_runs_and_promotions.sql)
- [examples/php/candidate_and_primary_contracts.php](../examples/php/candidate_and_primary_contracts.php)

---

## Задачи фазы

1. **Миграция БД и инвентарь схемы:**
   - Создать миграцию `database/migrations/2026_11_29_100000_add_candidate_runs_and_promotions.php` по эталону `examples/migrations/agelto_01_candidate_runs_and_promotions.sql`:
     - колонки `run_role` (`default | candidate`), `input_mode` (`windowed_structured | attached_document_dialogue`), `basis_run_id` в `prc_analysis_runs` (защищены существующим `prc_analysis_immutable_guard()`);
     - append-only таблица `prc_analysis_promotions` (`selection_revision`, `command_id UNIQUE`, `from_run_id`, `to_run_id`, `to_publication_digest`, `actor_id`, `reason`, `occurred_at`) с триггером запрета `UPDATE`/`DELETE`;
     - расширение `CHECK` по `analysis_provenance_schema_version IN (1, 2)` на 5 таблицах смет (подготовка под Фазу 3).
   - Обновить `tests/Support/ProcessCore/schema-inventory.json`.

2. **Enums и DTO:**
   - `app/Enums/Procurement/Ai/AnalysisRunRole.php` (`Default = 'default'`, `Candidate = 'candidate'`).
   - `app/Enums/Procurement/Ai/AnalysisInputMode.php` (`WindowedStructured = 'windowed_structured'`, `AttachedDocumentDialogue = 'attached_document_dialogue'`).
   - Обновить `AnalysisRunSnapshot` (добавить `runRole`, `inputMode`, `basisRunId` с дефолтами для обратной совместимости).
   - Создать `app/Dto/Procurement/Ai/Execution/CanonicalEstimateDocument.php` (единый DTO для `EstimateWriter`).

3. **Process Core Fencing для параллельных кандидатов:**
   - `app/Repositories/Procurement/Ai/AnalysisRepository.php`:
     - добавить `startCandidateLocked(int $documentId, AnalysisRunSnapshot $run): void` (блокировки `prc_documents → prc_document_versions`, проверка `current_version_id` и `head_generation`, вставка `prc_analysis_runs` с `generation = 1`, **без** изменения `current_analysis_run_id`, `analysis_generation`, `published_analysis_run_id`);
     - обновить `getRun()`.
   - `app/Repositories/Procurement/Process/Support/SubjectRowLoader.php` и `app/Services/Procurement/Process/Execution/SubjectLockResolver.php`:
     - загружать `run_role` для `SubjectKind::AnalysisRun`;
     - для `candidate` в `inputInvalidated()` проверять `document.current_version_id`, `document.head_generation`, `recipeHash` и `resultGeneration` — **не требуя** совпадения `version.current_analysis_run_id` и `version.analysis_generation`!
     - для `default` сохранить 100% прежних проверок.
   - `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php`:
     - в **обоих** методах `linkLocked()` и `current()` для `candidate` разрешать только работу, напрямую связанную с этим `run_id` (`w.analysis_run_id = r.id` или `w.analysis_window_id IN (windows of r.id)`), исключив широкое совпадение по `document_version_id`.

4. **Разделение материализации и активации + общий `EstimateWriter`:**
   - Вынести запись смет/разделов/позиций/ресурсов/итогов из `PublicationRepository::storeEstimate()` в `app/Services/Procurement/Extraction/Publication/EstimateWriter.php`.
   - `app/Repositories/Procurement/Ai/PublicationRepository.php`:
     - разделить `storeResult()` на `materializeLocked()` (выполняется для `default` и `candidate`) и `activatePrimaryLocked()` (выполняется автоматически только для `default`, если не было ручного переключения после старта этого `default`-прогона);
     - для `candidate` не менять `prc_document_versions.published_analysis_run_id` и не трогать активную строку `prc_ai_analyses`.
   - `app/Repositories/Procurement/Ai/AnalysisResultProjectionRepository.php`:
     - вынести `activateExtractionLocked(AnalysisRunSnapshot $run, ContentHash $digest, ProcessUuid $activationCommandId): int`, используя UUID из `$activationCommandId` (обеспечивает цикл `A → B → C → A` без нарушения immutable-триггера `superseded_at`).
   - `app/Repositories/Procurement/Ai/AnalysisPromotionRepository.php`:
     - чтение `currentSelectionRevisionLocked(int $documentVersionId)`, проверка идемпотентности `findByCommandId()`, вставка записи в `prc_analysis_promotions`.
   - `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php`:
     - статус `candidate` вычисляется по его собственной работе (без ложного `superseded` и без привязки к `screening` версии); добавить `is_primary`.

5. **Actions (`LaunchCandidateAnalysisAction` и `SelectPrimaryEstimateAction`):**
   - `app/Services/Procurement/Extraction/Orchestration/LaunchCandidateAnalysisAction.php`:
     - идемпотентный запуск `windowed_structured` кандидата с выбранным профилем из `AnalysisProviderConnections` (переиспользует запечатанный `PageSourceManifest` и планы смет из `basisRun`, создаёт собственные `prc_analysis_windows` и `ExtractionWindowInput` work items, проверяет лимит параллельных кандидатов на документ).
   - `app/Services/Procurement/Extraction/Orchestration/SelectPrimaryEstimateAction.php`:
     - атомарное ручное переключение `published_analysis_run_id` под `prc_documents → prc_document_versions → prc_analysis_runs` с CAS по `expected_selection_revision`, обновлением проекции `activateExtractionLocked()` и записью в `prc_analysis_promotions`.

6. **Filament Admin UI:**
   - `app/Models/Procurement/Estimate/Estimate.php`: `scopePrimary()` (с поддержкой legacy `analysis_id` при `published_analysis_run_id IS NULL`), связь `analysisRun()`, аксессор `is_primary`.
   - `app/Filament/Resources/Procurement/Estimates/EstimateResource.php` и `EstimatesTable.php`: дефолтный фильтр «Только основные» + переключатель «Все варианты», бейдж `Основная` / `Кандидат`, колонка «Модель».
   - `app/Filament/Resources/Procurement/Estimates/Pages/ViewEstimate.php`: action «Прогнать другой моделью» и action «Сделать основной».
   - `app/Filament/Resources/Procurement/Estimates/RelationManagers/CandidateRunsRelationManager.php`: список всех разборов этой версии документа (статус, модель, режим, кол-во смет/строк, сумма, замечания, стоимость, кнопки «Сравнить» и «Сделать основной»).
   - `app/Filament/Resources/Procurement/Estimates/Pages/CompareEstimateRunsPage.php`: экран сравнения A vs B (разделы, строки, итоги, покрытие, замечания валидатора, кнопка «Сделать правый вариант основным»).

7. **Тесты (`S1..S6`):**
   - Создать `tests/Feature/ProcessCore/Llm/CandidateRunsAndPrimarySelectionTest.php` с русскими именами тестов, покрывающий все сценарии `S1..S6` из `specs/05-testing-and-verification.md`, включая реальный параллелизм, обратный порядок завершения, `A → B → C → A`, ABA-конфликт, смену `head_generation` в полёте, изоляцию `AnalysisRequestRepository` и legacy-совместимость.

---

## Гейт приёмки Фазы 1

```bash
make core-test-up
make core-quality
make core-test-file TEST_FILE=tests/Feature/ProcessCore/Llm/CandidateRunsAndPrimarySelectionTest.php
make core-test-ai
make core-test-concurrency
make core-test-regression
```
- Все команды выходят с `exit 0`.
- `DomainLayoutTest` и `CoreKnowsNoDocumentTypeTest` зелёные.
- Получен вердикт `APPROVED` от **Gemini 4 Neon** и **Grok** (read-only ревью).
