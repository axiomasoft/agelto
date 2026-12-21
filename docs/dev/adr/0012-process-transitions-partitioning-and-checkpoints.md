---
audience: dev
type: adr
status: living
---

# ADR 0012. Партиционирование переходов и checkpoint-снимки проекций

## Контекст

Таблица `prc_process_transitions` является журналом переходов Process Core и в живом стенде
выросла до 2,42 ГБ (5,07 млн строк), причём 9 индексов занимают 1,67 ГБ при размере heap 0,74 ГБ.
Связанная таблица квитанций `prc_process_projection_receipts` занимает 0,93 ГБ и удерживает
внешний ключ `ON DELETE RESTRICT` на `prc_process_transitions(event_id)`.
В действующем контракте `RetentionPolicy` установлен 365-дневный минимум хранения переходов, а
полный `ProjectionRebuilder` обязан сканировать всю историю таблицы для пересборки счётчиков.

На масштабе 2,5–3 млн документов в год неограниченное хранение переходов и построчных квитанций
в непартиционированных таблицах нарушает целевое плато операционных таблиц основной БД (`<= 10 ГБ`).

## Почему невозможен скалярный watermark

Первоначальная гипотеза замены `prc_process_projection_receipts` одним скалярным watermark
(`last_seq` или `last_event_id` на проектор) **отклонена** по трём проверяемым причинам:

1. **Доставка без гарантии порядка.** `MetricProjector` (`app/Services/Procurement/Process/Projection/MetricProjector.php`)
   применяет события в произвольном порядке (out-of-order: `seq4 -> seq3 -> seq2`, конкурентные
   воркеры, отложенные повторы outbox и карантин отдельных событий).
2. **Отсутствие монотонного идентификатора.** В `prc_process_transitions` первичный ключ `event_id`
   является UUID; глобальной монотонной последовательности `transition_id` в журнале нет, а
   `occurred_at` может совпадать у разных событий и не отражает порядок commit.
3. **Потеря или удвоение счётчиков.** Любой скалярный указатель либо отбросит более раннее событие,
   доставленное позже, либо повторно применит уже учтённые события при ретрае outbox.

Вместо скалярного watermark целевая схема дедупликации строится из двух дополняющих механизмов:
- **закрытых checkpoint-окон** (`prc_process_projection_checkpoints`) с границей `covered_until <= clock_timestamp() - safety_margin`;
- **партиционированных квитанций** `prc_process_projection_receipts` по `(projector_key, event_occurred_at, event_id)`
  в сочетании с барьером `occurred_at < checkpoint.covered_until` в `MetricProjector` (этап M3.2).

## Решение этапа M3.1 (фундамент без ломки инвариантов)

Этап M3.1 внедряется без изменения 365-дневного правила ретеншна и без снятия `ON DELETE RESTRICT`,
сохраняя 100% обратную совместимость всех действующих тестов проекций и [схемы Process Core](../process-schema.md):

1. **Немедленная оптимизация индексов `prc_process_transitions`.**
   - `prc_process_transitions_run_time_idx` переводится в частичный индекс
     `ON prc_process_transitions (run_id, occurred_at, event_id) WHERE run_id IS NOT NULL`
     (немедленное сокращение индекса на ~234 МБ, так как большинство переходов относятся к `work`).
   - `prc_process_transitions_work_time_idx` переводится в частичный индекс
     `ON prc_process_transitions (work_id, occurred_at, event_id) WHERE work_id IS NOT NULL`.
2. **Неизменяемые checkpoint-снимки (`prc_process_projection_checkpoints`).**
   - Схема: `PK (projector_key, checkpoint_generation)`, `FK projector_key -> prc_process_projection_states(projector_key)`,
     `UNIQUE (projector_key, covered_until)`, поля `covered_until`, `totals_json`, `event_count`, `digest`, `created_at`.
   - Запись выполняется только через `ProjectionCheckpointRepository` внутри одной `REPEATABLE READ`
     транзакции под `FOR UPDATE` строки `prc_process_projection_states`.
3. **Условия закрытости окна (`ProjectionCheckpointer`).**
   Checkpoint до `covered_until` фиксируется только если одновременно выполнены все инварианты:
   - проектор находится в `mode = 'active'`, `history_complete = true`, `catalog_hash` совпадает с текущим reducer;
   - соблюдён защитный интервал `safety_margin`: `covered_until <= clock_timestamp() - safety_margin`
     (конкурентный производитель, выделивший событие внутри `safety_margin` и коммитящий позже,
     не попадает в закрытый checkpoint и гарантированно подхватывается при rebuild);
   - отсутствуют неопубликованные сообщения проекции в `prc_process_outbox` (`kind = 'projection'`,
     `published_at IS NULL`) в закрываемом окне (`created_at <= covered_until` или связанный переход
     имеет `occurred_at < covered_until`);
   - отсутствуют неприменённые переходы данного проектора с `occurred_at < covered_until`, требующие
     проекции (исключая `capacity_wait`, который не создаёт дельт и outbox);
   - повторный вызов на том же или более раннем `covered_until` идемпотентен и не создаёт дубликат.
