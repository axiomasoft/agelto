# 00 — Мастер-план, архитектура и карта изменений (Agelto + AgentHub)

Этот документ — главный чертёж кросс-репозиторной реализации. Он фиксирует компонентную архитектуру, сквозные потоки данных, точную карту создаваемых/изменяемых файлов в **Agelto** (`/home/vostrikov/projects/agelto/agelto`) и **`axiomasoft/agenthub`** (`/home/vostrikov/projects/packages/agenthub`), а также глобальные критерии готовности (DoD).

---

## 1. Компонентная архитектура (Mermaid)

```mermaid
flowchart TD
    subgraph AGELTO["Agelto (Laravel 13 + Filament 5 + PostgreSQL 17)"]
        subgraph DEF["Базовый дефолтный поток (НЕ МЕНЯЕМ)"]
            Env["config/llm.php (ENV: 1 ключ Gemini / OpenAI)"]
            AutoPipe["Авто-парсинг (run_role=default) -> published_analysis_run_id"]
        end

        subgraph EXP["Параллельный экспериментальный разбор и выбор основной"]
            AdminUI["Filament: карточка сметы/документа<br/>'Прогнать другой моделью' + Сравнение + 'Сделать основной'"]
            SyncCmd["AgentHubCatalogSynchronizer -> llm_execution_targets"]
            CandLauncher["LaunchCandidateAnalysisAction (run_role=candidate)"]
            PrimSwitch["SelectPrimaryEstimateAction (selectPrimary A->B->C->A)"]
        end

        subgraph CORE["Общее ядро Agelto (Process Core + Ledger + Proxyma)"]
            Gate["AnalysisProviderSendGate + Proxyma (joint claim)"]
            Ledger["RequestLedger + ReceiptStore + llm_async_operations"]
            DocHandler["AttachedDocumentExtractionHandler (Extraction on AnalysisRun)"]
            Writer["Общий EstimateWriter -> prc_estimates (provenance v1/v2)"]
        end
    end

    subgraph DIRECT["Прямой HTTP API (автономный режим без Hub)"]
        DefAPI["Gemini / OpenAI / OpenAI-compatible (из ENV)"]
    end

    subgraph HUB["axiomasoft/agenthub (Rust + PG 17, опциональный хаб)"]
        CatAPI["GET /v1/catalog (tenant-scoped через EligibilityMatrix)"]
        FilesAPI["POST /v1/files (загрузка сметы -> file_id)"]
        JobsAPI["POST /v1/jobs (messages + attachments[file_id] + json_schema + strict target)"]
        LookupAPI["GET /v1/jobs/{id}, /result, /receipt, /by-idempotency/{key}"]
        CatDB[("PostgreSQL 17:<br/>provider_models, account_model_policy,<br/>cli_accounts, api_accounts (Ф4),<br/>account_leases, execution_jobs")]
        Ingest["bwrap ingest-worker (--unshare-net, cgroup v2)<br/>xlsx/xls/gge/xml/pdf -> RO /workspace"]
        subgraph RUNNERS["Исполнители AgentHub"]
            Agy["Antigravity CLI (Neon / Argon / Carbon)"]
            Grok["Grok CLI"]
            Codex["Codex CLI (GPT-6.2 / GPT-6.1 Tera)"]
            ExtraAPI["Доп. OpenAI / Gemini / OpenAI-compatible ключи (Ф4)"]
        end
    end

    Env --> AutoPipe --> Gate --> DefAPI
    AutoPipe --> Writer

    AdminUI --> SyncCmd
    AdminUI --> CandLauncher
    AdminUI --> PrimSwitch

    SyncCmd -. "GET /v1/catalog (Bearer client token)" .-> CatAPI
    CandLauncher --> DocHandler
    DocHandler --> Gate
    Gate --> Ledger
    Ledger -- "1. Upload файла" --> FilesAPI
    Ledger -- "2. Submit async job (Idempotency-Key)" --> JobsAPI
    Ledger -- "3. Poll / Lookup / Receipt" --> LookupAPI
    DocHandler --> Writer

    CatAPI --> CatDB
    JobsAPI --> CatDB
    JobsAPI --> Ingest
    Ingest --> Agy
    Ingest --> Grok
    Ingest --> Codex
    JobsAPI --> ExtraAPI
```

