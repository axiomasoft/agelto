# Промпт для Opus 5.5 — Ревью и улучшение плана `browsehub` (Rust + MV3 + PHP + `proxyma-core v1.1.0`)

> **Как использовать:** скопируй содержимое ниже в сессию Opus 5.5 (рабочая директория: `/home/vostrikov/projects/agelto/agelto`). Запускай в Волне 2 (макс. 2 агента параллельно).

---

```markdown
Ты — Principal Systems (Rust + Browser/Chromium) & Laravel Architect, проводишь финальное ревью и доработку механического плана выделения `browsehub` (`/home/vostrikov/projects/packages/browsehub`: Rust `browsehub-core`/`browsehub-worker` + нейтральное MV3-расширение + packaging + `axiomasoft/browsehub-{core,filament,proxyma-bridge}`) и мини-релиза `proxyma-core v1.1.0`.

## Строгие правила экономии ресурсов и области работы
1. **НЕ сканируй репозиторий** (запрещены `find`, широкий `grep`, обход `tools/desktop-worker/` целиком). Полная инвентаризация (50 файлов Rust/MV3/packaging, 6 миграций, 5 таблиц `prc_desktop_*`, 18 внешних потребителей, 37 контрактов `proxyma-core`) уже проведена на Neon и зафиксирована в плане.
2. Прочитай **ровно 2 файла**:
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/03-browsehub-package.md`
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/05-cross-package-contracts.md` (только Разделы 1, 4, 5 и 6)
3. Точечный `read_file` исходников делай **только** при конкретном подозрении на дефект/пропуск (лимит: не более 4 точечных чтений).
4. **НЕ меняй** продакшен-код, Rust, JS, Nginx и миграции. Все улучшения и исправления вноси **прямо в `03-browsehub-package.md`**. Предложения по изменению `05-cross-package-contracts.md` — **не редактируй `05` здесь**, выведи точным diff-блоком в итоговом отчёте (его сведёт Агент 4).

## Сжатая карта контекста (уже проверено по коду)
- `prc_desktop_captures`, `src/browser.rs`, `src/html_card.rs`, `extension/card.mjs`, `extension/popup.*`, CLI `queue-card`/`import-card` подтверждены как 100% write-only мёртвый код (0 читателей в `agelto`) -> не переносятся в `browsehub`.
- `proxyma-core v1.1.0` добавляет 7 методов в `CatalogQueries` (включая batch `routesForEndpoints` от N+1), `DiagnosticsQueries::inspectRoutesHealth` (БЕЗ `assertOutsideTransaction()`, ability `'catalog.route.read'`, + `LazyDiagnosticsQueries`), и 3 метода в `AttemptProofQueries` (для `controllm-proxyma-bridge`).
- `browsehub-proxyma-bridge` работает с 0 импортов `#[Internal] PackageSchema` через реентрантный `CatalogAuthRunner` (`catalog.{route,profile}.{read,list,select}`, `catalog.endpoint.read`, `catalog.credential.resolve`).
- `desired_generation` сохраняет канонический монотонный кортеж `b{bindingRev}:r{routeRev}:e{endpointRev}:c{credVer}[:reason]` (для `compareGenerations()` и защиты от stale ACK!).
- От дедлока и FIFO starvation: `TaskLeaseGate::applyClaimFilter(Builder, alias)` работает внутри SQL CTE ДО `LIMIT 1 FOR UPDATE SKIP LOCKED`; `TaskLifecycleObserver::lockBeforeTask()` вызывается ДО `bh_tasks FOR UPDATE`; 2-фазные `ArtifactStorage` + `MultipartArtifactStorage` сохраняют серверный S3 `CopyObject` (`CopySourceIfMatch => $etag`) и проверку 8 KiB префикса ДО резервации квоты.
- БД `browsehub-core`: 4 таблицы `bh_{workstations,profile_bindings,tasks,control_outbox}` (0 FK наружу); в `agelto` внешняя связка `prc_browsehub_task_links` (`is_active = false` в `onConsumed` И `onFailed`!).
- Rollout: `LegacyDesktopV1CompatibilityController` в `agelto` на 1 релиз + зеркальные блоки Nginx (`/api/browsehub/v1/centrifugo/ -> 404`, `/api/browsehub/v1/tasks/*/upload -> 260m; buffering off`) + перенос `centrifugo.json` в `agelto/docker/browsehub/centrifugo.json` + сборка `.crx` (`version: 1.3.0`) и двойной рестарт профилей.

