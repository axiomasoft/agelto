---
audience: dev
type: runbook
status: living
---

# Локальная репетиция и запуск обхода ЕИС

> После выделения пакетов сверяйте команды, драйверы и состояние станции с [проверкой BrowseHub от 12 декабря](../audits/2026-12-12/browser.md). Упоминания встроенного desktop-worker и его флагов ниже относятся к прежней поставке.

Поэтапный прогон сбора закупок ЕИС на локальном стенде без расхода бюджета на платный ИИ и перенос результата на
рабочий сервер. Устройство стадий — в [сборе закупок](../crawling-pipeline.md), паузы — в
[управлении стадиями](process-controls.md), планировщик — в [расписании](acquisition-scheduler.md).

```mermaid
flowchart LR
    A[Подготовка: сиды, каталог, стадии] --> B[Итерация 1: только листинг]
    B --> C[Итерация 2: карточки]
    C --> D[Итерация 3: изменения и статусы]
    D --> E[pg_dump] --> F[Рабочий сервер: включить свежий поток]
```

## Подготовка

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
4. Для отдельной итерации скачивания и распаковки удерживайте `documents:stage:screening` и
   `documents:stage:extraction`. Снятие общей паузы `documents` откроет скачивание всей накопленной очереди.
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

## Перенос на рабочий сервер

1. Прогоните локально архивные профили за 2025 и 2026 годы по итерациям 1–2, устраните ошибки разбора карточек, выборочно
   проверьте сметы.
2. Сделайте дамп `pg_dump -Fc` и разверните его на сервере по [процедуре выкладки](../process/deploy.md), чтобы сервер
   стартовал с готовой базой.
3. На сервере включите профиль «ЕИС 44-ФЗ — свежий поток» (`is_active`) и его расписание (`prc_acquisition_schedules`).
4. Платный ИИ включается отдельно: `process:sync-analysis` с явными периодом, лимитом и причиной
   ([LLM-провайдеры](../llm-providers.md)).
