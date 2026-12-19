# Wave 5. Сквозной аудит дублирования backend Agelto

**Срез от 19 декабря 2026 года** · HEAD `c738b541a39cd1f5a01cdd4a8840c7d994bd71b4` · проект решения для Opus 5.5 High. Реализация и переключение процессов в эту работу не входят.

**Рекомендация — начать с F01–F04.** На 657 строках можно сэкономить ориентировочно **402 LOC**, чуть больше половины основного прогноза. F01 объединяет фильтрацию ключей в 17 файлах, F02 — чтение параметров в шести командах. F03 и F04 показывают, что дают включённые в общую выборку платформенные адаптеры. При переносе оставить строгую валидацию и политику повторов у владельцев данных.

| Решение | Семейств | Файлов в группе | Измерено, LOC | Общая реализация H | Остаток у потребителей C | После | Чистая экономия |
|---|---:|---:|---:|---:|---:|---:|---:|
| Основной план | 16 | 53 | 1 792 | 691 | 316 | 1 007 | **785** |
| Только после отдельного доказательства | 6 | 15 | 539 | 271 | 81 | 352 | **187** |
| Всего при выполнении условий | 22 | 68 | 2 331 | 962 | 397 | 1 359 | **972** |
| Сохранить раздельными | 13 | 38 | 1 374 | — | — | 1 374 | **0** |

Всего рассмотрено **35 семейств, 220 непересекающихся диапазонов в 103 уникальных файлах**. Файл может участвовать разными частями в нескольких группах. Прогноз охватывает только указанные диапазоны и дополнительную стоимость замены. Поиск не даёт верхней границы всей возможной экономии в проекте.

## Единый порядок по отдаче

Показатель ROI здесь измеряет ожидаемую экономию строк на день с поправкой на риск. `N = L − H − C`, `ROI = N / (D × R)`. L — физические строки в столбце HEAD, H — новые общие тела с объявлениями, импортами и документацией, C — оставшаяся логика, делегаты, новые вызовы и чистый прирост строк в других местах. Замена вызова строка в строку за пределами диапазона добавляет ноль. D — оценка инженерных дней с проверкой на изолированном стенде. R равен 1 в основном плане, 2 при дополнительном условии. Для решения «оставить» переноса нет и эффект равен нулю. При равной отдаче сначала большее N, затем больший охват.

Это модель для выбора порядка работ. Измерена только L. H, C, дни и коэффициенты — экспертные допущения до реализации. Если в основном плане фактический размер замены отличается на ±20%, экономия составит примерно **584–986 LOC**. Этот диапазон показывает чувствительность расчёта к одному допущению. В N не входят новые тесты, документы, изменения данных или гипотетическое ускорение.

| ID | Семейство | Решение | HEAD L | H + C | После | Минус LOC | D | ROI |
|---|---|---|---:|---:|---:|---:|---:|---:|
| F01 | Ключи строкового типа и чтение JSON | План | 292 | 38 + 48 | 86 | 206 | 2 | 103,0 |
| F02 | Строковые опции команд оценки и корпуса | План | 108 | 30 + 9 | 39 | 69 | 1 | 69,0 |
| F03 | Выбор DOM-узлов в ЕИС | План | 75 | 16 + 2 | 18 | 57 | 1 | 57,0 |
| F04 | Потоковый автомат CSV в двух контурах | План | 182 | 106 + 6 | 112 | 70 | 2 | 35,0 |
| F05 | Диагностика валидации смет в Rust | План | 124 | 14 + 77 | 91 | 33 | 1 | 33,0 |
| F06 | Выбор частей XLSX и события XML в Rust | План | 137 | 27 + 59 | 86 | 51 | 2 | 25,5 |
| F07 | Поиск SmartTargetResolver и учётной записи | План | 54 | 22 + 7 | 29 | 25 | 1 | 25,0 |
| F08 | Сбой работы, последний вызов и попытка в SQL | План | 117 | 58 + 12 | 70 | 47 | 2 | 23,5 |
| F09 | Построение строк для арифметической проверки | План | 133 | 79 + 9 | 88 | 45 | 2 | 22,5 |
| F10 | Нормализация и проверки четырёх DTO screening | План | 107 | 43 + 19 | 62 | 45 | 2 | 22,5 |
| F11 | Каталоги целей и конфликты лимитов origin | План | 132 | 78 + 18 | 96 | 36 | 2 | 18,0 |
| F12 | Вырезание страниц для screening и extraction | План | 67 | 36 + 14 | 50 | 17 | 1 | 17,0 |
| F13 | Запись неизвестного исхода AgentHub | План | 78 | 29 + 18 | 47 | 31 | 2 | 15,5 |
| F14 | Лексическая нормализация абсолютного пути | План | 50 | 33 + 2 | 35 | 15 | 1 | 15,0 |
| F15 | Хеш потока запроса в eval и AgentHub | План | 50 | 33 + 2 | 35 | 15 | 1 | 15,0 |
| F16 | GSFX и сериализация нативного разбора | Условно | 219 | 112 + 24 | 136 | 83 | 3 | 13,8 |
| F17 | Извлечение записей RAR, 7z и ZIP | Условно | 125 | 60 + 13 | 73 | 52 | 2 | 13,0 |
| F18 | Проверка и сохранение PDF после конвертации | План | 86 | 49 + 14 | 63 | 23 | 2 | 11,5 |
| F19 | Проверка версии и наличия checkpoint v1 | Условно | 40 | 9 + 13 | 22 | 18 | 1 | 9,0 |
| F20 | Перечисление когорт в admission | Условно | 44 | 23 + 4 | 27 | 17 | 1 | 8,5 |
| F21 | Доставка уведомлений Rust | Условно | 38 | 19 + 9 | 28 | 10 | 1 | 5,0 |
| F22 | Назначение операции и режим восстановления | Условно | 73 | 48 + 18 | 66 | 7 | 2 | 1,8 |
| F23 | Создание первичной и повторной работы | Оставить | 168 | — | 168 | 0 | — | 0,0 |
| F24 | Резервный маршрут и расчёт попыток | Оставить | 145 | — | 145 | 0 | — | 0,0 |
| F25 | Копирование PDF для загрузки провайдеру | Оставить | 143 | — | 143 | 0 | — | 0,0 |
| F26 | Курсоры кандидатов в Cleanup и recovery | Оставить | 138 | — | 138 | 0 | — | 0,0 |
| F27 | Захват и очистка outbox | Оставить | 135 | — | 135 | 0 | — | 0,0 |
| F28 | Проверка владельца при резервировании и отправке | Оставить | 132 | — | 132 | 0 | — | 0,0 |
| F29 | Обёртка LedgerRow вокруг SqlRow | Оставить | 97 | — | 97 | 0 | — | 0,0 |
| F30 | Отмена DirectBatch до отправки | Оставить | 90 | — | 90 | 0 | — | 0,0 |
| F31 | Выпуск смет и пороги Ops | Оставить | 90 | — | 90 | 0 | — | 0,0 |
| F32 | Переход deferred → ready и пробуждение очереди | Оставить | 87 | — | 87 | 0 | — | 0,0 |
| F33 | Версии удержаний в Ops, диагностике и recovery | Оставить | 59 | — | 59 | 0 | — | 0,0 |
| F34 | Границы задержек и повторов | Оставить | 46 | — | 46 | 0 | — | 0,0 |
| F35 | Два режима готовности при ротации Rust | Оставить | 44 | — | 44 | 0 | — | 0,0 |

## Охват и воспроизведение

CodeGraph использован до текстового поиска. В графе проверены, в частности, WorkFeeder, AdmissionSnapshot, CleanupPipeline, пары CSV, потребители VerifiableEstimate, каталоги целей, три репозитория анализа, recovery, AgentHub и XML-парсеры. Номера строк и состав кода сверены с Git. В частности, снятый в Wave 4 код сериализации outcome, уже объединённые участки и удалённые настройки не попадают в прогноз повторно.

**Единый корпус** собран из отслеживаемых файлов `app`, `bootstrap`, `config`, `routes`, `database`, `scripts`, `tools`, `artisan` и `public/index.php`. Отобраны 2 157 файлов PHP, 15 Rust, 8 Python, 1 SQL, 3 shell-скрипта и точка входа artisan. Исключены каталоги Filament на любой глубине, tests, включая Rust integration, и встроенные Rust-тесты. Из `validate.rs` отдельно исключены строки 136–139 под cfg(test). Содержимое тестов не участвовало в поиске клонов. Пути и имена тестов использованы только для будущей приёмки. Не учитываются UI, ресурсы, инфраструктура сборки, сторонние библиотеки, сгенерированные файлы сборки. Однотипные CRUD, декларации конфигурации, исторические миграции и данные сидеров не предлагались к переносу.

| Область | Файлов | Физические строки |
|---|---:|---:|
| `app/Services/Procurement/` | 675 | 119 780 |
| `app/Repositories/Procurement/` | 184 | 33 878 |
| `app/Dto/Procurement/` | 413 | 19 356 |
| `app/Services/Ops/` | 29 | 1 869 |
| `app/Services/Cleanup/` | 22 | 1 033 |
| `app/Support/` | 31 | 2 456 |
| Остальной `app/` | 576 | 41 824 |
| `tools/estimates-kit/src/` | 5 | 5 986 |
| `tools/agelto-supervisor/src/` | 10 | 3 031 |
| Остальной корпус за пределами app и двух crates | 240 | 19 079 |
| **Всего** | **2 185** | **248 292** |

1. Для повторного среза закрепить SHA. Получить список через `git ls-tree -r --name-only <SHA>`, исходники через `git show <SHA>:<путь>`. При смене SHA сопоставить фрагменты по символам и пересчитать диапазоны. Считать физические строки включительно, с пустыми строками между блоками, комментариями и сигнатурами, только если они входят в интервал. Строка из одной цифры в таблице означает диапазон длины 1.
2. По всему корпусу сравнить последовательности из шести значимых строк, продлевая совпадение до первого различия. Отбросить пустые строки, строки-комментарии, импорты, декларации пространств имён и короткие структурные разделители. Сравнить сначала без пробельных отличий, затем с заменой строковых литералов, чисел и имён переменных маркерами. Для коротких блоков Rust дополнительно использовать четыре строки. Совпадение сигнатур само по себе не доказывает одинаковое поведение.
3. В PHP границы заданы AST через локальный `nikic/php-parser`. Разобрано 2 157 файлов с расширением `.php`, найдено 7 346 методов с непустым телом. Сопоставить нормализованные тела и пересечения множеств последовательностей длины семь токенов. Для длинных методов ориентир отбора — более 30 общих последовательностей и более 42% меньшего множества, очень частые последовательности с 60 и более вхождениями исключить. Это дополнительный поиск, короткие функции учтены отдельно.
4. Дополнить выдачу `rg` по `json_decode`, `SKIP LOCKED`, `exactMembership`, `new StageDeferred`, `new ProviderRecoveryPlan`, `new TransitionData`, `ValidationIssue` и `read_event_into`. В app встречается `json_decode(` в 125 файлах и `SKIP LOCKED` в 14 файлах после отбрасывания строк, начинающихся с комментария. Это ориентиры поиска, не число взаимозаменяемых реализаций. Сверить каждый результат по условиям входа, побочным эффектам, сортировке, версиям и типам ошибок.
5. Для итоговой ведомости развернуть каждую пару начало–конец в множество `(путь, номер строки)`. Проверить принадлежность символу, отсутствие пересечений и сумму по файлу, затем по семейству. В ведомости 3 705 строк вместе с сохранёнными вариантами. Одинаковый файл в разных семействах не означает повторного учёта. После реализации сверить N с `git diff --numstat` для производственных исходников, включая новые файлы и удалённые импорты.

## Границы переиспользования

