# Прогон топ-50 самых сложных смет через AgentHub (Grok 4.7 vs Hydrogen vs Neon) и пополнение Golden Dataset

Полное самодостаточное руководство для новой рабочей сессии (координатор: **Gemini 4 Neon, effort: low**).

---

## 0. Контекст подготовленной инфраструктуры (сделано до этой сессии)

Все ключевые инструменты уже в `origin/main` репозитория `agelto` (внешний `/home/vostrikov/projects/packages/agenthub/` не изменялся, но при необходимости его можно дорабатывать, тестировать через `cargo test`, коммитить и пушить):

- **Rust-тулкит `tools/doc-kit/target/release/agelto-doc-kit`:**
  - `inspect <file>` — JSON-профиль (тип, страницы/листы, скрытые листы Smeta.ru, текстовый слой vs скан, Excel Template Fingerprinter: `smeta_ru`, `grand_smeta`, `rik`, `gss`, `vor_p11`).
  - `excel-dump <file>` / `pdf-extract <file>` / `prepare-reference <file>` — координатный дамп (`sheet:S:row:R`, `page:P:line:L`).
  - `validate-estimate <json>` — локальная проверка канонического v2/v3 и Compact Wire JSON + арифметика.
- **Pre-extracted `reference`-вложение для AgentHub:** при `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` обработчик `AttachedDocumentExtractionHandler` автоматически прикладывает `agelto_reference.txt` вторым вложением (`role: "reference"`) к задаче AgentHub (до 32 вложений). Также `agenthub-ingest` на стороне AgentHub сам раскладывает Excel/XML в `/workspace/manifest.json` и `/workspace/normalized/*`.
- **Агентские промпты v2 и Compact Wire Format:** `extraction:attached_full` и `extraction:repair` адаптированы под `/workspace/manifest.json`, `/workspace/normalized/*`, `agelto_reference.txt`, `/scratch`; `WireToCanonicalHydrator` прозрачно разворачивает Compact Wire JSON (`agelto_compact_estimate_result.v3.schema.json`) в канонический v2.
- **Исправлены баги AgentHub и GSFX:** `AgentHubReceiptPolicy` (`HeaderAwareReceiptPolicy` + `ProviderErrorCode` зарегистрирован для `agenthub`, `agy`, `grok`, `codex`, `claude`), failover `AgentHubAsyncGeneration`, section-merge при ремонте, срезка PDF > 120 стр. через `AttachedDocumentWorkPlanner`, парсинг сводных GSFX (`DocType=sdtConsCalc`).
- **Честный учёт токенов и защита баланса:** для подписок `subscription_quota` в Filament и отчётах выводится `— (подписка)` + реальные `prompt`/`cached`/`output`/`thinking` токены; зависшие `unknown`-резервы чистятся через `php artisan llm:reservations:reconcile`.
- **Инструменты бенчмарка:**
  - `php artisan ai:benchmark:select-hard --limit=50 --include-all-types --run-id=<id>`
  - `php artisan ai:benchmark:report storage/app/benchmark/<id>/selection.json`
  - `EstimateBenchmarkEvaluator` и `EstimatePatchOverlayService` (RFC 6902 Overlay поверх неизменяемого Layer 1).

---

## 1. Обязательные предусловия и безопасность (ДО старта прогона)

1. **Снять бэкап dev-БД (ОБЯЗАТЕЛЬНО первым действием):**
   ```bash
   mkdir -p storage/app/backups
   BACKUP_FILE="storage/app/backups/dev-pre-hard50-$(date -u +%Y%m%d-%H%M%S).dump"
   # Выполнить pg_dump в кастомном сжатом формате (-Fc) через текущие DB_* из .env (или docker compose exec postgres)
   # и убедиться, что файл непустой и читается через pg_restore --list "$BACKUP_FILE" | head
   ```
   Не переходить к прогонам, пока дамп не создан и не проверен!
