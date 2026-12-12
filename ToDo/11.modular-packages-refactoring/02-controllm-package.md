# 02. `controllm` — Механический план выделения `axiomasoft/controllm-*`

Целевой репозиторий: **`/home/vostrikov/projects/packages/controllm`** (`axiomasoft/controllm-monorepo`).
Эталонная структура: `/home/vostrikov/projects/packages/proxyma` (`9daa56a`) + `/home/vostrikov/projects/packages/packman` (`3b43269`).
Предусловие для `proxyma-bridge`: **`axiomasoft/proxyma-core v1.1.0`** (`AttemptProofQueries`).
Сквозные контракты с `proxyma` и `agenthub`: [05-cross-package-contracts.md](./05-cross-package-contracts.md).

---

## 1. Архитектура монорепозитория и соответствие всем 16 гейтам Packman

Репозиторий `controllm` содержит **3 независимых Composer-пакета** в одном монорепозитории (`controllm-core` **не требует** ни `filament`, ни `proxyma-core`):

1. **`axiomasoft/controllm-core`** (`packages/core`, PSR-4 `ControLlm\`, `packman.json type: "domain"`, `composer extra.packman.package-type: "core"`, `error-prefix: "controllm"`):
   - **Компактное строгое ядро**: каталог провайдеров/моделей/аккаунтов/целей (`llm_*`), неизменяемый Request/Call/Budget Ledger с PostgreSQL-триггерами и `CHECK`-инвариантами, честный учёт `subscription_quota` (`— (подписка)`, `cost = 0`) vs `metered_api`, запрет `free_noncommercial`, резервирование и сверка зависших `unknown` (`llm:reservations:reconcile`), кэш файлов и контекста (`llm_file_assets`, `llm_context_caches`), трекер асинхронных операций (`llm_async_operations`), компилятор строгих JSON-схем и `PromptComposer`.
   - **Конструктор процессов под любой хост**:
     - Встроенный прямой HTTP-транспорт (`DirectHttpTransport` + `DirectSendGate`) — работает out-of-the-box без `proxyma-core`.
     - Подключаемые провайдеры через Packman-слот `ProviderDriver` (встроены `openai`, `gemini`, `agenthub`; хост может добавить `anthropic`/`vllm`/`bedrock`).
     - Декомпозированный `SmartTargetResolver` с Packman-слотами `TargetEligibilityRule`, `TargetScoringRule`, `PurposeAliasResolver` и обобщённым `spendScopeKey: ?string`.
     - Универсальная привязка к сущностям хоста через `Packman\Panels\Data\Subjects\{SubjectNode, SubjectChain}` + непрозрачный `consumer_correlation_id` + версионируемые `context_json jsonb` + паттерн внешних таблиц-связок.
     - Настраиваемый префикс таблиц `TablePrefix` (дефолт **`llm_`** — zero-rename adoption БД `agelto`, при этом любой другой хост может задать свой префикс).
2. **`axiomasoft/controllm-filament`** (`packages/filament`, PSR-4 `ControLlm\Filament\`, `type: "integration"`):
   - Filament 5 плагин `ControLlmPlugin` (по образцу `ProxymaPlugin`), полностью отвязанный от `AzGuard`, `AdminNavigationGroup`, `App\Models\User`, `AiDocumentType` и `GoldenEvalGateAction`.
3. **`axiomasoft/controllm-proxyma-bridge`** (`packages/proxyma-bridge`, PSR-4 `ControLlm\ProxymaBridge\`, `type: "integration"`, `PluginManifest requires: ['axiomasoft.controllm', 'axiomasoft.proxyma']`):
   - Связка `controllm-core` + `proxyma-core v1.1.0` через **строго публичные контракты** (в т.ч. `Proxyma\Contracts\Execution\AttemptProofQueries` — **0 импортов `#[Internal] Proxyma\Infrastructure\Database\PackageSchema`**!), плюс `ProxymaSendLockCoordinator` и `ProxymaPolicyFilter` (`withoutProbeBudgets`).

### Обязательные правила Packman 16 Gates (учтены заранее)
- **`ConfigCompositionGate`:** НИ ОДНОГО вызова `config()` / `env()` / `Config::*` вне `/Config/`, `/Laravel/`, `/Console/`, `/Commands/`, `/Testing/` и `*ServiceProvider.php`! Все 10 текущих нарушителей (`BillingExportCsvReader`, `ReceiptStore`, `BillingReconciler`, `AgentHubConnection`, `LlmProviderFactory`, `ProviderBillingSyncService`, `LlmCallReadRepository`, `ExecutionTargetRepository`, `AsyncOperationRepository`, `ProviderWireRequest`) + `AgentHubWireCodec` и `SmartTargetResolver` получают скомпилированные readonly DTO (`*Options`) через DI из `Laravel/Registrars/*`!
  - **[ревью] Скрытый нарушитель:** `Infrastructure/Credentials/ConfigCredentialResolver.php` НЕ лежит в сегменте `/Config/` -> перенести в `Infrastructure/Config/ConfigCredentialResolver.php` (или получать `ControLlmOptions` через DI). `filament/src/ControLlmPlugin.php` — 0 `config()`, только fluent-API плагина (`->navigationGroup()`, `->authorizeUsing()`).
- **`AttributesArchitectureGate`:** КАЖДЫЙ класс/интерфейс/enum под `src/` размечен `#[Api(since: '1.0')]`, `#[Spi(..., since: '1.0')]` или `#[Internal]`. Все 8 Eloquent-моделей (`Infrastructure/Eloquent/*`) получают `#[Api(since: '1.0')]` (их используют `controllm-filament`, сидеры хоста и `ResolvedExecutionTarget`). **[ревью]** Но в сигнатурах Packman-слотов маршрутизации (`TargetEligibilityRule`/`TargetScoringRule`) Eloquent-модели **запрещены** — только readonly DTO `TargetCandidate`/`RoutingContext` (иначе lazy-loading = скрытый I/O внутри блокировок, см. раздел 5.2).
- **`OwnershipGate`:** в `controllm/packman.json` прописывается `"internal_ownership_groups": { "controllm": ["axiomasoft/controllm-core", "axiomasoft/controllm-filament", "axiomasoft/controllm-proxyma-bridge"] }`. Для хоста `agelto` выставляется публичный `#[Api] ControLlm\Database\SchemaTables::table(string $noun): string` отдельно от `#[Internal] PackageSchema`.
- **`ModuleLayoutGate`:** корневые каталоги `Attributes` (в `core`) и `Pages`, `Widgets`, `Internal` (в `filament`) явно декларируются в `packman.json -> packages[].owns` и `composer.json -> extra.packman.owns`. **[ревью] Механика:** шаг 0 — создать пустой скелет всех каталогов раздела 2 с одним `#[Internal]`-плейсхолдером, прогнать `vendor/bin/packman gate`, и КАЖДЫЙ корень из отчёта `ModuleLayoutGate` дописать в оба `owns` до переноса кода. В `proxyma-bridge` **0 классов в корне `src/`** (раскладка по `Transport/`, `Proof/`, `Policy/`, `Billing/`, `Plugins/`, `Laravel/`, см. раздел 2). ServiceProvider всех 3 пакетов — строго в `src/Laravel/`.
- **`TableOwnershipGate` / `TableWriteOwnershipGate` [ревью]:** `packman.json` пакета перечисляет **явный список 17 таблиц** (существительные из 4.1), а НЕ glob `llm_*` — иначе конфликт с хостовыми `llm_parsing_dictionaries`/`llm_parsing_dictionary_entries` (их явно декларирует `agelto`). В `agelto` после переноса 0 прямых записей в 17 таблиц: `LlmEstimateSeeder`/`LocalLlmRouteSeeder`/манифесты пишут через `#[Api]` `ExecutionTargetRepository::upsertAccount()`, `LlmRoutingPolicyRepository::upsert()`, `PromptStoreRepository`; `PipelineRunStateRepository` перестаёт трогать `llm_provider_call_states` (pruning переезжает в `CallScopeRepository::pruneExpired()`, раздел 4.1 п.17).
- **Длина идентификаторов [ревью]:** ВСЕ имена индексов/constraint/триггеров/функций задаются явно (без автогенерации Laravel) и укладываются в 63 байта при максимальном префиксе `abcdefg_` (8 символов) — PG молча обрезает длинные имена, что ломает паритет fresh vs adopted. Тест с `TablePrefix=abcdefg_` обязателен.
- **`PackageDocsGate`:** КАЖДЫЙ из 3 sub-пакетов (`core`, `filament`, `proxyma-bridge`) имеет `README.md`, `CHANGELOG.md`, `resources/contracts/php-api.json`, `"type": "library"` и `"description"`.

---

## 2. Целевая полная структура файлов и папок `/home/vostrikov/projects/packages/controllm`

```text
/home/vostrikov/projects/packages/controllm/
├── composer.json                                 # axiomasoft/controllm-monorepo
├── packman.json                                  # profile: laravel-package, packages[].type: domain|integration, internal_ownership_groups, provider_max_lines: 80
├── Makefile                                      # lint, analyse, gate, php-api, error-codes, config-schema, test, test:pg
├── phpstan.neon                                  # level: max + packman-devtools + larastan + phpstan-strict-rules
├── phpunit.xml
├── pint.json
├── rector.php
├── .github/workflows/quality.yml                 # Job 1: static + packman gate + Zero-Peer unit (без proxyma-core!); Job 2: PG17 rig
├── AGENTS.md
├── README.md
└── packages/
    ├── core/                                     # === axiomasoft/controllm-core (PSR-4: ControLlm\) ===
    │   ├── composer.json                         # type: library, extra.packman.package-type: core, owns: [..., Attributes], suggest: proxyma-core
    │   ├── README.md                             # ОБЯЗАТЕЛЕН (PackageDocsGate)
    │   ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН (PackageDocsGate)
    │   ├── config/controllm.php                  # connection, table_prefix='llm_', logging, receipts, wire, agenthub, routing, billing, locks
    │   ├── database/
    │   │   ├── migrations/
    │   │   │   ├── 2026_12_12_000001_create_controllm_catalog_tables.php         # providers, models, accounts, account_quota_snapshots
    │   │   │   ├── 2026_12_12_000002_create_controllm_prompts_table.php          # prompts (scope_key)
    │   │   │   ├── 2026_12_12_000003_create_controllm_request_ledger_tables.php  # budget_accounts, budget_periods, provider_requests, provider_calls (+ failure_code/timeout_phase), budget_reservations, financial_actions + {$p}request_identity_guard()
    │   │   │   ├── 2026_12_12_000004_create_controllm_assets_tables.php          # file_assets, context_caches
    │   │   │   ├── 2026_12_12_000005_create_controllm_routing_and_async_tables.php # execution_targets, routing_policies (scope_key + criteria jsonb + revision), async_operations (+ webhook_event_ids)
    │   │   │   └── 2026_12_12_000006_create_controllm_call_scopes_table.php      # call_scopes (spend_scope_key + provider_state jsonb)
    │   │   ├── factories/                        # LlmCallFactory, PromptFactory, ProviderFactory, LlmAccountFactory, LlmModelFactory
    │   │   └── seeders/ControLlmCatalogSeeder.php# базовый сидер провайдеров/моделей + llm_budget_accounts (0 сметных политик!)
    │   ├── resources/
    │   │   ├── contracts/{error-codes.json,php-api.json}
    │   │   └── schemas/{config.schema.json,agenthub_catalog.v1.schema.json}
    │   ├── src/
    │   │   ├── Attributes/{Description,ExcludeFromProviderSchema}.php
    │   │   ├── Application/
    │   │   │   ├── Actions/{ActivateLlmAccountAction,RecordAccountTopUpAction}.php
    │   │   │   ├── AgentHub/{AgentHubCatalogSynchronizer,AgentHubConnection,AgentHubJobClient}.php
    │   │   │   ├── Billing/{AccountSpendWindowReader,BillingExportCsvReader,BillingReconciler,LlmSpendReporter,OpenAiCostsClient,ProviderBillingSyncService,ReportMoney,TrackingUsageSource}.php
    │   │   │   ├── Cache/ProviderAssetManager.php
    │   │   │   ├── Execution/{AssetRecoveryPolicy,ProviderCodecs,ProviderDispatch,ProviderGenerationInput,ProviderOperationPlan,ProviderTransportOutcome,ProviderWireRequest,ReceiptPolicies,ReceiptStore,RequestLedger,SendClaimResult,StructuredCallExecutor}.php
    │   │   │   ├── Prompts/{LlmPayloadReader,PromptCanonReader,PromptCanonSynchronizer,PromptComposer}.php
    │   │   │   ├── Providers/{AgentHubReceiptPolicy,AgentHubWireCodec,GeminiAssetClient,GeminiAssetReceiptPolicy,GeminiGenerateContentClient,GeminiInteractionsClient,GeminiWireCodec,LlmProviderFactory,OpenAiChatCompletionsClient,OpenAiFileClient,OpenAiReceiptPolicy,OpenAiResponsesClient,ProviderDriverRegistry}.php
    │   │   │   ├── Routing/
    │   │   │   │   ├── SmartTargetResolver.php   # компактное ядро (~750 LOC) + конвейер правил
    │   │   │   │   ├── RoutingRulePipeline.php    # #[Internal]: фазы Static/Locked, детерминированный порядок, ранжирование (раздел 5.2)
    │   │   │   │   ├── SpendScopeLockKey.php     # #[Api]: единый строковый ключ advisory-lock для хоста
    │   │   │   │   ├── Rules/{ActiveAvailabilityRule,BillingTierGuardRule,ContextWindowRule,PaidApiFallbackRule,ProviderPromptLimitRule}.php # Static, публичные guard-правила
    │   │   │   │   ├── Budget/{QuotaWindowCheck,SpendBudgetCheck}.php # #[Internal] Locked-фаза (НЕ слот)
    │   │   │   │   └── Policies/DefaultRetryEligibilityPolicy.php
    │   │   │   ├── Schema/{CanonicalJson,CanonicalSchemaValidator,ContractAttributeReader,DataTypeGraph,JsonSchemaGenerator,OpenAiStrictSchemaCompiler,ProviderSchemaCompiler,SchemaConstraints}.php
    │   │   │   └── Validation/{SemanticValidator,StructuredTaskValidator}.php
    │   │   ├── Configuration/{ControLlmOptions,AgentHubOptions,BillingOptions,LocksOptions,LoggingOptions,ReceiptsOptions,RoutingOptions,WireOptions}.php # pure OptionsFactory (0 config()!)
    │   │   ├── Contracts/
    │   │   │   ├── AgentHub/{AgentHubCatalogTransport,AgentHubWebhookTransport,AsyncOperationWake}.php
    │   │   │   ├── Authorization/{Authorizer,TenantContextResolver}.php
    │   │   │   ├── Billing/{OpenAiCostsTransport,SpendScopeResolver,UsageSource}.php
    │   │   │   ├── Events/{LlmAlertNotifier,LlmIncidentGateway}.php
    │   │   │   ├── Execution/{AssetReceiptPolicy,HeaderAwareReceiptPolicy,ReceiptPolicy,RetryEligibilityPolicy}.php
    │   │   │   ├── Prompts/{DocumentScope,LlmPurpose,PromptContextProvider,PromptScopeRegistry,PromptStep,ReusableCorrectionProvider}.php
    │   │   │   ├── Providers/{AssetStorageClient,BillingSyncAdapter,ProviderDriver,ProviderWireCodec}.php
    │   │   │   ├── Routing/{PurposeAliasResolver,TargetEligibilityRule,TargetScoringRule}.php
    │   │   │   ├── Security/{CredentialResolver,SecretRedactor}.php
    │   │   │   ├── Settings/RoutingSettingsProvider.php
    │   │   │   ├── Transport/{PreparedTransport,ProviderSendGate}.php
    │   │   │   └── Validation/StructurallyValidatable.php
    │   │   ├── Database/{ControLlmMigration,ControLlmSchemaSets,PackageSchema,SchemaSql,SchemaTables}.php # SchemaTables + SchemaSql #[Api] (SQL триггеров для adoption хоста), PackageSchema #[Internal]
    │   │   ├── Diagnostics/ControLlmDoctorCheck.php
    │   │   ├── Domain/
    │   │   │   ├── Dto/{AgentHub/*,Billing/*,Cache/*,Execution/*,Prompt/*,Reporting/*,Requests/*,Routing/*,Schema/*} # + Execution/TransportMetrics.php, Routing/{TargetCandidate,RoutingContext,RuleVerdict,RetryCandidate,RetryDecision}.php
    │   │   │   └── Enums/{AsyncOperationStatus,AuthHeaderScheme,ComplexityTier,DocumentTypeScope,FinishReason,LlmAccountStatus,OperationPurpose,PurposeAliasContext,ProviderErrorCode,ProviderErrorKind,ProviderSendDenial,ProviderTransportFailure,ReceiptOutcome,StructuredDisposition}.php
    │   │   ├── Errors/{ControLlmErrorCode,ControLlmProblemDefinitions,BillingExportUnreadable,DispatchWindowExpiredException,InvalidSchemaException,OperationDenied,ReceiptUnavailable,UnknownProviderDriver,UnsupportedConsumer}.php
    │   │   ├── Infrastructure/
    │   │   │   ├── Config/{ConfigCredentialResolver,ConfigRoutingSettingsProvider}.php # единственное место config() вне Laravel/
    │   │   │   ├── Database/{SqlRow,TransactionGuard}.php
    │   │   │   ├── Eloquent/{ExecutionTarget,LlmAccount,LlmAccountQuotaSnapshot,LlmCall,LlmModel,LlmRoutingPolicy,Prompt,Provider}.php # ВСЕ #[Api(since: '1.0')]!
    │   │   │   ├── Repositories/{Async/*,Cache/*,Catalog/*,Request/*,LlmCallReadRepository,LlmProviderReadRepository,PromptReadRepository,PromptStoreRepository}.php # Request/CallScopeRepository (pruneExpired)
    │   │   │   ├── Security/DefaultSecretRedactor.php
    │   │   │   ├── Time/Monotonic.php
    │   │   │   └── Transport/{DirectHttpTransport,DirectSendGate}.php # STANDALONE без Proxyma!
    │   │   ├── Laravel/
    │   │   │   ├── ControLlmServiceProvider.php  # <= 80 строк! RegistersPackageRegistrars, БЕЗ loadMigrationsFrom()
    │   │   │   ├── TablePrefixResolver.php
    │   │   │   ├── Console/{ReconcileUnknownReservationsCommand,RegisterAgentHubWebhookCommand,SyncAgentHubCatalogCommand,SyncProviderBillingCommand,PruneCachesCommand,CostReportCommand,CostReconcileCommand,SyncPromptsCommand}.php
    │   │   │   ├── Http/Controllers/AgentHubWebhookController.php
    │   │   │   ├── Jobs/SyncAgentHubCatalogJob.php
    │   │   │   └── Registrars/{ControLlmCatalogRegistrar,ControLlmExecutionRegistrar,ControLlmRoutingRegistrar,ControLlmAgentHubRegistrar}.php
    │   │   ├── Panels/ControLlmPanelProvider.php
    │   │   └── Plugins/ControLlmCorePlugin.php   # manifest id: axiomasoft.controllm
    │   └── tests/                                # Zero-Peer без proxyma-core и без filament!
    │
    ├── filament/                                 # === axiomasoft/controllm-filament (PSR-4: ControLlm\Filament\) ===
    │   ├── composer.json                         # type: library, owns: [..., Pages, Widgets]
    │   ├── README.md                             # ОБЯЗАТЕЛЕН
    │   ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН
    │   ├── resources/{contracts/php-api.json,lang/{en,ru}/controllm.php,views/pages/prompt-composition-page.blade.php}
    │   ├── src/
    │   │   ├── Laravel/ControLlmFilamentServiceProvider.php # <= 80 строк
    │   │   ├── ControLlmPlugin.php           # fluent: authorizeUsing(Closure), navigationGroup(string); по умолчанию DENY (fail-closed)
    │   │   ├── Contracts/{PromptScopePresentation,ResourceActionExtension,SubjectLinkResolver}.php # SubjectLinkResolver заменяет ссылки на AnalysisResource
    │   │   ├── Internal/ControLlmSurfaceGate.php
    │   │   ├── Pages/PromptCompositionPage.php
    │   │   ├── Resources/{Providers/*,LlmModels/*,LlmAccounts/*,LlmRoutingPolicies/*,ExecutionTargets/*,Prompts/*}
    │   │   ├── Support/DefaultPromptScopePresentation.php
    │   │   └── Widgets/LlmSpendChartWidget.php
    │   └── tests/
    │
    └── proxyma-bridge/                           # === axiomasoft/controllm-proxyma-bridge (PSR-4: ControLlm\ProxymaBridge\) ===
        ├── composer.json                         # type: library, require: controllm-core, proxyma-core ^1.1
        ├── README.md                             # ОБЯЗАТЕЛЕН
        ├── CHANGELOG.md                          # ОБЯЗАТЕЛЕН
        ├── resources/contracts/php-api.json
        ├── src/
        │   ├── Laravel/ControLlmProxymaBridgeServiceProvider.php # <= 80 строк
            │   ├── Plugins/ControLlmProxymaPlugin.php # manifest id: axiomasoft.controllm-proxyma, requires: ['axiomasoft.controllm', 'axiomasoft.proxyma']
            │   ├── Contracts/ProxymaSendLockCoordinator.php
            │   ├── Transport/{ProxymaAgentHubTransport,ProxymaPreparedTransport,ProxymaSendGate}.php # sendOnce one-shot + fingerprint; 2-методный ProviderSendGate
            │   ├── Proof/ProxymaDispatchProofVerifier.php # Proxyma\Contracts\Execution\AttemptProofQueries (0 PackageSchema!)
            │   ├── Billing/ProxymaOpenAiCostsTransport.php
            │   └── Policy/ProxymaPolicyFilter.php     # withoutProbeBudgets()
        └── tests/
```

---

## 3. Полная механическая таблица переноса файлов из `agelto` в `controllm`

| Источник в `agelto` | Кол-во | Целевое расположение | Действие | Точные правки / разрыв сцеплений |
| :--- | :---: | :--- | :---: | :--- |
| `app/Models/Llm/{Provider,LlmModel,LlmAccount,LlmAccountQuotaSnapshot,ExecutionTarget,LlmRoutingPolicy,LlmCall,Prompt}.php` | 8 | `controllm/packages/core/src/Infrastructure/Eloquent/` | `MOVE` | Разметить все 8 `#[Api(since: '1.0')]`; таблицы через `SchemaTables::table(...)`. Сохранить `BANNED_BILLING_TIER = 'free_noncommercial'`, `VERIFIED_*_TIERS`, read-only guard на `LlmCall`. |
| `app/Models/Llm/{ParsingDictionary,ParsingDictionaryEntry}.php`, `ParsingDictionaryObserver.php`, `ParsingDictionaryRepository.php` | 4 | **Остаётся в `agelto`** | `KEEP_IN_AGELTO` | 4 из 5 `KINDS` обслуживают 6 детерминированных сметных Excel-сервисов + `SafeRegex` + `resources/estimates/ai/dictionaries/*.json` + `Cache::store('redis')`. |
| `app/Repositories/Llm/` (остальные 13 файлов) | 13 | `controllm/packages/core/src/Infrastructure/Repositories/` | `MOVE & CLEAN` | 1) `RequestRepository.php:378`: убрать raw SQL `prc_analysis_runs`, писать `spend_scope_key` в `{$p}call_scopes` **в той же транзакции и под тем же scope advisory-lock, что и `INSERT` резерва** (иначе параллельный резолвер не увидит in-flight резерв -> перерасход `max_cost_per_scope`). Строка scope-only пишется с `expires_at = NULL`; `expires_at` выставляется ТОЛЬКО вместе с `provider_state`. Ключ строится хостом (`agelto`: `'doc_ver:' . $documentVersionId`) и передаётся в `RoutingRequest::$spendScopeKey` ДО открытия транзакции.<br>2) `LlmRoutingPolicyRepository.php:19,37-42,63-66,91-92`: делегировать `PurposeAliasResolver`, переписать SQL-фильтры и ORDER BY по таблице отображения 4.1 п.6 (`(criteria->>'min_pages')::int` / `(criteria->>'max_pages')::int` / `(criteria->>'requires_raw_pdf_vision')::boolean`, без `NULLIF`) + tie-breaker `id ASC`, `document_type -> scope_key`.<br>3) `AsyncOperationRepository:10,44`, `LlmCallReadRepository:49`, `ExecutionTargetRepository:150`: убрать `LlmRoutingSettings` и `config()` -> DI `RoutingSettingsProvider` + `*Options` (`ConfigCompositionGate`!).<br>4) `ExecutionTargetRepository::upsertAccount()`: сохранить атомарный `INSERT INTO llm_budget_accounts ON CONFLICT DO NOTHING`.<br>5) `revision` инкрементирует DB-триггер `{$p}routing_policy_revision` (4.1 п.6) — в PHP вручную НЕ трогать. |
| `app/Services/Llm/Execution/{PreparedProviderTransport,ProviderDispatch,ProviderTransportOutcome}.php` | 3 | **SPLIT:** `ProviderDispatch`, `ProviderTransportOutcome` -> `controllm-core`; `PreparedProviderTransport` -> `controllm-proxyma-bridge` (`ProxymaPreparedTransport`) | `SPLIT` | Единственные 3 файла с `Proxyma`:<br>• `PreparedTransport::sendOnce(ProviderWireRequest $wire)` сохраняет проверку `$wire->fingerprint`;<br>• `ProviderDispatch` ловит `DispatchWindowExpiredException`, проверяет `$e->provedNotSent && $e->transportAttemptId === $operation->physicalCallId && $call->authorization->sameAuthorityAs($operation) && $call->claimed` (**[ревью]** loose `==` объектов заменён строгим `AuthorizedProviderOperation::sameAuthorityAs()` — `===` по `physicalCallId`, `logicalRequestId`, `requestEpoch`, `accountId`, `wireFingerprint`; PHP `==` считает `'1e3' == '1000'`), вызывает `DB::transaction()` -> `$this->requests->interruptLocked($call, provedNotSent: $proved)` (**идемпотентно**: `SELECT ... FOR UPDATE` строки вызова, повторная проверка `send_claimed_at IS NOT NULL AND sent_at IS NULL AND outcome IS NULL`; иначе no-op — гонка с `llm:reservations:reconcile`/поздним receipt) -> `new SendClaimResult(null, $proved ? ProviderSendDenial::Dependency : ProviderSendDenial::PolicyReview)`;<br>• `ProviderTransportOutcome` переходит на fail-closed поля `metrics`, `responseHeadReceived`, `cancelledBeforeDispatch`, `proxyAuthFailed`, `transportAttachment` (1:1 сохраняя `isPreSendFailure()` и `hasPositivePreSendProof()`!). |
| `app/Services/Llm/Execution/` (остальные 14 файлов) | 14 | `controllm/packages/core/src/Application/Execution/` | `MOVE & CLEAN` | `ProviderWireRequest.php:84,88`, `ReceiptStore.php:59,86,102`: убрать `agelto-` и `config()` -> DI `WireOptions` / `ReceiptsOptions`! `StructuredCallExecutor.php:13`: `LogChannel` -> PSR-3 `LoggerInterface`. `RequestLedger.php:22`: `?int $documentVersionId` -> `?string $spendScopeKey`. `ProviderSendGate` сохраняет ровно 2 метода (`claimSend`, `recordTransportOutcome`). |
| `app/Services/Llm/Routing/SmartTargetResolver.php` (1701L) | 1 | `controllm/packages/core/src/Application/Routing/SmartTargetResolver.php` + `Rules/*` | `DECOMPOSE` | Вынести доменные хардкоды: 3 в Packman-слоты `AgeltoControLlmPlugin` + исключение `screening` в `RoutingOptions::$paidFallbackExemptPurposes` (раздел 5.2), `LocksOptions` через DI (0 `config()`!), строго сохранить порядок PG-блокировок (5.1) и пройти golden-паритет (5.3)! |
| `app/Services/Llm/Providers/` (11) + `LlmProviderFactory.php` | 12 | `controllm/packages/core/src/Application/Providers/` | `MOVE & CLEAN` | `AgentHubWireCodec.php:65`: убрать `'agelto_window_v1'`/`'agelto_estimates_v1'` -> из `ProviderOperationPlan` / `AgentHubOptions` (DI, 0 `config()`!). `GeminiAssetClient:36`, `OpenAiFileClient:54`: `WireOptions->boundaryPrefix`. `LlmProviderFactory:56,60`: DI `ControLlmOptions` (0 `config()`!). `LogChannel` -> `LoggerInterface`. |
| `app/Services/Llm/AgentHub/` (6) | 6 | `controllm/packages/core/src/Application/AgentHub/` & `Contracts/AgentHub/` | `MOVE & CLEAN` | `AgentHubCatalogSynchronizer:8,33`: `LoggerInterface` + пакетный путь `resources/schemas/agenthub_catalog.v1.schema.json`. `AgentHubConnection:8,28,30,34`: `RoutingSettingsProvider` + `AgentHubOptions` (0 `config()`!). `AgentHubJobClient:148`: `WireOptions->boundaryPrefix`. `AgentHubWebhookWake` -> `AsyncOperationWake`. |
| `app/Services/Llm/Billing/` (3) + root Billing/Report/Prompt/Payload (9) | 12 | `controllm/packages/core/src/Application/{Billing,Prompts}/` | `MOVE & CLEAN` | `AccountSpendWindowReader:198-228`: `documentSpentMicros(int $documentVersionId)` -> `scopeSpentMicros(string $spendScopeKey): string`; текущий `EXISTS(prc_analysis_llm_requests ⋈ prc_analysis_runs) OR EXISTS(llm_provider_call_states)` заменяется ровно на:<br>`SELECT COALESCE(SUM(COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)), 0)::numeric(24,8) AS amount FROM {$p}call_scopes s JOIN {$p}provider_calls c ON c.physical_call_id = s.physical_call_id JOIN {$p}budget_reservations r ON r.id = c.reservation_id WHERE s.spend_scope_key = ? AND c.outcome IS DISTINCT FROM 'not_sent'`<br>(формула суммы и фильтр `not_sent` — 1:1; паритет гарантируется проверкой 4.3 шаг 7). `BillingExportCsvReader:110`, `BillingReconciler:59`, `ProviderBillingSyncService:11,46`: заменить `config()` & `LogChannel` на DI `BillingOptions` & `LoggerInterface`. |
| `app/Services/Llm/Cache/ProviderAssetManager.php`, `Validation/` (2) | 3 | `controllm/packages/core/src/Application/{Cache,Validation}/` | `MOVE` | Чистые. |
| `app/Services/Llm/Schema/` (8 из 9) + `app/Attributes/Ai/*` (2) | 10 | `controllm/packages/core/src/Application/Schema/` + `src/Attributes/` | `MOVE` | `PromptContextGenerator.php` (`estimate_column_headers`) **остаётся в `agelto`** как реализация `PromptContextProvider`. |
| `app/Services/Llm/Settings/SafeLlmSettings.php` + `app/Settings/LlmRoutingSettings.php` | 2 | **SPLIT:** `RoutingSettingsProvider` + `ConfigRoutingSettingsProvider` в пакете; `LlmRoutingSettings` (`AgeltoSettings`) + `SpatieLlmRoutingSettingsAdapter` в `agelto` | `SPLIT` | Развязка от `spatie/laravel-settings`, `AgeltoSettings`, `ProcessLaneSettingsSynchronizer` и `prc_settings`. |
| `app/Services/Llm/Contracts/` (8) | 8 | `controllm/packages/core/src/Contracts/` | `MOVE & EXTEND` | Расширить `PromptScopeRegistry` для `controllm-filament`. |
| `app/Dto/Llm/**` (56) | 56 | `controllm/packages/core/src/Domain/Dto/` | `MOVE & CLEAN` | `documentVersionId -> spendScopeKey: ?string`; убрать упоминание `partitioning.minio_lifecycle`; добавить `Execution/TransportMetrics.php`. |
| `app/Enums/Llm/` (19 файлов) | 19 | **13 enums** -> `Domain/Enums/`<br>**3 интерфейса** (`DocumentScope`, `LlmPurpose`, `PromptStep`) -> `Contracts/Prompts/`<br>**3 доменных enum** (`CoreLlmPurpose`, `CorePromptStep`, `TaskPurpose`) -> `agelto` (`App\Enums\Procurement\Ai\*`) | `SPLIT` | В `PromptStep.php:7,23`: **удалить `use App\Enums\Procurement\Ai\AiDocumentType`**, вернуть `: DocumentScope`! |
| `app/Exceptions/Llm/` (6) | 6 | `controllm/packages/core/src/Errors/` | `MOVE & CLEAN` | `BillingExportUnreadable:7`, `UnknownProviderDriver:7`: заменить `extends OperationFailed` на `Packman\Errors\CodedException`. |
| `app/Actions/Llm/` (2), `app/Console/Commands/Llm/` (4) + `Procurement/Ai/{Caches,CostReconcile,CostReport,PromptsSync}Command` (4), `AgentHubWebhookController`, `SyncAgentHubCatalogJob` | 12 | `controllm/packages/core/src/{Application/Actions,Laravel/*}/` | `MOVE & CLEAN` | `RecordAccountTopUpAction`: `Ramsey\Uuid\Uuid::uuid5`. Убрать `Agelto`/`openai-estimates` из описаний команд. Роут вебхука opt-in (`controllm.agenthub.webhook_route_enabled`). |
| `app/Support/{SqlRow,TransactionGuard,Monotonic,SecretRedactor}.php` | 4 | `controllm/packages/core/src/Infrastructure/*` (`#[Internal]`) | `COPY_INTERNAL` | Автономность ядра без `App\Support\*`. |
| `config/llm.php`, `LlmAccountManifest.php`, `LlmCatalogSeeder.php` | 3 | **SPLIT** | `SPLIT` | Базовый `config/controllm.php` и `ControLlmCatalogSeeder` (провайдеры + модели + `llm_budget_accounts`) -> пакет; `estimate_accounts`, `estimate_models`, `LlmAccountManifest`, 24 сметные политики, `LlmEstimateSeeder`, `LocalLlmRouteSeeder`, `ParsingDictionarySeeder` -> `agelto`. |
| Filament Core (`Providers`, `LlmModels`, `LlmAccounts`, `LlmRoutingPolicies`, `ExecutionTargets`, `Prompts`, `PromptCompositionPage`, `LlmSpendChartWidget`) | 42 | `controllm/packages/filament/src/` | `MOVE & CLEAN` | Заменить `AzGuard`, `AdminNavigationGroup`, `GoldenEvalGateAction`, `SafeUrl`, `DOCUMENT_TYPES`/`PURPOSES`, `'Разрешено в Agelto'`, `App\Models\User`, `AnalysisResource` на плагин/слоты `ControLlmPlugin` и локализацию `lang/{en,ru}/controllm.php`. **[ревью]** `AzGuard` -> `ControLlmPlugin::authorizeUsing(Closure(Authenticatable $user, string $ability, ?Model $record): bool)`, без вызова — **DENY** (ресурсы скрыты, fail-closed); `App\Models\User` -> `Illuminate\Contracts\Auth\Authenticatable`; `AnalysisResource` -> `SubjectLinkResolver::urlFor(SubjectNode $node): ?string` (дефолт `null`); `GoldenEvalGateAction` -> слот `ResourceActionExtension`; `AiDocumentType` -> `PromptScopeRegistry` + `PromptScopePresentation`; `SafeUrl` -> валидация `base_url` той же `ProviderEndpointPolicy`, что и в `DirectHttpTransport` (только `https`, запрет private/link-local/loopback диапазонов кроме allow-list `WireOptions::$allowedPrivateHosts` — анти-SSRF; `agelto` заносит туда хосты `LocalLlmRouteSeeder`). Секреты аккаунтов в формах/таблицах не рендерятся (только `SecretRedactor`-маска). |
| Filament Domain (`FinalPromptPage`, `ParsingDictionaries/*`, `PromptSuggestions/*`, `GoldenEvalGateAction`, `AnalysisTargetFields`, `LlmPresentation`, `LlmSpendCard`) | 21 | **Остаётся в `agelto`** | `KEEP_IN_AGELTO` | Специфичны для `AnalysisRun`, `PromptSuggestion`, `ParsingDictionary`, Pulse-карточки `agelto`. |
| Тесты (`Unit/Llm` 16 + чистые `Feature/Llm` 12 + `SmartTargetConcurrencyTest`) | ~28 | `controllm/packages/{core,filament,proxyma-bridge}/tests/` | `MOVE & ADAPT` | `Packman\Testkit\PackageTestCase` + PG17 rig. **[ревью] ДО переноса** снять golden-фикстуру ранжирования (раздел 5.3) на старом коде. |
| `app/Repositories/**/PipelineRunStateRepository.php` (pruning `llm_provider_call_states`) | 1 | **Остаётся в `agelto`**, логика pruning `llm_*` -> `CallScopeRepository::pruneExpired()` в `controllm-core` | `SPLIT` | `agelto` больше НЕ пишет/удаляет в `{$p}call_scopes` (`TableWriteOwnershipGate`); pruning вызывается из `PruneCachesCommand` пакета (SQL — раздел 4.1 п.17). |
| `database/migrations/*` и `database/seeders/*` agelto, ссылающиеся на переносимые классы | ? | **Остаются в `agelto`** | `FIX_LITERALS` | Перед удалением классов исполнитель выполняет ОДИН узкий `grep -lE 'App\\(Models\|Enums\|Services\|Dto\|Repositories)\\Llm' database/migrations database/seeders` и в КАЖДОМ найденном историческом файле заменяет ссылку на литерал (как в 4.3 п.2) + обновляет SHA-256 в `schema-inventory.json`. |

