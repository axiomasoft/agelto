# S11. Внешняя БД синтеза документов (`agelto_intel`) и `AnalysisPayloadStore`

[Старт](../README.md) · [Все спецификации](README.md) · [Модель S02](02-model.md) · [Поиск S04](04-index.md) · [Канонический IR S12](12-document-ir-and-promotion.md) · [Исполнение](../EXECUTION.md)

**Решение владельца (20.12.2026):**
- **Основная БД (`agelto`, подключение `pgsql` на основном хостинге)** хранит краулинг ЕИС, Process Core (`prc_process_*`), AzGuard (`azg_*`), квоты/LLM (`llm_*`), каталог документов/версий, **все сметы (`prc_estimates`, `prc_estimate_items`, `prc_estimate_resources`, `prc_estimate_totals`)** и только **лёгкие квитанции-указатели** в `prc_ai_analyses` (`intel-pointer/1`, ≤1 КБ на несметный анализ).
- **Внешняя БД (`agelto_intel`, подключение `intel`)** хранит **весь синтез дополнительных тяжёлых документов** (ТЗ, спецификации, ВОР, проекты контрактов, графики, КАЦ/КП, скриншоты Ozon/Wildberries внутри смет и приложений, ПСД и будущие типы из Discovery), **сквозную проекцию смет для единого поиска**, **гибкую систему справочников/тегов (`intel_taxonomy_terms` + `intel_entity_tags`)**, **синтез и классификацию лотов (`intel_lot_profiles`)**, поисковую витрину фактов, обзоры, сверки, историю членства пакетов и выборки/расчёты агента.
- **Исходные бинарные файлы (PDF/DOCX/RAR) не хранятся постоянно:** скачиваются → анализируются → удаляются штатным `CleanupPipeline`, в базе остаётся ссылка на источник.
- **S3 на Год 1 не обязателен (`INTEL_PAYLOAD_STORAGE=inline_only` по умолчанию):** компактные синтезированные JSON хранятся прямо в `agelto_intel` (PostgreSQL TOAST LZ4); подключение S3 (`INTEL_PAYLOAD_STORAGE=hybrid_s3`) включается позже через `.env` без изменения кода (при росте объёма на 2–5 год и для холодного архива >5 лет в S3 Ice Parquet).
- **Опционально позже:** схема `discovery.*` (уже не имеет межсхемных FK к `public.*`) также может быть перенесена в `agelto_intel` без изменения доменной логики.

---

## 1. Какую внешнюю БД создать и дорожная карта провайдеров (по исследованию [db.md](../../../research/db.md))

**Подтверждённый выбор (5-летний горизонт: 2–3 млн док./год → 10–15 млн док., 150–450 млн фактов, архив >5 лет):**
единый помесячно партиционированный **PostgreSQL 19** (`agelto_intel`, без привязки к провайдеру: **свой VDS/Dedicated с root-доступом** *или* облачный Managed PG 19); в Год 1 — без обязательного S3 (`inline_only`, TOAST LZ4 + при выборе своего VDS прозрачное сжатие ФС ZFS `zstd-3`), на 2–5 год — опциональный вынос крупных JSON/IR в **S3/MinIO (`hybrid_s3`/`s3_bundle`)**, а после 60 месяцев — **холодный архив >5 лет в Parquet + DuckDB**. По ч. 5 ст. 18 закона № 152-ФЗ (в ред. от 01.07.2025) первичная БД, бэкапы и S3 размещаются **строго на территории РФ** (зарубежные площадки исключены).

| Горизонт | Объём | Вариант А: Свой VDS / Dedicated в РФ *(максимальная компактность, root-расширения, дешевле в 3–5×)* | Вариант Б: Облачный Managed PG *(без администрирования)* |
|---|---|---|---|
| **Разработка (Волны 1–18)** | Локально | Покупать ничего не нужно: `agelto_intel_test` в `agelto_core_test` и локальная БД `agelto_intel` в `agelto_dev-postgres-1` | Покупать ничего не нужно |
| **Год 1 (Старт, `inline_only`)** | 2,5–3M док., 60–80M фактов; ~60–75 ГБ на `ext4` или **~25–35 ГБ на ZFS `zstd-3`** | **Свой VDS NVMe в РФ** (`4–8 vCPU / 16–32 ГБ RAM / 150–250 ГБ NVMe`, ZFS `zstd-3`, PG 19 + `io_uring` + `pg_textsearch` + `pg_duckdb` + `pgvector`) — ориентир **~2 000 – 4 500 ₽/мес** | **Yandex Cloud Managed PG 19** (`4 vCPU / 16 ГБ / 150 ГБ SSD`, PITR) — ~11 267–13 759 ₽/мес *(или Cloud.ru / Selectel / Timeweb)* |
| **Год 3 (Рост + HA)** | 7–9M док., 180–250M фактов; ~124–163 ГБ (`~55–75 ГБ` на ZFS) | **Dedicated NVMe ECC в РФ** (`1–2×` узла, логическая репликация PG 19 без простоя, 0 правок Laravel + `WAL-G` на дешёвый S3) — от **~15–33 тыс. ₽/мес** (1n) | Selectel Dedicated / Yandex Managed PG HA — ~66 тыс. ₽/мес |
| **Год 5 (Зрелость)** | 12–15M док., 300–450M фактов; ~271–408 ГБ (`~110–160 ГБ` на ZFS) | **Dedicated NVMe ECC** + холодные партиции в локальном/S3 Parquet через **`pg_duckdb`** | Selectel Managed Dedicated / Dedicated HA — ~52–103 тыс. ₽/мес |
| **Год 6+ (Архив >5 лет)** | +2–3M док./год старше 60 мес. | **Cloud.ru / Yandex S3 Ice** (`0,49–0,63 ₽/ГБ`) + **`pg_duckdb`/DuckDB** (~50–150 ₽/мес за год) | То же (~50–150 ₽/мес за год) |

