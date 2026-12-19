# 02. Что можно снять из совместимости Process Core и извлечения

Самостоятельное ревью среза `735b03d5d`. Строки от корня включительно. История локального Git и read-only PostgreSQL MCP, БД `agelto`, 19.12.2026 UTC. Снимки сделаны разными SELECT во время работы конвейера. Перед каждым удалением повторить проверки на целевой БД и предыдущем поддерживаемом релизе. Доступа к истории внешних импортов, production CD и архивам потребителей в рамках этого аудита не было.

| Блок | Решение | Чистые LOC и оценка работы |
|---|---|---|
| L1. Сериализация outcome | Первая поставка после проверки публичного API. В рабочей истории найдено только объявление | 760–840, 1–3 дня |
| L2. DirectBatch billing | Отдельный кандидат после подтверждения владельца импорта | 365 условно, до дня после проверки |
| L3. Старые checkpoint | Все пять вариантов extraction оставить. У screening v1 нулевой срез, выгода мала | 0 |
| L4. Вложения и ремонт | Удаление заблокировано данными и источниками повторной работы. Отдельная миграция поведения | 0 сейчас, 2 011 строк под исследованием, от недели |

## L1. Убрать закрытую ветку encodeOutcome / decodeOutcome

**История.** Репозиторий не shallow, `git rev-list --count 735b03d5d` дал 621. Каждый из двух поисков `-S` по предкам даёт только `a394eaca9 init`. В нём `ProcessPayloadCodec.php:131,143` — объявления. Проверка `-G` ловит и переносы без изменения количества строк. По всем локально доступным refs есть ещё `3ae39c463` вне предков HEAD. Его diff также добавляет только объявления. Проверка не доказывает отсутствия внешней десериализации по имени метода.

```bash
git log --oneline -S 'encodeOutcome(' 735b03d5d -- app scripts tools
git log --oneline -S 'decodeOutcome(' 735b03d5d -- app scripts tools
git log --all --oneline -G 'encodeOutcome|decodeOutcome' -- app scripts tools
git grep -nE 'encodeOutcome|decodeOutcome' a394eaca9 -- app scripts tools
git show 3ae39c463 -- app scripts tools | grep -E '^[+-].*(encodeOutcome|decodeOutcome)'
codegraph callers encodeOutcome -f ProcessPayloadCodec.php
codegraph callers decodeOutcome -f ProcessPayloadCodec.php
```

CodeGraph показывает проверочные входы. Перепроверены вызовы по именам, включая `encodeResult/decodeResult`, в backend, bootstrap, config, routes, scripts, исходниках tools и установленных `vendor/axiomasoft/*/src`. В приложении переходы только из самой пары через `codec($stage)` и декоратор `ValidatedAcquisitionCodec`. Настоящий путь `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:107–115,225,234–266,395–426,551` работает с объектом `StageOutcome`. При успехе он вызывает `storeResult($input, $outcome->result)` под проверкой владения. JSON результата для этой передачи не нужен.

```sql
SELECT kind, payload_schema_version, count(*)
FROM (SELECT kind, payload_schema_version FROM prc_process_outbox LIMIT 1000) s
GROUP BY 1,2
```

В 03:48 полная группировка без LIMIT дала только `feeder_wake` 109 041, `projection` 3 652 606 и `work_wake` 1 106 776, все v1. Повтор полной группировки превысил таймаут. Выше приведена быстрая проверка, в 03:54 она дала те же три вида на произвольной тысяче строк. В `information_schema.columns` по `public.prc_process_%` единственное имя с `outcome` — `prc_process_runs.discovery_outcome`. Это косвенные свидетельства. Наличие произвольного JSON или внешнего архива ими не исключается. Перед выпуском проверить потребителей экспортов, вызовы через reflection, поддерживаемые пакеты и развёрнутые SHA. При выявлении читателя оставить нужный контракт до его вывода.

**Граница атомарной правки.** В таблице базовый объём ровно 646 строк. Последняя колонка даёт дополнительные удаления или защитные ограничения. Пути в ней относятся к файлу своей строки.