---

## 4. Базовые таблицы `controllm-core` (17 таблиц) и безопасный Adoption БД `agelto`

### 4.1. Полный список базовых таблиц `controllm-core` (префикс `$p = TablePrefix`, дефолт `llm_`, 0 FK наружу)

1. **`{$p}providers`** (9 кол.)
2. **`{$p}models`** (19 кол.)
3. **`{$p}accounts`** (31 кол.) + **[ревью]** `CONSTRAINT {$p}accounts_banned_tier_check CHECK (billing_tier IS DISTINCT FROM 'free_noncommercial')` (DB-уровень fail-closed поверх `BillingTierGuardRule`; если `billing_tier` фактически живёт в `{$p}models` — CHECK переносится туда, сверить по `BANNED_BILLING_TIER`).
4. **`{$p}account_quota_snapshots`** (14 кол.)
5. **`{$p}execution_targets`** (19 кол.)
6. **`{$p}routing_policies`**: `document_type -> scope_key`; добавлены `criteria jsonb NOT NULL DEFAULT '{}'::jsonb`, `criteria_schema_version smallint NOT NULL DEFAULT 1 CHECK (criteria_schema_version = 1)`, `revision bigint NOT NULL DEFAULT 1`; колонки `min_pages`/`max_pages`/`requires_raw_pdf_vision` **удалены** после бэкфилла в `criteria`; `UNIQUE (scope_key, purpose, complexity_tier, priority)` (семантика NULL — как у текущего ограничения `agelto`, см. 4.3 шаг 5). **[ревью] Точный CHECK** (через `CASE`, т.к. PG не гарантирует short-circuit `AND` и cast нечисла уронил бы INSERT с неверной ошибкой):
   ```sql
   ALTER TABLE {$p}routing_policies ADD CONSTRAINT {$p}routing_policies_criteria_check CHECK (
     jsonb_typeof(criteria) = 'object'
     AND CASE WHEN criteria ? 'min_pages' THEN jsonb_typeof(criteria->'min_pages') = 'number' AND (criteria->>'min_pages') ~ '^[0-9]{1,9}$' ELSE true END
     AND CASE WHEN criteria ? 'max_pages' THEN jsonb_typeof(criteria->'max_pages') = 'number' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$' ELSE true END
     AND CASE WHEN criteria ? 'requires_raw_pdf_vision' THEN jsonb_typeof(criteria->'requires_raw_pdf_vision') = 'boolean' ELSE true END
     AND CASE WHEN (criteria->>'min_pages') ~ '^[0-9]{1,9}$' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$'
              THEN (criteria->>'min_pages')::int <= (criteria->>'max_pages')::int ELSE true END
   );
   ```
   - **Отображение старых колонок (бит-в-бит, включая NULL):** `min_pages` ≡ `(criteria->>'min_pages')::int`, `max_pages` ≡ `(criteria->>'max_pages')::int`, `requires_raw_pdf_vision` ≡ `(criteria->>'requires_raw_pdf_vision')::boolean`. В `LlmRoutingPolicyRepository` КАЖДОЕ вхождение старой колонки (WHERE и ORDER BY) заменяется РОВНО этим выражением (без `NULLIF(...,'')` — пустая строка исключена CHECK) — тогда семантика фильтра/сортировки доказуемо идентична. В конец каждого `ORDER BY` добавляется tie-breaker `id ASC` (меняет поведение только там, где оно было недетерминировано).
   - **Индексы:** GIN/expression-индексы по `criteria` НЕ создаются (десятки строк, лукап идёт по `llm_routing_policies_lookup_idx` на ключевых колонках; фильтр по страницам — residual predicate).
   - **`revision` — триггер, а не дисциплина кода** (Filament, сидеры и raw SQL не смогут «забыть» инкремент):
     ```sql
     CREATE OR REPLACE FUNCTION {$p}routing_policy_revision() RETURNS trigger LANGUAGE plpgsql AS $$
     BEGIN
       IF (to_jsonb(NEW) - ARRAY['revision','updated_at']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['revision','updated_at']) THEN
         NEW.revision := OLD.revision + 1;
       ELSE
         NEW.revision := OLD.revision;
       END IF;
       RETURN NEW;
     END $$;
     CREATE TRIGGER {$p}routing_policy_revision BEFORE UPDATE ON {$p}routing_policies FOR EACH ROW EXECUTE FUNCTION {$p}routing_policy_revision();
     ```
