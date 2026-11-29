# 09 — Матрица исполнителей, ревьюеров и `/goal`-промпт для супервизора

Документ задаёт распределение ролей между моделями при реализации плана `plan/` в репозиториях **Agelto** (`/home/vostrikov/projects/agelto/agelto`) и **`axiomasoft/agenthub`** (`/home/vostrikov/projects/packages/agenthub`), включая **GPT-6.2-Astra**, **GPT-6.2-Sol**, **Gemini 4 Neon** и **Grok** для независимого ревью с разных перспектив.

---

## 1. Распределение ролей и матрица моделей

**Непреложное правило качества:** модель-исполнитель фазы **НИКОГДА** не ревьюит собственный код. После прохождения всех локальных тестов и статического анализа каждую фазу принимает независимый ревьюер (или пара ревьюеров на критичных стыках).
**Правило эскалации:** если на фазе `gpt-6.2-sol` (например, Фазы 3 или 4) исправление эскалировано на `gpt-6.2-astra`, то независимым гейтовым ревьюером этой фазы **обязательно** становится **`Gemini 4 Neon`** или **`Grok`** (Astra не может ревьюить собственный фикс!).

| Роль / Фаза | Репозиторий | Область работы | Исполнитель | Усилие (`effort`) | Независимый ревьюер(ы) | Главный гейт перехода |
|---|---|---|---|---|---|---|
| **Супервизор (`/goal`)** | Оба репо | Ведение фаз, запуск исполнителей/ревьюеров, проверка гейтов, эскалация, git commits | **Gemini 4 Hydrogen** (`gemini-4-hydrogen`) | `high` | — | Управляет циклом до `<!-- GOAL_COMPLETE -->` |
| **Фаза 1** | `agelto` | Параллельные candidate runs, `SubjectLockResolver`, `AnalysisRequestRepository`, `PublicationRepository` (materialize vs activate), `AnalysisResultProjectionRepository`, `selectPrimary`, Filament UI | **`gpt-6.2-astra`** (`codex`) | `high` | **Gemini 4 Neon** (`high`) + **Grok** (`high`, фокус: concurrency/edge-cases) | `make core-quality`, `make core-test-ai`, `make core-test-concurrency`, тесты A→B→C→A и head-invalidation |
| **Фаза 2** | `agenthub` | `provider_models`, `account_model_policy`, `GET /v1/catalog`, строгий `target` pin, единый `POST /v1/jobs` (`messages` + `attachments[file_id]` + `async`), `by-idempotency`, `terminal_receipt`, CLI-контракты `agy`/`grok`/`codex` | **`gpt-6.2-astra`** (`codex`) | `high` | **Gemini 4 Neon** (`high`) + **Grok** (`high`, фокус: API/CLI-безопасность и fencing) | `cargo fmt/clippy/test --workspace`, `postgres_integration`, CLI contract tests (`agy`, `grok` > 32 КиБ, `codex` `/workspace`) |
| **Фаза 3** | `agelto` | `llm_execution_targets` sync, `agenthub` provider/codec, `llm_async_operations` (`202 → Poll/Lookup → ReceiptStore`), `AttachedDocumentExtractionHandler`, `prc_analysis_document_results`, общий `EstimateWriter` (provenance v2), Filament селектор `Учётка → Модель → Effort` | **`gpt-6.2-sol`** (`codex`) | `high` | **GPT-6.2-Astra** (`high`, фокус: ledger/recovery/fencing) + **Grok** (`high`, фокус: UX/контракты) | `make core-quality`, `make core-test-ai`, `make core-test-network`, `make core-test-regression`, fake-AgentHub E2E |
| **Фаза 4** | `agenthub` + `agelto` | `accounts` + `api_accounts` (OpenAI / Gemini native / OpenAI-compatible ключи в AgentHub), тарифы и лимиты стоимости на job, хуки будущего smart routing, опциональный вынос клиента в `agenthub/packages/laravel` | **`gpt-6.2-sol`** (`codex`) | `high` | **Двойное ревью: GPT-6.2-Astra (`high`) + Gemini 4 Neon (`high`)** | `cargo test --workspace`, `make core-test-ai`, тест межпроектного лимита ключа и расхода по всем попыткам |

