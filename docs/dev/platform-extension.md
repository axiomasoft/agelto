---
audience: dev
type: howto
status: living
---

# Расширение площадки

Как подключить новую площадку-источник (по образцу ЕИС) и что система проверяет сама.
Общую схему сбора см. в [процессе сбора](crawling-pipeline.md), сетевую часть — в
[сетевом слое](network-layer.md).

В [локальном режиме](runbooks/local-stack.md) один экземпляр обслуживает несколько площадок.
У них общие PostgreSQL, intel, очереди, объектное хранилище, резервы диска и глобальные паузы.
Сохраните `AGELTO_INSTANCE` при добавлении адаптера. Смена имени выберет другие тома Compose.
Имя установки (`agelto_dev` / `agelto_prod`) совместимо со второй площадкой. В штатном реестре пока только ЕИС,
`JsonProcurement` используется в тестах.

## Из чего состоит площадка

Площадка — это **определение** (`PlatformDefinition`), собранное только из конфигурации, и набор
**реализаций возможностей**, которые определение называет по имени класса.

```mermaid
flowchart LR
  CFG["config/platforms.php<br/>definitions: код => провайдер"] --> REG[PlatformRegistry]
  POL["config/platforms/&lt;код&gt;.php<br/>политика площадки"] --> PRV["&lt;Код&gt;Definition<br/>PlatformDefinitionProvider"]
  REG --> PRV
  PRV --> DEF[PlatformDefinition]
  REG --> VAL[PlatformBootValidator]
  DEF --> CAP["возможности: listing, detail,<br/>status, documents, partitioning"]
  DEF --> TGT[SourceTargetDefinitions]
  TGT --> SYNC["platform:sync-catalog"]
  SYNC --> CAT[(каталог целей и бюджетов)]
  CAP --> STG[обработчики стадий процесса]
```

| Часть определения | Что задаёт |
|:--|:--|
| `code`, `version` | Код площадки (`PlatformCode`) и версия адаптера |
| `registries` | Реестры площадки (`RegistryDefinition`: код и тип первичного идентификатора, например `fz44 → registry:44fz`) |
| `endpoints` | Конечные точки: код, ключ цели, URL и `RequestProfile` (таймауты, размеры, попытки, повторы, тип ответа) |
| `listing`, `detail`, `status`, `documents`, `partitioning` | Возможность либо `Supported*Capability(реализация, конечные точки)`, либо `UnsupportedCapability(причина)` |
| `checks` | Диагностические проверки площадки (`process:diagnose`) |
| `sourceTargets` | Цели каталога: origin, профили запросов и бюджеты origin/route/egress |
| `extension`, `uiExtension` | Площадочные поля закупки и их отображение в панели |
| `acquisitionProfile` | Фильтр и подготовка профиля обхода |
| `stageRouteProfiles`, `documentRefererResolver`, `challengeDetector` | Профили маршрутов по стадиям, Referer для скачивания, распознавание challenge |

Реализации возможностей — это классы, реализующие контракты из
`app/Services/Procurement/Platform/Contracts/`: `ListingSource::fetch`, `DetailSource::fetch`,
`StatusSource::refresh`, `DocumentAccessResolver::resolve`, `ListingPartitioner::split`.
Они возвращают нейтральные результаты (получено / отложено / заблокировано / позиция отклонена),
а повторы, редиректы, аренды, здоровье и запись состояния принадлежат ядру, а не парсеру.
Сетевые запросы адаптер делает только через узкий порт `PlatformOutbound`.

## Как добавить площадку

1. **Код.** Выберите код по шаблону `^[a-z][a-z0-9_]{0,31}$`. Создайте `app/Services/Platforms/<Код>/` с провайдером определения
   (`implements PlatformDefinitionProvider`) и реализациями возможностей. Конструктор провайдера
   принимает либо ничего, либо только `Illuminate\Contracts\Config\Repository`. `definition()`
   обязан быть чистым — без сети, БД и записи на диск.
2. **Политика.** Положите настройки в `config/platforms/<код>.php` (конечные точки, профили
   запросов, бюджеты, часовой пояс источника, размеры блоков). Неизвестные ключи и приведение
   типов запрещены, ошибка называет путь настройки.
3. **Регистрация.** Добавьте строку `'<код>' => <Код>Definition::class` в `definitions`
   файла `config/platforms.php`. Ключ верхнего уровня с кодом площадки в этом файле запрещён —
   его перекрыл бы вложенный файл.