### Преимущества своего VDS/Dedicated с PostgreSQL 19 (максимальная компактность и скорость)

При выборе своего сервера с root-доступом включаются возможности PG 19 и ОС, недоступные или ограниченные в облачных Managed-тарифах:
1. **Прозрачное сжатие всего хранилища в 2–3× (ZFS `zstd-3`):** обычный PostgreSQL на `ext4` сжимает только TOAST (>2 КБ), а heap и все B-tree/GIN/BM25-индексы лежат несжатыми. Размещение `PGDATA` на **ZFS (`recordsize=8k`, `compression=zstd-3`, `atime=off`, `logbias=throughput`)** прозрачно сжимает **таблицы, индексы и TOAST в 2–3×** на NVMe (`271 ГБ → ~110–130 ГБ` за 5 лет!).
2. **Нативные механизмы PG 19 (максимум производительности без сайдкаров):**
   - `io_method = io_uring` (асинхронный I/O на современном ядре Linux 6.x — ускоряет сканирование больших партиций и аналитику; на fallback — самонастраивающийся пул `io_min_workers`/`io_max_workers`);
   - `default_toast_compression = lz4` + явный `SET COMPRESSION lz4` на крупных `JSONB`/`TEXT`/`BYTEA` колонках;
   - `wal_compression = zstd` (сжатие WAL и PITR-бэкапов в 2–4× при `full_page_writes = on`);
   - `BRIN`-индексы на монотонных временных колонках (в 100× компактнее B-tree) + `pg_repack` для неблокирующего снятия bloat.
3. **Полный стек расширений PG 19 (подключаются через `IntelCapabilities` с мягким fallback — 100% переносимость кода между `agelto_core_test`, Managed PG и своим VDS!):**
   - **`pg_textsearch` (Tiger Data, BM25):** нативный русский BM25-поиск внутри PostgreSQL — компактнее и релевантнее тяжёлого `tsvector` GIN, без отдельного Elasticsearch/Meilisearch;
   - **`pg_trgm`:** быстрый нечёткий поиск по артикулам, маркам, кодам ОКПД2/КТРУ;
   - **`pgvector` 0.8.x (`halfvec` + бинарная квантизация BQ + `iterative_scan`):** гибридный семантический + BM25 поиск прямо в SQL (BQ экономит 32× RAM относительно `float32`);
   - **`pg_duckdb` (векторный колончатый движок внутри PG 19):** тяжёлые аналитические `GROUP BY` по десяткам/сотням миллионов фактов и прямое чтение колоночных **Parquet-файлов (в 8–15× компактнее heap PG)** для холодных партиций (>12–24 мес. и архива >60 мес.) **без отдельного кластера ClickHouse**!
   - **`pg_partman` + `pg_stat_statements` + `pgstattuple`:** авто-управление партициями и аудит bloat.
4. **Жёсткие триггеры отдельного внешнего движка (не вводить раньше!):** ClickHouse — только если даже `pg_duckdb` / PG 19 дают `p95 GROUP BY > 7–8 с` на >250M строк; Qdrant — только при >15–20M векторов 1536d или >35% RAM на векторный индекс.

### Чеклист развёртывания внешней БД (свой VDS/Dedicated *или* облачный Managed PG)

1. **Сервер / СУБД (в РФ по 152-ФЗ):**
   - *Свой VDS/Dedicated:* Linux (ядро 6.x), ZFS-пул под `PGDATA` (`recordsize=8k`, `compression=zstd-3`, `atime=off`), **PostgreSQL 19** (`UTF-8`, `UTC`), в `postgresql.conf`: `io_method = 'io_uring'`, `default_toast_compression = 'lz4'`, `wal_compression = 'zstd'`, `full_page_writes = on`, `shared_buffers = '25% RAM'`, `effective_cache_size = '70% RAM'`.
   - *Облачный Managed PG (альтернатива):* Yandex Managed PG 19 / Cloud.ru / Selectel / Timeweb (`4 vCPU / 16 ГБ / 150 ГБ SSD`, PITR).
2. **Сеть и бэкапы (обязательно на своём VDS):**
   - **Не открывать порт 5432 в интернет!** Соединить основной хостинг и сервер `agelto_intel` через **WireGuard VPN** (или локальную приватную сеть одного провайдера) + `sslmode=require`.
   - Настроить автобэкапы **`WAL-G` / `pgBackRest`** на отдельный диск или дешёвый РФ S3-бакет + алерт заполнения диска >80%.
3. **БД, роль и расширения:** создать базу `agelto_intel` и пользователя `agelto_intel_app` (без суперпользователя):
   ```sql
   -- Обязательные везде (вкл. agelto_core_test):
   CREATE EXTENSION IF NOT EXISTS pgcrypto;
   CREATE EXTENSION IF NOT EXISTS pg_trgm;
   CREATE EXTENSION IF NOT EXISTS pg_partman;
   -- Ускорители на своём VDS PG 19 (автодетект через IntelCapabilities; при отсутствии — безопасный fallback):
   CREATE EXTENSION IF NOT EXISTS pg_textsearch; -- BM25 (fallback: search_tsv GIN)
   CREATE EXTENSION IF NOT EXISTS vector;        -- pgvector 0.8.x (BQ + halfvec, фаза 04+/E05)
   CREATE EXTENSION IF NOT EXISTS pg_duckdb;     -- векторная OLAP-аналитика и Parquet cold-tier
   CREATE EXTENSION IF NOT EXISTS pg_repack;     -- онлайн-дефрагментация без эксклюзивных блокировок
   ```