---

## 2. Сквозной поток: параллельный разбор через AgentHub → сравнение → «Сделать основной»

```mermaid
sequenceDiagram
    autonumber
    actor Admin as Оператор (Filament)
    participant Agelto as Agelto Process Core
    participant Ledger as RequestLedger + Proxyma
    participant Hub as AgentHub (Rust)
    participant CLI as bwrap CLI (agy / grok / codex)

    Admin->>Agelto: Выбрать (agy-main, Neon, effort=high) -> "Запустить разбор" (command_id)
    Agelto->>Agelto: startCandidateLocked(): создать prc_analysis_runs<br/>(run_role=candidate, input_mode=attached_document_dialogue).<br/>current_analysis_run_id и published_analysis_run_id НЕ МЕНЯЮТСЯ!

    Agelto->>Ledger: Authorize + Joint Claim (physical_call_id = K, provider=agenthub)
    Ledger->>Hub: POST /v1/files (оригинал сметы .xlsx/.xls/.gge/.pdf)
    Hub-->>Ledger: 201 {file_id, sha256}
    Ledger->>Hub: POST /v1/jobs (Idempotency-Key: K, messages + attachments:[file_id]<br/>+ agelto_estimates_v1 schema + target:{account_id, model, effort, failover:none})
    Hub-->>Ledger: 202 Accepted {job_id, status: QUEUED}
    Note over Ledger: 202 сохраняется в llm_async_operations (AsyncAck),<br/>НЕ в RequestLedger::capture()! Воркер освобождается.

    Hub->>Hub: ingest-worker -> RO /workspace + захват account_lease (strict account_id)
    Hub->>CLI: Запуск CLI в bwrap (только закреплённые account/model/effort)
    CLI-->>Hub: JSON-результат + usage
    Hub->>Hub: Запись result artifact + terminal_receipt (digest, attempts, cost_confirmed)

    Agelto->>Hub: Poll GET /v1/jobs/{job_id} (при потере 202: GET /v1/jobs/by-idempotency/{K})
    Hub-->>Agelto: COMPLETED + terminal_receipt + GET /v1/jobs/{job_id}/result
    Agelto->>Ledger: ReceiptStore.put(raw) + settleLocked()
    Agelto->>Agelto: Валидация схемы/арифметики -> prc_analysis_document_results<br/>-> EstimateWriter -> prc_estimates(analysis_run_id = B).<br/>Основная смета A не изменена!

    Admin->>Agelto: Сравнить A (Gemini ENV) vs B (Antigravity Neon) vs C (Codex GPT-6.2)
    Admin->>Agelto: Клик "Сделать B основной" (expected_activation_id, command_id)
    Agelto->>Agelto: SelectPrimaryEstimateAction: lock(scope->doc->version->run)<br/>UPDATE published_analysis_run_id = B,<br/>новая строка активации prc_ai_analyses, запись в prc_analysis_promotions
```

---

## 3. Жизненный цикл параллельных кандидатов и переключения основной сметы

```mermaid
stateDiagram-v2
    [*] --> DefaultA : Авто-прогон A (run_role=default) опубликован -> published_analysis_run_id = A

    state "Параллельные кандидаты (Основная = A)" as Parallel {
        state "Run B: agy-main / Neon" as RunB {
            [*] --> B_Running
            B_Running --> B_Ready : Материализована (prc_estimates run=B)
            B_Running --> B_Failed : Ошибка (A не затронута)
        }
        state "Run C: grok-main" as RunC {
            [*] --> C_Running
            C_Running --> C_Ready : Материализована (prc_estimates run=C)
        }
        state "Run D: codex-main / GPT-6.2" as RunD {
            [*] --> D_Running
            D_Running --> D_Ready : Материализована (prc_estimates run=D)
        }
    }

    DefaultA --> Parallel : Оператор запускает 1..N провайдеров из Filament
    Parallel --> PrimaryB : selectPrimary(B) -> published_analysis_run_id = B
    PrimaryB --> PrimaryD : selectPrimary(D) -> published_analysis_run_id = D
    PrimaryD --> DefaultA : selectPrimary(A) -> published_analysis_run_id = A
```

