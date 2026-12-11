# 01. `agenthub` — Механический план де-доменизации и архитектуры Capability Packs

Репозиторий: **`/home/vostrikov/projects/packages/agenthub`** (Rust virtual workspace, сейчас 7 → целевые **9 crates**, edition 2024, MSRV 1.99.1).
Смежный исходник для разделения: **`/home/vostrikov/projects/agelto/agelto/tools/doc-kit`**.
Сквозные контракты API v1.1 и схем: [05-cross-package-contracts.md](./05-cross-package-contracts.md#2-контракт-a-controllm-core---agenthub-http-api-v11) (предлагаемые правки 05 — в [Приложении A](#приложение-a-предлагаемые-правки-05-cross-package-contractsmd-применяет-владелец-05)).

> [!IMPORTANT]
> **Ревизия Opus (2026-12-11).** План сверен точечно с кодом (`crates/*/Cargo.toml`, `git status`, `main.rs`, `lifecycle.rs:66-90`, `worker.rs:20-50,390-410`, `presets.rs`, `migrations/0002`). Исправлено: инвентаризация незакоммиченных файлов (21, а не 18), граница процесса `ingest-worker` для `NormalizerRegistry`, сломанный regex Domain-Leak гейта, `DROP COLUMN` в 0009 (нарушал rollback), отсутствие разбивки PR 1.1–1.4, семантика выбора паков ingest vs sandbox, alias пресета, `deny_unknown_fields` в `IngestSpec`, Validator-профиль без системных RO-маунтов, `allowed-tools` во frontmatter `extra_skills`, ключ идемпотентности. Все места, помеченные «**Решение:**», — зафиксированы и не требуют додумывания.

---

## 1. Философия и архитектура модульных блоков (`Capability Packs`)

`agenthub` разделяется на **компактную универсальную оболочку CLI-агентов (`agenthub-core`)** и **подключаемые функциональные блоки (`Capability Packs`)**, первым официальным из которых является **песочница для анализа документов (`document-analysis`)**:

1. **Базовая оболочка `agenthub-core`** — знает только про CLI-провайдеров (`agy`, `codex`, `claude`, `gemini`, `grok`), HTTP fallback (`openai`, `gemini`, `openai_compatible`), мульти-тенантные клиенты, пулы аккаунтов, лизы `account_leases`, PAMWS-планировщик, OAuth/PTY, вебхуки, `bubblewrap`/cgroup-изоляцию, базовый `pass_through` ingest с защитой от ZIP-бомб, **встроенные** OOXML-профили (`ooxml_xlsx`, `ooxml_docx`, `odf_ods`), универсальный `ValidationRepairExecutor` (встроенный `JsonSchemaValidator` по `/workspace/schema.json`) и **`external_command`-валидаторы** (они ядровые, не требуют feature пака).
   - Базовый Docker-образ `runtime-core`: **только** `bubblewrap`, `ca-certificates`, `tzdata` (+ опционально `nodejs` при `ENABLE_NODE_CLI=1`). Никакого `python3`, `poppler-utils`, `jq`, `docling`, Excel-парсеров и тем более смет!
2. **Официальный подключаемый блок `document-analysis` (песочница работы с документами)**:
   - Поставляется как:
     - Rust crate `crates/agenthub-pack-document-analysis` (подключается в `agenthub-server` через Cargo feature `pack-document-analysis`; **ingest-время**: нормализаторы xlsx/xlsb/xls/xml + `pdf_sidecar` hook),
     - Универсальная CLI-утилита **и библиотека** `crates/agenthub-doc-kit` (`lib.rs` + бинарник `agenthub-doc-kit`; **runtime-время в песочнице**: `inspect`, `excel-dump`, `pdf-extract`, `prepare-reference`). **Инвариант переиспользуемости:** `agenthub-doc-kit` **не зависит ни от одного `agenthub-*` крейта** (проверяется CI, §7) — его можно `cargo install`/подключить git-зависимостью в любой проект,
     - Docker target `runtime-document-analysis` (`FROM runtime-core` + `python3`, `jq`, `poppler-utils`, `/opt/capability-packs/document-analysis/bin/agenthub-doc-kit`),
     - Опциональный sidecar `deploy/docling-ocr` (`--profile ocr`),
     - Нейтральный системный скилл `packs/document-analysis/skills/workspace-document-tools/SKILL.md`.
   - Работает в **любом проекте** (договоры, накладные, техзадания, финансовая отчётность, строительные сметы) без единой строчки бизнес-домена внутри `agenthub`.
   - **Граница ответственности (без дублирования):** `agenthub-ingest` — детект формата + ZIP/XML-guards + реестр (без парсеров); `agenthub-pack-document-analysis` — однократная серверная нормализация при ingest (summary, formula audit, CWE-1236 детектор) → артефакты в `manifest.json`; `agenthub-doc-kit` — интерактивные дампы для агента внутри bwrap. Общая только зависимость `calamine.workspace = true`; общий код (`open_workbook_auto` и т.п.) **не** выносится в отдельный крейт в v1.1. **Решение:** если пересечение кода превысит ~200 строк — в v1.2 выделить leaf-крейт `agenthub-docmodel` без `agenthub-*` зависимостей.
3. **Расширяемость хост-проектом без форка `agenthub` (4 ортогональные точки):**
   - **Точка 1 — Декларативные контейнерные профили (`[[ingest.zip_profiles]]`)**: любой ZIP-формат хоста (`.gsfx` в `agelto` с `data.xml` и `skip_prefixes = ["attachments/"]`, `.asice`/`.edoc` в юридическом проекте) описывается в `agenthub.toml`, без правки Rust-кода. Хост-профили могут иметь **только** `format = "opaque_container"` (нельзя выдать произвольный ZIP за `xlsx` и натравить на него нормализатор).
   - **Точка 2 — Пользовательские Tool Packs (`[capability_packs.<id>]`)**: read-only каталог `mount_dir` монтируется в `bwrap` (`--ro-bind` -> `/opt/packs/<id>` + `/opt/packs/<id>/bin` добавляется в **конец** `PATH`) с проверкой `requires_binaries` на старте в `agenthub-preflight`. Так `agelto` подключает доменный бинарник `agelto-estimates-kit`.
   - **Точка 3 — Композируемые скиллы (`skills_enabled` + pack `skills_dir` + per-job `extra_skills`)**: базовый скилл пака `workspace-document-tools` дополняется доменным скиллом клиента (`estimate-audit-rules` из `agelto` или `legal-redline-rules`).
   - **Точка 4 — Подключаемые валидаторы (`validators: Vec<ValidatorSpec>`)**: встроенный `json_schema`, изолированный `external_command` в `bwrap --unshare-net --seccomp` с непрозрачным `validator_config: Option<Value>` и настраиваемым `repair_prompt_template`, либо клиентская валидация + follow-up job через `previous_job_id`.
4. **Две независимые оси выбора паков (Решение, ключевой инвариант обратной совместимости):**
   - **Ingest-ось (server-wide):** набор нормализаторов определяется паками, **скомпилированными** (feature) **и** `enabled = true` в конфиге — **независимо от пресета задачи**. Так `code-architect` с загруженным xlsx получает те же нормализованные артефакты, что и до рефакторинга.
   - **Sandbox-ось (per-job):** что монтируется в `bwrap` и какие скиллы пака видит агент — `effective_packs(job) = (request.capability_packs ?? preset.capability_packs) ∩ preset.capability_packs ∩ config.enabled_packs`, дополнительно фильтр `pack.sandbox_policies ∋ текущий BwrapProfile`.

---

## 2. Шаг 0 (ДО рефакторинга): Разбор 21 текущего незакоммиченного файла в `agenthub`

Фактическое состояние (`git status --short`, сверено 2026-12-11): **19 изменённых + 2 неотслеживаемых = 21**. Инвентаризация Neon (18) пропустила 3 файла Agy `XDG_CONFIG_HOME` (добавлены в PR-0A п.14–16).

**Предусловие:** `cd /home/vostrikov/projects/packages/agenthub && git status --short | wc -l` → `21`. Если число другое — СТОП, переинвентаризировать (не коммитить вслепую). Перед PR-0B сохранить доменные хаки вне репо: `git diff -- crates/agenthub-ingest/src/magic.rs crates/agenthub-ingest/src/worker.rs config/skills/document-audit-rules/SKILL.md deploy/Dockerfile > ../agenthub-pr0b-domain-hacks.patch` (справочник для PR 1.2 и для агента `agelto`).

### PR-0A: Закоммитить чистые инфраструктурные фиксы (`[INFRA_KEEP]`, 16 файлов)
1. `migrations/0008_cli_account_concurrency.sql` — добавить в git (`max_concurrency <= 8`, `slot < 64`).
2. `crates/agenthub-core/src/config.rs` — `DeclarativeAccountConfig.max_concurrency` (L297-298, L326-339).
3. `crates/agenthub-db/src/accounts.rs` — `ON CONFLICT` sync `max_concurrency` (L104).
4. `crates/agenthub-db/src/lease.rs` — multi-slot `ensure_slot_free` + `generate_series(0, max_concurrency - 1)`.
5. `crates/agenthub-runners/src/process.rs` — `prepare_isolated_credentials_dir` в sibling `<attempt_root>/credentials` (disjoint от `ephemeral_home`) + `copy_dir_recursive_no_locks` + `AGY_XDG_CONFIG_HOME` + unit-тест.
6. `crates/agenthub-runners/src/pool_tier.rs` — пропуск shared `profile_dir` cleanup при `max_concurrency > 1`.
7. `crates/agenthub-server/src/lifecycle.rs` — проброс `max_concurrency` в `sync_declarative_config`.
8. `crates/agenthub-server/src/execution.rs` — concurrency SQL в `candidate()`, `tracing::warn!`, loopback CLI routes.
9. `crates/agenthub-core/src/preset_compiler.rs` — пропуск `--agent agenthub-default` для `ProviderKind::Agy`.
10. `crates/agenthub-runners/src/grok.rs` — `extract_last_json_object()` *(заменить тестовую фикстуру `"estimates"` на L86 на `"items"` перед коммитом!)*.
11. `crates/agenthub-sandbox/src/preflight.rs` — stderr snippet, допуск `"Not signed in"` для CLI-зонда, игнор ошибки `terminate` после `Ok`.
12. `crates/agenthub-server/src/routes/jobs.rs` — сброс `requires_raw_pdf_vision = false` при наличии вложения `role == "reference"` (если vision не запрошен явно).
13. `docker-compose.yml` — `cap_add: [SYS_ADMIN]`.
14. `crates/agenthub-auth/src/manager.rs` (L540-547) — `ProviderKind::Agy` логин: `create_dir_all(profile/xdg-config)` + `XDG_CONFIG_HOME=/home/runner/.gemini/xdg-config`.
15. `crates/agenthub-runners/src/prober.rs` (L246-262) — `extra_env` с `XDG_CONFIG_HOME = process::AGY_XDG_CONFIG_HOME` для Agy-зонда (зависит от п.5 — коммитить **вместе**).
16. `crates/agenthub-sandbox/src/bwrap_cmd.rs` (L427) — `"XDG_CONFIG_HOME"` в allowlist `--setenv` в `add_network_and_cli_common`. **[SECURITY]** Добавить unit-тест: значение `XDG_CONFIG_HOME` принимается только если начинается с `/home/runner/` (иначе отбрасывается), чтобы allowlist не открыл произвольный путь.

**DoD PR-0A:** `cargo fmt --all --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace` зелёные; `git status --short` содержит ровно 5 файлов PR-0B.

### PR-0B: Откатить/изолировать доменные костыли (`[REVERT / REFACTOR]`, 5 файлов)
1. `crates/agenthub-ingest/src/magic.rs` — **откатить** хак `gsfx`/`docx -> DetectedFormat::Txt` (`git checkout -- crates/agenthub-ingest/src/magic.rs`); в PR 1.2 реализовать `ZipContainerProfile` (сохранив `xl/printersettings/` в встроенном профиле `ooxml_xlsx`). ⚠️ Между PR-0B и PR 1.2 загрузки `.gsfx` в dev-`agelto` отклоняются — допустимо (dev), агенту `agelto` использовать `pass_through=true` или ждать PR 1.2.
2. `crates/agenthub-ingest/src/worker.rs` — **оставить** только `read_log_tail(stderr)` (L750-785) через `git add -p`; костыль глотания `IngestError::Invalid` (L290-335) откатить — он исчезает окончательно в PR 1.2 после де-сметизации `workbook_normalizer`.
3. `config/skills/document-audit-rules/SKILL.md` — `git checkout --` (не коммитить); разделение на `packs/document-analysis/skills/workspace-document-tools/SKILL.md` и сметный скилл `agelto` — в PR 1.4.
4. `deploy/Dockerfile` — закоммитить `ARG CARGO_BUILD_JOBS=2` **и временно сохранить** `python3 jq poppler-utils` в единственном runtime-стейдже (комментарий `# TODO(PR 1.4): move to runtime-document-analysis`). **[CRITICAL]** Удалять `python3` нельзя до PR 1.1: текущий preflight `WorkspaceCompute` вызывает `/usr/bin/python3` (`preflight.rs:493-503`) — образ перестанет стартовать.
5. `docker-compose.local.yml` — **НЕ коммитить в `agenthub`** (`agelto_dev_agelto_network`); добавить `docker-compose.local.yml` и `config/agenthub.local.toml` в `.gitignore`; шаблон локальной стыковки — в `agelto/docker/agenthub/docker-compose.local.yml` (план 04/`agelto`).

**DoD PR-0B:** `git status --short` → пусто (`docker-compose.local.yml` скрыт `.gitignore`); `cargo test --workspace` зелёный.

---

## 3. Целевая полная структура файлов и папок `/home/vostrikov/projects/packages/agenthub`

```text
/home/vostrikov/projects/packages/agenthub/
├── Cargo.toml                                    # virtual workspace: 9 crates (убрать комментарий Минстроя/.gge на L77!)
├── Cargo.lock
├── rust-toolchain.toml
├── .dockerignore                                 # НОВЫЙ: target/ .git/ docker-compose.local.yml config/agenthub.local.toml *.pem *.crx
├── ARCHITECTURE.md                               # обновлена: 0 упоминаний smeta/gge/421пр; раздел «Capability Packs»
├── README.md                                     # обновлена: runtime-core vs Capability Packs, Docker + bare-metal установка пака
├── docker-compose.yml                            # базовый compose (AGENTHUB_IMAGE_TARGET=runtime-core|runtime-document-analysis)
├── .gitignore                                    # + docker-compose.local.yml, config/agenthub.local.toml
├── .github/workflows/ci.yml                      # + zero-peer job, cargo-tree гейты, domain-leak gate, docker targets (§7)
├── migrations/
│   ├── 0001_init_accounts_and_leases.sql         # историческая (НЕ ТРОГАТЬ: sqlx checksum)
│   ├── ...
│   ├── 0008_cli_account_concurrency.sql          # PR-0A
│   └── 0009_generalize_presets_and_validators.sql# PR 1.1, EXPAND-only: новые колонки + backfill, БЕЗ DROP (§4.4)
│   # 0010_drop_legacy_preset_columns.sql         # ОТЛОЖЕНО до v1.2 (CONTRACT-шаг, §4.4) — в этом рефакторинге НЕ создаётся
├── config/
│   ├── agenthub.example.toml                     # [capability_packs.*], [[ingest.zip_profiles]] (нейтральный пример acme_container), [validators.*], [jobs] extra_skills_enabled
│   ├── agenthub.docker.toml                      # убран хардкод "agelto-app" -> env AGENTHUB_ALLOWED_INTERNAL_HOSTS
│   ├── schemas/
│   │   ├── agenthub_catalog.v1.schema.json       # v1.1: + api_version, server_features, capability_packs[], validators[]
│   │   ├── agenthub_job_request.v1.schema.json   # v1.1: + capability_packs, extra_skills, validator_config, repair_prompt_template
│   │   ├── agenthub_terminal_receipt.v1.schema.json # v1.1: + warnings[] (опц.), error.code validator_execution_failed
│   │   ├── manifest.v1.schema.json               # v1.1: плоский detected_format (unit opaque_container) + container_profile_id + нейтральный ArtifactKind
│   │   └── request_manifest.v1.schema.json       # + capability_packs, extra_skills, validator_config, repair_prompt_template
│   │   # УДАЛЕНО: smeta_audit_result.v1.schema.json
│   ├── skills/                                   # skills_root_dir ядра (после PR 1.4 без document-audit-rules)
│   └── seed_presets/
│       ├── code-architect.toml                   # чистый пресет ядра (capability_packs = [], validators = [])
│       └── structured-document-extractor.toml    # ЗАМЕНА structured-document-auditor.toml (capability_packs = ["document-analysis"], 0 НДС/смет)
├── packs/                                        # Официальные ассеты Capability Packs
│   └── document-analysis/
│       ├── pack.toml                             # манифест пака (схема — §4.3.6)
│       └── skills/
│           └── workspace-document-tools/
│               └── SKILL.md                      # ЧИСТЫЙ скилл песочницы (/workspace/*, /scratch, python3, jq, agenthub-doc-kit, schema.json, opaque_container=.bin)
├── deploy/
│   ├── Dockerfile                                # multi-stage: builder -> runtime-core -> runtime-document-analysis (§5)
│   ├── docker-compose.yml
│   ├── agenthub.service                          # + ReadOnlyPaths=/opt/capability-packs /etc/agenthub/packs
│   ├── apparmor-bwrap-setup.sh
│   ├── nginx.conf
│   ├── nginx.compose.conf
│   └── docling-ocr/{Dockerfile,app.py,test_app.py}
├── scripts/
│   ├── prepare-cli-bundles.sh
│   ├── install-pack-document-analysis.sh         # НОВЫЙ: bare-metal установка пака (§5.3)
│   └── check-domain-leaks.sh                     # НОВЫЙ CI-скрипт (точный текст — §7.2)
├── assets/admin/{app.js, index.html}             # редактор пресета: capability_packs/validators/validator_config/repair_prompt_template
└── crates/                                       # 9 crates в virtual workspace:
    ├── 1. agenthub-core/                         # ЯДРО: модели, конфиг, PAMWS, компилятор пресетов, trait ResponseValidator, ValidationDiagnostic
    │   └── src/{lib,config,decimal,eligibility,errors,ids,models,pamws,preset_compiler,preset_loader,ssrf,trace,validation}.rs
    ├── 2. agenthub-db/                           # ЯДРО: PostgreSQL persistence
    │   └── src/{accounts,api_accounts,auth_sessions,catalog,clients,error,jobs,lease,lib,outbox,presets,quotas,retention,uploaded_files,ws_tickets}.rs
    ├── 3. agenthub-sandbox/                      # ЯДРО: bwrap + cgroups + snapshot + preflight + SkillResolver
    │   └── src/{lib,bwrap_cmd,cgroup,preflight,process_group,workspace,skills}.rs + bin/agenthub-preflight.rs
    ├── 4. agenthub-auth/                         # ЯДРО: OAuth / PTY / device flow
    │   └── src/{lib,codex_device,codex_loopback,manager,osc_filter,pty_flow,secrets}.rs
    ├── 5. agenthub-ingest/                       # ЯДРО МИНИМАЛЬНОГО INGEST (БЕЗ embacle, БЕЗ calamine, БЕЗ docling; quick-xml допустим только если нужен magic.rs)
    │   └── src/{lib,limits,magic,zip_profiles,registry,external_validator,worker}.rs
    ├── 6. agenthub-pack-document-analysis/       # НОВЫЙ КРЕЙТ: deps = agenthub-core, agenthub-ingest, calamine.workspace, quick-xml.workspace (+ HTTP-клиент pdf_sidecar) — БЕЗ embacle, БЕЗ agenthub-sandbox/db/runners/server
    │   └── src/{lib,workbook_normalizer.rs,workbook_normalizer/{binary,formula,ooxml}.rs,xml_normalizer.rs,pdf_sidecar.rs}
    │   # docx_normalizer.rs — ВНЕ СКОУПА v1.1 (нет исходника для переноса): docx/ods в v1.1 = pass-through
    ├── 7. agenthub-doc-kit/                      # НОВЫЙ КРЕЙТ (lib + bin): deps = calamine.workspace, serde, serde_json, sha2, clap — 0 agenthub-* deps!
    │   └── src/{lib,main,inspect,excel,pdf,reference}.rs
    ├── 8. agenthub-runners/                      # ЯДРО: CLI/HTTP раннеры, PAMWS, warm workers, ValidationRepairExecutor, output_parse
    │   └── src/{lib,output_parse,repair,agy,api_http,claude,codex,gemini,gemini_http,grok,http_context,journal,orchestrator,pool_tier,prober,process,rpc,types,warm_registry}.rs
    └── 9. agenthub-server/                       # ЯДРО: HTTP API, webhooks, admin, lifecycle; [features] default = ["pack-document-analysis"]
        └── src/{main,lib,auth_mw,cli_admin,error,execution,lifecycle,packs,storage,webhook_worker}.rs + routes/*
```

**Граф зависимостей (ацикличен, сверено с текущими `Cargo.toml`):**
`core ← db ← auth`, `core ← sandbox`, `{core,sandbox} ← ingest`, `{core,ingest} ← pack-document-analysis`, `{core,auth,db,sandbox} ← runners` (+ dev-dep `ingest`), `{все} ← server` (`pack-document-analysis` — `optional = true`), `doc-kit` — изолирован. Запрещено: `ingest → pack`, `pack → sandbox|runners|server`, `doc-kit → agenthub-*`, `core → sandbox`.

---

## 4. Механическая таблица переноса и рефакторинга (файл за файлом)

### 4.1. Репозиторий `agenthub`

Колонка **PR** задаёт, в каком PR делается строка (§6). Строки одного PR должны компилироваться вместе.

| PR | Исходный файл (строки) | Целевой файл | Действие | Точные изменения (механические) |
| :---: | :--- | :--- | :---: | :--- |
| 1.2 | `Cargo.toml` (L77) | `Cargo.toml` | `CLEAN & EXTEND` | Убрать комментарий `XML-схем Минстроя (.xml/.gge)` (L77); добавить `crates/agenthub-pack-document-analysis` в `members` и `agenthub-pack-document-analysis = { path = "crates/agenthub-pack-document-analysis" }` в `[workspace.dependencies]`. `agenthub-doc-kit` — в PR 1.4. |
| 1.1 | `crates/agenthub-core/src/models.rs` (L407,409,455,459,466-476) | `crates/agenthub-core/src/models.rs` | `EXTEND` (1.1) → `STRIP` (1.3) | PR 1.1: добавить типы §4.3.1 и поля `capability_packs`, `validators`, `validator_config`, `repair_prompt_template` в `AgentPreset` (все `#[serde(default)]`); в `JobContext` — `effective_packs: Vec<String>`, `extra_skills: Vec<ExtraSkill>`, `validators`, `validator_config`, `repair_prompt_template`. `enable_smeta_validator`/`methodology_config` **оставить** до PR 1.3 с doc-комментарием `/// LEGACY: remove in PR 1.3` (**не** `#[deprecated]` — использование в `db/presets.rs` даст warning, а CI идёт с `-D warnings`). PR 1.3: удалить `MethodologyConfig`, `enable_smeta_validator`, `methodology_config` (колонки в БД остаются до 0010 — у них `DEFAULT`, INSERT без них корректен). |
| 1.1 | `crates/agenthub-core/src/config.rs` | `crates/agenthub-core/src/config.rs` | `EXTEND` | Типы §4.3.2: `CapabilityPackConfig`, `ZipContainerProfile`, `ExternalValidatorConfig`, `JobsConfig.extra_skills_enabled`, `ssrf.allowed_internal_hosts` + env-override `AGENTHUB_ALLOWED_INTERNAL_HOSTS`. Валидация при загрузке — §4.5.1. **Решение:** валидаторы описываются **только** top-level `[validators.<id>]` с `pack_id` (поле `validators` внутри `CapabilityPackConfig` НЕ вводится — один источник правды). |
| 1.1 | `crates/agenthub-core/src/preset_loader.rs` (L23,53-57,68-91,148-153) | `crates/agenthub-core/src/preset_loader.rs` | `REFACTOR` | Добавить валидацию: `capability_packs` (каждый — `ID_RE`, без дублей, `len ≤ 8`), `validators` (без дублей; `ExternalCommand.validator_id` — `ID_RE`), `validator_config` сериализованный `≤ 32 KiB`, `repair_prompt_template ≤ 4 KiB`, без `\0` и управляющих символов кроме `\n\t`. Проверка существования паков/валидаторов в конфиге — **не здесь** (core не знает конфиг сервера), а в `lifecycle.rs` (§4.5.4). PR 1.3: удалить проверки `enable_smeta_validator`/`MethodologyConfig`. |
| 1.1 | `crates/agenthub-core/src/preset_compiler.rs` (L497, L511-528, L606-618) | `crates/agenthub-core/src/preset_compiler.rs` | `REFACTOR` | `tool_policy_hash` (L497) = `sha256(&(provider, sandbox, &allowed_tools, skills, &mcp_servers, &effective_packs_sorted, &pack_versions, &extra_skills_name_sha_sorted))`; `session_compatibility_hash` и `effective_preset_hash` дополнительно включают `validators`, `canonical_json(validator_config)`, `repair_prompt_template`. Все `Vec` перед хешем сортируются. `canonical_json` = `serde_json::to_vec` от `Value` **без** feature `preserve_order` (проверка: `cargo tree -e features -i serde_json | grep preserve_order` пусто; иначе рекурсивно сортировать ключи). Список `skills:` во frontmatter (L606-618) = `skills_enabled` + `extra_skills[].name` (порядок: preset, затем extra по имени). |
| 1.1 | `crates/agenthub-core/src/validation.rs` | `crates/agenthub-core/src/validation.rs` | `EXTEND` | `ValidationDiagnostic` (§4.3.1), `CompositeValidator` (§4.3.3). |
| 1.1 | `crates/agenthub-db/src/presets.rs` (L54-60,74) | `crates/agenthub-db/src/presets.rs` | `REFACTOR` | `insert()` (L53-60) и SELECT: читать/писать `capability_packs`, `validators`, `validator_config`, `repair_prompt_template`. До PR 1.3 продолжать писать `enable_smeta_validator`/`methodology_config`; в PR 1.3 убрать их из INSERT/SELECT. ⚠️ `seed()` пропускает существующий `(slug, version)` (L34): любое изменение seed-TOML обязано **бампать `version`**. |
| 1.1 | — | `migrations/0009_generalize_presets_and_validators.sql` | `CREATE` | Точный SQL — §4.4. EXPAND-only. |
| 1.1 | `crates/agenthub-sandbox/src/bwrap_cmd.rs` (L151-215,412-416) & `process_group.rs` (L144) | те же файлы | `EXTEND` | 1) `PackMount` (§4.3.4) в `DocRead` и `WorkspaceCompute`: `pack_id` по `ID_RE`; все `host_dir` → `disjoint_directories(...)` вместе с `workspace/scratch/ephemeral_home/credentials` и `validate_mount_root`; `--ro-bind <host_dir> /opt/packs/<pack_id>` в порядке сортировки `pack_id`; `PATH` вычисляется **один раз** в `add_network_and_cli_common`: `"/usr/local/bin:/usr/bin:/bin" + ":/opt/packs/<id>/bin"…` (паки **в конце** — не могут затенить `python3`/`sh`). Повторный `--setenv PATH` запрещён (unit-тест считает вхождения).<br>2) `BwrapProfile::Validator { pack: PackMount, snapshot_dir, exec_rel_path, args, limits }`: в ветку `--unshare-all --new-session` (`bwrap_cmd.rs:151`) + `--unshare-net --die-with-parent --cap-drop ALL --clearenv --setenv PATH /usr/bin:/bin --setenv LANG C.UTF-8` + `--seccomp` (`process_group.rs:144`: `Ingest { .. } \| Validator { .. }`) + **системные RO-маунты** как у `Ingest` (`/usr`, `/lib`, `/lib64`, `/etc/ld.so.cache`, `/etc/ssl/certs` не нужен) — иначе динамически слинкованный валидатор не стартует; `--ro-bind <snapshot_dir> /workspace`, `--tmpfs /tmp`, `--proc /proc`, `--dev /dev`. Исполняемый путь внутри: `/opt/packs/<pack_id>/<exec_rel_path>`. |
| 1.1 | `crates/agenthub-sandbox/src/preflight.rs` (L33,424-433,472,493-543,642-659) | `crates/agenthub-sandbox/src/preflight.rs` | `FIX` | **Критичный фикс (runtime-core без `python3`):**<br>1) `sandbox-probe inner-compute <port>` в `preflight.rs:worker()` на `std::net` **синхронно, без tokio** (cgroup `pids.max`; диспатч до построения рантайма — как `main.rs:100-105`). Проверки: запись+fsync+удаление `/scratch/.probe`; `TcpStream::connect_timeout(127.0.0.1:<port>, 2s)` и `UdpSocket::bind(0.0.0.0:0)?.connect(192.0.2.1:9)` + `send` — **успех зонда = ошибка** с `ErrorKind ∈ {ConnectionRefused, NetworkUnreachable, HostUnreachable, AddrNotAvailable, PermissionDenied}` или raw `EAFNOSUPPORT/EPERM/EACCES` (seccomp); `Ok(_)` = FAIL. Exit `0`/`1`, одна строка JSON в stdout `{"scratch":true,"tcp_blocked":true,"udp_blocked":true}`.<br>2) В preflight-профиле `WorkspaceCompute` монтировать `self.probe_binary` RO (`--ro-bind <file> /opt/bin/agenthub-probe`) и вызывать `/opt/bin/agenthub-probe sandbox-probe inner-compute <port>` вместо `/usr/bin/python3` (`L493-503`). `probe_binary` — **файл**, в `disjoint_directories` не передаётся; вместо этого `canonicalize` + проверка, что он не внутри `workspace/scratch/pack host_dir`. Работает и в `runtime-core`, и в `cargo test` (`target/debug/agenthub-preflight`).<br>3) Обработать `BwrapProfile::Validator` в `args_mut` (`L472`).<br>4) `PreflightReport` (`L33`) + `packs: Vec<PackPreflightStatus>` (§4.3.4); в `host_only_command()` (`L642-659`) для каждого `enabled` пака: `mount_dir` существует, владелец `root` (uid 0) или текущий uid, **не writable** для uid сервиса (`access(W_OK)` = EACCES/EROFS), `requires_binaries` (относительные — внутри `mount_dir`, абсолютные — как есть, голые имена — по системному `PATH`) существуют и исполняемы; дубли имён в `bin/` разных паков → `warning`. Любая ошибка обязательного пака → exit `1`. |
| 1.1 | `crates/agenthub-sandbox/src/workspace.rs` (L114-128,194) | `crates/agenthub-sandbox/src/workspace.rs` | `UPDATE` | 1) В deny-list `inventory()` (`L114-128`): `".skills"` (любой компонент пути) и `"validator_config.json"` (любой basename) — сравнение **case-insensitive** и после NFC-нормализации (macOS/zip могут прислать `.Skills`).<br>2) Обновить embedded `manifest.v1.schema.json` (`L194`), разрешить **серверный** стейджинг `.skills/` и `validator_config.json` (пишутся после `inventory()` с `0444`, каталоги `0555`). |
| 1.1 | — | `crates/agenthub-sandbox/src/skills.rs` | `CREATE` | `SkillResolver` (§4.3.5). Лежит в `sandbox`, т.к. использует `workspace::read_artifact` (защита от symlink escape) и не может жить в `core`. |
| 1.2 | `crates/agenthub-ingest/src/magic.rs` (L21-50,442-496,562-580) | `crates/agenthub-ingest/src/{magic,zip_profiles}.rs` | `REFACTOR` | `DetectedFormat` (L22): derive `+ PartialOrd, Ord, Hash`; `XmlGge` → `Xml` с `#[serde(alias = "xml_gge")] // domain-leak-allow: legacy alias, remove in v1.2`; + unit `Docx`, `Ods`, `OpaqueContainer` (`extension() => "bin"`). Если где-то формат парсится из `TEXT` БД **не через serde** (`FromStr`/`match`) — принимать и `"xml"`, и `"xml_gge"` (проверка: `grep -n '"xml_gge"' crates/agenthub-db/src/uploaded_files.rs crates/agenthub-ingest/src/*.rs`). Сигнатура: `pub fn detect_format(bytes: &[u8], limits: &IngestLimits, profiles: &ZipProfileSet) -> Result<Detection>` (§4.3.2). `verify_zip_bounds()` (L442) → `zip_profiles.rs::verify_zip(bytes, limits, profiles) -> Result<Detection>` (правила §4.5.3). Тесты L562-580: `verify_zip_bounds_accepts_gsfx_with_nested_xlsx_attachments` → `opaque_profile_allows_nested_archive_only_under_skip_prefix` с профилем-фикстурой `acme_container` (fixture-файл `.acme`, без слова gsfx). |
| 1.2 | `crates/agenthub-ingest/src/worker.rs` (L20-50,90-92,171-181,288-435,562-690) | `crates/agenthub-ingest/src/{worker,registry}.rs` | `REFACTOR` | 1) `IngestSpec` (L37, **`#[serde(deny_unknown_fields)]`** — новые поля обязаны быть `#[serde(default)]`): `pub zip_profiles: Vec<ZipContainerProfile>` (builtin + host, уже провалидированные сервером), `pub enabled_packs: Vec<String>` (server-wide ingest-ось, §1 п.4). `IngestFile`: `#[serde(default)] pub container_profile_id: Option<String>` (результат детекта при upload, worker обязан получить тот же).<br>2) `ManifestFile`: `#[serde(default, skip_serializing_if = "Option::is_none")] pub container_profile_id: Option<String>`.<br>3) Удалить `ArtifactKind::{EstimateSection, GgeTree, SourceIndex}` (`L90-92`), `validator_from_snapshot`, импорты L23-29 (`EstimateSourceIndex`, `MethodologyConfig`, `SmetaValidator`, `gge_xml`, `xlsx_normalizer`, `pdf_sidecar`) и костыль глотания `IngestError::Invalid`.<br>4) `run_worker(spec, out)` → `run_worker(spec, out, &NormalizerRegistry)`; `verify_worker_manifest(..)` (L390-410) получает `&NormalizerRegistry`; `file_uses_pass_through(spec, &original_filename)` (L395) → `expected_pass_through(spec, &detection, registry)` (§4.3.3) — **одна функция** для worker и supervisor.<br>5) `registry.rs`: `Normalizer`, `NormalizerRegistry`, `PostIngestHook` (§4.3.3). |
| 1.2 | `crates/agenthub-server/src/main.rs` (L23,100-135) | `crates/agenthub-server/src/{main,packs}.rs` | `REFACTOR` | **[ARCHITECTURE]** `ingest-worker` — это подпроцесс `agenthub-server ingest-worker` внутри bwrap: реестр **нельзя** «передать» из сервера, он строится в самом worker. `main.rs:123-124`: `let registry = packs::normalizer_registry(&spec.enabled_packs)?; agenthub_ingest::worker::run_worker(&spec, &out, &registry)`. `packs.rs` (новый) — §4.3.3; тот же вызов используется в `IngestSupervisor` для `verify_worker_manifest`. |
| 1.2 | `crates/agenthub-ingest/src/gge_xml.rs` (613L) | `crates/agenthub-pack-document-analysis/src/xml_normalizer.rs` | `MOVE & STRIP` | Оставить только безопасный UTF-8/Win1251 декодер + `quick-xml` сканер с XXE/DTD/depth/nodes guard (`XmlNode`, `XmlDocument`, `normalize_xml`). Удалить L521-613 (GGE/Estimate). Обернуть в `impl Normalizer for XmlNormalizer { formats: [Xml] }`. Если `magic.rs` использует guard-функции из `gge_xml` для детекта — перенести эти guard-функции в `agenthub-ingest/src/magic.rs` (не в пак). |
| 1.2 | `crates/agenthub-ingest/src/xlsx_normalizer.rs` (+ submods) | `crates/agenthub-pack-document-analysis/src/workbook_normalizer.rs` (+ submods) | `MOVE & STRIP` | Оставить OOXML/XLSB/BIFF preflight, точное чтение XML-чисел, shared formulas, merged cells (`calamine = "=0.26.1"`), CWE-1236 injection detector, `WorkbookSummary`, `SheetSummary`, `FormulaAudit`, `sheet_table`. Удалить L412-632 (`EstimateSection`, `EstimateSourceIndex`, `Field`, русские сметные заголовки). В `ooxml.rs:13`: `crate::gge_xml` -> `crate::xml_normalizer`. `impl Normalizer for WorkbookNormalizer { formats: [Xlsx, Xlsb, Xls] }`. Перенести `calamine_api_smoke.rs` в `crates/agenthub-pack-document-analysis/tests/`. |
| 1.2 | `crates/agenthub-ingest/src/pdf_sidecar.rs` | `crates/agenthub-pack-document-analysis/src/pdf_sidecar.rs` | `MOVE` | Чистая `split_pdf` → `impl Normalizer for PdfSplitNormalizer { formats: [Pdf] }` (в worker, без сети). HTTP-вызов docling → `impl PostIngestHook for DoclingHook` — исполняется **только в supervisor** (у `ingest-worker` в bwrap нет сети); hook регистрируется, если `cfg.ingest.docling_url.is_some()`; ошибка/timeout hook'а — `warning` в логах, не фейл ingest. |
| 1.2 | `crates/agenthub-ingest/src/{smeta_validator,smeta_guardrail}.rs` | — | `DELETE` | Удалить оба файла; убрать `embacle` и `calamine` из `crates/agenthub-ingest/Cargo.toml`. |
| 1.2 | `crates/agenthub-runners` dev-tests, использующие `agenthub_ingest::*` (dev-dep) | те же тесты | `REWRITE` | Проверка: `grep -n 'agenthub_ingest' crates/agenthub-runners/src/*.rs crates/agenthub-runners/tests/*.rs` (точечно, один крейт). Заменить `SmetaValidator`/smeta-фикстуры на `JsonSchemaValidator` из `agenthub-core` либо локальный `struct FixedDiagnostics(Vec<ValidationDiagnostic>)`. Если dev-dep становится не нужен — удалить из `Cargo.toml`. |
| 1.2 | `crates/agenthub-server/src/execution.rs` (L25,136,329,886,948,1199-1235) | `crates/agenthub-server/src/execution.rs` | `REFACTOR` | L25: убрать `validator_from_snapshot`. L1199-1235 `fn validator(...)` → `build_composite_validator(job, snapshot, schema, &app.validators) -> Result<Option<CompositeValidator>>` (§4.3.3). L948: `native_stream = request.stream && schema.is_none() && validator.is_none()` (валидатор строится до этой строки). L886: `job.validators = preset.validators.clone()` (вместо `enable_smeta_validator`). L136, L329 (тестовые конструкторы): заменить поле на `validators: vec![]`. Убрать `"ageltonpassboundary"`. |
| 1.3 | `crates/agenthub-runners/src/repair.rs` (L129,201,450) | `crates/agenthub-runners/src/repair.rs` | `RENAME & REFACTOR` | `SmetaRepairExecutor` -> `ValidationRepairExecutor`; `if self.validator.is_some()` вместо `enable_smeta_validator`; нейтральный `DEFAULT_REPAIR_PROMPT` + override `job.repair_prompt_template`; рендер — §4.5.6. Валидатор вызывается через `tokio::task::spawn_blocking`, если трейт синхронный. |
| 1.3 | `crates/agenthub-runners/src/grok.rs` (L6-41,86) | `crates/agenthub-runners/src/output_parse.rs` + все CLI-раннеры | `EXTRACT` | Вынести `extract_last_json_object()` в `output_parse.rs` (`pub fn extract_last_json_object(s: &str) -> Option<&str>`) и подключить во всех 5 CLI-раннерах при `response_format = json_schema`. |
| 1.3 | `crates/agenthub-runners/src/{pool_tier,orchestrator*,api_http,gemini_http,lib}.rs` | те же файлы | `RENAME` | `SmetaRepairExecutor` -> `ValidationRepairExecutor`; в `pool_tier.rs:320` проверять `has_validator()` вместо `enable_smeta_validator`; тестовая фикстура `agelto_attached_estimate_result.v1.schema.json` -> `generic_line_items.v1.schema.json` (поля `items[].{description,quantity,unit_price,total}`). |
| 1.3 | `crates/agenthub-server/src/lifecycle.rs` (L66-90) | `crates/agenthub-server/src/lifecycle.rs` | `FIX` | **Критично:** `load_seed_presets` (L77-84) читает `SKILL.md` только из `cfg.storage.skills_root_dir` → заменить на `SkillResolver::from_config(cfg)?.read(skill, 1 << 20)`; тот же резолвер (один `Arc<SkillResolver>` в `AppState`) использовать в `execution.rs` (стейджинг) и при валидации пресетов из admin. + проверка §4.5.4 (паки/валидаторы пресета существуют). |
| 1.3 | `crates/agenthub-server/src/routes/{admin,jobs,documents,openai,catalog}.rs` + `tests/idempotency_and_tracing.rs` | те же файлы | `UPDATE` | `admin.rs:314-316`: allowlist `capability_packs`, `validators`, `validator_config`, `repair_prompt_template` (+ §4.5.4 при сохранении). `jobs.rs` + `documents.rs:159-184`: приём v1.1 полей, вычисление `effective_packs`, проверки §4.5.5, проброс в `RequestManifest`; **ключ идемпотентности** (fingerprint тела) обязан включать `capability_packs`, `extra_skills[].(name,sha256)`, `canonical_json(validator_config)`, `repair_prompt_template`. Резолв alias пресета (§4.3.7). `catalog`: `api_version: "1.1"`, `server_features`, `capability_packs[{id,version,enabled}]`, `validators[ids]`. `openai.rs` — v1.1 поля **не** принимает (только через пресет). Обновить ссылки на `structured-document-auditor` в тестах `documents.rs:855-900`, `openai.rs:879-919`, `idempotency_and_tracing.rs:146,159` + новый тест «тот же Idempotency-Key с другим `extra_skills` → 409/422, а не кэш». |
| 1.3 | — | `crates/agenthub-ingest/src/external_validator.rs` | `CREATE` | `ExternalCommandValidator` (§4.3.3) поверх `BwrapProfile::Validator`; не за feature (ядро). |
| 1.3 | `config/schemas/{agenthub_job_request,request_manifest,agenthub_catalog,agenthub_terminal_receipt}.v1.schema.json` | те же | `UPDATE` | Поля v1.1 — все опциональны; `additionalProperties` не ужесточать. |
| 1.2 | `config/schemas/smeta_audit_result.v1.schema.json` | — | `DELETE` | Удалить. |
| 1.2 | `config/schemas/manifest.v1.schema.json` | `config/schemas/manifest.v1.schema.json` | `UPDATE` | Плоские нейтральные enums + `container_profile_id` (контракт 05 §2.2); `xml_gge` остаётся в enum `detected_format` до v1.2 (чтение старых снапшотов). |
| 1.4 | `config/skills/document-audit-rules/SKILL.md` | `packs/document-analysis/skills/workspace-document-tools/SKILL.md` | `SPLIT` | В `agenthub` — только правила песочницы (`/workspace/*`, `/scratch`, `python3`, `jq`, `agenthub-doc-kit`, `schema.json`, untrusted data, «`opaque_container` → `raw/<id>.bin` = ZIP, смотри `container_profile_id` и `original_filename`»). Сметные правила -> `agelto/resources/estimates/ai/skills/estimate-audit-rules/SKILL.md`. |
| 1.3 | `config/seed_presets/structured-document-auditor.toml` | `config/seed_presets/structured-document-extractor.toml` | `REPLACE` | Нейтральный пресет `version = 1`, `capability_packs = ["document-analysis"]`, `skills_enabled = ["workspace-document-tools"]`, `validators = [{ kind = "json_schema" }]`. Старый TOML удалить; старые строки в БД остаются (FK), запросы перенаправляются alias'ом (§4.3.7). |
| 1.4 | `config/agenthub.docker.toml:142`, `webhook_worker.rs:642`, `api_accounts.rs:478` | те же файлы | `CLEAN` | `"agelto-app"` -> `ssrf.allowed_internal_hosts = []` + env `AGENTHUB_ALLOWED_INTERNAL_HOSTS` (CSV; каждый элемент — hostname по RFC 1123, без `*`, без CIDR, `≤ 32` шт.); в тестах — `"internal-app"`. |
| 1.4 | `assets/admin/app.js` | `assets/admin/app.js` | `UPDATE` | Проверка: `grep -n 'smeta\|methodology' assets/admin/app.js`. Заменить чекбокс/поля на JSON-редакторы `capability_packs`, `validators`, `validator_config` и textarea `repair_prompt_template`. |
| 1.4 | `config/agenthub.example.toml` | тот же | `UPDATE` | Нейтральные примеры (`acme_container`, `acme-tools`), без `agelto`/`gsfx`. |

