---
audience: dev
type: explanation
status: living
---

# BrowseHub-воркер и резервное скачивание

Документы и задачи сбора могут выполняться по HTTP через Proxyma, а при `antibot`/`challenge`-проверках или повторных сбоях передаваться в **BrowseHub v1** (`axiomasoft/browsehub-core` + Rust-демон `browsehub-worker` на рабочей станции). В фоновых вкладках MV3-расширения ресурсы `image`, `media` и `font` блокируются `declarativeNetRequest` по `tabId` (JS и CSS остаются включёнными для прохождения проверок и корректного `innerText`).

```mermaid
sequenceDiagram
    participant H as DownloadHandler / Source
    participant Q as bh_tasks
    participant D as browsehub-worker + драйвер
    participant S as API /api/browsehub/v1
    participant B as Хранилище блобов

    H->>H: HTTP-попытка через Proxyma
    H-->>Q: challenge или N сбоев -> задача pending
    D->>S: POST tasks/next (профиль, namespace)
    S->>Q: аренда: pending -> leased (lease_until)
    D->>S: POST tasks/{task}/heartbeat
    D->>S: POST tasks/{task}/upload (поток, SHA-256)
    S->>S: отказ, если HTML (кроме allow_html) или challenge
    S->>B: блоб, статус uploaded
    S-->>H: пробуждает работу Process Core
    H->>B: принимает файл как скачанный
    D-->>S: tasks/{task}/fail, если не получилось
```

## Выбор транспорта

