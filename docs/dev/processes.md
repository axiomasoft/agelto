---
audience: dev
type: explanation
status: living
---

# Процессы в схемах

Обзор всех фоновых процессов системы. Подробные контракты — в [Process Core](process-core.md),
краулинг — в [конвейере краулинга](crawling-pipeline.md), документы — в
[конвейере документов](document-pipeline.md). Надёжность и обработка отказов вынесены в
[отдельную главу](reliability.md).

## Стадии конвейера

Стадии перечислены в `StageCode`. Каждая стадия — отдельная работа (`prc_process_work`) со своей
очередью и таймаутами из `config/process.php` (`stages`, `queues`). Очередь доставляет только
`ExecuteWorkJob`; состояние хранится в PostgreSQL, а не в очереди.

```mermaid
flowchart LR
    L[listing] --> D[detail]
    D --> SR[status_refresh]
    D --> REF[Ссылка на документ]
    REF -->|спрос и допуск| DL[download]
    DL --> P[prepare]
    P -->|разрешён анализ| S[screening]
    P -.-> IR[Слепок в intel]
    IR --> R[Повторная проверка]
    S --> E[extraction]
    E --> PB[publication]
```

| Стадия | Очередь | Что делает |
|---|---|---|
| `listing` | `process-listing` | Страница реестра площадки → список закупок и задания `detail` |
| `detail` | `process-acquisition` | Карточка закупки: вкладки, участники, журнал, документы |
| `status_refresh` | `process-acquisition` | Периодическая перепроверка статуса открытой закупки |
| `download` | `process-download` | Скачивание документа в объектное хранилище |
| `prepare` | `process-prepare` | Определение формата, распаковка, подготовка таблиц, текста и OCR под контролем ресурсов |
| `screening` | `process-ai` | Классификация документа моделью |
| `extraction` | `process-ai` или группа `ExtractionQueueGroup` при `PROCESS_AI_SUBTYPE_QUEUES=true` | Извлечение сметы: паспорт, строки, итоги |
| `publication` | `process-publication` | Публикация проверенного результата |

Ссылка, слепок и повторная проверка на схеме обозначают данные и действия вне восьми стадий. Сбор и загрузка разделены. [Общий бюджет диска](disk-phase4.md) ограничивает также приём новых карточек. Паузы по-прежнему управляются отдельно. Форматы и правила зависят от [адаптера](platform-extension.md).

## Жизненный цикл работы