2. **Неразрушающий режим (кандидатные прогоны):**
   - **Никогда не затирать и не удалять существующие сметы/прогоны!**
   - Все новые запуски на отобранных документах делать как **дополнительные кандидатные прогоны** (`LaunchCandidateAnalysisAction` / `run_role = 'candidate'`). Каждый прогон создаёт отдельную смету-кандидат, что позволяет сравнивать динамику (baseline vs Grok 4.7 `low`/`medium` vs Hydrogen vs Neon, и до/после правок промптов/тулкита) прямо в БД и в Filament («Варианты разбора» / «Сравнить с основной»).
3. **Проверить окружение:**
   - Бинарник `tools/doc-kit/target/release/agelto-doc-kit` существует (иначе `cd tools/doc-kit && cargo build --release`).
   - В `.env` выставлены `AGENTHUB_ENABLED=true` и `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`.
   - Выполнить `php artisan llm:agenthub:sync` и проверить доступность целей и 5h/7d квот для:
     - **Grok 4.7** (сверить точный `model_id` / `remote_model_id` в `llm_execution_targets` и убедиться, что модель и цель активированы);
     - **Gemini 4 Hydrogen** (`agy`, `gemini-4-hydrogen`);
     - **Gemini 4 Neon** (`agy`, `gemini-4-neon`).
   - Платный Direct API (`openai`/`gemini`) держать на паузе, чтобы не тратить деньги с ключей.
   - Если потребуются докачки с ЕИС: `agelto-desktop-worker doctor` (строго по `.agents/guidelines.md` — никогда не запускать `profile-open`).

---

## 2. Принцип работы: умный итеративный режим (НЕ бить в лоб!)

**Запрещено** слепо запускать все 50 документов подряд, если уже на первых 3–5 видны системные ошибки, перерасход токенов или баги!

Работаем **волнами с петлёй анализа и мгновенной коррекции**:
1. **Волна 0 — Пилот и подбор `reasoning_effort` для Grok 4.7 (5–7 самых разнотипных смет):**
   - Из отобранной 50-ки берём 5–7 показательных кейсов: скан PDF/изображение, большой векторный PDF (>20 стр.), грязный Excel (12-графка БИМ/РИМ), ВОР или КС-2/КС-3, смета с прежним `arithmetic_discrepancy_flagged`.
   - **Эксперимент по `reasoning_effort` для Grok 4.7:** прогоняем этот пилот как отдельные кандидатные прогоны на **Grok 4.7 (`low`)** и **Grok 4.7 (`medium`)** (и при необходимости `high` на 1–2 убитых сканах). Сравниваем `thinking_tokens`, `total_tokens`, время ответа, `validation_status`, `rows_extracted`, `total_amount`.
   - Параллельно прогоняем те же 5–7 кейсов на **Gemini 4 Hydrogen (`agy`, `effort: low`)**.
   - **Разбор пилота:** сразу проверяем, что пошло не так (пропуски строк, ошибки парсинга колонок, лишние токены, баги `agelto-doc-kit`, особенности `agenthub-ingest` или `grok.rs`/`agy.rs` в AgentHub).
   - **Если есть системный дефект:** **останавливаем волну**, делегируем исправление специализированному субагенту (в `agelto` и/или `/home/vostrikov/projects/packages/agenthub/`), прогоняем тесты, перепрогоняем проблемные сметы **новым кандидатным прогоном** и фиксируем положительную динамику в отчёте!
2. **Волны 1..5 — Основной прогон остальных смет батчами по 10:**
   - Запускаем батчи по 10 документов на:
     - **Grok 4.7** с оптимальным `reasoning_effort` из пилота (возможно дифференцированно: например `low` для векторных PDF/Excel, `medium` для сканов/сложных многосметников);
     - **Gemini 4 Hydrogen** (`agy`, оптимальный `effort`).
   - После каждого батча короткий разбор аномалий и при необходимости точечная правка через субагента до запуска следующего батча.
3. **Контрольный срез на Gemini 4 Neon (10–15 самых тяжёлых / спорных смет):**
   - Запускается на кейсах, где Grok 4.7 и Hydrogen разошлись по итогам/строкам или получили `arithmetic_discrepancy_flagged`, чтобы чётко определить **экономическую границу** для масштаба 100K+ документов (где достаточно $0 / Grok 4.7 / Hydrogen, а где действительно окупается Neon).

