# Аудит актуальности и пересечений тестов CI (26.12.2026)

[Замеры и критерии](README.md) · [План оптимизаций](01-optimization.md) · [Приёмка](02-acceptance.md) · [Задача аудита](03-test-relevance.md)

Отчёт Этапа 1: **ни один тест не удалён, CI gate и пороги покрытия не изменены**. Все предложения категорий **C/D** вынесены на согласование владельца.

## 1. Источник данных и сверка инвентаря (`f9169e47d`)

- **SHA:** `f9169e47d2ac46ed84138f9eeb38f46b82b78fd0` (Merge PR #54)
- **Свежий `scope=full`:** [run 51958043833](https://github.com/axiomasoft/agelto/actions/runs/51958043833) (`serial-1..5`, `random-104729/130363/155921`, `coverage-1..4`, `coverage-clover.xml`, `load-10/20`, `faults-1..3`)
- **Свежий `routine`:** [run 51957066264](https://github.com/axiomasoft/agelto/actions/runs/51957066264) (`unit`, `tests 1..6`, `faults 1..3`, `kit-contract`, `docs`)
- **Воспроизводимый скрипт:** [scripts/ci/audit-test-relevance.py](../../scripts/ci/audit-test-relevance.py) (только обезличенные агрегаты, без секретов и содержимого документов).

### Сводная сверка Pest ↔ JUnit

| Срез | Файлы | Объявления (`test`/`it`) | Исполнения JUnit | Пропуски / Дубли | Примечание |
| --- | ---: | ---: | ---: | ---: | --- |
| Диск (`tests/*Test.php`) | **896** (`Unit: 245`, `Feature: 614`, `Integration: 37`) | **5 370** (`5 302 test` + `68 it`, +28 dynamic) | — | 0 файлов без утверждений | — |
| `serial-4` (`51958043833`) | 895 | — | **7 606** | 0 расхождений | `LoadTest.php` вне `defaultTestSuite` |
| `random-104729` (`51958043833`) | 895 | — | **7 606** | 0 расхождений | Совпадает с `serial-4` 1-в-1 |
| `coverage-1..4` (`51958043833`) | 895 | — | **7 606** | `only_in_serial: 0`, `only_in_coverage: 0` | Сумма JUnit `4 535,3 с` (`4 652,1 с` wall) |
| `routine` (`51957066264`) | 895 | — | **7 606** | `routine_duplicates: 0`, `diff: 0` | Сумма JUnit `4 878,2 с` |
| `load (10)` / `load (20)` | 1 (`LoadTest.php`) | — | Отдельные прогоны | — | `33,3 / 32,9 мин` |

### Разделение `permanent-core` vs `frozen-unidock-layer`

По [дорожной карте](../README.md) слои `Prepare`, `Extraction`, `Analyzers` и внутренний `Intelligence/Ir` заморожены до вывода в `unidock` на Этапе 5. **Уникальные регрессии `frozen-unidock-layer` не предлагаются к удалению до паритета в `unidock`.**

| Слой | Файлы | Объявления | Исполнения (`serial`) | `serial` JUnit, с | `coverage` JUnit, с | `routine` JUnit, с |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| **`permanent-core`** | 612 (68,3%) | 3 513 | 5 101 | 2 124,8 (70,6%) | **3 108,3 (68,5%)** | 3 310,5 (67,9%) |
| **`frozen-unidock-layer`** | 284 (31,7%) | 1 857 | 2 505 | **883,7 (29,4%)** | **1 427,0 (31,5%)** | **1 567,8 (32,1%)** |
| **Итого** | **896** | **5 370** | **7 606** | **3 008,5** | **4 535,3** | **4 878,2** |

> **Автоматическая экономия на Этапе 5 (вывод `frozen-unidock-layer`):** уйдёт **`1 427,0 с` (`23,8 мин`)** суммы `coverage` (опустит `coverage` с `4 652 с` до `~3 225 с`, ниже лимита `4 000 с` с запасом `775 с`), **`883,7 с` (`14,7 мин`)** в `serial`/`profile` и **`1 567,8 с`** суммы `routine`.

## 2. Топ-10 областей по весу `coverage` (`51958043833`)

| Область | Файлы | Объявления | `coverage`, с | `routine`, с | Доля `frozen-unidock-layer` в `coverage` |
| --- | ---: | ---: | ---: | ---: | ---: |
| `Feature/Procurement/Document` | 69 | 565 | **650,1** | 915,3 | 232,5 с (35,8%) |
| `Integration/Procurement/Faults` | 7 | 8 | **535,4** | 528,2 | 0,0 с |
| `Feature/Procurement/Extraction` | 56 | 370 | **498,8** | 621,7 | 498,8 с (100%) |
| `Feature/Procurement/Process` | 69 | 534 | **406,9** | 399,1 | 0,0 с |
| `Feature/Procurement/Acquisition` | 85 | 444 | **297,4** | 351,9 | 2,6 с (0,9%) |
| `Feature/Procurement/Network` | 42 | 324 | **249,1** | 268,0 | 0,0 с |
| `Feature/Procurement/Intelligence` | 28 | 152 | **188,9** | 245,3 | 188,9 с (100%) |
| `Feature/Llm/Routing` | 18 | 145 | **171,6** | 228,8 | 0,0 с |
| `Unit/Procurement/Document` | 34 | 282 | **128,7** | 68,7 | 85,8 с (66,7%) |
| `Integration/Procurement/Concurrency` | 20 | 87 | **118,9** | 99,9 | 0,0 с |

## 3. Доказательные эксперименты для предложений категорий C и D

Все эксперименты проведены в изолированном worktree с немедленным откатом (`git checkout -- ...`), `agelto_dev` не затрагивался.

### C1. `ArchiveEntryValidatorTest.php` ↔ `ArchiveEntryValidatorUnitTest.php` (`permanent-core`)

- **Наблюдение:** [ArchiveEntryValidatorTest.php](../../tests/Unit/Procurement/Document/Archive/ArchiveEntryValidatorTest.php) (`11,7 с` coverage, `3,5 с` routine, 40 исполнений, полный Laravel) дублирует ~26 dataset-кейсов валидации путей, NFC/NFD, case-fold, encryption и resource metadata из standalone [ArchiveEntryValidatorUnitTest.php](../../tests/Unit/Procurement/Document/Archive/ArchiveEntryValidatorUnitTest.php) (`0,0 с` / `0,38 с` под PCOV, 60 исполнений). Уникальны в `ArchiveEntryValidatorTest.php` только 4–5 тестов на `ArchiveExtractor` / `7z -mhe=on` / `Process::fake()` / `ZipArchiveAdapter`.
- **Совместимость с `scenario-transfers.json`:** `ArchiveEntryValidatorTest.php` имеет `orig=26, tr=1` — перенос/снятие дублей требует записи трансфера в `tests/Fixtures/ProcessCore/scenario-transfers.json` (проверяется `ScenarioTransfersInventoryTest`).
- **Покрытие критичного файла:** `ArchiveEntryValidator.php` (порог 55%) на одном только `ArchiveEntryValidatorUnitTest.php` под PCOV даёт **76/76 (100,0%)**, `ArchiveEntryPath.php` — **13/13 (100,0%)**.
- **Эксперимент с дефектом:** в `ArchiveEntryPath.php` сломана проверка `=== '..'` → `=== '..NEVER..'`. Прогон `ArchiveEntryValidatorUnitTest.php` поймал **4 упавших теста за 0,11 с** (`4 failed, 56 passed`).
- **Риск:** нулевой при сохранении интеграционных тестов `ArchiveExtractor`/`7z`/`Process::fake()` и оформлении трансфера в `scenario-transfers.json`.

### C2. `ProcurementSiblingDeduplicatorTest.php` (тест 1) ↔ `ProcurementSiblingDeduplicatorUnitTest.php` (`permanent-core`)

- **Наблюдение:** первый тест в [ProcurementSiblingDeduplicatorTest.php](../../tests/Feature/Procurement/Document/Dedup/ProcurementSiblingDeduplicatorTest.php#L86) (`normalizeStem` + `formatPriority`) запускается с полным `ExecutionFixtures::truncateLedger()` + `DocumentStorageFixtures::reset()` в `beforeEach`, хотя полностью перекрыт [ProcurementSiblingDeduplicatorUnitTest.php](../../tests/Unit/Procurement/Document/ProcurementSiblingDeduplicatorUnitTest.php) (131 исполнение).
- **Совместимость:** `orig=0, tr=0`, критичные файлы не затронуты.
- **Эксперимент с дефектом:** в `ProcurementSiblingDeduplicator.php` сломан `normalizeStem` (`mb_strtolower` → `strtoupper`). Прогон `ProcurementSiblingDeduplicatorUnitTest.php` поймал **29 упавших тестов** (`29 failed, 102 passed`).
- **Риск:** нулевой; вдобавок сам `ProcurementSiblingDeduplicatorUnitTest.php` (`19,4 с` coverage) относится к категории **B** (отделить 2–3 теста со `Storage::fake()` и перевести остальные ~125 чистых кейсов в standalone → экономия `~16 с` coverage).

### C3. `Unit/Support/EnumPresentationTest.php` ↔ `Feature/Admin/Panel/EnumPresentationTest.php` (`permanent-core`)

- **Наблюдение:** в [Unit/Support/EnumPresentationTest.php](../../tests/Unit/Support/EnumPresentationTest.php) (`6,5 с` coverage, 39 исполнений) 38 из 39 кейсов не используют Laravel; единственный тест с `app(AgeltoPromptScopePresentation::class)` (строка 134) частично перекрывается с [Feature/Admin/Panel/EnumPresentationTest.php](../../tests/Feature/Admin/Panel/EnumPresentationTest.php) (`0,2 с`, `orig=1`).
- **Эксперимент с дефектом:** в `AdminPresentation.php` сломан `->label()` → `->value`. Тест поймал падение в `AdminPresentation::workReason` (`1 failed, 38 passed`).
- **Предложение:** объединить 1 Laravel-тест в `Feature/Admin/Panel/EnumPresentationTest.php` и перевести 38 чистых кейсов `Unit/Support/EnumPresentationTest.php` в standalone (`6,5 с -> ~0,2 с`).
- **Риск:** нулевой (`orig=1` в Feature-файле сохраняется).

### D-кандидаты (кандидаты на вывод / `retire`)

На текущем `main` (`f9169e47d`) **прямых мёртвых тестов или файлов с нулевыми утверждениями не обнаружено** (`zero_assert_files: []`). Выявлен **условный D-кандидат**:
- [LegacyDesktopV1ContractTest.php](../../tests/Feature/Procurement/BrowseHub/LegacyDesktopV1ContractTest.php) (`5,3 с` cov / `5,6 с` rout) + [LegacyDesktopObservationTest.php](../../tests/Unit/Procurement/BrowseHub/LegacyDesktopObservationTest.php) (`2,0 с` cov / `0,7 с` rout) — тег `permanent-core` (`orig=0, tr=0`). **Сейчас — категория A**, т.к. `LegacyDesktopV1CompatibilityController` и `ObserveDesktopTraffic` ещё присутствуют в production. Станут **категорией D (`retire`, −7,3 с cov)** сразу после вывода маршрутов `/api/desktop/v1/*`.

## 4. Ранжированная таблица экономии (категории B, C, D и Этап 5)

| # | Кластер / файлы | Слой | Категория | Экономия JUnit (`serial`), с | Экономия `coverage` (сумма), с | Эффект на критический путь | Риск / совместимость |
| ---: | --- | --- | :---: | ---: | ---: | --- | --- |
| 1 | 70 автономных Unit-файлов без жёстких маркеров Laravel (`DeterministicSpreadsheetEstimateParserTest`, `RowQualityTest`, `PlatformsDomainLayoutTest`, `FlowEstimateParserTest`, `TechSpecProposalTest`, `CheckpointCodecTest`, `AgentHubWireCodecTest` и др. — замена `base_path`/`resource_path`/`str`) | 37 `perm` / 33 `froz` | **B** | ~40 с | **~110 с** | −25–35 с `coverage` max-shard; −15 с `unit` | Низкий; обязательна PCOV Clover-сверка `Only in S: 0` (как в Волне 2 для 53 файлов) |
| 2 | [BlobRetentionGcTest.php](../../tests/Feature/Procurement/Document/Storage/BlobRetentionGcTest.php) (85 исполнений, per-case `StoredDocumentFixtures::reset()` + `Artisan::call`) | `permanent-core` | **B** | ~25–35 с | **~25–35 с** | −10 с `coverage` / −30 с `routine` shard | Средний; сохранить все 85 матричных кейсов, укрупнив read-only проверки без повторного reset |
| 3 | [ProcurementSiblingDeduplicatorUnitTest.php](../../tests/Unit/Procurement/Document/ProcurementSiblingDeduplicatorUnitTest.php) (131 исполнение) + 1-й тест [Feature/ProcurementSiblingDeduplicatorTest.php](../../tests/Feature/Procurement/Document/Dedup/ProcurementSiblingDeduplicatorTest.php) | `permanent-core` | **B + C2** | ~6 с | **~16–18 с** | −5 с `coverage` / −5 с `unit` | Низкий; доказано экспериментом C2 (`orig=0, tr=0`) |
| 4 | [CanonicalContractTest.php](../../tests/Feature/Procurement/Extraction/CanonicalContractTest.php) (39 исполнений, per-case DB/seed для in-memory `StructuredTaskValidator`) | `frozen-unidock-layer` | **B** | ~8 с | **~12–13 с** | −4 с `coverage` / −7 с `routine` | Низкий; не удалять кейсы, объединить in-memory проверки в общий setup |
| 5 | [ArchiveEntryValidatorTest.php](../../tests/Unit/Procurement/Document/Archive/ArchiveEntryValidatorTest.php) ↔ [ArchiveEntryValidatorUnitTest.php](../../tests/Unit/Procurement/Document/Archive/ArchiveEntryValidatorUnitTest.php) | `permanent-core` | **C1** | ~3 с | **~8–9 с** | −3 с `coverage` / −2,5 с `unit` | Нулевой при записи трансфера в `scenario-transfers.json` (`orig=26`); `ArchiveEntryValidator.php` 100% покрыт unit-тестом |
| 6 | [Unit/Support/EnumPresentationTest.php](../../tests/Unit/Support/EnumPresentationTest.php) ↔ [Feature/Admin/Panel/EnumPresentationTest.php](../../tests/Feature/Admin/Panel/EnumPresentationTest.php) | `permanent-core` | **B + C3** | ~2 с | **~6,3 с** | −2 с `coverage` / −2 с `unit` | Нулевой; доказано экспериментом C3 |
| 7 | Архитектурные тесты `tests/Unit/Architecture/*` (`CoreKnowsNoDocumentTypeTest` 10,2 с и др., замена `base_path()`) | `permanent-core` | **B** | ~8 с | **~25–30 с** | −8 с `coverage` / −5 с `unit` | Низкий (чистый static scan файлов) |
| 8 | **Автоматический вывод `frozen-unidock-layer` (Этап 5, 284 файла)** | `frozen-unidock-layer` | **Этап 5 (сейчас A)** | **883,7 с (14,7 мин)** | **1 427,0 с (23,8 мин)** | −14,7 мин `serial`/`profile`; −6 мин `coverage` max-shard | Уходит только после подписания паритета `unidock` |
| 9 | Условный D: `LegacyDesktopV1ContractTest` + `LegacyDesktopObservationTest` | `permanent-core` | **D после вывода v1 (сейчас A)** | ~5 с | **7,3 с** | −2 с `coverage` | Только после удаления `/api/desktop/v1/*` |

### Категория A (оставить без изменений — ключевые тяжёлые кластеры)

- `Integration/Procurement/Faults/*` (`535,4 с` coverage, `permanent-core`): реальные краши Horizon/Relay/БД; критичны для гарантий Process Core.
- `Feature/Llm/Routing/RoutingGoldenParityTest.php` (`56,7 с` coverage, `71,6 с` routine, `permanent-core`): 4 200 golden-сценариев маршрутизации LLM.
- `Feature/Procurement/Document/Download/DownloadHandlerTest.php` (`57,0 с`, `permanent-core`) и `Feature/Procurement/Process/*` (`406,9 с`, `permanent-core`): контракты загрузки, контроля и восстановления.
- `Feature/Procurement/Extraction/*` (`498,8 с`, `frozen-unidock-layer`), `Feature/Procurement/Document/Prepare/*` (`232,5 с`, `frozen-unidock-layer`): сохранять до паритета `unidock`.

## 5. Открытые вопросы на согласование владельца

1. **Согласовать выполнение C1 (`ArchiveEntryValidatorTest`), C2 (`ProcurementSiblingDeduplicatorTest` тест 1) и C3 (`EnumPresentationTest`)** с оформлением трансфера для 26 кейсов C1 в `scenario-transfers.json` (~30–33 с экономии `coverage` вместе с переводом C2/C3 в standalone).
2. **Согласовать пакет категории B (Волна 3):** перевод 70 автономных Unit-файлов (с заменой `base_path()`/`resource_path()`) и оптимизацию setup `BlobRetentionGcTest` / `CanonicalContractTest` (~165–185 с экономии `coverage`, 0 удалённых проверок).
3. **Подтвердить статус `/api/desktop/v1/*`:** если legacy desktop v1 уже снят с эксплуатации на станциях, можно вывести контроллер и 2 тестовых файла (−7,3 с `coverage`).
4. **Приоритет против Этапа 5:** поскольку вывод `frozen-unidock-layer` сам снимает `1 427 с` `coverage` и `14,7 мин` `serial`/`profile`, стоит ли инвестировать в глубокий рефакторинг `Feature/Procurement/Extraction/*` (`AgentHubAsyncDialogueExtractionTest` 107,5 с) до Этапа 5? Рекомендация: **не тратить время на `frozen-unidock-layer`**, сфокусироваться на `permanent-core` (B1–B3, C1–C3).
