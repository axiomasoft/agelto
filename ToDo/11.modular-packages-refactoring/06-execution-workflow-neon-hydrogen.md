# 06. Workflow исполнения и перекрёстных проверок: Независимые сессии `agy --print` (`Neon Low` Supervisor + `Hydrogen` Builder/CI-Runner)

Этот документ описывает **операционную схему запуска** всего рефакторинга (`01`–`05`) по проверенному в `aifina` и `flexcrm` паттерну **ультра-тонкого Supervisor-Orchestrator (`Gemini 4 Neon Low` + `/goal` + Silent-Chat)**, который запускает **каждый шаг как физически независимую CLI-сессию `agy --print`** через [execution/supervisor.py](./execution/supervisor.py).

---

## 1. Почему независимые CLI-сессии (`supervisor.py`) лучше `/swarm` и какие 5 правил их страхуют

План `01`–`05` (Design Freeze v2.1, вердикт Opus 5.5 — **GO**) доведён до уровня конкретных сигнатур, SQL DDL, 16 гейтов Packman, Nginx-блоков и точных списков файлов. Чтобы **одна управляющая сессия прошла подряд все 5 репозиториев без переполнения контекста и без 5 ручных чатов**, действуют **5 жёстких правил**:

1. **Физически независимые сессии (`agy --print`) + разделение «Код (мозги)» vs «Тяжёлый CI»:**
   - **Supervisor (`Gemini 4 Neon Low` + `/goal`):** ультра-тонкий диспетчер — **никогда** не читает исходники, полные спецификации и логи `> 30` строк. Все воркеры запускаются через `python3 ToDo/11.modular-packages-refactoring/execution/supervisor.py run-worker`, который пишет полный вывод в `~/.local/state/agelto-modular-supervisor/logs/` и возвращает супервизору строго **≤ 10 строк** сводки. В чат пользователю идут 1–3 строки статуса на этап.
   - **Builder (`Hydrogen High` / `Medium`):** 100% чистый контекст, 100% мозгов на код, миграции и тесты + только **быстрый локальный sanity-check** (`cargo check`, `php -l`, точечный тест за секунды) — **НЕ запускает** тяжёлые Docker-сборки, полный `make core-quality` и длинные CI-пайплайны!
   - **CI-Runner (`gemini-4-hydrogen-low`):** отдельная дешёвая независимая сессия после Builder'а на готовом пакете/PR — прогоняет тяжёлые тесты/гейты (`packman gate`, `cargo test --workspace`, Docker build, `make core-quality`, `make leak-gate`) и возвращает короткий список `file:line` ошибок (≤ 10 строк).
   - **Cross-Reviewer (`Neon Medium`/`High` в `--mode plan` read-only):** запускается консолидированно на готовый релиз пакета (`agenthub v1.1.0 + proxyma v1.1.0`, `controllm v1.0.0`, `browsehub v1.0.0`) и на критичные `agelto PR 3.3 / 4.3` по `diff-bundle` (при R2 дельта-ревью effort понижается до `low`).
2. **Полная автономность (0 вопросов пользователю):** супервизор и воркеры **НЕ останавливаются и НЕ задают вопросов пользователю** по техническим развилкам и переходам между фазами — всё решается самостоятельно в рамках `01`–`05` с фиксацией нетривиальных решений в `execution/STATE.md` §4. Остановка — только в самом конце (перед живым прод-деплоем / rollout `PR 4.4` и удалением legacy-таблиц `PR 5.1`) либо при физическом внешнем блокере / Hard Stop после R3.
3. **Запрет гонок по одному репозиторию (Repo Locking):**
   - Параллельно допускается максимум **2 фоновых `supervisor.py run-worker`** и **ТОЛЬКО в разных репозиториях** (`agenthub` ‖ `proxyma`; `controllm` ‖ `browsehub`).
   - Все PR в **`agelto`** идут **строго последовательно** (`1.5 → 2.3 → 4.0 → 3.3 → 4.3 → 5.1 → 5.2`).
