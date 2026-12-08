---
audience: dev
type: explanation
status: living
---

# Сбор закупок: устройство

Внутреннее устройство стадий `listing`, `detail` и `status_refresh`. Описание для менеджеров — в
[сборе и обнаружении](../workflow/crawling-and-discovery.md), экраны — в [руководстве по админке](../operators/panel/collection.md),
очереди, аренды и демоны — в [Process Core](process-core.md), сеть — в [сетевом слое](network-layer.md).

## Схема

```mermaid
flowchart TD
    CLI["process:run профиль --kind=fresh|archive|delta"] --> RT[AcquisitionRuntime]
    SCH["process:schedule-acquisition каждую минуту"] --> RT
    RT --> PREP[EisProfilePreparer + EisListingPartitioner: блоки по дням]
    PREP --> LH[ListingHandler → EisListingSource]
    LH --> LF[ListingFinalizer + SnapshotFinalizer: закупка, редакция, намерение detail]
    LF --> DH[DetailHandler → EisDetailSource: 4 части карточки]
    DH --> DF[DetailFinalizer: стороны, события, документы]
    DF --> DOC[DocumentFeeder: download → prepare]
    RF[RefreshRepository: next_status_due_at] --> SR[StatusRefreshHandler → common-info]
    RF -->|раз в сутки| DH
    SR -->|статус или карточка изменились| DH
```

## Запуск и расписание

- Три способа (`AcquisitionKind`): `fresh` (новые извещения), `archive` (период в прошлом), `delta` (изменения от
  проверенного горизонта).
- `process:run <профиль> --kind=… [--from --to]` выделяет работу и сразу возвращается. `process:schedule-acquisition` каждую
  минуту вызывает `AcquisitionScheduler`: строка `prc_acquisition_schedules (profile_id, acquisition_kind, cron, timezone,
  next_due_at)` блокируется `FOR UPDATE`, пропущенные тики сворачиваются в один, а повтор того же момента дубля не создаёт.
- `EisListingPartitioner` режет диапазон на блоки по календарному дню (`Europe/Moscow`, не более 400 блоков за запуск).
  Блок «закрывается» через дни успокоения (`settleDays`, по умолчанию 2) после конца дня: до этого он считается
  наблюдаемым и не доказывает полноту.
- `ListingCoverageRepository` по завершённым блокам (`prc_crawl_blocks`, `terminal_proof`) вычисляет непрерывный проверенный
  горизонт `verifiedThrough`. Окно следующего `delta` начинается с него минус 2 дня (`ListingCoverage::resumeFrom`), поэтому
  закрытые дни повторно не читаются, а пробел остаётся «долгом покрытия».
- Прогон (`prc_process_runs`) завершает обнаружение с `discovery_outcome` `complete` или `partial` ([осей состояния](state-machines.md)).

Профили из `EisCrawlerProfileSeeder` (фильтр: цена от 100 000, ОКПД2 41, 42, 43):

| Профиль | Способ | Сортировка | Расписание |
|:--|:--|:--|:--|
| ЕИС 44-ФЗ — архив 2025 (завершённые) | `archive`, 2025-01-01 … 2025-12-31 | дата публикации, по возрастанию | нет |
| ЕИС 44-ФЗ — архив 2026 (завершённые) | `archive`, 2026-01-01 … 2026-12-31 | дата публикации, по возрастанию | нет |
| ЕИС 44-ФЗ — свежий поток | `fresh` | дата обновления, по убыванию | `*/30 * * * *`, по умолчанию выключен |

Порядок наполнения и проверки — в [запуске архива](runbooks/archive-run.md), планировщик — в [ранбуке](runbooks/acquisition-scheduler.md).

## Листинг

`ListingHandler` читает страницы поиска, `ListingFinalizer` решает, что делать дальше (`decideNextCrawlStep`):

```mermaid
flowchart TD
    P[страница прочитана] --> T{терминальный признак?}
    T -->|нет, страница 12| INC[incomplete: listing_cap_unresolved]
    T -->|нет| NP[следующая страница по курсору]
    T -->|есть| SPL{площадка вернула дробление?}
    SPL -->|да, лимит разделов не превышен| CH[дочерние блоки по диапазону цены]
    SPL -->|да, лимит превышен| INC
    SPL -->|нет| CL{блок закрыт?}
    CL -->|нет| OBS[observed]
    CL -->|да, хеш прохода равен прошлому| OK[complete]
    CL -->|да, иначе, проход 3| UNS[incomplete: unstable_source]
    CL -->|да, иначе| NPASS[новый проход с первой страницы]
```

- Страница — до 500 записей, не более 12 страниц на блок (6000 строк). При переполнении источник возвращает дочерние
  курсоры с границами цены (`EisListingCursor`), а число разделов ограничено `maxPartitions` (до 10000).
- Блок завершён, если закрыт и два прохода дали одинаковый хеш (`fullDigest`). Продолженный после перезапуска проход не
  считается первой половиной доказательства. Смена активного набора правил парсинга между проходами повторяет чтение с
  новой эпохой (до 3).
