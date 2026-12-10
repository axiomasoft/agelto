# Задача 3: Ранжирование ошибок, контур карантина/разбора и диагностика падений в БД

## Контекст
В продакшене основной поток парсинга и анализа документов не должен «биться головой об стену» на проблемных документах (OOM, структурные сбои, невалидные ответы, вечные отсрочки). Нужна чистая архитектура без ad-hoc костылей и достаточно информативное (но умеренное) логирование падений в БД для последующего отдельного разбора.

## Цели
1. **Чёткое ранжирование ошибок**:
   - *Retryable / transient* — разрешают автоматический перезапуск в основном потоке (с понятным потолком и отсечкой вечных `StageDeferred`).
   - *Non-retryable / quarantine* — изолируются в понятном статусе/очереди (`quarantine_tier`, `quarantined_at`), не тормозят основной поток и передаются в отдельный контур разбора/replay.
2. **Расширение существующего ledger в БД (без лишних таблиц)**:
   - `prc_process_attempts`: `failure_class`, `error_code`, `error_summary` (санитизированное, ≤ 512 симв.), `peak_memory_bytes`, `failure_context jsonb` (+ `failure_context_schema_version`).
   - `prc_process_work`: `last_error_code`, `last_failure_attempt_id`, `quarantine_tier` (`auto_retry_exhausted | structural | resource_limit`), `quarantined_at` (с частичным индексом для воркера разбора), `consecutive_deferrals`.
   - `prc_process_transitions`: заполнять уже существующие `details jsonb` + `details_schema_version = 1` при переходах в `blocked`, `failed_item`, `deferred`, `interrupted`.
   - `llm_provider_calls`: `failure_code`, `timeout_phase` (`connect | tls | response | unknown`) с обновлением триггера `llm_request_identity_guard()`.
   - Навести порядок с `prc_documents` (`failed_permanently`, `last_error_at`) — зафиксировать единый источник правды.
3. **Отдельный контур разбора (quarantine / replay)**:
   - Спроектировать (и при готовности реализовать) механизм выборки, группировки и безопасного перепрогона упавших случаев (например, другим рецептом/моделью/лимитом) без влияния на основной поток.
4. **Дополнительно**: убрать `withoutProbeBudgets()` из `ProviderNetwork` (перенести изоляцию в Proxyma) и проверить память `EstimateWriter`/`PublicationRepository` (`supervisor-process-publication`).

## Обязательная прозрачность причин отказа (из уточнения пользователя)
По каждому проблемному документу/смете из логов исполнения и БД должно быть однозначно понятно, **что именно пошло не так и какие дальнейшие шаги** (например, экстремальный размер файла, невозможность дальнейшего дробления на куски, отказ API провайдера, таймаут после TLS):
- фиксировать метаданные входа/чанка (`file_size_bytes`, `page_count`, `window_span`, достигнут ли минимальный размер чанка);
- при запросах через API-ключ обязательно сохранять точный `http_status`, машинный код ошибки провайдера, `finish_reason`, фазу таймаута (`connect | tls | response | unknown`) и санитизированный фрагмент ответа/ошибки провайдера.

## Найденный на живом стенде системный баг: утечка `pxm_budgets.inflight` при `unknown_after_authorization`
- При каждом обрыве/таймауте OpenAI в `unknown_after_authorization` счётчик `pxm_budgets.inflight` не освобождается (или зависит от `reconcile`, который может быть в `degraded`).
- Через ~50 `unknown` бакеты `origin:*` и `egress-origin:*` упираются в `inflight = 50 / 50`, намертво блокируя все запросы `screening` и `extraction` по `capacity_wait`.
- Нужно: гарантированно освобождать `inflight` при переходе permit в терминальный `unknown_after_authorization` / по истечении `expires_at` (плюс автосверка `inflight` в `reconcile`).
