# 01. Настройки, которые расходятся с поведением конвейера

База `735b03d5d`, 19.12.2026. Спецификация для отдельного ревью. Все пути от корня, строки включительно. Данные из dev `agelto` через read-only MCP. Значения из Git и корневого `.env` сами по себе не доказывают, что их видит долгоживущий процесс. Здесь и далее оценки означают чистое сокращение физических строк рабочего кода после замены.

| Решение | Эффект и трудоёмкость | Экономия |
|---|---|---:|
| C1. Нормализация DirectBatch | Одна реализация лимитов при допуске, постановке и разборе. 1–2 дня, средний риск | 28–42 |
| C2. Предел первичных загрузок | Исключить расхождение SQL и PHP без изменения выдачи. До дня, высокий ущерб при ошибке | от роста на 3 до экономии 3 |
| C3. Снять дубли настроек после проверки клиентов | 11 порогов, 3 поля смет, 1 переменная eval. 1–3 дня плюс проверка внешнего контракта | 40–55 условно |
| C4. Явно оставить действующие переключатели | Сохранить принятие решений, границы отказа и отката | 0 |

Итого C1+C2 дают **25–45 LOC**, C3 отдельно. Приоритет C1 → C2 → C3. Каждую поставку можно отменить независимо.

## C1. Три чтения одной политики пакетных запросов

`3be64c9ae` ввёл DirectBatch. В `config/llm.php:70–87` уже есть defaults и границы 15 числовых параметров, перечень целей и выключатель. Повторные проверки расходятся по форме.

* `app/Services/Procurement/Extraction/Batch/DirectBatchPolicy.php:24–32,47–65,105–113,154–203` снова задаёт список целей и размеры, фильтрует массив и допускает override. `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:691` вызывает `isEligible`, `DirectBatchCoordinator::enqueue` повторяет `assertEligible` перед созданием работы. Оба решения нужны.
* `app/Services/Procurement/Extraction/Batch/DirectBatchCoordinator.php:45–57,74–102,306–321` содержит семь defaults, `configInt` с нижним пределом и `deferSeconds = max(5, collect_window_seconds + poll_interval_seconds)`.
* `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:49–71,92–132,684,780–781,1319,1854–1869,1916–1924` содержит ещё один `configInt` с верхним пределом. Обе ветки settlement дважды проверяют минимум 1. `DEFAULT_ACTIONABLE_LIMIT=10` относится к обходу демона. Его оставить.

Воспроизводимый конфликт на бумаге. При `collect=15, poll=60, max_poll=5` конфиг пропускает все три числа. Работа откладывается на 75 с. `nextBackoffAt(0)` планирует опрос через 5 с, и при росте attempts задержка остаётся 5 с. Числа описывают разные таймеры, а заданный базовый интервал больше собственного потолка. Это допустимая конфигурация в коде, инцидент на стенде не установлен. В срезе три нуля.

```sql
SELECT (SELECT count(*) FROM prc_direct_batches) batches,
       (SELECT count(*) FROM prc_direct_batch_items) items,
       (SELECT count(*) FROM prc_llm_billing_confirmations) confirmations
```

**Проект изменения.** Сохранить все env-имена и значения в `config/llm.php`. Для штатного полного массива использовать строгий доступ к нормализованным целым, например `config()->integer('llm.direct_batch.max_items')`. Снять из двух исполнителей наборы defaults, оба `configInt` и повторный `max` у settlement. Для передаваемого явно неполного массива политики оставить совместимый путь только в `DirectBatchPolicy`. Перед этим перечислить все места создания с override, проверить смысл отсутствующего `enabled` и пустого списка. Ошибка типа никогда не включает отправку. Не заводить отдельные DTO и сервис на каждое ограничение.

