---
audience: dev
type: explanation
status: living
---

# Desktop-воркер и резервное скачивание

> После выделения пакетов сверяйте команды, драйверы и состояние станции с [проверкой BrowseHub от 12 декабря](audits/2026-12-12/browser.md). Упоминания встроенного desktop-worker и его флагов ниже относятся к прежней поставке.

Документы ЕИС скачиваются по HTTP через маршруты Proxyma. Когда HTTP не проходит (проверка
Anubis, повторные сбои), задача скачивания передаётся **desktop-воркеру**: Rust-демону и
MV3-расширению в обычном браузере рабочей станции. В фоновых рабочих вкладках расширения
запросы `image`, `media` и `font` блокируются session-правилом `declarativeNetRequest` по `tabId`
до навигации (JS и CSS остаются включёнными для проверок ЕИС/Anubis и корректного `innerText`;
вкладки оператора не затрагиваются). Устройство самого воркера, сборка и режимы —
в `tools/desktop-worker/README.md` (в репозитории, вне `docs/`); здесь серверная сторона.

```mermaid
sequenceDiagram
    participant H as DownloadHandler
    participant Q as prc_desktop_download_tasks
    participant D as Desktop-демон + расширение
    participant S as API /api/desktop/v1
    participant B as Хранилище блобов

    H->>H: HTTP-попытка через маршрут Proxyma
    H-->>Q: Anubis или N сбоев → задача pending
    D->>S: POST downloads/next (профиль браузера)
    S->>Q: аренда: pending → leased (lease_until)
    D->>S: POST downloads/{task}/heartbeat
    D->>S: POST downloads/{task}/upload (поток, SHA-256)
    S->>S: отказ, если HTML или Anubis
    S->>B: блоб, статус uploaded
    S-->>H: пробуждает работу процесса
    H->>B: принимает файл как скачанный
    D-->>S: downloads/{task}/fail, если не получилось
```

## Выбор транспорта