### Почему именно такая раскладка
- **`gpt-6.2-astra`** берёт на себя две самые критичные по конкурентности, блокировкам и безопасности фазы: перестройку fencing в **Process Core Agelto (Фаза 1)** и **PostgreSQL leases / strict pinning / единый async API в Rust AgentHub (Фаза 2)** — а затем выступает главным ledger/concurrency-ревьюером для Фаз 3 и 4.
- **`gpt-6.2-sol`** быстро и точно реализует хорошо специфицированный интеграционный мост Agelto ↔ AgentHub + Filament UI (**Фаза 3**) и расширение HTTP-аккаунтов (**Фаза 4**).
- **`Gemini 4 Neon`** обеспечивает независимую вторую перспективу на системные инварианты, архитектуру и стыки между Laravel и Rust (Фазы 1, 2, 4).
- **`Grok`** добавляет третью независимую перспективу на ревью (Фазы 1, 2, 3) — особенно ценен для поиска неожиданных граничных случаев API, гонок, утечек и UX-контрактов (и сам же тестируется как один из пилотных CLI-агентов!).
- **`Gemini 4 Hydrogen`** ведёт длинный `/goal`-цикл как дисциплинированный супервизор: запускает исполнителей, прогоняет реальные тесты в `agelto_core_test` и `cargo test`, собирает вердикты ревьюеров и не пропускает фазу с `NEEDS_FIXES`.

---

## 2. Шаблоны CLI-команд для супервизора

### 2.1. Исполнитель Codex (`gpt-6.2-astra` или `gpt-6.2-sol`)
```bash
codex -a never exec \
  -s workspace-write \
  -m <gpt-6.2-astra|gpt-6.2-sol> \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C <REPO_DIR> \
  "<инструкция на Фазу N со ссылками на /home/vostrikov/projects/agelto/agelto/plan/phases/phase-0N-*.md, plan/specs/* и plan/examples/*>" < /dev/null
```

### 2.2. Независимый ревьюер GPT-6.2-Astra (read-only)
```bash
codex -a never exec \
  -s read-only \
  -m gpt-6.2-astra \
  -c 'model_reasoning_effort="high"' \
  --ephemeral \
  -C <REPO_DIR> \
  --add-dir /home/vostrikov/projects/agelto/agelto/plan \
  "<жёсткое ревью Фазы N против plan/specs/* и plan/00-MASTER-PLAN.md; формат вердикта: APPROVED или NEEDS_FIXES + список находок [CRITICAL|HIGH|MED|LOW] с file:line>" < /dev/null
```

### 2.3. Независимый ревьюер Gemini 4 Neon (read-only)
```bash
AGY_CLI_DISABLE_AUTO_UPDATE=true agy \
  -p "<архитектурное и контрактное ревью Фазы N против plan/specs/* и plan/00-MASTER-PLAN.md; вердикт APPROVED или NEEDS_FIXES>" \
  --model gemini-4-neon \
  --effort high \
  --mode plan \
  --output-format text \
  --disable-slash-commands \
  --add-dir <REPO_DIR> \
  --add-dir /home/vostrikov/projects/agelto/agelto/plan < /dev/null
```

### 2.4. Независимый ревьюер Grok (read-only)
```bash
grok \
  -p "<независимое ревью Фазы N на предмет edge-cases, гонок, безопасности API и соответствия plan/specs/*; вердикт APPROVED или NEEDS_FIXES + список находок с file:line>" \
  --permission-mode plan \
  --reasoning-effort high \
  --cwd <REPO_DIR> \
  --add-dir /home/vostrikov/projects/agelto/agelto/plan < /dev/null
```

---

## 3. Готовый `/goal`-промпт для супервизора (Gemini 4 Hydrogen)