4. **Проверка.** `php artisan platform:validate <код>` проверяет определение и политику без БД и сети.
   Добавьте манифест контрактного набора и проверьте архитектурные тесты (см. ниже).
5. **Данные.** Для площадочной записи закупки добавьте модель в `app/Models/Platforms/<Код>/` (таблица
   `prc_<код>_details`), фабрику и сидер платформы (`database/seeders/Platforms/`).
   После применения миграций и регистрации площадки и реестров в целевой БД выполните
   `php artisan platform:sync-catalog --platform=<код>`. Команда изменяет каталог целей,
   бюджетов и состояния здоровья. Для проверки только на чтение её пропустите.
6. **Панель.** Если нужно показать площадочные поля, реализуйте `PlatformUiExtension` и укажите
   его в `uiExtension`. Отдельных ресурсов и страниц площадка не создаёт.

## Профиль локального сбора

В `acquisitionProfile` передайте `AcquisitionProfileDescriptor` с классом фильтра
(наследник `Spatie\LaravelData\Data`), реализацией `AcquisitionProfilePreparer` и непустым
описанием области сбора `scopeMessage`. Используйте активный профиль с проверенными
ID, версией и реестром этой площадки. Для локального сбора нужны listing, разбиение
с реализацией обоих контрактов `ListingPartitioner` и `ListingFilterCodec` и карточка
с `DetailPartsSource`. Метод `parts()` возвращает упорядоченный непустой список частей.
Первую часть используют для проверки согласованности. Метод `fetchPart()` возвращает данные
и оценки только запрошенной части.

Для listing и detail проверьте первую конечную точку каждой стадии,
совпадение `adapterContract` с активной целью в каталоге, правила разбора, версию маршрутов
и наличие включённых маршрутов в пуле. Проверка `ProcurementPreflightProfile` с внутренним
параметром `--collection` допускает площадку без загрузки документов. Карточка сохраняет
ссылки, загрузку разрешают отдельно.

По [инструкции локального запуска](runbooks/local-stack.md) используйте
`scripts/ops/local-run --check` и `--check-ready` с параметрами профиля, датами, оператором
и UUID команды. Для добавления другого профиля к идущему ручному сбору есть `--check-add`.
Эти проверки не начинают обход. Подтверждения BrowseHub проверяются в пространстве имён
площадки по `--browsehub-acks=N`. HTTP-профилю другой площадки не нужны семь подтверждений ЕИС.
Дополнительные проверки регистрируйте явно в `scripts/ops/platforms/preflight.php`.
Пресет `scripts/ops/eis-2025` предназначен для первого запуска ЕИС.

## Загрузка и изоляция документов

- Для `SupportedDocumentAccessCapability` задайте реализацию `DocumentAccessResolver` и
  непустой список конечных точек. Для прямой ссылки `CatalogDocumentAccess` требует активную
  цель скачивания этой площадки с тем же origin и единственным профилем `binary`.
  Если подпись ссылки истекает, реализуйте получение свежей ссылки в резолвере адаптера.
- По умолчанию зарегистрированная площадка без `settingsFields` использует `http_only`.
  Для управления транспортом через настройки передайте `DownloadSettingsFields` с именами
  четырёх свойств `DocumentAcquisitionSettings`. Валидатор проверяет наличие свойств и префикс
  `<код>_`. Добавьте миграцию значений. Режим `mode` принимает `http_only`, `browser_only` или
  `http_then_browser_fallback`. Пустой `route` оставляет профиль стадии `download` или общий
  профиль по умолчанию. `maxFailures` задаёт порог ошибок HTTP (целое число),
  `immediateFallback` разрешает немедленный переход при challenge (логический флаг).
  Если при чтении объявленных полей возникает `MissingSettings` или `QueryException`, обработчик
  использует HTTP с переходом в браузер после трёх ошибок или сразу при challenge.
  Проверьте маршрут и доступность BrowseHub.
- Для именованного маршрута HTTP укажите `stageRouteProfiles['download']` и проверьте
  существование выбранного ключа в Proxyma. Если профиль стадии не объявлен или выбранный
  ключ отсутствует, `RuntimeDownloadHandler` запрашивает профиль по умолчанию. Значение
  `route` из панели само по себе не закрепляет HTTP за отдельным пулом.
  Обработчик читает настройки один раз на выполнение и передаёт их в `DownloadHandler`.