| Файл | Строки и число в базовом объёме | Действие |
|---|---|---|
| `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php` | 173–183,185–205,369–372,374–383,393–401,404–407,409–414 · 65 | Удалить обе пары outcome/result, `retryAt`, `artifact` и `decodeArtifact`. Оставить 64–171,208–366,386–391,416–464. `stagePayload` и `readStagePayload` нужны progress |
| `app/Services/Procurement/Process/Infrastructure/StagePayloadCodec.php` | 27,29 · 2 | Остаются `stage`, `initialCheckpoint` и два метода checkpoint |
| `app/Services/Procurement/Acquisition/Orchestration/ValidatedAcquisitionCodec.php` | 46–59,61–79 · 33 | Снять весь файл 1–80. На 26–44 остаётся чистая переадресация. Дополнительно всего 47 строк |
| `app/Services/Procurement/Acquisition/Listing/ListingStageCodec.php` | 64–93,95–162 · 98 | Снять зависимость 36, `precision` 164–172, `cursor` 183–188, `list` 191–199. `reader` 174–181 должен принимать checkpoint v1 |
| `app/Services/Procurement/Acquisition/Detail/DetailStageCodec.php` | 48–55,57–65 · 17 | Сохранить `decode` 67–74 и DetailValueCodec |
| `app/Services/Procurement/Acquisition/Status/StatusStageCodec.php` | 49–56,58–66 · 17 | Сохранить `decode` 68–75 |
| `app/Services/Procurement/Document/DownloadStageCodec.php` | 86–118,120–178 · 92 | Удалить локальный `uuid` 217–220, сохранить чтение на 60–84 и общие примитивы |
| `app/Services/Procurement/Document/PrepareStageCodec.php` | 76–145,147–250 · 174 | Снять только зависимые `decodePlainObject`, `decodePlainValue`, `readHead` 253–298. Оставить OCR, страницы, артефакты и лимиты 301–456 |
| `app/Services/Procurement/Screening/ScreeningStageCodec.php` | 185–204,206–230 · 45 | Сохранить `ScreeningContract::restore` 133 и `reader` 232–239 |
| `app/Services/Procurement/Extraction/Orchestration/ExtractionStageCodec.php` | 250–283,285–333 · 83 | Не затрагивать 37–248, включая вложения и бюджет |
| `app/Services/Procurement/Extraction/Publication/PublicationStageCodec.php` | 47–57,59–67 · 20 | Оставить проверку checkpoint 40–45,69–76 |

`app/Services/Procurement/Acquisition/Orchestration/AcquisitionRuntime.php:43–54` передаёт внутренний кодек напрямую в `bindFinalization`, создаёт `ListingStageCodec` без values. Сохранить `app/Repositories/Procurement/Crawler/ValidatedAcquisitionFinalizer.php:29–40,55–68,78–80`, включая `assertReceipt` и DTO `ValidatedAcquisitionResult`. Удалять только импорты без ссылок. Стадии, обработчики, типы рабочих результатов, хранение прогресса и контроль повторной регистрации `app/Services/Procurement/Process/Execution/StageRegistry.php:50–60,92–101` сохраняются.

**Приёмка.** На восьми стадиях сравнить сериализацию входов, пустые и сохранённые checkpoint, wakes, fairness cursor, projection, ошибку неизвестной схемы. Сравнить успешную запись, переход с промежуточным прогрессом, отсрочку с тем же временем, блокировку, failed_item с доказательством и неизвестный исход провайдера. Проверить successor, переход, outbox, generation и отказ устаревшему владельцу без доменных записей. Сохранить тесты предметных результатов на фактической границе финализации. При потере чтения или проверки receipt вернуть весь интерфейс, реализации и регистрацию одним откатом, без перекодирования БД.

## L2. Условные 365 строк относятся только к сверке расходов

`git log -G 'DirectBatchBilling(Service|Repository|Summary)|recordConfirmedSpend|prc_llm_billing_confirmations' -- app scripts tools` даёт `3be64c9ae`. У сервиса CodeGraph показал лишь проверочный вход. Поиск по этим именам, `summarizeForAccount` и таблице в рабочем PHP, провайдерах, маршрутах, сценариях и `vendor/axiomasoft/*/src` не нашёл вызова извне пары. На dev все три счётчика равны нулю.

