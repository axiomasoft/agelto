---
audience: dev
type: reference
status: living
---

# Process Core: журнал исполнения

PostgreSQL — единственный источник истины об исполнении. Работа (`prc_process_work`), намерения, попытки,
допуск, журнал переходов и outbox живут в таблицах `prc_*`; Redis и Horizon только доставляют сообщения.
Точный DDL и владелец каждой колонки — в [схеме](process-schema.md) (генерируется из БД). Диаграммы стадий,
состояний и доставки — в [процессах](processes.md); эксплуатация — в
[управлении процессами](runbooks/process-controls.md) и [восстановлении](runbooks/process-recovery.md).

```mermaid
flowchart LR
    S[Создание работы<br/>WorkStoreRepository] --> L[(prc_process_work<br/>ready)]
    L -->|WorkFeeder: допуск| A[admitted + outbox work_wake]
    A -->|RelayDaemon| Q[Redis: ExecuteWorkJob]
    Q --> R[WorkRunner: claim]
    R --> H[StageHandler]
    H --> F[WorkFinalizer: результат + преемники + журнал]
    F --> L
    REC[RecoveryReconciler] -.->|истёкшая аренда, потерянная доставка| L
```

## Модель данных

| Слой | Таблицы | Назначение |
|:--|:--|:--|
| Управление | `prc_control_scopes` | Цепочки пауз `system` → `acquisition` или `documents` → стадия → когорта; включённость по умолчанию и ручное переопределение в одной строке |
| Обработчики | `prc_process_handler_holds` | Допуск версии обработчика (уникально по стадии и версии); `held` требует подписи или инцидента |
| Ёмкость | `prc_process_lanes`, `prc_admission_groups`, `prc_process_reservations` | Полосы (W — выдано, C — выполняется); группа допуска = работа + поколение доставки + полный набор полос |
| Запуски | `prc_process_runs`, `prc_process_run_work` | Обход `collecting` → `complete`/`incomplete`; связи `required`/`observes` |
| Работа | `prc_operation_intents`, `prc_process_work`, `prc_process_attempts` | Намерение до работы; ровно один внешний ключ владельца на стадию; поколение, токен, аренда; неизменяемые попытки |
| Журнал | `prc_process_transitions`, `prc_process_outbox`, `prc_process_incidents` | Переход и намерение проекции — в одной транзакции; outbox по видам сообщений |
| Среда | `prc_process_daemon_heartbeats` | Живость каждого экземпляра демона |

Ограничения БД, на которых держится модель:

- стадия работы, намерения, резервов и допуска ограничена `SchemaSupportedStages` (восемь значений `StageCode`);
- у работы ровно один непустой внешний ключ владельца своей стадии;
- `running` ⇔ токен и аренда; `admitted` ⇔ срок видимости доставки; `deferred` ⇔ `due_at`;
- `provider_recovery_due_at` заполнен ровно у `blocked(provider_result_unknown)`;
- `item_failures` в 0..3; одно активное намерение на субъект, одна активная группа допуска на работу,
  один нерешённый инцидент на отпечаток; последовательность переходов сущности уникальна;
- каскадное удаление — только у членов группы допуска.

Репозитории записи — `app/Repositories/Procurement/Process` и `CrawlStoreRepository`; все пишут явным SQL в
транзакции вызывающего, идентификаторы создаются до неё: `RunStoreRepository`, `WorkStoreRepository`
(`storeIntent`, `storeWork`, `linkRun`, `claim`, `heartbeat`), `ControlRepository`, `HandlerAuthorityRepository`,
`LaneRepository`, `TransitionRepository`, `OutboxRepository`, `IncidentRepository`. Ключ работы строит
`WorkIdentity` из неизменяемого входа: повтор того же входа не создаёт вторую работу.

## Стадии, очереди и таймауты {#стадии-очереди-и-таймауты}

