# 04. `agelto` — Интеграция пакетов, расширение таблиц и пошаговый план исполнения

Этот документ описывает **сторону хост-приложения `/home/vostrikov/projects/agelto/agelto`**:
1. Что остаётся и как выглядит целевая структура тонкого доменного приложения `agelto`.
2. Точная схема расширения базовых таблиц `proxyma` (`pxm_*`), `controllm` (`llm_*`) и `browsehub` (`bh_*`) **без изменения миграций пакетов**.
3. Механическое переключение всех 240 LLM-потребителей, 18 BrowseHub-потребителей, Nginx, Centrifugo, исторических миграций и архитектурных тестов.
4. Полный **10-файловый чеклист** регистрации приватных пакетов в `agelto` (с учётом всех правил `vendor_manifest.py`, `vendor-contract.sh` и `ci-contract.sh`).
5. Последовательный пошаговый план PR-ов (Фазы 0–5) с командами проверки и совместимостью с `ToDo/3`, `ToDo/8`, `ToDo/9`, `ToDo/10`.

---

## 1. Целевая структура `agelto` после выделения пакетов

```text
/home/vostrikov/projects/agelto/agelto/
├── bootstrap/providers.php                       # + ControLlmServiceProvider, + BrowseHubServiceProvider
├── app/
│   ├── Providers/
│   │   ├── AppServiceProvider.php                # ОЧИЩЕН от LLM-биндингов (переехали в ControLlmServiceProvider)
│   │   ├── ProxymaServiceProvider.php            # ОЧИЩЕН от SyncBrowserProfileOnCatalogMutation & AgeltoCatalogExtension; читает config('controllm.agenthub.*')
│   │   ├── ControLlmServiceProvider.php          # НОВЫЙ: регистрирует AgeltoControLlmPlugin + ControLlmProxymaBridge + адаптеры
│   │   ├── BrowseHubServiceProvider.php          # НОВЫЙ: регистрирует AgeltoBrowseHubPlugin + BrowseHubProxymaBridge + адаптеры
│   │   └── Filament/AdminPanelProvider.php       # AzGuardPlugin, ProxymaPlugin, ControLlmPlugin, BrowseHubPlugin
│   ├── Services/Procurement/
│   │   ├── Proxyma/                              # УДАЛЕНЫ DesktopWorkstationSyncService, SyncBrowserProfileOnCatalogMutation, AgeltoCatalogExtension; ProxymaMaintenanceContext сделан реентрантным + добавлен BROWSEHUB_CATALOG_READ!
│   │   ├── ControLlm/                            # НОВЫЙ тонкий слой адаптеров Agelto -> ControLlm
│   │   │   ├── AgeltoControLlmPlugin.php         # ExtensionPlugin (id: agelto.controllm, requires: ['axiomasoft.controllm'])
│   │   │   ├── Rules/{WholePdfGeminiRule,TerraSingleReuseScoringRule,ScreeningFallbackExemptionRule,AgeltoPurposeAliasResolver}.php
│   │   │   ├── Settings/SpatieLlmRoutingSettingsAdapter.php
│   │   │   ├── Billing/AgeltoSpendScopeResolver.php
│   │   │   ├── Prompts/ParsingDictionaryPromptContextProvider.php
│   │   │   ├── Security/AgeltoControLlmAuthorizer.php
│   │   │   └── Filament/{AgeltoPromptScopePresentation,GoldenEvalGateFilamentExtension}.php
│   │   ├── BrowseHub/                            # НОВЫЙ тонкий слой адаптеров Agelto -> BrowseHub
│   │   │   ├── AgeltoBrowseHubPlugin.php         # ExtensionPlugin (id: agelto.browsehub, requires: ['axiomasoft.browsehub'])
│   │   │   ├── AgeltoBlobArtifactStorage.php     # реализует 2-фазный ArtifactStorage + MultipartArtifactStorage поверх BlobStore + StorageCapacityRepository + ArtifactGarbageCollector
│   │   │   ├── AgeltoPayloadValidator.php        # реализует PayloadValidator поверх PlatformChallengeResolver + MimeDetector
│   │   │   ├── AgeltoProcessCoreTaskGate.php     # реализует TaskLeaseGate (SQL CTE applyClaimFilter по prc_control_scopes & prc_process_work!)
│   │   │   ├── AgeltoProcessCoreTaskObserver.php # реализует TaskLifecycleObserver (lockBeforeTask -> onUploaded -> onFailed[is_active=false] -> onConsumed)
│   │   │   ├── EisRedirectHostsResolver.php      # реализует AllowedHostsResolver (zakupki.gov.ru -> filestore/epz/storage)
│   │   │   ├── PlatformChallengeProfileProvider.php
│   │   │   ├── AgeltoCatalogAuthRunner.php       # реализует реентрантный CatalogAuthRunner (ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ!)
│   │   │   └── Security/AgeltoBrowseHubAuthorizer.php
│   │   ├── Extraction/                           # ОСТАЁТСЯ: Process Core стадии, AnalysisCallCoordinator, AnalysisProviderSendGate (обёрнут вокруг ProxymaSendGate, использует $outcome->transportAttachment!), AnalysisProviderRecoveryResolver, AgentHubAsyncGeneration, AgentHubProcessWake, ProcessLlmIncidentGateway, AttachedEstimateContract, Overlay/EstimatePatchOverlayService
│   │   ├── Acquisition/Listing/DesktopBrowserListingTransport.php # поверх BrowseHub\Application\Tasks\TaskQueueService + prc_browsehub_task_links
│   │   └── Analyzers/, Prepare/, Screening/, Process/, Document/, Estimate/, Platform/, Tuning/
│   ├── Http/Controllers/Procurement/LegacyDesktopV1CompatibilityController.php # ВРЕМЕННЫЙ (только PR 4.3 -> удаляется в PR 5.1)
│   ├── Models/Procurement/Ai/                    # PromptSuggestion + ParsingDictionary, ParsingDictionaryEntry
│   ├── Enums/Procurement/Ai/                     # AiDocumentType + CoreLlmPurpose, CorePromptStep, TaskPurpose
│   ├── Filament/                                 # УДАЛЕНЫ 42 LLM-ресурса и 5 DesktopWorkstations; ОСТАЮТСЯ доменные ресурсы и FinalPromptPage
│   └── Doctor/Diagnostics/PrivatePackagesArePinned.php # ОБНОВЛЁН: + controllm, + browsehub
├── config/
│   ├── proxyma.php
│   ├── controllm.php                             # НОВЫЙ: table_prefix='llm_', agenthub, wire, logging
│   ├── browsehub.php                             # НОВЫЙ: table_prefix='bh_', routes, s3_multipart, centrifugo
│   └── llm.php                                   # УПРОЩЁН: estimate_accounts, estimate_models, doc_kit_binary, AGENTHUB_ATTACH_REFERENCE_BUNDLE
├── resources/
│   ├── estimates/ai/{dictionaries/*.json,prompts/**,skills/estimate-audit-rules/SKILL.md}
│   ├── tech_specs/ai/prompts/**
│   └── ai/{prompts/**,schemas/agelto_*.json}
├── tools/
│   └── estimates-kit/                            # БЫВШИЙ tools/doc-kit (облегчённый: detect-template/cues/track + validate-estimate на rust_decimal)
│   # УДАЛЕНО: tools/desktop-worker/ (переехал в /home/vostrikov/projects/packages/browsehub/worker)
├── docker/
│   ├── private-vendors.lock.json                 # ОБНОВЛЁН (version: 2): proxyma 1.1.0 + controllm 1.0.0 + browsehub 1.0.0
│   ├── scripts/vendor_manifest.py                # ОБНОВЛЁН: CATALOGUE + self.version check
│   ├── php/Dockerfile                            # ОБНОВЛЁН (L143-152,169): --exclude и явный COPY для controllm/browsehub!
│   ├── compose.core-test.yml                     # ОБНОВЛЁН (L75-77): RO mounts runtime-inputs/{controllm,browsehub}!
│   ├── compose.desktop-control*.yml              # ОБНОВЛЁН (L36-37,44): монтирует ./docker/browsehub/centrifugo.json!
│   ├── browsehub/centrifugo.json                 # НОВЫЙ (перенесён ДО удаления tools/desktop-worker/!)
│   ├── agenthub/{agenthub.agelto.toml,docker-compose.local.yml} # НОВЫЙ: zip_profile .gsfx + pack agelto-estimates-kit
│   ├── host/nginx/agelto.conf                    # ОБНОВЛЁН: + /api/browsehub/v1/{centrifugo/ -> 404, tasks/*/upload -> 260m}!
│   ├── nginx/default.conf                        # ОБНОВЛЁН: + /api/browsehub/v1/tasks/*/upload (fastcgi_request_buffering off)!
│   └── tests/vendor-contract.sh                  # ОБНОВЛЁН: списки вендоров
├── .github/actions/setup-vendors/action.yml      # ОБНОВЛЁН: path + persist-credentials: false для controllm & browsehub!
└── local/vendors/{azguard,packman,proxyma,controllm,browsehub}/
```

