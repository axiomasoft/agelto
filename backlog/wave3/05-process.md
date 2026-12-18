# 05. Process Core, документы и получение закупок

Срез `ab6fae3770050363d9f7d598f5516cb935acfd2c`. Ревью перед изменениями после Wave 2. Ссылки на строки включают обе границы. Пути указаны от корня проекта. Внутри раздела короткие ссылки относятся к уже указанному файлу.

| Очерёдность | Участок | Что установлено | Трудоёмкость и риск |
|---|---|---|---|
| 1 | P1, подбор документов | Устаревший полный обход, неиспользуемые расчёты, повторная проверка покрытия и сортировка ради минимума | Малая для снятия обёрток, средняя для изменения подбора. Риск ошибочно подавить документ |
| 2 | P2, журнал | Два чтения без прикладных потребителей. На записи собираются карты по всем попыткам ради одного ключа | Малая. Сохранить историю и нумерацию при повторах |
| 3 | P3, кодеки | Самая большая изолированная цепочка. 646 строк объявлений и тел методов до очистки зависимостей | Средняя, высокий риск нарушения внешнего контракта |
| 4 | P4, правила | Один из двух способов получить кандидата не имеет рабочего входа. Удаление затрагивает описанный режим автолечения | Средняя, требуется решение по поддержке режима |
| 5 | P5, репозитории | В коде нет вызовов четырёх служебных входов, в том числе двух операций с записью | Малая по коду, высокий риск для ручного восстановления |
| 6 | P6, совместимость и история | Двойной выбор адреса загрузки, действующая команда наблюдения, значения без найденного производителя | Отложить снятие протоколов до проверки окружения, записей и клиентов |

Для каждого участка ниже отсутствие входа означает отсутствие вызовов **из рабочего кода в этом срезе**. Использованы CodeGraph `explore`, `callers`, `callees`, проверка имён методов, строк, конструкторов, DI и границ пакетов. Внешние скрипты, операторские сессии, сериализованные записи, фактические версии клиентов и трафик не проверены. Изолированный PHPStan max без загрузки Laravel не устанавливает недостижимость публичного API. Строки указаны для оценки объёма ревью, чистое сокращение измерять после реализации.

## P1. Сократить подбор и восстановление дублей

### Две рабочие цепочки

- `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:85–107` → `app/Services/Procurement/Document/ProcurementSiblingDeduplicator.php:203–220` (`restoreSuppressionBatch`, одна страница с курсором) и 230–274 (`deduplicatePreparedForProcurements`) → `matchingSiblings` 458–557 → повторная проверка под блокировкой 251–261 → снятие pending-намерения screening. Сопоставление префиксов происходит **до** транзакции.
- `app/Repositories/Procurement/Ai/PublicationRepository.php:71`, `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:165`, `app/Repositories/Procurement/Document/DocumentVersionRepository.php:129` → `deduplicateEstimatesForProcurementLocked` 283–357 → `lockEstimateCandidates` → `EstimateSiblingMatcher::match` 339–345 → `updateDuplicates`. При отключённой дедупликации строки 299–313 продолжают исправлять оборванные ссылки.

### Удалить четыре метода и один зависимый запрос

Все диапазоны в таблице относятся к `app/Services/Procurement/Document/ProcurementSiblingDeduplicator.php`, кроме явно указанного репозитория.

| Строки | Доказательство и действие |
|---|---|
| 146–178, `structuralEstimateFingerprint` | Хеш округлённой суммы, первых трёх кодов и количества строк не вызывается ни из одного рабочего пути. Первый путь использует основу имени и подтверждение содержимым, второй группирует по валюте и номеру. Удалить расчёт целиком. Подключение хеша как ещё одного фильтра изменило бы результаты |
| 180–195, `restoreStaleSuppressions` | Коммит `2c48bd3b3` заменил вызов в feeder на одну страницу. Старый do/while исчерпывает курсор и остался без рабочего входа. Снять только внешний цикл, сохранить 203–220 и 403–451. Описание в `docs/dev/parsing/dedup-barriers.md:45` впоследствии привести к фактическому имени |
| 359–401, `procurementCanonicalTotal` → `procurementCanonicalTotalsByCurrency` | Нет корневого вызова, второй метод вызывается только первым. Снимается вся цепочка с подсчётом BCMath и исключением при смешанных валютах, если внешние отчёты её не используют. При наличии отчёта сохранить группировку по валюте и отказ от единого итога |
| `app/Repositories/Procurement/Estimate/Dedup/EstimateSiblingRepository.php:118–136`, `canonicalTotals` | Единственный вызов в предыдущем блоке на строке 367. Убирать вместе с ним. Сохранить фильтр активной основной сметы, которым пользуется выборка с блокировкой на 105–115, и нормализаторы в сервисе на 738–757 |

