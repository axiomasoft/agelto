---
audience: dev
type: explanation
status: living
---

# Надёжность и обработка отказов

Глава описывает, как система переживает отказы и как это проверяется. Процессы, на которые она
ссылается, показаны в [схемах процессов](processes.md); подробные инварианты — в
[Process Core](process-core.md).

## Принципы

1. **Состояние — в PostgreSQL, очередь — только транспорт.** Потеря Redis или Horizon не теряет
   работу: outbox (`prc_process_outbox`) переотправит сообщение, а claim по
   `dispatch_generation` отбросит лишние доставки.
2. **Внешний I/O вне транзакций.** HTTP, объектное хранилище и вызовы моделей не выполняются при
   открытой транзакции БД. Результат пишется отдельной короткой транзакцией.
3. **Каждый отказ классифицирован.** Обработчик стадии возвращает один из типов `StageOutcome`
   (`StageSucceeded`, `StagePartial`, `StageDeferred`, `StageBlocked`, `StageFailedItem`), а
   исключения разбирает `WorkRunner`.
4. **Наша ошибка не роняет конвейер.** Неожиданное исключение обработчика расходует ограниченный
   бюджет на пару «работа + версия обработчика» (`max_handler_faults_per_work_version`, по
   умолчанию 3). После лимита работа блокируется с причиной `handler_fault_limit`, остальные
   работы продолжают исполняться.
5. **Повтор безопасен.** Повторная доставка, повторный импорт правил, повторная публикация и
   повторное автолечение не создают дублей.

## Классификация исключений в `WorkRunner`

```mermaid
flowchart TD
    T[Исключение при исполнении] --> D{DependencyUnavailable?}
    D -->|да| DU[DeliveryOutcome.DependencyUnavailable<br/>работа не тронута, повтор позже]
    D -->|нет| P{PDOException?}
    P -->|да| TR{DatabaseFailureClassifier.isTransient}
    TR -->|да| DU
    TR -->|нет| F[handler fault]
    P -->|нет| L{LeaseLost / SliceExhausted?}
    L -->|LeaseLost| LL[исполнение прекращено,<br/>владелец уже другой]
    L -->|SliceExhausted| SE[StageDeferred slice_exhausted]
    L -->|другое| F
    F --> B[HandlerFaultEvidence → WorkFinalizer.finishHandlerFault<br/>счётчик ошибок; на лимите — blocked]
```

## Отказы и реакции

| Отказ | Где обрабатывается | Реакция |
|---|---|---|
| Временная ошибка БД (разрыв соединения, в том числе общий `HY000` с текстом о потере соединения; нехватка ресурсов; остановка сервера; таймаут запроса; сериализация, дедлок или блокировка, не снятые повторами `ProcessTransaction`) | `DatabaseFailureClassifier` | Доставка возвращается как `DependencyUnavailable`, работа остаётся `running` до recovery; бюджет ошибок обработчика не расходуется. Если в обработчике случилась конкуренция (`40001`, `40P01`, `55P03`), БД доступна, поэтому работа сразу уходит в `deferred(dependency_unavailable)` с повтором через 30–35 с, без ожидания конца lease |
| Площадка недоступна, лимит частоты, WAF | маршрутизация и бюджеты сети (`config/outbound.php`) | `StageDeferred` с `rate_limit`, `target_cooldown`, `no_route`; экспоненциальный cooldown маршрута и цели |
| Битый ответ по одной закупке | `FetchItemRejected`, `FailureScope::Item` | Только эта закупка уходит в `failed_item` |
| Вёрстка изменилась на нескольких закупках | `AdapterHealthRepository::observe` | При `input_layout_attempts`/`distinct_inputs` разных входах за окно адаптер переходит в `held` и открывается инцидент `adapter_contract_held`; счётчик отдельный от сетевых отказов |
| Регулярное выражение превысило лимит на одном значении | `SafeRegex::matchOrMiss` | Значение пропускается, журнал `parsing.regex_skipped` |
| Дрейф вёрстки | `LoggingDriftCollector` | Журнал `parsing.drift_detected`, дедупликация, не более 100 сигналов на разбор |
| Процесс воркера убит | reconcile: `expired_running` | По истечении lease работа возвращается в `ready` (generation+1) |
| Ответ провайдера оплачен, исход неизвестен | `blocked(provider_result_unknown)` | Повторной отправки нет; reconcile сверяет исход по `provider_recovery_due_at` |
| Удалённая задача AgentHub не готова | `AgentHubAsyncGeneration` | `StageDeferred(waiting_remote_job)`, воркер свободен |
| Хранилище, конвертер, провайдер недоступны | обработчики стадий | `StageDeferred` с `storage_unavailable`, `converter_unavailable`, `provider_unavailable` |

## Блокировки и аренда

- Работа исполняется под lease (`config/process.php`, `stages.*.lease`). Обработчик продлевает его
  кооперативно (`execution.heartbeat_seconds`) и не начинает внешний запрос, если до конца lease
  не хватит времени (`canStart`).
- Порядок таймаутов проверяется при загрузке: slice < job timeout < Horizon timeout <
  `retry_after` < lease.
- Изменения правил разбора сериализуются блокировкой строки набора правил
  (`ParsingRuleStoreRepository::lockActiveVersion`).
- Время владения сверяется по `clock_timestamp()` базы, а не по часам воркера.

## Сценарные тесты отказов

| Набор | Где | Что доказывает |
|---|---|---|
| Faults | `tests/Integration/Procurement/Faults` | Обрыв соединения с БД, падение Horizon, убийство relay, убийство процесса после оплаченного ответа |
| Load | `tests/Integration/Procurement/Load` | Ширина 10 и 20 воркеров без потерь и дублей |
| E2E | `tests/Integration/Procurement/E2e` | Многопроцессный конвейер через Horizon |
| Concurrency | `tests/Integration/Procurement/Concurrency` | Гонки admission, claim, finalize, каталога, хранилища |
| Правила разбора | `tests/Feature/Procurement/Parsing/ParsingRuleLifecycleScenarioTest.php` | Публикация, повтор, правка, ошибка, откат, отключение; повторное автолечение без дублей |
| Изоляция сбоев разбора | `tests/Unit/Procurement/Parsing/ParsingFailureIsolationTest.php` | Одна аномальная ячейка или строка журнала не ломает страницу; дрейф виден в журнале |
| Отказы БД в обработчике | `tests/Feature/Procurement/Process/Recovery/DatabaseFailureScenarioTest.php` | Четыре дедлока подряд не исчерпывают бюджет и не блокируют работу; обрыв соединения (`HY000`) оставляет работу `running`, recovery возвращает её, повтор завершается |
| Статусы AgentHub | `tests/Unit/Llm/Recovery/AsyncOperationStatusTest.php` | Перечисление совпадает с типом БД и индексом опроса |

Запуск: `make core-test-faults`, `make core-test-load`, `make core-test-e2e`,
`make core-test-concurrency` — на изолированном стенде, см.
[стенд тестов Process Core](runbooks/process-test-rig.md).
