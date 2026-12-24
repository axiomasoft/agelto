# Бэклог и дорожная карта Agelto

## В работе прямо сейчас

**Приоритет до запуска ЕИС — [документы и хранение](p0-document-session.md).** [Передача стенда](p0-eis-handoff.md) · [Отчёт о проверках](../docs/dev/universal-documents.md) · [Новые замеры восстановления](../docs/dev/document-replay.md) · [Итоги второй волны](../docs/dev/universal-round2.md). Открытые пункты ниже можно проверять на изолированных копиях. Работающий стенд остаётся на паузе.

| Направление | Что ещё проверить и довести |
|---|---|
| [P0-A. Подготовка, области и публикация](p0-universal-document-pipeline.md) | Полнота больших и смешанных документов, одинаковые адреса и факты при ручной загрузке, из ЕИС и при повторе. Надёжность смены версий, повтор отдельных отказов и потребители каждой ветки. |
| [P0-B. Корпус и качество](p0-universal-document-corpus.md) | Расширить [149 точечных проверок](../docs/dev/legacy-landmarks.md) на 42 прежних файлах до полной разметки частей и связей. Разметить остальные типы, проверить сложные сметы и ресурсы. [Матрица пробелов](../docs/dev/universal-matrix.md). Вторая волна остановлена после четырёх отправок из 48. Любое продолжение требует отдельного разрешения владельца. |
| [P0. Диск, хранение и очистка](p0-document-synthesis.md) | Нагрузка смешанных пакетов, восстановление разновременных копий БД и объектов, защита последней копии при гонках версий. |
| [P0. Пилот ЕИС](p0-eis-prelaunch.md) | Снять блокеры локальной приёмки, отдельно обосновать готовность listing, detail, documents и удаления. Запускать год без отдельного разрешения нельзя. |
| [ИИ и аналитика закупки](plans/procurement-intelligence/README.md) | Адресный доразбор и сверка по пакету, поиск, права и актуальность фактов. В [состоянии плана](plans/procurement-intelligence/PLAN_STATE.json) девять PLAN_GAP, общее исполнение выключено. Проверить актуальность карточек по реализации перед возобновлением. |

## Качество и выпуск

