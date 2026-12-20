# S13. Ограниченный рост основной БД `agelto`: хранение, партиционирование и TTL

[Старт](../README.md) · [Все спецификации](README.md) · [Трек M](../phases/00e-db-hygiene.md) · [Хранение S11](11-intel-storage.md) · [Канонический IR S12](12-document-ir-and-promotion.md) · [Исполнение](../EXECUTION.md)

**Основание (аудит `agelto` 20.12.2026 + архитектурный вердикт Claude Opus 5.5):**
За ~12 дней архивного прогона (220 тыс. закупок / 249 тыс. док. / 34 тыс. скачанных версий) основная БД `agelto` выросла до **`19,56 ГБ`** (229 таблиц в `public`), из которых бизнес-данные занимают **~1,2 ГБ**, а **~15 ГБ (~77%)** — операционные журналы, outbox, переходы, телеметрия и дубли `recipe_json`:
- `pxm_audit_events` — `3,54 ГБ` (5,19M строк; `proxyma.retention` 32 оп./ч не догоняет поток);
- `prc_process_outbox` — `2,66 ГБ` (5,47M строк; `process.outbox` в состоянии `saturated`: пик `1,45M/сутки` vs лимит удаления `720K/сутки`);
- `prc_process_transitions` — `2,42 ГБ` (5,07M строк, 9 индексов = `1,67 ГБ` при heap `0,74 ГБ`; жёсткий минимум 365 дней);
- `pulse_entries` — `1,95 ГБ` (1,04M строк; нет демона `pulse:work` / Redis ingest);
- `prc_analysis_runs` — `1,12 ГБ` на всего `23 266` строк (`toast 1 082 МБ`: `recipe_json` = `880,23 МБ` при всего **27 уникальных `recipe_hash`** → на 2,5M док./год это **~100 ГБ/год чистого дубля**!);
- `prc_process_work` (`1,01 ГБ`), `prc_process_projection_receipts` (`0,93 ГБ`), `prc_detail_snapshots` (`0,56 ГБ`), `prc_process_attempts` (`0,53 ГБ`), `prc_admission_groups` (`0,31 ГБ`), `prc_operation_intents` (`0,30 ГБ`), `bh_tasks` (`0,23 ГБ`), `prc_storage_reservations` (`0,17 ГБ`), `llm_budget_reservations` (`0,14 ГБ`), `llm_provider_calls` (`0,11 ГБ`).

**Цель трека M:** зафиксировать жёсткое **плато операционных таблиц `agelto` ≤ 10 ГБ** (диапазон `5–13 ГБ`, алерт > `15 ГБ`) на масштабе **2,5–3 млн документов/год**, без потери ACID, FK и инвариантов восстановления Process Core.

---

## 1. Механизмы хранения (что работает, а что опасно)

| Механизм | Реальный эффект в PostgreSQL 19 | Где применять | Где КАТЕГОРИЧЕСКИ запрещено |
|---|---|---|---|
| **Другая схема (`ops`, `pxm`)** | **НЕ снижает** размер, WAL, I/O и VACUUM-bloat. Даёт только порядок (права, `pg_dump -n`). | Опционально для новых служебных таблиц, но само по себе проблему роста не решает | Не считать заменой партиционированию и TTL |
| **Отдельная БД (`agelto_ops` / `pulse`)** | Изолирует I/O, VACUUM, бэкапы и размер. **Ломает ACID и FK** с `agelto` | **Только** независимые от бизнес-транзакций данные: **`pulse_*`** (`PULSE_DB_CONNECTION`), сырая телеметрия | `prc_process_outbox`, `prc_process_work`, `prc_process_transitions`, `prc_process_attempts`, `prc_process_projection_receipts`, `prc_operation_intents`, `prc_storage_reservations`, `llm_budget_reservations`, `prc_analysis_runs`, `pxm_audit_events` |
| **`UNLOGGED` таблицы** | Пишут без WAL, но **лежат на диске** («таблиц только в памяти» в PG нет). При crash **обнуляются**, отсутствуют на репликах/PITR, на них нельзя ссылаться FK | **Только** пересоздаваемые/расходные данные: `pulse_entries`, `pulse_aggregates` (в отдельной БД), кеши, rate-limit | Все таблицы Process Core, квитанции идемпотентности, бюджетные/дисковые резервы, аудит с FK (потеря при crash ломает Transactional Outbox и даёт перерасход/дубли!) |
| **Redis** | Быстрый буфер ingest без нагрузки на PG | **`PULSE_INGEST_DRIVER=redis`** + демон `pulse:work`; кратковременные локи | Долговечные очереди/состояния Process Core |
| **`pg_partman` + `DETACH CONCURRENTLY` + `DROP`** | Мгновенное освобождение диска без dead tuples, VACUUM и WAL-штормов | Все потоки **> 100 тыс. строк/сутки** (`outbox`, `transitions`, `pxm_audit_events`, `pxm_attempts`/`observations`, `prc_process_attempts`, `llm_provider_calls`) | Не использовать без проверки «0 активных/недоставленных» перед `DROP` |