**Предпроверка «скрытых» мест (выполнить в начале PR 1.3, точечно):** `grep -n 'methodology_config\|enable_smeta_validator' config/schemas/agenthub_job_request.v1.schema.json crates/agenthub-server/src/routes/jobs.rs crates/agenthub-server/src/routes/documents.rs`. Если поля принимаются в `POST /v1/jobs` — **не удалять** из DTO запроса до v1.2: `#[serde(default)] methodology_config: Option<serde_json::Value>` / `enable_smeta_validator: Option<bool>` (`/// LEGACY v1, ignored; remove in v1.2`, без `#[deprecated]`) принимаются и игнорируются с `tracing::warn!` (иначе старые клиенты получат 400 из-за `deny_unknown_fields`).

### 4.2. Разделение `agelto/tools/doc-kit` (`agenthub-doc-kit` vs `agelto/tools/estimates-kit`) — PR 1.4

| Исходный файл в `agelto/tools/doc-kit` | Куда переходит | Механическое разделение |
| :--- | :--- | :--- |
| `src/pdf.rs` (171L, 100% generic) | `agenthub/crates/agenthub-doc-kit/src/pdf.rs` | 1:1 (`pdfinfo`, `pdftotext -layout`, `page:P:line:L`, `summarize_pdf`). Отсутствие `pdftotext` → exit `3` с сообщением `poppler-utils not installed`. |
| `src/excel.rs` (232L, 95% generic) | `agenthub/crates/agenthub-doc-kit/src/excel.rs` | 1:1; константа `SERVICE_SHEETS` (`src/excel.rs:9`) заменяется на `--exclude-sheets <csv>` (дефолт пустой). |
| `src/inspect.rs` (267L, смешанный) | **SPLIT:**<br>1) `agenthub/crates/agenthub-doc-kit/src/{inspect,reference}.rs`<br>2) `agelto/tools/estimates-kit/src/inspect.rs` | Generic часть (`sha256`, листы Excel, плотность PDF, `prepare-reference` с нейтральным заголовком `"=== DOCUMENT REFERENCE ==="`) -> `agenthub-doc-kit`. В `agelto/tools/estimates-kit` остаются `detect_excel_template()`, `detect_cues()`, `recommend_track()` и `gsfx`/`xml_gge`/`arps`; generic-часть estimates-kit **импортирует** как библиотеку: `agenthub-doc-kit = { git = "<agenthub-repo>", tag = "v1.1.0" }` (dev: `path = "../../../../packages/agenthub/crates/agenthub-doc-kit"`) — без копипасты. |
| `src/validate.rs` (281L, 100% Agelto estimates) | `agelto/tools/estimates-kit/src/validate.rs` | Остаётся в `agelto`; переводится с `f64` на `rust_decimal` и реализует контракт `external_command` (§4.3.3/05 §2.3: stdin JSON -> stdout `ValidationDiagnostic[]`, exit `0` ⇔ `[]`, exit `2` ⇔ непустой массив). |