4. **Самовосстановление через `execution/STATE.md`:** после каждого этапа супервизор обновляет [execution/STATE.md](./execution/STATE.md). Если управляющая сессия когда-либо прервётся (сеть/перезагрузка/квота), повторный запуск того же промпта [execution/00-neon-orchestrator-prompt.md](./execution/00-neon-orchestrator-prompt.md) автоматически продолжит с первого `PENDING`.
5. **Безопасность среды (безусловные запреты для всех воркеров):**
   - Никаких `migrate:fresh` на dev/shared БД (только изолированный Docker test rig: `make core-quality`, `make core-test-file`).
   - Никаких `git push --force` на `main`, никакого коммита `.pem`/`.crx`/`resources/proxies/list.json`; перед любым `git push` в публичный `browsehub` обязателен `make leak-gate` = 0.
   - Никакого запуска браузера дочерним процессом (`profile-open`) — только `daemon` / `profile-start` / `doctor`.
   - Платный ИИ в локальных прогонах держится на паузе.

---

## 2. Матрица ролей и моделей (`agy --print` через `execution/supervisor.py`)

| Роль | Модель / Флаги CLI | Режим | Зона ответственности |
| :--- | :--- | :---: | :--- |
| **Supervisor-Orchestrator (главный чат)** | `gemini-4-neon-low` (`--effort low`, `/goal`, Silent-Chat) | `auto` | Читает `STATE.md` + `supervisor.py preflight/next`; запускает дочерние сессии через `supervisor.py run-worker`; контролирует Repo Lock; обновляет `STATE.md`; пишет в чат 1–3 строки на этап. Сам исходники и логи не читает -> 1 чат спокойно проходит все 5 репо! |
| **Context Scout (опц.)** | `gemini-4-hydrogen-low` (`--effort low --mode plan --timeout 480s`) | read-only | Быстрая разведка живых путей/сигнатур перед крупным PR -> плотный бриф в файл лога. |
| **Builder (Код — «чисто мозги»)** | `gemini-4-hydrogen-high` *(сложные Rust/SQL/FinOps/concurrency)* / `gemini-4-hydrogen-medium` *(рутина)* (`--mode accept-edits`) | write | Пишет код, миграции и тесты строго по `01`–`05`. Делает только быстрый sanity-check (`cargo check`, `php -l`, точечный тест), **НЕ гоняет тяжёлые CI/Docker-сьюты**. Коммитит на ветке и завершается (чистая отдельная сессия). |
| **CI-Runner (Тяжёлые тесты и гейты)** | `gemini-4-hydrogen-low` (`--effort low --mode auto --timeout 2400s`) | ci | Отдельная дешёвая сессия после Builder'а: прогоняет тяжёлые гейты (`packman gate`, `cargo test`/`clippy`, `make core-quality`, Docker targets, `make leak-gate`) и возвращает ≤ 10 строк (`PASS` или `file:line`). |
| **Independent Cross-Reviewer** | `gemini-4-neon-medium` *(Сессия A)* / `gemini-4-neon-high` *(`controllm`, `browsehub`, `PR 3.3`, `PR 4.3`, финал 5B)* (`--mode plan`, на R2 `--effort low`) | read-only | Сверяет `diff-bundle` с `05-cross-package-contracts.md` и `01`–`04` в физически изолированной чистой сессии (контракты, утечки домена, безопасность, блокировки). |
| **Опциональный финальный аудитор (после Фазы 5)** | **Opus 5.5 (High)** *(другая учётка, 1 запуск)* | `inherit` *(read-only)* | Опциональная 1-проходная проверка сводного отчёта финального Neon-аудита на критичные слепые пятна перед прод-выкаткой PR 3.3 / 4.3. |

---

## 3. Pre-Flight: Клонирование и подготовка репозиториев (ДО старта Фазы 3 / Фазы 4)

