---
audience: dev
type: reference
status: living
---

# Настройки пайплайна во время работы

Часть параметров конвейера оператор меняет в админ-панели без релиза и перезапуска:
«Система» → «Настройки пайплайна». Значения хранятся в таблице `prc_settings` (Spatie Laravel
Settings, шесть групп) и читаются службами при каждом обращении. Неизменяемые и секретные
параметры остаются в `config/*.php` и окружении — см. [конфигурацию](configuration.md).
Описание для руководителя: [настройки пайплайна](../managers/pipeline-settings.md).

## Устройство

| Элемент | Роль |
|:--|:--|
| `app/Settings/*Settings.php` | Шесть типизированных групп с правилами валидации (`rules()`); общий предок `AgeltoSettings` |
| `database/settings/*.php` | Миграции настроек: начальные значения |
| `PipelineSettingsPage` | Страница панели `pipeline-settings`: вкладки по группам, сохранение одной кнопкой |
| `SavePipelineSettingsAction` | Атомарное сохранение всех групп с проверкой, что их не изменил другой оператор |
| `ValidateSavingSettings` | Слушатель `SavingSettings`: валидирует любую группу при любом способе записи |
| `ProcessLaneSettingsSynchronizer` | Слушатель `SettingsSaved`: переносит параллелизм в таблицу пулов Process Core |
| `SafeLlmSettings` | Читатель для LLM-слоя: при отсутствии настроек (пустая БД, юнит-тесты) возвращает значения по умолчанию |

```mermaid
sequenceDiagram
    actor Оператор
    participant Page as PipelineSettingsPage
    participant Action as SavePipelineSettingsAction
    participant Val as ValidateSavingSettings
    participant DB as prc_settings
    participant Sync as ProcessLaneSettingsSynchronizer
    participant Lanes as prc_process_lanes

    Оператор->>Page: «Сохранить настройки»
    Page->>Action: состояние формы + исходное состояние
    Action->>DB: транзакция, блокировка строк групп, advisory-lock
    Action->>Action: сравнить с исходным (чужая правка → ошибка «обновите страницу»)
    Action->>Val: save() каждой изменённой группы
    Val->>Val: rules() + потолок Horizon
    Action->>DB: запись
    DB-->>Sync: SettingsSaved (PipelineConcurrencySettings)
    Sync->>Lanes: max_running, max_outstanding = 2 × max_running
    Page-->>Оператор: уведомление и запись в журнал process (settings.pipeline_updated)
```

Что важно знать:

- **Оптимистичная блокировка.** Если другой оператор изменил то же поле после открытия формы,
  сохранение отклоняется с просьбой обновить страницу. Кнопка «Сбросить несохранённые правки»
  перечитывает значения из БД.
- **Живая синхронизация пулов.** Сохранение группы `pipeline_concurrency` в той же транзакции
  обновляет `prc_process_lanes`: `max_running` = значение настройки, `max_outstanding` = в два раза
  больше, `low_watermark` и `refill_max` = значение настройки; растёт `policy_version`. Перезапуск
  Horizon и демонов не нужен. Уменьшить лимит ниже числа активных резервирований нельзя:
  сохранение вернёт ошибку, пока работа не освободит пул.
- **Потолок Horizon.** Значение параллелизма не может превышать `maxProcesses − 1` соответствующего
  супервизора из `config/horizon.php` (`HORIZON_DOWNLOAD_MAX_PROCESSES` = 10, `HORIZON_PREPARE_MAX_PROCESSES` = 8,
  `HORIZON_AI_MAX_PROCESSES` = 24, `HORIZON_PUBLICATION_MAX_PROCESSES` = 6 по умолчанию): воркеров
  должно хватать на один больше, чем слотов. Повторное подтверждение формы без изменений тоже
  проверяет потолок.
- **Кэш.** Настройки кэшируются в Redis (`SETTINGS_CACHE_ENABLED`, по умолчанию включён,
  `SETTINGS_CACHE_STORE`=`redis`); локальный memo выключен, поэтому долгоживущие воркеры и демоны
  видят правку сразу.
- **Права.** Страница и страница «Управление парсингом смет» доступны ролям «Оператор» и
  «Супер-администратор» (`ProcessControlPermission::PipelineSettingsPageView`); аналитик их не видит.
- **Аудит.** Каждое сохранение пишет в журнал `process` событие `settings.pipeline_updated` с
  пользователем, затронутыми группами и парами «было → стало».

## Справочник параметров

