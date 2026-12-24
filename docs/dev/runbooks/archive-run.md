---
audience: dev
type: runbook
status: living
---

# Локальная репетиция и запуск обхода ЕИС

> Для браузерного транспорта ЕИС используется **BrowseHub v1** (`browsehub-worker` и `php artisan browsehub:workstation`, см. [обзор ЕИС](../eis/_index.md) и [BrowseHub-воркер](../desktop-worker.md)).

Поэтапный прогон сбора закупок ЕИС на локальном стенде без расхода бюджета на платный ИИ, последующее включение разбора смет и перенос результата на
рабочий сервер. Устройство стадий — в [сборе закупок](../crawling-pipeline.md), паузы — в
[управлении стадиями](process-controls.md), планировщик — в [расписании](acquisition-scheduler.md), регламент наблюдателя — в файле `.agents/skills/archive-observer/SKILL.md`.

```mermaid
flowchart LR
    A[Подготовка: сиды, каталог, стадии] --> B[Итерация 1: только листинг]
    B --> C[Итерация 2: карточки]
    C --> D[Итерация 3: изменения и статусы]
    D --> E[Итерация 4: анализ смет и Track 2a]
    D --> F[pg_dump] --> G[Рабочий сервер: включить свежий поток]
```

## Подготовка

До запуска и при изменениях кода во время обхода следуйте [протоколу живого стенда](live-development.md).
Проверяйте обе роли Horizon и четыре демона. Для серверных обновлений используйте [Production CD](production-deploy.md).