---

## 4. Полная карта создаваемых и изменяемых файлов

### 4.1. Репозиторий `agelto` (`/home/vostrikov/projects/agelto/agelto`)

```text
agelto/
├── config/
│   └── llm.php                                                  # [Ф3] Секция agenthub (connection_id, origin, credential_key, budget_account, sync/poll timeouts)
├── database/migrations/
│   ├── 2026_11_29_100000_add_candidate_runs_and_promotions.php  # [Ф1] run_role, input_mode на prc_analysis_runs; prc_analysis_promotions; provenance v2 CHECK
│   └── 2026_11_30_100000_create_llm_execution_targets_and_async.php # [Ф3] llm_execution_targets, llm_async_operations, prc_analysis_document_results
├── app/
│   ├── Enums/Procurement/Ai/
│   │   ├── AnalysisRunRole.php                                  # [Ф1] Default | Candidate
│   │   └── AnalysisInputMode.php                                # [Ф1] WindowedStructured | AttachedDocumentDialogue
│   ├── Dto/Llm/
│   │   ├── Catalog/ExecutionTargetSnapshot.php                  # [Ф3] Неизменяемый DTO цели каталога (account, model, effort, capabilities, billing)
│   │   └── Async/AsyncOperationAck.php                          # [Ф3] Подтверждение 202 (remote_job_id, idempotency_key, status)
│   ├── Dto/Procurement/Ai/
│   │   ├── Execution/CanonicalEstimateDocument.php              # [Ф1/Ф3] Общий нормализованный контракт для EstimateWriter
│   │   └── Inputs/DocumentExtractionInput.php                   # [Ф3] Вход extraction на владельце AnalysisRun (для attached_document_dialogue)
│   ├── Models/Llm/
│   │   └── ExecutionTarget.php                                  # [Ф3] Eloquent-модель кэша llm_execution_targets
│   ├── Models/Procurement/Estimate/
│   │   └── Estimate.php                                         # [Ф1] scopePrimary(), связь analysisRun(), вычисляемый is_primary
│   ├── Repositories/Llm/
│   │   ├── Catalog/ExecutionTargetRepository.php                # [Ф3] Атомарный sync/read/disable целей AgentHub
│   │   └── Async/AsyncOperationRepository.php                   # [Ф3] Долговечная связь physical_call_id <-> remote_job_id
│   ├── Repositories/Procurement/Ai/
│   │   ├── AnalysisRepository.php                               # [Ф1] startCandidateLocked(), чтение run_role / input_mode
│   │   ├── AnalysisRequestRepository.php                        # [Ф1] Разделение linkLocked()/current() для candidate vs default
│   │   ├── AnalysisRunReadRepository.php                        # [Ф1] Статус кандидата по его работе, без ложного superseded
│   │   ├── AnalysisResultProjectionRepository.php               # [Ф1] activateExtractionLocked() по command_id (A->B->C->A без сброса superseded_at)
│   │   ├── AnalysisPromotionRepository.php                      # [Ф1] Append-only prc_analysis_promotions + selection_revision
│   │   ├── DocumentResultRepository.php                         # [Ф3] Хранилище prc_analysis_document_results (immutable JSON + digest + job_id)
│   │   └── PublicationRepository.php                            # [Ф1/Ф3] Разделение materialize vs activate; вызов общего EstimateWriter
│   ├── Services/Llm/
│   │   ├── Providers/AgentHubWireCodec.php                      # [Ф3] Компиляция POST /v1/jobs и декодирование terminal_receipt
│   │   ├── Providers/AgentHubReceiptPolicy.php                  # [Ф3] Оценка terminal_receipt (subscription_quota vs metered_api, cost_confirmed)
│   │   └── AgentHub/
│   │       ├── AgentHubCatalogSynchronizer.php                  # [Ф3] GET /v1/catalog -> ExecutionTargetRepository (ошибка sync не чистит кэш)
│   │       └── AgentHubJobClient.php                            # [Ф3] Upload /v1/files, Submit /v1/jobs, Poll /v1/jobs/{id}, Lookup /by-idempotency/{key}
│   ├── Services/Procurement/Process/Execution/
│   │   ├── SchemaSupportedStages.php                            # [Ф3] Допуск AnalysisRun как второго владельца Extraction (для attached_document_dialogue)
│   │   └── SubjectLockResolver.php                              # [Ф1] Candidate invalidation только по (current_version_id, head_generation)
│   ├── Services/Procurement/Extraction/
│   │   ├── Orchestration/
│   │   │   ├── LaunchCandidateAnalysisAction.php                # [Ф1/Ф3] Идемпотентный запуск параллельного candidate run (окна или диалог с файлом)
│   │   │   ├── SelectPrimaryEstimateAction.php                  # [Ф1] Ручное перещёлкивание published_analysis_run_id + активация проекции
│   │   │   ├── AttachedDocumentExtractionHandler.php            # [Ф3] Async цикл upload->submit(202)->poll/reconcile->validate->document_result
│   │   │   └── AnalysisProviderConnections.php                  # [Ф3] Ветка agenthub в for($pinned) по стабильному connection_id
│   │   └── Publication/
│   │       ├── EstimateWriter.php                               # [Ф1/Ф3] Общий bulk writer для windowed и attached_document_dialogue (provenance v1/v2)
│   │       └── EstimatePublisher.php                            # [Ф1/Ф3] Поддержка обоих input_mode перед EstimateWriter
│   ├── Console/Commands/Llm/
│   │   └── SyncAgentHubCatalogCommand.php                       # [Ф3] php artisan llm:agenthub:sync
│   └── Filament/Resources/Procurement/
│       ├── Estimates/
│       │   ├── EstimateResource.php                             # [Ф1] Дефолтный фильтр "Только основные" + поддержка legacy
│       │   ├── Pages/ViewEstimate.php                           # [Ф1/Ф3] Action "Прогнать другой моделью", переключение основной, сравнение вариантов
│       │   ├── RelationManagers/CandidateRunsRelationManager.php # [Ф1] Список всех прогонов документа (default + кандидаты, статус, модель, итоги, кнопка "Сделать основной")
│       │   └── Pages/CompareEstimateRunsPage.php                # [Ф1] Экран сравнения A vs B (разделы, строки, итоги, покрытие, замечания валидатора)
│       └── Ai/ExecutionTargets/
│           └── ExecutionTargetResource.php                      # [Ф3] Read-only просмотр синхронизированных целей AgentHub + кнопка "Синхронизировать" + локальный toggle enabled
└── tests/
    ├── Feature/ProcessCore/Llm/
    │   ├── CandidateRunsAndPrimarySelectionTest.php             # [Ф1] Параллельные кандидаты, обратный порядок завершения, A->B->C->A, смена head
    │   ├── AgentHubCatalogSyncTest.php                          # [Ф3] Sync, отзыв цели, ошибка sync не чистит кэш, восстановление старого PinnedLlmContext
    │   └── AgentHubAsyncDialogueExtractionTest.php              # [Ф3] Fake AgentHub: 202, потеря 202 + lookup, poll, receipt, EstimateWriter, primary не меняется
    └── Support/ProcessCore/schema-inventory.json                # [Ф1/Ф3] Синхронизация инвентаря схемы
```

