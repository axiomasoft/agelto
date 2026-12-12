# 05. Сквозные межпакетные контракты (Single Source of Truth — Phase 0 Design Freeze)

Этот документ фиксирует **единственный источник правды** по всем границам между пакетами экосистемы (`proxyma`, `agenthub`, `controllm`, `browsehub`, `agelto`). Любое изменение wire-схемы, PHP SPI-контракта, Rust-протокола, Packman-слота или префикса БД сначала фиксируется здесь и только затем реализуется по обе стороны границы.

> **Ревизия: Design Freeze v2 (финальное сквозное ревью, 2026-12-11).** Сведены diff-предложения ревьюеров `01` (Приложение A), `02` и `03`. При расхождении деталей реализации нормативны разделы пакетных планов: `01` §4.3–4.5, `02` §4.3–5.5, `03` §4.4, §5, §7; этот документ — нормативен для **имён, сигнатур, wire-форматов, кодов ошибок и порядка миграций** (сводные реестры — §7). JSON-примеры §2.1/§2.2 копируются в `agenthub/config/schemas/examples/` (CI `agenthub` не читает файлы `agelto`).

---

## 1. Единый реестр идентификаторов экосистемы

| Пакет / Репозиторий | Composer / Cargo пакеты | PSR-4 / Rust crate | Packman Plugin ID | Error Prefix | Префикс БД (дефолт) |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`packman`** (`/home/vostrikov/projects/packages/packman`) | `axiomasoft/packman{,-schema,-plugins,-panels,-filament,-testkit,-devtools}` | `Packman\*` | `axiomasoft.packman` | `packman` | `mod_` *(только `packman-modules`)* |
| **`proxyma`** (`/home/vostrikov/projects/packages/proxyma`) | `axiomasoft/proxyma-core` (`v1.1.0`)<br>`axiomasoft/proxyma-filament` | `Proxyma\`<br>`Proxyma\Filament\` | `axiomasoft.proxyma` | `proxyma` | `pxm_` |
| **`agenthub`** (`/home/vostrikov/projects/packages/agenthub`) | `agenthub-{core,db,sandbox,auth,ingest,runners,server}`<br>`agenthub-pack-document-analysis`<br>`agenthub-doc-kit` | Rust workspace (9 crates) | *(автономный сервис)* | HTTP `v1` codes | *(собственная БД PostgreSQL)* |
| **`controllm`** (`/home/vostrikov/projects/packages/controllm`) | `axiomasoft/controllm-core`<br>`axiomasoft/controllm-filament`<br>`axiomasoft/controllm-proxyma-bridge` | `ControLlm\`<br>`ControLlm\Filament\`<br>`ControLlm\ProxymaBridge\` | `axiomasoft.controllm`<br>`axiomasoft.controllm-proxyma` | `controllm` | `llm_` *(настраивается через `TablePrefix`, сохраняет совместимость с live БД `agelto`)* |
| **`browsehub`** (`/home/vostrikov/projects/packages/browsehub`) | `browsehub-core`, `browsehub-worker` (Rust)<br>`axiomasoft/browsehub-core`<br>`axiomasoft/browsehub-filament`<br>`axiomasoft/browsehub-proxyma-bridge` | Rust (2 crates) + MV3<br>`BrowseHub\`<br>`BrowseHub\Filament\`<br>`BrowseHub\ProxymaBridge\` | `axiomasoft.browsehub`<br>`axiomasoft.browsehub-proxyma` | `browsehub` | `bh_` |
| **`agelto`** (`/home/vostrikov/projects/agelto/agelto`) | `agelto/agelto` + `tools/estimates-kit` | `App\` | `agelto.proxyma`<br>`agelto.controllm`<br>`agelto.browsehub` | *(хост)* | `prc_`, `ref_`, `org_` |

### Обязательные правила Packman (проверено по `packman` `3b43269` и `proxyma` `9daa56a`)
1. `ServiceProvider` пакета обязан быть `<= 80` строк (`provider_max_lines: 80`), использовать `Packman\Foundation\RegistersPackageRegistrars`, не делать I/O в `register()` и **не** вызывать `$this->loadMigrationsFrom()` автоматически. Пакетные миграции подключает **хост** явно (`App\Providers\ControLlmServiceProvider::boot()` -> `$this->loadMigrationsFrom(ControLlmSchemaSets::migrationsPath())`, аналогично `BrowseHubServiceProvider`), **без** `vendor:publish` (publish перештамповывает даты и ломает порядок §7.2).
2. `TablePrefix` проверяется регуляркой `/\A[a-z][a-z0-9]{1,6}_\z/` (`pxm_`, `llm_`, `bh_` — все валидны).
3. Межпакетные связи в БД строятся **без SQL Foreign Key из пакета на чужие таблицы** (`PackmanMigration::ref()` или непрозрачный `uuid` + внешняя таблица-связка на стороне хоста; канон — `prc_proxyma_target_links`). FK **хост -> пакет** допустим только на ключи из §7.3 и только если `ON DELETE`-политика совместима с retention пакета (иммутабельный ledger -> `RESTRICT`; удаляемые пакетом строки -> `CASCADE`/`SET NULL` или opaque uuid без FK).
4. **Строгие 16 гейтов `vendor/bin/packman gate`:**
   - `AttributesArchitectureGate`: КАЖДЫЙ тип под `src/` обязан иметь `#[Api(since: '1.0')]`, `#[Spi(kind: ..., since: '1.0')]` или `#[Internal]`. Любые Eloquent-модели/DTO, фигурирующие в публичных `#[Api]`/`#[Spi]` сигнатурах, обязаны быть помечены `#[Api]`, а не `#[Internal]`.
   - `OwnershipGate`: проверяет `#[Internal]` **даже для внешних пакетов из `vendor/`** (`disallow_internal_cross_imports: true`). Поэтому мосты `*-proxyma-bridge` **не имеют права** импортировать `#[Internal] Proxyma\Infrastructure\Database\PackageSchema` — всё взаимодействие идёт строго через публичные контракты `proxyma-core v1.1.0`. Внутри своих монорепо прописывается `internal_ownership_groups` в `packman.json`, а для хоста `agelto` выставляется публичный `#[Api] SchemaTables::table(string $noun): string` отдельно от `#[Internal] PackageSchema`.
   - `ConfigCompositionGate`: запрещает `config()`, `env()`, `Config::*` везде в `src/`, кроме сегментов `/Config/`, `/Laravel/`, `/Console/`, `/Commands/`, `/Testing/` и `*ServiceProvider.php`. Все сервисы/репозитории получают скомпилированные readonly `*Options` DTO через DI!
   - `SchemaGate`: в `packman.json -> packages[].type` используются значения `"domain"` / `"capability"` / `"integration"` (значения `"core"` там нет; `"package-type": "core"` пишется в `composer.json -> extra.packman`).
   - `ModuleLayoutGate`: нестандартные корневые директории (`Attributes`, `Pages`, `Widgets`) обязательно декларируются в `owns` (`packman.json` и `composer.json`).
   - `PackageDocsGate`: КАЖДЫЙ sub-пакет (`core`, `filament`, `proxyma-bridge`) обязан иметь непустые `README.md`, `CHANGELOG.md`, `resources/contracts/php-api.json`, `composer.json#type="library"` и `composer.json#description`.
   - `PluginManifest`: `requires` обязан строго соответствовать `vendor.name` (`['axiomasoft.controllm', 'axiomasoft.proxyma']`, `['axiomasoft.browsehub', 'axiomasoft.proxyma']`).
