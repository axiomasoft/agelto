# Фаза 00c · Карточка `I0`. Внешняя БД `agelto_intel`, `AnalysisPayloadStore` и тестовый контур `agelto_intel_test`

[Старт и порядок](../README.md) · [Спецификация S11](../specs/11-intel-storage.md) · [Исполнение](../EXECUTION.md) · [Журнал выполнения](../06-delivery.md)

**Исполнитель:** Neon (`high`) · **Ревью:** автогейты (запись и конкуренция дополнительно проверяются на Рубежах 3 и 4 Astra).
**Вход:** `S0` (готовый супервизор и интеграционный worktree `pi/integration`). Занимает эксклюзивную полосу миграций в Волне 2.
**Цель:** заложить чистый, изолированный контур хранения синтеза дополнительных тяжёлых документов во внешней БД **`agelto_intel` (`DB::connection('intel')`)**, сервис **`AnalysisPayloadStore`** (по умолчанию в Год 1 **`INTEL_PAYLOAD_STORAGE=inline_only`** без обязательного S3, с переключением на `hybrid_s3` через `.env`), базовые 4 таблицы владения `I0` и полную поддержку **`agelto_intel_test`** в `agelto_core_test` (`rig.py` + `compose.core-test.yml` + `TestIdentity`). Основная БД `agelto` (краулинг, Process Core, AzGuard, сметы `prc_estimates*`) не меняется.

## Шаги реализации

### 1. Подключение `intel` и переменные окружения
- В `config/database.php` добавить подключение `'intel'` (драйвер `pgsql`, полный аналог `'pgsql'`, с `$secret('INTEL_DB_PASSWORD', '')`, `INTEL_DB_HOST`, `INTEL_DB_PORT`, `INTEL_DB_DATABASE`, `INTEL_DB_USERNAME`, `INTEL_DB_SSLMODE`, `INTEL_DB_CONNECT_TIMEOUT`, `timezone => 'UTC'`).
- В `.env.example` (без реальных секретов!) задокументировать:
  - `INTEL_DB_HOST`, `INTEL_DB_PORT=6432`, `INTEL_DB_DATABASE=agelto_intel`, `INTEL_DB_USERNAME`, `INTEL_DB_PASSWORD`, `INTEL_DB_SSLMODE=require`, `INTEL_DB_CONNECT_TIMEOUT=5`;
  - `INTEL_PAYLOAD_STORAGE=inline_only` (Год 1 по умолчанию — S3 не требуется; `hybrid_s3` — для Года 2–5), `INTEL_PAYLOAD_DISK=intel_s3`, `INTEL_PAYLOAD_INLINE_MAX_BYTES=8192`.
- В `config/filesystems.php` добавить опциональный диск `intel_s3` (используется только в режиме `hybrid_s3`; в `agelto_core_test` указывает на `object-storage` бакет `core-test-intel`).

### 2. Единые `SMALLINT`-словари и `AnalysisPayloadStore`
- В `app/Enums/Procurement/Intelligence/Storage/` создать стабильные PHP-enum с фиксированными `int`-кодами из [S11 §2](../specs/11-intel-storage.md) (`SubjectKindCode`, `SourceFamilyCode`, `ValueKindCode`, `RoleCode`, `ActorCode`, `PolarityCode`, `ProvenanceTierCode`, `PiiStateCode`, `PayloadStorageCode`, `SectionRoleCode`, `SectionStatusCode`, `SourceChannelCode`, `SynthesisStateCode`, `ArchiveStateCode`).
- В `app/Services/Procurement/Intelligence/Storage/` реализовать `AnalysisPayloadStore` (**строго без `ListObjectsV2`**):
  - `put(array $payload, string $keyPrefix, bool $forceExternal = false): StoredPayloadRef` — каноническая JSON-сериализация, расчёт `payload_sha256` и `payload_bytes`:
    - если `INTEL_PAYLOAD_STORAGE=inline_only` (по умолчанию в Год 1) и `!$forceExternal` → `payload_storage = inline (1)`, `payload_inline = $payload`, `payload_disk = null`, `payload_ref = null` (S3 не вызывается!);
    - если `INTEL_PAYLOAD_STORAGE=hybrid_s3` и (`payload_bytes > INTEL_PAYLOAD_INLINE_MAX_BYTES` или `$forceExternal`) → сжатие `zstd` (с fallback `gzip`), запись на `INTEL_PAYLOAD_DISK` → `payload_storage = s3 (2)` с точными `payload_disk`, `payload_ref`, `payload_byte_offset`, `payload_byte_length`, `payload_sha256`, `payload_bytes`.
  - `get(StoredPayloadRef $ref): array` — чтение (`inline` или распаковка из S3) + обязательная сверка `payload_sha256` (при расхождении — `PayloadIntegrityException`).
  - `delete(StoredPayloadRef $ref): void` — удаление объекта S3 (если `storage = s3`) для отзыва по 152-ФЗ (`redacted_at`).