---

## 2. Матрица расширения базовых таблиц пакетов в `agelto` (Zero Core Table Forking)

| Пакет и базовые таблицы | Механизм расширения в `agelto` | Конкретная реализация в `agelto` |
| :--- | :--- | :--- |
| **`proxyma`**<br>`pxm_*` (31 табл.) | 1. Внешняя таблица-связка (0 кросс-FK)<br>2. `Packman\Panels` (`PanelProvider`)<br>3. `CatalogExtension` | • **`prc_proxyma_target_links`** (`source_target_id -> prc_source_targets`, `target_id` opaque uuid)<br>• 5 панелей `agelto.{acquisition,document,reference,provider,notification}`<br>• `BrowseHubCatalogExtension` (из `browsehub-proxyma-bridge`) |
| **`controllm`**<br>`llm_*` (17 табл.) | 1. Внешние таблицы-связки + Layer 1/Layer 2<br>2. Версионируемый JSONB (`criteria`, `context_json`, `provider_state`)<br>3. Непрозрачный `spend_scope_key` (`'doc_ver:<id>'`)<br>4. Packman-слоты + хост-таблицы | • **`prc_analysis_llm_requests`** (собственный триггер `prc_analysis_llm_identity_guard()`)<br>• **`prc_analysis_document_results`** (Layer 1 immutable) + планируемая **`prc_estimate_patches`** (Layer 2 RFC 6902 Overlay из `ToDo/8`)<br>• **`prc_ai_prompt_suggestions`** (FK `llm_call_id -> llm_provider_calls`)<br>• `llm_routing_policies.criteria jsonb` (`{min_pages, max_pages, requires_raw_pdf_vision}`)<br>• `llm_parsing_dictionaries*` остаются в `agelto` + `ParsingDictionaryPromptContextProvider` |
| **`browsehub`**<br>`bh_*` (4 табл.) | 1. Внешняя таблица-связка<br>2. `consumer_key` / `consumer_ref` / `artifact_ref` + `context_payload jsonb`<br>3. `ChallengeProfile` + Packman-слоты | • **`prc_browsehub_task_links`** (`task_id PK`, `work_id`, `document_id`, `uploaded_blob_id`, `task_kind`, `is_active` сбрасывается в `onConsumed` И `onFailed`!)<br>• `bh_tasks.consumer_key` = `'agelto:{document,listing_csv,detail_part}'`<br>• `PlatformChallengeProfileProvider` поставляет профиль `'eis'` из `config/platforms/eis.php` |
| **`agenthub`**<br>*(своя PG БД)* | 1. `[[ingest.zip_profiles]]`<br>2. `[capability_packs.agelto-estimates-kit]` (RO bind)<br>3. `estimate-audit-rules/SKILL.md` (`tenant-skills` или `extra_skills[]`)<br>4. `[validators.agelto_estimate_v3]` (`external_command` в `bwrap --unshare-net`) | • `.gsfx` через `zip_profile = "agelto_gsfx"` (0 правок в Rust `agenthub`)<br>• `agelto-estimates-kit` монтируется RO в `/opt/packs/agelto-estimates-kit`<br>• Multi-slice срезка PDF > 120 стр., `allowEmpty: true` на слайсах + финальная арифметика после `mergeSlices()` полностью остаются в `agelto` |

