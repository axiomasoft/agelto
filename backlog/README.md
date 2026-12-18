# Бэклог и дорожная карта Agelto

Индекс всех запланированных задач. Подробные брифы (бизнес-цель, контекст, требования, распределение между Astra / Opus, критерии приёмки) лежат в отдельных файлах этой папки.

## В работе прямо сейчас
- [x] **Довести новый CI до 100% зелёного** — в прогоне `50285178233` (`2139b12b`) **100% `success`** по всем джобам (`tests 1..4`, `faults 1..2`, `unit`, `kit-contract`, `quality`, `build-security`, `lint`, `phpstan`, `dependencies`, `docs`, `Workflow contracts`) за **~15 минут**.

## P0 — Критическая надёжность конвейера
- [x] [Liveness & Anti-Starvation тесты в CI и стабильность `process-feeder`](p0-liveness-and-anti-starvation.md) — выпилен `auto_download_enabled`, починен `Seq Scan` в `pendingManualDownloadDocumentIds()` (`39.1s → 77ms`), добавлены 15+ Liveness/Anti-Starvation тестов.

## P1 — Продакшен-готовность, документация и контрактное покрытие
- [x] [Бесшовный Production CD (CI + SSH) и 3-уровневая документация](p1-production-cd-and-3-tier-docs.md) — реализован CD по SHA, `deploy-prod.sh` (detached `setsid`, drain `0/143`, `timeout 900` + `PGOPTIONS`, явный `ROLLBACK FAILED`, проверка `agelto-supervisor`), 7 тестов `test_deploy_prod.py`, 3-уровневая документация (`AGENTS.md` / `.agents/guidelines.md` / `docs/dev/`), пройдено ревью **Opus 5.5 High**.
- [x] [Углубление Replay / Contract-фикстур ЕИС и AgentHub](p1-eis-agenthub-replay-fixtures.md) — расширено с 15 до 58 replay-сценариев (ЕИС/AgentHub ошибки, таймауты, 429/503, битые ответы, antibot/challenge, webhook/polling, ADR 0011), обновлена `docs/dev/ci.md`.

## P2 — Архитектурная чистота, смежные пакеты и R&D-продукт
- [ ] [Декомпозиция оставшихся god-классов (`app/`, Пакеты B2–B4)](p2-god-classes-decomposition.md)
- [ ] [Надёжный CI для смежных пакетов (`browsehub`, `agenthub`, `proxyma`) + окружение агентов (`codegraph`, убрать `swissknifeman`)](p2-packages-ci-and-agent-env.md)
- [ ] [Исследовательский агент-классификатор и экстрактор знаний из всех документов закупок](p2-document-discovery-classifier-agent.md)
- [ ] [Ревизия, перенос из корня и структурирование эталонного корпуса смет (`estimates/`)](p2-estimates-gold-corpus-and-cleanup.md)
- [ ] [Автономный Production Ops-Супервизор, агенты-аналитики и система уведомлений](p2-production-ops-supervisor-and-notifications.md) *(требует проработки и утверждения)*