1. Сиды: `db:seed` (`BaseSeeder`) создаёт площадки, каталог LLM, промпты, словари, сопоставление статусов, дерево ОКПД2 и профили сбора ([профили](../crawling-pipeline.md#запуск-и-расписание)).
   Каталог прокси ЕИС ставит `EisCrawlerProxySeeder`: ему нужны `EIS_PROXY_SEED_OPERATOR` (id оператора) и
   локальный JSON-файл `resources/proxies/list.json` (формат — в `resources/proxies/list.example.json`,
   поддерживаются аутентифицированные `http`/`https`/`socks5`-прокси); он создаёт профили маршрутов `eis.audit`
   и `default` с бюджетами из `platforms.eis.budgets`. `EisAuditSeeder` добавляет профиль «ЕИС 44-ФЗ — CSV аудит
   (завершённые, ОКПД2 43)» с маршрутом `eis.audit`; перед повторным посевом остановите его прогон ([сетевой слой](../network-layer.md)).
2. Откройте стадии: `php artisan platform:sync-catalog` (`listing`, `detail`, `status_refresh`) и
   `process:sync-documents` (`download`, `prepare`).
3. **Платный ИИ локально не включайте.** Пока не выполнен `process:sync-analysis`, `AnalysisFeeder` не создаёт обращений к
   провайдеру; переменные `AI_*_ENABLED` и `CRAWLER_DOWNSTREAM_ENABLED` стадиями не управляют. Дополнительно держите на паузе
   `documents:platform:eis` или `documents:stage:screening` и `documents:stage:extraction`.
4. Доверие TLS: бандл НУЦ Минцифры (`docker/php/certs/russian-trusted-ca.pem`, манифест `config/platforms/eis-ca.json`)
   попадает в образ при сборке. Проверка: `php artisan process:platform-readiness eis --local` читает файл, сверяет набор
   сертификатов и сроки действия. Прямую сетевую диагностику устанавливает один раз
   `PLATFORM_HEALTH_CODE=eis PLATFORM_HEALTH_SEED_OPERATOR=<id> php artisan db:seed --class=PlatformDirectHealthSeeder`.
5. Предпросмотр профиля и окна без выделения работы: `php artisan process:run <профиль> --preview`; результат можно
   зафиксировать через `--expect-profile-version`.

Отчёты итераций сохраняйте в игнорируемую папку `audits/local/`.

## Итерация 1. Листинг

1. Поставьте на паузу карточки и документы, чтобы отработал только листинг (`--expected` — текущая `control_version`
   скоупа, см. [ранбук](process-controls.md)):
   ```bash
   php artisan process:control pause acquisition:stage:detail --user=1 --reason="листинг и сверка количества" --expected=1
   php artisan process:control pause documents --user=1 --reason="без скачивания и ИИ" --expected=1
   ```
2. Запустите окно: `php artisan process:run <профиль> --kind=archive --from=2025-01-01 --to=2025-01-31`.
3. Следите за проходами: `php artisan process:status --platform=eis`. Блок дня завершён, если его `terminal_proof->>'outcome'`
   равно `complete`. При долге покрытия `listing_coverage_debt` покажите проблемные интервалы текущего запуска:
   ```sql
   SELECT b.partition_payload->>'windowStart' AS date_from,
          b.partition_payload->>'windowEnd'   AS date_to,
          b.terminal_proof->>'outcome'        AS outcome, b.limitation_reason_code, count(*) AS blocks
   FROM prc_crawl_blocks b
   JOIN prc_crawl_runs c ON c.id = b.crawl_run_id
   WHERE c.process_run_id = :run_uuid
     AND (b.terminal_proof IS NULL OR b.terminal_proof->>'outcome' IN ('incomplete', 'observed'))
   GROUP BY 1, 2, 3, 4 ORDER BY 1, 2, 3, 4 LIMIT 20;
   ```
4. Сверьте итог с сайтом: откройте `zakupki.gov.ru`, задайте те же фильтры профиля (44-ФЗ, ОКПД2 41, 42, 43 с учётом
   вложенных — флажок «Искать с учетом вложенных» в интерфейсе по умолчанию снят, в коде запроса он включён — этап
   «Завершён», цена от 100 000) и сравните число результатов с числом уникальных закупок запуска:
   `SELECT count(DISTINCT w.procurement_id) FROM prc_process_run_work rw JOIN prc_process_work w ON w.id = rw.work_id WHERE rw.run_id = :run_uuid`.
5. Убедитесь, что для найденных закупок созданы намерения `stage = 'detail'` в `prc_operation_intents`, ожидающие снятия паузы.

## Итерация 2. Карточки без скачивания и ИИ

1. Снимите паузу карточек, оставив `documents` на паузе:
   `php artisan process:control resume acquisition:stage:detail --user=1 --reason="карточки" --expected=2`.
2. Демон `process-feeder` подаст накопленные намерения в очередь `process-acquisition`. Для каждой закупки `DetailHandler`
   забирает четыре части карточки и сверяет контрольное чтение первой ([карточка](../crawling-pipeline.md#карточка)).
3. Проверьте: `prc_procurements` (статус, этап, начальная цена, `detail_cycle_seq >= 1`, `next_status_due_at`),
   `prc_revisions`, `org_organizations` и `prc_procurement_parties`, `prc_events`, `prc_documents` и `prc_document_versions`
   (метаданные вложений; скачивание удерживает пауза `documents`).
4. Паузы `documents:stage:screening` и `documents:stage:extraction` блокируют выдачу download, включая ручные заявки.
   Для ограниченной проверки скачивания и распаковки используйте изолированную копию без целей и потребителей ИИ,
   с отключённым автоанализом и одной ручной заявкой. Не снимайте общую паузу на живой очереди для такой проверки.
   Подготовка браузерного транспорта, воркера и моделей описана в [настройке разбора смет](../parsing/api-key-only.md#настройка-разбора-смет).

## Итерация 3. Свежий поток и обновление статусов

1. Профиль «ЕИС 44-ФЗ — свежий поток» (сортировка по дате обновления) читает изменения. Проверка дельты за окно и повтор
   для контроля, что повторного `detail` нет:
   ```bash
   php artisan process:run <профиль_потока> --kind=delta --from=<дата> --to=<дата>
   ```
   Уже обработанные карточки отсекаются тремя уровнями: хеш снимка (`snapshot_hash`), ключ намерения (`intent_key`) и ключ
   работы (`work_key`); закрытые дни не читаются повторно благодаря `verifiedThrough`.
2. Обновление статусов выполняет `process:schedule-acquisition` по `next_status_due_at` (интервалы — в
   [сборе закупок](../crawling-pipeline.md#обновление-статусов)). Чтобы проверить без ожидания, сдвиньте
   `next_status_due_at = now() - interval '1 minute'` у 3–5 тестовых закупок и запустите команду вручную.

## Итерация 4. Контур анализа документов, приоритет смет и мониторинг

Проверяйте [баланс стадий и SLO](pipeline-analytics.md) командой `bash scripts/ops/pipeline-analytics.sh` до и после изменения лимитов или числа воркеров.

Перед массовой загрузкой на небольшом диске настройте [пороги выдачи и очистку документов](document-retention.md#маленький-диск-и-backpressure). Проверьте работу `schedule:work` и свободное место с учётом распаковки.

Когда сбор ЕИС завершён (или включён целевой прогон разбора документов):

1. **AgentHub, webhook и Rust-тулкит:**
   - Хостовый AgentHub запускается с `config/agenthub.host.toml` (`execution_mode = "host"`), приложение подключается по `AGENTHUB_BASE_URL=http://172.20.0.1:8095`.
   - Webhook обратных событий настроен на `http://127.0.0.1:8080/api/agenthub/v1/webhook` (`AGENTHUB_WEBHOOK_CALLBACK_BASE_URL=http://127.0.0.1:8080`) и регистрируется командой `php artisan llm:agenthub:register-webhook`.
   - Для `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` и валидации нужен собранный release-бинарник `tools/estimates-kit/target/release/agelto-estimates-kit` (формирует `agelto_reference.txt` с `role: reference` и валидирует результат в контуре `agelto_estimate_v3`).
2. **Track 2a и сквозной приоритет `extraction > screening`:**
   - Подходящие Excel-документы (`low` сложность или скрытые листы Smeta.ru) идут через **`Track 2a` (`HybridExcelTrack`)**: один дешёвый вызов `column_mapper` (`head 30 + tail 25`) + детерминированный BCMath-разбор (`DeterministicSpreadsheetEstimateParser`, `Column10SwapInspector`) с автоэскалацией в `Track 2b`/`3` при >5% ошибок строк, 0 строк или сбое сверки.
   - Чтобы найденные сметы не застревали за массовым скринингом, на всех уровнях включён **сквозной приоритет `extraction > screening`**:
     - `WorkFeeder` + `ProcessPolicy::PRIORITY_STAGES_BY_PARENT` (`analysis => ['extraction']`): в линии `analysis` приоритетно допускает `extraction` перед `screening`.
     - Horizon (`config/horizon.php`, `supervisor-process-ai`): при `PROCESS_AI_SUBTYPE_QUEUES=true` ставит очереди `ExtractionQueueGroup::queues()` (`process-ai-extraction` и подтипы) перед `process-ai` и отключает автобалансировку (`balance => 'off'`).
     - AgentHub (`AgentHubWireCodec::resolveJobPriority`): передаёт `priority=100` для `attached_full`, `rows`, `discovery`, `repair`, `extraction:second_opinion`; `priority=50` для `column_mapper`; `priority=0` для `screening` / `screening:second_opinion`.
3. **Обязательный скрипт проверки и снятие блокировок:**
   - На каждом тике наблюдения запускайте `scripts/ops/archive-observer-check.sh` (**`exit 2` = `ALARM`**). Скрипт проверяет диск (`>=90%`), KPI `prc_estimates` (30м/24ч), активные `prc_process_handler_holds` (исключая устаревшие `analysis/1`, `analysis/2`), `ready`-очередь `extraction`, исходы `extraction` за 30м, задачи AgentHub за 30м, BrowseHub за 5м и зависшие `unknown`-резервы (`llm:reservations:reconcile --dry-run`).
   - Временный отказ `pool_busy` классифицируется в `AgentHubReceiptPolicy` как `CapacityWait` (defer/retry) и больше не вешает `handler_hold`.
   - При наличии устаревшего или отработанного hold снимайте его только официальной CLI-командой (запрещён прямой SQL `UPDATE`):
     ```bash
     php artisan process:control release-handler-hold <stage>:<handler_version> --user=1 --expected=<v> --reason="..."
     ```

## Перенос на рабочий сервер

1. Прогоните локально архивные профили за 2025 и 2026 годы по итерациям 1–2, устраните ошибки разбора карточек, выборочно
   проверьте сметы.
2. Сделайте дамп `pg_dump -Fc` и разверните его на сервере по [процедуре выкладки](../process/deploy.md), чтобы сервер
   стартовал с готовой базой.
3. На сервере включите профиль «ЕИС 44-ФЗ — свежий поток» (`is_active`) и его расписание (`prc_acquisition_schedules`).
4. Платный ИИ включается отдельно: `process:sync-analysis` с явными периодом, лимитом и причиной
   ([LLM-провайдеры](../llm-providers.md)).
