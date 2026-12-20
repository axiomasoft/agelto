# Карточка H2a.2 · [PLAN_GAP] Детекция 121–141B JSON-ошибок filestore ЕИС на этапе Download и BrowseHub upload (часть 2/2 от H2a)

<!-- CARD-META
{
  "id": "H2a.2",
  "title": "[PLAN_GAP] Детекция 121–141B JSON-ошибок filestore ЕИС на этапе Download и BrowseHub upload (часть 2/2 от H2a)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "H2a.1"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-helium-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Document/Download/**",
    "app/Services/Procurement/Document/DownloadHandler.php",
    "app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php",
    "app/Enums/Procurement/Document/DesktopTaskError.php",
    "tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
    "tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php",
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
  "context_inventory": "context-inventory/H2a.2.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `PLAN_GAP` — **ЗАПУСК ЗАПРЕЩЁН** до закрытия открытых вопросов в разделе ниже и перевода инвентаря в `GREEN`.

## Результат
Детектировать короткие 121–141-байтные `application/json` ответы-ошибки `filestore` ЕИС во ВСЕХ 3 путях загрузки (`DownloadResponse`, `DesktopDownload`, `AgeltoPayloadValidator`), не сохраняя JSON-заглушку как `prc_document_versions` и переводя попытку в штатный retry/failure.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H2a.2.json`](../context-inventory/H2a.2.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Procurement/Document/Download/DownloadResponse.php (L140-173 detectSafeMime — сейчас проверяет только HTML)
- app/Services/Procurement/Document/Download/DesktopDownload.php (L250-266 consumeDesktopUploadedTask)
- app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php (L23-85 — 3-й путь, отсутствовал в старом writeSet!)
- tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php & tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php

## Предусловия
- Принятые зависимости (`after`): `H2a.1`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `нет`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H2a.2.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Блокеры `PLAN_GAP` (открытые вопросы до запуска)
1. Зафиксировать в карточке точные обезличенные образцы 121-141B JSON-ответов filestore ЕИС (ключи/коды ошибок, HTTP-статус 200 vs 4xx/5xx) и правило классификации: какие коды идут в transient retry (deferred), а какие в terminal source_unavailable?

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Procurement/Document/Download/**`
- `app/Services/Procurement/Document/DownloadHandler.php`
- `app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php`
- `app/Enums/Procurement/Document/DesktopTaskError.php`
- `tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- DownloadResponse::detectSafeMime(), DesktopDownload::consumeDesktopUploadedTask(), AgeltoPayloadValidator::validate(), DesktopTaskError
### Читатели
- DownloadHandler, DesktopDownloadController
### Писатели
- DownloadFinalizer (не должен создавать DocumentVersion/blob при JSON-ошибке filestore)
### Прямые SQL-ссылки и инварианты БД
- Verified dev-DB evidence: 2457 rows prc_documents WHERE extension='json' AND unprocessable_reason='format_mismatch' + 23 rows 'unsupported_format' (121-141 bytes)

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. НЕ ЗАПУСКАТЬ ДО ФИКСАЦИИ ТОЧНЫХ ОБРАЗЦОВ 121-141B JSON-ОШИБОК FILESTORE (PLAN_GAP).
3. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | В карточке закреплены реальные образцы JSON-ошибок filestore и правило retry vs terminal. | Обновлённая карточка |
| `AC-2` | Все 3 пути (`DownloadResponse`, `DesktopDownload`, `AgeltoPayloadValidator`) отклоняют JSON-ошибку до записи `DocumentVersion`; все 4 gate-теста зелёные. | gate suite |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** JSON-ошибка filestore через HTTP 200 direct download И через BrowseHub upload отклоняется ДО сохранения blob/DocumentVersion
- **Негатив:** Обычный валидный бинарный файл (PDF/DOCX/XLSX) или крупный не-ошибочный payload не ловится ложноположительно
- **Конкурентность / нагрузка:** Повторная загрузка после временной JSON-ошибки filestore не расходует бюджет handler_fault (S14 I3)
- **Порядок миграций:** Нет миграций БД.
- **Идемпотентность:** Чистая валидация входящего payload.
- **Откат:** Откатить коммит H2a.2.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php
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
