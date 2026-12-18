# 01. Подготовка, скрининг, извлечение и публикация смет

Срез `ab6fae3770050363d9f7d598f5516cb935acfd2c`. Строки включают обе границы. Это план для исполнения после Wave 2. Продакшен, очереди, журнал операторских команд и содержимое БД не исследовались. Число вызовов на выбранных путях определено по ветвлениям кода. Оценок времени, экономии токенов или частоты старых заданий на стенде нет.

| Порядок | Решение | Эффект и граница доказательства | Трудоёмкость и риск |
|---|---|---|---|
| 1 | Снять лишний API репозитория и верификатора | Два метода без входящих рёбер, обёртки без потребителей в рабочем коде, 7 публичных констант | Малая, проверить внешние и проверочные вызовы |
| 2 | Объединить построение задач, отложить создание старых схем | При первом совпадении screening создаётся 1 задача вместо 4, схема окна повторно используется | Малая, риск изменения хеша |
| 3 | Упростить диспетчер подготовки и общий путь LibreOffice | Три обходных метода суммарно 65 строк и две копии обработки ошибок | Средняя, опасны потеря checkpoint и сдвиг дедлайна |
| 4 | Убрать повторную сборку одних и тех же окон внутри одной фазы публикации | На обычном успешном пути 4 сборки можно свести к 3, после проверки блокировок — к 2 | Средняя, высокий риск публикации старого результата |
| 5 | Проверить изолированные классы, параметры и внешние команды | Два алгоритма на 210 строк, отдельный контур сверки на 365 строк плюс DTO, 9 ключей, 2 команды | От малой до средней, требуется решение по внешним контрактам |
| 6 | Вывести из эксплуатации старое исполнение вложений | 2 011 строк в пяти файлах под условием завершения старых работ и их повторов | Большая, высок риск повторной оплаты или потери восстановления |

Числа показывают объём участков до замены. Чистое сокращение можно будет измерить по итоговому diff. Вне целевых каталогов приведены только точки входа, DTO, конфиги и потребители, необходимые для проверки достижимости.

Примеры воспроизведения из корня проекта с существующим индексом

```bash
codegraph explore 'PositionManifest AnalysisGeneration EstimatePublisher HybridExcelTrack ScreeningHandler'
codegraph callers -f AnalysisRepository.php getWindow
codegraph callers -f PreparedAnalysisQuery.php fetch
codegraph callers -f EstimateArithmeticVerifier.php computeUsnCompensationBase
codegraph callers -f EstimatePublisher.php estimates
codegraph callees -f PrepareStageDispatcher.php dispatch
codegraph callees -f WindowExtractionTask.php forRepair
codegraph callers StoredDocumentSlices
```

Для отрицательного вывода проверялись также точные имена и строки конфигурации, внедрение через конструкторы, контейнер, кодеки и строковые запуски процессов. Результат общего прогона PHPStan и ограничения окружения указаны в [сводке](README.md). Публичные методы, доступные через динамическое разрешение, нельзя считать мёртвыми только по отсутствию замечаний анализатора.

## 1. Выдача, запись окон и арифметика

### Обёртки репозитория

Основной файл — `app/Repositories/Procurement/Ai/AnalysisRepository.php`. Для `getWindow` и `launchPrepared` CodeGraph вернул по 0 callers. Для `preparedBacklog` и `storeWindowLocked` граф показывает только проверочный код. Поиск имён, включая строковые ссылки, в прикладном коде не выявил иных вызовов. Это даёт следующий порядок изменений.

