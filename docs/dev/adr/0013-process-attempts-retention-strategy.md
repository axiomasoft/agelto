---
audience: dev
type: adr
status: accepted
---

# ADR 0013. Стратегия retention `prc_process_attempts` и сводка сбоев `prc_process_failures` (Вариант A)

## Статус

Принято (Вариант A, утверждено владельцем по рекомендации `backlog/plans/procurement-intelligence/evidence/astra-adr-recommendations.md`).

## Контекст

Таблица `prc_process_attempts` хранит историю попыток исполнения Process Core и на живом стенде
выросла до **528 МБ**. В спецификации `S13` (`specs/13-db-retention-and-hygiene.md`, §3) исходно
предлагалось месячное партиционирование `prc_process_attempts` по `started_at` с TTL 30 дней и
переносом сбоев в компактную таблицу `prc_process_failures`.

Аудит схемы (`database/migrations/2026_10_25_100000_create_prc_process_ledger_tables.php`,
`database/migrations/2026_12_12_020000_add_process_failure_diagnostics.php`,
`docs/dev/process-schema.md`) выявил два структурных препятствия для прямого партиционирования
в PostgreSQL:

1. **Fencing-инвариант `UNIQUE (work_id, generation)` и пара `UNIQUE (id, work_id)`.**
   В PostgreSQL любой `UNIQUE`-индекс партиционированной таблицы обязан включать ключ
   партиционирования (`started_at`). Добавление `started_at` в `UNIQUE (work_id, generation)`
   **разрушает кросс-месячную гарантию уникальности поколения**, позволяя создать две попытки
   с одинаковыми `(work_id, generation)` в разных месяцах.
2. **8 входящих внешних ключей из 6 таблиц:**
   - `prc_admission_groups.attempt_id` → `prc_process_attempts(id)`
   - `prc_analysis_llm_requests.attempt_id` → `prc_process_attempts(id)`
   - `prc_observations.attempt_id` → `prc_process_attempts(id)`
   - `prc_outbound_operations.parent_attempt_id` → `prc_process_attempts(id)`
   - `prc_process_work.last_failure_attempt_id` → `prc_process_attempts(id)`
   - `prc_storage_reservations.attempt_id` → `prc_process_attempts(id)`
   - `prc_storage_reservations.(attempt_id, work_id)` → `prc_process_attempts(id, work_id)`
   - `prc_storage_reservations.repair_attempt_id` → `prc_process_attempts(id)`

   Кроме того, `QuarantineReadRepository` выполняет `JOIN prc_process_attempts a ON a.id = w.last_failure_attempt_id`
   для отображения диагностики работ в карантине (`state IN ('blocked', 'failed_item') AND quarantine_tier IS NOT NULL`).

## Рассмотренные варианты

| Вариант | Суть | Выигрыш | Цена |
|---|---|---|---|
| **A (принят)** | Оставить `prc_process_attempts` непартиционированной, сохранить все 8 FK и `UNIQUE (work_id, generation)`. Добавить `prc_process_failures`, обнулять `last_failure_attempt_id` только у завершённых работ вне карантина, удалять батчами терминальные попытки >30д без оставшихся ссылок. | Сохранение ссылочной целостности, глобального fencing и совместимости `QuarantineReadRepository` без рискованной перестройки ядра. | Построчный `DELETE`, нагрузка на `VACUUM` (смягчается тюнингом autovacuum и индексами), остаток строк, удерживаемых внешними ссылками. |
| B (отклонён) | Снять все 8 входящих FK, вынести глобальную уникальность `(work_id, generation)` в отдельный реестр, перевести `prc_process_attempts` на месячные партиции. | Мгновенное `DROP PARTITION`. | Потеря БД-гарантий целостности по 8 FK, усложнение конкурентной финализации и отдельного реестра fencing, высокий риск регрессий. |

## Решение (Вариант A)

1. **Непартиционированная `prc_process_attempts` без снятия ограничений.**
   - Сохраняются `PK (id)`, `UNIQUE (work_id, generation)`, `UNIQUE (id, work_id)` и все 8 входящих FK.
   - Настраивается более агрессивный autovacuum для сдерживания bloat от батч-удалений:
     `autovacuum_vacuum_scale_factor = 0.01`, `autovacuum_vacuum_cost_limit = 2000`.
2. **Компактная сводка сбоев `prc_process_failures`.**
   - `PRIMARY KEY (attempt_id)` — обеспечивает идемпотентный перенос (`ON CONFLICT (attempt_id) DO NOTHING`).
   - Намеренно **без FK** на `prc_process_attempts` и `prc_process_work`, чтобы архивная сводка
     переживала удаление попыток и не блокировала будущий retention `prc_process_work` (`M1.5b`).
   - Поля: `attempt_id`, `work_id`, `generation`, `handler_version`, `terminal_kind`,
     `fault_signature`, `failure_class`, `error_code`, `error_summary`, `peak_memory_bytes`,
     `failure_context`, `failure_context_schema_version`, `started_at`, `finished_at`, `archived_at`.
   - Попадают завершённые попытки (`finished_at IS NOT NULL AND terminal_kind IS NOT NULL`) старше TTL
     (по умолчанию 30 дней = 720 часов), у которых `fault_signature IS NOT NULL`,
     `failure_class IS NOT NULL`, `error_code IS NOT NULL` или
     `terminal_kind IN ('blocked', 'failed_item', 'interrupted', 'handler_fault', 'fault')`.
