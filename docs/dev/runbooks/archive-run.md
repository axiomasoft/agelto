---
audience: dev
type: runbook
status: living
---

# Runbook: локальная репетиция и продакшен-запуск обхода ЕИС (Process Core)

Для регулярного запуска сначала посмотрите профиль и окно командой `process:run <профиль> --preview`, затем запускайте. Повтор запуска с тем же `--command-id` не создаёт второй запуск; ход смотрите через `process:run-status <uuid> --details`.

Если профиль использует Proxyma, пропустите шаги настройки VDS и прямой проверки ЕИС из Playwright ниже. Для такого профиля действуют привязки маршрутов и бюджеты физических попыток в Proxyma. Проверяйте ответы через штатную операцию адаптера, а покрытие окон и связанные карточки сверяйте по UUID запуска в PostgreSQL. HTTP 404 оставляет окно непроверенным. Для подтверждения пустого окна нужен корректный ответ выгрузки и завершённый протокол проверки выдачи.

## Symptoms

Нужно провести поэтапную локальную репетицию пайплайна госзакупок ЕИС (`zakupki.gov.ru`) без расхода бюджета на платный AI (парсинг смет), сверить полноту выдачи через Playwright, либо запустить продакшен-схему из трёх профилей (архив за прошлый год, архив за текущий год и непрерывное отслеживание созданных/обновлённых закупок).

## Схема контура и управления стадиями

```mermaid
flowchart TD
    subgraph Init["1. Сиды и регистрация полномочий Process Core"]
        Seeds["db:seed (BaseSeeder, EisCrawlerProxySeeder,<br/>EisAuditSeeder)"]
        SyncCat["platform:sync-catalog<br/>(listing, detail, status_refresh + route profiles)"]
        SyncDoc["process:sync-documents<br/>(download, prepare)"]
        SyncAi["process:sync-analysis<br/>(screening, extraction, publication)<br/>НЕ запускать локально"]
        Seeds --> SyncCat --> SyncDoc
    end

    subgraph Egress["2. Сетевой маршрут (Egress)"]
        HostRoute["Хост: ip route replace VDS_IP/32 via LAN_GW<br/>(в обход туннеля Amnezia VPN amn0)"]
        ProxyRoute["Proxyma: профиль маршрутов (eis.audit / default) -> VDS Proxy<br/>+ SourceTlsTrust (russian-trusted-ca.pem)"]
        HostRoute --> ProxyRoute
    end

    subgraph Profiles["3. Профили сбора (prc_crawlers)"]
        P1["Профиль 1: Архив 2025<br/>(mode=archive, 2025-01-01..2025-12-31,<br/>sortBy=PUBLISH_DATE)"]
        P2["Профиль 2: Архив 2026<br/>(mode=archive, 2026-01-01..2026-11-XX,<br/>sortBy=PUBLISH_DATE)"]
        P3["Профиль 3: Актуальный поток и изменения<br/>(mode=fresh/delta, sortBy=UPDATE_DATE<br/>+ process:schedule-acquisition)"]
    end

    subgraph Pipeline["4. Поэтапный пайплайн и гейты (prc_control_scopes)"]
        S1["Stage 1: listing<br/>(1 день = 1 блок, 2 прохода стабильности)"]
        GateDetail{{"Скоуп acquisition:stage:detail"}}
        S2["Stage 2: detail<br/>(4 вкладки карточки + контрольный проход)<br/>prc_procurements, prc_revisions, prc_events, prc_documents"]
        S3["Stage 3: status_refresh<br/>(6ч активные / 24ч закрытые / 7д архивные)"]
        GateDocs{{"Скоуп documents:platform:eis"}}
        S4["Stage 4-5: download -> prepare<br/>(скачивание в S3/MinIO и распаковка)"]
        GateAi{{"Скоупы documents:stage:screening / extraction<br/>+ отсутствие process:sync-analysis"}}
        S5["Stage 6-8: screening -> extraction -> publication<br/>(только на продакшене с открытым бюджетом)"]

        S1 --> GateDetail --> S2
        S2 --> GateDocs --> S4 --> GateAi --> S5
        S2 -.->|"next_status_due_at"| S3
        S3 -.->|"изменение статуса / 24ч детальная сверка"| S2
    end

    Init --> Profiles
    Profiles --> S1
    ProxyRoute --> S1
    ProxyRoute --> S2
    ProxyRoute --> S3
    ProxyRoute --> S4
```

