# Карточка H1b.1 · Парсеры ЕИС: структурированные характеристики КТРУ/ОКПД2 в prc_items.characteristics (часть 1/2 от H1b, без H0 и без миграций)

<!-- CARD-META
{
  "id": "H1b.1",
  "title": "Парсеры ЕИС: структурированные характеристики КТРУ/ОКПД2 в prc_items.characteristics (часть 1/2 от H1b, без H0 и без миграций)",
  "phase": "00b",
  "wave": 9,
  "after": [
    "H1a.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6c",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Platforms/Eis/Card/CardDomHelper.php",
    "app/Dto/Procurement/Details/PurchaseItemRowData.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "app/Services/Procurement/Detail/CommonInfoProcessor.php",
    "tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php"
  ],
  "existing_regression_files": [
    "tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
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
    "model": "gpt-6.3-astra",
    "reasoning_effort": "high",
    "family": "codex"
  },
  "context_inventory": "context-inventory/H1b.1.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Извлекать структурированные характеристики КТРУ/ОКПД2 (имя, код, min/max, включительность, единица, обязательность/инструкция заполнения) в `CommonInfoParser::buildPurchaseItems()` и `EisXmlNoticeParser`, сохраняя их как канонический JSON в существующей колонке `prc_items.characteristics` (`TEXT NULL`, без миграции БД!) с обратной совместимостью `DetailValueCodec`.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H1b.1.json`](../context-inventory/H1b.1.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- database/migrations/2026_07_04_100015_create_prc_items_table.php (L36 — characteristics TEXT NULL!)
- app/Services/Platforms/Eis/Card/CommonInfoParser.php (buildPurchaseItems — сейчас characteristics: null)
- app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php (KTRU characteristics nodes в XML 44-ФЗ)
- app/Dto/Procurement/Details/PurchaseItemRowData.php & app/Services/Procurement/Detail/CommonInfoProcessor.php
- app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php

## Предусловия
- Принятые зависимости (`after`): `H1a.2`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H1b.1.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Platforms/Eis/Card/CommonInfoParser.php`
- `app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php`
- `app/Services/Platforms/Eis/Card/CardDomHelper.php`
- `app/Dto/Procurement/Details/PurchaseItemRowData.php`
- `app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php`
- `app/Services/Procurement/Detail/CommonInfoProcessor.php`
- `tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- CommonInfoParser::buildPurchaseItems() & EisXmlNoticeParser::extractPurchaseItems(): parse KTRU characteristics list -> canonical JSON string {'schema':'ktru-characteristics/1','items':[{'code','name','value_type','values':[...],'min','max','unit','mandatory','filling_instruction'}]}
- PurchaseItemRowData & CommonInfoProcessor: pass characteristics JSON string into prc_items.characteristics (null if absent)
- DetailValueCodec: preserve backwards-compatible unpack of legacy PurchaseItemRowData
### Читатели
- 04.2 (intel_searchable_facts projection reads prc_items.characteristics JSON)
- PurchaseItem model (app/Models/Procurement/PurchaseItem.php)
### Писатели
- CommonInfoProcessor -> ProcurementDetailStoreRepository::upsertItem() -> prc_items.characteristics

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. В `CommonInfoParser::buildPurchaseItems()` и `EisXmlNoticeParser` реализовать разбор характеристик КТРУ (код, наименование, тип, диапазон `min`/`max`, значения, единица, обязательность/инструкция) в канонический JSON `ktru-characteristics/1` (`null` при отсутствии характеристик).
3. Проверить передачу через `PurchaseItemRowData`, `DetailValueCodec` и `CommonInfoProcessor` в `prc_items.characteristics`.
4. Написать `tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php` и прогнать все 5 gate-команд.
5. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Характеристики КТРУ из HTML и XML 44-ФЗ сохраняются в `prc_items.characteristics` в каноническом JSON `ktru-characteristics/1`; отсутствие характеристик даёт `NULL`. | `EisKtruCharacteristicsTest` |
| `AC-2` | `CommonInfoParserTest`, `CommonInfoProcessorTest`, `EisAlternativeSourcesTest`, `DirectorySizeGuardTest` зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Позиция без таблицы характеристик КТРУ оставляет characteristics = null (НЕ пустой JSON)
- **Негатив:** Неполные/частичные XML-узлы характеристик не роняют парсинг всей позиции
- **Негатив:** Старый снимок PurchaseItemRowData декодируется DetailValueCodec без ошибок
- **Конкурентность / нагрузка:** Повторный CommonInfoProcessor идемпотентно сохраняет идентичный канонический JSON характеристик
- **Порядок миграций:** Нет миграций БД (использует существующую prc_items.characteristics TEXT NULL).
- **Идемпотентность:** Каноническая сериализация даёт идентичную строку при повторе.
- **Откат:** Откатить коммит H1b.1.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php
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