| Стадия | Полосы (родитель → лист) | Область паузы | Очередь (`connection`) |
|:--|:--|:--|:--|
| `listing` | `acquisition` → `acquisition.listing` | `acquisition` | `process-listing` (`process_long`) |
| `detail` | `acquisition` → `acquisition.detail` | `acquisition` | `process-acquisition` (`process_short`) |
| `status_refresh` | `acquisition` → `acquisition.status_refresh` | `acquisition` | `process-acquisition` (`process_short`) |
| `download` | `download` | `documents` | `process-download` (`process_download`) |
| `prepare` | `prepare` | `documents` | `process-prepare` (`process_long`) |
| `screening` | `analysis` → `analysis.screening` | `documents` | `process-ai` (`process_ai`) |
| `extraction` | `analysis` → `analysis.extraction` | `documents` | `process-ai` (`process_ai`) |
| `publication` | `publication` | `documents` | `process-publication` (`process_short`) |

Лимиты полос (`config/process.php`, `lanes`; менять можно в панели «Параметры конвейера», см.
[рабочие настройки](runtime-settings.md)): W/C = 20/4 у `acquisition`, `detail` и `download`; 10/2 у `listing`,
`status_refresh`, `prepare`, `publication`; 20/10 у `analysis` и обоих листьев. Лимиты родителя и листа действуют
одновременно. Для `extraction` дополнительно действует ограничение активных окон одного документа
(`max_concurrent_windows_per_document`, 1–8).

Цепочка таймаутов проверяется при сборке `StageQueueMap` и нарушается с указанием ключа конфигурации:
`slice < job timeout < Horizon timeout < retry_after < lease`.

| Стадия | slice | job | Horizon | `retry_after` | lease |
|:--|--:|--:|--:|--:|--:|
| `detail`, `status_refresh`, `publication` | 90 | 110 | 120 (`publication` 180) | 210 | 240 |
| `listing`, `prepare` | 240 | 260 | 280 (`prepare` 340) | 390 | 420 |
| `download` | 340 | 360 | 380 | 420 | 480 |
| `screening`, `extraction` | 270 | 400 | 420 | 480 | 540 |

Число процессов Horizon задают супервайзеры в `config/horizon.php`: `listing` 3, `acquisition` 5; остальные —
из переменных `HORIZON_DOWNLOAD_MAX_PROCESSES` (10), `HORIZON_PREPARE_MAX_PROCESSES` (8),
`HORIZON_AI_MAX_PROCESSES` (24), `HORIZON_PUBLICATION_MAX_PROCESSES` (6). Это потолок процессов, а не допуска:
допуск определяют полосы. Очередь `default` и `supervisor-1` остаются для уведомлений и почты.

## Допуск и захват

Операции допуска, захвата, завершения и восстановления берут один и тот же **полный префикс блокировок**:

1. области управления `FOR SHARE` (сортировка `scope_key COLLATE "C"`);
2. строка версии обработчика `FOR SHARE`;
3. все полосы `FOR UPDATE` (по id);
4. субъекты `FOR UPDATE` (по ключу таблицы, затем PK);
5. работа `FOR UPDATE` (у допуска и восстановления — `SKIP LOCKED`).

До блокировок идёт чтение снимка без блокировок. Если состав блокировок изменился, транзакция откатывается и
читает снимок заново, а не берёт блокировку позже. Каждая операция — одна `ProcessTransaction` (`lock_timeout` 2 с,
`statement_timeout` 5 с, до трёх попыток на `40P01`, `40001`, `55P03`). Строка, взятая `FOR SHARE`, в той же
транзакции не обновляется.

| Операция | control | handler | lanes | subjects | work |
|:--|:--|:--|:--|:--|:--|
| допуск | SHARE | SHARE | UPDATE | UPDATE | UPDATE SKIP LOCKED |
| захват | SHARE | SHARE | UPDATE | UPDATE | UPDATE |
| heartbeat | — | — | — | — | CAS |
| checkpoint | — | — | — | UPDATE | CAS |
| завершение, сбой обработчика | SHARE | SHARE | UPDATE | UPDATE | UPDATE |
| восстановление, `CancelWork` | SHARE | SHARE | UPDATE | UPDATE | UPDATE |
| `setMode` (пауза) | предки SHARE, строка UPDATE | — | — | — | — |
| outbox | — | — | — | — | свой вид, `SKIP LOCKED` |

