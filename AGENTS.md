# Agelto — Инструкция для агентов

Перед работой прочитай [.agents/guidelines.md](.agents/guidelines.md) — правила по архитектуре, тестам, `browsehub-worker`, AgentHub и мониторингу парсинга.

## Быстрые правила

- **Язык и стиль:** русский, кратко, только проверенные факты. В общем коде и общей документации используй нейтральные термины `antibot`/`challenge`.
- **Браузер и BrowseHub v1:** никогда не запускай `profile-open` в процессе агента — используй `browsehub-worker profile-start|--all`, `profile-stop`, `profiles`, `sessions`, `doctor` и `php artisan browsehub:workstation`. Локальный демон: `browsehub-worker daemon --driver yandex_mv3` (`BROWSEHUB_TRUSTED_CA_PEM`, `namespace=eis`, `--dev-unpacked` при установке локального `.crx`).
- **ЕИС и RU VDS прокси:** архитектура ЕИС (`bh_tasks`, `bh_profile_bindings`, Session-Broker) и поднятие VDS — в [docs/dev/eis/_index.md](docs/dev/eis/_index.md) и [docs/dev/eis/vds-providers-guide.md](docs/dev/eis/vds-providers-guide.md).
- **Парсинг ЕИС:** следуй [docs/dev/runbooks/archive-run.md](docs/dev/runbooks/archive-run.md), держи платный ИИ на паузе, мониторинг веди тихо по таймеру.
- **Анализ документов и AgentHub:** нативный хостовый режим (`execution_mode = "host"`, `config/agenthub.host.toml`, `AGENTHUB_BASE_URL=http://172.20.0.1:8095`); для CLI-агентов (`agy`, `grok`, `codex`, `claude`) используй `tools/estimates-kit` (`agelto-estimates-kit`) и `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`; для подписок выводи только вызовы и токены (`— (подписка)` без USD); зависшие `unknown`-резервы чисти через `php artisan llm:reservations:reconcile`.
- **Извлечение смет.** Следуй [ADR 0011](docs/dev/adr/0011-position-manifest-and-unified-windowing.md). Только `exact` в `PositionManifest` задаёт обязательные позиции из источника. Никогда не подставляй `candidate_rows` в `rows_expected`. Для `estimate-positions/3` передавай только окно (до 40 позиций), без полной книги и полного reference. Добирай только пропуски. Блокировки сверяй по [инструкции](docs/dev/runbooks/estimate-review.md). В каждом каталоге `app/` держи не более 25 прямых PHP-файлов.
- **Проверки и безопасность:** изолированные тесты через `make core-quality` / `make core-test-file TEST_FILE=...`; не сбрасывай dev БД без подтверждения, не делай прямые SQL `UPDATE`/`DELETE` операционных таблиц (`pxm_budgets`, `llm_providers`, `llm_execution_targets`, `prc_process_handler_holds`, `prc_control_scopes` — только через `ops:budget`, `llm:agenthub:sync-url`, `process:control`), не коммить `resources/proxies/list.json` и `.pem`/`.crx`.