1. Удалить `getWindow(ProcessUuid)` (587–593). Его чтение по одному ID восстанавливает окно без проверки входного рецепта. Рабочий путь `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:115` → `windowFor` (595–605) связывает ключ, run и recipe hash. Сохранить `windowsForRun` и `restoreWindow` (612–651), включая версии 1/2, проверку хеша и лимит окон.
2. Удалить `launchPrepared` в `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:227–233`. Ручная заявка уже получает кандидата в `app/Services/Procurement/Extraction/Orchestration/ManualDocumentAnalysis.php:264,289` → `launchPreparedCandidate` (236–257). Оставить повторную проверку при активации (302–315), reuse, actor, request ID и forceFresh.
3. Перевести оставшиеся проверки с `storeWindowLocked` (528–531) на `storeWindowsLocked($window->run, [$window])` (534–556). В рабочей ветке его уже вызывает `app/Repositories/Procurement/Ai/AnalysisPlanRepository.php:118,219`. У `storeWindowProgressLocked` (558–566) убрать аргумент `$checkpoint` и соответствующий именованный параметр из `app/Services/Procurement/Extraction/Pipeline/ChunkCommitter.php:150–152`. В теле используются только ID окна, состояние partial и инкремент версии. Оставить проверку транзакции и исключение для repair. Не менять `completeWindowLocked` (569–585), который дополнительно учитывает преждевременно завершённые окна.
4. Снять `preparedBacklog` (57–64) после переноса проверок на реальную выдачу. `AnalysisFeeder::reconcile` (85–130) → `preparedPages` (66–70) → `app/Repositories/Procurement/Ai/Execution/PreparedAnalysisQuery.php:86–112` → `rows` (138–165). У `fetch` (114–132) оставить выборку по обязательному versionId и includeAnalyzed, если подтверждены только два потребителя `preparedCandidate` и `rerunCandidate` (72–81). Сохранить в `rows` фильтр предыдущей страницы и курсор. Здесь CodeGraph показывает 0 callers для `fetch`, хотя исходник содержит три вызова через `preparedQuery()->fetch(...)`. Удаление самого метода по графу сломало бы ручные запуски.

**Приёмка.** Сравнить первую и последующую страницы при изменении приоритета между чтениями, получение уже разобранной версии только для rerun, отказ при изменении рецепта, сохранение partial и переход в complete после последнего действительного окна.

### Лишняя поверхность верификатора

В `app/Services/Procurement/Extraction/Verification/EstimateArithmeticVerifier.php:48–62` три псевдонима `ORDER_209_210_EFFECTIVE_DATE`, `BANNED_NR_TABLE_ITEMS_209_PR`, `BANNED_NR_COEFFS_209_PR` дублируют `app/Services/Procurement/Extraction/Verification/Regulations/RegulatoryAudit2026.php:16–22`. Ещё четыре константы `USN_DEFLATOR_2026`, `USN_EXEMPT_THRESHOLD_2026`, `USN_VAT_5_THRESHOLD_2026`, `USN_VAT_7_THRESHOLD_2026` встречаются в прикладном PHP только в объявлении. Вычислители напрямую обращаются к `RegulatoryAudit2026` в `app/Services/Procurement/Extraction/Verification/Arithmetic/PositionCostVerifier.php:191–194` и `app/Services/Procurement/Extraction/Verification/Arithmetic/NrSpVerifier.php:171`. Снять именно семь констант фасада. `VERSION` на строке 46 участвует в reuse и плане repair в `app/Services/Procurement/Extraction/AnalysisReuseService.php:96–101` и `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:52`.

Для следующих семи методов `codegraph callers -f EstimateArithmeticVerifier.php <имя>` показал только проверочные вызовы. В рабочем PHP нет вызовов через объект верификатора. После перевода потребителей на владельцев расчётов убрать блок 151–257 с документацией. Все пути таблицы относительно `app/Services/Procurement/Extraction/Verification/`.

| Метод фасада и строка | Владелец и особенности переноса |
|---|---|
| `detectWholeRubleMode` 157 | `Arithmetic/RoundingPolicy.php:29`, напрямую вызван в `verify` на 126 |
| `evaluateNrSpHypotheses` 173 | `Arithmetic/NrSpVerifier.php:30,206` |
| `computeUsnCompensationBase` 191 | `Tax/UsnCalculator.php:26`. Обёртка подставляет доли из настроек на 202–208. Передавать обе доли явно, как `Tax/UsnVerifier.php:61–71` |
| `computeUsnTaxCascade` 219 | `Tax/UsnCalculator.php:63` ← `Tax/UsnVerifier.php:137` |
| `recalculateTransitionalVat20To22` 231, `extractVatFromGross` 242 | `Tax/VatVerifier.php:503,517`. Сохранить вычислители при снятии фасада |
| `computeNmckVariance` 254 | `Regulations/NmckVerifier.php:18,43` |

Оставить `verifyAttached` (75), `resolveAuthoritativeGrandTotalFromRaw` (91), `verify` (99), `checkDualRoundingEquation` (274). Например, последнюю обёртку вызывают `rowHasUnitMultiplierMismatch` и `amountMatches` в `app/Services/Procurement/Extraction/Pipeline/ExtractionSemanticValidator.php:224,282`. Для приёмки нужны прежние суммы, точность, диагностика и repair targets при разных настройках долей и округления.

