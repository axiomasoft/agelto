---
name: archive-observer
description: Строгий регламент наблюдателя за архивным прогоном ЕИС и анализом документов (что проверять, SQL-метрики, стоп-триггеры и запрет на ложное «всё штатно»).
---

# Скилл наблюдателя архивного прогона ЕИС (`archive-observer`)

## Главный принцип
**Цель прогона — реальные опубликованные сметы (`prc_estimates`) по разным закупкам и успешный `extraction`, а не просто вращение счётчиков `prepare` / `screening` / `AgentHub COMPLETED`.**

Запрещено писать «всё штатно», если сработал хотя бы один стоп-триггер ниже.

## Оптимальная схема контура анализа (актуальная архитектура)

- **Сквозной приоритет `extraction > screening`:**
  - `WorkFeeder` + `ProcessPolicy::PRIORITY_STAGES_BY_PARENT` (`analysis => ['extraction']`) — admission сначала выбирает `extraction`.
  - Horizon (`supervisor-process-ai`, `config/horizon.php`): при `PROCESS_AI_SUBTYPE_QUEUES=true` перечисляет очереди `ExtractionQueueGroup::queues()` перед `process-ai` и задаёт `balance => 'off'`.
  - AgentHub (`AgentHubWireCodec`): ставит `priority = 100` для `attached_full`, `rows`, `discovery`, `repair`, `extraction:second_opinion`; `50` для `column_mapper`; `0` для `screening` / `screening:second_opinion`.
- **Webhook AgentHub:** `http://127.0.0.1:8080/api/agenthub/v1/webhook` (`AGENTHUB_WEBHOOK_CALLBACK_BASE_URL=http://127.0.0.1:8080`, регистрация `php artisan llm:agenthub:register-webhook`).
- **Тулкит и гибридный трек:** обязателен собранный release-бинарник `tools/estimates-kit/target/release/agelto-estimates-kit` (`agelto_reference.txt` только для прежних диалоговых заданий при `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` и валидатор `agelto_estimate_v3`); типовые TextGrid (`low`/`medium`) и скрытые листы Smeta.ru идут через `Track 2a` (`HybridExcelTrack` — 1 вызов `column_mapper` + BCMath-парсинг, автоэскалация в `Track 2b`/`3` при >5% ошибок / 0 строк / сбое итогов).
- **Устойчивость к `pool_busy`:** `AgentHubReceiptPolicy` относит `pool_busy` к временному ожиданию ёмкости (`CapacityWait`), поэтому `pool_busy` больше не вешает `handler_hold`.

## Единая проверка на каждом тике (ОБЯЗАТЕЛЬНО)

На **каждом** тике наблюдения (каждые 4–5 мин) в первую очередь запускай единый проверочный скрипт:

```bash
bash scripts/ops/archive-observer-check.sh
```

- **`exit 2` = `ALARM`** (немедленно диагностировать и сообщить пользователю; писать «всё штатно» запрещено).
- Скрипт проверяет 9 блоков: 1) диск (`>= 90%`), 2) `prc_estimates` (30м / 24ч), 3) активные `prc_process_handler_holds` (исключая устаревшие `analysis/1`, `analysis/2`), 4) `ready`-очередь и нулевой выход смет при `extraction ready >= 10`, 5) исходы `extraction` за 30м (`created_at > now() - interval '24 hours'`), 6) `execution_jobs` в AgentHub за 30м, 7) `bh_tasks` за 5м, 8) `llm:reservations:reconcile --dry-run` (`matched=0`), 9) **качество и полнота смет за 2ч** (`0` позиций или потеря `>15%` стоимости относительно `total_amount` → `ALARM`).

## Обязательные показатели на каждой проверке (каждые 4–5 мин)

1. **Бизнес-выход (главный KPI):**
   - `prc_estimates`: число новых смет за сегодня, число **уникальных закупок** (`count(DISTINCT procurement_id)`), разбивка по `provenance_kind` (нативный `.gge` vs LLM `extraction`).
   - `prc_process_work`: дельта `succeeded` и `blocked` по `extraction`, `publication`, `screening`, `prepare`, `detail`.