```sql
SELECT (SELECT count(*) FROM prc_direct_batches) batches,
       (SELECT count(*) FROM prc_direct_batch_items) items,
       (SELECT count(*) FROM prc_llm_billing_confirmations) confirmations
```

* `app/Services/Procurement/Extraction/Batch/DirectBatchBillingService.php:1–131`. `recordConfirmedSpend` 33–99 проверяет источник, период, валюту, сумму и версию, строит fingerprint. `summarizeForAccount` 101–130 вызывает репозиторий.
* `app/Repositories/Procurement/Ai/Batch/DirectBatchBillingRepository.php:1–234`. `insertConfirmationIdempotent` 18–125, `summarizeForAccount` 127–233. Резерв, оценка и подтверждённая сумма различны, отсутствие подтверждения даёт null. `app/Dto/Procurement/Ai/Batch/DirectBatchBillingSummary.php:10–19` исключён из оценки и этой поставки.
* Сохранить `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:691` → `app/Services/Procurement/Extraction/Batch/DirectBatchCoordinator.php:74–102,160–209` и регистрацию `app/Providers/AppServiceProvider.php:236–242` → `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:92–156`. `config/llm.php:70–87` выключает по умолчанию создание, а финансовая сверка ранее созданных работ остаётся обязанностью демона. Не включать в сокращение `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:505–519,961–978` и основной транспорт.

**Условие.** Владелец биллинга подтверждает отсутствие импортов `openai_costs_api`, `billing_csv_export` и `gemini_billing_export` через эту пару во всех окружениях, ручных отчётов и внешней сборки через контейнер. Если подтверждения нет, оставить оба класса. При подтверждении убрать только пару, таблицу и историю сохранить. На фикстурах сохранить эталон сверки по валюте, повторам fingerprint, версии импорта, null и нулю. Проверить действующий пакет с повторным receipt, неизвестной отправкой и восстановлением после выключения флага. Не заменять подтверждённый счёт оценкой и не выводить стоимость подписки. При обнаружении читателя или расхождении вернуть оба файла до возобновления импорта.

## L3. Версия конверта и версия прогресса

`app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php:147–171,317–329,342–366,386–391,416–464` пишет конверт v1. Внутри `stage_progress.schema_version` принадлежит конкретной стадии. `provider_recovery_plan.variant=none` тоже является объектом. Подсчёт `IS NOT NULL` по этому полю завысит число настоящих планов. `prc_analysis_windows.checkpoint_version` и версия receipt не определяют версию progress.

```sql
SELECT stage, checkpoint_schema_version AS envelope,
       checkpoint #>> '{stage_progress,schema_version}' AS progress,
       count(*) AS n,
       count(*) FILTER (WHERE state IN ('ready','admitted','running','deferred')) AS live,
       count(*) FILTER (WHERE state='blocked') AS blocked,
       count(*) FILTER (WHERE checkpoint #>> '{provider_recovery_plan,variant}'='provider') AS provider
FROM prc_process_work WHERE checkpoint IS NOT NULL
GROUP BY 1,2,3 ORDER BY 1,2,3
```

Срез 03:48:06 UTC. Live — консервативный набор, включающий ещё не взятые ready. Столбец provider пересекается с состояниями. Все конверты v1. Отдельная проверка расхождения `checkpoint #>> '{stage_progress,stage}' IS DISTINCT FROM stage` или внешней версии с 1 дала 0 непустых записей.

| Стадия и progress | Всего | Live | Blocked | Provider |
|---|---:|---:|---:|---:|
| detail 1 | 1 328 | 6 | 1 322 | 0 |
| download 1 | 2 733 | 0 | 2 733 | 0 |
| prepare 1 | 1 164 | 0 | 1 164 | 0 |
| screening 2 | 7 300 | 26 | 7 274 | 4 945 |
| extraction 1 | 1 267 | 9 | 1 258 | 1 164 |
| extraction 2 | 220 | 0 | 211 | 32 |
| extraction 3 | 20 | 0 | 20 | 2 |
| extraction 4 | 125 | 0 | 125 | 0 |
| extraction 5 | 194 | 5 | 189 | 41 |