## 2. Лишняя работа при выборе схемы

**Скрининг.** `app/Services/Procurement/Extraction/Orchestration/AnalysisRecipeFactory.php:44–50` → `app/Services/Procurement/Screening/ScreeningContract.php:32–35` создаёт V2. В `app/Services/Procurement/Screening/ScreeningHandler.php:170,357` основная и вторая проверки идут через `taskForSnapshot` (53–62). `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:86,188–191` передаёт хеш в `restore` (65–92). `app/Services/Procurement/Screening/ScreeningStageCodec.php:133,226` восстанавливает JSON без хеша.

`candidateTasks` (97–105) немедленно создаёт четыре задачи и четыре экземпляра `ScreeningSemanticValidator`, даже при совпадении с первым V2. Схемы уже кешируются по классу (26–27, 111–123), задачи и валидаторы создаются заново. При первом совпадении три из четырёх экземпляров каждого вида не читаются. Это прямое доказательство лишних аллокаций. Доля V2 в истории неизвестна.

- Вернуть из `candidateTasks` ленивый iterable в прежнем порядке V2 → ScreeningResult → LegacyScreeningResult → LegacyOptionalFieldsScreeningResult. Либо обходить упорядоченный список классов и создавать задачу внутри цикла. Не кешировать prompt. Объединить проверку принятого типа на 80–88 и 129–140. Строгий неизвестный хеш при восстановлении обязан приводить к исключению, при `taskForSnapshot` к null. Без хеша оставить последовательный перебор до первого допустимого результата.
- `v1Task` (37–45) существует для проверок. Потребителей в приложении нет. Перевести проверки на `taskForSnapshot` с сохранённым v1-хешем до снятия метода. Все три старых DTO нужны при восстановлении. Проверить invalid JSON, совпадение с последним кандидатом и отсутствие подбора другой схемы при явном хеше. Отдельно проверить генерацию всех исторических схем, поскольку ленивое построение отложит ошибки их генерации.

**Окна.** `app/Services/Procurement/Extraction/Pipeline/WindowExtractionTask.php:27–56,81–110` содержит две одинаковые сборки с разными `TaskPurpose::Rows` и `TaskPurpose::Repair`. Вызовы идут из `EstimateExtractionHandler.php:158–163` в каталоге `app/Services/Procurement/Extraction/Orchestration/`, `app/Services/Procurement/Extraction/Orchestration/Repair/WindowRepairPlanner.php:94`, `app/Dto/Procurement/Ai/Extraction/ValidatedChunk.php:75` и `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1026,1035`.

1. Сохранить `for` и `forRepair` как типизированные входы к одному закрытому сборщику. Он получает цель ровно из этих входов. Сохранить сравнение класса диапазона, ожидаемых anchors, blank pages, арифметики и вычисление `allowEmptySubslice`.
2. Сейчас `schemaHash` (74–78) после генерации хранит только строку, затем строки 54/108 снова строят схему для выбранного типа. Хранить `CanonicalSchema` по классу, сравнивать её hash и использовать тот же объект в задаче. Максимум четыре типа по списку 59–64. Сохранить fallback 71 и отдельную проверку рассинхронизации в обработчике. Не подставлять произвольно схему из снапшота при неизвестном хеше.
3. Сравнить по каждому типу ответа V1/V2 с anchors и без них, целому и неполному окну, Rows и Repair. Хеш, prompt, disposition и отказ при drift должны совпасть. В прогретом процессе повторное создание схемы для того же класса не требуется.

## 3. Два пути подготовки документов

**Недостижимые обёртки.** `app/Services/Procurement/Document/PrepareHandler.php:202–225` отбрасывает неподдерживаемый формат, передаёт progress, recipeHash, инструменты, часы и фильтр в `app/Services/Procurement/Prepare/PrepareStageDispatcher.php:81–140`. Только этот класс в приложении принимает три специализированные стратегии. `resolve` (66–79) выбирает первую поддержку формата. На 100–137 каждая из трёх проверок `instanceof` заканчивается возвратом. Динамический вызов `execute` на 139 недостижим для всех трёх, хотя CodeGraph связывает его в том числе с `ArchivePrepareStrategy::execute`.

