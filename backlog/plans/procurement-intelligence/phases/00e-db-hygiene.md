# Трек M · гигиена основной БД `agelto`

Трек разделён на атомарные последовательные карточки после независимого аудита Neon (`commit 48587d080d37ae88b2aaa08e3605a2fd9f1c5657`). Каждая карточка имеет отдельный файл в [`../cards/`](../cards/), проверенный 14-польный инвентарь в [`../context-inventory/`](../context-inventory/), точный `writeSet`, тест и gate.

## Порядок

- **Ветка M1 (W04, все `GREEN`):** `I0.1` → `M1.1` → `M1.2` → `M1.3` → `M1.4a` → `M1.4b` → `M1.5a` → `M1.6` → `M1.7` → (`03.1a`–`03.3`).
- **Ветка M2/M3 `GREEN` (W16–W21):** `M2.0` → `M2.1` → `M2.4` → `M3.1`.
- **Отложенные `PLAN_GAP` (W22–W26, запуск запрещён до закрытия ADR/upstream):** `M3.2` → `M2.2` → `M2.3` → `M1.5b` → `M1.5c`.

| Карточка | Волна | Статус | Граница результата | Ревью |
|---|---:|---|---|---|
| [M1.1](../cards/M1.1.md) | W04 | `GREEN` | `SchemaInventory` учитывает `relispartition` и синхронизирован с `test_schema_inventory.py` | rig-gate |
| [M1.2](../cards/M1.2.md) | W04 | `GREEN` | `prc_analysis_recipes` (репозиторий в `Recipes/`, т.к. `Repositories/Procurement/Ai/` = 25/25!), dual-write trigger и backfill | Astra `r7a` |
| [M1.3](../cards/M1.3.md) | W04 | `GREEN` | Все 10 проверенных production-читателей `recipe_json` (вкл. `AnalysisRun` и `EstimatesTable`) переведены на `prc_analysis_recipes` | Astra `r7a` |
| [M1.4a](../cards/M1.4a.md) | W04 | `GREEN` | `PULSE_DB_CONNECTION`, `PULSE_INGEST_DRIVER=redis`, throttling рекордеров; 3 дашборд-карточки и `PulseCardsTest` сохранены | rig-gate |
| [M1.4b](../cards/M1.4b.md) | W04 | `GREEN` | Сервис `pulse-work` (`profiles: [observability]`), `02-pulse-db.sql`, `PulseStorageRepository` + `pulse:ensure-unlogged` с guard от `agelto` | rig-gate |
| [M1.5a](../cards/M1.5a.md) | W04 | `GREEN` | `config/retention.php`, фасад `ops:retention`, 4 метрики и TTL-очистка 4 FK-свободных таблиц (`admission_groups`, `storage_reservations`, `bh_tasks`, `detail_snapshots`) | rig-gate |
| [M1.6](../cards/M1.6.md) | W04 | `GREEN` | Единый writer `prc_detail_snapshots` (`DetailSnapshotRepository` + `ListingStoreRepository` + `StatusFinalizer`), `payload_hash` + `LZ4` | rig-gate |
| [M1.7](../cards/M1.7.md) | W04 | `GREEN` | `DROP COLUMN prc_analysis_runs.recipe_json`, обратимый `down()` (`DISABLE/ENABLE TRIGGER`), S14-адаптация 17 raw-SQL тестов | Astra `r7a` |
| [M2.0](../cards/M2.0.md) | W16 | `GREEN` | Движок партиционирования: `PartitionRepository`, daily+monthly, `DETACH CONCURRENTLY` вне TX, `PartitionPreDropHook`, interval-aware `/ready` | Astra `r7b` |
| [M2.1](../cards/M2.1.md) | W16 | `GREEN` | Дневные партиции `prc_process_outbox` + `prc_process_outbox_dedup` + DLQ `prc_process_outbox_dead` + фикс `deadTuples()` и `SchemaInventory:488` | Astra `r7b` |
| [M2.4](../cards/M2.4.md) | W20 | `GREEN` | Дневная витрина `llm_cost_daily` (`cost_micros=NULL` для `subscription_quota`) **без** партиционирования vendor-таблицы `llm_provider_calls` | rig-gate |
| [M3.1](../cards/M3.1.md) | W21 | `GREEN` | ADR 0012, `prc_process_projection_checkpoints`, checkpoint-rebuild и partial `run_time_idx` (-234 МБ) при 0 поломках старых тестов | Astra `r7c` |
| [M3.2](../cards/M3.2.md) | W22 | `PLAN_GAP` | Месячные партиции `prc_process_transitions` + партиционированные receipts `PK(projector_key, event_occurred_at, event_id)` + cold archive (ждёт 3 решения ADR 0012) | Astra `r7c` |
| [M2.2](../cards/M2.2.md) | W23 | `PLAN_GAP` | Подключение upstream `axiomasoft/proxyma` v1.3.0 (подавление `CatalogAudit::read()` — 99.9967% из 3.6 ГБ; `local/vendors/proxyma` нельзя править в Agelto) | Astra `r7b` |
| [M2.3](../cards/M2.3.md) | W24 | `PLAN_GAP` | Retention `prc_process_attempts` + `prc_process_failures` (ждёт выбор ADR 0013 по 8 входящим FK и fencing `UNIQUE(work_id, generation)`) | Astra `r7b` |
| [M1.5b](../cards/M1.5b.md) | W25 | `PLAN_GAP` | TTL `prc_process_work` / `prc_operation_intents` (ждёт решение по финансовым FK `prc_analysis_llm_requests`/`prc_direct_batch_items` и `dueLag()`) | Astra `r7a` |
| [M1.5c](../cards/M1.5c.md) | W26 | `PLAN_GAP` | `llm_budget_reservations` (нет timestamp + взаимный NOT NULL FK с `llm_provider_calls`) и `pxm_*` (ждёт upstream `controllm`/`proxyma`) | Astra `r7a` |

## Общие ограничения

- В каждой волне выполняется строго не более одной миграционной полосы (`touches_migrations: true`).
- Удаление колонки запрещено до отдельного impact inventory, синхронизации `SchemaInventory` + `test_schema_inventory.py` и теста обратной совместимости.
- Любая карточка со статусом `PLAN_GAP` заблокирована до закрытия всех её `open_questions` и повторного preflight.
- Полные suites выполняются только на финальном SHA, после принятия всех целевых карточек.
