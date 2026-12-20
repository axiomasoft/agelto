# Карточка IR0.1 · Канонический слепок document-ir/1 (intel_document_ir), DocumentIrStore и fail-open хуки PrepareHandler + RepresentationWriter (часть 1/2 от IR0)

<!-- CARD-META
{
  "id": "IR0.1",
  "title": "Канонический слепок document-ir/1 (intel_document_ir), DocumentIrStore и fail-open хуки PrepareHandler + RepresentationWriter (часть 1/2 от IR0)",
  "phase": "00d",
  "wave": 11,
  "after": [
    "I0.2",
    "02.2a",
    "H2a.1",
    "H2b",
    "H2c.1"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/intel/*_intel_document_ir*",
    "config/intel.php",
    ".env.example",
    "app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php",
    "app/Services/Procurement/Intelligence/Ir/**",
    "app/Services/Procurement/Document/PrepareHandler.php",
    "app/Services/Procurement/Prepare/RepresentationWriter.php",
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php",
    "tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php",
    "tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php",
    "tests/Feature/Procurement/Document/Dedup/PrepareAndAnalysisReuseTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareManifestTest.php",
    "tests/Unit/Procurement/Document/Prepare/PreparedArtifactPublisherTest.php",
    "tests/Unit/Config/EnvExampleContractTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Dedup/PrepareAndAnalysisReuseTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareManifestTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PreparedArtifactPublisherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Config/EnvExampleContractTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00d-document-ir.md",
    "specs/12-document-ir-and-promotion.md",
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
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/IR0.1.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Создать таблицу `intel_document_ir` (дедуп по `content_sha256`), `DocumentIrBuilder` (4 вида `flow|grid|xml_tree|layout` на базе данных `Prepare` + `PiiRedactor` из `02.2a`), `DocumentIrStore` (`inline_zstd` / `s3_bundle` без `ListObjectsV2`, `BYTEA` hex-кодирование), и fail-open хук публикации в **ОБЕ** точки (`PrepareHandler.php` живого Process Core + `RepresentationWriter.php` для legacy/gold-импорта).

## Контекст и материалы
- Фаза: [`phases/00d-document-ir.md`](../phases/00d-document-ir.md)
- Нормативный материал: [`phases/00d-document-ir.md`](../phases/00d-document-ir.md)
- Нормативный материал: [`specs/12-document-ir-and-promotion.md`](../specs/12-document-ir-and-promotion.md)
- Нормативный материал: [`specs/11-intel-storage.md`](../specs/11-intel-storage.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/IR0.1.json`](../context-inventory/IR0.1.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- backlog/plans/procurement-intelligence/specs/12-document-ir-and-promotion.md (L1-141 — конверт document-ir/1, DDL intel_document_ir, 152-ФЗ, очистка шума)
- backlog/plans/procurement-intelligence/phases/00d-document-ir.md (L1-47 — шаги 1-4 и 6)
- app/Services/Procurement/Document/PrepareHandler.php (L93-351 — живой Process Core Prepare вне транзакции pgsql!)
- app/Services/Procurement/Prepare/RepresentationWriter.php (L24-132 — legacy/GoldImportCommand путь)
- app/Enums/Procurement/Document/RepresentationKind.php (L15-38)
- app/Services/Procurement/Intelligence/Contract/PiiRedactor.php (из 02.2a — redactPayload() -> RedactionResult)
- scripts/check-domain-boundaries.php и docker/tests/process-core/rig.py (L997-1028 — STRICT_OFFSETS_DIRS включает app/Services/Procurement/Prepare!)
- tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php и tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php (mock S3 -> put()->once() guard!)

## Предусловия
- Принятые зависимости (`after`): `I0.2`, `02.2a`, `H2a.1`, `H2b`, `H2c.1`.
- Миграции БД: `ДА (только 1 migration lane одновременно)`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/IR0.1.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `database/migrations/intel/*_intel_document_ir*`
- `config/intel.php`
- `.env.example`
- `app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php`
- `app/Services/Procurement/Intelligence/Ir/**`
- `app/Services/Procurement/Document/PrepareHandler.php`
- `app/Services/Procurement/Prepare/RepresentationWriter.php`
- `tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- database/migrations/intel/*_intel_document_ir*: table intel_document_ir (PK content_sha256, CHECK pii_state IN (1,2), CHECK ir_storage IN (1,2), indexes last_seen_month, structural_fingerprint, (ocr_quality, builder_version), GIN outline jsonb_path_ops)
- config/intel.php: section 'ir' (enabled, storage, disk, zstd_level); .env.example: INTEL_IR_ENABLED, INTEL_IR_STORAGE, INTEL_IR_DISK, INTEL_IR_ZSTD_LEVEL
- app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php: upsertIdempotent() (ON CONFLICT DO UPDATE last_seen_month only WHERE redacted_at IS NULL!), findBySha256(), redactBySha256(), touchLastSeen()
- app/Services/Procurement/Intelligence/Ir/{DocumentIrBuilder,DocumentIrStore,DocumentIrPublisher,DocumentIrEnvelope,LayoutBlockInput}.php
- app/Services/Procurement/Document/PrepareHandler.php: call DocumentIrPublisher::publishBestEffort() on StageSucceeded(PreparedDocument) & touchLastSeen on ReusedPreparedDocument (strict try/catch fail-open outside pgsql tx!)
- app/Services/Procurement/Prepare/RepresentationWriter.php: call DocumentIrPublisher::publishBestEffort() after FinalizeRepresentationAction (when transactionLevel === 0 or DB::afterCommit, strict fail-open!)
### Читатели
- DocumentIrBuilder -> reads PreparedDocument / RepresentationKind / coverage_manifest / OCR page metadata + optional LayoutBlockInput (no new DOCX/XLSX embedded image extractor in IR0.1!)
- DocumentIrStore -> reads config('intel.ir.*') and intel.intel_document_ir via DocumentIrRepository
### Писатели
- DocumentIrRepository -> writes intel.intel_document_ir (connection 'intel', BYTEA decode/encode hex safe)
- DocumentIrStore -> writes/deletes S3 object on intel_s3 in s3_bundle mode (0 ListObjectsV2 calls)
- PrepareHandler & RepresentationWriter -> fail-open best-effort hook (never mutates pgsql on IR error)
### Прямые SQL-ссылки и инварианты БД
- app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php: INSERT INTO intel_document_ir (...) VALUES (..., decode(?, 'hex'), ...) ON CONFLICT (content_sha256) DO UPDATE SET last_seen_month = GREATEST(intel_document_ir.last_seen_month, EXCLUDED.last_seen_month), updated_at = now() WHERE intel_document_ir.redacted_at IS NULL
- database/migrations/intel/*_intel_document_ir*: CREATE INDEX intel_document_ir_outline_gin ON intel_document_ir USING gin (outline jsonb_path_ops)
### Миграции и индексы
- database/migrations/intel/*_intel_document_ir* (connection 'intel', non-partitioned):
-   - PK: content_sha256 CHAR(64)
-   - CHECKs: pii_state IN (1, 2), ir_storage IN (1, 2)
-   - Indexes: (last_seen_month), (structural_fingerprint), (ocr_quality, builder_version), GIN (outline jsonb_path_ops)

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Создать миграцию `database/migrations/intel/*_intel_document_ir*` с точным DDL из S12 §3 и чистым `down()`.
3. Расширить `config/intel.php` секцией `'ir'` (`INTEL_IR_ENABLED=false` в testing по умолчанию или `true` с безопасным guard, `INTEL_IR_STORAGE=inline_zstd`, `INTEL_IR_DISK=intel_s3`, `INTEL_IR_ZSTD_LEVEL=9`) и добавить эти 4 ключа в `.env.example`.
4. Создать `app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php` (весь SQL для `intel_document_ir`: безопасная работа с `BYTEA` через `decode(..., 'hex')` и `stream_get_contents`, идемпотентный `ON CONFLICT DO UPDATE` с защитой `WHERE redacted_at IS NULL`, `redactBySha256`).
5. Создать `DocumentIrBuilder` (4 вида блоков `flow|grid|xml_tree|layout` на базе артефактов `Prepare` + `LayoutBlockInput`, обрезка пустых хвостовых строк/листов, `outline` с `noise_hint`, `structural_fingerprint`, обязательный `PiiRedactor::redactPayload()` из `02.2a` ДО сохранения), `DocumentIrStore` (`zstd` + тестируемый `gzip`-fallback, `inline_zstd` / `s3_bundle` без `ListObjectsV2`, сверка `ir_sha256`) и `DocumentIrPublisher`.
6. Подключить fail-open хук `DocumentIrPublisher::publishBestEffort()` в `PrepareHandler::prepare()` (вне транзакции `pgsql`, для `StageSucceeded(PreparedDocument)` и `ReusedPreparedDocument`) и в `RepresentationWriter::writeStream()` (после `FinalizeRepresentationAction`, вне транзакции `pgsql`), соблюдая PHPStan `strict-offsets` на `app/Services/Procurement/Prepare`.
7. Написать `tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php` (`RefreshesIntelDatabase`) и прогнать все 11 gate-команд.
8. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | Таблица `intel_document_ir` создаётся в `agelto_intel` с PK `content_sha256`, CHECK `pii_state IN (1,2)` / `ir_storage IN (1,2)` и всеми 4 индексами; `EnvExampleContractTest` и `check-domain-boundaries.php` зелёные. | `DocumentIrStoreTest`, `EnvExampleContractTest`, CLI |
| `AC-2` | `DocumentIrBuilder` + `DocumentIrStore` собирают и читают `flow|grid|xml_tree|layout` с `outline`/`structural_fingerprint`/`PiiRedactor`, дедуплицируют по `content_sha256`, работают в `inline_zstd` и `s3_bundle` (0 `ListObjectsV2`, `zstd` + `gzip` fallback, `PayloadIntegrityException`). | `DocumentIrStoreTest` |
| `AC-3` | Отказ `DB::connection('intel')` не ломает ни `PrepareHandler::prepare()`, ни `RepresentationWriter::write()`; 152-ФЗ `redact()` зануляет тело и запрещает воскрешение повторным `upsert`. | `DocumentIrStoreTest`, регрессии Prepare/Storage |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Попытка записать pii_state=0 отклоняется валидатором и PG CHECK (pii_state IN (1, 2))
- **Негатив:** Fail-open: при падении DB::connection('intel') и PrepareHandler::prepare(), и RepresentationWriter::write() завершаются успешно без отката pgsql; при INTEL_IR_ENABLED=false делается 0 обращений к intel и intel_s3 (не ломает mock S3 put()->once() в StoredDocumentWriterTest)
- **Негатив:** Подмена байта в ir_zstd_inline или в S3-объекте s3_bundle -> PayloadIntegrityException; принудительный gzip-fallback работает корректно
- **Негатив:** 152-ФЗ redact($sha256): выставляет redacted_at, зануляет ir_zstd_inline, удаляет S3-объект; последующий get() возвращает null; повторный upsert этого же content_sha256 НЕ воскрешает отозванную запись!
- **Конкурентность / нагрузка:** Конкурентный upsert одного content_sha256 из 2 воркеров через ON CONFLICT DO UPDATE обновляет только last_seen_month без UniqueViolation и без перезаписи ir_zstd_inline/ir_ref/ir_sha256/first_seen_month
- **Конкурентность / нагрузка:** Публикация IR в PrepareHandler и RepresentationWriter выполняется строго вне транзакции pgsql
- **Порядок миграций:** database/migrations/intel/*_intel_document_ir* после I0.1.
- **Идемпотентность:** Повторный upsert того же файла не дублирует байты; повторный redact() идемпотентен.
- **Откат:** Мгновенное отключение через INTEL_IR_ENABLED=false без остановки Prepare/смет; миграция down() удаляет intel_document_ir.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
php scripts/check-domain-boundaries.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Dedup/PrepareAndAnalysisReuseTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareManifestTest.php
make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PreparedArtifactPublisherTest.php
make core-test-file TEST_FILE=tests/Unit/Config/EnvExampleContractTest.php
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