5. **Уточнение `packman-panels` vs `proxyma`:** в `axiomasoft/packman-panels` определены `Panel`, `PanelBuilder`, `PanelSlot`, `PanelFormData`, `SubjectNode`, `SubjectChain`, `PanelPolicyResolver`, `PanelFormProjector`, `SubjectChainResolver`, `Contracts\Registry\PanelProvider`. Типы `PanelDefinition`, `SubjectRef`, `DefinitionRegistry`, `PolicyResolutionCache` живут внутри `Proxyma\*`, поэтому в `controllm-core` и `browsehub-core` используются реальные типы `Packman\Panels\*`.
6. Хост-приложение (`agelto`) отключает auto-discovery (`extra.laravel.dont-discover`) для всех пакетов `axiomasoft/{proxyma,controllm,browsehub}-*` и явно контролирует порядок регистрации в `App\Providers\{Proxyma,ControLlm,BrowseHub}ServiceProvider` (в `bootstrap/providers.php` строго `Proxyma -> ControLlm -> BrowseHub`; `ProxymaServiceProvider` читает только массив `config('controllm.agenthub.*')` и **не** импортирует классы `ControLlm\*` — циклической зависимости провайдеров нет).
7. FK хост->пакет допустим; PK/UNIQUE `{$p}provider_requests(logical_request_id)`, `{$p}provider_calls(physical_call_id)` и `(physical_call_id, logical_request_id)` — публичный схемный контракт `controllm` 1.x (§7.3). Таблицы пакета в `packman.json`/гейтах перечисляются **явным списком**; glob по префиксу запрещён (`llm_*` совпал бы с `llm_parsing_dictionaries*` хоста).

---

## 2. Контракт A: `controllm-core` <-> `agenthub` (HTTP API v1.1)

Обратно совместимое расширение `v1` (`POST /v1/jobs`, `POST /v1/files`, `GET /v1/catalog`, `GET /v1/jobs/{id}/{result,receipt}`, `POST /v1/webhooks`). Все новые поля опциональны. Клиент шлёт v1.1-поля **только** если `GET /v1/catalog` -> `api_version >= "1.1"` (+ `capability_packs[{id,version,enabled}]`, `validators[]`, `server_features[]`).
Deprecated (до v1.2): preset `structured-document-auditor` -> alias `structured-document-extractor` (заголовок `X-AgentHub-Deprecated-Preset`); skill `document-audit-rules` -> alias `workspace-document-tools`.

### 2.1. `POST /v1/jobs` (`agenthub_job_request.v1.schema.json` -> `v1.1`)
```json
{
  "messages": [{ "role": "user", "content": "..." }],
  "attachments": [
    { "file_id": "uuid", "role": "document" },
    { "file_id": "uuid", "role": "reference" }
  ],
  "response_format": {
    "type": "json_schema",
    "json_schema": {
      "name": "caller_defined_schema_name",
      "strict": true,
      "schema": { "...": "..." }
    }
  },
  "target": {
    "account_id": "uuid",
    "model": "grok-4.7",
    "reasoning_effort": "medium",
    "failover_policy": "none"
  },
  "execution_mode": "async",
  "preset": "structured-document-extractor",
  "max_repair_turns": 1,
  "allow_paid_fallback": false,
  "pass_through": true,
  "max_cost_usd": "1.5000",
  "previous_job_id": null,
  "session_id": null,

  "capability_packs": ["document-analysis"],
  "extra_skills": [
    {
      "name": "estimate-audit-rules",
      "content_md": "# ...",
      "sha256": "64-hex-lowercase"
    }
  ],
  "validator_config": {
    "schema_version": 1,
    "mode": "strict"
  },
  "repair_prompt_template": "Fix the listed validation diagnostics strictly using source files in /workspace."
}
```
**Инварианты безопасности v1.1:**
1. `capability_packs`: поле отсутствует -> паки пресета; `[]` -> без паков; иначе подмножество (пресет ∩ включённые в `agenthub.toml`) — иначе 422 `capability_pack_not_allowed` / `capability_pack_unavailable`. Произвольные пути/бинарники из API **запрещены**. Ось ingest (нормализаторы) — на весь сервер (`enabled_packs`), ось sandbox (монтирование) — на задачу.
2. `extra_skills`: **выключены по умолчанию** (`[jobs] extra_skills_enabled`, иначе 422 `extra_skills_disabled`); ≤ 4 на задачу, каждый ≤ 64 KiB, суммарно ≤ 256 KiB, `name` `/\A[a-z0-9][a-z0-9_-]{0,63}\z/`, не совпадает с серверными скиллами (422 `extra_skill_name_conflict`), `sha256(content_md) == sha256`; frontmatter — только `name`/`description` (`allowed-tools` и пр. -> 422 `extra_skill_invalid`). Стейджатся тем же механизмом, что preset-скиллы, + RO-копия `/workspace/.skills/<name>/SKILL.md`; `.skills` и `validator_config.json` — в deny-list `workspace.rs:inventory()` (case-insensitive, любая глубина). `agelto` поставляет `estimate-audit-rules` через `tenant-skills` (не через `extra_skills`).
3. `validator_config`: непрозрачный JSON `<= 32 KiB`, стейджится read-only в `/workspace/validator_config.json`.
4. **Кэш warm-сессий (`PresetCompiler`):** `capability_packs` (+ `pack.version`), `extra_skills[].(name, sha256)`, `validators`, канонический `validator_config` (перестановка ключей хеш не меняет), `repair_prompt_template` **обязаны** входить в расчёт `tool_policy_hash`, `session_compatibility_hash` и `effective_preset_hash`.
5. Ключ идемпотентности `POST /v1/jobs` включает `capability_packs`, `extra_skills[].(name,sha256)`, канонический `validator_config`, `repair_prompt_template`.
6. `previous_job_id`: отсутствующие v1.1-поля наследуются от предыдущей задачи, присутствующие — перекрывают.
7. `repair_prompt_template`: ровно два плейсхолдера (см. `01` §4.5); диагностики вставляются в untrusted-ограждении; stderr валидатора в промпт **не** попадает.

