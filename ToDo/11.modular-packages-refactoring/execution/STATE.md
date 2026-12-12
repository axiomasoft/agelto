# Execution State Ledger — Модульный рефакторинг экосистемы Agelto

Этот файл ведёт **оркестратор Neon** после каждого закрытого PR и гейта. Каждая новая сессия `/swarm` читает его первым действием, чтобы продолжать строго с актуальной точки без потери контекста.

---

## 1. Базовый снимок репозиториев (Pre-Execution Snapshot, 2026-12-11)

| Репозиторий | Локальный путь | GitHub Remote (HTTPS) | Текущее состояние |
| :--- | :--- | :--- | :--- |
| **`packman`** | `/home/vostrikov/projects/packages/packman` | `https://github.com/axiomasoft/packman.git` | `3b43269` (чисто, read-only эталон) |
| **`proxyma`** | `/home/vostrikov/projects/packages/proxyma` | `https://github.com/axiomasoft/proxyma.git` | `9daa56a` (`v1.0.0`, нужен `v1.1.0` в Фазе 2) |
| **`agenthub`** | `/home/vostrikov/projects/packages/agenthub` | `https://github.com/axiomasoft/agenthub.git` | `fe673f1` (`main`; untracked только `docker-compose.local.yml`) |
| **`controllm`** | `/home/vostrikov/projects/packages/controllm` *(не клонирован)* | `https://github.com/axiomasoft/controllm.git` (`isPrivate: true`) | На GitHub старый коммит `10adc045` (`0.1.0`) -> **заархивировать в ветку `old` перед PR 3.1!** |
| **`browsehub`** | `/home/vostrikov/projects/packages/browsehub` *(не клонирован)* | `https://github.com/axiomasoft/browsehub.git` (`isPrivate: false` — публичный осознанно) | Пустой -> клонировать перед PR 4.1; строгий `make leak-gate` до каждого push! |
| **`agelto`** | `/home/vostrikov/projects/agelto/agelto` | origin `agelto` | Design Freeze v2.1 готов (`ToDo/11.modular-packages-refactoring/`) |

---

## 2. Статус фаз, Work-Packets и гейтов

| Фаза | PR / WP | Репо | Статус | Commit / Tag | Hard Gate | Neon Cross-Review |
| :--- | :--- | :--- | :---: | :---: | :---: | :---: |
| **Pre** | Архивация `controllm` (`10adc045` -> `old`) | `controllm` | `DONE` | `3eba4e6` | `old` pushed | — |
| **Pre** | Клонирование `browsehub` (публичный; leak-gate до push) | `browsehub` | `DONE` | empty `main` | cloned | — |
| **0** | `PR 0.1` (`WP-0.1`, cleanup после `fe673f1`) | `agenthub` | `DONE` | `1b765d4` | `PASS` | `PASS` (`neon-medium`/`low`) |
| **1** | `PR 1.1` (`WP-1.1`, core+sandbox+0009) | `agenthub` | `DONE` | `bfa2b24` | `PASS` | `PASS` (`neon-medium`/`low`) |
| **1** | `PR 1.2` (`WP-1.2`, ingest+pack crate) | `agenthub` | `DONE` | `62fb3dd` | `PASS` | `PASS` (`neon-medium`/`low`) |
| **1** | `PR 1.3` (`WP-1.3`, runners+API v1.1) | `agenthub` | `DONE` | `68ca0a5` | `PASS` | `PASS` (`neon-medium`/`low`) |
| **1** | `PR 1.4` (`WP-1.4`, doc-kit+Docker+CI, `v1.1.0`) | `agenthub` | `DONE` | `deac741` / `v1.1.0` | `PASS` | `PASS` (`neon-medium`/`low`) |
| **1** | `PR 1.5` (`WP-1.5`, skills+estimates-kit+toml) | `agelto` | `DONE` | `c8c66ae` | `cargo --locked` OK | — |
| **2** | `PR 2.1` (+`2.2`) (`WP-2.1`, 11 методов, `v1.1.0`) | `proxyma` | `DONE` | `9eef757` / `v1.1.0` | `PASS` (PG17 658/658, gate 16/16) | `PASS` (`neon-medium`) |
| **2** | `PR 2.3` (`WP-2.3`, pin `proxyma 1.1.0`) | `agelto` | `DONE` | `76bd02a` | `vendor-sync` OK | — |
| **3** | `PR 3.1` (`WP-3.1a/b/c`, `controllm-core`) | `controllm` | `DONE` | `9f1ae4b` | `PASS` (PG17 14/14, gate 16/16) | `PASS` (`neon-high`/`low`) |
| **3** | `PR 3.2` (`WP-3.2`, `filament`+`proxyma-bridge`, `v1.0.0`) | `controllm` | `DONE` | `601d25a` / `v1.0.0` | `PASS` (PG17 14/14, gate 16/16) | `PASS` (`neon-high`/`low`) |
| **3** | `PR 3.3` (`WP-3.3a/b`, adoption+240 consumers) | `agelto` | `DONE` | `6471d991` | `PASS` (phpstan 0, schema-parity 17, 7 arch suites) | `PASS` (`neon-high`/`low`) |
| **4** | `PR 4.0` (`WP-4.0`, golden `LegacyDesktopV1ContractTest`) | `agelto` | `DONE` | `89f66b6` | `php -l` OK (PG17 w/ PR 3.3) | — |
| **4** | `PR 4.1` (`WP-4.1a/b`, Rust worker+MV3+packaging) | `browsehub` | `DONE` | `fe8b74c` | `PASS` (cargo 56/56, node 15/15, leak-gate 0) | `PASS` (`neon-high`/`low`) |
| **4** | `PR 4.2` (`WP-4.2`, PHP core+filament+bridge, `v1.0.0`) | `browsehub` | `DONE` | `96949df` / `v1.0.0` | `PASS` (PG17 15/15, gate 16/16, leak-gate 0) | `PASS` (`neon-high`/`low`) |
| **4** | `PR 4.3` (`WP-4.3a/b`, adoption+19 consumers+Nginx+Centrifugo) | `agelto` | `DONE` | `b81b3ccd` | `PASS` (phpstan 0, pint 19/19, unit arch 37/37) | `PASS` (`neon-high`/`low`) |
| **4** | `PR 4.4` (`WP-4.4`, rollout `.crx 1.3.0` + воркстанции) | ops/`agelto` | `PENDING` | — | — | — |
| **5** | `PR 5.1` (`WP-5.1`, удаление legacy compat/таблиц) | `agelto` | `PENDING` | — | — | — |
| **5** | `PR 5.2` (`WP-5.2`, регрессия `ToDo/3,8,9,10`) | `agelto` | `PENDING` | — | — | — |
| **5B** | Финальный 4-осевой Neon Cross-Audit (`FINAL-AUDIT-REPORT.md`) | all 6 repos | `DONE` | `FINAL-AUDIT-REPORT.md` | Axis1/2=`WARN`, Axis3/4=`FAIL` (pre-deploy fixes listed) | `gemini-4-neon-high` (2×2) |
| **5C** | Dev DB cutover, сидеры, закрытие 4 pre-deploy находок, вынос AgentHub из `controllm` (`v1.1.0`) | `controllm` + `agelto` | `DONE` | `controllm` `340e708` (`v1.1.0`) / `agelto` `main` | `PASS` (gate 16/16, PG17 14/14, phpstan 0, pint, schema-parity 21/21, golden 4200/4200, ci-contract) | — |