2. **Качество и отказы LLM (`AgentHub`):**
   - `execution_jobs` за последний час в разрезе `(requested_model, requested_effort, status, error_code)`.
   - Отдельно проверять долю `FAILED` для `extraction` (`medium` и `high`) — не смешивать с `screening` (`low`)!
   - Проверка `llm_accounts` (`status`, `cooldown_until`, `active_inflight`) и зависших `unknown`-резервов (`php artisan llm:reservations:reconcile --dry-run`).
3. **Узкие места и локальные лимиты:**
   - `prc_process_attempts` за последние 10 мин: проверять всплески `deferred` (`rate_limit`, `provider_unavailable`, `no_route`) и `blocked` (`policy_review`, `ai_response_invalid`, `provider_result_unknown`, `invalid_recipe_configuration`).
   - `prc_process_handler_holds`: отсутствие новых `state = 'held'`.
4. **Транспорт ЕИС (`BrowseHub` / `chromium_cdp`):**
   - Живой процесс `chrome --headless=new` (или профили `yandex_mv3`).
   - `bh_tasks` за последние 5 мин: соотношение `consumed` vs `failed`.

## Стоп-триггеры (при срабатывании — НЕМЕДЛЕННО диагностировать и сообщить пользователю)

- **Неполный добор.** При новых `extraction_incomplete` на extraction или publication либо повторных завершённых вызовах без уменьшения `pending` проверь окно и прогон по разделу 6.
- **Нулевой выход смет:** за 15–20 минут `extraction succeeded` = 0 при наличии новых `extraction` или > 20 `screening succeeded`.
- **Массовый блок `extraction`:** `extraction blocked` вырос на `>= 3` за цикл (особенно `policy_review`, `ai_response_invalid`, `invalid_recipe_configuration`).
- **Деградация модели в AgentHub:** доля `FAILED` (`timeout`, `provider_error`, `ingest_invalid_input`) превышает **25%** по любой паре `(model, effort)` (проверять `medium` и `high` отдельно от `low`).
- **Локальный шторм `rate_limit`:** > 50 попыток `work.deferred` с `reason=rate_limit` за 10 мин при свободном AgentHub (`active_inflight = 0`).
- **Новый `handler_hold`** на любой активной стадии (`analysis/3`, `documents/1`, `acquisition/1`), зафиксированный скриптом `scripts/ops/archive-observer-check.sh` (`exit 2`). (`pool_busy` больше не триггерит `handler_hold`.)
- **Зависшие `unknown`-резервы:** `llm:reservations:reconcile --dry-run` показывает `matched > 0`.
- **Деградация `detail`:** `detail blocked` растёт быстрее `detail succeeded`, либо `bh_tasks` даёт > 80% `failed` за 10 мин.

## Эталонный SQL-скрипт одной проверки

```sql
-- 1. Бизнес-выход за сегодня (Agelto DB)
SELECT count(*) AS estimates_today,
       count(DISTINCT procurement_id) AS distinct_procurements,
       count(*) FILTER (WHERE analysis_provenance->>'provenance_kind' = 'deterministic_native') AS native_gge,
       count(*) FILTER (WHERE coalesce(analysis_provenance->>'provenance_kind', '') != 'deterministic_native') AS llm_estimates
FROM prc_estimates
WHERE created_at >= current_date;

-- 2. Ошибки extraction за последний час (Agelto DB)
SELECT state, reason_code, count(*)
FROM prc_process_work
WHERE stage = 'extraction' AND updated_at > now() - interval '1 hour'
GROUP BY 1, 2 ORDER BY 3 DESC;

-- 3. Разбивка AgentHub по model + effort + error_code за последний час (AgentHub DB)
SELECT requested_model, requested_effort, status, error_code, count(*)
FROM execution_jobs
WHERE created_at > now() - interval '1 hour'
GROUP BY 1, 2, 3, 4 ORDER BY 5 DESC;
```

## Диагностические папки анализа и журнал попыток (`ANALYSIS_RUNTIME_DIR`)