| Пересечение | Что можно объединить | Где заканчивается общий контракт |
|---|---|---|
| DTO, eval, screening, состояние провайдера | F01 сохраняет ключи, F10 нормализует поля | F19 требует закрытую схему. Терпимое чтение не должно превращать испорченный checkpoint в начальный |
| Платформа, парсинг, оценка | F03–F04 выбирают узлы и читают записи, F09 строит строку верификации | Семантика заголовка, якорь и обязательность позиций остаются у соответствующей стадии |
| SQL и наблюдаемость | F08 объединяет свидетельства сбоя, F20 перечисляет когорты | F26–F29 и F31–F33 разделяют модели времени, идентичность владельца, видимость hold и обязанности доставки |
| Загрузка, подготовка, извлечение и Cleanup | F12, F14–F18 переиспользуют операции с байтами и файлами | Владение процессом, выбор повторной попытки и возврат зарезервированных байтов не переносятся в файловую утилиту |
| AgentHub, DirectBatch, Ops и supervisor | F07, F13, F21–F22 ограничены получением зависимости, диагностикой и чистой сборкой | F24, F27–F28, F30, F32, F34–F35 сохраняют независимые правила отправки, ожидания и восстановления |
| PHP и Rust | Совместные эталонные данные для F05, F06 и F09 | Сохранить два независимых бинарника, без общей библиотеки или сетевого сервиса для нескольких локальных функций |

## Ведомость по семействам

Пути указаны от корня репозитория. В PHP имя класса совпадает с именем файла, в колонке символов указаны члены этого класса. Диапазон может описывать только повторяемую часть метода. В Rust указана функция. Строка «Прогон» перечисляет существующие файлы для проверки. Перечисленные сценарии следует добавить, если подходящей проверки нет. Выполнение тестов и измерение производительности в этот статический аудит не входили.

### F01. Ключи строкового типа и чтение JSON

**Основной план** · 292 − (38 + 48) = **206 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Dto/Procurement/Ai/Screening/StoredScreeningResult.php` | `stringKeyed` 163–173 | 11 |
| `app/Services/Procurement/Analyzers/Estimate/Eval/EstimateDiffReport.php` | `stringKeyedArray` 335–346 | 12 |
| `app/Services/Procurement/Analyzers/Estimate/Eval/LiveEvalPredictionGateway.php` | `stringKeyedMap` 311–321 | 11 |
| `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php` | `toStringKeyedArray` 624–634 | 11 |
| `app/Services/Procurement/Extraction/Orchestration/WireToCanonicalHydrator.php` | `stringKeyed` 535–545 | 11 |
| `app/Services/Procurement/Fixture/FixtureCaseResolver.php` | `stringKeyedArray` 147–158 | 12 |
| `app/Services/Procurement/Fixture/GoldExampleImporter.php` | `stringKeyedArray` 68–79 | 12 |
| `app/Services/Procurement/Gold/GoldDocumentReader.php` | `stringKeyedArray` 80–91 | 12 |
| `app/Services/Procurement/Gold/GoldValidator.php` | `stringKeyedArray` 94–105 | 12 |
| `app/Services/Procurement/Extraction/Tracks/TrackMetadata.php` | `decodeJsonObject` 12–25<br>`toStringMap` 30–44 | 29 |
| `app/Services/Procurement/Screening/ScreeningPreviewBuilder.php` | `stringKeyMap` 948–962<br>`decodeJsonObject` 1006–1030 | 40 |
| `app/Dto/Procurement/Ai/Screening/PrepareRoutingMetrics.php` | `decodeJson` 295–319 | 25 |
| `app/Services/Procurement/Extraction/Orchestration/SmartAnalysisTargetSelector.php` | `decodeJson` 264–288 | 25 |
| `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php` | `decodeJsonMap` 1150–1186 | 37 |
| `app/Repositories/Procurement/Ai/VerificationContextBuilder.php` | `decodeJsonArray` 339–350 | 12 |
| `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php` | `callState` 1880–1891 | 12 |
| `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php` | `readSettingsArray` 405–412 | 8 |

Добавить в `app/Support/Json/StringKeyMap.php` две чистые функции. `from(mixed): array` возвращает `array<string,mixed>` только с уже строковыми ключами верхнего уровня. `decodeOrEmpty(?string): array` вызывает `json_decode` в ассоциативном режиме с `JSON_THROW_ON_ERROR` и ловит только `JsonException`. Первые девять одинаковых по структуре фильтров заменить прямым вызовом. Для публичных методов `TrackMetadata` оставить тонкие делегаты. В `GoldenEvalGateService` разворачивать Collection через `all()` до выбора ветви, массив не кодировать повторно.

**Инварианты** `VerificationContextBuilder` и `AgentHubAsyncGeneration` сохраняют свой `json_decode` без флага, включая эффект на `json_last_error()`. Меняется только фильтрация. В `ReaskPolicy` сохранить перехват исключений настроек. Сохранять порядок, null, вложенные числовые ключи и текущую трактовку PHP-ключей. Строгие границы `app/Dto/Procurement/Crawler/RecoveryScope.php` (`stringKeyedArray` 103–116, бросает исключение), F19 и сырые JSON-поля остаются самостоятельными.

**Регрессия** Сравнить старую и новую выборку на строках `null`, `[]`, битом UTF-8, обрезанном JSON, объекте с ключами `0`, `01`, `-2` и вложенным списком, а также на смешанной Collection. Проверить идентичные routing tier, preview и `recovery_attempts` после чтения состояния. Неверный ключ фильтра восстановления обязан по-прежнему прерывать разбор.

**Прогон** `tests/Unit/Procurement/Screening/StoredScreeningResultTest.php`, `tests/Unit/Procurement/Screening/ScreeningPreviewBuilderTest.php`, `tests/Feature/Procurement/Evaluation/GoldenEvalGateTest.php`, `tests/Feature/Procurement/Evaluation/Gold/GoldValidatorTest.php`, `tests/Unit/Procurement/Evaluation/Gold/GoldDocumentReaderTest.php`, `tests/Unit/Procurement/Acquisition/Runtime/RecoveryScopeTest.php`.

**Откат** При потере ключа, смене класса ошибки или маршрута вернуть локальные методы вместе с местами вызова. Существующие JSON и состояния вызовов не переписывать.

### F02. Строковые опции команд оценки и корпуса

**Основной план** · 108 − (30 + 9) = **69 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Console/Commands/Procurement/Analyzers/Estimate/FixturesManifestCommand.php` | `manifestPath` 101–110<br>`configString` 117–126 | 20 |
| `app/Console/Commands/Procurement/Analyzers/Estimate/FixturesVerifyCommand.php` | `manifestPath` 95–110<br>`fixturesDisk` 112–121 | 26 |
| `app/Console/Commands/Procurement/Analyzers/Estimate/FixturesImportCommand.php` | `pathOptionOrConfig` 96–111 | 16 |
| `app/Console/Commands/Procurement/Analyzers/Estimate/GoldBuildCommand.php` | `optionOrConfigString` 162–171<br>`configString` 173–182 | 20 |
| `app/Console/Commands/Procurement/Analyzers/Estimate/GoldImportCommand.php` | `configString` 140–149 | 10 |
| `app/Console/Commands/Procurement/Analyzers/Estimate/DatasetExportCommand.php` | `disk` 117–132 | 16 |

В пространстве команд оценки добавить локальный `EstimateCommandOptions` с `configured(string $key, ?string $default = null)` и `optionOrConfigured(mixed $value, string $key)`. Передавать результат `option()`. Чтение конфигурации отложить до отсутствия пригодного значения. Однострочные приватные обёртки без самостоятельной логики свернуть на местах. Не переносить зависимость от Artisan в Support.

**Инварианты** `'0'` и пробелы принимаются, пустая строка и нестроковая опция ведут к конфигу. В `GoldBuildCommand` сохранить резерв `512M` и восстановление лимита памяти. Для пустого или нестрокового конфига нужен `UnexpectedValueException` со старым текстом и ключом. `app/Support/Config/TypedConfig.php`, `nonEmptyString` 43–52, выдаёт `LogicException` с другим сообщением. Не менять глобальный контракт ради CLI.

**Регрессия** Для всех шести команд проверить приоритет опции над заведомо неверным конфигом, отсутствующую опцию, пустое значение, отсутствующий ключ с default и явно заданный null. Сравнить диск экспорта `acquisition.raw_disk` с диском фикстур `ai.fixtures.disk`, пути, код выхода и stderr. Использовать временное хранилище.

**Прогон** `tests/Feature/Procurement/Evaluation/FixtureManifestTest.php`, `tests/Feature/Procurement/Evaluation/FixtureVerifyTest.php`, `tests/Feature/Procurement/Evaluation/FixtureImportTest.php`, `tests/Feature/Procurement/Evaluation/GoldBuildTest.php`, `tests/Feature/Procurement/Evaluation/GoldImportTest.php`, `tests/Feature/Procurement/Evaluation/DatasetExportTest.php`, `tests/Feature/Procurement/Evaluation/FixtureStorageConfigTest.php`.

**Откат** При изменении путей или кода выхода вернуть прежние методы команд, удалить общий класс после возврата последнего потребителя. Не запускать повторный импорт в общей БД.

### F03. Выбор DOM-узлов в ЕИС

**Основной план** · 75 − (16 + 2) = **57 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Platforms/Eis/Card/DocumentsParser.php` | `firstMatching` 152–166 | 15 |
| `app/Services/Platforms/Eis/Card/EventJournalParser.php` | `firstMatching` 95–109 | 15 |
| `app/Services/Platforms/Eis/Card/PartiesParser.php` | `firstMatching` 108–122 | 15 |
| `app/Services/Platforms/Eis/Card/SupplierResultsParser.php` | `firstMatching` 145–159 | 15 |
| `app/Services/Platforms/Eis/EisDetailSource.php` | `firstMatching` 583–597 | 15 |

Перенести пять одинаковых методов в существующий `app/Services/Platforms/Eis/Card/CardDomHelper.php` как `firstMatching(Crawler, ?SelectorChain, string): Crawler`. Заменить 18 обращений в пяти классах. Дефолтные CSS-выражения оставить у соответствующих парсеров и проверок полноты карточки.

**Инварианты** Только `null` разрешает поиск по умолчанию. При наличии цепочки возвращать все узлы первого успешного селектора. Исчерпанная цепочка даёт новый пустой Crawler. Сохранить исключение некорректного CSS и исходную область поиска внутри строки или таблицы.

**Регрессия** Дать два селектора с пересечением, два совпадения первого, отсутствующий первый, отсутствие обоих при работающем default и вложенную таблицу. Сопоставить результаты парсинга с проверкой числа документов, участников и записей журнала.

**Прогон** `tests/Unit/Platforms/Eis/Card/DocumentsParserTest.php`, `tests/Unit/Platforms/Eis/Card/EventJournalParserTest.php`, `tests/Unit/Platforms/Eis/Card/PartiesParserTest.php`, `tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php`, `tests/Feature/Procurement/Acquisition/Details/DetailPartsTest.php`.

**Откат** Если изменится состав узлов или исчезнет сигнал о неполной карточке, вернуть пять локальных реализаций и обращения к ним одновременно.

### F04. Потоковый автомат CSV в двух контурах

**Основной план** · 182 − (106 + 6) = **70 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Platforms/Eis/Csv/EisCsvParser.php` | `records` 190–277 | 88 |
| `app/Services/Procurement/Parsing/Engine/UniversalCsvReader.php` | `records` 125–218 | 94 |

В `app/Services/Procurement/Parsing/Engine/CsvRecords.php` оставить один генератор байтовых записей. Входы — поток, delimiter, enclosure, deadline, maxFieldBytes, tick и два текста ошибок кавычек от адаптера. ЕИС в запасном пути передаёт точку с запятой и двойную кавычку. `EisCsvParser::parseBatch` 51–78 уже умеет выбирать внедрённый reader. Оба пути оставить доступными. Проверку времени вынести вместе с генератором, сохранив вызовы между записями в адаптерах. Дополнительную экономию на одинаковых `assertTime` не учитывать.

