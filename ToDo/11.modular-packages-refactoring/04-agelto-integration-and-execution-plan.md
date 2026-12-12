# 04. `agelto` — Интеграция пакетов, расширение таблиц и пошаговый план исполнения

Этот документ описывает **сторону хост-приложения `/home/vostrikov/projects/agelto/agelto`**:
1. Что остаётся и как выглядит целевая структура тонкого доменного приложения `agelto`.
2. Точная схема расширения базовых таблиц `proxyma` (`pxm_*`), `controllm` (`llm_*`) и `browsehub` (`bh_*`) **без изменения миграций пакетов**.
3. Механическое переключение всех 240 LLM-потребителей, 19 BrowseHub-потребителей, Nginx, Centrifugo, исторических миграций и архитектурных тестов.
4. Полный **10-файловый чеклист** регистрации приватных пакетов в `agelto` (с учётом всех правил `vendor_manifest.py`, `vendor-contract.sh` и `ci-contract.sh`).
5. Последовательный пошаговый план PR-ов (Фазы 0–5) с командами проверки и совместимостью с `ToDo/3`, `ToDo/8`, `ToDo/9`, `ToDo/10`.

---

## 1. Целевая структура `agelto` после выделения пакетов

```text
/home/vostrikov/projects/agelto/agelto/
├── bootstrap/providers.php                       # порядок строго: ProxymaServiceProvider -> ControLlmServiceProvider -> BrowseHubServiceProvider
├── app/
│   ├── Providers/
│   │   ├── AppServiceProvider.php                # ОЧИЩЕН от LLM-биндингов (переехали в ControLlmServiceProvider)
│   │   ├── ProxymaServiceProvider.php            # ОЧИЩЕН от SyncBrowserProfileOnCatalogMutation & AgeltoCatalogExtension; читает config('controllm.agenthub.*')
│   │   ├── ControLlmServiceProvider.php          # НОВЫЙ: AgeltoControLlmPlugin + ControLlmProxymaBridge + адаптеры; boot(): loadMigrationsFrom(ControLlmSchemaSets::migrationsPath()) (НЕ vendor:publish)
│   │   ├── BrowseHubServiceProvider.php          # НОВЫЙ: AgeltoBrowseHubPlugin + BrowseHubProxymaBridge + адаптеры + 6 слушателей proxyma-событий (after-commit); boot(): loadMigrationsFrom(<migrations browsehub-core>)
│   │   └── Filament/AdminPanelProvider.php       # AzGuardPlugin, ProxymaPlugin, ControLlmPlugin, BrowseHubPlugin
│   ├── Services/Procurement/
│   │   ├── Proxyma/                              # УДАЛЕНЫ DesktopWorkstationSyncService, SyncBrowserProfileOnCatalogMutation, AgeltoCatalogExtension; ProxymaMaintenanceContext сделан реентрантным + добавлен BROWSEHUB_CATALOG_READ!
│   │   ├── ControLlm/                            # НОВЫЙ тонкий слой адаптеров Agelto -> ControLlm
│   │   │   ├── AgeltoControLlmPlugin.php         # ExtensionPlugin (id: agelto.controllm, requires: ['axiomasoft.controllm'])
│   │   │   ├── Rules/{WholePdfGeminiRule,TerraSingleReuseScoringRule,AgeltoPurposeAliasResolver}.php  # screening-исключение = RoutingOptions::$paidFallbackExemptPurposes, НЕ класс
│   │   │   ├── Settings/SpatieLlmRoutingSettingsAdapter.php
│   │   │   ├── Billing/AgeltoSpendScopeResolver.php
│   │   │   ├── Prompts/{ParsingDictionaryPromptContextProvider,PromptContextGenerator}.php  # оба — contributor PromptContextProvider
│   │   │   ├── Security/AgeltoControLlmAuthorizer.php
│   │   │   └── Filament/{AgeltoPromptScopePresentation,GoldenEvalGateFilamentExtension}.php + реализация SubjectLinkResolver (URL AnalysisResource; имя класса — по 02 §2)
│   │   ├── BrowseHub/                            # НОВЫЙ тонкий слой адаптеров Agelto -> BrowseHub
│   │   │   ├── AgeltoBrowseHubPlugin.php         # ExtensionPlugin (id: agelto.browsehub, requires: ['axiomasoft.browsehub'])
│   │   │   ├── AgeltoBlobArtifactStorage.php     # реализует 2-фазный ArtifactStorage + MultipartArtifactStorage поверх BlobStore + StorageCapacityRepository + ArtifactGarbageCollector
│   │   │   ├── AgeltoPayloadValidator.php        # реализует PayloadValidator поверх PlatformChallengeResolver + MimeDetector
│   │   │   ├── AgeltoProcessCoreTaskGate.php     # реализует TaskLeaseGate (applyClaimFilter: только EXISTS по prc_control_scopes & prc_process_work; CTE ... FOR UPDATE OF t SKIP LOCKED)
│   │   │   ├── AgeltoProcessCoreTaskObserver.php # реализует TaskLifecycleObserver (lockBeforeTask(Task, ?StagedArtifact) на upload/fail/expire/reconcile -> onUploaded -> onFailed[is_active=false] -> onConsumed)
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
│   ├── controllm.php                             # НОВЫЙ: table_prefix='llm_', agenthub, wire, logging, locks.prefix (= текущий литерал SmartTargetResolver), routing.paid_fallback_exempt_purposes=['screening']
│   ├── browsehub.php                             # НОВЫЙ: table_prefix='bh_', routes, s3_multipart, centrifugo.channel_namespaces=['browsehub','desktop'] (до PR 5.1), centrifugo.partitions == num_partitions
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
│   ├── browsehub/centrifugo.json                 # НОВЫЙ (перенесён ДО удаления tools/desktop-worker/!): namespaces browsehub+desktop, outbox bh_control_outbox, notify browsehub_control_outbox
│   ├── agenthub/{agenthub.agelto.toml,docker-compose.local.yml} # НОВЫЙ: zip_profile .gsfx + pack agelto-estimates-kit
│   ├── host/nginx/agelto.conf                    # ОБНОВЛЁН: ^~ /api/browsehub/v1/centrifugo/ -> 404; regex tasks/<uuid>/upload -> 260m; /api/browsehub/v1/ БЕЗ ^~ (03 §5.4)
│   ├── nginx/default.conf                        # ОБНОВЛЁН: centrifugo/ — allow <docker subnet>; deny all; regex /upload (260m, fastcgi_request_buffering off)
│   └── tests/vendor-contract.sh                  # ОБНОВЛЁН: списки вендоров
├── .github/actions/setup-vendors/action.yml      # ОБНОВЛЁН: path + persist-credentials: false для controllm & browsehub!
└── local/vendors/{azguard,packman,proxyma,controllm,browsehub}/
```