**CLI-контракт `agenthub-doc-kit` (стабильный, DX для сторонних проектов):** имена и флаги существующих подкоманд сохраняются 1:1 (скиллы `agelto` не ломаются), новые флаги — только аддитивно. Общие флаги: `--json` (машинный вывод с полем `"schema_version": 1`), `--max-bytes N`, `--max-rows N`. Exit codes: `0` ok, `1` internal, `2` usage, `3` unsupported format/missing tool, `4` limit exceeded. `--version` печатает `agenthub-doc-kit <semver>`. `lib.rs` экспортирует `pub mod {inspect, excel, pdf, reference}`; `#![forbid(unsafe_code)]`.

> **Зафиксированное решение по версии `calamine`:** `agenthub/Cargo.toml:78-79` пинит `calamine = "=0.26.1"` ради `load_merged_regions` / `merged_regions_by_sheet` / `worksheet_merge_cells` (защищено `calamine_api_smoke.rs`). `tools/doc-kit/src/excel.rs` использует только базовые API (`open_workbook_auto`, `sheets_metadata`, `SheetVisible`, `worksheet_range`, `Data`), идентичные в `0.26.1`. Поэтому **`agenthub-doc-kit` использует `calamine.workspace = true` (`=0.26.1`)** — единый граф без риска поломки `workbook_normalizer`. Git-зависимость estimates-kit на `agenthub-doc-kit` наследует пин через workspace-inheritance репозитория `agenthub`.

