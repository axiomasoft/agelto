# Agelto · Wave 2 · Надёжность и производительность

**18 декабря 2026 · [исходный SHA 238b19436](https://github.com/axiomasoft/agelto/commit/238b19436403d4a879b1b38c142ae64c9f1b019c) · шесть спецификаций готовы к исполнению.**

## Утверждённый порядок исполнения

**[02-document-flow](02-document-flow.md) → [03-analysis-recovery](03-analysis-recovery.md) → [04-acquisition](04-acquisition.md) → [05-cleanup](05-cleanup.md) → [06-ops-discovery](06-ops-discovery.md) → [01-ci](01-ci.md).**

Начинать с **W2-02a**. Сначала устранить остановки конвейера и проверить поведение узлов. **W2-01 выполняется последней в конце Wave 2 целиком** — восстановление CI gate, сборка обязательных контрактов и ускорение. Это позволяет проверить итоговый код всех узлов вместе и избежать длинных полных прогонов посреди рефакторинга. Номер карточки и приоритет P0 обозначают область и риск, порядок задаёт строка выше.

В исходном срезе у 10 044 подготовленных версий есть заблокированная работа, у 997 неопределённых вызовов без async-записи регулярно меняется updated_at, темп очистки опубликованного outbox ниже известного притока за границу TTL. У исходного SHA красный CI. До зелёного gate на конкретном SHA выпуск через CD закрыт.

## Подэтапы и готовность к запуску

Готовность в таблице означает возможность начать разработку при указанном условии. Реализация, доступность стенда и прохождение приёмки этим статусом не подтверждаются. Внутри каждой карточки двигаться сверху вниз. Подэтап завершается отчётом по критериям выхода и проверкой отката. Числа исходного среза отделены от проектных целей. Заданные для экспериментов пороги и выбор внешнего приёмника в 06A не описывают действующие настройки production.

| Узел и владелец | Подэтап | Готовность к запуску | Что предъявить на выходе |
|---|---|---|---|
| [02 · Document / Process Core](02-document-flow.md) · P0 | 02a · Диагностика | **Старт Wave 2** | Причина каждого нулевого решения, исходные замеры без смены выдачи |
| 02 | 02b · Защита и удержания | После 02a, включение после проверки байтов и inode | 7 суток Shadow, сосед получает выдачу за ≤2 прохода и ≤30 с |
| 02 | 02c · Prepare | После 02b | Прогресс OCR, остановка пустых повторов, 0 утечек после kill |
| [03 · Extraction / Llm / Process Core](03-analysis-recovery.md) · P0 | 03a · Hotfix missing_linkage | После 02c | 0 записей в work при неизменной холодной сверке |
| 03 | 03b · Retention и идентичность | После 03a | Защищённые доказательства переживают GC и потерю истории |
| 03 | 03c · Recovery | После 03b | Свежая квитанция за ≤2 прохода, нет лишних отправок |
| 03 | 03d · Классификатор | После 03c | Replay и ≥1 000 решений за ≥7 суток без необъяснённых расхождений |
| 03 | 03e · Утрата и публикация | После 03d | Аудит решения, одна материализация, старый вызов не повторяется |
| 03 | 03f · Обрывы screening | После 03e | Фаза обрыва известна, после двух обрывов вход изолирован |
| 03 | 03g · Разделение классов | После 03f | Совпадают checkpoint, эффекты, CLI и eval |
| [04 · Acquisition / Process Core](04-acquisition.md) · P1 | 04a · Ёмкость и допуск | После 03g | ≥2× меньше proxy_wait на успех без снижения выпуска и голодания |
| 04 | 04b · Пакетные контракты | После 04a | Replay на закреплённых версиях, 0 лишних передач |
| 04 | 04c · DownloadHandler | После 04b | Совпадают исходы Range, ETag и гонок доставок |
| 04 | 04d · Uploaded | После 04c | Восстанавливаемый результат сохранён до решения владельца |
| [05 · Cleanup / Process Core / Proxyma](05-cleanup.md) · P1 | 05a · Proxyma | После 04d | Восемь проверок полномочий, стек пуст |
| 05 | 05b · Постоянная политика outbox | После 05a и проверки читателей TTL | Фактическая мощность ≥1,5× пикового притока |
| 05 | 05c · Autovacuum и ускоренная очистка | После 05b | За ≤7 суток отставание <2 интервалов, возврат к постоянному темпу |
| 05 | 05d · Бюджет и статусы | После 05c | Каждый доступный handler стартует за интервал + 1 такт |
| 05 | 05e · Курсоры GC | После 05d | Продвижение оригиналов и сирот после перезапуска |
| 05 | 05f · Гонки blob | После 05e | 0 потерь защищённых объектов и повторных списаний |
| [06 · Ops](06-ops-discovery.md) · P1 | 06A.1 · Наблюдение | После 05f, проверить схему rig | Unknown не закрывает инцидент, потеря pulse видна за ≤3 мин |
| 06 | 06A.2 · Balance | После 06A.1 | Восемь стадий, detail и refresh разделены, p95 SQL <1 с на 1× и 5× |
| 06 | 06A.3 · Доставка | После 06A.2 | Подтверждение critical, 0 слепых повторов ambiguous |
| 06 · Discovery | 06B.1 · Владение | После 06A.3 | Один активный ключ, проверки 119/120/121/420 с |
| 06 | 06B.2 · Восстановление | После 06B.1 | Capture без submit, однократный учёт и продвижение следующей заявки |
| [01 · CI / Ops / Discovery](01-ci.md) · P0 | 01a · Gate и контракты | **Только после 06B.2** | Инвентарь совпадает, нарушений SQL 0, два полных зелёных запуска |
| 01 | 01b.1 · Контракт графа | После 01a | Обязательный skip воспроизводимо делает gate красным |
| 01 | 01b.2 · Ускорение | После 01b.1, **финал Wave 2** | Медиана цикла −25% или лучше, p95 не растёт, runner-минуты ≤+15% |

## Как проходить волну

- В 02–06 добавлять регрессии вместе с изменением узла и выполнять адресные проверки через `make core-test-file TEST_FILE=<путь>` на [изолированном стенде](../../docs/dev/runbooks/process-test-rig.md). При изменении выдачи проверять весь каталог Liveness. Использовать управляемые часы и эмуляторы, без платных вызовов. Соблюдать [протокол живых процессов](../../docs/dev/runbooks/live-development.md).
- При первом запуске rig сверить инвентарь и фактическую схему. На исходном SHA несовпадение блокирует запуск до Pest. Подготовить согласованный инвентарь и описание схемы в отдельном тестовом дереве, далее поддерживать их вместе с миграциями узлов. Не отключать verify-schema и не переписывать журнал. В 01a проверить итоговую схему, upgrade и генерацию для CI. Это позволяет начать 02 без предварительного полного CI.
- В 02 учитывать неопределённые вызовы консервативно и измерять фактическое место без ожидания будущей очистки. В 03 передавать подтверждённые переходы в проекцию 02. В 04 сохранять условия завершения uploaded, в 05 учитывать активное восстановление 03 и ссылки 04. В 06 сверить сигналы всех четырёх узлов в Shadow.
- По каждому подэтапу записать SHA, версии политики и зависимостей, размер и окно выборки, показатели до и после, результат отрицательного контроля и отката. Не переводить модельный результат в статус подтверждённого наблюдения на рабочем стенде. В 01 собрать доказательства, выполнить `make core-quality`, проверку workflow и полный CI. Для выпуска действует [CD по SHA](../../docs/dev/runbooks/production-deploy.md).

Исторические ревью Opus 5.5 High сохранены отдельно для [02](opus-review-02-document-flow.md), [03](opus-review-03-analysis-recovery.md), [04](opus-review-04-acquisition.md), [05](opus-review-05-cleanup.md), [06](opus-review-06-ops-discovery.md) и [01](opus-review-01-ci.md). Для исполнения достаточно соответствующей спецификации.

## Карта системы

```mermaid
flowchart TD
    L[listing] --> D[detail]
    R[status_refresh] --> D
    D --> I[Ссылки и намерения загрузки]
    I --> DL[download]
    AF[AnalysisFeeder и маршрут screening] -->|первичный спрос| DL
    DL --> P[prepare и OCR]
    P --> S[screening]
    S -->|extract| X[extraction и окна]
    X --> U[publication и выбор активной сметы]
    S -->|после сохранения| GC[CleanupPipeline и GC]
    U -->|состояние и ссылки| GC
    GC -->|учёт места| BP[DocumentBackpressure]
    BP --> DL
    BP --> P
    L -.-> NET[ProxyPool, BrowseHub и Proxyma]
    D -.-> NET
    DL -.-> NET
    S -.-> AI[ControLlm и AgentHub]
    X -.-> AI
    AI -.->|общий слот для wire| NET
    P -.->|подготовленные версии| DS[Discovery, локальный CLI]
    DS -.->|низкий приоритет| AI
    CORE[Process Core, PostgreSQL и outbox] --> OPS[Ops Supervisor]
    GC -.->|история| OPS
    OPS --> O[Инциденты и доставка]
```

Стрелка refresh → detail обозначает повторное чтение карточки. В `app/Services/Procurement/Process/Infrastructure/ProcessPolicy.php` восемь стадий, включая отдельный status_refresh. Очистка, Ops и Discovery имеют независимые условия запуска. Схема показывает зависимости данных и обратную связь. Обязательного перехода из публикации в Discovery нет.

| Участок | Где находится решение | Что пересекает границу |
|---|---|---|
| Обнаружение и карточка | `app/Repositories/Procurement/Crawler/ListingStoreRepository.php::backfillDetailReferences`, `app/Services/Procurement/Acquisition/Detail/SnapshotFinalizer.php::persistLocked` | Ссылка на detail, части snapshot, версии и связи документов. Повтор чтения не должен умножать спрос. |
| Выдача и транспорт | `app/Services/Procurement/Process/Daemons/FeederDaemon.php` и `RelayDaemon.php` в том же каталоге | Feed обрабатывает feeder_wake и полный обход, admission резервирует parent/leaf, relay передаёт work_wake. Horizon исполняет с generation, lease и checkpoint. Сеть и хранилище вне транзакций. |
| Восстановление и отчётность | `app/Services/Procurement/Process/Daemons/RecoveryReconciler.php::categories`, `app/Services/Procurement/Process/Daemons/ProjectorDaemon.php::tick` | Reconcile обрабатывает истёкшие аренды, допуски, блокировки, неизвестные результаты и BrowseHub. Project читает projection, `app/Services/Procurement/Process/Projection/MetricProjector.php::apply` применяет событие по получателям. Контролировать задержку каждой очереди отдельно от heartbeat. |
| Анализ | `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php`, `tools/estimates-kit/src/position_manifest.rs` (grid, pdf), `app/Repositories/Procurement/Ai/PublicationRepository.php` | Для смет действует [ADR 0011](../../docs/dev/adr/0011-position-manifest-and-unified-windowing.md). Обязательны exact, окно ≤40, добор только пропусков. Подтверждённая квитанция, публикация и выбор primary — разные состояния. |
| Обслуживание | `routes/console.php`, `tools/agelto-supervisor/src/supervisor.rs`, `tools/agelto-supervisor/src/watchdog.rs` | Rust управляет процессами и watchdog. PHP Ops измеряет бизнес-состояние, ведёт инциденты и outbox доставки. CLI Discovery получает подготовленные данные под отдельными правами и квотой. |

## Численная база для повторного сравнения

MCP `agelto_postgres`, БД `agelto`, роль `agelto_mcp_ro`. Запуски попыток за **[2026-12-17 16:00, 2026-12-18 16:00) UTC**. Для длительности взят percentile_disc по разности finished_at − started_at с округлением до 0,01 с, для памяти — peak_memory_bytes в МиБ. Работа может иметь несколько partial, ожиданий и повторов. Эти времена не измеряют полный путь документа.

| Стадия | Попытки | Разные work | Deferred | Interrupted | p95 / p99, с | Пик PHP p95, МиБ |
|---|---:|---:|---:|---:|---:|---:|
| listing | 943 | 471 | 472 | 0 | 4,61 / 7,09 | 139 |
| detail | 39 191 | 2 303 | 36 845 | 15 | 0,34 / 0,62 | 127 |
| status_refresh | 20 636 | 4 718 | 15 918 | 0 | 0,33 / 0,63 | 129 |
| download | 8 | 4 | 4 | 0 | 0,17 / 0,17 | 123 |
| prepare | 7 539 | 478 | 20 | 0 | 15,72 / 87,80 | 131 |
| screening | 2 316 | 214 | 1 654 | 91 | 1,78 / 547,23 | 151 |
| extraction | 1 614 | 120 | 1 309 | 0 | 1,43 / 2,38 | 143 |
| publication | 1 | 1 | 0 | 0 | 1,06 / 1,06 | 111 |

Для download и publication выборки слишком малы для вывода о перцентилях. Одна prepare на момент первого замера не завершилась. При повторном запросе завершились все 7 539, приведённые перцентили не изменились. Память обрывов может отсутствовать, внешние процессы в ней не учтены.

<details>
<summary>Повторить агрегат попыток одним SELECT</summary>

```sql
SELECT w.stage, count(*) AS attempts, count(DISTINCT a.work_id) AS works,
       count(*) FILTER (WHERE a.terminal_kind = 'deferred') AS deferred,
       count(*) FILTER (WHERE a.terminal_kind = 'interrupted') AS interrupted,
       count(a.finished_at) AS finished,
       percentile_disc(ARRAY[0.95, 0.99]) WITHIN GROUP
         (ORDER BY round(extract(epoch FROM a.finished_at - a.started_at), 2)) AS seconds,
       count(a.peak_memory_bytes) AS memory_samples,
       percentile_disc(0.95) WITHIN GROUP
         (ORDER BY round(a.peak_memory_bytes / 1048576.0, 1)) AS peak_mib
FROM prc_process_attempts a
JOIN prc_process_work w ON w.id = a.work_id
WHERE a.started_at >= '2026-12-17 16:00Z' AND a.started_at < '2026-12-18 16:00Z'
GROUP BY w.stage
ORDER BY w.stage
```

</details>

## Архитектурный долг и границы аудита

- В инвентаре Git 2 068 PHP-файлов app, 236 545 строк по wc -l. CodeGraph использован для путей вызовов, зависимостей обработчиков и тестов. Регистрации в контейнере, SQL, workflow, файлы пакетов и миграции сверены напрямую. Существующий [бриф декомпозиции](../p2-god-classes-decomposition.md) частично устарел. B2 уже сокращён до 197 строк в DeterministicSpreadsheetEstimateParser, 497 в HybridExcelTrack и 250 в NativeEstimateTrack. Для B3/B4 приоритетны границы повторов, принадлежности вызова и транзакций в 03–04.
- Дополнительные точки для 03 — `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php` (1 957 строк, public handle, private runDryRun/runLive/admitAndClaimCliWork) и `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php` (2 143, public run/evaluateRun, private computeRunFingerprint/resolveOrAllocateRun). Сначала зафиксировать паритет входа, результата, digest и повторного запуска CLI/eval, затем отделять ввод-вывод от расчёта. Размер не доказывает задержку рабочего конвейера. Сохранять `tests/Unit/Architecture/DirectorySizeGuardTest.php` и лимит 25 прямых PHP-файлов на каталог.
- Снимки БД делались последовательно около 15:59–16:15 UTC. Отдельные счётчики меняются во время работы. Начальный pg_stat_database показывал 0 deadlocks и 528 GB временных записей при пустом stats_reset. В снимках pg_locks ожидающих не было. Тексты чужих pg_stat_statements скрыты. Причинная связь со временем отдельных запросов не установлена. Для Ops измерен конкретный SELECT с планом, детали в 06.
- Последняя миграция стенда `2026_12_18_120000_remove_auto_download_enabled` отличается от дерева. Ops и Discovery на этой БД не подтверждены. Docker socket недоступен, локальный PHP 8.4.1 при требовании зависимостей ≥8.6.0 не запускает Artisan. Свежие записи четырёх heartbeat не заменяют строгую проверку здоровья. Код запущенных процессов, RSS, продакшен, внешние сервисы и состояние поставки не проверены. Цифры не следует переносить на production.
- Источник по CI — [запуск HEAD](https://github.com/axiomasoft/agelto/actions/runs/50330389063) и [исторический прогон](https://github.com/axiomasoft/agelto/actions/runs/50285178233). Обе итоговые проверки неуспешны. В `.github/workflows/deploy.yml:29–74` автоматический путь требует успешного push CI, ручной ищет успешный запуск по SHA. Для выпуска использовать [CD по SHA](../../docs/dev/runbooks/production-deploy.md). Аудит ограничен чтением и постановкой задач, изменения среды, прогоны, очистка и выпуск не выполнялись.