4. **Режим хранения полных синтезированных JSON (`INTEL_PAYLOAD_STORAGE`) и Bronze IR (`INTEL_IR_STORAGE`):**
   - **По умолчанию (Год 1): `INTEL_PAYLOAD_STORAGE=inline_only` и `INTEL_IR_STORAGE=inline_zstd`** — S3 не требуется; JSON-синтезы (`TOAST LZ4`) и `document-ir/1` (`zstd BYTEA`) лежат прямо в `agelto_intel` (на ZFS-сервере дополнительно сжимаются на уровне ФС).
   - **Опционально (масштаб 1M–15M / >5 лет архив):** переключение через `.env` на `hybrid_s3` / `s3_bundle` (облачный S3 или свой MinIO на отдельном диске; **без `ListObjectsV2`**, упаковка в `.tar.zst`-бандлы).
5. **Подключение в `.env`:**
   ```env
   INTEL_DB_HOST=10.x.x.x        # WireGuard IP своего VDS или хост Managed PG
   INTEL_DB_PORT=5432            # 6432 для Yandex Managed PG
   INTEL_DB_DATABASE=agelto_intel
   INTEL_DB_USERNAME=agelto_intel_app
   INTEL_DB_PASSWORD=...
   INTEL_DB_SSLMODE=require
   INTEL_DB_CONNECT_TIMEOUT=5
   # Старт без S3: inline_only / inline_zstd. Масштаб: hybrid_s3 / s3_bundle
   INTEL_PAYLOAD_STORAGE=inline_only
   INTEL_PAYLOAD_DISK=intel_s3
   INTEL_PAYLOAD_INLINE_MAX_BYTES=8192
   ```
   В `config/database.php` добавляется подключение `'intel'` (аналог `'pgsql'` с `$secret('INTEL_DB_PASSWORD', '')` и `timezone => 'UTC'`).

---

## 2. Партиционирование (`epoch_month`), единые `SMALLINT`-словари и матрица владения 16 таблицами `agelto_intel`

Все миграции внешней БД хранятся **отдельно** в **`database/migrations/intel/`** и запускаются строго командой:
`php artisan migrate --database=intel --path=database/migrations/intel`.

### Единый канонический DDL-контракт (обязателен для S02, S04, S11, S12 и всех миграций)
1. **Всего в `agelto_intel` 16 таблиц:** **6 партиционированных** по `RANGE (epoch_month)` и **10 непартиционированных** (включая `intel_document_ir` из [S12](12-document-ir-and-promotion.md)).
2. **Строгие правила PostgreSQL 19 partitioning:**
   - Каждая из 6 партиционированных таблиц содержит колонку `epoch_month DATE NOT NULL` и объявляет **`PRIMARY KEY (epoch_month, id)`**.
   - **Каждый `UNIQUE`-индекс/ограничение** на партиционированной таблице обязан включать **`epoch_month`**.
   - **Каждый внешний ключ (`FOREIGN KEY`)**, ссылающийся на партиционированную таблицу, обязан быть составным по **`(epoch_month, parent_id)`** (например, `intel_document_sections` → `intel_document_syntheses (epoch_month, id)`).
   - Значение `epoch_month` — первое число месяца первичной публикации закупки (`date_trunc('month', procurement_published_at)`, при отсутствии даты — месяц первого обнаружения), неизменно передаваемое из `agelto` на каждую запись по этой закупке.
   - **Pre-allocation:** поскольку `SPLIT PARTITION` отозван перед релизом PG 19.0, помесячные партиции создаются заранее на 3 месяца вперёд Artisan-командой `intel:partitions:ensure` (плюс перевод GIN на партициях старше 2 месяцев в `fastupdate = off` + `gin_clean_pending_list()`).
3. **Единые стабильные `SMALLINT`-коды во всех таблицах (канон для S04 и S11, −33% диска за 5 лет: `271 ГБ` вместо `408 ГБ`):**
   - PHP-словари (`app/Enums/Procurement/Intelligence/Storage/`):
     - `subject_kind_id`: `1=procurement`, `2=workspace_project`, `3=contract`
     - `source_family_id`: `1=card_item`, `2=estimate`, `3=tech_spec`, `4=specification`, `5=vor`, `6=contract_draft`, `7=schedule`, `8=kac`, `9=marketplace_offer`
     - `value_kind_id`: `1=quantity`, `2=numeric_range`, `3=categorical`, `4=dimension_tuple`, `5=schedule`, `6=money_price`, `7=regulatory` (канонические 7 значений `Assertion` v2 из [S02](02-model.md))
     - `role_id`: `1=required`, `2=example`, `3=offer`, `4=context`, `5=uncertain`
     - `actor_id`: `1=contractor`, `2=customer`, `3=other`, `4=unknown`
     - `polarity_id`: `1=affirmed`, `2=negated`, `3=conditional`, `4=uncertain`
     - `provenance_tier_id`: `1=structured`, `2=text`, `3=ocr`, `4=inferred`, `5=rule`, `6=human_verified`
     - `pii_state`: `0=unchecked` (запрещено в витринах поиска и обзоров!), `1=clean`, `2=redacted`
     - `payload_storage`: `1=inline`, `2=s3`
     - `unit_id`: стабильный `SMALLINT` справочника `CanonicalUnit` (`0=unrecognized`)
     - `region_id`: стабильный `SMALLINT` кода субъекта РФ (`0=unknown`)
   - **Обязательный инвариант `pii_state`:** на `intel_searchable_facts` и `intel_review_sentences` стоит `CHECK (pii_state IN (1, 2))` — строка с `0=unchecked` физически не может попасть в поисковую витрину.

### Матрица владения миграциями (16 таблиц, без дублирования между карточками)

Каждая таблица создаётся **ровно одной** карточкой-владельцем в `database/migrations/intel/`. Две карточки с `touches_migrations: true` никогда не выполняются в одной волне.