`DownloadHandler` читает группу [`document_acquisition`](runtime-settings.md#скачивание-и-архивы):

| Режим `eis_download_transport_mode` | Поведение |
|:--|:--|
| `http_then_browser_fallback` (по умолчанию) | HTTP; на Anubis (при `eis_anubis_immediate_browser_fallback`) или после `eis_http_failures_before_browser_fallback` сбоев — задача воркеру |
| `http_only` | Только HTTP; воркер не задействуется |
| `browser_only` | Сразу задача воркеру |

Профиль маршрутов Proxyma для скачивания задаётся `eis_download_route_profile` (по умолчанию
`eis-download`). Максимальный размер файла — 256 МиБ.

## Серверный API

Все вызовы идут с Bearer-токеном рабочей станции; сервер хранит только SHA-256 токена.

| Метод и путь | Назначение |
|:--|:--|
| `GET /api/desktop/v1/config` | Конфигурация станции: профили браузера и прокси из Proxyma |
| `POST /api/desktop/v1/ack` | Подтверждение применённой конфигурации |
| `POST /api/desktop/v1/captures` | Доставка результатов сбора карточек |
| `POST /api/desktop/v1/downloads/next` | Взять задачу в аренду (`lease_seconds` 60–600, по умолчанию `desktop_download_lease_seconds`) |
| `POST /api/desktop/v1/downloads/{task}/heartbeat` | Продлить аренду, отчёт о переданных байтах |
| `POST /api/desktop/v1/downloads/{task}/upload` | Загрузить файл потоком |
| `POST /api/desktop/v1/downloads/{task}/fail` | Вернуть задачу с ошибкой |

Загрузка проверяется строго: `Content-Type: application/octet-stream`, заголовки
`X-Content-SHA256` (строчный), `X-Transfer-Mode` (`session_broker`, `browser_fetch`,
`browser_download`, `mv3_loopback` или `chrome_downloads`),
`X-Profile-Name`, `X-Desktop-Lease-Attempt`, `X-Filename-Base64`; конкурентная загрузка той же
задачи отвергается (409), устаревшая аренда — 409, несовпадение SHA-256 и HTML или страница
Anubis — 422. Не более одной активной задачи на единицу работы гарантирует частичный уникальный индекс.

## Задача скачивания

`prc_desktop_download_tasks`: `pending` → `leased` (аренда с `lease_until`, счётчик попыток) →
`uploaded` → `consumed`; ошибка — `failed`. Просроченная аренда возвращает задачу в выдачу.
Задачу отдают только профилю браузера с применённой привязкой (`prc_desktop_profile_bindings`,
`apply_status = applied`) и совпадающим профилем маршрутов.

## Управление станциями

```bash
php artisan desktop:workstation register --name=ws-eis-1 --route-profile=eis-download
php artisan desktop:workstation status [--workstation=<UUID>]
php artisan desktop:workstation bind --workstation=<UUID> --profile=<имя> --route=<UUID> [--driver=yandex_mv3|chromium_cdp]
php artisan desktop:workstation set-driver --workstation=<UUID> --driver=yandex_mv3|chromium_cdp [--profile=<имя>]
php artisan desktop:workstation unbind --workstation=<UUID> --profile=<имя>
php artisan desktop:workstation disable|enable|rotate-token --workstation=<UUID>
php artisan desktop:workstation start-profiles --workstation=<UUID> [--profile=<имя>]
php artisan desktop:workstation stop-profiles --workstation=<UUID> [--profile=<имя>]
php artisan desktop:workstation release-profiles --workstation=<UUID> [--profile=<имя>]
```

`register` и `rotate-token` печатают токен один раз; повторно его получить нельзя. Управлять
узлами, токенами, привязками к Proxyma, драйверами и запуском профилей можно также в админ-панели
**«Прокси → Браузерные узлы»**, а сводное состояние станций и очереди видно на странице
«Управление парсингом смет» ([инструкция оператора](../operators/how-to/connect-desktop-worker.md)).

## Супервизор профилей браузера (API для PHP, админки и AI-агентов)

Единым владельцем процессов браузера является `agelto-desktop-worker daemon`, запущенный как
автономный `systemd --user` сервис (без `sudo`, переживает закрытие терминала и завершение
AI-агента):

```bash
./tools/desktop-worker/packaging/install-systemd-user.sh \
  --server https://agelto.example \
  --token "<WORKSTATION_TOKEN>" \
  --max-open-profiles 10 \
  --enable
```

### Контракт управления для всех потребителей

| Кто управляет | Способ запуска/остановки | Механизм |
|---|---|---|
| **PHP / админка / cron** | `DesktopWorkstationSyncService::setProfilesDesiredRunning($wsId, true\|false\|null, $profile)` или `php artisan desktop:workstation start-profiles\|stop-profiles\|release-profiles` | Пишет `metadata.desired_running` в `prc_desktop_profile_bindings`; `/api/desktop/v1/config` отдаёт `desired_running`, и `daemon` сам поднимает/останавливает профили на следующем цикле (2–3 сек) |
| **AI-агент / локальный CLI** | `agelto-desktop-worker profile-start <имя>\|--all`, `profile-stop <имя>\|--all` | Короткая синхронная JSON-команда в `jobs.sync.sock`; браузер запускается через `setsid()` в `daemon`, процесс не привязан к сессии агента |
| **Мониторинг / health check** | `agelto-desktop-worker profiles`, `agelto-desktop-worker doctor` | Показывает по каждому профилю `running`, `pid`, `startedAt`, `connected`, а также валидность managed-политики (`managed_policy_valid`) и Native Messaging (`profile_native_hosts_ok`) |

### Гарантии и гайдлайн для AI-агентов

- **Никогда не держите браузеры дочерними процессами агента (`profile-open`):** для запуска парсинга используйте `profile-start` (или `php artisan desktop:workstation start-profiles`). Если агент завершится, `daemon` и браузеры продолжат работу, а следующая сессия агента увидит их через `profiles` и `doctor`.
- **Ровно 1 экземпляр браузера на профиль (синглтон):** `daemon` сериализует операции через mutex, проверяет `<profile>/browser.pid` + `/proc/<pid>/cmdline` + `SingletonLock` Chromium. Повторный `profile-start` идемпотентен и возвращает `{"status": "already_running", "pid": ...}`.
- **Предохранитель по памяти:** `daemon --max-open-profiles N` (по умолчанию `10`) запрещает открывать больше `N` профилей одновременно.
- **Проверка готовности перед запуском парсинга:** всегда начинайте с `agelto-desktop-worker doctor` — он проверяет наличие и валидность `/etc/opt/yandex/browser/policies/managed/agelto-extension.json`, права Native Messaging хостов, работу `daemon`, прокси и подключение расширений (для виртуального драйвера — `agelto-desktop-worker doctor --driver chromium_cdp`).

## Мультидрайверная архитектура (`yandex_mv3` + `chromium_cdp`)

Один процесс `agelto-desktop-worker daemon` объединяет общее сетевое и оркестрационное ядро с реестром сменных браузерных драйверов (`trait BrowserDriver` + `DriverRegistry` в `tools/desktop-worker/src/driver/mod.rs`). Драйвер задаётся **на уровне каждого профиля** (`driver_kind` в `/api/desktop/v1/config`), поэтому на одной станции могут одновременно работать профили на `yandex_mv3` и `chromium_cdp`. Добавление нового браузерного бэкенда сводится к реализации `BrowserDriver` и регистрации варианта в `DriverRegistry`.

```mermaid
flowchart LR
    Laravel["Laravel /api/desktop/v1 + Proxyma"]
    subgraph Daemon["agelto-desktop-worker daemon (единое ядро)"]
        Sync["Sync & Task Loop"]
        Proxy["proxy.rs (127.0.0.1:port HTTP/HTTPS/SOCKS5)"]
        Broker["Session-Broker + RAM SessionStore"]
        Registry["DriverRegistry (trait BrowserDriver)"]
    end
    Yandex["yandex_mv3: Яндекс Браузер + MV3 + Native Messaging"]
    Cdp["chromium_cdp: Headless Chromium shard (--remote-debugging-pipe)"]
    Future["Будущие драйверы (impl BrowserDriver)"]

    Laravel <-->|"config / ack / downloads / captures"| Sync
    Sync --> Registry
    Sync --> Broker
    Broker -->|"session_broker (reqwest/rustls)"| Proxy
    Registry -->|"profile driver_kind=yandex_mv3"| Yandex
    Registry -->|"profile driver_kind=chromium_cdp"| Cdp
    Registry -.->|"расширяемость"| Future
    Yandex -->|"mv3_loopback / chrome_downloads"| Proxy
    Cdp -->|"browser_fetch / browser_download / capture_card"| Proxy
    Cdp -->|"Storage.getCookies → ChipsCookieJar"| Broker
```

### Сравнение драйверов

| Критерий | `yandex_mv3` | `chromium_cdp` |
|:--|:--|:--|
| **Окна / GUI** | Видимые окна Яндекс Браузера (требуется X11/Wayland) | Без окон (`--headless=new`), GUI не требуется |
| **MV3 и `sudo`** | Нужна разовая установка managed-политики (`sudo`) и `.crx` | Не требует MV3-расширения, Native Messaging и `sudo` |
| **Потребление RAM** | Выше: отдельный браузерный процесс на каждый активный профиль | Низкое: 1 фоновый шард Chromium + легковесные `BrowserContext` на задачу |
| **Прокси (HTTP/HTTPS/SOCKS5)** | Через локальный `proxy.rs` (`127.0.0.1:<port>`) + `chrome.proxy` | Через тот же `proxy.rs` (`127.0.0.1:<port>`) на уровне каждого `BrowserContext` |
| **CA Минцифры** | Встроенная поддержка в Яндекс Браузере | Автоматическое извлечение SPKI-хешей из `russian-trusted-ca.pem` (`--ignore-certificate-errors-spki-list`) |
| **`X-Transfer-Mode`** | `session_broker`, `mv3_loopback`, `chrome_downloads` | `session_broker`, `browser_fetch`, `browser_download` |
| **Область применения** | Интерактивные сценарии, площадки со сложными/многошаговыми antibot-проверками | Серверные и фоновые узлы, экономия RAM, плотный поток загрузок и карточек |

### Как работает `chromium_cdp` под капотом

1. **Один фоновый шард Chromium по pipe:** при первом запуске профиля или задачи драйвер поднимает один дочерний процесс Chrome/Chromium с `--headless=new --remote-debugging-pipe` (отвязан через `setsid()`). Обмен CDP-командами и событиями идёт строго по анонимным POSIX-каналам `fd 3` / `fd 4` без открытия TCP-порта отладки. Включаются только домены `Page` и `Network` (без `Runtime` и `Debugger`).
2. **Изоляция каждой задачи через `BrowserContext`:** вместо отдельного окна создаётся эфемерный `Target.createBrowserContext` (~10–15 мс, `disposeOnDetach: true`) с собственным прокси `http://127.0.0.1:<port>` (локальный форвардер `proxy.rs`, который сам ходит в HTTP/HTTPS/SOCKS5/SOCKS5h upstream) и правилом `proxyBypassList: <-loopback>`. При отключённом маршруте действует fail-closed.
3. **Доверие к CA Минцифры:** при инициализации драйвер ищет PEM-бандл (`AGELTO_TRUSTED_CA_PEM` или `docker/php/certs/russian-trusted-ca.pem`), вычисляет SPKI SHA-256 хеши сертификатов и передаёт их шарду флагом `--ignore-certificate-errors-spki-list`.
4. **Выполнение задач (`browser_fetch`, `browser_download`, `capture_card`):**
   - если навигация завершается обычным ответом, тело читается через `Network.getResponseBody`, валидируется и отправляется с `X-Transfer-Mode: browser_fetch`;
   - если Chromium переводит навигацию в скачивание файла (`Browser.setDownloadBehavior: allowAndName`, `Browser.downloadWillBegin` / `Browser.downloadProgress`), файл пишется в изолированный временный каталог (`0700`), проверяется по `max_bytes` и `SHA-256` и отправляется с `X-Transfer-Mode: browser_download`;
   - для карточек (`capture_card`) HTML разбирается встроенным Rust-парсером (`html_card::parse_card_bytes`, схема `eis.common_info_fields.v1`) с fallback на `DOM.getOuterHTML`.
5. **Экспорт сессии в RAM `SessionStore`:** перед закрытием `BrowserContext` драйвер забирает куки через `Storage.getCookies` в `ChipsCookieJar` (с поддержкой partitioned-кук CHIPS) и сохраняет их вместе с `User-Agent` и `proxy_generation` строго в оперативной памяти `SessionStore`. Последующие запросы профиля могут выполняться напрямую через `Session-Broker` (`X-Transfer-Mode: session_broker`).
6. **Конкурентность и ресайклинг шарда:**
   - число одновременных `BrowserContext` ограничено семафором `AGELTO_CDP_MAX_CONCURRENCY` (по умолчанию `4`, допустимый диапазон `1..=32`);
   - одновременные обращения одного профиля к одному origin сериализуются через `Singleflight` (предотвращает гонки сессий и дублирующие прогревы);
   - каждые `100` выполненных задач шард планово пересоздаётся: активные контексты дорабатывают до завершения, после чего старый процесс и его временный `user-data-dir` удаляются.

### Установка и запуск `chromium_cdp`

1. **Убедитесь, что установлен Chrome или Chromium.** По умолчанию драйвер ищет бинарник в `/usr/bin/google-chrome`, `/usr/bin/chromium`, `/usr/bin/chromium-browser`, `/snap/bin/chromium`; нестандартный путь задаётся через `--chromium-bin` или `AGELTO_CHROMIUM_BIN`.
2. **Проверьте готовность окружения:**
   ```bash
   tools/desktop-worker/target/release/agelto-desktop-worker doctor --driver chromium_cdp
   # с явным путём к бинарнику:
   tools/desktop-worker/target/release/agelto-desktop-worker doctor --driver chromium_cdp --chromium-bin /usr/bin/chromium
   ```
   В выводе проверьте `drivers.chromium_cdp.binary_exists: true`, `spki_hashes_count > 0` и `sync_agent_running: true`. Managed-политика Яндекса и MV3-расширение для `chromium_cdp` не требуются.
3. **Запустите `daemon`** — вручную (для отладки) или как `systemd --user` сервис с лимитами памяти cgroups v2:
   ```bash
   # Ручной запуск:
   AGELTO_SYNC_URL=https://agelto.example \
   AGELTO_SYNC_TOKEN="<WORKSTATION_TOKEN>" \
   AGELTO_CDP_MAX_CONCURRENCY=4 \
     tools/desktop-worker/target/release/agelto-desktop-worker daemon \
       --driver chromium_cdp --interval-ms 2000 --max-open-profiles 10

   # Установка systemd --user сервиса (без sudo):
   ./tools/desktop-worker/packaging/install-systemd-user.sh \
     --server https://agelto.example \
     --token "<WORKSTATION_TOKEN>" \
     --driver chromium_cdp \
     --chromium-bin /usr/bin/chromium \
     --memory-high 2G \
     --memory-max 3G \
     --max-open-profiles 10 \
     --enable
   ```
4. **Переключите нужные профили на `chromium_cdp`:**
   - **Через админ-панель Filament:** откройте **«Прокси → Браузерные узлы»** → карточка узла → действие «Сменить драйвер всех профилей» (или в таблице «Привязки профилей браузера» — «Сменить драйвер» / «Привязать профиль к прокси» с выбором «Chromium CDP (виртуальный)»).
   - **Через CLI Artisan:**
     ```bash
     # При новой привязке:
     php artisan desktop:workstation bind --workstation=<UUID> --profile=<имя> --route=<ROUTE_UUID> --driver=chromium_cdp
     # Смена драйвера для одного профиля или всей станции:
     php artisan desktop:workstation set-driver --workstation=<UUID> --driver=chromium_cdp [--profile=<имя>]
     ```
   Демон применит изменение на следующем цикле синхронизации `/api/desktop/v1/config` (2–3 сек).

### Быстрые оптимизации `yandex_mv3`

Для профилей на Яндекс Браузере встроены защитные механизмы, снижающие потребление RAM и устраняющие типовые сбои при длительной работе:

- **Автовыгрузка неактивных вкладок (`discardIdleTabs`):** в `extension/background.js` (не чаще раза в 60 сек) неактивные вкладки выгружаются из памяти через `chrome.tabs.discard()`. Активные, закреплённые, воспроизводящие звук, загружающиеся, рабочие вкладки и вкладки с открытыми antibot-проверками не затрагиваются.
- **Очистка залипших lock-файлов (`cleanup_stale_singleton_locks`):** перед запуском профиля демон проверяет через `/proc/<pid>/stat`, жив ли процесс из `SingletonLock`; если процесс мёртв, устаревшие `SingletonLock`, `SingletonSocket` и `SingletonCookie` автоматически удаляются.
- **Чистый старт без crash-диалогов (`exit_type: "Normal"`):** при подготовке `Default/Preferences` для остановленного профиля выставляются `profile.exit_type = "Normal"` и `profile.exited_cleanly = true` (а также отключаются уведомления, переводчик, фоновый режим и префетч сети), чтобы после аварийного завершения браузер не блокировал работу окном «Восстановить страницы?».
- **Ограничение памяти через cgroups v2:** скрипт `install-systemd-user.sh` поддерживает `--memory-high` и `--memory-max`, записывая в unit-файл `MemoryAccounting=yes`, `MemoryHigh=...` и `MemoryMax=...`.

### Текущие ограничения `chromium_cdp`

- **Только Linux/POSIX:** транспорт `--remote-debugging-pipe` использует POSIX-пайпы `fd 3`/`fd 4`, `dup2`, `fcntl` и `setsid()`.
- **Одношаговая навигация:** `chromium_cdp` ожидает завершение единичной навигации (`Page.loadEventFired` или старт загрузки файла) и не ждёт прохождения интерактивных или многошаговых промежуточных antibot-проверок. Для площадок, где требуется интерактивное подтверждение в видимом браузере, оставляйте профиль на `yandex_mv3`.
- **TLS-стек Session-Broker:** быстрый HTTP-путь `Session-Broker` использует `reqwest` + `rustls` (а не сетевой стек Chromium). Если целевой сервер отклоняет запрос брокера или отдаёт challenge-страницу, демон сбрасывает сессию в RAM и повторяет задачу через браузерный драйвер.

## Безопасность

- Токен хранится только как хеш; на станции — в окружении демона, не в аргументах.
- Файл принимается только с проверкой SHA-256 и содержимого: HTML-страницы ошибок и Anubis
  отклоняются.
- Прокси и учётные данные передаются станции из Proxyma и не пишутся на диск.
