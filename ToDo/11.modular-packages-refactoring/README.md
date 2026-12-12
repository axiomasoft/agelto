# Модульная декомпозиция экосистемы Agelto: мастер-карта и механический план рефакторинга

## 1. Контекст и цель рефакторинга

Инфраструктурные подсистемы `agelto` выросли в самостоятельные переиспользуемые продукты, но остаются частично сцеплёнными с доменом госзакупок (ЕИС, 44-ФЗ/223-ФЗ, строительные сметы, Гранд-Смета `.gsfx`, ГГЭ). Цель рефакторинга — получить **4 автономных переиспользуемых пакета/сервиса** (`proxyma`, `agenthub`, `controllm`, `browsehub`) и **1 тонкое прикладное приложение `agelto`** со строго ациклическим графом зависимостей (DAG), нулевой утечкой доменной терминологии в ядра и **механической воспроизводимостью** каждого шага переноса.

Все планы ниже основаны на полном фактологическом аудите кодовой базы:
- `/home/vostrikov/projects/packages/packman` (`3b43269`) и `/home/vostrikov/projects/packages/proxyma` (`9daa56a`) — канонический стандарт Axiomasoft.
- `/home/vostrikov/projects/packages/agenthub` (`fe673f1` + локальный `docker-compose.local.yml`) + `agelto/tools/doc-kit`.
- `agelto` домен `Llm` (183 файла ядра, 63 Filament-файла, 19 таблиц `llm_*`, 157 тестов, 240 внешних потребителей).
- `agelto` подсистема `tools/desktop-worker` (50 файлов Rust/MV3/packaging, 5 таблиц `prc_desktop_*`, 19 внешних потребителей).

---

## 2. Философия экосистемы: «Компактное ядро + конструктор процессов / Capability Packs»

Каждый пакет строится по единой модели `axiomasoft/proxyma` + `axiomasoft/packman*`:
1. **Компактное строгое ядро инвариантов** — неизменяемые гарантии безопасности, транзакционности, изоляции и учёта:
   - `proxyma`: admission/GCRA/health-машины, `OutboundExecutor`, `PhysicalHttpTransport`, `SecretResolver`.
   - `agenthub`: мульти-тенантный шлюз CLI-агентов, лизы `account_leases`, PAMWS, `bubblewrap`/cgroup-песочница, `ValidationRepairExecutor`.
   - `controllm`: каталог провайдеров/моделей/аккаунтов/целей (`llm_*`), immutable Request/Call/Budget Ledger, честный учёт `subscription_quota` (`— (подписка)`) vs `metered_api`, запрет `free_noncommercial`, `SmartTargetResolver`, async-трекер, строгие JSON-схемы и `PromptComposer`.
   - `browsehub`: кроссплатформенный Rust-супервизор профилей (`yandex_mv3`, `chromium_cdp`), локальный per-profile proxy-forwarder с `Zeroizing`, RAM-only Session-Broker (CHIPS cookies), конфигурируемый `ChallengeDetector`, очередь задач и потоковая/S3-multipart загрузка.
2. **Подключаемые блоки и конструктор расширений без форка ядра**:
   - В **`agenthub`**: официальный подключаемый блок **`document-analysis`** (песочница анализа документов: Docker target `runtime-document-analysis` с `python3`, `jq`, `poppler-utils`, `agenthub-doc-kit`, generic ingest + опциональный `docling-ocr` + скилл `workspace-document-tools`) и 4 ортогональные точки расширения для любого хоста (`zip_profiles`, RO `capability_packs`, `extra_skills`, `external_command` валидаторы).
   - В **`controllm`** и **`browsehub`**: 3-пакетные монорепозитории (`core` + `filament` + опциональный `proxyma-bridge`), 16 автоматических гейтов `packman gate`, `ServiceProvider <= 80` строк, `Packman\Plugins` слоты (`TargetEligibilityRule`, `ProviderDriver`, `TaskLeaseGate`, `TaskLifecycleObserver`, `ProxyProvider`, `ArtifactStorage`), настраиваемый `TablePrefix`, `SubjectNode`/`SubjectChain` (`packman-panels`), версионируемые `jsonb`-атрибуты и внешние таблицы-связки хоста (без кросс-пакетных SQL FK).

---

## 3. Целевая карта экосистемы и граф зависимостей (строгий DAG)