---

## 3. Полный 10-файловый чеклист регистрации приватных вендоров в `agelto`

Проверено по `vendor_manifest.py`, `PrivatePackagesArePinned.php`, `vendor-contract.sh` и `ci-contract.sh`!
**Обязательное предусловие до PR 3.3 / PR 4.3:** создать GitHub-репозитории `https://github.com/axiomasoft/controllm` и `https://github.com/axiomasoft/browsehub` + RO deploy-ключи `github-controllm` и `github-browsehub` (`docker/scripts/deploy-repositories.sh:239-240`).

Обновить синхронно **все 10 файлов**:
1. **`docker/scripts/vendor_manifest.py`** — добавить `'controllm'` и `'browsehub'` в `CATALOGUE` (`packages/{core,filament,proxyma-bridge}`); расширить проверку `self.version` (`L139-141`) на их `filament` и `proxyma-bridge`.
2. **`app/Doctor/Diagnostics/PrivatePackagesArePinned.php`** — добавить те же записи в `Catalogue`.
3. **`docker/private-vendors.lock.json`** (schema `version: 2`) — 40-символьные SHA коммитов и единый semver внутри каждого репо (`proxyma: 1.1.0`, `controllm: 1.0.0`, `browsehub: 1.0.0`).
4. **`composer.json`** — **ЯВНЫЕ по-пакетные `type: path` записи** (wildcard `packages/*` запрещён `vendor_manifest.py:200-207`!) с `"symlink": false, "reference": "config"`, точный semver `"1.0.0"` (НЕ `"^1.0"`) в `require`, и все 6 новых пакетов в `extra.laravel.dont-discover`.
5. **`docker/php/Dockerfile`** (`L143-152, 169`) — добавить `--exclude=local/vendors/{controllm,browsehub}` в обе стадии (`dependencies` и `application`) и явные `COPY local/vendors/{controllm,browsehub}/packages/{core,filament,proxyma-bridge}` (иначе `.git` утечёт в образ и завалит `vendor-contract.sh:38`!).
6. **`.github/actions/setup-vendors/action.yml`** (`L16-40`) — добавить checkout-шаги с `path: local/vendors/{controllm,browsehub}` и `persist-credentials: false` (проверяется `docker/tests/ci-contract.sh:57-61`!).
7. **`docker/compose.core-test.yml`** (`L75-77`) — добавить RO mounts `./tests/process-core/runtime-inputs/{controllm,browsehub}:/var/www/html/local/vendors/...:ro`.
8. **`docker/tests/vendor-contract.sh`** (`L11,23,35-48`) — добавить `controllm` и `browsehub` в проверки `.gitignore`, `Dockerfile` и image-контракта.
9. **`tests/Feature/Health/PrivatePackagesArePinnedTest.php`** (`L21-28,86-89`) — обновить `GIT_CONFIG_COUNT` (`3 -> 5`), `GIT_CONFIG_VALUE_*` и `$directories`.
10. **`.gitignore`** — добавить правила игнорирования для `local/vendors/{controllm,browsehub}/*`.