Общий объём этих непересекающихся диапазонов — 111 строк с комментариями. Наличие проверочных вызовов в индексе требует сохранить сценарии на рабочем пути. Для повторной проверки графа использовать `codegraph callers restoreStaleSuppressions`, `codegraph callers procurementCanonicalTotal`, `codegraph callees procurementCanonicalTotalsByCurrency`.

### Работа, не меняющая выбранную пару

1. На 485–488 все строки уже прошли `PrepareReuseService::isCoverageManifestComplete` (`app/Services/Procurement/Prepare/PrepareReuseService.php:234–294`, разбор JSON, проверка единиц и при необходимости каждой страницы). На 502 → 559–566 для каждого допущенного StructuredXml/TextGrid тот же неизменённый JSON проверяется ещё раз. При N таких записях лишних проверок ровно N. Вынести из приватного предиката только проверку полноты. В **другом** вызове, при восстановлении на 434–438, выполнить её явно перед проверкой метаданных. Сохранить отбраковку неполного PDF на 486 и условий потери данных на 567–604.
2. Убрать из временного массива и PHPDoc на 464–478, 495–508 поля `title`, `repr_kind`, `repr_meta`. После формирования их никто не читает. Входные колонки и расчёт приоритета на 501 остаются. Не менять поля снимка, сравниваемого повторно на 255.
3. Вместо `array_filter` → `array_values` → `usort` → элемент 0 на 517–527 хранить одного лучшего допустимого кандидата по возрастанию пары целых `(priority, id)`. Остальной порядок нигде не потребляется. Для k допустимых кандидатов достаточно k−1 сравнений при k ≥ 1. Внешний цикл по всем PDF, кеш префиксов, heartbeat и запрет I/O внутри транзакции на 530–552 оставить. Выигрыш времени зависит от размеров групп.

**Приёмка.** Сравнить массивы совпадений, причины с обеими версиями и итоговые связи. Случаи с одинаковым приоритетом и разными ID, невалидным покрытием при восстановлении, метаданными с потерями, PDF с начатым run, исчезновением текущей версии между чтением и блокировкой, точной полной страницей без изменений и следующей пустой страницей. Любое новое подавление, пропуск восстановления или изменение курсора блокирует выпуск.

## P2. Журнал попыток без накопления ненужных карт

Файл `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php`. Живой путь из `app/Services/Procurement/Screening/ScreeningHandler.php:217–219,299` и `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:653,703` → `recordSafely` 71,94 → `record` 133 → эксклюзивная блокировка 169–176 → `inspectExistingJournal` 359–431 → запись JSONL и summary 209–238 → состояние run на 249–252.

- У `readEntries` 255–294 и `readSummaryLines` 296–314 нет рабочих вызовов. Это 59 строк двух загрузчиков целого файла, у которых общий пролог и разные правила разбора. Снять после проверки внешнего доступа к PHP API. Оставить файлы `journal.jsonl`, `summary.log`, формат и поиск каталога. У `resetMemoryState` 342–345 также нет прикладного вызова. Перед снятием проверить использование при перезагрузке долгоживущего процесса. Рабочие флаги 47–64 и 241–243 используются.
- На 176 состояние считывается раньше вычисления ключа на 178–180. Цикл 382–425 строит шесть карт для всех ключей. На 182–193 из каждой читается только один ключ. Для K различных ключей до 6 × (K−1) значений не участвуют в текущей записи. Вычислить целевой ключ до чтения, передать его сканеру. Для целевого ключа накапливать первый положительный номер и первые непустые `started_at`, `remote_job_id`, `model`, `effort`. Глобальный максимум и последний пригодный отпечаток по всем ключам оставить. Затраты памяти на эти карты станут постоянными. Полный проход по файлу сохраняется.
- Объединить формирование отпечатка на 199–207 и 414–423 с тем же порядком семи полей и нормализацией. Строка с другим ключом может прервать последовательность одинаковых событий. Чтение только хвоста потеряет начало попытки. Кеш или отдельный индекс здесь не нужны.

