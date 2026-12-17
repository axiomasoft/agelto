---
audience: dev
type: architecture
status: proposed
---

# Единый исходящий контур `Proxyma ↔ BrowseHub`

> Документ фиксирует целевую архитектуру единого контура управления, лимитирования и обратной связи между `axiomasoft/proxyma-core` (контроллер маршрутов, GCRA-бюджетов, квот и здоровья) и `axiomasoft/browsehub-core` / `browsehub-worker` (удалённое браузерное и broker-исполнение).

---

## 1. Диагноз текущего состояния (AS-IS)

Сейчас в системе действуют **два независимых исходящих контура**, разделяющих одни и те же VDS-прокси и внешние IP (`egress_key`), но не имеющих общего учёта, блокировки и обратной связи.

### Ключевые архитектурные разрывы

| Область | Текущее состояние (AS-IS) | Последствие |
|:--|:--|:--|
| **Точка входа и допуск** | PHP HTTP (`CallerOutbound::execute`) идёт через `Proxyma` (`RouteSelector` → `ReservationService` → `ClaimSend`). Браузерные/гибридные задачи из `EisListingSource::fetch`, `EisDetailSource::executePlan`, `StatusRefreshHandler` → `EisDetailSource::refresh` (`DesktopBrowserListingTransport::fetch`) и `DownloadHandler` (`AgeltoBrowseHubTasks::enqueueDocumentForWork`) уходят в `bh_tasks` через `ProxyPool::acquire` (`prc_proxy_pool`, по умолчанию `16` слотов) в обход `pxm_budgets`. | Настроенные в `EisDefinition` и `config/platforms/eis.php` лимиты (`origin_budget` 50/мин, `route_origin_budget` и `egress_origin_budget` 10/мин, `max_inflight = 1`) при режиме `desktop_browser` / `browser_only` не работают. |
| **Нахлёст стадий и станций** | В `EisCrawlerProxySeeder` одни и те же маршруты включены во все пулы (`eis.audit`, `eis-listing`, `eis-detail`, `eis-download`, `default`). При выдаче задачи `TaskController::next` + `TaskRepository::claimNext` берут локальный `pg_advisory_xact_lock('browsehub:claim:...')` только по `(workstation_id, profile_name)` и проверяют `ProxymaRouteAdapter::describeRoute` (`CircuitState::Open`). | HTTP-попытка `OutboundExecutor`, задачи `listing`/`detail`/`status_refresh`/`download` и несколько станций могут одновременно бить в один и тот же `route_id` и внешний IP (`egress_key`), превышая `max_inflight = 1` и RPS. |
| **Слепота локального прокси** | `browsehub-core/src/proxy.rs` (`ProxyManager::forward_via_upstream`, `forward_via_socks5`) после `CONNECT` / `SOCKS5` handshake запускает слепой `tokio::io::copy_bidirectional`. Воркер выставляет глобальный `MAX_PROXY_CONNS = 128` на профиль без привязки к активной аренде, без локального GCRA/pacing и без фильтрации доменов. | Прокси не видит URL, тип ресурса, число параллельных HTTP-запросов браузера, редиректы и коды `429`/`403`/`challenge` внутри TLS-туннеля. |
| **Фильтрация ассетов и L7-сигналы** | В `yandex_mv3` ресурсы `image`, `media`, `font` блокируются DNR, но в `chromium_cdp.rs` (`execute_in_target`) включены только `Page.enable` и `Network.enable` без блокировки ассетов и аналитики, а проверка ответа в `NavWaitState` идёт только по `main_request_id`. В `session_broker.rs` ответ `429`/`403` без маркера `ChallengeRequired` возвращает `FallbackRecommended("http_429")` с немедленным повтором на том же маршруте через браузер. | Браузер делает лишние подзапросы через VDS (ассеты, трекеры), а при `429` сразу догружает тот же IP браузером вместо паузы. |
| **Разрыв обратной связи (Feedback Void)** | При `TaskController::fail`, `TaskController::upload`, `WorkstationSyncController::ack` ошибки (`http_429`, `http_403`, `challenge_blocked`, `proxy_auth_failed`, `socks5_reply_*`) пишутся лишь в `bh_tasks` и `bh_profile_bindings`. `CompletionCoordinator::recordOutcome`, `pxm_observations`, `HealthRepository::apply` и `CooldownService::extend` не вызываются. | `Proxyma` не видит `429`, `403`, отказов прокси и реального RPS браузера; `pxm_budgets.cooldown_until` не продлевается, цепь `pxm_route_health` не открывается. |
| **Устаревание `Open` и события здоровья** | `ProxymaRouteAdapter::isSnapshotUnhealthy` при `openUntil <= now` сразу возвращает `false` (считает маршрут здоровым) без `ProbeCoordinator` (`half_open`). `SyncBrowserProfileOnCatalogMutation` подписан только на события каталога, а `HealthRepository` / `CooldownService` не публикуют доменные события здоровья. | После cooldown возможен лавинный возврат всех профилей без канареечной пробы, а при открытии цепи в `pxm_route_health` станция узнаёт об этом только при следующем `/config` опросе, без немедленного push через `ControlOutbox`. |
| **Фрагментация сессий и холодный старт** | `SessionStore` в `daemon.rs` и `profile_cookies` в `chromium_cdp.rs` живут только в RAM; в `yandex_mv3` (`syncSessionCookies`) экспорт в `daemon` шлёт строку `cookie_header` без структуры CHIPS (`partitionKey`). При `ChallengeRequired` в `daemon.rs` вызывается немедленный `session_store.invalidate`. Нет координации прогрева между профилями. | Рестарт `browsehub-worker` или смена драйвера сбрасывает все сессии, провоцируя одновременный шторм прохождения `antibot`/`challenge` всеми профилями. |

---

## 2. Целевая архитектура (TO-BE)

### Несущие принципы

1. **Единый арбитр допуска и квот — `Proxyma`:** ни один запрос к целевому источнику (через PHP HTTP, `session_broker`, `chromium_cdp` или `yandex_mv3`) не выполняется без активного `pxm_permits` и удержанных слотов `pxm_budgets` (`origin:`, `route-origin:`, `egress-origin:`, `traffic:`).
2. **Жёсткий `max_inflight = 1` на `(route_id, egress_key)` во всех контурах:** физическая сериализация происходит в PostgreSQL на строках `pxm_budgets` (`FOR UPDATE`), что автоматически синхронизирует `OutboundExecutor`, все профили BrowseHub и все рабочие станции.
3. **Двухслойный контроль трафика (L4 Gate + L7 Hooks) без взлома E2E TLS:** браузер сохраняет нативное TLS-соединение до площадки (совместимость с доверительными сертификатами НУЦ Минцифры и TLS-отпечатком), а отсечение шума/ассетов и мгновенный захват `429`/`403`/`challenge` выполняются локальным L4-гейтом (`proxy.rs`) и штатными L7-перехватчиками (`session_broker`, CDP `Network`/`Fetch`, MV3 `DNR`/`webRequest`).
4. **Замкнутая петля обратной связи (`worker → Proxyma → ControlOutbox → worker`):** каждый завершённый/проваленный `bh_tasks` и каждое критическое событие (`429`, `403 WAF`, `407`, `socks5_rejected`) формируют `AttemptResult` в `CompletionCoordinator::recordOutcome()` → `pxm_observations` → `HealthRepository` / `CooldownService` → мгновенный `ControlOutbox` push в `browsehub-worker`.
5. **Разделённый жизненный цикл сессии и защита от холодного шторма:** `Warmup Coordinator` ограничивает параллельные холодные прогревы (`warmup-origin:*`), `429` никогда не инвалидирует валидные `challenge`-куки, а зашифрованный локальный vault (`EncryptedSessionVault`) устраняет потерю сессий при рестарте демона.