Для каждого запуска анализа (`analysis_run_id`) с участием AgentHub создаётся изолированная диагностическая папка с детерминированным именем:

- **Корень:** переменная окружения `ANALYSIS_RUNTIME_DIR` в `config/llm.php` (`llm.analysis_runtime.dir`), по умолчанию `analysis-runtime` относительно `storage/app/private` → `storage/app/private/analysis-runtime`.
- **Путь запуска:** `<YYYY-MM>/<analysis_run_id>/` (UTC-месяц + канонический UUID в нижнем регистре), например `storage/app/private/analysis-runtime/2026-12/<analysis_run_id>/`.
- **Файлы внутри папки:**
  - `journal.jsonl` — append-only JSON Lines по всем попыткам и failover-переключениям (`attempt_number`, `work_id`, `attempt_id`, `remote_job_id`, `model`, `effort`, `provider`, `started_at`, `finished_at`, `outcome`, `error_code`, `error_summary`, `next_action`, а также `stage`, `purpose`, `physical_call_id`, `failover_hop`, `event`, `ts`). Все failover-модели одного документа дозаписываются в **ту же** папку `analysis_run_id`.
  - `summary.log` — компактная человекочитаемая хронология тех же событий.
- **Жизненный цикл и ретеншн:**
  - При **успехе** (публикация смет в `PublicationRepository` либо неэкстрактивный исход скрининга `ignore`/`retain`/`review` в `ScreeningFinalizer`) папка этого `analysis_run_id` и запись состояния в `prc_analysis_run_states` **удаляются сразу после коммита**.
  - При **ошибке / блокировке / `unknown`** папка **сохраняется на диске** для разбора.
  - Команда `php artisan process:retention` удаляет сохранённые диагностические папки (и истёкшие записи `prc_analysis_run_states`) старше `ANALYSIS_RUNTIME_RETENTION_DAYS` (по умолчанию **30 дней**).

### Как найти и прочитать журнал по `analysis_run_id`

1. **Без обращения к БД (по известному UUID запуска):**
   ```bash
   find storage/app/private/analysis-runtime -maxdepth 2 -type d -name "<analysis_run_id>"
   cat storage/app/private/analysis-runtime/<YYYY-MM>/<analysis_run_id>/summary.log
   jq -c . storage/app/private/analysis-runtime/<YYYY-MM>/<analysis_run_id>/journal.jsonl
   ```
2. **Через CLI графовой диагностики или read-only SQL:**
   ```bash
   php artisan process:diagnose --work-id=<work_id>
   php artisan process:diagnose --chain --procurement-id=<procurement_id> --json
   ```
   Относительный путь `diagnostics_rel_path` сохраняется в `prc_analysis_run_states` (`namespace = 'analysis_runtime_diagnostics'`) и в `prc_process_attempts.failure_context->>'diagnostics_rel_path'`:
   ```sql
   SELECT analysis_run_id, payload->>'diagnostics_rel_path' AS diagnostics_rel_path,
          payload->>'status' AS status, payload->>'last_error_code' AS last_error_code, updated_at
   FROM prc_analysis_run_states
   WHERE analysis_run_id = '<analysis_run_id>'
     AND namespace = 'analysis_runtime_diagnostics';
   ```

## Кейсы диагностики сбоев и безопасные CLI-команды

**Жёсткое правило безопасности:** запрещены прямые SQL `UPDATE` / `DELETE` операционных таблиц (`pxm_budgets`, `llm_providers`, `llm_execution_targets`, `prc_process_handler_holds`, `prc_control_scopes`). Всегда используй CLI-команды с валидацией и аудитом.