### 2.2. `/workspace/manifest.json` (`manifest.v1.schema.json` -> `v1.1`, нейтральная схема)
- `detected_format`: плоский unit-enum `["xlsx", "xlsb", "xls", "ods", "docx", "xml", "pdf", "csv", "txt", "md", "json", "opaque_container"]` *(в `agenthub-ingest` на 1 релиз сохраняется `#[serde(alias = "xml_gge")]`; `DetectedFormat::OpaqueContainer` — строго unit variant, без вложенного объекта!)*.
- `container_profile_id`: `string | null` — соседнее поле на `ManifestFile` (заполняется при `detected_format == "opaque_container"`, например `"agelto_gsfx"`; в БД — `uploaded_files.container_profile_id`, миграция `0009`).
- `raw_path` для `opaque_container` — `/workspace/raw/<file_id>.bin` (ZIP); исходное имя — `original_filename`.
- `docx`/`ods` в v1.1 — всегда `pass_through=true` (нормализатора нет, `docx_normalizer` вне скоупа v1.1); без пака `document-analysis` — также `xlsx/xlsb/xls/xml`.
- **Миграции БД `agenthub`:** `0009` — только expand (колонки, CHECK, `lock_timeout`, backfill `validators`); старый бинарник PR 0.1 обязан стартовать на схеме после `0009`. `0010` (DROP legacy-колонок, перезапись `xml_gge`) — только в v1.2 вместе с удалением alias-ов.
- `normalized_artifacts[].kind` enum: `["workbook_summary", "formula_audit", "sheet_table", "xml_tree", "pdf_page_ref", "pdf_tables_html", "text_extract", "reference_bundle", "custom"]`.
- Удаляются доменные значения `"xml_gge"`, `"estimate_section"`, `"gge_tree"`, `"source_index"` (`ArtifactKind::SourceIndex`).

### 2.3. Контракт внешнего валидатора (`external_command` в `bwrap --unshare-net`)
- Конфигурируется **исключительно** на сервере: top-level `[validators.<id>]` в `agenthub.toml` с обязательным `pack_id` (в `agelto`: `[validators.agelto_estimate_v3]`, `pack_id = "agelto-estimates-kit"`); `binary_rel_path` канонизируется внутри `mount_dir` пака. Пак монтируется только RO и обязан быть недоступен на запись (preflight).
- Исполняется внутри `BwrapProfile::Validator` (`--unshare-all --new-session --unshare-net --die-with-parent --cap-drop ALL --clearenv --seccomp <fd>` + системные RO `/usr,/lib,/lib64` + `--ro-bind <pack_dir> /opt/packs/<pack_id> --ro-bind <snapshot_dir> /workspace --tmpfs /tmp`), cgroup `memory.max`.
- **stdin:** сырой JSON-ответ модели (UTF-8, до `max_result_artifact_bytes`).
- **args:** конфигурируемые + `["--workspace","/workspace"]` + `["--config","/workspace/validator_config.json"]` (только если `validator_config` задан) + `["--schema","/workspace/schema.json"]` (только если схема задана).
- **Лимиты:** stdout ≤ 1 MiB, ≤ 200 диагностик (поля ≤ 2 KiB; сверх — обрезка + `truncated`), stderr — только в лог сервера, не в промпт.
- **stdout:** строго JSON-массив `Vec<ValidationDiagnostic>`:
  ```json
  [
    {
      "rule": "row_arithmetic",
      "json_pointer": "/estimates/0/rows/12/total_price_curr",
      "source_ref": "sheet:ЛСР1:row:44",
      "expected": "12500.00",
      "actual": "1250.00",
      "message": "quantity * unit_price_curr mismatch"
    }
  ]
  ```
- **exit code:** `0` ⇔ `[]`, `2` ⇔ непустой массив (repair-turn); любое рассогласование, иной код, timeout, OOM — `DomainError::ValidatorExecutionFailed` (receipt `error.code = "validator_execution_failed"`). Внешние валидаторы запускаются **только** после успешного `json_schema`.

---

## 3. Контракт B: `controllm-core` <-> `proxyma-core` (SPI-граница `controllm-proxyma-bridge`)

Точно сохраняет реальную модель запечатанных capabilities (`SendClaimResult` несёт активированный `?PreparedTransport`, `sendOnce($wire)` сверяет `fingerprint`, `recordTransportOutcome` принимает `$physicalCallId` и `$outcome`, а fail-closed доказательства неотправки не теряются!).

```php
namespace ControLlm\Contracts\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Errors\DispatchWindowExpiredException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PreparedTransport
{
    /**
     * Выполняет ровно одну физическую HTTP-отправку после успешного claimSend(),
     * сверяя $wire->fingerprint с запечатанным отпечатком.
     * ОДНОРАЗОВЫЙ: повторный вызов -> \LogicException БЕЗ сети. На время sendOnce PG-локи НЕ держатся.
     * Любой Throwable, кроме DispatchWindowExpiredException, трактуется вызывающим как unknown (fail-closed).
     *
     * @throws DispatchWindowExpiredException если окно допуска истекло ДО отправки байт на провод.
     */
    public function sendOnce(ProviderWireRequest $wire): ProviderTransportOutcome;
}

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProviderSendGate
{
    /**
     * Атомарно фиксирует financial claim (send_claimed_at) и транспортный claim (например, Proxyma ClaimSend)
     * в ОДНОЙ транзакции БД (соблюдая порядок блокировок хоста: Owner -> Finance -> Proxyma)
     * и возвращает активированный PreparedTransport внутри SendClaimResult.
     */
    public function claimSend(
        AuthorizedProviderOperation $operation,
        ProviderWireRequest $wire,
    ): SendClaimResult;

    /**
     * Записывает итог физической попытки в транспортный слой (например, Proxyma Completion::record).
     * Идемпотентен по $physicalCallId; НИКОГДА не меняет финансовый исход вызова.
     */
    public function recordTransportOutcome(
        string $physicalCallId,
        ProviderTransportOutcome $outcome,
    ): void;
}
```

### Координатор совместной блокировки в `controllm-proxyma-bridge`
```php
namespace ControLlm\ProxymaBridge\Contracts;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProxymaSendLockCoordinator
{
    /**
     * Выполняет совместную транзакцию блокировок хоста (в Agelto: ProcessOwnerAuthority -> AuthorityLockTier::Finance -> Proxyma ClaimSend).
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function runJointClaimTransaction(string $physicalCallId, \Closure $callback): mixed;
}
```
> **Замечание по `exchangeAgentHubService()`:** метод `AnalysisProviderSendGate::exchangeAgentHubService()` используется исключительно хост-адаптером `AgentHubNetwork.php` (не вызывается из `ProviderSendGate`) и остаётся в `ProxymaAgentHubTransport` внутри `controllm-proxyma-bridge` / `agelto`.

