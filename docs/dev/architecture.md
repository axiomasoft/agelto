---
audience: dev
type: explanation
status: living
---

# Архитектура

## Границы и принципы системы

Agelto — внутренний инструмент операторов и контур накопления данных для последующего обучения
локальной модели; публичного API в текущем продукте нет. Архитектурное требование: URL,
форматы и извлечение площадки живут в её адаптере, а общие закупочные сущности и статусы остаются
площадко-агностичными. Текущие нарушения этого требования перечислены ниже.
История закупки сохраняется отдельно от её текущего состояния, поэтому
переобход не затирает уже наблюдённый факт.

Технический порядок работы: HTTP — основной транспорт, браузер — запасной путь для клиентского
рендеринга; дорогое AI-извлечение следует за дешёвым скринингом. Долгие стадии исполняются
идемпотентными jobs с артефактами и операционным следом, а не в HTTP-запросе. Подробные контракты
этих границ находятся в [`crawling-pipeline.md`](crawling-pipeline.md),
[`document-pipeline.md`](document-pipeline.md) и [`llm-providers.md`](llm-providers.md).

## Изоляция площадок

Код площадки живёт в `Platforms/<Code>` на каждом слое (`app/Services`, `Dto`, `Enums`, `Models`,
`Filament`), а подключается через определение (`PlatformDefinition`), которое отдаёт провайдер
из `config/platforms.php` → `definitions`. Общий слой выбирает источник, фильтр и разбор карточки
по точному коду площадки и не подставляет ЕИС для неизвестной: отсутствие регистрации прерывает
обработку явной ошибкой.

Организации принимают типизированные непрозрачные идентификаторы `(platformCode, type, value)`;
типы и разбор принадлежат адаптеру площадки ([база данных](database.md)).

Подключение второй реальной площадки пока не проверялось, поэтому общая изоляция подтверждена
только статически. Заведомо ЕИС-специфичные места вне `Platforms/Eis`: `ReleaseStateReadiness`
требует начальные данные ЕИС (`eis` / `fz44`, профили, соответствия статусов) как условие
готовности приложения; ЕИС-специфичны также модель `EisDetails`, тип `EisProcedureType` и фильтр
`EisSearchFilter`, лежащие в `Models`, `Enums` и `Dto` под `Platforms/Eis`. Порядок добавления
площадки — [расширение платформ](platform-extension.md).

## Домены

Структура `app/**` плоская, без модулей: четыре домена по короткому префиксу таблицы и
`Platforms/<Code>` для кода конкретной площадки во всех слоях.

| Домен | Префикс | Что покрывает |
|:--|:--|:--|
| `Procurement` | `prc_*` | Единый домен закупок: заказы, документы, сметы, AI-подомен предметки (анализы/датасет), crawling-инфраструктура, площадки, логи |
| `Reference` | `ref_*` | Общие справочники: ОКПД2, КТРУ, ОКВЭД2, КБК |
| `Organization` | `org_*` | Организации |
| `Llm` | `llm_*` | Провайдер-агностичный слой моделей: каталог, аккаунты, политики маршрутизации, инструкции, словари парсинга, учёт вызовов |
| `Platforms/<Code>` | существующие таблицы сохраняются | Форматы, URL, парсеры, DTO, extension models и form/schema компоненты конкретной площадки; ЕИС — `Platforms/Eis`, таблица `prc_eis_details` |

Таксономия `prc_`-мегадомена — осознанное решение, а не девятипрефиксная схема из раннего ТЗ;
закреплена ADR [`adr/0001-prc-megadomain.md`](adr/0001-prc-megadomain.md).

## Модель хранения

Топология — **одна БД**: физическое разделение не подтверждено измерениями (из пяти критериев
разделения требуемые два одновременно не выполняются). Данные делятся не на «чистые» и «грязные»,
а по темпу и сроку жизни:

| Класс | Таблицы | Режим хранения |
|:--|:--|:--|
| **Поток** | `prc_events`, `llm_provider_calls`, журнал работы Process Core | `prc_events` партиционирована `pg_partman`; удаление старых партиций выключено |
| **Состояние** | `prc_procurements`, `prc_documents`, `prc_revisions` | обновляется вперёд ревизиями; `prc_revisions` — доменный аудит и тоже партиционирована, без удаления |
| **Продукт** | `prc_estimates` и дочерние таблицы, `org_organizations` | редкая запись, вечное хранение, основное чтение |

Несущие правила:

1. Поток однонаправленный `crawl → document → analysis → estimate`; сбор только дописывает вперёд
   и не переписывает продукт (исключение — `org_organizations`: детальная стадия карточки
   создаёт и обновляет её строки через `OrganizationResolver`).