### 3. Миграции владения `I0` в `database/migrations/intel/` (ровно 4 таблицы из 16 по матрице [S11 §2](../specs/11-intel-storage.md))
Обычный `php artisan migrate` против `pgsql` **не должен** видеть `database/migrations/intel/` — эти миграции запускаются только через `--database=intel --path=database/migrations/intel`.
- **Не создавать здесь таблицы других карточек!** (`intel_package_membership_events` принадлежит `H3-min`, `intel_lot_profiles` — `H1b`, `intel_document_ir` — `IR0`, `intel_taxonomy_terms` / `intel_searchable_facts` / `intel_entity_tags` / `intel_review_sentences` — `04.2` (проверки приватности — `04.3`), `intel_package_reviews` / `intel_link_decisions` — `05.3` (дифф — `05.4`), `intel_agent_selections` / `intel_agent_calculations` — `06.1`, `intel_saved_searches` — `06.2`).
- **4 таблицы владения `I0` (канонический PG 19 DDL по [S11 §3](../specs/11-intel-storage.md)):**
  1. `intel_document_syntheses` (`PARTITION BY RANGE (epoch_month)`, `PRIMARY KEY (epoch_month, id)`, `UNIQUE (epoch_month, document_version_id, analysis_run_id)`, частичный `UNIQUE (epoch_month, document_version_id, step) WHERE is_active = true AND redacted_at IS NULL`, `CHECK (pii_state IN (0, 1, 2))`, `CHECK (payload_storage IN (1, 2))`).
  2. `intel_document_sections` (`PARTITION BY RANGE (epoch_month)`, `PRIMARY KEY (epoch_month, id)`, составной **`FOREIGN KEY (epoch_month, synthesis_id) REFERENCES intel_document_syntheses (epoch_month, id) ON DELETE CASCADE`**, `UNIQUE (epoch_month, synthesis_id, section_role_id, section_schema, span_hash)`).
  3. `intel_archive_registry` (непартиционированная, `UNIQUE (table_name, epoch_month)`).
  4. `intel_archive_takedowns` (непартиционированная, `PRIMARY KEY (procurement_id)`).
- В первой миграции включить безопасную активацию обязательных расширений `pgcrypto`, `pg_trgm` и явный `SET COMPRESSION lz4` на крупных `JSONB`/`TEXT` колонках (плюс реализовать сервис **`IntelCapabilities`** в `app/Services/Procurement/Intelligence/Storage/`, который по `pg_extension` определяет наличие ускорителей своего VDS PG 19 — `pg_textsearch` BM25, `vector` `pgvector`, `pg_duckdb`, `pg_repack` — и включает их автоматически с безопасным fallback на стандартный PG 19 в `agelto_core_test` и облачных БД).
- Реализовать сервис `IntelPartitionManager` и Artisan-команду `intel:partitions:ensure` (pre-allocation помесячных партиций на 3 месяца вперёд для всех зарегистрированных партиционированных таблиц `intel_*`, т.к. `SPLIT PARTITION` отозван в PG 19.0; перевод GIN-индексов партиций старше 2 месяцев в `fastupdate = off` + `gin_clean_pending_list()`).

### 4. Расширение изолированного тестового стенда `agelto_core_test` (закрытие P0.4 и P1.6)
Текущий `rig.py` знает только `agelto_test`, держит lock внутри `ROOT/storage/...` (разный у каждого worktree) и запускает `core-test-file` без `reset()`. В `I0` закрываются все четыре пробела:
1. **`docker/tests/process-core/rig.py` + `docker/tests/process-core/test_rig.py`:**
   - В `project_lock()` поддержать внешний глобальный lock через переменную окружения `CORE_TEST_GLOBAL_LOCK` (когда задана — например `$STATE_DIR/.rig.lock` — брать её `LOCK_EX` **до** внутреннего `REPORTS/.project.lock`; внутренний `.project.lock` сохранить как второй уровень защиты).
   - В `reset()` пересоздавать обе базы: `agelto_test` **и** `agelto_intel_test` (`DROP DATABASE IF EXISTS agelto_intel_test; CREATE DATABASE agelto_intel_test OWNER core_test;`), прогонять миграции `--database=intel --path=database/migrations/intel --force --no-interaction`, выполнять `intel:partitions:ensure`, а в `object-storage` создавать и очищать бакет `core-test-intel` (рядом с `core-test` и `core-test-estimates`).
   - Обновить юнит-тесты `docker/tests/process-core/test_rig.py` под новую логику lock и `agelto_intel_test`.