**Приёмка.** Для последовательности A → B → A → A, частично повреждённой строки, двух физических вызовов одной попытки и повтора после перезапуска сравнить записи побайтно при фиксированном времени. Сохранить `call:` перед `attempt:`, подавление только соседнего повтора, устойчивость к невалидному JSON и защиту от симлинков. Отдельно проверить двух писателей под `flock`.

## P3. Снять сериализацию конечного результата, сохранить восстановление

### Как различить два пути

```text
Рабочий путь
WorkRunner::execute → WorkFinalizer::finish → complete / settle → apply
  → WorkFinalizationRepository::finishLocked → decide
    → succeeded → StageResultRepository::storeResult(input, outcome.result)
    → partial → guardProgress(checkpoint)
  → сохранение checkpoint → ProcessPayloadCodec::encodeCheckpoint
  → восстановление → ProcessPayloadCodec::decodeCheckpoint

Отдельная цепочка без корневого прикладного вызова
ProcessPayloadCodec::encodeOutcome / decodeOutcome
  → succeeded → частные encodeResult / decodeResult
    → StagePayloadCodec::encodeResult / decodeResult
      → ValidatedAcquisitionCodec → один из трёх acquisition-кодеков
      → либо один из пяти кодеков документов и анализа
  → partial / deferred / blocked / failed_item → отдельные поля оболочки
```

`app/Services/Procurement/Process/Execution/WorkRunner.php:89,183` → `app/Services/Procurement/Process/Execution/WorkFinalizer.php:67–93,125–152` → `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:115–164,397–430`. В 426 в хранилище передаётся объект. В 283 сериализуется checkpoint. Обратное чтение есть в `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:405` и `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:279`. Регистрация в `app/Services/Procurement/Process/Execution/StageRegistry.php:51–64,93–107` хранит два разных объекта, кодек и репозиторий результатов.

`codegraph callers encodeOutcome -f ProcessPayloadCodec.php` и аналогичный запрос для `decodeOutcome` показывают только проверочные ссылки. `codegraph callees encodeOutcome -f ProcessPayloadCodec.php` приводит в закрытую ветку. Граф интерфейса видит вызовы адаптера 51 и 78, но пропускает цепочку через `codec($stage)` на 371 и 377. Поиск четырёх имён по PHP, строковым вызовам, сценариям и исходникам установленных пакетов Axiomasoft подтвердил только эти внутренние переходы в рабочей части. Это основание поставить вопрос о снятии всего формата. Поддержка внешнего воспроизведения по архивному JSON пока не исключена.

### Карта сокращения

В столбце с диапазонами указаны только тела и объявления методов, без соседних пустых строк. Сумма 595 строк для `encodeResult` и `decodeResult`, включая интерфейс, адаптер и приватные методы. Ещё 32 строки у пары outcome и 19 у трёх зависимых методов. Дополнительная очистка в правом столбце в сумму не включена.