7. **`{$p}prompts`**: `document_type -> scope_key`, `UNIQUE (scope_key, key, version)`.
8. **`{$p}budget_accounts`** (7 кол.)
9. **`{$p}budget_periods`** (8 кол., `CHECK spent + reserved <= cap`)
10. **`{$p}provider_requests`** (19 кол., триггер `{$p}request_identity_guard()`)
11. **`{$p}provider_calls`** (33 + 2 кол.): добавлены nullable `failure_code text NULL CHECK (failure_code IS NULL OR failure_code ~ '^[a-z][a-z0-9_.]{0,63}$')`, `timeout_phase text NULL CHECK (timeout_phase IS NULL OR timeout_phase IN ('connect','tls','response','unknown'))` (проактивная совместимость с `ToDo/3`). **[ревью][CRITICAL] Исправлен whitelist изменяемых колонок.** По `2026_11_02_100001_create_llm_request_ledger.php:119-120` (единственное определение функции в истории миграций) изменяемы РОВНО 16: `send_claimed_at, sent_at, response_at, resolved_model_version, http_status, finish_reason, usage_status, usage, usage_schema_version, cost_actual, receipt_state, receipt_key, receipt_hash, receipt_schema_version, outcome, charge_evidence`. Ранее перечисленные здесь `request_epoch` (он из ветки `provider_requests`), `wire_fingerprint`, `receipt_id`, `receipt_disk` — **НЕ добавлять**: изменяемый `wire_fingerprint` открыл бы подмену запечатанного отпечатка после claim (обход `sendOnce` fingerprint-check). Итоговый whitelist = 16 + `'failure_code', 'timeout_phase'` = **18**; дополнительные условия L121-122 (`send_claimed_at` write-once, полная заморозка после `receipt_state='verified'`) и глобальный запрет `DELETE` (L110-112) переносятся 1:1. Перед adoption исполнитель сверяет с live-БД: `SELECT pg_get_functiondef('llm_request_identity_guard()'::regprocedure)` — любое расхождение с L108-137 = стоп и эскалация.
12. **`{$p}budget_reservations`** (8 кол.)
13. **`{$p}financial_actions`** (10 кол., append-only): в `{$p}request_identity_guard()` — **явная ветка** `ELSIF TG_TABLE_NAME = '{$p}financial_actions' THEN RAISE EXCEPTION 'Financial actions are append-only' USING ERRCODE = '23514';` на ЛЮБОЙ `UPDATE` (`DELETE` уже запрещён верхней проверкой `TG_OP='DELETE'`) — исправляет текущий баг: сейчас `financial_actions` падает в ELSE-ветку L133 (`to_jsonb(OLD)-'recovery_active'`), и no-op `UPDATE` проходит. **[ревью] Каноническое тело функции** генерирует `#[Api] ControLlm\Database\SchemaSql::requestIdentityGuard(TablePrefix $p): string` (единый источник для пакетной миграции И adoption хоста): ветки `{$p}provider_requests` (L113-117 1:1) -> `{$p}provider_calls` (18 колонок + L121-122) -> `{$p}budget_reservations` (L125-132 1:1, `FROM {$p}financial_actions`) -> `{$p}financial_actions` (RAISE) -> **`ELSE RAISE EXCEPTION 'controllm: identity guard attached to unexpected table %', TG_TABLE_NAME USING ERRCODE = '23514'`** (fail-closed: если чужой триггер остался привязан — громкая ошибка, а не тихий `RETURN NEW`). Имена триггеров = текущим (L138-142): `{$p}request_identity`, `{$p}call_identity`, `{$p}financial_action_immutable`, `{$p}reservation_immutable`.
14. **`{$p}file_assets`** (13 кол.)
15. **`{$p}context_caches`** (15 кол.)
16. **`{$p}async_operations`** (19 кол., включая `webhook_event_ids jsonb`)
17. **`{$p}call_scopes`** *(эволюция `llm_provider_call_states`, созданной в `2026_12_08_100010_create_prc_pipeline_run_state_tables.php:86-107`)*:
    - `physical_call_id uuid` PK (`{$p}call_scopes_pkey`) `REFERENCES {$p}provider_calls(physical_call_id) ON DELETE CASCADE` (`{$p}call_scopes_physical_call_id_foreign`)
    - `spend_scope_key text NULL CHECK (spend_scope_key IS NULL OR char_length(spend_scope_key) BETWEEN 1 AND 255)`, `provider_state jsonb NULL`, `expires_at timestamptz NULL`, `created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP`, `updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP`
    - **[ревью]** `CONSTRAINT {$p}call_scopes_expiry_check CHECK (expires_at IS NULL OR provider_state IS NOT NULL)` — TTL есть только у эфемерного `provider_state`, никогда у scope.
    - Partial indexes `{$p}call_scopes_spend_scope_key_idx (spend_scope_key) WHERE spend_scope_key IS NOT NULL`, `{$p}call_scopes_expires_at_idx (expires_at) WHERE expires_at IS NOT NULL`.
    - **[ревью][FINOPS] Write-once scope** (иначе баг/атака «перенести» расход из документа и обойти `max_cost_per_scope`):
      ```sql
      CREATE OR REPLACE FUNCTION {$p}call_scope_guard() RETURNS trigger LANGUAGE plpgsql AS $$
      BEGIN
        IF TG_OP = 'DELETE' THEN
          IF OLD.spend_scope_key IS NOT NULL THEN
            RAISE EXCEPTION 'controllm: spend scope is immutable' USING ERRCODE = '23514';
          END IF;
          RETURN OLD;
        END IF;
        IF OLD.spend_scope_key IS NOT NULL AND NEW.spend_scope_key IS DISTINCT FROM OLD.spend_scope_key THEN
          RAISE EXCEPTION 'controllm: spend scope is immutable' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
      END $$;
      CREATE TRIGGER {$p}call_scope_guard BEFORE UPDATE OR DELETE ON {$p}call_scopes FOR EACH ROW EXECUTE FUNCTION {$p}call_scope_guard();
      ```
    - **Критический инвариант pruning** — `#[Api] CallScopeRepository::pruneExpired(\DateTimeImmutable $now, int $batchSize = 1000): int` (владелец — `controllm-core`, вызов из `PruneCachesCommand`; `agelto` `PipelineRunStateRepository` эту таблицу больше НЕ трогает), цикл батчами до 0 затронутых строк:
      ```sql
      -- (a) удалять можно ТОЛЬКО строки без scope
      DELETE FROM {$p}call_scopes WHERE physical_call_id IN (
        SELECT physical_call_id FROM {$p}call_scopes
        WHERE expires_at <= :now AND spend_scope_key IS NULL
        ORDER BY expires_at LIMIT :batch FOR UPDATE SKIP LOCKED);
      -- (b) строки со scope: стираем ТОЛЬКО эфемерное состояние и TTL (иначе вечный рескан partial-индекса)
      UPDATE {$p}call_scopes SET provider_state = NULL, expires_at = NULL, updated_at = :now
      WHERE physical_call_id IN (
        SELECT physical_call_id FROM {$p}call_scopes
        WHERE expires_at <= :now AND spend_scope_key IS NOT NULL
        ORDER BY expires_at LIMIT :batch FOR UPDATE SKIP LOCKED);
      ```
      Строки со `spend_scope_key IS NOT NULL` **никогда не удаляются** (дополнительно гарантируется триггером выше), чтобы не терять учёт `max_cost_per_scope` (`max_cost_per_document_usd` в `agelto`).

