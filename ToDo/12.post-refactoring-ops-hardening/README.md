# 12. Операционное укрепление конвейера после модульного рефакторинга (Post-Refactoring Ops Hardening)

> [!IMPORTANT]
> **Предусловие выполнения:** эту задачу брать в работу **строго после завершения** `ToDo/11.modular-packages-refactoring/` (выделения `axiomasoft/llm-core`, `axiomasoft/browser-fleet-*` и Capability Packs в `agenthub`), чтобы не создавать конфликтов при переносе сервисов и таблиц.

---

## Контекст (выявлено в бенчмарке `hard50-v1`, декабрь 2026)

В ходе прогона сложных смет через AgentHub вскрылись 3 операционных проблемы, которые критичны для стабильного 24/7-прогона на масштабе 100K+ документов, но не должны смешиваться с текущим рефакторингом пакетов:

1. **Спам-цикл логов в `process-feeder` при `llm_all_routes_exhausted` (~255 МБ/час ≈ 5–6 ГБ/сутки).**
2. **Отсутствие авто-удаления (GC) сырых исходников в MinIO после анализа (`prc_document_blobs`: 47 431 файл, `50 GB`, `deletion_marked_at IS NOT NULL`: `0`).**
3. **Анти-галлюцинационный guard для CLI-агентов при `0 tool calls` (`prompt_tokens + cached_tokens == 8385..8389`).**

---

## Задача 1. Устранить спам-цикл `process-feeder` при `llm_all_routes_exhausted`

### Симптом
Когда активные политики маршрутизации (`llm_routing_policies`) не находят доступного маршрута (например, `direct_api` выключен, а `agenthub_cli` на паузе или все аккаунты в cooldown), демон `process-feeder` каждую секунду проходит по очереди и пишет **на каждый документ** в `system-warnings-*.log`, `alerts-*.log` и `process-*.log`:
- `process.analysis_feeder_skipped {"reason":"llm_all_routes_exhausted"}`
- `PipelineAlert: Telegram канал не настроен, алерт отправлен в лог`

За 1 час набегало `255 МБ` логов (`123M system-warnings` + `93M alerts` + `39M process`), что в сочетании с заполненным диском вызывало `XMinioStorageFull` и остановку `ReceiptStore`.

### Целевое решение (после переезда в `llm-core` + `agelto` Process Core)
1. **Backoff на уровне цикла фидера:** если проверка доступности маршрутов (`SmartTargetResolver` / `llm-core`) возвращает `llm_all_routes_exhausted` для данного `stage`/`purpose`, прекращать перебор остальных документов в текущем тике (`early-break`) и ставить cooldown/backoff цикла на 30–60 секунд (или до события изменения статуса аккаунтов/квот).
2. **Дедупликация и rate-limit алертов (`PipelineAlert`):** однотипный деградационный алерт (`llm_all_routes_exhausted`) по одному и тому же scope/stage отправлять/логировать **не чаще 1 раза в 15 минут** (ключ в Redis/cache с TTL), а сводное событие `analysis_feeder_skipped` — агрегировать счётчиком за интервал, а не по строке на каждый `document_version_id`.
3. **Ротация и лимит логов:** зафиксировать `LOG_DAILY_DAYS=3` (или `max_files`) для `system-warnings`, `alerts`, `process`, `network`, чтобы суммарный объём логов не мог превысить безопасную квоту.

### Критерии приёмки
- При выключенных LLM-аккаунтах и 1000+ работах в очереди рост `storage/logs/` за 1 час — **< 1 МБ** (вместо 255 МБ).
- Unit/feature-тест на `early-break` фидера и дедупликацию `PipelineAlert`.

---

## Задача 2. Автоматический GC и удаление сырых исходников в MinIO после анализа (`prc_document_blobs`)

### Симптом и целевое требование
- На dev-стенде в `prc_document_blobs` накопилось **47 431 файл на `50 GB`**, из них `deletion_marked_at IS NOT NULL`: **`0`**.
- **Требование владельца:** хранить исходные файлы документов на наших дисках после завершения анализа **не нужно** — исходная копия постоянно хранится на самой торговой площадке (ЕИС и др.). Локально должны оставаться только:
  - нормализованные результаты разбора в БД (`prc_estimates`, `prc_estimate_items`, `prc_estimate_totals`, `prc_analysis_document_results` Layer 1 + RFC 6902 Overlay Layer 2),
  - компактные `llm-receipts` (десятки КБ) по их TTL,
  - отдельно защищённые эталоны (`prc_ai_fixtures` / Golden Dataset) и явно закреплённые (`pinned`) пользователем документы.