3. **Трёхшаговый FK-safe retention (`AttemptsRetentionRepository` + `ProcessAttemptsRetention`).**
   Каждый шаг выполняется отдельным ограниченным батчем (по умолчанию до 5 000, максимум 10 000 строк)
   с таймаутами `ProcessTransactionTimeoutRepository` (`lock_timeout <= 1s`, `statement_timeout <= 10s`):
   - **Шаг 1 (`archiveFailures`).** Идемпотентный `INSERT ... ON CONFLICT (attempt_id) DO NOTHING`
     из `prc_process_attempts` в `prc_process_failures` для завершённых сбойных попыток старше TTL.
   - **Шаг 2 (`clearTerminalLastFailureAttemptIds`).** Обнуление `prc_process_work.last_failure_attempt_id = NULL`
     **только** у завершённых работ (`state IN ('succeeded', 'failed_item', 'cancelled', 'superseded')`)
     **вне карантина** (`quarantine_tier IS NULL`), где попытка завершена, старше TTL и (если это сбой)
     уже присутствует в `prc_process_failures`. Блокировка `FOR UPDATE OF w SKIP LOCKED`.
     Поле `last_error_code` сохраняется.
   - **Шаг 3 (`deleteUnreferencedTerminalAttempts`).** Батч-удаление завершённых попыток старше TTL
     у завершённых работ вне карантина, при одновременном соблюдении:
     - если попытка сбойная — запись уже есть в `prc_process_failures`;
     - отсутствуют ссылки по всем 8 входящим FK (`NOT EXISTS` по `prc_process_work.last_failure_attempt_id`,
       `prc_admission_groups.attempt_id`, `prc_analysis_llm_requests.attempt_id`,
       `prc_observations.attempt_id`, `prc_outbound_operations.parent_attempt_id`,
       `prc_storage_reservations.attempt_id` — покрывает и `(attempt_id, work_id)`,
       `prc_storage_reservations.repair_attempt_id`);
     - блокировка `FOR UPDATE OF w, a SKIP LOCKED` в том же порядке (`work -> attempt`), что и
       `WorkFinalizationRepository`, исключающая deadlock и `23503` при конкурентной финализации.
   - В режиме `dryRun = true` выполняются исключительно `SELECT`-запросы без побочных эффектов.
4. **Индексы сопровождения.**
   - `prc_process_attempts_retention_finished_idx` on `prc_process_attempts (finished_at, id) WHERE finished_at IS NOT NULL AND terminal_kind IS NOT NULL`
   - `prc_process_work_last_failure_attempt_idx` on `prc_process_work (last_failure_attempt_id) WHERE last_failure_attempt_id IS NOT NULL`
   - `prc_admission_groups_attempt_idx` on `prc_admission_groups (attempt_id) WHERE attempt_id IS NOT NULL`
   - `prc_analysis_llm_requests_attempt_idx` on `prc_analysis_llm_requests (attempt_id)`
   - `prc_outbound_operations_parent_attempt_idx` on `prc_outbound_operations (parent_attempt_id) WHERE parent_attempt_id IS NOT NULL`
   - `prc_storage_reservations_attempt_idx` on `prc_storage_reservations (attempt_id)`
   - `prc_storage_reservations_repair_attempt_idx` on `prc_storage_reservations (repair_attempt_id) WHERE repair_attempt_id IS NOT NULL`
   - Индексы на `prc_process_failures`: `PK (attempt_id)`, `(work_id, generation)`, `(finished_at DESC, attempt_id)`, `(error_code, finished_at DESC) WHERE error_code IS NOT NULL`.

## Последствия и откат

- **Гарантии:** глобальный fencing `UNIQUE (work_id, generation)` и все 8 FK сохранены; карантин
  (`QuarantineReadRepository`) не теряет диагностику; конкурентная финализация не получает `23503`
  благодаря порядку блокировок `work -> attempt`, `SKIP LOCKED` и проверке терминального состояния работы;
  повторный перенос сбоев идемпотентен по `attempt_id`.
- **Откат:** отключение обработчика `ProcessAttemptsRetention` и `php artisan migrate:rollback`
  миграции `2026_12_21_160000_prc_process_attempts_retention.php` (удаляет `prc_process_failures`,
  созданные индексы и сбрасывает параметры autovacuum на `prc_process_attempts`).
- **Вне `writeSet` M2.3:** подключение `ProcessAttemptsRetention` в `App\Enums\Cleanup\CleanupHandlerKey`,
  `config/cleanup.php`, `config/retention.php` и ссылка на ADR 0013 в `docs/dev/_index.md` оформляются
  отдельной интеграционной правкой.