2. **`docker/compose.core-test.yml` + `phpunit.xml` + `tests/bootstrap.php`:**
   - Добавить `INTEL_DB_HOST=core-postgres` (в `phpunit.xml` — `postgres`), `INTEL_DB_PORT=5432`, `INTEL_DB_DATABASE=agelto_intel_test`, `INTEL_DB_USERNAME=core_test`, `INTEL_DB_PASSWORD=core-test-only`, `INTEL_DB_SSLMODE=prefer`, `INTEL_PAYLOAD_STORAGE=inline_only`, `INTEL_PAYLOAD_DISK=intel_s3`, `AWS_INTEL_BUCKET=core-test-intel`.
3. **`tests/Support/TestIdentity.php` + `tests/Support/TestEnvironmentGuard.php` + `tests/Support/RefreshesIntelDatabase.php`:**
   - В `TestIdentity` добавить `INTEL_SERIAL_DATABASE = 'agelto_intel_test'` и `intelDatabase(): string` (`agelto_intel_test` или `agelto_intel_test_test_{token}`).
   - В `TestEnvironmentGuard` расширить защиту на подключение `intel` (жёсткий отказ, если БД не совпадает с `TestIdentity::intelDatabase()`).
   - Добавить трейт `Tests\Support\RefreshesIntelDatabase` (по образцу `RefreshTestDatabase` + `TestDatabaseBaseline` для подключения `intel`): гарантирует чистый baseline `agelto_intel_test` на каждом тесте, включая `make core-test-file` (который в `rig.py` запускается без `reset()`). Все новые feature-тесты, пишущие в `intel`, обязаны подключать `RefreshesIntelDatabase`.

### 5. Обязательный тест `tests/Feature/Procurement/Intelligence/IntelDatabaseIsolationTest.php`
- Реально проверить на PG 19 в `agelto_core_test`:
  1. В `pgsql` (`agelto_test`) **нет ни одной таблицы `intel_*`**, а в `intel` (`agelto_intel_test`) **нет ни одной таблицы `prc_*`**.
  2. Обе партиционированные таблицы `intel_document_syntheses` и `intel_document_sections` реально созданы как `PARTITION BY RANGE (epoch_month)`, `intel:partitions:ensure` создаёт партиции на 3 месяца вперёд, а составной FK `(epoch_month, synthesis_id)` с `ON DELETE CASCADE` работает.
  3. Уникальные индексы `intel_document_syntheses` физически блокируют дубль `(epoch_month, document_version_id, analysis_run_id)` и два `is_active = true` на одну пару `(epoch_month, document_version_id, step)`.
  4. `DB::connection('intel')` изолировано от отката транзакции `pgsql`.
  5. `AnalysisPayloadStore`:
     - в режиме по умолчанию `inline_only` даже payload >8 КБ сохраняется inline без обращения к S3;
     - в режиме `hybrid_s3` payload ≤8 КБ идёт inline, payload >8 КБ (или `forceExternal = true`) сжимается `zstd` и сохраняется на `intel_s3` (`core-test-intel`), подмена байта даёт `PayloadIntegrityException`, `delete()` удаляет объект.
  6. Повторный запуск теста через `RefreshesIntelDatabase` не видит «хвостов» от предыдущего запуска.

## Приёмка
- `python3 -B -m unittest discover -s docker/tests/process-core -p 'test_*.py'` — зелёный.
- `bash docker/tests/ci-contract.sh` — зелёный.
- `make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/IntelDatabaseIsolationTest.php` — зелёный.
- `make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php` — зелёный.
- Откат: удалить подключение `intel`, каталог `database/migrations/intel/` и правки `agelto_intel_test` в `rig.py`; основная БД `agelto` и её миграции не изменялись.