### Контракт доказательства неотправки (`DispatchWindowExpiredException` и `ProviderTransportOutcome`)
```php
namespace ControLlm\Errors;

#[Api(since: '1.0')]
final class DispatchWindowExpiredException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $provedNotSent,
        public readonly ?string $transportAttemptId = null,
        public readonly ?string $evidenceCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
```
- **Поведение `ProviderDispatch` (`controllm-core`):** при `catch (DispatchWindowExpiredException $e)` **не** импортирует `Proxyma`: проверяет `$proved = $e->provedNotSent && $e->transportAttemptId === $operation->physicalCallId && $call->authorization->sameAuthorityAs($operation) && $call->claimed`, открывает `DB::transaction()` -> `$this->requests->interruptLocked($call, provedNotSent: $proved)` (идемпотентен, тот же порядок row-lock, что у reconcile) -> возвращает `new SendClaimResult(null, $proved ? ProviderSendDenial::Dependency : ProviderSendDenial::PolicyReview)`. `sameAuthorityAs()` — строгое `===` по `physicalCallId`, `logicalRequestId`, `requestEpoch`, `accountId`, `wireFingerprint` (не `==` по объекту).
- **Поведение `ProxymaPreparedTransport` (`controllm-proxyma-bridge`):** при `catch (Proxyma\Domain\Execution\DispatchWindowExpired $e)` через `ProxymaDispatchProofVerifier` запрашивает публичный **`Proxyma\Contracts\Execution\AttemptProofQueries::isDispatchRefusedNotSent(...)`** (из `proxyma-core v1.1.0`, **ноль** обращений к `#[Internal] PackageSchema`!) **ДО** `DB::transaction` `ProviderDispatch` (SELECT без блокировок; при сомнении -> `false`) и выбрасывает `DispatchWindowExpiredException(provedNotSent: $proved, transportAttemptId: $operation->physicalCallId)`.
- **Fail-closed поля `ProviderTransportOutcome` (`controllm-core`):** вместо `?AttemptResult $networkResult` несёт пакетно-нейтральные доказательные поля (1:1 сохраняющие `isPreSendFailure()` и `hasPositivePreSendProof()`!) + `public static function unknown(\Throwable $e): self`. Неотправка признаётся **только** по позитивному маркеру:
  - `public readonly ?TransportMetrics $metrics` *(БЕЗ дефолта — передаётся явно; `null` = метрик нет и сам по себе НЕ доказывает неотправку)*
  - `public readonly bool $responseHeadReceived = false` *(замена `$networkResult?->head !== null`)*
  - `public readonly bool $cancelledBeforeDispatch = false` *(замена `TransportFailure::Cancelled && metrics === null`)*
  - `public readonly bool $proxyAuthFailed = false` *(замена `TransportFailure::ProxyAuth`, проверяется вместе с `($metrics?->tlsHandshakeMs ?? 0) === 0`)*
  - `public readonly ?object $transportAttachment = null` *(непрозрачный носитель `Proxyma\Domain\Execution\AttemptResult` для `Completion::record()` в `controllm-proxyma-bridge` / `AnalysisProviderSendGate`; потребитель проверяет `instanceof AttemptResult`, иначе записывает `unknown`)*.
- **Изоляция бюджетов (`ProxymaPolicyFilter`):** в `controllm-proxyma-bridge` при подготовке политики LLM-панели автоматически отсекаются чужие `probe:*` бюджеты (`withoutProbeBudgets`).

---

## 4. Контракт C: `proxyma-core v1.1.0` <-> `browsehub-proxyma-bridge` и `controllm-proxyma-bridge`

Аудит `proxyma-core v1.0.0` и `OwnershipGate` (`packman-devtools`) выявил **ровно 11 новых публичных методов в 3 контрактах `proxyma-core v1.1.0`**, необходимых чтобы **оба** моста (`browsehub-proxyma-bridge` и `controllm-proxyma-bridge`) имели **0 импортов `#[Internal] Proxyma\Infrastructure\Database\PackageSchema` и `CatalogRowMapper`**.

### 4.1. `Proxyma\Contracts\Catalog\CatalogQueries` (+7 новых методов в `v1.1.0`)
```php
namespace Proxyma\Contracts\Catalog;

interface CatalogQueries
{
    // --- существующие методы v1.0 ---
    public function findEndpoint(TenantKey $tenant, Uuid $endpointId): ?Endpoint;
    public function findRoute(TenantKey $tenant, Uuid $routeId): ?Route;
    public function findProfile(TenantKey $tenant, Uuid $profileId): ?RouteProfile;
    public function findTarget(TenantKey $tenant, Uuid $targetId): ?Target;
    /** @return list<Route> */
    public function routesForProfile(TenantKey $tenant, Uuid $profileId): array;

    // --- ДОБАВИТЬ В v1.1.0 (7 методов) ---
    public function findProfileByKey(TenantKey $tenant, string $profileKey): ?RouteProfile;

    /** @return list<RouteProfile> */
    public function profilesForRoute(TenantKey $tenant, Uuid $routeId): array;

    /** @return list<Route> */
    public function routesForEndpoint(TenantKey $tenant, Uuid $endpointId): array;

    /**
     * Батч-чтение маршрутов по списку endpoints (исключает N+1 в BrowseHubCatalogExtension).
     * @param list<Uuid> $endpointIds
     * @return array<string, list<Route>> keyed by endpoint Uuid::value()
     */
    public function routesForEndpoints(TenantKey $tenant, array $endpointIds): array;

    /** @return list<RouteProfile> */
    public function listActiveProfiles(TenantKey $tenant): array;

    /** @return list<Route> */
    public function listActiveRoutes(TenantKey $tenant, ?RouteKind $kind = null): array;

    /**
     * Батч-чтение endpoints по списку ID (исключает N+1 в UI и синке).
     * @param list<Uuid> $endpointIds
     * @return array<string, Endpoint> keyed by endpoint Uuid::value()
     */
    public function findEndpointsByIds(TenantKey $tenant, array $endpointIds): array;
}
```
> **Авторизация и аудит collection-методов:** `findProfileByKey`, `listActiveProfiles`, `listActiveRoutes`, `findEndpointsByIds`, `routesForEndpoints` авторизуются через sentinel `Uuid('00000000-0000-0000-0000-000000000001')` с abilities `catalog.{profile,route,endpoint}.{read,list}` (уже поддержаны в `UiAuthorizer`) и **не** спамят `pxm_audit_events` по N записей на каждый poll `/config` и `/tasks/next`.

### 4.2. `Proxyma\Contracts\Health\DiagnosticsQueries` (+1 новый метод в `v1.1.0`)
```php
namespace Proxyma\Contracts\Health;

interface DiagnosticsQueries
{
    public function inspectRouteHealth(TenantKey $tenant, Uuid $routeId, ?Uuid $targetId = null): ?HealthSnapshot;

    // --- ДОБАВИТЬ В v1.1.0 ---
    /**
     * Батч-снимок health по списку маршрутов.
     * КРИТИЧНО: выполняется БЕЗ ConnectionScope::assertOutsideTransaction() (допустим внутри
     * активных транзакций bindProfile / reconcileBindings / claimNext!), авторизуется по 'catalog.route.read'.
     * Также обязательно реализовать в LazyDiagnosticsQueries (#[Override])!
     *
     * @param list<Uuid> $routeIds
     * @return array<string, HealthSnapshot> keyed by route Uuid::value()
     */
    public function inspectRoutesHealth(TenantKey $tenant, array $routeIds): array;
}
```