### 4.3. Точные Rust-контракты (сигнатуры — механически копируются)

Общая константа (в `agenthub-core/src/ids.rs`): `pub const ID_RE: &str = r"\A[a-z0-9][a-z0-9_-]{0,63}\z";` + `pub fn is_id(s: &str) -> bool`. Применяется к `pack_id`, `validator_id`, `zip profile id`, `extra_skills[].name`.

#### 4.3.1. `agenthub-core/src/models.rs` + `validation.rs`
```rust
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case", deny_unknown_fields)]
pub enum ValidatorSpec {
    JsonSchema,
    ExternalCommand { validator_id: String },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct ExtraSkill { pub name: String, pub content_md: String, pub sha256: String } // sha256: 64 lowercase hex

// AgentPreset (+ #[serde(default)] на каждом):
pub capability_packs: Vec<String>,
pub validators: Vec<ValidatorSpec>,
pub validator_config: Option<serde_json::Value>,
pub repair_prompt_template: Option<String>,

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct ValidationDiagnostic {
    pub rule: String,                       // ≤ 128
    pub json_pointer: String,               // RFC 6901, ≤ 512
    #[serde(default)] pub source_ref: Option<String>, // ≤ 512
    #[serde(default)] pub expected: Option<String>,   // ≤ 2048
    #[serde(default)] pub actual: Option<String>,     // ≤ 2048
    pub message: String,                    // ≤ 2048
}
pub const MAX_DIAGNOSTICS: usize = 200;     // лишние отбрасываются + синтетическая "truncated"
```