1. `app/Services/Procurement/Extraction/Orchestration/ExtractionStageCodec.php:37–74,111–120,162–199` пишет v1 для простого окна, v4 при состоянии ремонта без признаков v5 и v5 для calls > 0, local либо первого pending типа PositionRange. `3c275d139` добавил v5. Даже v1 сейчас в работе. Не заменять все записи на v5. При round-trip проверить reasks, depths, calls, стоимости, pending fallback, различие пустого массива и null, продолжения и отсутствие повторной оплаты.
2. Там же 39–41,76–109,122–160 кодируют `AttachedDocumentUpload` как v2 либо v3 с повтором, бюджетом или эскалацией. Не убирать декодер при нуле live. `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:328–335,386–420` проверяет вид ручного повтора, актуальность intent, декодирует заблокированный checkpoint, затем может отказать `ProviderUnresolved`. Ошибка чтения раньше проверки ломает защиту.
3. `app/Services/Procurement/Screening/ScreeningStageCodec.php:33–79,82–105,131–135,232–239` пишет v2, v1 допускает три поля без discovery. В dev v1 нет даже среди заблокированных. История файла включает `99169b616`. Цена чтения v1 — несколько условий. Оставить до проверки всех долгоживущих писателей, резервных копий и повторного импорта. Если контракт истёк, сузить `reader` до 2 только после L1, так как `decodeResult` на 206–230 пока работает с v1. Вернуть читатель до восстановления старой копии.

## L4. Старые вложения и AssembledRepairRepository

**Источники.** `741a11ab3` снял прежние планировщики, `4e2146bc9` разделил обработку. `app/Dto/Procurement/Ai/Execution/AnalysisRecipe.php:20–29,55–60` сохраняет поддержку `attached-estimate/1` и `estimate-pages/1,2`. Для нового `estimate-positions/3` применяется оконный контракт. `config/ai.php:164–167` → `app/Services/Procurement/Contracts/DocumentAnalyzerRegistry.php:95–100` → `app/Services/Procurement/Analyzers/Estimate/Core/EstimateAnalyzer.php:53–73,103–106` даёт `usesWindowPlan()=true`. В `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:243–261` ветка `!usesWindowPlan()` всё ещё умеет создать целый DocumentExtractionInput при другом составе анализаторов.

**Считать по входу.** `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php:94–115,128–141` выбирает window, затем slice, иначе document. У окон `w.analysis_run_id` может быть NULL. В запросе ниже идентификатор берётся из входа и сохраняется LEFT JOIN, чтобы видеть разрывы связей. В большой БД сначала сузить выборку до extraction. Чтение всех тяжёлых recipe_json превысило таймаут MCP, поэтому версии проверены на целевой когорте.

```sql
WITH legacy AS (
  SELECT id, state, input_payload, checkpoint, reason_code, quarantine_tier
  FROM prc_process_work
  WHERE stage='extraction' AND NOT (input_payload ? 'window_key')
)
SELECT r.input_mode, r.recipe_json->>'analyzer_version' AS analyzer, w.state,
       count(*) AS n, count(*) FILTER (WHERE w.input_payload ? 'slice_index') AS slices,
       count(*) FILTER (WHERE w.input_payload->>'repair_key' IS NOT NULL) AS repairs,
       count(*) FILTER (WHERE w.checkpoint #>> '{provider_recovery_plan,variant}'='provider') AS plans
FROM legacy w LEFT JOIN prc_analysis_runs r ON r.id=(w.input_payload->>'analysis_run_id')::uuid
GROUP BY 1,2,3 ORDER BY 1,2,3
```

Сводка нескольких срезов 03:42–03:48. 591 работа без окна. В состояниях ready/admitted/running/deferred их ноль. Вид входа определяет маршрут, применимость режима проверяется дополнительно.

