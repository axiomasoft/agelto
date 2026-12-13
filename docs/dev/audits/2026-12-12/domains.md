---
audience: dev
type: reference
status: living
---

# Где находится SQL и как разнести тесты по поддоменам

Исходный срез — `7efea270`, контрольный — рабочее дерево после переноса BrowseHub, повторного использования результатов, телеметрии и отбора сложных смет. Инвентарь обнаружил **551 место обращения к данным вне репозиториев в 131 файле**. В контрольном срезе осталось **459 в 124 файлах**. Разница — 92 места, или 16,7% исходного количества. Это первая часть рефакторинга.

## Метод измерения

Из корня репозитория запустить на PHP CLI без подключения к Laravel и базе данных.

```bash
php scripts/audit-domain-layout.php > /tmp/agelto-domains.json
base=$(mktemp -d)
git archive 7efea270 app tests | tar -xf - -C "$base"
php scripts/audit-domain-layout.php "$base" > /tmp/agelto-domains-before.json
```

[Скрипт](https://github.com/axiomasoft/agelto/blob/main/scripts/audit-domain-layout.php) выводит JSON с итогами по слоям и каталогам, а также путём, строкой и методом каждого вызова. [Анализатор токенов](https://github.com/axiomasoft/agelto/blob/main/tests/Support/Architecture/QuerySites.php) считает вызовы фасада DB для выполнения SQL, построение запроса через `table` и `query`, чтение `LedgerRow`, `SqlRow`, `ProviderRow` и распространённые методы raw. Он не учитывает транзакции, комментарии, обычные строковые литералы, динамические вызовы, переименованные импорты и большинство обращений Eloquent. Вызов `table()->whereRaw()` даёт два места в исходниках. Для оценки времени БД нужны другие данные. Числа ниже не говорят о частоте исполнения или числе запросов к PostgreSQL.

| Срез | Весь app | Репозитории | Сервисы | HTTP | Прочие слои |
|---|---:|---:|---:|---:|---:|
| До | 1 198 | 647 | 432 | 2 | 117 |
| После | 1 196 | 737 | 343 | 0 | 116 |

В оставшихся 116 местах лидируют консольные команды (42), действия (29) и Filament (27). У Filament 22 места — raw-выражения. Переносить их нужно вместе с сортировкой, фильтрами и ограничениями видимости. Запрос под таблицу Filament может возвращать типизированный Builder, а команда изменения должна сама завершать запись. Возвращать наружу Builder для произвольной модификации состояния процесса опасно.

## Что уже разделено

| Владелец данных | Изменение | Контракт |
|---|---|---|
| `Repositories/Procurement/BrowseHub` | 39 мест исчезли из сервисов BrowseHub. Контроллер v1 получает связь с работой из репозитория, привязку профиля читает штатный WorkstationRepository | Один предикат допуска для выбора кандидата и повторной проверки под блокировкой. Сначала блокируется владелец, затем связь с задачей. Запись результата и пробуждение в транзакции вызывающего кода |
| `Repositories/Procurement/Ai/Benchmark` | Выборка сложных смет перенесена из консольной команды в [HardEstimateCandidateRepository](https://github.com/axiomasoft/agelto/blob/main/app/Repositories/Procurement/Ai/Benchmark/HardEstimateCandidateRepository.php) | При последовательном чтении кандидатов остаются стабильными порядок и признаки сложности |
| `Repositories/Procurement/Ai/Reuse` | Вынесено 9 мест из `AnalysisReuseService` | Репозиторий выбирает источник по исходному файлу, представлению, рецепту, схеме и публикации. Сервис решает, когда можно повторить результат |
| `Repositories/Procurement/Estimate`, `Procurement/BrowseHub`, `Repositories/Llm` | Из `EstimatePipelineTelemetryService` удалено 41 место. Очереди, сметы, рабочие станции и счета читаются разными запросами | Форма снимка, валюты, независимые страницы и порядок строк сохранены. В сервисе остались сборка снимка и настройки |

[Архитектурная проверка](https://github.com/axiomasoft/agelto/blob/main/tests/Unit/Architecture/BrowseHubQueryBoundaryTest.php) отслеживает возврат прямых запросов в эти сервисы и контроллер. Реестр каталогов расширен на BrowseHub и Estimate. Допустимое число файлов на каталог не увеличивалось. Встроенный SQL в репозиториях оправдан для `SKIP LOCKED`, блокировок строк, UPSERT, агрегаций и атомарных смен состояния.

## Очередность следующего переноса

| Приоритет и объём в сервисах | Какие классы разбирать первыми | Что выделить | Что должно остаться истинным |
|---|---|---|---|
| 1. Acquisition, 24 | AcquisitionScheduler 9, ListingRecovery 4, DesktopBrowserListingTransport 2 | `Procurement/Crawler` для блокировки расписания и сдвига окна, `Procurement/BrowseHub` для поиска задачи. Решение о покрытии окна оставить в доменной политике | Два тика создают один запуск. Смена редакции профиля не закрывает старое окно по неполному обходу. Невозможный cron не прерывает остальных |
| 2. Document, 47 | ProcurementSiblingDeduplicator 16, StoredDocumentWriter 12, PrepareWorkspace 9 | `Document/Dedup` для кандидатов и связей, `Document/Storage` для версии и резерва. Чтение байтов вынести за долгие блокировки с повторной проверкой версии перед записью | Удалённый или усечённый объект не подтверждает совпадение. Смена поколения во время чтения запрещает публикацию. Один блоб, одна версия, один расход ёмкости |
| 3. Extraction, 48 | LaunchCandidateAnalysisAction 7, SelectPrimaryEstimateAction 4, EstimatePublisher 4 | `Ai/Execution` для заявок и кандидатов, `Estimate/Publication` для согласованной активации. Цена и маршрутизация остаются в ControLlm | Конкурентный выбор основного результата даёт одного победителя. Историческая принятая публикация неизменна. Повтор после сбоя не создаёт второго списания |
| 4. Process, 60 | PipelineDiagnosticsInspector 16, ProcessLedgerInspector 13, RawArtifactRetention 7 | Отдельные чтения диагностик, курсор очистки и команда удаления под блокировками | Не блокировать выдачу работ отчётами. Пауза, истечение аренды и повторное подтверждение сохраняют единственное конечное событие |
| 5. Proxyma, 102 | SourceTargetProxymaSynchronizer 29, CallerOutbound 22, CallerExecutionPort 18 | Интеграция каталога и состояния вызывающего процесса. Записи в таблицы пакета оставлять за его контрактами | Та же изоляция арендаторов, расход квоты и порядок взятия блокировок. На отказе до отправки лимит одновременных запросов немедленно освобождается, списанный бюджет попытки сохраняется |

Для каждого переноса сначала зафиксировать входы, результаты, порядок блокировок и атомарную границу тестом. Затем вынести связанный набор запросов, переключить потребителя и запретить возврат прямых запросов в этот узел. Не объединять с заменой алгоритма или созданием индекса. Проверять планы на копии с характерной кардинальностью и перекосом по площадкам. Время оценивать несколькими прогонами на одном срезе по p50 и p95, прочитанным блокам, ожиданию блокировок и числу запросов на одну принятую закупку.

## Дерево тестов

Исходный инвентарь содержал 650 файлов с окончанием `Test.php`. В контрольном срезе их 654 — 135 Unit, 486 Feature и 33 Integration. Это количество файлов по физическому пути. Например, `ProcessPipelineE2eTest` лежит в Feature, а [phpunit.xml](https://github.com/axiomasoft/agelto/blob/main/phpunit.xml) запускает его последовательно в Integration. В каталогах `ProcessCore` находится 227 файлов, в `Procurement` — 182. У Feature наиболее крупные прямые каталоги — Filament (45), ProcessCore/Network (41), Ai (40), ProcessCore/Llm (37), ProcessCore/Acquisition (31), корень Procurement (30), ProcessCore/Execution (30).

**Правило размещения** — тип исполнения, затем владелец бизнес-решения, затем поддомен. UI, CLI и HTTP для конкретного процесса остаются внутри его поддомена. Общие проверки видимости панели или изоляции тестов живут отдельно. Это сохраняет настройку транзакций и разных типов базы в [Pest.php](https://github.com/axiomasoft/agelto/blob/main/tests/Pest.php).

| Исходная группа | Целевой путь после Unit, Feature или Integration | Граница |
|---|---|---|
| Crawler и ProcessCore/Acquisition | `Procurement/Acquisition/{Schedule,Listing,Details,Refresh}` | Выбор источника, покрытие, сохранение карточки |
| Парсеры площадок | `Platforms/Eis/{Listing,Card,Documents}` | Факты конкретной площадки. Универсальные тесты второго адаптера остаются в общей группе контрактов |
| Document, ProcessCore/Documents, Procurement/Prepare | `Procurement/Document/{Download,Storage,Dedup,Prepare,Archive}` | Байты, версии, извлечение и происхождение представления |
| Ai, ProcessCore/Llm и часть Procurement | `Procurement/{Screening,Extraction,Estimate,Evaluation}` | Предметные проверки классификации, строк, разделов, публикации и качества |
| Llm и остальные ProcessCore/Llm | `Llm/{Routing,Accounting,Prompts,Assets,Recovery}` | Обязательства перед пакетом для любого вида документа |
| Network и Desktop | `Procurement/BrowseHub`, `Procurement/Network/Proxyma` | Контракт приложения. Независимые тесты самого пакета остаются в его проекте |
| Execution, Observability и общие межпроцессные тесты | `Procurement/Process/{Execution,Control,Recovery,Projection}` | Инварианты ядра, независимые от конкретного этапа |
| Сквозные и нагрузочные сценарии | `Integration/Procurement/{E2e,Concurrency,Load}` | Реальные процессы, соединения и явная сериализация. Отдельно сохранить выборку Load |

Из корневых каталогов Crawler и Document перенесены 42 файла. Для 30 функциональных и пяти модульных тестов обхода созданы поддомены в `Procurement/Acquisition`. Семь функциональных тестов документов перешли в `Procurement/Document`. Смешанные сценарии с постоянными данными и процессом обхода остались у владельца процесса. Специализированные тесты парсеров площадки размещаются в Platforms. В двух файлах изменена глубина относительного пути к общей фикстуре. Для остальных 40 содержимое сохранено побайтно. В карте переносов записаны прежние пути и SHA-256. В инвентаре 133 сценариев парсеров сохранены исходные идентификаторы и хеши оригиналов.

Отдельно проверены изменения в BrowseHub на [контракте v1](https://github.com/axiomasoft/agelto/blob/main/tests/Feature/Procurement/BrowseHub/LegacyDesktopV1ContractTest.php) и [multipart](https://github.com/axiomasoft/agelto/blob/main/tests/Feature/Procurement/BrowseHub/MultipartOptionsTest.php). Общая [фикстура S3](https://github.com/axiomasoft/agelto/blob/main/tests/Support/Procurement/BrowseHub/MultipartFixture.php) проверяет адрес, bucket и активную тестовую базу, создаёт уникальный каталог и очищает его. Тесты самого Process Core и папки Ai, Filament, Llm пока сохраняют прежние пути.

### Как переносить без потери сценариев

1. Сохранить исходные JUnit с именами наборов, файлами, параметризованными вариантами, результатами и числом проверок. Переносить один поддомен за коммит и не менять семантику в этом коммите.
2. Обновить namespace, `require_once`, относительные пути и фикстуры. Зеркалировать владельца в `tests/Support` и `tests/Fixtures`. Оставить общие часы, изоляцию БД и сетевые заглушки в инфраструктуре.
3. Сверить выборки в [rig.py](https://github.com/axiomasoft/agelto/blob/main/docker/tests/process-core/rig.py), его [тесте](https://github.com/axiomasoft/agelto/blob/main/docker/tests/process-core/test_rig.py), phpunit.xml, Pest, профилях мутаций и CI. Набор acquisition охватывает поддомены обхода, documents — весь каталог документов, network — адаптер BrowseHub. Устранена ссылка на удалённый FinalCutoverTest. Вместо него запускаются действующие ProcessControlResourcesTest, P23ScheduleRegistrationTest и ApplicationReadinessTest. Добавлена проверка существования файлов всех наборов.
4. Для сценариев исходной приёмки использовать фактически читаемые `platforms-move-map.json` и `scenario-transfers.json` из `tests/Fixtures/ProcessCore`. Не переписывать `original-executed-scenarios.json`. Удалённый сценарий требует обоснования и прослеживаемой замены. Новый тест не компенсирует исчезновение старого.
5. Сверить `make baseline-refresh` с diff только после проверки содержимого. Повторить целевой набор и регрессию. Сравнить JUnit по сценариям и вариантам данных. Новый путь должен отбираться и командой поддомена, и полным набором без пропусков или двойного исполнения.
