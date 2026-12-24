---
audience: dev
type: explanation
status: living
---

# Разработка Agelto

Раздел устроен как инженерная книга, а не каталог исходников. В верхнем меню выбран маршрут
«Разработка», в левой колонке — его постоянное оглавление. Начните с первого раздела и затем
переходите к своей задаче; длинные справочники и ADR не нужны для первого чтения.

## Первый день в проекте

1. [Требования и локальный запуск](getting-started.md) — Docker, Make, `.env` и первый здоровый запуск.
2. [Обзор архитектуры в схемах](architecture-overview.md) и [архитектура](architecture.md) — компоненты, конвейер, отказы, CI, домены и границы слоёв.
3. [Процессы в схемах](processes.md) и [надёжность](reliability.md) — стадии, жизненный цикл
   работы, фоновые службы, правила разбора, асинхронные задачи и реакция на отказы.
4. Выберите рабочий поток: [краулинг](crawling-pipeline.md), [документы](document-pipeline.md) или
   [нейросети и маршруты моделей](llm-providers.md).
5. Перед изменением запускайте нужные проверки из [тестирования](process/testing.md) и
   [шпаргалки команд](commands.md).

[Локальный режим нескольких площадок](runbooks/local-stack.md) и [приёмка документов от 23 декабря](synthesis-phase4.md) описывают действующую установку, результаты испытаний, ограничения загрузки и очистки.

[Аудит конвейера от 12 декабря 2026 года](audits/2026-12-12/_index.md) охватывает сбор, обработку документов, BrowseHub и границы репозиториев.

[Приёмка второй итерации от 13 декабря](audits/2026-12-13/_index.md) описывает чтение объектов, очередь анализа, перенос смет, поиск дублей и сверку объёмов.

[Приёмка третьей итерации от 13 декабря](audits/2026-12-13/iteration-3.md) охватывает решения оператора, целостность ручных заявок и публикации, стоимость чтения очереди и смет, память при разборе PDF.

[Проект единого исходящего контура Proxyma и BrowseHub](architecture/proxyma-browsehub-unified-tunnel.md) описывает маршрутизацию запросов.

## Карта инженерных тем

| Вопрос | Каноническая глава |
|---|---|
| Как устроена система и данные | [Архитектура](architecture.md), [база данных](database.md), [сетевой слой](network-layer.md), [жизненный цикл сущностей](entity-lifecycle-map.md) |
| Как работает сбор и обработка | [Процессы в схемах](processes.md), [краулинг](crawling-pipeline.md), [документы](document-pipeline.md) |
| Как разбирается документ от файла до сметы | [Парсинг документов](parsing/_index.md) |
| Что показывает и меняет админка | [Админ-панель](admin-panel.md), [руководство по админке](../operators/panel/_index.md) |
| Что происходит при сбоях | [Надёжность и обработка отказов](reliability.md), [runbooks](runbooks/_index.md) |
| Где что настраивается | [Конфигурация](configuration.md), [настройки пайплайна в панели](runtime-settings.md) |
| Как работают нейросети | [LLM-провайдеры](llm-providers.md), [каталог и выбор маршрута](llm-catalog.md), [извлечение смет](ai/estimate-extraction.md), [промты](ai/prompts.md) |
| Как выбирается способ разбора сметы | [Треки разбора смет](ai/estimate-tracks.md), [словари парсинга](ai/parsing-dictionaries.md) |
| Как проверить, что правка не ухудшила разбор | [Golden Eval Gate](ai/golden-eval-gate.md) |
| Как скачиваются документы, когда HTTP не проходит | [Desktop-воркер](desktop-worker.md) |
| Как устроен сам портал ЕИС (`zakupki.gov.ru`, Anubis, Varnish, прокси) | [ЕИС: внутренняя кухня](eis/_index.md) |
| Как запустить и проверить код | [Локальный запуск](getting-started.md), [команды](commands.md), [тестирование](process/testing.md), [CI](ci.md) |
| Как готовится production-артефакт | [Docker production](docker/production.md), [модель релизов](process/deploy.md), [руководство оператора](../operators/production/deployment.md) |

## Парсинг документов

- [Карта и сквозной путь](parsing/_index.md)
- [Скрининг и поиск структуры](parsing/screening-and-discovery.md)
- [Окна и склейка](parsing/windows-and-stitching.md)
- [Провайдеры и кэши](parsing/provider-wires.md)
- [Контекст колонок и заголовков](parsing/column-context.md)
- [Сканы и чтение PDF «глазами»](parsing/scans-and-vision.md)
- [Несколько смет в одном PDF](parsing/multi-estimate.md)
- [Форматы и архивы](parsing/formats-and-archives.md)
- [Барьеры дедупликации](parsing/dedup-barriers.md)
- [Слои хранения](parsing/storage-layers.md)
- [Запуск только с ключом API](parsing/api-key-only.md)