### 4.3. `Proxyma\Contracts\Execution\AttemptProofQueries` (НОВЫЙ SPI-контракт в `v1.1.0`, +3 метода)
```php
namespace Proxyma\Contracts\Execution;

#[Spi(kind: SpiKind::Call, since: '1.1')]
interface AttemptProofQueries
{
    /**
     * Проверяет, доказан ли отказ до отправки (dispatch_outcome = 'not_dispatched').
     * Выполняется БЕЗ assertOutsideTransaction() (допустим и внутри транзакции), SELECT без блокировок.
     * Канонический вызов — в ProxymaPreparedTransport ДО DB::transaction() ProviderDispatch; при сомнении -> false.
     */
    public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool;

    /** Проверяет существование авторизованной попытки (для AnalysisProviderSendGate). */
    public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool;

    /** Проверяет, остался ли permit в статусе reserved без claim (для finally-очистки). */
    public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool;
}
```

### 4.4. Контракт `BrowseHub\Contracts\Proxy\ProxyProvider` и `CatalogAuthRunner`
```php
namespace BrowseHub\Contracts\Proxy;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProxyProvider
{
    /**
     * Вернуть список доступных маршрутов для пула.
     * $includeDirect = false для auto_managed привязок; true для проверки eligibility задач.
     * @return list<RouteDescriptor>
     */
    public function listActiveRoutesForPool(string $routePoolKey, bool $includeDirect = false): array;

    /** @return list<string> pool keys containing this route */
    public function listPoolKeysForRoute(string $routeRef): array;

    /** Несекретное описание маршрута (revision, endpointRevision, credentialVersion, isDirect, isUnhealthy). НИКОГДА не вызывает SecretResolver! */
    public function describeRoute(string $routeRef): ?RouteDescriptor;

    /**
     * Батч-описание маршрутов без расшифровки секретов (для reconcile / status / claimNext).
     * @param list<string> $routeRefs
     * @return array<string, RouteDescriptor> keyed by routeRef
     */
    public function describeRoutes(array $routeRefs): array;

    /** Разрешает upstream + секреты в памяти (вызывается ТОЛЬКО на /config). Различает ok | secret_unavailable | secret_missing. */
    public function resolveUpstream(string $routeRef): UpstreamResolutionResult;

    /** Строгий инвариант 1:1 (один routeRef -> не более одного профиля на воркстанции). */
    public function enforceUniqueRoutePerWorkstation(): bool;
}
```
> **Формат `desired_generation` (НЕ SHA-256!):** сохраняется канонический монотонный структурированный кортеж **`b{bindingRev}:r{routeRev}:e{endpointRev}:c{credVer}[:reason]`** (валидация `/^b\d+(?::[a-z0-9_-]+)*$/`, числовое сравнение в `compareGenerations()` и `isBlockedGeneration()` для отбрасывания out-of-order stale ACK и совместимости со всеми существующими строками БД!).

**Контекст авторизации (`CatalogAuthRunner`):**
```php
namespace BrowseHub\ProxymaBridge\Contracts;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CatalogAuthRunner
{
    /**
     * Обязательно реентрантный: если контекст уже активен, просто вызывает $callback() без AuthorizationDenied!
     * Реализация — счётчик глубины + scoped() (безопасно для долгоживущих процессов (Horizon/демоны), `03` §7.6).
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function runWithCatalogReadAccess(\Closure $callback): mixed;
}
```
Точный набор abilities для `ProxymaMaintenanceContext::BROWSEHUB_CATALOG_READ` в `agelto`:
- `catalog.route.read`, `catalog.route.list`, `catalog.route.select`
- `catalog.endpoint.read`
- `catalog.profile.read`, `catalog.profile.list`, `catalog.profile.select`
- `catalog.credential.resolve`
*(ability `'health.read'` в `proxyma-core` не существует — `inspectRoutesHealth` проверяет `'catalog.route.read'`!).*

---

## 5. Контракт D: `browsehub-core` <-> `browsehub-worker` (HTTP + Centrifugo API v1)

### 5.1. Маршруты, Nginx-защита и стратегия совместимости
- Канонический префикс: `/api/browsehub/v1/*` (конфигурируется в `BrowseHubOptions`).
  - `GET  /api/browsehub/v1/config`
  - `POST /api/browsehub/v1/ack`
  - `POST /api/browsehub/v1/tasks/next`
  - `POST /api/browsehub/v1/tasks/{task}/heartbeat`
  - `POST /api/browsehub/v1/tasks/{task}/fail`
  - `POST /api/browsehub/v1/tasks/{task}/upload` *(ОБЯЗАТЕЛЬНО без `EnforceJsonDepthMiddleware`!)*
  - `POST /api/browsehub/v1/tasks/{task}/multipart/start`
  - `POST /api/browsehub/v1/tasks/{task}/multipart/complete`
  - `POST /api/browsehub/v1/centrifugo/connect` *(auth: `X-BrowseHub-Control-Proxy`, внешний Nginx ОБЯЗАН возвращать `404`!)*
  - `POST /api/browsehub/v1/centrifugo/rpc` *(auth: `X-BrowseHub-Control-Proxy`, внешний Nginx ОБЯЗАН возвращать `404`!)*
- **Совместимость на период rolling-upgrade воркстанций (PR 4.3 -> PR 5.1):** поскольку legacy-воркеры шлют `/api/desktop/v1/downloads/*` (а не `/tasks/*`), `desktop:config`/`desktop:next`, ждут `204 No Content`, `workstation_id`, `blob_id` и `profiles[].profile`, простой prefix-alias **не работает**. В `agelto` на 1 релиз подключается тонкий `LegacyDesktopV1CompatibilityController` **только** на маршрутах `GET config`, `POST ack`, `POST downloads/next`, `POST downloads/{task}/{heartbeat,fail,upload}`, `POST downloads/{task}/multipart/{start,complete}`, `POST centrifugo/rpc` под `/api/desktop/v1/` (остальное -> 404; connect-proxy Centrifugo сразу идёт на `/api/browsehub/v1/centrifugo/connect`). Каждый запрос инкрементирует `browsehub_legacy_v1_requests_total{route}`; гейт входа в PR 5.1 — метрика = 0 за 24 ч (точный маппинг — `03` §5.3).
- **Centrifugo (переходный период):** `CentrifugoOptions::$channelNamespaces` (дефолт `['browsehub']`, в `agelto` до PR 5.1 — `['browsehub','desktop']`); `connect` возвращает `result.subs` для каждого ns (`<ns>:#<workstation_id>`), outbox пишет 1 строку `method='broadcast'` на все ns; `data.type = "sync_required"` — замороженный инвариант; RPC `desktop:*` и `browsehub:*` через RPC-proxy `/api/desktop/v1/centrifugo/rpc` (compat делегирует `browsehub:*` in-process), после PR 5.1 — `/api/browsehub/v1/centrifugo/rpc`. Outbox: `bh_control_outbox`, notify-канал `browsehub_control_outbox`; **инвариант:** `CentrifugoOptions::$partitions == consumers[].postgresql.num_partitions`.
- **Nginx (внешний `agelto.conf`):** `location ^~ /api/browsehub/v1/centrifugo/ { return 404; }`; regex `~ ^/api/browsehub/v1/tasks/[0-9a-f-]{36}/upload$` (`260m`, `proxy_request_buffering off`); `location /api/browsehub/v1/` **без `^~`** (`2m`), иначе regex `/upload` не сработает. Внутренний `default.conf`: centrifugo-маршруты — `allow <docker subnet>; deny all;`. На `/upload` снят `ValidatePostSize` и `EnforceJsonDepthMiddleware` (точные блоки — `03` §5.4).
- **Версия протокола:** все запросы нового воркера несут `X-BrowseHub-Protocol: 1`; неизвестная версия -> `protocol_unsupported`.
- **Удалённые эндпоинты:** `POST /api/desktop/v1/captures` НЕ переносится (подтверждён 100% write-only, 0 читателей).