> **Важно по `{$p}request_identity_guard()`:** функция параметризуется `$p` (имя функции `{$p}request_identity_guard()`, все `TG_TABLE_NAME` и `FROM {$p}financial_actions`), чтобы пакет работал с любым `TablePrefix`. Интерполяция `$p` в SQL безопасна только потому, что `TablePrefix` валидируется регуляркой `/\A[a-z][a-z0-9]{1,6}_\z/` в конструкторе value-object (а не в config schema) — `SchemaSql::*` принимает ТОЛЬКО `TablePrefix`, не `string`. Как и в `proxyma-core`, отдельную таблицу `llm_schema_state` не создаём (при необходимости она управляется исключительно `Packman\Schema\Data\Compiler\SchemaFingerprint` через `packman:schema:migrate`).

> **[ревью] `#[Api] final class ControLlm\Database\SchemaSql`** — единый генератор DDL для пакетных миграций И adoption хоста (хосту запрещён `#[Internal] PackageSchema`): `public static function requestIdentityGuard(TablePrefix $p): string`, `public static function routingPolicyRevision(TablePrefix $p): string`, `public static function callScopeGuard(TablePrefix $p): string` — каждая возвращает `CREATE OR REPLACE FUNCTION ...; CREATE OR REPLACE TRIGGER ...;` (идемпотентно), тело — ровно SQL из п.6/13/17 выше. Snapshot-тест фиксирует вывод для `llm_` (изменение = осознанная миграция).