### Общая топология целевого контура

```mermaid
flowchart TB
    Work["Process Core: Listing / Detail / StatusRefresh / Download"] --> UnifiedIngress["BrowseHub / Outbound Unified Ingress"]
    UnifiedIngress -->|"HTTP path"| HttpExec["OutboundExecutor + ClaimSend"]
    UnifiedIngress -->|"Browser / Broker path"| BhEnqueue["TaskQueueService + pxm_operations + pxm_demands"]
    BhEnqueue --> BhQueue[("bh_tasks + bh_pxm_task_leases")]

    WorkerClaim["browsehub-worker: POST /tasks/next"] --> BridgeGate["BrowseHubAdmissionGate (ProxymaRouteSelector + ReservationService + ClaimSend)"]
    HttpExec --> PxmBudgets[("pxm_budgets: origin / route-origin / egress-origin / traffic / warmup")]
    BridgeGate --> PxmBudgets
    BridgeGate --> BhQueue

    WorkerClaim -->|"permit_id + attempt_id + egress policy"| WorkerExec["browsehub-worker Runtime"]
    subgraph WorkerBox["browsehub-worker (на рабочей станции)"]
        WorkerExec --> SessionGate["SessionState + EncryptedSessionVault (RAM + AEAD TTL)"]
        SessionGate -->|"warm + CHIPS jar"| Broker["session_broker (reqwest L7)"]
        SessionGate -->|"cold / JS / challenge"| Cdp["chromium_cdp (CDP Fetch/Network hooks)"]
        SessionGate -->|"interactive / fallback"| Mv3["yandex_mv3 (DNR + webRequest + offscreen)"]
        Broker --> ProxyL4["proxy.rs (L4 Allowlist + ActiveLeaseGate + Telemetry)"]
        Cdp --> ProxyL4
        Mv3 --> ProxyL4
        Broker -->|"L7 events"| TelemetryBuf["Worker Telemetry Reporter"]
        Cdp -->|"L7 events"| TelemetryBuf
        Mv3 -->|"L7 events"| TelemetryBuf
        ProxyL4 -->|"L4 events"| TelemetryBuf
    end

    ProxyL4 -->|"SOCKS5 / HTTPS (E2E TLS)"| Vds["VDS Proxy (egress IP)"]
    Vds --> Origin["Target Origin (zakupki.gov.ru)"]

    TelemetryBuf -->|"POST /telemetry/events + upload/fail receipt"| OutcomeBridge["BrowseHubTaskOutcomeRecorder"]
    OutcomeBridge --> Completion["Proxyma CompletionCoordinator::recordOutcome"]
    Completion --> HealthObs[("pxm_observations + pxm_route_health + pxm_budgets.cooldown_until")]
    HealthObs -->|"RouteHealthTransitioned / CooldownExtended"| SyncHealth["SyncBrowserProfileOnHealthChange"]
    SyncHealth --> Outbox["ControlOutbox (Centrifugo Push)"]
    Outbox -->|"sync_required / route_cooldown / block"| WorkerExec
```

### Сквозная последовательность выполнения задачи с перехватом `429`

```mermaid
sequenceDiagram
    participant W as "browsehub-worker"
    participant API as "TaskController + AdmissionGate"
    participant PXM as "Proxyma (Budgets / Permits / Health)"
    participant PRX as "proxy.rs (L4 Gate)"
    participant ENG as "Engine (Broker / CDP / MV3)"
    participant VDS as "VDS -> Origin"

    W->>API: "POST /tasks/next (profile, session_snapshot)"
    API->>PXM: "reserve + claimSend (route_ref, origin, egress, traffic_class)"
    alt "inflight=1 или cooldown_until > now или open circuit"
        PXM-->>API: "DemandWait (rate_wait / capacity_wait / cooldown)"
        API-->>W: "204 No Content (Retry-After: ms)"
    else "Разрешение выдано (pxm_permits = authorized)"
        PXM-->>API: "ClaimCandidate (permit_id, attempt_id, expires_at)"
        API-->>W: "200 OK (task + lease_meta + egress_policy)"
        W->>PRX: "open_lease_window(profile, task_id, lease_until)"
        W->>ENG: "выполнить fetch с блокировкой ассетов"
        ENG->>PRX: "CONNECT target:443 (allowlist OK, lease OK)"
        PRX->>VDS: "SOCKS5 CONNECT + TLS (E2E)"
        VDS-->>ENG: "HTTP 429 Too Many Requests (Retry-After: 120)"
        ENG-->>W: "fast-abort (http_429, retry_after=120s, l7/l4 metrics)"
        W->>PRX: "close_lease_window(task_id)"
        W->>API: "POST /tasks/{id}/fail + telemetry_receipt"
        API->>PXM: "CompletionCoordinator::recordOutcome(AttemptResult::delivered(429))"
        PXM->>PXM: "release inflight=0 + pxm_observations + cooldown_until=now+120s"
        PXM-->>API: "OriginCooldownExtended event"
        API-->>W: "ControlOutbox push (route_cooldown -> локальный backoff профиля)"
    end
```

---

## 3. Опора 1: Единая точка входа, квотирование и сериализация (`max_inflight = 1`)

### 3.1. Архитектурное разделение ответственности пакетов

Чтобы не смешивать доменные границы (`browsehub-core` не зависит от `proxyma-core`, вся связка живёт в `browsehub-proxyma-bridge` и адаптерах `agelto`), допуск оформляется через SPI-контракт в `browsehub-core`:

- Новый интерфейс в `browsehub-core`: **`TaskClaimAdmissionGate`** (или расширение `TaskLeaseGate` до pre-claim + release контракта: `authorizeClaim(ClaimContext): ClaimGrant|ClaimWait`, `renewClaim(...)`, `settleClaim(...)`).
- Реализация в `browsehub-proxyma-bridge`: **`ProxymaTaskAdmissionGate`**, использующий расширение `proxyma-core` для удалённых исполнителей (**`RemoteExecutionBridge`**).
- **Почему `RemoteExecutionBridge` в `proxyma-core` обязателен:** таблицы `pxm_observations`, `pxm_route_health`, `pxm_budgets` и `pxm_permits` защищены триггерами (`PackageSchema`, `ReservationSchema`, `protect_health_facts`), которые разрешают запись только при наличии валидной цепочки `pxm_operations → pxm_demands → pxm_permits → pxm_attempts` с зафиксированным `snapshot` и `wire_fingerprint`. Попытка обновлять здоровье или cooldown «сбоку» прямым SQL сломает инварианты Proxyma и упрётся в триггеры.

### 3.2. Постановка задачи и квотирование по классам трафика