**Инварианты** Буфер 65 536 байт, heartbeat каждые 8 192 байта перед проверкой времени, deadline на `microtime(true)` и стадия `response-body`. Не менять переходы start/plain/quoted/closed, CRLF на границе буфера, удвоенные кавычки, проверку `> 255` накопленных полей перед символом, последний record без LF и исключение короткого чтения. Конвертация кодировки, BOM, заголовок, пустые строки и подсчёт malformed принадлежат вызывающим.

**Регрессия** Побайтово сравнить обе ветви с их собственным эталоном. Перенести CR и экранированную кавычку через байт 65 536, проверить незакрытое поле, 256/257 колонок, поле размера L и L+1, ровно 8 192 байта, истекший срок и исключение из tick. Сверить число вызовов tick и отсутствие лишнего чтения после прерывания.

**Прогон** `tests/Unit/Platforms/Eis/Csv/EisCsvParserTest.php`, `tests/Unit/Procurement/Parsing/UniversalParsingEngineTest.php`, `tests/Feature/Procurement/Acquisition/Listing/CsvBlockIngestorTest.php`, `tests/Feature/Procurement/Acquisition/Listing/CsvSourceMethodTest.php`.

**Откат** При сдвиге границы, счётчика или текста ошибки восстановить оба генератора. Не менять существующий binding `TabularReader` и сохранённые позиции загрузки.

### F05. Диагностика валидации смет в Rust

**Основной план** · 124 − (14 + 77) = **33 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `tools/estimates-kit/src/validate.rs` | `validate_value_with_mode` 197–204, 217–224, 269–276, 343–350, 355–362, 716–723<br>`check_no_null_bytes` 801–812, 823–830<br>`validate_int_range_pair` 854–861, 871–878, 887–894<br>`validate_passport` 909–916, 924–931, 941–948<br>`validate_totals_tree` 1310–1317 | 124 |

Добавить закрытый конструктор `ValidationIssue::plain(code: &str, path: String, message: String)`. На 15 участках поля source_ref, expected и actual всегда `None`. Оставить наборы проверок и выбор `errors.push` у вызывающего. Затраты предполагают в среднем пять строк на форматированный вызов плюс переносы длинного сообщения.

**Инварианты** Сохранить JSON Pointer, порядок ошибок и проверок, текст, код, отсутствие `source_ref`, `expected`, `actual`. Не убирать сведения о строке, конкретном значении или сумме в других конструкторах. В `validate_int_range_pair` старт указывает на поле, конец и инверсия на путь сметы.

**Регрессия** В `tools/estimates-kit/src/validate.rs` прогнать `cross_language_golden_fixtures_match_php_contract`, `enforces_empty_rules_by_validation_mode` и `preserves_source_ref_in_decimal_diagnostics_and_checks_row_index_and_grand_total`. Добавить эталон отчёта и diagnostics при отсутствии rows, нулевого байта в ключе и значении, ошибочного диапазона и паспорта в Full и Slice. Сравнить порядок массивов и null-поля.

**Откат** При первом отличии отчёта вернуть литералы структуры и прежний бинарник. Сверить на том же входном JSON, не перегенерировать эталон по новой версии.

### F06. Выбор частей XLSX и события XML в Rust

**Основной план** · 137 − (27 + 59) = **51 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `tools/estimates-kit/src/excel_prepare.rs` | `parse_xlsx_shared_strings` 1333–1355<br>`parse_xlsx_styles` 1480–1502, 1512–1548<br>`parse_xlsx_worksheet_xml` 1660–1680, 1730–1735, 1739–1759, 1768–1773 | 137 |

В `excel_prepare.rs` вынести `optional_xlsx_part` для выбора цели и ограниченного чтения байтов из ZIP. Передавать пару статических имён связи и файла. Декодирование и владение буфером XML оставить снаружи. В стилях совместить Start и Empty для numFmt и xf. Для листа совместить только row, mergeCell и инкремент счётчика ячеек с проверкой лимита. Разбор содержимого c оставить раздельным.

**Инварианты** Сохранить первое совпадение связи, fallback для внешней или неразрешимой цели, относительный base_dir, `actual_name`, отсутствие файла как пустой вектор и прежний флаг чтения. Самозакрытый cellXfs не открывает секцию. Ошибка reader стилей прерывает цикл, ошибка листа возвращает `malformed_worksheet_xml`. Некорректная непустая координата у Start даёт `bad_cell_ref`, у Empty продвигает колонку. Не переносить значения или формулы между ячейками.

**Регрессия** В `tools/estimates-kit/src/excel_prepare.rs` запустить `escaped_v1_preserves_exact_decimals_merges_and_formulas`, `rejects_xxe_doctype_prohibited_encoding_and_zip_traversal`, `preserves_hidden_smeta_ru_fallback_and_ods_spans`. Добавить парные Start/Empty, отсутствующий styles, external sharedStrings, неправильное r и превышение max_cells на единицу. Сравнить TextGrid, raw cells, адреса, ошибки и решение о резервном обработчике.

**Откат** При изменении координаты, типа или предела вернуть оба фрагмента парсера и предыдущий бинарник. Ключи переиспользования и сохранённые представления не менять.

### F07. Поиск SmartTargetResolver и учётной записи

**Основной план** · 54 − (22 + 7) = **25 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php` | `resolveSmartResolver` 1909–1920<br>`findCatalogAccount` 1922–1930 | 21 |
| `app/Services/Procurement/Extraction/Batch/DirectBatchCoordinator.php` | `resolveSmartResolver` 265–276<br>`findCatalogAccount` 278–286 | 21 |
| `app/Services/Procurement/Extraction/Orchestration/EscalationTargetSelector.php` | `resolver` 137–148 | 12 |

Добавить в `app/Services/Procurement/Extraction/Orchestration/` локальный `AnalysisRoutingLookup`. Метод `resolver(?SmartTargetResolver)` сначала возвращает явно переданный экземпляр, далее проверяет binding и только тогда вызывает `make`. `account(AnalysisCatalogRepository, PinnedLlmContext)` проверяет binding БД до `account`. Заменить приватные методы прямыми вызовами. Не создавать общий реестр зависимостей.

**Инварианты** Порядок обращений, конструкторы и отложенное разрешение остаются прежними. Отсутствие binding даёт null, исключение фабрики не глотать. В `EscalationTargetSelector` оставить собственную проверку каталога. `AgentHubAsyncGeneration::findCatalogAccount` 1480–1488 использует другой репозиторий и `accountForRequest`.

**Регрессия** Проверить приоритет явного объекта над бросающей фабрикой, пустой контейнер, отсутствие db, отсутствующую запись и исключение фабрики. Сравнить число обращений к каталогу, результат выбора и уведомление о платной ошибке.

**Прогон** `tests/Feature/Llm/Routing/SmartTargetResolverTest.php`, `tests/Feature/Llm/Batch/DirectBatchProcessorTest.php`, `tests/Unit/Procurement/Extraction/AgentHubRetryAndFailoverPolicyTest.php`.

**Откат** При изменении выбранного аккаунта или преждевременном создании resolver вернуть пять методов и прежние вызовы. Не менять доступность провайдеров и лимиты.

### F08. Сбой работы, последний вызов и попытка в SQL

**Основной план** · 117 − (58 + 12) = **47 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Repositories/Procurement/Ai/AnalysisReadRepository.php` | `EFFECTIVE_RUN_WORK_LINK` 19–30<br>`withProblemTelemetry` 100–119, 135–145 | 43 |
| `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php` | `withFailureTelemetry` 53–72, 83–93 | 31 |
| `app/Repositories/Procurement/Estimate/EstimateTableRepository.php` | `EXECUTION_WORK_LINK` 26–37<br>`withExecutionProblems` 54–73, 86–96 | 43 |

Создать `app/Repositories/Procurement/Ai/Execution/WorkFailureSql.php`. В корне Ai уже 25 прямых PHP-файлов, в Execution — 9. `joinEvidence(QueryBuilder $work)` добавляет к запросу с алиасом w два LEFT JOIN LATERAL и два LEFT JOIN. Две константы задают выражение кода ошибки без AS и связь w с r для первой и третьей таблицы. Вынести общую часть цепочки через явный промежуточный builder, без параметризуемых имён таблиц и дополнительных запросов.

**Инварианты** Последний запрос по `m.id DESC`, последняя попытка с ненулевым кодом по `finished_at DESC, id DESC`. Приоритет — failure_code вызова, последняя попытка receipt, корень receipt, last_error_code операции, error_code попытки. Пустая строка пропускается, обращение к jsonb только после `IS JSON OBJECT`. Сохранить `exec_`, разные наборы полей и порядок blocked. В подзапросе проблемной работы только AnalysisReadRepository учитывает специальный случай cancelled, требует `prc_ai_analyses.superseded_at IS NULL` и выводит `has_unresolved_provider`. Для AnalysisRun оставить собственный WORK_LINK. Привязка screening к default требует версии документа, поколения и обоих хешей.

**Регрессия** На PostgreSQL сравнить SQL после нормализации пробелов, порядок bindings, колонки и результаты при равном времени, двух окнах, отсутствующей попытке, повреждённом receipt, пустом коде и отмене с активным соседом. Для каждого builder проверить лимит 1 и число SQL-запросов. Сопоставить планы EXPLAIN на одинаковой статистике.

**Прогон** `tests/Feature/Procurement/Extraction/ExtractionIssueTelemetryTest.php`, `tests/Feature/Procurement/Process/Diagnostics/ProcessDiagnoseChainTest.php`.

**Откат** При изменении строки-победителя, размножении строк, новом запросе или ухудшении плана вернуть локальные JOIN, константы и selectRaw во всех трёх репозиториях.

### F09. Построение строк для арифметической проверки

**Основной план** · 133 − (79 + 9) = **45 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Dto/Procurement/Ai/Verification/VerifiableEstimate.php` | `fromAnchored` 242–315 | 74 |
| `app/Services/Procurement/Analyzers/Estimate/Core/EstimateValidator.php` | `mapRow` 67–125 | 59 |

Добавить в `app/Dto/Procurement/Ai/Verification/VerifiableRow.php` фабрику `fromEstimateRow(EstimateRow|AnchoredEstimateRow $source)`. Получать базовую строку из обёртки внутри фабрики, чтобы исключить передачу якоря другой строки. Формировать массивы модификаторов, ресурсов и все общие аргументы конструктора один раз. В `validate` передавать фабрику в array_map, в `fromAnchored` сохранить обход и порядок.

**Инварианты** Только при наличии якоря использовать `name ?? code ?? value` для модификатора, `source_anchor`, `page_index + 1`, ФОТ, НР, СП и `modelQuality` с переиндексацией fields. Для простой строки сохранить nullable name и пустые дополнительные поля. Обе ветви сохраняют КС-3, ВОР, вычитаемые ресурсы, стоимость перевозки, ЗСР и десятичные строки. Паспорт, дерево итогов и правила допуска оставить у вызывающего.

**Регрессия** Прогнать одну и ту же строку с якорем и без него, пустыми attributes, двумя ресурсами и модификатором без name. Сравнить каждое поле DTO и отчёт верификатора с прежней ветвью, включая page 0 → 1, причины аномалий и точные суммы. Образец с КС-3 и modelQuality обязателен для проверки расхождений.

**Прогон** `tests/Unit/Procurement/Estimate/EstimateValidatorTest.php`, `tests/Unit/Procurement/Extraction/Verification/EstimateArithmeticVerifierGoldenTest.php`, `tests/Unit/Procurement/Extraction/Verification/VerificationResultRegressionTest.php`, `tests/Unit/Procurement/Extraction/Verification/VorVerificationTest.php`.

**Откат** При расхождении полей, причин или итогового статуса вернуть обе проекции. Не пересчитывать опубликованные сметы.

### F10. Нормализация и проверки четырёх DTO screening

**Основной план** · 107 − (43 + 19) = **45 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Dto/Procurement/Ai/Screening/ScreeningResult.php` | `validateAndCreate` 53–65<br>`rules` 76–81<br>`structuralError` 91–101 | 30 |
| `app/Dto/Procurement/Ai/Screening/LegacyScreeningResult.php` | `validateAndCreate` 43–55<br>`rules` 66–71<br>`structuralError` 78–88 | 30 |
| `app/Dto/Procurement/Ai/Screening/LegacyOptionalFieldsScreeningResult.php` | `validateAndCreate` 52–64<br>`rules` 75–80<br>`structuralError` 90–100 | 30 |
| `app/Dto/Procurement/Ai/Output/ScreeningOutputV2.php` | `validateAndCreate` 69–85 | 17 |