> **[ревью] Публичный схемный контракт для FK хоста (замораживается в `1.x`, `#[Api]`-уровень):** таблицы `agelto` уже держат FK на пакетные таблицы (`prc_analysis_llm_requests` -> `llm_provider_requests(logical_request_id)`, `llm_provider_calls(physical_call_id)` и составной `llm_provider_calls(physical_call_id, logical_request_id)`; `prc_analysis_document_results`, `prc_ai_prompt_suggestions` -> `llm_provider_calls(physical_call_id)`). Поэтому PK/UNIQUE `{$p}provider_requests(logical_request_id)`, `{$p}provider_calls(physical_call_id)`, `{$p}provider_calls(physical_call_id, logical_request_id)` — часть публичного контракта: удаление/переименование = major. FK «хост -> пакет» допустим; «пакет -> хост» запрещён. Пакет никогда не делает `DROP`/`TRUNCATE`/rewrite этих таблиц в minor-миграциях.

### 4.2. Таблицы, НЕ входящие в `controllm-core` (остаются в `agelto`)
- **`prc_analysis_llm_requests`** — хост-связка + собственная функция `prc_analysis_llm_identity_guard()` (тело — 4.3 шаг 1).
- **`prc_analysis_document_results`** — Layer 1 immutable (FK -> `llm_provider_calls`) + собственный триггер.
- **`prc_ai_prompt_suggestions`** — FK `llm_call_id -> llm_provider_calls`.
- **`llm_parsing_dictionaries` + `llm_parsing_dictionary_entries`** — доменные сметные словари (остаются в `agelto`; в `ControLlmDoctorCheck` не предполагать эксклюзивное владение всеми таблицами `llm_*`; ownership — явным списком, раздел 1).

### 4.3. Adoption на существующей БД `agelto` (БЕЗ `migrate:fresh`!) — строгий механический порядок

> [!CAUTION]
> **[ревью][CRITICAL] Порядок миграций.** Laravel сортирует миграции по имени файла поперёк всех путей. При датировке adoption `2026_12_15_*` пакетные `2026_12_12_*` выполнились бы РАНЬШЕ: (а) `000006` создал бы пустую `llm_call_scopes` -> `RENAME llm_provider_call_states TO llm_call_scopes` падает; (б) `000003` через `CREATE OR REPLACE FUNCTION llm_request_identity_guard()` в ОТДЕЛЬНОЙ транзакции снял бы защиту `prc_analysis_llm_requests` (её ветка — ELSE L133 текущей функции) ДО перевешивания триггера — окно беззащитности, а при падении adoption — постоянная дыра. Statement-level `IF NOT EXISTS` эту проблему не решает.

1. **Пакетные миграции — guard на уровне ФАЙЛА.** Каждая из 6 миграций начинается с `if ($this->anchorExists()) { return; }`, anchor: `000001` -> `{$p}providers`; `000002` -> `{$p}prompts`; `000003` -> `{$p}provider_requests`; `000004` -> `{$p}file_assets`; `000005` -> `{$p}execution_targets`; `000006` -> `{$p}call_scopes` **ИЛИ legacy `{$p}provider_call_states`**. Внутри файла — обычные `CREATE TABLE` без `IF NOT EXISTS` (частично существующая схема = громкая ошибка, а не тихий пропуск). `CREATE OR REPLACE FUNCTION` вызывается только в ветке «anchor отсутствует».
2. **Имя adoption-миграции:** `database/migrations/2026_12_11_235900_adopt_controllm_schema.php` (строго раньше `2026_12_12_000001`) — один порядок и на live-БД, и на fresh (`historical -> adoption -> package no-op`). `agelto` подключает пакетные миграции явно: `App\Providers\ControLlmServiceProvider::boot()` -> `$this->loadMigrationsFrom(ControLlmSchemaSets::migrationsPath())` (НЕ `vendor:publish`: publish перештамповывает даты и ломает порядок).
3. **Фикс исторических миграций:** `2026_07_04_100029_create_llm_prompts_table.php:5,40` `(new Prompt)->getTable()` -> литерал `'llm_prompts'` + все находки строки `FIX_LITERALS` раздела 3 + SHA-256 в `schema-inventory.json` (включая новый adoption-файл).
4. **Каркас adoption:** `$p = TablePrefix::fromString('llm_')`; `public $withinTransaction = true;` (одна транзакция PG — DDL транзакционен), `down()` бросает `\LogicException('controllm adoption is irreversible: restore pg_dump')`. Первая инструкция: `SET LOCAL lock_timeout = '5s'; SET LOCAL statement_timeout = '15min';` (не вставать в очередь `ACCESS EXCLUSIVE` за долгой транзакцией и не вешать весь трафик; при таймауте — откат целиком, повтор после drain). Нотация ниже: `ASSERT_SQL(name, <bool>)` ≡ `DO $$ BEGIN IF NOT (<bool>) THEN RAISE EXCEPTION 'controllm adoption: name'; END IF; END $$;` (НЕ plpgsql `ASSERT` — его отключает `plpgsql.check_asserts = off`).

**Шаг 0 — прекондиции (fail-closed, до любого DDL):**
```sql
-- 0.1 live-тело функции = ожидаемому (md5 снят с prod в 4.4 п.1 и вписан литералом)
ASSERT_SQL(guard_drift, md5(pg_get_functiondef('llm_request_identity_guard()'::regprocedure)) = '<md5_from_prod>');
-- 0.2 нет конфликта document scope: старый reader (AccountSpendWindowReader:202-215, OR двух EXISTS)
--     засчитывал такой вызов в ОБА документа; новая модель допускает один ключ -> только ручное решение
ASSERT_SQL(scope_conflict, 0 = (SELECT count(*) FROM llm_provider_call_states s
  JOIN prc_analysis_llm_requests alr ON alr.physical_call_id = s.physical_call_id
  JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
  WHERE s.document_version_id IS NOT NULL AND ar.document_version_id IS NOT NULL
    AND s.document_version_id <> ar.document_version_id));
-- 0.3 UNIQUE политик не нарушится и при NULLS NOT DISTINCT
ASSERT_SQL(policy_dupes, 0 = (SELECT count(*) FROM (SELECT 1 FROM llm_routing_policies
  GROUP BY document_type, purpose, complexity_tier, priority HAVING count(*) > 1) d));
-- 0.4 нет запрещённого тарифа (сверено по App\Models\Llm\LlmAccount.php:91 — колонка llm_accounts.billing_tier)
ASSERT_SQL(banned_tier, 0 = (SELECT count(*) FROM llm_accounts WHERE billing_tier = 'free_noncommercial'));
-- 0.5 PG >= 15 (UNIQUE NULLS NOT DISTINCT) — тот же минимум требует PG17-rig пакета
ASSERT_SQL(pg_version, current_setting('server_version_num')::int >= 150000);
```