| Файл | Строки снятия | Зависимости и границы |
|---|---|---|
| `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php` | 173–183, 185–205, 369–372, 374–383, 393–401, 404–407, 409–414 | Убрать `encodeOutcome`, `decodeOutcome`, пару result, `retryAt`, `artifact`, `decodeArtifact`. Оставить 147–171, 342–366, 386–391, 416–464 для progress и provider recovery |
| `app/Services/Procurement/Process/Infrastructure/StagePayloadCodec.php` | 27, 29 | Остаются `stage`, `initialCheckpoint`, `encodeCheckpoint`, `decodeCheckpoint` |
| `app/Services/Procurement/Acquisition/Orchestration/ValidatedAcquisitionCodec.php` | 46–59, 61–79 | Остальные четыре метода 26–44 просто делегируют. Убрать класс после прямой привязки внутреннего кодека |
| `app/Services/Procurement/Acquisition/Listing/ListingStageCodec.php` | 64–93, 95–162 | Только result использует `precision` 164–172, `cursor` 183–188, `list` 191–199, зависимость `$values` 36 и версию 3. Оставить `reader` 174–181 для checkpoint v1 |
| `app/Services/Procurement/Acquisition/Detail/DetailStageCodec.php` | 48–55, 57–65 | Оставить общий `decode` 67–74 и DetailValueCodec |
| `app/Services/Procurement/Acquisition/Status/StatusStageCodec.php` | 49–56, 58–66 | Оставить общий `decode` 68–75 |
| `app/Services/Procurement/Document/DownloadStageCodec.php` | 86–118, 120–178 | Проверить снятие `uuid` 217–220. Оставить data, integer, text, nullableText, textList для 60–84 |
| `app/Services/Procurement/Document/PrepareStageCodec.php` | 76–145, 147–250 | Снять зависимые `decodePlainObject`, `decodePlainValue`, `readHead` 253–298. Оставить progress, checkpoint, списки страниц и артефакты OCR 301–456 |
| `app/Services/Procurement/Screening/ScreeningStageCodec.php` | 185–204, 206–230 | Восстановление схемы на 133 и `reader` 232–239 остаются |
| `app/Services/Procurement/Extraction/Orchestration/ExtractionStageCodec.php` | 250–283, 285–333 | Оставить восстановление вложений, окон, продолжений и пропусков 37–248 до отдельного решения по старым работам |
| `app/Services/Procurement/Extraction/Publication/PublicationStageCodec.php` | 47–57, 59–67 | Сохранить `reader` 69–76 для 40–45 |

**План.** До правок установить, есть ли независимые производители и читатели оболочки в архиве, экспорте, очередях повторной доставки и расширениях через reflection. Проверить именованные вызовы и старые версии воркеров. Если хотя бы один живой потребитель найден, оставить совместимую сторону до его вывода. При отсутствии контракта снять обе корневые операции, затем одновременно упростить интерфейс и реализации. Проверочные сценарии должны остаться на уровне фактической финализации и возобновления.

В `app/Services/Procurement/Acquisition/Orchestration/AcquisitionRuntime.php:43–54` убрать аргумент конструктора ListingStageCodec и передать `$codec` напрямую в `bindFinalization`. Сохранить `ValidatedAcquisitionFinalizer` и DTO `ValidatedAcquisitionResult` — `app/Repositories/Procurement/Crawler/ValidatedAcquisitionFinalizer.php:36,55,78–80` требует это подтверждение. Привязки `app/Services/Procurement/Document/DocumentRuntime.php:20–23` и `app/Services/Procurement/Extraction/Orchestration/AnalysisRuntime.php:31–37` остаются. Не сокращать по аналогии список типов `app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php:43–47`. Он используется в `app/Services/Procurement/Acquisition/Detail/DetailArtifacts.php:20–24,38–60` для реальных сохранённых данных.

**Приёмка.** Для восьми стадий проверить пустой и сохранённый checkpoint, прежние версии, неизвестный stage, несовпадение версии, provider recovery и повтор после потери lease. Для каждого исхода сравнить состояние работы, причину, время следующей попытки, записи результата, события и число созданных продолжений. Рабочий DTO результата не исчезает. При несовместимости вернуть интерфейс, кодеки и регистрацию одной поставкой. Перекодирование записей в БД для этого плана не требуется.

## P4. Режим автолечения правил и события

**Действующий вход.** `app/Console/Commands/Platform/AutoHealParsingRulesCommand.php:16–25,72–77` (`parsing-rules:auto-heal`) → `app/Services/Procurement/Parsing/Healing/ParsingRuleAutoHealer.php:96–180` (`discoverCandidates`) → отбраковка challenge и временной ошибки 113–118 → `CandidateDiscovery::listing` или `detail` 129–150 → событие `DriftDetected` 158–166 → `verifyAndPersistCandidate` 233–348. Аргумент `allowModeAutoActivate` на 178 всегда false. Таким образом, для CLI условие 279 эквивалентно `autoActivate && hasSufficientFixtures`, а `automaticActivation` 332–334 всегда false. Сам по себе режим `auto_promote_fallback` на этом пути ничего не активирует.