Проверено по `gh repo view` и `git` на текущем хосте (2026-12-11):
- SSH (`git@github.com`) не настроен -> использовать **HTTPS** (`https://github.com/axiomasoft/...`, как в `proxyma`, авторизация через `gh`).
- `/home/vostrikov/projects/packages/agenthub` — уже склонирован (`HEAD = fe673f1`, в рабочем дереве только `?? docker-compose.local.yml`).
- `/home/vostrikov/projects/packages/proxyma` — уже склонирован (`HEAD = 9daa56a`).
- `/home/vostrikov/projects/packages/packman` — уже склонирован (`HEAD = 3b43269`).

### 3.1. Подготовка `axiomasoft/controllm` (архивация старого кода `10adc045` в ветку `old` БЕЗ force-push!)
На GitHub `https://github.com/axiomasoft/controllm.git` (`isPrivate: true`) уже содержит старый коммит `10adc045` (`feat: implement neutral ControLLM 0.1.0 contracts, core, laravel, and tariffler packages`). Исполнитель в начале Фазы 3 выполняет:
```bash
git clone https://github.com/axiomasoft/controllm.git /home/vostrikov/projects/packages/controllm
cd /home/vostrikov/projects/packages/controllm
# 1. Сохраняем старый код в ветку old и пушим её на origin
git checkout -b old
git push -u origin old
# 2. Возвращаемся на main и очищаем дерево обычным коммитом (работает даже при branch protection без force-push!)
git checkout main
git rm -rf .
git commit --allow-empty -m "chore: archive legacy 0.1.0 into branch old and start clean Packman monorepo"
git push origin main
```

### 3.2. Подготовка `axiomasoft/browsehub` (публичный репозиторий — усиленная гигиена до первого push!)
> [!NOTE]
> Репозиторий `axiomasoft/browsehub` (`isEmpty: true`) **осознанно остаётся публичным (`isPrivate: false`)** (RO deploy-ключ для публичного репо пока не требуется). Из-за публичности перед **каждым `git push`** обязательно: `make leak-gate` = 0 (ноль упоминаний домена `agelto`/ЕИС/смет/внутренних URL) и проверка, что в индекс не попали `.pem`, `.crx`, секреты или прокси-листы.
```bash
git clone https://github.com/axiomasoft/browsehub.git /home/vostrikov/projects/packages/browsehub
cd /home/vostrikov/projects/packages/browsehub
git checkout -b main
```

---

## 4. Разбивка всех фаз на Hydrogen-пакеты (Work-Packets) с жёсткими гейтами

Каждый work-packet рассчитан на **1 чистую сессию воркера Hydrogen** без переполнения контекста. После завершения каждого PR (не обязательно каждого sub-packet, если PR состоит из 2–3 sub-packets на одной ветке) запускается **свежий Neon-ревьюер**.

### Сессия A — Фаза 0 + Фаза 1 (`agenthub`) ‖ Фаза 2 (`proxyma v1.1.0`) — *можно 2 Hydrogen параллельно!*