1. **Вывод `ProxyPool` (`prc_proxy_pool`) из критического пути BrowseHub:**
   - Сейчас `AgeltoBrowseHubTasks::enqueueWithLink()` вызывает `ProxyPool::acquire($lease)`. Глобальный счётчик `16` слотов никак не связан с числом живых маршрутов VDS (`5..N`) и порождает очередь из «слепых» задач.
   - В целевой схеме `AgeltoBrowseHubTasks` прекращает использовать `prc_proxy_pool` для задач с маршрутизацией в Proxyma (очередь держится в `bh_tasks` + `pxm_demands` с `max_pending_demands_per_origin = 64` или конфигурируемым порогом backlog на origin, как уже предусмотрено в `config/outbound.php`).
2. **Фиксация намерения (`Intent`) при `enqueue`:**
   - В `bh_tasks` (через `context_payload` и/или явные nullable-колонки `traffic_class`, `target_origin`) записываются:
     - `target_id` (UUID цели в Proxyma из `prc_proxyma_target_links`),
     - `traffic_class`: `archive_listing` | `fresh_listing` | `detail` | `status_refresh` | `download`,
     - `source_stage`: `listing` | `detail` | `status_refresh` | `download`,
     - `warm_priority`: предпочтение тёплого маршрута (или `probe_required`),
     - `operation_deadline_at`.
3. **Разделение ёмкости между стадиями (`TrafficSharePolicy` + приоритизация claim):**
   - `Proxyma` уже имеет механизм `TrafficSharePolicy` (`traffic:<origin_hash>:<class>` в `pxm_budgets`, `pxm_quota_windows`, `pxm_quota_reservations`).
   - Профиль `status_refresh` ограничивается долей `status_capacity_percent` (`config/outbound.php`, 30%), а `config/proxyma.php` явно задаёт `traffic_shares` и `health_cooldown_scopes => ['route-origin', 'egress-origin']` (сейчас по умолчанию пусты), чтобы 429-отклики продлевали `cooldown_until` не только на весь `origin:`, но и точечно на `route-origin:` и `egress-origin:`.
   - В выборке `TaskRepository::claimNext()` порядок `ORDER BY` заменяет чистое `created_at` на взвешенный приоритет: `1) probes/warmup`, `2) detail / status_refresh (по лимитам доли)`, `3) download`, `4) archive_listing` (или через конфигурируемую `TaskOrderingStrategy`), исключая ситуацию, когда очередь из тысяч документов блокирует `listing` и `detail`.

### 3.3. Двухфазный алгоритм `POST /api/browsehub/v1/tasks/next`

Чтобы исключить deadlock и лишнее удержание PostgreSQL-блокировок на `pxm_budgets`:

1. **Фаза A (внутри `WorkstationSyncService::checkClaimEligibility`, без записи в БД):**
   - Проверка `workstation.enabled`, `binding.apply_status == 'applied'`, совпадение `applied_generation === desired_generation`.
   - Быстрое отсечение на уровне кэша/снимка:
     - маршрут `binding.route_ref` в `pxm_route_health`:
       - если `state == 'open'` и `open_until > now` → возврат `204` + `Retry-After` (до `open_until`);
       - если `state == 'open'` и `open_until <= now` → разрешён вход только как **единичный `half_open` probe** через `ProbeCoordinator::claim()`;
       - если `state == 'half_open'` и активен чужой `probe_token` (`probe_until > now`) → отказ до завершения пробы;
       - если `reason_code` начинается с `credential_hold` → отказ (`blocked`).
     - проверка `pxm_budgets.cooldown_until` по `route-origin` / `egress-origin` / `origin` → если `cooldown_until > now`, возврат `204` + `Retry-After` без взятия блокировок.
2. **Фаза B (атомарное бронирование и выдача аренды):**
   - Под короткой транзакцией ищется до `K` (например `5`) кандидатов `bh_tasks` (под `AgeltoProcessCoreTaskGate` и `SKIP LOCKED`) или подходящая задача для `pinned_route_id`.
   - `RemoteExecutionBridge::authorizeForRemoteWorker()` выполняет:
     1. Создание/переиспользование `pxm_operations` (owner = `prc_process_work` с `owner_generation`, для канарейки `DemandPurpose::Probe` — через `ProbeCoordinator::claim()`).
     2. Подготовку `WireRequest` с целевым `target_url`, `WireSealer`, и `RouteSelection` строго на **`route_id = binding.route_ref`** (без перебора случайных маршрутов, так как конкретный `profile_name` воркера физически привязан к этому `route_ref`!).
     3. Прохождение `DemandQueue::enqueue()` → `ReservationService::reserve()` → `ClaimSend::prepare()` & `claimSendLocked()`.
     4. На этом шаге `ReservationService` блокирует в детерминированном порядке строки `pxm_budgets` (`origin:`, `route-origin:`, `egress-origin:`, `traffic:`, и при холодном старте — `warmup-origin:`).
   - **Гарантия `max_inflight = 1`:**
     - `OutboundExecutor` (PHP HTTP) и `ProxymaTaskAdmissionGate` (BrowseHub) конкурируют за **одну и ту же строку** `pxm_budgets` (`route-origin:<route_id>:<origin>` и `egress-origin:<egress_key>:<origin>`, `max_inflight = 1`).
     - Если любой из контуров держит активный `permit` (`inflight = 1`), второй немедленно получает `DemandWait('capacity_wait')` и не может начать сетевой обмен.
     - Это также закрывает коллизию между двумя разными `route_id` на одном физическом сервере/IP (общее значение `egress_key` → общая строка `egress-origin:*` в `pxm_budgets`) и между несколькими `browsehub-worker` станциями.
   - При получении `ClaimCandidate` транзакция фиксирует `bh_tasks.status = 'leased'`, пишет запись связи в `bh_pxm_task_leases` (`pxm_permit_id`, `pxm_attempt_id`, `route_id`, `egress_key`, `expires_at`) и выдаёт задачу воркеру.
   - **Контроль GCRA внутри одного `bh_tasks`:** в `egress_policy` ответа `/tasks/next` передаётся интервал и бюджет подзапросов (`permit_ttl_seconds`, `max_subrequests`), чтобы воркер завершил задачу до `pxm_permits.expires_at - permit_cleanup_reserve_seconds`.

### 3.4. Согласованный `heartbeat`, таймауты и `reconcile`

- `POST /api/browsehub/v1/tasks/{task}/heartbeat`: помимо обновления `bh_tasks.lease_until`, продлевает `pxm_operations.deadline` (в рамках потолка `max_deadline_seconds` для стадии) и обновляет `bh_pxm_task_leases.last_heartbeat_at`.
- `TaskRepository::expireExhaustedLeases()` и `RecoveryReconciler` / `ProxymaReconcileCategory`:
  - Если воркер умер и `lease_until` истёк, `expireExhaustedLeases()` вызывает `BrowseHubTaskOutcomeRecorder::recordTimeoutOrAbandon()`, который закрывает `pxm_permits` как `unknown_after_authorization` / просроченный с обязательным вызовом `BudgetRepository::release()` — счётчик `pxm_budgets.inflight` гарантированно возвращается к `0` даже при падении станции.
  - Инвариантное правило Proxyma: `pxm_permits.expires_at >= bh_tasks.lease_until + permit_cleanup_reserve_seconds` (`30с`), чтобы `Reconciler` Proxyma не закрыл `permit` раньше истечения аренды задачи в BrowseHub.