Расширить `app/Dto/Procurement/Ai/Screening/ScreeningValueNormalizer.php` методом `commonFields(array $data)` для summary и tags. Добавить отдельную обработку note после signals, а также общие правила первых шести ключей и проверку пары тип/кардинальность в локальном классе контракта screening. У трёх DTO оставить собственные validateAndCreate, вызов родителя и порядок дополнительных правил. V2 уже вызывает `ScreeningResult::rules` и `toScreeningResult()->structuralError()` на строках 93–110, их не дублировать.

**Инварианты** Сохранить преобразование Arrayable один раз и `array_key_exists` для явно заданного null. Очерёдность V2 — summary, tags, detected_signals, classification_note. Лимиты 1 000/500 символов для текстов, 12/24 элемента по 64, суммарно 512/1 024. Для estimate нельзя none, для известного другого типа допустимо только none, для unknown допустимы none и unknown. В основной версии subtype обязателен для estimate, у optional остаётся nullable, ранний формат обходится без поля. Не трогать конструкторы, атрибуты схемы и названия полей.

**Регрессия** Снять схемы и результат загрузки сохранённых payload для всех четырёх вариантов. Проверить null и отсутствие ключа, регистронезависимые дубли, лимиты и превышение на один, неверные signals и note одновременно, полный набор пар тип × кардинальность. Сравнить первую ошибку, а также порядок правил и полей.

**Прогон** `tests/Unit/Procurement/Screening/ScreeningResultTest.php`, `tests/Unit/Procurement/Screening/StoredScreeningResultTest.php`, `tests/Unit/Procurement/Screening/ScreeningOutputV2Test.php`, `tests/Feature/Procurement/Screening/ScreeningResultSchemaMigrationTest.php`, `tests/Feature/Procurement/Screening/ScreeningV2AndRoutingTest.php`.

**Откат** При дрейфе старой схемы или порядка ошибок вернуть три локальных проверки и ветвь V2. Старые ответы провайдеров и версии схем сохранить.

### F11. Каталоги целей и конфликты лимитов origin

**Основной план** · 132 − (78 + 18) = **36 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Dto/Procurement/Network/Control/ProviderTargetDefinitions.php` | `$targets, $declaredBudgets, $declaredRouteBudgets, $declaredEgressBudgets` 18–28<br>`__construct` 33–36, 44–72<br>`origins` 80–89<br>`originBudget` 92–95<br>`routeOriginBudget` 102–105<br>`egressOriginBudget` 107–110 | 66 |
| `app/Dto/Procurement/Platform/Definition/SourceTargetDefinitions.php` | `$targets, $declaredBudgets, $declaredRouteBudgets, $declaredEgressBudgets` 14–24<br>`__construct` 32–35, 40–68<br>`origins` 76–85<br>`originBudget` 88–91<br>`routeOriginBudget` 94–97<br>`egressOriginBudget` 100–103 | 66 |

Один узкий trait `IndexesSourceTargets` рядом с `SourceTargetDefinition`. В нём объявить четыре явно readonly-свойства с теми же типами и видимостью, метод инициализации и четыре общих метода чтения. Конструкторы readonly-классов вызывают инициализацию один раз. Абстрактный метод trait `assertOwner(SourceTargetDefinition)` реализует каждый класс. Вызывать его внутри цикла до проверки дубля ключа. Код площадки проверять до входа в цикл. `hasDeclaredOriginBudget` остаётся только в Provider.

**Инварианты** Провайдер требует префикс `provider:<key>:` и отсутствие parser contract. У источника проверяется принадлежность контракта платформе. Сохранить первое исключение в порядке входа, имена и сообщения. Группировка по `origin->value()`, раздельный `equals` для origin, route и egress, отсутствие объявления не стирает предыдущее. Ключи и origins сортируются `SORT_STRING`. Для origin/route есть переданный default, egress может быть null.

**Регрессия** Пропустить через оба конструктора одинаковые алиасы с равными, пропущенными и конфликтующими бюджетами каждого вида. Сравнить первый конфликт с последующим неверным владельцем, сортировку ключей, публичные свойства, значения по умолчанию и повторную синхронизацию каталога без изменений.

**Прогон** `tests/Unit/Procurement/Acquisition/Runtime/SourceTargetValidatorTest.php`, `tests/Feature/Platforms/Contracts/SourceCatalogSyncTest.php`, `tests/Feature/Procurement/Network/Proxyma/SourceCatalogSyncTest.php`, `tests/Integration/Procurement/Concurrency/CatalogConcurrencyTest.php`, `tests/Integration/Procurement/Concurrency/SourceCatalogRetirementTest.php`.

**Откат** При смене приоритета ошибки, состава целей или эффективного лимита вернуть оба readonly-класса вместе. Конфигурацию Proxyma и оплачиваемые лимиты не менять.

### F12. Вырезание страниц для screening и extraction

**Основной план** · 67 − (36 + 14) = **17 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Screening/PdfPageSlicer.php` | `slice` 43–75<br>`sliceRange` 115–148 | 67 |

Оставить в `PdfPageSlicer` приватный `cut` с аргументами диапазона, префиксами, строкой ошибки и имеющимся контекстом. Общими сделать создание выходного файла, вход в workspace, запуск qpdf, копирование и обработку ошибок. Публичные методы определяют диапазон и нужен ли отдельный tick. Не вводить общий исполнитель команд поверх `BoundedToolProcess`.

**Инварианты** `slice` сначала вызывает `pageCount` и может вернуть исходный путь без создания файла. `sliceRange` не считает страницы и делает tick после создания результата внутри защищённого блока. Не добавлять второй tick при обычном slice. Сохранить оба префикса, порядок аргументов, `reportStderr`, минимум внешнего deadline и остатка slice с округлением вниз. Удалять только созданный результат. Пробрасывать `ToolCleanupUnconfirmed` и `PipelineDeadlineExceeded`, оборачивать только ToolFailed и ToolUnavailable с previous.

**Регрессия** Стабом процесса записать argv, inputPath, workspace, deadline и число tick. Проверить документ короче лимита, ровно на границе и длиннее, окно 3–5, сбой copyOutput, срыв tick и остаток менее секунды. Проверить, что исходный файл остаётся доступен.

**Прогон** `tests/Unit/Procurement/Screening/PdfPageSlicerTest.php`, `tests/Unit/Procurement/Screening/ScreeningPreviewBuilderTest.php`, `tests/Feature/Procurement/Extraction/AgentHubAsyncDialogueExtractionTest.php`.

**Откат** При другом диапазоне, лишнем процессе или утечке вернуть оба блока запуска. Сохранить свидетельства незавершённых процессов для штатного восстановления.

### F13. Запись неизвестного исхода AgentHub

**Основной план** · 78 − (29 + 18) = **31 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php` | `poll` 452–470, 477–497<br>`terminal` 620–638, 650–668 | 78 |

В `AgentHubAsyncGeneration` ввести только `recordUnknown`. Передавать текущие run, execution, call, purpose, hop, job, reason и summary. Для исчерпанного ожидания передавать исходную строку операции, чтобы получить поля журнала в прежней точке. Четыре ветви сохраняют собственный throw. Метод не решает, разрешён ли повтор.

**Инварианты** Строгий порядок — `recordRecoveryState` без инкремента попытки, warning `process.agenthub_unknown_classified`, затем `recordContextEvent` с outcome unknown и временем UTC. Ветка ожидания содержит last_error_code и poll_attempts даже при пустом коде. Ошибка проверки терминальной квитанции повторно бросает тот же объект. Остальные три пути дают `provider_result_unknown`. Для result_unavailable запись квитанции предшествует классификации.

**Регрессия** Для несовпадения idempotency key, истёкшего ожидания, неверной terminal identity и истёкшего evidence сравнить состояние, поля и количество warning/JSONL, объект исключения, число сохранений receipt и отсутствие нового POST. Добавить случай без binding db и проверку, что восстановление не увеличивает счётчик дважды.

**Прогон** `tests/Unit/Llm/AgentHub/AgentHubReplayTest.php`, `tests/Unit/Procurement/Extraction/AgentHubRetryAndFailoverPolicyTest.php`, `tests/Unit/Procurement/Process/Diagnostics/AnalysisDiagnosticsJournalTest.php`, `tests/Feature/Procurement/Process/Diagnostics/AttemptFailureClassificationTest.php`.

**Откат** При пропуске записи, повторном POST или новой блокировке вернуть четыре блока и проверить ту же попытку по physical_call_id. Не очищать unknown и не инициировать ручной повтор.

### F14. Лексическая нормализация абсолютного пути

**Основной план** · 50 − (33 + 2) = **15 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Support/Files/PipelineTemporaryFile.php` | `normalizeAbsolutePath` 200–224 | 25 |
| `app/Services/Procurement/Process/Diagnostics/AnalysisDiagnosticsSandbox.php` | `normalizeAbsolutePath` 639–663 | 25 |

Перенести два одинаковых тела в `app/Support/Files/AbsolutePath.php`, метод `normalize(string): ?string`. Это лексическая операция над POSIX-путём. Обход каталогов, проверка realpath, символьных ссылок, разрешённого корня и само удаление остаются у владельцев.

**Инварианты** Сначала trim, затем требование начального слеша. Пропускать пустые компоненты и точку. Две точки снимают один компонент, переход выше корня даёт null. Сам корень даёт `/`. Не переводить обратный слеш в разделитель. В `app/Services/Procurement/Prepare/Tools/XlsxResourceGuard.php`, `resolveZipRelativeTarget` 777–808, иная семантика относительного ZIP-пути.

**Регрессия** Сопоставить результаты для пустой строки, пробелов, относительного пути, `/a//./b/..`, `/../x`, корня и обратного слеша. Отдельно проверить обоих потребителей на временном дереве с символьной ссылкой за пределы корня. Внешний файл должен остаться.

**Прогон** `tests/Unit/Support/PipelineTemporaryFileTest.php`, `tests/Unit/Procurement/Process/Diagnostics/AnalysisDiagnosticsJournalTest.php`, `tests/Feature/Cleanup/CleanupOutsideTransactionTest.php`.

**Откат** При изменении допуска к удалению вернуть локальные нормализаторы. Работать только на изолированных каталогах, не запускать очистку для компенсации.

### F15. Хеш потока запроса в eval и AgentHub

