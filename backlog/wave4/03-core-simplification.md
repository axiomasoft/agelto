# 03. Делегирование, диагностика, Ops и Cleanup

Самостоятельная спецификация на `735b03d5d`. Строки включительно от корня. Проверены CodeGraph, прямые и строковые ссылки рабочего backend, Git и dev `agelto` через read-only MCP 19.12.2026 UTC. Отсутствие внутреннего вызова требует проверки сторонних клиентов до изменения публичного метода. Файлы тестов и интерфейс панели не исследовались.

| Очередь | Цель | Ожидаемые чистые LOC | Сложность и риск |
|---|---|---:|---|
| D1 | Прямые вызовы проверок из отчёта | 108–120 | До дня, низкий |
| D2 | Один писатель смет | 14–18 | До дня, проверять атомарность |
| D3 | Один вход записи журнала | 35–45 | День, сохранить отказоустойчивость |
| D4 | Один снимок реестра Cleanup на проход | −10…0 | День, критичны границы удаления |
| D5 | Офлайн-аналитик Ops | 324 только после закрытия контракта | 1–2 дня, риск внешнего API |
| D6 | Одна проверка продолжения | 22–29 | До дня, точная совместимость checkpoint |

Итого **169–212 LOC** без D5. D4 допускает до 10 новых строк. Каждый пункт поставлять отдельно. Длинные классы исполнителей сами по себе не основание для дробления. Например, среди последних 100 коммитов с изменениями в проверенных областях `AgentHubAsyncGeneration.php` менялся 14 раз, `AnalysisGeneration.php` 12 раз. Выгоднее сначала сузить общий вход журналирования, не перемещая управление платной попыткой между классами.

## D1. Сохранить отчёт, снять методы-посредники

`app/Services/Procurement/Process/Diagnostics/ProcessDiagnosticsInspector.php:19–26,42–92` собирает 19 проверок, изолирует исключения каждой и присоединяет две выборки очередей. На 134–258 расположены **21** метод, каждый передаёт управление одной зависимости. История фасада включает `a6857c2d3`. CodeGraph выводит на `app/Console/Commands/Process/ProcessDiagnosticsCommand.php:28–45,56–69`. Рабочий вызов команды использует `report`. Публичный `failureRateSpike` на 67–69 всё ещё обращается к одноимённому методу фасада.

| Метод фасада | Прямой получатель, путь от `app/Services/Procurement/Process/Diagnostics/` | Изменение |
|---|---|---|
| `stuckAnalyses` и девять следующих, 134–192 | `PipelineDiagnosticsInspector.php:28–46,63–67,88–133,149–154,190–239` | В `report` сохранить две лямбды с разными step/configKey/findingKey, остальные ссылки брать у `$this->pipeline`. Оставить метод `failureRateSpike` 182–186 для команды |
| `openIncidents`…`daemonHealth` 194–228 | `ProcessLedgerInspector.php:29–51,73–85,112–141` | В массиве проверок привязать методы прямо к `$this->ledger`. Сохранить default порога `staleControlOutbox` и фильтр активной версии hold |
| `redisMemory` 236–240 | `RedisMemoryInspector.php:12–19` | Сохранить ключ `redis_memory`, передать `redisMemoryUsage(...)` |
| `stageQueueCoverage`, `inspectStageQueues`, `desktopQueueFindings`, `inspectDesktopQueue` 230–234,242–258 | `StageQueueInspector.php:50–59,88–90` и `DesktopQueueInspector.php:47–67,129–131` | Удалить после проверки клиентов. Отчёт уже использует `snapshot` и `findings($desktop)`. В `app/Services/Ops/Checks/Measurements.php:90` используется сам StageQueueInspector |

Сохранить `inspectAll`, `caCertificates` и `checkFailure` 28–34,94–132. Не подменять типизированные ссылки строковым диспетчером. Проверить порядок ключей, объединение повторяющихся findings, одно чтение каждой очереди, null при исключении, маскирование и ограничение сообщения в 160 символов. Сопоставить JSON команды и получателей оповещений при двух одновременных ошибках на фиктивных отправителях. Откат — вернуть функции и прежние ссылки, не менять сигнатуру CLI.