| Режим | Blocked | Cancelled | Succeeded | Всего |
|---|---:|---:|---:|---:|
| attached_document_dialogue | 82 | 18 | 29 | 129 |
| windowed_structured без window_key | 241 | 37 | 184 | 462 |
| Из обеих строк только slice_index | 80 | 9 | 41 | 130 |

Среди 323 blocked по версии анализатора 82/193/48 соответственно для `attached-estimate/1`, `estimate-pages/1` и `estimate-pages/2`. У 217 заполнен quarantine_tier, 12 имеют reason `handler_fault_limit`, 146 — `invalid_recipe_configuration`. Это пересекающиеся признаки, право повтора нужно проверять отдельно. У 92 blocked checkpoint отсутствует. Поиск только v2/v3 пропустит их. У 106 runs режима attached 26 опубликованы и 80 нет. Количество работ отличается от числа запусков.

```sql
SELECT w.state, c.outcome, count(*) AS links,
       count(*) FILTER (WHERE c.physical_call_id IS NULL) AS missing_calls
FROM prc_process_work w JOIN prc_analysis_llm_requests q ON q.work_id=w.id
LEFT JOIN llm_provider_calls c ON c.physical_call_id=q.physical_call_id
WHERE w.stage='extraction' AND NOT (w.input_payload ? 'window_key') AND q.recovery_active
GROUP BY 1,2 ORDER BY 1,2
```

51 активная связь из 1 510. Для blocked 29 с NULL outcome, две unknown, две known_retryable_nonbillable. Для cancelled одна NULL, 16 known_retryable_nonbillable и одна not_sent. Все 51 имеют строку вызова. Из 34 provider-планов 31 blocked_unknown и два known_retry_eligible у blocked, один blocked_unknown у cancelled. Связь, план и фактическая оплата — разные единицы. Не выводить из NULL право повторного POST.

```sql
SELECT count(*) AS slices, count(DISTINCT w.analysis_run_id) AS runs,
       count(*) FILTER (WHERE r.publication_status='unpublished') AS unpublished
FROM prc_process_work w JOIN prc_analysis_runs r ON r.id=w.analysis_run_id
WHERE w.stage='extraction' AND w.state='succeeded' AND w.input_payload ? 'slice_index'
  AND w.input_payload->>'repair_key' IS NULL
```

```sql
SELECT namespace, count(*) FROM prc_analysis_run_states
WHERE namespace IN ('attached_slice_result','assembled_repair_v1') GROUP BY 1
```

41 успешный срез 14 запусков, 33 среза у неопубликованных запусков. В хранилище 33 записи `attached_slice_result`, 0 `assembled_repair_v1`. У проверенных входов без окна 0 непустых `repair_key`. Это кандидаты на чтение истории. Достаточность данных конкретного среза и права на новый repair требуют проверки по ключу, ordinal, стоимости и состоянию публикации.

### Реальные пути исполнения и граница удаления

1. `app/Services/Procurement/Extraction/Orchestration/AnalysisStageRouter.php:30–51` → `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:81–96,139` → `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:76–126`. Последний сверяет рецепт, hash, effectiveInputMode и provider. `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:728–741` определяет эффективный режим с учётом работы. Даже непригодный вход должен завершаться контролируемой блокировкой.
2. `app/Services/Procurement/Extraction/Publication/AssembledRepairPlanner.php:42–56,68–114` проверяет владельца, детерминированные треки, бюджет, ordinal, один chunk для окна либо `originalSlice` для среза. `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:24–46` находит succeeded по `slice:` либо по `window:` через `prc_analysis_windows`. `app/Repositories/Procurement/Ai/PublicationRepository.php:49–68` → `scheduleLocked` 59–87 запечатывает план и восстанавливает вход с repair_key. Следовательно, исходной работой для нового запуска может быть завершённая.
3. Репозиторий ремонта занимает **155 строк отдельно**. Оставить `proposal` 49–57, `assertUnsent` 89–104, `ready/key` 106–128, `payload` 130–154, сравнение исходных полей, hash и generation. Их используют `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:285` и `app/Services/Procurement/Extraction/Pipeline/ChunkCommitter.php:102–115,155–161` для защиты действующих окон.