Столбец «Читает» показывает единственного потребителя значения в коде. Строки «не читается» —
параметры, которые панель сохраняет, но ни одна служба сейчас не использует; для некоторых из них
действует одноимённый параметр окружения (указан в ячейке). Менять такое значение в панели
бессмысленно, пока потребитель не подключён к настройке.

### Пул и параллелизм

Группа `pipeline_concurrency`, класс `PipelineConcurrencySettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `auto_download_enabled` | Автозапуск скачивания документов | вкл | вкл/выкл | `DocumentFeeder` |
| `auto_analysis_enabled` | Автозапуск анализа (скрининг, извлечение) | вкл | вкл/выкл | `AnalysisFeeder` |
| `download_max_parallel` | Параллельных скачиваний (lane `download`) | 4 | 1…16 | `ProcessLaneSettingsSynchronizer` |
| `prepare_max_parallel` | Параллельных подготовок (lane `prepare`) | 3 | 1…12 | `ProcessLaneSettingsSynchronizer` |
| `analysis_max_parallel_documents` | Документов в анализе одновременно (lanes `analysis`, `analysis.screening`, `analysis.extraction`) | 10 | 1…32 | `ProcessLaneSettingsSynchronizer` |
| `publication_max_parallel` | Параллельных публикаций (lane `publication`) | 2 | 1…8 | `ProcessLaneSettingsSynchronizer` |
| `max_concurrent_windows_per_document` | Окон одного документа в работе одновременно (защита от монополизации) | 2 | 1…8 | `AdmissionRepository` |
| `max_concurrent_candidates_per_document` | Кандидатов «другой моделью» на документ | 5 | 1…10 | не читается: действует `LLM_MAX_CONCURRENT_CANDIDATES_PER_DOCUMENT` (5) |
| `feeder_batch_limit` | Размер порции фидера | 25 | 5…200 | не читается |

### Маршрутизация LLM

Группа `llm_routing`, класс `LlmRoutingSettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `triage_model_key` | Модель для скрининга и маппера колонок | gpt-6-luna | ключ модели из каталога | `SafeLlmSettings` |
| `triage_effort` | Уровень рассуждения для скрининга | none | none / low / medium | `SafeLlmSettings` |
| `prefer_subscription_quota_over_api` | Сначала подписочные цели AgentHub, потом платный API | вкл | вкл/выкл | `SmartTargetResolver` |
| `allow_paid_api_fallback` | Разрешить переход с подписки на платный API | вкл | вкл/выкл | `SmartTargetResolver` |
| `max_failover_hops` | Сколько раз переключаться на следующую цель при сбое | 3 | 0…8 | `SmartTargetResolver`, `AnalysisGeneration` |
| `min_quota_5h_headroom` | Минимальный остаток 5-часовой квоты подписки (доля) | 0.06 | 0.01…0.50 | `SmartTargetResolver` |
| `min_quota_7d_headroom` | Минимальный остаток 7-дневной квоты (доля) | 0.04 | 0.01…0.50 | `SmartTargetResolver` |
| `account_cooldown_default_seconds` | Пауза аккаунта после 429 без `Retry-After` | 180 | 15…3600 | `SmartTargetResolver` |
| `agenthub_enabled` | Использовать цели AgentHub при выборе маршрута | вкл | вкл/выкл | `SmartTargetResolver` |
| `agenthub_webhooks_enabled` | Ждать результат по вебхуку, опрос — запасной путь | вкл | вкл/выкл | `AgentHubConnection` |
| `agenthub_poll_interval_seconds` | Период запасного опроса задач | 45 | 2…120 | `AgentHubConnection` |
| `agenthub_max_wait_seconds` | Крайний срок ожидания асинхронной задачи | 900 | 60…3600 | `AgentHubConnection` |
| `agenthub_recovery_max_hours` | Сколько часов потерянную задачу ещё можно восстановить | 24 | 1…72 | `AsyncOperationRepository` |
| `openai_use_responses_api` | Резерв: протокол OpenAI Responses | вкл | вкл/выкл | не читается |
| `enable_openai_prompt_caching` | Кэш префикса промта OpenAI | вкл | вкл/выкл | `SmartTargetResolver` |
| `openai_prompt_cache_ttl` | Время жизни записи кэша OpenAI | 30m | none / 30m / 12h | `SmartTargetResolver` |
| `openai_background_mode_tier` | Тарифный режим OpenAI (фон, пакеты) | standard | standard / bg_2h / bg_8h / batch | `SmartTargetResolver` |
| `openai_pdf_vision_detail` | Детализация чтения PDF у OpenAI | high | low / high / auto | не читается |
| `openai_max_prompt_tokens` | Потолок входных токенов OpenAI (ниже барьера 272K) | 240000 | 32000…1000000 | `SmartTargetResolver` |
| `gemini_pdf_media_resolution` | Разрешение PDF для Gemini | MEDIA_RESOLUTION_HIGH | MEDIA_RESOLUTION_LOW / MEDIA_RESOLUTION_MEDIUM / MEDIA_RESOLUTION_HIGH | не читается |
| `gemini_whole_pdf_min_pages` | С какого числа страниц Gemini получает PDF целиком | 75 | 10…300 | `SmartTargetResolver` |
| `enable_gemini_legacy_explicit_cache` | Явный контекстный кэш (только устаревшие Gemini 2.5/3) | выкл | вкл/выкл | `SafeLlmSettings` |

