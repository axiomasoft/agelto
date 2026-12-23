---
audience: dev
type: reference
status: living
---

# Ранбуки

- [Локальный режим нескольких площадок](local-stack.md) — экземпляр, сборка, профили и допуск.
- [Разработка при работающих воркерах](live-development.md) — зависимости, остановка и проверка процессов.
- [Production CD](production-deploy.md) — GHCR, SSH, переключение HTTP и откат.
- [Восстановление Process Core](process-recovery.md) — здоровье демонов, аренды и диагностика.
- [Анализ завис](stuck-analysis.md) — lease/статусы не двигаются.
- [Ошибки Gemini](gemini-errors.md) — квоты/429/региональные блокировки/прокси.
- [Затор Horizon](horizon-backlog.md) — растёт очередь, supervisor'ы.
- [Сверка с биллингом провайдера](billing-reconcile.md) — `ai:cost-reconcile`, расхождение трекинга с биллингом.
- [Смена S3-провайдера](storage-provider-switch.md) — переименование дисков, материализация, фолбэк, backfill, cutover.
- [Архивный обход площадки (ЕИС)](archive-run.md) — локальная репетиция сбора по итерациям и перенос на сервер.
- [Площадка не проходит healthcheck](platform-health-broken.md) — разбор `broken`/`degraded`, витрина истории и эскалация.

- [Изолированный process-core стенд](process-test-rig.md) — identity, install, fixtures и deterministic checks.
- [Переход с Desktop v1 на BrowseHub](browsehub-legacy-observation.md) — проверка непрерывности наблюдения.
- [Модульный переход и проверка документов](../audits/2026-12-12/implementation.md) — выполненные проверки и открытые условия приёмки.
- [Хранение оригиналов документов](document-retention.md) — защита смет, выбор срока и повторная загрузка.
- [Корпус документов](document-corpus.md) — исходники, разметка, проверка и добавление примеров.
- [Поиск сложных документов](corpus-discovery.md) — восстановление метаданных, отбор и проверка кандидатов.
- [Ручные исправления сметы](estimate-review.md) — сверка, JSON Patch и очереди извлечения по подтипам.
- [Разбор сбоев и ожидание прокси](process-quarantine.md) — карантин, ручной повтор и общий пул прокси.
- [Приёмка документного контура](document-acceptance.md) — инварианты, тесты и команды проверки.
- [Обновление окружения](environment-upgrade.md) — PHP 8.6, PostgreSQL 19 (дамп и восстановление, новая раскладка volume), переход с MinIO на Silo.

Формат: симптомы → диагностика → действия → откат → эскалация.
