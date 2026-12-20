# Карточка H2a.1 · Маршрутизация не-сметного .xml (извещения/протоколы/ООЗ) в безопасный text/plain без ломки NativeEstimateStrategy (часть 1/2 от H2a)

<!-- CARD-META
{
  "id": "H2a.1",
  "title": "Маршрутизация не-сметного .xml (извещения/протоколы/ООЗ) в безопасный text/plain без ломки NativeEstimateStrategy (часть 1/2 от H2a)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "S0"
  ],
  "integrationAfter": [
    "H2b"
  ],
  "executor": {
    "model": "gemini-helium-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/DocumentFormatRegistry.php",
    "app/Services/Procurement/Prepare/DocumentFormatInspector.php",
    "app/Services/Procurement/Prepare/NativeEstimateFormatDetector.php",
    "app/Services/Procurement/Prepare/NativeEstimateParser.php",
    "app/Services/Procurement/Prepare/Strategies/NativeEstimateStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/NativeEstimatePrepareStrategy.php",
    "app/Services/Procurement/Prepare/PrepareStageDispatcher.php",
    "app/Services/Procurement/Prepare/DocumentPreparer.php",
    "app/Services/Procurement/Document/DocumentExtensionDetector.php",
    "app/Services/Procurement/Prepare/Tools/GenericXmlTextExtractor.php",
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatContractTest.php",
    "tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "tests/Unit/Architecture/DocumentFormatRegistryTest.php",
    "tests/Unit/Architecture/ScreeningContractTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatContractTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DocumentFormatRegistryTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/ScreeningContractTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00b-hygiene.md",
    "specs/07-sources.md",
    "specs/14-invariants-and-non-regression.md"
  ],
  "card_contract": {
    "self_contained": true,
    "mechanical_scope": true,
    "max_fix_rounds": 2,
    "semantic_blocked_terminal": true,
    "review_same_candidate_sha": true,
    "review_findings_must_reference_acceptance_item": true,
    "r2_new_requirements_forbidden": true
  },
  "impact_inventory_required": false,
  "preflight_required": true,
  "reviewer": {
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/H2a.1.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Устранить потерю ~487 не-сметных `.xml` файлов ЕИС (извещения, ООЗ, протоколы, контракты) в `Prepare`: сохранив закрытый 15-элементный `DocumentFormat` (без ломки `DocumentFormatRegistryTest`/`ScreeningContractTest`!), ветвить `.xml` по `NativeEstimateFormatDetector` — сметные `.gge`/`.gsfx`/GrandSmeta/ARPS XML остаются `RepresentationKind::StructuredXml`, а валидный не-сметный XML извлекается в безопасный `RepresentationKind::Text` (`text/plain`) через XXE-защищённый `GenericXmlTextExtractor` (`LIBXML_NONET`, запрет `DOCTYPE`/`ENTITY`).

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H2a.1.json`](../context-inventory/H2a.1.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Procurement/Prepare/DocumentFormatRegistry.php (L16-61 — маппинг DocumentFormat::Xml -> NativeEstimateStrategy)
- app/Services/Procurement/Prepare/NativeEstimateFormatDetector.php (L32-93 — GrandSmetaXml, ArpsXml, GgeXml, Gsfx; null для не-сметных XML)
- app/Services/Procurement/Prepare/NativeEstimateParser.php (L62-66 — бросает RuntimeException при null)
- app/Services/Procurement/Prepare/Dispatcher/NativeEstimatePrepareStrategy.php (L57-91) & Strategies/NativeEstimateStrategy.php (L51-75)
- app/Repositories/Procurement/Ai/ScreeningFinalizer.php (L371 — isStructuredXmlRepresentation проверяет RepresentationKind::StructuredXml -> не-сметный XML ОБЯЗАН выдавать Text, НЕ StructuredXml!)
- tests/Support/Documents/DocumentFormatContract.php, tests/Unit/Architecture/{DocumentFormatRegistryTest,ScreeningContractTest}.php

## Предусловия
- Принятые зависимости (`after`): `S0`.
- Интеграционные зависимости (`integrationAfter`): `H2b`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H2a.1.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Procurement/Prepare/DocumentFormatRegistry.php`
- `app/Services/Procurement/Prepare/DocumentFormatInspector.php`
- `app/Services/Procurement/Prepare/NativeEstimateFormatDetector.php`
- `app/Services/Procurement/Prepare/NativeEstimateParser.php`
- `app/Services/Procurement/Prepare/Strategies/NativeEstimateStrategy.php`
- `app/Services/Procurement/Prepare/Dispatcher/NativeEstimatePrepareStrategy.php`
- `app/Services/Procurement/Prepare/PrepareStageDispatcher.php`
- `app/Services/Procurement/Prepare/DocumentPreparer.php`
- `app/Services/Procurement/Document/DocumentExtensionDetector.php`
- `app/Services/Procurement/Prepare/Tools/GenericXmlTextExtractor.php`
- `tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- app/Services/Procurement/Prepare/Tools/GenericXmlTextExtractor.php (NEW): XXE-hardened DOMDocument/XMLReader (LIBXML_NONET, reject <!DOCTYPE/<!ENTITY, deterministic hierarchical text output)
- NativeEstimatePrepareStrategy::execute() & NativeEstimateStrategy::process(): when NativeEstimateFormatDetector::detect() === null -> call GenericXmlTextExtractor and publish RepresentationKind::Text (mime: text/plain, NOT StructuredXml!)
- DocumentFormatInspector / DocumentExtensionDetector: verify UTF-8/UTF-16/Windows-1251 XML with BOM/whitespace passes inspection cleanly
### Читатели
- PrepareStageDispatcher, DocumentPreparer, ScreeningFinalizer (L371 isStructuredXmlRepresentation)
### Писатели
- NativeEstimatePrepareStrategy -> PreparedArtifactPublisher::publishString() (StructuredXml for estimates, Text for non-estimate XML)

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать `app/Services/Procurement/Prepare/Tools/GenericXmlTextExtractor.php`: строгая проверка отсутствия `<!DOCTYPE`/`<!ENTITY` (анти-XXE), `LIBXML_NONET | LIBXML_NONET`, поддержка UTF-8/Windows-1251/BOM, детерминированное плоское текстовое представление с тегами/атрибутами и ограничением размера.
3. В `NativeEstimatePrepareStrategy::execute()` и `NativeEstimateStrategy::process()` при `NativeEstimateFormatDetector::detect() === null` (для расширения `.xml`) вызывать `GenericXmlTextExtractor` и публиковать строго `RepresentationKind::Text` (`mime: 'text/plain'`), НЕ `StructuredXml`.
4. Убедиться, что `DocumentFormatInspector` и `DocumentExtensionDetector` корректно принимают валидный XML с UTF-8 BOM / ведущими пробелами и не классифицируют его как `FormatMismatch`.
5. Написать `tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php` (сметный XML -> `StructuredXml`, не-сметный XML ЕИС -> `Text`, XXE -> reject, битый XML -> `UnreadableFormat`) и прогнать все 7 gate-команд.
6. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Не-сметный XML ЕИС (извещение/ООЗ/протокол) конвертируется в `RepresentationKind::Text` (`text/plain`), не попадает в `StructuredXml` и не падает в `UnreadableFormat`. | `DocumentFormatRoutingTest` |
| `AC-2` | XXE (`<!DOCTYPE`/`<!ENTITY`) жёстко отклоняется; сметные `.gge`/`.gsfx`/GrandSmeta/ARPS XML сохраняют `StructuredXml`. | `DocumentFormatRoutingTest`, `GsfxStrategyTest` |
| `AC-3` | `DocumentFormatContractTest`, `DocumentFormatRegistryTest`, `ScreeningContractTest`, `PrepareStageDispatcherTest`, `DirectorySizeGuardTest` зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** XML с <!DOCTYPE foo [<!ENTITY xxe SYSTEM 'file:///etc/passwd'>]> -> жёстко отклоняется (UnreadableFormat, 0 чтения файлов/сети, 0 XXE expansion)
- **Негатив:** Битый/усечённый XML -> UnprocessableReason::UnreadableFormat
- **Негатив:** Нативный сметный XML (.gge / GrandSmeta / ARPS / .gsfx) по-прежнему даёт RepresentationKind::StructuredXml (0 регрессий смет!)
- **Негатив:** Не-сметный XML (извещение ЕИС / ООЗ / протокол) даёт RepresentationKind::Text (text/plain), НЕ StructuredXml (не попадает в NativeEstimateTrack!)
- **Конкурентность / нагрузка:** Чистый stateless парсер; повторный разбор того же XML даёт побитово одинаковый text и content_hash
- **Порядок миграций:** Нет миграций БД.
- **Идемпотентность:** Детерминированный XML->text вывод.
- **Откат:** Откатить коммит H2a.1; сметный NativeEstimateTrack и DocumentFormatContract не менялись.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatContractTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/DocumentFormatRegistryTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/ScreeningContractTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php
```

## Единый чек-лист исполнителя и ревьюера
| Проверка | Исполнитель | Ревьюер | Доказательство |
|---|---|---|---|
| `candidate SHA` совпадает | [ ] | [ ] | `git rev-parse HEAD` |
| diff строго внутри `writeSet` (нет секретов/vendor) | [ ] | [ ] | `git diff --name-only` + write-set receipt |
| все `AC-1..AC-N`, негативные и конкурентные тесты выполнены | [ ] | [ ] | лог `rig-gate` на каждый `AC-*` |
| `existing_regression_files` зелёные без ослабления | [ ] | [ ] | gate receipt |
| замечания ревьюера привязаны к `AC-*`, нет новых требований в R2 | [ ] | [ ] | verdict `APPROVED` |

## Ограниченный цикл исправления
- Round 1 исправляет только замечания, привязанные к конкретному `AC-*`.
- Round 2 допускает только дельту по тем же замечаниям. Новые требования в R2 запрещены.
- После 2 раундов supervisor сохраняет candidate, переводит карточку в `BLOCKED` с RCA (`SPEC_OR_PLAN_GAP` | `IMPLEMENTATION` | `ENVIRONMENT`) и не запускает бесконечный цикл.
