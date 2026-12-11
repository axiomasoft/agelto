# Промпт для Opus 5.5 — Финальное ревью `agelto`, сквозных контрактов `05` и Go/No-Go плана

> **Как использовать:** запускай **последним** (после Волны 1 и Агента 3). Если Агенты 1–3 выдали diff-предложения по `05-cross-package-contracts.md`, вставь их в блок «Входные предложения от ревьюеров пакетов» внизу промпта перед отправкой!

---

```markdown
Ты — Chief Enterprise & Platform Architect, проводишь финальную сквозную проверку всей экосистемы (`packman`, `proxyma v1.1`, `agenthub`, `controllm`, `browsehub`, `agelto`), консолидируешь межпакетные контракты и выносишь финальный Go/No-Go вердикт по механической исполнимости плана.

## Строгие правила экономии ресурсов и области работы
1. **НЕ сканируй репозитории** (запрещены `find`, широкий `grep`). Все 6 репозиториев уже проаудированы и верифицированы на Neon.
2. Прочитай **ровно 3 файла**:
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/README.md`
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/05-cross-package-contracts.md`
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/04-agelto-integration-and-execution-plan.md`
   *(При проверке сквозной согласованности можешь сделать до 3 точечных чтений конкретных секций `01`/`02`/`03` или исходников `agelto`.)*
3. **НЕ меняй** продакшен-код. Ты владеешь записью в:
   - `ToDo/11.modular-packages-refactoring/05-cross-package-contracts.md`
   - `ToDo/11.modular-packages-refactoring/04-agelto-integration-and-execution-plan.md`
   - `ToDo/11.modular-packages-refactoring/README.md`

## Сжатая карта контекста `agelto` (уже проверено по коду)
- В `agelto` остаются: `Procurement`, `Reference`, `Organization`, `Platforms/Eis`, `Process Core` (8 стадий, 4 демона), `tools/estimates-kit`, `resources/{estimates,tech_specs,ai}/`, `llm_parsing_dictionaries*`, `prc_settings` (`AgeltoSettings`), Layer 1 (`prc_analysis_document_results`) + Layer 2 RFC 6902 Overlay (`EstimatePatchOverlayService` + `prc_estimate_patches`), и 3 тонких хост-провайдера (`ProxymaServiceProvider`, `ControLlmServiceProvider`, `BrowseHubServiceProvider`) с `extra.laravel.dont-discover`.
- Расширение базовых таблиц пакетов без `ALTER TABLE` на ядрах: внешние таблицы-связки (`prc_proxyma_target_links`, `prc_analysis_llm_requests` + `prc_analysis_llm_identity_guard()`, `prc_analysis_document_results`, `prc_ai_prompt_suggestions`, `prc_browsehub_task_links`), версионируемые `jsonb` (`criteria`, `context_json`, `provider_state`, `context_payload`), непрозрачный `spend_scope_key` и Packman-слоты (`agelto.{proxyma,controllm,browsehub}`).
- Регистрация новых приватных вендоров в `agelto` требует синхронного обновления **10 файлов** (`vendor_manifest.py`, `PrivatePackagesArePinned.php`, `private-vendors.lock.json`, `composer.json` с явными по-пакетными path-репозиториями без wildcard `packages/*` и exact semver, `docker/php/Dockerfile`, `.github/actions/setup-vendors/action.yml`, `docker/compose.core-test.yml`, `docker/tests/vendor-contract.sh`, `PrivatePackagesArePinnedTest.php`, `.gitignore`) + GitHub-репозитории и RO deploy-ключи.
- Учтены исторические миграции (`2026_07_04_100029` `Prompt` -> `'llm_prompts'`, `2026_12_10_100000` `DesktopDownloadTask` -> `'prc_desktop_download_tasks'`), Nginx-правила `/api/browsehub/v1/{centrifugo/ -> 404, tasks/*/upload -> 260m}`, перенос `docker/browsehub/centrifugo.json`, 4 архитектурных теста + `SchemaInventory` / `test_schema_inventory.py`, и совместимость с `ToDo/3`, `ToDo/8`, `ToDo/9`, `ToDo/10`.

## Что именно тебе нужно проверить, свести и улучшить
1. **Консолидация предложений от ревьюеров пакетов (01, 02, 03):**
   - Встрой валидные предложения ниже в `05-cross-package-contracts.md`, проверь, что `04` и `README.md` на 100% согласованы с ними по именам контрактов, методов, таблиц, Plugin IDs, error prefixes и количеству методов `proxyma-core v1.1.0`.
2. **Аудит графа DAG и границы ответственности (5 слоёв):**
   - Нет ли скрытой циклической зависимости (в т.ч. в dev/CI, при bootstrap провайдеров, при загрузке миграций или в `ProxymaServiceProvider` -> `config('controllm.agenthub.*')`)?
   - Действительно ли каждый пакет (`agenthub`, `controllm`, `browsehub`) самодостаточен для использования в совершенно другом проекте, а `agelto` не вынуждает ни один из них знать о закупках, сметах или ЕИС?
3. **Аудит матрицы расширения таблиц в `agelto`:**
   - Нет ли ситуации, где транзакционные инварианты, каскады удаления, GC блобов (`ArtifactGcRepository`), бюджетный учёт или аудит-логи ломаются из-за отсутствия кросс-пакетных FK?
   - Проверь, что все связи `prc_* -> {pxm_,llm_,bh_}*` единообразно следуют канону `Packman` (`prc_proxyma_target_links`), а исключения (как существующие FK `prc_analysis_llm_requests -> llm_provider_calls`) явно обоснованы и безопасны при adoption.
4. **Аудит порядка PR-ов (Фазы 0–5) на механическую исполнимость:**
   - Проследи каждый переход между PR 0.1 -> PR 5.2: нет ли сломанного промежуточного состояния (красный `main`, несовместимые версии `proxyma-core`, падающий `php artisan migrate`, простой воркеров ЕИС, поломка `make core-manifest-sync` или `ToDo/3, 8, 9, 10`)?
   - При необходимости добавь недостающие rollback-шаги или уточни acceptance gates.

## Входные предложения от ревьюеров пакетов (вставить после прогона 01, 02, 03)
<!-- ВСТАВИТЬ СЮДА DIFF-ПРЕДЛОЖЕНИЯ ПО 05 ОТ АГЕНТОВ 1, 2, 3 (если есть) -->

## Формат вывода
1. Внеси все согласованные правки напрямую в `05-cross-package-contracts.md`, `04-agelto-integration-and-execution-plan.md` и `README.md`.
2. В финальном ответе (на русском, кратко, до 50 строк) выдай:
   - Список внесённых сквозных правок (`[CRITICAL]`, `[CONTRACT]`, `[EXECUTION_ORDER]`, `[CONSISTENCY]`);
   - Оставшиеся открытые риски (если есть) и план их митигации;
   - Итоговый вердикт по всей папке `ToDo/11.modular-packages-refactoring/`: **`GO — готово к механическому исполнению`** или **`NO-GO — требуются точечные доработки`** (с перечислением каких именно).
```