### 4.2. Репозиторий `axiomasoft/agenthub` (`/home/vostrikov/projects/packages/agenthub`)

```text
agenthub/
├── migrations/
│   ├── 0006_provider_models_and_policy.sql                      # [Ф2] provider_models, account_model_policy, target_selector в execution_jobs
│   └── 0007_accounts_and_api_accounts.sql                       # [Ф4] accounts + api_accounts (OpenAI / Gemini / OpenAI-compatible с secret_ref)
├── crates/
│   ├── agenthub-core/src/
│   │   ├── models.rs                                            # [Ф2] ProviderModel, TargetSelector, FailoverPolicy, ModelCapabilities
│   │   ├── eligibility.rs                                       # [Ф2] Проверка точной пары (account, model, effort), строгий pin, разделение egress и paid_fallback
│   │   └── preset_compiler.rs                                   # [Ф2] Выбор явной пары (model, effort), лимит 32 КиБ схемы для grok (post_validate)
│   ├── agenthub-db/src/
│   │   ├── catalog.rs                                           # [Ф2] Запросы provider_models + account_model_policy + cli_accounts + api_accounts
│   │   ├── jobs.rs                                              # [Ф2] find_by_idempotency_key(), сохранение requested_target отдельно от pinned_account_id
│   │   └── lease.rs                                             # [Ф2] Проверка неизменяемого requested_target на захвате lease и repair
│   ├── agenthub-runners/src/
│   │   ├── pool_tier.rs                                         # [Ф2] Строгий failover_policy=none (никогда не переключает аккаунт и не уходит в HTTP)
│   │   ├── codex.rs                                             # [Ф2] Разделение requested_model и reported_model (nullable)
│   │   ├── gemini_http.rs                                       # [Ф4] Native Gemini HTTP-адаптер для api_accounts
│   │   └── orchestrator.rs                                      # [Ф2/Ф4] Интеграция catalog quota_group + динамический реестр api_accounts
│   └── agenthub-server/src/
│       ├── routes/
│       │   ├── mod.rs                                           # [Ф2] Регистрация /v1/catalog, /v1/jobs, /v1/jobs/{id}/receipt, /v1/jobs/by-idempotency/{key}
│       │   ├── catalog.rs                                       # [Ф2] GET /v1/catalog (scope catalog:read)
│       │   ├── jobs.rs                                          # [Ф2] POST /v1/jobs (messages + attachments[file_id] + response_format + target + async), lookup, receipt
│       │   └── admin.rs                                         # [Ф2/Ф4] CRUD provider_models, account_model_policy, api_accounts
│       └── execution.rs                                         # [Ф2] Единый pipeline ingest вложений file_id -> RO /workspace + сохранение terminal_receipt
└── packages/laravel/                                            # [Ф4, опционально] Вынос тонкого клиента при подключении 2-го Laravel-проекта
```