Проверка: `make vendor:sync && make vendor:check && bash docker/tests/vendor-contract.sh && bash docker/tests/ci-contract.sh && php artisan doctor`.

---

## 4. Механическое переключение потребителей, миграций, Nginx и тестов в `agelto`

### 4.1. 240 LLM-потребителей
1. **Класс A (226 файлов — автоматическая смена `use`-импортов через Rector `NamespaceRenameRector`):**
   - `App\Models\Llm\{Provider,LlmModel,LlmAccount,LlmAccountQuotaSnapshot,ExecutionTarget,LlmRoutingPolicy,LlmCall,Prompt}` -> `ControLlm\Infrastructure\Eloquent\*`
   - `App\Repositories\Llm\*` (кроме `ParsingDictionaryRepository`) -> `ControLlm\Infrastructure\Repositories\*`
   - `App\Services\Llm\{Execution,Routing,Providers,AgentHub,Billing,Cache,Schema,Validation}\*` -> `ControLlm\Application\*`
   - `App\Services\Llm\Contracts\*` -> `ControLlm\Contracts\*`
   - `App\Dto\Llm\*` -> `ControLlm\Domain\Dto\*`
   - `App\Enums\Llm\*` (13 enums -> `ControLlm\Domain\Enums\*`; 3 интерфейса `DocumentScope`/`LlmPurpose`/`PromptStep` -> `ControLlm\Contracts\Prompts\*`; 3 доменных `CoreLlmPurpose`/`CorePromptStep`/`TaskPurpose` -> `App\Enums\Procurement\Ai\*`)
   - `App\Exceptions\Llm\*` -> `ControLlm\Errors\*`
   - `App\Actions\Llm\*` -> `ControLlm\Application\Actions\*`
   - `App\Attributes\Ai\{Description,ExcludeFromProviderSchema}` -> `ControLlm\Attributes\*`
