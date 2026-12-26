# Agelto

Сначала прочитай [.agents/guidelines.md](.agents/guidelines.md) и [протокол живого стенда](docs/dev/runbooks/live-development.md). Отвечай кратко по-русски, только по проверенным фактам. В общем коде и документации используй `antibot`/`challenge`.

**Живые процессы.** До и после работы всегда проверяй `docker ps` и `php artisan process:daemon <роль> --health` для `relay`, `reconcile`, `feed`, `project`. Никогда не перезаписывай `vendor/` под работающими процессами. Используй отдельное дерево либо штатно останови всех потребителей и обязательно перезапусти их после обновления. В production только [CD по SHA](docs/dev/runbooks/production-deploy.md).

**Локальная ЕИС за 2025 год.** Для команды «начинаем» сначала прочитай [передачу](backlog/p0-eis-handoff.md) и [инструкцию локального запуска](docs/dev/runbooks/eis-local.md). Используй `scripts/ops/eis-local` (обёртка над `scripts/ops/local-stack`) для проекта `agelto_dev`. Без команды владельца сохраняй паузы и работающие службы.

## Карта

- `app/` — домены и Process Core, `app/Filament` и `app/Guards` — панель и AzGuard. В каталоге `app/**` до 25 прямых PHP-файлов.
- [Корпус документов](docs/dev/runbooks/document-corpus.md) — `resources/corpus/<тип>/`. В `resources/corpus/estimates/` лежат манифест, выборки, разметка, сжатые исходники и образцы тестов. Перед добавлением проверь уникальность случая и SHA-256.
- `config/`, `routes/`, `database/`, `resources/` — настройки, API, схема, интерфейс и промпты. `tools/` — Rust, `scripts/` — утилиты.
- `docker/`, `.github/`, `tests/` — окружение, [CI](docs/dev/ci.md) и [изолированные тесты](docs/dev/runbooks/process-test-rig.md). `docs/dev/` — [ранбуки](docs/dev/runbooks/_index.md), `backlog/` — задачи.

## Три бизнес-процесса

1. **listing** — [обход ЕИС](docs/dev/runbooks/archive-run.md) и обнаружение закупок. Профилями управляет `browsehub-worker daemon`, никогда не запускай `profile-open`. Мониторинг тихий, платный ИИ на паузе.
2. **detail** — [карточки, статусы и ссылки на документы](docs/dev/crawling-pipeline.md). Паузы и восстановление через [process:control](docs/dev/runbooks/process-controls.md).
3. **documents** — [загрузка и подготовка](docs/dev/runbooks/document-retention.md), screening, extraction, publication. AgentHub работает на хосте. По [ADR 0011](docs/dev/adr/0011-position-manifest-and-unified-windowing.md) обязательны только `exact`, окна до 40 позиций, добор только пропусков. [Проверка смет](docs/dev/runbooks/estimate-review.md).

Не сбрасывай dev БД без подтверждения, не меняй операционные таблицы прямым SQL, не коммить секреты. Проверяй через `make core-quality` или `make core-test-file TEST_FILE=...`.