1. В первом изменении сравнить старые и новые решения на полной конфигурации, включая `poll > max_poll`. До замены проверять эффективные значения при сборке конфигурации. При недостающем ключе в старом кеше остановить выпуск, пересобрать его из того же SHA в изоляции. Неполные конфиги самостоятельных потребителей требуют сохранения адаптации на их границе.
2. Отдельно решить, разрешать ли `poll > max_poll`. Предложение — явная ошибка проверки при включении новых партий после инвентаризации окружений. Существующий `reconcile` обязан доработать даже при запрете создания. Не вводить глобальный отказ загрузки приложения, не поднимать период молча.
3. Сравнить отказ по purpose, 1023/1024 байта и оба верхних предела 48 000 000 и 7 500 000, 1/1000 items, 1/100 settlement, границы lease, deadlines, сдвиг 0/10/11, отсрочку и wake. Фиксировать `processor_token`, revision, переходы финансового состояния и число отправок. Никаких запросов к платным провайдерам. Откат — вернуть чтение и defaults вместе при первом несовпадении решения или времени.

## C2. Где число 4 имеет самостоятельный смысл

В `config/process.php:50–61` стартовые `max_running` для download, analysis, analysis.extraction равны 4, 10, 10. Фактические значения и версии политики из БД — 7/v5, 50/v3 и 8/v9. `app/Services/Procurement/Process/Policy/ProcessLaneSettingsSynchronizer.php:39–46,53–90` рассчитывает целевые значения под транзакционной блокировкой с учётом резервов. Подстановка defaults при чтении действующих lanes исказит выдачу.

```sql
SELECT lane_key, max_running, max_outstanding, policy_version
FROM prc_process_lanes WHERE lane_key IN ('download','analysis','analysis.extraction')
```

```sql
SELECT name, payload, updated_at FROM prc_settings
WHERE "group"='pipeline_concurrency'
  AND name IN ('download_max_parallel','analysis_max_parallel_documents','feeder_batch_limit')
```

Второй запрос дал 7, 50, 25 соответственно, обновление 18 декабря. С `760e3e774` одновременно действуют два предела.

* `app/Services/Procurement/Document/AutomaticDownloadPolicy.php:21–39,41–55` ограничивает число источников выражением `max(0, min(min(4, download_max_parallel) + buffer, analysis_max_parallel_documents, feeder_batch_limit))` при доступной автоматике. Буфер 0…50 из `config/documents.php:38`. При 12 из локального файла получится 16 при указанных значениях и включённых разрешениях.
* `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:36–59,77–81,136–139,154–177,223` использует `4 + buffer` при наблюдении и в отчёте, а `least(4, min(payload::text::int))` ограничивает пачку первичных передач. `app/Services/Procurement/Document/Admission/AdmissionSnapshot.php:56–71,79–105` вычитает занятые источники и отдельно максимум текущих download и недавних выдач. `app/Repositories/Procurement/Document/DocumentWorkRepository.php:84–99,126–139,174–205` повторяет решение под блокировкой и учитывает ручную очередь.

**После.** Поместить именованную константу со значением 4 в `AutomaticDownloadPolicy`. Использовать её в трёх PHP-выражениях и параметром `least(?::int, …)` на соответствующей позиции bindings, только если добавлен SQL-фрагмент. Не заменять минимум по строкам БД ранее загруженными settings, не объединять два счётчика. Сохранить различие отчётного верхнего предела и фактического спроса. Проверить все комбинации `report/shadow/classified/initialLimit` на порядок параметров и неизменность SQL-результата.

**Критерий.** При 4+2 допустимы четыре передачи и две подготовки, пятая передача запрещена. После перехода одной передачи к подготовке пополнение возможно при свободном общем слоте. Сравнить 0/2/12/50, выключенную автоматику, пустые настройки, ручной последний слот, недавнюю выдачу, истечение снимка, одновременных feeder. При изменении grant, причины отказа или очередности вернуть четыре выражения вместе, настройки и паузы не менять.

## C3. Убрать ложные обещания настроек