**Шаг 1 — перевесить `prc_analysis_llm_requests` БЕЗ окна, затем заменить пакетную функцию:**
```sql
CREATE FUNCTION prc_analysis_llm_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    RAISE EXCEPTION 'Financial provenance is immutable' USING ERRCODE = '23514';
  END IF;
  IF (to_jsonb(OLD) - 'recovery_active') IS DISTINCT FROM (to_jsonb(NEW) - 'recovery_active') THEN
    RAISE EXCEPTION 'Consumer linkage is immutable' USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END $$;
-- атомарная перепривязка (PG >= 14); таблица под ACCESS EXCLUSIVE до COMMIT
CREATE OR REPLACE TRIGGER prc_analysis_llm_identity BEFORE UPDATE OR DELETE ON prc_analysis_llm_requests
  FOR EACH ROW EXECUTE FUNCTION prc_analysis_llm_identity_guard();
```
Только ПОСЛЕ этого: `DB::unprepared(SchemaSql::requestIdentityGuard(TablePrefix::fromString('llm_')));` (`CREATE OR REPLACE` под тем же именем — 4 llm-триггера продолжают ссылаться на функцию по OID; новая ELSE-ветка fail-closed). Затем:
```sql
ASSERT_SQL(trigger_map, (SELECT array_agg(c.relname || ':' || t.tgname || ':' || p.proname ORDER BY c.relname)
  FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_proc p ON p.oid = t.tgfoid
  WHERE NOT t.tgisinternal AND p.proname IN ('llm_request_identity_guard', 'prc_analysis_llm_identity_guard'))
  = ARRAY['llm_budget_reservations:llm_reservation_immutable:llm_request_identity_guard',
          'llm_financial_actions:llm_financial_action_immutable:llm_request_identity_guard',
          'llm_provider_calls:llm_call_identity:llm_request_identity_guard',
          'llm_provider_requests:llm_request_identity:llm_request_identity_guard',
          'prc_analysis_llm_requests:prc_analysis_llm_identity:prc_analysis_llm_identity_guard']);
```

**Шаг 2 — `llm_provider_calls`** (nullable без DEFAULT = metadata-only, без rewrite; **идемпотентно на случай, если `ToDo/3`/`9`/`10` добавили колонки раньше**, с fail-closed `ASSERT` эквивалентности типов/ограничений):
```sql
DO $$ BEGIN
  IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'failure_code') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'failure_code' AND data_type = 'text' AND is_nullable = 'YES') THEN
      RAISE EXCEPTION 'controllm adoption: incompatible existing llm_provider_calls.failure_code';
    END IF;
  ELSE
    ALTER TABLE llm_provider_calls ADD COLUMN failure_code text NULL;
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'timeout_phase') THEN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'llm_provider_calls' AND column_name = 'timeout_phase' AND data_type = 'text' AND is_nullable = 'YES') THEN
      RAISE EXCEPTION 'controllm adoption: incompatible existing llm_provider_calls.timeout_phase';
    END IF;
  ELSE
    ALTER TABLE llm_provider_calls ADD COLUMN timeout_phase text NULL;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_provider_calls'::regclass AND conname = 'llm_provider_calls_failure_code_check') THEN
    ALTER TABLE llm_provider_calls ADD CONSTRAINT llm_provider_calls_failure_code_check CHECK (failure_code IS NULL OR failure_code ~ '^[a-z][a-z0-9_.]{0,63}$');
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_provider_calls'::regclass AND conname = 'llm_provider_calls_timeout_phase_check') THEN
    ALTER TABLE llm_provider_calls ADD CONSTRAINT llm_provider_calls_timeout_phase_check CHECK (timeout_phase IS NULL OR timeout_phase IN ('connect','tls','response','unknown'));
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = 'llm_accounts'::regclass AND conname = 'llm_accounts_banned_tier_check') THEN
    ALTER TABLE llm_accounts ADD CONSTRAINT llm_accounts_banned_tier_check CHECK (billing_tier IS DISTINCT FROM 'free_noncommercial');
  END IF;
END $$;
```

**Шаг 3 — `llm_routing_policies`:**
```sql
ALTER TABLE llm_routing_policies
  ADD COLUMN criteria jsonb NOT NULL DEFAULT '{}'::jsonb,
  ADD COLUMN criteria_schema_version smallint NOT NULL DEFAULT 1,
  ADD COLUMN revision bigint NOT NULL DEFAULT 1;
UPDATE llm_routing_policies SET criteria = jsonb_strip_nulls(jsonb_build_object(
  'min_pages', min_pages, 'max_pages', max_pages, 'requires_raw_pdf_vision', requires_raw_pdf_vision));
-- jsonb_strip_nulls сохраняет различие false/NULL у requires_raw_pdf_vision
ASSERT_SQL(criteria_roundtrip, 0 = (SELECT count(*) FROM llm_routing_policies WHERE
     (criteria->>'min_pages')::int IS DISTINCT FROM min_pages
  OR (criteria->>'max_pages')::int IS DISTINCT FROM max_pages
  OR (criteria->>'requires_raw_pdf_vision')::boolean IS DISTINCT FROM requires_raw_pdf_vision));
ALTER TABLE llm_routing_policies DROP COLUMN min_pages, DROP COLUMN max_pages, DROP COLUMN requires_raw_pdf_vision;
-- DROP COLUMN МОЛЧА удаляет все CHECK/индексы, где участвуют колонки (в т.ч. старый CHECK min<=max)
ALTER TABLE llm_routing_policies RENAME COLUMN document_type TO scope_key;
```
- Затем `ADD CONSTRAINT llm_routing_policies_criteria_check` (SQL из 4.1 п.6) + `llm_routing_policies_criteria_schema_version_check CHECK (criteria_schema_version = 1)` + `DB::unprepared(SchemaSql::routingPolicyRevision($p))`.
- **UNIQUE:** старое имя берётся из `pg_constraint WHERE conrelid = 'llm_routing_policies'::regclass AND contype = 'u'` (ASSERT ровно 1), затем `ALTER TABLE ... DROP CONSTRAINT <old>; ALTER TABLE llm_routing_policies ADD CONSTRAINT llm_routing_policies_scope_uq UNIQUE NULLS NOT DISTINCT (scope_key, purpose, complexity_tier, priority);` — короткое имя обязательно: каноническое Laravel-имя `llm_routing_policies_scope_key_purpose_complexity_tier_priority_unique` = 70 байт > 63 (PG обрежет). `NULLS NOT DISTINCT` закрывает дубли «глобальных» политик со `scope_key IS NULL` (с обычным UNIQUE они разрешены -> недетерминированный выбор).
- **`llm_routing_policies_lookup_idx`:** исполнитель ДО написания миграции снимает с prod `SELECT indexdef FROM pg_indexes WHERE tablename = 'llm_routing_policies'` и вписывает литералом: если индекс содержал удаляемые колонки — `CREATE INDEX llm_routing_policies_lookup_idx ...` с той же сигнатурой без них (`document_type` -> `scope_key`), иначе `ALTER INDEX` не нужен (rename колонки переживает). Финальный `ASSERT_SQL(policy_indexes, (SELECT array_agg(indexname ORDER BY indexname) FROM pg_indexes WHERE tablename = 'llm_routing_policies') = ARRAY[<канонический список из пакетной миграции 000005>])`.

**Шаг 4 — `llm_prompts`:** `ALTER TABLE llm_prompts RENAME COLUMN document_type TO scope_key; ALTER TABLE llm_prompts RENAME CONSTRAINT llm_prompts_document_type_key_version_unique TO llm_prompts_scope_key_key_version_unique;` (rename constraint переименовывает и backing-индекс).

**Шаг 5 — `llm_provider_call_states` -> `llm_call_scopes` (+ исторический бэкфилл):**
```sql
ALTER TABLE llm_provider_call_states RENAME TO llm_call_scopes;
ALTER TABLE llm_call_scopes RENAME CONSTRAINT llm_provider_call_states_pkey TO llm_call_scopes_pkey;
ALTER TABLE llm_call_scopes RENAME CONSTRAINT llm_provider_call_states_physical_call_id_foreign TO llm_call_scopes_physical_call_id_foreign;
ALTER INDEX llm_provider_call_states_expires_at_idx RENAME TO llm_call_scopes_expires_at_idx;
ALTER TABLE llm_call_scopes RENAME COLUMN gemini_interaction TO provider_state;
ALTER TABLE llm_call_scopes ADD COLUMN spend_scope_key text NULL;
-- формат ключа ОБЯЗАН совпадать с AgeltoSpendScope ('doc_ver:' || bigint) — иначе сумма и scope-lock разъедутся
UPDATE llm_call_scopes SET spend_scope_key = 'doc_ver:' || document_version_id::text WHERE document_version_id IS NOT NULL;
INSERT INTO llm_call_scopes (physical_call_id, spend_scope_key, created_at, updated_at)
SELECT alr.physical_call_id, 'doc_ver:' || ar.document_version_id::text, clock_timestamp(), clock_timestamp()
FROM prc_analysis_llm_requests alr
JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
WHERE ar.document_version_id IS NOT NULL
ON CONFLICT (physical_call_id) DO UPDATE
SET spend_scope_key = COALESCE(llm_call_scopes.spend_scope_key, EXCLUDED.spend_scope_key);
-- legacy-строки llm_call_document_scope несли expires_at = updated_at + 30d (2026_12_08_100010:178): TTL снимается
UPDATE llm_call_scopes SET expires_at = NULL WHERE provider_state IS NULL AND expires_at IS NOT NULL;
DELETE FROM llm_call_scopes WHERE spend_scope_key IS NULL AND provider_state IS NULL;
```
- **Почему нет NULL/коллизий:** `prc_analysis_llm_requests.physical_call_id` — `uuid NOT NULL UNIQUE` (`2026_11_02_100001:90`) -> ≤1 строка на вызов; `document_version_id IS NULL` отфильтрован; расхождение значений исключено шагом 0.2, поэтому `COALESCE` эквивалентен любому выбору.
- **Паритет со старым reader (обязателен ДО `DROP COLUMN`):**
```sql
ASSERT_SQL(scope_parity, 0 = (
  WITH old AS (
    SELECT alr.physical_call_id, ar.document_version_id AS dv
    FROM prc_analysis_llm_requests alr JOIN prc_analysis_runs ar ON ar.id = alr.analysis_run_id
    WHERE ar.document_version_id IS NOT NULL
    UNION
    SELECT physical_call_id, document_version_id FROM llm_call_scopes WHERE document_version_id IS NOT NULL
  ), new AS (
    SELECT physical_call_id, substr(spend_scope_key, 9)::bigint AS dv
    FROM llm_call_scopes WHERE spend_scope_key LIKE 'doc\_ver:%'
  )
  SELECT count(*) FROM ((SELECT * FROM old EXCEPT SELECT * FROM new) UNION ALL (SELECT * FROM new EXCEPT SELECT * FROM old)) x));
```
- Финал: `ALTER TABLE llm_call_scopes DROP COLUMN document_version_id;` (удаляет `llm_provider_call_states_doc_ver_idx`) -> `CREATE INDEX llm_call_scopes_spend_scope_key_idx ON llm_call_scopes (spend_scope_key) WHERE spend_scope_key IS NOT NULL;` -> CHECK `llm_call_scopes_spend_scope_key_check`, `llm_call_scopes_expiry_check` (4.1 п.17) -> `DB::unprepared(SchemaSql::callScopeGuard($p))`.