**Изолированный вход.** У `proposeFallbackPromotion` 44–91 по `codegraph callers proposeFallbackPromotion` только проверочные ссылки, в прикладном коде нет строковых вызовов. `codegraph callees proposeFallbackPromotion` подтверждает цепь 72 → `app/Services/Procurement/Parsing/Healing/FallbackPromotion.php:22–37` → `promoteInTree` 44–83 → `resolveFallbackIndex` 88–121. Для каждого сигнала рекурсивно обходится дерево цепочек, совпавший запасной селектор перемещается вперёд. Только этот путь использует `recordDriftEvents` 205–226 и значение true по умолчанию у параметра 243. Сам класс `FallbackPromotion` внедряется в конструктор на 39. Контейнер может создать объект даже при нулевом числе вызовов `apply`.

**Решение.** В `docs/dev/processes.md:156` описаны обе ветки, `docs/dev/configuration.md:58` указывает все три режима. Если продвижение селекторов по сигналу остаётся обязательной функцией, зафиксировать разрыв между описанием и рабочими входами отдельной задачей. Не включать автоматическую активацию в рамках сокращения кода. При согласованном снятии режима действовать в таком порядке.

1. Удалить 140-строчный `FallbackPromotion.php`, зависимость на 39, `proposeFallbackPromotion`, приватный `recordDriftEvents` и импорт `DriftSignal` из AutoHealer. Отдельно снять `app/Services/Procurement/Parsing/ParsingRuleManager.php:160–176` (`recordDriftDetected`, нет рабочего входа). Последний дублирует формат события по сигналу из 216–224. Сами сигналы нужны сборщику `app/Services/Procurement/Parsing/Engine/LoggingDriftCollector.php:22`, зарегистрированному на `app/Providers/AppServiceProvider.php:166`.
2. Убрать `allowModeAutoActivate` в 178, 243, 279, 287 и 332–335. Удалить захват `$regressionFixtures` в замыкании после свёртки, сохранив применение до транзакции. Для Detail обязательна отрицательная фикстура, для Listing непустой набор при явной активации. Сохранить `Disabled` до работы и под блокировкой, проверку хеша до и внутри транзакции, улучшение без регрессий и совпадение активной родительской версии на 335–336.
3. Сохранить `app/Enums/Procurement/Parsing/AutoHealMode.php:14,21` до проверки всех `auto_heal_mode`. Его восстанавливает `app/Models/Procurement/Parsing/ParsingRuleSet.php:68`. Наличие значения в старой строке препятствует удалению кейса даже при полном снятии вычисления. Не переписывать настройки или историю в этом изменении.
4. Не сливать с записью событий общий код двух способов валидации. Допустимо выделить формирование канонического массива и хеша из `app/Services/Procurement/Parsing/ParsingRuleManager.php:182–191` и AutoHealer 245–259, если итог будет короче. У первого отказ бросает исключение, у второго возвращает null. Сохранить результат гидратации для сравнения с базовой версией 263–265.

**Кандидат среди событий.** Для `ParsingRuleEventType::ValidationFailed` (`app/Enums/Procurement/Parsing/ParsingRuleEventType.php:14,27`, значение `validation_failed`) в ветке правил не найден производитель. При ошибке менеджер бросает `InvalidParsingRuleSet` 185–188, автолечение возвращает null 251–253. В `app/Repositories/Procurement/Parsing/ParsingRuleStoreRepository.php:155,167,233,307,342,373` передаются другие типы. `DriftDetected`, `CandidateProposed`, `CandidateVerified` **пишутся** на 161,315,325 AutoHealer. Не удалять значения из исторического журнала. Поле `event_type` — текст (`database/migrations/2026_11_28_100000_create_prc_parsing_rule_tables.php:69`), в `app/Models/Procurement/Parsing/ParsingRuleEvent.php:58` есть cast. Нужна проверка значений в журнале, импортов и внешних писателей. Одноимённые ошибки транспорта не относятся к этому типу событий.

**Приёмка.** Для обоих типов входа CLI проверить disabled, истёкший baseline, повторный хеш, отказ dry-run, улучшение с регрессией, отсутствие отрицательного примера для Detail и успешную явную активацию. Сравнить статусы, порядок и число событий, хеш, родителя и автора. При несовпадении вернуть ветку целиком.

## P5. Отделить одноразовое обслуживание от текущей выдачи

### Ссылки listing → detail