| Поток / Репо | Work-Packet | Точный скоуп (ссылка на план) | Модель Hydrogen | Hard Gate (exit 0) |
| :--- | :--- | :--- | :--- | :--- |
| **Поток 1: `agenthub`** | **`WP-0.1`** (`PR 0.1`) | 7 пунктов cleanup после `fe673f1` (`01` §2): `grok.rs` `"items"`, `bwrap_cmd.rs` `XDG_CONFIG_HOME` guard+test, откат доменных кусков `magic.rs`/`worker.rs`/`SKILL.md`, `.gitignore` для `docker-compose.local.yml`/`agenthub.local.toml`. | `hydrogen-medium` | `git status --short` пуст; `cargo fmt --check && cargo clippy --workspace --all-targets -- -D warnings && cargo test --workspace` |
| **Поток 1: `agenthub`** | **`WP-1.1`** (`PR 1.1`) | Аддитивные типы `agenthub-core`, `preset_loader`/`preset_compiler` (3 хеша), `CompositeValidator`, `db/presets`, `migrations/0009` (expand-only), `sandbox` (`PackMount`, `BwrapProfile::Validator`, `sandbox-probe inner-compute`, deny-list `.skills`/`validator_config.json`, `SkillResolver`), `PreflightReport.packs` (`01` §4, §6). | `hydrogen-high` | `cargo test --workspace`; `sqlx migrate run` на тестовой копии БД; preflight в образе **без python3** (`01` §6 PR 1.1) |
| **Поток 1: `agenthub`** | **`WP-1.2`** (`PR 1.2`) | `magic`/`zip_profiles`/`NormalizerRegistry`/`PostIngestHook`, новый крейт `agenthub-pack-document-analysis` (`workbook_normalizer` на `calamine =0.26.1`, `xml_normalizer`, `pdf_sidecar`), удаление `smeta_validator`/`smeta_guardrail`/`embacle`, `execution.rs` `build_composite_validator`, плоский `manifest.v1` (`01` §4, §6). | `hydrogen-high` | `cargo test --workspace --all-features`; `cargo test -p agenthub-server --no-default-features`; `01` §7.3 `cargo tree` гейты |
| **Поток 1: `agenthub`** | **`WP-1.3`** (`PR 1.3`) | `ValidationRepairExecutor`, `output_parse::extract_last_json_object`, routes v1.1 + идемпотентность + alias `structured-document-auditor`/`document-audit-rules`, `external_validator.rs`, схемы v1.1 + `config/schemas/examples/*.json`, seed extractor, удаление legacy-полей (`01` §4, §6). | `hydrogen-medium` | `cargo test --workspace --all-features`; `schema_examples.rs`; v1 back-compat тесты (`01` §8 п.11) |
| **Поток 1: `agenthub`** | **`WP-1.4`** (`PR 1.4`) | `crates/agenthub-doc-kit`, multi-target `deploy/Dockerfile`, `.dockerignore`, `packs/document-analysis/`, SKILL split, `install-pack-document-analysis.sh`, admin UI, `scripts/check-domain-leaks.sh`, CI + тег `v1.1.0` (`01` §5–§7). | `hydrogen-medium` | Весь `01` §7 зелёный (`Zero-Peer`, `check-domain-leaks.sh`, `cargo tree`, оба Docker targets `runtime-core` и `runtime-document-analysis`) |
| **Поток 2: `proxyma`** *(параллельно с Потоком 1!)* | **`WP-2.1`** (`PR 2.1` + опц. `2.2`) | 11 публичных методов в 3 контрактах (`CatalogQueries` ×7, `DiagnosticsQueries::inspectRoutesHealth` без `assertOutsideTransaction()` + `LazyDiagnosticsQueries`, `AttemptProofQueries` ×3), PG17 тесты + обновление `resources/contracts/php-api.json` (`05` §4) + опц. PR 2.2 (`probe:*` / `inflight`). Тег `v1.1.0`. | `hydrogen-high` | `make gate && make php-api && make analyse && make test && make test:pg` (все 16 гейтов `packman`) |

> **Кросс-ревью Neon после Сессии A:** свежий Neon-воркер проверяет `agenthub v1.1.0` против `01` + `05 §2` и `proxyma v1.1.0` против `05 §4`. После приёмки — последовательно в `agelto`:
> - **`WP-1.5`** (`agelto` `PR 1.5`, `hydrogen-medium`): `estimate-audit-rules/SKILL.md`, `docker/agenthub/*`, `tools/estimates-kit` (`rust_decimal`, pin `rev` в `Cargo.lock`), feature-detection `api_version >= "1.1"`. Gate: `cargo build --locked` + `make core-quality` + smoke 5 смет.
> - **`WP-2.3`** (`agelto` `PR 2.3`, `hydrogen-medium`): только пин `proxyma 1.1.0` (`private-vendors.lock.json`, `composer.json`/`composer.lock`). Gate: `make vendor:sync && make vendor:check && bash docker/tests/vendor-contract.sh && make core-quality`.