**Допуск** (`AdmissionRepository::admit`). Под блокировками повторно проверяются: работа `ready` или `deferred` с
наступившим сроком, нет активной группы, вход и голова субъекта не изменились, области управления включены,
обработчик здоров, `COUNT` резервов каждой полосы меньше W, курсор справедливости и ограничение когорты. Выдача
атомарна: группа со всем набором полос, `dispatch_generation + 1`, срок видимости доставки, переход, сообщение
`work_wake` с ключом `wake:<work>:<поколение>`. Устаревший вход — `superseded(input_invalidated)`.

**Подача** (`WorkFeeder::tick`) пополняет полосу только при остатке не выше `low_watermark` и не более `refill_max`
выдач за тик. Справедливость — по кругу между когортами (платформа или ручной запуск), затем между стадиями-соседями;
внутри стадии работа старше `age_seconds` (900) идёт первой по возрасту, остальная — по приоритету, затем по
`created_at`; ручная — FIFO. При двух и более когортах новая выдача когорте требует `active < ceil(W/2)`.
Существующие выдачи не отзываются.

**Захват** (`WorkStoreRepository::claim`). Исходы: завершена → `WorkTerminal`; та же доставка уже выполняется →
`DuplicateDelivery`; чужое поколение → `StaleDelivery`; истёк срок видимости → `ClaimExpired`; пауза → `Paused`;
обработчик удержан → `HandlerHeld`; неточный набор членов группы → `InvariantViolation` и инцидент
`admission_membership_mismatch` без ремонта. Если `COUNT` выполняющихся в любой полосе не меньше C — `CapacityWait`:
группа сохраняется, поколение растёт, повторное пробуждение через 5–10 с, бюджет попытки не тратится. Успех:
новое поколение, случайный токен, аренда стадии, неизменяемая попытка (версия обработчика, SHA-256 токена), группа и
члены `running`, переход.

## Аренда, checkpoint и завершение

`ExecutionContext` — по одному на захваченную попытку; обработчик вызывает `tick()` между частями работы
(heartbeat не чаще `process.execution.heartbeat_seconds`, 15 с), `canStart(needed)` перед внешним запросом
(нужны полный таймаут и резерв завершения) и `checkpoint()` для устойчивого прогресса. Типизированные выходы
не являются ошибками кода: `LeaseLost` (аренда потеряна или отозвана, в том числе при `CancelWork`),
`SliceExhausted` (исчерпан срез стадии), `DependencyUnavailable` (временная недоступность БД, хранилища,
конвертера, провайдера). Любое другое исключение расходует бюджет сбоев обработчика
(`max_handler_faults_per_work_version` = 3; третий сбой даёт `blocked(handler_fault_limit)`).

Heartbeat — CAS по id, поколению, токену и `lease_until > now`: истёкшая или отозванная аренда не оживает.
Checkpoint сначала берёт субъекты и работу, проверяет живую аренду и ожидаемый `checkpoint_seq` и только потом
пишет доменный прогресс; любой отказ откатывает всю транзакцию.

`WorkFinalizer` принимает ровно один из пяти `StageOutcome`: `StageSucceeded`, `StagePartial`, `StageDeferred`,
`StageBlocked`, `StageFailedItem`. Результат, преемники работы, переходы журнала и сообщения проекции
фиксируются в одной транзакции под полным префиксом. Поздний результат отозванного владельца, отменённой работы или
устаревшей головы не записывается.

Повтор `StagePartial` с прежней позицией без нового сохранённого прогресса переводит работу в
`deferred(slice_exhausted)`. Изменение одной аренды или инструкции восстановления провайдера прогрессом
стадии не считается. Правила счётчика отсрочек и ручного повтора приведены в
[разборе сбоев](runbooks/process-quarantine.md).