| Слой / Репозиторий | Пакеты / Артефакты | Таблицы (дефолт) | Независимость (Zero-Peer) |
| :--- | :--- | :--- | :--- |
| **1. `proxyma`** *(есть, нужен минор `v1.1.0`)* | `axiomasoft/proxyma-core`<br>`axiomasoft/proxyma-filament` | `pxm_*` (31 табл.) | Зависит только от `packman*` и `illuminate/*`. |
| **2. `agenthub`** *(репозиторий есть)* | `agenthub-{core,db,sandbox,auth,ingest,runners,server}`<br>`agenthub-pack-document-analysis` + `agenthub-doc-kit` (9 crates)<br>Docker: `runtime-core` / `runtime-document-analysis` | Собственная PG БД | Автономный Rust-сервис; `runtime-core` собирается и проходит `preflight` с `--no-default-features` без `python3`/документов/смет. |
| **3. `controllm`** *(новый монорепо)* | `axiomasoft/controllm-core`<br>`axiomasoft/controllm-filament`<br>`axiomasoft/controllm-proxyma-bridge` | `llm_*` (17 табл., настраиваемый `TablePrefix`) | `controllm-core` работает standalone (`DirectHttpTransport` + `DirectSendGate`) **без `proxyma-core`**, **без `filament`** и **без `agenthub`**. |
| **4. `browsehub`** *(новый монорепо)* | Rust `browsehub-core` + `browsehub-worker` + MV3 ext<br>`axiomasoft/browsehub-core`<br>`axiomasoft/browsehub-filament`<br>`axiomasoft/browsehub-proxyma-bridge` | `bh_*` (4 табл., настраиваемый `TablePrefix`) | `browsehub-core` и Rust-воркер работают standalone (`DirectProxyProvider` / `StaticConfigProxyProvider` + `FlysystemArtifactStorage`) **без `proxyma-core`**. |
| **5. `agelto`** *(тонкое приложение)* | Домен закупок/ЕИС/смет, `Process Core`, `tools/estimates-kit`, `resources/*/ai/`, адаптеры и 3 хост-провайдера | `prc_*`, `ref_*`, `org_*` + `llm_parsing_dictionaries*` | Единственная точка сборки всех 4 слоёв + внешних таблиц-связок (`prc_proxyma_target_links`, `prc_analysis_llm_requests`, `prc_analysis_document_results`, `prc_browsehub_task_links`). |

```mermaid
flowchart TD
    AG["5. agelto<br/>(Procurement, Platforms/Eis, Process Core,<br/>tools/estimates-kit, prompts/skills, Filament UI)"]

    subgraph Bridges["Опциональные мосты (живут в монорепо controllm / browsehub)"]
        B_CP["axiomasoft/controllm-proxyma-bridge"]
        B_BP["axiomasoft/browsehub-proxyma-bridge"]
        B_AH["agelto/docker/agenthub/agenthub.agelto.toml<br/>+ pack: agelto-estimates-kit"]
    end

    subgraph CorePkgs["1–4. Автономные пакеты и сервисы"]
        direction LR
        PXM["1. proxyma v1.1<br/>proxyma-core + filament"]
        CTL["3. controllm<br/>controllm-core + filament"]
        BHB["4. browsehub<br/>worker (Rust+MV3) + core + filament"]
        AH["2. agenthub<br/>agenthub-core + pack: document-analysis"]
    end

    PKM["axiomasoft/packman* (16 gates, schema, plugins, panels, filament)"]

    AG --> PXM
    AG --> CTL
    AG --> BHB
    AG --> B_CP
    AG --> B_BP
    AG --> B_AH

    B_CP --> CTL
    B_CP --> PXM

    B_BP --> BHB
    B_BP --> PXM

    B_AH -. "конфиг zip_profiles + RO tool pack + skills;<br/>tools/estimates-kit: cargo git-dep agenthub-doc-kit" .-> AH
    CTL -. "HTTP API v1.1 (опциональный драйвер)" .-> AH

    PXM --> PKM
    CTL --> PKM
    BHB --> PKM
```

---

## 4. Решения по всем открытым вопросам Фазы 0 (зафиксированы по результатам аудита)

