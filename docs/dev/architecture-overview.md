---
audience: shared
type: explanation
status: living
---

# Обзор архитектуры в схемах

Страница даёт общую картину на одном экране: из чего состоит система, как работа проходит
через Process Core, как классифицируются отказы источников и как устроен CI. Подробности и
точные контракты — на страницах, на которые ведут ссылки в каждом разделе. Версии окружения
перечислены в [обновлении окружения](runbooks/environment-upgrade.md).

## Компоненты и потоки данных

```mermaid
flowchart LR
    subgraph Внешний мир
        EIS[Площадки закупок<br/>ЕИС и др.]
        LLM[Провайдер ИИ<br/>Gemini]
        OP[Оператор<br/>браузер]
    end
    subgraph Хост
        NGINX[NGINX хоста<br/>TLS]
        subgraph Docker Compose
            APP[app<br/>Laravel + Filament]
            HZ[horizon<br/>воркеры ExecuteWorkJob]
            SCH[scheduler]
            DMN[process-*<br/>relay, reconcile, feed, project]
            PG[(PostgreSQL 19<br/>prc_* ledger)]
            RQ[(redis<br/>очереди)]
            RC[(redis-cache)]
            RS[(redis-session)]
            S3[(Silo<br/>S3-хранилище)]
            TOOLS[tool_supervisor<br/>qpdf, Ghostscript, OCR]
        end
    end
    OP --> NGINX --> APP
    APP --> PG
    APP --> RS
    APP --> RC
    SCH --> PG
    DMN --> PG
    DMN -->|outbox → wake| RQ
    RQ --> HZ
    HZ --> PG
    HZ -->|прокси, DNS pinning| EIS
    HZ -->|send gate, бюджет| LLM
    HZ --> S3
    HZ --> TOOLS
```

Источник истины для исполнения — PostgreSQL: work, попытки, переходы и outbox живут в таблицах
`prc_*`. Redis только доставляет сообщения; при его потере reconcile и relay восстанавливают
доставку из PostgreSQL. Сетевые вызовы и объектный I/O не выполняются внутри открытых транзакций
БД. Подробнее: [архитектура](architecture.md), [Process core](process-core.md),
[восстановление](runbooks/process-recovery.md).

## Стадии конвейера

```mermaid
flowchart LR
    L[listing] --> D[detail]
    D --> DL[download]
    DL --> P[prepare]
    P --> SC[screening]
    SC --> EX[extraction]
    EX --> PUB[publication]
    D -.периодически.-> SR[status_refresh]
```

Основной источник листинга — выгрузка CSV площадки, HTML-обход — запасной путь. Каждая стадия
выполняется одним `ExecuteWorkJob` по work из ledger; стадии ИИ (`screening`, `extraction`)
проходят через финансовый gate отправки и бюджет. Подробнее:
[краулинг](crawling-pipeline.md), [документы](document-pipeline.md),
[поставщики LLM](llm-providers.md).

## Жизненный цикл work

```mermaid
stateDiagram-v2
    [*] --> ready
    ready --> admitted: WorkFeeder, допуск по ёмкости
    deferred --> admitted: срок наступил
    admitted --> running: claim в WorkRunner
    admitted --> blocked: пауза или hold обработчика
    running --> succeeded
    running --> ready: частичный результат
    running --> deferred: повтор позже
    running --> blocked: неизвестный результат провайдера,<br/>лимит ошибок обработчика
    running --> failed_item: третья ошибка item
    blocked --> ready: снятие паузы, сверка провайдера
    ready --> cancelled
    admitted --> cancelled
    running --> superseded: изменился вход
    succeeded --> [*]
    failed_item --> [*]
    cancelled --> [*]
    superseded --> [*]
```

Терминальные состояния (`succeeded`, `failed_item`, `cancelled`, `superseded`) никто не
переписывает. Каждый переход — одна транзакция с записью перехода и outbox. Полная таблица
переходов и владельцев: [Process Core → Состояния работы](process-core.md#состояния-работы).

## Классификация отказов источника

Адаптер площадки возвращает типизированный результат запроса, а не исключение: успешный
(`DetailFetched`, `ListingFetched`), отклонённый по одной записи (`FetchItemRejected` с
`ItemFailureReason`), отложенный (`FetchDeferred` с `DeferralReason`) или заблокированный
(`FetchBlocked`). Область отказа задаёт `FailureScope`: `none`, `item`, `adapter`, `origin`.
Вид отказа описывает факт, а реакция на него задаётся политикой.

```mermaid
flowchart TD
    R[Ответ площадки] --> S{Результат адаптера}
    S -->|разобран| OK[DetailFetched / ListingFetched]
    S -->|битые данные одной записи| IT[FetchItemRejected<br/>scope item → failed_item только этой записи]
    S -->|ошибка контракта вёрстки| AD[scope adapter<br/>счётчик здоровья адаптера,<br/>на пороге — held и инцидент]
    S -->|лимит, cooldown, нет маршрута| DF[FetchDeferred<br/>повтор после retry_at]
    S -->|отказ площадки целиком| OR[scope origin<br/>cooldown площадки]
```

Подробнее о реакциях — в [надёжности](reliability.md).

Здоровье маршрутов прокси и целей считается отдельно (route-global, route-target, target),
429 не вызывает ротацию, а 407 удерживает версию учётных данных. Подробнее:
[Process core](process-core.md), [сетевой слой краулинга](crawling-pipeline.md).

## CI

Репозиторий рассчитан на закрытый режим, поэтому CI экономит минуты: фильтр путей решает, какие
задачи нужны, устаревшие прогоны той же ветки отменяются, зависимости кэшируются, а все actions
закреплены по SHA.

```mermaid
flowchart LR
    CH[changes<br/>фильтр путей] --> PF[preflight<br/>Pint, PHPStan, контракты]
    CH --> BS[build-security<br/>образы, Trivy]
    PF --> Q[quality]
    PF --> T[tests<br/>4 шарда]
    PF --> FL[faults]
    PF --> E2E[e2e]
    PF --> RQ[release-quality]
    PF --> LD[load<br/>W10, W20]
    Q --> G{ci-gate}
    T --> G
    FL --> G
    E2E --> G
    RQ --> G
    LD --> G
    BS --> G
```

`CI gate` запускается всегда. Ошибка или отмена любой задачи блокирует слияние.
На pull request и push в `main` фильтры путей допускают пропуск части задач. Изменения
E2E-сценариев и конфигурации Playwright включают браузерную проверку на pull request.

Полный прогон запускается ежедневно в 04:00 UTC, при публикации релиза и вручную
(`workflow_dispatch`). Для успеха обязательны `changes`, `preflight`, `release-quality`,
`faults`, `load` на ширинах 10 и 20, `e2e` и `build-security`.
Тесты выполняются на [изолированном стенде](runbooks/process-test-rig.md).
