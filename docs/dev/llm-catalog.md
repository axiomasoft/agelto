---
audience: dev
type: explanation
status: living
---

# Каталог LLM и выбор маршрута

Вызовы моделей идут через единый каталог в базе. Он отвечает на вопрос «какую модель, на каком
аккаунте и каким каналом использовать для этой задачи прямо сейчас». Протокол вызова, учёт
денег и квитанции описаны в [LLM-провайдерах](llm-providers.md); здесь — каталог, выбор цели и
интеграция с AgentHub.

## Сущности

| Сущность | Таблица | Что хранит |
|:--|:--|:--|
| Провайдер | `llm_providers` | `openai`, `gemini`, `agenthub`: драйвер, тип транспорта, базовый URL |
| Модель | `llm_models` | `model_key`, окно контекста, допустимые уровни рассуждения, возможности, цены, дата вывода (`eol_date`) и преемник |
| Аккаунт | `llm_accounts` | Канал исполнения, режим биллинга, статус, лимиты, остаток; секрет не хранится — только имя ключа `credential_key` |
| Цель исполнения | `llm_execution_targets` | Пара «аккаунт + модель» с квотной группой, приоритетом и локальными переопределениями; для AgentHub заполняется синхронизацией, для аккаунтов `direct_api` недостающие пары создаются автоматически ([запуск только с ключом API](parsing/api-key-only.md)) |
| Политика маршрутизации | `llm_routing_policies` | Правило: тип документа × назначение × сложность → модель, канал, режим входа, effort, лимиты страниц и стоимости |
| Снимок квот | `llm_account_quota_snapshots` | Состояние окон 5 ч и 7 дней подписочных аккаунтов |
| Асинхронные операции | `llm_async_operations` | Статус задачи AgentHub и идентификаторы вебхука |

Модели, провайдеры и стартовые политики создаёт `LlmCatalogSeeder` (идемпотентно, `firstOrCreate`:
правки оператора не затираются). Аккаунты и секреты заводит оператор; поставщик секрета —
`config/llm.php` → `credentials`, а значения приходят из окружения (`OPENAI_API_KEY`,
`GEMINI_API_KEY`, `AGENTHUB_CLIENT_TOKEN`, `AGENTHUB_WEBHOOK_SECRET`).

Аккаунт определяют два поля.

| Поле | Значения |
|:--|:--|
| `execution_via` | `direct_api` — прямой API провайдера; `agenthub_cli` — подписка через AgentHub; `agenthub_api` — API через AgentHub |
| `billing_mode` | `metered_api` — оплата по токенам, действуют денежные лимиты; `subscription_quota` — подписка, действуют окна квот 5 ч / 7 дней |

Статусы аккаунта: `active`, `cooldown`, `balance_exhausted`, `quota_exhausted`,
`spend_limit_exceeded`, `auth_expired`, `disabled`. Бесплатный тариф (`free_noncommercial`)
запрещён для обработки смет и не предлагается в форме.

## Выбор цели

`SmartTargetResolver` по запросу (`TargetSelectionRequest`: тип документа, назначение, сложность,
оценка входных токенов, число страниц, нужен ли PDF «глазами») возвращает исполняемую цель или
`AllTargetsExhausted` со временем следующей попытки и списком отказов.

```mermaid
flowchart TD
    R[Запрос: тип × назначение × сложность] --> P[Политики по приоритету]
    P --> C{Следующая цель}
    C --> F{Фильтры доступности}
    F -- отказ --> C
    F -- ок --> M{Лимиты денег и квот}
    M -- отказ --> C
    M -- ок --> S[Оценка и выбор лучшей]
    S --> G[Резерв суммы под блокировкой]
    G --> OK[ResolvedExecutionTarget]
    C -- кончились --> X[AllTargetsExhausted + причины]
    OK -. сбой провайдера .-> H[handleProviderFailure: failover на следующую цель, не более max_failover_hops]
```

Порядок проверок кандидата и коды отказов (видны в диагностике `AllTargetsExhausted`):

