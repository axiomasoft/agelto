# Agelto — Инструкция для агентов

Перед работой обязательно прочитай [.agents/guidelines.md](.agents/guidelines.md) — там зафиксированы обязательные правила по архитектуре, тестам, управлению профилями браузера (`agelto-desktop-worker`) и тихому мониторингу парсинга.

## Быстрые правила

- **Язык:** русский, ответы краткие, без лишней воды.
- **Браузерные профили:** не запускай `profile-open` в процессе агента — используй `agelto-desktop-worker profile-start|--all`, `profile-stop`, `profiles`, `doctor` или `php artisan desktop:workstation start-profiles`.
- **Парсинг ЕИС:** следуй `docs/dev/runbooks/archive-run.md`, держи платный ИИ на паузе, мониторинг веди тихо и редко (через таймер, без спама в контекст).
- **Безопасность:** не сбрасывай dev БД без подтверждения, не коммить `resources/proxies/list.json` и `.pem`/`.crx`.