#### 4.3.2. `agenthub-core/src/config.rs` + `agenthub-ingest/src/zip_profiles.rs`
```rust
#[derive(Debug, Clone, Deserialize)] #[serde(deny_unknown_fields)]
pub struct CapabilityPackConfig {
    #[serde(default = "yes")] pub enabled: bool,
    pub mount_dir: PathBuf,                    // абсолютный, canonicalize при загрузке
    #[serde(default)] pub skills_dir: Option<PathBuf>,
    #[serde(default)] pub manifest: Option<PathBuf>, // pack.toml; поля TOML-конфига перекрывают манифест
    #[serde(default)] pub requires_binaries: Vec<String>,
    #[serde(default)] pub sandbox_policies: Vec<SandboxPolicyKind>, // doc_read | workspace_compute
    #[serde(default)] pub required: bool,      // true → ошибка preflight валит старт; false → пак помечается unavailable
}
// AgentHubConfig: #[serde(default)] pub capability_packs: BTreeMap<String, CapabilityPackConfig>,
//                 #[serde(default)] pub validators: BTreeMap<String, ExternalValidatorConfig>,
//                 IngestConfig: #[serde(default)] pub zip_profiles: Vec<ZipContainerProfile>,
//                 JobsConfig:   #[serde(default)] pub extra_skills_enabled: bool  // ДЕФОЛТ false

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)] #[serde(deny_unknown_fields)]
pub struct ZipContainerProfile {
    pub id: String,
    pub format: ZipProfileFormat,              // host-профиль: только OpaqueContainer
    pub required_entries: Vec<String>,         // 1..=16, точные имена, case-sensitive
    #[serde(default)] pub skip_prefixes: Vec<String>, // каждый оканчивается на '/', без "..", не "/"
    #[serde(default = "default_ratio")] pub max_compression_ratio: u32, // ≤ limits.max_compression_ratio
    #[serde(default)] pub allow_nested_archives_in_skipped: bool,
    #[serde(default)] pub handling: ZipHandling, // PassThrough (единственный в v1.1)
}
#[derive(..)] #[serde(rename_all = "snake_case")] pub enum ZipProfileFormat { Xlsx, Docx, Ods, OpaqueContainer }
#[derive(Default, ..)] #[serde(rename_all = "snake_case")] pub enum ZipHandling { #[default] PassThrough }

#[derive(Debug, Clone, Deserialize)] #[serde(deny_unknown_fields)]
pub struct ExternalValidatorConfig {
    pub pack_id: String,
    pub binary_rel_path: PathBuf,              // относительный, без "..", канонизируется внутри mount_dir
    #[serde(default)] pub args: Vec<String>,   // ≤ 32, без '\0'
    #[serde(default = "15")] pub timeout_secs: u32,          // 1..=120
    #[serde(default = "256MiB")] pub max_memory_bytes: u64,  // 16MiB..=2GiB → cgroup memory.max
    #[serde(default = "1MiB")] pub max_stdout_bytes: u64,
}

// agenthub-ingest/src/zip_profiles.rs
pub struct ZipProfileSet(Vec<ZipContainerProfile>); // builtin() ++ host, порядок = приоритет
impl ZipProfileSet {
    pub fn builtin() -> Self;                  // ooxml_xlsx (+ "xl/printersettings/"), ooxml_docx, odf_ods
    pub fn with_host(host: &[ZipContainerProfile]) -> Result<Self, IngestError>; // §4.5.3 валидация
}
pub struct Detection { pub format: DetectedFormat, pub container_profile_id: Option<String> }
```

#### 4.3.3. Реестр нормализаторов, hooks, валидаторы
```rust
// agenthub-ingest/src/registry.rs
pub struct NormalizeCtx<'a> { pub file: &'a ManifestFile, pub raw_path: &'a Path, pub out_dir: &'a Path, pub limits: &'a IngestLimits }
pub trait Normalizer: Send + Sync + 'static {
    fn id(&self) -> &'static str;
    fn formats(&self) -> &'static [DetectedFormat];
    fn normalize(&self, ctx: &NormalizeCtx<'_>) -> Result<Vec<NormalizedArtifact>>; // синхронно, без сети
}
#[derive(Default)] pub struct NormalizerRegistry { by_format: BTreeMap<DetectedFormat, Arc<dyn Normalizer>> }
impl NormalizerRegistry {
    pub fn register(&mut self, n: Arc<dyn Normalizer>) -> Result<(), IngestError>; // дубль формата → Err
    pub fn get(&self, f: DetectedFormat) -> Option<&Arc<dyn Normalizer>>;
    pub fn fingerprint(&self) -> String; // "pdf=pdf_split;xls=workbook;..." (sorted) — для тестов/логов
}
pub trait PostIngestHook: Send + Sync + 'static {          // ТОЛЬКО supervisor-процесс
    fn id(&self) -> &'static str;
    fn run<'a>(&'a self, manifest: &'a mut Manifest, staging: &'a Path, cancel: &'a CancellationToken)
        -> Pin<Box<dyn Future<Output = Result<()>> + Send + 'a>>;  // dyn-safe без async-trait
}
pub fn expected_pass_through(spec: &IngestSpec, d: &Detection, reg: &NormalizerRegistry) -> bool {
    spec.pass_through
        || d.format == DetectedFormat::OpaqueContainer      // handling = PassThrough
        || reg.get(d.format).is_none()                      // нет нормализатора (runtime-core, docx, ods)
}

// agenthub-pack-document-analysis/src/lib.rs
pub const PACK_ID: &str = "document-analysis";
pub fn register_normalizers(reg: &mut NormalizerRegistry) -> Result<(), IngestError>;
pub fn post_ingest_hooks(ingest: &IngestConfig) -> Vec<Arc<dyn PostIngestHook>>;

// agenthub-server/src/packs.rs — ЕДИНСТВЕННОЕ место с #[cfg(feature = "pack-document-analysis")]
pub fn compiled_packs() -> &'static [&'static str];        // для catalog/build-info/preflight
pub fn normalizer_registry(enabled_packs: &[String]) -> Result<NormalizerRegistry, IngestError> {
    let mut reg = NormalizerRegistry::default();
    #[cfg(feature = "pack-document-analysis")]
    if enabled_packs.iter().any(|p| p == agenthub_pack_document_analysis::PACK_ID) {
        agenthub_pack_document_analysis::register_normalizers(&mut reg)?;
    }
    let _ = enabled_packs;
    Ok(reg)
}
// + подкоманда `agenthub-server build-info` → {"version":..,"features":[..],"compiled_packs":[..]} (используется Dockerfile-гардом §5)

// agenthub-core/src/validation.rs
pub struct CompositeValidator(pub Vec<Arc<dyn ResponseValidator>>);
// Порядок: JsonSchema всегда первым; если он вернул диагностики — внешние НЕ запускаются (они ожидают schema-valid вход).
// Диагностики объединяются, обрезаются до MAX_DIAGNOSTICS.

// agenthub-server/src/execution.rs
fn build_composite_validator(job: &JobContext, snapshot: &PublishedSnapshot, schema: Option<&Value>,
    validators: &BTreeMap<String, ExternalValidatorConfig>) -> ServerResult<Option<CompositeValidator>>;
// validators пуст → Ok(None). JsonSchema без schema → Ok(None) для этого элемента (как раньше).
// ExternalCommand: validator_id ∉ config ИЛИ pack_id ∉ job.effective_packs → DomainError::ValidatorUnavailable (fail job до запуска модели).

// agenthub-ingest/src/external_validator.rs
pub struct ExternalCommandValidator { cfg: ExternalValidatorConfig, pack: PackMount, snapshot_dir: PathBuf,
                                      has_config: bool, has_schema: bool, sem: Arc<Semaphore> }
// args = cfg.args ++ ["--workspace","/workspace"] ++ (has_config ? ["--config","/workspace/validator_config.json"]) ++ (has_schema ? ["--schema","/workspace/schema.json"])
// stdin = ответ модели; stdout ≤ max_stdout_bytes; stderr — хвост 8 KiB в лог (НЕ в промпт).
// exit 0 && stdout == [] → Ok(vec![]); exit 2 && непустой массив → Ok(diags); иначе (в т.ч. 0 с непустым, 2 с [], timeout, OOM, невалидный JSON) → Err(ValidatorExecutionFailed{reason}).
// Глобальный Semaphore `validators_max_parallel` (дефолт = max(1, num_cpus/2)); timeout → kill process group.
```

#### 4.3.4. Sandbox
```rust
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct PackMount { pub pack_id: String, pub host_dir: PathBuf /* canonical */, pub version: String }
#[derive(Debug, Clone, Serialize)]
pub struct PackPreflightStatus { pub id: String, pub enabled: bool, pub required: bool, pub ok: bool,
                                 pub missing_binaries: Vec<String>, pub errors: Vec<String>, pub warnings: Vec<String> }
```

#### 4.3.5. `agenthub-sandbox/src/skills.rs`
```rust
pub enum SkillOrigin { Core, Pack(String) }
pub struct SkillResolver { roots: Vec<(SkillOrigin, PathBuf)> } // [skills_root_dir, enabled packs по id]
pub const DEPRECATED_SKILL_ALIASES: &[(&str, &str)] = &[("document-audit-rules", "workspace-document-tools")]; // удалить в v1.2
impl SkillResolver {
    pub fn from_config(cfg: &AgentHubConfig) -> io::Result<Self>; // скан имён; одно имя в 2 корнях → Err("skill_name_conflict")
    pub fn resolve(&self, name: &str) -> io::Result<(SkillOrigin, PathBuf)>; // alias → warn! один раз
    pub fn read(&self, name: &str, max: u64) -> io::Result<Vec<u8>>; // через workspace::read_artifact (no symlink escape)
    pub fn contains(&self, name: &str) -> bool;
}
```