---

### Сессия B — Фаза 3 (`controllm` пакет) ‖ Фаза 4 (`browsehub` пакет) — *2 Hydrogen параллельно в разных репо!*

| Поток / Репо | Work-Packet | Точный скоуп (ссылка на план) | Модель Hydrogen | Hard Gate (exit 0) |
| :--- | :--- | :--- | :--- | :--- |
| **Поток 1: `controllm`** | **`WP-3.1a`** (`PR 3.1` часть 1) | Архивация старого `main` -> `old` (§3.1) + Packman scaffold (`composer.json`, `packman.json` с 17 таблицами, `Makefile`, `phpstan.neon`, `pint.json`, `rector.php`, `README.md`/`CHANGELOG.md` во всех 3 пакетах) + `packages/core`: 6 миграций с anchor-guard, `SchemaSql`, `SchemaTables`, `PackageSchema`, `Configuration/*Options`, `Errors/*`, `Attributes/*`, `Domain/{Dto,Enums}`, `Contracts/*`, 8 `#[Api]` Eloquent-моделей (`02` §1–§4). | `hydrogen-medium` | `vendor/bin/phpstan analyse` на `core` + `vendor/bin/packman gate --only=ModuleLayoutGate,SchemaGate,PackageDocsGate` |
| **Поток 1: `controllm`** | **`WP-3.1b`** (`PR 3.1` часть 2) | `packages/core`: все 13 репозиториев (вкл. `CallScopeRepository`, SQL `criteria jsonb` в `LlmRoutingPolicyRepository`), `Application/{Actions,AgentHub,Billing,Cache,Execution,Prompts,Providers,Schema,Validation}`, `Infrastructure/{Config,Credentials,Database,Security,Time,Transport/Direct*}` (`02` §3, §5.4). | `hydrogen-high` | `phpstan level: max`, `pint --test`, `ConfigCompositionGate` = 0 `config()` вне `/Config/`/`/Laravel/` |
| **Поток 1: `controllm`** | **`WP-3.1c`** (`PR 3.1` часть 3) | `packages/core`: `SmartTargetResolver` (фазы Static/Locked + `Rules/*` + `PaidApiFallbackRule` + `DefaultRetryEligibilityPolicy` + `SpendScopeLockKey`), `Laravel/{ServiceProvider <= 80L, Registrars, Console, Http, Jobs}`, `Panels`, `Plugins`, `ControLlmCatalogSeeder`, Zero-Peer PG17 тесты + `ZeroBindingBootTest` + S-1..S-7 / I-1..I-6 (`02` §5–§6). | `hydrogen-high` | `make gate` (16 гейтов), `make php-api`, `make error-codes`, `make config-schema`, Zero-Peer PG17 suite зелёный! |
| **Поток 1: `controllm`** | **`WP-3.2`** (`PR 3.2`) | `packages/filament` (42 файла, DENY по умолчанию, `SubjectLinkResolver`, `lang/{en,ru}`) + `packages/proxyma-bridge` (`ProxymaPreparedTransport`, `ProxymaSendGate`, `ProxymaDispatchProofVerifier` поверх `AttemptProofQueries`, `ProxymaPolicyFilter`). Тег `v1.0.0`. | `hydrogen-medium` | Gate 3A (`02` §6): все 16 гейтов Packman, `phpstan max`, PG17 + bridge тесты, Domain Leak Ban = 0 |
| **Поток 2: `browsehub`** *(параллельно!)* | **`WP-4.1a`** (`PR 4.1` часть 1) | Клонирование `browsehub` (§3.2; репо публичный — leak-gate до push!) + Rust workspace `worker/Cargo.toml` + `crates/browsehub-core`: `env.rs` (единственная точка env), `protocol.rs`, `challenge.rs` (`ChallengeDetector` + ReDoS limits + `challenge-vectors.json`), `proxy.rs`, `session_broker.rs`, `ingest.rs`, `multipart_upload.rs`, `control_rpc.rs`, `local_control.rs`, `state_db.rs` (+ SQLite import), `os/*` (+ DPAPI автоперешифровка), `driver/*` (`03` §2, §3.1, §8–§9). | `hydrogen-high` | `cargo test -p browsehub-core && cargo clippy -p browsehub-core -- -D warnings && cargo check --target x86_64-pc-windows-gnu` |
| **Поток 2: `browsehub`** | **`WP-4.1b`** (`PR 4.1` часть 2) | `crates/browsehub-worker` (`main.rs` 13 команд, `daemon.rs` без card-capture) + `worker/extension/*` (нейтральный MV3, `manifest.template.json`, `challenge-vectors.json` в `node --test`) + `worker/packaging/*` + портативный `scripts/check-domain-leaks.py` (`make leak-gate` с самотестом) (`03` §3.1, §6, §8). | `hydrogen-medium` | `cargo test --workspace && cargo clippy -- -D warnings && node --test && make leak-gate` + `git grep std::env::var` = 0 |
| **Поток 2: `browsehub`** | **`WP-4.2`** (`PR 4.2`) | PHP Packman packages `packages/{core,filament,proxyma-bridge}`: 3 миграции с file-level anchor-guard (`bh_*`), `TaskRepository` (`FOR UPDATE OF t SKIP LOCKED`, `lockBeforeTask` на всех путях, I1–I4), 2-фазные `ArtifactStorage`/`MultipartArtifactStorage`, `WorkstationSyncService` (`b:r:e:c`), `ControlOutbox` (dual-broadcast), `BrowseHubPlugin`, `ProxymaRouteAdapter` (0 `PackageSchema`, `CatalogAuthRunner`, batch `routesForEndpoints`). Тег `v1.0.0`. | `hydrogen-high` | Gate 4A (`03` §6): 16 гейтов Packman, `phpstan max`, Zero-Peer PG17, Bridge PG17 + 8 гонок §6 п.6, `make leak-gate` = 0 |

