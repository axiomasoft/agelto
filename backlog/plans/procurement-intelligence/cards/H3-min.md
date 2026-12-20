# Карточка H3-min · Append-only события членства документов в пакете (intel_package_membership_events) через DB::afterCommit fail-open (D05)

<!-- CARD-META
{
  "id": "H3-min",
  "title": "Append-only события членства документов в пакете (intel_package_membership_events) через DB::afterCommit fail-open (D05)",
  "phase": "00b",
  "wave": 7,
  "after": [
    "I0.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6a",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/intel/*_intel_package_membership_events*",
    "app/Repositories/Procurement/Crawler/DetailFinalizer.php",
    "app/Repositories/Procurement/Document/DocumentCatalogRepository.php",
    "app/Repositories/Procurement/Document/DocumentVersionRepository.php",
    "app/Repositories/Procurement/Document/DownloadFinalizer.php",
    "app/Repositories/Procurement/Intelligence/Membership/**",
    "tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php",
    "tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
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
  "context_inventory": "context-inventory/H3-min.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Создать партиционированную таблицу `intel_package_membership_events` в `agelto_intel` и фиксировать неизменяемые события `added|removed|hash_changed|restored` (корневые документы пакета) + публичный read-метод `membershipAsOf(int $procurementId, DateTimeImmutable $asOf)` (для `05.4`) строго через `DB::afterCommit()` fail-open — без сетевых/intel вызовов внутри `pgsql` транзакции `WorkFinalizer` и без добавления файлов в `app/Repositories/Procurement/Document/` (там уже 23/25!).

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/11-intel-storage.md`](../specs/11-intel-storage.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H3-min.json`](../context-inventory/H3-min.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- backlog/plans/procurement-intelligence/specs/11-intel-storage.md (§3 табл. 1 — точный DDL intel_package_membership_events, PARTITION BY RANGE (epoch_month), PK (epoch_month, id))
- app/Repositories/Procurement/Crawler/DetailFinalizer.php (L166-171 — вызывает DocumentCatalogRepository внутри TX WorkFinalizer!)
- app/Repositories/Procurement/Document/DocumentCatalogRepository.php (L37-168 upsertReference & reconcile — НЕ создавать новые файлы в этом каталоге, он на 23/25!)
- app/Repositories/Procurement/Document/DocumentVersionRepository.php (L42-134 observeBlobLocked — единственное место, где возникает hash_changed!) и DownloadFinalizer.php (L75-78)
- app/Services/Procurement/Process/Infrastructure/PostCommitSinks.php (L31-49 — идиома DB::afterCommit в Agelto)
- database/migrations/2026_07_04_100011_create_prc_procurements_table.php (L51 — published_at TIMESTAMPTZ NOT NULL -> epoch_month = date_trunc('month', published_at AT TIME ZONE 'UTC')::date)

## Предусловия
- Принятые зависимости (`after`): `I0.2`.
- Миграции БД: `ДА (только 1 migration lane одновременно)`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H3-min.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `database/migrations/intel/*_intel_package_membership_events*`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php`
- `app/Repositories/Procurement/Document/DocumentVersionRepository.php`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php`
- `app/Repositories/Procurement/Intelligence/Membership/**`
- `tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- database/migrations/intel/*_intel_package_membership_events*: PARTITION BY RANGE (epoch_month), PK (epoch_month, id), event_kind_id SMALLINT (1=added, 2=removed, 3=hash_changed, 4=restored), indexes (epoch_month, subject_kind_id, subject_id, observed_at) & (epoch_month, document_id, observed_at), initial partitions (динамически подхватывается IntelPartitionManager из I0.2!)
- app/Repositories/Procurement/Intelligence/Membership/PackageMembershipEventRepository.php (NEW): recordBatchFailOpen(list<MembershipEvent>), membershipAsOf(int $procurementId, DateTimeImmutable $asOf) (для 05.4!)
- DocumentCatalogRepository::{upsertReference,reconcile}: точно различать newly inserted (added) vs previously removed (restored) vs idempotent no-op (0 событий!) и возвращать список дельт
- DetailFinalizer::storeResult() & DownloadFinalizer::storeResult() + DocumentVersionRepository::observeBlobLocked(): регистрируют DB::afterCommit(fn () => $membershipRepo->recordBatchFailOpen(...))
### Читатели
- PackageMembershipEventRepository::membershipAsOf() -> используется в 05.4 (PackageDiff) и 06.1a (as_of)
### Писатели
- PackageMembershipEventRepository::recordBatchFailOpen() -> writes intel.intel_package_membership_events strictly inside DB::afterCommit() with try/catch fail-open
### Прямые SQL-ссылки и инварианты БД
- DocumentCatalogRepository::upsertReference(): detect transition via CTE/RETURNING ((xmax = 0) AS inserted, old_removed_at) so idempotent re-sync emits 0 duplicate events
- PackageMembershipEventRepository: INSERT INTO intel_package_membership_events (...) ON connection 'intel'
### Миграции и индексы
- database/migrations/intel/*_intel_package_membership_events* (connection 'intel', PARTITION BY RANGE (epoch_month), PK (epoch_month, id), indexes (epoch_month, subject_kind_id, subject_id, observed_at) & (epoch_month, document_id, observed_at), initial partitions [-1..+3m])

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать миграцию `database/migrations/intel/*_intel_package_membership_events*` по S11 §3 (`PARTITION BY RANGE (epoch_month)`, `PK (epoch_month, id)`, 2 индекса, стартовые партиции `[-1..+3m]`, чистый `down()`).
3. Создать `app/Repositories/Procurement/Intelligence/Membership/PackageMembershipEventRepository.php` (`recordBatchFailOpen` с `try/catch` + лог/метрика, и `membershipAsOf(int $procurementId, DateTimeImmutable $asOf)` для `05.4`). Новые классы класть СТРОГО сюда (в `Repositories/Procurement/Document/` уже 23/25!).
4. В `DocumentCatalogRepository::upsertReference()` и `reconcile()` точно возвращать дельты `added`/`removed`/`restored` (исключая no-op повторы), а в `DocumentVersionRepository::observeBlobLocked()` — дельту `hash_changed` при смене `blob_id` на существующем `head`.
5. В `DetailFinalizer::storeResult()` и `DownloadFinalizer::storeResult()` регистрировать отправку собранных дельт через `DB::afterCommit(fn () => ...)` с `epoch_month = date_trunc('month', published_at UTC)::date` (строго вне `pgsql` транзакции!).
6. Написать `PackageMembershipEventsTest.php` (`RefreshesIntelDatabase`, без внешней rollback-транзакции, чтобы срабатывал `DB::afterCommit`!) с проверкой `added`, `removed`, `restored`, `hash_changed`, 0 дублей, rollback `pgsql` -> 0 событий, отказ `intel` -> fail-open, `membershipAsOf()`, и прогнать все 6 gate-команд.
7. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Таблица `intel_package_membership_events` партиционирована по `epoch_month`, подхватывается `intel:partitions:ensure` и имеет чистый `down()`. | `PackageMembershipEventsTest` |
| `AC-2` | События `added`, `removed`, `restored`, `hash_changed` пишутся строго через `DB::afterCommit()` fail-open (0 дублей на повторе, 0 фантомов при rollback `pgsql`, 0 сбоев `detail`/`download` при падении `intel`). | `PackageMembershipEventsTest` |
| `AC-3` | `membershipAsOf()` точно восстанавливает состав на дату; `CommonInfoProcessorTest`, `DocumentIndexerTest`, `DownloadHandlerTest`, `check-domain-boundaries.php`, `DirectorySizeGuardTest` зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Повторная синхронизация detail с неизменным списком документов генерирует ровно 0 дублирующих added-событий
- **Негатив:** Rollback транзакции pgsql после upsertReference/reconcile/observeBlobLocked генерирует ровно 0 фантомных строк в intel_package_membership_events
- **Негатив:** Отказ/недоступность DB::connection('intel') (или отсутствующая партиция) перехватывается fail-open (лог/метрика), транзакция detail/download в pgsql коммитится успешно
- **Конкурентность / нагрузка:** DB::afterCommit() гарантирует отсутствие обращений к agelto_intel внутри pgsql транзакции WorkFinalizer
- **Конкурентность / нагрузка:** Полная последовательность added -> hash_changed -> removed -> restored корректно восстанавливается через membershipAsOf($procurementId, $asOf)
- **Порядок миграций:** После I0.2 (автоматически подхватывается IntelPartitionManager через pg_partitioned_table).
- **Идемпотентность:** Повторный detail/download без изменений создаёт 0 событий.
- **Откат:** down() удаляет партиционированную intel_package_membership_events; основная БД agelto не менялась.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
php scripts/check-domain-boundaries.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php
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