- Записи листинга не заменяют карточку: `SnapshotFinalizer::persistLocked` под блокировкой закупки пишет сводку; идентичный
  хеш снимка редакцию и `head_generation` не создаёт.
- Для каждой закупки создаётся намерение `detail` с детерминированным ключом
  `intent_key = hash(procurement_id, source_revision, fingerprint, семантика, доступ)` и `ON CONFLICT DO NOTHING`; если по
  закупке уже есть активное намерение, новое ждёт в `pending`.
- Некорректная страница, пустой ответ и проверка площадки пустым днём не считаются; пустой день — только корректный CSV с
  заголовком без строк.

## Карточка

`DetailHandler` забирает у `EisDetailSource` четыре части: `common-info`, `documents`, `event-journal`, `supplier-results`.

- Каждая принятая часть сохраняется артефактом и записывается в контрольную точку (`DetailProgress`), поэтому
  перезапуск продолжает с недостающей части.
- Неполная часть увеличивает счётчик неудач; на третьей неудаче стадия блокируется с `policy_review`, до этого часть
  возвращается как `StagePartial`.
- После всех частей первая часть читается ещё раз как контрольная. Если её дайджест или `sourceRevision` отличаются, карточка
  изменилась во время чтения: запускается новый проход, на третьем нестабильном — `policy_review`.
- Несовпадение идентичности ответа с запросом (`IdentityMismatch`) считается недоступной страницей, а не данными.
- `DetailFinalizer` под блокировкой закупки пишет стороны (`org_organizations`, `prc_procurement_parties`), события,
  документы и версии, увеличивает `head_generation` и `detail_cycle_seq` и планирует следующую проверку.
  Правила: [жизненный цикл сущностей](entity-lifecycle-map.md).
- Селекторы HTML и разбор лежат в `Services/Platforms/Eis/Card/*Parser` и задаются наборами правил парсинга (сидер
  `EisParsingRulesSeeder`, админка «Правила чтения»); неполный разбор делает часть неполной, а не пустой.

## Обновление статусов

`RefreshRepository` выбирает закупки с наступившим `next_status_due_at` и создаёт намерение `status_refresh` (читает только
`common-info`) либо, раз в сутки, полную сверку `detail`. Значения по умолчанию заданы `RefreshPolicy`:

| Закупка | Интервал |
|:--|:--|
| не терминальная | 6 ч |
| терминальная, обнаружена менее 30 дней назад (`recentDays`) | 24 ч |
| терминальная, старше | 7 суток |
| полная сверка `detail` | 24 ч (`detailSeconds`) |

Статус сопоставляется `StatusMappingService` ([оси состояния](state-machines.md#procurementstatus-внешнее-сопоставление));
неизвестная пара создаёт сопоставление `unknown` и один сбой на площадку, реестр и значение.

## Передача документов и ИИ

Новая или изменённая версия документа порождает намерение `download` (`DocumentFeeder`), далее `prepare`
([путь документа](document-pipeline.md)). Анализ запускает `AnalysisFeeder` и только после `process:sync-analysis` и при
открытом бюджетном периоде; прежних флагов `AI_*_ENABLED` нет.

## Управление стадиями

Три команды открывают стадии: `platform:sync-catalog` (`listing`, `detail`, `status_refresh`), `process:sync-documents`
(`download`, `prepare`) и `process:sync-analysis` (`screening`, `extraction`, `publication` и бюджетный период в
`llm_budget_periods`). Паузы и скоупы (`acquisition:stage:detail`, `documents`, `documents:stage:…`) — в
[ранбуке](runbooks/process-controls.md).

## Сеть и профиль маршрутов

Все исходящие запросы идут через пакет Proxyma ([сетевой слой](network-layer.md)): `listing`, `detail` и `status_refresh`
используют профиль маршрутов настройки сбора (`prc_crawlers.route_profile_id`, пусто — `default`), скачивание — профиль
`eis_download_route_profile`. Для хоста `zakupki.gov.ru` `SourceTlsTrust` подключает CA-бандл НУЦ Минцифры
(`docker/php/certs/russian-trusted-ca.pem`, `config/outbound.php`).

## Фильтр настройки сбора

`EisSearchFilter` хранится в `prc_crawlers.filter` (`jsonb`) и проверяется до сохранения и отправки: этапы
(`stageApplications`, `stageCommission`, `stageCompleted`, `stageCancelled`), цена (`priceFrom`, `priceTo`), окно дат
публикации (`publishedFrom`, `publishedTo`), строка поиска и `morphology`, коды `okpd2Codes`, сортировка (`sortField`,
`sortAscending`). Неизвестные ключи отклоняются. Сиды площадки — `database/seeders/Platforms/Eis/` (`EisPlatformSeeder`,
`EisCrawlerProfileSeeder`, `EisCrawlerProxySeeder`, `EisAuditSeeder`, `EisParsingRulesSeeder`).

## Смежное

[Process Core](process-core.md), [документы](document-pipeline.md), [ADR 0003](adr/0003-row-range-plus-windowed-fallback.md),
[ADR 0009](adr/0009-job-owns-document-transition.md), [ранбук process-controls](runbooks/process-controls.md).
