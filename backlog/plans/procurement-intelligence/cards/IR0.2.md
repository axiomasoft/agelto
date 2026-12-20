# Карточка IR0.2 · Команда intel:replay:from-ir и расширяемый реестр IrReplayAdapter (часть 2/2 от IR0, после 03.2)

<!-- CARD-META
{
  "id": "IR0.2",
  "title": "Команда intel:replay:from-ir и расширяемый реестр IrReplayAdapter (часть 2/2 от IR0, после 03.2)",
  "phase": "00d",
  "wave": 12,
  "after": [
    "IR0.1",
    "03.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php",
    "app/Services/Procurement/Intelligence/Ir/Replay/**",
    "app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php",
    "tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00d-document-ir.md",
    "specs/12-document-ir-and-promotion.md",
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
  "context_inventory": "context-inventory/IR0.2.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Реализовать команду `intel:replay:from-ir` (`--scope=estimates|tech_spec|all`, `--procurement-id=`, `--kind-hint=`, `--builder-version=`, `--limit=`, `--dry-run`), SQL-чистый `ReplayCandidateRepository` (`encode(content_hash, 'hex')` для `BYTEA`) и расширяемый `IrReplayAdapter` для воспроизводимого replay из `intel_document_ir` после удаления бинарного оригинала.

## Контекст и материалы
- Фаза: [`phases/00d-document-ir.md`](../phases/00d-document-ir.md)
- Нормативный материал: [`phases/00d-document-ir.md`](../phases/00d-document-ir.md)
- Нормативный материал: [`specs/12-document-ir-and-promotion.md`](../specs/12-document-ir-and-promotion.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/IR0.2.json`](../context-inventory/IR0.2.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- backlog/plans/procurement-intelligence/specs/12-document-ir-and-promotion.md (§1-§3 — replay без повторного скачивания, пропуск ocr_low и redacted_at)
- backlog/plans/procurement-intelligence/phases/00d-document-ir.md (шаги 5-6)
- database/migrations/2026_07_04_100019_create_prc_document_versions_table.php (L37 — content_hash BYTEA 32 байта!)
- app/Support/Files/Sha256Cast.php (L17-40 — hex/bytea конверсия)
- app/Services/Procurement/Intelligence/Ir/DocumentIrStore.php (из IR0.1)
- scripts/check-domain-boundaries.php

## Предусловия
- Принятые зависимости (`after`): `IR0.1`, `03.2`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/IR0.2.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php`
- `app/Services/Procurement/Intelligence/Ir/Replay/**`
- `app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php`
- `tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php: cursorCandidates() (reads prc_document_versions with encode(content_hash, 'hex') AS content_sha256, filters procurement_id/limit)
- app/Services/Procurement/Intelligence/Ir/Replay/IrReplayAdapter.php (interface)
- app/Services/Procurement/Intelligence/Ir/Replay/{IrReplayRegistry,EstimateIrReplayAdapter,TechSpecIrReplayAdapter,IrReplayReport}.php
- app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php: signature 'intel:replay:from-ir'
### Читатели
- ReplayCandidateRepository -> reads prc_document_versions + prc_documents on connection 'pgsql' (encode(content_hash, 'hex'))
- DocumentIrStore -> reads intel_document_ir on connection 'intel' by content_sha256
### Писатели
- ReplayFromIrCommand (--dry-run: 0 writes; apply: delegates strictly to selected IrReplayAdapter without modifying prc_document_blobs or triggering downloads)
### Прямые SQL-ссылки и инварианты БД
- app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php: SELECT v.id, d.procurement_id, encode(v.content_hash, 'hex') AS content_sha256 FROM prc_document_versions v JOIN prc_documents d ON d.id = v.document_id WHERE d.current_version_id = v.id AND d.removed_at IS NULL ...

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать `app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php` с курсорным чтением `prc_document_versions` (`encode(v.content_hash, 'hex') AS content_sha256`!) и фильтрами `--procurement-id`, `--limit`.
3. Создать интерфейс `IrReplayAdapter`, реестр `IrReplayRegistry`, адаптеры `EstimateIrReplayAdapter` и `TechSpecIrReplayAdapter` (поверх валидатора/контракта `02.2`/`03.2`) и DTO отчёта `IrReplayReport` в `app/Services/Procurement/Intelligence/Ir/Replay/`.
4. Создать `app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php` (`intel:replay:from-ir --scope=estimates|tech_spec|all --procurement-id= --kind-hint= --builder-version= --limit= --dry-run`) с явными счётчиками `processed`, `skipped_ocr_low`, `skipped_redacted`, `skipped_missing_ir`, `errors`.
5. Написать `tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php` (`RefreshesIntelDatabase`), доказав работу после eviction оригинала, пропуск `ocr_low` и `redacted_at`, и отсутствие записей в `--dry-run`.
6. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | `intel:replay:from-ir` успешно читает `BYTEA content_hash` через `ReplayCandidateRepository`, достаёт IR после удаления исходного блоба оригинала и не ставит download-задачи. | `ReplayFromIrTest` |
| `AC-2` | `ocr_quality = ocr_low` и `redacted_at IS NOT NULL` явно пропускаются со статистикой в отчёте; `--dry-run` не пишет в БД. | `ReplayFromIrTest` |
| `AC-3` | `php scripts/check-domain-boundaries.php` и `DirectorySizeGuardTest` зелёные. | CLI + `DirectorySizeGuardTest` |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Документ с ocr_quality=ocr_low (3) пропускается с явным счётчиком skipped_ocr_low и причиной в отчёте
- **Негатив:** Документ с redacted_at IS NOT NULL (152-ФЗ) пропускается с явным счётчиком skipped_redacted и без чтения байтов
- **Негатив:** Отсутствующий в intel_document_ir content_sha256 -> skipped_missing_ir без падения команды
- **Негатив:** Неизвестное значение --scope -> non-zero exit code валидации до чтения БД
- **Негатив:** --dry-run не выполняет ни одной записи в pgsql и intel
- **Конкурентность / нагрузка:** Повторный запуск intel:replay:from-ir с тем же --limit/--procurement-id идемпотентен и не создаёт дублей
- **Конкурентность / нагрузка:** Replay работает при полностью удалённом (evicted_at IS NOT NULL) исходном блобе оригинала и не ставит download-работы
- **Порядок миграций:** Нет миграций БД.
- **Идемпотентность:** --dry-run чисто read-only; повторный replay детерминированно возвращает ту же статистику.
- **Откат:** Откатить коммит IR0.2; живой конвейер и intel_document_ir не затрагиваются.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
php scripts/check-domain-boundaries.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php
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
