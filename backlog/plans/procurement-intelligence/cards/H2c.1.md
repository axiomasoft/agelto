# Карточка H2c.1 · Починка распаковки однотомных .rar (RAR4/RAR5) под строгим Landlock+Seccomp sandbox (часть 1/2 от H2c)

<!-- CARD-META
{
  "id": "H2c.1",
  "title": "Починка распаковки однотомных .rar (RAR4/RAR5) под строгим Landlock+Seccomp sandbox (часть 1/2 от H2c)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "S0"
  ],
  "integrationAfter": [
    "H2b"
  ],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php",
    "app/Services/Procurement/Prepare/Archive/ArchiveAdapterSupport.php",
    "app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "docker/php/Dockerfile",
    "docker/tests/document-preparation-contract.sh",
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Archive/ArchiveStrategyTest.php",
    "tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "bash docker/tests/ci-contract.sh",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStrategyTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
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
  "impact_inventory_required": false,
  "preflight_required": true,
  "reviewer": {
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/H2c.1.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Устранить 100% провалов однотомных `.rar` (1 405 ошибок `gnustep-base: Couldn't open file /proc/<pid>/cmdline` и `/tmp/gs.dpkg-architecture.*: Permission denied` под Landlock) путём перехода в `RarArchiveAdapter` на sandbox-чистый экстрактор без `gnustep-base` (`bsdtar` из Debian-пакета `libarchive-tools` с поддержкой RAR4/RAR5, установленный в `docker/php/Dockerfile` `app-base` рядом с `7zip`), либо безопасного изолированного env без открытия `/tmp` и без ослабления Landlock/Seccomp.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H2c.1.json`](../context-inventory/H2c.1.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php (L47-175 — lsar/unar через ArchiveAdapterSupport::runTool)
- app/Services/Procurement/Prepare/Archive/ArchiveAdapterSupport.php
- app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php (L29-41 ALLOWED_ENV)
- app/Services/Procurement/Prepare/Tools/tool_supervisor.py (L312-331 Landlock: /proc/self only, /tmp denied!)
- docker/php/Dockerfile (L26-44 app-base: python3 7zip unar; добавить libarchive-tools/bsdtar без non-free репозиториев!)
- tests/Feature/Procurement/Document/Archive/{ArchiveStrategyTest,ArchiveStorageAndRecursionTest}.php и tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php

## Предусловия
- Принятые зависимости (`after`): `S0`.
- Интеграционные зависимости (`integrationAfter`): `H2b`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H2c.1.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php`
- `app/Services/Procurement/Prepare/Archive/ArchiveAdapterSupport.php`
- `app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php`
- `app/Services/Procurement/Prepare/Tools/tool_supervisor.py`
- `docker/php/Dockerfile`
- `docker/tests/document-preparation-contract.sh`
- `tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- docker/php/Dockerfile (app-base): install libarchive-tools (bsdtar supports RAR4/RAR5 without gnustep-base, /proc/<pid>/cmdline or /tmp!) + command -v bsdtar check
- app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php: listEntries() & extractEntry() using bsdtar (with fallback detection & strict path/symlink/ratio/size/depth enforcement from config/ai.php)
- BoundedToolProcess.php & tool_supervisor.py: keep Landlock (/tmp strictly denied!) and Seccomp strictly enforced
### Читатели
- ArchiveStrategy, ArchivePrepareStrategy, ArchiveMemberVerification (uses RarArchiveAdapter in app/horizon too -> hence app-base in Dockerfile!)
### Писатели
- RarArchiveAdapter -> writes extracted entries strictly inside real_cwd workspace
### Прямые SQL-ссылки и инварианты БД
- Verified dev-DB evidence: 1405 rows prc_documents WHERE extension='rar' AND unprocessable_reason='archive_unsupported' -> 'Couldn't open file /proc/<pid>/cmdline when starting gnustep-base; Permission denied'

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. В `docker/php/Dockerfile` (стадия `app-base`) установить Debian-пакет `libarchive-tools` (`bsdtar`, без non-free, без `gnustep-base`) и добавить `command -v bsdtar` в проверку сборки (при необходимости обновить `docker/tests/document-preparation-contract.sh`).
3. Перевести `app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php` на `bsdtar` (под `BoundedToolProcess` + `tool_supervisor.py`, не ослабляя Landlock `/tmp` и Seccomp!): строгий листинг записей, проверка пароля/шифрования, path traversal, symlinks, лимитов `config/ai.php` (`max_depth`, `max_files`, `max_total_mb`, `max_entry_mb`, `max_ratio`) и детерминированная классификация неполного многотомного `.partN.rar`.
4. Написать `tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php` (реальные RAR4 + RAR5 с кириллицей, вложенными папками, паролем, path traversal, zip-bomb, неполным part1.rar под полным Landlock/Seccomp) и прогнать все 7 gate-команд.
5. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Реальные однотомные RAR4 и RAR5 (включая кириллицу) успешно распаковываются под полным Landlock+Seccomp без доступа к `/tmp` и `/proc/<pid>/cmdline`. | `RarArchivePreparationTest`, `PrepareSandboxTest` |
| `AC-2` | Path traversal, symlinks, пароль, zip-bomb и лимиты `config/ai.php` жёстко блокируются; 0 утечек tmp-резервов. | `RarArchivePreparationTest`, `ToolCleanupUnconfirmedTest` |
| `AC-3` | `ci-contract.sh`, `ArchiveStrategyTest`, `ArchiveStorageAndRecursionTest`, `DirectorySizeGuardTest` зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Path traversal (../evil.txt), symlink-записи, запароленный RAR, zip-bomb (max_ratio/max_total_mb/max_entry_mb/max_files/max_depth) и битый RAR -> детерминированные ArchiveValidationException / ArchivePasswordProtectedException / ArchiveUnsupportedException
- **Негатив:** Часть многотомного архива (archive.part2.rar или part1 без part2) -> детерминированный понятный отказ (не gnustep-base /proc или /tmp Permission denied!)
- **Негатив:** Landlock по-прежнему жёстко запрещает запись в /tmp (PrepareSandboxTest зелёный!)
- **Конкурентность / нагрузка:** Параллельная распаковка 2 .rar в изолированных workspace без утечки процессов и временных файлов (ToolCleanupUnconfirmedTest зелёный)
- **Порядок миграций:** Нет миграций БД. Требуется пересборка образа agelto_core_test (make core-test-up) при правке docker/php/Dockerfile.
- **Идемпотентность:** Повторная распаковка одного .rar даёт одинаковый набор записей и SHA-256.
- **Откат:** Откатить коммит H2c.1.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
bash docker/tests/ci-contract.sh
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStrategyTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php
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