| Файл в `app/Services/Procurement/Prepare/Dispatcher/` | Снять после изменения контракта | Оставить |
|---|---|---|
| `ArchivePrepareStrategy.php` | `execute` 50–73 повторно читает checkpoint, берёт hash из progress | `executeArchive` 75, передача хеша из входа и продолжение по ordinal |
| `PdfPrepareStrategy.php` | `execute` 68–98 заново назначает setupDeadline, берёт hash из policy | `executePdf` 100, исходные deadlines и recipeHash |
| `SpreadsheetPrepareStrategy.php` | `execute` 57–66 не передаёт sheetFilter | `executeSpreadsheet` 68 с явным фильтром |

Порядок правки при исполнении. В `app/Services/Procurement/Prepare/StagePrepareStrategy.php:14–26` отделить выбор по `supports` от общего `execute`. Оставить типизированный контракт выполнения для обычных стратегий или сузить возвращаемый тип `resolve` до явного объединения. PHPStan должен доказать, что после трёх ранних возвратов метод доступен. Затем снять три обёртки и освободившиеся зависимости PDF (`$tools`, `$clock`, строки 57,59). Не удалять политику, хранилище и передачу инструментов из диспетчера. Проверить возобновление остановленного OCR, неизменность дедлайна, фильтра листов, хеша и индекса архива. Не заменять специализированные вызовы вызовом старого `execute` с усечёнными данными.

В `app/Services/Procurement/Prepare/DocumentFormatRegistry.php:20–44,49–62` убрать поле `result`, соответствующий параметр `entry` и явные значения для архивов. Единственный рабочий потребитель `forExtension` — `app/Services/Procurement/Prepare/DocumentFormatInspector.php:62,81,176–215` — читает только format, mimes и strategy. Сами кейсы `PreparationResult` нужны, например `app/Services/Procurement/Prepare/Strategies/ArchiveStrategy.php:71,127` возвращает Unprocessable либо ExpandedContainer.

**Общий конвертер.** В `app/Services/Procurement/Prepare/Dispatcher/WordPrepareStrategy.php:74–128` и `app/Services/Procurement/Prepare/Dispatcher/SpreadsheetPrepareStrategy.php:134–186` повторяется LibreOffice → проверка сигнатуры PDF → `extractAnchoredPages` → `publishString`. В частности, строки 86–121 и 144–179 совпадают. Вынести одну операцию со входным файлом, каталогом вывода, исходными wallDeadline и deadline, контекстом, резервами и форматом. Оставить до вызова проверку XML Word и фильтрацию листов таблиц. Сохранить `word_pdf` и `lo_out`, разные сообщения о битом PDF, метаданные `source_format` и `fallback_from`. Перенос расчёта wallDeadline таблиц со строк 79–80 к конвертации может незаметно продлить бюджет.

Матрица приёмки для обеих ветвей — реальный текст и страницы, не-PDF, исчерпание бюджета, отмена, ошибка LibreOffice, лимит ресурсов и ошибка очистки. Уложиться в прежнее различие `StageDeferred` на одну секунду, `StageBlocked(ConverterPolicyIncompatible)`, `StageSucceeded(UnprocessableDocumentResult)` и проброса исключения. Проверить тот же формат покрытия и метаданные.

**Синхронный импорт.** Не сносить каталог `Strategies/`. `app/Console/Commands/Procurement/Analyzers/Estimate/GoldImportCommand.php:40,87` → `app/Services/Procurement/Prepare/DocumentPreparer.php:32–54` → контейнер по `$evidence->strategy`. Потенциальное упрощение внутри `app/Services/Procurement/Prepare/NativeEstimateParser.php:102–125,238–261` — единое формирование preview, чисел и предупреждений GSFX после разбора XML или архива. Передавать уже закодированный JSON, entries и budget. Кодирование на 101 и 237 и очистка workspace на 262–264 различаются. Сравнить побайтно JSON и предупреждения обоих форматов.

## 4. Четыре прохода по окнам при первой успешной публикации

Условие подсчёта — публикация ранее неопубликованной сметы по обычным окнам, без выдачи дополнительной работы repair, без конфликта и повторов транзакции. Исключены native, hybrid 2a и сохранённый attached. Граф `callers` для `result`, `materialization` и `estimates` из `app/Services/Procurement/Extraction/Publication/EstimatePublisher.php` в каждом случае показал по два пути. Полный путь до `estimates` следующий.