## D2. Убрать EstimateWriter из двух путей записи

После `b77a3a23c` на HEAD `app/Services/Procurement/Extraction/Publication/EstimateWriter.php:1–18` состоит из конструктора с default-репозиторием и вызова `writeEstimate($estimate)`. Рабочая реализация в `app/Repositories/Procurement/Estimate/Publication/EstimateMaterializationRepository.php:17–25,44–65,97–119,167–211` вставляет заголовок, разделы, виды работ, позиции, ресурсы и итоги.

1. В `app/Repositories/Procurement/Ai/PublicationRepository.php:29–30,49–68,78–94` и `app/Services/Procurement/Extraction/AnalysisReuseService.php:56–60,163–170,211–232` тип параметра `$writer` изменить на этот репозиторий. Имя аргумента и обе точки вызова оставить. Исправить явную привязку `writer:` в `app/Providers/AppServiceProvider.php:133–140` и удалить обёртку. Проверить внешние container bindings.
2. Сравнить первую публикацию и reuse с одинаковым набором строк и локальных связей, порядок вставок и digest. Пропущенная последняя позиция обязана остановить всю партию до вставок, нарушение связи в середине — откатить все вставки. При конкурирующей смене generation или digest отклонить материализацию. Сохранить `app/Services/Procurement/Extraction/Publication/EstimatePublisher.php:138–147` и границы транзакции. Не вводить кеш между preview и записью. Откатить оба конструктора, binding и файл вместе.

**Осознанно оставить** `app/Services/Procurement/Extraction/Orchestration/ExtractionHandler.php:14–26` и `app/Services/Procurement/Extraction/Publication/PublicationHandler.php:14–26`. В `app/Services/Procurement/Extraction/Orchestration/AnalysisRuntime.php:31–38` это разные привязки `StageHandler`. `app/Services/Procurement/Extraction/Orchestration/AnalysisStageRouter.php:26–51` принимает объединение трёх входов и выбирает обработчик по самому input. Простая подстановка общего router в оба слота теряет проверку перепутанной стадии.

## D3. AnalysisAttemptJournal и события процесса

`1c2ea2163` уже унифицировал fingerprint. Осталась двойная сигнатура и два представления одной записи на диске. Журнал нельзя безопасно заменить выборкой переходов. Проверка 03:46 UTC отражает последние события на тот момент, не все вложенные поля всех событий.

```sql
SELECT count(*) n,
       count(*) FILTER (WHERE details ? 'physical_call_id') physical,
       count(*) FILTER (WHERE details ? 'remote_job_id') remote,
       count(*) FILTER (WHERE details ? 'attempt_number') numbered,
       count(*) FILTER (WHERE details ? 'next_action') actions
FROM (SELECT t.details FROM prc_process_transitions t
      JOIN prc_process_work w ON w.id=t.work_id
      WHERE w.stage IN ('screening','extraction','publication')
      ORDER BY t.occurred_at DESC,t.event_id DESC LIMIT 1000) s
```

```sql
SELECT jsonb_object_keys(payload) AS field, count(*)
FROM prc_analysis_run_states WHERE namespace='analysis_runtime_diagnostics' GROUP BY 1
```

Первый запрос дал 1000/0/0/0/45. Во втором в 03:45 было 2 378 записей с `status`, `updated_at`, `last_outcome`, `diagnostics_rel_path` и 2 206 с `last_error_code`. Эта таблица хранит последнее состояние. `prc_process_attempts` содержит итог попытки, `prc_analysis_llm_requests` связывает её с вызовами, `llm_provider_calls` хранит факт вызова. Даже объединение по attempt_id не доказывает восстановление последовательности локальных событий, повторов и смены модели.

**Действующий контракт** в `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php`.