**Основной план** · 50 − (33 + 2) = **15 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php` | `hashStream` 867–891 | 25 |
| `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php` | `hashStream` 441–465 | 25 |

В `app/Services/Procurement/ControLlm/AgentHub/AgentHubRequestHash.php` оставить один статический `sha256` для двух путей отправки. Лимит брать из `app/Dto/Procurement/Network/Http/HttpRequestPayload.php`, `MAX_STREAM_WIRE_BYTES` 10. Удалить обе копии. Не менять глобальную политику чтения потоков.

**Инварианты** Rewind перед чтением, 65 536 байт за шаг, отказ строго выше 53 477 376 байт до добавления чанка в digest, повторный rewind после успеха, поток остаётся открытым. Сохранить три сообщения InvalidArgumentException и поведение при пустой порции без EOF. У `BoundedStreamHasher::chunks` такая порция означает ошибку. `app/Services/Procurement/Document/DownloadHandler.php`, `hashStream` 1388–1405, оставляет поток в конце и выдаёт ArtifactUnavailable.

**Регрессия** Временный поток с исходной позицией в середине, пустой, L, L+1, запрет перемотки, ошибка чтения и одна пустая порция перед продолжением. Сравнить SHA-256, позицию после успеха и исключения. На записанном запросе сопоставить body hash в eval и основном пути.

**Прогон** `tests/Unit/Llm/Routing/AgentHubWireCodecTest.php`, `tests/Unit/Llm/AgentHub/AgentHubReplayTest.php`, `tests/Unit/Support/BoundedStreamHasherTest.php`.

**Откат** Если изменится hash, позиция или исключение, вернуть две реализации до новой отправки. Не пересобирать ранее зарегистрированные запросы.

### F16. GSFX и сериализация нативного разбора

**Условно** · 219 − (112 + 24) = **83 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Prepare/NativeEstimateParser.php` | `parseGsfx` 178–186, 191–236<br>`findArchiveEntryCaseInsensitive` 268–285<br>`encodePlain` 411–437 | 100 |
| `app/Services/Procurement/Prepare/Strategies/GsfxStrategy.php` | `readCore` 148–158, 164–226<br>`encodePlain` 252–278<br>`findArchiveEntryCaseInsensitive` 381–398 | 119 |

Внутри Prepare выделить `GsfxCoreReader`. Разделить проверку Data.xml до создания каталога и `readInto` для уже созданного workspace. Вторая операция извлекает две записи с одним счётчиком, запускает `IsolatedPhpRunner` и возвращает `GsfxDocument`. Выбор пути к PHP передать от вызывающего в момент запуска. Оставить статическую точку входа `GsfxStrategy::runSubprocess` 238–250. Рекурсивный `encodePlain` вынести отдельно в локальный сериализатор нативных DTO, поскольку `NativeEstimateParser::parseLocal` 101 вызывает его и вне этой ветви.

**Инварианты** Точное имя без учёта регистра имеет приоритет над первым basename, каталоги пропускать. Отдельный предел Data.xml по умолчанию 16 МиБ. Без Properties.txt создаётся пустой файл. Сохранить тайм-аут 60 с по умолчанию, память 256M, внешнюю границу, порядок argv, stderr и классы ошибок. Native передаёт execution и настроенный `ai.tools.php_bin`, Strategy использует default runner. Не менять область видимости свойств при `get_object_vars`, порядок и значения BackedEnum/UnitEnum. Финальные JSON-флаги выбирают вызывающие.

**Регрессия** Условие включения — доказать раздельное владение каталогами. В Native 262–264 удаление вызывается в finally, у Strategy 227–235 есть проверка подтверждения и активных инструментов. Проверить оба пути при ToolCleanupUnconfirmed, живом маркере, тайм-ауте, отсутствии output, битом JSON, двух одноимённых записях и превышенном размере. Сравнить DTO, preview, warnings, вложения и байты обоих JSON. Если обнаружится небезопасное удаление, завести отдельное исправление до переноса.

**Прогон** `tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php`, `tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php`, `tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php`, `tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php`, `tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php`.

**Откат** При расхождении аргументов или доказательств остановки вернуть обе реализации и прежний entry point. Сохранить резервы, owner-файлы и маркеры. Не считать истёкший lease подтверждением завершения.

### F17. Извлечение записей RAR, 7z и ZIP

**Условно** · 125 − (60 + 13) = **52 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php` | `extractEntries` 129–148 | 20 |
| `app/Services/Procurement/Prepare/Archive/SevenZipArchiveAdapter.php` | `extractEntries` 87–106 | 20 |
| `app/Services/Procurement/Prepare/Archive/ZipArchiveAdapter.php` | `extractEntries` 145–177<br>`runListSubprocess` 200–225<br>`runExtractSubprocess` 279–304 | 85 |

В `app/Services/Procurement/Prepare/Archive/` локальный trait `ExtractsArchiveEntries` реализует единственный метод интерфейса `extractEntries` через существующий `extractEntry`. У ZIP последний уже передаёт все аргументы в `extractViaSubprocess` на строках 117–137. В ZIP отдельно вынести `writeSubprocessFailure(path, exception): int` для трёх конкретных типов исключений двух дочерних команд. Сохранить две точки запуска и их успешные ответы.

**Инварианты** Пустой список ничего не делает, каталоги пропускаются до проверки срока. Проверять deadline перед onEntry. Передавать ленивый callback и один `&$totalBytes` по ссылке до самого извлечения. Не менять выбор RAR index, аргументы 7z, обработку solid, ограничения `copyBounded`, workspace и execution. Сохранить JSON с ok=false, error_type, message и violation только у validation. Обработанная ошибка возвращает 0, непредусмотренная выходит наружу.

**Регрессия** Условие включения — воспроизвести на трёх форматах callback, который пропускает первую запись и извлекает остальные, общий лимит на второй записи, просрочку и исключение внутри consumer. Для обеих ZIP-команд сравнить файлы ответа побайтово на validation, password_protected, unsupported и ошибке записи. Проверить отсутствие новых инструментов при пропуске.

**Прогон** `tests/Feature/Procurement/Document/Archive/ArchivePipelineTest.php`, `tests/Feature/Procurement/Document/Archive/ArchiveStreamingAndCp866Test.php`, `tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php`, `tests/Unit/Procurement/Document/Archive/ArchiveEntryValidatorTest.php`, `tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php`.

**Откат** При изменении числа процессов, суммы байтов или кода ошибки вернуть методы трёх адаптеров и обе ZIP-ветви. Не удалять рабочий каталог при неподтверждённой остановке.

### F18. Проверка и сохранение PDF после конвертации

**Основной план** · 86 − (49 + 14) = **23 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Prepare/Strategies/SpreadsheetStrategy.php` | `acceptsPdfFile` 202–215<br>`storePdfRepresentation` 220–248 | 43 |
| `app/Services/Procurement/Prepare/Strategies/WordStrategy.php` | `process` 100–128<br>`acceptsPdfFile` 137–150 | 43 |

Расширить `app/Services/Procurement/Prepare/Tools/PreparedRepresentationHelper.php` проверкой `acceptsPdfFile` и операцией `writePdf` с существующим RepresentationWriter, диском, версией, именем диска, локальным путём и отложенным поставщиком метаданных. Для Spreadsheet передавать уже собранный массив через короткую функцию. Для Word версию конвертера получать при подготовке attributes после открытия потока.

**Инварианты** Отклонять symlink, отсутствие файла, нулевой размер, ошибку stat и первые четыре байта, отличные от `%PDF`. Для Word оставить ConversionFailed, для таблиц сохранить переход к другому конвертеру. Путь строить через `preparedPath($version, 'pdf')`. Сохранить meta обоих инструментов, mime, size_bytes, generated_at, закрытие потока в finally и внешний cleanup.

**Регрессия** Сравнить файл из четырёх байтов, пустой файл, ссылку, некорректный заголовок, отказ fopen, сбой version и исключение writer. Проверить число записей, закрытие stream, `duration_ms` и `source_kind` у PhpSpreadsheet, порядок вызовов и решение о дальнейшем screening.

**Прогон** `tests/Feature/Procurement/Document/Prepare/SpreadsheetStrategyTest.php`, `tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php`, `tests/Feature/Procurement/Document/Prepare/DocumentPreparerTest.php`, `tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php`.

**Откат** При смене метаданных, времени обращения к конвертеру или результата fallback вернуть исходные ветви записи. Готовые PDF и пути оставить без изменений.

### F19. Проверка версии и наличия checkpoint v1

**Условно** · 40 − (9 + 13) = **18 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Acquisition/Listing/ListingStageCodec.php` | `reader` 42–49 | 8 |
| `app/Services/Procurement/Extraction/Publication/PublicationStageCodec.php` | `reader` 42–49 | 8 |
| `app/Services/Procurement/Acquisition/Detail/DetailStageCodec.php` | `decode` 46–53 | 8 |
| `app/Services/Procurement/Acquisition/Status/StatusStageCodec.php` | `decode` 47–54 | 8 |
| `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php` | `required` 275–282 | 8 |

В `app/Dto/Procurement/Process/Primitives/VersionedPayload.php` добавить `requireV1(string $message): string` без зависимостей от сервисов. На пяти участках убрать обёртку либо оставить однострочный делегат, если есть несколько вызовов. Строгий `PayloadReader::json` и объектный `DetailValueCodec::decode` выбираются вызывающими.

**Инварианты** Только версия 1 и ненулевой JSON. Конструктор уже требует наличия обоих значений или отсутствия пары. Сохранить конкретное сообщение InvalidArgumentException на каждой границе и порядок проверок. Listing и Publication пишут `{}` и проверяют пустой набор ключей. Detail и Status проверяют тип результата. Не расширять приём v1 на другие версии.

**Регрессия** Условие включения — побайтовая сверка encode/decode восьми стадий. Проверить null/null, пустую строку, `[]`, `{}`, лишнее поле, чужой тип и v2. Отдельно проверить Download 8 192 байта и глубину 8, Prepare 2 097 152 байта и 10 000 элементов, Screening v1/v2, Extraction окна v1/v4/v5 и вложения v2/v3.

**Прогон** `tests/Unit/Procurement/Process/Execution/CheckpointCodecTest.php`, `tests/Unit/Procurement/Process/Execution/ProcessCodecTest.php`, `tests/Feature/Procurement/Screening/ScreeningResultSchemaMigrationTest.php`, `tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php`.

**Откат** При смене исключения или отказе чтения старого checkpoint вернуть пять реализаций и удалить новый метод после переноса вызовов. Не сбрасывать checkpoint_seq и версии обработчика.

### F20. Перечисление когорт в admission

**Условно** · 44 − (23 + 4) = **17 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Repositories/Procurement/Process/Work/AdmissionRepository.php` | `eligiblePairs` 125–146<br>`parentEligiblePairs` 435–456 | 44 |

В `AdmissionRepository` хранить один SQL-фрагмент `stage_cohorts`. Оба запроса должны предоставить локальную CTE с одинаковым именем и колонкой stage. В первом можно переименовать requested, во втором оставить active_handlers с полным набором полей. Использовать фиксированный алиас seed. Не добавлять промежуточную материализацию и подстановку имён извне.

**Инварианты** Сохранить рекурсивный обход через первый ключ и строго следующий `cohort_key > sc.cohort_key`, два CROSS JOIN LATERAL, сортировку и LIMIT 1. Внутри только ready/deferred. Проверки срока, доступности документа и `ELIGIBLE_WORK` остаются снаружи. Второй запрос использует установленные пары stage/version и прежний MATERIALIZED. Состав и порядок привязок не меняются.

**Регрессия** Условие включения — одинаковые результаты и планы EXPLAIN на пустом входе, повторах ключа, будущих deferred, удержании версии, исчерпанной первой когорте и нескольких стадиях. Проверить прохождение за 20 страниц WorkFeeder, справедливость при двух конкурентных выдачах, сохранение ограничений download и возможности screening разгружать буфер.

**Прогон** `tests/Feature/Procurement/Process/Execution/AdmissionFairnessTest.php`, `tests/Integration/Procurement/Concurrency/AdmissionFairnessConcurrencyTest.php`, `tests/Feature/Procurement/Process/Liveness/FeederSelectionTest.php`, `tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php`.