## Что именно тебе нужно проверить и улучшить в `03-browsehub-package.md`
1. **Универсальность и расширяемость `browsehub` (Rust + MV3 + PHP):**
   - Проверь, достаточно ли чиста граница между `browsehub-core` (Rust lib) и `browsehub-worker` (CLI/daemon), чтобы `browsehub-core` можно было встраивать в другие проекты, а `browsehub-core` (PHP) — полноценно использовать без `proxyma-core` (Direct / Static Proxy / Flysystem).
   - Проверь модель `ChallengeProfile` + `ChallengeDetector` (в Rust `ingest.rs`/`session_broker.rs`/`daemon.rs` и JS `background.js`/`offscreen.js`/`download-utils.mjs`): достаточна ли выразительность маркеров (`substring_ci`, `title_regex`, `cookie_required`, `session_cookie_prefixes`, `allow_html_marker`, `accept_language`, `max_empty_body_retries`, `cookie_sync_domains`), нет ли уязвимости ReDoS при компиляции `title_regex` в Rust/JS?
2. **Конкурентность, транзакции и хранилище:**
   - Проверь 2-фазную схему `ArtifactStorage` + `MultipartArtifactStorage` + `TaskLifecycleObserver::lockBeforeTask()` на любые гонки между `upload`, `multipart/complete`, `heartbeat`, `fail`, `reconcileOrphanedTasks` и `ArtifactGcRepository`.
   - Проверь `TaskLeaseGate::applyClaimFilter()` + `ProxyProvider::describeRoutes()` (несекретный!) + `inspectRoutesHealth` внутри транзакции `claimNext()` — нет ли риска долгих транзакций или дедлоков?
3. **Безопасность миграции `migrate_prc_desktop_to_browsehub.php` и rolling-upgrade:**
   - Проверь перенос `prc_desktop_* -> bh_*` + `prc_browsehub_task_links` (дроп остаточных FK на `uploaded_blob_id`, `metadata NOT NULL`, rename PK/UNIQUE/FK/INDEX/SEQUENCE, `idempotency_key`, `artifact_size_bytes >= 0`).
   - Проверь совместимость `Centrifugo` (`outbox_table_name`, `partition_notification_channel`, каналы `desktop:#<id>` vs `browsehub:#<id>` во время rolling-upgrade — не потеряют ли старые воркеры push-события при смене таблицы/канала?!).
   - Проверь rollout `.crx` + `native_host_name` (`ru.agelto.desktop` -> `org.axiomasoft.browsehub`) и Windows DPAPI (`AGELTO_DPAPI_V1` -> `BROWSEHUB_DPAPI_V1`) — как мигрировать существующие Windows-станции без ручного `store-token`, сохранив 0 совпадений `agelto` в Domain Leak Ban Gate?
4. **Соответствие 16 гейтам `packman gate`:**
   - Проверь `ConfigCompositionGate`, `OwnershipGate`, `PackageDocsGate`, `AttributesArchitectureGate`, `ProviderSizeGate <= 80`, `PluginManifest` и `proxyma-filament` в `require-dev`.

## Формат вывода
1. Внеси все конкретные исправления и улучшения напрямую в `ToDo/11.modular-packages-refactoring/03-browsehub-package.md`.
2. В финальном ответе (на русском, кратко, до 40 строк) выдай:
   - Список внесённых правок с тегами `[CRITICAL]`, `[SECURITY]`, `[CONCURRENCY]`, `[ROLLOUT]`, `[PACKMAN]`, `[MECHANICAL]`;
   - Точный блок предложений для `05-cross-package-contracts.md` (если нужен, иначе «не требуется»);
   - Вердикт готовности к механическому исполнению: `READY` или `NEEDS_FOLLOWUP`.
```