Для стадии `prepare` запись и чтение контрольной точки ограничены 2 МиБ на сообщение и 10 000 элементов
на список. При превышении лимита сохраняется последняя пригодная точка. Превышение лимита при подготовке
попадает в `blocked(converter_policy_incompatible)`.

Обработчики подключаются в `StageRegistry` (`register`, `bindHandler`, `bindFinalization`) из рантаймов
`AcquisitionRuntime`, `DocumentRuntime` и `AnalysisRuntime`. Обработчик не пишет журнал и не держит транзакцию БД
вокруг внешнего ввода-вывода; репозиторий результата (`StageResultRepository`) выполняет только SQL своих таблиц.

## Доставка

`ExecuteWorkJob` — единственная очередь доставки. Конверт: `work_id`, `dispatch_generation`, `message_id`,
`queue_schema_version`. Попытка одна (`#[Tries(1)]`, `#[MaxExceptions(1)]`), без повторов, задержек, цепочек и
middleware; `$timeout` назначает relay из `StageQueueMap` до отправки. Кратковременный сбой БД подтверждается
(`DatabaseFailureClassifier`): восстановление возьмёт на себя `RecoveryReconciler`. Сбой самого задания пишет
только очищенную телеметрию.

`WorkRunner`: конверт → захват → обработчик → единственный `WorkFinalizer`. Обработчик запускается только при
`Claimed`. Неподдерживаемая версия конверта не исполняется (инцидент `queue_schema_unsupported`).

**Демоны** (`php artisan process:daemon relay|reconcile|feed|project`, общий `DaemonLoop`):

| Демон | Что делает |
|:--|:--|
| `relay` | берёт из outbox только `work_wake` (пачка ≤ 100, claim 30 с), публикует в Redis и помечает опубликованным тем же токеном; сообщение, которое нельзя исполнить, уходит в карантин (`quarantined_*`, инцидент `outbox_quarantine`) на час |
| `feed` | тик каждые 2 с ±20 % по родительским полосам и по сообщениям `feeder_wake`; пробуждения одного 5-секундного окна объединяются |
| `reconcile` | тик 5 с ±20 %; регистрирует категории восстановления, хранилища документов, сети и Proxyma |
| `project` | берёт только `projection`, применяет событие всем редьюсерам и подтверждает после квитанций получателей |

Демон держит свой UUID, по TERM и INT выходит штатно, перезапускается после 3600 с или 256 МБ, ошибка тика не
останавливает цикл (повтор с паузой 1–30 с), heartbeat каждые 10 с. Экземпляр жив, пока heartbeat свежее 30 с.
`DaemonReadiness`: `Healthy` — есть живой экземпляр без текущей ошибки, `Degraded` — живые только с ошибкой, `Down` —
нет свежего heartbeat; проверка `process_daemons` входит в `app:readiness` (восьмая проверка после БД, кэша,
хранилища, состояния релиза, ассетов, Horizon и планировщика). В Compose это сервисы `process-relay`,
`process-reconciler`, `process-feeder`, `process-projector` ([Docker](docker/index.md)). Планировщик не доставляет
пробуждения: он только создаёт плановые обходы и обслуживание.

`OutboxDelivery` управляет захватом, освобождением и карантином сообщений для трёх потребителей.
При остановке между операциями демон снимает свои оставшиеся захваты по токену. Подтверждённые
сообщения остаются опубликованными. Отсрочка на время пересчёта и повторное пробуждение работы
сохраняют карантин до успешной обработки. Несовпадение `message_id` в конверте и записи outbox,
как и неизвестная полоса `feeder_wake`, требуют проверки соответствующего сообщения.

Конверт содержит только служебные ключи и идентификаторы. Если текстовое представление JSONB
превышает 64 КиБ, БД возвращает метаданные без тела. Демон помещает сообщение в карантин с кодом
`quarantined_payload_too_large` или `quarantined_projection_payload_too_large` и продолжает пачку.
Исходное тело доступно в БД. Для ошибок применения проекции действует отдельный счётчик
`apply_failures`. Пятый отказ, карантин и инцидент фиксируются одной транзакцией.