**Откат** При полном сканировании вместо прежнего поиска следующего ключа, потере когорты или деградации выдачи вернуть обе CTE. Рабочие курсоры и паузы вручную не менять.

### F21. Доставка уведомлений Rust

**Условно** · 38 − (19 + 9) = **10 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `tools/agelto-supervisor/src/alerts.rs` | `deliver` 225–243, 263–281 | 38 |

В `alerts.rs` ограничить перенос функцией разбора результата HTTP, которая принимает результат send, ключ сигнала и фиксированный канал, возвращает bool. Оставить обе сборки request и оба await в `deliver`. Результат каждой попытки учитывать без короткого замыкания. Общая библиотека уведомлений для PHP и Rust здесь избыточна.

**Инварианты** Успех только при is_success. Сохранить отдельные строки журналов для статуса и транспортной ошибки, alert_key и `without_url()`. При отсутствии целей результат успешный. Telegram вызывается даже после ошибки webhook при наличии chat_id и непустого token. Оставить обрезку сообщения, cooldown, wrapping_add поколения и повторы resolved в менеджере.

**Регрессия** Условие включения — на локальных заглушках проверить 2xx, неуспех, сетевой отказ и все сочетания успеха и ошибки двух каналов. Проверить отсутствие URL и токена в журнале. В `tools/agelto-supervisor/src/alerts.rs` повторить `queue_overflow_rolls_back_last_sent_and_keeps_active_faults` и `resolved_alert_retries_after_delivery_failure`. В интеграционном файле прогнать `watchdog_checks_alert_dedup_recovery_and_cli_probe_validate`.

**Откат** Если пропущена вторая попытка, изменён результат или потеряно скрытие URL, вернуть два match и предыдущий бинарник. Не отправлять проверочные уведомления реальным адресатам.

### F22. Назначение операции и режим восстановления

**Условно** · 73 − (48 + 18) = **7 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Batch/DirectBatchProcessWake.php` | `buildRecoveryPlan` 184–189, 192–198, 203–222 | 33 |
| `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php` | `inspect` 124–129, 139–144, 148, 154–165<br>`purpose` 287–295 | 34 |
| `app/Services/Procurement/Extraction/Provider/AnalysisAssetRecovery.php` | `inspect` 44–49 | 6 |

Только при необходимости синхронно менять контракт добавить в Extraction/Provider `ProviderRecoveryPlanFactory` с чистыми `purpose`, `modeForReceipt` и сборкой плана из уже известных call, mode, hash, receipt и признака истечения. Алгоритм получения этих данных остаётся у вызывающего. Конструктор плана сохраняет проверки. В `AnalysisCallCoordinator::authorize` 338–343 есть default в Cache, его не учитывать как полную копию исчерпывающего match.

**Инварианты** Generate → Generation, FileUpload → File, три Cache → Cache, Lookup/Delete/InputTokenCount → Lookup. Success делится на ResumeFromReceipt и ResumeProviderAsset, NonbillableCacheMiss/Retry → KnownRetryEligible, BilledError/Unknown → BlockedUnknown. Сохранить receipt id/disk/key/hash/v1, logical/physical, epoch, expectedInputHash, recipeHash, verifiedReceipt. В wake доказательство отсутствия отправки действует только без unknownUnresolved. В inspect открытая партия, истечение recovery и unclaimed проверяются в своей последовательности.

**Регрессия** Условие включения — матрица 8 назначений × 5 исходов, плюс отсутствие квитанции, NotSent, Queued/Claimed, UnknownUnresolved, истекший async и несовпадение epoch. Сравнить весь план и его кодирование, число settlement и отсутствие повторной оплаты. Если итоговая экономия после форматирования исчезнет, оставить решения на местах.

**Прогон** `tests/Feature/Llm/Batch/DirectBatchSendGateAndWakeTest.php`, `tests/Feature/Procurement/Process/Recovery/BlockedProviderRecoveryTest.php`, `tests/Feature/Llm/Assets/AssetRecoveryGuardTest.php`, `tests/Feature/Llm/Recovery/ProviderRecoveryConcurrencyTest.php`, `tests/Feature/Llm/Recovery/FinancialRecoveryTest.php`.

**Откат** При отличии режима или ссылки вернуть три локальные реализации вместе. Не снимать блокировку неизвестного платежа и не повторять запрос.

### F23. Создание первичной и повторной работы

**Сохранить** · 168 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php` | `publishInitialWorks` 312–394 | 83 |
| `app/Services/Procurement/Extraction/Orchestration/RerunAnalysisAction.php` | `publishRerunWorks` 162–246 | 85 |

Сохранить две операции публикации. Общие примитивы уже есть в storeIntent, storeRun, storeWork, linkRun и completeCreatedRunLocked. Следующая общая функция потребует набора переключателей для идентичности и ручного повтора.

**Инварианты** Первая выдача использует WorkIdentity, cycleSeq 1, возможный requestId и trace из prepare. Повтор выводит UUID из commandId, привязывает предыдущую работу при её наличии, использует expectedAnalysisGeneration, собственный trace и source_trace_id, приоритет 100 и Operator. Не потерять различие между уже созданным run и новой записью.

**Регрессия** Сравнить журнал записей для обычной, ручной и заранее поставленной выдачи. Дважды воспроизвести одну команду с предыдущей работой и без неё. Сверить ID, intent, relation Created/Required и число завершений.

**Прогон** `tests/Feature/Procurement/Extraction/AnalysisFeederBackoffTest.php`, `tests/Feature/Procurement/Extraction/AnalysisFeederExhaustionVolumeTest.php`, `tests/Feature/Procurement/Screening/ScreeningRunIdentityTest.php`, `tests/Feature/Procurement/Process/Recovery/PipelineRetryFailedTest.php`.

**Откат** При конфликте ключей вернуть два пути. Не создавать дополнительные работы или run для исправления уже созданных связей.

### F24. Резервный маршрут и расчёт попыток

**Сохранить** · 145 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php` | `handleFailureAndFailover` 1758–1788, 1799–1803 | 36 |
| `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php` | `notifySmartResolverFailure` 1273–1316, 1327–1356, 1409–1443 | 109 |

Сохранить ветви failover. При третьем потребителе можно выделить только чистый предикат допустимости по receipt. Общий выбор маршрута потребовал бы смешать правила разных способов отправки.

**Инварианты** Оба используют NonbillableRetry либо BilledError с известной стоимостью, равной нулю по `bccomp` со scale 8. Для прямого screening резервный tier — Triage. Для AgentHub выбор зависит от scope, запрета failover, attached mode и бюджета физических попыток. Для mapper преобразовывать Triage в Low. У AgentHub `capacity_wait` может завершить ветвь до расходования linkage. Сохранить изоляцию purpose и счётчик hop.

**Регрессия** Проверить нулевую, ненулевую и неизвестную стоимость, границы maxHops−1 и maxHops, исчерпание физических попыток, capacity_wait, повторное мнение, repair и запрет перехода attached на чужого провайдера. Сравнить excluded IDs, tier, next action, расход linkage и момент изменения retry epoch.

**Прогон** `tests/Unit/Procurement/Extraction/AgentHubRetryAndFailoverPolicyTest.php`, `tests/Feature/Llm/Routing/SmartTargetResolverTest.php`, `tests/Feature/Llm/Routing/RoutingGoldenParityTest.php`, `tests/Feature/Llm/Accounting/BudgetLedgerTest.php`.

**Откат** При дрейфе финансового решения вернуть две политики. Сохранить физические ID, состояние резерва и запрет слепого повторного POST.

### F25. Копирование PDF для загрузки провайдеру

**Сохранить** · 143 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php` | `streamBlobToTempFile` 1666–1715 | 50 |
| `app/Services/Procurement/Extraction/Provider/LegacyAttachmentTransport.php` | `streamSourcePdfToTempFile` 191–240 | 50 |
| `app/Support/Streams/BoundedStreamHasher.php` | `chunks` 49–91 | 43 |

Оставить адаптеры копирования отдельно. Для будущего переноса на BoundedStreamHasher сначала согласовать изменения обработки короткой записи и пустого чтения. Проверка запроса F15 решает другую задачу и не копирует файл.

**Инварианты** Одинаковый размер чанка и проверка `%PDF-` первого непустого блока не гарантируют одинаковую ошибку. AnalysisGeneration возвращает false на ряде ошибок, LegacyAttachmentTransport различает отказ зависимости, временный сбой и `agenthub_upload_input_rejected`. Обе ветви закрывают потоки и сейчас проверяют fwrite только на false. BoundedStreamHasher требует полную запись и отвергает пустой блок до EOF.

**Регрессия** Инжектировать короткую запись, один пустой блок до EOF, ошибку чтения, пустой файл, неверный PDF, расхождение хеша и отмену во время tick. Зафиксировать поведение каждого пути и закрытие ресурсов. Изменение требований к короткой записи рассматривать отдельно.

**Прогон** `tests/Feature/Llm/Assets/AssetContinuationTest.php`, `tests/Feature/Procurement/Extraction/AgentHubAsyncDialogueExtractionTest.php`, `tests/Unit/Support/BoundedStreamHasherTest.php`.

**Откат** При изменении класса отказа или числа повторов вернуть прежние копировщики. Не продолжать отправку частично скопированного файла.

### F26. Курсоры кандидатов в Cleanup и recovery

**Сохранить** · 138 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Cleanup/Handlers/Representations.php` | `run` 26–51 | 26 |
| `app/Services/Cleanup/Handlers/NonEstimateRepresentations.php` | `run` 26–59 | 34 |
| `app/Services/Procurement/Document/Retention/RetentionCursor.php` | `representations` 20–23<br>`evictedRepresentations` 25–28<br>`position` 30–36<br>`advance` 38–41 | 19 |
| `app/Repositories/Procurement/Document/EvictedDocumentRepository.php` | `representations` 100–104 | 5 |
| `app/Repositories/Procurement/Document/RepresentationRetentionRepository.php` | `candidates` 22–26 | 5 |
| `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php` | `selectCursorRows` 529–577 | 49 |

У двух выборок представлений есть общий цикл по id, однако SQL-повтор занимает всего по пять строк. Сохранить `RetentionCursor` как границу хранения позиции. Не обобщать его с `selectCursorRows` или `CleanupContext::removeIndividually`. При третьей выборке пересмотреть только функцию дозаполнения страницы.

**Инварианты** Представления идут после id, затем до него включительно, максимум 100. В первом обработчике dry-run считает найденных без retire, во втором обход считает eligible, skipped и bytes даже без применения. Курсор продвигается при apply по последнему просмотренному, включая null или пропуск. Recovery сортирует по времени и UUID, добирает начало, убирает дубли по id, для ошибок использует attempt_id. `CleanupBudget::stopReason` 28–42 запоминает остановку и обновляет lock.

**Регрессия** Проверить пустую, полную и частичную страницы, переход через конец, равные даты, null-кандидата, deletion_generation, исключение удаления, окончание бюджета и потерю lock. Проверить порядок, новую позицию, TTL в одни сутки, счётчики и отсутствие записи позиции при preview. Для recovery проверить отсутствие постоянного голодания.

**Прогон** `tests/Feature/Cleanup/CleanupIntegrationTest.php`, `tests/Feature/Cleanup/CleanupOutsideTransactionTest.php`, `tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php`, `tests/Feature/Cleanup/BlobSweepTest.php`, `tests/Feature/Procurement/Process/Recovery/ExpiredRunningCursorRetryTest.php`.

**Откат** При потере кандидата вернуть конкретный цикл и формат ключа. Не обнулять кэш целиком. До дальнейшей очистки сверить dry-run и доказательства удаления.

### F27. Захват и очистка outbox

**Сохранить** · 135 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Ops/Delivery/DeliveryOutbox.php` | `claim` 29–69<br>`finish` 71–77<br>`record` 79–92 | 62 |
| `app/Repositories/Procurement/Process/Work/OutboxRepository.php` | `claim` 89–127 | 39 |
| `app/Repositories/Cleanup/OutboxCleanup.php` | `batch` 24–57 | 34 |