| Карточка-владелец | Волна | Таблицы в `database/migrations/intel/` | Партиционирование |
|---|---|---|---|
| **`I0`** | 2 | `intel_document_syntheses`, `intel_document_sections`, `intel_archive_registry`, `intel_archive_takedowns` (4 таблицы) | 2 партиц. + 2 непартиц. |
| **`H3-min`** | 6 | `intel_package_membership_events` (1 таблица) | 1 партиц. |
| **`H1b`** | 9 | `intel_lot_profiles` (1 таблица; колонка `primary_category_term_id integer NULL`) | 1 непартиц. |
| **`IR0`** | 10 | `intel_document_ir` (1 таблица — дедуплицированный `zstd` Bronze IR по [S12](12-document-ir-and-promotion.md)) | 1 непартиц. |
| **`04.2`** | 12 | `intel_taxonomy_terms`, `intel_searchable_facts`, `intel_entity_tags`, `intel_review_sentences` (4 таблицы + FK `intel_lot_profiles.primary_category_term_id → intel_taxonomy_terms(id)`) | 3 партиц. + 1 непартиц. |
| **`05.3`** | 13 | `intel_package_reviews`, `intel_link_decisions` (2 таблицы) | 2 непартиц. |
| **`06.1`** | 14 | `intel_agent_selections`, `intel_agent_calculations` (2 таблицы) | 2 непартиц. |
| **`06.2`** | 15 | `intel_saved_searches` (1 таблица) | 1 непартиц. |
| **Итого** | — | **16 таблиц** | **6 партиц. + 10 непартиц.** |

---

## 3. Каноническая схема 16 таблиц `agelto_intel`

### Партиционированные таблицы (6 из 16 — `PARTITION BY RANGE (epoch_month)`)

#### 1. `intel_package_membership_events` (владелец: `H3-min`, закрытие D05)
Append-only журнал состава пакета закупки.
- **Ключ:** `epoch_month DATE NOT NULL`, `id BIGSERIAL`, `PRIMARY KEY (epoch_month, id)`.
- **Колонки:** `subject_kind_id SMALLINT NOT NULL`, `subject_id BIGINT NOT NULL`, `tenant_id INTEGER NULL`, `document_id BIGINT NOT NULL`, `document_version_id BIGINT NULL`, `event_kind_id SMALLINT NOT NULL` (`1=added, 2=removed, 3=hash_changed, 4=restored`), `content_hash CHAR(64) NULL`, `source_revision_ref TEXT NULL`, `observed_at TIMESTAMPTZ NOT NULL`.
- **Индексы:** `(epoch_month, subject_kind_id, subject_id, observed_at)`, `(epoch_month, document_id, observed_at)`.

#### 2. `intel_document_syntheses` (владелец: `I0`, контейнер `document-extraction/1`, решение D04)
Реестр кандидатных и активных синтезов **дополнительных (несметных и мульти-ролевых)** документов.
- **Ключ:** `epoch_month DATE NOT NULL`, `id UUID NOT NULL`, `PRIMARY KEY (epoch_month, id)`.
- **Колонки:**
  - `subject_kind_id SMALLINT NOT NULL`, `subject_id BIGINT NOT NULL`, `procurement_id BIGINT NULL`, `lot_id BIGINT NULL`, `tenant_id INTEGER NULL` (инвариант v1: `IS NULL`);
  - `document_id BIGINT NOT NULL`, `document_version_id BIGINT NOT NULL`, `content_sha256 CHAR(64) NOT NULL`, `structural_fingerprint CHAR(64) NULL` (учёт уникальных полезных документов и связь с Discovery);
  - `analysis_run_id UUID NOT NULL`, `core_analysis_id BIGINT NULL` (ссылка на лёгкую квитанцию `agelto.prc_ai_analyses.id`), `step TEXT NOT NULL` (`'extraction'`), `schema_version TEXT NOT NULL` (`'document-extraction/1'`), `recipe_hash CHAR(64) NOT NULL`;
  - `state SMALLINT NOT NULL` (`1=candidate, 2=active, 3=superseded, 4=redacted`), `is_active BOOLEAN NOT NULL DEFAULT false`, `sections_summary JSONB NOT NULL`, `coverage JSONB NOT NULL`;
  - `pii_state SMALLINT NOT NULL CHECK (pii_state IN (0, 1, 2))`, `redactor_version SMALLINT NOT NULL`, `redacted_at TIMESTAMPTZ NULL`;
  - `payload_storage SMALLINT NOT NULL CHECK (payload_storage IN (1, 2))` (`1=inline, 2=s3`), `payload_inline JSONB NULL`, `payload_disk TEXT NULL`, `payload_ref TEXT NULL`, `payload_byte_offset BIGINT NULL`, `payload_byte_length INTEGER NULL`, `payload_sha256 CHAR(64) NOT NULL`, `payload_bytes INTEGER NOT NULL`;
  - `source_observed_at TIMESTAMPTZ NULL`, `published_at TIMESTAMPTZ NULL`, `created_at TIMESTAMPTZ NOT NULL DEFAULT now()`.
- **Ограничения и индексы (PG 19-совместимые, с `epoch_month` в каждом `UNIQUE`):**
  - `UNIQUE (epoch_month, document_version_id, analysis_run_id)` — идемпотентность повтора;
  - `CREATE UNIQUE INDEX intel_doc_syntheses_active_uniq ON intel_document_syntheses (epoch_month, document_version_id, step) WHERE is_active = true AND redacted_at IS NULL` — инвариант D04 (1 активный контейнер на версию и шаг);
  - `INDEX (epoch_month, procurement_id) WHERE is_active = true AND redacted_at IS NULL`;
  - `INDEX (content_sha256)`.