| Фаза | Путь до `EstimatePublisher::estimates` |
|---|---|
| Исполнение, расчёт digest | `app/Services/Procurement/Extraction/Publication/EstimatePublicationHandler.php:31` → `result` (334, 383–389) |
| Исполнение, проверка полноты и возможности repair | Тот же обработчик, 33 → `app/Services/Procurement/Extraction/Publication/AssembledRepairPlanner.php:40–55` → `materialization` (118–137) → `canonicalDocuments` (247–277) → 252 |
| Запись, повторная проверка digest | `app/Repositories/Procurement/Ai/PublicationRepository.php:49–54` → `result` → 383 |
| Запись, проверка перед записью всей партии | Тот же репозиторий, 67, 78–94 → `materialization` → `canonicalDocuments` → 252 |

Каждый проход на 67–96 заново проверяет coverage, читает планы, вызывает `ChunkRepository::forWindow` для каждого окна и `ChunkStitcher::stitch` для каждого плана. При стабильном наборе из W окон и P планов это 4W вызовов чтения и 4P склеек только на этих ветвях. Это счёт вызовов методов, без предположений о количестве SQL-запросов. Повторный расчёт нужен между выполнением и записью. Внутри каждой фазы digest и документы можно получить из одного набора склеенных смет, если зафиксирована идентичность входа. Сейчас одинаковый вход на разных чтениях не гарантирован самим PHP.

**План.**

1. Начать с фазы исполнения. Выделить локальную сборку только для окон, которая получает один список `StitchedEstimate`. Вычислить digest по прежнему упорядоченному списку `payload()` и из тех же объектов получить документы для review. Передать их явно, без кеша в singleton или по одному run ID. Не сериализовать этот список в очередь. Сохранить `assertComplete` на всей партии до ранних выходов `review`, включая `repairKey` и отсутствие бюджета. Ошибки должны по-прежнему попасть в журнал и в `StageBlocked` на строках 34–56 обработчика.
2. Отдельно проверить, что все изменения принятого набора чанков и ревизий исключены блокировками при финализации. Только после этого свести две сборки внутри `storeResult` к одной **новой** сборке. Сравнить digest с переданным результатом до записи. Сохранить проверки головы и generation, отказ при различии digest уже опубликованной версии, `scheduleLocked` до записи, `ready`, подстановку procurement/platform и условие активации. Если защиту от конкурентной ревизии доказать нельзя, оставить два прохода в транзакции. Тогда целевой результат составит три прохода.
3. Не менять формулы digest остальных треков (334–382), native staging (104–115), запрет чтения S3 внутри транзакции и отдельную пересборку с pageOrder. Не перемещать в транзакцию сетевые запросы. Не кэшировать результат за пределами попытки.

**Приёмка.** На одной и нескольких сметах сравнить digest, заголовки и строки, diagnostics, предупреждения о полноте и successor. Пропуск в последнем листе должен дать ноль записей. Изменение чанка между фазами обязано приводить к конфликту, повтор завершённой публикации с тем же digest не пишет сметы повторно. Посчитать вызовы forWindow и stitch и пиковую память. При расхождении хешей, росте памяти сверх бюджета или потере проверки откатить соответствующую фазу отдельно.

## 5. Изолированные компоненты и внешние контракты

### Алгоритмы без прикладного вызова

Для обоих классов CodeGraph даёт ровно один узел-потребитель вне рабочего кода. В рабочем PHP, bootstrap, CLI, routes, config и scripts имена встречаются только в собственных объявлениях. Не найдено регистрации через провайдеры, интерфейсы или имена классов в конфигурации.

- `app/Services/Procurement/Screening/DeterministicPreScreener.php:14–117` содержит две таблицы маркеров и `evaluate` (55–116), возвращающий skip_llm и тип. В `app/Services/Procurement/Screening/ScreeningHandler.php:127–170,212,249` решение опирается на сохранённый progress, политику, контракт и `screeningReceipt`. Первичный исход задаёт `app/Services/Procurement/Screening/ScreeningPolicy.php:26–41`. Правила из изолированного класса не участвуют в пропуске платного вызова. Заявление комментария о полноте распознавания не проверено. Не подключать эвристику ради устранения мёртвого кода.
- `app/Services/Procurement/Extraction/Eval/EstimateBenchmarkEvaluator.php:13–93`, `compare` (28–75) и `normalizeMoneyList` (81–92). Вложенные циклы 39–50 сверяют мультимножества сумм. Удаление не ускорит действующий процесс, поскольку входа в вычисление не найдено. Результат не участвует в обязательной проверке полноты на `EstimatePublisher.php:118–137`.