4. **Ускорение `ProjectionRebuilder` от checkpoint.**
   - При наличии checkpoint `ProjectionRebuilder` загружает `totals_json`, `event_count` и `digest`
     последнего checkpoint и проигрывает только хвост `occurred_at >= checkpoint.covered_until`.
   - `digest` вычисляется коммутативной 256-битной суммой по модулю `2^256` от `SHA-256(event_id)`
     с фиксированным начальным вектором `SHA-256('projection-digest:v1')`. Это обеспечивает
     побитово идентичные `digest`, `totals` и `processedEvents` относительно полного rebuild с нуля
     независимо от порядка сканирования и числа промежуточных checkpoint.
   - При отсутствии checkpoint (или при явном `process:metrics-rebuild <projector> --full`)
     выполняется полный rebuild с прежней семантикой.
   - Регулярное снятие checkpoint выполняется командой `process:projection-checkpoint` по расписанию
     в `routes/console.php`.

## Целевой дизайн этапа M3.2 (партиционирование и холодный архив)

После утверждения открытых вопросов (см. ниже) этап M3.2 переведёт горячее хранение переходов
и квитанций на партиционирование с ограниченным TTL:

1. **`prc_process_transitions`:** месячные партиции `PARTITION BY RANGE (occurred_at)`,
   `PK (occurred_at, event_id)`, удаление дублирующего `prc_process_transitions_occurred_idx` (-196 МБ),
   включение `occurred_at` в 4 частичных уникальных индекса `*_seq_unique`.
2. **`prc_process_projection_receipts`:** партиционирование `PARTITION BY RANGE (event_occurred_at)`,
   `PK (projector_key, event_occurred_at, event_id)`, снятие `FK ON DELETE RESTRICT` на
   `prc_process_transitions`, TTL 7 дней после закрытия checkpoint.
3. **Защита от дублей в `MetricProjector`:** события с `occurred_at < checkpoint.covered_until`
   идемпотентно пропускаются без обращения к удалённым старым партициям квитанций.
4. **Pre-DROP хуки и холодный архив:**
   - `TransitionsPartitionPreDropHook`: экспорт партиции в холодный архив (S3), сверка
     `row_count` и `SHA-256`, а также барьер `partition.upper_bound <= min(checkpoint.covered_until)`.
   - `ProjectionReceiptsPreDropHook`: барьер `partition.upper_bound <= min(checkpoint.covered_until)`.
5. **Перечень S14-адаптируемых тестов для M3.2:**
   Пересмотр 365-дневного минимума, снятие `ON DELETE RESTRICT` и переход на партиционированную
   схему осознанно затрагивают следующие 5 тестов проекций/ретеншна (плюс тест структуры ledger):
   - `tests/Feature/Procurement/Process/Projection/RetentionServiceTest.php`
   - `tests/Feature/Procurement/Process/Projection/ProjectionRetentionTest.php`
   - `tests/Feature/Procurement/Process/Projection/ProjectionRebuildTest.php`
   - `tests/Feature/Procurement/Process/Projection/ProjectionConcurrencyTest.php`
   - `tests/Feature/Procurement/Process/Execution/OutboxAndHistoryRetentionTest.php`
   - `tests/Feature/Procurement/Process/Execution/ProcessLedgerSchemaTest.php`

### Открытые вопросы до запуска M3.2

1. Выделять ли 365-дневный аудит действий операторов (`actor_kind = 'operator'`) в отдельную
   компактную таблицу `prc_operator_audit_events` или переводить вместе с `prc_process_transitions`
   на 30–90 дней горячего хранения + холодный архив S3.
2. Подтверждается ли отказ от хранения последнего tombstone-перехода каждой сущности старше TTL
   в `prc_process_transitions` (при условии, что актуальное состояние хранится в `prc_process_work`,
   `prc_process_runs`, `prc_process_incidents` и `prc_control_scopes`).
3. Какой диск и формат закрепляются для холодного архива (`COPY zstd` на выделенный S3-диск) и
   допускается ли короткое окно обслуживания с остановкой четырёх демонов для переключения живой
   таблицы `prc_process_transitions` (`RENAME` + перенос горячих 30–90 дней).
