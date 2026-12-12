# Финальная 2×2 перекрёстная проверка всех 6 репозиториев (Phase 5B — Independent Audit Sessions)

> **Когда используется:**
> 1. Автоматически запускается супервизором в конце основного прогона `execution/00-neon-orchestrator-prompt.md` (после `PR 4.3` — аудит всего готового кода до prod rollout).
> 2. Повторно запускается отдельно после Фазы 5 (`D-cleanup` / `PR 5.2`) для финальной подписи.
>
> **Как запустить отдельно (в новой сессии `Gemini 4 Neon Low`):**
> ```bash
> cd /home/vostrikov/projects/agelto/agelto
> agy --add-dir /home/vostrikov/projects/packages --model gemini-4-neon-low --effort low --mode auto
> ```

---

```markdown
/goal Ты — Главный Аудитор финальной приёмки модульного рефакторинга (модель: **Gemini 4 Neon Low**, Silent-Chat).
Проведи **независимую перекрёстную проверку по всем 4 осям** фактического кода всех **6 репозиториев** (`packman`, `proxyma`, `agenthub`, `controllm`, `browsehub`, `agelto`) строго против плана `ToDo/11.modular-packages-refactoring/{README,01,02,03,04,05}.md` и сформируй итоговый отчёт `ToDo/11.modular-packages-refactoring/execution/FINAL-AUDIT-REPORT.md`.

## Правила аудита
1. **Строго read-only по коду:** аудиторам ЗАПРЕЩЕНО править код, миграции, конфиги, запускать `migrate:fresh` на dev БД или вызывать платные LLM API. Разрешено запускать только read-only проверки, изолированные CI-тесты и писать итоговый отчёт `execution/FINAL-AUDIT-REPORT.md`.
2. Запусти **2 параллельные независимые read-only сессии** через `python3 ToDo/11.modular-packages-refactoring/execution/supervisor.py run-worker` (в фоне, `--stage audit --model gemini-4-neon-high --effort high --mode plan --add-dir /home/vostrikov/projects/packages --timeout 2400s`):

### Аудитор 1 (`audit-packages` — Оси 1 и 2: Контракты, DAG, Packman, Автономность, Утечки)
- **Ось 1 — Контракты `05`, DAG и Packman 16 Gates:**
  - `proxyma-core v1.1.0`: все 11 методов (`CatalogQueries` ×7, `DiagnosticsQueries::inspectRoutesHealth` без `assertOutsideTransaction()` + `LazyDiagnosticsQueries`, `AttemptProofQueries` ×3) + `php-api.json`.
  - `agenthub` API v1.1: `agenthub_job_request.v1.schema.json`, `agenthub_catalog.v1.schema.json` (`api_version`), плоский `manifest.v1.schema.json`, `BwrapProfile::Validator`, `0009` expand-only.
  - `controllm` & `browsehub`: точные Plugin IDs, Error Prefixes, Packman-слоты, `ServiceProvider <= 80L`, `vendor/bin/packman gate` (16/16), `phpstan level: max`, `php-api --check`, `error-codes --check`, `config-schema --check`, 0 импортов `#[Internal] Proxyma\*` в мостах, 0 циклов в `composer.json` и `Cargo.toml`.
- **Ось 2 — Автономность Zero-Peer и Domain Leak Ban:**
  - `agenthub`: `cargo build/test -p agenthub-server --no-default-features`, `cargo tree` гейты `01` §7.3, `scripts/check-domain-leaks.sh`, Docker `runtime-core` без `python3`/`jq`/`poppler-utils` + `agenthub-preflight --host-only`.
  - `controllm`: `controllm-core` тесты и `ZeroBindingBootTest` БЕЗ `proxyma-core` и `filament`; Domain Leak Ban = 0.
  - `browsehub` (публичный!): `browsehub-core` тесты БЕЗ `proxyma-core`; `cargo test --workspace`, `cargo clippy -- -D warnings`, `cargo check --target x86_64-pc-windows-gnu`, `node --test`, `make leak-gate` (+ самотест `tests/leak-gate/positive.txt`), `git grep std::env::var` = 0 вне `env.rs`, 0 `.pem`/`.crx`/секретов в истории и дереве.

### Аудитор 2 (`audit-runtime` — Оси 3 и 4: БД, FinOps, Конкурентность, Интеграция `agelto`, Безопасность, `ToDo/3,8,9,10`)
- **Ось 3 — БД, Schema Parity, FinOps и Конкурентность:**
  - `controllm`: PG17 `schema-parity` (fresh vs adopted `llm_*`), 16-колоночный whitelist `llm_provider_calls`, `llm_financial_actions` безусловный append-only, `prc_analysis_llm_identity_guard()`, `llm_call_scopes` pruning + паритет, кастомный `TablePrefix` (`cllm_`), FinOps S-1..S-7 & I-1..I-6, golden-паритет `routing-golden.v1.json`.
  - `browsehub`: PG17 `schema-parity` (fresh vs adopted `bh_*`), `UNIQUE (consumer_key, idempotency_key)`, `prc_browsehub_task_links` (`uploaded_blob_id ON DELETE SET NULL`, `is_active = false` на `onConsumed` и `onFailed`), все 8 PG17 тестов гонок `03` §6 п.6, `FOR UPDATE OF t SKIP LOCKED`, `lockBeforeTask` на всех путях.
  - `agelto`: `SchemaInventory`, `schema-inventory.json`, `docs/dev/process-schema.md`, `test_schema_inventory.py`.
- **Ось 4 — Интеграция `agelto`, Безопасность и `ToDo/3,8,9,10`:**
  - 10-файловый вендоринг: `make vendor:check`, `bash docker/tests/vendor-contract.sh`, `bash docker/tests/ci-contract.sh`, `php artisan doctor`, приватность `controllm`/`proxyma`/`agenthub` и чистота публичного `browsehub`.
  - Безопасность: Nginx `agelto.conf` (`^~ /api/browsehub/v1/centrifugo/` -> 404, regex `/upload` 260m, `/api/browsehub/v1/` без `^~`), `default.conf`, `bwrap` `XDG_CONFIG_HOME` guard & `.skills`/`validator_config.json` deny-list, `ChallengeProfile` ReDoS/SSRF/conformance векторы (Rust+JS+PHP), `DesktopTaskError` нейтральные коды.
  - Сквозное качество: `make core-quality`, `make core-manifest-sync`, архитектурные тесты (`CoreKnowsNoDocumentTypeTest`, `AiCutoverTest`, `DomainLayoutTest`, `ProcessCoreArchTest`), совместимость с `ToDo/3`, `ToDo/8` (Layer 1 + Layer 2 Overlay), `ToDo/9`, `ToDo/10`.

## Консолидация и итог
1. Собери отчёты обоих аудиторов (из их логов `$AGELTO_SUPERVISOR_STATE_DIR/logs/`), запиши сводный отчёт в `ToDo/11.modular-packages-refactoring/execution/FINAL-AUDIT-REPORT.md` с таблицей `[PASS | FAIL | WARN]` по каждой проверке и точным списком дефектов (если есть) с привязкой к `file:line`.
2. Обнови `ToDo/11.modular-packages-refactoring/execution/STATE.md` (строка `5B`).
3. Выдай пользователю краткий вердикт (≤ 10 строк): **`ACCEPTED`** или **`BLOCKED`** с точным списком обязательных фиксов.
```