## Triage (предварительная проверка перед стартом)

1. **Доверие TLS Минцифры РФ**:
   - Версионированный бандл находится в `docker/php/certs/russian-trusted-ca.pem` и попадает в образ при сборке автоматически (при обычном деплое ничего отдельно скачивать не нужно). Единый манифест URL и SHA-256 отпечатков — `config/platforms/eis-ca.json`. `SourceTlsTrust` выбирает бандл по точному хосту из карты `outbound.http.tls_bundles`; прямой и проксированный транспорт используют одну политику проверки сервера ЕИС.
   - При ротации сертификатов (или для проверки/пересборки бандла) сверьте новые сертификаты у издателя, обновите URL и отпечатки в `config/platforms/eis-ca.json` и выполните `python3 scripts/prepare-eis-trust.py`. Скрипт использует уже проверенные сертификаты из текущего бандла и скачивает недостающие; для офлайн-пересборки передайте `--source /path/to/official-files` с файлами под именами из манифеста. Перед атомарной заменой проверяются SHA-256 DER и срок окончания. После обновления закоммитьте `config/platforms/eis-ca.json` и `docker/php/certs/russian-trusted-ca.pem` и пересоберите образ. [Сертификаты Госуслуг](https://www.gosuslugi.ru/crt)
   - В контейнере воркера выполните `php artisan process:platform-readiness eis --local`. Проверка читает файл, сверяет точный набор CA и проверяет оба конца срока действия. При ошибке общий планировщик отклоняет создание нового запуска до записи работ. Повтор команды с тем же UUID сохраняет результат уже созданного запуска.
   - Для прямой сетевой диагностики один раз установите выделенный профиль через `PLATFORM_HEALTH_CODE=eis PLATFORM_HEALTH_SEED_OPERATOR=<id> php artisan db:seed --class=PlatformDirectHealthSeeder`. Нужны действующий оператор каталога и активная Proxyma. Профиль и разрешение прямой отправки привязываются к слоту `direct_health` площадки. Затем выполните `php artisan process:platform-readiness eis`. Код 0 требует валидных сертификатов и ожидаемой разметки контрольной страницы. Код 1 означает отказ. При получении страницы проверки доступа в отчёте видны HTTP-статус, размер и ID попытки. Активная проба выполняет максимум одну отправку.
   - Для другой площадки задайте собственный блок `platforms.<код>.readiness`: карту хостов и SHA-256 сертификатов, код диагностического endpoint, имя прямого профиля, CSS-селектор ожидаемой страницы и при необходимости селектор страницы проверки доступа. Для площадки с системным хранилищем доверия карта дополнительных сертификатов пуста.
2. **Защита от случайного списания средств за AI локально**:
   - Старые переменные `.env` (`AI_SCREENING_ENABLED`, `AI_EXTRACTION_ENABLED`, `CRAWLER_DOWNSTREAM_ENABLED`) не управляют стадиями Process Core.
   - Локально **не запускайте** `php artisan process:sync-analysis` и дополнительно держите на паузе контрольные скоупы `documents:platform:eis` (или `documents:stage:screening` и `documents:stage:extraction` через [`process-controls.md`](process-controls.md)).
3. **Проверка привязки прокси-маршрута и потолка цены**:
   - `EisCrawlerProxySeeder` создаёт прокси-маршрут и привязывает его к профилям `eis.audit` и `default` (обеспечивая маршрутизацию через VDS для `listing`, `detail`, `status_refresh` и `download`).
   - Во всех боевых профилях `EisCrawlerProfileSeeder` и `EisAuditSeeder` задана нижняя граница `'priceFrom' => 100_000` (от 100 тыс. руб.) и `'priceTo' => null` (без верхнего потолка цены). При `priceTo = null` (`EisListingCursor::UNBOUNDED_HIGH_CENTS`) `EisListingSource` не отправляет `priceToGeneral` в ЕИС и не ограничивает НМЦК сверху (включая правую ветку `[mid, ∞)` при ценовом делении `split()`).

## Fix: пошаговый сценарий локального тестирования (по итерациям)

Все отчёты и сверки итераций сохраняйте в локальную папку `audits/local/` (включена в `.gitignore`).

### Шаг 0. Первичные сиды, синхронизация каталогов и запуск демонов

```bash
# 1. Применить миграции и базовые сиды (площадка ЕИС, ОКПД2, базовые профили, промпты)
docker compose exec app php artisan migrate
docker compose exec app php artisan db:seed --class=Database\\Seeders\\BaseSeeder

# 2. Зарегистрировать VDS-прокси из PLAYWRIGHT_MCP_PROXY_SERVER и профиль аудита
docker compose exec app php artisan db:seed --class=Database\\Seeders\\Platforms\\Eis\\EisCrawlerProxySeeder
docker compose exec app php artisan db:seed --class=Database\\Seeders\\Platforms\\Eis\\EisAuditSeeder

# 3. Зарегистрировать сетевой каталог и хендлеры acquisition + documents (БЕЗ process:sync-analysis!)
docker compose exec app php artisan platform:sync-catalog
docker compose exec app php artisan process:sync-documents

# 4. Поднять воркеры очередей и 4 демона Process Core
docker compose up -d horizon process-relay process-reconciler process-feeder process-projector
```

### Итерация 1. Только поиск закупок (`listing`) + сверка через Playwright

1. Поставьте на паузу детальный обход карточек (`acquisition:stage:detail`) и весь документный пайплайн (`documents`), чтобы отработал только `listing`:
   ```bash
   docker compose exec app php artisan process:control pause acquisition:stage:detail \
     --user=1 --reason="Итерация 1: тестируем только listing и сверяем количество" --expected=1

   docker compose exec app php artisan process:control pause documents \
     --user=1 --reason="Локальный тест без скачивания файлов и без AI" --expected=1
   ```
2. Запустите прогон на выбранном тестовом окне (например, январь 2025 или первые 10–15 дней января):
   ```bash
   docker compose exec app php artisan process:run <profile_id> \
     --kind=archive \
     --from=2025-01-01 \
     --to=2025-01-31
   ```
3. Отслеживайте прохождение двух проходов (`pass 1` и `pass 2`) по каждому дневному блоку:
   ```bash
   docker compose exec app php artisan process:status --platform=eis
   ```
   Проверяйте закрытие выдачи по `discovery` конкретного run. Для завершённого устойчивого раздела итоговая квитанция содержит `terminal_proof->>'outcome' = 'complete'`. При `listing_coverage_debt` эта выборка покажет до 20 интервалов текущего обхода, где ещё нет квитанции, полнота ограничена или день оставался открытым. Подставьте UUID из `process:run` в параметр `:run_uuid`.

   ```sql
   SELECT b.partition_payload->>'windowStart' AS date_from,
          b.partition_payload->>'windowEnd' AS date_to,
          b.terminal_proof->>'outcome' AS outcome, b.limitation_reason_code, count(*) AS blocks
   FROM prc_crawl_blocks b
   JOIN prc_crawl_runs c ON c.id = b.crawl_run_id
   WHERE c.process_run_id = :run_uuid
     AND (b.terminal_proof IS NULL OR b.terminal_proof->>'outcome' IN ('incomplete', 'observed'))
   GROUP BY 1, 2, 3, 4
   ORDER BY 1, 2, 3, 4 LIMIT 20;
   ```
4. **Сверка через Playwright**:
   - Откройте `zakupki.gov.ru` через Playwright (с тем же прокси `PLAYWRIGHT_MCP_PROXY_SERVER`) и выставите идентичные фильтры профиля (`fz44`, вся Россия без фильтра по регионам, ОКПД2 `41, 42, 43` (`okpd2Ids=8873919,8873920,8873921&okpd2IdsWithNested=on`), этап `PC` (`pc=on`), цена от `100 000 ₽` без верхнего потолка, диапазон дат размещения).
   - *Примечание по UI ЕИС*: в веб-интерфейсе ЕИС чекбокс `#okpd2IdsWithNested` («Искать с учетом вложенных») по умолчанию снят для ОКПД2 — перед открытием дерева в браузере его нужно отметить вручную, тогда как в коде `EisListingFilter::query()` параметр `okpd2IdsWithNested=on` передаётся всегда автоматически.
   - Сравните итоговое число результатов на сайте ЕИС с числом уникальных закупок, найденных в тех же границах. Для связанных карточек используйте `SELECT count(DISTINCT w.procurement_id) FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id WHERE rw.run_id = :run_uuid AND w.stage = 'detail'`.
   - Убедитесь, что в `prc_operation_intents` для всех найденных закупок созданы интенты `stage = 'detail'`, ожидающие снятия паузы.

### Итерация 2. Парсинг карточек (`detail`) без скачивания и AI

1. Снимите паузу со стадии `acquisition:stage:detail` (оставив `documents` на паузе):
   ```bash
   docker compose exec app php artisan process:control resume acquisition:stage:detail \
     --user=1 --reason="Итерация 2: запуск парсинга карточек detail" --expected=2
   ```
2. Демон `process-feeder` автоматически подаст накопленные интенты `detail` в очередь `process-acquisition`.
3. Для каждой закупки `DetailHandler` и `EisDetailSource` скачивают 4 вкладки карточки (`common-info`, `documents`, `event-journal`, `supplier-results`) и выполняют контрольный запрос первой вкладки (`control/common-info`), проверяя, что карточка не изменилась во время чтения.
4. Проверьте результат в БД:
   - `prc_procurements`: заполнены `status`, `source_stage`, `initial_price`, `detail_cycle_seq >= 1`, рассчитан `next_status_due_at`.
   - `prc_revisions`: записаны ревизии карточки.
   - `org_organizations`, `org_organization_identifiers`, `prc_procurement_parties`: созданы организации заказчиков и связи ролей.
   - `prc_events`: заполнен журнал событий закупки.
   - `prc_documents` и `prc_document_versions`: сохранены метаданные всех прикреплённых файлов и смет, но само скачивание (`download`) удерживается паузой на `documents`.
   - *(Опционально)* Чтобы проверить скачивание и распаковку документов на 1–2 карточках без запуска платного AI: поставьте на паузу `documents:stage:screening` и `documents:stage:extraction`, затем снимите паузу с `documents`.

### Итерация 3. Проверка главного профиля отслеживания (`ЕИС 44-ФЗ — свежий поток`, `sortBy = UPDATE_DATE`) и `status_refresh`

В боевом режиме главный постоянный процесс — это профиль **`ЕИС 44-ФЗ — свежий поток`** (`sortBy = UPDATE_DATE` по убыванию) в связке со `status_refresh`:

1. **Главный поток по дате обновления (`AcquisitionKind::Delta` / `Fresh`, `sortBy = UPDATE_DATE`)**:
   - Опрашивает выдачу ЕИС по оси `updateDateFrom` / `updateDateTo` (`stages: ['CA', 'PA', 'PC', 'NP']`).
   - Отслеживает весь жизненный цикл закупки:
     1. Вышла новая закупка (`Подача заявок` / `CA`) → профиль сразу подхватывает её, выполняет `detail` и заранее запускает разбор смет (`download` → `prepare` → `screening` → `extraction` → `publication`);
     2. У закупки изменилась документация или статус (`PA` → `PC`) → на ЕИС обновилась дата обновления → `SnapshotFinalizer::persistLocked()` фиксирует изменение, увеличивает `prc_procurements.head_generation`, создаёт ревизию `prc_procurement_revisions`, а `ListingFinalizer::detailIntent()` открывает новый интент `detail`;
     3. Закупка перешла в статус **завершена (`completed`)** и у неё есть распознанные сметы (`prc_estimates`) → срабатывает бизнес-триггер запуска поиска поставщиков.
   - **Защита от повторного парсинга при частом опросе (каждые 5–30 минут)**:
     - Расписание в `prc_acquisition_schedules` (`next_due_at`) и `prc_process_runs` (`created_at`, `discovery_closed_at`, `discovery_outcome`) фиксируют старт и завершение каждого прогона и коалесцируют пропущенные тики крона (`AcquisitionScheduler::due()`).
     - `ListingCoverageRepository` ведёт водяной знак (`verifiedThrough`, `observedThrough`, `resumeFrom()`), не запрашивая повторно уже закрытые дни.
     - При перечитывании текущего открытого дня неизменившиеся строки отсекаются на трёх уровнях: `SnapshotFinalizer` (`$latest?->snapshot_hash === $hash`), `ListingFinalizer::detailIntent()` (`ON CONFLICT (intent_key) DO NOTHING`, где `intent_key` включает `updatedAt`) и `WorkFinalizationRepository::storeSuccessors()` (`work_key`). Если на ЕИС ничего не обновилось, создаётся **0 новых задач `detail`** и выполняется **0 повторных HTTP-запросов к карточкам**.
   - Запуск локальной проверки дельты за окно дат (и повторный контрольный запуск для проверки `0` дублей `detail`):
     ```bash
     docker compose exec app php artisan process:run <fresh_or_delta_profile_id> \
       --kind=delta \
       --from=2026-11-05 \
       --to=2026-11-07
     ```
2. **Регламентный опрос статуса и перепроверка карточки (`status_refresh` + 24ч `detail`)**:
   - Команда [`process:schedule-acquisition`](acquisition-scheduler.md) выбирает закупки, у которых наступил `next_status_refresh_at`:
     - каждые **6 часов** — для активных закупок (`submission`, `commission`);
     - каждые **24 часа** — для недавно завершённых (`< 7` дней);
     - каждые **7 дней** — для старых терминальных закупок;
     - дополнительно каждые **24 часа** назначается полный повторный `detail`, чтобы обнаружить новые протоколы и документы, опубликованные в карточке.
   - Локальная проверка без ожидания таймера: сдвиньте `next_status_refresh_at = now() - interval '1 minute'` у 3–5 тестовых закупок и выполните `docker compose exec app php artisan process:schedule-acquisition`.

## Схема запуска: локальный прогон архива → бэкап БД → продакшен

1. **Контур 1 — Первичный архивный сбор (для наполнения базы и отладки)**:
   - **Профиль 1 (`ЕИС 44-ФЗ — архив 2025 (завершённые)`)**: режим `archive`, сортировка по дате публикации (`PUBLISH_DATE`), диапазон `2025-01-01` .. `2025-12-31`.
   - **Профиль 2 (`ЕИС 44-ФЗ — архив 2026 (завершённые)`)**: режим `archive`, сортировка `PUBLISH_DATE`, диапазон `2026-01-01` .. текущая закрытая дата (`2026-11-07`).
   - Оба архивных профиля прогоняются локально по двум уровням (`listing` + `detail` при паузе на `documents`), в процессе устраняются все ошибки парсинга карточек, после чего проводится выборочное тестирование смет (`operator_selective_hold`).
   - По завершении локальной отшлифовки создаётся дамп базы (`pg_dump -Fc`), который переносится и разворачивается на продакшен-VDS (см. `tasks/deploy.md`), чтобы продакшен стартовал с уже готовой выверенной базой за 2025–2026 гг.
2. **Контур 2 — Главный постоянный продакшен-процесс (`ЕИС 44-ФЗ — свежий поток`)**:
   - На продакшене поверх развёрнутой базы включается (`is_active = true`) профиль `ЕИС 44-ФЗ — свежий поток` (`sortBy = UPDATE_DATE` по убыванию) и расписание в `prc_acquisition_schedules`.
   - Планировщик `php artisan process:schedule-acquisition` в фоновом режиме отслеживает появление новых закупок и изменение статусов существующих закупок, запускает разбор новых смет и фиксирует переход закупок со сметами в статус `completed`.

### Выборочный запуск разбора смет (`operator_selective_hold`)

После первичного массового обхода `listing` и `detail` за 1,5 года (при поставленном на паузу гейте `documents`) в `prc_process_work` накапливаются задачи `download` для всех найденных документов. Чтобы запускать скачивание и AI-разбор (`screening` -> `extraction` -> `publication`) выборочно по целевым закупкам, а не по всему архиву сразу:

1. Переведите все накопленные задачи `download` в управляемое удержание (`deferred` с кодом `operator_selective_hold`):
   ```sql
   UPDATE prc_process_work
   SET state = 'deferred',
       next_attempt_at = '2099-01-01 00:00:00+00',
       reason_code = 'operator_selective_hold',
       updated_at = clock_timestamp()
   WHERE stage = 'download'
     AND state IN ('ready', 'deferred');
   ```
2. Разблокируйте `download` только для целевых закупок (по списку `reg_number`, региону, НМЦК или названию документа):
   ```sql
   UPDATE prc_process_work w
   SET state = 'ready',
       next_attempt_at = clock_timestamp(),
       reason_code = 'operator_selective_release',
       updated_at = clock_timestamp()
   FROM prc_procurement_documents d
   JOIN prc_procurements p ON p.id = d.procurement_id
   WHERE w.stage = 'download'
     AND w.subject_id = d.id
     AND p.reg_number IN ('0360100030126000001');
   ```
3. Откройте `documents`, `documents:stage:download` и `documents:stage:prepare` (при необходимости удерживая `documents:stage:screening` и `documents:stage:extraction` до готовности представлений `ready_for_screening`), после чего разблокируйте AI-стадии для выбранных версий файлов.

## Rollback

- Для остановки активного прогона или стадии используйте `php artisan process:control pause <scope_key>` либо `php artisan process:control cancel-run <process_run_uuid>` (см. [`process-controls.md`](process-controls.md)).
- Все изменения в рамках конкретного прогона связаны с `prc_process_runs` и фиксируются в неизменяемом журнале `prc_process_transitions`.

## Escalation и диагностика по доменным логам на продакшене

- Логи пайплайна разделены по доменным каналам в `storage/logs/`:
  - `network-YYYY-MM-DD.log` и `system-warnings-YYYY-MM-DD.log`: транспортные сбои (`network.transport_failure`) и срабатывания сетевых предохранителей (`network.circuit_opened` по `prc_route_health`, `prc_target_health`, `prc_route_target_health`).
  - `platforms-YYYY-MM-DD.log` и `system-warnings-YYYY-MM-DD.log`: предупреждения парсера карточек ЕИС (`EisDetailSource`) с точным указанием `reg_number`, вкладки (`tab`), класса исключения, файла и строки при `schema_mismatch` или `Completeness::Partial`.
  - `process-YYYY-MM-DD.log` и `system-errors-YYYY-MM-DD.log`: непредвиденные исключения в обработчиках (`work.handler_fault` из `WorkRunner`) и открытие инцидентов (`process.incident_opened` в `prc_process_incidents`).
- Если `process:status --platform=eis` показывает задачи в статусе `blocked` или открытые инциденты в `prc_process_incidents`, используйте `php artisan process:run-status <run_uuid> --details` и проверьте `storage/logs/system-errors-*.log` / `storage/logs/system-warnings-*.log`.
- При деградации маршрута (`prc_route_health` / `prc_route_target_health` в состоянии `open`) проверьте доступность VDS-прокси и таблицу маршрутизации хоста (`ip route get <VDS_IP>`).
- Подробное устройство классов и таблиц пайплайна описано в [`../crawling-pipeline.md`](../crawling-pipeline.md) и [`../process-core.md`](../process-core.md).
