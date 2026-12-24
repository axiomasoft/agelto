---
audience: dev
type: reference
status: living
---

# База данных

В intel новая таблица `intel_private_preparations` хранит зашифрованные части закрытой подготовки по паре из SHA исходника и порядкового номера. При отзыве общего слепка триггер удаляет все её строки для этого SHA. Условие доступа и ограничения изложены в [отчёте о повторе](document-replay.md).

[Повторная запись](workbook-write.md) использует промежуточную таблицу intel_workbook_staging в intel. В core таблицы prc_workbook_amount_checks и prc_workbook_formula_checks связаны с курсором версии. Независимые закрытые наблюдения хранятся в prc_vor_observations, prc_requirement_observations и prc_specification_observations с привязкой к версии, хешу слепка, рецепту и адресу. [Условия доступа и восстановления](document-replay.md).

Соответствие статусов площадки имеет ровно одну область: умолчание площадки либо точное
переопределение реестра; точное переопределение побеждает. У реестра уникальна пара
`(platform_id, code)`, поэтому один код допустим только на разных площадках. Пошаговое добавление
площадки и откат — [расширение платформ](platform-extension.md).

Полная схема — миграции `database/migrations/` (источник истины, не копируется сюда). Этот раздел —
карта таблиц AI-пайплайна и ключевые инварианты, которые не читаются из одной миграции с ходу.

`prc_eis_details`, `prc_financing`, `prc_items` и `prc_procurement_parties` — текущая проекция
блока «Общая информация» карточки ЕИС, а не неизменяемая история. Заменять и сверять строки
разрешает только полный снимок (`CommonInfoSnapshot=complete`): позиции имеют ключ
`(procurement_id, position_number)`, участники — `(procurement_id, organization_id, role)` после
сопоставления организации. Пустой полный набор удаляет текущие строки своего контура; неполный
или сбойный снимок их не меняет, включая `customer_org_id`. Блок синхронизирует только роли
customer, placer, authorized_body, authorized_institution, specialized_organization и
platform_operator; winner, participant и guarantor сохраняются. При нескольких заказчиках
`customer_org_id=null`, все роли заказчика остаются в `prc_procurement_parties`.

Внешние идентификаторы организаций хранятся в `org_organization_identifiers`.
`OrganizationData.identifiers` принимает список `OrganizationIdentifierData(platformCode, type, value)`;
общие DTO, модель организации и резолвер не знают названий и форматов кодов конкретной площадки.
`platformCode` соответствует стабильному `Platform.code`, а не ID реестра закупок.
Адаптер площадки определяет типы и проверяет формат; общий слой принимает непрозрачные строки,
сохраняя ведущие нули. Новая площадка или новый тип не требуют новых колонок или веток резолвера.

| Поле | Тип | Значение |
|:--|:--|:--|
| `id` | bigint | Идентификатор записи |
| `organization_id` | bigint | Организация-владелец → `org_organizations`; удаление каскадное |
| `platform_code` | string(64) | Пространство идентификаторов площадки |
| `type` | string(64) | Тип идентификатора внутри площадки |
| `value` | string(255) | Непрозрачное значение, без нормализации в налоговые реквизиты |

Уникальны `(platform_code, type, value)` и `(organization_id, platform_code, type)`:
один внешний ключ принадлежит одной организации, у организации одно значение каждого типа
площадки. Значения разных площадок и разных типов не смешиваются. Одна организация может
иметь идентификаторы нескольких площадок, если их связь подтверждена налоговыми реквизитами
или общим уже известным ключом. Противоречия запрещают автоматическое слияние и замену ключей.
Создание/обновление организации и добавление идентификаторов атомарны; гонка уникальности
откатывает промежуточную запись, после чего повторяется полный поиск по ключам.

Налоговая уникальность `(inn, kpp) NULLS NOT DISTINCT` применяется только к `inn IS NOT NULL`,
чтобы организации с неизвестными реквизитами не сливались в одну запись `(null, null)`.
Резолвер требует хотя бы один налоговый или внешний идентификатор и сохраняет неизвестные
поля найденной записи. Название не является ключом сопоставления.