### 1. Таймаут AgentHub (`timeout`, `gateway_timeout`, `provider_result_unknown`)
- **Симптомы:** в `journal.jsonl` / `summary.log` — `outcome=unknown`, `error_code=provider_result_unknown` или `timeout` (превышен `AGENTHUB_MAX_WAIT_SECONDS` или истекло окно ожидания `result_unavailable`).
- **Что проверить:**
  1. Прочитать `summary.log` и `journal.jsonl` по `analysis_run_id`, взять `remote_job_id` и `(model, effort)`.
  2. Сверить статус задачи в AgentHub DB (`execution_jobs` по `id = <remote_job_id>`) и логи хостового агента.
  3. Проверить зависшие `unknown`-резервы:
     ```bash
     php artisan llm:reservations:reconcile --dry-run
     php artisan llm:reservations:reconcile --older-than-hours=24
     ```
  4. Проверить `AGENTHUB_MAX_WAIT_SECONDS` (в `config/llm.php`) и не упёрся ли документ в слишком крупный слайс.

### 2. Ошибка провайдера / транспорта (`provider_error`, `provider_error_review`, `provider_unavailable`, `remote_poll_unavailable`)
- **Симптомы:** в `journal.jsonl` видны последовательные попытки (`attempt_number=1..N`), failover-переключения (`outcome=failover_retry`, `next_action="Failover hop ..."`), либо финальный блок `max_failover_hops_reached` / `provider_error_review`.
- **Что проверить:**
  1. Проверить по `journal.jsonl`, какая именно пара `(model, effort, provider)` упала первой и с каким `http_status` / `error_code`.
  2. Проверить, соответствует ли `llm_providers.base_url` каноническому `AGENTHUB_BASE_URL` (без прямых SQL `UPDATE llm_providers`!):
     ```bash
     php artisan llm:agenthub:sync-url --check
     php artisan llm:agenthub:sync-url --reason="sync canonical agenthub url"
     ```
  3. Обновить цели/доступность моделей из AgentHub:
     ```bash
     php artisan llm:agenthub:sync
     ```

### 3. Некорректный вход документа / отклонение загрузки (`ingest_invalid_input`, `agenthub_upload_input_rejected`, `validation_failed`)
- **Симптомы:** `outcome=blocked`, `error_code=ingest_invalid_input` или `agenthub_upload_input_rejected`, часто на `stage=extraction` до или сразу после `/v1/jobs`.
- **Что проверить:**
  1. Проверить по `journal.jsonl` / `summary.log`, на каком `work_id` / слайсе и какой модели отклонён файл.
  2. Сверить размер файла и заголовок (`%PDF-` / целостность) с лимитом `AGENTHUB_MAX_UPLOAD_BYTES`.
  3. С помощью `php artisan process:diagnose --work-id=<work_id>` проверить цепочку этапов (`download` → `prepare` → `screening` → `extraction`) на повреждённый или ошибочно классифицированный артефакт. Не перезапускать без разбора первопричины.

### 4. Лимит запросов и шторм `rate_limit` (`rate_limit`, `quota_exhausted`, `llm_all_routes_exhausted`)
- **Симптомы:** всплеск `deferred` с `error_code=rate_limit` / `llm_all_routes_exhausted` при свободном AgentHub (`active_inflight = 0`) либо реальный 429 от upstream.
- **Что проверить (без ручного SQL в `pxm_budgets` и `llm_execution_targets`!):**
  1. Проверить бюджеты Proxyma и корреляционные ограничения («бегунки»):
     ```bash
     php artisan ops:budget audit
     php artisan ops:budget presets
     php artisan ops:budget set agenthub-local --preset=agenthub-local --reason="align local agenthub budget" --dry-run
     php artisan ops:budget set agenthub-local --preset=agenthub-local --reason="align local agenthub budget"
     ```
  2. Синхронизировать состояние аккаунтов и cooldown в AgentHub:
     ```bash
     php artisan llm:agenthub:sync
     ```

