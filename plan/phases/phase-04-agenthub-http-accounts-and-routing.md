# Фаза 4 — Мульти-ключи HTTP API в AgentHub, хуки авто-роутинга и масштабирование

- **Репозитории:** `/home/vostrikov/projects/packages/agenthub` + `/home/vostrikov/projects/agelto/agelto`
- **Исполнитель:** `codex -m gpt-6.2-sol` (`model_reasoning_effort = "high"`)
- **Независимые ревьюеры:** **Двойное ревью:** `GPT-6.2-Astra` (`high`, `read-only`) **и** `Gemini 4 Neon` (`high`, `--mode plan`)
- **Цель фазы:** перевести дополнительные HTTP API-ключи (несколько ключей OpenAI, Gemini, OpenAI-compatible) на динамическое управление в БД `AgentHub` через единый каталог `GET /v1/catalog`, реализовать строгие межпроектные лимиты стоимости/параллельности, заложить чистую точку расширения для будущего авто-роутинга смет по сложности, и подготовить опциональный вынос тонкого Laravel-клиента в `agenthub/packages/laravel`.

**Опорные спецификации и примеры:**
- [specs/02-agenthub-catalog-and-models.md](../specs/02-agenthub-catalog-and-models.md) (§1.3)
- [specs/03-agenthub-dialogue-attachments-api.md](../specs/03-agenthub-dialogue-attachments-api.md)
- [specs/04-agelto-agenthub-bridge-and-ledger.md](../specs/04-agelto-agenthub-bridge-and-ledger.md)
- [specs/05-testing-and-verification.md](../specs/05-testing-and-verification.md) (сценарий `S16`)
- [examples/migrations/agenthub_0007_api_accounts.sql](../examples/migrations/agenthub_0007_api_accounts.sql)

---

## Задачи фазы

1. **Миграция `accounts` + `api_accounts` в `AgentHub` (`migrations/0007_api_accounts.sql`):**
   - По эталону `examples/migrations/agenthub_0007_api_accounts.sql`:
     - выделить базовую таблицу `accounts` (сохранив все существующие UUID из `cli_accounts` и перепривязав FK `execution_jobs` / `attempt_usage_log`);
     - создать `api_accounts(account_id PK/FK, adapter, origin, secret_ref, max_concurrency, timeout_secs)` — без фиктивного `profile_dir`!
     - добавить `budget_usd_daily` / `max_cost_usd_per_job` и счётчики активных HTTP-задач.

2. **Динамический HTTP-эшелон и Native Gemini в `AgentHub`:**
   - Реализовать `crates/agenthub-runners/src/gemini_http.rs` (нативный Gemini `generateContent` HTTP-адаптер для `adapter = 'gemini'`, с поддержкой `responseSchema` и `thinkingConfig`).
   - Обновить `orchestrator.rs`: читать активные `api_accounts` динамически по ревизии (с немедленным revoke при деактивации и без накопления статических имён в памяти).
   - Убедиться, что перед **каждой** физической попыткой `api_accounts` проверяется общий `max_cost_usd` на job и `max_concurrency` на аккаунт (межпроектная защита от перерасхода одного ключа двумя проектами одновременно!).
   - В `GET /v1/catalog` отдавать `api_accounts` с `kind = "api"`, `billing_mode = "metered_api"` и актуальной таблицей `pricing` из `provider_models`.
   - Админ-API: `POST / GET / PATCH / DELETE /admin/api/api-accounts` (секрет принимается строго как `secret_ref`, значение ключа никогда не возвращается).

3. **Поддержка `metered_api` из AgentHub в Agelto:**
   - В `AgentHubReceiptPolicy` и `AnalysisProviderConnections::for()`: для целей с `billing_mode = 'metered_api'` требовать доказуемо положительный `PricingSnapshot` (из `llm_execution_targets.pricing` + `max_cost_usd`), резервировать консервативный `upper_bound` в `llm_budget_periods` и сводить по `receipt.total_cost_usd` (включая все `attempts[]`).
   - В Filament: цели `kind = 'api'` из AgentHub автоматически появляются в том же селекторе `Учётка → Модель → Effort` рядом с CLI-агентами `agy`, `grok`, `codex` (с отображением ориентировочной цены за 1M токенов).

4. **Точка расширения для будущего Smart Routing (без включения по умолчанию):**
   - Выделить узкий интерфейс `App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector` (`selectForDocument(PreparedAnalysisCandidate $candidate): PinnedLlmContext`):
     - Дефолтная реализация `DefaultEnvTargetSelector` возвращает `AnalysisProviderConnections::preferred()->context` (поведение `AnalysisFeeder` остаётся 100% прежним!).
     - В будущем достаточно подменить/расширить селектор правилами «сложная/многостраничная смета → дорогая модель через AgentHub, простая → дешёвая» без переделки Process Core.

5. **Опциональный вынос тонкого Laravel-клиента (при готовности второго проекта):**
   - Убедиться, что сервисы `AgentHubCatalogSynchronizer`, `AgentHubJobClient`, `ExecutionTargetSnapshot` не импортируют `App\Models\Procurement\*` (соблюдение границ доменов Agelto!), чтобы при подключении `FlexCrm` / `Edufy` / `Vaulter` их можно было перенести в `axiomasoft/agenthub/packages/laravel` простым копированием без рефакторинга.

6. **Тесты (`S16`):**
   - AgentHub: конкурентный тест двух клиентов на одном `api_account` (`max_concurrency` + `max_cost_usd`), проверка всех `attempts[]` в `terminal_receipt`, проверка запрета падения `subscription_quota` в платный `api_account`.
   - Agelto: тест `metered_api` цели из AgentHub с резервированием в `llm_budget_periods`, списанием фактической `total_cost_usd` и `DomainLayoutTest`.

---

## Гейт приёмки Фазы 4

```bash
# В agenthub:
cargo fmt --all --check
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace --locked

# В agelto:
make core-quality
make core-test-ai
make core-test-regression
```
- Все проверки выходят с `exit 0`.
- Получено финальное двойное `APPROVED` от **GPT-6.2-Astra** и **Gemini 4 Neon**.