#### 3. `intel_document_sections` (владелец: `I0`, секции мульти-ролевого файла, вкл. сметы со скриншотами Ozon/WB)
Позволяет разбирать смешанные файлы по частям — в частности, когда смета занимает часть документа, а дальше идут скриншоты маркетплейсов (Ozon/Wildberries), КП/КАЦ или ТЗ.
- **Ключ и составной FK:** `epoch_month DATE NOT NULL`, `id UUID NOT NULL`, `synthesis_id UUID NOT NULL`, `PRIMARY KEY (epoch_month, id)`, **`FOREIGN KEY (epoch_month, synthesis_id) REFERENCES intel_document_syntheses (epoch_month, id) ON DELETE CASCADE`**.
- **Колонки:** `section_role_id SMALLINT NOT NULL` (`1=tech_spec, 2=specification, 3=vor, 4=contract_draft, 5=schedule, 6=kac, 7=marketplace_offer, 8=estimate_ref, 9=psd_stamp, 10=other`), `span_hash CHAR(64) NOT NULL`, `fragment_span JSONB NOT NULL`, `section_schema TEXT NOT NULL`, `status_id SMALLINT NOT NULL` (`1=accepted, 2=partial, 3=empty, 4=failed, 5=ref_only`), `null_reason_id SMALLINT NULL`, `estimate_id BIGINT NULL` (ссылка на `agelto.prc_estimates.id`), `source_channel_id SMALLINT NULL` (`1=ozon, 2=wildberries, 3=vendor_kp, 4=price_list`), `prompt_version TEXT NOT NULL`, `claims_count INTEGER NOT NULL DEFAULT 0`, `issues_count INTEGER NOT NULL DEFAULT 0`.
- **Правило для `marketplace_offer` (скриншоты Ozon/WB):** факты извлекаются строго с `role_id` = `offer` (`3`) или `example` (`2`), никогда не подменяют обязательное требование без подтверждающего пункта ТЗ и не републикуют исходное изображение (ст. 1259 ГК РФ).
- **Индекс:** `UNIQUE (epoch_month, synthesis_id, section_role_id, section_schema, span_hash)`.

#### 4. `intel_searchable_facts` (владелец: `04.2`, единая пересобираемая витрина S04)
Компактная витрина утверждённых эталонных семейств (несметные факты + проецируемые компактные факты сметных ресурсов и позиций карточки; ~4,7 ГБ на месячную партицию).
- **Ключ:** `epoch_month DATE NOT NULL`, `id BIGSERIAL`, `PRIMARY KEY (epoch_month, id)`, `UNIQUE (epoch_month, source_result_id, fact_ordinal)` (где `source_result_id` = `synthesis:<uuid>`, `estimate:<id>` или `card_item:<id>`).
- **Привязка:** `synthesis_id UUID NULL`, `section_id UUID NULL`, `subject_kind_id SMALLINT NOT NULL`, `subject_id BIGINT NOT NULL`, `procurement_id BIGINT NULL`, `lot_id BIGINT NULL`, `tenant_id INTEGER NULL` (**v1: все запросы фильтруют `tenant_id IS NULL`**), `document_version_id BIGINT NULL`, `region_id SMALLINT NOT NULL DEFAULT 0`, `source_family_id SMALLINT NOT NULL`.
- **Семантика (`SMALLINT`-коды + денормализованное дерево тегов):** `item_ref TEXT NOT NULL`, `parent_item_ref TEXT NULL`, `object_ref TEXT NULL`, `value_kind_id SMALLINT NOT NULL`, `role_id SMALLINT NOT NULL`, `actor_id SMALLINT NOT NULL`, `polarity_id SMALLINT NOT NULL`, `provenance_tier_id SMALLINT NOT NULL`, `null_reason_id SMALLINT NULL`, `parameter_code TEXT NULL`, `cat_term_id INTEGER NULL`, **`effective_term_ids INTEGER[] NOT NULL DEFAULT '{}'`** (теги закупки + лота + факта вместе со всеми предками дерева `intel_taxonomy_terms` для однотабличного фасетного поиска без JOIN с 300M `intel_entity_tags`).
- **Числа:** `num_min_si NUMERIC(20,6) NULL`, `num_max_si NUMERIC(20,6) NULL`, `min_inclusive BOOLEAN NULL`, `max_inclusive BOOLEAN NULL`, `unit_id SMALLINT NOT NULL DEFAULT 0`, `unit_raw TEXT NULL`, `regime_flags JSONB NOT NULL DEFAULT '{}'`.
- **Доказательство, 152-ФЗ и полнотекст:** `evidence_locator JSONB NOT NULL` (цитата ≤240 симв.), `pii_state SMALLINT NOT NULL CHECK (pii_state IN (1, 2))`, `redactor_version SMALLINT NOT NULL`, `redacted_at TIMESTAMPTZ NULL`, `snapshot_generation BIGINT NOT NULL`, `source_observed_at TIMESTAMPTZ NULL`, `search_text TEXT NOT NULL`, `search_tsv TSVECTOR GENERATED ALWAYS AS (to_tsvector('russian', search_text)) STORED`.
- **Индексы (на каждую партицию):**
  1. `(procurement_id, document_version_id)` — точечный upsert и мгновенный 152-ФЗ takedown с partition pruning;
  2. `(tenant_id, unit_id, value_kind_id, num_min_si, num_max_si) INCLUDE (procurement_id, region_id) WHERE redacted_at IS NULL` — числовые диапазоны с PG 19 Skip Scan;
  3. `GIN (effective_term_ids) WITH (fastupdate = on, gin_pending_list_limit = 8192)` — фасетный фильтр `@> ARRAY[term_id]`;
  4. `USING bm25 (search_text) WITH (text_config = 'russian')` при наличии расширения `pg_textsearch`, либо fallback `GIN (search_tsv)` (и `GIN (search_text gin_trgm_ops)` для кодов/артикулов при необходимости).