---

## 2. Общие правила очистки и дедупликации

1. **Порог партиционирования:** поток **> 100 тыс. строк/сутки** → только `pg_partman` + `DETACH PARTITION ... CONCURRENTLY` + `DROP TABLE`. Построчный `DELETE LIMIT 500` на таких таблицах **запрещён**.
2. **Батч-очистка для меньших потоков:** удаление пачками по **5 000–10 000 строк** в рамках лимита времени тика (вместо 500/мин), строго по индексу `(state, finished_at)` или partial-индексу, с настройкой `autovacuum_vacuum_scale_factor = 0.01–0.02` и повышенным `autovacuum_vacuum_cost_limit`.
3. **Запрет жёстких FK из изменяемого состояния на партиционируемые логи:** на партиционированную таблицу с входящими FK нельзя выполнить `DROP PARTITION`. Входящие FK на лог-таблицы заменяются мягкой ссылкой + контрольной задачей целостности (или копированием нужных полей в receipt).
4. **Безопасность перед `DROP PARTITION`:** перед снятием партиции обязательна проверка отсутствия незавершённых/недоставленных строк; «зависшие» строки старше TTL переносятся в DLQ-таблицу с алертом, а нужная статистика сворачивается в компактные rollup-таблицы.
5. **Единый реестр политик и наблюдаемость (`config/retention.php` + `ops:retention` / `CleanupPipeline`):** для каждого семейства экспортируются метрики `lag_seconds`, `saturated`, `oldest_row_age_seconds`, `table_bytes`, `partitions_count`.

---

## 3. Каноническая матрица хранения, партиционирования и TTL