---

## 2. Матрица расширения базовых таблиц пакетов в `agelto` (Zero Core Table Forking)

| Пакет и базовые таблицы | Механизм расширения в `agelto` | Конкретная реализация в `agelto` |
| :--- | :--- | :--- |
| **`proxyma`**<br>`pxm_*` (31 табл.) | 1. Внешняя таблица-связка (0 кросс-FK)<br>2. `Packman\Panels` (`PanelProvider`)<br>3. `CatalogExtension` | • **`prc_proxyma_target_links`** (`source_target_id -> prc_source_targets`, `target_id` opaque uuid)<br>• 5 панелей `agelto.{acquisition,document,reference,provider,notification}`<br>• `BrowseHubCatalogExtension` (из `browsehub-proxyma-bridge`) |
| **`controllm`**<br>`llm_*` (17 табл.) | 1. Внешние таблицы-связки + Layer 1/Layer 2<br>2. Версионируемый JSONB (`criteria`, `context_json`, `provider_state`)<br>3. Непрозрачный `spend_scope_key` (`'doc_ver:<id>'`, lock-строка только `SpendScopeLockKey::for()`)<br>4. Packman-слоты + хост-таблицы | • **`prc_analysis_llm_requests`** (собственный триггер `prc_analysis_llm_identity_guard()`)<br>• **`prc_analysis_document_results`** (Layer 1 immutable) + планируемая **`prc_estimate_patches`** (Layer 2 RFC 6902 Overlay из `ToDo/8`)<br>• **`prc_ai_prompt_suggestions`** (FK `llm_call_id -> llm_provider_calls`)<br>• `llm_routing_policies.criteria jsonb` (`{min_pages, max_pages, requires_raw_pdf_vision}`)<br>• `llm_parsing_dictionaries*` остаются в `agelto` + `ParsingDictionaryPromptContextProvider` |
| **`browsehub`**<br>`bh_*` (4 табл.) | 1. Внешняя таблица-связка<br>2. `consumer_key` / `consumer_ref` / `artifact_ref` + `context_payload jsonb`<br>3. `ChallengeProfile` + Packman-слоты | • **`prc_browsehub_task_links`** (`task_id PK`, `work_id`, `document_id`, `uploaded_blob_id` (`ON DELETE SET NULL`), `task_kind`, `is_active` сбрасывается в `onConsumed` И `onFailed`!)<br>• `bh_tasks.consumer_key` = `'agelto:{document,listing_csv,detail_part}'`, идемпотентность `UNIQUE (consumer_key, idempotency_key)`<br>• `PlatformChallengeProfileProvider` поставляет профиль `'eis'` из `config/platforms/eis.php` (`ChallengeProfile` v1, `schema_version: 1`) |
| **`agenthub`**<br>*(своя PG БД)* | 1. `[[ingest.zip_profiles]]`<br>2. `[capability_packs.agelto-estimates-kit]` (RO bind)<br>3. `estimate-audit-rules/SKILL.md` (`tenant-skills`; `extra_skills` в `agenthub` выключены по умолчанию)<br>4. top-level `[validators.agelto_estimate_v3]` с `pack_id = "agelto-estimates-kit"` (`external_command` в `bwrap --unshare-net`) | • `.gsfx` через `zip_profile = "agelto_gsfx"` (0 правок в Rust `agenthub`)<br>• `agelto-estimates-kit` монтируется RO в `/opt/packs/agelto-estimates-kit`<br>• Multi-slice срезка PDF > 120 стр., `allowEmpty: true` на слайсах + финальная арифметика после `mergeSlices()` полностью остаются в `agelto` |

### 2.1. Инварианты целостности без кросс-пакетных FK (аудит финального ревью)