> **Кросс-ревью Neon после Сессии B:** 2 независимых Neon-ревьюера параллельно проверяют `controllm v1.0.0` (против `02` + `05 §3`) и `browsehub v1.0.0` (против `03` + `05 §4–§5`).

---

### Сессия C — Интеграция в `agelto` (строго последовательно, 1 Hydrogen в `agelto` за раз!)

| Work-Packet | Точный скоуп (ссылка на план) | Модель Hydrogen | Hard Gate (exit 0) |
| :--- | :--- | :--- | :--- |
| **`WP-4.0`** (`PR 4.0`, перед 3.3 или 4.3) | Скопировать текущие feature-тесты desktop-API в `tests/Feature/BrowseHub/LegacyDesktopV1ContractTest.php` + RPC `desktop:config`/`desktop:next` на СТАРОМ контроллере (`03` §5.3). | `hydrogen-medium` | `make core-test-file TEST_FILE=tests/Feature/BrowseHub/LegacyDesktopV1ContractTest.php` зелёный |
| **`WP-3.3a`** (`PR 3.3` часть 1: подготовка + вендоринг + adoption) | Снять 2 prod-литерала (`md5`, `indexdef`) и golden-фикстуру ранжирования `routing-golden.v1.json` на старом коде; обновить 10 файлов вендоринга для `controllm 1.0.0`; фикс `2026_07_04_100029` -> `'llm_prompts'`; создать `2026_12_11_235900_adopt_controllm_schema.php` + `ControLlmServiceProvider` + `app/Services/Procurement/ControLlm/*` (`04` §3, §4.1, §5). | `hydrogen-high` | `make vendor:sync && make vendor:check && bash docker/tests/vendor-contract.sh` + тест `adopt_controllm_schema` + `schema-parity` на PG17 |
| **`WP-3.3b`** (`PR 3.3` часть 2: переключение 240 потребителей + тесты) | Автоматическая замена `use` в 226 файлах (Rector/скрипт) + точечная правка 17 адаптерных файлов (`AnalysisProviderSendGate`, `ScreeningFinalizer`, `LlmCatalogSeeder`, `LlmEstimateSeeder`, `PipelineRunStateRepository` и др.) + удаление старых `app/*/Llm/**` и 42 Filament-файлов + обновление 4 архитектурных тестов и `SchemaInventory` (`04` §4.1, §4.3). | `hydrogen-medium` | Gate 3B (`04` §5): `make core-quality`, `routing-golden.v1.json` паритет, fresh `migrate` + `schema-parity`, `php artisan doctor` |
| **`WP-4.3a`** (`PR 4.3` часть 1: вендоринг + миграция + Nginx + Centrifugo + compat) | 10 файлов вендоринга для `browsehub 1.0.0`; фикс `2026_12_10_100000` -> `'prc_desktop_download_tasks'`; `2026_12_11_235910_migrate_prc_desktop_to_browsehub.php` (точные 31 кол. из `03` §4.4); `ProxymaMaintenanceContext` реентрантность + `BROWSEHUB_CATALOG_READ`; перенос `docker/browsehub/centrifugo.json` + `compose.desktop-control*.yml`; Nginx `03` §5.4; `BrowseHubServiceProvider` + `app/Services/Procurement/BrowseHub/*` + `LegacyDesktopV1CompatibilityController`. | `hydrogen-high` | `make vendor:check && bash docker/tests/vendor-contract.sh`; `BrowseHubSchemaParityTest` PG17; `LegacyDesktopV1ContractTest` зелёный на compat! |
| **`WP-4.3b`** (`PR 4.3` часть 2: 19 потребителей + удаление `tools/desktop-worker/`) | Переключение всех 19 потребителей из `03` §3.3 (включая `DesktopTaskError.php`!), обновление `SchemaInventory`, удаление `tools/desktop-worker/` и старых `Desktop*` PHP-классов. | `hydrogen-medium` | Gate 4B (`04` §5): `make core-quality`, `grep` проверка `03` §3.3, `php artisan doctor` |
| **`WP-4.4`** (операционный rollout станций — с участием пользователя) | Сборка `.crx 1.3.0`, обновление `browsehub-worker` + env-маппинг (`03` §9.2), **двойной перезапуск профилей**, `browsehub-worker doctor` = all OK, smoke ЕИС `listing -> detail -> download`. | оператор + `neon` | `extension_versions_ok`, `token_decrypt_ok`, `managed_policy_valid`, `profile_native_hosts_ok` |
| **`WP-5.1` + `WP-5.2`** (Фаза 5: финальная очистка после 24ч `legacy_v1 = 0`) | `PR 5.1`: удаление compat-контроллера, legacy Nginx, namespace `desktop`, `DROP TABLE *_legacy, prc_desktop_captures`, финализация воркстанций. `PR 5.2`: регрессия `ToDo/3`, `8`, `9`, `10` + `make core-manifest-sync`. | `hydrogen-medium` | Gate 5: все 6 репо зелёные! |