### 5.2. `GET /api/browsehub/v1/config` (и RPC `browsehub:config`) + `POST /api/browsehub/v1/ack`
- **`GET /api/browsehub/v1/config` (`200 OK`):**
```json
{
  "workstation": { "id": "uuid", "name": "ws-msk-01", "enabled": true, "route_pool_key": "eis-residential" },
  "server_time": "2026-12-11T17:00:00Z",
  "challenge_profiles": {
    "ru_gov_portal": {
      "schema_version": 1,
      "profile_key": "ru_gov_portal",
      "body_prefix_bytes": 8192,
      "cookie_sync_domains": ["example-portal.gov.ru"],
      "session_cookie_prefixes": ["challenge-auth", "challenge-cookie"],
      "accept_language": "ru-RU,ru;q=0.9",
      "challenge_markers": [{ "type": "substring_ci", "value": "verify that you are human" }],
      "error_page_markers": [{ "type": "title_regex", "value": "^(maintenance|service unavailable)" }],
      "allow_html_marker": null,
      "disallow_html_when_binary": true,
      "max_empty_body_retries": 2
    }
  },
  "profiles": [
    {
      "profile_name": "p01",
      "namespace": "eis",
      "driver_kind": "yandex_mv3",
      "desired_running": true,
      "auto_managed": true,
      "mode": "proxy",
      "route_ref": "uuid",
      "route_key": "ru-vds-01",
      "desired_generation": "b14:r3:e2:c3",
      "binding_revision": 14,
      "force_revoke": false,
      "block_reason": null,
      "cookie_sync_domains": ["example-portal.gov.ru"],
      "default_challenge_profile": "ru_gov_portal",
      "proxy": { "scheme": "http", "host": "1.2.3.4", "port": 3128, "username": "...", "password": "...", "credential_version": 3 }
    }
  ]
}
```
- **`ChallengeProfile` v1:** `schema_version: 1`; marker types — закрытый список `substring_ci | title_regex | cookie_required | header_ci | status_in`; `title_regex` — только ReDoS-safe подмножество (общие conformance-векторы Rust/JS/PHP); `cookie_sync_domains` — валидация + allowlist + `host_permissions` на сборке (`03` §8).
- **`POST /api/browsehub/v1/ack` (`200 OK`):**
  - Запрос: `{ "profiles": [{ "profile_name": "p01", "route_ref": "uuid|null", "desired_generation": "b14:r3:e2:c3", "applied_generation": "b14:r3:e2:c3", "apply_status": "applied|blocked|revoked|error", "apply_error": null, "applied_at": "ISO8601", "extension_version": "1.3.0" }] }`.
  - Ответ: `{ "ok": true, "updated": 1 }`. (Stale out-of-order ACK отбрасывается числовым `compareGenerations()`.)

### 5.3. `POST /api/browsehub/v1/tasks/next` (и RPC `browsehub:next`)
- Запрос: `{ "profile_name": "p01", "route_pool_key": "stage-download|null", "lease_seconds": 300, "applied_generation": "b14:r3:e2:c3", "allowed_operations": ["fetch_binary", "fetch_text"] }`.
- Ответ при пустой очереди: **`204 No Content`** (пустое тело; в RPC — `{ "task": null }`).
- Ответ при выдаче задачи (`200 OK`):
```json
{
  "task": {
    "id": "uuid",
    "consumer_key": "agelto:document",
    "operation_kind": "fetch_binary",
    "namespace": "eis",
    "target_url": "https://...",
    "referer_url": "https://...",
    "allowed_redirect_hosts": ["example.gov.ru", "files.example.gov.ru"],
    "expected_filename": "estimate.xlsx",
    "max_bytes": 268435456,
    "allow_html": false,
    "challenge_profile_key": "ru_gov_portal",
    "route_pool_key": "stage-download",
    "lease_attempt": 1,
    "lease_until": "2026-12-11T17:05:00Z",
    "s3_multipart_enabled": true,
    "s3_part_size_bytes": 8388608,
    "context_payload": {}
  }
}
```

### 5.4. 2-фазный контракт `ArtifactStorage`, `MultipartArtifactStorage`, `TaskLeaseGate` и порядок блокировок
Чтобы исключить **дедлок** при записи блобов и **FIFO starvation** при паузе отдельных стадий:
1. **`BrowseHub\Contracts\Tasks\TaskLeaseGate`:**
   - `applyClaimFilter(Builder $query, string $tasksAlias): void` — добавляет **только** `EXISTS`/`NOT EXISTS` на алиас (никаких JOIN — иначе `FOR UPDATE` захватит чужие строки); выполняется **внутри SQL CTE ДО `ORDER BY created_at, id LIMIT 1 FOR UPDATE OF t SKIP LOCKED`** (`claimNext` — 2 фазы, без I/O в транзакции, с `lock_timeout`; `03` §7.1) (в `agelto` фильтрует нетерминальные `prc_process_work` и незапауженные `prc_control_scopes`, не блокируя `listing_csv`/`detail_part` при паузе `documents:stage:download`!).
   - `isClaimableLocked(Task $task): bool` — вторичная проверка под блокировкой.
2. **`BrowseHub\Contracts\Storage\ArtifactStorage`** (2-фазный streaming upload):
   - `stageStream(Task $task, mixed $stream, int $expectedBytes, string $expectedSha256, ?string $filename, ?string $mime): StagedArtifact` (проверка SHA-256 + 8 KiB prefix через `PayloadValidator` **ДО** квоты и коммита!)
   - `commitLocked(Task $task, StagedArtifact $staged): StoredArtifact` (вызывается внутри транзакции после `lockBeforeTask` и `bh_tasks FOR UPDATE`, возвращает `artifact_ref` = UUID блоба в `agelto`!)
   - `cleanupStaged(StagedArtifact $staged): void` (в `finally` при отказе/отмене).