Полный реестр связей и `ON DELETE` — [05 §7.3](./05-cross-package-contracts.md). Ключевые выводы:
- **Транзакционные инварианты:** `prc_browsehub_task_links` пишется в той же транзакции, что enqueue/`onUploaded`/`onFailed`; порядок локов `prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs` гарантирует `lockBeforeTask(Task, ?StagedArtifact)` на **всех** путях (upload/fail/expire/reconcile). `llm_call_scopes` пишется в той же транзакции и под тем же lock, что резерв.
- **Каскады / GC:** `uploaded_blob_id ON DELETE SET NULL` + `ArtifactGcRepository` пропускает блобы активных связок (вместо `RESTRICT`, блокировавшего GC навсегда). Pruning `llm_call_scopes` — только в core `CallScopeRepository` (батчи `SKIP LOCKED`); `agelto` не удаляет строки с `spend_scope_key IS NOT NULL`.
- **Бюджеты:** сумма по документу считается по `spend_scope_key` (паритет со старым reader — `ASSERT_SQL(scope_parity)` в adoption, `02` §4.3 шаг 5).
- **Аудит:** collection-методы `proxyma-core v1.1.0` не пишут N строк в `pxm_audit_events` на каждый poll.
- **Исключения из канона `prc_proxyma_target_links` (opaque uuid):** FK `prc_analysis_llm_requests`/`prc_ai_prompt_suggestions -> llm_provider_calls` сохраняются — целевые ключи объявлены публичным контрактом `controllm` 1.x, ledger иммутабелен (DELETE запрещён триггером), adoption переименовывает in-place (OID и FK выживают), а триггер `prc_analysis_llm_identity_guard()` перевешивается атомарно (`CREATE OR REPLACE TRIGGER`) ДО замены пакетной функции (fail-closed ELSE).
- **Автономность пакетов:** ни один пакет не знает о `prc_*`, закупках, сметах, ЕИС: домен приходит только через непрозрачные ключи (`spend_scope_key`, `consumer_key`, `container_profile_id`), конфиг (`zip_profiles`, `ChallengeProfile`, `RoutingOptions`) и Packman-слоты; проверяется Domain Leak Gate каждого репо (подстроки без `\b`; `01` §7.2, `03` §6).

---

## 3. Полный 10-файловый чеклист регистрации приватных вендоров в `agelto`

Проверено по `vendor_manifest.py`, `PrivatePackagesArePinned.php`, `vendor-contract.sh` и `ci-contract.sh`!
**Обязательное предусловие до PR 3.3 / PR 4.3 (проверено через `gh repo view`, 2026-12-11):**
- `https://github.com/axiomasoft/controllm.git` — **уже создан** (`isPrivate: true`, содержит устаревший коммит `10adc045` `ControLLM 0.1.0` на `main`). Перед PR 3.1 заархивировать его в ветку `old` (`git clone https://github.com/axiomasoft/controllm.git /home/vostrikov/projects/packages/controllm && cd /home/vostrikov/projects/packages/controllm && git checkout -b old && git push -u origin old && git checkout main && git rm -rf . && git commit -m "chore: archive legacy 0.1.0 to branch old and start clean Packman monorepo"` — безопасный `git rm -rf` без force-push!).
- `https://github.com/axiomasoft/browsehub.git` — **уже создан** (`isEmpty: true`, **публичный осознанно** — перед каждым push обязательно прогонять `make leak-gate` = 0 и проверять отсутствие `.pem`/`.crx`/секретов).
- Использовать **HTTPS**-remote (`https://github.com/axiomasoft/...`, как у `proxyma`), т.к. SSH `git@github.com` на этом хосте не настроен; для CI/prod-деплоя `agelto` настроить RO deploy-ключ `github-controllm` (`docker/scripts/deploy-repositories.sh:239-240`; для публичного `browsehub` deploy-ключ понадобится только при будущем переводе в `private`).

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
   - `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php` -> обернуть `ProxymaSendGate` с `ProxymaSendLockCoordinator`; на **L365** читать `$outcome->transportAttachment` (`instanceof AttemptResult`, иначе запись `unknown`) вместо `$outcome->networkResult`; на **L269,362** заменить `PackageSchema` на `Proxyma\Contracts\Execution\AttemptProofQueries`!
   - Все места `agelto`, берущие document-lock по старой строке -> `ControLlm\Application\Routing\SpendScopeLockKey::for('doc_ver:' . $id)`; `config/controllm.php` `locks.prefix` = текущий литерал префикса `SmartTargetResolver`; screening-исключение paid-fallback -> `routing.paid_fallback_exempt_purposes = ['screening']` (`RoutingOptions`).
   - `AgentHubNetwork`, `AgentHubAsyncGeneration`, `AgentHubProcessWake`, `AnalysisCallCoordinator`, `AnalysisProviderRecoveryResolver`, `ProcessLlmIncidentGateway` -> переключить на `ControLlm\Contracts\*` и `spendScopeKey = 'doc_ver:'.$docVersionId`.
   - `CallerExecutionPort` & `OpenAiCostsOutbound` -> использовать `ControLlm\Database\SchemaTables::table(...)` и `ProxymaOpenAiCostsTransport`.
   - `PipelineRunStateRepository.php:185-232` -> переключить `llm_provider_call_states.gemini_interaction` -> `llm_call_scopes.provider_state`, а в `pruneExpired()` обнулять `provider_state = NULL` (НЕ удалять строки со `spend_scope_key IS NOT NULL`!); физическое удаление — только core `CallScopeRepository`.
   - **`ScreeningFinalizer.php:380`, `LlmEstimateSeeder.php:54`, `LlmCatalogSeeder.php:596,610-612`** -> обновить `document_type -> scope_key` и `min_pages`/`max_pages`/`requires_raw_pdf_vision` -> `criteria jsonb`!
   - `Analysis{DocumentResult,RunRead,Request,}Repository`, `EstimatePipelineTelemetryService`, `FinalPromptPage`, `LlmSpendCard` -> `ControLlm\Database\SchemaTables::table(...)` и `ControLlm\*`.
   - **Историческая миграция `database/migrations/2026_07_04_100029_create_llm_prompts_table.php:5,40`:** заменить `(new Prompt)->getTable()` на литерал `'llm_prompts'`!

