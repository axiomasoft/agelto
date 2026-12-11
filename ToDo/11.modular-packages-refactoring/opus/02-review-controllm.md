# Промпт для Opus 5.5 — Ревью и улучшение плана `controllm` (`core` + `filament` + `proxyma-bridge`)

> **Как использовать:** скопируй содержимое ниже в сессию Opus 5.5 (рабочая директория: `/home/vostrikov/projects/agelto/agelto`). Можно запускать параллельно с `01-review-agenthub.md` (Волна 1, макс. 2 агента).

---

```markdown
Ты — Principal PHP/Laravel & Distributed FinOps Architect, проводишь финальное ревью и доработку механического плана выделения `controllm` (`/home/vostrikov/projects/packages/controllm`: `axiomasoft/controllm-core`, `axiomasoft/controllm-filament`, `axiomasoft/controllm-proxyma-bridge`) по стандарту `axiomasoft/packman*` и `axiomasoft/proxyma`.

## Строгие правила экономии ресурсов и области работы
1. **НЕ сканируй репозиторий** (запрещены `find`, широкий `grep`, обход `app/*/Llm` целиком). Вся инвентаризация (183 файла ядра, 63 Filament-файла, 19 таблиц `llm_*`, 240 потребителей, 16 гейтов `packman`) уже выполнена на Neon и зафиксирована в плане.
2. Прочитай **ровно 2 файла**:
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/02-controllm-package.md`
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/05-cross-package-contracts.md` (только Разделы 1, 3, 4.3 и 6)
3. Точечный `read_file` исходников делай **только** при конкретном подозрении на дефект/пропуск (лимит: не более 4 точечных чтений).
4. **НЕ меняй** продакшен-код, миграции и конфиги. Все улучшения и исправления вноси **прямо в `02-controllm-package.md`**. Если нужно изменить межпакетный контракт в `05-cross-package-contracts.md` — **не редактируй `05` сейчас**, выведи точный diff-блок в итоговом отчёте.

## Сжатая карта контекста (уже проверено по коду)
- Эталон — `/home/vostrikov/projects/packages/proxyma` + `/home/vostrikov/projects/packages/packman` (`3b43269`): 16 гейтов `packman gate` (`ConfigCompositionGate` банит `config()` вне `Laravel/`/`Config/`, `OwnershipGate` проверяет `#[Internal]` даже в `vendor/`, `AttributesArchitectureGate` требует `#[Api]`/`#[Spi]`/`#[Internal]` на каждом типе, `PackageDocsGate` требует `README.md`+`CHANGELOG.md` в каждом sub-пакете, `ProviderSizeGate <= 80`, `ModuleLayoutGate`, `SchemaGate`).
- В текущем `app/*/Llm/**`: ровно **3 файла** импортируют `Proxyma` (`PreparedProviderTransport`, `ProviderDispatch`, `ProviderTransportOutcome`); ровно **2 файла** делают raw SQL к `prc_*` (`RequestRepository:378` к `prc_analysis_runs`, `AccountSpendWindowReader:205-208` к `prc_analysis_llm_requests JOIN prc_analysis_runs`).
- `llm_parsing_dictionaries` + `llm_parsing_dictionary_entries` остаются в `agelto` (4 из 5 `KINDS` обслуживают 6 детерминированных сметных Excel-сервисов); в `controllm-core` вводится SPI `PromptContextProvider`.
- В `controllm-core` уходят **17 базовых таблиц** (настраиваемый `TablePrefix`, дефолт `llm_` для zero-rename adoption live БД `agelto`): `llm_routing_policies` (`document_type -> scope_key`, `min_pages`/`max_pages`/`requires_raw_pdf_vision` -> `criteria jsonb` + `revision`), `llm_prompts` (`document_type -> scope_key`), `llm_provider_calls` (+ `failure_code`, `timeout_phase` под `ToDo/3`), `llm_provider_call_states -> llm_call_scopes` (`spend_scope_key` + `provider_state`, с историческим бэкфиллом из `prc_analysis_llm_requests` и pruning только `provider_state = NULL`), параметризованный `{$p}request_identity_guard()` с явной append-only веткой для `{$p}financial_actions`.
- В `agelto` остаются: `prc_analysis_llm_requests` (собственный триггер `prc_analysis_llm_identity_guard()`), `prc_analysis_document_results` (Layer 1 immutable) + Layer 2 RFC 6902 Overlay (`EstimatePatchOverlayService`), `prc_ai_prompt_suggestions`, `LlmRoutingSettings` (`AgeltoSettings` -> `SpatieLlmRoutingSettingsAdapter`).

## Что именно тебе нужно проверить и улучшить в `02-controllm-package.md`
1. **Финансовые и fail-closed инварианты (критический аудит!):**
   - Проверь контракт `ProviderSendGate` (2 метода) + `PreparedTransport::sendOnce($wire)` + `ProviderDispatch` + `DispatchWindowExpiredException` + `ProviderTransportOutcome` (`metrics`, `responseHeadReceived`, `cancelledBeforeDispatch`, `proxyAuthFailed`, `transportAttachment`) + `Proxyma\Contracts\Execution\AttemptProofQueries` (`proxyma-core v1.1.0`): есть ли хоть один крайний случай двойного биллинга, преждевременного возврата резерва, утечки `unknown` или нарушения порядка блокировок `Owner -> Finance -> Proxyma`?
   - Проверь `DefaultRetryEligibilityPolicy` (`subscription_quota` zero-cost retry vs строгий `metered_api`), авто-инициализацию `llm_budget_accounts`, `hasPostClaimTopUp()` и запрет `free_noncommercial`.
2. **Декомпозиция `SmartTargetResolver` (1701 -> ~750 LOC + Packman-слоты):**
   - Проверь, не ломает ли вынос `WholePdfGeminiRule`, `TerraSingleReuseScoringRule`, `ScreeningFallbackExemptionRule`, `AgeltoPurposeAliasResolver` в `AgeltoControLlmPlugin` детерминизм ранжирования политик, порядок PG-блокировок (`global_budget -> scope -> budget_accounts -> accounts`), обработку 10-мин spend guard, квот `5h`/`7d`, HTTP 402 паузы `billing_group` и `resolveWithFailover()`.
   - Проверь, не слишком ли много/мало SPI-контрактов в `packages/core/src/Contracts/` — можно ли упростить DX для стороннего Laravel-проекта, подключающего `controllm-core` без `proxyma` и без `spatie/laravel-settings`?
3. **Схема БД и zero-downtime adoption `adopt_controllm_schema.php`:**
   - Проверь перенос `min_pages`/`max_pages`/`requires_raw_pdf_vision` в `criteria jsonb` (индексируемость, `CHECK`, сортировка в `LlmRoutingPolicyRepository`, влияние на `UNIQUE (scope_key, purpose, complexity_tier, priority)`!).
   - Проверь исторический бэкфилл `llm_call_scopes` из `prc_analysis_llm_requests` (возможны ли строки с `NULL` или коллизией, корректность `expires_at` pruning) и переключение триггера `prc_analysis_llm_identity` без окна беззащитности.
4. **Соответствие `packman gate` (все 16 гейтов) и чистота `controllm-filament`:**
   - Проверь, нет ли скрытых нарушений `ConfigCompositionGate`, `OwnershipGate`, `AttributesArchitectureGate`, `ModuleLayoutGate`, `ProviderSizeGate <= 80`, `TableOwnershipGate` / `TableWriteOwnershipGate`.
   - Проверь отвязку `controllm-filament` от `AzGuard`, `GoldenEvalGateAction`, `AiDocumentType`, `App\Models\User` и `AnalysisResource`.

## Формат вывода
1. Внеси все конкретные исправления и улучшения напрямую в `ToDo/11.modular-packages-refactoring/02-controllm-package.md`.
2. В финальном ответе (на русском, кратко, до 40 строк) выдай:
   - Список внесённых правок с тегами `[CRITICAL]`, `[FINOPS]`, `[ARCHITECTURE]`, `[PACKMAN]`, `[MECHANICAL]`;
   - Точный блок предложений для `05-cross-package-contracts.md` (если нужен, иначе «не требуется»);
   - Вердикт готовности к механическому исполнению: `READY` или `NEEDS_FOLLOWUP`.
```