Состояния хранятся в колонке `text` и валидируются PHP-enum `WorkState`. Терминальные состояния (`succeeded`,
`failed_item`, `cancelled`, `superseded`) никто не переписывает. Полная таблица переходов с
владельцами — в [Process Core → Состояния работы](process-core.md#состояния-работы).

```mermaid
stateDiagram-v2
    [*] --> ready: WorkStoreRepository.storeWork
    ready --> admitted: WorkFeeder → AdmissionRepository.admit
    deferred --> admitted: due_at наступил
    admitted --> running: WorkStoreRepository.claim
    admitted --> admitted: CapacityWait / истекла доставка
    running --> succeeded: WorkFinalizer.finish
    running --> ready: частичный прогресс
    running --> deferred: StageDeferred (retry_at)
    running --> blocked: StageBlocked / лимит ошибок кода
    running --> failed_item: StageFailedItem
    running --> ready: reconciler, истёк lease
    blocked --> ready: reconciler, пауза снята
    ready --> cancelled: CancelWork
    blocked --> superseded: RetryHandlerFaultedWork
    succeeded --> [*]
    failed_item --> [*]
    cancelled --> [*]
    superseded --> [*]
```

## Доставка одной работы

```mermaid
sequenceDiagram
    participant F as feed (FeederDaemon)
    participant DB as PostgreSQL
    participant R as relay (RelayDaemon)
    participant Q as Redis/Horizon
    participant W as ExecuteWorkJob → WorkRunner
    participant H as StageHandler
    F->>DB: admit: work → admitted + outbox work_wake
    R->>DB: claim outbox work_wake
    R->>Q: dispatch ExecuteWorkJob
    Q->>W: deliver
    W->>DB: claim: admitted → running, lease
    W->>H: execute(WorkInput, ExecutionContext)
    H-->>W: StageOutcome (без открытой транзакции на время I/O)
    W->>DB: finalize: результат + переход + outbox projection
```

Повторная доставка того же сообщения безопасна: claim проверяет `dispatch_generation`, и
устаревшая доставка ничего не исполняет.

## Фоновые службы

`php artisan process:daemon {relay|reconcile|feed|project}`. Параметры — `config/process.php`,
ключ `daemons`. Каждая служба пишет heartbeat раз в 10 с и считается живой 30 с.

```mermaid
flowchart TB
    subgraph DB[PostgreSQL]
        O[(prc_process_outbox)]
        W[(prc_process_work)]
        T[(prc_process_transitions)]
    end
    O -->|feeder_wake| feed
    feed -->|admit + work_wake| W
    feed --> O
    relay -->|work_wake → очередь| Q[Horizon]
    O --> relay
    reconcile -->|истёкшие lease, блокировки, исход провайдера| W
    O -->|projection| project
    T --> project
    project --> V[(витрины чтения)]
```

| Служба | Ответственность | Такт |
|---|---|---|
| `feed` | Выдача работы по линиям (lanes) с учётом ёмкости и справедливости (`WorkFeeder`); `feeder_wake` ускоряет такт | 2 с ±20% |
| `relay` | Публикация `work_wake` из outbox в очереди Horizon | ожидание 250–500 мс |
| `reconcile` | Категории восстановления по очереди: истёкшие `running`/`admitted`, проверка блокировок, проверка инвариантов, ошибки кода, сверка исхода у провайдера. Сбой одной категории не останавливает остальные | 5 с ±20% |
| `project` | Обновление витрин чтения из outbox и переходов | 1 с |

## Правила разбора страниц

Правила разбора хранятся в `prc_parsing_rule_sets` / `prc_parsing_rule_versions` и читаются
`ParsingRuleSetResolver`. Каждый вызов читает указатель на активную версию, а содержимое версии
кэшируется по ключу «версия + хэш + режим» (до 32 записей). Поэтому новая активная версия
подхватывается без перезапуска воркеров.

```mermaid
stateDiagram-v2
    [*] --> draft: createDraft
    [*] --> validated: auto-heal кандидат
    draft --> active: publish / activate
    validated --> active: activate или авто-активация
    active --> superseded: активирована другая версия
    superseded --> active: rollback
```

Команды: `parsing-rules:validate`, `parsing-rules:publish`, `parsing-rules:rollback`,
`parsing-rules:history`, `parsing-rules:export`, `parsing-rules:auto-heal`.

- `ParsingRuleManager::publish` идёт в одной транзакции под блокировкой набора правил; повторная
  публикация тех же правил возвращает активную версию и ничего не пишет.
- Дрейф вёрстки (`DriftSignal`, уровень `DriftSeverity`) пишет `LoggingDriftCollector` в журнал
  `parsing.drift_detected`: один раз на сигнал/стадию/поле, `critical` — уровнем error.
- Одно патологическое значение, на котором регулярное выражение превысило лимит, пропускается
  (`SafeRegex::matchOrMiss`, журнал `parsing.regex_skipped`), остальная страница разбирается.

### Автолечение

```mermaid
flowchart TD
    A[Сигналы дрейфа или сломанная страница] --> M{auto_heal_mode}
    M -->|disabled| X[ничего]
    M -->|propose / auto_promote_fallback| C[Кандидат:<br/>FallbackPromotion или CandidateDiscovery]
    C --> V[Валидация схемы правил]
    V --> R[Dry run на образцах и регрессионных фикстурах]
    R -->|хуже или без улучшения| X
    R -->|лучше, без регрессий| T[Транзакция под блокировкой набора правил]
    T --> H{Такой хэш уже есть?}
    H -->|да| X
    H -->|нет| S[Версия validated + события candidate_proposed/verified]
    S --> AA{Разрешена авто-активация<br/>и базовая версия всё ещё активна?}
    AA -->|да| ACT[active]
    AA -->|нет| REV[остаётся на проверку оператору]
```

## Асинхронные задачи AgentHub

Длинные вызовы модели через AgentHub идут как удалённая задача. Состояние — в
`llm_async_operations`, статусы хранятся в `text` и валидируются `AsyncOperationStatus`.

```mermaid
flowchart LR
    subgraph local[Локальные шаги]
        U[uploading] --> SB[submitting]
    end
    subgraph hub[Хаб выполняет задачу]
        QD[queued] --- IN[ingesting] --- RN[running] --- VL[validating] --- RP[repairing]
    end
    subgraph term[Терминальные]
        CO[completed]
        FA[failed]
        VF[validation_failed]
        CA[cancelled]
        UO[unknown_outcome]
    end
    SB --> hub
    hub --> term
```

- Пока задача не терминальна, стадия возвращает `StageDeferred(waiting_remote_job)` и не держит
  воркер; следующий опрос — по `next_poll_at`.
- Терминальный статус в базе не перезаписывается более поздним опросом
  (`AsyncOperationRepository::observe`).
- Квитанция проверяется на совпадение задачи, ключа идемпотентности, хэша запроса, аккаунта,
  модели и режима оплаты. Расхождение или `unknown_outcome` блокирует работу с причиной
  `provider_result_unknown`; повторная отправка не делается.
