# Фаза 00d · Карточка `IR0`. Канонический слепок `document-ir/1`, `DocumentIrStore` и replay из IR

[Старт и порядок](../README.md) · [Спецификация S12](../specs/12-document-ir-and-promotion.md) · [Хранение S11](../specs/11-intel-storage.md) · [Исполнение](../EXECUTION.md) · [Журнал выполнения](../06-delivery.md)

**Исполнитель:** Neon (`high`) · **Ревью:** `auto_gate` (плюс проверка регрессий хранения представлений `RepresentationRetentionTest` и `RepresentationContractTest`).
**Вход:** `I0`, `02.2` (`PiiRedactor`), `H2a`, `H2b`, `H2c` (стартует в Волне 10 **после** починки `.doc`, `.rar`, `xml`/`json` и готовности `PiiRedactor`, чтобы в IR не копились битые файлы и неочищенные ПДн; занимает migration lane Волны 10 параллельно с `03.1, 03.2, 03.3` без пересечения `writeSet`).
**Цель:** сохранять компактный сжатый (`zstd`) структурный слепок `document-ir/1` каждого подготовленного файла в `agelto_intel.intel_document_ir` (с дедупом по `content_sha256` и режимами `inline_zstd` / `s3_bundle`) и дать команду `intel:replay:from-ir` для повторного парсинга смет/документов без повторного скачивания с ЕИС, LibreOffice, `unar` и OCR — **не замедляя и не ломая живой конвейер смет**.

## Шаги реализации

1. **Миграция `database/migrations/intel/*_intel_document_ir*` (таблица 16 в `agelto_intel` по [S12 §3](../specs/12-document-ir-and-promotion.md)):**
   - Создать непартиционированную таблицу `intel_document_ir` с `content_sha256 CHAR(64) PRIMARY KEY`, `structural_fingerprint CHAR(64) NULL`, `ir_schema`, `builder_version`, `source_ext`, `kind_flags SMALLINT`, `ocr_quality SMALLINT`, `pii_state SMALLINT CHECK (pii_state IN (1, 2))`, `redactor_version SMALLINT`, `outline JSONB`, `ir_storage SMALLINT CHECK (ir_storage IN (1, 2))`, `ir_codec SMALLINT`, `ir_bytes_raw`, `ir_bytes_compressed`, `ir_zstd_inline BYTEA NULL`, `ir_disk`, `ir_ref`, `ir_byte_offset`, `ir_byte_length`, `ir_sha256 CHAR(64)`, `first_seen_month DATE`, `last_seen_month DATE`, `redacted_at TIMESTAMPTZ NULL`, `created_at`, `updated_at`.
   - Добавить индексы `(last_seen_month)`, `(structural_fingerprint)`, `(ocr_quality, builder_version)` и `GIN (outline jsonb_path_ops)`.
2. **Конфигурация и построитель `DocumentIrBuilder` (`app/Services/Procurement/Intelligence/Ir/`):**
   - Добавить env-параметры (`INTEL_IR_ENABLED=true`, `INTEL_IR_STORAGE=inline_zstd`, `INTEL_IR_DISK=intel_s3`, `INTEL_IR_ZSTD_LEVEL=9`) в `config/documents.php` (или новый `config/intel.php`, строго в `writeSet`).
   - Реализовать детерминированный `DocumentIrBuilder`, преобразующий уже готовые результаты `Prepare` в единый конверт `document-ir/1` с **очисткой разнородного шума** ([S12 §2](../specs/12-document-ir-and-promotion.md)):
     - `RepresentationKind::Text` → `parts[kind="flow"]` (схлопывание повторяющихся колонтитулов/водяных знаков);
     - `RepresentationKind::TextGrid` → `parts[kind="grid"]` (обрезка пустых хвостовых строк/столбцов и пустых листов, разреженные ячейки, `merged_ranges`, шапки листов);
     - `RepresentationKind::StructuredXml` → `parts[kind="xml_tree"]`;
     - OCR/визуальные блоки и **встроенные изображения внутри DOCX/XLSX/PDF** (скрины Ozon/WB/КП) → `parts[kind="layout"]` с `bbox`, `cells[][]`, `ocr_conf` и `ocr_quality` (`native | ocr_high | ocr_low`).
   - Обязательно формировать компактный `outline` (с разметкой `noise_hint`: `blank | stamp_only | eds_signature | drawing_raster | duplicate_page`, чтобы не тратить токены ИИ на хлам), вычислять **`structural_fingerprint`** (для кластеризации неизвестных видов документов в Discovery) и прогонять **`PiiRedactor` до записи** (`pii_state IN (1, 2)`, запрет `0=unchecked`).