2. **Класс B (17 файлов — точечные адаптерные правки):**
   - `app/Providers/AppServiceProvider.php` -> вынести все LLM-биндинги в `ControLlmServiceProvider`.
   - `app/Providers/ProxymaServiceProvider.php:146-196` -> читать `config('controllm.agenthub.*')`.
   - `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php` -> обернуть `ProxymaSendGate` с `ProxymaSendLockCoordinator`; на **L365** читать `$outcome->transportAttachment` (`instanceof AttemptResult`) вместо `$outcome->networkResult`; на **L269,362** заменить `PackageSchema` на `Proxyma\Contracts\Execution\AttemptProofQueries`!
   - `AgentHubNetwork`, `AgentHubAsyncGeneration`, `AgentHubProcessWake`, `AnalysisCallCoordinator`, `AnalysisProviderRecoveryResolver`, `ProcessLlmIncidentGateway` -> переключить на `ControLlm\Contracts\*` и `spendScopeKey = 'doc_ver:'.$docVersionId`.
   - `CallerExecutionPort` & `OpenAiCostsOutbound` -> использовать `ControLlm\Database\SchemaTables::table(...)` и `ProxymaOpenAiCostsTransport`.
   - `PipelineRunStateRepository.php:185-232` -> переключить `llm_provider_call_states.gemini_interaction` -> `llm_call_scopes.provider_state`, а в `pruneExpired()` обнулять `provider_state = NULL` (НЕ удалять строки со `spend_scope_key IS NOT NULL`!).
   - **`ScreeningFinalizer.php:380`, `LlmEstimateSeeder.php:54`, `LlmCatalogSeeder.php:596,610-612`** -> обновить `document_type -> scope_key` и `min_pages`/`max_pages`/`requires_raw_pdf_vision` -> `criteria jsonb`!
   - `Analysis{DocumentResult,RunRead,Request,}Repository`, `EstimatePipelineTelemetryService`, `FinalPromptPage`, `LlmSpendCard` -> `ControLlm\Database\SchemaTables::table(...)` и `ControLlm\*`.
   - **Историческая миграция `database/migrations/2026_07_04_100029_create_llm_prompts_table.php:5,40`:** заменить `(new Prompt)->getTable()` на литерал `'llm_prompts'`!

### 4.2. 18 BrowseHub-потребителей + Nginx + Centrifugo
1. **`app/Services/Procurement/Proxyma/Catalog/ProxymaMaintenanceContext.php`:**
   - Сделать `begin()` / `run()` **реентрантным** для одинаковой capability (или в `AgeltoCatalogAuthRunner` проверять `isActive(BROWSEHUB_CATALOG_READ)`!).
   - Добавить `BROWSEHUB_CATALOG_READ` с точным набором abilities в `AgeltoAuthorizer`: `catalog.route.read`, `catalog.route.list`, `catalog.route.select`, `catalog.endpoint.read`, `catalog.profile.read`, `catalog.profile.list`, `catalog.profile.select`, `catalog.credential.resolve`.
2. `app/Providers/ProxymaServiceProvider.php` -> убрать 6 слушателей `SyncBrowserProfileOnCatalogMutation` и бинд `AgeltoCatalogExtension` (переезжают в `BrowseHubServiceProvider`).
3. `DesktopBrowserListingTransport`, `DownloadHandler`, `StatusRefreshHandler`, `DownloadFinalizer`, `ListingFinalizer`, `DetailFinalizer`, `StatusFinalizer`, `RecoveryReconciler` -> перевести на `BrowseHub\Application\Tasks\TaskQueueService` + `prc_browsehub_task_links` (`is_active = false` на `consumed` И `failed`!).
4. `ArtifactGcRepository`, `AdapterHealthSqlHelper`, `DesktopQueueInspector`, `ProcessDiagnosticsInspector`, `EstimatePipelineTelemetryService`, `EisCrawlerProxySeeder` -> перевести на `prc_browsehub_task_links` и `BrowseHub\Database\SchemaTables::table(...)`.
5. `EisListingSource`, `EisDetailSource`, `AcquisitionSources`, `AcquisitionPlatformOutbound` -> интерфейс `DesktopListingTransport` неизменен (**0 правок в ЕИС-парсерах!**).
6. **Историческая миграция `database/migrations/2026_12_10_100000_add_multipart_upload_to_desktop_download_tasks.php:5,14,21`:** заменить `(new DesktopDownloadTask)->getTable()` на `'prc_desktop_download_tasks'`!
7. **Nginx (`docker/host/nginx/agelto.conf` & `docker/nginx/default.conf`):** добавить блоки `/api/browsehub/v1/centrifugo/` (`return 404` снаружи!), `/api/browsehub/v1/` (`client_max_body_size 2m`) и `~ ^/api/browsehub/v1/tasks/[^/]+/upload$` (`client_max_body_size 260m; proxy_request_buffering off` / `fastcgi_request_buffering off`).
8. **Centrifugo:** перенести `centrifugo.json` в `agelto/docker/browsehub/centrifugo.json` и обновить `docker/compose.desktop-control.yml:36-37,44` **ДО** удаления `tools/desktop-worker/`!