---

## 5. Глобальные критерии готовности (Global Definition of Done)

1. **Agelto (`agelto_core_test`):**
   - `make core-quality` (Pint + PHPStan/Larastan) — 0 ошибок.
   - `make core-test-ai`, `make core-test-concurrency`, `make core-test-network`, `make core-test-regression` — 100% зелёные.
   - `DomainLayoutTest`, `CoreKnowsNoDocumentTypeTest` и `schema-inventory.json` актуальны и зелёные.
   - Дефолтный авто-разбор через ENV работает без поднятого AgentHub.
2. **AgentHub (`cargo` + PG 17):**
   - `cargo fmt --all --check`, `cargo clippy --workspace --all-targets -- -D warnings`, `cargo test --workspace --locked` — 0 ошибок и 0 предупреждений.
   - `postgres_integration` и контрактные тесты `agy`, `grok` (включая схему > 32 КиБ) и `codex` (чтение вложения из `/workspace`) зелёные.
3. **Пилотная приёмка:**
   - На реальной смете (`.xlsx`, `.xls`, `.gge`, `.pdf`) в Agelto при наличии опубликованной дефолтной сметы A оператор из Filament запускает параллельно `Antigravity` (Neon/Argon/Carbon), `Grok` и `Codex` (GPT-6.2 / GPT-6.1 Tera), сравнивает результаты (строки, разделы, итоги, покрытие, стоимость) и свободно перещёлкивает основную смету A→B→C→A без потери истории и без побочных изменений.