`DownloadHandler` читает настройки группы [`document_acquisition`](runtime-settings.md#скачивание-и-архивы):

| Режим `eis_download_transport_mode` | Поведение |
|:--|:--|
| `http_then_browser_fallback` (по умолчанию) | HTTP; при challenge или после `eis_http_failures_before_browser_fallback` сбоев — задача в `bh_tasks` |
| `http_only` | Только HTTP; браузерный контур не задействуется |
| `browser_only` | Сразу задача в `bh_tasks` |

Профиль маршрутов Proxyma задаётся `eis_download_route_profile` (по умолчанию `eis-download`), максимальный размер — 256 МиБ (`config/browsehub.php`).

## Серверный API (`/api/browsehub/v1`)

Все вызовы идут с Bearer-токеном рабочей станции; сервер хранит только SHA-256 токена. Переходная совместимость `/api/desktop/v1` отслеживается через [`browsehub:legacy-observation`](runbooks/browsehub-legacy-observation.md).

| Метод и путь | Назначение |
|:--|:--|
| `GET /api/browsehub/v1/config` | Конфигурация станции: профили браузера (`namespace`, `driver_kind`) и прокси из Proxyma |
| `POST /api/browsehub/v1/ack` | Подтверждение применённой конфигурации и поколения |
| `POST /api/browsehub/v1/captures` | Доставка результатов захвата карточек |
| `POST /api/browsehub/v1/tasks/next` | Взять задачу в аренду (`lease_seconds` 60–600) |
| `POST /api/browsehub/v1/tasks/{task}/heartbeat` | Продлить аренду, отчёт о переданных байтах |
| `POST /api/browsehub/v1/tasks/{task}/upload` | Загрузить файл потоком (либо через S3 Multipart при `BROWSEHUB_S3_MULTIPART_ENABLED=true`) |
| `POST /api/browsehub/v1/tasks/{task}/fail` | Вернуть задачу с ошибкой |

Загрузка проверяется строго: `Content-Type: application/octet-stream`, заголовки `X-Content-SHA256`, `X-Transfer-Mode` (`session_broker`, `browser_fetch`, `browser_download`, `mv3_loopback` или `chrome_downloads`), `X-Profile-Name`, `X-BrowseHub-Lease-Attempt`, `X-Filename-Base64`; устаревшая или чужая аренда отвергается (`409`), несовпадение SHA-256 и challenge/неразрешённый HTML — `422`.

## Задача и привязки профилей

- `bh_tasks`: `pending` → `leased` (`lease_until`) → `uploaded` → `consumed` (или `failed`). Задачи отдаются только профилям из `bh_profile_bindings` с `apply_status = applied` и совпадающим пулом маршрутов / `namespace`.
- Для ЕИС на станции `ws-local` используется `namespace=eis` (активные профили: `vds-sprintbox`, `vds-sprintbox-2..6`, `vds-vintera`).

## Управление станциями (`php artisan browsehub:workstation`)

```bash
php artisan browsehub:workstation register --name=ws-local --route-pool=eis.audit
php artisan browsehub:workstation status [--workstation=<UUID>]
php artisan browsehub:workstation bind --workstation=<UUID> --profile=<имя> --namespace=eis --route=<UUID> [--driver=yandex_mv3|chromium_cdp]
php artisan browsehub:workstation set-driver --workstation=<UUID> --driver=yandex_mv3|chromium_cdp [--profile=<имя>]
php artisan browsehub:workstation unbind --workstation=<UUID> --profile=<имя>
php artisan browsehub:workstation disable|enable|rotate-token --workstation=<UUID>
php artisan browsehub:workstation start-profiles|stop-profiles|release-profiles --workstation=<UUID> [--profile=<имя>]
php artisan browsehub:workstation reconcile
```

`register` и `rotate-token` печатают токен один раз. Управлять узлами, привязками к Proxyma, драйверами и запуском профилей можно также в админке («Прокси → Браузерные узлы», см. [инструкцию оператора](../operators/how-to/connect-desktop-worker.md)).

## Супервизор профилей (`browsehub-worker daemon`)

Единым владельцем процессов браузера является `browsehub-worker daemon` (`systemd --user` сервис через `worker/packaging/install-systemd-user.sh` или локальный фоновый запуск):

```bash
BROWSEHUB_SYNC_URL=https://agelto.example \
BROWSEHUB_SYNC_TOKEN="<WORKSTATION_TOKEN>" \
BROWSEHUB_TRUSTED_CA_PEM=docker/php/certs/russian-trusted-ca.pem \
  browsehub-worker daemon --driver yandex_mv3 --interval-ms 3000 --max-open-profiles 10
```

| Кто управляет | Команда / сервис | Механизм |
|---|---|---|
| **PHP / админка / cron** | `php artisan browsehub:workstation start-profiles\|stop-profiles\|release-profiles` | Пишет `metadata.desired_running` в `bh_profile_bindings`; `/api/browsehub/v1/config` отдаёт флаг, `daemon` применяет на следующем цикле |
| **AI-агент / локальный CLI** | `browsehub-worker profile-start <имя>\|--all`, `profile-stop <имя>\|--all` | Синхронная JSON-команда в сокет демона; браузер стартует через `setsid()` в `daemon` |
| **Мониторинг / health check** | `browsehub-worker profiles`, `browsehub-worker sessions`, `browsehub-worker doctor [--driver chromium_cdp]` | Проверка живых процессов, `extensionUpToDate`, `browsehub-extension.json`, `org.axiomasoft.browsehub` и RAM Session-Broker |

**Правило для AI-агентов:** никогда не запускайте браузер дочерним процессом (`profile-open`). Перед запуском парсинга всегда проверяйте `browsehub-worker doctor`.

## Мультидрайверная архитектура (`yandex_mv3` + `chromium_cdp`)

Один процесс `browsehub-worker daemon` объединяет сетевое ядро, локальный прокси-мост (`127.0.0.1:<port>`), RAM Session-Broker и `DriverRegistry` (`BrowserDriver` в `browsehub-core`). Драйвер задаётся на уровне профиля (`driver_kind`).

```mermaid
flowchart LR
    API["Laravel /api/browsehub/v1 + Proxyma"]
    subgraph Daemon["browsehub-worker daemon"]
        Sync["Sync & Task Loop"]
        Proxy["proxy.rs (127.0.0.1:port)"]
        Broker["Session-Broker + RAM SessionStore"]
        Registry["DriverRegistry (BrowserDriver)"]
    end
    Yandex["yandex_mv3: Яндекс Браузер + MV3\n(browsehub-extension.json,\norg.axiomasoft.browsehub)"]
    Cdp["chromium_cdp: Headless Chromium\n(--remote-debugging-pipe)"]

    API <-->|"config / ack / tasks / captures"| Sync
    Sync --> Registry
    Sync --> Broker
    Broker -->|"session_broker (reqwest)"| Proxy
    Registry -->|"driver_kind=yandex_mv3"| Yandex
    Registry -->|"driver_kind=chromium_cdp"| Cdp
    Yandex -->|"mv3_loopback / chrome_downloads"| Proxy
    Cdp -->|"browser_fetch / browser_download"| Proxy
    Cdp -->|"Storage.getCookies -> ChipsCookieJar"| Broker
```

| Критерий | `yandex_mv3` | `chromium_cdp` |
|:--|:--|:--|
| **Окна / GUI** | Видимые окна Яндекс Браузера (X11/Wayland или `Xvfb`) | Без окон (`--headless=new`) |
| **MV3 и политика** | Требует `browsehub-extension.json`, native host `org.axiomasoft.browsehub` и `.crx` (`--dev-unpacked` для локального `.crx`) | Не требует MV3-расширения, Native Messaging и `sudo` |
| **Потребление RAM** | Отдельный процесс браузера на профиль | Один фоновый шард Chromium + эфемерные `BrowserContext` (лимит `BROWSEHUB_CDP_MAX_CONCURRENCY`) |
| **CA Минцифры** | Встроено в Яндекс Браузер | SPKI-хеши из `BROWSEHUB_TRUSTED_CA_PEM` (`--ignore-certificate-errors-spki-list`) |
| **Область применения** | Интерактивные и многошаговые `antibot`/`challenge` проверки | Фоновые серверные узлы, плотный поток загрузок и карточек |

## Безопасность

- Токен хранится в БД только как хеш; на станции — в окружении демона (`BROWSEHUB_SYNC_TOKEN`).
- Файл принимается только с проверкой SHA-256 и содержимого: `challenge`-страницы и неразрешённый HTML отклоняются (`422`).
- Прокси и учётные данные передаются станции из Proxyma в RAM и не пишутся на диск в открытом виде.