Если это действующие исследовательские эталоны, перенести их к соответствующему офлайн-сценарию без зависимости рабочего приложения. Иначе убрать файлы целиком после подтверждения покрытия действующего маршрута скрининга и проверки полноты. Не убирать проверочные сценарии только ради отрицательного diff.

### Биллинг и репозиторий DirectBatch

`app/Services/Procurement/Extraction/Batch/DirectBatchBillingService.php:16–131` → `app/Repositories/Procurement/Ai/Batch/DirectBatchBillingRepository.php:16–234` → `app/Dto/Procurement/Ai/Batch/DirectBatchBillingSummary.php:10–19`. Единственный вход графа к сервису вне рабочего приложения. У репозитория граф показывает импорт и конструктор сервиса, у DTO текстовый поиск даёт только эту пару и объявление. `recordConfirmedSpend` (33–99) валидирует и нормализует подтверждение → `insertConfirmationIdempotent` (18–125) пишет `prc_llm_billing_confirmations` с защитой по fingerprint. `summarizeForAccount` (101–130 → 127–233) раздельно сверяет резервы, оценку и подтверждённые расходы. Внешний импорт или операторский вызов через контейнер этим анализом не исключён.

Сначала установить владельца импорта, наличие внешнего чтения DTO и воспроизводимость исторического отчёта. Если они отсутствуют, убрать сервис, затем изолированный репозиторий, DTO только после сверки внешнего контракта. Таблицу и историю не трогать. При наличии потребителя сохранить раздельные суммы, идемпотентность и валюту, не приписывать подписке стоимость API. Не считать текущую оценку потребления заменой подтверждённого счёта.

Дополнительно в `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php` два метода имеют только проверочные входы. `findActiveItemForWork` (505–519) ищет waiting/woken, `isBatchUnresolvedForReconcile` (961–978) учитывает состояние партии, финансовое состояние и recovery deadline. Оба кандидаты на снятие API после проверки внешнего reconciler. Второй не удалять до доказательства, что проверка реального пути сверки защищает незавершённые резервы. Запросы к данным при аудите не выполнялись.

**Контрпример с внешним вызовом.** Сохранить `app/Services/Procurement/Extraction/Provider/ProcessLlmIncidentGateway.php:81–168`. `app/Providers/ControLlmServiceProvider.php:109` связывает его с `LlmIncidentGateway`. В установленном `vendor/axiomasoft/controllm-core/src/Application/` прямые вызовы идут из `Routing/FailureDispositionHandler.php:238,466`, `Billing/ProviderBillingSyncService.php:331` и `Actions/ActivateLlmAccountAction.php:40`. Отсутствие прямого вызывающего метода в app не даёт оснований снимать управление паузами.

### Устаревшие параметры и две команды конвертации

В `config/ai.php:149–157` и `.env.example:178–186` девять кандидатов под `ai.extraction` — `windowed_enabled`, `row_range_size`, `min_row_range_size`, `checkpoint_ranges`, `checkpoint_seconds`, `max_estimates_per_document`, `window_pages`, `window_overlap_pages`, `totals_tail_pages`. Поиск полных ключей, имён переменных окружения, отдельных полей и чтения группы не нашёл потребления этих значений в прикладном контуре. Одноимённое поле `app/Settings/EstimateParsingSettings.php:44,103` существует отдельно от конфига.

- На пути `AnalysisFeeder::planRun` (259–275, 291–299) берётся `api_window_pages` от 3 до 8 с fallback 8 при MissingSettings, overlap равен 1. `app/Services/Procurement/Extraction/Pipeline/WindowPlanner.php:21–66,72–114` использует coverage, а для позиций — бюджет токенов, границы секции, наличие ресурсов и лимит anchors. В этом коде потолок 30 при заданном бюджете, иначе 20, при признаке ресурсов ёмкость снижается до 15. Поднимать его до предела ADR 0011 в рамках упрощения не нужно.
- Комментарий `config/ai.php:141–143` упоминает offline eval. До снятия проверить внешние сценарии, динамический доступ к массиву и перечни экспортируемых переменных. Удалять только подтверждённые девять ключей вместе с устаревшими примерами. Оставить `rounding_tolerance` и `coefficient_tolerance` (147–148), которые входят в `ExtractionSemanticValidator.php:49–51`. Сравнить рецепт и план окон при изменении старых переменных в изолированном окружении.
- `app/Console/Commands/Procurement/ConvertXlsxToPdfCommand.php:18–40` и `app/Console/Commands/Procurement/ParseGsfxCommand.php:13–30` имеют по 0 callers. Обе команды документированы в `docs/dev/commands.md:107`. Прямого внутреннего запуска по строкам `procurement:convert-xlsx-to-pdf` и `procurement:parse-gsfx` не найдено. `app/Services/Procurement/Prepare/Strategies/SpreadsheetStrategy.php:277–303` запускает `SpreadsheetPdfConverter::convertFile` (`app/Services/Procurement/Prepare/Tools/SpreadsheetPdfConverter.php:15`) через IsolatedPhpRunner. GSFX обрабатывается строковым вызовом `GsfxStrategy::runSubprocess` (238–250) из `app/Services/Procurement/Prepare/Strategies/GsfxStrategy.php:203` и `app/Services/Procurement/Prepare/NativeEstimateParser.php:212`. Эти методы действуют даже без обычного ребра графа.

