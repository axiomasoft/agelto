---
audience: dev
type: explanation
status: living
---

# Desktop-воркер и резервное скачивание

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
`X-Content-SHA256` (строчный), `X-Transfer-Mode` (`mv3_loopback` или `chrome_downloads`),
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
php artisan desktop:workstation bind --workstation=<UUID> --profile=<имя> --route=<UUID>
php artisan desktop:workstation unbind --workstation=<UUID> --profile=<имя>
php artisan desktop:workstation disable|enable|rotate-token --workstation=<UUID>
php artisan desktop:workstation start-profiles --workstation=<UUID> [--profile=<имя>]
php artisan desktop:workstation stop-profiles --workstation=<UUID> [--profile=<имя>]
php artisan desktop:workstation release-profiles --workstation=<UUID> [--profile=<имя>]
```

`register` и `rotate-token` печатают токен один раз; повторно его получить нельзя. Состояние
станций и очередь видны на странице «Управление парсингом смет»
([инструкция оператора](../operators/how-to/connect-desktop-worker.md)).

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
- **Проверка готовности перед запуском парсинга:** всегда начинайте с `agelto-desktop-worker doctor` — он проверяет наличие и валидность `/etc/opt/yandex/browser/policies/managed/agelto-extension.json`, права Native Messaging хостов, работу `daemon`, прокси и подключение расширений.

## Безопасность

- Токен хранится только как хеш; на станции — в окружении демона, не в аргументах.
- Файл принимается только с проверкой SHA-256 и содержимого: HTML-страницы ошибок и Anubis
  отклоняются.
- Прокси и учётные данные передаются станции из Proxyma и не пишутся на диск.