* 15–64 и 241–247 хранят в памяти признак уже записанного отказа для run/attempt. Он разделяется экземплярами. `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:137,289,1674,1723,1752` и `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:376–387,802,2148` начинают и записывают попытки. `app/Services/Procurement/Screening/ScreeningHandler.php:217–219,299` и `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:515–517,548–562` проверяют признак, прежде чем дописать отказ.
* 71–131 повторяют всю сигнатуру `record` 133–154 и передают 20 аргументов по именам. После 155–176 под `flock` читается весь прежний `journal.jsonl`. На 178–237 и 286–391 номер определяется по physical call, иначе по attempt. Метаданные наследуются, сравнивается последний fingerprint. Соседние A,A склеиваются, A,B,A сохраняются. При N последовательных дописываниях по одной корректной строке читается N(N−1)/2 прежних строк. Это оценка алгоритма, время удержания lock не измерялось.
* 233–252,393–455 добавляют JSONL и `summary.log`, освобождают lock и сохраняют путь. 255–279 ссылаются на оба файла в подсказках. 456–471 очищают текст. `app/Services/Procurement/Process/Diagnostics/AnalysisDiagnosticsSandbox.php:337–365,382–407,422–426` хранит путь и откладывает очистку. `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:314–317,344–354,397,977–985` связывает диагностический путь с цепочкой вызовов.

**Решение.** В рабочих вызовах найден `recordSafely`. Если внешний строгий `record` не поддерживается, оставить одну типизированную сигнатуру `recordSafely`, перенести внутрь её try тело 155–252 с прежним вложенным finally. Сохранить предупреждение без сырого сообщения, возврат null при ошибке, освобождение lock перед БД. Не передавать массив переменной формы. Если строгий API нужен, сохранить пару и вычесть 35–45 LOC из оценки. Не считать summary резервом экономии, пока операторские подсказки указывают этот файл. Не добавлять индекс или вторую таблицу без замера.

**Доказательство.** Два процесса пишут в один run, один physical call встречается в двух попытках, в одной попытке два вызова, первая запись без call, битый хвост, повтор A,B,A, сбой между файлами, недоступная БД и unwritable directory. Сравнить фактические номера, обе строки, статус, очистку текста, возврат пути, флаг отказа, поведение при частичной записи и отсутствие влияния на исход работы. Не обещать атомарности двух файлов. Любое отличие — вернуть обе сигнатуры, старые журналы не трогать.

## D4. Убрать повторное построение реестра без изменения политики

**Сначала отделить уже существующие ошибки очистки.** За фиксированное окно ниже — 114 успешных и 7 неуспешных проходов. В семи проходах суммарно 126 ошибок и 21 удаление. В `storage/logs/laravel.log` за те же минуты найдены 126 записей `cleanup.handler_failed` для `documents.blobs` с исключением `ToolCleanupUnconfirmed` и кадром `Services/Procurement/Prepare/Tools/BoundedToolProcess.php:204`. В 03:59 UTC — 21 ошибка при 26 подходящих объектах, в 04:00 — успешный проход по двум. Неизвестно, сколько уникальных объектов затронуто и что произошло с ними позже.

```sql
SELECT status, count(*) AS runs, sum(failed) AS failures, sum(deleted) AS deleted
FROM cleanup_handler_runs WHERE handler='documents.blobs'
  AND started_at >= '2026-12-19 02:00:07+00' AND started_at < '2026-12-19 04:00:07+00'
GROUP BY 1
```

Проверяемый путь — `app/Services/Cleanup/Handlers/DocumentBlobs.php:79–107` (retry на 300 с и счётчик failed), `app/Services/Procurement/Document/Retention/DocumentBlobEviction.php:85–106` (проверка архива до claim), `app/Services/Procurement/Document/Retention/ArchiveMemberVerification.php:44–86` (извлечение и сверка). В `app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php:170–204` один тип исключения объединяет ещё живой процесс, отсутствие или непригодность подтверждения остановки и активный маркер. Конкретную причину нельзя вывести из общей строки. До D4 воспроизвести на изолированном архиве и различить эти условия. Проверить, что при неопределённости не выдано разрешение удаления и сохранены свидетельства. Нельзя обходить подтверждение, сбрасывать резерв или считать последующий зелёный проход подтверждением удаления. Это отдельное наблюдение по базовой версии, без экономии LOC.