| Семейство таблиц | Механизм хранения и партиционирования | Оптимальный TTL | Стратегия очистки |
|---|---|---|---|
| **`prc_analysis_runs.recipe_json`** *(M1)* | Вынести в неизменяемый словарь **`prc_analysis_recipes (recipe_hash BYTEA PRIMARY KEY, recipe_json JSONB NOT NULL, created_at TIMESTAMPTZ)`** (триггер запрещает `UPDATE`, хеш по каноническому JSON/JCS). В `prc_analysis_runs` остаётся `recipe_hash` с FK на словарь; входящие FK на `prc_analysis_runs.id` не меняются | Рецепты — вечно (~1 МБ) | Одноразовая миграция: проверка 1-к-1 `(recipe_hash → recipe_json)` → `INSERT DISTINCT` → FK `NOT VALID` → `VALIDATE` → `DROP COLUMN recipe_json` → перепись таблицы (`VACUUM FULL` в окне обслуживания) для возврата ~1,08 ГБ TOAST |
| **`pulse_entries`, `pulse_aggregates`, `pulse_values`** *(M1)* | Отдельное подключение **`PULSE_DB_CONNECTION`** (таблицы там можно перевести в `UNLOGGED`) + **`PULSE_INGEST_DRIVER=redis`** + демон `pulse:work` + сэмплинг/отключение шумных рекордеров (`UserRequests`, `CacheInteractions`, `SlowQueries` ≥ 1 с, `sample_rate=0.1`) | `trim.keep = 7 days` (в dev 24–72 ч) | `pulse:work` периодически вызывает `Pulse::trim()` (отдельной команды `pulse:trim` в upstream Laravel Pulse нет — проверено `php artisan list pulse`) |
| **`prc_process_outbox`** *(M2)* | Добавить `created_at TIMESTAMPTZ NOT NULL DEFAULT now()`; **дневные партиции** `PARTITION BY RANGE (created_at)`, `PRIMARY KEY (created_at, message_id)`, partial-индекс `WHERE published_at IS NULL`, отдельная таблица идемпотентности **`prc_process_outbox_dedup (dedup_key PRIMARY KEY, created_at)`** (т.к. `UNIQUE` партиции обязан включать ключ партиционирования) и DLQ **`prc_process_outbox_dead`** | Доставленные — **48–72 ч** | Своя задача снятия партиций (авто-`retention` partman выключен!). `premake >= 4` + default-партиция с алертом. Перед `DETACH CONCURRENTLY` + `DROP`: проверить `0` строк с `published_at IS NULL`; если есть старше 72 ч — перенести в `prc_process_outbox_dead` с алертом; синхронно чистить `prc_process_outbox_dedup` старше 72 ч |
| **`pxm_audit_events`** *(M2)* | Заменить FK `pxm_catalog_command_receipts → pxm_audit_events` мягкой ссылкой (с копированием нужных полей в receipt). **Дневные партиции** по `created_at`. Успешные однотипные события сворачивать в почасовые **`pxm_audit_rollups`**; ошибки и смены состояния писать полностью | Сырые события — **7–14 дней**, rollup — **13 мес.** | `DETACH CONCURRENTLY` + `DROP PARTITION` |
| **`pxm_attempts`, `pxm_observations`, `pxm_observation_applications`** *(M2)* | **Дневные партиции** по `created_at` | Сырые — **7 дней**, rollup — **90 дней** | `DETACH CONCURRENTLY` + `DROP PARTITION` |
| **`pxm_permits`, `pxm_demands`, `pxm_operations`, `pxm_reservations`** *(M1)* | Обычные таблицы + индекс по `(status, finished_at)` | Терминальные — **3–7 дней** | Батч-удаление 5–10K строк с лимитом времени |
| **`prc_process_attempts`** *(M2)* | **Месячные партиции** по `started_at`. Перед `DROP` переносить сбои в компактную `prc_process_failures` | **30 дней** | `DETACH CONCURRENTLY` + `DROP PARTITION` |
| **`llm_provider_calls`** *(M2)* | **Месячные партиции** + дневные агрегаты стоимости (`llm_cost_daily`) | Сырые вызовы — **90 дней**, агрегаты — **вечно** | `DETACH CONCURRENTLY` + `DROP PARTITION` |
| **`prc_detail_snapshots`** *(M1)* | Дедупликация по хешу нормализованного payload (дубль без изменений не пишется) + `SET COMPRESSION lz4` | Последний снимок + снимки с изменениями — хранить; неактуальные — **30 дней** | Батч-удаление 5–10K строк |
| **`prc_process_work`** *(M1)* | Активная работа в основной таблице; контроль размера `input_payload`/`checkpoint` (крупные полезные нагрузки по ссылке) | Терминальные — **30 дней** | Батч-удаление: сначала дочерние строки, затем `work` |
| **`prc_admission_groups`** *(M1)* | `fillfactor = 75` для HOT-обновлений + агрессивный autovacuum (`scale_factor = 0.01`) | Закрытые — **72 ч** | Батч-удаление 5–10K строк |
| **`prc_operation_intents`** *(M1)* | Обычная таблица (при росте >100K/сут — дневные партиции) | Завершённые — **7 дней** (окно ретраев + запас) | Батч-удаление 5–10K строк |
| **`prc_storage_reservations`** *(M1)* | Обычная таблица | Освобождённые/подтверждённые — **24 ч** (активные неприкосновенны!) | Батч-удаление 5–10K строк |
| **`bh_tasks`** *(M1)* | Обычная таблица | Успешные — **14 дней**, ошибки — **30 дней** | Батч-удаление 5–10K строк |
| **`llm_budget_reservations`** *(M1)* | Перед удалением сворачивать в `llm_budget_daily` | Закрытые — **7 дней** | Батч-удаление 5–10K строк |
| **`prc_process_transitions` + `prc_process_projection_receipts`** *(M3, нужен ADR)* | **Месячные партиции** `prc_process_transitions` по `occurred_at` + аудит/удаление дублирующих из 9 индексов (`1,67 ГБ` при heap `0,74 ГБ`) + холодный архив старых партиций (`COPY zstd` / Parquet в S3). Замена построчных `prc_process_projection_receipts` **водяным знаком на проектор** (1 строка на проектор, если применение строго упорядочено; иначе партиции синхронно с `transitions`, TTL **7 дней**). Ввести **checkpoint проекций** (снимок + `transition_id`) | Горячие в БД — **30 дней** (после готовности checkpoint-rebuild отмена правила «365 дней»!); архив по политике | `DETACH CONCURRENTLY` + экспорт в холодный архив + `DROP PARTITION` |