---

## 4. Опора 2: Контроль браузерного трафика (`proxy.rs` + L7 Hooks ↔ `Proxyma`)

### 4.1. Почему нельзя делать наивный TLS MITM в `proxy.rs`

Хотя заманчиво расшифровывать HTTPS прямо в `browsehub-core/src/proxy.rs`, для целевых площадок уровня ЕИС это создаёт два тяжёлых риска:
1. **Доверие к УЦ и пиннинг:** площадки используют сертификаты НУЦ Минцифры (`docker/php/certs/russian-trusted-ca.pem`, SPKI-хеши для `chromium_cdp`, системное доверие `yandex_mv3`). Локальный MITM требует внедрения недоверенного локального root CA внутрь управляемых браузерных профилей, ломая строгую модель изоляции доверия.
2. **TLS-отпечаток (JA3/JA4):** перехват на Rust-сокете подменяет TLS handshake браузера (Chromium / Yandex Browser) на `rustls`, что само по себе провоцирует более агрессивный `antibot`/`challenge`.

**Решение — двухслойный контроль (L4 Gate в `proxy.rs` + нативный L7 Hook в каждом тире) с сохранением E2E TLS от браузера до origin.**

### 4.2. Слой L4 в `browsehub-core/src/proxy.rs`

`ProxyManager` перестаёт быть «простым TCP-перекладчиком» и вводит 4 жёстких правила до открытия upstream SOCKS5/HTTP соединения:

1. **Active Lease & Warmup Gate (fail-closed):**
   - Для каждого профиля в `ProxyManager` появляется атомарное состояние `ProfileLeaseWindow { active_task_id, allowed_hosts, mode: Idle | Task | Warmup, expires_at }`, которое `daemon.rs` открывает ровно на время выполнения задачи `bh_tasks` (или одиночного warm-up слота) и закрывает сразу после получения ответа / отмены.
   - При `mode == Idle` (или истёкшем `expires_at`) любые попытки фоновых вкладок, service workers или автообновлений браузера открыть `CONNECT` к целевым доменам **мгновенно отклоняются локально (`403 Forbidden`, `X-BrowseHub-Proxy-Error: no_active_lease`)** без касания VDS-прокси!
2. **Strict Destination Policy (`allowed_hosts` / `blocked_host_patterns`):**
   - Конфигурация приходит в `GET /config` (`egress_policy`) и дополняется `task.allowed_redirect_hosts` на время задачи.
   - Перед вызовом `socks5_handshake` / `CONNECT`, `proxy.rs` проверяет `dest_host`:
     - Всё вне allowlist (телеметрия браузеров `*.yandex.ru`, `mc.yandex.ru`, `*.google-analytics.com`, `update.googleapis.com`, шрифты/CDN, `detectportal.*`, случайные внешние ссылки) **отвергается на месте (`403`, `host_blocked_by_policy`)**.
     - Исключение — только разрешённые `crl_urls` / системные OCSP-хосты, если они явно перечислены в политике площадки (и с отдельным лимитом).
3. **Защита от connection-storm на уровне профиля:**
   - Вместо фиксированных `MAX_PROXY_CONNS = 128` на профиль вводится:
     - лимит одновременных туннелей к целевому origin (`max_concurrent_target_conns`: `1` при `session_broker`, `4` при браузерном рендере/challenge — чтобы HTTP/2-подобный браузер мог догрузить скрипт проверки, но не открывал 20 сокетов разом),
     - локальный micro-pacer (`min_connect_interval_ms`, например 150–250 мс между новыми TCP CONNECT одного профиля) на случай скачка подзапросов.
4. **Структурированный поток L4-событий (`ProxyTelemetryEvent`):**
   - Вместо одного `AuthFailureEvent`, `proxy.rs` публикует в канал `telemetry_tx` (для `daemon.rs`):
     - `ConnectBlockedLocal { profile, host, reason }`
     - `UpstreamAuthFailed { profile, route_ref, generation, detail }` (HTTP `407` / SOCKS5 `0x02`)
     - `UpstreamConnectRejected { profile, route_ref, generation, upstream_status, socks5_reply, host }` (`403`/`502`/`503` на CONNECT, SOCKS5 `0x01..0x08`)
     - `TunnelClosed { profile, host, duration_ms, bytes_up, bytes_down, io_error }`

### 4.3. Слой L7 во всех трёх транспортных тирах (отсечение ассетов + захват `429`/`403`/`challenge`)

| Транспортный тир | Блокировка лишнего трафика (ассеты / трекеры) | Захват `429` / `403` / `challenge` и Fast-Abort |
|:--|:--|:--|
| **`session_broker`** (`session_broker.rs`) | Делает ровно 1 HTTP-запрос (`GET`) с валидацией редиректов (`MAX_REDIRECT_HOPS`), не грузит подресурсы вообще. | Уже видит точный HTTP-статус и `Retry-After`. **Критическое изменение:** при `429` или `403` (без `ChallengeRequired`) запрещён локальный fallback в браузер на том же IP — возвращается терминальный для попытки результат `BrokerDownloadOutcome::RateLimited { status, retry_after_secs }` → немедленный `tasks/{id}/fail` с `http_429` + репорт в `Proxyma`. |
| **`chromium_cdp`** (`chromium_cdp.rs`) | Перед `Page.navigate` вызывать **`Network.setBlockedURLs`** / **`Fetch.enable` (stage `Request`)**: безусловно блокировать `Image`, `Media`, `Font`, `TextTrack`, `Manifest`, `Ping`, `CSPReport`, а также сторонние домены аналитики. Для `fetch_binary` / `fetch_text` без режима `challenge_recovery` дополнительно блокировать `Stylesheet`, оставляя `Document`, `Script`, `XHR`/`Fetch` (нужные для `antibot`/`challenge` и редиректов). | В `NavWaitState::apply_event` обрабатывать **`Network.responseReceived`** и `Network.loadingFailed` **для всех `requestId` вкладки**, а не только для `main_request_id`! При обнаружении `status == 429` или `403` на основном документе, редиректе или challenge-скрипте — немедленно прерывать загрузку (`Page.stopLoading`), парсить `retry-after`, фиксировать `http_status` и полный `l7_metrics` и завершать попытку с `DriverDownloadError::RateLimited`. |
| **`yandex_mv3`** (`background.js`, `offscreen.js`) | Расширить `declarativeNetRequest.updateSessionRules` глобальными session-правилами профиля: блокировать `image`, `media`, `font`, `ping`, `csp_report`, `websocket` и сторонние домены (сохраняя `main_frame`, `sub_frame`, `script`, `xmlhttprequest`, `stylesheet` только при прохождении challenge). | В `offscreen.js` (`fetchWithValidatedRedirects`) при `status === 429` — немедленный `DownloadError('http_429', ..., { httpStatus: 429, retryAfterSecs, retryable: true })` без запуска `waitForChallengeResolution`! В `background.js` подписаться на `chrome.webRequest.onCompleted` / `onHeadersReceived` для `activeChallengeTabIds` (и фоновых вкладок), чтобы видеть `429` / `403` на подресурсах при challenge и закрывать вкладку с немедленным сигналом. |

### 4.4. Мгновенная телеметрия и применение к `Proxyma`