---

## 3. Пошаговый алгоритм команд

### Шаг 1. Бэкап БД + отбор топ-50 сложных документов
```bash
# 1) Снять и проверить бэкап PostgreSQL (см. раздел 1)
# 2) Отобрать топ-50 сложных документов:
php artisan ai:benchmark:select-hard \
  --limit=50 \
  --include-all-types \
  --run-id=hard50-v1
```
Показать пользователю сводку по `storage/app/benchmark/hard50-v1/selection.json` (распределение по форматам, сколько локально, сколько надо докачать, доступные цели Grok 4.7 и Hydrogen в AgentHub).

### Шаг 2. Докачка отсутствующих исходников (`has_local_blob: false`)
- Скачать недостающие файлы через рабочий контур прокси + браузер (`agelto-desktop-worker` + `prepare`).
- Прогнать `agelto-doc-kit inspect <file>` для всех 50 файлов и сложить в `storage/app/benchmark/hard50-v1/inspect/`.

### Шаг 3. Волна 0 (пилот 5–7 смет + подбор `reasoning_effort` для Grok 4.7) → коррекция → Волны 1..5 → контрольный срез Neon
- Все прогоны — строго как **дополнительные кандидатные прогоны** (`run_role = 'candidate'`).
- Мониторинг длинных батчей — тихо и редко (таймер `schedule` раз в 2–5 минут, без `sleep`-циклов и без спама простынями логов).
- Сохранять артефакты каждого этапа/волны в `storage/app/benchmark/hard50-v1/reports/`.

### Шаг 4. Сводный отчёт и экономический аудит
```bash
php artisan ai:benchmark:report storage/app/benchmark/hard50-v1/selection.json
```
Сформировать `storage/app/benchmark/hard50-v1/AUDIT_REPORT.md`:
- динамика «до/после правок» (благодаря множественным кандидатным прогонам одной сметы);
- сравнительная таблица: **Baseline vs Grok 4.7 (`low` / `medium`) vs Gemini 4 Hydrogen vs Gemini 4 Neon** (токены `in/cached/out/think` на смету и на строку, `% valid`, Row Recall, Numeric Exact Match ±0.01 ₽, Grand-Total Match, время, стабильность);
- **экономическая граница для 100K+ документов:** чёткая рекомендация, какие классы смет маршрутизировать в `$0`, какие в Grok 4.7 (с каким `effort`), какие в Hydrogen, и какой % реально требует Neon;
- список всех внесённых исправлений в `agelto` и `agenthub`.

### Шаг 5. Пополнение корпуса эталонных смет (`Golden Dataset`)
Отобрать **10–20 самых тяжёлых и показательных смет** из прогона (разные подтипы и ловушки: плохой скан, перевёрнутый PDF, многосметный PDF, 12-графка БИМ/РИМ с перестановкой граф, ВОР П11.1, КС-2/КС-3, ОС/ССРСС, смета с реальной ошибкой автора):
1. Выверить эталонный JSON-результат каждого кейса по оригиналу + `EstimateArithmeticVerifier` (при необходимости применив подтверждённые RFC 6902 патчи через `EstimatePatchOverlayService`).
2. Сохранить исходные файлы в `estimates/files/`, выверенные эталонные JSON в `estimates/gold/`, обновить `estimates/manifest.json` и `estimates/eval-splits.json` (`php artisan estimate:fixtures:manifest`, `estimate:fixtures:verify`, `estimate:fixtures:import`, `estimate:gold:import`).
3. Подтвердить прохождение `php artisan estimate:fixtures:verify`.

### Шаг 6. Коммит и пуш ВСЕХ изменённых репозиториев
- Если в ходе сессии делались правки в `agelto` — прогнать тесты (`make core-test-file`), Pint, PHPStan max, закоммитить и запушить `origin/main`.
- Если делались правки в `/home/vostrikov/projects/packages/agenthub/` — прогнать `cargo test`, закоммитить и запушить в его remote!
