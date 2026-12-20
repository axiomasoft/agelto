# Карточка H2c.2 · [PLAN_GAP] Оркестрация многотомных архивов (partN.rar, .r00, .z01) через PrepareHandler и Retention

<!-- CARD-META
{
  "id": "H2c.2",
  "title": "[PLAN_GAP] Оркестрация многотомных архивов (partN.rar, .r00, .z01) через PrepareHandler и Retention",
  "phase": "00b",
  "wave": 8,
  "after": [
    "H2c.1"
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
    "app/Services/Procurement/Document/PrepareHandler.php",
    "app/Repositories/Procurement/Document/PrepareSourceRepository.php",
    "app/Repositories/Procurement/Document/PrepareFinalizer.php",
    "app/Repositories/Procurement/Document/PrepareStorageRepository.php",
    "app/Repositories/Procurement/Document/DownloadFinalizer.php",
    "app/Repositories/Procurement/Document/BlobRetentionRepository.php",
    "app/Services/Procurement/Document/Retention/ArchiveMemberVerification.php",
    "app/Services/Procurement/Prepare/Archive/**",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "tests/Feature/Procurement/Document/Download/NestedBlobRetentionTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/NestedBlobRetentionTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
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
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/H2c.2.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `PLAN_GAP` — **ЗАПУСК ЗАПРЕЩЁН** до закрытия открытых вопросов в разделе ниже и перевода инвентаря в `GREEN`.

## Результат
Спроектировать и реализовать группировку многотомных архивов (`*.part1.rar`/`*.part2.rar`, `*.z01`) поверх 6 одноверсионных слоёв Prepare и Retention.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H2c.2.json`](../context-inventory/H2c.2.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Procurement/Document/PrepareHandler.php (L116, L191, L220 — ставит 1 файл source.$ext, теряя оригинальное имя part1.rar!)
- app/Repositories/Procurement/Document/PrepareSourceRepository.php (читает ровно 1 DocumentVersion)
- app/Services/Procurement/Prepare/Tools/tool_supervisor.py (L213-218, L325 — Landlock принимает один --input-file)
- app/Repositories/Procurement/Document/PrepareFinalizer.php (L359-372 — 1 parent_version_id)
- app/Services/Procurement/Document/Retention/ArchiveMemberVerification.php (L45-81 — проверяет ровно 1 archive blob при eviction)

## Предусловия
- Принятые зависимости (`after`): `H2c.1`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H2c.2.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Блокеры `PLAN_GAP` (открытые вопросы до запуска)
1. Какой терминальный статус и защиту от GC получают тома-компаньоны (part2.rar..partN.rar), чтобы они не падали в unprocessable и не удалялись BlobRetentionRepository раньше part1.rar?
2. Как реализован механизм ожидания и пробуждения (deferral/wake) между DownloadFinalizer и PrepareHandler, когда part1.rar приходит в prepare раньше окончания скачивания part2.rar, и какой таймаут ожидания отсутствующего тома?
3. Как рассчитывается временная квота PrepareStorageRepository и монтирование нескольких томов в tool_supervisor.py (повторяемый --input-file vs копирование в real_cwd)?

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Procurement/Document/PrepareHandler.php`
- `app/Repositories/Procurement/Document/PrepareSourceRepository.php`
- `app/Repositories/Procurement/Document/PrepareFinalizer.php`
- `app/Repositories/Procurement/Document/PrepareStorageRepository.php`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php`
- `app/Services/Procurement/Document/Retention/ArchiveMemberVerification.php`
- `app/Services/Procurement/Prepare/Archive/**`
- `app/Services/Procurement/Prepare/Tools/tool_supervisor.py`
- `tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- PrepareHandler, PrepareSourceRepository, PrepareFinalizer, PrepareStorageRepository, DownloadFinalizer, BlobRetentionRepository, ArchiveMemberVerification, tool_supervisor.py
### Читатели
- PrepareSourceRepository, ArchiveMemberVerification, BlobRetentionRepository
### Писатели
- PrepareFinalizer, DownloadFinalizer, PrepareStorageRepository

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. НЕ ЗАПУСКАТЬ ДО НАПИСАНИЯ СПЕКИ ЖИЗНЕННОГО ЦИКЛА МНОГОТОМНЫХ АРХИВОВ (PLAN_GAP).
3. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Зафиксирована спецификация статусов companion-томов, deferral/wake и GC-защиты в `ArchiveMemberVerification`. | Обновлённая карточка |
| `AC-2` | Полный и неполный многотомный архив проходят `MultiVolumeArchivePreparationTest` и `NestedBlobRetentionTest`. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Неполный многотомный архив (есть part1, отсутствует или битый part2) не виснет бесконечно и корректно классифицируется
- **Негатив:** GC не удаляет part2.rar раньше, чем извлечённые дочерние файлы проанализированы
- **Конкурентность / нагрузка:** Одновременное завершение download для part1.rar и part2.rar корректно будит prepare ровно один раз
- **Порядок миграций:** Может потребоваться колонка/связь volume_group на prc_documents — определить в спеке.
- **Идемпотентность:** Повторный prepare многотомного архива не дублирует дочерние документы.
- **Откат:** Откатить коммит H2c.2.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/NestedBlobRetentionTest.php
make core-test-file TEST_FILE=tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php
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