3. **`BrowseHub\Contracts\Storage\MultipartArtifactStorage`** (опциональный 2-фазный S3 multipart без прогона 256 MiB через PHP):
   - `isEnabled(): bool`, `start(...)`, `signedParts(...)`, `completeStaging(...): CompletedMultipart`, `readPrefix(CompletedMultipart $completed, int $bytes = 8192): string` (`IfMatch => $etag`), `promoteStaged(Task $task, CompletedMultipart $completed, string $sha256, int $bytes): StagedArtifact` (`CopyObject` с `CopySourceIfMatch => $etag` + резервация квоты), `abort(...)`, `deleteStaging(...)`.
4. **`BrowseHub\Contracts\Tasks\TaskLifecycleObserver` (+ pre-lock hook от дедлока!):**
   - `lockBeforeTask(Task $task, ?StagedArtifact $staged): void` — вызывается **ДО ЛЮБОГО** `SELECT ... FROM bh_tasks FOR UPDATE`, ведущего к observer (`markUploaded`, `markFailed`, `expire`, `reconcile`; `$staged = null` вне upload), чтобы `agelto` жёстко соблюдал канонический порядок блокировок `prc_storage_domains -> prc_process_work -> bh_tasks -> prc_document_blobs`! Одна задача = одна транзакция.
   - `onUploaded(Task $task, StoredArtifact $artifact): void` (внутри той же транзакции)
   - `onFailed(Task $task, string $errorCode, ?string $detail): void` (в `agelto` **обязательно** сбрасывает `prc_browsehub_task_links.is_active = false`!)
   - `onConsumed(Task $task): void`.

### 5.5. Заголовки и нейтральные коды ошибок `browsehub`
- Upload headers: `X-Content-SHA256`, `X-Transfer-Mode`, `X-Profile-Name`, `X-BrowseHub-Lease-Attempt`, `X-Filename-Base64`, `X-Http-Content-Type`.
- Proxy headers: `X-BrowseHub-Proxy-Error`, `X-BrowseHub-Upstream-Status`.
- Протокол: `X-BrowseHub-Protocol: 1` (все запросы воркера). Fencing лизы — по `(workstation, attempts)` через `X-BrowseHub-Lease-Attempt`.
- Нейтральные коды ошибок (закрытый список v1): `challenge_blocked`, `challenge_or_html_payload`, `upstream_error_page`, `upstream_empty_body`, `lease_superseded`, `upload_in_progress`, `payload_too_large`, `sha256_mismatch`, `workstation_disabled`, `protocol_unsupported`, `secret_unavailable`, `secret_missing`. Исторические доменные коды перекодирует миграция `2026_12_11_235910` (`03` §4.4); `AdapterHealthSqlHelper`, `DesktopTaskError` и др. KEEP_IN_AGELTO-читатели сверяются с нейтральными кодами.

### 5.6. Постановка задач хостом (`BrowseHub\Application\Tasks\TaskQueueService`)
- Возвращает `#[Api] EnqueueResult { Task $task; bool $created }` (повтор с тем же ключом -> `created = false`, та же задача).
- Идемпотентность: `UNIQUE (consumer_key, idempotency_key)` на `bh_tasks` (ключ уникален в рамках потребителя, точный DDL — `03` §4.1).
- Хост связывает задачу со своим доменом только через `prc_browsehub_task_links` (в той же транзакции, что enqueue); `uploaded_blob_id -> prc_document_blobs ON DELETE SET NULL` (иначе GC блокируется навсегда), GC пропускает блобы активных связок (`is_active`).

---

## 6. Реестр Packman-слотов и плагинов экосистемы