### 4.2. 19 BrowseHub-потребителей + Nginx + Centrifugo
1. **`app/Services/Procurement/Proxyma/Catalog/ProxymaMaintenanceContext.php`:**
   - Сделать `begin()` / `run()` **реентрантным** для одинаковой capability (или в `AgeltoCatalogAuthRunner` проверять `isActive(BROWSEHUB_CATALOG_READ)`!).
   - Добавить `BROWSEHUB_CATALOG_READ` с точным набором abilities в `AgeltoAuthorizer`: `catalog.route.read`, `catalog.route.list`, `catalog.route.select`, `catalog.endpoint.read`, `catalog.profile.read`, `catalog.profile.list`, `catalog.profile.select`, `catalog.credential.resolve`.
2. `app/Providers/ProxymaServiceProvider.php` -> убрать 6 слушателей `SyncBrowserProfileOnCatalogMutation` и бинд `AgeltoCatalogExtension` (переезжают в `BrowseHubServiceProvider`).
3. `DesktopBrowserListingTransport`, `DownloadHandler`, `StatusRefreshHandler`, `DownloadFinalizer`, `ListingFinalizer`, `DetailFinalizer`, `StatusFinalizer`, `RecoveryReconciler` -> перевести на `BrowseHub\Application\Tasks\TaskQueueService` + `prc_browsehub_task_links` (`is_active = false` на `consumed` И `failed`!).
4. `ArtifactGcRepository`, `AdapterHealthSqlHelper`, `DesktopQueueInspector`, `ProcessDiagnosticsInspector`, `EstimatePipelineTelemetryService`, `EisCrawlerProxySeeder` -> перевести на `prc_browsehub_task_links` и `BrowseHub\Database\SchemaTables::table(...)`; доменные error-коды в SQL-хелперах заменить на нейтральные из [05 §5.5](./05-cross-package-contracts.md) (полный пофайловый список 19 потребителей — `03` §3.3); `ArtifactGcRepository` пропускает блобы с активной связкой.
5. **`app/Enums/Procurement/Document/DesktopTaskError.php` (КРИТИЧНО):** добавить нейтральные case-ы `ChallengeBlocked = 'challenge_blocked'` (`RetryAfterPause`), `ChallengeOrHtmlPayload = 'challenge_or_html_payload'` (`RetryAfterPause`), `UpstreamErrorPage = 'upstream_error_page'` (`Retry`), `UpstreamEmptyBody = 'upstream_empty_body'` (`Retry`); legacy case-ы сохранить до PR 5.1 (иначе `challenge_blocked` упадёт в немедленный `Retry` вместо `RetryAfterPause`!).
6. `EisListingSource`, `EisDetailSource`, `AcquisitionSources`, `AcquisitionPlatformOutbound` -> интерфейс `DesktopListingTransport` неизменен (**0 правок в ЕИС-парсерах!**).
7. **Историческая миграция `database/migrations/2026_12_10_100000_add_multipart_upload_to_desktop_download_tasks.php:5,14,21`:** заменить `(new DesktopDownloadTask)->getTable()` на `'prc_desktop_download_tasks'`! Перенос данных — `database/migrations/2026_12_11_235910_migrate_prc_desktop_to_browsehub.php` (SQL — `03` §4.4), выполняется строго **ДО** пакетных `2026_12_12_00000{1..3}_create_browsehub_*` (которые имеют file-level anchor-guard и проходят no-op!).
8. **Nginx (`docker/host/nginx/agelto.conf` & `docker/nginx/default.conf`) — точные блоки из `03` §5.4 (порядок важен):** внешний — `location ^~ /api/browsehub/v1/centrifugo/ { return 404; }`, `location ~ ^/api/browsehub/v1/tasks/[0-9a-f-]{36}/upload$` (`client_max_body_size 260m; proxy_request_buffering off`, таймауты 900s), `location /api/browsehub/v1/` **без `^~`** (`client_max_body_size 2m`); внутренний — centrifugo `allow <docker subnet>; deny all;`, regex `/upload` с `fastcgi_request_buffering off`. Маршрут `/upload` — без `ValidatePostSize` и `EnforceJsonDepthMiddleware`. Smoke: 250 MiB upload ≠ 413; публичный `.../centrifugo/connect` = 404.
9. **Centrifugo:** перенести `centrifugo.json` в `agelto/docker/browsehub/centrifugo.json` (переходный конфиг `03` §5.1: namespaces `browsehub`+`desktop`, RPC namespaces оба `proxy_enabled`, consumer `bh_control_outbox` / `browsehub_control_outbox`, `num_partitions` == `browsehub.centrifugo.partitions`) и обновить `docker/compose.desktop-control.yml:36-37,44` (connect -> `/api/browsehub/v1/centrifugo/connect`, rpc -> `/api/desktop/v1/centrifugo/rpc` до PR 5.1; `CENTRIFUGO_VAR_BROWSEHUB_PROXY_TOKEN` = прежнему `CENTRIFUGO_VAR_DESKTOP_PROXY_TOKEN`) **ДО** удаления `tools/desktop-worker/`!