| Группа | Коды |
|:--|:--|
| Каталог | `missing_relation`, `banned_model`, `disabled`, `provider_inactive`, `model_eol`, `agenthub_disabled`, `excluded_account`, `pinned_account_mismatch`, `execution_via_mismatch` |
| Возможности | `missing_raw_pdf_vision`, `missing_supports_attachments`, `effort_not_allowed`, `context_window_exceeded`, `openai_max_prompt_tokens_exceeded`, `max_output_tokens_unsupported_on_agenthub`, `paid_api_fallback_disabled` |
| Состояние | `account_cooldown`, `target_cooldown`, `quota_group_cooldown`, `billing_group_balance_exhausted` |
| Квоты подписки | `quota_exhausted`, `quota_5h_headroom_low`, `quota_7d_headroom_low` |
| Деньги (только `metered_api`) | `policy_max_cost_exceeded`, `max_cost_per_document_exceeded`, `insufficient_balance`, `account_daily_budget_exceeded`, `global_daily_spend_cap_exceeded`, `ten_min_spend_guard_exceeded`, `invalid_agenthub_pricing` |

Принципы:

- **Верхняя оценка стоимости.** Для денежных проверок берётся максимально возможная стоимость
  вызова по ценам модели и плану кэша; вызов не стартует, если она не помещается в лимит.
- **Резерв без гонок.** `resolveAndReserve` берёт advisory-блокировки (глобальный бюджет и
  документ) и ставит резерв в одной транзакции, поэтому параллельные воркеры не делят остаток
  дважды.
- **Подписка раньше API.** При `prefer_subscription_quota_over_api` цели AgentHub идут первыми;
  при отключённом `allow_paid_api_fallback` переход на платный API запрещён.
- **Запас квоты.** Цель с остатком окна 5 ч / 7 дней не выше `min_quota_5h_headroom` /
  `min_quota_7d_headroom` пропускается.
- **Особые случаи моделей.** Если страниц больше `gemini_whole_pdf_min_pages` (для сканов —
  больше 111), цели Gemini 4 с чтением целого PDF ставятся в очереди раньше прочих. У OpenAI
  входной промт ограничен `openai_max_prompt_tokens` (барьер 272K); кэширование префикса
  управляется настройками OpenAI.
- **HTTP 402 Gemini Prepay.** При `gemini_prepay_auto_pause_on_402` все аккаунты одной
  `billing_group_id` приостанавливаются до пополнения.
- **Failover.** После сбоя провайдера `handleProviderFailure` классифицирует ошибку, ставит
  паузу цели или аккаунта (`account_cooldown_default_seconds`, если нет `Retry-After`) и выбирает
  следующую цель; всего не больше `max_failover_hops`. Результат неизвестного платного вызова не
  повторяется автоматически.