**Шаг 6 — паритет fresh vs adopted (CI, не в миграции):** джоба `schema-parity` поднимает 2 БД PG17: A = история `agelto` + adoption; B = только пакетные миграции с `TablePrefix=llm_`. Для 17 таблиц сравниваются: `information_schema.columns` (имя, тип, nullable, default; БЕЗ `ordinal_position`), `pg_get_constraintdef` по имени, `pg_indexes.indexdef` по имени, имена триггеров, `md5(pg_get_functiondef)` для `llm_request_identity_guard`, `llm_routing_policy_revision`, `llm_call_scope_guard`. Любое расхождение = красный CI (иначе будущие `ALTER` пакета разойдутся с adopted-схемой).

### 4.4. [ревью] Rolling-upgrade: смешанные версии ЗАПРЕЩЕНЫ (stop-the-world deploy)

**Почему нельзя rolling:** (а) rename `document_type`/`llm_provider_call_states` роняет старые воркеры посреди вызова -> зависшие `unknown`; (б) строка scope advisory-lock меняется (`<prefix>:scope:doc_ver:<id>`) — старый и новый процессы НЕ исключают друг друга -> двойной резерв сверх `max_cost_per_document_usd`; (в) старый `PipelineRunStateRepository` продолжил бы удалять scope-строки по TTL.
1. **Подготовка:** `pg_dump -Fc -t 'llm_*' -t prc_analysis_llm_requests > pre_controllm.dump`; снять `md5(pg_get_functiondef(...))` и `pg_indexes` для `llm_routing_policies` -> литералы в 4.3 шаг 0.1/шаг 3; снять golden-фикстуру ранжирования (5.3) на СТАРОМ коде.
2. **Drain:** `php artisan horizon:pause` -> ждать `SELECT count(*) FROM llm_provider_calls WHERE send_claimed_at IS NOT NULL AND outcome IS NULL` = 0 (таймаут 15 мин; остаток закроет reconcile как `unknown`, fail-closed) -> `php artisan horizon:terminate` + остановить supervisor-воркеры и cron `schedule:run` -> `php artisan down --retry=60` (Filament не правит политики во время DDL).
3. **Выкладка:** код + `composer install --no-dev` -> `php artisan migrate --force` (adoption -> пакетные no-op).
4. **Пост-проверки:** `php artisan llm:reservations:reconcile`; `ControLlmDoctorCheck` зелёный; повтор `trigger_map`-запроса; smoke одного `subscription_quota`-вызова (`cost = 0`, `— (подписка)`); `SELECT count(*) FROM llm_call_scopes WHERE spend_scope_key IS NOT NULL` ≥ числа строк `prc_analysis_llm_requests` с `document_version_id`.
5. `php artisan up` -> старт воркеров -> `horizon:continue`.
6. **Откат:** до COMMIT — автоматический (одна транзакция); после — только связка «предыдущий релиз кода + `pg_restore` дампа п.1» (НИКОГДА code-only rollback). Сброс dev/prod БД — только с подтверждения пользователя.
- В `agelto/config/controllm.php`: `locks.prefix` = текущий литерал префикса из `SmartTargetResolver` (глобальный `global_budget`-lock остаётся тем же); каждое место `agelto`, берущее document-lock по старой строке, переводится на `ControLlm\Application\Routing\SpendScopeLockKey::for('doc_ver:' . $id)` (#[Api], единый источник строки).

---

## 5. Механическая декомпозиция `SmartTargetResolver` (1701 -> ~750 LOC + плагины)

### 5.1. Порядок блокировок и транзакционные инварианты
Канонический порядок блокировок PostgreSQL внутри `resolveAndReserve()` сохраняется **1-в-1**:
1. `pg_advisory_xact_lock(hashtext($locksOptions->prefix . ':global_budget'))`
2. Если `$request->spendScopeKey !== null`: `pg_advisory_xact_lock(hashtext(SpendScopeLockKey::for($request->spendScopeKey)))` где `SpendScopeLockKey::for(string $k): string` = `$locksOptions->prefix . ':scope:' . $k`
3. `SELECT ... FROM {$p}budget_accounts WHERE ... ORDER BY account_id FOR UPDATE`
4. `SELECT ... FROM {$p}accounts WHERE ... ORDER BY id FOR UPDATE`
5. **[ревью]** `INSERT` резерва + `INSERT {$p}call_scopes (spend_scope_key)` — в той же транзакции (раздел 3, `RequestRepository` п.1).

**[ревью] Инварианты (каждый — отдельный тест):**
- **I-1 (нет I/O под локами):** между `BEGIN` и `COMMIT` `resolveAndReserve()` нет HTTP, нет вызовов плагинов с I/O, нет `Cache::`/Redis. Ни одна PG-блокировка (advisory/row) не удерживается во время `sendOnce()` — тест: хук в `DirectHttpTransport` проверяет `SELECT count(*) FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'advisory'` = 0.
- **I-2 (fail-closed бюджет):** отсутствует строка `{$p}budget_accounts` для `metered_api`-аккаунта -> кандидат исключается с `BudgetAccountMissing` + `LlmAlertEvent`, НИКОГДА «без лимита». `ActivateLlmAccountAction` и `ExecutionTargetRepository::upsertAccount()` делают `INSERT INTO {$p}budget_accounts ... ON CONFLICT DO NOTHING` (сторонний хост без сидера не получает безлимит).
- **I-3 (время):** все окна (10-мин spend guard, `5h`/`7d`, дневной бюджет) считаются от времени БД, прочитанного внутри залоченной транзакции (как сейчас) — не от PHP `now()`; переносится 1:1.
- **I-4 (402 `billing_group`):** пауза группы пишется в ОТДЕЛЬНОЙ закоммиченной транзакции (переживает откат запроса) и подавляется `hasPostClaimTopUp()` (`{$p}financial_actions.action = 'top_up' AND occurred_at > call.send_claimed_at`) — 1:1.
- **I-5 (`resolveWithFailover()`):** каждая попытка — новый полный цикл 1-5 с повторным взятием локов; упавший target исключается через `excludedTargetIds` в `RoutingContext`; лимит попыток из `RoutingOptions::$maxFailoverAttempts` (дефолт = текущей константе).
- **I-6 (hashtext):** коллизия int4 `hashtext` даёт лишь ложную сериализацию (безопасно); переход на 2-ключевой `pg_advisory_xact_lock(int,int)` — только в major (меняет lock-ключи = требует stop-the-world).

### 5.2. Конвейер правил: фазы и точные сигнатуры Packman-слотов
- **Фаза Static (ДО взятия локов, чистые функции):** все `TargetEligibilityRule` (встроенные + хостовые) и все `TargetScoringRule`. Плагин хоста **физически не может** попасть в залоченную секцию.
- **Фаза Locked (`#[Internal]`, НЕ слот):** `Budget/QuotaWindowCheck` (`5h`/`7d`, `extra_windows`, quota snapshots) и `Budget/SpendBudgetCheck` (10-мин guard, дневной бюджет, `max_cost_per_scope`, пауза `billing_group`) — читают только строки, взятые под локами 3-4 (иначе TOCTOU-перерасход). Поэтому бывшие `QuotaWindowRule`/`SpendBudgetRule` НЕ публикуются как слоты.

```php
namespace ControLlm\Contracts\Routing;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TargetEligibilityRule
{
    /** Стабильный snake_case-ключ, уникален в слоте; попадает в reason-коды и алерты. */
    public function key(): string;

    /** Чистая функция: 0 I/O, 0 DB, 0 config(), 0 Eloquent. Может только ЗАПРЕТИТЬ. */
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TargetScoringRule
{
    public function key(): string;

    /** Целочисленный вклад (int, без float — сумма ассоциативна и детерминирована). Не исключает кандидата. */
    public function score(TargetCandidate $candidate, RoutingContext $context): int;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PurposeAliasResolver
{
    /** null = «не моё». Обязана быть идемпотентной: canonical(canonical(x)) === canonical(x). */
    public function canonicalPurpose(string $purpose, PurposeAliasContext $context): ?string;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RetryEligibilityPolicy
{
    public function decide(RetryCandidate $candidate): RetryDecision; // RetryDecision::allow() | ::deny(string $reasonCode)
}
```
- `ControLlm\Domain\Enums\PurposeAliasContext: string { case PolicyLookup = 'policy_lookup'; case TargetSelection = 'target_selection'; }` — **[ревью]** текущий код маппит `attached_full` ПО-РАЗНОМУ: `-> 'extraction'` при поиске политики (`LlmRoutingPolicyRepository:19`) и `-> 'attached_document_dialogue'` при выборе цели (`SmartTargetResolver:902`); один метод без контекста сломал бы одно из двух мест. Канонизация выполняется ровно один раз на контекст при нормализации запроса, не в каждом правиле.
- `TargetCandidate` (readonly DTO, `#[Api]`): `targetId`, `accountId`, `providerKey`, `modelKey`, `billingTier`, `effectiveContextTokens`, `capabilities: list<string>`, `priority`. `RoutingContext` (`#[Api]`): `canonicalPurpose`, `complexityTier`, `scopeKey`, `spendScopeKey`, `pageCount: ?int`, `scannedPdf: bool`, `expectedPrefixReuses: int`, `promptTokens: int`, `requiresRawPdfVision: bool`, `excludedTargetIds: list<string>`, `attributes: array<string, scalar>` (хост-специфика без расширения DTO). `RuleVerdict::allow()|deny(string $reasonCode)`.
- **Семантика слотов:** Eligibility = AND; порядок вычисления — встроенные в фиксированном порядке (`ActiveAvailability`, `BillingTierGuard`, `PaidApiFallback`, `ContextWindow`, `ProviderPromptLimit`), затем хостовые по (`slot priority` ASC, `plugin id` ASC, `key()` ASC); причина отказа = первый deny в этом порядке (детерминированные reason-коды). Scoring = сумма int. PurposeAlias: первый не-null по тому же порядку; два резолвера, дающих разные непустые ответы на один `purpose`+`context`, -> исключение при boot (`controllm.routing.alias_conflict`).
- **Ранжирование:** компаратор текущего кода (блок сортировки кандидатов вокруг L872-897) переносится 1:1; `pluginScore DESC` вставляется РОВНО на позицию, где сейчас стоят хардкоды Whole-PDF/Terra (L872-897); последним ключом добавляется `targetId ASC`.

| Логика в текущем `SmartTargetResolver.php` | Куда выносится | Контракт |
| :--- | :--- | :--- |
| Проверка `is_active`, `locally_enabled`, `is_available_remote`, `cooldown_until`, `billing_tier != 'free_noncommercial'` | Встроенные `ActiveAvailabilityRule`, `BillingTierGuardRule` (+ DB CHECK `{$p}accounts_banned_tier_check`) | `TargetEligibilityRule` (Static) |
| **[ревью]** `allow_paid_api_fallback = false` исключает `metered_api` (L1023) — в прежнем плане потерян как встроенное правило | Встроенное `PaidApiFallbackRule` | `TargetEligibilityRule` (Static) |
| Исключение `$purpose !== 'screening'` из этого запрета (L1023) | **[ревью]** НЕ guard-плагин (guard умеет только запрещать, «разрешить обратно» невозможно) -> опция `RoutingOptions::$paidFallbackExemptPurposes: list<string>` (дефолт `[]`, fail-closed; `agelto`: `['screening']`) | конфиг, 0 SPI |
| Квоты `5h`/`7d`, `extra_windows`, 10-мин spend guard, дневной бюджет, `max_cost_per_scope`, пауза `billing_group` на 402 | `#[Internal] Budget/{QuotaWindowCheck,SpendBudgetCheck}` | фаза Locked (НЕ слот) |
| 90% effective context window + параметризуемый барьер `openai_max_prompt_tokens` из `RoutingSettingsProvider` | Встроенные `ContextWindowRule`, `ProviderPromptLimitRule` | `TargetEligibilityRule` (Static) |
| `GEMINI_WHOLE_PDF_SCANNED_MIN_PAGES = 111` + `gemini_whole_pdf_min_pages = 75` (L52, L872-879) | **`AgeltoControLlmPlugin`**: `WholePdfGeminiRule` (порог 75 читается хостом из `RoutingSettingsProvider` ДО вызова и кладётся в `RoutingContext::$attributes`) | `TargetEligibilityRule` + `TargetScoringRule` |
| Предпочтение `'gpt-6.1-terra'` при `expectedPrefixReuses === 1` (L880, L895-897) | **`AgeltoControLlmPlugin`**: `TerraSingleReuseScoringRule` | `TargetScoringRule` |
| Маппинг `'attached_full' -> 'attached_document_dialogue'` (L902) и `['rows','attached_full'] => 'extraction'` (`LlmRoutingPolicyRepository:19`) | **`AgeltoControLlmPlugin`**: `AgeltoPurposeAliasResolver` (по `PurposeAliasContext`) | `PurposeAliasResolver` |
| Ретрай `subscription_quota` при `cost = 0` после `BilledError` + строгий `retry_charge_unproven` для `metered_api` | Встроенная `DefaultRetryEligibilityPolicy`; **[ревью]** решение по тарифу берётся из снимка ИСХОДНОГО вызова (`billing_tier` на момент claim + verified `cost_actual = 0`), а не из текущего состояния аккаунта; хостовые `RetryEligibilityPolicy` только ужесточают (AND) | `RetryEligibilityPolicy` (guard) |
| Русскоязычные тексты алертов (L378..1624) | Типизированные DTO-события `LlmAlertEvent(code, severity, context)` -> `LlmAlertNotifier` (тексты RU — в `agelto`-реализации) | `LlmAlertNotifier` |

### 5.3. [ревью] Golden-паритет ранжирования (гарантия детерминизма)
ДО переноса на старом коде `agelto` снимается фикстура `tests/fixtures/routing-golden.v1.json`: декартово произведение {24 сметные политики} × {purpose ∈ все `CoreLlmPurpose` + алиасы `rows`/`attached_full`} × {pageCount ∈ null, 1, 74, 75, 110, 111, 500} × {scanned ∈ true/false} × {expectedPrefixReuses ∈ 0, 1, 2} × {`allow_paid_api_fallback` ∈ true/false} -> упорядоченный список `targetId` + reason-код первого отказа для каждого исключённого. После декомпозиции `agelto`-тест (core + `AgeltoControLlmPlugin`) обязан дать байт-в-байт тот же JSON. Тот же прогон без плагина — в `controllm-core` (Zero-Peer) фиксирует нейтральное поведение.

### 5.4. [ревью] Fail-closed инварианты отправки (`ProviderSendGate` / `PreparedTransport` / `ProviderDispatch`)
- **S-1 one-shot:** `PreparedTransport` одноразовый: флаг `used` выставляется ДО любого I/O; повторный `sendOnce()` -> `\LogicException` без сети. Повторный `claimSend()` на тот же `physicalCallId` (ретрай Laravel-джоба) отклоняется условным `UPDATE ... SET send_claimed_at = ... WHERE physical_call_id = ? AND send_claimed_at IS NULL` (0 строк -> `SendClaimResult(null, ProviderSendDenial::PolicyReview)`) + триггер L121. Тест: 2 параллельных `claimSend` -> ровно 1 `PreparedTransport`.
- **S-2 только позитивное доказательство неотправки:** любой `\Throwable` из `sendOnce()`, кроме `DispatchWindowExpiredException`, -> исход `unknown` (резерв НЕ освобождается, закрывает `llm:reservations:reconcile`/billing sync). `isPreSendFailure()`/`hasPositivePreSendProof()` = `true` ТОЛЬКО при позитивном маркере (`cancelledBeforeDispatch`, `proxyAuthFailed && tlsHandshakeMs === 0`, доказанный `DispatchWindowExpired`), никогда по одному отсутствию `metrics`. Property-тест: при всех маркерах `false` результат `false` при любом `metrics`.
- **S-3 `DirectHttpTransport`:** вправе бросать `DispatchWindowExpiredException(provedNotSent: true)` ТОЛЬКО если дедлайн проверен до вызова HTTP-клиента (сокет не открывался).
- **S-4 TOCTOU proved-not-sent:** `interruptLocked()` перечитывает строку `FOR UPDATE` и действует только при `outcome IS NULL AND sent_at IS NULL`; порядок row-локов (`provider_calls` -> `budget_reservations` -> `budget_periods`) одинаков в `interruptLocked`, `ReconcileUnknownReservationsCommand` и receipt-пути. Тест: `interruptLocked` ‖ `reconcile` на одном вызове -> 0 deadlock, 1 финальный исход.
- **S-5 `recordTransportOutcome`:** идемпотентен по `physicalCallId`; его исключение логируется и НЕ меняет финансовый исход (финансовая запись в `RequestLedger` идёт первой). Мост: `transportAttachment instanceof AttemptResult`, иначе запись `unknown`, никогда `not_dispatched`. `ProviderTransportOutcome` не сериализуется (in-process only) — тест на `serialize()` -> исключение.
- **S-6 таймауты:** `WireOptions::$totalTimeoutSeconds` + 30 с ≤ `timeout` Laravel-джоба; `ControLlmDoctorCheck` валит конфиг при нарушении (иначе воркер убивается посреди HTTP -> `unknown`).
- **S-7 AgentHub webhook:** `AgentHubWebhookController` — HMAC (`hash_equals`) + окно timestamp ±300 с + дедуп по `webhook_event_ids`; роут opt-in (`controllm.agenthub.webhook_route_enabled`).

### 5.5. [ревью] DX стороннего хоста: zero-binding boot
`controllm-core` биндит дефолт для КАЖДОГО `#[Spi(kind: Implement)]`, кроме слотов (пустой слот = валидное состояние): `ProviderSendGate` -> `DirectSendGate`; `RoutingSettingsProvider` -> `ConfigRoutingSettingsProvider`; `CredentialResolver` -> `ConfigCredentialResolver`; `SecretRedactor` -> `DefaultSecretRedactor`; `RetryEligibilityPolicy` -> `DefaultRetryEligibilityPolicy`; `TenantContextResolver` -> single-tenant; `Authorizer` -> deny-all; `LlmAlertNotifier` -> PSR-3 лог; `LlmIncidentGateway`, `AsyncOperationWake`, `ReusableCorrectionProvider`, `SpendScopeResolver` -> Null-реализации; `PromptScopeRegistry` -> config-реестр; `UsageSource` -> `TrackingUsageSource`; `OpenAiCostsTransport`/`AgentHub*Transport` -> HTTP-реализации (активны только при включённом провайдере). `PromptContextProvider` — слот `contributor` (0 вкладов по умолчанию). Тест `ZeroBindingBootTest`: Testbench только с `ControLlmServiceProvider`, без `proxyma-core`/`filament`/`spatie/laravel-settings`, итерирует `resources/contracts/php-api.json` и `app()->make()` каждого Implement-SPI вне слотов — 0 ошибок.

---

## 6. Боевые инварианты и чеклист верификации (CI Gates)

1. **Packman Quality Gates:** `vendor/bin/packman gate` (все 16 гейтов: `ConfigCompositionGate`, `OwnershipGate`, `AttributesArchitectureGate`, `ModuleLayoutGate`, `PackageDocsGate`, `SchemaGate`, `ProviderSizeGate <= 80`, `TableOwnershipGate`, `TableWriteOwnershipGate` и др.), `php-api --check`, `error-codes --check`, `config-schema --check`, `phpstan level: max`, `pint --test`. В `agelto` после интеграции: `packman gate` без новых baseline-исключений (0 `#[Internal] ControLlm\*` импортов, 0 записей в 17 пакетных таблиц мимо `#[Api]`).
2. **Zero-Peer Test:** `axiomasoft/controllm-core` проходит все unit + PG17 integration тесты в Orchestra Testbench **без `axiomasoft/proxyma-core` и без `filament/filament`** (`DirectHttpTransport` + `DirectSendGate` + `SmartTargetResolver` + `RequestLedger` + `llm:reservations:reconcile`) + `ZeroBindingBootTest` (5.5).
3. **Финансовые, fail-closed и concurrency регрессионные тесты:**
   - Запрет `billing_tier = 'free_noncommercial'` (правило + DB CHECK); `subscription_quota` даёт `cost = 0`, `— (подписка)`, реальные токены; `DefaultRetryEligibilityPolicy` (zero-cost subscription retry по снимку исходного вызова vs strict `metered_api`).
   - Атомарное создание `{$p}budget_accounts` при `upsertAccount()`/`ActivateLlmAccountAction`/сиде; отсутствие строки -> отказ (I-2); `hasPostClaimTopUp()` защищает от повторной паузы после top-up.
   - `ProviderTransportOutcome`: 100% паритет `isPreSendFailure()` и `hasPositivePreSendProof()` (включая `responseHeadReceived`, `cancelledBeforeDispatch`, `proxyAuthFailed` + `tlsHandshakeMs === 0`) + property-тест S-2.
   - S-1 (параллельный double-claim), S-4 (`interruptLocked` ‖ reconcile), I-1 (0 advisory-локов во время `sendOnce`), 2 параллельных `resolveAndReserve` на один `spend_scope_key` с остатком бюджета на 1 вызов -> ровно 1 резерв.
   - `ProxymaSendGate` + `ProxymaDispatchProofVerifier` (через `AttemptProofQueries`, **0 импортов `PackageSchema`**) + `ProxymaPolicyFilter` (`withoutProbeBudgets`).
   - Тест кастомного `TablePrefix` (`cllm_` и максимальный `abcdefg_`) проверяет, что `cllm_request_identity_guard()` срабатывает на `cllm_provider_requests`, `cllm_provider_calls`, `cllm_budget_reservations`, безусловно запрещает любой `UPDATE` (включая no-op) и `DELETE` на `cllm_financial_actions`, а привязка функции к посторонней таблице даёт `unexpected table`; изменение `wire_fingerprint` после claim -> `23514`.
   - Тест `{$p}call_scopes`: pruning (a)/(b) удаляет только scope-less строки, обнуляет `provider_state`+`expires_at` у scoped; `UPDATE`/`DELETE` scoped-строки -> `23514`; `CHECK expiry` отвергает TTL без `provider_state`.
   - `routing_policies`: CHECK отвергает `{"min_pages": "5"}`, `{"min_pages": -1}`, `{"min_pages": 5.5}`, `{"min_pages": 10, "max_pages": 5}`, `{"requires_raw_pdf_vision": "true"}` с ошибкой `23514` (а не `22P02`); `revision` растёт на любом содержательном `UPDATE` и не растёт на no-op.
4. **Adoption (`agelto`, PG17):** прогон 4.3 на анонимизированном снапшоте prod; каждый `ASSERT_SQL` имеет негативный тест (подложить конфликт -> миграция откатывается целиком, `llm_provider_call_states` на месте, триггеры прежние); джоба `schema-parity` (4.3 шаг 6); golden-паритет (5.3).
5. **Domain Leak Ban:** `! grep -rnEi '\b(agelto|smeta|estimate|zakupki|eis|44fz|prc_[a-z_]+)\b' packages/*/src packages/*/config packages/*/database packages/*/resources` -> 0 совпадений; `! grep -rn 'App\\' packages/*/src` -> 0.