3. **Хранилище `DocumentIrStore` (`app/Services/Procurement/Intelligence/Ir/DocumentIrStore.php`):**
   - Сжатие `zstd` (с автоматическим fallback на `gzip`, если расширение `zstd` недоступно в PHP) и расчёт `ir_sha256`.
   - Идемпотентный `upsert` по `content_sha256`: при повторной встрече того же файла в другой закупке обновляет только `last_seen_month` (100% дедуп без перезаписи байтов!).
   - Режимы: `inline_zstd` (по умолчанию на старте — `BYTEA` в `intel_document_ir`, S3 не требуется) и `s3_bundle` (запись на `INTEL_IR_DISK` без `ListObjectsV2`, в БД остаётся `ir_disk`/`ir_ref`/`ir_byte_offset`/`ir_byte_length`).
   - `get(string $contentSha256): ?DocumentIrEnvelope` с проверкой `ir_sha256` и отказом при `redacted_at IS NOT NULL`.
   - `redact(string $contentSha256): void` — отзыв по 152-ФЗ (выставляет `redacted_at`, зануляет `ir_zstd_inline` и удаляет S3-объект при `ir_storage = 2`).
4. **Fail-open хук в `RepresentationWriter`:**
   - После финализации представления в `app/Services/Procurement/Prepare/RepresentationWriter.php` (вне транзакции `pgsql`!) вызывать `DocumentIrPublisher::publishBestEffort(...)`.
   - **Жёсткий инвариант:** любая ошибка/недоступность `agelto_intel` перехватывается, логируется в метрику и **никогда не прерывает `Prepare`, `CleanupPipeline` и парсинг смет**.
5. **Команда `intel:replay:from-ir` (`app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php`):**
   - Принимает `--scope=estimates|tech_spec|all`, `--procurement-id=`, `--kind-hint=`, `--builder-version=`, `--limit=`, `--dry-run`.
   - Читает `prc_document_versions.content_hash` в `agelto` → достаёт `document-ir/1` из `DocumentIrStore` → запускает выбранный парсер/валидатор по IR (с явным пропуском и отчётом по `ocr_quality = ocr_low` и `redacted_at IS NOT NULL`). В `--dry-run` только считает кандидатов и статистику покрытия без записи.
6. **Обязательный тест `tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php` (с трейтом `RefreshesIntelDatabase`):**
   - Построение и чтение `document-ir/1` для всех 4 видов блоков (`flow`, `grid`, `xml_tree`, `layout`) + проверка `outline` и сжатия `zstd`.
   - Идемпотентность и дедупликация по `content_sha256` (вторая закупка с тем же файлом не дублирует байты, обновляет `last_seen_month`).
   - Проверка обоих режимов: `inline_zstd` (без S3) и `s3_bundle` (`core-test-intel`), контроль целостности `ir_sha256`.
   - Проверка 152-ФЗ: `PiiRedactor` маскирует контакты до записи, `redact()` обнуляет тело и закрывает чтение.
   - Проверка **fail-open**: при отказе подключения `intel` `RepresentationWriter::write()` завершается успешно.
   - Проверка `intel:replay:from-ir` после удаления исходного блоба оригинала (успешное чтение из IR + корректный пропуск `ocr_low` и `redacted_at`).

## Приёмка (L0 через `rig-gate.sh`)
- `make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php` — зелёный.
- `make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php` — зелёный.
- `make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php` — зелёный.
- `make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php` — зелёный.
- Откат: выставить `INTEL_IR_ENABLED=false` (мгновенно отключает публикацию IR без остановки `Prepare` и смет).