Демоны проверяют уровень транзакции между независимыми операциями. Если операция оставила открытую
транзакцию, демон откатывает её до исходного уровня и прерывает текущую пачку. Ошибка одной категории
при чистом соединении позволяет выполнить следующие категории. Потеря соединения прерывает пачку.

### Диагностика очередей

`php artisan process:diagnostics --json` строит предупреждения и подробности очередей по одному
чтению каждой секции. Если отдельная проверка не удалась, в `findings` появится причина,
а соответствующая секция `stage_queues` или `desktop_queue` примет значение `null`.

В `unconsumed_queues` перечислены пары `connection:queue` без активного воркера. Проверка охватывает
и настроенные очереди подтипов. Для отложенной работы возраст в `oldest_eligible_age_seconds` отсчитывается с
`due_at`. Наличие хотя бы одного здорового живого экземпляра достаточно для готовности роли демона.

## Восстановление

Единственный владелец — `RecoveryReconciler` (пять категорий каждые 5 с, пакет ≤ 50 работ), плюс отдельный
`InvariantScan` не чаще раза в 60 с. Каждая работа обрабатывается в своей транзакции под полным префиксом и
повторяет все проверки; изменившийся снимок — откат и новое чтение (до трёх раз). Redis при восстановлении не
участвует: `published_at` старых сообщений не является источником истины.

| Категория | Что делает |
|:--|:--|
| `expired_running` | аренда истекла ≥ 2 с назад: попытка `interrupted`, поколение +1, группа освобождена, работа → `ready` (checkpoint сохранён), `blocked(paused\|handler_hold)` или `superseded` при смене входа; продлённый heartbeat и принятое завершение побеждают |
| `admitted` | доставка истекла: новое `dispatch_generation` и обычный `wake:<work>:<n>` без попытки; пауза или удержанный обработчик → `blocked`; устаревший вход → `superseded` |
| `blocked_release` | `blocked(paused\|handler_hold)` → `ready`, если все области включены и обработчик здоров; `handler_fault_limit` и `provider_result_unknown` не освобождаются |
| `blocked_provider` | работы с `provider_recovery_due_at <= now` (по возрастанию срока, ≤ 50): сверка платных фактов через `ProviderRecoveryResolver` |
| `handler_fault_sweep` | три и более разных входа с одной сигнатурой сбоя за 5 минут → версия обработчика `held` и инцидент `handler_hold` |
| `invariant` | `InvariantScan`: точный набор полос, члены групп и поколения, связи попытка–работа–токен, `COUNT` по W/C; нарушение ставит системную паузу допуска и инцидент `invariant_*`, не чиня данные |

**Платные вызовы.** Если неизвестно, прошёл ли платный вызов, работа становится `blocked(provider_result_unknown)` со
сроком сверки через 30 с, а резерв и закреплённый план восстановления сохраняются. `ProviderRecoveryResolver`:
`inspect` (чтение без блокировок), `settleLocked` (идемпотентное закрытие резерва), `revokeUnclaimedLocked`
(отзыв неотправленного при отмене). Проверенный исход возобновляет работу из квитанции; нет исхода или
недоступно хранилище — сохраняется неизвестность и сдвигается только срок сверки. Подробности
учёта — [провайдеры LLM](llm-providers.md).

**Управление** (`Actions/Procurement/Process`, команда `process:control`):

- `CancelWork` — жёсткая отмена нетерминальной работы: поколение +1, попытка `cancelled`, группа освобождена;
- `CancelRun` — отмена намерения запуска; общая работа других запусков не отменяется;
- `RetryWork` (`RetryHandlerFaultedWork`, `RetryFailedItem`) — ручной выход из карантина (`handler_fault_limit`, `deferral_limit`, `failed_item` и др.):
  прежняя работа → `superseded(manual_retry)`, создаётся новое ручное намерение и преемник со свежим бюджетом; повтор той же команды с тем же UUID возвращает прежнего преемника;