### Парсинг смет

Группа `estimate_parsing`, класс `EstimateParsingSettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `screening_preview_head_pages` | Страниц PDF с начала для скрининга | 4 | 1…20 | `ScreeningPreviewBuilder` |
| `screening_preview_tail_pages` | Страниц PDF с конца для скрининга | 2 | 0…10 | `ScreeningPreviewBuilder` |
| `screening_excel_preview_head_rows` | Строк Excel с начала (скрининг и маппер) | 30 | 10…100 | `ScreeningPreviewBuilder`, `HybridExcelTrack` |
| `screening_excel_preview_tail_rows` | Строк Excel с конца (скрининг и маппер) | 25 | 5…100 | `ScreeningPreviewBuilder`, `HybridExcelTrack` |
| `screening_confidence_low` | Нижний порог уверенности скрининга | 0.40 | 0.05…0.95 | не читается |
| `screening_confidence_high` | Ниже этой уверенности сложность поднимается до `medium` | 0.75 | > `screening_confidence_low`, ≤ 0.99 | `ComplexityGuard` |
| `deterministic_native_enabled` | Трек 1: нативные форматы без LLM | вкл | вкл/выкл | `ComplexityGuard`, `NativeEstimateTrack`, `SmartAnalysisTargetSelector` |
| `hybrid_excel_mapper_enabled` | Трек 2a: гибридный Excel | вкл | вкл/выкл | `ComplexityGuard`, `HybridExcelTrack` |
| `enable_content_hash_reuse` | Повторное использование по содержимому (уровни A и B) | вкл | вкл/выкл | `PrepareReuseService`, `AnalysisReuseService` |
| `enable_sibling_format_dedup` | Дедупликация одного файла в разных форматах | вкл | вкл/выкл | `ProcurementSiblingDeduplicator` |
| `api_window_pages` | Размер окна при чтении PDF через API | 10 | 3…30 | не читается |
| `api_window_overlap_pages` | Перекрытие окон | 1 | 0…3 | не читается |
| `attached_dialogue_max_pages` | Порог резки PDF перед отправкой в AgentHub | 120 | 10…500 | не читается |
| `max_estimates_per_document` | Максимум смет в одном томе | 20 | 1…100 | не читается: действует `AI_EXTRACTION_MAX_ESTIMATES_PER_DOCUMENT` (20) |
| `pdf_vision_ocr_ratio_threshold` | Доля OCR-страниц, после которой PDF читает модель «глазами» | 0.50 | 0.05…1.0 | `ComplexityGuard` |
| `default_vat_rate` | Базовая ставка НДС | 0.22 | 0…0.30 | не читается |
| `allowed_vat_rates` | Допустимые ставки НДС | 0.22; 0.20; 0.10; 0.07; 0.05; 0.00 | список, ставки 0…0.30 | не читается |
| `usn_compensation_nr_share` | Доля НР для компенсации НДС при УСН | 0.1712 | 0.xxxxxx | `EstimateArithmeticVerifier` |
| `usn_compensation_sp_share` | Доля СП для компенсации НДС при УСН | 0.15 | 0.xxxxxx | `EstimateArithmeticVerifier` |
| `usn_input_vat_rate` | Ставка входного НДС при УСН | 0.22 | 0.xxxx | `EstimateArithmeticVerifier` |
| `nr_sp_rate_rounding_mode` | Округление ставок НР/СП | auto | auto / integer / two_decimals / unrounded | `EstimateArithmeticVerifier` |
| `line_rounding_tolerance_rub` | Допуск строки, ₽ | 0.02 | число, до 4 знаков | `EstimateArithmeticVerifier` |
| `line_rounding_tolerance_pct` | Допуск строки, доля | 0.001 | 0…0.05 | `EstimateArithmeticVerifier` |
| `section_tolerance_pct` | Допуск раздела, доля | 0.0005 | 0…0.05 | `EstimateArithmeticVerifier` |
| `legacy_whole_ruble_mode` | Архивные сметы с округлением до рубля (допуск 1,00 ₽) | выкл | вкл/выкл | `EstimateArithmeticVerifier` |
| `max_reasks_per_document` | Переспросов на документ (фактический предел — не больше 1: `min(значение, 1)`) | 2 | 0…5 | `ReaskPolicy` |
| `reask_budget_cap_ratio` | Потолок стоимости переспросов от первичного разбора | 0.35 | 0…1.0 | `ReaskPolicy` |

### Скачивание и архивы

Группа `document_acquisition`, класс `DocumentAcquisitionSettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `eis_download_transport_mode` | Транспорт скачивания с ЕИС | http_then_browser_fallback | `http_then_browser_fallback` / `http_only` / `browser_only` | `DownloadHandler` |
| `eis_download_route_profile` | Профиль маршрутов Proxyma для скачивания | eis-download | 1…128 символов | `DownloadHandler`, `RuntimeDownloadHandler` |
| `eis_http_failures_before_browser_fallback` | Сколько HTTP-сбоев до перехода на браузер | 3 | 1…10 | `DownloadHandler` |
| `eis_anubis_immediate_browser_fallback` | Сразу в браузер при проверке Anubis | вкл | вкл/выкл | `DownloadHandler` |
| `desktop_download_lease_seconds` | Срок аренды задачи desktop-воркером | 180 | 60…600 | `DesktopDownloadController` |
| `download_max_mb` | Потолок размера файла при проверке формата и загрузке desktop-воркера | 256 | 10…1024 | `DocumentFormatInspector`, `DesktopDownloadController` |
| `archive_max_depth` | Глубина вложенности архивов | 3 | 1…5 | `ArchiveBudget` |
| `archive_max_files` | Файлов в архиве | 200 | 10…2000 | `ArchiveBudget` |
| `archive_max_total_mb` | Суммарный распакованный объём, МиБ | 500 | 50…2048 | `ArchiveBudget` |
| `archive_max_entry_mb` | Размер одного файла в архиве, МиБ | 100 | 10…512 | `ArchiveBudget` |
| `archive_max_ratio` | Коэффициент сжатия (защита от zip-бомб) | 100 | 10…500 | `ArchiveBudget` |
| `archive_max_path_length` | Длина пути внутри архива | 240 | 64…1024 | `ArchiveBudget` |
| `prepare_max_ocr_pages` | Только часть ключа повторного использования; сам лимит — `documents.prepare.max_ocr_pages` | 300 | 10…1000 | `PrepareReuseService` |
| `prepare_ocr_languages` | Только часть ключа повторного использования; языки — `documents.prepare.languages` | rus+eng | 2…64 символа | `PrepareReuseService` |
| `prepare_artifact_max_bytes` | Размер текстового представления (сетки) | 8388608 | 1 МиБ…32 МиБ | `TextGridRenderer`, `AnalysisRepresentation` |
| `prepare_quality_threshold` | Только часть ключа повторного использования; порог — `documents.prepare.quality_threshold` | 0.10 | 0…1.0 | `PrepareReuseService` |
| `skip_extensions` | Расширения, которые не обрабатываются | sig, p7s, dwg, dxf, exe, dll, lnk | список | `DocumentFormatInspector`, `ArchiveStrategy` |
| `skip_filename_patterns` | Шаблоны имён, которые не обрабатываются | desktop.ini, Thumbs.db, .DS_Store, __MACOSX/* | список | `ArchiveStrategy`, `PrepareReuseService` |

### Бюджет и лимиты

Группа `budget_limits`, класс `BudgetAndLimitsSettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `global_daily_spend_cap_usd` | Суточный потолок платных вызовов, USD | 50.00 | число, до 4 знаков | `SmartTargetResolver` |
| `max_cost_per_document_usd` | Потолок стоимости одного документа, USD | 2.50 | число, до 4 знаков | `SmartTargetResolver` |
| `unknown_exposure_cap_usd` | Потолок «неизвестной» экспозиции на аккаунт, USD | 5.00 | число, до 4 знаков | `FinancialReservationRepository` |
| `low_balance_warn_usd` | Предупреждение о низком остатке, USD | 20.00 | число, до 4 знаков | `ProviderBillingSyncService` |
| `low_balance_critical_usd` | Критический остаток, USD | 5.00 | число, до 4 знаков | `ProviderBillingSyncService` |
| `gemini_prepay_auto_pause_on_402` | Пауза биллинг-группы при HTTP 402 предоплаты Gemini | вкл | вкл/выкл | `SmartTargetResolver` |
| `openai_data_residency_multiplier` | Наценка OpenAI за региональное хранение (1.0 или 1.1) | 1.0 | 1.0 / 1.1 | `SmartTargetResolver` |
| `usd_to_rub_rate` | Курс для отчётов | 90.0 | 1…1000 | `FinancialReservationRepository`, `LlmSpendCard` |
| `billing_reconcile_drift_warn_pct` | Порог расхождения биллинга, % | 5.0 | 0.5…50.0 | `ProviderBillingSyncService` |
| `receipt_retention_days` | Срок хранения квитанций | 90 | 14…365 | не читается |

### Алерты и диагностика

Группа `alerting_diagnostics`, класс `AlertingAndDiagnosticsSettings`.

| Параметр | Что задаёт | По умолчанию | Диапазон | Читает |
|:--|:--|:--|:--|:--|
| `telegram_alerts_enabled` | Отправлять алерты в Telegram | вкл | вкл/выкл | `PipelineAlert` |
| `alert_antispam_minutes` | Окно дедупликации алертов | 60 | 5…1440 | не читается: действует `AI_PIPELINE_ALERT_ANTISPAM_MINUTES` (60) |
| `analysis_stuck_minutes` | Скрининг считается зависшим, мин | 30 | 5…240 | не читается: `AI_PIPELINE_ANALYSIS_STUCK_MINUTES` (30) |
| `checkpoint_stuck_minutes` | Извлечение без чекпоинта, мин | 60 | 10…360 | не читается: `AI_PIPELINE_CHECKPOINT_STUCK_MINUTES` (60) |
| `document_stuck_minutes` | Документ в стадии слишком долго, мин | 60 | 10…720 | не читается: `AI_PIPELINE_DOCUMENT_STUCK_MINUTES` (60) |
| `backlog_threshold` | Очередь документов в стадиях, шт | 200 | 10…10000 | не читается: `process.diagnostic_thresholds.backlog_threshold` (200) |
| `failure_rate_window_hours` | Окно доли ошибок, ч | 1 | 1…24 | не читается: `process.diagnostic_thresholds` (1) |
| `failure_rate_threshold_percent` | Порог доли ошибок, % | 50.0 | 5…100 | не читается: `process.diagnostic_thresholds` (50) |
| `no_completions_minutes` | Простой без завершений при очереди, мин | 120 | 15…1440 | не читается: `process.diagnostic_thresholds` (120) |
| `model_eol_warn_days` | За сколько дней предупреждать о выводе модели | 30 | 7…180 | не читается: `AI_MODEL_EOL_WARN_DAYS` (30) |
| `ca_cert_expiry_warn_days` | Предупреждение о сроке корневых сертификатов, дней | 60 | 14…180 | `PlatformCertificateCheck` |
| `ca_cert_expiry_critical_days` | Критический срок сертификатов, дней | 14 | ≥ 1, < `ca_cert_expiry_warn_days` | `PlatformCertificateCheck` |
| `quota_exhaustion_warn_percent` | Алерт при исчерпании квот 5h/7d, % | 85 | 50…99 | `SafeLlmSettings` |
| `unknown_spike_threshold` | Всплеск документов `unknown` за сутки | 20 | 5…500 | не читается: `AI_PIPELINE_UNKNOWN_SPIKE_THRESHOLD` (20) |
| `unprocessable_spike_threshold` | Всплеск `unprocessable` за сутки | 5 | 1…500 | не читается: `AI_PIPELINE_UNPROCESSABLE_SPIKE_THRESHOLD` (5) |
| `estimate_mismatch_threshold` | Всплеск расхождений арифметики | 5 | 1…500 | не читается: `AI_PIPELINE_ESTIMATE_MISMATCH_THRESHOLD` (5) |

## Как добавить настройку

1. Добавьте свойство в нужный класс `app/Settings/*Settings.php` и правило в `rules()`.
2. Создайте миграцию в `database/settings/` со значением по умолчанию (`$this->migrator->add`).
3. Добавьте поле на вкладку `PipelineSettingsPage` и учтите его в `SavePipelineSettingsAction`,
   если нужна особая обработка типа.
4. Читайте значение через `app(<Класс>::class)`; в LLM-слое — через `SafeLlmSettings`, который
   переживает пустую БД. Параметр без потребителя в панель не добавляйте.
5. Обновите этот справочник и [страницу для руководителя](../managers/pipeline-settings.md).