- В `platforms.<код>.documents_allowed_hosts` перечислите точные DNS-имена в нижнем регистре,
  без схемы, IP, масок и завершающей точки. Передавайте код явно в `SourceTargetValidator`.
  Без кода выбирается `platforms.legacy_document_platform`, для неё возможна замена списка
  через `documents.allowed_hosts`. Допустим HTTPS на стандартном порту без учётных данных.
- При постановке и получении задания BrowseHub `PlatformRedirectHosts` проверяет пространство
  имён задания и исходный хост. Переход на другой хост требует корректного списка с обоими
  именами. Если две площадки используют `shared.test`, разрешение первой на `alpha.test`
  не распространяется на вторую. HTTP использует цели текущего определения.

## Очистка

Для приёмки оставьте `BLOB_RETENTION_ENABLED=false` и `DOCUMENT_REPRESENTATION_GC_ENABLED=false`.
Область каждого прохода проверяйте по [правилам хранения](runbooks/document-retention.md).
Явный список `BLOB_RETENTION_PLATFORMS` содержит коды через запятую. Для каждого нужен свой
список хостов, для оригинала также действующая цель повторной загрузки по HTTPS.
Явно пустой список исключает очистку оригиналов, представлений после вытеснения и проход по TTL.
Если переменная отсутствует, первые две операции ограничены прежней площадкой, а TTL охватывает
все площадки. Проверка блобов без владельцев учитывает все ссылки отдельно.

## Проверка определения при загрузке приложения

`PlatformRegistry` собирает определения из `platforms.definitions`, а `PlatformBootValidator`
отвергает определение, если:

- реализация возможности отсутствует или не реализует нужный контракт (классы проверяются
  рефлексией, без создания объектов);
- повторяется код реестра или пространство первичного идентификатора внутри площадки;
- полный таймаут одной физической попытки + `outbound.scheduling.max_inline_wait_seconds` +
  `process.execution.finalization_reserve_seconds` не помещается в `process.stages.<стадия>.slice`
  вызывающей стадии (равенство допустимо; запас меньше 15 секунд отвергается). Ошибка называет
  `platforms.<код>.endpoints.<точка>.profile.total_seconds` и участвующие настройки;
- расширение, UI-расширение, Referer-резолвер или детектор вызова не реализуют свои контракты.

Идентификатор источника (`SourceIdentity`: площадка, тип, значение) сохраняет регистр, пробелы и
Unicode; пустая строка, NUL, неверный UTF-8 и длина больше 200 символов запрещены. Новая политика
не копирует бюджеты origin и класс трафика в адаптер — единственный владелец лимитов, допусков и
TLS — сетевой слой.

## Правила для адаптера

- Листинг: запрос получает `ListingRequest` и контекст выполнения; невалидный листинг даёт
  частичную оценку без следующего курсора и без признака завершения. Раздел «открытый» или
  «неполный» объявляется по сравнению последовательных проходов (`ListingFinalizer`, хеш `fullDigest`), а не одним
  ответом. Постраничный листинг не обещает абсолютной полноты изменяемого источника.
- Время наблюдения (`observedAt` результата стадии: `ListingResult`, `DetailResult`, `StatusResult`) финализатор
  передаёт в `source_observed_at` закупки; по нему упорядочиваются дневные снимки.
- Разбор карточки возвращает нормализованные общие сведения, документы, журнал и результаты;
  законно пустой список документов сохраняет обязательный контейнер. Неверный селектор — ошибка
  проверки, а не пустая карточка.
- Отказ без результата не превращается в пустую карточку: `FetchDeferred` хранит точный `RetryAt`,
  `FetchBlocked` и `FetchItemRejected` несут причину. Мост `FetchOutcomeBridge` переводит их в
  причины ядра (`rate_limit`, `capacity_wait`, `target_cooldown`, `handler_hold`, `policy_review`);
  итоговое состояние пишет `WorkFinalizer`.
- Отказ позиции (`StageFailedItem`) возможен только с сохранённым артефактом и совпадающим
  хешем тела; при нарушении схемы стадия блокируется с `handler_hold`.

## Где лежит код площадки

Площадка занимает `Platforms/<Код>` в каждом слое: `app/{Services,Dto,Enums,Models,Filament}`,
`database/{factories,seeders}`, `tests/{Unit,Feature,Fixtures,Support}`; пространство имён
совпадает с путём. Подкаталоги сервиса ограничены одним уровнем (`Card`, `Csv`, `Listing`,
`Status`, `Documents`, `Filters`, `Validators`, `Diagnostics`, `Persistence`). Формы и схемы
площадки лежат вне обнаружения ресурсов Filament (`app/Filament/Resources`).

