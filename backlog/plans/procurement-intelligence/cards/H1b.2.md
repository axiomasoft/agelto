# Карточка H1b.2 · Парсеры ЕИС (по итогам H0): лоты prc_lots + фикс UNIQUE prc_bids + intel_lot_profiles + совместные закупки (часть 2/2 от H1b)

<!-- CARD-META
{
  "id": "H1b.2",
  "title": "Парсеры ЕИС (по итогам H0): лоты prc_lots + фикс UNIQUE prc_bids + intel_lot_profiles + совместные закупки (часть 2/2 от H1b)",
  "phase": "00b",
  "wave": 10,
  "after": [
    "H0",
    "H1b.1",
    "I0.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6c",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/*_prc_bids_lot_unique*",
    "database/migrations/intel/*_intel_lot_profiles*",
    "app/Dto/Procurement/Details/**",
    "app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Platforms/Eis/Card/PartiesParser.php",
    "app/Services/Platforms/Eis/Card/SupplierResultsParser.php",
    "app/Services/Platforms/Eis/EisDetailSource.php",
    "app/Services/Procurement/Detail/CommonInfoProcessor.php",
    "app/Services/Procurement/Detail/OrganizationPartiesProcessor.php",
    "app/Services/Procurement/Detail/SupplierResultsProcessor.php",
    "app/Repositories/Procurement/ProcurementDetailStoreRepository.php",
    "app/Repositories/Procurement/Crawler/DetailFinalizer.php",
    "app/Repositories/Procurement/Intelligence/Lots/**",
    "tests/Support/ProcessCore/SchemaInventory.php",
    "tests/Support/ProcessCore/schema-inventory.json",
    "docs/dev/process-schema.md",
    "docker/tests/process-core/test_schema_inventory.py",
    "tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Acquisition/Details/SupplierResultsProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/ProtocolAwardTest.php",
    "tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-manifest-check",
    "python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/SupplierResultsProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ProtocolAwardTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00b-hygiene.md",
    "specs/07-sources.md",
    "specs/11-intel-storage.md",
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
  "context_inventory": "context-inventory/H1b.2.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
По матрице и фикстурам `H0`: исправить `UNIQUE`-индексы `prc_bids` в `agelto` (включить `lot_id NULLS NOT DISTINCT`, чтобы один поставщик мог податься на Лот 1 и Лот 2 без `23505`!), создать таблицу `intel_lot_profiles` в `agelto_intel`, реализовать запись явных лотов в `prc_lots` (без создания фиктивных лотов для однолотовой закупки!), привязку `lot_id` в `prc_items`/`prc_bids`/`prc_awards`, разбор совместных закупок и post-commit fail-open запись в `intel_lot_profiles`.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/11-intel-storage.md`](../specs/11-intel-storage.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H1b.2.json`](../context-inventory/H1b.2.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- backlog/plans/procurement-intelligence/evidence/eis-lots-and-fields-audit.md (результат H0) & tests/Fixtures/Platforms/Eis/field-audit/**
- backlog/plans/procurement-intelligence/specs/11-intel-storage.md (§3 табл. 8 — DDL intel_lot_profiles, primary_category_term_id INTEGER NULL без FK до 04.2!)
- database/migrations/2026_07_04_100014_create_prc_lots_table.php & 2026_07_04_100021_create_prc_bids_table.php (L59-67 — UNIQUE индексы prc_bids БЕЗ lot_id!)
- app/Repositories/Procurement/ProcurementDetailStoreRepository.php (L37-60 — upsertItem без lot_id!)
- app/Repositories/Procurement/Crawler/DetailFinalizer.php (L68 hasMultipleWinners!) & app/Services/Platforms/Eis/EisDetailSource.php (L84, L520)
- app/Services/Procurement/Detail/{CommonInfoProcessor,OrganizationPartiesProcessor,SupplierResultsProcessor}.php

## Предусловия
- Принятые зависимости (`after`): `H0`, `H1b.1`, `I0.2`.
- Миграции БД: `ДА (только 1 migration lane одновременно)`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H1b.2.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `database/migrations/*_prc_bids_lot_unique*`
- `database/migrations/intel/*_intel_lot_profiles*`
- `app/Dto/Procurement/Details/**`
- `app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php`
- `app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php`
- `app/Services/Platforms/Eis/Card/CommonInfoParser.php`
- `app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php`
- `app/Services/Platforms/Eis/Card/PartiesParser.php`
- `app/Services/Platforms/Eis/Card/SupplierResultsParser.php`
- `app/Services/Platforms/Eis/EisDetailSource.php`
- `app/Services/Procurement/Detail/CommonInfoProcessor.php`
- `app/Services/Procurement/Detail/OrganizationPartiesProcessor.php`
- `app/Services/Procurement/Detail/SupplierResultsProcessor.php`
- `app/Repositories/Procurement/ProcurementDetailStoreRepository.php`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php`
- `app/Repositories/Procurement/Intelligence/Lots/**`
- `tests/Support/ProcessCore/SchemaInventory.php`
- `tests/Support/ProcessCore/schema-inventory.json`
- `docs/dev/process-schema.md`
- `docker/tests/process-core/test_schema_inventory.py`
- `tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- database/migrations/*_prc_bids_lot_unique*: recreate prc_bids_identified_participant_unique & prc_bids_anonymous_participant_unique including lot_id NULLS NOT DISTINCT
- database/migrations/intel/*_intel_lot_profiles*: non-partitioned intel_lot_profiles (PK id UUID, UNIQUE(procurement_id, lot_external_key), index (primary_category_term_id, procurement_id) WHERE tenant_id IS NULL)
- ProcurementDetailStoreRepository: upsertLot(), deleteLotsMissing(), lot-aware upsertItem(procurement_id, lot_id, position_number), lot-aware bids/awards
- SupplierResultsData (+ list<AwardData> $awards alongside legacy ?AwardData $award), DetailFinalizer & EisDetailSource (allow distinct winner per lot while still flagging multiple winners within ONE lot!)
- app/Repositories/Procurement/Intelligence/Lots/LotProfileRepository.php: upsertProfilesFailOpen() via DB::afterCommit()
### Читатели
- 04.2 (adds FK intel_lot_profiles.primary_category_term_id -> intel_taxonomy_terms(id))
- 05.3 (updates intel_lot_profiles coverage/summary), 06.1a (lot_id facet)
### Писатели
- ProcurementDetailStoreRepository -> prc_lots, prc_items.lot_id, prc_bids.lot_id, prc_awards.lot_id (inside pgsql TX)
- LotProfileRepository -> intel.intel_lot_profiles (strictly via DB::afterCommit() fail-open!)
### Прямые SQL-ссылки и инварианты БД
- CREATE UNIQUE INDEX prc_bids_identified_participant_unique ON prc_bids (procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE organization_id IS NOT NULL
- CREATE UNIQUE INDEX prc_bids_anonymous_participant_unique ON prc_bids (procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE organization_id IS NULL AND participant_ordinal IS NOT NULL
- INSERT INTO intel_lot_profiles (...) ON CONFLICT (procurement_id, lot_external_key) DO UPDATE SET ... WHERE intel_lot_profiles.input_signature_hash IS DISTINCT FROM EXCLUDED.input_signature_hash
### Миграции и индексы
- agelto (pgsql): update 2 partial UNIQUE indexes on prc_bids to include lot_id NULLS NOT DISTINCT (synchronized in SchemaInventory!)
- agelto_intel (intel): CREATE TABLE intel_lot_profiles (PK id UUID, UNIQUE (procurement_id, lot_external_key), INDEX (primary_category_term_id, procurement_id) WHERE tenant_id IS NULL)

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать `pgsql`-миграцию `database/migrations/*_prc_bids_lot_unique*` (добавить `lot_id` в оба partial `UNIQUE` индекса `prc_bids` с `NULLS NOT DISTINCT`, синхронизировать `SchemaInventory`) и `intel`-миграцию `database/migrations/intel/*_intel_lot_profiles*` строго по S11 §3 (без FK на `intel_taxonomy_terms` — его добавит `04.2`!).
3. Добавить `LotData`, расширить `ProcurementSnapshot`, `SupplierResultsData` (список `awards` по лотам), `DetailValueCodec` (обратная совместимость!) и `ProcurementDetailStoreRepository` (`upsertLot`, `deleteLotsMissing`, lot-aware `upsertItem`/`bids`/`awards`).
4. По матрице и фикстурам `H0` обновить `CommonInfoParser`, `EisXmlNoticeParser`, `PartiesParser`, `SupplierResultsParser`, `EisDetailSource`, `CommonInfoProcessor`, `OrganizationPartiesProcessor`, `SupplierResultsProcessor` и `DetailFinalizer` (разрешить разных победителей на разных лотах; не создавать фиктивные лоты в `prc_lots`!).
5. Реализовать `app/Repositories/Procurement/Intelligence/Lots/LotProfileRepository.php` (`upsertProfilesFailOpen` через `DB::afterCommit()` в `DetailFinalizer`: `binding_id=1` для явных лотов, `binding_id=2` для однолотовых закупок).
6. Написать `EisLotsAndJointProcurementTest.php` (`RefreshesIntelDatabase`, на фикстурах `H0`) и прогнать все 9 gate-команд.
7. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | `prc_bids` допускает одного участника на разные лоты без `23505`; `prc_lots` заполняется только явными лотами; `intel_lot_profiles` фиксирует `binding_id=1` или `2` fail-open через `DB::afterCommit()`. | `EisLotsAndJointProcurementTest` |
| `AC-2` | Совместная закупка сохраняет организатора и N заказчиков; многолотовая закупка корректно привязывает `lot_id` в `prc_items`, `prc_bids`, `prc_awards` и разных победителей по лотам. | `EisLotsAndJointProcurementTest` |
| `AC-3` | Все 9 gate-команд (`make core-manifest-check`, `check-domain-boundaries.php`, `CommonInfoProcessorTest`, `SupplierResultsProcessorTest`, `ProtocolAwardTest`, `SupplierResultsParserTest`, `DirectorySizeGuardTest`) зелёные. | gate suite + Astra `r6c` |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Однолотовая закупка 44-ФЗ без явных лотов: 0 строк в prc_lots и ровно 1 строка в intel_lot_profiles (binding_id=2 single_procurement_scope, lot_id=NULL)
- **Негатив:** Многолотовая закупка с 1 участником на Лот 1 и Лот 2 + разными победителями по Лоту 1 и Лоту 2: нет PG 23505 на prc_bids и нет ложного hasMultipleWinners()
- **Негатив:** Два победителя внутри ОДНОГО лота по-прежнему детектируются как неоднозначность
- **Негатив:** Отказ DB::connection('intel') не срывает detail sync (fail-open); rollback pgsql эмитит 0 строк в intel_lot_profiles
- **Конкурентность / нагрузка:** Повторный detail sync с неизменным input_signature_hash идемпотентно не перезаписывает intel_lot_profiles
- **Конкурентность / нагрузка:** Совместная закупка (Организатор + N заказчиков) сохраняет organizer + N customer в prc_procurement_parties без схлопывания
- **Порядок миграций:** После H0, H1b.1 и I0.2 (предусловие для 04.2 FK на intel_lot_profiles!).
- **Идемпотентность:** Повторная синхронизация лотов/позиций/профилей не создаёт дублей.
- **Откат:** down() откатывает intel_lot_profiles в intel и возвращает прежние 2 индекса prc_bids в pgsql.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
php scripts/check-domain-boundaries.php
make core-manifest-check
python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/SupplierResultsProcessorTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ProtocolAwardTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php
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