Сохранить отдельные claim и очистку. Совпадает только приём `FOR UPDATE SKIP LOCKED`. Выбор кандидатов, результат транзакции и возможность повторной доставки принципиально различаются.

**Инварианты** Ops берёт одну доставку с учётом критичности и предыдущей версии инцидента. Просроченная sending даёт Ambiguous, запись результата проверяет token и границу времени. Process забирает пакет одного kind, перевыдаёт просроченный claim, увеличивает attempts, ограничивает размер payload и сохраняет сортировку по available_at и message_id. Cleanup выбирает уже опубликованные, повторно сверяет cutoff при DELETE, учитывает остаток бюджета и восстанавливает локальные тайм-ауты во вложенной транзакции.

**Регрессия** Два соединения, блокировка первого кандидата, граница lease_until, устаревший token, несовпадение kind, слишком большой payload, история версии N перед N+1, ранее опубликованная и ещё не опубликованная запись. Проверить preview без DELETE, вложенные тайм-ауты, отсутствие внешней отправки внутри транзакции и невозможность подтвердить claim чужим token. Для Process после перехвата допустима повторная доставка, для Ops нельзя повторять неоднозначную отправку автоматически.

**Прогон** `tests/Feature/Ops/DeliveryTest.php`, `tests/Integration/Procurement/Concurrency/OutboxClaimConcurrencyTest.php`, `tests/Feature/Procurement/Process/Execution/OutboxAndHistoryRetentionTest.php`, `tests/Feature/Cleanup/CleanupIntegrationTest.php`.

**Откат** При повторе уведомления, потере события или удалении ожидающего сообщения вернуть затронутый репозиторий. Историю ambiguous не превращать в pending автоматически.

### F28. Проверка владельца при резервировании и отправке

**Сохранить** · 132 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Repositories/Procurement/Document/DownloadStorageRepository.php` | `reserve` 48–74 | 27 |
| `app/Repositories/Procurement/Document/PrepareStorageRepository.php` | `reserve` 58–84 | 27 |
| `app/Repositories/Procurement/Ai/OutputStorageRepository.php` | `guard` 112–122 | 11 |
| `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php` | `pinKnownRetry` 82–92<br>`authorize` 135–149<br>`withAgentHubSettlementAuthority` 481–491 | 37 |
| `app/Services/Procurement/Network/NetworkOwnerFence.php` | `lock` 65–94 | 30 |

Сохранить отдельные границы. У Download и Prepare повторяются по 14 строк проверки (51–64 и 61–74). Допустимый будущий перенос — узкий guard только для этих двух reserve, если появится ещё один идентичный потребитель. Существующие lockPrefix и exactMembership уже объединяют низкоуровневую часть.

**Инварианты** Проверять running, действительность lease, intent, generation, owner_token, membership, attempt и актуальность входа до Paused и HandlerHold. Не менять порядок блокировки доменов. Отказ второго или третьего reserve вызывает исключение внутри транзакции, null возвращается после отката. OutputStorage допускает особый путь с live=false. В AnalysisCallCoordinator авторизация проверяет handlerVersion и intent, settlement использует linkage, у NetworkOwnerFence readOnlyLane, allowPausedOwner и TransportBlocked вместо LeaseLost.

**Регрессия** Инжектировать каждый отказ отдельно и вместе с паузой, подменить attempt, token, handler и revision, сравнить ошибки и порядок блокировок. На двух соединениях проверить отсутствие частичных резервов при нехватке временного диска, потерю lease между снимком и захватом, запоздалый результат и запрет повторной отправки.

**Прогон** `tests/Integration/Procurement/Concurrency/StorageCapacityTest.php`, `tests/Integration/Procurement/Concurrency/DocumentStorageTest.php`, `tests/Feature/Llm/Assets/OutputStorageTest.php`, `tests/Feature/Procurement/Process/Execution/WorkMembershipAndAdmissionGuardsTest.php`, `tests/Integration/Procurement/Concurrency/ProviderJointSendTest.php`, `tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php`.

**Откат** При изменении владения или остатка места вернуть локальные транзакции и guards. Состояние writing сохранять до штатной проверки остановки и удаления. Не освобождать байты вручную.

### F29. Обёртка LedgerRow вокруг SqlRow

**Сохранить** · 97 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Repositories/Procurement/Process/Support/LedgerRow.php` | `one` 19–24<br>`all` 30–33<br>`cursor` 39–44<br>`placeholders` 47–50<br>`string` 52–55<br>`nullableString` 57–60<br>`int` 62–65<br>`nullableInt` 67–70<br>`bool` 72–75 | 40 |
| `app/Support/Database/SqlRow.php` | `one` 21–26<br>`all` 32–35<br>`placeholders` 38–45<br>`string` 47–52<br>`nullableString` 54–57<br>`int` 59–67<br>`nullableInt` 69–72<br>`bool` 74–79<br>`from` 92–101 | 57 |

Сохранить текущую композицию. В 146 файлах app встречается слово LedgerRow, включая определение. Например, `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php` 14–15 импортирует оба класса. Перенос cursor и замена публичных типов потребуют существенно большего изменения, чем удаление делегатов. Пересмотреть при самостоятельной миграции контракта репозиториев.

**Инварианты** LedgerRow оборачивает SqlRow, уже переиспользует проверки и добавляет ленивый обход. SqlRow::from требует объект, int допускает строку целого со знаком минус, bool строго типизирован, placeholders отвергает ноль. Сохранить nullable-семантику, порядок выдачи, ленивость и проверку `instanceof LedgerRow` в `RecoveryQueryRepository::pinnedPlan` 264–269.

**Регрессия** Проверить ноль строк, null-колонки, отрицательное целое строкой, неверный bool, пустой IN, прекращение генератора после первой записи и передачу готового LedgerRow без дополнительного запроса. Для будущей миграции сверить публичные типы, SQL-границы и память на большом курсоре.

**Прогон** `tests/Feature/Procurement/Process/Execution/ProcessLedgerStoreTest.php`, `tests/Feature/Procurement/Process/Execution/ProcessLedgerSchemaTest.php`, `tests/Feature/Llm/Batch/DirectBatchRepositoryTest.php`, `tests/Feature/Procurement/Process/Recovery/ExpiredRunningCursorRetryTest.php`.

**Откат** При несовместимом type hint, лишнем чтении или материализации вернуть обёртку и все сигнатуры одной поставкой. Не маскировать различия через class_alias.

### F30. Отмена DirectBatch до отправки

**Сохранить** · 90 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php` | `cancelBatchBeforeSubmit` 1499–1551 | 53 |
| `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php` | `cancelBeforeSubmit` 596–632 | 37 |

Оставить отдельные транзакции отмены до отправки. Общий вызов interruptLocked уже выражает доказанное отсутствие отправки. Похожая форма циклов скрывает разные условия входа и порядок захвата.

**Инварианты** Processor сортирует по physicalCallId, блокирует call и item до batch, переводит в NotSent только Queued, отменяет потребителя только из Waiting/Woken, сохраняет HTTP-статус. Gate требует отсутствие внешней транзакции, берёт batch первым, обходит готовый список и после завершения бросает `direct_batch_cancelled_before_submit`. Порядок блокировок требует отдельной проверки на конкуренцию.

**Регрессия** На двух соединениях прервать каждый путь после первого lock. Проверить terminal batch, пропавший item, claimed call, закрытого потребителя, отказ wake и конкурирующую смену revision. Сравнить финансовое состояние, историю, число событий, исключения и наличие взаимной блокировки. Само различие порядка не доказывает deadlock.

**Прогон** `tests/Feature/Llm/Batch/DirectBatchSendGateAndWakeTest.php`, `tests/Feature/Llm/Batch/DirectBatchProcessorTest.php`, `tests/Integration/Procurement/Concurrency/DirectBatchConcurrencyTest.php`, `tests/Feature/Llm/Batch/DirectBatchEdgeCasesAndReplayTest.php`.

**Откат** При расхождении вернуть обе транзакции. Не повторять submit и не исправлять финансовый журнал прямыми записями. Возможную гонку расследовать отдельно.

### F31. Выпуск смет и пороги Ops

**Сохранить** · 90 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Repositories/Ops/PipelineReadRepository.php` | `output` 23–41 | 19 |
| `app/Services/Ops/Checks/PipelineMeasurements.php` | `estimates` 60–102 | 43 |
| `app/Services/Ops/Checks/PipelineBalance.php` | `collect` 69–78 | 10 |
| `app/Services/Ops/Checks/Rules.php` | `estimates` 78–95 | 18 |

Сохранить два агрегата и два правила. При появлении третьего счётчика можно выделить запрос за согласованное окно, если совпадут часовой пояс, граница дня и состав строк. Не читать полный `PipelineReadRepository::output` из T07 ради двух чисел.

**Инварианты** Для Balance используются фиксированные 30 минут, час и день, наличие стадий, их выпуск или возраст с порогом 1 800 с. У T07 окно настраиваемое, нижняя граница суток вычисляется через Carbon, отдельно считаются raw_ready и eligible, проверяются pending intent, паузы и активные hold. Учитывать прогрев expected_since, минимум готовых и приоритет suppressed перед выпуском.

**Регрессия** Зафиксировать время. Проверить событие в нижней и верхней границе, повтор procurement_id, пустые сутки, отличное от 30 минут окно, pending intent, паузу одной когорты и publication. Сопоставить ключи метрик, возраст, severity и состояние Suppressed с причиной warming_up и переход к Breach по текущим правилам.

**Прогон** `tests/Feature/Ops/PipelineBalanceTest.php`, `tests/Unit/Ops/PipelineBalanceTest.php`, `tests/Unit/Ops/RulesTest.php`, `tests/Feature/Ops/SupervisorTest.php`.

**Откат** При новом ложном инциденте или потере сигнала вернуть запрос и правило соответствующего checker. Не обнулять историю наблюдений и не отправлять уведомления повторно.

### F32. Переход deferred → ready и пробуждение очереди

**Сохранить** · 87 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Procurement/Extraction/Provider/AgentHubProcessWake.php` | `wakeForPhysicalCall` 55–77 | 23 |
| `app/Services/Procurement/Extraction/Batch/DirectBatchProcessWake.php` | `wakeIfLiveLocked` 132–163 | 32 |
| `app/Services/Procurement/BrowseHub/AgeltoProcessCoreTaskObserver.php` | `wakeDeferredWorkLocked` 133–164 | 32 |

Оставить три ветви. Общими остаются TransitionRepository и OutboxRepository. Если появится ещё один системный источник, можно выделить только запись перехода и адресный wake после успешного условного UPDATE для первых двух путей.

**Инварианты** Для AgentHub и DirectBatch переход Deferred → Ready делает System с разными причинами и адресным work wake. В DirectBatch дополнительно проверяется checkpoint_seq и обновляется consumer. Для BrowseHub переход делает Worker, пишет task_id, workstation_id и при наличии trace_id, будит lane, ожидает строго одну изменённую строку. Не переносить ветви provider_result_unknown в общий wake.

**Регрессия** Сравнить две одинаковые доставки, устаревший checkpoint_seq, неактивный intent, завершённую задачу, отказ UPDATE и исключение между transition и outbox. Проверить откат обоих эффектов, sequence, generation, actor и адрес wake.

**Прогон** `tests/Feature/Llm/Routing/AgentHubWebhookControllerTest.php`, `tests/Feature/Llm/Batch/DirectBatchSendGateAndWakeTest.php`, `tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php`, `tests/Feature/Procurement/Process/Execution/ProcessLedgerStoreTest.php`.

**Откат** Если появился лишний wake или потерялась корреляция, вернуть исходные ветви в той же транзакционной границе. Не генерировать вручную переходы для прежних поколений.

### F33. Версии удержаний в Ops, диагностике и recovery

**Сохранить** · 59 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Ops/Checks/PipelineMeasurements.php` | `activeHolds` 47–58 | 12 |
| `app/Services/Procurement/Process/Diagnostics/ProcessLedgerInspector.php` | `handlerHolds` 112–138 | 27 |
| `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php` | `heldStages` 400–411 | 12 |
| `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php` | `orderedHolds` 67–70<br>`heldHandlers` 141–144 | 8 |