Адаптер ЕИС передаёт `platformCode=eis`: тип `organization_code` — `organizationCode` ссылки,
тип `customer_code` — 20 символов кода заказчика из ИКЗ (смещение 2 в 36-значной строке).
Разбор этих величин остаётся в `Services/Platforms/Eis/Card/PartiesParser`.
Исходная схема хранит эти значения в `org_organization_identifiers`.

## Фактический состав схемы

Проектные миграции создают итоговую схему в пустой PostgreSQL. Замкнутые наборы значений
хранятся в колонках `text`; допустимые значения проверяют PHP-enum и ограничения `CHECK` (типы
PostgreSQL `ENUM` не используются). `CHECK` проверяют также диапазоны и согласованность полей.
Полный каталог таблиц, колонок, ограничений и индексов приведён в [инвентаре схемы](process-schema.md).

Месячное партиционирование `pg_partman` настроено для `prc_events` и `prc_revisions`
(см. [ниже](#партиционирование-и-хранение)). Миграция расширений наблюдаемости включает
`pg_stat_statements` и `pgstattuple`.

Удалены три носителя без живых писателей и читателей: `prc_daily_stats`, `prc_regions`,
`prc_ignore_rules`. `prc_ignored_items` сохранена: это действующий denylist конкретных закупок.
Возврат любого из удалённых носителей требует новой миграции и прикладной поверхности.

## Таблицы AI-пайплайна (`prc_ai_*`) и LLM (`llm_*`)

Домен `Llm` (`llm_*`) — провайдер-агностичный слой вызова моделей: каталог, аккаунты, политики
маршрутизации, инструкции, учёт вызовов. Предметные AI-сущности (анализ, коррекция, эталон,
датасет) живут в `prc_ai_*` и ссылаются на `DocumentVersion` и `Estimate`.

| Таблица | Роль |
|:--|:--|
| `prc_documents`, `prc_procurement_documents` | Непустой `source_document_key` уникален в пределах площадки. Связи с закупками допускают повторное использование документа. У эталона вне закупки `prc_documents.procurement_id` может быть NULL |
| `prc_ai_analyses` | Сессия AI-анализа: шаг (`AnalysisStep`: screening, extraction, discovery), статус, `progress` (возобновление), `is_shadow`; для скрининга — индексированный `document_type` и версионированный `result` (факты провайдера + решение бэкенда) |
| `llm_provider_requests`, `llm_provider_calls` | Логический запрос и каждый физический вызов провайдера: usage, стоимость, ссылки на квитанции ([LLM-провайдеры](llm-providers.md)) |
| `llm_budget_*`, `llm_financial_actions` | Бюджетные счета и периоды, резервы под вызов и финансовые действия (пополнения) |
| `llm_providers`, `llm_models`, `llm_accounts`, `llm_execution_targets`, `llm_routing_policies`, `llm_account_quota_snapshots`, `llm_async_operations` | Единый каталог и маршрутизация — [каталог LLM](llm-catalog.md) |
| `llm_parsing_dictionaries`, `llm_parsing_dictionary_entries` | Словари парсинга — [словари](ai/parsing-dictionaries.md) |
| `llm_prompts` | Рабочая копия инструкций, синхронизируется из корней `resources/ai/prompts/**` и `resources/<домен>/ai/prompts/**` командой `ai:prompts:sync` — [промты](ai/prompts.md) |
| `prc_ai_corrections` | Коррекции оператора на уровне поля (JSONPath и причина) — обучающий контур |
| `prc_ai_dataset_examples` | Неизменяемые эталонные снимки — [обучающий контур](ai/training-loop.md) |
| `prc_ai_fixtures` | Реестр эталонных документов |
| `prc_ai_eval_runs`, `prc_ai_eval_results` | Прогоны `estimate:eval:run` и их метрики — [Golden Eval Gate](ai/golden-eval-gate.md) |
| `bh_tasks`, `prc_browsehub_task_links` | Задания [BrowseHub](desktop-worker.md) и их связь с работой Process Core, документом и загруженным объектом |
| `prc_estimates`, `prc_estimate_items` | Разобранная смета и её позиции (не путать с `prc_items` — позициями лота закупки); `procurement_id` допускает NULL |
| `prc_estimate_sections`, `prc_estimate_resources`, `prc_estimate_totals` | Иерархия разделов, ресурсы позиции (труд, машины, материалы, накладные) и дерево итогов. Строки, не являющиеся позициями (КС-3, печатные агрегаты, итог раздела), не материализуются: их величины остаются в `prc_ai_analyses.result` и в эталоне |
| `prc_estimate_work_types` | Вид работ и его иерархия (`parent_id`, в рамках сметы), носитель нормативов НР/СП; полностью заполняется только веткой gsfx, на пути через модель создаётся по названию без нормативов |

Заметные колонки смет:

- `prc_estimates.verified_at` / `verified_by` — оператор проверил боевой разбор;
- `prc_estimates.regulatory_base` — редакция сметных нормативов цитатой как напечатана, не
  разбирается;
- `prc_estimates.raw_result` (jsonb) и `raw_result_ref` + `raw_result_disk` — сырой ответ модели;
  во внешнее хранилище выносится только крупная нагрузка, диск указывается явно;
- `prc_estimates.validation_notes` (jsonb, список строк) — текстовые заметки проверки уровня сметы;
- `unit_base` / `unit_multiplier` у позиций и ресурсов — детерминированный разбор единицы
  («100 м2» → `м2` / `100`), считает `UnitNormalizer` при материализации сметы (`CanonicalEstimateDocument`);
- `prc_estimate_items.quality` (jsonb, NULL = позиция прочитана полностью) — неопределённость
  позиции, а не величина источника: ключ `model` — пометка модели (`unreadable`), ключ
  `validator` — построчная аномалия проверки (`arithmetic_mismatch`, `numbering_gap`). Пишется
  всегда, в том числе явным NULL при повторном прогоне, иначе пометка прошлого прогона пережила бы
  переизвлечённую строку; на `quality IS NOT NULL` есть частичный индекс.

Новую колонку в `prc_estimate*` заводят только для величины, которая встречается в достаточном
числе файлов эталонного корпуса `resources/corpus/estimates/sources` и нужна арифметической проверке, метрике
извлечения или витрине; каждая величина имеет ровно один носитель — колонку или ключ jsonb, но
не оба.

## Сетевые маршруты

Прокси и маршруты принадлежат пакету Proxyma (таблицы `pxm_*`), а не схеме Agelto; старые
`prc_proxies` и `prc_proxy_targets` удалены. Схема Agelto хранит только ссылки на профили:
`prc_crawlers.route_profile_id` (профиль маршрутов краулера), `prc_proxyma_target_links` (связь
целей пакета с площадками) и `bh_tasks.route_pool_key` у задач [BrowseHub](desktop-worker.md).
Устройство слоя — [сетевой слой](network-layer.md).

## Адресация файлов: колонка `disk`

Для происхождения из архива `prc_document_versions` хранит nullable `parent_version_id` и
`archive_entry_path`; уникальная пара `(parent_version_id, archive_entry_path)` не даёт повтору или
двум воркерам создать один дочерний файл дважды. Терминальная причина неподдерживаемого или
несовпавшего формата хранится в `prc_documents.unprocessable_reason`, а не только в текстовом
`last_error`.

`prc_document_versions` и `prc_document_representations` требуют явный непустой `disk` и полные
метаданные содержимого. PostgreSQL хранит SHA-256 в `bytea` и проверяет длину в 32 байта.
Версию определяет пара `(document_id, revision_no)`, представление — сочетание
`(document_version_id, preparation_recipe_hash, kind, range_key)`. Адреса и метаданные
неизменяемы. `FileLocationResolver` читает записанный адрес даже после смены конфигурации.

У `prc_ai_fixtures.disk` и `prc_estimates.raw_result_disk` NULL означает «диск по текущему
конфигу» (`ai.fixtures.disk`, `acquisition.raw_disk`): их адресация зависит от конфигурации на
момент чтения, в отличие от неизменяемых версий документов. Смена диска по умолчанию переживается
только строками с явным диском и копией объектов на новом диске; порядок — в runbook
[смена S3-провайдера](runbooks/storage-provider-switch.md).

Имя диска в колонке — логическое и поколенческое (`<роль>_v<N>`, без драйвера, провайдера и
региона). Текущие имена `s3`, `estimates`, `estimates_s3` этому соглашению не соответствуют и
остаются как исторические.

## Хранение документов и квитанций

[Закрытые блоки XLSX, восстановление и откат](workbook-recovery.md). В intel таблица `intel_workbook_blocks` принадлежит SHA конверта и хранит шифрованные блоки по потоку и номеру. В core `prc_workbook_cursors` хранит первый неподтверждённый блок для версии, квитанции и потребителя. `prc_schedule_intervals` связывает относительные дни с версией, хешем IR, рецептом и адресом строки. [Атомарная публикация остальных областей](region-checkpoints.md).


На схеме сплошная стрелка идёт от внешнего ключа к таблице, на которую он ссылается.
Пунктир показывает связи, которые поддерживает приложение. Показаны основные ссылки
для одного документа. [Порядок обработки](document-pipeline.md) и
[условия очистки](gc-phase4.md) описаны отдельно.

```mermaid
flowchart TB
    subgraph main["PostgreSQL · основная БД"]
        E["prc_estimates"] -->|analysis_run_id| A["prc_analysis_runs"]
        P["prc_analysis_run_states<br/>estimate_publication_v1"] -->|analysis_run_id| A
        A -->|representation_id| R["prc_document_representations"]
        R -->|document_version_id| V["prc_document_versions"]
        Q["prc_document_version_runtime_states<br/>document_ir_receipt или archive_inventory"] -->|document_version_id| V
        V -->|document_id| D["prc_documents"]
        V -->|blob_id| B["prc_document_blobs"]
        R -->|blob_id| B
        L["prc_browsehub_task_links"] -.->|task_id| T["bh_tasks"]
        L -->|uploaded_blob_id| B
        L -->|document_id| D
        B -->|storage_domain_id| H["prc_storage_domains"]
        W["prc_storage_reservations"] -->|domain_id| H
    end
    subgraph intel["PostgreSQL · intel"]
        I["intel_document_ir<br/>PK content_sha256"]
        I -.->|ir_storage = 1| F["ir_zstd_inline · BYTEA<br/>поток, IRF1 или IRF2"]
    end
    V -.->|content_hash в hex| I
    Q -.->|digest квитанции IR| I
    B -.->|disk и object_key| O["Silo · оригинал или представление"]
    I -.->|ir_storage = 2| S["Внешний объект IR<br/>ir_disk и ir_ref"]
    G["GC оригиналов и представлений"] -.->|проверка версии| Q
    G -.->|проверка сметы| P
    G -.->|маркировка и учёт| B
```

Составные внешние ключи проверяют принадлежность текущей версии документу, а также
совпадение версии и хеша представления с входом прогона анализа.
В каталоге `prc_document_blobs` уникальны пары `(storage_domain_id, content_hash)` и `(disk, object_key)`.
Несколько версий могут использовать один объект. Резерв относится к домену и хранит
адрес записи. Успешная запись сама по себе не подтверждает готовность к очистке.
При вытеснении используемого объекта сохраняются его строка и ссылки. Поле
`deletion_marked_at` фиксирует начало удаления, `evicted_at` — подтверждённое отсутствие.
Для сирот действует отдельное правило удаления строки после очистки хранилища.

В `intel` ключ `content_sha256` — 64 шестнадцатеричных символа SHA-256 **исходника**.
Номер версии, площадка и версия построителя в ключ не входят. Поле `ir_sha256` содержит
SHA-256 канонического JSON до сжатия. Между базами нет внешнего ключа и общей транзакции.
При восстановлении нужно согласовать основную БД, `intel` и указанные в них объекты,
затем [сверить квитанции и содержимое](document-synthesis.md#формат-слепка-и-квитанции).

## Историчность закупки: сценарии, которые хранит схема

`prc_procurements` — текущая проекция, а `prc_revisions` и `prc_events` сохраняют соответственно
снапшоты и типизированную историю. Поэтому изменение цены, статуса или дат создаёт новую ревизию и
события, а состояние на дату читается как последняя ревизия с `detected_at <=` этой даты. При
фактическом повторном скачивании изменившиеся bytes создают новую `DocumentVersion`, не уничтожая
анализ старой версии. Это content-addressed capability, но не полная orchestration guarantee:
повторный index прежнего ЕИС `uid` сохраняет текущий pipeline status, а detail-контур выбирает для
скачивания только `Discovered`. Неизвестность стабильности `uid` закрывается по принципу
«закрыто при сомнении»: same-uid/different-hash и недостаточное evidence требуют bounded revalidation; только
наблюдённые changed-uid replacements допускают defer для ограниченного pilot. Одна организация
может иметь несколько ролей в закупке через `prc_procurement_parties`; резолв по ИНН/ОГРН не
создаёт отдельную организацию на каждую роль.

Поиск как отдельная материализованная витрина в схеме отсутствует: подтверждённого носителя этой
поверхности нет.

## Ключевые инварианты

`prc_settings` — отдельное хранилище Spatie Settings для шести групп настроек пайплайна: пул и
параллелизм, маршрутизация LLM, парсинг смет, скачивание и архивы, бюджет и лимиты, алерты и
диагностика ([справочник](runtime-settings.md)). Настройки кэшируются в Redis
(`SETTINGS_CACHE_ENABLED`, по умолчанию включён; `SETTINGS_CACHE_STORE=redis`); локальный memo
выключен, поэтому правка видна всем процессам сразу. URL и учётные данные прокси здесь не хранятся.

- **Один активный принятый результат на версию документа и шаг:** частичный уникальный индекс
  `prc_ai_analyses_active_version_step_unique` — `(document_version_id, step) WHERE superseded_at IS NULL AND
  is_shadow = false`. Новый принятый результат помечает прежний `superseded_at`; история остаётся. Обычный
  `unique(key, version)` — у `llm_prompts`.
- **Владелец сметы:** строка `prc_estimates` принадлежит либо анализу (`analysis_id`), либо прогону (`analysis_run_id`),
  ровно одному из двух (`prc_estimates_analysis_owner_check`); порядковый номер уникален в пределах владельца
  (`(analysis_id, ordinal)`, `(analysis_run_id, ordinal)`): один прогон порождает несколько смет.
- **Повторный прогон не удаляет сметы:** `EstimateMaterializationRepository` только добавляет строки, а какой прогон показывать, решает
  выбор основного ([кандидатные прогоны](parsing/multi-estimate.md#основная-и-кандидатные-разборы)).
- **Теневые анализы:** колонка `is_shadow` остаётся и исключена из активного индекса, но ни один писатель не создаёт
  `is_shadow = true`.
- **Каскады:** иерархия смет и детальных `prc_*` связана явным `cascadeOnDelete`, а не `RESTRICT`
  (иначе блокировались бы переразбор и сборка мусора); `prc_procurement_parties.procurement_id` —
  обычный внешний ключ.

## Партиционирование и хранение

Помесячно партиционированы через `pg_partman` (`docker/postgres/`) две таблицы:
`prc_events` (по `occurred_at`) и `prc_revisions` (по `detected_at`); список — `config/partitioning.php`.
Удаление старых партиций (`retention`) сейчас выключено: обе таблицы хранят доменную историю.
**Хранится вечно** и не должно попадать в `retention`: принятые сметы (`prc_estimates`),
эталоны (`prc_ai_dataset_examples`), события и ревизии закупок (`prc_revisions` — доменный аудит
изменений закупок, а не журнал). Финансовые факты провайдеров постоянны, их квитанции не
истекают разом. Сырые ответы и объекты лежат в объектном хранилище и подчиняются его правилам
жизненного цикла, а не retention PostgreSQL.

Начальная настройка даёт непрерывное покрытие минимум за 12 месяцев до текущего месяца и на
`partitioning.premake` (3) месяцев вперёд. События доступны с января 2025 года, ревизии — с
августа 2025 года. `partitions:maintain` (ежедневно) проверяет непрерывность месячных партиций.

`prc_raw_artifacts` — каталог сырых объектов (CSV и HTML), сохранённых при включённом хранении
сырья: адресуются по хешу содержимого (`id`), хранят диск и путь, `last_seen_at` и поколение
пометки на удаление. Хранение сырья управляется отдельно от партиций PostgreSQL: после его
истечения ссылка остаётся историческим фактом, а сам объект может быть удалён.

## Наблюдаемость и параметры кластера

Кластер `postgres` (dev — `docker-compose.yml`, prod — `docker-compose.prod.yml`, одинаково):

- `shared_preload_libraries=pg_stat_statements` и `CREATE EXTENSION IF NOT EXISTS pg_stat_statements`
  (миграция `2026_08_05_100068_enable_db_observability_extensions.php`) — по запросам `calls`,
  `total_exec_time`, `wal_bytes`: `SELECT * FROM pg_stat_statements ORDER BY total_exec_time DESC LIMIT 20`.
- `pgstattuple` (та же миграция, рестарт не нужен) — точная оценка раздутия:
  `SELECT * FROM pgstattuple('prc_procurements')`.
- `statement_timeout=600000` (10 мин), `idle_in_transaction_session_timeout=300000` (5 мин — верхняя
  граница самого долгого таймаута супервизора Horizon, `config/horizon.php`),
  `log_min_duration_statement=1000` (1 с) — параметры кластера. Долгие операции (заполнение,
  массовые миграции) при необходимости повышают `statement_timeout` на сессию
  (`SET LOCAL statement_timeout = …`), не трогая значение кластера.
- `shm_size: '512mb'` у `postgres` (параллельные планы, `partman.run_maintenance()`, сортировки).
  У сервиса `horizon` в prod отдельно задан `shm_size: '2gb'`.

**Перезапуск кластера (простой, порядок и точка отката).** 1) Снять счётчики строк ключевых таблиц
(`prc_procurements`, `prc_documents`, `prc_revisions`) и значения `SHOW shared_preload_libraries` и
`df -h /dev/shm` — точка отката. 2) Применить правки `docker-compose*.yml`. 3) Пересоздать
контейнер: `docker compose up -d postgres`. 4) Проверить `healthy`, сверить счётчики и `SHOW`/
`df -h /dev/shm`. 5) `CREATE EXTENSION` выполнять только после перезапуска с новым
`shared_preload_libraries` (`php artisan migrate`). Откат — вернуть `docker-compose*.yml` к
предыдущей ревизии и пересоздать контейнер; том `pgsql_data` ни на одном шаге не трогается.

Кэш: `config/cache.php` по умолчанию берёт `CACHE_STORE` и без переменной использует Redis, а не
Postgres, поэтому контекст без переменной (artisan с хоста, CI) пишет в Redis. Таблица `cache`
сохранена; фактическое значение — `php artisan config:show cache.default`.

## Смежное

- [Архитектура](architecture.md) — домены и префиксы.
- ADR [`adr/0001-prc-megadomain.md`](adr/0001-prc-megadomain.md) — почему единый `prc_`-мегадомен.
- Статусы языком оператора — [статусы в админке](../operators/reference/statuses.md).