2. Продукт должен быть неизменяемым после верификации: новая версия вместо `UPDATE` (пока не
   реализовано, ждёт стабилизации сметной модели).
3. Логическая граница вокруг продукта — схемы `pub` / `raw` в одной базе (не реализовано; механизм —
   `search_path` в `config/database.php`, сейчас жёстко `public`).
4. Выдача не должна ходить в живые таблицы парсинга: кэш вне Postgres (Redis), курсорная
   пагинация, ограничение частоты. API выдачи пока нет.

Пункты 2–4 — отдельная работа, а не доработка. Возврат к двум БД рассматривается только при
проверяемых условиях (разные индексы, `fillfactor` и retention у контуров либо доля закупок со
сметами в единицах процентов при двух критериях разделения одновременно) и решением владельца.
Партиционирование и хранение — [база данных](database.md#партиционирование-и-хранение).

## Раскладка `app/**` по слоям

Корневого слоя `app/Process/**` нет: процессная когезия держится на уровне подпапок сервиса,
а не корневого слоя:

- `Controllers/` — только HTTP: auth, validate, delegate to Action/Service/Job dispatch, response.
- `Repositories/` — read/write доступ к `prc_*`/`org_*`/`llm_*`; `*ReadRepository`/`*StoreRepository`
  Персистентность — ТОЛЬКО через них (не сквозной Eloquent из сервисов).
- `Services/Procurement/` — стадии пайплайна документа и сметы: `Detail/`, `Document/`, `Prepare/`,
  `Screening/`, `Extraction/`, `Estimate/`, `Parsing/`; ядро оркестрации — `Process/` (допуск, аренды,
  демоны, проекции, диагностика), [Process Core](process-core.md).
- `Services/Platforms/<Code>/` — адаптеры одной площадки; те же корни `Platforms/<Code>` в DTO,
  Enums, Models, Filament, фабриках и сидерах. Таблица `prc_eis_details` сохранена. Границы —
  [расширение платформ](platform-extension.md#где-лежит-код-площадки).
- `Services/Procurement/Network/` и `Services/Procurement/Proxyma/` — исходящий трафик: политика,
  каталог целей, вызывающая сторона и транспорт поверх пакета Proxyma ([сетевой слой](network-layer.md)).
  `Proxy/ProxyBindingResolver` связывает профили маршрутов с привязками.
- `Services/Llm/` — слой моделей: `Routing/SmartTargetResolver` (выбор цели), `Execution/`
  (запись запроса, отправка, квитанции `ReceiptStore`), `Providers/` (кодеки OpenAI Responses,
  Gemini Interactions и generateContent, AgentHub), `AgentHub/`, `Billing/`, `Cache/`,
  `PromptComposer`, `Schema/`, `Validation/`; модели, фабрики и репозитории — `app/Models/Llm/**`,
  `database/factories/Llm/**`, `app/Repositories/Llm/**`. Подробнее — [каталог LLM](llm-catalog.md)
  и [LLM-провайдеры](llm-providers.md).
- `Services/Storage/` — адресация файлов на дисках: `FileLocationResolver` — единственная точка
  «по записи дай диск и путь» (при отсутствии объекта пробует цепочку запасных дисков) и «на какой
  диск класть новый объект» (единственный легальный читатель конфиг-ключей `documents.disk`,
  `ai.fixtures.disk`, `acquisition.raw_disk`); `FileLocation` — неизменяемый объект (`disk` +
  `path`). Подробнее — колонка `disk` в [базе данных](database.md) и runbook
  [смена S3-провайдера](runbooks/storage-provider-switch.md).
- `Dto/` / `Enums/` — доменные контракты и enum'ы; размещение внутри доменной папки — по правилу
  подобластей, см. «Правило размещения внутри доменной папки слоя» ниже.
- `Jobs/Procurement/` — задания очередей Process Core: общий `ExecuteWorkJob` исполняет любую стадию через
  `StageRegistry` ([Process Core](process-core.md)).
- `Console/Commands/{Process,Platform,Procurement,Llm,Reference}/` — artisan-команды (`process:*`, `platform:*`,
  `pipeline:status`, `ai:*`, `estimate:*`, `llm:*`) — шпаргалка [`commands.md`](commands.md).
- `Filament/Resources/Procurement/**` — админ-панель, см. [`admin-panel.md`](admin-panel.md).

### Правило размещения внутри доменной папки слоя

Каждый файл доменной папки слоя (`app/<Слой>/<Домен>/`) принадлежит ровно одной подобласти домена,
и подобласть выражается подкаталогом — он заводится вместе с первым её файлом, не по достижении
какого-либо числа файлов (пустых папок «на вырост» не бывает). В корне доменной папки легально
лежат только: (а) файлы **ядровой подобласти** домена — для `Procurement` это сама закупка и её
спутники, для `Llm` — вызов и его маршрут, для `Reference` — справочник, для `Organization` —
организация; (б) **кросс-подобластные** файлы, принадлежащие всем подобластям сразу и ни одной в
отдельности (журнал операций, диспетчер конвейера). Подобласть файла определяет её **носитель**, не
потребитель: enum кладётся туда, где лежит модель/таблица, чьё состояние он описывает; DTO — туда,
где живёт стадия или сущность, чью структуру он несёт — прямое следствие правила зеркала слоёв
(правило структуры: `Models/X` ↔ `Enums/X` ↔ `Repositories/X`, у одной подобласти один адрес
во всех слоях). Технические подкаталоги слоя (`Contracts/`, `Dto/`, `Exceptions/`, `Providers/`,
`Schema/`, `Validation/`) и типовой каталог анализатора (`Analyzers/<Тип>/`) подобластями не
являются и правилу не подчиняются. Плоский слой (без подкаталогов подобластей) легален, если ВСЕ
его файлы принадлежат ядровой подобласти домена или кросс-подобластны — число файлов критерием не
является ни сверху, ни снизу (`app/Enums/Organization` — 1 файл, легален; `app/Enums/Llm` — 5
файлов, легален; но 15 файлов четырёх разных подобластей в одном корне — нарушение).

Правило проверяется машинно (`Symfony\Component\Finder`, не `pest-plugin-arch` — доказанные
ложно-зелёные формы) тестом `tests/Unit/Architecture/DomainLayoutTest.php`: доменный уровень
обязателен для бизнес-слоёв, `namespace` файла совпадает с его путём (PSR-4), а корень
выровненного слоя ограничен явным реестром root-legal классов — новый файл в корне краснеет по
умолчанию, пока его туда сознательно не внесли (fail-closed). Гейт судит только выровненные слои;
слой вне периметра гейтом не проверяется, но правило размещения обязательно для любого нового
класса в нём.

## Слои и транзакции/jobs

Короткие синхронные мутации — в Action/Service с явной транзакцией;
длительный crawling/parsing/AI — queued Jobs через Horizon, не в HTTP-request; Chromium — только в
worker-контейнере `horizon`; повтор job не должен дублировать Document/Analysis (idempotency-guard
по статусу + lease, см. [`document-pipeline.md`](document-pipeline.md)).

## Архитектурные решения (ADR)

Несущие решения зафиксированы в каталоге `adr/`; меняем договорённость — обновляем ADR, не код молча.

- [`0001-prc-megadomain.md`](adr/0001-prc-megadomain.md) — таксономия `prc_`-мегадомена.
- [`0002-prism-transport-facade.md`](adr/0002-prism-transport-facade.md) — транспорт LLM за собственным контрактом (Prism удалён, контракт — `ProviderWireCodec`).
- [`0003-row-range-plus-windowed-fallback.md`](adr/0003-row-range-plus-windowed-fallback.md) — извлечение смет окнами с планом покрытия.
- [`0004-jsonb-for-non-estimate-results.md`](adr/0004-jsonb-for-non-estimate-results.md) — результат не-смет в jsonb.
- [`0005-protected-prompts.md`](adr/0005-protected-prompts.md) — `is_protected` промты read-only в админке.
- [`0006-bounded-contexts-as-folders.md`](adr/0006-bounded-contexts-as-folders.md) — подомены выражаются папками, namespace-ренейм в bounded contexts отклонён.
- [`0007-ocds-as-exchange-layer.md`](adr/0007-ocds-as-exchange-layer.md) — OCDS как exchange layer, не внутренняя схема.
- [`0008-thin-provenance-slice.md`](adr/0008-thin-provenance-slice.md) — provenance тонким срезом по оспариваемым полям, не 5 уровней.

## Закрытая production-документация

Исходная `docs/` и её собранный artifact не являются public-статикой: build попадает только в
immutable application image, а HTML и каждый asset проходят единый Laravel authorization boundary.
Контракт threat/build/serve, владельцы и будущие доказательства приведены в
[`private-documentation.md`](private-documentation.md). Реализация этого контракта входит в
[готовность релиза](contracts/release-readiness-v1.md); она не создаёт отдельный публичный API или обходной Nginx-маршрут.

## Смежное

- [`platform-extension.md`](platform-extension.md) — data-only platform, typed crawl-capability,
  exact source-literal boundary и contract-test template (`bash docker/tests/platform-extension-contract.sh`).
- [`database.md`](database.md) — схема, FK, unique-инварианты.
- [`crawling-pipeline.md`](crawling-pipeline.md) / [`document-pipeline.md`](document-pipeline.md) /
  [`llm-providers.md`](llm-providers.md) — internals по стадиям.
- Канон терминов — [глоссарий](../workflow/glossary.md).
