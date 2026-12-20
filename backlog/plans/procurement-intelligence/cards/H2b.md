# Карточка H2b · [PLAN_GAP] Починка LibreOffice Signal 11 для .doc (2700 conversion_failed в horizon-prepare)

<!-- CARD-META
{
  "id": "H2b",
  "title": "[PLAN_GAP] Починка LibreOffice Signal 11 для .doc (2700 conversion_failed в horizon-prepare)",
  "phase": "00b",
  "wave": 5,
  "after": [
    "S0"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/Strategies/WordStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/WordPrepareStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/LibreOfficeTextPreparer.php",
    "app/Services/Procurement/Prepare/Tools/LibreOfficeConverter.php",
    "app/Services/Procurement/Prepare/Tools/libreoffice_export.py",
    "app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "app/Services/Procurement/Prepare/LibreOfficeRetryPolicy.php",
    "tests/Fixtures/Documents/Prepare/**",
    "tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Prepare/LibreOfficeConverterTest.php",
    "tests/Feature/Procurement/Document/Prepare/LibreOfficeKitTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php",
    "tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeConverterTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeKitTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php",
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
  "context_inventory": "context-inventory/H2b.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `PLAN_GAP` — **ЗАПУСК ЗАПРЕЩЁН** до закрытия открытых вопросов в разделе ниже и перевода инвентаря в `GREEN`.

## Результат
Воспроизвести и устранить `Fatal exception: Signal 11` (`libuno_sal.so.3` — 2 700 провалов `.doc` в dev-БД) в связке `LibreOfficeConverter` / `libreoffice_export.py` / `BoundedToolProcess` (`RLIMIT_AS=2 GiB`, `ALLOWED_ENV`) / `tool_supervisor.py` (без ослабления Landlock/Seccomp!), добавив покрытие реальным `soffice`/LOK, RTF-as-`.doc` и чистым reaper'ом процессов.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H2b.json`](../context-inventory/H2b.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Procurement/Prepare/Tools/LibreOfficeConverter.php (L34-103 — путь LOK libmergedlo.so vs CLI soffice)
- app/Services/Procurement/Prepare/Tools/libreoffice_export.py (L42-73 — ctypes libmergedlo.so + os._exit(0))
- app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php (L25-41 DEFAULT_MEMORY_BYTES=2GiB, ALLOWED_ENV; L337-373)
- app/Services/Procurement/Prepare/Tools/tool_supervisor.py (L255-437 — RLIMIT_AS, Landlock /tmp denied, Seccomp bind/connect denied, stripped env SAL_USE_VCLPLUGIN/XDG_*)
- app/Services/Procurement/Prepare/LibreOfficeRetryPolicy.php
- docker/php/install-prepare-tools.sh (установка libreoffice-writer/calc + 99-agelto-hardening.xcd в prepare-base)
- tests/Feature/Procurement/Document/Prepare/{LibreOfficeConverterTest,LibreOfficeKitTest,PrepareSandboxTest}.php

## Предусловия
- Принятые зависимости (`after`): `S0`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H2b.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Блокеры `PLAN_GAP` (открытые вопросы до запуска)
1. Приложить в tests/Fixtures/Documents/Prepare/ 2-3 обезличенных реальных .doc файла из 2700 провалов dev-БД (подтвердив, воспроизводится ли Signal 11 на текущем libreoffice_export.py под RLIMIT_AS=2 GiB и отсутствующих SAL_USE_VCLPLUGIN/XDG_* в horizon-prepare), чтобы автономный воркер в изолированном rig проверял реальный reproducer, а не синтетический .doc.
2. Подтвердить, включает ли H2b маскированный HTML/WordML под расширением .doc (требует расширения writeSet на DocumentFormatInspector.php и DocumentExtensionDetector.php) или ограничивается только OLE2/RTF .doc Signal 11.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Procurement/Prepare/Strategies/WordStrategy.php`
- `app/Services/Procurement/Prepare/Dispatcher/WordPrepareStrategy.php`
- `app/Services/Procurement/Prepare/Dispatcher/LibreOfficeTextPreparer.php`
- `app/Services/Procurement/Prepare/Tools/LibreOfficeConverter.php`
- `app/Services/Procurement/Prepare/Tools/libreoffice_export.py`
- `app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php`
- `app/Services/Procurement/Prepare/Tools/tool_supervisor.py`
- `app/Services/Procurement/Prepare/LibreOfficeRetryPolicy.php`
- `tests/Fixtures/Documents/Prepare/**`
- `tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- LibreOfficeConverter::toPdf(), libreoffice_export.py, BoundedToolProcess (memoryBytes / ALLOWED_ENV: SAL_USE_VCLPLUGIN, XDG_CONFIG_HOME, XDG_CACHE_HOME), tool_supervisor.py (allowed_env без ослабления Landlock/Seccomp!), LibreOfficeRetryPolicy::outcome()
### Читатели
- PrepareHandler -> PrepareStageDispatcher -> WordPrepareStrategy -> LibreOfficeTextPreparer -> LibreOfficeConverter
- DocumentPreparer -> WordStrategy -> LibreOfficeConverter
### Писатели
- WordPrepareStrategy -> PreparedArtifactPublisher::publishString() (RepresentationKind::Text)
### Прямые SQL-ссылки и инварианты БД
- Verified dev-DB evidence: 2700 rows prc_documents WHERE extension='doc' AND unprocessable_reason='conversion_failed' -> 'Fatal exception: Signal 11 Stack: #0 /usr/lib/libreoffice/program/libuno_sal.so.3'

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. НЕ ЗАПУСКАТЬ ДО ПРИЛОЖЕНИЯ ОБЕЗЛИЧЕННОГО REPRODUCER .DOC И РЕШЕНИЯ ПО HTML-AS-.DOC (PLAN_GAP).
3. После получения reproducer: воспроизвести Signal 11 на `agelto_core_test`, исправить env/memory/LOK-параметры в `LibreOfficeConverter` / `libreoffice_export.py` / `BoundedToolProcess` / `tool_supervisor.py` (без ослабления Landlock/Seccomp!), добавить `WordDocConversionTest.php` и прогнать все 9 gate-команд.
4. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Обезличенные reproducer `.doc` файлы и RTF-as-`.doc` успешно конвертируются в `WordDocConversionTest` под полным Landlock/Seccomp sandbox. | `WordDocConversionTest`, `PrepareSandboxTest` |
| `AC-2` | `LibreOfficeKitTest`, `LibreOfficeConverterTest`, `ToolCleanupUnconfirmedTest`, `PrepareRecoveryTest` зелёные; 0 зомби-процессов и утечек tmp-резервов. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Битый/усечённый OLE2 .doc -> детерминированный UnprocessableReason::ConversionFailed без зомби soffice.bin и без ToolCleanupUnconfirmed
- **Негатив:** Имитация Signal 11 (exit -11/139) проверяет LibreOfficeRetryPolicy::outcome()
- **Негатив:** Landlock и Seccomp в PrepareSandboxTest остаются строгими (запись в /tmp и сеть по-прежнему заблокированы)
- **Конкурентность / нагрузка:** Параллельная конвертация 2 файлов .doc в раздельных workspace не сталкивается на UserInstallation/profile
- **Порядок миграций:** Нет миграций БД.
- **Идемпотентность:** Детерминированная конвертация + полная очистка временного каталога после каждого запуска.
- **Откат:** Откат коммита H2b; sandbox-ограничения и существующие стратегии не ослаблялись.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeConverterTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeKitTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php
make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php
make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php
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