- `ControlRepository::setMode` — пауза и возобновление одной области; возобновление не снимает удержание обработчика.

## Состояния работы

| Из | В | Владелец перехода |
|:--|:--|:--|
| — | `ready` | `WorkStoreRepository::storeWork` или преемник при завершении |
| `ready`, `deferred` (срок наступил) | `admitted` | `WorkFeeder` → `AdmissionRepository::admit` |
| `admitted` | `running` | `claim` из `WorkRunner` |
| `admitted` | `admitted` (поколение +1) | `CapacityWait`; категория `admitted` при истёкшей доставке |
| `admitted` | `blocked` | `admitted` при паузе или удержанном обработчике |
| `running` | `succeeded`, `ready` (частично), `deferred`, `blocked`, `failed_item` | `WorkFinalizer` |
| `running` | `ready`, `blocked`, `superseded` | `expired_running` |
| `blocked(paused\|handler_hold)` | `ready` | `blocked_release` |
| `blocked(provider_result_unknown)` | `ready` или остаётся | `blocked_provider` |
| `blocked` (карантин) / `failed_item` | `superseded` + новая работа | `RetryWork` (`RetryHandlerFaultedWork`, `RetryFailedItem`) |
| любое нетерминальное | `cancelled` | `CancelWork` |
| любое нетерминальное | `superseded` | смена входа или головы под тем же префиксом |

Терминальные состояния (`succeeded`, `failed_item`, `cancelled`, `superseded`) не переписываются. Каждый переход —
транзакция с записью в `prc_process_transitions` и сообщением проекции `project:<event_id>`.

## Хранилище документов

Документ хранится неизменяемыми слоями: `prc_document_blobs` (содержимое по SHA-256 в своём домене хранения),
`prc_document_versions` (наблюдаемые ревизии; A→B→A — три ревизии на двух блобах) и
`prc_document_representations` (производные по ключу «версия, рецепт подготовки, вид, диапазон»). Запись идёт через
`DocumentVersionRepository`, `DocumentRepresentationRepository` и `StoredDocumentWriter`; обновлять байты или диск
на месте нельзя. Публикация ревизии использует CAS по `head_generation` и `current_version_id` документа.

`StorageCapacityRepository` резервирует жёсткий лимит байт до ввода-вывода (резервы `reserved`, `writing`,
`staged`, `cleaning` остаются учтёнными). Дубликат загрузки оставляет свой временный ключ учтённым до проверенной
очистки и не удаляет ключ победителя. Сборка мусора блокирует тот же орган хранения, что и получение ссылки,
помечает неиспользуемый блоб монотонным поколением удаления, удаляет вне транзакции БД, проверяет отсутствие и
завершает учёт; помеченный блоб не принимает новых ссылок, а сбой очистки сохраняет и метку, и ёмкость.
Подробности по форматам, подготовке и качеству — [документы и сметы](document-pipeline.md); слои разбора —
[хранение результатов](parsing/storage-layers.md).

## Сеть и платформы

Исходящие вызовы, профили маршрутов, здоровье и TLS описаны в [сетевом слое](network-layer.md); платформенные
расширения — в [расширении платформ](platform-extension.md). Метрики охвата площадок и процессов читают
`process:status --platform=<код>` и карточка Pulse «Площадки: покрытие и процессы»: чтение не запускает работу,
rebuild или внешние запросы; нет данных или есть разрыв покрытия — значение `unknown`, а не ноль.

## Тесты

Стенд и команды — [тестирование](process/testing.md) и [ранбук стенда](runbooks/process-test-rig.md);
приёмка ядра и документов — [приёмка](process-core-acceptance.md), [приёмка документов](runbooks/document-acceptance.md).
Параллельные сценарии (два демона, потеря Redis, гонки завершения и отмены) выполняет `make core-test-concurrency`
на настоящих процессах PostgreSQL и изолированном Redis.