1. **Канал доставки:**
   - **Синхронно с завершением задачи:** заголовки / поля квитанции `receipt` в `POST /api/browsehub/v1/tasks/{task}/upload` и `POST /api/browsehub/v1/tasks/{task}/fail` дополняются блоком `telemetry`:
     - `route_ref`, `applied_generation`, `transport_tier`, `http_status`, `retry_after_seconds`, `transport_failure` (`null | proxy_auth | proxy_connect | tls | timeout | truncated`), `challenge_hit`, `challenge_solved`,
     - `l4`: `{ connects_attempted, connects_blocked_local, connect_errors, bytes_up, bytes_down }`,
     - `l7`: `{ requests_sent, assets_blocked, redirects, status_counts }`.
   - **Срочный асинхронный канал (`POST /api/browsehub/v1/telemetry/events` или Centrifugo RPC `browsehub:telemetry`):**
     - Если во время долгой задачи (например `download` с challenge или `407` в `proxy.rs`) возникает **немедленный сигнал критического сбоя** (`http_429`, `proxy_auth_failed`, `socks5_reply_0x01..0x08`, `upstream_blocked_403`), `daemon.rs` отправляет событие **за < 1 сек** не дожидаясь истечения таймаута задачи.
2. **Обработка на сервере (`BrowseHubTaskOutcomeRecorder`):**
   - По `(task_id, lease_attempt)` находит запись в `bh_pxm_task_leases` (`pxm_operation_id`, `pxm_attempt_id`, `pxm_permit_id`).
   - Преобразует квитанцию воркера в `Proxyma\Domain\Execution\AttemptResult`:
     - Успешная загрузка/получение документа → `AttemptResult::delivered(ResponseDescriptor(status: $httpStatus ?? 200, ...))` (даже если затем парсер `EisListingSource` отвергнет содержимое как пустой Varnish или неожиданный HTML — при `rejectUploaded()` тоже записывается уточняющий `AttemptResult`).
     - HTTP `429` / `403` / `5xx` от площадки → `AttemptResult::delivered(ResponseDescriptor(status: 429|403|5xx, headers: ['retry-after' => ...]))`.
     - Сбой SOCKS5 / `upstream_blocked_403` / `407` / сетевой таймаут → `AttemptResult::failed(TransportFailure::ProxyAuth | ProxyConnect | Tls | Timeout | Truncated)`.
   - Вызывает **`TechnicalOutcomeClassifier::classify()`** и **`CompletionCoordinator::recordOutcome()`**:
     - Пишет `pxm_observations` (с полными `l4` и `l7` метриками внутри `evidence`).
     - При `429` `CooldownService::extend()` мгновенно поднимает `pxm_budgets.cooldown_until = GREATEST(cooldown_until, now + Retry-After)` (по `origin:` и при включённых `proxyma.health_cooldown_scopes` — по `route-origin:` и `egress-origin:`).
     - При `407` / `TransportFailure::ProxyAuth` `HealthRepository` переводит маршрут в `credential_hold` (не перебираем мёртвые креды повторно!).
     - При серии `ProxyConnect` / `Tls` / `403 WAF` `HealthRepository` инкрементирует окно ошибок и переводит `pxm_route_health` / `pxm_route_target_health` в `state = 'open'`.
3. **Мгновенная реакция обратно на станцию (Reverse Feedback):**
   - `HealthRepository::apply()` и `CooldownService::extend()` после коммита транзакции диспатчат доменные события `RouteHealthTransitioned` и `BudgetCooldownExtended`.
   - Новый слушатель **`SyncBrowserProfileOnHealthChange`** (в `browsehub-proxyma-bridge`) при переходе маршрута в `open` / `credential_hold` или установке `cooldown_until`:
     - при `credential_hold` или `open` — запускает `WorkstationSyncService::recomputeGenerationsForRouteRefs(..., applyStatus: 'pending_sync', reason: 'route_health_open')` → `ControlOutbox::configurationChanged()`, после чего `GET /config` отдаёт `mode: 'blocked'` (или `cooldown_until`) и `proxy.rs` мгновенно закрывает прокси-слот профиля;
     - при `cooldown_until > now` — шлёт через `ControlOutbox` push `route_cooldown` (`route_ref`, `cooldown_until`) без смены генерации прокси, чтобы воркер локально приостановил `tasks/next` по профилю до конца cooldown, **не инвалидируя накопленные куки в `SessionStore`**.
4. **Исправление выхода из `CircuitState::Open` (`Half-Open` canary):**
   - В `ProxymaRouteAdapter::isSnapshotUnhealthy()`: если `state === CircuitState::Open && openUntil <= now`, **НЕ** возвращать `false` без проверки! Вместо этого `ProxymaRouteAdapter` маркирует маршрут как `requires_probe = true`, и `ProxymaTaskAdmissionGate` пропускает ровно **одну** задачу через `ProbeCoordinator::claim()` (`state = 'half_open'`, `probe_token`), блокируя все остальные запросы на этот маршрут до получения квитанции по канареечной задаче.

---

## 5. Опора 3: Персистентность сессий/кук и защита от шторма холодных заходов

### 5.1. Единый формат и безопасная персистентность между рестартами

1. **Унификация CHIPS-кук для обоих драйверов:**
   - Сейчас `chromium_cdp` передаёт в `SessionStore` полный `ChipsCookieJar` (`Storage.getCookies` → `upsert_chips`), а `yandex_mv3` (`extension/background.js::syncSessionCookies`) собирает как обычные, так и partitioned-куки, но отправляет в сокет `daemon` только плоскую строку `cookie_header`.
   - Расширяем сообщение native-host `session_cookies` полем `cookies: [...]` (с полями `name`, `value`, `domain`, `path`, `secure`, `http_only`, `expires_unix`, `partition_key`), чтобы оба драйвера одинаково кормили `SessionStore::upsert_chips()`.
2. **Персистентность `User-Agent` и `user_data_dir` на профиль в `chromium_cdp`:**
   - Сегодня `chromium_cdp.rs` хранит `profile_cookies` в RAM и убивает шард (`shard_root_dir/shard-*`) каждые `max_tasks_per_shard` задач, уничтожая кэш challenge-скриптов.
   - Нужно сохранять отдельный кэш-профиль / disk storage для `Storage` / HTTP cache (или восстанавливать `Storage.setCookies` из `SessionStore` + `EncryptedSessionVault` при каждом пересоздании `BrowserContext`).
3. **Зашифрованный локальный vault (`EncryptedSessionVault`) с коротким TTL:**
   - Согласно политике безопасности (`docs/dev/eis/browser-and-session-broker.md`), открытые куки нельзя писать в SQLite и логи.
   - Чтобы рестарт `browsehub-worker daemon` не сбрасывал все сессии разом, добавляется опциональный RAM→Disk зашифрованный снапшот в приватном файле (chmod `0600`) с шифрованием AEAD (`ChaCha20-Poly1305` / `AES-256-GCM`, ключ из `BROWSEHUB_SESSION_VAULT_KEY` или keyring, привязка AAD к `workstation_id + profile_name + applied_generation`).
   - При старте демона загружаются только записи, у которых:
     1. `applied_generation` точно совпадает с текущей генерацией маршрута (при ротации прокси/IP старая сессия отбрасывается автоматически);
     2. `expires_at > now + SAFETY_MARGIN (60s)`.
   - При этом plaintext-куки по-прежнему никогда не попадают в `worker.sqlite`, БД PostgreSQL или JSON-логи.