- [ ] После доработки хранения и синтеза провести отдельное финальное ревью всей ветки, включая изменения предыдущих сессий. [Что передать на ревью](p0-document-session.md#качество-кода-и-передача-на-финальное-ревью).
- [Качество кода и интеграций](quality/README.md) — [защита main](quality/07a-main-protection.md), [подпись подключения AgentHub](quality/27-webhook-connection.md), [завершение PDF-инструментов](quality/15-doc-kit-timeouts.md) и остальные открытые проверки.
- [Измерение скорости CI](CI/README.md) — подтвердить результат на сопоставимых прогонах. [Аналитика закупок](plans/procurement-intelligence/specs/README.md) — [карта исследований](plans/procurement-intelligence/specs/09-research-map.md) и [история исполнения](plans/procurement-intelligence/06-delivery.md).

<details>
<summary>Архив завершённых работ и прежних ревизий</summary>

- [Предстартовый отчёт](../docs/dev/preflight-report.md) и [исходный план чтения пакета закупки](plans/procurement-intelligence/phases/01-package.md) сохранены для сравнения.
- [Первая волна отбора](p0-corpus-discovery.md) завершена в `4ac216111`. [Результаты](../docs/dev/corpus-discovery.md) сохранены. Сетевой лимит исчерпан.
- [Wave 2](wave2/README.md) — карта конвейера и шесть спецификаций. [Разбор CI](wave2/01-ci.md) исправляет прежнюю отметку о полном успехе прогона `50285178233`. Итоговый CI gate завершился ошибкой из-за пропуска e2e и timings.
- [Wave 3](wave3/README.md) · [Wave 4](wave4/README.md) · [Wave 5](wave5-global-deduplication.md) · [Wave 6](wave6-ci-speed-and-scenarios.md). Статусы и измерения ниже относятся к соответствующим ревизиям.

## P0 — Критическая надёжность конвейера
- [x] [Liveness & Anti-Starvation тесты в CI и стабильность `process-feeder`](p0-liveness-and-anti-starvation.md) — выпилен `auto_download_enabled`, починен `Seq Scan` в `pendingManualDownloadDocumentIds()` (`39.1s → 77ms`), добавлены 15+ Liveness/Anti-Starvation тестов.

## P1 — Продакшен-готовность, документация и контрактное покрытие
- [x] [Бесшовный Production CD (CI + SSH) и 3-уровневая документация](p1-production-cd-and-3-tier-docs.md) — реализован CD по SHA, `deploy-prod.sh` (detached `setsid`, drain `0/143`, `timeout 900` + `PGOPTIONS`, явный `ROLLBACK FAILED`, проверка `agelto-supervisor`), 7 тестов `test_deploy_prod.py`, 3-уровневая документация (`AGENTS.md` / `.agents/guidelines.md` / `docs/dev/`), пройдено ревью **Opus 5.5 High**.
- [x] [Углубление Replay / Contract-фикстур ЕИС и AgentHub](p1-eis-agenthub-replay-fixtures.md) — расширено с 15 до 58 replay-сценариев (ЕИС/AgentHub ошибки, таймауты, 429/503, битые ответы, antibot/challenge, webhook/polling, ADR 0011), обновлена `docs/dev/ci.md`.
- [x] [Минимальный стек MCP для экономии токенов (Read-Only PostgreSQL + Context7)](p1-mcp-stack-postgres-context7.md) — установлены `@bytebase/dbhub@2.2.0` (строго RO роль `agelto_mcp_ro` на `127.0.0.1:55435/agelto`) и `@upstash/context7-mcp@4.9.14`, подключены в Codex и Antigravity (+4 инструмента).
- [x] [126 ошибок `ToolCleanupUnconfirmed` в Cleanup](p1-tool-cleanup-unconfirmed-root-cause.md) — исправлены состав образа и проверка запуска супервизора. Изолированно проверено 21 вложение из 12 ZIP. Для возобновления сверки на стенде нужна выкладка нового образа.

## P2 — Архитектурная чистота, смежные пакеты и R&D-продукт
- [x] [Декомпозиция оставшихся god-классов (`app/`, Пакеты B2–B4)](p2-god-classes-decomposition.md)
- [x] [Замена «магических строк» (`documents.blobs` и др.) на строгие `BackedEnum` и Value Objects](p2-typed-enums-replace-magic-strings.md) — добавлены 12 `BackedEnum` (`CleanupHandlerKey`, `StorageDomainKey`, `SourceTransport`, `DownloadTransportMode`, `BuiltinProvider`, `TransportKind`, `ExecutionVia`, `ProcessQueue`, `ProcessConnection`, `ProcessSupervisor`, `HorizonRole`, `EstimatePromptPack`), `StorageDomainRef`, `QueueName` по 107 файлам (686 Pest, PHPStan max = 0, Pint PASS).
- [x] [Надёжный CI для смежных пакетов (`browsehub`, `agenthub`, `proxyma`) + окружение агентов (`codegraph`, убрать `swissknifeman`)](p2-packages-ci-and-agent-env.md) — усилен CI и тесты в `agenthub` (`5a858bf`), `browsehub` (`c92aeb1`), `proxyma` (`36eb0cf`); выпилен `swissknifeman` из `~/.codex/config.toml`, установлен `codegraph 1.6.7` (MCP в Codex + Antigravity, проиндексировано 3 246 файлов / 53 603 узла / 146 135 рёбер).
- [x] [Исследовательский агент-классификатор и экстрактор знаний из всех документов закупок](p2-document-discovery-classifier-agent.md) — реализован MVP (Этапы 1–2): отдельная схема `discovery.*` (11 таблиц), Novelty Sampling по `published_at`, маскирование ПДн, `probable_alias`, `config/discovery.php`, AgentHub-транспорт, Filament UI (анализы, уникальные типы, ручная отправка, решения оператора).
- [x] [Ревизия, перенос из корня и структурирование эталонного корпуса смет (`estimates/`)](p2-estimates-gold-corpus-and-cleanup.md) — перенесено в `resources/corpus/estimates/`, корневая `estimates/` удалена, 204 → 42 уникальных документа со сжатием и SHA-256, обновлены CLI/тесты/CI/`document-corpus.md`.
- [x] [Автономный Production Ops-Супервизор, агенты-аналитики и система уведомлений](p2-production-ops-supervisor-and-notifications.md) — реализован v1 (Этапы 1, 3, 4–5): таблицы `prc_ops_*`, единый outbox, 14 чекеров, `ops:supervise` + `ops:deliver` (прямой critical Telegram + Email fallback + dead-man switch), Scheduler, Filament `/admin/ops-incidents`, 1 базовый read-only аналитик (`.agents/ops/pipeline-incident-analyst.md`, `ops.report.v1`).

## P3 — Финальная приёмка баланса и аналитики
- [x] [Гармоничный баланс конвейера, анти-перекос и аналитика эффективности](p3-pipeline-balance-and-analytics-audit.md) — пофикшены backpressure и анти-голодание `screening` при очереди `extraction`, добавлен `scripts/ops/pipeline-analytics.sh` + `docs/dev/runbooks/pipeline-analytics.md` + pause-aware SLO в Ops Supervisor (160 PHP + 2 Python тестов, PHPStan 0).

## Wave 3 — Упрощение и сокращение кодовой базы
- [x] [«Диета кода»: глубокий аудит, удаление легаси и упрощение архитектуры (Astra `xhigh` → Opus 5.5 High)](wave3-code-diet-and-legacy-removal.md) — пять этапов от `3d7c658c8` до `75c01587b`.

</details>