#### 4.3.6. `packs/document-analysis/pack.toml`
```toml
schema_version = 1
id = "document-analysis"
version = "1.1.0"            # входит в tool_policy_hash (смена версии пака инвалидирует warm-сессии)
description = "Sandbox tools for analysing PDF/DOCX/XLSX/XML documents"
requires_binaries = ["python3", "jq", "pdftotext", "pdfinfo", "bin/agenthub-doc-kit"]
sandbox_policies = ["doc_read", "workspace_compute"]
skills = ["workspace-document-tools"]
```

#### 4.3.7. Alias пресета (обратная совместимость клиентов)
`agenthub-server/src/routes/jobs.rs`: `const PRESET_ALIASES: &[(&str, &str)] = &[("structured-document-auditor", "structured-document-extractor")]; // удалить в v1.2`. **Решение:** alias применяется **всегда** (и на свежей, и на существующей БД) — поведение одинаково; ответ получает заголовок `X-AgentHub-Deprecated-Preset: structured-document-auditor`, receipt — `warnings: ["preset_alias:structured-document-auditor->structured-document-extractor"]`. Старые строки `structured-document-auditor` в `agent_presets` остаются только ради FK истории `execution_jobs`.

### 4.4. Миграции: точный SQL, expand/contract, rollback

`migrations/0009_generalize_presets_and_validators.sql` (PR 1.1, **без DROP** — старый бинарник продолжает работать на той же схеме, rollback возможен):
```sql
SET LOCAL lock_timeout = '5s';
ALTER TABLE agent_presets
    ADD COLUMN capability_packs       JSONB NOT NULL DEFAULT '[]'::jsonb,
    ADD COLUMN validators             JSONB NOT NULL DEFAULT '[]'::jsonb,
    ADD COLUMN validator_config       JSONB NULL,
    ADD COLUMN repair_prompt_template TEXT  NULL;
ALTER TABLE agent_presets
    ADD CONSTRAINT agent_presets_capability_packs_array CHECK (jsonb_typeof(capability_packs) = 'array'),
    ADD CONSTRAINT agent_presets_validators_array       CHECK (jsonb_typeof(validators) = 'array'),
    ADD CONSTRAINT agent_presets_validator_config_size  CHECK (validator_config IS NULL OR octet_length(validator_config::text) <= 32768),
    ADD CONSTRAINT agent_presets_repair_prompt_len      CHECK (repair_prompt_template IS NULL OR octet_length(repair_prompt_template) <= 4096);
-- Backfill (immutable версии мутируются осознанно: семантика сохраняется — smeta → json_schema; доменная валидация уходит во внешний валидатор хоста)
UPDATE agent_presets
   SET capability_packs = '["document-analysis"]'::jsonb,
       validators       = '[{"kind":"json_schema"}]'::jsonb
 WHERE slug = 'structured-document-auditor' OR enable_smeta_validator = true;
ALTER TABLE uploaded_files ADD COLUMN container_profile_id TEXT NULL;
```
- `DEFAULT '[]'` для `validators` — `code-architect` не получает ложный JSON-валидатор.
- `uploaded_files.detected_format = 'xml_gge'` **не переписывается** в 0009 (старый бинарник при rolling/rollback не прочтёт `'xml'`); чтение через alias.
- FK `execution_jobs(preset_slug, preset_version) → agent_presets(slug, version) ON DELETE RESTRICT` (0002:113) не затрагивается: строки не удаляются.
- Эффект на warm-пул: после деплоя все `effective_preset_hash` меняются → одноразовая инвалидация warm-сессий (ожидаемо, задокументировать в CHANGELOG).

`0010_drop_legacy_preset_columns.sql` — **v1.2, отдельный релиз** (после того, как ни один развёрнутый бинарник не читает старые колонки):
```sql
ALTER TABLE agent_presets DROP COLUMN enable_smeta_validator, DROP COLUMN methodology_config;
UPDATE uploaded_files SET detected_format = 'xml' WHERE detected_format = 'xml_gge';
```
+ в том же релизе удалить serde alias `xml_gge`, `DEPRECATED_SKILL_ALIASES`, `PRESET_ALIASES`, deprecated поля DTO запроса.

**Rollback после деплоя PR 1.2+ на бинарник PR-0B** (новые значения формата неизвестны старому коду):
```sql
UPDATE uploaded_files SET detected_format = 'xml_gge' WHERE detected_format = 'xml';
UPDATE uploaded_files SET expires_at = now() WHERE detected_format IN ('opaque_container','docx','ods'); -- если колонки expires_at нет — DELETE незадействованных в execution_jobs
```
Колонки 0009 при rollback не мешают (у всех `DEFAULT`).

### 4.5. Инварианты безопасности (каждый = тест в §8)

#### 4.5.1. Конфиг паков (`config.rs::validate`, при старте, fail-fast)
1. `pack_id` — `ID_RE`; `mount_dir`/`skills_dir`/`manifest` — абсолютные, `canonicalize()`; после канонизации **запрещены**: `/`, `/proc`, `/sys`, `/dev`, `/etc` (сам), `/home`, `/root`, `/tmp`, и любые пересечения (вложенность в любую сторону) с `storage.*_dir` (uploads, staging, snapshots, workspaces, credentials, secrets), `skills_root_dir` (для `mount_dir`) и `mount_dir` других паков.
2. `mount_dir` и всё содержимое: не writable для uid сервиса (preflight). Это закрывает TOCTOU между канонизацией `binary_rel_path` и `exec`.
3. `[validators.<id>]`: `pack_id` существует; `binary_rel_path` относительный, без `..`/абсолютных компонентов; `canonicalize(mount_dir.join(rel))` `starts_with(mount_dir_canonical)`, regular file, `mode & 0o111 != 0`, `mode & 0o022 == 0`.
4. `[[ingest.zip_profiles]]` — §4.5.3.
5. `AGENTHUB_ALLOWED_INTERNAL_HOSTS` — §4.1 (`CLEAN`).

#### 4.5.2. Mount/PATH
- Паки монтируются **только** `--ro-bind`, только в `DocRead`/`WorkspaceCompute`/`Validator`, никогда в `Login`/`Ingest`.
- `PATH` — системный первым, паки в конце, сортировка по `pack_id`; дубли имён бинарников — preflight warning.
- `disjoint_directories` получает все `PackMount.host_dir` + workspace/scratch/home/credentials; нарушение → отказ запуска попытки (`SandboxError`), не «тихий» пропуск пака.

#### 4.5.3. ZIP-профили (`zip_profiles.rs`)
- Глобальные bomb-лимиты (`max_entries`, суммарный uncompressed, `limits.max_compression_ratio`) применяются **ко всем** entry, включая `skip_prefixes` — `skip_prefixes` ослабляет только запрет вложенных архивов, но не лимиты.
- Отклонять: entry с `..`, абсолютным путём, `\`, `\0`, дублирующимися именами в central directory, encrypted-флагом, symlink-атрибутом (`S_IFLNK` в external attrs), несоответствием local header/central directory имени.
- Вложенные архивы (`.zip/.xlsx/.docx/.7z/.rar/.gz` по magic, не по расширению) допустимы только под `skip_prefixes` и только при `allow_nested_archives_in_skipped = true`; **никогда** не распаковываются рекурсивно.
- `with_host`: `id` уникальны и не совпадают с builtin; host-профиль только `opaque_container`; `max_compression_ratio ≤ limits.max_compression_ratio`; два host-профиля с одинаковым множеством `required_entries` → ошибка конфигурации. Матчинг: builtin первыми, затем host в порядке объявления, первый с полным `required_entries` побеждает.
- Детект при `POST /v1/files` (сервер) сохраняет `container_profile_id` в `uploaded_files`; worker получает его в `IngestFile` и обязан получить тот же результат; если профиль исчез из конфига между upload и job → ошибка `ingest_profile_unavailable` (новый код в `main.rs:128-134` маппинге), а не загадочный `worker file does not match upload registry`.

#### 4.5.4. Пресеты (lifecycle/admin)
- **Seed-TOML и admin-сохранение:** каждый `capability_packs[i]` ∈ `config.capability_packs` (ключ объявлен, может быть `enabled=false`) — иначе seed: ошибка старта; admin: 422.
- **Строки, уже лежащие в БД** (в т.ч. backfilled `structured-document-auditor`), при старте **не** валидируются по конфигу: пак не объявлен / `enabled=false` / не скомпилирован → проверка на этапе job → 422 `capability_pack_unavailable`. Так `runtime-core` (`--no-default-features`, без блока пака) стартует на БД после 0009.
- `ExternalCommand.validator_id` ∈ `config.validators` и его `pack_id` ∈ `preset.capability_packs`.
- Каждый `skills_enabled[i]` разрешается `SkillResolver` (с учётом alias).

#### 4.5.5. Запрос `POST /v1/jobs` v1.1
- `capability_packs`: отсутствует → `preset.capability_packs`; `[]` → без паков (сужение); иначе каждый ∈ preset → иначе 422 `capability_pack_not_allowed`; ∉ enabled → 422 `capability_pack_unavailable`.
- `extra_skills`: при `jobs.extra_skills_enabled = false` непустой массив → 422 `extra_skills_disabled`. Иначе: `≤ 4`, каждый `content_md ≤ 64 KiB`, суммарно `≤ 256 KiB`, валидный UTF-8 без `\0`, `name` — `ID_RE`, `sha256 == hex(sha256(content_md))` (lowercase), `name` не совпадает с `skills_enabled` пресета и не `SkillResolver::contains(name)` → иначе 422 `extra_skill_name_conflict`. YAML-frontmatter (если есть): допустимы **только** ключи `name` (обязан == `name`) и `description`; **[SECURITY]** любые иные (`allowed-tools`, `tools`, `model`, `hooks`, …) → 422 `extra_skill_invalid` — иначе скилл клиента расширяет права инструментов CLI (Claude Code `allowed-tools`).
- Стейджинг: тем же кодом, что и preset-скиллы (frontmatter агента ссылается на `skills/<name>` — `preset_compiler.rs:606-618`), + RO-копия в `/workspace/.skills/<name>/SKILL.md` (05 §2.1). Исполнитель в PR 1.3 сверяет фактический каталог стейджинга preset-скиллов в `process.rs` и кладёт extra-скиллы рядом; если провайдер не поддерживает нативные skills — только `/workspace/.skills`.
- `validator_config ≤ 32 KiB` (канонический JSON), `repair_prompt_template ≤ 4 KiB` — иначе 422 `validator_config_too_large` / `repair_prompt_template_invalid`.
- `previous_job_id`: поле отсутствует → наследуется effective-значение предыдущей задачи; присутствует → перекрывает (хеши пересчитываются).
- Персистентность: v1.1 поля сохраняются в `RequestManifest` (async-задача переживает рестарт); удаляются retention вместе с задачей.

#### 4.5.6. Repair-промпт (prompt injection через диагностику)
- Шаблон: только плейсхолдеры `{{diagnostics}}` и `{{attempt}}` (простая однопроходная замена, без рекурсии/форматтеров). Нет `{{diagnostics}}` → блок диагностик дописывается после шаблона.
- Диагностики рендерятся как JSON внутри ограждения `<validation_diagnostics untrusted="true">…</validation_diagnostics>`; в строковых полях экранируются `<`, `>` и последовательности ```` ``` ````; поля обрезаются по лимитам §4.3.1. `stderr` валидатора в промпт не попадает никогда.

---

## 5. Multi-Target `deploy/Dockerfile` (с корректными командами для virtual workspace)