#### 5. `intel_entity_tags` (владелец: `04.2`, полиморфная связь справочников с любой сущностью)
- **Ключ:** `epoch_month DATE NOT NULL`, `id BIGSERIAL`, `PRIMARY KEY (epoch_month, id)`.
- **Колонки:** `target_kind_id SMALLINT NOT NULL` (`1=procurement, 2=lot, 3=document_version, 4=section, 5=fact, 6=estimate`), `target_id TEXT NOT NULL`, `procurement_id BIGINT NOT NULL`, `lot_id BIGINT NULL`, `tenant_id INTEGER NULL`, `term_id INTEGER NOT NULL REFERENCES intel_taxonomy_terms (id)`, `axis_id SMALLINT NOT NULL`, `relation_role_id SMALLINT NOT NULL` (`1=primary_category, 2=required_equipment, 3=mentioned_equipment, 4=marketplace_example, 5=work_scope, 6=document_role, 7=risk_tag`), `provenance_tier_id SMALLINT NOT NULL`, `source_ref TEXT NULL`, `is_active BOOLEAN NOT NULL DEFAULT true`.
- **Индексы:** `UNIQUE (epoch_month, target_kind_id, target_id, term_id, relation_role_id)`, `(axis_id, term_id, procurement_id) WHERE is_active = true AND tenant_id IS NULL`, `(procurement_id, target_kind_id, axis_id)`.

#### 6. `intel_review_sentences` (владелец: `04.2`, проверенные фразы обзора документа/пакета)
- **Ключ:** `epoch_month DATE NOT NULL`, `id UUID NOT NULL`, `PRIMARY KEY (epoch_month, id)`.
- **Колонки:** `synthesis_id UUID NULL`, `package_review_id UUID NULL`, `procurement_id BIGINT NOT NULL`, `tenant_id INTEGER NULL`, `level_id SMALLINT NOT NULL` (`1=document, 2=package`), `mode_id SMALLINT NOT NULL` (`1=fact, 2=calculation, 3=question, 4=conflict`), `ordinal SMALLINT NOT NULL`, `text TEXT NOT NULL` (≤400 симв., после `PiiRedactor`), `fact_refs JSONB NOT NULL DEFAULT '[]'`, `issue_refs JSONB NOT NULL DEFAULT '[]'`, `search_tsv TSVECTOR GENERATED ALWAYS AS (to_tsvector('russian', text)) STORED`, `pii_state SMALLINT NOT NULL CHECK (pii_state IN (1, 2))`, `redacted_at TIMESTAMPTZ NULL`.
- **Индексы:** `(procurement_id, level_id) WHERE redacted_at IS NULL AND tenant_id IS NULL`, `GIN (search_tsv)`.

---

### Непартиционированные таблицы (10 из 16)

#### 7. `intel_taxonomy_terms` (владелец: `04.2`, иерархические справочники и категории)
- `id SERIAL PRIMARY KEY`, `axis_id SMALLINT NOT NULL` (`1=industry_category, 2=equipment, 3=material, 4=work_type, 5=brand, 6=document_kind, 7=marketplace_channel, 8=requirement_tag`), `code TEXT NOT NULL`, `parent_id INTEGER NULL REFERENCES intel_taxonomy_terms (id)`, `label TEXT NOT NULL`, `aliases TEXT[] NOT NULL DEFAULT '{}'`, `external_codes JSONB NOT NULL DEFAULT '{}'`, `status_id SMALLINT NOT NULL` (`1=candidate, 2=approved, 3=deprecated, 4=merged`), `merged_into_id INTEGER NULL REFERENCES intel_taxonomy_terms (id)`, `origin_id SMALLINT NOT NULL` (`1=curated, 2=discovery, 3=rule`), `attributes JSONB NOT NULL DEFAULT '{}'`.
- Индексы: `UNIQUE (axis_id, code)`, `GIN (aliases)`, `(axis_id, parent_id)`, `(axis_id, status_id)`.

#### 8. `intel_lot_profiles` (владелец: `H1b`, профиль синтеза и классификации лота)
Связан с `agelto.prc_lots` (без создания фиктивных лотов: для однолотовой закупки без явного лота фиксируется `binding_id = 2` `single_procurement_scope`).
- `id UUID PRIMARY KEY`, `procurement_id BIGINT NOT NULL`, `lot_id BIGINT NULL`, `lot_external_key TEXT NOT NULL`, `binding_id SMALLINT NOT NULL` (`1=explicit_lot, 2=single_procurement_scope`), `tenant_id INTEGER NULL`, `lot_number INTEGER NULL`, `title TEXT NULL`, `initial_price NUMERIC(20,2) NULL`, `currency CHAR(3) NULL`, `status TEXT NULL`, `okpd2_code TEXT NULL`, `primary_category_term_id INTEGER NULL` (в `04.2, 04.3` добавляется FK `REFERENCES intel_taxonomy_terms (id)`), `coverage JSONB NOT NULL DEFAULT '{}'`, `summary_json JSONB NOT NULL DEFAULT '{}'`, `input_signature_hash CHAR(64) NOT NULL`, `observed_at TIMESTAMPTZ NOT NULL`, `updated_at TIMESTAMPTZ NOT NULL`.
- Индексы: `UNIQUE (procurement_id, lot_external_key)`, `(primary_category_term_id, procurement_id) WHERE tenant_id IS NULL`.

#### 9. `intel_package_reviews` (владелец: `05.3`, сводка закупки, конфликты и `DemandLine`)
- `id UUID PRIMARY KEY`, `subject_kind_id SMALLINT NOT NULL`, `subject_id BIGINT NOT NULL`, `procurement_id BIGINT NOT NULL`, `tenant_id INTEGER NULL`, `input_signature_hash CHAR(64) NOT NULL`, `rules_version TEXT NOT NULL`, `is_active BOOLEAN NOT NULL DEFAULT false`, `coverage JSONB NOT NULL` (100% раскладка Zero Silent Loss), `conflicts_count INTEGER NOT NULL DEFAULT 0`, `summary_json JSONB NOT NULL`, `demand_lines_storage SMALLINT NOT NULL CHECK (demand_lines_storage IN (1, 2))` (`1=inline, 2=s3`), `demand_lines_inline JSONB NULL`, `demand_lines_ref TEXT NULL`, `observed_at TIMESTAMPTZ NOT NULL`, `created_at TIMESTAMPTZ NOT NULL DEFAULT now()`.