### 4.3. Обязательное обновление архитектурных тестов и `SchemaInventory` в `agelto`
При выполнении PR 3.3 и PR 4.3 обязательно обновить:
1. `tests/Unit/Architecture/CoreKnowsNoDocumentTypeTest.php` (убрать сканирование удалённых `app/*/Llm` и канареечный счётчик `192` -> проверять границы адаптеров `agelto` и запрет доменных импортов; чистота `controllm` проверяется его собственным CI!).
2. `tests/Unit/Architecture/AiCutoverTest.php` (перенастроить проверку на `ControLlm\*` и адаптеры `agelto`).
3. `tests/Unit/Architecture/DomainLayoutTest.php:148-160` (перенести проверку `AgentHubJobClient` / `ExecutionTargetSnapshot` на `ControLlm\*`).
4. `tests/Support/ProcessCore/ProcessSourceRules.php:39` + `ProcessCoreArchTest.php:52` (дополнить запрет `App\Services\Llm\Providers\` запретом на `ControLlm\Application\Providers\` и `ControLlm\Contracts\Providers\`).
5. **`tests/Support/ProcessCore/SchemaInventory.php`**, **`schema-inventory.json`**, **`docs/dev/process-schema.md`** и **`docker/tests/process-core/test_schema_inventory.py:138-141`** — синхронизировать SHA-256 правленых/новых миграций, обновлённые колонки (`scope_key`, `criteria`, `llm_call_scopes`, `bh_*`, `prc_browsehub_task_links`) и точные счётчики `migrations` / `tables` / `total_columns`!

---

## 5. Сквозной пошаговый план исполнения (PR за PR, Фазы 0–5)

> **Обязательное правило перед любыми миграциями на dev/shared БД:** снять и проверить дамп `pg_dump -Fc` (`storage/app/backups/pre-modular-phase-N.dump`). Никогда не запускать `migrate:fresh` на dev/shared БД!

### Фаза 0. Заморозка контрактов и очистка рабочего дерева `agenthub` (1–2 дня)
- **PR 0.1 (`agenthub`, PR-0A):** Закоммитить 13 `[INFRA_KEEP]` файлов (`0008_cli_account_concurrency.sql`, `lease.rs`, `process.rs`, `pool_tier.rs`, `grok.rs` с заменой `"estimates" -> "items"`, `preflight.rs`, `jobs.rs`, `docker-compose.yml` и др.). Прогнать `cargo test --workspace`.
- **PR 0.2 (`agenthub`, PR-0B):** Откатить хак `magic.rs` и `SKILL.md`, добавить `docker-compose.local.yml` и `config/agenthub.local.toml` в `.gitignore`.
- **Gate 0:** Согласованы контракты в [05-cross-package-contracts.md](./05-cross-package-contracts.md) и пройдено ревью промптов в `opus/`.

### Фаза 1. `agenthub` — Ядро + Capability Pack `document-analysis` + `agenthub-doc-kit` (3–5 дней)
- **PR 1.1 (`agenthub`):** `migrations/0009_*` (`validators DEFAULT '[]'::jsonb`, backfill `structured-document-auditor`), `agenthub-core` (`CapabilityPackConfig`, `ZipContainerProfile`, `ValidatorSpec`, `ExtraSkill`, 3 хэша), `agenthub-sandbox` (`PackMount`, `BwrapProfile::Validator` с `--seccomp` и `process_group.rs:144`, `sandbox-probe inner-compute <port>` без `/usr/bin/python3`, deny-list `.skills`/`validator_config.json` в `workspace.rs:114-128`), `lifecycle.rs` `SkillResolver`, плоский `manifest.v1.schema.json`.
- **PR 1.2 (`agenthub`):** `crates/agenthub-pack-document-analysis` (чистый `workbook_normalizer` на `calamine =0.26.1`, `xml_normalizer`, `docx_normalizer`, `pdf_sidecar`), `IngestSpec.zip_profiles`, `NormalizerRegistry` + `PostIngestHook`, удаление `smeta_validator.rs`/`smeta_guardrail.rs`/`embacle` из `agenthub-ingest`, `SmetaRepairExecutor -> ValidationRepairExecutor`, общий `output_parse::extract_last_json_object`, чистка `Cargo.toml:77`.
- **PR 1.3 (`agenthub`):** `crates/agenthub-doc-kit` (`calamine.workspace = true`), `packs/document-analysis/skills/workspace-document-tools/SKILL.md`, multi-target `deploy/Dockerfile` (с `-p`), Zero-Peer CI + `scripts/check-domain-leaks.sh`.
- **PR 1.4 (`agelto`):** `resources/estimates/ai/skills/estimate-audit-rules/SKILL.md`, `docker/agenthub/agenthub.agelto.toml` (`agelto_gsfx` + `agelto-estimates-kit`), рефакторинг `tools/doc-kit` -> `tools/estimates-kit` (`rust_decimal`).
- **Gate 1:** `agenthub` CI зелёный (Zero-Peer + 0 domain leaks + `runtime-core` preflight без `python3`); прогон 5 смет в `agelto` (вкл. `.gsfx` и PDF с `role=reference`).

### Фаза 2. `proxyma-core v1.1.0` — 11 новых публичных методов в 3 контрактах (1–2 дня)
- **PR 2.1 (`proxyma`):**
  - `CatalogQueries` (+7 методов: `findProfileByKey`, `profilesForRoute`, `routesForEndpoint`, `routesForEndpoints`, `listActiveProfiles`, `listActiveRoutes`, `findEndpointsByIds` с sentinel auth и без audit-спама);
  - `DiagnosticsQueries::inspectRoutesHealth` (БЕЗ `assertOutsideTransaction()`, ability `'catalog.route.read'`, + `LazyDiagnosticsQueries`);
  - `Proxyma\Contracts\Execution\AttemptProofQueries` (+3 transaction-safe метода: `isDispatchRefusedNotSent`, `hasAuthorizedAttempt`, `isPermitReservedUnclaimed`);
  - обновить `resources/contracts/php-api.json`.
- **PR 2.2 (`proxyma`, опц. по `ToDo/3`):** нативная изоляция `probe:*` бюджетов + фикс `pxm_budgets.inflight` leak.
- **Gate 2:** `make gate && make test && make test:pg` в `proxyma`; релиз `v1.1.0`; обновление `agelto/local/vendors/proxyma` (`make vendor:sync && make vendor:check`).

### Фаза 3. `controllm` — Создание репозитория и переключение `agelto` (5–7 дней)
- **Предусловие:** создан GitHub-репозиторий `axiomasoft/controllm` + RO deploy-ключ `github-controllm`.
- **PR 3.1 (`controllm`):** Инициализация монорепо (`packman.json` с `internal_ownership_groups`, `README.md`/`CHANGELOG.md` во всех 3 sub-пакетах, 0 `config()` вне `Laravel/`). `packages/core` (6 миграций, параметризованный `{$p}request_identity_guard()`, `DirectHttpTransport`/`DirectSendGate`, `SmartTargetResolver` + `Rules/*`, `#[Api]` модели, `SchemaTables`).
- **PR 3.2 (`controllm`):** `packages/filament` и `packages/proxyma-bridge` (`ProxymaPreparedTransport`, `ProxymaSendGate`, `ProxymaDispatchProofVerifier` поверх `AttemptProofQueries`, `ProxymaPolicyFilter`).
- **Gate 3A (`controllm`):** `packman gate` (16 гейтов), `phpstan level: max`, Zero-Peer CI (без `proxyma-core` и `filament`), PG17 финансовые/concurrency тесты.
- **PR 3.3 (`agelto`):** 10-файловая регистрация вендора `controllm`, фикс `2026_07_04_100029` (литерал `'llm_prompts'`), `adopt_controllm_schema.php` (с историческим бэкфиллом `llm_call_scopes` из `prc_analysis_llm_requests`!), `ControLlmServiceProvider` + `AgeltoControLlmPlugin`, механическая смена импортов (226 файлов) + 17 адаптерных файлов, обновление архитектурных тестов и `SchemaInventory`.
- **Gate 3B (`agelto`):** `make vendor:check && bash docker/tests/vendor-contract.sh && make core-quality` (все 35 тестов `ProcessCore/Llm`, `ProviderJointSendTest`, `PaidResponseKillTest`, `SmartTargetConcurrencyTest`).

### Фаза 4. `browsehub` — Создание репозитория, переезд воркера и переключение `agelto` (5–7 дней)
- **Предусловие:** создан GitHub-репозиторий `axiomasoft/browsehub` + RO deploy-ключ `github-browsehub`.
- **PR 4.1 (`browsehub` — Rust + MV3 + Packaging):** `worker/crates/{browsehub-core,browsehub-worker}`, нейтральный MV3, параметризованный packaging (0 `Agelto`/`AGELTO_*`/`html_card`/`card.mjs`!).
- **PR 4.2 (`browsehub` — PHP):** `packages/{core,filament,proxyma-bridge}` (4 таблицы `bh_*`, 2-фазный `ArtifactStorage`/`MultipartArtifactStorage`, `TaskLeaseGate::applyClaimFilter`, `TaskLifecycleObserver::lockBeforeTask`, `ProxymaRouteAdapter` с `CatalogAuthRunner` и batch `routesForEndpoints`).
- **Gate 4A (`browsehub`):** Rust `cargo test`/`clippy` (Linux+Windows), `node --test`, PHP `packman gate` (16 гейтов), Zero-Peer CI (без `proxyma-core`), Bridge CI с `proxyma-core v1.1.0`, Domain Leak Ban = 0.
- **PR 4.3 (`agelto`):** 10-файловая регистрация вендора `browsehub`, фикс `2026_12_10_100000` (литерал `'prc_desktop_download_tasks'`), реентрантный `ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ`, перенос `docker/browsehub/centrifugo.json` + обновление `compose.desktop-control*.yml`, Nginx-правила `/api/browsehub/v1/{centrifugo/ -> 404, tasks/*/upload -> 260m}`, `migrate_prc_desktop_to_browsehub.php` (дроп остаточных FK + backfill `metadata` + rename индексов/sequences + `prc_browsehub_task_links`), `LegacyDesktopV1CompatibilityController`, переключение 18 потребителей, обновление `SchemaInventory`, удаление `tools/desktop-worker/`.
- **PR 4.4 (Rollout воркстанций):** Сборка `.crx` (`version: 1.3.0`), обновление `browsehub-worker`, **двойной перезапуск активных профилей**, `browsehub-worker doctor` = all OK.
- **Gate 4B (`agelto`):** `make vendor:check && make core-quality` + smoke-прогон ЕИС `listing -> detail -> download`.

### Фаза 5. Финальная очистка и сквозной аудит (1–2 дня)
- **PR 5.1 (`agelto`):** Удаление `LegacyDesktopV1CompatibilityController`, legacy-блоков `/api/desktop/v1/*` в Nginx, namespace `desktop` в `centrifugo.json`, таблиц `prc_desktop_download_tasks_legacy` и `prc_desktop_captures`, перевод воркстанций на `org.axiomasoft.browsehub` и `BROWSEHUB_*`.
- **PR 5.2 (Кросс-проверка совместимости с `ToDo/3`, `ToDo/8`, `ToDo/9`, `ToDo/10`):** проверка `llm_provider_calls.{failure_code,timeout_phase}`, Layer 1 + Layer 2 RFC 6902 Overlay (`EstimatePatchOverlayService`), SHA-256 пинов (`make core-manifest-sync`), планировщика прокси и бенчмарка смет.
- **Gate 5 (Final Acceptance):** Все **6 репозиториев** (`packman`, `proxyma`, `agenthub`, `controllm`, `browsehub`, `agelto`) проходят полные CI-гейты, `make vendor:check`, `vendor-contract.sh`, `ci-contract.sh`, `php artisan doctor` и Zero-Peer проверки.