### 5.2. Защита от шторма холодных заходов (Cold-Start Storm & Challenge Cooldown)

Чтобы после рестарта станции, обновления кода или сброса сессий `N` профилей не ударили одновременно в `antibot`/`challenge`:

1. **Явная машина состояний сессии профиля (сообщается в `/tasks/next` и `/ack`):**
   - `SessionStatus`: `cold` | `warming` | `warm` | `challenge_backoff` | `blocked`.
   - Критерий `warm`: `SessionStore::is_valid(now, current_generation) == true` (есть активный токен/кука из `session_cookie_prefixes` с запасом жизни ≥ 60 с).
2. **Глобальный бюджет прогрева (`warmup-origin:<origin>` в `pxm_budgets`):**
   - На сервере вводится отдельный бюджет **`warmup-origin:<origin>`** (например, `rate_per_minute = 4..6`, `burst = 1`, `max_inflight = 1`, настраиваемый под пул).
   - Когда воркер запрашивает `/tasks/next`, он передаёт свой текущий `session_status` для целевого домена.
   - Если профиль находится в статусе `cold`:
     - `ProxymaTaskAdmissionGate` дополнительно забирает токен из бюджета `warmup-origin:<origin>` (в дополнение к `route-origin` и `egress-origin`).
     - Это жёстко гарантирует: даже если все 10 профилей стартовали одновременно с пустыми куками, они **будут прогревать сессию строго по очереди с паузой 10–15 сек** (`staggered warmup`), а не штурмовать `challenge` залпом в 10 потоков!
     - Для первого прогрева холодного профиля приоритетно выдаётся лёгкая `fetch_text` / `detail_part` / `listing_csv` задача (а не многомегабайтный `fetch_binary`), чтобы после 1 успешного прохождения `challenge` профиль стал `warm` и отдал куки в `SessionStore` для последующего быстрого `session_broker` режима.
3. **Разделение `ChallengeRequired` и `RateLimited (429)`:**
   - При **`429`**: куки в `SessionStore` **НЕ удаляются** (`session_store.invalidate` не вызывается)! Профиль уходит в `cooldown_until`, а когда cooldown истечёт, он продолжает работу по тёплым кукам без лишнего прохода challenge.
   - При **`ChallengeRequired`**: куки помечаются `stale` (а не стираются если `updated_at` свежее старта неудачной задачи — защита от гонки!), профиль переводится в `warming`, и в `proxy.rs` удерживается одиночный `Warmup` slot (`SingleflightGuard`) до окончания прохождения проверки в одном табе.
   - При повторных `challenge_blocked` подряд по одному профилю (например 2 раза за 3 минуты) включается локальный и серверный backoff (`challenge_backoff`: 60s → 180s → 300s) через `pxm_budgets.cooldown_until`, предотвращая бесконечный цикл решения PoW.

---

## 6. Опора 4: Наблюдаемость, метрики и алерты (`Proxyma` + `archive-observer`)

### 6.1. Новые метрики и SLI (реакция за < 5–10 секунд)

| Метрика / Инвариант | Источник данных | Норма / Порог алерта | Что выявляет |
|:--|:--|:--|:--|
| **`inflight_parity_diff`** | `pxm_budgets.inflight` vs `pxm_permits (authorized, lease_released_at IS NULL)` vs `bh_tasks (leased)` | Всегда `0`; расхождение `> 0` дольше 30с = **CRITICAL** | Утечка слотов, обход Proxyma или незакрытый permit после сбоя воркера |
| **`l7_amplification_ratio`** | `SUM(evidence->'l7'->>'requests_sent') / COUNT(*)` в `pxm_observations` за 5 мин | `session_broker`: `1.0..1.5`; браузер: `<= 4.0`. Рост `> 8.0` = **WARNING/STOP** | Утечка подзапросов/ассетов, редирект-петля, неотключённые трекеры |
| **`actual_vs_budget_rps`** | Реальные L4 `connects_attempted` и L7 `requests_sent` в минуту vs `60e6 / emission_interval_us` | `actual <= 1.10 * budget_rps`. Превышение `> 10%` = **CRITICAL** | Сбой pacing, обход `proxy.rs` или скрытые ретраи внутри расширения/браузера |
| **`rate_limit_and_waf_burst`** | `pxm_observations` (`status IN (429, 403)`) и `l4.connects_rejected` за 5 мин по `route_id` / `egress_key` | `>= 1` `429` должен вызывать `cooldown_until > now` за `< 2 сек`; серия `>= 3` за 5 мин на 1 IP = **STOP** | Реальный троттлинг или бан конкретного VDS IP на площадке |
| **`cooldown_reaction_lag_ms`** | `pxm_budgets.updated_at - observed_at` для событий `429` | `< 2000 мс` | Задержка обратной связи между воркером и Proxyma |
| **`session_warmth_ratio`** | Доля `transport_tier = 'session_broker'` (или `mv3_loopback`) в общих успешных `bh_tasks` за 15 мин | На прогретом пуле `>= 85%`; падение `< 40%` = **WARNING** | Массовый слёт кук, постоянный fallback на тяжёлый браузер |
| **`challenge_solves_per_min`** | Число переходов `cold/warming → warm` и `challenge_hit=true` по пулу за 5 мин | `< 2 * active_routes` за 5 мин; выше = **STOP** | Шторм холодных заходов или поломка передачи кук из браузера в `SessionStore` |

### 6.2. Диагностические SQL-запросы для `archive-observer` и ручной проверки

Предлагаемый блок проверок для `archive-observer` (на базе существующих таблиц `pxm_*`, `bh_*` и проектируемых расширений):

```sql
-- 1. Паритет inflight между Proxyma и BrowseHub (должен быть 0 расхождений)
WITH bh AS (
    SELECT t.id AS task_id, l.pxm_permit_id, l.route_id
    FROM bh_tasks t
    LEFT JOIN bh_pxm_task_leases l ON l.task_id = t.id AND l.settled_at IS NULL
    WHERE t.status = 'leased'
),
pxm AS (
    SELECT id AS permit_id, route_id
    FROM pxm_permits
    WHERE state = 'authorized' AND lease_released_at IS NULL
)
SELECT count(*) FILTER (WHERE bh.pxm_permit_id IS NULL) AS bh_leased_without_permit,
       count(*) FILTER (WHERE pxm.permit_id IS NULL AND bh.task_id IS NOT NULL) AS permit_not_authorized
FROM bh
FULL OUTER JOIN pxm ON pxm.permit_id = bh.pxm_permit_id;

-- 2. Реальный браузерный трафик, ассеты и 429/403 по маршрутам за последние 10 минут
SELECT r.route_key,
       r.egress_key,
       o.evidence->'result'->>'transport_tier' AS tier,
       count(*) AS attempts,
       sum(COALESCE((o.evidence->'result'->'l7'->>'requests_sent')::int, 1)) AS l7_requests,
       sum(COALESCE((o.evidence->'result'->'l7'->>'assets_blocked')::int, 0)) AS assets_blocked,
       sum(COALESCE((o.evidence->'result'->'l4'->>'connects_blocked_local')::int, 0)) AS l4_blocked_local,
       count(*) FILTER (WHERE (o.evidence->'result'->>'status')::int = 429) AS http_429,
       count(*) FILTER (WHERE (o.evidence->'result'->>'status')::int = 403) AS http_403
FROM pxm_observations o
JOIN pxm_attempts a ON a.id = o.attempt_id
JOIN pxm_permits p ON p.id = a.permit_id
JOIN pxm_routes r ON r.id = p.route_id
WHERE o.observed_at > now() - interval '10 minutes'
GROUP BY 1, 2, 3
ORDER BY http_429 DESC, l7_requests DESC;

-- 3. Здоровье маршрутов, активный cooldown и состояние сессий профилей
SELECT pb.profile_name,
       pb.apply_status,
       pb.session_state,
       pb.session_expires_at,
       rh.state AS circuit_state,
       rh.open_until,
       rh.reason_code,
       b.inflight,
       b.cooldown_until
FROM bh_profile_bindings pb
LEFT JOIN pxm_routes r ON r.id::text = pb.route_ref
LEFT JOIN pxm_route_health rh ON rh.route_id = r.id
LEFT JOIN pxm_budgets b ON b.scope_key = 'route-origin:' || r.id::text || ':' || encode(sha256('origin:v1:https://zakupki.gov.ru:443'::bytea), 'hex')
ORDER BY pb.profile_name;
```