#### 10. `intel_link_decisions` (владелец: `05.3`, связи между фактами/сметами и решения операторов)
- `id UUID PRIMARY KEY`, `procurement_id BIGINT NOT NULL`, `tenant_id INTEGER NULL`, `left_ref TEXT NOT NULL`, `right_ref TEXT NOT NULL`, `relation_id SMALLINT NOT NULL` (`1=confirms, 2=clarifies, 3=component_of, 4=alternative, 5=duplicate_format, 6=supersedes, 7=contradicts`), `rule_version TEXT NOT NULL`, `decision_id SMALLINT NOT NULL` (`1=proposed, 2=accepted, 3=rejected`), `reason TEXT NULL`, `actor_user_id BIGINT NULL`, `created_at TIMESTAMPTZ NOT NULL`, `updated_at TIMESTAMPTZ NOT NULL`.

#### 11–13. Операционный контур агента (владельцы: `06.1` и `06.2`)
- **`intel_agent_selections` (владелец `06.1`):** `id UUID PRIMARY KEY`, `owner_ref TEXT NOT NULL`, `tenant_id INTEGER NULL`, `visibility_version TEXT NOT NULL`, `filters JSONB NOT NULL`, `as_of TIMESTAMPTZ NULL`, `snapshot_fingerprints JSONB NOT NULL`, `created_at TIMESTAMPTZ NOT NULL`, `expires_at TIMESTAMPTZ NOT NULL`.
- **`intel_agent_calculations` (владелец `06.1`):** `id UUID PRIMARY KEY`, `selection_id UUID NOT NULL REFERENCES intel_agent_selections (id) ON DELETE CASCADE`, `metric_version TEXT NOT NULL`, `dimensions JSONB NOT NULL`, `result_json JSONB NOT NULL`, `included_cnt INTEGER NOT NULL`, `excluded_cnt INTEGER NOT NULL`, `unknown_cnt INTEGER NOT NULL`, `created_at TIMESTAMPTZ NOT NULL`.
- **`intel_saved_searches` (владелец `06.2`):** `id UUID PRIMARY KEY`, `owner_ref TEXT NOT NULL`, `tenant_id INTEGER NULL`, `query_spec JSONB NOT NULL`, `dictionary_version TEXT NOT NULL`, `last_signature_hash CHAR(64) NULL`, `last_checked_at TIMESTAMPTZ NULL`, `created_at TIMESTAMPTZ NOT NULL`, `updated_at TIMESTAMPTZ NOT NULL`.

#### 14–15. Контур архивации >5 лет (владелец: `I0`)
- **`intel_archive_registry`:** `id BIGSERIAL PRIMARY KEY`, `table_name TEXT NOT NULL`, `epoch_month DATE NOT NULL`, `s3_bucket TEXT NOT NULL`, `s3_prefix TEXT NOT NULL`, `manifest_sha256 CHAR(64) NOT NULL`, `row_count BIGINT NOT NULL`, `distinct_procurements BIGINT NOT NULL`, `sum_num_min_si NUMERIC(24,6) NULL`, `parquet_bytes BIGINT NOT NULL`, `state SMALLINT NOT NULL` (`1=exporting, 2=uploaded, 3=verified, 4=detached, 5=quarantined, 6=dropped`), `quarantine_until TIMESTAMPTZ NULL`, `verified_at TIMESTAMPTZ NULL`, `dropped_at TIMESTAMPTZ NULL`. `UNIQUE (table_name, epoch_month)`.
- **`intel_archive_takedowns`:** `procurement_id BIGINT PRIMARY KEY`, `epoch_month DATE NOT NULL`, `redacted_at TIMESTAMPTZ NOT NULL`, `rewritten_at TIMESTAMPTZ NULL` — каждый архивный запрос DuckDB применяет `ANTI JOIN` к этой таблице (мгновенная блокировка выдачи по 152-ФЗ), а ночной джоб пересобирает 1 затронутый месячный Parquet-файл.

#### 16. Канонический Bronze IR `intel_document_ir` (владелец: `IR0`)
Полный DDL и формат конверта `document-ir/1` (4 типа блоков `flow`/`grid`/`xml_tree`/`layout`, `zstd`-сжатие, дедуп по `content_sha256`, `inline_zstd` / `s3_bundle`, 152-ФЗ `PiiRedactor` до записи и команда `intel:replay:from-ir`) закреплены в [S12](12-document-ir-and-promotion.md).

### Регламент архивации >5 лет (61-й месяц)
1. **Многолетние активные контракты (<1–3%):** при достижении 61-го месяца активный снимок переносится в партицию текущего месяца (обновляя `epoch_month` в `agelto` с флагом `is_carried_over = true`), чтобы старая партиция ушла в архив целиком.
2. **Экспорт через DuckDB (с реплики в HA):** выгрузка партиции с `ORDER BY region_id, unit_id, procurement_id` в Parquet (`zstd`, ~0,38 ГБ на 7,5M фактов) → Multipart Upload в S3 Ice (`year=YYYY/month=MM/part-000.parquet` + `manifest.json`).
3. **Reconciliation Gate:** DuckDB читает Parquet обратно из S3 и сверяет `COUNT(*)`, `COUNT(DISTINCT procurement_id)`, `SUM(num_min_si)` и 1 000 случайных строк; без `state = verified` отцепление запрещено.
4. **Бесконтактное отцепление и карантин:** `ALTER TABLE ... DETACH PARTITION ... CONCURRENTLY` → 14 дней карантина → `DROP TABLE` (мгновенное освобождение диска без VACUUM).
5. **Запросы за 6–7-й год:** изолированный DuckDB-воркер (`memory_limit='4GB'`, `threads=4`) читает Parquet из S3 Ice с `ANTI JOIN intel_archive_takedowns`, а PHP объединяет агрегаты из PG (годы 1–5) и DuckDB (годы 6–7).