### 4.3. Обязательное обновление архитектурных тестов и `SchemaInventory` в `agelto`
При выполнении PR 3.3 и PR 4.3 обязательно обновить:
1. `tests/Unit/Architecture/CoreKnowsNoDocumentTypeTest.php` (убрать сканирование удалённых `app/*/Llm` и канареечный счётчик `192` -> проверять границы адаптеров `agelto` и запрет доменных импортов; чистота `controllm` проверяется его собственным CI!).
2. `tests/Unit/Architecture/AiCutoverTest.php` (перенастроить проверку на `ControLlm\*` и адаптеры `agelto`).
3. `tests/Unit/Architecture/DomainLayoutTest.php:148-160` (перенести проверку `AgentHubJobClient` / `ExecutionTargetSnapshot` на `ControLlm\*`).
4. `tests/Support/ProcessCore/ProcessSourceRules.php:39` + `ProcessCoreArchTest.php:52` (дополнить запрет `App\Services\Llm\Providers\` запретом на `ControLlm\Application\Providers\` и `ControLlm\Contracts\Providers\`).
5. **`tests/Support/ProcessCore/SchemaInventory.php`**, **`schema-inventory.json`**, **`docs/dev/process-schema.md`** и **`docker/tests/process-core/test_schema_inventory.py:138-141`** — синхронизировать SHA-256 правленых/новых миграций, обновлённые колонки (`scope_key`, `criteria`, `llm_call_scopes`, `bh_*`, `prc_browsehub_task_links`) и точные счётчики `migrations` / `tables` / `total_columns`!

---

## 5. Сквозной пошаговый план исполнения (PR за PR, Фазы 0–5)

> **Обязательное правило перед любыми миграциями на dev/shared БД:** снять и проверить дамп `pg_dump -Fc` (`storage/app/backups/pre-modular-phase-N.dump`). Никогда не запускать `migrate:fresh` на dev/shared БД! Сброс/restore БД — только с подтверждения пользователя.

```mermaid
flowchart LR
  P0["Фаза 0: PR 0.1 (agenthub cleanup после fe673f1)"] --> G0{"Gate 0"}
  G0 --> P1["PR 1.1 → 1.2 → 1.3 → 1.4 (agenthub)"] --> P15["PR 1.5 (agelto)"] --> G1{"Gate 1"}
  G0 --> P2["PR 2.1 (+2.2) proxyma v1.1.0"] --> G2{"Gate 2"} --> P23["PR 2.3 (agelto) pin 1.1.0"]
  G2 --> P3["PR 3.1 → 3.2 (controllm)"] --> G3A{"Gate 3A"}
  G2 --> P4["PR 4.1 → 4.2 (browsehub)"] --> G4A{"Gate 4A"}
  P23 --> P33["PR 3.3 (agelto, stop-the-world)"]
  G3A --> P33 --> G3B{"Gate 3B"}
  P40["PR 4.0 (agelto) golden legacy-тесты"] --> P43
  G3B --> P43["PR 4.3 (agelto)"]
  G4A --> P43 --> P44["PR 4.4 rollout станций"] --> G4B{"Gate 4B"}
  G1 --> P51
  G4B --> GE{"Гейт входа 5.1"} --> P51["PR 5.1"] --> P52["PR 5.2"] --> G5{"Gate 5"}
```
Пакетные PR (`agenthub`, `proxyma`, `controllm`, `browsehub`) могут идти параллельно; **PR в `agelto` — строго последовательно** (`1.5 → 2.3 → 3.3 → 4.0* → 4.3 → 5.1 → 5.2`; `4.0` можно влить в любой момент до `4.3`), т.к. все они правят 10-файловый чеклист, `SchemaInventory` и `schema-inventory.json`.

### Фаза 0. Заморозка контрактов и очистка `agenthub` после `fe673f1` (0.5–1 день)
- **PR 0.1 (`agenthub`, единый cleanup-коммит после `fe673f1`):** предусловие `git rev-parse --short HEAD` == `fe673f1` (или потомок) и `git status --porcelain` содержит только `?? docker-compose.local.yml`. Выполнить 7 пунктов из `01` §2 (`grok.rs` `"items"`, `bwrap_cmd.rs` `XDG_CONFIG_HOME` prefix guard + unit test, откат доменных кусков `magic.rs`/`worker.rs`/`SKILL.md` с сохранением `xl/printersettings/` и `read_log_tail`, `.gitignore` для `docker-compose.local.yml` и `config/agenthub.local.toml`; `python3` в `Dockerfile` **НЕ** удалять до PR 1.1!). DoD: `git status --short` пуст; `cargo fmt --all --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace` зелёные; образ стартует.
- **Gate 0:** контракты [05](./05-cross-package-contracts.md) (Design Freeze v2) согласованы; ревью `opus/` пройдено; объявлено правило [05 §7.2](./05-cross-package-contracts.md): новые миграции `agelto` с датой `> 2026_12_11_235900` не ссылаются на старые имена `llm_*`, с датой `> 2026_12_11_235910` — на `prc_desktop_*`. (Ветка `ASSERT` для `failure_code`/`timeout_phase` уже встроена в `02` §4.3 шаг 2.)

### Фаза 1. `agenthub` — Ядро + Capability Pack `document-analysis` + `agenthub-doc-kit` (3–5 дней)
Нумерация и содержимое PR 1.1–1.4 — **строго по `01` §6** (каждый PR компилируемый и зелёный):
- **PR 1.1 (`agenthub`):** аддитивные core-типы (legacy-поля живы), `preset_loader`/`preset_compiler` (3 хеша), `CompositeValidator`, `db/presets`, `migrations/0009_*` (**только expand**: колонки, CHECK, `lock_timeout`, backfill `validators`, `uploaded_files.container_profile_id`), sandbox (`PackMount`, `BwrapProfile::Validator`, `sandbox-probe inner-compute`, deny-list `.skills`/`validator_config.json`, `SkillResolver`), `PreflightReport.packs`. DoD: `sqlx migrate run` на копии dev-БД; preflight в образе **без python3**.
- **PR 1.2 (`agenthub`):** де-доменизация ingest (`magic`/`zip_profiles`/`NormalizerRegistry`/`PostIngestHook`), crate `agenthub-pack-document-analysis` (`workbook_normalizer`, `xml_normalizer`, `pdf_sidecar`; **`docx_normalizer` вне скоупа v1.1** — `docx`/`ods` = pass-through), удаление `smeta_validator.rs`/`smeta_guardrail.rs`/`embacle` в том же PR, где `execution.rs` перестаёт их вызывать; плоский `manifest.v1`.
- **PR 1.3 (`agenthub`):** `SmetaRepairExecutor -> ValidationRepairExecutor`, `output_parse::extract_last_json_object`, routes v1.1 + идемпотентность + alias `structured-document-auditor`/`document-audit-rules`, `external_validator.rs` (top-level `[validators.<id>]` + `pack_id`), схемы v1.1, удаление legacy-полей из моделей.
- **PR 1.4 (`agenthub`):** `crates/agenthub-doc-kit`, multi-target `deploy/Dockerfile` (`runtime-core` без `python3`/`jq`/`poppler-utils`, `runtime-document-analysis`), `packs/document-analysis/skills/workspace-document-tools/SKILL.md`, `scripts/check-domain-leaks.sh` (подстроки без `\b`), весь CI `01` §7; тег релиза `agenthub` v1.1.
- **PR 1.5 (`agelto`):** `resources/estimates/ai/skills/estimate-audit-rules/SKILL.md` (через `tenant-skills`), `docker/agenthub/agenthub.agelto.toml` (`[[ingest.zip_profiles]]` `agelto_gsfx`, `[capability_packs.agelto-estimates-kit]`, top-level `[validators.agelto_estimate_v3]` с `pack_id = "agelto-estimates-kit"`), `docker/agenthub/Dockerfile` (FROM `runtime-document-analysis`), `tools/doc-kit -> tools/estimates-kit` (`rust_decimal`; git-зависимость `agenthub-doc-kit` пинуется `rev` тега PR 1.4 в `Cargo.lock`). Клиент `agelto` шлёт v1.1-поля только после `GET /v1/catalog` -> `api_version >= "1.1"`.
- **Порядок деплоя:** prod `agenthub` остаётся на PR 0.1, пока не влиты PR 1.1–1.4; затем релиз `agenthub` v1.1 (≥ PR 1.4) и `agelto` PR 1.5 выкатываются **в одном окне** (после alias `document-audit-rules -> workspace-document-tools` сметные правила приходят только из `agelto`).
- **Откат Фазы 1:** `agenthub` — предыдущий образ (старый бинарник PR 0.1 совместим со схемой после `0009`); `agelto` PR 1.5 — revert конфига. `0010` (DROP) — только v1.2, после удаления alias-ов.
- **Gate 1:** `agenthub` CI зелёный (Zero-Peer + 0 domain leaks + `runtime-core` preflight без `python3` + back-compat v1 контракт-тесты `01` §8 п.11); прогон 5 смет в `agelto` (вкл. `.gsfx` и PDF с `role=reference`); external validator `agelto_estimate_v3` даёт repair-turn на заведомо битой смете.

### Фаза 2. `proxyma-core v1.1.0` — 11 новых публичных методов в 3 контрактах (1–2 дня)
- **PR 2.1 (`proxyma`):**
  - `CatalogQueries` (+7 методов: `findProfileByKey`, `profilesForRoute`, `routesForEndpoint`, `routesForEndpoints`, `listActiveProfiles`, `listActiveRoutes`, `findEndpointsByIds` с sentinel auth и без audit-спама);
  - `DiagnosticsQueries::inspectRoutesHealth` (БЕЗ `assertOutsideTransaction()`, ability `'catalog.route.read'`, + `LazyDiagnosticsQueries`);
  - `Proxyma\Contracts\Execution\AttemptProofQueries` (+3 transaction-safe метода: `isDispatchRefusedNotSent`, `hasAuthorizedAttempt`, `isPermitReservedUnclaimed`);
  - обновить `resources/contracts/php-api.json`.
- **PR 2.2 (`proxyma`, опц. по `ToDo/3`):** нативная изоляция `probe:*` бюджетов + фикс `pxm_budgets.inflight` leak (аддитивно, в том же миноре).
- **Gate 2:** `make gate && make test && make test:pg` в `proxyma`; релиз `v1.1.0`.
- **PR 2.3 (`agelto`):** только пин `proxyma` `1.1.0` (`docker/private-vendors.lock.json`, `composer.json` exact `"1.1.0"`, `composer.lock`), без использования новых методов. DoD: `make vendor:sync && make vendor:check && bash docker/tests/vendor-contract.sh && make core-quality`. Откат: revert пина (минор аддитивный).

### Фаза 3. `controllm` — Создание репозитория и переключение `agelto` (5–7 дней)
- **Предусловие:** клонировать `https://github.com/axiomasoft/controllm.git` в `/home/vostrikov/projects/packages/controllm`, заархивировать старый коммит `10adc045` в ветку `old` (`git checkout -b old && git push -u origin old`), очистить `main` через `git rm -rf .` и коммит; настроить RO deploy-ключ `github-controllm`.
- **PR 3.1 (`controllm`):** Инициализация монорепо (`packman.json` с `internal_ownership_groups` и **явным списком 17 таблиц**, `README.md`/`CHANGELOG.md` во всех 3 sub-пакетах, 0 `config()` вне `/Config/`/`/Laravel/`). `packages/core`: 6 миграций `2026_12_12_00000{1..6}_create_controllm_*` с **file-level anchor-guard**, параметризованный `{$p}request_identity_guard()`, `DirectHttpTransport`/`DirectSendGate`, `SmartTargetResolver` (фазы Static/Locked) + `Rules/*`, `#[Api]` модели, `SchemaTables`, `SchemaSql`, `SpendScopeLockKey`, zero-binding boot.
- **PR 3.2 (`controllm`):** `packages/filament` (DENY по умолчанию, `SubjectLinkResolver`) и `packages/proxyma-bridge` (`ProxymaPreparedTransport`, `ProxymaSendGate`, `ProxymaDispatchProofVerifier` поверх `AttemptProofQueries`, `ProxymaPolicyFilter`); тег `v1.0.0`.
- **Gate 3A (`controllm`):** `packman gate` (16 гейтов), `phpstan level: max`, Zero-Peer CI (без `proxyma-core` и `filament`), PG17 финансовые/concurrency тесты, golden-паритет ранжирования.
- **Подготовка PR 3.3 (до merge, на СТАРОМ коде):** снять с prod **2 литерала**: `md5(pg_get_functiondef('llm_request_identity_guard()'::regprocedure))` и `indexdef` `llm_routing_policies` -> вписать в `02` §4.3 шаг 0.1 и шаг 3 (`billing_tier` уже проверена по коду: `llm_accounts.billing_tier`); снять golden-фикстуру ранжирования; `ls database/migrations | awk '$0 > "2026_12_11_235900"'` — ни один файл не ссылается на старые имена `llm_*`.
- **PR 3.3 (`agelto`):** 10-файловая регистрация вендора `controllm`, фикс `2026_07_04_100029` (литерал `'llm_prompts'`), `database/migrations/2026_12_11_235900_adopt_controllm_schema.php` (одна транзакция, шаги 0–5 `02` §4.3, исторический бэкфилл `llm_call_scopes` из `prc_analysis_llm_requests`, `down()` = `LogicException`), `ControLlmServiceProvider` (`loadMigrationsFrom`) + `AgeltoControLlmPlugin`, механическая смена импортов (226 файлов) + 17 адаптерных файлов, `SpendScopeLockKey`, обновление архитектурных тестов и `SchemaInventory`.
- **Gate 3B (`agelto`):** `make vendor:check && bash docker/tests/vendor-contract.sh && make core-quality` (все 35 тестов `ProcessCore/Llm`, `ProviderJointSendTest`, `PaidResponseKillTest`, `SmartTargetConcurrencyTest`) + CI `schema-parity` (fresh vs adopted, PG17, `02` §4.3 шаг 6) + `php artisan migrate` на пустой PG17 (порядок `historical -> adoption -> package no-op`).
- **Деплой PR 3.3 — stop-the-world (`02` §4.4, rolling запрещён):** (1) `pg_dump -Fc -t 'llm_*' -t prc_analysis_llm_requests`; (2) drain: `php artisan horizon:pause` -> ждать `send_claimed_at IS NOT NULL AND outcome IS NULL` = 0 (≤ 15 мин) -> `horizon:terminate` + стоп supervisor-воркеров (4 демона Process Core) и cron `schedule:run` -> `php artisan down --retry=60`; (3) код + `composer install --no-dev` -> `php artisan migrate --force`; (4) `php artisan llm:reservations:reconcile`, `ControLlmDoctorCheck`, повтор `trigger_map`, smoke `subscription_quota`-вызова (`— (подписка)`, `cost = 0`), счётчик `llm_call_scopes`; (5) `php artisan up` -> воркеры -> `horizon:continue`. Плановый простой ЕИС-воркеров согласуется заранее (runbook `docs/dev/runbooks/archive-run.md`, платный ИИ на паузе).
- **Откат PR 3.3:** до COMMIT — автоматический; после — **только** «предыдущий релиз кода + `pg_restore` дампа п.1» (никогда code-only).

### Фаза 4. `browsehub` — Создание репозитория, переезд воркера и переключение `agelto` (5–7 дней)
- **Предусловие:** клонировать публичный `https://github.com/axiomasoft/browsehub.git` в `/home/vostrikov/projects/packages/browsehub` (строгое правило: перед каждым `git push` прогонять `make leak-gate` = 0, без `.pem`/`.crx`/секретов).
- **PR 4.0 (`agelto`, в любой момент до PR 4.3):** скопировать существующие feature-тесты desktop-API в `tests/Feature/BrowseHub/LegacyDesktopV1ContractTest.php` + RPC-кейсы `desktop:config`/`desktop:next` — зелёные на СТАРОМ контроллере (golden-контракт `03` §5.3).
- **PR 4.1 (`browsehub` — Rust + MV3 + Packaging):** `worker/crates/{browsehub-core,browsehub-worker}`, `browsehub_core::env` (единственная точка чтения env, compat-префикс, `BROWSEHUB_DPAPI_LEGACY_*` автоперешифровка), dual-subscribe `browsehub:#`/`desktop:#`, нейтральный MV3, параметризованный packaging (0 `Agelto`/`AGELTO_*`/`html_card`/`card.mjs`!).
- **PR 4.2 (`browsehub` — PHP):** `packages/{core,filament,proxyma-bridge}` (4 таблицы `bh_*`, миграции `2026_12_12_00000{1..3}_create_browsehub_*`, `UNIQUE (consumer_key, idempotency_key)`, 2-фазный `ArtifactStorage`/`MultipartArtifactStorage`, `TaskLeaseGate::applyClaimFilter` (EXISTS, `FOR UPDATE OF t SKIP LOCKED`), `TaskLifecycleObserver::lockBeforeTask(Task, ?StagedArtifact)`, `CentrifugoOptions::$channelNamespaces`, `ProxymaRouteAdapter` с `CatalogAuthRunner` и batch `routesForEndpoints`).
- **Gate 4A (`browsehub`):** Rust `cargo test`/`clippy` (Linux+Windows), `node --test`, PHP `packman gate` (16 гейтов), Zero-Peer CI (без `proxyma-core`), Bridge CI с `proxyma-core v1.1.0`, Domain Leak Ban = 0 (портативный python3-скрипт `make leak-gate` с самотестом), conformance-векторы `title_regex`.
- **PR 4.3 (`agelto`):** 10-файловая регистрация вендора `browsehub`, фикс `2026_12_10_100000` (литерал `'prc_desktop_download_tasks'`), `2026_12_11_235910_migrate_prc_desktop_to_browsehub.php` (`03` §4.4: строго **до** пакетных `2026_12_12_00000{1..3}` с anchor-guard; guards, дроп FK, перенос всех 31 колонки с сохранением id, rename constraint/index/sequence, перекодирование error-кодов, `prc_browsehub_task_links`), реентрантный `ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ`, переходный `docker/browsehub/centrifugo.json` + `compose.desktop-control*.yml`, Nginx `03` §5.4, `LegacyDesktopV1CompatibilityController` (+ метрика `browsehub_legacy_v1_requests_total`), `browsehub.centrifugo.channel_namespaces=['browsehub','desktop']`, переключение 19 потребителей (вкл. `DesktopTaskError.php`), `SchemaInventory`, удаление `tools/desktop-worker/`.
- **Деплой PR 4.3 (сервер всегда впереди клиентов, `03` §5.2 шаги 1–6):** `pg_dump -Fc -t 'prc_desktop_*'` -> пауза браузерных стадий и `leased` = 0 -> стоп `centrifugo` -> деплой + `php artisan migrate --force` -> старт `centrifugo` + probe `configurationChanged` (строка уходит из `bh_control_outbox` ≤ 5 s) -> снять паузу.
- **Откат PR 4.3:** до шага 6 (снятие паузы) — restore дампа + прежний релиз; после — только forward-fix (compat-контроллер держит старые станции).
- **PR 4.4 (Rollout воркстанций, `03` §5.2 шаги 7–9):** по станции `browsehub-worker` + env-маппинг (`03` §9.2) + alias native host -> `browsehub-worker doctor` (`token_decrypt_ok`, `native_hosts_ok`); `.crx` `1.3.0` (тот же ключ -> тот же ID) + `updates.xml`; **двойной перезапуск профилей** через `agelto-desktop-worker profile-stop|profile-start --all` -> `extension_versions_ok`.
- **Gate 4B (`agelto`):** `make vendor:check && make core-quality` + `LegacyDesktopV1ContractTest` зелёный на compat + smoke-прогон ЕИС `listing -> detail -> download` + doctor `browsehub.centrifugo_partitions_match`.

### Фаза 5. Финальная очистка и сквозной аудит (1–2 дня)
- **Гейт входа в PR 5.1:** `browsehub_legacy_v1_requests_total` = 0 за 24 ч **И** `browsehub-worker doctor` зелёный на всех станциях **И** `extension_versions_ok` (= 1.3.0) на всех профилях.
- **PR 5.1 (`agelto`):** `pg_dump -Fc` legacy-таблиц -> удаление `LegacyDesktopV1CompatibilityController`, legacy-блоков `/api/desktop/v1/*` в Nginx, namespace `desktop` в `centrifugo.json` (`channel_namespaces=['browsehub']`, RPC-proxy -> `/api/browsehub/v1/centrifugo/rpc`), `DROP TABLE prc_desktop_download_tasks_legacy, prc_desktop_captures`, удаление alias native host `ru.agelto.desktop` и env `BROWSEHUB_{NATIVE_HOST_ALIASES,LEGACY_JOBS_SUBDIRS,DPAPI_LEGACY_*,COMPAT_ENV_PREFIX}`, перевод станций на `org.axiomasoft.browsehub` и `BROWSEHUB_*`. Откат: необратим по данным -> restore дампа legacy-таблиц + revert.
- **PR 5.2 (Кросс-проверка совместимости с `ToDo/3`, `ToDo/8`, `ToDo/9`, `ToDo/10`):** проверка `llm_provider_calls.{failure_code,timeout_phase}`, Layer 1 + Layer 2 RFC 6902 Overlay (`EstimatePatchOverlayService`, `prc_estimate_patches`), SHA-256 пинов (`make core-manifest-sync`), планировщика прокси и бенчмарка смет.
- **Gate 5 (Final Acceptance):** Все **6 репозиториев** (`packman`, `proxyma`, `agenthub`, `controllm`, `browsehub`, `agelto`) проходят полные CI-гейты, `make vendor:check`, `vendor-contract.sh`, `ci-contract.sh`, `php artisan doctor` и Zero-Peer проверки.

### 5.1. Матрица отката (сводно)
| PR | Обратимость | Механизм отката |
| :--- | :--- | :--- |
| 0.1–0.2, 1.1–1.4 | обратимо | предыдущий образ `agenthub` (`0009` expand-only) |
| 1.5, 2.3 | обратимо | revert PR (конфиг / пин) |
| 2.1–2.2 | обратимо | `agelto` остаётся на пине `1.0.x` до PR 2.3 |
| 3.3 | **необратимо после COMMIT** | предыдущий релиз + `pg_restore` (`pre_controllm.dump`) |
| 4.3 | обратимо до шага 6 | restore `prc_desktop_*` дампа + прежний релиз; после — forward-fix |
| 4.4 | обратимо | compat-контроллер обслуживает старые станции; откат станции = прежний бинарник воркера; `.crx` откатывается только выпуском версии > 1.3.0 (Chromium не понижает версию) |
| 5.1 | **необратимо по данным** | restore дампа legacy-таблиц + revert |