### 5.1. `deploy/Dockerfile` (PR 1.4)
```dockerfile
# syntax=docker/dockerfile:1.7
# Stage 1: Rust builder (per-package -p, т.к. корень Cargo.toml — virtual workspace!)
FROM rust:1.99.1-bookworm AS builder
ARG CARGO_BUILD_JOBS=2
ARG AGENTHUB_SERVER_FEATURES="pack-document-analysis"
WORKDIR /src
COPY . .
RUN --mount=type=cache,target=/usr/local/cargo/registry,sharing=locked \
    --mount=type=cache,target=/src/target,sharing=locked \
    set -eux; \
    cargo build --locked --release --jobs "${CARGO_BUILD_JOBS}" \
      -p agenthub-server --bin agenthub-server \
      --no-default-features ${AGENTHUB_SERVER_FEATURES:+--features "${AGENTHUB_SERVER_FEATURES}"}; \
    cargo build --locked --release --jobs "${CARGO_BUILD_JOBS}" -p agenthub-sandbox --bin agenthub-preflight; \
    cargo build --locked --release --jobs "${CARGO_BUILD_JOBS}" -p agenthub-doc-kit --bin agenthub-doc-kit; \
    mkdir -p /out && cp target/release/agenthub-server target/release/agenthub-preflight target/release/agenthub-doc-kit /out/
# (cache-mount target/ не попадает в слой → бинарники копируются в /out)

# Stage 2: Минимальное ядро (без python3 / jq / poppler-utils / doc-kit)
FROM debian:bookworm-slim AS runtime-core
ARG ENABLE_NODE_CLI=0
RUN apt-get update && apt-get install -y --no-install-recommends \
      bubblewrap ca-certificates tzdata \
    && if [ "$ENABLE_NODE_CLI" = "1" ]; then apt-get install -y --no-install-recommends nodejs; fi \
    && rm -rf /var/lib/apt/lists/*
RUN useradd -m -u 1000 -s /usr/sbin/nologin agenthub
COPY --from=builder /out/agenthub-server    /usr/local/bin/agenthub-server
COPY --from=builder /out/agenthub-preflight /usr/local/bin/agenthub-preflight
COPY config/schemas /etc/agenthub/schemas
COPY config/skills  /etc/agenthub/skills
COPY config/seed_presets/code-architect.toml /etc/agenthub/seed_presets/code-architect.toml
# + перенести 1:1 ВСЕ прочие COPY текущего runtime-стейджа (assets/admin, конфиги, CLI-бандлы) — см. проверку ниже
USER agenthub
ENTRYPOINT ["/usr/local/bin/agenthub-server"]

# Stage 3: Официальный образ с песочницей анализа документов
FROM runtime-core AS runtime-document-analysis
USER root
RUN /usr/local/bin/agenthub-server build-info | grep -q '"pack-document-analysis"' \
    || { echo "agenthub-server built without pack-document-analysis feature" >&2; exit 1; }
RUN apt-get update && apt-get install -y --no-install-recommends \
      python3 jq poppler-utils \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /opt/capability-packs/document-analysis/bin /etc/agenthub/packs/document-analysis
COPY --from=builder /out/agenthub-doc-kit /opt/capability-packs/document-analysis/bin/agenthub-doc-kit
COPY packs/document-analysis/skills   /etc/agenthub/packs/document-analysis/skills
COPY packs/document-analysis/pack.toml /etc/agenthub/packs/document-analysis/pack.toml
COPY config/seed_presets/structured-document-extractor.toml /etc/agenthub/seed_presets/structured-document-extractor.toml
RUN chown -R root:root /opt/capability-packs /etc/agenthub/packs \
    && chmod -R a+rX,go-w /opt/capability-packs /etc/agenthub/packs
USER agenthub
```
**Проверка переноса COPY:** `git diff deploy/Dockerfile | grep '^-COPY'` — каждая удалённая строка `COPY` должна иметь эквивалент `+COPY` в одном из стейджей. `.dockerignore`: `target/`, `.git/`, `docker-compose.local.yml`, `config/agenthub.local.toml`, `**/*.pem`, `**/*.crx`.

### 5.2. Подключение `agenthub` в `agelto` (0 правок в `agenthub`)
`agenthub` не мёржит несколько конфигов (если `AGENTHUB_CONFIG` поддерживает только один файл) → `agenthub.agelto.toml` — **полный** конфиг на базе `config/agenthub.docker.toml` + блоки ниже.
```toml
# agelto/docker/agenthub/agenthub.agelto.toml (фрагмент)
[capability_packs.document-analysis]
enabled = true
required = true
mount_dir = "/opt/capability-packs/document-analysis"
skills_dir = "/etc/agenthub/packs/document-analysis/skills"
manifest = "/etc/agenthub/packs/document-analysis/pack.toml"

[capability_packs.agelto-estimates-kit]
enabled = true
required = true
mount_dir = "/opt/capability-packs/agelto-estimates-kit"
skills_dir = "/etc/agenthub/tenant-skills/agelto"
requires_binaries = ["bin/agelto-estimates-kit"]
sandbox_policies = ["workspace_compute"]

[jobs]
extra_skills_enabled = true

[[ingest.zip_profiles]]
id = "agelto_gsfx"
format = "opaque_container"
required_entries = ["data.xml"]
skip_prefixes = ["attachments/"]
max_compression_ratio = 100
allow_nested_archives_in_skipped = true
handling = "pass_through"

[validators.agelto_estimate_v3]
pack_id = "agelto-estimates-kit"
binary_rel_path = "bin/agelto-estimates-kit"
args = ["validate-estimate", "--diagnostic-json"]
timeout_secs = 15
max_memory_bytes = 268435456
```
```dockerfile
# agelto/docker/agenthub/Dockerfile — расширение официального образа (DX-шаблон для любого хоста)
ARG AGENTHUB_IMAGE=agenthub:runtime-document-analysis
FROM rust:1.99.1-bookworm AS kit             # тот же glibc (bookworm), что и runtime → бинарник совместим
WORKDIR /src
COPY tools/estimates-kit .
RUN cargo build --locked --release
FROM ${AGENTHUB_IMAGE}
USER root
COPY --from=kit /src/target/release/agelto-estimates-kit /opt/capability-packs/agelto-estimates-kit/bin/agelto-estimates-kit
COPY resources/estimates/ai/skills /etc/agenthub/tenant-skills/agelto
COPY docker/agenthub/agenthub.agelto.toml /etc/agenthub/agenthub.toml
RUN chown -R root:root /opt/capability-packs/agelto-estimates-kit /etc/agenthub/tenant-skills \
    && chmod -R a+rX,go-w /opt/capability-packs/agelto-estimates-kit /etc/agenthub/tenant-skills
USER agenthub
```

### 5.3. Bare-metal (systemd) — `scripts/install-pack-document-analysis.sh <prefix=/opt/capability-packs>`
1. `apt install bubblewrap python3 jq poppler-utils` (Ubuntu ≥ 24.04: `deploy/apparmor-bwrap-setup.sh`).
2. `cargo build --locked --release -p agenthub-server -p agenthub-doc-kit` (default features).
3. `install -D -o root -g root -m 0755 target/release/agenthub-doc-kit $prefix/document-analysis/bin/agenthub-doc-kit`; `install -d -o root -g root -m 0755 /etc/agenthub/packs/document-analysis && cp -r packs/document-analysis/{pack.toml,skills} /etc/agenthub/packs/document-analysis/ && chmod -R a+rX,go-w /etc/agenthub/packs`.
4. Блок `[capability_packs.document-analysis]` в `/etc/agenthub/agenthub.toml`; `agenthub.service`: `ReadOnlyPaths=/opt/capability-packs /etc/agenthub/packs`.
5. `agenthub-preflight --host-only` → в отчёте `packs[document-analysis].ok = true`.

---

## 6. Последовательность PR (каждый — компилируемое, зелёное, деплоябельное состояние)

```mermaid
flowchart LR
  A["PR-0A infra 16 files"] --> B["PR-0B revert domain hacks"]
  B --> C["PR 1.1 additive contracts, sandbox, 0009"]
  C --> D["PR 1.2 ingest de-domainization + pack crate"]
  D --> E["PR 1.3 runners, API v1.1, skills, seeds"]
  E --> F["PR 1.4 packaging, doc-kit, gates, docs"]
  F -.-> G["v1.2: 0010 drop + remove aliases"]
```

| PR | Содержимое (строки §4.1 с этим PR) | Почему компилируется | DoD (обязательные команды) |
| :--- | :--- | :--- | :--- |
| **PR-0A** | §2 | только фиксы | `cargo test --workspace` |
| **PR-0B** | §2 | откат к закоммиченному + `read_log_tail` | `cargo test --workspace`; образ стартует (python3 ещё есть) |
| **PR 1.1** | core типы (аддитивно, legacy-поля живы), `preset_loader`, `preset_compiler` хеши, `CompositeValidator`, `db/presets`, `0009`, sandbox (`PackMount`, `Validator`, inner-compute probe, deny-list, `SkillResolver`), `PreflightReport.packs` | только добавления; поведение не меняется (паков в конфиге ещё нет) | `cargo test --workspace`; `sqlx migrate run` на копии dev-БД + `cargo test -p agenthub-db`; preflight проходит **в образе без python3**: `printf 'FROM ah:dev\nUSER root\nRUN apt-get purge -y python3 jq poppler-utils && apt-get autoremove -y\nUSER agenthub\n' \| docker build -t ah:nopy -` → `docker run --rm <security_opt из docker-compose.yml> --entrypoint agenthub-preflight ah:nopy --host-only` |
| **PR 1.2** | `magic`/`zip_profiles`/`registry`/`worker`, перенос в `agenthub-pack-document-analysis`, `packs.rs`, `main.rs`, delete smeta, `execution.rs` `build_composite_validator`, runners dev-tests, `manifest.v1` | `smeta_validator` удаляется **в том же PR**, где `execution.rs` перестаёт его вызывать; legacy-поле `enable_smeta_validator` в моделях ещё есть, но не читается | `cargo test --workspace --all-features`; `cargo test -p agenthub-server --no-default-features`; §7.3 cargo-tree гейты для `agenthub-ingest` |
| **PR 1.3** | repair rename, `output_parse`, `lifecycle` `SkillResolver`, routes v1.1 + идемпотентность + alias, `external_validator.rs`, схемы v1.1, seed extractor, удаление legacy-полей из моделей/`db` | все потребители переведены в 1.2/1.3 | + e2e: `POST /v1/jobs` с `preset=structured-document-auditor` → 2xx + deprecation header; контракт-тесты v1 из §8 п.11 |
| **PR 1.4** | `agenthub-doc-kit` (+ members), Dockerfile, `.dockerignore`, `packs/`, SKILL split, compose, `agenthub.docker.toml` CLEAN, admin UI, README/ARCHITECTURE, `check-domain-leaks.sh`, CI | упаковка/доки | весь §7 зелёный |

**Порядок деплоя экосистемы (rolling):** `agenthub` (PR 1.3+) **первым** → `controllm`/`agelto` начинают слать v1.1 поля только после `GET /v1/catalog` → `api_version >= "1.1"` (feature detection). Деплой `agenthub` PR 1.3 и конфига `agelto` (tenant-skills `estimate-audit-rules` + `agelto-estimates-kit` пак) — **в одном окне**: после alias `document-audit-rules → workspace-document-tools` сметные правила больше не приходят из `agenthub`.

---

## 7. CI Gates (`.github/workflows/ci.yml`, точные команды)

### 7.1. Zero-Peer Core Build
```bash
cargo fmt --all --check
cargo clippy --workspace --all-targets --all-features -- -D warnings
cargo clippy -p agenthub-server --no-default-features --all-targets -- -D warnings
cargo build --locked --release -p agenthub-server --no-default-features
cargo build --locked --release -p agenthub-sandbox --bin agenthub-preflight
cargo test  -p agenthub-server --no-default-features
cargo test  --workspace --all-features
```
Тесты `agenthub-server`, требующие пака (structured-document-*, xlsx-нормализация), помечаются `#[cfg(feature = "pack-document-analysis")]`; в `--no-default-features` есть отдельный тест «xlsx без пака → `pass_through = true` в manifest».