## ЕИС (`zakupki.gov.ru`): внутренняя кухня

- [Обзор и карта взаимодействия](eis/_index.md)
- [Периметр защиты: сеть, TLS, Anubis и Varnish](eis/perimeter-and-anubis.md)
- [Каналы данных и эндпоинты ЕИС](eis/channels-and-endpoints.md)
- [Сеть, прокси и инфраструктура каналов](eis/network-and-proxies.md)
- [Браузерный контур и Session-Broker](eis/browser-and-session-broker.md)

## Основа и интерфейсы

- [Обзор архитектуры в схемах](architecture-overview.md)
- [Архитектура](architecture.md)
- [Обновление окружения](runbooks/environment-upgrade.md)
- [Предложения и открытые решения](proposals.md)
- [База данных](database.md)
- [Политики очистки и история прогонов](cleanup-pipeline.md)
- [Сетевой слой и прокси](network-layer.md)
- [Админ-панель](admin-panel.md)
- [Карта жизненного цикла](entity-lifecycle-map.md)
- [Машины состояний](state-machines.md)
- [OCDS mapping](ocds-mapping.md)
- [Контракт события ProcurementSucceeded v1](contracts/procurement-succeeded-v1.md)
- [Контракт release readiness v1](contracts/release-readiness-v1.md)
- [Контракт admission read budget](contracts/read-budget-admission-v1.md)

## Пайплайны

- [Краулинг](crawling-pipeline.md)
- [Документы](document-pipeline.md)
- [LLM-провайдеры](llm-providers.md)
- [Каталог LLM и выбор маршрута](llm-catalog.md)
- [Desktop-воркер и резервное скачивание](desktop-worker.md)
- [Контракт извлечения смет](ai/estimate-extraction.md)
- [Треки разбора смет](ai/estimate-tracks.md)
- [Процессы в схемах](processes.md)
- [Надёжность и обработка отказов](reliability.md)
- [Конфигурация](configuration.md)
- [Настройки пайплайна (панель)](runtime-settings.md)
- [CI](ci.md)

## AI и контекст агента

- [Промты](ai/prompts.md)
- [Словари парсинга](ai/parsing-dictionaries.md)
- [Golden Eval Gate](ai/golden-eval-gate.md)
- [Промт-инженерия](ai/prompt-engineering.md)
- [Экономика AI](ai/economics.md)
- [Feature card: screening](ai/feature-card-screening.md)
- [Feature card: estimate extraction](ai/feature-card-estimate-extraction.md)
- [Обучающий контур](ai/training-loop.md)
- [Локальное LLM-обучение](ai/local-llm-training.md)

## Среда и ежедневная работа

- [Docker: обзор](docker/index.md)
- [Docker: development](docker/development.md)
- [Docker: production](docker/production.md)
- [Docker troubleshooting](docker/troubleshooting.md)

## Справочник и редкие задачи

- [Команды](commands.md)
- [Рецепты](recipes.md)
- [Troubleshooting](troubleshooting.md)
- [Статический анализ](static-analysis.md)
- [Модель деплоя](process/deploy.md) — инженерное объяснение immutable release; пошаговый production-сценарий находится в [книге оператора](../operators/production/deployment.md).
- [Тестирование](process/testing.md)
- [Runbooks](runbooks/_index.md)

## Архитектурные решения 0001–0005

- [0001: мегадомен prc](adr/0001-prc-megadomain.md)
- [0002: транспортный фасад Prism](adr/0002-prism-transport-facade.md)
- [0003: извлечение смет окнами](adr/0003-row-range-plus-windowed-fallback.md)
- [0004: JSONB для результатов «не смета»](adr/0004-jsonb-for-non-estimate-results.md)
- [0005: защищённые промпты](adr/0005-protected-prompts.md)

## Архитектурные решения 0006–0013

- [0006: bounded contexts как каталоги](adr/0006-bounded-contexts-as-folders.md)
- [0007: OCDS как слой обмена](adr/0007-ocds-as-exchange-layer.md)
- [0008: тонкий срез provenance](adr/0008-thin-provenance-slice.md)
- [0009: переход документа принадлежит финализации стадии](adr/0009-job-owns-document-transition.md)
- [0010: представление входа](adr/0010-input-representation.md)
- [0011: позиции сметы и границы окон](adr/0011-position-manifest-and-unified-windowing.md)
- [0012: партиционирование переходов и checkpoint-снимки проекций](adr/0012-process-transitions-partitioning-and-checkpoints.md)
- [0013: стратегия хранения попыток и отказов Process Core](adr/0013-process-attempts-retention-strategy.md)