### 6.3. Оперативные CLI-проверки

- Существующие команды, которые продолжают работать и дополняются новыми секциями телеметрии:
  - `php artisan proxyma:metrics` / `php artisan ops:budget audit` — показывает `inflight`, `cooldown_until`, `queue_age`, `admission_wait` (плюс разрезы `l7_requests` / `429` из `OperationsMetrics`).
  - `php artisan browsehub:workstation status` — показывает `apply_status`, `session_state`, `circuit_state` и `cooldown_until` по каждому профилю.
  - `browsehub-worker sessions` и `browsehub-worker profiles` — локальное состояние `SessionStore`, `active_lease_window` и счётчики отброшенных L4-коннектов.

---

## 7. Конкретные контракты БД, API и модулей

### 7.1. Схема БД (PostgreSQL)

Чтобы сохранить чистоту границы пакетов (`browsehub-core` не зависит от `proxyma-core`):

1. **Новая таблица `bh_pxm_task_leases` (в `browsehub-proxyma-bridge`):**
   - `id uuid PRIMARY KEY`
   - `task_id uuid NOT NULL REFERENCES bh_tasks(id) ON DELETE CASCADE`
   - `lease_attempt integer NOT NULL`
   - `pxm_operation_id uuid NOT NULL`
   - `pxm_demand_id uuid NOT NULL`
   - `pxm_permit_id uuid NOT NULL`
   - `pxm_attempt_id uuid NOT NULL`
   - `route_id uuid NOT NULL`
   - `target_id uuid NOT NULL`
   - `egress_key text NOT NULL`
   - `traffic_class text NOT NULL`
   - `expires_at timestamptz NOT NULL`
   - `settled_at timestamptz NULL`
   - `settlement_outcome text NULL`
   - `created_at timestamptz NOT NULL DEFAULT clock_timestamp()`
   - Уникальные индексы: `UNIQUE (task_id, lease_attempt)`, `UNIQUE (pxm_permit_id)`, активный индекс `WHERE settled_at IS NULL`.
2. **Расширение `bh_tasks` (в `browsehub-core`, опционально через `context_payload` → нормализованные колонки на этапе фазы 3):**
   - `priority integer NOT NULL DEFAULT 100` (приоритет выборки в `claimNext`: `warmup/probe > detail/status > download > archive_listing`).
   - `traffic_class varchar(64) NULL` (для фильтрации и балансировки квот при выборе кандидата).
3. **Расширение `bh_profile_bindings` (в `browsehub-core`):**
   - `session_state varchar(32) NOT NULL DEFAULT 'cold'` (`cold | warming | warm | challenge_backoff | blocked`)
   - `session_domain varchar(255) NULL`
   - `session_expires_at timestamptz NULL`
   - `session_updated_at timestamptz NULL`
   - Набор этих полей обновляется через `/ack`, `/tasks/next` и `/telemetry/events` без изменения `desired_generation` (чтобы не дёргать рестарт прокси при обычном прогреве сессии).

### 7.2. Расширение HTTP API `/api/browsehub/v1` и Centrifugo RPC

| Эндпоинт / Метод | Изменение запроса | Изменение ответа / поведения |
|:--|:--|:--|
| `GET /api/browsehub/v1/config` | Без изменений | В каждом профиле появляется блок `egress_policy`: `{ allowed_connect_hosts, blocked_host_suffixes, blocked_resource_types, max_concurrent_target_conns, min_connect_interval_ms, route_cooldown_until, warmup_required }` |
| `POST /api/browsehub/v1/tasks/next` (`browsehub:next`) | Опциональный объект `session_state: { domain, status, expires_at }` | Проверяет `ProxymaTaskAdmissionGate`. При занятости/cooldown возвращает `204` с заголовком `Retry-After` (сек) и JSON/meta `retry_after_ms`. При выдаче в `task` добавляются `admission: { permit_lease_id, expires_at, is_warmup, is_probe, max_subrequests, allow_stylesheets }` |
| `POST /api/browsehub/v1/tasks/{task}/heartbeat` | Опциональный объект `telemetry_delta: { l4, l7, transport_tier }` | Продлевает одновременно `bh_tasks.lease_until` и `pxm_operations.deadline` + сохраняет промежуточную телеметрию |
| `POST /api/browsehub/v1/tasks/{task}/upload` | Доп. заголовок `X-BrowseHub-Attempt-Receipt` (base64 JSON) или поля `X-Source-Http-Status`, `X-Transport-Metrics` | При успешной постановке артефакта передаёт `AttemptResult::delivered` + `l4`/`l7` метрики в `CompletionCoordinator::recordOutcome()` и закрывает `bh_pxm_task_leases` |
| `POST /api/browsehub/v1/tasks/{task}/fail` | Поля `http_status`, `retry_after_seconds`, `transport_failure`, `challenge_hit`, `telemetry: { l4, l7 }` | Вызывает `BrowseHubTaskOutcomeRecorder` → `CompletionCoordinator::recordOutcome()` → обновляет `pxm_route_health` / `pxm_budgets.cooldown_until`, освобождает `inflight` |
| **`POST /api/browsehub/v1/telemetry/events`** (`browsehub:telemetry`) *(новый)* | Батч срочных сигналов: `events: [{ event_type, profile_name, route_ref, generation, task_id, lease_attempt, http_status, retry_after_seconds, socks5_reply, host, l4, l7, occurred_at }]` | Немедленно (<1 сек) фиксирует `429`/`403 WAF`/`407`/`socks5_rejected`, продлевает `pxm_budgets.cooldown_until` или открывает `credential_hold`/`route_health`, возвращая `{ cooldown_until, block_profile }` |
| `POST /api/browsehub/v1/ack` | Поле `profiles.*.session` (`status`, `domain`, `expires_at`) | Синхронизирует `bh_profile_bindings.session_*` для умной диспетчеризации холодных профилей |