Лимиты денег и квот меняются в [настройках пайплайна](runtime-settings.md#бюджет-и-лимиты) и
на аккаунте (`daily_budget_micros`, `ten_min_spend_guard_micros`).

## Какие модели для каких задач

Стартовые политики из сидера (приоритет 0 — первая попытка):

| Назначение | Сложность | Первые цели |
|:--|:--|:--|
| `screening` | triage | `gpt-6-luna` (прямой API), затем `gemini-4-hydrogen` |
| `column_mapper` | low | `gpt-6-luna`, затем `gpt-6.1-terra` |
| `discovery` | любая | `gpt-6-luna`, затем `gemini-4-hydrogen` (целый PDF) |
| `extraction` | low / medium / high | диалог через AgentHub (`gemini-4-hydrogen`, `gpt-6.1-terra`), затем прямой API с окнами; для `high` — `gpt-6.2-sol`, `gpt-6.2-astra` |
| `repair` | любая | `gemini-4-neon`, затем `gpt-6.2-sol`, `gpt-6.2-astra` |

Режимы входа (`input_mode`): `windowed_structured` — окна страниц с JSON-схемой,
`whole_pdf_interactions` — целый PDF через Gemini Interactions, `attached_document_dialogue` —
диалог с вложенным файлом через AgentHub, `hybrid_mapper` — выборка строк для маппера колонок.
Фактический набор политик оператор правит в панели («ИИ · Маршрутизация» → «Политики
маршрутизации»); перед включением новую политику проверяют [Golden Eval Gate](ai/golden-eval-gate.md).

## AgentHub

AgentHub — внешний шлюз к подпискам и API моделей. Подключение `default` настраивается окружением:

| Переменная | Назначение |
|:--|:--|
| `AGENTHUB_ENABLED` | Включает интеграцию на уровне окружения (по умолчанию `false`) |
| `AGENTHUB_BASE_URL` | Адрес шлюза |
| `AGENTHUB_CLIENT_TOKEN` | Токен клиента (секрет) |
| `AGENTHUB_WEBHOOK_SECRET` | Секрет подписи вебхуков (секрет) |
| `AGENTHUB_WEBHOOK_URL`, `AGENTHUB_WEBHOOK_CALLBACK_BASE_URL` | Куда шлюз присылает события (по умолчанию `http://app:8080`) |
| `AGENTHUB_BUDGET_ACCOUNT` | Бюджетный счёт подключения (`agenthub-default`) |
| `AGENTHUB_REQUEST_TIMEOUT`, `AGENTHUB_POLL_INTERVAL`, `AGENTHUB_MAX_WAIT_SECONDS`, `AGENTHUB_MAX_UPLOAD_BYTES` | Таймауты запросов (60 с), опроса (5 с), ожидания (540 с) и предел загрузки (50 МиБ) |

Параметры `agenthub_*` в [настройках пайплайна](runtime-settings.md#маршрутизация-llm) задают
поведение маршрутизации и ожидания (вебхуки, опрос, срок восстановления) и действуют сверх
окружения. Для работы нужны оба переключателя: `AGENTHUB_ENABLED` в окружении и `agenthub_enabled` в
панели. Секреты не хранятся в базе.

```mermaid
sequenceDiagram
    participant Sched as scheduler (каждую минуту)
    participant Sync as AgentHubCatalogSynchronizer
    participant Hub as AgentHub
    participant DB as llm_*
    participant Work as Обработчик извлечения
    participant Hook as POST /api/agenthub/v1/webhook

    Sched->>Sync: llm:agenthub:sync
    Sync->>Hub: каталог целей и квоты
    Hub-->>Sync: ревизия, цели, окна 5ч/7д
    Sync->>DB: проверка по JSON-схеме → цели и снимки квот
    Work->>Hub: загрузка вложений и постановка задачи
    Work->>DB: llm_async_operations (uploading → submitting → queued)
    Hub-->>Hook: событие (HMAC-SHA256)
    Hook->>DB: статус операции, ожидающая работа просыпается
    Note over Work,Hub: если вебхук не пришёл — запасной опрос
    Work->>DB: результат принят только при совпадении result_sha256
```

### Контур AgentHub (`host` и `isolated`)

```mermaid
flowchart LR
    AG["Agelto\nAgentHubAsyncGeneration"] -->|"submitWindow"| REF["Текст окна и при необходимости срез PDF"]
    AG -->|"ProviderSendGate"| PM["Proxyma\n(маршрут agenthub)"]
    PM -->|"AGENTHUB_BASE_URL\nhttp://172.20.0.1:8095"| AH["AgentHub Server\n(config/agenthub.host.toml)"]
    AH -->|"execution_mode = host"| HOST["Хостовый CLI\n(agy)"]
    AH -->|"execution_mode = isolated\n(bwrap sandbox)"| ISO["Изолированные CLI\n(codex / grok / claude / gemini)"]
    HOST -.->|"POST /api/agenthub/v1/webhook\n+ result_sha256"| AG
    ISO -.->|"POST /api/agenthub/v1/webhook\n+ result_sha256"| AG
```

- **Нативный хостовый режим:** в локальном стенде AgentHub запускается на хосте с конфигом `config/agenthub.host.toml` (`execution_mode = "host"` для `agy`, `bind_addr = "0.0.0.0:8095"`), а приложение из Docker подключается по `AGENTHUB_BASE_URL=http://172.20.0.1:8095`.
- **Каталог.** `llm:agenthub:sync` раз в минуту обновляет цели и снимки квот. Каталог проверяется
  по схеме `resources/ai/schemas/agenthub_catalog.v1.schema.json`; противоречивый или нарушающий
  политику безопасности каталог отвергается целиком или по отдельным целям с предупреждением.
- **Вебхуки.** `POST /api/agenthub/v1/webhook` проверяет подпись `X-AgentHub-Signature-256`
  (HMAC-SHA256 от `timestamp.тело` секретом `AGENTHUB_WEBHOOK_SECRET`), привязывает событие к
  каноническому `connection_id` (`^[a-z0-9][a-z0-9_-]{0,63}$`) до дедупликации, записи в буфер и
  пробуждения работы. Регистрирует адрес и `connection_id` в шлюзе
  `php artisan llm:agenthub:register-webhook [--connection=default] [--url=…]`.
  Без параметра `connection` получатель выбирает `default`. Для остальных подключений
  адрес должен содержать один `?connection=<id>`. Пустые, повторные и составные значения
  отклоняются. Подписываются исходные байты JSON с полями `event_id`, `job_id`, `status` и
  `connection_id`. При регистрации Agelto отправляет `url` и `connection_id` в `POST /v1/webhooks`.
  Старый ответ `GET /v1/webhooks` без идентификатора позволяет найти запись по URL, но не
  подтверждает переход отправителя. Перед включением строгого режима проверьте привязку
  существующей записи в AgentHub и доставку нового подписанного события.
  Порядок перехода к обязательному подписанному `connection_id`:
  1. выкатить совместимый приёмник Agelto с `AGENTHUB_WEBHOOK_REQUIRE_SIGNED_CONNECTION=false`;
  2. обновить отправитель AgentHub, чтобы он подписывал и отправлял `connection_id` в теле события;
  3. сверить `id`, `url`, `connection_id` в `GET /v1/webhooks` по каждому подключению. Миграция 0012
     сохраняет регистрацию и ключ, извлекает канонический идентификатор из единственного
     `?connection=<id>`, остальным назначает `default`. При расхождении оставьте polling
     и проверьте адрес до переключения. Новая попытка доставки берёт подключение из той же
     регистрации, сохраняет `event_id` и подписывает тело заново. На тестовом задании проверьте
     однократное пробуждение, повторную доставку и отсутствие 401. Дождитесь обработки старых
     событий. Не записывайте тела и секреты в журнал и не удаляйте регистрацию с очередью;
  4. включить `webhook_require_signed_connection` (`AGENTHUB_WEBHOOK_REQUIRE_SIGNED_CONNECTION=true`)
     для подключения. Для отката сначала выключите строгий режим, обновите кэш конфигурации
     и перезапустите получателей. Затем верните предыдущий отправитель, сохранив колонку,
     регистрации и очередь. Проверьте доставку по идентификаторам событий и штатный polling задания.
- **Статусы операции.** `uploading`, `submitting`, `queued`, `ingesting`, `running`, `validating`,
  `repairing` — в работе; `completed`, `failed`, `validation_failed`, `cancelled` — конечные;
  `unknown_outcome` — исход неизвестен, повторная отправка запрещена до восстановления.
- **Восстановление.** Потерянный ответ о постановке находится по UUID физического вызова;
  результат принимается только при совпадении `result_sha256`. Срок — `agenthub_recovery_max_hours`.
- **Failover и классификация ошибок.** `AgentHubReceiptPolicy` реализует `HeaderAwareReceiptPolicy`
  и зарегистрирован для `agenthub`, `agy`, `grok`, `codex`, `claude`. При отказе терминального чека
  `AgentHubAsyncGeneration` разбирает `attempts[].error_code` / `error_code` через строгий
  `ProviderErrorCode`, при переключении цели оконный план сохраняется.
- **Вложения.** Для новых смет [передаётся фрагмент окна](parsing/provider-wires.md).
  Только для прежних диалоговых заданий `LegacyAttachmentTransport` может прикладывать
  `agelto_reference.txt` при `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`.
  Ответы в компактном формате (`agelto_compact_estimate_result.v3.schema.json`) детерминированно
  разворачиваются в каноническую модель через `WireToCanonicalHydrator`.
- **Первый запуск.** Подготовьте цель и бюджетный период командой
  `process:sync-analysis --agenthub=default --period-start=… --period-end=… --cap=0 --reason=…`,
  привяжите маршрут Proxyma к провайдеру `agenthub`, затем выполните `llm:agenthub:sync`.

## Биллинг и учёт

- **Честные токены и отказ от фейковых цен.** Для каждого вызова фиксируются фактические токены
  (`uncached_input`, `cached_input`, `output`, `thinking`). Для подписочных каналов
  (`subscription_quota` — AgentHub CLI) стоимость в админке отображается как `— (подписка)` вместе
  со счётчиками вызовов и токенов. Для `metered_api` источником правды по суммарному расходу служит
  API провайдера (`provider_reported_spent_micros`), а локальные оценки леджера помечены как справочные.
- **Сверка и освобождение зависших резервов.** `llm:reservations:reconcile [--account=…] [--older-than-hours=24] [--dry-run]`
  инспектирует и освобождает просроченные `unknown`-резервы с неизменяемой записью аудита
  `release_stale_unknown_reserve` в `llm_financial_actions` и пересчётом `ledger_reserved_micros`.
- **Защита баланса и авто-пауза.** `OpenAiReceiptPolicy`, `GeminiAssetReceiptPolicy` и
  `AgentHubReceiptPolicy` классифицируют ошибки исчерпания баланса/квоты через строгий `ProviderErrorCode`.
  При деактивации последнего активного (`selectable()`) аккаунта — как при HTTP-ошибке, так и в
  `ProviderBillingSyncService::runSpendGuard()` — стадии `documents:stage:screening` и
  `documents:stage:extraction` автоматически ставятся на паузу (`prc_control_scopes`).
  Действие «Активировать» в Filament (`ActivateLlmAccountAction`) возвращает аккаунт в работу и
  опционально снимает авто-паузу со стадий анализа.
- `llm:billing:sync [--days=7]` (раз в час) сверяет расходы OpenAI через Costs API организации
  (`OPENAI_ADMIN_KEY`), применяет защитные лимиты: расчётный остаток аккаунта (пополнения минус учтённые расходы) при
  нуле ставит аккаунт на паузу, при низком остатке шлёт алерт. Пороги — `low_balance_warn_usd`, `low_balance_critical_usd`, `billing_reconcile_drift_warn_pct`,
  `unknown_exposure_cap_usd`.
- Ручная сверка с выгрузкой биллинга — `llm:cost-reconcile`, отчёт расходов — `llm:cost-report`
  ([runbook](runbooks/billing-reconcile.md)).
- Пополнение вносится на странице «Управление парсингом смет» действием «Зафиксировать
  пополнение» (идемпотентно по `submission_id`).
- **Квитанции.** Сырой ответ провайдера сохраняется неизменяемым объектом `ReceiptStore` (S3,
  префикс `llm-receipts/v2`, диск `LLM_RECEIPTS_DISK`; сжатие zstd/gzip, безопасно для не-UTF-8,
  читаются и прежние версии). Объектный ввод-вывод не выполняется под блокировками БД.

## Клиенты провайдеров

| Клиент | Протокол |
|:--|:--|
| `OpenAiResponsesClient` | OpenAI Responses API: строгие структурированные ответы, `store=false`, явный кэш промта, PDF как `input_file` |
| `GeminiInteractionsClient` | Gemini 4 Interactions API: нарезка PDF по страницам, строчные уровни рассуждения, JSON-схема |
| `GeminiGenerateContentClient` | Прежний протокол Gemini `generateContent` |
| `AgentHubWireCodec` | Диалоговые задачи AgentHub |

Клиенты только кодируют запрос и разбирают ответ; HTTP выполняет общий транспорт после
совместного финансового и сетевого разрешения.