`3f09a9431` добавил классы settings, `7be73b01a` усилил сохранение. В `75c01587b` уже убраны девять старых ключей `ai.extraction`. На HEAD в `config/ai.php:146–149` остались две точности. Повторно считать старые ключи экономией нельзя. Карта `docs/dev/runtime-settings.md:91–92,139–142,206–218` отстала от реализации, в частности по `feeder_batch_limit` и `api_window_pages`.

```sql
SELECT "group", name, payload, locked, updated_at::date AS changed
FROM prc_settings
WHERE "group"='alerting_diagnostics' OR
      ("group"='estimate_parsing' AND name IN ('api_window_pages',
       'api_window_overlap_pages','attached_dialogue_max_pages','max_estimates_per_document'))
ORDER BY 1,2
```

**Пороги.** У всех 16 записей первой группы дата 08.12.2026. Для 11 полей ниже значения совпали с defaults. Дата последнего изменения не даёт истории редактирования. Поиск по именам в backend, скриптах и `vendor/axiomasoft/*/src` показал отдельный путь чтения через config.

| Поля `app/Settings/AlertingAndDiagnosticsSettings.php:13–27,35–39,52–59,63–65` | Фактический источник | Потребитель в `app/Services/Procurement/Process/Diagnostics/PipelineDiagnosticsInspector.php` |
|---|---|---|
| `analysis_stuck_minutes`, `checkpoint_stuck_minutes`, `document_stuck_minutes` | `config/process.php:15–17`, 30/60/60 | 28–32,42–46,63–67. Динамические имена задаёт `app/Services/Procurement/Process/Diagnostics/ProcessDiagnosticsInspector.php:45–46` |
| `unknown_spike_threshold`, `unprocessable_spike_threshold`, `estimate_mismatch_threshold` | `config/process.php:18–21`, 20/5/5 за 24 часа | 88–93,108–113,128–133 |
| `backlog_threshold`, `failure_rate_window_hours`, `failure_rate_threshold_percent`, `no_completions_minutes` | `config/process.php:32–35`, 200/1/50/120 | 190–192,210–213,237–239 |
| `model_eol_warn_days` | `config/ai.php:20`, 30 | 149–154 |

Оставить эти config-источники. Проверить также `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:337–340`. Сохранить пять других полей settings. Например, `app/Notifications/PipelineAlert.php:39–47,82–88` выбирает разные источники для общего оповещения и частного ограничения частоты. `app/Services/Procurement/ControLlm/Settings/SafeLlmSettings.php:176–193` читает группу. Удаление целого класса затронет Telegram, квоты и проверку сертификатов.

**Окна.** `app/Settings/EstimateParsingSettings.php:38–44,100–103` разрешает 3…30 страниц. В БД 4/1/120/20 на 10 декабря. `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:251–266,283–291` берёт 3…8, при `MissingSettings` — 8, при ошибке БД выбрасывает `PolicyUnavailableException`, overlap всегда 1. `app/Services/Procurement/Process/Policy/ValidateSavingSettings.php:33–38,53–66` может отклонить пару 3/3 из-за неиспользуемого overlap. Для двух оставшихся полей порога вложений и максимума смет рабочий читатель не найден. Значение по умолчанию страниц в `database/settings/2026_12_08_100003_create_estimate_parsing_settings.php:22–25` равно 10.

* Убрать из поддерживаемого набора `api_window_overlap_pages`, `attached_dialogue_max_pages` и `max_estimates_per_document` с их правилами и отдельной проверкой overlap. Оставить нормализацию остальных значений. Задокументировать фактическое насыщение на 8. Сужать диапазон записи только после совместимого перехода старых значений 9…30 к 8, с сохранением исходных значений для отката. Старые миграции и запечатанные рецепты не менять.
* Независимо убрать `config/ai.php:176–177,182` и `.env.example:179` только после проверки внешнего офлайн-отчёта по `AI_EVAL_MAX_ORCHESTRATOR_ITERATIONS`. `dataset_version` читают `app/Console/Commands/Procurement/Analyzers/Estimate/EvalRunCommand.php:94–98` и `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:1547–1551`.

