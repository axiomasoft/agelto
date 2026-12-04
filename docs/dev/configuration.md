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
| `process.php` | Process Core: очереди, стадии, службы, лимиты | `lanes`, `admission`, `stages`, `queues`, `daemons`, `projection`, `retention`, `execution`, `max_handler_faults_per_work_version`, `diagnostic_thresholds` |
| `outbound.php` | Исходящие запросы к площадкам | бюджеты `origin_budget`/`route_origin_budget`/`egress_origin_budget`/`probe_budget`, `scheduling`, `direct_route`, `routing`, `http`, `health`, `adapter_health` |
| `proxyma.php` | Прокси-пул | `connection`, `private_proxies`, `wire`, `scheduler` |
| `platforms.php`, `platforms/eis.php` | Площадки и их адаптеры | `definitions`; настройки конкретной площадки во вложенном файле |
| `acquisition.php` | Хранение сырых страниц | `raw_disk`, `raw_html_gzip`, `raw_html_retention_enabled` |
| `documents.php` | Документы: скачивание, подготовка, хранилище | `download`, `prepare`, `format_tools`, `allowed_hosts`, `storage` |
| `ai.php` | Анализ документов моделями | `screening`, `extraction`, `prepare`, `tools`, `eval`, `dataset_export`, `cost_report` |
| `llm.php` | Провайдеры моделей и цены | `analysis_profile`, `profiles`, `agenthub`, `credentials`, `model_pricing` |
| `reference.php` | Справочники (ОКПД2 и др.) | `classifiers`, `import_chunk_size` |
| `partitioning.php` | Партиционирование таблиц | `tables`, `interval`, `premake`, `retention` |
| `readiness.php` | Проверка готовности окружения | `timeout_seconds`, `storage`, `scheduler` |
| `documentation.php` | Публикация этой документации в админке | `root`, `site_directory`, `security_headers` |
| `azguard.php`, `azguard-filament.php` | Права доступа и панели админки | `panels`, `gate`, `decision_sets` |
| `horizon.php` | Воркеры очередей | супервизоры по очередям `process-*` |

## Правила, которые проверяются автоматически

`StageQueueMap` собирает маршрут каждой стадии из `process.queues`, `queue.connections` и
`horizon.defaults` и отказывается собираться при нарушении правил:

- таймауты упорядочены: `slice` < таймаут задачи < таймаут Horizon < `retry_after` < `lease`;
- соединение очереди — Redis, у супервизора Horizon для этой очереди `tries = 1`.

Прочее:

- Пороги здоровья адаптера (`adapter_health`): `distinct_inputs` разных входов с ошибкой контракта
  за `window_seconds` переводят адаптер в `held`.

## Что настраивается не в файлах

| Настройка | Где | Как менять |
|---|---|---|
| Правила разбора страниц | `prc_parsing_rule_sets`, `prc_parsing_rule_versions` | `parsing-rules:publish`, `parsing-rules:rollback` или админка |
| Режим автолечения (`disabled`, `propose`, `auto_promote_fallback`) | поле `auto_heal_mode` набора правил | админка (форма набора правил); запуск лечения — `parsing-rules:auto-heal` |
| Паузы площадок и стадий | таблицы управления процессом | [управление паузами](../operators/how-to/manage-source-pauses.md) |
| Промпты | таблица промптов | [управление промптами](../operators/how-to/manage-prompts.md) |