`app/Repositories/Procurement/Crawler/ListingFinalizer.php:95` → `app/Repositories/Procurement/Crawler/ListingStoreRepository.php:203–214` (`receipt`) → `storeDetailReference` 272–307 → запись `prc_detail_snapshots` с ключом `<intent>:reference`. `app/Repositories/Procurement/Crawler/DetailSnapshotRepository.php:31–40` (`findRequest`) читает через `detailReference($intent)` 99–119 с контролем intent, закупки и версии.

- У `detailReferenceForProcurement` 121–148 нет рабочего входа. Удалить альтернативный выбор последней ссылки по закупке с сортировкой по ревизии и циклу. Он не эквивалентен выбору конкретного намерения. Проверить две ссылки на одну закупку в разных циклах.
- `codegraph callers backfillDetailReferences` вернул 0. На 216–270 прежние `terminal_proof.details` разворачиваются по ключу block UUID + ordinal. Это инструмент миграции, у которого нет видимого CLI или планировщика. До снятия получить подтверждение завершения переноса, отсутствия старых блоков без снимка, потребителей курсора, необходимости восстановления из старых резервных копий. Сопоставлять ключ, версию и данные ссылки, одного количества строк недостаточно. При неполном переносе оставить процедуру.
- Только после снятия backfill у приватного `storeDetailReference` больше нет читателя bool. Удалить сравнение числа вставок с 1 и возврат на 306. Сохранить идемпотентную вставку и обязательную сверку неизменности 285–304, включая конфликт по тому же идентификатору и отличающемуся JSON. Корневые диапазоны 121–148 и 216–270 составляют 83 строки.

### Первичная загрузка

`app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:190,208` → `app/Repositories/Procurement/Document/DocumentWorkRepository.php:81–123` (`hasInitialDemandCapacity`, `grantInitialDownloads`, `lockDemand`). Ручной путь `app/Services/Procurement/Document/DocumentFeeder.php:42` → `grantManualDownloads` 126–149. Выбор кандидатов на 168–183 исключает действующий ручной запрос и требует живую ссылку.

1. У `DocumentWorkRepository::initialDemandReport` 151–165 нет входящих вызовов. Убрать агрегат по manual и `lost_reference / excluded / available`, если не используется оператором. Сохранить `initialSourceStages` 190–199, который вызывает `app/Services/Ops/Checks/PipelineBalance.php:59`. `initialSourceStagesSql` 201–222 используется в `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:135` при расчёте снимка. Селект отчёта не заменяет проверку возможности выдачи.
2. `app/Repositories/Procurement/Document/Admission/DetachedDemand.php:1–57` — самостоятельная операция без прикладного входа. `preview` 35–38 отдаёт до 50 строк, `retire` 41–56 → `ProcessTransaction::run` → повторная проверка под двумя блокировками → `app/Repositories/Procurement/Process/Work/IntentRepository.php:33` (`retirePendingLocked`). Сравниваются head, цикл, точный ID, отсутствие иной работы, ручного запроса и активной ссылки. По графу есть лишь проверочная привязка. Комментарий 17 прямо отделяет операцию от выдачи. До снятия согласовать, нужен ли обслуживающий проход для уже потерянных ссылок. Не подключать его к feeder и не выполнять очистку в ходе ревью.
3. После удаления проверить гонку повторного прикрепления, ручной запрос при занятом лимите, просроченный снимок и повторный grant. Не удалять общий метод закрытия намерений, его вызывает также `app/Services/Procurement/Document/ProcurementSiblingDeduplicator.php:261`.

## P6. Совместимость и ошибочные сигналы недостижимости

**Два источника адреса S3.** `config/browsehub.php:9–10,49–52` выбирает `BROWSEHUB_S3_UPLOAD_ENDPOINT` с резервным `DESKTOP_S3_UPLOAD_ENDPOINT`, обрезает пробелы, вычисляет default для enabled. `config/services.php:55–57` читает ту же прежнюю переменную без нормализации. `app/Services/Procurement/BrowseHub/AgeltoS3MultipartArtifactStorage.php:213–239` → `delegate` повторяет выбор при пустом `MultipartOptions::uploadEndpoint`. При корректно заполненном новом адресе или отсутствии нового ключа и обычном старом URL второй fallback ничего не меняет. При явно пустом новом ключе и заданном старом, переопределении config во время исполнения или ручном создании options результаты могут различаться.

