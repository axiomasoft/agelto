# Карточка H1a.1 · Парсеры ЕИС (1/2): полная строка ikz, 17 колонок prc_eis_details (nullable 5 bool) и обратная совместимость DetailValueCodec

<!-- CARD-META
{
  "id": "H1a.1",
  "title": "Парсеры ЕИС (1/2): полная строка ikz, 17 колонок prc_eis_details (nullable 5 bool) и обратная совместимость DetailValueCodec",
  "phase": "00b",
  "wave": 8,
  "after": [
    "H3-min",
    "M1.7"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-helium-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6b",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/*_prc_eis_details_nullable_booleans*",
    "app/Dto/Platforms/Eis/EisDetailExtension.php",
    "app/Repositories/Platforms/Eis/EisDetailStoreRepository.php",
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/CardDomHelper.php",
    "app/Services/Platforms/Eis/Card/EisIkzParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "tests/Support/ProcessCore/SchemaInventory.php",
    "tests/Support/ProcessCore/schema-inventory.json",
    "docs/dev/process-schema.md",
    "docker/tests/process-core/test_schema_inventory.py",
    "tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php"
  ],
  "new_test_files": [
    "tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php"
  ],
  "existing_regression_files": [
    "tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-manifest-check",
    "python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php",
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
  "impact_inventory_required": true,
  "preflight_required": true,
  "reviewer": {
    "model": "gpt-6.3-astra",
    "reasoning_effort": "high",
    "family": "codex"
  },
  "context_inventory": "context-inventory/H1a.1.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Передавать полную 36-значную строку `ikz` и 17 существующих колонок `prc_eis_details` через `CommonInfoParser`, `EisXmlNoticeParser`, `EisDetailExtension` и `EisDetailStoreRepository::write()`, сделать 5 булевых колонок `prc_eis_details` nullable (чтобы `NULL` = неизвестно не подменялось на `false` = «нет требования»!) и научить `DetailValueCodec::unpack()` обратно-совместимо читать старые 14-полевые снимки `prc_revisions` без `Detail fields mismatch`.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H1a.1.json`](../context-inventory/H1a.1.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- database/migrations/2026_07_04_100017_create_prc_eis_details_table.php (L38,41,45-47 — 5 boolean NOT NULL DEFAULT false + все 32 колонки!)
- app/Dto/Platforms/Eis/EisDetailExtension.php & app/Repositories/Platforms/Eis/EisDetailStoreRepository.php (L17-19)
- app/Services/Platforms/Eis/Card/{CommonInfoParser,CardDomHelper,EisIkzParser,EisXmlNoticeParser}.php
- app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php (L201-208 — жёсткая проверка array_keys($raw) !== $expected сломает чтение старых prc_revisions!)
- tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php & tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php

## Предусловия
- Принятые зависимости (`after`): `H3-min`, `M1.7`.
- Миграции БД: `ДА (только 1 migration lane одновременно)`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H1a.1.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `database/migrations/*_prc_eis_details_nullable_booleans*`
- `app/Dto/Platforms/Eis/EisDetailExtension.php`
- `app/Repositories/Platforms/Eis/EisDetailStoreRepository.php`
- `app/Services/Platforms/Eis/Card/CommonInfoParser.php`
- `app/Services/Platforms/Eis/Card/CardDomHelper.php`
- `app/Services/Platforms/Eis/Card/EisIkzParser.php`
- `app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php`
- `app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php`
- `tests/Support/ProcessCore/SchemaInventory.php`
- `tests/Support/ProcessCore/schema-inventory.json`
- `docs/dev/process-schema.md`
- `docker/tests/process-core/test_schema_inventory.py`
- `tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- database/migrations/*_prc_eis_details_nullable_booleans*: DROP NOT NULL + DROP DEFAULT on bid_security_required, performance_security_required, is_smp_only, anti_dumping_applied, treasury_support
- DetailValueCodec::unpack(): allow optional/defaulted constructor parameters when unpacking legacy versioned DTO snapshots from prc_revisions/prc_detail_snapshots
- EisDetailExtension: add 17 nullable properties (all defaulted to null for backwards compatibility!)
- CommonInfoParser, CardDomHelper::parseIkz, EisIkzParser, EisXmlNoticeParser: pass full 36-digit ikz + 17 prc_eis_details fields without turning missing values into false
- EisDetailStoreRepository::write(): persist all 32 columns (preserving NULL vs false semantics)
### Читатели
- HeadSnapshot::make() -> DetailValueCodec::unpack() on historical prc_revisions.snapshot['extension']
- EisDetails model (app/Models/Platforms/Eis/EisDetails.php)
### Писатели
- EisDetailStoreRepository::write() (единственный writer prc_eis_details — ExtensionSingleWriterTest!)
### Прямые SQL-ссылки и инварианты БД
- ALTER TABLE prc_eis_details ALTER COLUMN bid_security_required DROP NOT NULL, ALTER COLUMN bid_security_required DROP DEFAULT, ... (5 cols)
### Миграции и индексы
- prc_eis_details: 5 boolean columns changed from NOT NULL DEFAULT false to NULL (distinguishes NULL='not observed' from false='explicitly not required'); synchronized in SchemaInventory.

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать миграцию `database/migrations/*_prc_eis_details_nullable_booleans*` (сделать 5 булевых колонок nullable, убрать default `false`, чистый `down()`) и синхронизировать `SchemaInventory`.
3. В `DetailValueCodec::unpack()` поддержать опциональные параметры конструктора со значением по умолчанию при распаковке старых снимков `EisDetailExtension` (не ослабляя проверку неизвестных ключей!).
4. Расширить `EisDetailExtension` 17 nullable-полями (все default `null`), обновить `CommonInfoParser`, `CardDomHelper`, `EisIkzParser`, `EisXmlNoticeParser` (полный 36-значный `ikz` + 17 полей) и `EisDetailStoreRepository::write()`.
5. Написать `tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php` (включая тест распаковки старого 14-полевого снимка, `NULL` vs `false`, битый ИКЗ) и прогнать все 9 gate-команд.
6. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Полный 36-значный `ikz` и 17 полей `prc_eis_details` извлекаются из HTML и XML и сохраняются через `EisDetailStoreRepository::write()`; отсутствующие флаги остаются `NULL`. | `EisDetailsExtractionTest` |
| `AC-2` | Исторический 14-полевой `EisDetailExtension` из `prc_revisions` распаковывается `DetailValueCodec::unpack()` без ошибок. | `EisDetailsExtractionTest` |
| `AC-3` | Все 6 регрессий (`CommonInfoParserTest`, `EisAlternativeSourcesTest`, `EisParsersHardeningTest`, `CommonInfoProcessorTest`, `ExtensionSingleWriterTest`, `DirectorySizeGuardTest`) и `make core-manifest-check` зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Старый 14-полевой JSON prc_revisions.snapshot['extension'] декодируется через DetailValueCodec::unpack() без Detail fields mismatch (новые поля = null)
- **Негатив:** Отсутствие блока обеспечения/нацрежима в HTML/XML оставляет NULL (НЕ false!)
- **Негатив:** Битый/неполный ИКЗ (<36 цифр или нецифровой) оставляет ikz = null
- **Конкурентность / нагрузка:** Повторный EisDetailStoreRepository::write() идемпотентен и не затирает заполненные поля значением NULL при частичном обновлении
- **Порядок миграций:** После M1.7 и H3-min (не пересекается с M1 SchemaInventory!).
- **Идемпотентность:** Повторный парсинг HTML/XML даёт идентичный EisDetailExtension.
- **Откат:** down() заполняет NULL->false и возвращает NOT NULL DEFAULT false; старый код не падает.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-manifest-check
python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisParsersHardeningTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php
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