### 5. Блокировка обработчика (`handler_hold`, `prc_process_handler_holds.state = 'held'`) или пауза (`paused`)
- **Симптомы:** работа в `prc_process_work` заблокирована с `reason_code=handler_hold` или `paused`, в `journal.jsonl` — `outcome=blocked`, `error_code=handler_hold` / `paused`.
- **Что проверить (без прямых SQL `UPDATE` `prc_process_handler_holds` и `prc_control_scopes`!):**
  1. Диагностировать первопричину инцидента и цепочку:
     ```bash
     php artisan process:diagnose --work-id=<work_id>
     ```
  2. Проверить `prc_process_handler_holds` / `prc_process_incidents` (read-only `SELECT`), `prc_control_scopes` (`control_version`) и `prc_process_work` (`transition_seq`).
  3. После устранения дефекта подтвердить инцидент, снять паузу или перезапустить работу штатным CLI `process:control`:
     ```bash
     php artisan process:control ack-incident <incident_id> --user=<actor_id|email> --reason="root cause fixed" --expected=<version>
     php artisan process:control resume <scope_key> --user=<actor_id|email> --reason="resume after fix" --expected=<control_version>
     php artisan process:control retry-fault <work_id> --user=<actor_id|email> --reason="retry after fix" --expected=<transition_seq>
     php artisan process:control release-handler-hold <stage>:<handler_version> --user=1 --expected=<v> --reason="..."
     ```
     (`release-handler-hold` транзакционно снимает `handler_hold` с optimistic lock и аудитом; прямой SQL `UPDATE prc_process_handler_holds` запрещён.)

### 6. Неполный добор и блокировка публикации

- Секция №9 проверяет уже записанные сметы. Отдельно проверяй `prc_process_work` на `blocked` с `reason_code=extraction_incomplete`. Сообщай `id`, `analysis_run_id`, `analysis_window_id` и стадию.
- При extraction сверяй принятые части и `pending`. Несколько частей одной квитанции допустимы. Если остаток не убывает, проверь `MAX_TOKENS`, привязку `source_anchor` к `source_span` и предел делений.
- При publication проверяй нулевой выход, пропуски `exact` и потерю более 15 % суммы до налогов. При `estimated`/`unknown` сверяй подытоги и сигналы потерь по [инструкции](../../../docs/dev/runbooks/estimate-review.md).
- `candidate_physical_rows` и `candidate_rows` измеряют физические строки. У #600 это 348 строк на 34 позиции, у #602 — 663 на 118. Для ВОР #599 проверь 129 позиций. Ожидание из источника задаёт только точный `PositionManifest`. Не меняй чекпойнт и не запускай повтор автоматически.

### 7. Переполнение диска (`>= 90%`) и падение MinIO (`<title>Agelto</title>` в `bh_tasks`)
- **Симптомы:** секция №1 `archive-observer-check.sh` выдаёт `ALARM: Disk usage >= 90%`; в `bh_tasks.error_detail` появляется HTML `<title>Agelto</title>` вместо JSON (Laravel HTTP 500 `ArtifactUnavailable` при записи в MinIO).
- **Что проверить:**
  1. `df -h /` и `docker system df` (частый источник — старые `agelto_e2e_*` тома и build cache).
  2. Временно поставить `acquisition:stage:detail` на паузу через `process:control pause`, запросить у пользователя подтверждение на очистку (`docker builder prune -f && docker image prune -f && docker volume prune -a -f`), после освобождения места возобновить `detail`.

### 8. Переключение провайдеров (`agy` ↔ `codex`) и `account_disabled` / `missing_read_attachment_ids`
- **Симптомы:** после выключения/включения аккаунта задачи уходят в `blocked (policy_review / account_disabled)` или `ai_response_invalid (missing_read_attachment_ids)`, либо модалка «Разобрать другой моделью» не показывает модели.
- **Что проверить:**
  1. При включении аккаунта в `llm_accounts` (`locally_enabled = true`) обязательно проверить, что `llm_execution_targets.locally_enabled = true` для его моделей (`llm:agenthub:sync` не поднимает обратно вручную выключенные таргеты).
  2. При полном переключении на одного провайдера (например, только `codex`) деактивировать политики второго (`llm_routing_policies.is_active = false`), иначе более приоритетная политика будет выбираться первой и падать с `account_disabled`.
  3. Проверить параллельность в AgentHub DB: `cli_accounts.max_concurrency` (до `8` для CLI-провайдеров) и `agenthub.host.toml` (`max_concurrent_jobs`).