Зависимости проверяют архитектурные тесты:

- `PlatformsDomainLayoutTest` — раскладка по слоям, запрет импортов между площадками (даже
  через исключения), запрет старых имён; парсеры и UI не получают права на модели и репозитории
  ядра сверх явных ролей (`Tests\Support\Architecture\PlatformSourceRules`);
- `PlatformExtensionContractTest` — литералы конкретной площадки допустимы только в её адаптере,
  дескрипторе, конфигурации и сидерах;
- `PlatformsBaselineOriginTest` — запрещает прятать постоянные роли в «временных» исключениях.

## Контрактные тесты

`tests/Support/Platforms/Contract/` — офлайн-набор `AdapterContractKit`. Он берёт реальные
определения из `PlatformRegistry` и требует манифест для каждой площадки; манифесты регистрирует
`ContractRegistry` (сейчас ЕИС и тестовая площадка `JsonProcurement`). Новая площадка добавляет
манифест и строку регистрации; общий набор не знает ни CSV, ни DOM, ни кодов и адресов площадок.

Обязательные случаи определяются объявленными возможностями.

| Возможность | Сценарии |
|:--|:--|
| `listing` | `valid`, `empty`, `truncated`, `overflow`, `loop`, `identity_determinism` |
| `detail` | `valid`, `required_sections`, `wrong_identity`, `status`, `redaction` |
| `partitioning` | `split`, `bounds` |
| `status` | `valid`, `unknown` |
| `documents` | `valid`, `expired` |

Для `UnsupportedCapability` набор отвергает фикстуры. При подключении источника без listing
или detail учтите отдельную проверку в `AdapterContractKitTest`. Сейчас она требует сценарии
обеих стадий для каждого манифеста. Для такого источника привяжите эту проверку к объявленным
возможностям, сохранив покрытие действующих площадок.

Дополнительные обязательные проверки
внесите в `additionalRequired`. Разместите ответы внутри `tests/Fixtures/` без символьных ссылок
и зарегистрируйте их SHA-256 в `contract_fixtures` файла `tests/Fixtures/ProcessCore/manifest.json`.
Для регистрации классов в конфигурации и `ContractRegistry` проверьте точечные разрешения
`PlatformSourceRules::rolePermissions()`.

В [изолированном окружении](runbooks/process-test-rig.md) проверьте контракт, сборку определения,
подготовку профиля, независимость транспорта, редиректов и области GC.

```bash
make core-test-file TEST_FILE=tests/Unit/Architecture/PlatformsDomainLayoutTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/PlatformExtensionContractTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/PlatformContractSupportTest.php
make core-test-file TEST_FILE=tests/Feature/Platforms/Contracts/AdapterContractKitTest.php
make core-test-file TEST_FILE=tests/Feature/Platforms/Contracts/PlatformBootValidationTest.php
make core-test-file TEST_FILE=tests/Feature/Platforms/Contracts/ProcurementPreflightProfileTest.php
make core-test-file TEST_FILE=tests/Feature/Platforms/Contracts/PlatformDownloadSettingsTest.php
make core-test-file TEST_FILE=tests/Feature/Platforms/Contracts/PlatformChallengeResolverTest.php
make core-test-file TEST_FILE=tests/Unit/Procurement/Acquisition/Runtime/PlatformRedirectHostsTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RetentionPlatformsTest.php
```

Повторите проверки с данными нового адаптера. Нужны отдельные случаи для двух площадок
с общим хостом и разными маршрутами, истёкшей ссылки и отзыва разрешения между отбором
и захватом задания GC. Реальные удаления допускаются только на изолированных тестовых данных.

## Контракт данных адаптера

`ListingSource` возвращает страницу листинга с оценкой полноты (`ResponseAssessment`); неразобранная страница
не двигает курсор. `DetailSource` возвращает нормализованный снимок закупки: общие сведения, документы, журнал и
результаты в частях `SnapshotPart`; доменная запись остаётся общей. Часовой пояс источника адаптер использует для построения
`sourceUpdatedBefore`; уже сохранённый интервал не пересчитывается при смене настройки.
Бюджеты запросов считаются по origin и принадлежат сетевому слою: допуск запроса проверяет он,
а не адаптер.
