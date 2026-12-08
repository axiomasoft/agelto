---
audience: dev
type: reference
status: living
---

# Конфигурация

Карта файлов `config/` с прикладными настройками. Стандартные файлы Laravel (`app`, `auth`,
`cache`, `database`, `filesystems`, `logging`, `mail`, `queue`, `session`, `services`) здесь не
описываются. Переменные окружения для продакшена — в
[профиле продакшена](../operators/production/production-profile.md), профили моделей — в
[провайдерах LLM](llm-providers.md).

## Где что настраивается

| Файл | Отвечает за | Ключевые разделы |
|---|---|---|
| `process.php` | Process Core: очереди, стадии, службы, лимиты | `lanes`, `admission`, `stages`, `queues`, `daemons`, `projection`, `retention`, `execution`, `diagnostics`, `diagnostic_thresholds`, `max_handler_faults_per_work_version` |
| `outbound.php` | Исходящие запросы к площадкам | бюджеты `origin_budget`/`route_origin_budget`/`egress_origin_budget`/`probe_budget`, `override_bounds`, `scheduling`, `direct_route`, `standalone_operation`, `catalog_providers`, `routing`, `http`, `adapter_health` |
| `proxyma.php` | Прокси-пул Proxyma | `connection`, `wire`, `scheduler`, `extensions` ([сетевой слой](network-layer.md)) |
| `platforms.php`, `platforms/<код>.php` | Площадки и их адаптеры | `definitions`; настройки площадки во вложенном файле (для ЕИС — `eis.php` и `eis-ca.json`) |
| `acquisition.php` | Хранение сырых страниц | `raw_disk`, `raw_fallback_disks`, `raw_html_disk`, `raw_html_gzip`, `raw_html_retention_enabled` |
| `documents.php` | Документы: скачивание, подготовка, хранилище | `disk`, `fallback_disks`, `download`, `prepare`, `format_tools`, `allowed_hosts`, `signature_bytes`, `inspection_max_bytes`, `temporary_*`, `storage` |
| `ai.php` | Анализ документов моделями | `extraction`, `analyzers`, `prepare`, `representations`, `tools`, `eval`, `fixtures`, `dataset_export`, `cost_report`, `reconcile`, `model_eol_warn_days` |
| `llm.php` | Маршруты, профили и квитанции LLM | `analysis_profile`, `profiles_json`, `max_concurrent_candidates_per_document`, `receipts`, `agenthub`, `credentials` ([LLM-провайдеры](llm-providers.md), [каталог](llm-catalog.md)) |
| `settings.php` | Регистрация шести групп Spatie Settings, которые меняет оператор | `settings`, кэш, репозиторий ([справочник](runtime-settings.md)) |
| `reference.php` | Справочники (ОКПД2 и др.) | `classifiers`, `import_chunk_size` |
| `partitioning.php` | Партиционирование (`prc_events`, `prc_revisions`) | `tables`, `interval`, `premake`, `retention`, `eternal`, `minio_lifecycle` |
| `readiness.php` | Проверка готовности окружения | `timeout_seconds`, `cache`, `storage`, `scheduler` |
| `documentation.php` | Публикация этой документации в админке | `root`, `site_directory`, `security_headers` |
| `azguard.php`, `azguard-filament.php` | Права доступа и их подключение к панели | `panels`, `gate`, `decision_sets`; `guard_panel`, `enforce`, `definitions`, `authority`, `abilities`, `exclude` |
| `horizon.php` | Воркеры очередей | супервизоры по очередям `process-*`; роли `core` и `prepare` |
| `cms.php` | Начальный администратор и демо-пароль | `admin_email`, `demo_seed_password` |

Значения по умолчанию и имена переменных окружения берите из самих файлов `config/*.php`:
`.env.example` содержит основные переменные, а остальные перечислены в нём закомментированными со значениями по умолчанию из конфигов.

## Правила, которые проверяются автоматически

`StageQueueMap` собирает маршрут каждой стадии из `process.queues`, `queue.connections` и
`horizon.defaults` и отказывается собираться при нарушении правил:

- таймауты упорядочены: `slice` < таймаут задачи < таймаут Horizon < `retry_after` < `lease`;
- соединение очереди — Redis, у супервизора Horizon для этой очереди `tries = 1`.

Прочее:

- Пороги здоровья адаптера (`adapter_health`): `distinct_inputs` разных входов с ошибкой контракта
  за `window_seconds` переводят адаптер в `held`; возврат к нормальной нагрузке — через
  `ramp_successes` успешных попыток до `normal_concurrency`.

## Что настраивается не в файлах

| Настройка | Где | Как менять |
|---|---|---|
| Правила разбора страниц | `prc_parsing_rule_sets`, `prc_parsing_rule_versions` | `parsing-rules:publish`, `parsing-rules:rollback` или админка |
| Режим автолечения (`disabled`, `propose`, `auto_promote_fallback`) | поле `auto_heal_mode` набора правил | админка (форма набора правил); запуск лечения — `parsing-rules:auto-heal` |
| Шесть групп операционных настроек (параллельность, маршрутизация ИИ, разбор смет, получение документов, лимиты и бюджеты, оповещения) | таблица `prc_settings` | страница «Настройки пайплайна»: [справочник](runtime-settings.md), [инструкция](../operators/how-to/change-pipeline-settings.md) |
| Каталог LLM: провайдеры, модели, аккаунты, цели, политики | таблицы `llm_*` | [управление каталогом](../operators/how-to/manage-llm-catalog.md) |
| Паузы площадок и стадий | таблицы управления процессом | [управление паузами](../operators/how-to/manage-source-pauses.md) |
| Промпты | таблица промптов | [управление промптами](../operators/how-to/manage-prompts.md) |