---

## 5. Протокол перекрёстных проверок (после каждой фазы + финальный 4-осевой аудит)

### 5.1. Консолидированное кросс-ревью (Lean Neon Gatekeeper Loop)
Чтобы не жечь квоту на ревью каждого мелкого коммита, независимый read-only **Neon-ревьюер** (свежая сессия) запускается **на границе готового пакета/релиза и на критичных интеграционных PR** (`agenthub v1.1.0` + `proxyma v1.1.0` одним ревьюером `neon-medium`; `controllm v1.0.0`, `browsehub v1.0.0`, `agelto PR 3.3`, `agelto PR 4.3` — по одному `neon-high`; мелкие `PR 1.5/2.3/5.1/5.2` проверяет сам координатор). Ни один релиз/критичный PR не закрывается без `PASS` по 6 пунктам:
1. **Contract Fidelity:** 100% совпадение имён интерфейсов, методов, DTO, кодов ошибок, префиксов БД, Plugin IDs с [05-cross-package-contracts.md](./05-cross-package-contracts.md).
2. **Zero-Peer & Leak Check:** ни одного нового импорта между `*-core` и `proxyma-core`/`App\*`, Domain Leak Gate = 0.
3. **Packman 16 Gates:** `packman gate` чист, `ServiceProvider <= 80` строк, 0 `config()` вне `/Config/`/`/Laravel/`, корректные `#[Api]`/`#[Spi]`/`#[Internal]`.
4. **Concurrency & Fail-Closed:** не нарушен порядок блокировок, нет I/O в транзакциях, fencing/idempotency/retry-правила покрыты тестами.
5. **Migration & Rollback Safety:** нет `migrate:fresh` на dev/shared, соблюдён порядок дат миграций (`05 §7.2`), `schema-parity` зелёный.
6. **Test Reality:** проверены реальные команды из Hard Gate (не замоканные/ослабленные тесты!).