---

## 4. Целевой потолок (Steady-State) в `agelto` при 2,5 млн док./год

| Семейство | Steady-state, ГБ |
|---|---:|
| `prc_process_outbox` (3 дня) | 0,3 – 1,0 |
| `prc_process_transitions` (30 дней, после чистки дублей индексов) | 2,0 – 5,0 |
| `prc_process_projection_receipts` (водяной знак / 7 дн.) | ~0 – 0,2 |
| `pxm_audit_events` (7–14 дн.) + `pxm_audit_rollups` | 0,5 – 2,0 |
| Прочие `pxm_*` | 0,3 – 0,5 |
| `pulse_*` | **0** в `agelto` (0,2–0,5 в отдельной БД) |
| `prc_process_work` + `prc_process_attempts` | 0,7 – 2,0 |
| `prc_detail_snapshots` | 0,3 – 1,0 |
| `admission`, `intents`, `storage_reservations`, `bh_tasks`, `llm_*` | 0,7 – 1,5 |
| **Итого операционные таблицы `agelto` (плато — не растёт со временем!)** | **5 – 13 ГБ (цель ≤ 10 ГБ, алерт > 15 ГБ)** |

Отдельно линейно растут только полезные бизнес-таблицы в `agelto`: **~3–6 ГБ/год** (`prc_procurements`, `prc_documents`, `prc_estimates*`, `prc_ai_analyses` с `intel-pointer/1`, `prc_analysis_runs` без `recipe_json`). Плюс закладывается **25–30%** запаса SSD на WAL и временный bloat.

---

## 5. Инварианты для `SchemaInventory` и тестов Process Core

1. **`tests/Support/ProcessCore/SchemaInventory.php` + `schema-inventory.json` + `docs/dev/process-schema.md`:**
   - Инвентарь обязан игнорировать дочерние партиции (`pg_class.relispartition = true`) и таблицы `partman.template_*`, проверяя только родительские таблицы и их колонки/индексы/конфиг — иначе ежедневные партиции `*_pYYYYMMDD` будут ежедневно ломать `verify-schema.php` и `test_schema_inventory.py`.
2. **Миграции и тестовый стенд (`agelto_core_test`):**
   - Laravel Schema Builder не поддерживает `PARTITION BY`, используется сырой SQL в миграциях; `part_config` не попадает в `schema:dump`, поэтому миграции обязаны создавать стартовые партиции (или вызывать `partman.create_parent` с fallback на статические + default-партицию), чтобы `INSERT` в тестах никогда не падал.
3. **Обязательные регрессионные проверки:**
   - атомарность `work + transition + outbox` в одной транзакции на партиционированном `outbox`;
   - блокировка `DROP PARTITION` при наличии недоставленных сообщений в партиции + перенос в `prc_process_outbox_dead` по таймауту;
   - rebuild проекций из checkpoint + хвоста горячих партиций;
   - идемпотентность проектора после замены `receipts` водяным знаком.