| Пакет-владелец слота | Канонический контракт слота | `SlotKind` | Кто поставляет в `agelto` |
| :--- | :--- | :--- | :--- |
| `axiomasoft.proxyma` | `Proxyma\Contracts\Extensions\ExtensionProvider` | `contributor` | `agelto.proxyma` (`AgeltoExtensionPlugin` -> `PanelProvider`) |
| `axiomasoft.controllm` | `ControLlm\Contracts\Providers\ProviderDriver` | `handler` (unique `key`) | Встроены: `openai`, `gemini`, `agenthub`; хост может добавить `anthropic`/`vllm` |
| `axiomasoft.controllm` | `ControLlm\Contracts\Routing\TargetEligibilityRule` | `guard` (AND, фаза Static, чистая — без Eloquent/I/O) | Встроены `ActiveAvailability`, `BillingTierGuard`, `PaidApiFallback`, `ContextWindow`, `ProviderPromptLimit`; `agelto.controllm`: `WholePdfGeminiRule` |
| *(screening-исключение из paid-fallback)* | — (не слот) | — | `RoutingOptions::$paidFallbackExemptPurposes = ['screening']` в `agelto/config/controllm.php` (guard это выразить не может; класс `ScreeningFallbackExemptionRule` **не создаётся**) |
| `axiomasoft.controllm` | `ControLlm\Contracts\Routing\TargetScoringRule` | `contributor` | `agelto.controllm` (`WholePdfGeminiRule`, `TerraSingleReuseScoringRule`) |
| `axiomasoft.controllm` | `ControLlm\Contracts\Routing\PurposeAliasResolver` | `contributor` (первый не-null; конфликт -> ошибка при boot) | `agelto.controllm` (`AgeltoPurposeAliasResolver` по `PurposeAliasContext {PolicyLookup, TargetSelection}` — `attached_full` маппится по-разному в двух контекстах) |
| `axiomasoft.controllm` | `ControLlm\Contracts\Prompts\PromptContextProvider` | `contributor` | `agelto.controllm` (`PromptContextGenerator` — `estimate_column_headers`; `ParsingDictionaryPromptContextProvider` — `llm_parsing_dictionaries*`) |
| `axiomasoft.controllm` | `ControLlm\Contracts\Execution\RetryEligibilityPolicy` | `guard` | Встроена `DefaultRetryEligibilityPolicy` (`subscription_quota` zero-cost retry + строгий запрет `metered_api`) |
| `axiomasoft.controllm` | `ControLlm\Filament\Contracts\ResourceActionExtension` | `contributor` | `agelto.controllm` (`GoldenEvalGateFilamentExtension`) |
| `axiomasoft.controllm` | `ControLlm\Filament\Contracts\SubjectLinkResolver` | `handler` | `agelto.controllm` (URL на `AnalysisResource`); без привязки — ссылка не рисуется; Filament по умолчанию DENY |
| `axiomasoft.proxyma` | `Proxyma\Contracts\Extensions\ExtensionProvider` | `contributor` | `axiomasoft.browsehub-proxyma` (`BrowseHubCatalogExtension`; регистрация только при `interface_exists`) |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Storage\ArtifactStorage` / `MultipartArtifactStorage` | `handler` | `agelto.browsehub` (`AgeltoBlobArtifactStorage`); standalone — `FlysystemArtifactStorage` |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Proxy\ProxyProvider` | `handler` | bridge `axiomasoft.browsehub-proxyma` (`ProxymaRouteAdapter`); standalone — `DirectProxyProvider` / `StaticConfigProxyProvider` |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Tasks\TaskLeaseGate` | `guard` | `agelto.browsehub` (`AgeltoProcessCoreTaskGate` — EXISTS-фильтр в CTE + locked guard) |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Tasks\TaskLifecycleObserver` | `event-sink` | `agelto.browsehub` (`AgeltoProcessCoreTaskObserver` — `lockBeforeTask(Task, ?StagedArtifact)` на всех путях + `onFailed` reset) |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Routing\AllowedHostsResolver` | `contributor` | `agelto.browsehub` (`EisRedirectHostsResolver`) |
| `axiomasoft.browsehub` | `BrowseHub\Contracts\Challenges\PayloadValidator` | `guard` | `agelto.browsehub` (`AgeltoPayloadValidator` -> `PlatformChallengeResolver`) |

---

## 7. Сводные реестры (нормативно для механической сверки 01–05)

### 7.1. Коды ошибок на границах
| Граница | Коды (closed list v1/v1.1) | Где определены |
| :--- | :--- | :--- |
| `agenthub` HTTP v1.1 (422 / receipt) | `capability_pack_not_allowed`, `capability_pack_unavailable`, `extra_skills_disabled`, `extra_skill_name_conflict`, `extra_skill_invalid`, `ingest_profile_unavailable`, `validator_execution_failed` | `01` §4.3–4.5, §8 |
| `controllm` (`ControLlm\Errors\*`, prefix `controllm`) | `DispatchWindowExpiredException` (+ `provedNotSent`, `transportAttemptId`, `evidenceCode`); `llm_provider_calls.failure_code` `^[a-z][a-z0-9_.]{0,63}$`, `timeout_phase ∈ {connect,tls,response,unknown}` | `02` §4.3 шаг 2, §5.4 |
| `browsehub` HTTP v1 (prefix `browsehub`) | `challenge_blocked`, `challenge_or_html_payload`, `upstream_error_page`, `upstream_empty_body`, `lease_superseded`, `upload_in_progress`, `payload_too_large`, `sha256_mismatch`, `workstation_disabled`, `protocol_unsupported`, `secret_unavailable`, `secret_missing` | §5.5, `03` §7 |

### 7.2. Порядок миграций (Laravel сортирует по имени файла поперёк всех путей)
| Файл | Репо | Требование порядка |
| :--- | :--- | :--- |
| `0009_*` (expand) / `0010_*` (v1.2, contract) | `agenthub` (sqlx) | `0009` совместима со старым бинарником PR 0.1; `0010` — только после удаления alias-ов v1.2 |
| `2026_07_04_100029_create_llm_prompts_table.php`, `2026_12_10_100000_add_multipart_upload_to_desktop_download_tasks.php` | `agelto` | литералы `'llm_prompts'` / `'prc_desktop_download_tasks'` вместо `getTable()` (до удаления моделей) |
| `2026_12_11_235900_adopt_controllm_schema.php` | `agelto` | строго **раньше** `2026_12_12_000001`; одна транзакция; `down()` = `LogicException` (откат только `pg_restore`) |
| `2026_12_11_235910_migrate_prc_desktop_to_browsehub.php` | `agelto` | строго **раньше** `2026_12_12_000001_create_browsehub_*` и после `2026_12_10_*`; одна транзакция; guard «нет `leased`» и «нет `bh_*`»; создаёт `bh_tasks` через `000002::up()` и `prc_browsehub_task_links`; перекодирует error-коды |
| `2026_12_12_00000{1..6}_create_controllm_*` | `controllm-core` | file-level anchor-guard (no-op после adoption); подключаются `loadMigrationsFrom` хоста |
| `2026_12_12_00000{1..3}_create_browsehub_*` | `browsehub-core` | file-level anchor-guard (`workstations`, `tasks`, `control_outbox` — no-op после `2026_12_11_235910`); подключаются `loadMigrationsFrom` хоста |
| любые новые миграции `agelto` с датой `> 2026_12_11_235900` | `agelto` | **запрещено** ссылаться на старые имена (`document_type`, `min_pages`, `llm_provider_call_states`, `gemini_interaction`); с датой `> 2026_12_11_235910` — на `prc_desktop_*` (fresh-CI `migrate` + `schema-parity` ловят нарушение) |

### 7.3. Публичные ключи БД для FK хост -> пакет и межпакетные связи `agelto`
| Связь | Тип | `ON DELETE` | Обоснование |
| :--- | :--- | :--- | :--- |
| `prc_proxyma_target_links.target_id -> pxm_*` | opaque `uuid`, **без FK** | — | канон Packman |
| `prc_analysis_llm_requests -> llm_provider_calls(physical_call_id[, logical_request_id])` | FK (существующий, переживает adoption) | `RESTRICT` | ledger иммутабелен (DELETE запрещён триггером `{$p}request_identity_guard()`), ключи — публичный контракт 1.x (§1 п.7) |
| `prc_ai_prompt_suggestions.llm_call_id -> llm_provider_calls` | FK | `RESTRICT` | то же |
| `llm_call_scopes.spend_scope_key` | непрозрачный `text` (`'doc_ver:<bigint>'`) | — | `controllm` не знает о `prc_*`; lock-строка — только `SpendScopeLockKey::for()` |
| `prc_browsehub_task_links.task_id -> bh_tasks` / `uploaded_blob_id -> prc_document_blobs` | по `03` §4.2 / FK хост->хост | `SET NULL` для blob | GC не блокируется; `is_active=false` на `onConsumed` И `onFailed` |
| `bh_tasks.consumer_ref` / `artifact_ref`, `context_payload jsonb` | непрозрачные | — | `browsehub` не знает о `prc_*` |

### 7.4. Инварианты, сверяемые между файлами (grep-чек при каждом изменении плана)
- `proxyma-core v1.1.0`: **11** методов = `CatalogQueries` ×7 + `DiagnosticsQueries::inspectRoutesHealth` ×1 (+ `LazyDiagnosticsQueries`) + `AttemptProofQueries` ×3.
- Plugin IDs: `axiomasoft.{packman,proxyma,controllm,controllm-proxyma,browsehub,browsehub-proxyma}`, `agelto.{proxyma,controllm,browsehub}`.
- Таблицы: `pxm_*` 31, `llm_*` 17 (явный список; `llm_parsing_dictionaries*` — хост), `bh_*` 4 (`bh_workstations`, `bh_profile_bindings`, `bh_tasks`, `bh_control_outbox`).
- Каналы Centrifugo: `browsehub:#<id>` (+ `desktop:#<id>` до PR 5.1), outbox `bh_control_outbox`, notify `browsehub_control_outbox`.
- `agenthub`: `fe673f1` уже в `main` (в рабочем дереве только `?? docker-compose.local.yml`), единый cleanup PR 0.1; 9 crates (`core, db, sandbox, auth, ingest, runners, server, pack-document-analysis, doc-kit`).