При получении замечаний (`CHANGES_REQUESTED`) оркестратор отправляет точечный список фиксов обратно воркеру **Hydrogen**, прогоняет Hard Gate и повторно проверяет на **Neon** (макс. 2 цикла; при 3-м — эскалация к пользователю).

### 5.2. Финальная перекрёстная проверка всего рефакторинга (Phase 5B — 2×2 Independent Audit Sessions)
После завершения всех кодовых фаз (и повторно после Фазы 5) запускаются **2 параллельные независимые read-only сессии `agy --print` на `gemini-4-neon-high`** через `supervisor.py run-worker --stage audit --mode plan` по чеклисту [execution/01-final-cross-audit-prompt.md](./execution/01-final-cross-audit-prompt.md) (по 2 оси на каждую -> вдвое меньше дублирования контекста, но 100% покрытие всех 4 осей по всем 6 репозиториям):

| Аудитор (Neon High) | Что сверяет в реальном коде всех 6 репозиториев |
| :--- | :--- |
| **Ось 1 — Контракты, DAG и Packman** | Сверка каждого пункта [05-cross-package-contracts.md](./05-cross-package-contracts.md) с реальными `php-api.json`, `error-codes.json`, `config.schema.json`, `Cargo.toml`, `composer.json` всех 6 репо; 0 циклов, 0 `#[Internal]` пересечений, 16/16 `packman gate`. |
| **Ось 2 — Автономность (Zero-Peer) и чистота от домена** | Прогон clean-room сборок и тестов `agenthub-core` (`--no-default-features`), `controllm-core` (без `proxyma`/`filament`), `browsehub-core` + `browsehub-worker` (без `proxyma`) + прогон всех leak-gate скриптов и самотестов. |
| **Ось 3 — Схема БД, FinOps и Конкурентность** | Сверка `schema-parity` (fresh vs adopted `llm_*` и `bh_*`), PG17 триггеров (`llm_request_identity_guard`, `prc_analysis_llm_identity_guard`, `llm_call_scope_guard`), FinOps S-1..S-7 / I-1..I-6, `bh_*` гонок §6 п.6, `SchemaInventory` и `docs/dev/process-schema.md`. |
| **Ось 4 — Интеграция `agelto`, Безопасность и Совместимость (`ToDo/3,8,9,10`)** | 10-файловый вендоринг (`vendor-contract.sh`, `ci-contract.sh`, `php artisan doctor`), Nginx (`/centrifugo/` -> 404, 260m `/upload`), `bwrap`/`seccomp` и `ChallengeProfile` conformance, `make core-quality`, `make core-manifest-sync`, Layer 1 + Layer 2 RFC 6902 Overlay и отсутствие регрессий в `ToDo/3, 8, 9, 10`. |

*(По итогам 4-осевого Neon-аудита формируется единый файл `execution/FINAL-AUDIT-REPORT.md`. При желании его можно прогнать 1 финальным чеком через Opus 5.5 — без сканирования репо, только по итоговому отчёту и диффам критических контрактов.)*