### 7.3. Изменения в `Proxyma` (`axiomasoft/proxyma-core`)

1. **`RemoteExecutionBridge` (новый application service):**
   - `authorizeForRemoteWorker(...)`: проходит `RouteSelector` (или явный `PinnedRoute` для `route_ref`), `DemandQueue`, `ReservationService`, `ClaimSend`, возвращая `ClaimCandidate` без вызова локального `PhysicalHttpTransport`.
   - `extendRemoteDeadline(...)`: продлевает `deadline` операции при `heartbeat` (внутри допустимых границ политики).
   - `recordRemoteOutcome(...)`: принимает `AttemptResult` + `wireFingerprint` от удалённого воркера и прогоняет через `TechnicalOutcomeClassifier` и `CompletionCoordinator::recordOutcome()`, гарантируя release `pxm_budgets.inflight`.
2. **Доменные события здоровья:**
   - В `HealthRepository::apply()` после фактического изменения состояния (`Closed ↔ Open ↔ HalfOpen`) — событие `RouteHealthTransitioned` (`tenantKey`, `scope`, `routeId`, `targetId`, `previousState`, `nextState`, `openUntil`, `reasonCode`).
   - В `CooldownService::extend()` при обновлении `cooldown_until` — событие `BudgetCooldownExtended` (`tenantKey`, `budgetIds`, `scopeKeys`, `cooldownUntil`).

---

## 8. Пошаговый план внедрения (без простоя)

| Фаза | Содержание и затрагиваемые пакеты | Критерий приёмки / проверка |
|:--|:--|:--|
| **Фаза 0. Инфраструктура `Proxyma`** | Добавить `RemoteExecutionBridge` (unit + integration тесты с PostgreSQL-триггерами), `RouteHealthTransitioned` и `BudgetCooldownExtended` в `axiomasoft/proxyma-core`. Исправить `ProxymaRouteAdapter::isSnapshotUnhealthy()` в `browsehub-proxyma-bridge` (перевод истёкшего `Open` только через `ProbeCoordinator`). | `composer test` в `proxyma-core` и `browsehub-proxyma-bridge`; тест на невозможность обхода `half_open` пробы. |
| **Фаза 1. Быстрая победа — обратная связь `worker → Proxyma`** | 1) В `session_broker.rs`, `chromium_cdp.rs`, `offscreen.js`/`background.js` отключить авто-fallback на тот же IP при `429` и пробросить точный `http_status` + `retry_after_seconds` + `transport_failure`; 2) Добавить срочный канал `POST /telemetry/events` (`browsehub:telemetry`) и поля receipt в `/upload` и `/fail`; 3) Включить `health_cooldown_scopes` в `config/proxyma.php` и добавить `SyncBrowserProfileOnHealthChange` для мгновенного push через `ControlOutbox`. | Симуляция `429 Retry-After: 60` в `chromium_cdp` и `session_broker` в течение < 2 сек поднимает `pxm_budgets.cooldown_until`, и `ControlOutbox` пушит `route_cooldown` в воркер. |
| **Фаза 2. Контроль трафика в `browsehub-worker`** | 1) В `proxy.rs` внедрить `ProfileLeaseWindow` (fail-closed в `Idle`), `allowed_connect_hosts` allowlist/denylist, `max_concurrent_target_conns` и `ProxyTelemetryEvent`; 2) В `chromium_cdp.rs` включить `Network.setBlockedURLs` / `Fetch.enable` (блокировка `Image`, `Media`, `Font`, `Manifest`, трекеров) и анализ `Network.responseReceived` по всем `requestId`; 3) В `background.js` расширить DNR-блокировку трекеров и перехват `webRequest` подресурсов. | `cargo test` в `browsehub/worker`: проверка, что при открытии страницы с картинками/шрифтами/счётчиками и 429 на XHR-подзапросе `proxy.rs` не пропускает трекеры, а `chromium_cdp` делает fast-abort с `http_429`. |
| **Фаза 3. Единый допуск `tasks/next ↔ Proxyma` и отказ от `prc_proxy_pool`** | 1) Миграция `bh_pxm_task_leases` в `browsehub-proxyma-bridge`, колонки `priority`/`traffic_class` в `bh_tasks`; 2) Реализация `ProxymaTaskAdmissionGate` (с feature-флагом `BROWSEHUB_PROXYMA_UNIFIED_ADMISSION`), интеграция в `TaskController::next/heartbeat/upload/fail` и `RecoveryReconciler` / `expireExhaustedLeases`; 3) Постепенное снятие `ProxyPool::acquire` (`prc_proxy_pool`) с этапов, использующих BrowseHub. | Одновременный запуск PHP `OutboundExecutor` (`http`) и `browsehub-worker` на одном `route_id` / `egress_key`: `pxm_budgets.inflight` строго `<= 1`, нет нахлёста; при принудительном убийстве воркера `RecoveryReconciler` возвращает `inflight = 0`. |
| **Фаза 4. Персистентность сессий и anti-storm прогрев** | 1) Расширение `session_cookies` в `yandex_mv3` до полного `ChipsCookieJar`; 2) `EncryptedSessionVault` в `browsehub-core` (AEAD-снимок с привязкой к `applied_generation`); 3) Режим `warmup-origin:*` в `pxm_budgets`, передача `session_state` в `/tasks/next` и запрет сброса сессии при `429`. | Тест рестарта `browsehub-worker daemon`: тёплые куки восстанавливаются из vault без повторного `challenge`; при холодном пуле из 5 профилей запросы прогрева сериализуются через `warmup-origin:*`. |
| **Фаза 5. Наблюдаемость и регламент эксплуатации** | Расширить `OperationsMetrics`, команду `browsehub:workstation status`, и добавить SQL-чеки из раздела 6.2 + стоп-триггеры (`inflight_parity_diff`, `l7_amplification_ratio`, `cooldown_reaction_lag_ms`) в регламент `archive-observer`. | Прогон `make core-quality` в Agelto; контрольный стендовый прогон на ЕИС с проверкой паритета запросов и `0` незарегистрированных `429`. |

---

## 9. Риски, ограничения и пути отката

- **Несовместимость старого бинарника `browsehub-worker`:** поля `admission`, `egress_policy` и `/telemetry/events` проектируются аддитивно. Пока станция не обновлена (проверяется по `X-BrowseHub-Protocol` / `capabilities`), сервер может вести учёт `pxm_permits` и `upload/fail` без строгих L4/L7 метрик (с пометкой `telemetry_mode=legacy`), но сериализация `max_inflight=1` на `tasks/next` уже работает сразу на сервере.
- **Риск сломать `antibot`/`challenge` избыточной блокировкой ассетов:** поэтому правила `Fetch.enable` / `DNR` разделяются на *безусловно безопасные* к блокировке (`Image`, `Media`, `Font`, `Ping`, внешняя аналитика) и *управляемые политикой* (`Stylesheet` блокируется только при отсутствии challenge или отключается для `challenge_profile` через `egress_policy.allow_stylesheets`).
- **Откат:** флаг `BROWSEHUB_PROXYMA_UNIFIED_ADMISSION=false` возвращает `TaskController::next` на проверку только `apply_status` + `describeRoute`, не затрагивая обратную телеметрию (Фазы 1–2 могут оставаться включёнными независимо).
