# Agelto — Инструкция для агентов

Перед работой обязательно прочитай [.agents/guidelines.md](.agents/guidelines.md) — там зафиксированы обязательные правила по архитектуре, тестам, управлению профилями браузера (`agelto-desktop-worker`) и тихому мониторингу парсинга.

## Быстрые правила

- **Язык:** русский, ответы краткие, без лишней воды.
- **Браузерные профили:** не запускай `profile-open` в процессе агента — используй `agelto-desktop-worker profile-start|--all`, `profile-stop`, `profiles`, `sessions`, `doctor` или `php artisan desktop:workstation start-profiles`.
- **ЕИС и RU VDS прокси:** за деталями по периметру ЕИС, per-platform транспорту (`desktop_browser` + Session-Broker) и поднятию VDS-прокси обращайся к `docs/dev/eis/_index.md` и `docs/dev/eis/vds-providers-guide.md`; в общем коде используй нейтральное `antibot`/`challenge` (без упоминания `anubis`).
- **Парсинг ЕИС:** следуй `docs/dev/runbooks/archive-run.md`, держи платный ИИ на паузе, мониторинг веди тихо и редко (через таймер, без спама в контекст).
- **Анализ документов и AgentHub:** для `agy`/`grok`/`codex`/`claude` используй `tools/doc-kit` (`agelto-doc-kit`) и `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`; для подписок учитывай только вызовы и токены (`— (подписка)`), зависшие `unknown`-резервы чисти через `php artisan llm:reservations:reconcile`.
- **Безопасность:** не сбрасывай dev БД без подтверждения, не коммить `resources/proxies/list.json` и `.pem`/`.crx`.