---

## 4. Поток записи и чтения без 2PC и без риска для основной БД

### Поток записи (Process Core: `extraction` → `publication`)
Межбазовые транзакции (2PC) **запрещены**. Запись строится через идемпотентные шаги:

1. **На стадии `extraction` (вне транзакции основной БД):**
   - Валидация предложения (`TechSpecProposalValidator` + `CanonicalUnit` + `PiiRedactor` — очистка ПДн выполняется **до** записи в `agelto_intel` и `AnalysisPayloadStore`).
   - Сохранение полного синтезированного JSON через `AnalysisPayloadStore`:
     - при `INTEL_PAYLOAD_STORAGE=inline_only` (по умолчанию в Год 1) → всегда `payload_storage = 1` (`inline`, хранится в `payload_inline` под сжатием TOAST LZ4);
     - при `INTEL_PAYLOAD_STORAGE=hybrid_s3` → `inline` при `payload_bytes <= INTEL_PAYLOAD_INLINE_MAX_BYTES` (`8192`), иначе `zstd` → S3 (`payload_storage = 2`, `payload_disk`, `payload_ref`).
   - Идемпотентный `upsert` кандидата (`state = candidate`, `is_active = false`) в `intel.intel_document_syntheses` + `intel.intel_document_sections` по `(epoch_month, document_version_id, analysis_run_id)`.
   - Фиксация прогресса `extraction` в основной `agelto` (включая `epoch_month`, `intel_synthesis_id` и `payload_sha256`).
2. **На стадии `publication` (решение D03):**
   - В одной локальной транзакции `DB::connection('intel')`: проверка `(epoch_month, document_version_id, analysis_run_id)`, перевод прежнего активного синтеза в `superseded`, активация нового (`is_active = true`, `state = active`, `published_at = now()`), и пересборка строк этого документа в `intel_searchable_facts` и `intel_review_sentences` (только если `pii_state IN (1, 2)`).
   - В основной `agelto` под защитой `WorkFinalizer`: запись **лёгкой квитанции** в `prc_ai_analyses` (`status = 'succeeded'`, `result = {"schema": "intel-pointer/1", "epoch_month": "2025-07-01", "intel_synthesis_id": "...", "payload_storage": "inline", "payload_ref": null, "payload_sha256": "...", "pii_state": "redacted", "sections_summary": [...]}` — **<1 КБ**!).
3. **Отказоустойчивость:**
   - При временной недоступности `agelto_intel`: краулинг, сметы и основная БД `agelto` **работают без сбоев**; задача несметного анализа переводится Process Core в `deferred(dependency_unavailable)` (без расходования бюджета `handler_fault` и без повторного вызова LLM!) и при восстановлении связи завершает публикацию идемпотентно.
   - При сбое записи квитанции в `agelto` после активации в `intel`: повторная доставка `publication` видит уже активный `synthesis_id` для этого `analysis_run_id` и просто дописывает квитанцию в `agelto`.
   - Для `H3-min` (`intel_package_membership_events`) и `H1b` (`intel_lot_profiles`): запись идёт fail-open вне критического пути `detail` — при недоступности `intel` ошибка пишется в метрику/лог, а `detail` не падает.

### Поток чтения и контроль прав AzGuard
- **Жёсткий запрет:** никаких cross-DB `JOIN` и FK между `agelto` и `agelto_intel`.
- **Порядок чтения:**
  1. Проверка прав AzGuard и видимости площадок/закупок/документов/анализов выполняется **в основной БД `agelto`**.
  2. Из `agelto` берутся разрешённые `procurement_id`, `epoch_month` и актуальные `current_version_id` / `intel_synthesis_id` (при поиске — фильтр по разрешённым площадкам, затем повторная сверка найденных `procurement_id` и `document_version_id` против `agelto` и AzGuard до выдачи!).
  3. Запрос в `agelto_intel` всегда включает фильтр `tenant_id IS NULL` (инвариант v1) и `redacted_at IS NULL`.
  4. Для открытия полного контекста `AnalysisPayloadStore` читает очищенный JSON (`payload_inline` или `payload_ref` из S3) только после подтверждения прав и актуальности версии.
  5. **Сметы (`prc_estimates*`) остаются в `agelto`:** сводка/ведомость в 05.1 читает сметы из `pgsql`, несметные утверждения — из `intel`, и сводит их в памяти приложения (итог пишется в `intel.intel_package_reviews`).

### Изолированный тестовый стенд (`agelto_core_test`)
- В контейнере `agelto_core_test-core-postgres-1` создаётся отдельная база **`agelto_intel_test`** (и `agelto_intel_test_test_<token>` при `TEST_TOKEN`), подключённая как `DB::connection('intel')`, с `INTEL_PAYLOAD_STORAGE=inline_only` по умолчанию и тестовым бакетом `core-test-intel` в `object-storage` для проверки режима `hybrid_s3`.
- Сброс `rig.py reset()` пересоздаёт обе базы (`agelto_test` и `agelto_intel_test`) и прогоняет обе ветки миграций (`database/migrations` и `database/migrations/intel`).
- Для быстрых прогонов `make core-test-file` (которые выполняются без `reset()`) все тесты, пишущие в `intel`, обязаны использовать трейт `Tests\Support\RefreshesIntelDatabase` (восстановление baseline `agelto_intel_test` аналогично `RefreshTestDatabase`).
- Архитектурный тест `IntelDatabaseIsolationTest` проверяет на реальном PG 19: (1) отсутствие `intel_*` в `agelto_test` и `prc_*` в `agelto_intel_test`, (2) создание партиционированных таблиц и уникальных индексов `epoch_month`, (3) оба режима `AnalysisPayloadStore` (`inline_only` и `hybrid_s3`).