Уточнить использование Artisan вне репозитория. При отсутствии потребителей снять только оболочки CLI и актуализировать описание в `config/ai.php:59–62` и документации. Если CLI нужен, сохранить аргументы, коды возврата и сериализацию. `ParseGsfxCommand` кодирует DTO напрямую, subprocess вызывает `encodePlain`. Побайтовое равенство не установлено.

## 6. Условия удаления старой обработки вложений

**Почему текущий запуск обходится без Legacy.** `config/ai.php:173–176` → `app/Services/Procurement/Contracts/DocumentAnalyzerRegistry.php:31–57,95–100` пропускает только SupportsAnalysisPipeline с hasExtraction. Из двух перечисленных анализаторов `app/Services/Procurement/Analyzers/TechSpec/TechSpecAnalyzer.php:22` реализует только DocumentAnalyzer, `app/Services/Procurement/Analyzers/Estimate/Core/EstimateAnalyzer.php:46–73,103–106` возвращает true для `usesWindowPlan`. Поэтому создание `DocumentExtractionInput` в `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:243–247` недостижимо именно в этой конфигурации. Далее идут публикация native/hybrid либо окна (248–307). Режим передачи AgentHub сам по себе не доказывает старый маршрут. `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:728–741` выбирает WindowedStructured для рецепта без поддержки прежних вложений.

**Почему очистка очереди недостаточна.** `app/Dto/Procurement/Ai/Execution/AnalysisRecipe.php:20–26,53–57` оставляет `attached-estimate/1`, `estimate-pages/1` и `estimate-pages/2` совместимыми с прежними входами. `estimate-positions/3` сюда не входит. Есть два отдельных источника работ.

1. `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php:128–141` восстанавливает вход по наличию window_key, затем slice_index, иначе целый документ. `app/Services/Procurement/Extraction/Orchestration/AnalysisStageRouter.php:30–49` → `EstimateAnalyzer::handler` → `EstimateExtractionHandler::execute` (89–95) → `AttachedWorkRecovery::execute` (76, 105–107). Последний проверяет совместимость рецепта, хеш, режим и провайдера.
2. `AssembledRepairPlanner::review` (68–93) → `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:28–46` восстанавливает даже **succeeded** срез с `slice_index`. `PublicationRepository.php:60–63` → `scheduleLocked` (59–86) кодирует исходный вход, добавляет repair_key и декодирует его снова. Поэтому ноль незавершённых extraction в один момент не исключает новой старой работы.

| Область в `app/Services/Procurement/Extraction/` | Вход и роль | Строк в файле |
|---|---|---:|
| `Legacy/AttachedWorkRecovery.php:61,76,186–222,394–428,561,615–618` | Загрузка, обработка квитанции, повтор и восстановление результата | 722 |
| `Provider/LegacyAttachmentTransport.php:71,119,254,355` | upload, uploadSlice, submit, maybeUploadReferenceBundle | 507 |
| `Legacy/AuthorizedRepairMerger.php:18,86–145` | `mergeAuthorizedRepairTargets` → `merge`, ограничение разрешённой области | 202 |
| `Legacy/RepairSectionIndex.php:17,58,78,107` | Построение и нормализация ключей секций для merger | 111 |
| `Legacy/StoredDocumentSlices.php:44,195–257,323` | `restore`, проверка идентичности смет и объединение срезов | 469 |

**План снятия, отдельно от обычных упрощений.**