`31ab25e3f` ввёл 13 обработчиков. `72eb15ccd` выделил блокировку outbox. В `config/cleanup.php:7–16,19–37` у обработчика есть class, label, hint и пять значений политики. `app/Services/Cleanup/CleanupRegistry.php:13–29,32–40` каждый раз проверяет весь массив. В `defaults` он повторно помещает также class, label и hint. `app/Services/Cleanup/CleanupPipeline.php:33–60,73–120` получает ключи через `all`, затем `app/Repositories/Cleanup/CleanupPolicyRepository.php:32–48` вызывает `all` на каждый достигнутый `get`, а `resolve` снова вызывает `all` для запуска. При 13 проверках и 12 запусках — 26 проходов по 13 определениям. Это 338 проверок описания в PHP, без утверждения про количество SQL.

```sql
SELECT count(*) AS overrides FROM prc_settings WHERE "group"='cleanup'
```

```sql
SELECT DISTINCT ON (handler) handler, status, policy
FROM cleanup_handler_runs ORDER BY handler, started_at DESC
```

В dev 0 overrides и 12 разных обработчиков в истории. Последние `documents.blobs` — ttl/0, `documents.non_estimates` — immediate/0, `documents.representations` — ttl/168. У blobs в `config/cleanup.php:27` исходно 24 ч. `CleanupPolicyRepository::get` пересчитывает срок по `config/documents.php:44–51,61` до наложения overrides. При policy, отличной от `after_analysis`, он ставит 0. `app/Services/Cleanup/CleanupPolicy.php:20–35,39–58` принимает enabled=false и mode=disabled независимо, для immediate игнорирует сохранённый ttl. `app/Services/Cleanup/Handlers/DocumentBlobs.php:31–60` отдельно проверяет включение удаления и считает защитный интервал сирот. Сведение всех нулей к одному режиму теряет смысл сохранённых настроек.

**После.** В `run` один раз получить валидированные определения, передать их в `dispatch` с исходным порядком ключей. Из `get` вынести чистое построение по ключу, уже выбранным defaults и overrides, из `resolve` — проверку класса и создание по выбранному определению. Текущие методы по ключу оставить для внешних вызовов. Использовать узкую форму defaults из пяти полей после проверки клиентов. Не кешировать в singleton, не создавать обработчики заранее. Сохранить чтение overrides отдельно для каждой группы, позднее чтение сроков и валидацию locked при сохранении на 51–56. Не вводить ещё один реестр. Если цена передачи определений превышает выигрыш, оставить реализацию.

Сравнить список ключей, режимы, effective TTL, due, skipped, eligible, history и сигналы для default/override, disabled, busy, budget exhausted и catch-up. Раздельные блокировки, минимальный TTL, защита восстановленных оригиналов и повторная проверка кандидата обязательны. Сначала `php artisan cleanup:run --dry-run` в изоляции. Для применения использовать только фикстуры. При отличии кандидатов вернуть старое разрешение по ключу до любого удаления. Откат кода не возвращает удалённый объект.

## D5. Аналитик Ops не входит в цикл оповещений

`9aef2f41d` добавил три PHP-файла и протокол. Поиск имён и CodeGraph не выявили рабочего вызова из проверенного backend. `git ls-files -s .agents/ops/ app/Services/Ops/Analysis` показывает один Git blob `5ca1b0eab7199f5ba67b3b6d1196267a64087775` для `.agents/ops/pipeline-incident-analyst.md:1–32` и `app/Services/Ops/Analysis/pipeline-incident-analyst.md:1–32`. Копии могут быть нужны разным образам.