---

## 3. Зафиксированные значения для PR 3.3 (заполняется на шаге «Подготовка PR 3.3»)

- `md5(pg_get_functiondef('llm_request_identity_guard()'::regprocedure))`: `7b5d1dc6b74eefdcc0bababaa9c25722` *(снято с dev/test БД в WP-3.3a — перепроверить против prod перед деплоем!)*
- `pg_indexes.indexdef` для `llm_routing_policies`: `CREATE INDEX llm_routing_policies_lookup_idx ON public.llm_routing_policies USING btree (document_type, purpose, complexity_tier, is_active, priority)` *(перепроверить против prod перед деплоем!)*
- Путь к дампу БД перед PR 3.3 / PR 4.3 (dev БД `agelto`, in-place cutover): `storage/app/backups/pre-modular-cutover-20261212-0816.dump` (1.4 GB, `pg_dump -Fc`, 0 потерянных строк; снимки в `pre-modular-counts.txt` и `post-modular-counts.txt`)
- RO deploy-ключи настроены: `github-controllm` (`[ ]`), `github-agenthub` (`[ ]`) *(для публичного `browsehub` deploy-ключ пока не требуется)*

---

## 4. Журнал решений и блокеров
- `proxyma v1.1.0` (`9eef757`): тег `v1.1.0` и ветка `release/v1.1.0` запушены на GitHub; `origin/main` ушёл вперёд на 2 коммита (`8ce5de3`, `01bf0db`) — не делали `--force`, смержить через PR.
- `agenthub v1.1.0` (`deac741`), `controllm v1.0.0` (`601d25a`, старый `10adc045` сохранён в ветке `old`), публичный `browsehub v1.0.0` (`96949df`, `make leak-gate` = 0) — теги и `main` запушены на GitHub.
- `agelto` (`main`): выполнены `PR 1.5`, `PR 2.3`, `PR 4.0`, `PR 3.3`, `PR 4.3`, а также dev DB in-place cutover (0 потерь), идемпотентные сидеры (`BrowseHubProfilesSeeder`, `LlmWorkspaceAccountsSeeder`), закрытие 4 pre-deploy находок из `FINAL-AUDIT-REPORT.md` (`ci.yml:262`, `timestamp(0)/(6)` drift + `ModularSchemaParityTest`, `RoutingGoldenParityTest` 4200/4200, `PipelineRunStateRepository::pruneExpired` + `extra_skills_enabled = false`) и перенос моста `AgentHub` из `controllm v1.1.0` (`340e708`, `git grep -i agenthub` = 0) в `app/Services/Procurement/ControLlm/AgentHub/`.
- **Остановка перед ops/prod-этапами:** `PR 4.4` (rollout станций), `PR 5.1` (удаление legacy после 24ч `legacy_v1 = 0`) и `PR 5.2` (финальная регрессия после `PR 5.1`) оставлены для оператора; перед prod-деплоем `agelto` сверить 2 SQL-литерала из §3 против prod БД.