| Кандидат в `app/Services/Procurement/Extraction/` | Точный диапазон | Условие снятия |
|---|---|---|
| `Legacy/AttachedWorkRecovery.php` | 1–722, `execute` 76–574, merge 615–618 | Ноль допустимых отправок, восстановлений, продолжений и повторов |
| `Provider/LegacyAttachmentTransport.php` | 1–507, upload 71, uploadSlice 119, submit 254, maybeUploadReferenceBundle 355 | Нет поставщиков и старых пользователей именно этого транспорта |
| `Legacy/AuthorizedRepairMerger.php` | 1–202, `merge` 18–145 | Нет разрешённых ремонтов срезов |
| `Legacy/RepairSectionIndex.php` | 1–111, нормализация и индексы 17–107 | Нет вызовов из merger и самостоятельных читателей |
| `Legacy/StoredDocumentSlices.php` | 1–469, `restore` 44, проверки 323–460 | Больше не требуется пересборка ни для текущих работ, ни для истории |

**Последовательность будущей миграции.** Сначала инвентаризировать все среды и отдельно судьбу каждой спорной работы через штатный recovery и оператора. Не очищать флаги, не считать отмену подтверждением неотправки. Для каждой разрешённой попытки сохранить исходные recipe, receipt и списание. До разрешения неизвестных вызовов не создавать новый оплачиваемый запуск.

Далее закрыть создание новых DocumentExtractionInput на уровне выбора анализатора и повторную выдачу срезов из review. Для нового запроса ремонта старого среза при невозможности доказать полноту вернуть контролируемую блокировку с диагностикой. Не публиковать частично. Уже запечатанные планы доработать старым исполнителем. Лишь после нулевой выборки доступных для выдачи, восстановления и ручного повтора входов, отсутствия незавершённых планов и вывода старых писателей снять транспорт и исполнение. Проверять повторно в пределах полного срока действия попытки, recovery и операторского повтора. Если последний не ограничен, оставить читающий путь и явный отказ для исторического входа.

В `fragment` и `scheduleLocked` только после этого оставить рабочую ветвь окна с теми же проверками, в `review` убрать ветвь 84–92. В `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:38–139,179–223,268–290` отделять запись и повторную сборку срезов от чтения канонического результата. Удалять merger и восстановление только после воспроизведения исторической публикации без них. Декодирование input и v2/v3 оставить для диагностики, пока архивы и возврат старого SHA поддерживаются. Никакой массовой смены номера версии или хеша.

**Приёмка и возврат.** В изолированной копии воспроизвести целый документ, срез, частично собранные срезы, старый отказ, отмену с provider-планом, разрешённый повтор, неизвестный исход, успешную историю и обычное окно с ремонтом. Требовать идентичный digest, покрытие всей партии, тот же набор разрешённых целей, отсутствие второго POST и второго списания. Для новых окон — ADR 0011, обязательны только exact, до 40 позиций, добор только пропусков. Возвращать читателей и исполнитель до открытия источников работ, восстановить совместимый SHA без отката данных. Повторить `make core-quality` и `make core-test-file TEST_FILE=tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php` в изоляции. Не допускать новых hold текущих версий.

## Вопросы Opus 5.5 High

1. Есть ли в поддерживаемых релизах внешний replay API outcome или публикация пакета с `StagePayloadCodec`, которую история основного дерева не отражает?
2. Кто пользуется ручным импортом трёх источников DirectBatch и требуется ли воспроизводить отчёт при пустой таблице dev?
3. Какой срок обратной совместимости установлен для screening v1, ручных повторов и архивов? Оправданы ли изменения при цене в несколько строк?
4. Кто разрешает судьбу 323 blocked и 51 активной связи? Можно ли формально запретить новый ремонт срезов при сохранении просмотра, и какой результат должен видеть оператор?
5. Достаточно ли сохранённого canonical payload для 14 запусков с успешными срезами без повторной сборки? Как доказать эквивалентность полномочий `assertUnsent` и `payload` для окон?