* `app/Services/Ops/Analysis/PipelineIncidentContext.php:1–184` — `prepare` 28–59 выбирает событие по версии инцидента и наблюдения того же времени, `synthesize` 61–122 проверяет допустимость аномалии. `app/Services/Ops/Analysis/AnalysisInput.php:1–58` формирует временные ID, TTL пять минут, ограничение 32 768 байт. `app/Services/Ops/Analysis/OpsReportValidator.php:1–82` сверяет `app/Services/Ops/Analysis/report.v1.schema.json:1–32`, состояние, время и ссылки evidence.
* `app/Services/Ops/Supervisor.php:27–61,101–111` выдаёт Unknown при отсутствии наблюдения и вызывает heartbeat после commit. `app/Services/Ops/DeadManSwitch.php:15–34` не отправляет ping при пустом или ненаблюдаемом результате. `app/Services/Ops/Delivery/DeliverOpsNotifications.php:31–54` имеет отдельный сигнал. `config/ops.php:6–15` и `app/Services/Ops/Data/LeaseBudget.php:18–49` защищают бюджет. Для delivery 105 + 10 + 5 = 120 секунд. Эти функции оставить, как требует изменение `34df08351`.

Проверить, вызывают ли внешний CLI, операторский сценарий или сборка образа PHP-аналитика. При действующем протоколе оставить проверку отчёта, включая отклонение устаревшей версии и поддельных ссылок. Согласовать один исходный playbook и при необходимости доставлять копию при сборке, проверять совпадение. Если исполнение через PHP снято владельцем, удалить три файла **вместе**, сохранив схему и протокол внешнего обмена. Проверить запись `scripts/sql-boundary-baseline.json:80` и убрать только устаревшее исключение. Нельзя подключать автоматическую доставку непроверенного отчёта.

На фиктивных получателях проверить Unknown, пустой отчёт, открытие и закрытие инцидента, пропущенный слот, 299/300 с для sender, отсутствие дублирования доставки. Откат — вернуть единый набор PHP и проверку схемы до возобновления старых потребителей.

## D6. Общая проверка gemini_continuation

Сравнение `app/Services/Procurement/Screening/ScreeningStageCodec.php:150–183` и `app/Services/Procurement/Extraction/Orchestration/ExtractionStageCodec.php:201–234` дало единственное различие — имя стадии в исключении. Вызовы находятся на 117–119 и 179. Поиск `git log -G 'decodeGeminiContinuation'` по этим файлам показывает изменения в `1b84d8900`, `c8bf28764` и `16e241e55`. Эти методы нужны для checkpoint после снятия outcome. Повторно их в оценке outcome не считать.

Оставить одну чистую функцию восстановления в общем коде анализа с аргументами raw и stage для прежнего текста ошибки. Не добавлять знание провайдера в общий Process Core, не менять DTO и версии. Если нет подходящего владельца, достаточно одного статического метода на общем типе продолжения либо одного специализированного декодера без фабрики и DI. На парных входах сравнить полный массив и исключение, включая пустой interaction_id, строку вместо целого used_tokens, false для document_bearing, отсутствие и явный null у catalog_account_id, used_tokens и predecessor_id. Последний восстанавливается как null даже при отсутствии. Не усиливать проверку неизвестных полей попутно. При различии вернуть локальные функции.

Будущая проверка для каждого изменения в отдельном тестовом дереве — `make core-quality`. Для выдачи, восстановления и очистки дополнительно `make core-test-file TEST_FILE=tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php`. Сохранить живые слоты прокси, буфер 4+2, отсутствие ложных hold и возврат временных байтов только после подтверждения удаления.

## Вопросы Opus 5.5 High

1. Есть ли публичные клиенты 20 методов D1, строгого `record` или отдельного типа EstimateWriter? Как сохранить только нужный API?
2. Какой потребитель различает JSONL и summary, и воспроизводится ли фактическая нумерация по источникам БД при failover? Без доказательства оставить файловый путь.
3. Как отделить причины 126 исключений до изменения Cleanup? Окупает ли один проход по CleanupRegistry дополнительную передачу определения при 13 обработчиках?
4. Кто владеет внешним `ops.report.v1` и входит ли PHP-валидация в действующую процедуру разбора инцидента?
5. Где разместить восстановление gemini_continuation, чтобы обе стадии сохранили собственные ошибки и старые checkpoint?