1. В будущей фазе исполнения сделать инвентаризацию без записи. По `prc_process_work` выделить extraction с analysis_run_id без window_key, отдельно целые документы и slice_index, повторы с repair_key, recoverable/paused/failed и succeeded с доступной публикацией или исправлением. Сопоставить версии рецепта, незакрытые вызовы, квитанции, checkpoint, отложенные доставки и возможность повторной публикации. Проверить фактический состав реестра с учётом config cache. Без этих данных удаление заблокировано.
2. Сначала исключить новые источники таких работ, включая создание repair старых срезов, после завершения или штатного урегулирования всех остающихся сценариев. Не перекодировать старый вход в фиктивное окно. Если остаётся хотя бы один допустимый повтор или внешний анализатор без окон, сохранить соответствующий маршрут. На период совместимости версий обеспечить чтение старых payload при откате.
3. При доказанном отсутствии исполняемых входов снять внедрение и ветку `EstimateExtractionHandler.php:81,91–93`, затем recovery, транспорт, merger и index. Отдельно проверить `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:145,259,276` и `app/Services/Procurement/Extraction/Pipeline/ChunkCommitter.php:44,158–169`. После закрытия записи срезов снять `storeLocked` и `storeRepairedSlice` в `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:38,135,191,222`, затем `StoredDocumentSlices`. Не удалять таблицы, историю, декодеры и пути чтения автоматически.
4. Сохранить получение результата из `prc_analysis_document_results` и ревизии `attached_repair_revision` через `AnalysisDocumentResultRepository::get` (290–300) → `EstimatePublisher.php:279–330,367–382`. Сравнить digest, provenance и возможность чтения исторических документов. Сохранить `app/Services/Procurement/Extraction/Orchestration/AttachedEstimateContract.php`, поскольку его схема используется также в `app/Services/Procurement/Extraction/Tracks/NativeEstimateTrack.php:235`.
5. Не удалять `TaskPurpose::AttachedFull` (`app/Enums/Procurement/Ai/TaskPurpose.php:16,40`) одновременно с транспортом без инвентаризации сериализованных значений. В `LegacyAttachmentTransport.php:291–313` и `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:607–630` есть совместимость с прежним логическим ключом без taskPurpose. У общей генерации она действует отдельно от загрузки вложений. В частности, `operation` (357–375) для позиционного плана заполняет пропущенный taskPurpose значением цели. Для случаев «только старый», «только новый», «оба», «ни одного» сохранить выбор прежнего ключа только при отсутствии нового и наличии старого. Иначе возможны новая цепочка запросов и повторная оплата.

**События.** Самостоятельного мёртвого события в этом маршруте не подтверждено. Например, `validation_blocked` остаётся у `ScreeningHandler.php:299–314` и `EstimatePublicationHandler.php:34–44` даже после снятия двух мест записи в `AttachedWorkRecovery.php:356,491`. Это поле журнала попыток. `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:71–112,197–212,418` принимает, записывает и читает имя события как строку. Отсутствие класса-listener не доказывает отсутствия потребителя.

**Граница приёмки.** До и после каждого изменения сравнить в изоляции те же сохранённые payload, публикационные хеши, количество внешних отправок на подменённом транспорте и отсутствие дублей при повторе. Для актуальных смет остаются обязательными только exact, максимум 40 логических позиций на вызов, добор пропусков без повторения принятых интервалов, отсутствие полной книги в rows и repair. При расхождении вернуть последнюю снятую ветку до развёртывания. Не исправлять историю прямым SQL.

## Вопросы Opus 5.5 High

1. Есть ли внешний потребитель двух служебных команд, девяти параметров офлайн-анализа, отчёта DirectBatch или публичных методов верификатора через контейнер, reflection либо экспортируемый пакет? Какие из них остаются поддерживаемым API?
2. Достаточны ли текущие блокировки run и окна для одной сборки digest и документов в фазе записи при конкурирующем repair? Если доказательства нет, ограничить изменение фазой исполнения.
3. Какие старые снимки и квитанции можно повторно исполнить после восстановления из резервной копии? Какое событие завершает поддержку генерации по срезам, сохраняя публикацию и чтение истории?
4. Требуется ли контракт `usesWindowPlan() === false` для загружаемых извне анализаторов? Если да, как отделить их документный вход от старого режима смет?
5. Должны ли два изолированных алгоритма остаться офлайн-эталонами? Для предварительного отсева отдельно требуется доказательство полноты на размеченных документах до любого включения.