| Вопрос из черновиков | Принятое решение (подтверждено кодом) |
| :--- | :--- |
| **1. Имена новых репозиториев и пакетов** | **`controllm`** (`axiomasoft/controllm-{core,filament,proxyma-bridge}`, PSR-4 `ControLlm\`, префикс БД `llm_`) и **`browsehub`** (`browsehub-worker` + `axiomasoft/browsehub-{core,filament,proxyma-bridge}`, PSR-4 `BrowseHub\`, префикс БД `bh_`). |
| **2. Где живут мосты к `proxyma`** | Внутри монорепозиториев `controllm/packages/proxyma-bridge` и `browsehub/packages/proxyma-bridge` как отдельные Composer-пакеты — минимум репозиториев при 100% автономности `*-core` (Zero-Peer). |
| **3. Судьба `llm_parsing_dictionaries*`** | **Остаются в `agelto`:** 4 из 5 `KINDS` обслуживают 6 детерминированных сметных Excel-сервисов + `SafeRegex` + `resources/estimates/ai/dictionaries/*.json`. В `controllm-core` вводится лёгкий SPI `PromptContextProvider`. |
| **4. Судьба `llm_provider_call_states`** | Эволюционирует в **`llm_call_scopes`** (`spend_scope_key text` + `provider_state jsonb`) в `controllm-core`, что убирает raw SQL из `RequestRepository` и `AccountSpendWindowReader` к `prc_analysis_runs`/`prc_analysis_llm_requests`. Формат ключа `'doc_ver:<bigint>'`, lock-строка — только `SpendScopeLockKey::for()`. |
| **5. `llm_routing_policies` (`document_type`, `min_pages`...)** | В `controllm-core`: `document_type -> scope_key`, `min_pages`/`max_pages`/`requires_raw_pdf_vision` переносятся в `criteria jsonb` (+ `revision bigint`) в одной транзакционной adoption-миграции `agelto` **`2026_12_11_235900_adopt_controllm_schema.php`** (строго раньше пакетных `2026_12_12_*`, необратима, деплой stop-the-world). |
| **6. Где живёт AgentHub-драйвер** | Встроенный опциональный драйвер в `controllm-core` (подключаемый через `ProviderDriverRegistry` и конфиг `controllm.agenthub.enabled`), общается по HTTP API `v1.1` без compile-time связи с Rust. |
| **7. Судьба `prc_desktop_captures`, `html_card.rs`, `browser.rs`, `card.mjs`, `popup.*`** | **Полностью удаляются** (не переносятся в `browsehub`): аудит подтвердил 0 читателей `prc_desktop_captures` во всём `agelto` (100% write-only legacy). |
| **8. Нужен ли `proxyma-core v1.1.0` для `browsehub` и `controllm`** | **Да, обязателен:** добавляются **11 публичных методов в 3 контрактах** (`CatalogQueries` × 7 включая batch `routesForEndpoints`, `DiagnosticsQueries::inspectRoutesHealth` без `assertOutsideTransaction()` + `LazyDiagnosticsQueries`, и новый `AttemptProofQueries` × 3 для `controllm-proxyma-bridge`) + реентрантный `CatalogAuthRunner` в `agelto` (0 импортов `#[Internal] PackageSchema`!). |
| **9. Судьба `SmetaValidator` и `tools/doc-kit` в `agenthub`** | `SmetaValidator`/`SmetaGuardrail`/`gge_xml`/`EstimateSection` удаляются из `agenthub`. `tools/doc-kit` делится: универсальный `agenthub-doc-kit` (`excel-dump`, `pdf-extract`, generic `inspect`/`prepare-reference`) уходит в официальный pack `document-analysis`, а `tools/estimates-kit` (`validate-estimate` на `rust_decimal`, сметные шаблоны/маркеры) остаётся в `agelto` и может подключаться в `agenthub` как RO tool pack / `external_command` валидатор в `bwrap --unshare-net`. |
| **10. Состояние рабочего дерева `agenthub`** | Коммит `fe673f1` уже в `main` (включает 20 файлов); в рабочем дереве остался только `?? docker-compose.local.yml`. Единый cleanup **`PR 0.1`** откатывает доменные куски (`magic.rs`/`worker.rs`/`SKILL.md`), добавляет `XDG_CONFIG_HOME` guard, чистит `grok.rs` и добавляет `.gitignore` (`python3` в `Dockerfile` остаётся до PR 1.4). |
| **11. Стратегия деплоя по пакетам** | `agenthub`: релиз ≥ PR 1.4 одним окном с `agelto` PR 1.5, клиент — feature detection `api_version >= "1.1"`; `proxyma`: аддитивный минор; `controllm`: **stop-the-world** (drain -> migrate -> проверки, откат = релиз + `pg_restore`); `browsehub`: сервер впереди клиентов, `LegacyDesktopV1CompatibilityController` + dual-namespace Centrifugo до PR 5.1. |

---

## 5. Навигация по документам плана

| Файл | Назначение |
| :--- | :--- |
| **[05-cross-package-contracts.md](./05-cross-package-contracts.md)** | Единый источник правды по всем межпакетным контрактам (`agenthub` v1.1, `controllm <-> proxyma` SPI, `proxyma v1.1 <-> browsehub` SPI, `browsehub` HTTP/Centrifugo v1, реестр Packman-слотов и префиксов) + сводные реестры §7: коды ошибок, порядок миграций, FK хост->пакет, инварианты сверки. |
| **[01-agenthub-capability-packs.md](./01-agenthub-capability-packs.md)** | Полная структура `/home/vostrikov/projects/packages/agenthub`, cleanup PR 0.1 после `fe673f1`, песочница `document-analysis`, разделение `tools/doc-kit`, multi-target `Dockerfile`, миграции `0009` (expand) / `0010` (v1.2), PR 1.1–1.4, точные Rust-сигнатуры и CI-гейты. |
| **[02-controllm-package.md](./02-controllm-package.md)** | Полная структура `/home/vostrikov/projects/packages/controllm` (`core`, `filament`, `proxyma-bridge`), пофайловая таблица на 183+63 файла, DDL 17 таблиц `llm_*`, adoption `2026_12_11_235900` без `migrate:fresh`, декомпозиция `SmartTargetResolver` и FinOps CI-гейты. |
| **[03-browsehub-package.md](./03-browsehub-package.md)** | Полная структура `/home/vostrikov/projects/packages/browsehub` (Rust + MV3 + packaging + 3 PHP-пакета), пофайловая таблица + точные 19 потребителей, DDL 4 таблиц `bh_*` + `prc_browsehub_task_links`, adoption `2026_12_11_235910`, `ChallengeProfile`, rollout `.crx` и CI-гейты. |
| **[04-agelto-integration-and-execution-plan.md](./04-agelto-integration-and-execution-plan.md)** | Целевая структура `agelto`, матрица расширения таблиц без форка ядер, 10-файловый чеклист вендоринга (+ архивация старого `controllm` в ветку `old`), переключение 240 LLM + 19 BrowseHub потребителей, Nginx/Centrifugo/SchemaInventory, пошаговый порядок PR-ов (Фазы 0–5), матрица отката и совместимость с `ToDo/3`, `8`, `9`, `10`. |
| **[06-execution-workflow-neon-hydrogen.md](./06-execution-workflow-neon-hydrogen.md)** | Оркестрация исполнения **Neon (руководитель + независимый ревьюер) + Hydrogen (основной исполнитель)**: разбиение на сессии/волны, архивация `controllm` -> `old`, протокол перекрёстной проверки после каждой фазы и финальный аудит. |
| **[opus/README.md](./opus/README.md)** | Промпты ревью плана на Opus 5.5 (Design Freeze v2 выполнен — статус GO). |

---

## 6. Статус финального сквозного ревью (Design Freeze v2, 2026-12-11)

**Вердикт: GO — готово к механическому исполнению** при соблюдении гейтов из [04 §5](./04-agelto-integration-and-execution-plan.md). Контракты сведены в [05](./05-cross-package-contracts.md) (включая предложения ревьюеров `01` Прил. A, `02`, `03`); имена, сигнатуры, Plugin IDs, коды ошибок, число методов `proxyma-core v1.1.0` (11) и порядок миграций сверены по [05 §7.4](./05-cross-package-contracts.md).

**Оставшиеся операционные риски (все документационные пункты 1, 3, 4 и `billing_tier` закрыты в Design Freeze v2.1, 2026-12-11):**
| # | Риск / Предусловие | Статус / Митигация |
| :---: | :--- | :--- |
| 1 | `axiomasoft/controllm` содержит старый код `10adc045` на `main`; `axiomasoft/browsehub` осознанно публичный (`isPrivate: false`) | Перед стартом Фазы 3: `controllm` `main` заархивировать в ветку `old` (без force-push). Перед каждым `git push` в публичный `browsehub`: обязательный `make leak-gate` = 0 и 0 секретов/артефактов (`.pem`/`.crx`) |
| 2 | 2 литерала с prod: `md5(pg_get_functiondef('llm_request_identity_guard()'::regprocedure))` и `indexdef` `llm_routing_policies` (`billing_tier` уже проверена — `llm_accounts.billing_tier`) | шаг «Подготовка PR 3.3» в `04` §5 (на старом коде, до merge PR 3.3) |
| 3 | `tools/estimates-kit` тянет приватный `agenthub` (`agenthub-doc-kit`) cargo git-зависимостью — сборке `agelto` нужен RO-доступ к `agenthub` | в PR 1.5: пин `rev` в `Cargo.lock` + RO deploy-ключ / `cargo vendor`; проверка `cargo build --locked` в CI `agelto` |
| 4 | Новые миграции `agelto`, созданные до PR 3.3/4.3 с поздней датой, могут ссылаться на старые имена и сломать fresh-установку | правило [05 §7.2](./05-cross-package-contracts.md) + fresh `migrate` и `schema-parity` в Gate 3B / Gate 4B |
