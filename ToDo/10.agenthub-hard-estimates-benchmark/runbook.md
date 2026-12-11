# Прогон топ-50 самых сложных смет через AgentHub (Grok vs Hydrogen vs Neon) и пополнение Golden Dataset

Инструкция для отдельной рабочей сессии (координатор: **Gemini 4 Neon, effort: low**).

---

## Цель

1. Отобрать из dev-БД **50 самых сложных смет/документов** (сканы, изображения, крупные/многостраничные PDF, проблемные Excel, сметы с ранее зафиксированными расхождениями `validation_status != 'valid'`).
2. При отсутствии локального файла в хранилище — докачать исходники через рабочий контур прокси + браузер (`agelto-desktop-worker`).
3. Прогнать выборку через **новый конвейер Agelto + AgentHub CLI** (`AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`, Rust `agelto-doc-kit`, Agent-First промпты v2, Compact Wire Format) моделями:
   - **Grok** (`grok` через AgentHub CLI, подписка)
   - **Gemini 4 Hydrogen** (`agy` через AgentHub CLI, подписка)
   - (точечно на спорных/провальных кейсах) **Gemini 4 Neon** (`agy` через AgentHub CLI) — чтобы зафиксировать границу «экономика / точность» для масштабирования на сотни тысяч документов.
4. Сохранить все сырые и сводные отчёты во временной папке `storage/app/benchmark/<run-id>/`.
5. Провести разбор качества и экономики (токены на смету, токены на строку, Row Recall, Exact Numeric Match ±0.01 ₽, Grand-Total Match, процент `valid`, типовые ошибки каждой модели).
6. **Пополнить корпус эталонных смет (`Golden Dataset`)** самыми тяжёлыми и показательными кейсами: сохранить и исходные файлы, и выверенный эталонный JSON-результат в `estimates/files/` + `estimates/gold/` + `estimates/manifest.json` для регрессии и дообучения.

---

## Предусловия перед стартом

1. **Проверить `agelto-doc-kit`:**
   ```bash
   ls -lh tools/doc-kit/target/release/agelto-doc-kit
   # Если бинарник отсутствует:
   cd tools/doc-kit && cargo build --release
   ```
2. **Включить `reference`-пакет и AgentHub в `.env`:**
   ```dotenv
   AGENTHUB_ENABLED=true
   AGENTHUB_ATTACH_REFERENCE_BUNDLE=true
   ```
3. **Проверить AgentHub и синхронизировать цели (`grok`, `agy`):**
   ```bash
   php artisan llm:agenthub:sync
   php artisan llm:reservations:reconcile --dry-run
   ```
   Убедиться, что нужные цели (`grok` и `agy` / `gemini-4-hydrogen`, `gemini-4-neon`) активны (`locally_enabled=true`, `is_available_remote=true`) и у них есть доступный запас 5ч/7д квот.
4. **Проверить браузерный контур (если потребуются докачки с ЕИС):**
   ```bash
   agelto-desktop-worker doctor
   ```
   (Соблюдать `.agents/guidelines.md`: никогда не запускать `profile-open`, только `agelto-desktop-worker daemon` / `profile-start`).
5. **Платный Direct API держать на паузе**, чтобы случайные фоновые задачи не списали баланс OpenAI/Gemini; все запуски делать точечно по списку `selection.json` через AgentHub CLI.

---

## Пошаговый порядок выполнения

### Шаг 1. Отбор топ-50 самых сложных документов из БД

```bash
php artisan ai:benchmark:select-hard \
  --limit=50 \
  --include-all-types \
  --run-id=hard50-$(date -u +%Y%m%d)
```

Команда создаст `storage/app/benchmark/hard50-YYYYMMDD/selection.json` с полями по каждому документу:
- `document_id`, `document_version_id`, `procurement_id`, `procurement_external_id`
- `title`, `filename`, `extension`, `size_bytes`, `page_count`, `ocr_page_ratio`
- `has_local_blob`, `source_url`
- `existing_estimate_id`, `existing_rows_extracted`, `existing_total_amount`, `existing_validation_status`
- `complexity_score`, `complexity_reasons`

Проверьте распределение форматов (сканы/изображения, PDF, Excel, GSFX). При необходимости скорректируйте список так, чтобы в топ-50 попали все ключевые классы сложности (сканы, крупные PDF > 20 стр., сложные 12-графки БИМ/РИМ, ВОР П11.1, КС-2/КС-3, ОС/ССРСС, сметы с авторскими расхождениями).

### Шаг 2. Докачка отсутствующих исходников (где `has_local_blob: false`)