```text
/goal Ты — супервизор и технический координатор автономной реализации плана `plan/` по двум репозиториям:
- Agelto: `/home/vostrikov/projects/agelto/agelto`
- AgentHub: `/home/vostrikov/projects/packages/agenthub` (убедись, что ветка `main` подтянута с `origin/main` перед Фазой 2)

Твоя задача — последовательно провести реализацию от Фазы 1 до Фазы 4 строго по `plan/`, НЕ писать крупные объёмы кода вручную вместо назначенных исполнителей, а дирижировать исполнителями (`gpt-6.2-astra`, `gpt-6.2-sol`), независимыми ревьюерами (`Gemini 4 Neon`, `GPT-6.2-Astra`, `Grok`) и жёстко проверять реальный вывод всех приёмочных гейтов.

Обязательные входные документы (прочитай в первую очередь):
- `/home/vostrikov/projects/agelto/agelto/AGENTS.md`
- `/home/vostrikov/projects/agelto/agelto/plan/README.md`
- `/home/vostrikov/projects/agelto/agelto/plan/00-MASTER-PLAN.md`
- `/home/vostrikov/projects/agelto/agelto/plan/09-EXECUTION-ROSTER-AND-GOAL-PROMPT.md`

Распределение ролей (строго соблюдать правило `автор/эскалированный-автор != ревьюер`):
- Фаза 1 (`plan/phases/phase-01-agelto-candidates-and-primary.md`, репо `agelto`):
  - Исполнитель: `codex -m gpt-6.2-astra` (`effort=high`)
  - Ревьюеры: `agy --model gemini-4-neon` (`effort=high`) И `grok --permission-mode plan --reasoning-effort high`
- Фаза 2 (`plan/phases/phase-02-agenthub-catalog-and-dialogue-api.md`, репо `agenthub`):
  - Исполнитель: `codex -m gpt-6.2-astra` (`effort=high`)
  - Ревьюеры: `agy --model gemini-4-neon` (`effort=high`) И `grok --permission-mode plan --reasoning-effort high`
- Фаза 3 (`plan/phases/phase-03-agelto-agenthub-bridge-and-pilot.md`, репо `agelto`):
  - Исполнитель: `codex -m gpt-6.2-sol` (`effort=high`)
  - Ревьюеры: `codex -s read-only -m gpt-6.2-astra` (`effort=high`) И `grok --permission-mode plan --reasoning-effort high`
  - (Если фикс Фазы 3 эскалирован на `gpt-6.2-astra`, замени ревьюера Astra на `agy --model gemini-4-neon --effort high --mode plan`!)
- Фаза 4 (`plan/phases/phase-04-agenthub-http-accounts-and-routing.md`, репо `agenthub` + `agelto`):
  - Исполнитель: `codex -m gpt-6.2-sol` (`effort=high`)
  - Финальное двойное ревью: `codex -s read-only -m gpt-6.2-astra` (`effort=high`) И `agy --model gemini-4-neon` (`effort=high`)

Протокол ведения каждой фазы N (1..4):
1. Прочитай `plan/phases/phase-0N-*.md` и все упомянутые `plan/specs/*` и `plan/examples/*`.
2. Запусти назначенного исполнителя через `codex -a never exec -s workspace-write ...`.
3. САМ прогони обязательные гейты фазы:
   - Для `agelto`: только изолированный стенд `agelto_core_test` (`make core-test-up`, `make core-quality`, `make core-test-ai`, `make core-test-concurrency`, `make core-test-network`, `make core-test-regression`). Никаких живых платных LLM API и сброса dev-БД!
   - Для `agenthub`: `cargo fmt --all --check`, `cargo clippy --workspace --all-targets -- -D warnings`, `cargo test --workspace --locked` и `postgres_integration` с `TEST_DATABASE_URL`.
4. Только при 100% зелёных тестах и линтерах запусти независимых ревьюеров в `read-only` / `--mode plan`.
5. При вердикте `NEEDS_FIXES` передай конкретные `file:line` замечания исполнителю, повтори прогон гейтов и повторное ревью до `APPROVED` от всех назначенных ревьюеров фазы.
6. После `APPROVED` зафиксируй чистый git commit в соответствующем репозитории (`feat(phase-0N): ...`) и переходи к следующей фазе.

Условие завершения (только тогда выводи `<!-- GOAL_COMPLETE -->`):
- Все фазы 1..4 реализованы, прошли свои тестовые гейты, получили `APPROVED` от независимых ревьюеров и закоммичены.
- В итоговом отчёте приведена таблица фаз, коммитов, результатов тестов, фактов эскалаций (если были) и вердиктов всех ревьюеров (Astra, Neon, Grok).
```
