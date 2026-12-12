# 03. `browsehub` — Механический план выделения Rust-воркера, MV3-расширения и PHP Control-Plane

Целевой репозиторий: **`/home/vostrikov/projects/packages/browsehub`** (полиглотный монорепозиторий: Rust workspace + MV3-расширение + Packaging + 3 Packman PHP-пакета).
Предусловие для моста к `proxyma`: минорный релиз **`axiomasoft/proxyma-core v1.1.0`** (`CatalogQueries` +7 методов, `DiagnosticsQueries::inspectRoutesHealth` без `assertOutsideTransaction()` + `LazyDiagnosticsQueries`).
Сквозные контракты API и `proxyma-core v1.1.0`: [05-cross-package-contracts.md](./05-cross-package-contracts.md#4-контракт-c-proxyma-core-v110---browsehub-proxyma-bridge-и-controllm-proxyma-bridge).

---

## 1. Ключевые решения, подтверждённые аудитом и верификацией

1. **Ручной захват карточек (`prc_desktop_captures`, `src/browser.rs`, `src/html_card.rs`, `extension/card.mjs`, `extension/popup.*`, CLI `queue-card`/`import-card`) — 100% МЁРТВЫЙ WRITE-ONLY КОД (0 читателей в `agelto`).** Полностью исключается из `browsehub`.
2. **Обязательное предусловие `proxyma-core v1.1.0` + реентрантный `CatalogAuthRunner`:**
   - В `proxyma-core v1.1.0` добавляются **7 методов `CatalogQueries`** (включая batch `routesForEndpoints` от N+1) + **`DiagnosticsQueries::inspectRoutesHealth`** (без `assertOutsideTransaction()`, т.к. вызывается внутри 5 активных транзакций `bindProfile`/`reconcileBindings`/`claimNext`, авторизуется по `'catalog.route.read'`, реализуется и в `LazyDiagnosticsQueries`!).
   - `CatalogAuthRunner` обязан быть **реентрантным** (`ProxymaMaintenanceContext::begin()` сейчас не реентрантен!) и выдавать реальный набор abilities: `catalog.{route,profile}.{read,list,select}`, `catalog.endpoint.read`, `catalog.credential.resolve`.
3. **Канонический формат `desired_generation` сохраняется (НЕ SHA-256!):**
   - `b{bindingRev}:r{routeRev}:e{endpointRev}:c{credVer}[:reason]` (`/^b\d+(?::[a-z0-9_-]+)*$/`) — гарантирует числовое сравнение `compareGenerations()` против out-of-order stale ACK и совместимость со всеми существующими строками БД `agelto`.
4. **Защита от дедлока и FIFO starvation:**
   - `TaskLeaseGate::applyClaimFilter(Builder $query, string $tasksAlias)` выполняется **внутри SQL CTE до `LIMIT 1 FOR UPDATE SKIP LOCKED`** (убирает head-of-line starvation при паузе отдельных стадий!).
   - `TaskLifecycleObserver::lockBeforeTask()` вызывается **до** `bh_tasks FOR UPDATE` (сохраняет строгий порядок блокировок `prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs`!).
   - **[CONCURRENCY] (ревью Opus):** pre-lock обязателен **на КАЖДОМ пути, который под `bh_tasks FOR UPDATE` вызывает observer** — не только `markUploaded()`, но и `markFailed()`, `expireExhaustedLeasesLocked()`, `reconcileOrphanedTasks()`, `retireMismatchedActiveTask()`. Иначе путь `reconcile` (`bh_tasks` -> `onFailed` -> `prc_process_work`) инвертирует порядок относительно `markUploaded` (`prc_process_work` -> `bh_tasks`) = гарантированный дедлок. Сигнатура: `lockBeforeTask(Task $task, ?StagedArtifact $staged): void` (`null` для fail/expire/reconcile). Полная спецификация — §7.
   - **[CONCURRENCY]** CTE claim блокирует **только** строку задачи: `FOR UPDATE OF t SKIP LOCKED`; `applyClaimFilter()` обязан добавлять предикаты только через `EXISTS`/`NOT EXISTS` (никаких `JOIN` к `prc_process_work`/`prc_control_scopes` — иначе `FOR UPDATE` без `OF t` залочит чужие строки вне канонического порядка).
   - 2-фазные `ArtifactStorage` и `MultipartArtifactStorage` сохраняют серверный S3 `CopyObject` (`CopySourceIfMatch => $etag`) и проверку 8 KiB префикса `PayloadValidator` **до** резервации квоты.
5. **Чистота `browsehub` (0 утечек `AGELTO_*` / `Agelto-`):**
   - Никаких захардкоженных `AGELTO_*` или `\\.\pipe\Agelto-` внутри `browsehub/worker/` (иначе упадёт Domain Leak Ban Gate!). Поддержка переходного периода реализуется параметризуемыми `BROWSEHUB_COMPAT_ENV_PREFIX` / `BROWSEHUB_PIPE_PREFIX` и/или маппингом env в systemd-юните `agelto`.
   - **[ROLLOUT][SECURITY] (ревью Opus, проверено по `desktop_os/windows.rs:176,181-182,415,431`):** legacy-значения, без которых существующие станции не переживут апгрейд, существуют **только как данные окружения**, которые задаёт инсталлятор `agelto` (0 литералов в `browsehub`): DPAPI-заголовок `AGELTO_DPAPI_V1\0` **и DPAPI optional entropy `"Agelto desktop-worker v1"`** (смена entropy = `CryptUnprotectData` падает = потеря токена!), state dir `%LOCALAPPDATA%\agelto\desktop`, имя native host `ru.agelto.desktop` в 2 ключах реестра (Yandex + Chromium). Механизм — §9.2 (env `BROWSEHUB_DPAPI_LEGACY_HEADER`, `BROWSEHUB_DPAPI_LEGACY_ENTROPY`, `BROWSEHUB_STATE_DIR`, `BROWSEHUB_NATIVE_HOST_ALIASES`, `BROWSEHUB_LEGACY_JOBS_SUBDIRS`) + авто-перешифрование токена без ручного `store-token`.

---

## 2. Целевая полная структура файлов и папок `/home/vostrikov/projects/packages/browsehub`

```text
/home/vostrikov/projects/packages/browsehub/
├── composer.json                                 # axiomasoft/browsehub-monorepo (require-dev включает axiomasoft/proxyma-filament для phpstan max!)
├── packman.json                                  # profile: laravel-package, packages[].type: domain|integration, internal_ownership_groups, provider_max_lines: 80
├── Makefile                                      # php (lint/analyse/gate/test) + rust (cargo fmt/clippy/test/build) + ext (node --test / pack)
├── phpstan.neon
├── phpunit.xml
├── pint.json
├── rector.php
├── .github/workflows/quality.yml                 # Job 1: Rust (Linux+Windows check) + Node ext; Job 2: PHP static + packman gate + Zero-Peer (без proxyma-core!); Job 3: PG17 rig
├── AGENTS.md
├── README.md
│
├── worker/                                       # === RUST WORKSPACE + MV3 EXTENSION + PACKAGING ===
│   ├── Cargo.toml                                # workspace: crates/browsehub-core + crates/browsehub-worker
│   ├── Cargo.lock
│   ├── crates/
│   │   ├── browsehub-core/                       # БИБЛИОТЕКА (ядро воркера)
│   │   │   ├── Cargo.toml
│   │   │   └── src/
│   │   │       ├── lib.rs                        # pub API ядра; 0 clap, 0 std::process::exit, 0 прямых std::env::var (только через env.rs)
│   │   │       ├── env.rs                        # [MECHANICAL] ЕДИНСТВЕННАЯ точка чтения env: var(suffix) -> BROWSEHUB_{suffix} | {COMPAT_PREFIX}_{suffix}; trait EnvSource для встраивания/тестов (§9.1)
│   │   │       ├── protocol.rs                   # DTO API v1 (WorkstationConfig, ProfileSpec, TaskPayload, ChallengeProfile, AckPayload)
│   │   │       ├── challenge.rs                  # НОВЫЙ: нейтральный ChallengeDetector (ChallengeProfile -> Verdict::{Ok, ChallengeRequired, UnexpectedHtml, UpstreamErrorPage, EmptyBody}); regex crate (linear-time) + size_limit (§8.1)
│   │   │       ├── proxy.rs                      # X-BrowseHub-Proxy-Error, BROWSEHUB_UPSTREAM_PROXY_CA_PEM, Zeroizing
│   │   │       ├── session_broker.rs             # RAM-only CHIPS, ChallengeDetector, BROWSEHUB_TRUSTED_CA_PEM, configurable Accept-Language
│   │   │       ├── ingest.rs                     # configurable extension_origin, ChallengeDetector, 4MiB PUT chunks, SHA-256
│   │   │       ├── multipart_upload.rs           # /api/browsehub/v1/tasks/{id}/multipart/*
│   │   │       ├── control_rpc.rs                # Centrifugo v6 WS RPC (browsehub:config, browsehub:next)
│   │   │       ├── local_control.rs              # BROWSEHUB_DAEMON_SOCK, \\.\pipe\{BROWSEHUB_PIPE_PREFIX|BrowseHub}-<hash>
│   │   │       ├── profiles.rs                   # parametrized extension_id/native_host/managed_policy_path, 0 ЕИС/кириллицы!
│   │   │       ├── state_db.rs                   # чистая SQLite схема (3 таблицы: bh_local_profiles, bh_local_profile_proxies, bh_local_tasks)
│   │   │       ├── os/{mod,windows,windows/jobs}.rs # BROWSEHUB_DPAPI_V1, BROWSEHUB_NATIVE_*
│   │   │       └── driver/{mod,cdp_pipe,cdp_pipe/unix,cdp_pipe/windows,chips,chromium_cdp,yandex_mv3}.rs
│   │   └── browsehub-worker/                     # БИНАРНИК browsehub-worker
│   │       ├── Cargo.toml
│   │       └── src/
│   │           ├── main.rs                       # ТОЛЬКО 13 команд: profile-create, profile-open, profile-start, profile-stop, profiles, proxy-desired, proxy-desired-sync, proxy-status, sessions, doctor, native-host, store-token, daemon
│   │           └── daemon.rs                     # оркестратор БЕЗ card-capture, с ChallengeDetector и динамическими cookie_sync_domains
│   ├── extension/                                # НЕЙТРАЛЬНОЕ MV3-РАСШИРЕНИЕ (0 card.mjs, 0 popup.*)
│   │   ├── manifest.template.json                # {{APP_NAME}}, {{VERSION}}, {{PUBLIC_KEY}} подставляются при сборке
│   │   ├── background.js                         # native_host из build-config, динамический syncSessionCookies(domains), ChallengeProfile wait loop, browsehub-jobs/
│   │   ├── offscreen.html
│   │   ├── offscreen.js                          # нейтральные challenge_blocked / upstream_empty_body
│   │   └── download-utils.mjs                    # classifyDownloadPrefix(bytes, contentType, challengeProfile, allowHtml)
│   ├── packaging/                                # ПАРАМЕТРИЗОВАННЫЕ ШАБЛОНЫ ДЕПЛОЯ
│   │   ├── centrifugo.json.template              # {{OUTBOX_TABLE}}, {{OUTBOX_CHANNEL}}, {{NUM_PARTITIONS}}, {{CHANNEL_NAMESPACES_JSON}}, {{RPC_NAMESPACES_JSON}}, {{PROXY_HEADER}}=X-BrowseHub-Control-Proxy
│   │   ├── pack-extension.sh                     # --key --id --name --version --native-host --host-permissions-json --out-dir; FAIL если ID(key) != --id
│   │   ├── generate-updates-xml.sh               # --app-id --version --crx-url
│   │   ├── install-systemd-user.sh               # browsehub-worker.service + ~/.config/browsehub/worker.env
│   │   └── install-yandex-policy.sh              # --extension-id --policy-name --update-url
│   ├── browser/{check-route.mjs,native-route.mjs}# BROWSEHUB_BROWSER
│   └── tests/{daemon_and_proxy.rs,windows_control.rs,challenge_detector.rs,extension-download-utils.test.mjs,profiles.mjs,route-auth.mjs}
│       └── fixtures/challenge-vectors.json       # [MECHANICAL] ОБЩИЕ conformance-векторы для Rust + node + PHP (§8.1)
│
└── packages/                                     # === PHP / LARAVEL CONTROL-PLANE (Packman Standard) ===
    ├── core/                                     # === axiomasoft/browsehub-core (PSR-4: BrowseHub\) ===
    │   ├── composer.json                         # type: library, extra.packman.package-type: core; suggest: proxyma-core, aws/aws-sdk-php
    │   ├── README.md                             # ОБЯЗАТЕЛЕН (PackageDocsGate)
    │   ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН (PackageDocsGate)
    │   ├── config/browsehub.php                  # connection, table_prefix='bh_', routes, tasks, s3_multipart, centrifugo, proxy_mode, challenge_profiles, locks
    │   ├── database/migrations/
    │   │   ├── 2026_12_12_000001_create_browsehub_workstations_tables.php # bh_workstations, bh_profile_bindings
    │   │   ├── 2026_12_12_000002_create_browsehub_tasks_table.php         # bh_tasks (0 FK на prc_*!)
    │   │   └── 2026_12_12_000003_create_browsehub_control_outbox_table.php# bh_control_outbox
    │   ├── resources/{contracts/{error-codes.json,php-api.json},schemas/config.schema.json}
    │   ├── src/
    │   │   ├── Application/
    │   │   │   ├── Control/ControlOutbox.php     # использует ProxyProvider::listActiveRoutesForPool($poolKey) + DI CentrifugoOptions (0 config()!)
    │   │   │   ├── Diagnostics/QueueInspector.php
    │   │   │   ├── Sync/WorkstationSyncService.php # ProxyProvider::describeRoutes() / resolveUpstream() + ChallengeProfileProvider (0 PackageSchema!)
    │   │   │   └── Tasks/{TaskQueueService,MultipartUploadService,UploadLockGuard}.php
    │   │   ├── Configuration/{BrowseHubOptions,CentrifugoOptions,ChallengeProfilesOptions,LocksOptions,MultipartOptions,RoutesOptions,StaticProxyOptions,StorageOptions,TasksOptions}.php # pure ::fromArray(array) (сегмент /Configuration/ НЕ входит в allowlist ConfigCompositionGate -> config() здесь запрещён; массивы передают Registrars из /Laravel/)
    │   │   ├── Contracts/
    │   │   │   ├── Authorization/{Authorizer,TenantContextResolver}.php
    │   │   │   ├── Challenges/{ChallengeProfileProvider,PayloadValidator}.php
    │   │   │   ├── Proxy/{ProxyProvider,RouteCatalogUiProvider}.php
    │   │   │   ├── Routing/AllowedHostsResolver.php
    │   │   │   ├── Storage/{ArtifactStorage,MultipartArtifactStorage}.php # 2-фазные SPI!
    │   │   │   └── Tasks/{TaskLeaseGate,TaskLifecycleObserver}.php        # SQL CTE filter + pre-lock hook!
    │   │   ├── Database/{BrowseHubMigration,BrowseHubSchemaSets,PackageSchema,SchemaTables}.php # SchemaTables #[Api], PackageSchema #[Internal]
    │   │   ├── Diagnostics/BrowseHubDoctorCheck.php
    │   │   ├── Domain/
    │   │   │   ├── Dto/{ChallengeProfile,CompletedMultipart,EnqueueTaskRequest,PayloadValidationResult,ResolvedUpstreamProxy,RouteDescriptor,StagedArtifact,StoredArtifact,TaskCompletionEvent,TaskFailureEvent,UpstreamResolutionResult}.php
    │   │   │   └── Enums/{DriverKind,OperationKind,TaskStatus,TransferMode}.php
    │   │   ├── Errors/{BrowseHubErrorCode,BrowseHubProblemDefinitions}.php
    │   │   ├── Infrastructure/
    │   │   │   ├── Challenges/{ConfigChallengeProfileProvider,DefaultHtmlGuardValidator,ChallengeProfileValidator}.php # Validator: ReDoS-safe subset + cookie_sync_domains (§8.1-8.2)
    │   │   │   ├── Eloquent/{ProfileBinding,Task,Workstation}.php # ВСЕ #[Api(since: '1.0')]!
    │   │   │   ├── Proxy/{DirectProxyProvider,StaticConfigProxyProvider}.php # STANDALONE без Proxyma!
    │   │   │   ├── Repositories/{TaskRepository,WorkstationRepository}.php
    │   │   │   ├── Routing/SameOriginAllowedHostsResolver.php
    │   │   │   └── Storage/{FlysystemArtifactStorage,S3MultipartArtifactStorage}.php # DI MultipartOptions (0 config()!)
    │   │   ├── Laravel/
    │   │   │   ├── BrowseHubServiceProvider.php  # <= 80 строк, RegistersPackageRegistrars, БЕЗ loadMigrationsFrom()
    │   │   │   ├── TablePrefixResolver.php
    │   │   │   ├── Console/BrowseHubWorkstationCommand.php
    │   │   │   ├── Http/Controllers/{ControlProxyController,TaskController,WorkstationSyncController}.php
    │   │   │   └── Registrars/{BrowseHubCoreRegistrar,BrowseHubRoutesRegistrar,BrowseHubSyncRegistrar}.php # все config() строго здесь!
    │   │   ├── Panels/BrowseHubPanelProvider.php     # нестандартный корень -> объявить в owns (ModuleLayoutGate)
    │   │   └── Plugins/BrowseHubCorePlugin.php   # manifest id: axiomasoft.browsehub; нестандартный корень -> owns
    │   └── tests/                                # Zero-Peer standalone (без proxyma-core!)
    │
    ├── filament/                                 # === axiomasoft/browsehub-filament (PSR-4: BrowseHub\Filament\) ===
    │   ├── composer.json                         # type: library
    │   ├── README.md                             # ОБЯЗАТЕЛЕН
    │   ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН
    │   ├── resources/{contracts/php-api.json,lang/{en,ru}/browsehub.php}
    │   ├── src/
    │   │   ├── BrowseHubFilamentServiceProvider.php # <= 80 строк
    │   │   ├── BrowseHubPlugin.php
    │   │   ├── Internal/BrowseHubSurfaceGate.php
    │   │   └── Resources/Workstations/{WorkstationResource,Pages/*,RelationManagers/ProfileBindingsRelationManager,Tables/WorkstationsTable}.php
    │   └── tests/
    │
    └── proxyma-bridge/                           # === axiomasoft/browsehub-proxyma-bridge (PSR-4: BrowseHub\ProxymaBridge\) ===
        ├── composer.json                         # type: library, require: browsehub-core, proxyma-core ^1.1; suggest: proxyma-filament
        ├── README.md                             # ОБЯЗАТЕЛЕН
        ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН
        ├── resources/contracts/php-api.json
        ├── src/
        │   ├── BrowseHubProxymaBridgeServiceProvider.php # <= 80 строк
        │   ├── BrowseHubProxymaPlugin.php        # manifest id: axiomasoft.browsehub-proxyma, requires: ['axiomasoft.browsehub', 'axiomasoft.proxyma']
        │   ├── Contracts/CatalogAuthRunner.php   # ОБЯЗАТЕЛЬНО реентрантный! (реализация в хосте регистрируется как scoped(), см. §7.6)
        │   ├── ProxymaRouteAdapter.php           # ProxyProvider + RouteCatalogUiProvider ТОЛЬКО через CatalogQueries (v1.1) + DiagnosticsQueries::inspectRoutesHealth + SecretResolver!
        │   ├── SyncBrowserProfileOnCatalogMutation.php # слушает 6 событий Proxyma (ShouldHandleEventsAfterCommit); инжектирует CatalogAuthRunner; вызывает ControlOutbox::configurationChanged()
        │   └── Filament/BrowseHubCatalogExtension.php  # batch CatalogQueries::routesForEndpoints() + SchemaTables::table(); регистрируется ТОЛЬКО при interface_exists(<proxyma-filament extension contract>) (proxyma-filament = suggest!)
        └── tests/
```

---

## 3. Механическая таблица переноса, рефакторинга и удаления файлов

### 3.1. Rust-воркер, MV3-расширение и Packaging (`tools/desktop-worker/**`)

| Источник в `agelto` | Цель в `browsehub` | Действие | Точные механические изменения |
| :--- | :--- | :---: | :--- |
| `src/browser.rs`, `src/html_card.rs`, `extension/card.mjs`, `extension/popup.{html,js}`, `tests/journal.rs` | — | `DELETE` | 100% мёртвый legacy-захват карточек ЕИС. |
| `extension.crx`, `extension.pem`, `public/desktop-extension/agelto-extension.crx` | — | `NEVER_COPY` | Секреты/артефакты сборки, запрещены к коммиту. |
| `src/main.rs` (715L) | `worker/crates/browsehub-worker/src/main.rs` + `browsehub-core/src/state_db.rs` | `SPLIT & CLEAN` | Удалить 13 legacy-команд **(точный список по `main.rs:49-183`: `QueueCard`, `ImportCard`, `BrowserRequest`, `Start`, `Checkpoint`, `Pause`, `Resume`, `Finish`, `Cancel`, `Show`, `Recover`, `Next`, `Ack`; оставить ровно `ProfileCreate`, `ProfileOpen`, `ProfileStart`, `ProfileStop`, `Profiles`, `ProxyDesired`, `ProxyDesiredSync`, `ProxyStatus`, `Sessions`, `Doctor`, `NativeHost`, `StoreToken`, `Daemon` — kebab-имена не меняются, wrapper `agelto-desktop-worker` работает дальше; чтение env только через `browsehub_core::env`, §9.1)** и 3 legacy SQLite-таблицы. Все env-переменные — чистые `BROWSEHUB_*` (без захардкоженных `AGELTO_*` в коде; при необходимости маппинг старых переменных задаётся параметром `BROWSEHUB_COMPAT_ENV_PREFIX` или в systemd-юните хоста!). Дефолт БД: `$XDG_STATE_HOME/browsehub/worker.sqlite` (`%LOCALAPPDATA%\browsehub\worker.sqlite`). Перевести CLI-сообщения на английский. |
| `src/daemon.rs` (5729L) | `worker/crates/browsehub-worker/src/daemon.rs` | `REFACTOR` | Удалить card-capture delivery loop (L3198-3318) и `locate_eis_ca_bundle()`. Убрать `unwrap_or("zakupki.gov.ru")` (L630) -> `ProfileSpec.cookie_sync_domains`. Заменить `task_kind == "detail_part"` -> `task.allow_html`. Переименовать `"agelto-jobs/{id}.bin"` -> `"browsehub-jobs/{id}.bin"`, `stream_upload_file_to_agelto` -> `stream_upload_task_artifact`. Заменить `is_disallowed_html_or_anubis` / `"anubis_blocked"` / `"eis_error_page"` / `"varnish_empty"` -> `ChallengeDetector` + нейтральные коды (`challenge_blocked`, `upstream_error_page`, `upstream_empty_body`). |
| `src/ingest.rs` (1929L) | `worker/crates/browsehub-core/src/ingest.rs` | `REFACTOR` | `EXTENSION_ORIGIN` -> конфиг конструктора; `is_disallowed_html_or_anubis*` (L417-476) -> `ChallengeDetector::classify(prefix, content_type, &challenge_profile, allow_html)`. |
| `src/session_broker.rs` (899L) | `worker/crates/browsehub-core/src/session_broker.rs` | `REFACTOR` | Удалить `locate_eis_ca_bundle()` и `russian-trusted-ca.pem` (L350-375) -> `BROWSEHUB_TRUSTED_CA_PEM`. `Accept-Language` (L480) -> из `ChallengeProfile.accept_language`. JWT expiry куки (L49,306,320) -> по `ChallengeProfile.session_cookie_prefixes`. `MAX_VARNISH_EMPTY_RETRIES` -> `ChallengeProfile.max_empty_body_retries`. |
| `src/proxy.rs` (1713L) | `worker/crates/browsehub-core/src/proxy.rs` | `CLEAN` | `BROWSEHUB_UPSTREAM_PROXY_CA_PEM`, `X-BrowseHub-Proxy-Error`, `X-BrowseHub-Upstream-Status`; тестовые фикстуры `example.test`. |
| `src/profiles.rs` (2446L) | `worker/crates/browsehub-core/src/profiles.rs` | `REFACTOR` | Параметризовать `extension_id`, `extension_origin`, `native_host_name` (дефолт `org.axiomasoft.browsehub`), `managed_policy_path`. Удалить `PARSER_BROWSER_MODE`, `regNumber`, все ЕИС-упоминания и 47 строк кириллицы. |
| `src/local_control.rs`, `src/desktop_os*` | `worker/crates/browsehub-core/src/{local_control,os/*}.rs` | `CLEAN` | `BROWSEHUB_DAEMON_SOCK`, `\\.\pipe\{prefix}-<hash>` (дефолт `BrowseHub`, переопределяется `BROWSEHUB_PIPE_PREFIX`), `BROWSEHUB_DPAPI_V1`, `BROWSEHUB_NATIVE_*` (0 упоминаний `Agelto`!). **[ROLLOUT]** `state_dir()` (`windows.rs:172-178`) -> `BROWSEHUB_STATE_DIR` | `%LOCALAPPDATA%\browsehub`; `NATIVE_HOST_KEYS` (`windows.rs:180-183`) -> `Vec<String>` из `[native_host_name] + BROWSEHUB_NATIVE_HOST_ALIASES` (через `,`) × {`SOFTWARE\Yandex\YandexBrowser\NativeMessagingHosts\`, `SOFTWARE\Chromium\NativeMessagingHosts\`}; `TOKEN_FILE_HEADER`/entropy (`windows.rs:415,431`) -> `b"BROWSEHUB_DPAPI_V1\0"` / `b"browsehub-worker token v1"` + legacy-чтение по §9.2. |
| `src/driver/chromium_cdp.rs` (2981L) | `worker/crates/browsehub-core/src/driver/chromium_cdp.rs` | `CLEAN` | Удалить `capture_card` (L1184) и `russian-trusted-ca.pem` (L2197-2200). Переименовать `browsehub-cdp-shards`, `BROWSEHUB_CHROMIUM_BIN`/`BROWSEHUB_CDP_MAX_CONCURRENCY`/`BROWSEHUB_TRUSTED_CA_PEM`. |
| `src/driver/{mod,yandex_mv3,cdp_pipe*,chips}.rs`, `control_rpc.rs`, `multipart_upload.rs` | `worker/crates/browsehub-core/src/...` | `MOVE & CLEAN` | Удалить `capture_card` из `BrowserDriver`; RPC-методы параметризуемы (`browsehub:config`/`browsehub:next`); `"anubis_or_html_payload"` -> `"challenge_or_html_payload"`; фикстуры `example.test`. |
| `extension/{manifest.json,background.js,offscreen.*,download-utils.mjs}` | `worker/extension/*` | `REFACTOR` | `manifest.template.json`; в `background.js`: убрать `card.mjs` и `zakupki.gov.ru` (L1007,1187-1202) -> динамические `profile.cookie_sync_domains`, `ChallengeProfile` wait loop, build-time `NATIVE_HOST_NAME`, `browsehub-jobs/${id}.bin`; в `download-utils.mjs`: `classifyDownloadPrefix()` строго по `challengeProfile`. **[ROLLOUT]** Реальный `NATIVE_HOST_NAME` и `host_permissions` подставляет `pack-extension.sh` (плейсхолдер `__BROWSEHUB_NATIVE_HOST__` в `background.js`, `{{HOST_PERMISSIONS_JSON}}` в манифесте); вердикты JS обязаны совпадать с Rust на `tests/fixtures/challenge-vectors.json`. |
| `packaging/*` (5 файлов) | `worker/packaging/*` | `GENERALIZE` | Параметризованные шаблоны без зашитых `agelto`/ID. |

### 3.2. PHP / Laravel подсистема (`agelto` -> `browsehub-{core,filament,proxyma-bridge}`)

| Источник в `agelto` | Целевой пакет и путь | Действие | Точные механические изменения |
| :--- | :--- | :---: | :--- |
| `DesktopWorkstation`, `DesktopProfileBinding`, `DesktopDownloadTask` | `browsehub-core/src/Infrastructure/Eloquent/{Workstation,ProfileBinding,Task}.php` | `MOVE & REFACTOR` | Разметить все 3 `#[Api(since: '1.0')]`; таблицы через `SchemaTables::table(...)`. В `Task` убрать `work_id`, `document_id`, `uploaded_blob_id`, `KIND_*` -> `consumer_key`, `consumer_ref`, `idempotency_key`, `operation_kind`, `artifact_ref`. |
| `DesktopWorkstationSyncService.php` (1603L) | **SPLIT:** `browsehub-core` (`WorkstationSyncService`) + `browsehub-proxyma-bridge` (`ProxymaRouteAdapter`) | `SPLIT` | Полностью убрать `PackageSchema`, `CatalogRowMapper`, `SecretResolver`, `ProxymaMaintenanceContext` и `ingestCapture()`. Использовать несекретный `ProxyProvider::describeRoutes()` на reconcile/status/claimNext и `resolveUpstream()` **только** на `/config`. Сохранить кортеж `desired_generation` `b{N}:r{N}:e{N}:c{N}[:reason]` и `compareGenerations()`. |
| `DesktopCentrifugoOutbox.php` | `browsehub-core/src/Application/Control/ControlOutbox.php` | `MOVE & CLEAN` | Резолвить пулы через `ProxyProvider::listActiveRoutesForPool($poolKey)`. Канал `pg_notify` передавать через DI `CentrifugoOptions` (0 `config()` — `ConfigCompositionGate`!). |
| `DesktopDownloadTaskRepository.php` | `browsehub-core/src/Infrastructure/Repositories/TaskRepository.php` | `REFACTOR` | Заменить SQL на `prc_control_scopes`/`prc_process_work` на **`TaskLeaseGate::applyClaimFilter($query, $alias)` внутри CTE до `LIMIT 1 FOR UPDATE SKIP LOCKED`** (от FIFO starvation!). В `markUploaded()` вызывать **`TaskLifecycleObserver::lockBeforeTask()` ДО `bh_tasks FOR UPDATE`** (от deadlock!), затем `ArtifactStorage::commitLocked()` -> `TaskLifecycleObserver::onUploaded()`. В `markFailed()`/`reconcile` вызывать `onFailed()` **— тоже после `lockBeforeTask($task, null)` и поштучно (1 задача = 1 транзакция), алгоритмы и SQL — §7.1-7.4**. |
| `DesktopMultipartStorage.php` | `browsehub-core/src/Infrastructure/Storage/S3MultipartArtifactStorage.php` | `MOVE & CLEAN` | Реализует `MultipartArtifactStorage` (2-фазный S3 staging + `readPrefix` с `IfMatch => $etag` + `CopyObject` с `CopySourceIfMatch => $etag`); параметры строго через DI `MultipartOptions` (0 `config()`!). |
| `Desktop{WorkstationSync,Download,ControlProxy}Controller.php` + `routes/web.php:31-62` | `browsehub-core/src/Laravel/Http/Controllers/{WorkstationSync,Task,ControlProxy}Controller.php` | `MOVE & CLEAN` | Удалить `POST /captures`. В `TaskController`: `ArtifactStorage` + `MultipartArtifactStorage` + `PayloadValidator` + `AllowedHostsResolver` + `BrowseHubOptions` (убрать хардкод `zakupki.gov.ru` L708-719 и `DocumentAcquisitionSettings`). Advisory lock префикс из `LocksOptions` (`'browsehub.task_upload:'`). Обязательно регистрировать `/upload` **без `EnforceJsonDepthMiddleware`**! **[MECHANICAL]** И без `Illuminate\Foundation\Http\Middleware\ValidatePostSize` (иначе `PostTooLargeException` при `post_max_size` < 260M): `->withoutMiddleware([EnforceJsonDepthMiddleware::class, ValidatePostSize::class])`; лимит проверяет контроллер (`Content-Length` обязателен -> иначе `411`; `> task.max_bytes` -> `413 payload_too_large`) + счётчик байтов при стриминге. Fencing `X-BrowseHub-Lease-Attempt` — §7.2. |
| `DesktopWorkstationCommand.php` | `browsehub-core/src/Laravel/Console/BrowseHubWorkstationCommand.php` | `MOVE & CLEAN` | Проверка `--route-pool` через `RouteCatalogUiProvider::listActivePools()` (0 `PackageSchema`!). |
| `SyncBrowserProfileOnCatalogMutation.php` | `browsehub-proxyma-bridge/src/SyncBrowserProfileOnCatalogMutation.php` | `MOVE & CLEAN` | Инжектировать **`CatalogAuthRunner`**; использовать `CatalogQueries::routesForEndpoint()` / `profilesForRoute()` (v1.1); после пометки `pending_sync`/`pending_drain` на `Endpoint*`/`Route*` вызывать `ControlOutbox::configurationChanged()` для затронутых станций! |
| `AgeltoCatalogExtension.php` | `browsehub-proxyma-bridge/src/Filament/BrowseHubCatalogExtension.php` | `MOVE & CLEAN` | Использовать batch **`CatalogQueries::routesForEndpoints($tenant, $endpointIds)`** (исключает N+1!) и `BrowseHub\Database\SchemaTables::table(...)`. |
| `DesktopWorkstations/**` (5 Filament-файлов) | `browsehub-filament/src/Resources/Workstations/**` | `MOVE & CLEAN` | `BrowseHubPlugin`, `BrowseHubSurfaceGate`, `RouteCatalogUiProvider` (0 `AzGuard`/`ProxyPermission`/`PackageSchema`!). |
| `DesktopBrowserListingTransport`, `DesktopListingTransport`, `PlatformChallenge*`, `EisChallengeDetector`, `DesktopQueueInspector::coverageSignals()`, `AdapterHealthSqlHelper` | **Остаётся в `agelto`** | `KEEP_IN_AGELTO` | Доменные адаптеры ЕИС и `Process Core`. **[CRITICAL]** Все SQL-чтения `prc_desktop_download_tasks` в них (в т.ч. по `error_code`) перевести на `bh_tasks JOIN prc_browsehub_task_links` и на нейтральные коды (`anubis_blocked`->`challenge_blocked`, `eis_error_page`->`upstream_error_page`, `varnish_empty`->`upstream_empty_body`, `anubis_or_html_payload`->`challenge_or_html_payload`; исторические строки перекодирует миграция, §4.3 шаг 8). |

### 3.3. [MECHANICAL] Хостовые адаптеры в `agelto` (плагин `agelto.browsehub`) — без них перенос не соберётся

| Файл в `agelto` (`app/BrowseHub/...`, PSR-4 `App\BrowseHub\`) | Реализует | Ключевые инварианты |
| :--- | :--- | :--- |
| `AgeltoProcessCoreTaskGate` | `TaskLeaseGate` (`guard`) | Только `EXISTS`-предикаты на алиас `t` через `prc_browsehub_task_links l ON l.task_id = t.id`; `isClaimableLocked()` — повторная проверка без блокировок чужих строк. |
| `AgeltoProcessCoreTaskObserver` | `TaskLifecycleObserver` (`event-sink`) | `lockBeforeTask()`: `prc_storage_domains` (только если `$staged !== null`) -> `prc_process_work FOR UPDATE` по `links.work_id` (immutable). `onFailed()`/`onConsumed()` -> `links.is_active = false`; `onUploaded()` -> `links.uploaded_blob_id = artifact_ref` **в той же транзакции**, что и `commitLocked()`. |
| `AgeltoBlobArtifactStorage` / `AgeltoS3MultipartArtifactStorage` (или декоратор над `S3MultipartArtifactStorage`) | `ArtifactStorage` / `MultipartArtifactStorage` (`handler`) | `commitLocked()` создаёт `prc_document_blobs` и возвращает UUID блоба как `artifact_ref`; `cleanupStaged()` идемпотентно удаляет staging-объект **и освобождает резерв квоты**. |
| `EisRedirectHostsResolver` | `AllowedHostsResolver` (`contributor`) | Точные lowercase-хосты, 0 wildcard (§8.3). |
| `AgeltoPayloadValidator` | `PayloadValidator` (`guard`) | Делегирует в `PlatformChallengeResolver`; работает только по 8 KiB префиксу. |
| `AgeltoCatalogAuthRunner` | `BrowseHub\ProxymaBridge\Contracts\CatalogAuthRunner` | §7.6; `$app->scoped(...)`. |
| `App\Http\Controllers\BrowseHub\LegacyDesktopV1CompatibilityController` | — (1 релиз) | §5.3; метрика `browsehub_legacy_v1_requests_total{route}`. |
| `App\Providers\BrowseHubServiceProvider` | — | Явный порядок: `BrowseHubServiceProvider`(core) -> `BrowseHubProxymaBridgeServiceProvider` -> `BrowseHubFilamentServiceProvider`; `config/browsehub.php`: `table_prefix='bh_'`, `connection=null` (=дефолтное pgsql — **инвариант**: иначе транзакции обсервера и `bh_tasks` рассоединяются; doctor-check `browsehub.same_connection`), `proxy_mode='provider'`, `centrifugo.channel_namespaces=['browsehub','desktop']` (до PR 5.1). |

**Точный список внешних потребителей в `agelto` (сверено по коду `grep`, 19 файлов — все перевести в PR 4.3):**
- *Финализаторы и обработчики Process Core (8):* `app/Repositories/Procurement/Crawler/{DetailFinalizer,ListingFinalizer,StatusFinalizer}.php`, `app/Repositories/Procurement/Document/DownloadFinalizer.php`, `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php`, `app/Services/Procurement/Acquisition/Status/StatusRefreshHandler.php`, `app/Services/Procurement/Document/DownloadHandler.php`, `app/Services/Procurement/Process/Daemons/RecoveryReconciler.php` -> перевод на `TaskQueueService::enqueue(EnqueueTaskRequest)` + `prc_browsehub_task_links` (в одной транзакции) и `markConsumedLocked()`.
- *GC, диагностика и телеметрия (5):* `app/Repositories/Procurement/Document/ArtifactGcRepository.php`, `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php`, `app/Services/Procurement/Process/Diagnostics/{DesktopQueueInspector,ProcessDiagnosticsInspector}.php`, `app/Services/Procurement/Estimate/EstimatePipelineTelemetryService.php` -> перевод на `prc_browsehub_task_links` + `BrowseHub\Database\SchemaTables::table(...)` + нейтральные коды ошибок.
- *Классификация ошибок (1, КРИТИЧНО):* `app/Enums/Procurement/Document/DesktopTaskError.php` -> добавить нейтральные case-ы `ChallengeBlocked = 'challenge_blocked'` (`RetryAfterPause`), `ChallengeOrHtmlPayload = 'challenge_or_html_payload'` (`RetryAfterPause`), `UpstreamErrorPage = 'upstream_error_page'` (`Retry`), `UpstreamEmptyBody = 'upstream_empty_body'` (`Retry`); legacy case-ы (`anubis_*`, `varnish_empty`) сохранить до PR 5.1, иначе при переходе на новый воркер антибот-отказы упадут в немедленный `Retry` вместо `RetryAfterPause`!
- *Провайдер, сидер и ЕИС-контракты (5):* `app/Providers/ProxymaServiceProvider.php` (убрать 6 listener-ов + `AgeltoCatalogExtension`), `database/seeders/Platforms/Eis/EisCrawlerProxySeeder.php` (перевод на `WorkstationSyncService` + `SchemaTables`), `app/Services/Procurement/Acquisition/{AcquisitionSources,AcquisitionPlatformOutbound}.php` и `app/Services/Platforms/Eis/Sources/{EisListingSource,EisDetailSource}.php` (интерфейс `DesktopListingTransport` неизменен — 0 правок в парсерах ЕИС!).
- *Критерий проверки после PR 4.3:* `grep -rlE '\bDesktop(DownloadTask|Workstation|ProfileBinding|WorkstationSyncService|CentrifugoOutbox|MultipartStorage|DownloadTaskRepository|QueueInspector)\b|prc_desktop_' app/ routes/ config/ database/` возвращает только исторические миграции (`2026_12_06..10_*`), `2026_12_11_235910_*`, `DesktopQueueInspector` (`coverageSignals()`) и `LegacyDesktopV1CompatibilityController`; `php artisan migrate:fresh` на тестовой БД зелёный.

**`TaskQueueService::enqueue()` (семантика для переиспользования):** `INSERT ... ON CONFLICT (consumer_key, idempotency_key) WHERE status IN ('pending','leased','uploaded') DO NOTHING RETURNING *`; при 0 строк — `SELECT` существующей активной задачи и возврат `EnqueueResult{task, created:false}`. Обязан вызываться внутри транзакции вызывающего (без собственного `DB::transaction` с другим connection). Валидация `target_url`/`referer_url`/`allowed_redirect_hosts` — §8.3.

---

## 4. Базовые таблицы `browsehub-core` (4 таблицы `bh_*`) и безопасный переезд с `prc_desktop_*`

### 4.1. Целевая схема `browsehub-core` (префикс `$p = TablePrefix`, дефолт `bh_`, 0 FK наружу)

1. **`{$p}workstations`**: `id uuid PK`, `name varchar(128) UNIQUE`, `route_pool_key varchar(128) NULL`, `token_hash varchar(64) UNIQUE`, `enabled boolean DEFAULT true`, `capabilities jsonb NOT NULL DEFAULT '{}'::jsonb`, `last_seen_at`, `created_at`, `updated_at`.
2. **`{$p}profile_bindings`**: `id uuid PK`, `workstation_id uuid FK -> {$p}workstations ON DELETE CASCADE`, `namespace varchar(32) DEFAULT 'default'`, `profile_name varchar(48)`, `route_ref varchar(191) NULL` *(БЕЗ FK!)*, `metadata jsonb NOT NULL DEFAULT '{}'::jsonb`, `auto_managed boolean DEFAULT false`, `binding_revision bigint DEFAULT 1`, `desired_generation varchar(128) NULL`, `applied_generation varchar(128) NULL`, `apply_status varchar(32) DEFAULT 'pending_sync'`, `apply_error varchar(255) NULL`, `applied_at`, `last_seen_at`, `created_at`, `updated_at`. Индексы: `UNIQUE (workstation_id, profile_name)`, `INDEX (route_ref)`, partial `UNIQUE (workstation_id, route_ref) WHERE route_ref IS NOT NULL`.
3. **`{$p}tasks`**: `id uuid PK`, `consumer_key varchar(64)`, `consumer_ref varchar(191)`, `idempotency_key varchar(191)`, `operation_kind varchar(32) CHECK IN ('fetch_binary','fetch_text','browser_navigate')`, `namespace varchar(32) NULL CHECK (~ '^[a-z0-9_-]{1,32}$')`, `target_url text`, `referer_url text NULL`, `allowed_redirect_hosts jsonb NULL`, `expected_filename text NULL`, `route_pool_key varchar(128)`, `challenge_profile_key varchar(64) NULL`, `allow_html boolean DEFAULT false`, `max_bytes bigint DEFAULT 268435456 CHECK (> 0)`, `context_payload jsonb DEFAULT '{}'::jsonb`, `assigned_workstation_id uuid NULL FK -> {$p}workstations ON DELETE SET NULL`, `assigned_profile_name varchar(48) NULL`, `status varchar(24) CHECK IN ('pending','leased','uploaded','consumed','failed')`, `transport_tier varchar(32) NULL CHECK IN ('session_broker','browser_fetch','browser_download','mv3_loopback','chrome_downloads')`, `attempts int DEFAULT 0 CHECK (>= 0)`, `lease_until`, `last_heartbeat_at`, `bytes_transferred bigint NULL CHECK (>= 0)`, `artifact_ref varchar(255) NULL`, `artifact_filename text NULL`, `artifact_mime text NULL`, `artifact_size_bytes bigint NULL CHECK (IS NULL OR >= 0)` *(совместимо с `2026_12_08_100001:33`!)*, `artifact_sha256 bytea NULL CHECK (octet_length=32)`, `error_code varchar(64) NULL`, `error_detail text NULL`, `multipart_upload jsonb NULL`, `created_at`, `updated_at`. Partial `UNIQUE (idempotency_key) WHERE status IN ('pending','leased','uploaded')`, `claim_idx`, `lease_expiry_idx`, `consumer_idx`.
   - **[CRITICAL][MECHANICAL] (ревью Opus) точные индексы** (уникальность идемпотентности **в рамках `consumer_key`**, иначе два независимых потребителя пакета конфликтуют по одинаковым ключам):
     ```sql
     CREATE UNIQUE INDEX {$p}tasks_active_idem_unique ON {$p}tasks (consumer_key, idempotency_key) WHERE status IN ('pending','leased','uploaded');
     CREATE INDEX {$p}tasks_claim_idx        ON {$p}tasks (route_pool_key, created_at, id) WHERE status = 'pending';
     CREATE INDEX {$p}tasks_lease_expiry_idx ON {$p}tasks (lease_until) WHERE status = 'leased';
     CREATE INDEX {$p}tasks_consumer_idx     ON {$p}tasks (consumer_key, consumer_ref);
     CREATE INDEX {$p}tasks_assigned_ws_idx  ON {$p}tasks (assigned_workstation_id) WHERE assigned_workstation_id IS NOT NULL; -- для ON DELETE SET NULL
     ```
     `context_payload jsonb NOT NULL DEFAULT '{}'` + `CHECK (pg_column_size(context_payload) <= 65536)`; `allowed_redirect_hosts` — `CHECK (allowed_redirect_hosts IS NULL OR jsonb_typeof(allowed_redirect_hosts) = 'array')`. Пакетная миграция `000002` — anonymous class (`return new class extends BrowseHubMigration`), чтобы хост мог вызвать её `up()` из §4.3 шаг 6.
4. **`{$p}control_outbox`**: `id bigserial PK`, `method text`, `payload jsonb`, `partition integer DEFAULT 0`, `created_at`, `INDEX (partition, id)`.

### 4.2. Внешняя таблица-связка `prc_browsehub_task_links` в `agelto`
```sql
CREATE TABLE prc_browsehub_task_links (
    task_id uuid PRIMARY KEY, -- непрозрачная ссылка на bh_tasks(id) без кросс-пакетного FK
    work_id uuid NOT NULL REFERENCES prc_process_work(id) ON DELETE RESTRICT,
    document_id bigint NULL REFERENCES prc_documents(id) ON DELETE RESTRICT,
    task_kind text NOT NULL CHECK (task_kind IN ('document', 'listing_csv', 'detail_part')),
    uploaded_blob_id uuid NULL REFERENCES prc_document_blobs(id) ON DELETE SET NULL, -- [CRITICAL] не RESTRICT: иначе GC блокируется навсегда (links не удаляются)
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT prc_bh_links_doc_kind_check CHECK ((task_kind = 'document') = (document_id IS NOT NULL))
);
CREATE UNIQUE INDEX prc_bh_links_active_work_unique ON prc_browsehub_task_links (work_id) WHERE is_active = true;
CREATE INDEX prc_bh_links_blob_idx ON prc_browsehub_task_links (uploaded_blob_id) WHERE uploaded_blob_id IS NOT NULL;
```
- **Критический инвариант `is_active`:** `AgeltoProcessCoreTaskObserver::onFailed()` (включая `retireMismatchedActiveTask`, `reconcileOrphanedTasks`, `expireExhaustedLeasesLocked`) и `onConsumed()` **обязаны** выставлять `prc_browsehub_task_links.is_active = false`, иначе повторная постановка задачи на тот же `work_id` упадёт с `UniqueConstraintViolationException`!
- **[CONCURRENCY] Инвариант GC:** `ArtifactGcRepository` исключает блобы активных связок: `AND NOT EXISTS (SELECT 1 FROM prc_browsehub_task_links l WHERE l.uploaded_blob_id = b.id AND l.is_active)` (заменяет защиту, которую давал RESTRICT для uploaded-но-не-consumed). Ссылки GC на `prc_desktop_download_tasks.uploaded_blob_id` заменить на `prc_browsehub_task_links`. `bh_tasks.artifact_ref` — непрозрачная строка, допускает dangling после GC терминальных задач.
- **Инвариант атомарности:** строка links вставляется в той же транзакции, что `TaskQueueService::enqueue()` (при `created:false` — не вставляется).

### 4.3. Безопасный план миграции live/dev БД `agelto` (`prc_desktop_*` -> `bh_*`)
1. Поставить на паузу браузерные стадии (`documents:stage:download`, `acquisition:stage:listing`, `acquisition:stage:detail`) и дождаться дрейна `status = 'leased'`.
2. **Обязательный фикс исторической миграции:** в `database/migrations/2026_12_10_100000_add_multipart_upload_to_desktop_download_tasks.php:5,14,21` заменить `(new DesktopDownloadTask)->getTable()` на `'prc_desktop_download_tasks'` (+ обновить SHA-256 в `schema-inventory.json`).
3. **Порядок миграций (единый канон с `controllm`!):**
   - Каждая из 3 пакетных миграций `browsehub-core` (`2026_12_12_00000{1..3}_create_browsehub_*`) начинается с file-level anchor-guard `if ($this->anchorExists()) { return; }` (`000001` -> `{$p}workstations`; `000002` -> `{$p}tasks`; `000003` -> `{$p}control_outbox`).
   - Миграция переноса в `agelto` датируется **`database/migrations/2026_12_11_235910_migrate_prc_desktop_to_browsehub.php`** (строго **раньше** `2026_12_12_000001_create_browsehub_*` и строго после всех исторических `2026_12_10_*` и `2026_12_11_235900_adopt_controllm_schema.php`!).
   - Таким образом, `App\Providers\BrowseHubServiceProvider::boot()` вызывает `$this->loadMigrationsFrom(...)` (как `ControLlmServiceProvider`), и на live/fresh БД порядок всегда `historical -> 2026_12_11_235910_migrate_prc_desktop_to_browsehub -> 2026_12_12_00000{1..3} (no-op по anchor-guard)`, а будущие `2027_*` миграции пакета накатываются автоматически!

### 4.4. [MECHANICAL][CRITICAL] Точный порядок и SQL миграции `2026_12_11_235910_migrate_prc_desktop_to_browsehub.php`

Миграция выполняется в одной транзакции Laravel (`$withinTransaction = true`). **Fail-closed:** любой неучтённый объект -> `RAISE EXCEPTION` и откат. `down()` бросает `RuntimeException('irreversible: restore pg_dump storage/backups/browsehub-pre-migrate.dump')`. Перед `migrate`: `pg_dump -Fc -t 'prc_desktop_*' -f storage/backups/browsehub-pre-migrate.dump`.

Все имена колонок `prc_desktop_download_tasks` ниже **сверены 1:1** по `2026_12_08_100001`, `2026_12_09_100001`, `2026_12_09_100002`, `2026_12_10_100000`:

```sql
-- 0. Таймауты (не вставать в очередь за долгими локами Centrifugo/воркеров)
SET LOCAL lock_timeout = '5s';
SET LOCAL statement_timeout = '300s';

-- 1. Guards
DO $$ BEGIN
  IF to_regclass('bh_workstations') IS NOT NULL OR to_regclass('bh_tasks') IS NOT NULL
     OR to_regclass('bh_profile_bindings') IS NOT NULL OR to_regclass('bh_control_outbox') IS NOT NULL THEN
    RAISE EXCEPTION 'browsehub: bh_* already exists'; END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_download_tasks WHERE status = 'leased') THEN
    RAISE EXCEPTION 'browsehub: leased tasks present - drain first'; END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_download_tasks WHERE status IN ('pending','leased','uploaded')
             GROUP BY work_id HAVING count(*) > 1) THEN
    RAISE EXCEPTION 'browsehub: >1 active task per work_id'; END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_download_tasks WHERE (task_kind = 'document') <> (document_id IS NOT NULL)) THEN
    RAISE EXCEPTION 'browsehub: violates prc_bh_links_doc_kind_check'; END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_download_tasks WHERE transport_tier IS NOT NULL
             AND transport_tier NOT IN ('session_broker','browser_fetch','browser_download','mv3_loopback','chrome_downloads')) THEN
    RAISE EXCEPTION 'browsehub: unknown transport_tier'; END IF;
  IF EXISTS (SELECT 1 FROM prc_desktop_profile_bindings WHERE platform_code IS NOT NULL
             AND platform_code !~ '^[a-z0-9_-]{1,32}$') THEN
    RAISE EXCEPTION 'browsehub: platform_code not namespace-compatible'; END IF;
END $$;

-- 2. Дроп FK: всё из legacy-таблиц задач/захватов, всё из bindings наружу (route_id -> pxm_*), всё ВНУТРЬ desktop-таблиц извне
DO $$ DECLARE r record; BEGIN
  FOR r IN SELECT c.conrelid::regclass AS tbl, c.conname FROM pg_constraint c
    WHERE c.contype = 'f' AND (
      c.conrelid IN ('prc_desktop_download_tasks'::regclass, 'prc_desktop_captures'::regclass)
      OR (c.conrelid = 'prc_desktop_profile_bindings'::regclass AND c.confrelid <> 'prc_desktop_workstations'::regclass)
      OR (c.confrelid IN ('prc_desktop_workstations'::regclass, 'prc_desktop_profile_bindings'::regclass,
                          'prc_desktop_download_tasks'::regclass, 'prc_desktop_centrifugo_outbox'::regclass)
          AND c.conrelid NOT IN ('prc_desktop_workstations'::regclass, 'prc_desktop_profile_bindings'::regclass)))
  LOOP
    RAISE NOTICE 'browsehub: drop FK %.%', r.tbl, r.conname;
    EXECUTE format('ALTER TABLE %s DROP CONSTRAINT %I', r.tbl, r.conname);
  END LOOP;
END $$;

-- 3. Workstations
ALTER TABLE prc_desktop_workstations RENAME TO bh_workstations;
ALTER TABLE bh_workstations RENAME COLUMN route_profile_key TO route_pool_key;
ALTER TABLE bh_workstations ADD COLUMN capabilities jsonb NOT NULL DEFAULT '{}'::jsonb;

-- 4. Profile bindings
ALTER TABLE prc_desktop_profile_bindings RENAME TO bh_profile_bindings;
UPDATE bh_profile_bindings SET metadata = '{}'::jsonb WHERE metadata IS NULL;
ALTER TABLE bh_profile_bindings ALTER COLUMN metadata TYPE jsonb USING metadata::jsonb,
  ALTER COLUMN metadata SET DEFAULT '{}'::jsonb, ALTER COLUMN metadata SET NOT NULL;
ALTER TABLE bh_profile_bindings RENAME COLUMN platform_code TO namespace;
UPDATE bh_profile_bindings SET namespace = 'default' WHERE namespace IS NULL;
ALTER TABLE bh_profile_bindings ALTER COLUMN namespace TYPE varchar(32),
  ALTER COLUMN namespace SET DEFAULT 'default', ALTER COLUMN namespace SET NOT NULL;
ALTER TABLE bh_profile_bindings RENAME COLUMN route_id TO route_ref;
ALTER TABLE bh_profile_bindings ALTER COLUMN route_ref TYPE varchar(191) USING route_ref::text;

-- 5. Outbox (Centrifugo ОСТАНОВЛЕН, §5.2 шаг 3)
ALTER TABLE prc_desktop_centrifugo_outbox RENAME TO bh_control_outbox;
ALTER SEQUENCE IF EXISTS prc_desktop_centrifugo_outbox_id_seq RENAME TO bh_control_outbox_id_seq;
CREATE INDEX IF NOT EXISTS bh_control_outbox_partition_id_idx ON bh_control_outbox (partition, id);

-- 6. Генерическое переименование constraint/index (PK/UNIQUE через RENAME CONSTRAINT переименовывают и индекс)
DO $$ DECLARE r record; pairs text[][] := ARRAY[
    ['prc_desktop_centrifugo_outbox','bh_control_outbox'],
    ['prc_desktop_profile_bindings','bh_profile_bindings'],
    ['prc_desktop_workstations','bh_workstations']]; i int; BEGIN
  FOR i IN 1..array_length(pairs, 1) LOOP
    FOR r IN SELECT conname FROM pg_constraint WHERE conrelid = pairs[i][2]::regclass
             AND left(conname, length(pairs[i][1])) = pairs[i][1] LOOP
      EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', pairs[i][2], r.conname,
                     pairs[i][2] || substr(r.conname, length(pairs[i][1]) + 1));
    END LOOP;
    FOR r IN SELECT ic.relname FROM pg_index x JOIN pg_class ic ON ic.oid = x.indexrelid
             WHERE x.indrelid = pairs[i][2]::regclass AND left(ic.relname, length(pairs[i][1])) = pairs[i][1] LOOP
      EXECUTE format('ALTER INDEX %I RENAME TO %I', r.relname, pairs[i][2] || substr(r.relname, length(pairs[i][1]) + 1));
    END LOOP;
  END LOOP;
END $$;
```

```php
// 7. bh_tasks: ЕДИНЫЙ DDL с пакетом (пакетная 2026_12_12_000002 позже пройдёт no-op по anchor-guard bh_tasks)
(require base_path('vendor/axiomasoft/browsehub-core/database/migrations/2026_12_12_000002_create_browsehub_tasks_table.php'))->up();
// prc_browsehub_task_links: DDL из §4.2 (Schema::create в этой же миграции)
```

```sql
-- 8. Полный перенос всех 31 колонки задач (id СОХРАНЯЕТСЯ; точные имена колонок legacy сверены по 2026_12_08..10)
INSERT INTO bh_tasks (
       id, consumer_key, consumer_ref, idempotency_key, operation_kind, namespace,
       target_url, referer_url, expected_filename, route_pool_key, allow_html, max_bytes, context_payload,
       assigned_workstation_id, assigned_profile_name, status, transport_tier, attempts,
       lease_until, last_heartbeat_at, bytes_transferred,
       artifact_ref, artifact_filename, artifact_mime, artifact_size_bytes, artifact_sha256,
       error_code, error_detail, multipart_upload, created_at, updated_at)
SELECT t.id,
       'agelto:' || t.task_kind,
       t.work_id::text,
       CASE WHEN t.status IN ('pending','leased','uploaded') THEN t.work_id::text ELSE t.work_id::text || ':' || t.id::text END,
       CASE t.task_kind WHEN 'document' THEN 'fetch_binary' ELSE 'fetch_text' END,
       t.platform_code,
       t.source_url, t.referer_url, t.expected_filename, t.route_profile_key,
       (t.task_kind = 'detail_part'),
       t.max_bytes, COALESCE(t.context_payload, '{}'::jsonb),
       t.assigned_workstation_id, t.assigned_profile_name, t.status, t.transport_tier, t.attempts,
       t.lease_until, t.last_heartbeat_at, t.bytes_transferred,
       t.uploaded_blob_id::text, t.uploaded_filename, t.uploaded_mime, t.uploaded_size_bytes, t.uploaded_sha256,
       CASE t.error_code WHEN 'anubis_blocked' THEN 'challenge_blocked' WHEN 'eis_error_page' THEN 'upstream_error_page'
                         WHEN 'varnish_empty' THEN 'upstream_empty_body' WHEN 'anubis_or_html_payload' THEN 'challenge_or_html_payload'
                         ELSE t.error_code END,
       t.error_detail, t.multipart_upload, t.created_at, t.updated_at
FROM prc_desktop_download_tasks t;

INSERT INTO prc_browsehub_task_links (task_id, work_id, document_id, task_kind, uploaded_blob_id, is_active, created_at, updated_at)
SELECT id, work_id, document_id, task_kind, uploaded_blob_id, status IN ('pending','leased','uploaded'), created_at, updated_at
FROM prc_desktop_download_tasks;

ALTER TABLE prc_desktop_download_tasks RENAME TO prc_desktop_download_tasks_legacy;

-- 9. Post-assertions (fail-closed)
DO $$ DECLARE bh oid[] := ARRAY['bh_workstations'::regclass, 'bh_profile_bindings'::regclass,
                                'bh_tasks'::regclass, 'bh_control_outbox'::regclass]::oid[]; BEGIN
  IF (SELECT count(*) FROM bh_tasks) <> (SELECT count(*) FROM prc_desktop_download_tasks_legacy)
     OR (SELECT count(*) FROM prc_browsehub_task_links) <> (SELECT count(*) FROM bh_tasks) THEN
    RAISE EXCEPTION 'browsehub: row count mismatch'; END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE contype = 'f' AND conrelid = ANY(bh) AND NOT (confrelid = ANY(bh))) THEN
    RAISE EXCEPTION 'browsehub: FK from bh_* to foreign table'; END IF;
  IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = ANY(bh) AND left(conname, 3) <> 'bh_')
     OR EXISTS (SELECT 1 FROM pg_index x JOIN pg_class ic ON ic.oid = x.indexrelid
                WHERE x.indrelid = ANY(bh) AND left(ic.relname, 3) <> 'bh_') THEN
    RAISE EXCEPTION 'browsehub: unrenamed constraint/index on bh_* (добавить явный RENAME)'; END IF;
END $$;
```
- **Инвариант schema-parity (тест `tests/Feature/BrowseHub/BrowseHubSchemaParityTest.php`, PG17):** `information_schema.columns` (`column_name, data_type, character_maximum_length, is_nullable, column_default`) + `pg_constraint` (`contype, pg_get_constraintdef`) + `pg_indexes.indexdef` для `bh_*` после «исторические миграции + `2026_12_11_235910` + пакетные no-op» **побайтно равны** результату чистого прогона 3 пакетных миграций (нормализация: имя таблицы). Расхождение типов/длин (`name`, `token_hash`, `profile_name`, `desired_generation`) исправляется явным `ALTER COLUMN ... TYPE` в шаге 3/4.
- Обновить SHA-256 новой миграции и `2026_12_10_100000_*` в `schema-inventory.json`.

---

## 5. План безопасного rollout `.crx`, Nginx, Centrifugo и воркстанций

1. **Переходный период (PR 4.3 — без простоя и без дыр безопасности):**
   - **Nginx (`docker/host/nginx/agelto.conf` и `docker/nginx/default.conf`):** добавить зеркальные блоки для `/api/browsehub/v1/centrifugo/` (`return 404` снаружи!), `/api/browsehub/v1/` (`client_max_body_size 2m`) и `~ ^/api/browsehub/v1/tasks/[^/]+/upload$` (`client_max_body_size 260m; proxy_request_buffering off` / `fastcgi_request_buffering off`)!
   - **Centrifugo:** перенести отрендеренный конфиг из `tools/desktop-worker/packaging/centrifugo.json` в **`agelto/docker/browsehub/centrifugo.json`**, обновить `docker/compose.desktop-control.yml:44` (`./docker/browsehub/centrifugo.json:/centrifugo/agelto.json:ro`) и `L36-37`, держать оба namespace (`desktop` + `browsehub`) и `table_name: "bh_control_outbox"` / `partition_notification_channel: "browsehub_control_outbox"`.
   - **API-совместимость для старых воркеров:** подключить в `agelto` тонкий **`LegacyDesktopV1CompatibilityController`** на точных маршрутах `/api/desktop/v1/{config,ack,downloads/*,centrifugo/*}` (маппит `downloads/* -> tasks/*`, `204`, `workstation_id`, `blob_id`, `desktop:config`/`desktop:next`) либо выполнить синхронный cutover воркеров.
   - **Обновление `.crx` и воркера (PR 4.4):** собрать новый `.crx` (`version: 1.3.0`) через `browsehub/worker/packaging/pack-extension.sh` (с параметрами `agelto`: `--key ~/.config/agelto/agelto-extension.pem`), обновить бинарник `browsehub-worker`, **перезапустить активные профили дважды** (delayed update Chromium!) и проверить `browsehub-worker doctor` (`sync_agent_running`, `managed_policy_valid`, `profile_native_hosts_ok`, `extension_versions_ok` — все `true`).
2. **Финальная очистка (PR 5.1):** удалить `LegacyDesktopV1CompatibilityController`, legacy-блоки `/api/desktop/v1/*` из Nginx и namespace `desktop` из `centrifugo.json`, перевести воркстанции на `org.axiomasoft.browsehub` и `BROWSEHUB_*`.
   - **[ROLLOUT] Уточнение PR 5.1:** `centrifugo.channel_namespaces=['browsehub']`; RPC-proxy endpoint Centrifugo -> `/api/browsehub/v1/centrifugo/rpc`; удалить alias-манифесты native host `ru.agelto.desktop` (Linux-файлы `NativeMessagingHosts/ru.agelto.desktop.json` + 2 ключа реестра Windows) инсталлятором `agelto`; убрать `BROWSEHUB_NATIVE_HOST_ALIASES`, `BROWSEHUB_LEGACY_JOBS_SUBDIRS`, `BROWSEHUB_DPAPI_LEGACY_*`, `BROWSEHUB_COMPAT_ENV_PREFIX` из env; `DROP TABLE prc_desktop_download_tasks_legacy, prc_desktop_captures`. **Гейт входа в PR 5.1:** `browsehub_legacy_v1_requests_total` = 0 за 24 ч И `browsehub-worker doctor` зелёный на всех станциях И `extension_versions_ok` (= 1.3.0) на всех профилях.

### 5.1. [ROLLOUT][CRITICAL] Centrifugo при rolling-upgrade (проверено по `control_rpc.rs:211-218,264-265` и `packaging/centrifugo.json`)
- **Факт:** старый воркер берёт канал из `connect.subs` **только по префиксу `desktop:#`** и принимает push **только** с `push.channel == desktop:#<id>`; RPC-методы `desktop:config`/`desktop:next`; payload push `{"type":"sync_required"}`. Если сервер начнёт выдавать/публиковать только `browsehub:#<id>` — старые воркеры **молча теряют все push** (деградация до poll-интервала, ломается мгновенная реакция на смену маршрута/revoke).
- **Решение (dual-subscribe + dual-broadcast, без нового SPI):**
  1. `CentrifugoOptions::$channelNamespaces: list<string>` (дефолт `['browsehub']`, в `agelto` до PR 5.1 — `['browsehub','desktop']`). `ControlProxyController::connect` возвращает `result.subs` = `{ "<ns>:#<workstation_id>": {} }` для **каждого** ns (старый воркер выбирает `desktop:#`, новый — `browsehub:#`).
  2. `ControlOutbox::configurationChanged(list<string> $workstationIds, string $reason)` пишет **1 строку на станцию**: `method='broadcast'`, `payload={"channels":["browsehub:#<id>","desktop:#<id>"],"data":{"type":"sync_required","reason":"<reason>"}}`, `partition = crc32(<id>) % CentrifugoOptions::$partitions`, в транзакции вызывающего; затем `SELECT pg_notify(:channel, :partition::text)` (доставляется при COMMIT). `data.type = "sync_required"` — **замороженный инвариант** протокола.
  3. RPC: Centrifugo `rpc.namespaces` = `desktop` + `browsehub` (оба `proxy_enabled: true`). RPC-proxy endpoint на время перехода -> `agelto` `/api/desktop/v1/centrifugo/rpc` (`LegacyDesktopV1CompatibilityController::rpc`): `desktop:*` -> legacy-маппинг ответа; `browsehub:*` -> in-process делегирование в `BrowseHub\Laravel\Http\Controllers\ControlProxyController::rpc`. Connect-proxy endpoint сразу -> `/api/browsehub/v1/centrifugo/connect`.
  4. **Инвариант партиций:** `CentrifugoOptions::$partitions` == `consumers[].postgresql.num_partitions` (иначе строки партиций >= N не читаются никогда). Doctor-check `browsehub.centrifugo_partitions_match` (сравнивает с `BROWSEHUB_CENTRIFUGO_NUM_PARTITIONS` из compose).
- **Целевой `agelto/docker/browsehub/centrifugo.json` (переходный):**
```json
{
  "client": { "proxy": { "connect": { "enabled": true,
    "http_headers": ["Authorization", "X-Forwarded-For", "X-Forwarded-Proto"],
    "http": { "static_headers": { "X-BrowseHub-Control-Proxy": "${CENTRIFUGO_VAR_BROWSEHUB_PROXY_TOKEN}" } },
    "timeout": "2s" } } },
  "channel": { "namespaces": [ { "name": "browsehub" }, { "name": "desktop" } ] },
  "rpc": {
    "proxy": { "http_headers": ["Authorization", "X-Forwarded-For", "X-Forwarded-Proto"],
      "http": { "static_headers": { "X-BrowseHub-Control-Proxy": "${CENTRIFUGO_VAR_BROWSEHUB_PROXY_TOKEN}" } },
      "timeout": "2s" },
    "namespaces": [ { "name": "browsehub", "proxy_enabled": true }, { "name": "desktop", "proxy_enabled": true } ] },
  "consumers": [ { "name": "browsehub", "type": "postgresql", "enabled": true,
    "postgresql": { "outbox_table_name": "bh_control_outbox",
                    "partition_notification_channel": "browsehub_control_outbox",
                    "num_partitions": 1 } } ]
}
```
  Endpoints connect/rpc задаются env в `docker/compose.desktop-control.yml:36-37` (connect -> `/api/browsehub/v1/centrifugo/connect`, rpc -> `/api/desktop/v1/centrifugo/rpc`); `.env`: `CENTRIFUGO_VAR_BROWSEHUB_PROXY_TOKEN` = прежнее значение `CENTRIFUGO_VAR_DESKTOP_PROXY_TOKEN`; `ControlProxyController` сверяет header через `hash_equals`. Старый pg_notify-канал `agelto_desktop_outbox` больше не используется (пропуск notify безопасен — consumer дочитывает поллингом).

### 5.2. [ROLLOUT][MECHANICAL] Строгий порядок деплоя PR 4.3 -> 4.4 (сервер всегда впереди клиентов)
| # | Шаг | Проверка / откат |
| :---: | :--- | :--- |
| 1 | `pg_dump -Fc -t 'prc_desktop_*'` | файл > 0 байт |
| 2 | Пауза браузерных стадий; ждать `SELECT count(*) FROM prc_desktop_download_tasks WHERE status='leased'` = 0 (≤ lease 300 s + grace) | guard миграции §4.4 шаг 1 |
| 3 | `docker compose -f docker/compose.desktop-control.yml stop centrifugo` (снимает его локи на outbox; стадии на паузе -> разрыв WS/RPC старых воркеров не теряет задач; строки outbox остаются в таблице и дочитываются после шага 5) | — |
| 4 | Деплой кода `agelto` (пакеты + compat + Nginx + новый `centrifugo.json`) и `php artisan migrate --force` | откат до шага 6: restore dump + прежний релиз |
| 5 | `docker compose ... up -d centrifugo`; тестовый `ControlOutbox::configurationChanged([<ws>],'deploy_probe')` -> строка исчезает из `bh_control_outbox` ≤ 5 s | иначе — проверить `num_partitions`/DSN |
| 6 | Снять паузу стадий. С этого момента откат = только forward-fix | метрики compat растут, ошибок 5xx нет |
| 7 | По станции: установить `browsehub-worker` + env-маппинг (§9.2) + alias native host; `browsehub-worker doctor` | `token_decrypt_ok`, `native_hosts_ok` |
| 8 | Опубликовать `.crx 1.3.0` (тот же ключ -> тот же ID; `pack-extension.sh` падает при несовпадении) + `updates.xml`; если managed policy содержит `NativeMessagingAllowlist` — добавить `org.axiomasoft.browsehub` (`install-yandex-policy.sh --native-host-allowlist`) | — |
| 9 | Двойной перезапуск профилей (`agelto-desktop-worker profile-stop|profile-start --all`) | `extension_versions_ok` |

### 5.3. [ROLLOUT] `LegacyDesktopV1CompatibilityController` — точный контракт
- Маршруты (только они; всё остальное под `/api/desktop/v1/*` -> 404): `GET config`, `POST ack`, `POST downloads/next`, `POST downloads/{task}/{heartbeat,fail,upload}`, `POST downloads/{task}/multipart/{start,complete}`, `POST centrifugo/rpc`. Middleware и лимиты `/upload` — как у `/api/browsehub/v1/tasks/{task}/upload`.
- Маппинг ответа: `workstation.id -> workstation_id`, `artifact_ref -> blob_id`, `profiles[].profile_name -> profiles[].profile`, `namespace -> platform_code`, `links.task_kind -> kind`; пустая очередь -> `204`; legacy-коды ошибок в ответах НЕ восстанавливаются (старый воркер их не парсит семантически — проверить golden-тестом).
- **Golden-контракт:** до начала рефакторинга скопировать существующие feature-тесты desktop-API в `tests/Feature/BrowseHub/LegacyDesktopV1ContractTest.php` и перенаправить на compat-контроллер — ассерты **не меняются**; плюс RPC-кейсы `desktop:config`/`desktop:next` (формы из `control_rpc.rs` тестов L306-401).
- Каждый запрос инкрементирует `browsehub_legacy_v1_requests_total{route}` (гейт входа в PR 5.1).

### 5.4. [ROLLOUT][SECURITY] Nginx — точные блоки (порядок важен)
```nginx
# docker/host/nginx/agelto.conf (внешний периметр; upstream = http://127.0.0.1:8080, заголовки как в блоке /api/desktop/v1/ L56-68)
location ^~ /api/browsehub/v1/centrifugo/ { return 404; }           # ^~ — регэкспы ниже не перехватят
location ~ ^/api/browsehub/v1/tasks/[0-9a-f-]{36}/upload$ {
    client_max_body_size 260m;  proxy_request_buffering off;
    client_body_timeout 300s;   proxy_send_timeout 900s;  proxy_read_timeout 900s;
    proxy_pass http://127.0.0.1:8080;
    # proxy_http_version 1.1 + те же proxy_set_header / proxy_hide_header, что в L57-66
}
location /api/browsehub/v1/ {                                         # БЕЗ ^~: иначе regex /upload не сработает!
    client_max_body_size 2m;
    proxy_pass http://127.0.0.1:8080;
    # proxy_http_version 1.1 + те же proxy_set_header / proxy_hide_header, что в L57-66
}
# docker/nginx/default.conf (внутренний, FastCGI) — зеркально:
#   ^~ /api/browsehub/v1/centrifugo/ — НЕ закрывать (сюда ходит контейнер Centrifugo), но allow <docker subnet>; deny all;
#   regex /upload: client_max_body_size 260m; fastcgi_request_buffering off; fastcgi_read_timeout 900s;
```
- Проверка PHP-FPM: `post_max_size`/`upload_max_filesize` в пуле не препятствуют (маршрут без `ValidatePostSize`, тело читается из `php://input` потоком). Smoke: `curl -X POST --data-binary @250MiB.bin .../upload` -> не `413` от Nginx/PHP; `curl https://<public>/api/browsehub/v1/centrifugo/connect` -> `404`.

---

## 6. Чеклист верификации (CI Gates)

1. **Packman Gates (PHP):** `vendor/bin/packman gate` (все 16 гейтов: `ConfigCompositionGate`, `OwnershipGate`, `PackageDocsGate`, `AttributesArchitectureGate`, `ProviderSizeGate <= 80` и др.), `phpstan level: max` (с `axiomasoft/proxyma-filament` в `require-dev`), `php-api --check`, `error-codes --check`, `config-schema --check`.
2. **Zero-Peer Test (PHP):** `axiomasoft/browsehub-core` проходит все unit + PG17 тесты **без `axiomasoft/proxyma-core`** (`DirectProxyProvider` + `StaticConfigProxyProvider` + `FlysystemArtifactStorage`).
3. **Proxyma Bridge Test (`proxyma-core v1.1.0`):**
   - 0 импортов `Proxyma\Infrastructure\*` (`OwnershipGate`);
   - работа `ProxymaRouteAdapter` через реентрантный `CatalogAuthRunner` в Bearer-запросе без сессии пользователя;
   - `inspectRoutesHealth` работает внутри активных транзакций `bindProfile`/`reconcileBindings`/`claimNext` без `LogicException`;
   - batch `routesForEndpoints` в `BrowseHubCatalogExtension` (1 запрос без N+1);
   - реакция на 6 событий `Proxyma`: `Endpoint*`/`Route*` переводят `apply_status` в `pending_sync`/`pending_drain`, шлют `ControlOutbox::configurationChanged()`, а `desired_generation` меняется за счёт новых `route->revision`/`endpoint->revision`/`credentialVersion` (без инкремента `binding_revision`); `RouteProfileUpserted` запускает `reconcileBindingsForWorkstation`;
   - инвариант 1:1 `profile <-> route_ref` и защита от out-of-order stale ACK через `compareGenerations()`.
4. **Concurrency & Storage Tests:** тест `TaskLeaseGate::applyClaimFilter` (пауза `document` не вызывает FIFO starvation `listing_csv`/`detail_part`), тест `TaskLifecycleObserver::lockBeforeTask` + 2-фазный `MultipartArtifactStorage` (`CopyObject` + 8 KiB prefix guard ДО квоты), тест `onFailed()` сбрасывает `is_active = false`.
5. **Rust & MV3 Extension CI:** `cargo test --workspace`, `cargo clippy -- -D warnings`, `cargo check --target x86_64-pc-windows-gnu`, `node --test`, RAM-only Session-Broker test, `ChallengeDetector` test, и **Domain Leak Ban Gate:** `! grep -rnEi '\b(agelto|zakupki|eis|anubis|techaro|within\.website|44fz|reg_number|html_card|card\.mjs|prc_desktop)\b' worker/ packages/` -> **0 совпадений**!
   - **[CRITICAL][PACKMAN] Портативный `make leak-gate` (без зависимости от `rg`, т.к. `rg` может быть не установлен на хосте; работает через `python3` / `git ls-files`):**
     ```python
     # scripts/check-domain-leaks.py (вызывается из Makefile `leak-gate` и CI)
     # Сканирует git ls-files в worker/, packages/, .github/, README.md, AGENTS.md
     # (исключая Cargo.lock, target/, vendor/, node_modules/, packages/filament/resources/lang/ru/, tests/leak-gate/).
     # 1) Подстроки (re.IGNORECASE, без \b — ловят AGELTO_SYNC_TOKEN и prc_desktop_download_tasks):
     #    agelto|zakupki|anubis|techaro|within\.website|44-?fz|reg_?number|html_card|card\.mjs|prc_desktop|varnish|(?:^|[^a-z0-9])eis(?:[^a-z0-9]|$)
     # 2) Кириллица [\u0400-\u04FF] в worker/.
     # 3) Самотест на tests/leak-gate/positive.txt (содержит AGELTO_X, prc_desktop_tasks, EIS_CA) обязан дать ровно 3 совпадения!
     ```
6. **[CONCURRENCY] Обязательные PG17-тесты гонок (2 соединения, `pg_advisory_lock` как барьер):** (a) `reconcile` vs `markUploaded` на одной задаче -> 0 deadlock, ровно один победитель; (b) upload с устаревшим `X-BrowseHub-Lease-Attempt` -> `409 lease_superseded` + `cleanupStaged` вызван; (c) два параллельных `/upload` одной задачи -> второй `409 upload_in_progress`; (d) `multipart/complete` после экспирации+re-lease -> 409 + `abort`; (e) два параллельных ACK с разными generation -> применяется только текущая; (f) `claimNext` при `applyClaimFilter` не ставит row-lock на `prc_process_work` (проверка через `SELECT ... FOR UPDATE NOWAIT` из 2-го соединения); (g) `GC` не удаляет блоб активной связки; (h) вложенный `CatalogAuthRunner` + исключение внутри -> глубина сброшена, следующий вызов снова открывает контекст.
7. **[PACKMAN] Уточнения гейтов:** `ModuleLayoutGate` — корни `Panels`, `Plugins` (и любой вне стандартного списка packman) в `owns` (`packman.json` + `composer.json`), проверка `packman gate --only=ModuleLayoutGate`; `AttributesArchitectureGate` — `#[Api(since: '1.0')]` на ВСЕХ DTO/Enum из SPI-сигнатур (`StagedArtifact`, `StoredArtifact`, `CompletedMultipart`, `RouteDescriptor`, `UpstreamResolutionResult`, `ResolvedUpstreamProxy`, `ChallengeProfile`, `PayloadValidationResult`, `TaskCompletionEvent`, `TaskFailureEvent`, `EnqueueTaskRequest`, `EnqueueResult`, `DriverKind`, `OperationKind`, `TaskStatus`, `TransferMode`), `#[Spi(kind: SpiKind::Implement)]` на всех `Contracts/*`; `packman.json` `internal_ownership_groups: []` (filament и bridge потребляют core ТОЛЬКО через `#[Api]`/`#[Spi]`); `ConfigCompositionGate` — `ConfigChallengeProfileProvider` и все `*Options` получают массивы/DTO через DI; `ProviderSizeGate` — bridge SP делегирует 6 listener-ов + adapter + catalog extension в `Registrars/*`; Zero-Peer job: `composer update --working-dir=packages/core` (без path-repo `proxyma`) + `ZeroPeerTest`: `interface_exists('Proxyma\\Contracts\\Catalog\\CatalogQueries') === false`; bridge `composer.json`: `require-dev: axiomasoft/proxyma-filament` (phpstan) + `conflict` на несовместимые мажоры; `proxy_mode='provider'` без зарегистрированного моста -> doctor `browsehub.proxy_provider_bound = false` (не fatal на boot).

---

## 7. [CONCURRENCY][MECHANICAL] Транзакции, блокировки и fencing (ревью Opus — нормативно)

**Глобальные инварианты:**
- **I1 (lock order):** `prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs`. Любой путь, который под `bh_tasks FOR UPDATE` вызывает `TaskLifecycleObserver`, **сначала** вызывает `lockBeforeTask($task, ?$staged)` на снимке задачи, прочитанном **без** блокировки (поля для pre-lock — immutable: `id`, `consumer_*`).
- **I2 (fencing):** токен владения = (`assigned_workstation_id`, `attempts`). Каждая мутация воркера (`heartbeat`, `fail`, `upload`, `multipart/*`) несёт `X-BrowseHub-Lease-Attempt` и проверяется против `attempts`; несовпадение -> `409 lease_superseded`. `lease_until` — **не** fencing-токен (длинный upload может пережить lease; истечение фиксирует только reconcile, меняя `status`/`attempts` под той же блокировкой).
- **I3 (no I/O in tx):** внутри транзакций с `bh_tasks FOR UPDATE` запрещены HTTP/S3/расшифровка секретов (`SecretResolver`, `resolveUpstream`). Разрешены только SQL-чтения (`describeRoutes`, `inspectRoutesHealth`). Каждая такая транзакция начинается с `SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '10s'` (конфиг `LocksOptions`).
- **I4:** одна задача = одна транзакция в batch-путях (`reconcileOrphanedTasks`, `expireExhaustedLeasesLocked`) — никаких многострочных `FOR UPDATE` в одной транзакции.

### 7.1. `claimNext()` (2 фазы)
1. **Фаза A (вне транзакции):** аутентификация станции; загрузка binding по `profile_name`; `ProxyProvider::describeRoutes([$routeRef])` + health; если route unhealthy / `apply_status != 'applied'` / `applied_generation` из запроса `compareGenerations() < 0` к `desired_generation` -> `204` (или `{task:null}`) — набор условий 1:1 с текущей проверкой eligibility в `DesktopWorkstationSyncService`/`DesktopDownloadTaskRepository` (не расширять и не ослаблять).
2. **Фаза B (транзакция, I3-таймауты):**
```sql
WITH candidate AS (
  SELECT t.id FROM bh_tasks t
  WHERE t.status = 'pending'
    AND t.route_pool_key = :pool
    AND t.operation_kind = ANY(:allowed_operations)
    AND (t.namespace IS NULL OR t.namespace = :binding_namespace)
    /* TaskLeaseGate::applyClaimFilter($query, 't') — ТОЛЬКО EXISTS/NOT EXISTS */
  ORDER BY t.created_at, t.id
  LIMIT 1
  FOR UPDATE OF t SKIP LOCKED
)
UPDATE bh_tasks t SET status = 'leased', attempts = t.attempts + 1,
       assigned_workstation_id = :ws, assigned_profile_name = :profile,
       lease_until = now() + make_interval(secs => :lease_seconds), last_heartbeat_at = now(), updated_at = now()
FROM candidate WHERE t.id = candidate.id
RETURNING t.*;
```
   Затем `TaskLeaseGate::isClaimableLocked($task)`; `false` -> `ROLLBACK` и повтор фазы B не более `TasksOptions::$claimRetries` (=3) раз, иначе `204`. `lease_seconds` клампится в `[60, TasksOptions::$maxLeaseSeconds]`. Ответ `lease_attempt = attempts`.

### 7.2. `upload` (streaming, 1-фазный HTTP, 2-фазное хранилище)
1. Вне tx: auth; `SELECT` задачи без блокировки; fencing I2 + `status='leased'` -> иначе `409`.
2. `pg_try_advisory_lock(hashtextextended(LocksOptions::$uploadPrefix || :task_id, 0))` (**сессионный**, не `_xact_`) -> `false` => `409 upload_in_progress`. Требование: соединение без transaction-pooling (PgBouncer `session` или прямое).
3. `ArtifactStorage::stageStream(...)` — SHA-256 + счётчик байт (`> max_bytes` -> `413 payload_too_large`, `!= X-Content-SHA256` -> `422 sha256_mismatch`) + `PayloadValidator` по первым 8 KiB **до** резерва квоты.
4. Транзакция (I3): `lockBeforeTask($task, $staged)` -> `SELECT * FROM bh_tasks WHERE id = :id FOR UPDATE` -> повтор I2 + `status='leased'` -> `commitLocked()` -> `UPDATE ... SET status='uploaded', artifact_* , bytes_transferred, transport_tier` -> `onUploaded()` -> `COMMIT`.
5. `finally`: если не закоммичено — `cleanupStaged($staged)` (идемпотентно: удалить объект + освободить резерв квоты); `pg_advisory_unlock(...)`.

### 7.3. `multipart/start|complete`
- `start`: I2; ключ staging `staging/{task_id}/{attempts}/{uuid}`; `multipart_upload = {"upload_id","key","attempt","part_size"}` пишется `UPDATE ... WHERE id=:id AND attempts=:attempt AND status='leased'` (0 строк -> `409` + `abort`).
- `complete`: шаги 2 и 4–5 из §7.2, где шаг 3 = `completeStaging()` -> `readPrefix($completed, 8192)` (`IfMatch => $etag`) -> `PayloadValidator` -> `promoteStaged()` (`CopyObject`, `CopySourceIfMatch => $etag`, резерв квоты); `attempt` из `multipart_upload` обязан совпасть с заголовком.
- **Страховка от сирот:** S3 lifecycle на префикс `staging/`: `AbortIncompleteMultipartUpload.DaysAfterInitiation = 1` + `Expiration.Days = 2`; `ArtifactGcRepository` префикс `staging/` не трогает.

### 7.4. `heartbeat`, `fail`, `reconcile`, `ack`
```sql
-- heartbeat: одна команда, без observer, без pre-lock
UPDATE bh_tasks SET lease_until = now() + make_interval(secs => :lease_seconds), last_heartbeat_at = now(),
       bytes_transferred = GREATEST(COALESCE(bytes_transferred, 0), :bytes), updated_at = now()
WHERE id = :id AND status = 'leased' AND assigned_workstation_id = :ws AND attempts = :attempt
RETURNING lease_until;            -- 0 строк -> 409 lease_superseded
```
- `fail`: tx { `lockBeforeTask($task, null)` -> `FOR UPDATE` -> I2 -> retry-семантика 1:1 из `DesktopDownloadTaskRepository::markFailed()` -> при переходе в терминальный `failed` — `onFailed()` }; после COMMIT — `MultipartArtifactStorage::abort()` если `multipart_upload IS NOT NULL` (best-effort).
- `reconcile`/`expire`: кандидаты `SELECT id FROM bh_tasks WHERE status='leased' AND lease_until < now() - make_interval(secs => :grace)` (**без** блокировки, `grace = TasksOptions::$leaseGraceSeconds = 30`), затем **по одной** задаче: tx { `lockBeforeTask($task, null)` -> `SELECT ... FOR UPDATE SKIP LOCKED` (пропуск = занята upload-ом) -> перепроверка условия -> `pending` (attempts < max) или `failed` + `onFailed()` }. После COMMIT — `abort` multipart.
- `ack`: tx { `SELECT ... FROM bh_profile_bindings WHERE workstation_id=:ws AND profile_name=:p FOR UPDATE` -> принять, только если `incoming.desired_generation == row.desired_generation`; `compareGenerations(incoming, row) < 0` -> stale, не считать в `updated`; `> 0` -> лог `generation_from_future`, игнор }.

### 7.5. `desired_generation` — точная семантика
- Разбор: `/^b(\d+):r(\d+):e(\d+):c(\d+)(?::([a-z0-9_-]+))?$/` для новых значений; для legacy-строк допускается общий шаблон `/^b\d+(?::[a-z0-9_-]+)*$/` с недостающими компонентами = 0. Сравнение — лексикографически по (`b`,`r`,`e`,`c`) как `int`; `reason` не участвует.
- **Инвариант монотонности:** любая смена `route_ref` у binding обязана инкрементировать `binding_revision` (иначе переход на маршрут с меньшими `r/e/c` будет отброшен как stale). `StaticConfigProxyProvider`: `revision`/`endpoint_revision`/`credential_version` — обязательные монотонные int в конфиге (`config-schema --check`).

### 7.6. `CatalogAuthRunner` (реентрантность и долгоживущие процессы)
```php
final class AgeltoCatalogAuthRunner implements CatalogAuthRunner
{
    private int $depth = 0;

    public function runWithCatalogReadAccess(\Closure $callback): mixed
    {
        if ($this->depth > 0) {
            return $callback();                    // реентрантно: без повторного begin()
        }
        // если уже активен ДРУГОЙ maintenance-контекст без нужных abilities -> LogicException (не молча)
        $this->depth++;
        $scope = $this->context->begin(ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ);
        try {
            return $callback();
        } finally {
            $scope->end();                          // фактический API end/close — по proxyma-core
            $this->depth--;
        }
    }
}
```
Регистрация `$app->scoped(CatalogAuthRunner::class, ...)` — сброс между запросами Octane/queue-jobs.

### 7.7. Proxyma-события
`SyncBrowserProfileOnCatalogMutation` реализует `ShouldHandleEventsAfterCommit` (читает закоммиченные revisions, не удлиняет транзакции proxyma, нет цикла `pxm_* <-> bh_profile_bindings`). Потеря события при падении между COMMIT и listener закрывается планировщиком `browsehub:reconcile-bindings` (каждые 5 мин, идемпотентен — generation вычисляется из revisions).

---

## 8. [SECURITY] ChallengeProfile, SSRF, cookies, токены

### 8.1. ChallengeProfile v1 и ReDoS
- `schema_version: 1`; типы маркеров (enum в `config.schema.json`): `substring_ci` (`value`), `title_regex` (`value`), `cookie_required` (`value` = префикс имени куки; срабатывает при её **отсутствии** после навигации), `header_ci` (`name`, `value` — подстрока), `status_in` (`values: list<int>`). Неизвестный тип: сервер — ошибка валидации; воркер/расширение — маркер игнорируется + warn (forward-compat). Лимиты: ≤ 32 маркера на список, `value` ≤ 256 символов, `body_prefix_bytes` ∈ [512, 65536].
- **ReDoS:** Rust — `regex::RegexBuilder::new(p).case_insensitive(true).size_limit(256 * 1024).dfa_size_limit(256 * 1024)` (линейное время). JS `RegExp` и PHP PCRE — backtracking, поэтому `ChallengeProfileValidator` (PHP, при компиляции `ChallengeProfilesOptions` и в `config-schema --check`) допускает только подмножество: длина ≤ 128; запрещены обратные ссылки `\1-\9`, `\k<`, lookaround `(?=`, `(?!`, `(?<=`, `(?<!`, **квантификаторы после группы** (`/\)[*+?{]/`) и вложенные квантификаторы; флаги задаются не в паттерне. Вход для `title_regex` — текст `<title>` из префикса, обрезанный до 256 символов.
- Семантика (одинакова в Rust/JS/PHP): `substring_ci` — сравнение после Unicode lowercase обеих сторон (`value` нормализуется сервером при компиляции); HTML-признак = после BOM/пробелов префикс начинается с `<!doctype html` или `<html` (ci) ИЛИ `content-type` `text/html`. Приоритет вердиктов: `EmptyBody` -> `ChallengeRequired` -> `UpstreamErrorPage` -> `UnexpectedHtml` (только при `allow_html=false` и `disallow_html_when_binary`) -> `Ok`. Коды: `upstream_empty_body`, `challenge_blocked`, `upstream_error_page`, `challenge_or_html_payload`.
- Conformance: `worker/tests/fixtures/challenge-vectors.json` (`[{profile, status, headers, content_type, prefix_b64, allow_html, expected_verdict}]`) обязаны проходить `challenge_detector.rs`, `extension-download-utils.test.mjs` и PHP `ChallengeProfileConformanceTest` (тот же файл через относительный путь монорепо).

### 8.2. `cookie_sync_domains` (эксфильтрация кук)
- Сервер: каждый домен — `^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$`, ≥ 2 меток, не IP, не из `ChallengeProfilesOptions::$forbiddenCookieSuffixes` (дефолт: публичные зоны 1–2 уровня, напр. `com`, `ru`, `gov.ru`, `co.uk`), ≤ 16 штук.
- Воркер: если задан `BROWSEHUB_COOKIE_SYNC_ALLOWLIST` (через `,`) — используется пересечение; иначе принимается серверный список. Расширение: `host_permissions` задаются **на сборке** (`--host-permissions-json`), запрет `<all_urls>` в release-сборке (`pack-extension.sh` падает) — реальный барьер браузера.

### 8.3. SSRF и loopback
- `target_url`/`referer_url`: только `https`/`http`; хост не IP-литерал из `127.0.0.0/8`, `10/8`, `172.16/12`, `192.168/16`, `169.254/16`, `::1`, `fc00::/7`, `fe80::/10`, не `localhost` — проверка в `TaskQueueService::enqueue()` (422) **и** в воркере перед каждым запросом/редиректом после DNS-резолва (критично: на станции слушают loopback-сервисы `mv3_loopback`/native host). Обход только `BROWSEHUB_ALLOW_PRIVATE_TARGETS=1` (dev).
- Редиректы: хост ∈ `allowed_redirect_hosts` (точное lowercase-совпадение, без wildcard, IDN -> punycode), ≤ 10 хопов, даунгрейд `https -> http` запрещён.

### 8.4. Токены и секреты
- `token_hash = hex(sha256(token))`, lookup по хешу + `hash_equals`; `enabled=false` -> `403 workstation_disabled`; ротация `browsehub:workstation --rotate-token`. Ответы `/config` и RPC `browsehub:config` (содержат `proxy.password`): `Cache-Control: no-store`, тело не логируется; Rust держит креды в `Zeroizing`.

---

## 9. [MECHANICAL][ROLLOUT] Rust-ядро, env-совместимость и миграция станций

### 9.1. `browsehub_core::env` (единственная точка чтения окружения)
```rust
pub trait EnvSource: Send + Sync { fn get(&self, key: &str) -> Option<String>; }
pub fn set_source(src: Box<dyn EnvSource>) -> Result<(), Box<dyn EnvSource>>; // OnceLock; дефолт = std::env
/// BROWSEHUB_{suffix}; если нет и BROWSEHUB_COMPAT_ENV_PREFIX = P (^[A-Z][A-Z0-9]{1,15}$) — {P}_{suffix} + однократный warn "deprecated env".
pub fn var(suffix: &str) -> Option<String>;
```
- CI-проверка (портативная, `git grep`): `! git grep -nE 'std::env::var|env::var_os' -- 'worker/crates/browsehub-core/src' ':!worker/crates/browsehub-core/src/env.rs'` -> 0 (`LOCALAPPDATA`/`XDG_*` только внутри `env.rs` через `env::platform_dir()`).
- Протокольные DTO (`protocol.rs`): **без** `#[serde(deny_unknown_fields)]` (аддитивные поля сервера не ломают старые воркеры); запросы несут `User-Agent: browsehub-worker/<semver>` и `X-BrowseHub-Protocol: 1`; сервер на неподдерживаемую версию — `426 protocol_unsupported`.

### 9.2. Таблица env-маппинга для станций `agelto` (задаёт инсталлятор `agelto`, НЕ код `browsehub`)
| Legacy (сейчас в коде) | Новое | Примечание |
| :--- | :--- | :--- |
| `AGELTO_SYNC_URL` | `BROWSEHUB_SYNC_URL` | только origin; путь `/api/browsehub/v1` добавляет воркер (legacy-путь отрезать) |
| `AGELTO_SYNC_TOKEN` | `BROWSEHUB_SYNC_TOKEN` | Linux; Windows — DPAPI-файл (ниже) |
| `AGELTO_SYNC_CENTRIFUGO`, `AGELTO_SYNC_S3_MULTIPART` | `BROWSEHUB_SYNC_CENTRIFUGO`, `BROWSEHUB_SYNC_S3_MULTIPART` | 1:1 |
| `AGELTO_DAEMON_SOCK` | `BROWSEHUB_DAEMON_SOCK` | Windows pipe: `BROWSEHUB_PIPE_PREFIX` = прежний префикс до PR 5.1 |
| `AGELTO_BROWSER_DRIVER`, `AGELTO_CHROMIUM_BIN`, `AGELTO_CDP_MAX_CONCURRENCY`, `AGELTO_SESSION_BROKER_MODE` | `BROWSEHUB_*` с тем же суффиксом | 1:1 |
| `AGELTO_TRUSTED_CA_PEM` **+** `AGELTO_EIS_CA_PEM` | `BROWSEHUB_TRUSTED_CA_PEM` | инсталлятор склеивает оба PEM в `~/.config/browsehub/trusted-ca.pem` (суффикс `EIS_*` нельзя маппить через compat-prefix) |
| `AGELTO_UPSTREAM_PROXY_CA_PEM` | `BROWSEHUB_UPSTREAM_PROXY_CA_PEM` | 1:1 |
| `AGELTO_NATIVE_DB`, `AGELTO_NATIVE_PROFILE` | `BROWSEHUB_NATIVE_DB`, `BROWSEHUB_NATIVE_PROFILE` | 1:1 |
| — | `BROWSEHUB_STATE_DIR` = legacy state dir (`%LOCALAPPDATA%\agelto\desktop` / Linux-аналог) | **профили, user-data-dir и токен остаются на месте** (иначе все профили стартуют «пустыми» — потеря сессий/кук/установленного расширения) |
| — | `BROWSEHUB_NATIVE_HOST_ALIASES=ru.agelto.desktop` | старое расширение 1.2.x продолжает звать прежнее имя -> тот же бинарник |
| — | `BROWSEHUB_LEGACY_JOBS_SUBDIRS=agelto-jobs` | старое расширение кладёт файлы в `agelto-jobs/{id}.bin`; воркер ищет `browsehub-jobs/` затем alias-каталоги; путь канонизируется и обязан лежать внутри downloads-dir, имя строго `{uuid}.bin` |
| — | `BROWSEHUB_DPAPI_LEGACY_HEADER=AGELTO_DPAPI_V1`, `BROWSEHUB_DPAPI_LEGACY_ENTROPY=Agelto desktop-worker v1` | см. ниже |

- Промежуточно допустим `BROWSEHUB_COMPAT_ENV_PREFIX=AGELTO` вместо поимённого маппинга для 1:1-строк (кроме CA-склейки). systemd: `install-systemd-user.sh` пишет `~/.config/browsehub/worker.env`; `agelto-desktop-worker` генерирует его из старого env-файла один раз.

**Windows DPAPI — автомиграция токена без `store-token`:**
1. Читать `{STATE_DIR}/<token file>`; заголовок `BROWSEHUB_DPAPI_V1\0` -> `CryptUnprotectData(entropy = b"browsehub-worker token v1")`.
2. Иначе, если заданы оба `BROWSEHUB_DPAPI_LEGACY_*` и файл начинается с `{LEGACY_HEADER}\0` -> расшифровать с `LEGACY_ENTROPY` (байты UTF-8 env), проверить `valid_token` (64 hex), **перешифровать** новым header+entropy, атомарно записать (`tmp` + `MoveFileExW(MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH)`), лог `token_migrated`. Legacy-байты не сохраняются отдельно (файл перезаписан).
3. Иначе -> ошибка `token_unreadable` (doctor: `token_decrypt_ok=false`, подсказка `store-token`).
- Тест `windows_control.rs`: roundtrip с тестовыми `b"LEGACY_DPAPI_V1\0"` / `b"legacy entropy"` (0 доменных литералов) + повторный запуск = no-op.

**SQLite state (точные колонки сверены по `src/main.rs:201-247` + `src/profiles.rs:44`):** новый файл `{STATE_DIR}/worker.sqlite` (`bh_local_profiles`, `bh_local_profile_proxies`, `bh_local_tasks`); если файла нет и задан `BROWSEHUB_LEGACY_STATE_DB` — однократный импорт через `ATTACH '<path>?mode=ro' AS legacy` (3 legacy-таблицы `desktop_events`, `desktop_result_files`, `desktop_capture_provenance` НЕ импортируются!), затем `PRAGMA user_version = 1`:
- `legacy.desktop_profiles(name TEXT PK, session TEXT, seen INTEGER[, extension_version TEXT])` -> проверить наличие `extension_version` через `PRAGMA legacy.table_info(desktop_profiles)` (добавлялась лениво в `profiles.rs:44`!) -> `bh_local_profiles(name, session, seen, extension_version)`.
- `legacy.desktop_profile_proxies(profile TEXT PK, workstation_id, route_id, desired_generation, applied_generation, apply_status, apply_error, mode, scheme, host, port, credential_version, force_revoke, updated_at, applied_at)` -> `bh_local_profile_proxies(..., route_ref = route_id, ...)`.
- `legacy.desktop_download_tasks(job_id TEXT PK, profile, source_url, status, staging_path, sha256, size_bytes, filename, content_type, transport_tier, updated_at)` -> `bh_local_tasks` (только незавершённые/актуальные строки). Исходный файл не изменяется. Desired-состояние и так восстанавливается из `/config`.

**Native host:** воркер регистрирует манифест для `[native_host_name] + aliases` (Linux: `~/.config/{yandex-browser,chromium}/NativeMessagingHosts/<name>.json`; Windows: 2 ключа реестра × имена) с `allowed_origins: ["chrome-extension://<extension_id>/"]`; `extension_id` неизменен (тот же `.pem`). Doctor: `profile_native_hosts_ok` проверяет все имена.

### 9.3. Граница `browsehub-core` / `browsehub-worker` (переиспользуемость)
- `browsehub-core`: только библиотека — драйверы, Session-Broker, ingest/multipart, control RPC-клиент, профили, state DB, `ChallengeDetector`, `env`; 0 `clap`, 0 `std::process::exit`, 0 `println!` (только `tracing`); ошибки — `thiserror`-типы. Cargo features: `cdp` (default), `yandex-mv3` (default), `session-broker` (default), `windows-dpapi` (cfg windows). `publish = false` до стабилизации API.
- `browsehub-worker`: CLI (13 команд) + `daemon.rs`-оркестратор. RPC-namespace (`browsehub`) — параметр конструктора `ControlRpc::new(ns: &str, ...)`, не константа.
- Проверки CI: `cargo check -p browsehub-core --no-default-features`, `cargo test --workspace`, `cargo clippy --workspace --all-targets -- -D warnings`, `cargo check --target x86_64-pc-windows-gnu -p browsehub-worker`.