**Условие снятия.** Проверить по одному полю с изменёнными значениями, чтение группы целиком, сериализацию, экспорт, границы сохранения и совместимость всех клиентов settings. Внешние клиенты и панель в аудит не входили. Пока клиент требует поле, оставить это поле. Начать со снятия зависимости у клиентов, затем удалить декларации и правила. Сохранить прежние строки БД на период отката и проверить загрузку полного старого набора новым кодом и обратно. Никаких прямых исправлений таблицы. Сравнить findings, пороги и хеши новых рецептов при одинаковом входе. При несовпадении вернуть соответствующие декларации, правила и env-пример одним изменением.

## C4. Что не сворачивать

* `config/process.php:75–102` и `config/horizon.php:9,143,321–324` читают один `PROCESS_AI_SUBTYPE_QUEUES`. Это согласование производителя и очередей Horizon. Проверять оба состояния с одинаковым окружением, при включении сохранить порядок extraction перед screening и `balance=off`. Не смешивать кеши конфигураций разных релизов.
* `config/documents.php:18–43,72`, `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:114–130,184–206,249–257`. `classified` требует защиты диска и конечных буферов, `guard_disk` требует измеренного raster bound. `shadow` добавляет наблюдение. Разрешить отключение классификации при включённой защите диска. Схлопывание в один флаг лишит оператора этого отката.
* `config/ai.php:21,164–167`, `app/Services/Procurement/Analyzers/TechSpec/TechSpecAnalyzer.php:17–32` и `app/Services/Procurement/Contracts/DocumentAnalyzerRegistry.php:95–100`. Флаг не создаёт исполнителя. `app/Services/Procurement/Screening/ScreeningPolicy.php:26–40,71–97` возвращает Retain вместо Extract при отсутствии pipeline. Но `app/Services/Procurement/Screening/ScreeningSecondOpinionReconciler.php:35–36,69–85` использует промежуточный `decide`. Для двух уверенных несметных ответов TechSpec без признаков кандидата флаг может изменить ветку подтверждения. Снятие требует решения о втором мнении.
* `config/platforms.php:11–42`. Роли читаются динамически в `app/Services/Procurement/BrowseHub/AgeltoBrowseHubPlugin.php:50,91`, fallback в `app/Services/Procurement/Platform/PlatformChallengeResolver.php:101–114`, определения в `app/Services/Procurement/Platform/PlatformRegistry.php:22–34`, пресеты в `app/Services/Procurement/Proxyma/Budget/ProxymaBudgetGuard.php:244–250`. Один провайдер не доказывает лишний контракт. Не переносить пресеты поверх действующих бюджетов.
* `config/discovery.php:6–15`, `app/Services/Procurement/Discovery/Execution/Admission.php:13–50`, `app/Services/Procurement/Discovery/Execution/CallBudget.php:14–34` и `app/Services/Procurement/Discovery/Operator/Decision.php:100`. Включение ограничено local/testing, действуют права, паузы и квота. Для live при 1200+20+10 требуется гарантированное удержание результата строго дольше 1230 с. Нулевой default защищает от запуска без гарантии. Сохранить отдельную проверку длительности транспорта, не подставлять тестовые 86400.

При будущем исполнении — изолированный `make core-quality` и `make core-test-file TEST_FILE=tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php`. Проверять отмену по каждому пункту, ноль новых hold текущих версий и продвижение стадий. При изменении admission сохранять разгрузку через анализ, публикацию и очистку.

## Вопросы Opus 5.5 High

1. Какой клиент зависит от частичного конфига DirectBatch и допустим ли отказ только при приёме новых партий с `poll > max_poll`?
2. В какой ветке `snapshot` новый SQL-параметр способен сдвинуть bindings и как это поймать на фиксированном наборе работ?
3. Есть ли путь обхода по динамическим settings, где любое из 14 полей C3 меняет расчёт или требуется для обратной совместимости? Какие поля оставить по результату?
4. Должен ли флаг TechSpec влиять на согласование второго мнения до появления полноценного исполнителя?