### 7.2. Domain Leak Ban Gate — `scripts/check-domain-leaks.sh`
Исходный вариант с `\b(smeta|…)\b` **не ловил** `SmetaRepairExecutor`, `smeta_validator`, `enable_smeta_validator` (`_` и буквы — word-символы). Точный текст:
```bash
#!/usr/bin/env bash
set -euo pipefail
export LC_ALL=C.UTF-8
cd "$(git rev-parse --show-toplevel)"
# Подстроки (без \b): ловят snake/Camel идентификаторы. gge/eis — только в безопасных формах (иначе "logger", "trigger", "their").
PATTERN='smeta|grandsmeta|gsfx|xml_?gge|gge_?xml|gge_?tree|\.gge\b|agelto|zakupki|44fz|44-фз|421пр|normative_421pr|limited_charges|discrepancy_delta|минстро|сметн|\beis\b'
mapfile -d '' FILES < <(git ls-files -z -- crates config packs deploy scripts assets \
  Cargo.toml README.md ARCHITECTURE.md docker-compose.yml ':!:scripts/check-domain-leaks.sh')
HITS=$(printf '%s\0' "${FILES[@]}" | xargs -0 grep -nIiE "$PATTERN" | grep -v 'domain-leak-allow:' || true)
if [ -n "$HITS" ]; then echo "Domain leak detected:"; echo "$HITS"; exit 1; fi
ALLOW=$(printf '%s\0' "${FILES[@]}" | xargs -0 grep -c 'domain-leak-allow:' | awk -F: '{s+=$2} END {print s+0}')
[ "$ALLOW" -le 3 ] || { echo "Too many domain-leak-allow markers: $ALLOW (max 3)"; exit 1; }
```
`migrations/` не сканируется (исторические 0002/0009 содержат `enable_smeta_validator`, менять их нельзя — sqlx checksum). Разрешённые маркеры: serde alias `xml_gge` (`magic.rs`), значение `xml_gge` в `manifest.v1.schema.json` (если JSON не допускает комментарий — маркер в соседнем `$comment`), — удаляются в v1.2.

### 7.3. Граф зависимостей
```bash
dep_absent() { ! cargo tree --locked -p "$1" $2 -e normal --prefix none --format '{p}' | awk '{print $1}' | grep -qxE "$3"; }
dep_absent agenthub-server "--no-default-features" 'calamine|agenthub-pack-document-analysis'
dep_absent agenthub-ingest "" 'calamine|embacle'
dep_absent agenthub-doc-kit "" 'agenthub-(core|db|sandbox|auth|ingest|runners|server|pack-document-analysis)'
dep_absent agenthub-pack-document-analysis "" 'embacle|agenthub-(sandbox|db|runners|server)'
```

### 7.4. Docker targets
```bash
docker build -f deploy/Dockerfile --target runtime-core --build-arg AGENTHUB_SERVER_FEATURES= -t ah:core .
docker run --rm --entrypoint sh ah:core -c '! command -v python3 && ! command -v jq && ! command -v pdftotext'
docker run --rm --cap-add SYS_ADMIN --security-opt apparmor=unconfined --entrypoint agenthub-preflight ah:core --host-only  # флаги = cap_add/security_opt из docker-compose.yml
docker build -f deploy/Dockerfile --target runtime-document-analysis -t ah:da .
docker run --rm --entrypoint /opt/capability-packs/document-analysis/bin/agenthub-doc-kit ah:da --version
```

### 7.5. Схемы
Все JSON-примеры из 05 §2.1/§2.2 и `config/agenthub.example.toml` валидируются против `config/schemas/*.json` тестом `crates/agenthub-server/tests/schema_examples.rs`.

---

## 8. Закреплённые боевые инварианты и тест-матрица

1. **Runtime-Core Preflight без `python3`:** в `runtime-core` проходят `agenthub-preflight --host-only`, `sandbox-probe compute` и `sandbox-probe inner-compute <port>` (запись в `/scratch` + отказ TCP/UDP) без `python3`/`jq`/`poppler-utils`; probe не создаёт потоков сверх `pids.max` (тест под `CgroupMode::StrictV2` с `pids.max = 8`).
2. **Disjoint Credentials Dir для `max_concurrency > 1`:** `disjoint_directories(&[ephemeral_home, credentials_dir])` для всех 5 CLI-провайдеров (`agy`, `codex`, `claude`, `gemini`, `grok`); Agy получает `XDG_CONFIG_HOME` внутри `/home/runner/`.
3. **Multi-Turn JSON Recovery:** регрессионные тесты `output_parse::extract_last_json_object` (вложенные объекты, строки с `}`, несколько JSON подряд, мусор после).
4. **Warm-Session Hash Isolation:** изменение каждого из `capability_packs`, `pack.version`, `extra_skills[].sha256`, `validators`, `validator_config` (включая перестановку ключей → хеш **не** меняется), `repair_prompt_template` меняет `session_compatibility_hash`/`effective_preset_hash` — table-driven тест.
5. **Reserved Names Guard:** upload `.skills/x/SKILL.md`, `a/b/.SKILLS/c`, `validator_config.json`, `sub/Validator_Config.json` через `/v1/files`/zip → отклонено `workspace.rs:inventory()`.
6. **ZIP Profile Security:** ZIP-бомба внутри `skip_prefixes` всё равно отклоняется; path traversal; дубль имени в CD; symlink entry; encrypted entry; вложенный архив вне `skip_prefixes` → reject, внутри (при флаге) → accept без распаковки; host-профиль `format = "xlsx"` → ошибка конфига; профиль исчез между upload и job → `ingest_profile_unavailable`.
7. **External Validator Security:** сеть внутри `BwrapProfile::Validator` (`192.0.2.1:9`, `127.0.0.1:<port>`) → ошибка из множества §4.1 preflight п.1 (`ENETUNREACH`/`ECONNREFUSED`/`EPERM`/`EACCES`/`EAFNOSUPPORT`), но не успех; запись в `/workspace` → `EROFS`; `binary_rel_path = "../x"` и symlink наружу → ошибка конфига; timeout → kill process group, `ValidatorExecutionFailed`; stdout > лимита → fail; exit 0 с непустым массивом → fail; 201 диагностика → обрезка до 200 + `truncated`.
8. **Pack Mount Security:** `mount_dir` внутри `storage.workspaces_dir` → отказ старта; writable `mount_dir` → preflight fail; один `--setenv PATH` в argv; `python3` из пака не затеняет системный.
9. **Extra Skills:** 5 скиллов → 422; sha mismatch → 422; имя = preset-скилл → 422; frontmatter `allowed-tools` → 422; `extra_skills_enabled=false` → 422; extra-скилл виден агенту по пути стейджинга preset-скиллов.
10. **Ingest-ось vs sandbox-ось:** `code-architect` + xlsx при включённом паке → нормализованные артефакты есть, пак в bwrap **не** смонтирован; `--no-default-features` + xlsx → `pass_through = true`; registry worker и supervisor дают одинаковый `fingerprint()`.
11. **Back-compat v1 (контрактные тесты, гоняются на каждом PR начиная с 1.1):** `POST /v1/jobs` без v1.1 полей с `pass_through=true`; с `role=reference` (vision сбрасывается); с `custom_json_schema` на `code-architect` (без валидатора, `native_stream` как раньше); `preset=structured-document-auditor` → alias; старый `manifest.json` с `xml_gge` читается; запрос с deprecated `methodology_config` (если поле было в v1) → 2xx + warn.
12. **Migration 0009:** на дампе с `enable_smeta_validator=true` в нескольких версиях пресета → все версии получили `validators=[json_schema]`; `code-architect` → `[]`; старый бинарник (PR-0B) стартует на схеме после 0009.

---

## Приложение A. Предлагаемые правки `05-cross-package-contracts.md` (применяет владелец 05)

```diff
@@ 2. Контракт A: controllm-core <-> agenthub (HTTP API v1.1)
-Обратно совместимое расширение `v1` (...). Все новые поля опциональны.
+Обратно совместимое расширение `v1` (...). Все новые поля опциональны. Клиент шлёт v1.1-поля только если
+`GET /v1/catalog` → `api_version >= "1.1"` (+ `capability_packs[{id,version,enabled}]`, `validators[]`, `server_features[]`).
+Deprecated (до v1.2): preset `structured-document-auditor` → alias `structured-document-extractor` (заголовок `X-AgentHub-Deprecated-Preset`).
@@ 2.1 Инварианты безопасности v1.1
-1. `capability_packs`: клиент может запрашивать **только** подмножество паков, разрешённых серверным пресетом ...
+1. `capability_packs`: отсутствует → паки пресета; `[]` → без паков; иначе подмножество (пресет ∩ включённые) —
+   иначе 422 `capability_pack_not_allowed` / `capability_pack_unavailable`. Произвольные пути/бинарники из API запрещены.
-2. `extra_skills`: максимум 4 скилла на задачу, каждый `<= 64 KiB`, `name` `/\A[a-z0-9][a-z0-9_-]{0,63}\z/`, ... Стейджатся read-only в `/workspace/.skills/<name>/SKILL.md`, ...
+2. `extra_skills`: выключены по умолчанию (`[jobs] extra_skills_enabled`, иначе 422 `extra_skills_disabled`); ≤ 4, каждый ≤ 64 KiB,
+   суммарно ≤ 256 KiB, `name` `/\A[a-z0-9][a-z0-9_-]{0,63}\z/`, не совпадает с серверными скиллами (422 `extra_skill_name_conflict`),
+   `sha256(content_md) == sha256`; frontmatter — только `name`/`description` (`allowed-tools` и пр. → 422 `extra_skill_invalid`).
+   Стейджатся тем же механизмом, что preset-скиллы, + RO-копия `/workspace/.skills/<name>/SKILL.md`; `.skills` и
+   `validator_config.json` — в deny-list `inventory()` (case-insensitive, любая глубина).
+5. Ключ идемпотентности включает `capability_packs`, `extra_skills[].(name,sha256)`, канонический `validator_config`, `repair_prompt_template`.
+6. `previous_job_id`: отсутствующие v1.1-поля наследуются от предыдущей задачи, присутствующие — перекрывают.
@@ 2.2 /workspace/manifest.json
+- `raw_path` для `opaque_container` — `/workspace/raw/<file_id>.bin` (ZIP); исходное имя — `original_filename`.
+- `docx`/`ods` в v1.1 — всегда `pass_through=true` (нормализатора нет); без пака `document-analysis` — также `xlsx/xlsb/xls/xml`.
@@ 2.3 Контракт внешнего валидатора
-- Конфигурируется **исключительно** на сервере в `agenthub.toml` (`[validators.<id>]` внутри `capability_pack`), ...
+- Конфигурируется **исключительно** на сервере: top-level `[validators.<id>]` с обязательным `pack_id`; `binary_rel_path` канонизируется внутри `mount_dir` пака.
-- Исполняется внутри `BwrapProfile::Validator` (`--unshare-all --new-session --unshare-net --cap-drop ALL --clearenv --seccomp <fd> --ro-bind <pack_dir> /opt/packs/<pack_id> --ro-bind <snapshot_dir> /workspace`).
+- Исполняется внутри `BwrapProfile::Validator` (`--unshare-all --new-session --unshare-net --die-with-parent --cap-drop ALL --clearenv --seccomp <fd>`
+  + системные RO `/usr,/lib,/lib64` + `--ro-bind <pack_dir> /opt/packs/<pack_id> --ro-bind <snapshot_dir> /workspace --tmpfs /tmp`), cgroup `memory.max`.
-- **args:** конфигурируемые аргументы + `["--workspace", "/workspace", "--config", "/workspace/validator_config.json", "--schema", "/workspace/schema.json"]`.
+- **args:** конфигурируемые + `["--workspace","/workspace"]` + `["--config","/workspace/validator_config.json"]` (только если `validator_config` задан)
+  + `["--schema","/workspace/schema.json"]` (только если схема задана).
+- **Лимиты:** stdout ≤ 1 MiB, ≤ 200 диагностик (поля ≤ 2 KiB), stderr — только в лог сервера, не в промпт.
-- **exit code:** `0` — валидно (`[]`), `2` — ошибки валидации (запускает repair-turn), любой иной код / timeout — `DomainError::ValidatorExecutionFailed`.
+- **exit code:** `0` ⇔ `[]`, `2` ⇔ непустой массив (repair-turn); любое рассогласование, иной код, timeout, OOM — `ValidatorExecutionFailed`
+  (receipt `error.code = "validator_execution_failed"`). Внешние валидаторы запускаются только если `json_schema` прошёл.
```