Оставить раздельными проекции hold. Два коротких запроса отличаются упорядочиванием. Допустимо переиспользовать только выбор пар stage/version при совпадающем договоре о порядке. Общий фильтр активной версии сейчас изменит наблюдаемость или выдачу.

**Инварианты** Ops использует `StageCode::from` и строгое совпадение версии. ProcessLedgerInspector пропускает пустую стадию, показывает неизвестную непустую и запись без зарегистрированной версии. Recovery пропускает неизвестную стадию, но для известной при отсутствии версии использует версию строки. В Ops дополнительно действуют паузы при формировании результатов.

**Регрессия** Дать известную стадию с текущей, исторической и отсутствующей в реестре версией, неизвестную и пустую стадию. Сравнить ошибку Ops, порядок сообщения ledger, множество recovery и влияние паузы. Убедиться, что исторический hold при другой активной версии не блокирует выдачу.

**Прогон** `tests/Feature/Ops/SupervisorTest.php`, `tests/Unit/Ops/RulesTest.php`, `tests/Feature/Procurement/Process/Recovery/HandlerFaultRecoveryTest.php`, `tests/Feature/Procurement/Process/Recovery/StuckCheckTest.php`.

**Откат** Если появится ложное удержание или исчезнет диагностика, вернуть соответствующие фильтры. Не снимать фактические hold для проверки гипотезы.

### F34. Границы задержек и повторов

**Сохранить** · 46 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `app/Services/Ops/Delivery/DeliveryResult.php` | `BACKOFF` 11<br>`forAttempt` 19–30 | 13 |
| `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php` | `jitteredDelay` 1069–1078<br>`defer` 1080–1084<br>`nextRecoveryBackoffDelay` 1894–1902 | 24 |
| `app/Services/Procurement/Process/Execution/WorkFinalizer.php` | `complete` 86<br>`settle` 101 | 2 |
| `app/Services/Procurement/Document/PrepareHandler.php` | `prepare` 179, 305, 312 | 3 |
| `app/Services/Procurement/Screening/ScreeningHandler.php` | `execute` 105, 204, 239<br>`tryExecuteSecondOpinion` 417 | 4 |

Оставить локальные бюджеты и однострочные конструкторы StageDeferred. В девяти местах с StorageUnavailable вызов и так занимает по одной строке. Общий метод увеличит LOC. Универсальный backoff смешает ожидание удалённой работы, временное хранилище и доставку уведомлений.

**Инварианты** У Ops попытки 1–3 имеют задержки 60/300/900 с плюс 0–5, применяется максимум с retryAfter, затем Failed. У AgentHub база `min(3600, 15 × 2^min(8,n))` с неотрицательным целым n, разброс до 20% и границы 1–3600. WaitingRemoteJob использует next_poll_at. Отказ хранилища даёт 30 с от dbNow. Не заменять время БД на часы PHP и не относить такие отказы к handler_fault.

**Регрессия** Проверить Ops на попытках 1 и 4, внешний retryAfter больше окна, счётчик AgentHub null, строка, −1, 0, 8 и 9, разброс в пределах интервала, точный next_poll_at и время БД +30. Сопоставить расход попыток, причину и отсутствие нового hold.

**Прогон** `tests/Feature/Ops/DeliveryTest.php`, `tests/Unit/Procurement/Extraction/AgentHubRetryAndFailoverPolicyTest.php`, `tests/Feature/Procurement/Screening/ScreeningFinalizationTest.php`, `tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php`, `tests/Feature/Procurement/Process/Execution/WorkBudgetDeliveryTest.php`.

**Откат** При смещении due_at или расхода попытки вернуть локальные вычисления. Не перепланировать уже отложенные задачи массово.

### F35. Два режима готовности при ротации Rust

**Сохранить** · 44 LOC остаются, экономия **0 LOC**.

| Файл на HEAD | Символ и строки | LOC |
|---|---|---:|
| `tools/agelto-supervisor/src/supervisor.rs` | `rotate_blue_green` 341–362, 394–415 | 44 |

Сохранить два tokio::select! внутри `rotate_blue_green`. При третьем режиме готовности рассмотреть локальные функции обработки завершившегося PID без изменения владельца процессов. Не выносить общий цикл ожидания или макрос.

**Инварианты** Сохранить biased-порядок shutdown, таймер, green, blue и канал. В Process таймер разрешает продвижение, закрытый канал отключается. В Datagram таймер или закрытый канал вне shutdown завершают green с двухсекундным ожиданием. Для выхода дочернего процесса сначала очистка группы и reaping, затем проверка shutdown. Сохранить разницу текста раннего выхода и возврат оставшегося процесса.

**Регрессия** В `tools/agelto-supervisor/tests/supervisor_integration.rs` выполнить `zero_gap_blue_green_rotation_and_rollback_preserve_readiness`, `green_survives_stall_timeout_during_slow_blue_drain` и `graceful_shutdown_during_boot_and_rotation_emits_no_fault_alert`. Добавить одновременный timeout/exit, закрытие rx и shutdown в обоих режимах. Сверить readiness, число событий и отсутствие оставшихся дочерних процессов.

**Откат** При разрыве готовности, лишнем сигнале или живой группе после остановки вернуть предыдущий бинарник с прежней конфигурацией. Проверять только на изолированных тестовых процессах.

## Последовательность внедрения и приёмка

**Сначала эталоны.** Для каждого семейства сравнивать старый и предлагаемый код на одном наборе входов. Записать выходы, класс и сообщение исключения, количество SQL-вызовов и порядок побочных эффектов. Для часов, UUID и случайного разброса зафиксировать источник или сравнивать допустимые границы и связи, сохраняя различимость ID. Прогонять проверки на отдельном дереве с изолированной БД и поддельными внешними сервисами. Оплачиваемые обращения и отправка реальных уведомлений не требуются.

1. Взять F01–F04 как первые независимые изменения. Разделить перенос фильтра и подключение потребителей внутри F01, сохранив один откатываемый результат. Затем F05–F11. В F06 и F09 использовать одни и те же образцы форм, но сравнивать каждый формат с его базовым результатом. F08 должен остаться в слое репозиториев.
2. Выполнить F12–F15 и F18 по результатам сравнений. F01 и F13 изменяют разные части AgentHubAsyncGeneration. F07 касается поиска зависимостей. Не менять вместе с ним правила маршрутизации F24. После каждого переноса обновить номера строк по символам. Сохранять до 25 прямых PHP-файлов на каталог app. Для новых файлов проверять запас на фактической ветке.
3. Для F16–F17, F19–F22 зафиксировать отдельное решение и результаты условия включения до переноса. Не менять одновременно два механизма владения ресурсом или два протокола восстановления. Для F23–F35 оставить текущие границы. Возвращаться к ним при новом потребителе, изменении контракта или воспроизводимом расхождении, которое должно быть общим.
4. В изоляции для PHP выполнять `make core-test-file TEST_FILE=<путь из строки «Прогон»>` по каждому релевантному файлу, затем `make core-quality`, `php scripts/check-domain-boundaries.php` и `make ci-phpstan`. Дополнительно проверить `tests/Unit/Architecture/DirectorySizeGuardTest.php`. Для Rust выполнить `make ci-rust`, затем `make ci-kit-contract` с собранным бинарником. Интеграционные функции supervisor находятся в `tools/agelto-supervisor/tests/supervisor_integration.rs`.
5. Если затронуты выдача, лимиты, восстановление или аренда, выполнить все тесты `tests/Feature/Procurement/Process/Liveness/`. Принимаются только действующие running lease для свободных слотов с учётом уже занятых BrowseHub. Отложенный proxy_wait не вытесняет работающие стадии. При четырёх первичных загрузках и буфере 2 допускаются ещё два источника в prepare/screening. Пятый download запрещён. Приоритет extraction перед screening не должен блокировать разгрузку буфера. Временный отказ до отправки не тратит handler_fault. После claim доказательство отсутствия отправки привязывается к той же попытке.
6. Для Cleanup начинать с `php artisan cleanup:run --dry-run` в изоляции. Прямые изменения операционных таблиц, снятие пауз и списание резервов не входят в проверки. HTTP и объектное хранилище остаются за пределами транзакций БД. Для смет сохранить ADR 0011 — обязательны только exact, окно до 40 логических позиций, без read_only-заголовков в результате, повторно запрашиваются только пропуски. Публикация возможна после проверки всей партии.

**Общий откат.** Каждый перенос должен возвращаться к непосредственно предыдущему проверенному SHA вместе с потребителями и, при необходимости, совместимым бинарником. В production использовать штатный CD по SHA. Никаких миграций, изменения версий обработчиков, форматов очередей, перезаписи checkpoint или изменения фактов оплаты для этих переносов не предполагается. Если для предложения понадобится такое изменение, остановить именно это семейство и оценить совместимость отдельно. Проверить чтение данных новой версии прежним кодом до поставки. После будущего возврата проверить здоровье relay, reconcile, feed и project, продвижение работ, отсутствие новых удержаний и сохранение действовавших пауз.

## Вопросы Opus 5.5 High

Для одного прохода ревью достаточно дать решение по каждому ID или явно перечисленной группе — **принять**, **оставить раздельными** либо **нужно доказательство**. Для третьего варианта указать один недостающий факт, способ проверки и критерий успеха. Изменение состава плана сразу отражать в обеих суммах.

1. **F01–F04.** Подходит ли узкий `StringKeyMap` как единственная общая зависимость DTO, сервисов и репозиториев? Согласованы ли границы фильтрации, приоритеты CLI и точка разделения CSV до проверки заголовка? Эти четыре решения определяют 402 LOC.
2. **F05–F06, F09–F10, F19.** Достаточны ли попарные эталоны для различий между пустой XML-ячейкой и открывающим тегом, строкой с якорем и без него, сохранённой схемой screening и новым ответом? Какая из восьми стадий требует дополнительного исторического образца?
3. **F07–F08, F11, F20.** Допустим ли один trait с инициализацией readonly-свойств при сохранении проверок владельца? Подтверждают ли планы SQL и привязки, что перечисление когорт и определение неудачной работы можно менять независимо от допуска к выполнению?
4. **F12, F14–F18, F25–F26.** Кто владеет каталогом при потере подтверждения остановки GSFX на каждом пути? До ответа оставить F16 условным. Достаточно ли разграничены чтение потока, копирование и разрешение удаления, особенно при неполной записи?
5. **F13, F21–F24, F30, F32, F34.** Оправданы ли 7 LOC и единая таблица соответствия режимов F22 при двух финансовых протоколах? Какие доказательства исключают повторную отправку, смену retry epoch, повторный wake и потерю диагностического события? Нужна ли отдельная задача о порядке блокировок F30?
6. **F27–F29, F31, F33, F35.** Сохранить ли обёртку LedgerRow и независимые правила Ops, recovery и supervisor? Есть ли обязательный общий инвариант, для которого тест на паритет даст больше, чем общий исполнитель?
7. **Весь план.** Какие оценки H и C наиболее чувствительны к форматированию, дополнительным адаптерам и совместимости? Подтвердить либо пересчитать основной прогноз 785 LOC и условные 187 LOC. Не засчитывать сохранённые дубли и изменения предыдущих волн.