Сначала зафиксировать приоритет и нормализацию в одном месте, сверить результат активного диска и доступность multipart для отсутствующего, пустого, пробельного и заполненного нового адреса со старым адресом и без него, включая явный enabled. После этого снять второй выбор 219–223 и ключ `services.desktop_s3.upload_endpoint` только при отсутствии внешних потребителей. Оставить приём старой переменной в одном месте до миграции окружений. Не менять диск, TTL и параметры подписи.

**Действующая команда.** `routes/console.php:22` ежеминутно вызывает `browsehub:legacy-observation --sample` → `app/Console/Commands/Procurement/LegacyDesktopObservationCommand.php:14–20` → `app/Services/Procurement/BrowseHub/LegacyDesktopMetrics.php:70–123` → `app/Services/Procurement/BrowseHub/LegacyDesktopWindow.php:53–119`. Поток запросов `routes/web.php:31–60` → `app/Http/Middleware/ObserveDesktopTraffic.php:29,37,48` → `LegacyDesktopMetrics::record` 33–47. Снятие только счётчиков лишает оператора доказательств. По `docs/dev/runbooks/browsehub-legacy-observation.md:13–29` нужны непрерывные сутки, нулевая дельта старого трафика, штатный успешный обмен и проверка каждой станции. Разрыв более 90 секунд перезапускает окно. `verify_stations` — приглашение проверить станции. До подтверждения оставить команду, HTTP, RPC и обе схемы маршрутизации. После перехода удалять согласованно с расписанием и middleware отдельной поставкой с возможностью возврата.

**Значение без производителя.** `app/Services/Procurement/Discovery/Taxonomy/Novelty.php:11`, `Enriched = 'enriched'`. `app/Services/Procurement/Discovery/Validation/DiscoveryValidator.php:82` → `app/Services/Procurement/Discovery/Taxonomy/Taxonomy.php:78–123` формирует лишь Known, ProbableAlias, New. `app/Services/Procurement/Discovery/Execution/Acceptance.php:45–70` пишет значение в mentions и evidence. `database/migrations/2026_12_18_130000_create_discovery_schema.php:142` разрешает enriched, `app/Models/Procurement/Discovery/Mention.php:16` восстанавливает enum. До сверки обоих мест хранения и внешнего импорта оставить. Аналогично отсутствие прямой ссылки на `app/Services/Procurement/Discovery/Operator/DiscoveryPermission.php:18` не доказывает лишнее разрешение. На 11–13 есть атрибуты регистрации. Проверка может использовать строковый ключ.

**Контроль вывода PHPStan.** Изолированный `catch.neverThrown` на `app/Services/Procurement/Process/Execution/ProcessAuthoritySync.php:109` пропускает косвенный путь. На 102–108 транзакция вызывает `app/Services/Procurement/Process/Policy/ProcessLaneSettingsSynchronizer.php:39–50` → `app/Enums/Procurement/Process/Core/ManagedLane.php:31–47` → свойства настроек. Установленный пакет `vendor/spatie/laravel-settings/src/Settings.php:102,274–280` загружает их лениво. `vendor/spatie/laravel-settings/src/SettingsMapper.php:32–45,135–148` может выбросить MissingSettings. На 109–116 при частичной настройке исключение пробрасывается, при полностью отсутствующей группе допустим возврат null. Сохранить защиту и оба сценария.

## Вопросы Opus 5.5 High

1. Есть ли у формата outcome внешний потребитель, архивный replay или обязательный контракт расширения, который требует оставить часть P3? По какой записи можно доказать использование именно этой оболочки, отдельно от checkpoint и снимков?
2. Нужна ли публикация по сигналу fallback как отдельная функция? При её сохранении кто должен запускать `proposeFallbackPromotion` и какие условия активации должны отличаться от CLI?
3. Есть ли согласованный операторский сценарий для `DetachedDemand`, переноса `terminal_proof.details`, чтения журнала и пересчёта итогов по валютам? Что оставить для восстановления из старой копии?
4. Сохраняет ли план P1 отказ при неполном покрытии и изменении текущей версии на обоих входах? Достаточно ли P2 первого значения по текущему ключу и последнего глобального отпечатка при перемежающихся попытках?
5. Какие исторические значения событий и классификации реально присутствуют? Для какого окружения подтверждены непрерывное наблюдение Desktop v1 и семантика явно пустого нового S3-адреса?