- Для документов с `has_local_blob: false` инициируйте скачивание через штатный конвейер (`desktop_browser` + Session-Broker + прокси).
- Убедитесь, что стадия `prepare` завершилась и файл появился в Storage (повторно проверьте `selection.json`).
- Для всех 50 файлов прогоните быстрый локальный профайлинг `agelto-doc-kit inspect <file>` (для отчёта в `storage/app/benchmark/<run-id>/inspect/`).

### Шаг 3. Последовательный / пакетный прогон через AgentHub (Grok и Hydrogen)

Прогоняйте выборку батчами по 5–10 документов (контролируя 5ч/7д квоты AgentHub и не сваливаясь в rate limit):
1. **Прогон A — Grok (`grok` CLI через AgentHub):**
   - Запуск кандидатных прогонов (`LaunchCandidateAnalysisAction` / `estimate:parse` / очередь Process Core) с явным выбором ExecutionTarget для Grok.
   - По завершении каждого батча сохраняйте компактный результат и диагностику в `storage/app/benchmark/<run-id>/reports/grok/`.
2. **Прогон B — Gemini 4 Hydrogen (`agy` CLI через AgentHub, `effort: low` / `medium`):**
   - Тот же список из 50 документов через Hydrogen.
   - Результаты в `storage/app/benchmark/<run-id>/reports/hydrogen/`.
3. **Контрольный срез C — Gemini 4 Neon (`agy` CLI через AgentHub, точечно 10–15 самых тяжёлых / спорных кейсов):**
   - Запускается на кейсах, где Grok и Hydrogen разошлись по итоговой сумме, потеряли строки или получили `arithmetic_discrepancy_flagged`.
   - Результаты в `storage/app/benchmark/<run-id>/reports/neon/`.

### Шаг 4. Выгрузка сводного отчёта и аудит старшей моделью (Neon)

Соберите единую сводку из БД:
```bash
php artisan ai:benchmark:report storage/app/benchmark/<run-id>/selection.json
```

Команда запишет `storage/app/benchmark/<run-id>/summary.json` с агрегатами по каждой модели:
- количество прогонов / успешных / `validation = valid`;
- суммарные и средние токены (`prompt`, `cached`, `output`, `thinking`, `total`, `tokens_per_row`);
- сравнение `rows_extracted`, `total_amount` и расхождений между Grok, Hydrogen, Neon и прежним baseline.

На основе `summary.json` и отдельных карточек ошибок сформируйте финальный аналитический отчёт `storage/app/benchmark/<run-id>/AUDIT_REPORT.md`:
1. **Точность и надёжность:** где Grok и Hydrogen дают `valid`, а где начинают сыпаться (сканы, >30 стр., сложные шапки, НДС 22%/УСН 5–7%).
2. **Экономика на масштабе (100K+ документов):** матрица маршрутизации «какой класс документа отдавать в $0-трек, какой в Grok, какой в Hydrogen, а где реально оправдан Neon».
3. **Список выявленных багов промптов / `agelto-doc-kit` / парсера**, требующих точечной правки.

### Шаг 5. Пополнение корпуса эталонных смет (`Golden Dataset`)

Отобрать **10–20 самых тяжёлых и показательных смет** из прогона (разные подтипы: плохой скан, перевёрнутый PDF, многосметный PDF, 12-графка БИМ/РИМ с перестановкой граф, ВОР П11.1, КС-2/КС-3, ОС/ССРСС, смета с реальной ошибкой автора):
1. Проверить и выверить эталонный JSON-результат каждого кейса (сверив с оригиналом + `EstimateArithmeticVerifier` + при необходимости наложив подтверждённые RFC 6902 патчи через `EstimatePatchOverlayService`).
2. Сохранить исходные файлы в `estimates/files/`, выверенные эталонные JSON в `estimates/gold/`, и обновить `estimates/manifest.json` + `estimates/eval-splits.json` (через штатные команды `php artisan estimate:fixtures:manifest` / `estimate:fixtures:verify` / `estimate:fixtures:import` / `estimate:gold:import`).
3. Убедиться, что все добавленные эталоны проходят `php artisan estimate:fixtures:verify` и готовы для регрессионного Eval и дообучения моделей.

---

## Правила мониторинга (из `.agents/guidelines.md`)

- Мониторинг длинных прогонов вести **тихо и редко** (таймер `schedule` раз в 2–5 минут, без `sleep`-циклов и без спама простынями логов).
- Не сбрасывать dev БД (`migrate:fresh`), не трогать платный Direct API без явного разрешения.
- Если в ходе прогона потребуются правки в `/home/vostrikov/projects/packages/agenthub/`, обязательно закоммитить и запушить изменения и в `agenthub`, и в `agelto`.