### Целевое решение
1. **Политика жизненного цикла блобов (`BlobRetentionPolicy`):**
   - После успешной финализации документа (`publication_status = 'published'` или терминального `screening_disposition = 'skip'` / `not_an_estimate`) и истечения настраиваемого grace-окна (например, `BLOB_RETENTION_AFTER_ANALYSIS_HOURS=24`, в prod `1–6` ч) проставлять `prc_document_blobs.deletion_marked_at = clock_timestamp()`.
   - Исключения (никогда не удалять автоматически):
     - блобы, на которые ссылаются активные (незавершённые) `prc_analysis_runs` / кандидатные прогоны;
     - блобы, помеченные как `pinned` / `is_golden_fixture` (эталоны для `estimate:eval:run`).
2. **Идемпотентный GC-воркер / cron-команда (`documents:blobs:gc`):**
   - Батчами (например, по 200 объектов) удаляет физические объекты из S3/MinIO для строк с `deletion_marked_at <= now() - grace_period`, на которые больше нет активных ссылок (`prc_document_versions` / `prc_document_representations`), и фиксирует удаление в БД (очистка `object_key` / установка `deleted_at` с сохранением `blob_hash`/`size_bytes` для дедупликации повторных скачиваний).
   - Для `prc_document_representations` (крупные OCR/XML файлы по 0.5–1.5 МБ): отдельная настраиваемая TTL-политика очистки после `publication` (например, 7 дней).
3. **Прозрачная докачка при ручном повторном анализе после GC:**
   - Если пользователь запускает повторный разбор документа, чей сырой блоб уже удалён GC, система автоматически ставит задачу докачки с площадки через `browser-fleet` / `download`-стадию по `source_url`, после чего продолжает `prepare` → `extraction`.

### Критерии приёмки
- После анализа и истечения grace-периода сырой файл удаляется из MinIO, а `prc_estimates`, Filament UI и повторный re-download продолжают работать штатно.
- Защищённые эталонные фикстуры и активные кандидатные прогоны не затрагиваются GC.
- Покрыто feature-тестами (`BlobRetentionGcTest`).

---

## Задача 3. Анти-галлюцинационный guard для CLI-агентов (`0 tool calls`)

### Симптом (выявлен в Волнах 0 и 3)
На CLI-агентах (`grok-4.7`) все зафиксированные галлюцинации (`est=445`, `est=446`, `est=465`, `est=466`, `est=469`) имели **100% детерминированную сигнатуру**:
- `prompt_tokens + cached_tokens == 8385..8389` (= только размер системного + user промпта, **0 обращений к чтению прикреплённого файла**).
- На всех реальных разборах `prompt_tokens + cached_tokens >= 70 000` (обычно `70K–1.1M`).

### Целевое решение (в связке `agenthub` + `llm-core` + `agelto`)
1. В `agenthub` (в `receipt` / `usage` ответа джобы): отдавать счётчик `tool_calls_count` (количество вызовов инструментов чтения файлов в песочнице) как универсальную метрику без привязки к сметам.
2. В `agelto` (или в подключаемом `OutputGuard` из `llm-core`): если задача отправлялась с вложениями (`attached_document_dialogue`), а агент вернул `tool_calls_count === 0` (или нулевое пересечение числовых токенов/ключевых слов паспорта с `agelto_reference.txt`), отклонять ответ как `ai_response_invalid` (`ungrounded_response`) до публикации и запускать ретрай/эскалацию модели.

### Критерии приёмки
- Ответы CLI-агента с `tool_calls_count === 0` при наличии прикреплённого документа гарантированно не публикуются в `prc_estimates`.
- Покрыто unit-тестами в `agenthub-runners` и `agelto`.

---

## Порядок выполнения (строго после `ToDo/11.modular-packages-refactoring/`)

1. Проверить актуальные пути модулей после переезда `llm-core` и `browser-fleet`.
2. Выполнить **Задачу 1** (остановить рост логов в `process-feeder` + throttle `PipelineAlert` + `LOG_DAILY_DAYS=3`).
3. Выполнить **Задачу 2** (включить `BlobRetentionPolicy` + `documents:blobs:gc` + прозрачную докачку при ручном ре-анализе).
4. Выполнить **Задачу 3** (`tool_calls_count` в `agenthub` + `ungrounded_response` guard в `agelto`/`llm-core`).
5. Прогнать `make core-quality` / `cargo test` и проверить 24-часовой прогон на стабильность диска и логов.
