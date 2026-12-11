# Локальный сбор карточек и двухконтурный MV3 Download-Bridge ЕИС (`tools/desktop-worker`)

> **Главный принцип архитектуры (`PARSER_BROWSER_MODE=real` по умолчанию)**: живая работа с ЕИС (`zakupki.gov.ru`) выполняется **ТОЛЬКО в реальном видимом Яндекс Браузере оператора через MV3-расширение** (`chrome.proxy` + `chrome.offscreen` + `chrome.declarativeNetRequest` + `chrome.downloads` + `chrome.tabs` + `chrome.scripting` + Native Messaging). Режим `PARSER_BROWSER_MODE=headless` предназначен исключительно для локальных офлайн-тестов на фикстурах и **не используется** против живого `zakupki.gov.ru`. Команда `agelto-desktop-worker doctor` проверяет `PARSER_BROWSER_MODE` и все условия готовности окружения.

Исполнитель для Linux и Windows (`agelto-desktop-worker`) обеспечивает:
- **Сбор карточек ЕИС** («Общая информация» по 44-ФЗ, схема `eis.common_info_fields.v1`) и идемпотентную доставку результатов на сервер (`/api/desktop/v1/captures`);
  - **Блокировка тяжёлых ресурсов в фоновых вкладках (`declarativeNetRequest`, session rule `910004`)**: при открытии фоновой рабочей вкладки (`ensureWorkTab`) вкладка создаётся на `about:blank`, до начала навигации (`tabs.update`) на её `tabId` вешается правило блокировки `image`, `media`, `font`, а после захвата/ошибки/таймаута или закрытия вкладки (`chrome.tabs.onRemoved`) правило снимается. Обычные вкладки оператора и вкладки прохождения проверок/капчи не затрагиваются. `script` и `stylesheet` намеренно не блокируются: JS нужен для проверок ЕИС/Anubis, а CSS влияет на `innerText` при чтении полей карточки;
- **Единый Rust-демон (`agelto-desktop-worker daemon`)** с мультидрайверным ядром (`DriverRegistry`: `yandex_mv3` и `chromium_cdp` в одном процессе), динамической синхронизацией прокси из Proxyma, локальными прозрачными прокси (`127.0.0.1:0` с поддержкой `http`, `https` через `tokio-rustls`, `socks5`/`socks5h` upstream) и RAM-only `Session-Broker`;
- **Двухконтурный MV3 Download-Bridge** для резервного скачивания вложений ЕИС (до `256 MiB`) без двойного S3 PUT:
  - **Control Plane:** постоянный порт `connectNative('ru.agelto.desktop')` (`< 1 MiB`), одноразовый 256-bit Bearer-токен хранится **строго в RAM** (`daemon`/`ingest.rs`, никогда не пишется в SQLite или на диск) и передаётся по `sync.sock` (`0600`, `SO_PEERCRED`);
  - **Data Plane Tier-1 (основной):** локальный эфемерный HTTP/1.1 ingest-сервер (`src/ingest.rs`, `127.0.0.1:0`) принимает потоковые `4 MiB` `PUT`-чанки от `extension/offscreen.js` (с временным `Referer` через `declarativeNetRequest`, ручной валидацией редиректов до 3 хопов и Probe-and-Adapt `Range`), проверяя на каждом запросе точный `Host: 127.0.0.1:<port>`, точный `Origin: chrome-extension://dppclpdomednagohpngppiegpldkpofa`, `Sec-Fetch-Site` (`none`/`same-origin`), `Authorization: Bearer` через `subtle::ConstantTimeEq`, потолок размера (`413`) и **8 KiB Anubis/HTML guard (`422`)** до записи `.part` (`0600`) и потоковой загрузки в `POST /api/desktop/v1/downloads/{task}/upload`;
  - **Data Plane Tier-2 (fallback):** `chrome.downloads.download()` в изолированный `<profile_root>/downloads/agelto-jobs/<job_id>.bin` (`0700`) с контролем карантина Яндекс Protect, проверкой containment через `canonicalize()`, 8 KiB Anubis guard и `SHA-256`;
- **Офлайн-импорт сохранённого HTML** (`import-card`) встроенным Rust-парсером (`src/html_card.rs`, без PHP-подпроцесса).

## Режимы работы

| Режим | Зависимости | Команда запуска | Собственник окна | Хранение результата | Признак успеха | Восстановление |
|---|---|---|---|---|---|---|
| **1. Именованный профиль + расширение MV3 + `daemon` (`yandex_mv3`)** | Release-бинарник Rust, обычный Яндекс Браузер, расширение (`extension/`) | `daemon --driver yandex_mv3`, `profile-create ИМЯ`, `profile-start ИМЯ` | Оператор / `daemon` (видимое окно) | SQLite (`jobs.sqlite`) + `jobs.results/<UUID>.json` | В popup: «Карточка № … сохранена в Agelto.»; `show UUID` → `finished` и наличие JSON | При перезапуске браузера повторно включить расширение (или установить managed-политику) и проверить `profiles` (`connected: true`); при `source_unavailable` выполнить `resume UUID REV` |
| **2. Виртуальный headless-драйвер (`chromium_cdp`)** | Release-бинарник Rust, установленный Chrome/Chromium (без MV3 и `sudo`) | `daemon --driver chromium_cdp`, `doctor --driver chromium_cdp` | Нет (1 фоновый шард `--headless=new` по `--remote-debugging-pipe`, `BrowserContext` на задачу) | SQLite (`jobs.sqlite`) + staging (`0600`) + RAM `SessionStore` | `doctor --driver chromium_cdp` → `ready: true`; задачи уходят с `X-Transfer-Mode`: `session_broker`, `browser_fetch` или `browser_download` | Плановый ресайклинг шарда каждые 100 задач; при сбое процесса шард пересоздаётся автоматически |
| **3. Ручной импорт HTML (`import-card`)** (аварийный / после `verification_failed`) | Только Rust-бинарник `agelto-desktop-worker` | `import-card UUID /путь/к/карточке.html` | Нет (офлайн-разбор локального файла без сети) | SQLite (`jobs.sqlite`) + `jobs.results/<UUID>.json` | JSON в stdout с `revision`, `show UUID` → `finished`, JSON записан | Повторный вызов `import-card` с тем же файлом идемпотентен; при ошибке номера/ИКЗ исходный статус сохраняется |

Идентичность закупки подтверждается по DOM (ровно один узел `.cardMainInfo__purchaseLink` с 19-значным номером) и наличию 36-значного ИКЗ; в режиме расширения дополнительно сверяется канонический URL вкладки `common-info.html`.

## Расширение в обычном Яндекс Браузере

Из каталога `tools/desktop-worker` выполните `cargo build --release --locked`. Создайте выделенный профиль и откройте его (при необходимости путь к браузеру задаётся флагом `--browser`):

```sh
target/release/agelto-desktop-worker profile-create eis-1
target/release/agelto-desktop-worker profile-open eis-1
```

Готовность профиля состоит из **четырёх отдельных этапов**:
1. **Создание профиля** (`profile-create`) — создаёт каталог `jobs.profiles/<имя>/data`, изолированный каталог загрузок `jobs.profiles/<имя>/downloads` (`0700`) и регистрирует локальный хост `ru.agelto.desktop`.
2. **Установка расширения** — на странице `chrome://extensions/` включите режим разработчика, нажмите «Загрузить распакованное расширение» и выберите каталог из поля `extension` команды `profile-create`.
3. **Разрешение после перезапуска браузера** — для автоматической установки и сохранения активности после перезапуска установите managed-политику (`packaging/install-yandex-policy.sh`).
4. **Активное соединение** (`profiles` → `connected: true`) — подтверждает связь расширения с локальным журналом через Native Messaging.

```sh
target/release/agelto-desktop-worker profiles
target/release/agelto-desktop-worker queue-card 340fa329-e394-4537-85ac-c4d6018103d8 ea20 0338200009125000001 --profile eis-1
```

## Динамическая синхронизация прокси и скачивание документов (`daemon`)

Рабочая станция синхронизируется с сервером Agelto через встроенный Rust-демон `agelto-desktop-worker daemon` и серверный API `/api/desktop/v1/{config,ack,captures,downloads/*}`:

1. **Регистрация станции на сервере** (один раз; при указании `--route-profile eis-download` или `eis-detail` новые прокси из профиля маршрутов Proxyma автоматически получают браузерные профили `pxm-<sha256-12>`):
   ```sh
   php artisan desktop:workstation register --name=ws-eis-1 --route-profile=eis-download
   php artisan desktop:workstation status
   ```
   При необходимости конкретный профиль можно привязать, переключить драйвер или отвязать вручную:
   ```sh
   php artisan desktop:workstation bind --workstation=<UUID> --profile=eis-1 --route=<ROUTE_UUID> [--driver=yandex_mv3|chromium_cdp]
   php artisan desktop:workstation set-driver --workstation=<UUID> --driver=yandex_mv3|chromium_cdp [--profile=eis-1]
   php artisan desktop:workstation unbind --workstation=<UUID> --profile=eis-1
   ```
2. **Запуск локального Rust-демона на рабочей станции** (рекомендуется через `systemd --user`, чтобы демон и профили браузера жили независимо от терминала и AI-агента; токен передаётся **только** через переменную окружения, не в `argv`; правило `<-loopback>` в `--bypass` строго запрещено):
   ```sh
   # Автономный user-сервис (без sudo; поддерживаются --driver, --chromium-bin, --memory-high, --memory-max):
   ./tools/desktop-worker/packaging/install-systemd-user.sh \
     --server https://agelto.example \
     --token "<TOKEN>" \
     --driver yandex_mv3 \
     --memory-high 4G \
     --memory-max 6G \
     --max-open-profiles 10 \
     --enable

   # Или вручную для отладки:
   AGELTO_SYNC_URL=https://agelto.example AGELTO_SYNC_TOKEN=<TOKEN> \
     target/release/agelto-desktop-worker daemon --driver yandex_mv3 --interval-ms 2000 --max-open-profiles 10
   ```
   **Управление профилями браузера через `daemon` (отвязано от терминала/агента, гарантированный синглтон 1 окно на профиль):**
   ```sh
   target/release/agelto-desktop-worker profile-start eis-1      # или --all
   target/release/agelto-desktop-worker profile-stop eis-1       # или --all
   target/release/agelto-desktop-worker profiles                 # running, pid, startedAt, connected
   # Либо удалённо из PHP/админки через серверный флаг desired_running:
   php artisan desktop:workstation start-profiles --workstation=<UUID> [--profile=eis-1]
   php artisan desktop:workstation stop-profiles --workstation=<UUID> [--profile=eis-1]
   php artisan desktop:workstation release-profiles --workstation=<UUID>
   ```
3. **Инварианты безопасности и отказоустойчивости**:
   - **Fail-closed повсеместно**: управляемый профиль невозможно открыть через `profile-open` без активного локального прокси в демоне; при удалении/отключении/нездоровье маршрута или HTTP 401 от сервера расширение переводится в `blocked` (`127.0.0.1:1`) без прямого выхода.
   - **Запрет `<-loopback>` в `mode === 'proxy'`**: отклоняется в CLI `--bypass` и отфильтровывается в `extension/background.js`, чтобы локальные `PUT`-чанки на `127.0.0.1:<port>` и одноразовые Bearer-токены никогда не уходили во внешний прокси.
   - **Секреты не попадают на диск**: учётные данные прокси и одноразовые Bearer-токены `ingest.rs` хранятся **только в оперативной памяти** (с `Zeroizing`), никогда не записываются в SQLite (`desktop_profile_proxies` и `desktop_download_tasks` содержат только несекретные метаданные), `argv`, JSON результатов и логи.
   - **8 KiB Anubis/HTML guard**: HTML-страницы ошибок и Anubis PoW отклоняются в `offscreen.js` (с открытием вкладки для прохождения проверки) и повторно в `src/ingest.rs` / Tier-2 до загрузки в Agelto.
   - **Немаршрутизируемые capture-события** записываются в `deadletter.jsonl` (`0600`) вместо тихой потери.

## Автоматическая установка расширения и развёртывание новой рабочей станции

Чтобы расширение Agelto автоматически устанавливалось и оставалось **всегда включённым** во всех текущих и новых профилях Яндекс Браузера (без ручного нажатия «Включить» после перезапуска), выполните **один раз на рабочую станцию**:

1. **Сборка подписанного `.crx` и `updates.xml`** (требуется приватный ключ `.pem`, соответствующий ID `dppclpdomednagohpngppiegpldkpofa`, хранится вне git, например `~/.config/agelto/agelto-extension.pem`):
   ```sh
   ./tools/desktop-worker/packaging/pack-extension.sh \
     --key ~/.config/agelto/agelto-extension.pem \
     --base-url https://agelto.example/desktop-extension \
     --out-dir public/desktop-extension
   ```
   Для локального dev-стенда (`127.0.0.1:8080`) укажите `--base-url http://127.0.0.1:8080/desktop-extension`. Команда записывает URL обновлений в манифест внутри подписанного пакета.
2. **Разовая установка системной managed-политики Яндекс Браузера** (один раз на машину, действует сразу на все текущие и будущие профили):
   ```sh
   sudo ./tools/desktop-worker/packaging/install-yandex-policy.sh \
     --update-url https://agelto.example/desktop-extension/updates.xml
   ```
   Политика записывается в `/etc/opt/yandex/browser/policies/managed/agelto-extension.json` (`0644`) и дополнительно фиксирует `NativeMessagingAllowlist`, `WebRtcIPHandling=disable_non_proxied_udp`, `QuicAllowed=false`, `DnsOverHttpsMode=off`.
   Для принудительной установки внешнего CRX используйте Яндекс Браузер для организаций. Политика закрепляет источник обновлений и для уже установленных пакетов. Станциям со старой политикой без `override_update_url` достаточно один раз применить её заново. При следующих релизах опубликуйте `.crx` и `updates.xml`, дважды перезапустите активные профили через `profile-stop` и `profile-start` и проверьте `extensionVersion` в выводе `profiles`.
   Если расширение уже ставится из локального `external_crx` и политику менять не нужно:
   ```sh
   sudo ./tools/desktop-worker/packaging/install-yandex-policy.sh \
     --crx-only \
     --crx public/desktop-extension/agelto-extension.crx
   ```
3. **Проверка готовности всей рабочей станции (health check)**:
   ```sh
   tools/desktop-worker/target/release/agelto-desktop-worker doctor
   ```
   Команда `doctor` проверяет:
   - режим `PARSER_BROWSER_MODE=real` и наличие бинарника Яндекс Браузера;
   - наличие, права чтения, валидность JSON и совпадение `EXT_ID` в `/etc/opt/yandex/browser/policies/managed/agelto-extension.json` (`checks.managed_policy_installed`, `checks.managed_policy_valid`, `checks.managed_policy_issues`);
   - целостность Native Messaging хостов и прав для каждого профиля (`checks.profile_native_hosts_ok`);
   - работу `daemon`, синхронизацию прокси и подключение расширений по каждому профилю.
4. **Обратная связь, если политика не установлена:** при запуске `daemon` и `profile-open` выводится явное предупреждение `[WARN]` в `stderr`, а в popup самого расширения отображается предупреждение `⚠ Политика браузера не установлена (после перезапуска расширение может отключиться).`

`profiles` возвращает имя, признак действующего соединения (`connected`) и время последнего обращения (`lastSeen`) в Unix-секундах. Каталоги профилей находятся рядом с БД в `jobs.profiles/<имя>/data`.

## Мультидрайверность (`yandex_mv3` / `chromium_cdp`) и справочник CLI / env

Внутри `daemon` зарегистрированы оба драйвера (`DriverRegistry`), а выбор конкретного драйвера задаётся по умолчанию флагом/переменной и может переопределяться **для каждого профиля** через серверную конфигурацию (`driver_kind` в Filament «Прокси → Браузерные узлы» или `desktop:workstation set-driver`). Подробное архитектурное описание — в `docs/dev/desktop-worker.md`.

```text
agelto-desktop-worker daemon (DriverRegistry + proxy.rs + RAM SessionStore)
 ├── yandex_mv3   — видимые профили Яндекс Браузера + MV3 + Native Messaging
 └── chromium_cdp — 1 headless Chromium shard (--remote-debugging-pipe)
                    + эфемерные BrowserContext на задачу (browser_fetch / browser_download / capture_card)
```

### Флаги CLI и переменные окружения драйверов

| Параметр / переменная | Где используется | Назначение и значение по умолчанию |
|:--|:--|:--|
| `--driver <yandex_mv3\|chromium_cdp>` | `daemon`, `doctor`, `install-systemd-user.sh` | Драйвер по умолчанию (алиасы в CLI: `yandex`/`mv3`, `chromium`/`cdp`). Переопределяет `AGELTO_BROWSER_DRIVER` |
| `AGELTO_BROWSER_DRIVER` | `daemon`, `doctor` | Драйвер по умолчанию при отсутствии `--driver` (по умолчанию `yandex_mv3`) |
| `--chromium-bin <path>` | `daemon`, `doctor`, `install-systemd-user.sh` | Путь к бинарнику Chrome/Chromium для `chromium_cdp` |
| `AGELTO_CHROMIUM_BIN` | `daemon`, `doctor` | Переменная окружения с путём к бинарнику Chrome/Chromium (если не задано — автопоиск `/usr/bin/google-chrome`, `/usr/bin/chromium`, `/usr/bin/chromium-browser`, `/snap/bin/chromium`) |
| `AGELTO_TRUSTED_CA_PEM` | `daemon`, `doctor` | Путь к PEM-бандлу доверенных CA для автоизвлечения SPKI-хешей в `chromium_cdp` (по умолчанию автопоиск `docker/php/certs/russian-trusted-ca.pem`) |
| `AGELTO_CDP_MAX_CONCURRENCY` | `daemon`, `doctor` | Лимит одновременных `BrowserContext` в `chromium_cdp` (по умолчанию `4`, диапазон `1..=32`) |
| `--memory-high <val>`, `--memory-max <val>` | `install-systemd-user.sh` | Лимиты RAM cgroups v2 (`MemoryAccounting=yes`, `MemoryHigh`, `MemoryMax`) для `agelto-desktop-worker.service` |

### Быстрый старт `chromium_cdp`

```sh
# 1. Проверка наличия Chromium, SPKI CA и состояния демона (без MV3/sudo):
target/release/agelto-desktop-worker doctor --driver chromium_cdp

# 2. Установка user-сервиса с лимитами cgroups v2:
./tools/desktop-worker/packaging/install-systemd-user.sh \
  --server https://agelto.example \
  --token "<WORKSTATION_TOKEN>" \
  --driver chromium_cdp \
  --chromium-bin /usr/bin/chromium \
  --memory-high 2G \
  --memory-max 3G \
  --enable

# 3. Переключение профиля (или всех профилей узла) на chromium_cdp:
php artisan desktop:workstation set-driver --workstation=<UUID> --driver=chromium_cdp [--profile=<имя>]
```

## Управляющие RPC через Centrifugo v6

В режиме `AGELTO_SYNC_CENTRIFUGO=1` воркер переиспользует исходящий WebSocket к `/connection/websocket` на том же сервере, что и `AGELTO_SYNC_URL`. Конфигурация и получение аренды идут по RPC `desktop:config` и `desktop:next`. При недоступности WebSocket воркер переходит на HTTP с очередного чтения конфигурации. При обрыве во время `desktop:next` тот же запрос не отправляется повторно через HTTP. ACK, продление аренды и передача файлов используют действующий HTTP API.

Для production Compose подключите [compose.desktop-control.yml](../../docker/compose.desktop-control.yml) после `docker-compose.prod.yml` в `COMPOSE_FILE` окружения релиза. Overlay запускает Centrifugo на `127.0.0.1:8008` и включает PostgreSQL consumer. После миграции создайте два файла в `local/secrets/` с правами `0640` и группой `33` для чтения воркерами контейнеров.

- `desktop_control_token` содержит случайный токен прокси, например результат `openssl rand -hex 32`.
- `desktop_outbox_dsn` содержит DSN отдельной роли PostgreSQL с правами `CONNECT`, `USAGE` на схему `public`, `SELECT` и `DELETE` на `public.prc_desktop_centrifugo_outbox`. Для PostgreSQL из того же Compose используйте хост `postgres`.

Запустите релиз с overlay и обновите HTTPS-сайт по [шаблону NGINX](../../docker/host/nginx/agelto.conf). Перед перезагрузкой проверьте `nginx -t`. Шаблон публикует только `/connection/websocket` и закрывает внешние запросы к служебным маршрутам `/api/desktop/v1/centrifugo/`. Убедитесь, что `desktop-control` здоров в `docker compose ps`, затем включите `AGELTO_SYNC_CENTRIFUGO=1` на станции и проверьте синхронизацию.

Для отдельного Centrifugo v6.9+ используйте `packaging/centrifugo.json` и задайте два внутренних URL:

- `CENTRIFUGO_CLIENT_PROXY_CONNECT_ENDPOINT=http://<agelto>/api/desktop/v1/centrifugo/connect`
- `CENTRIFUGO_RPC_PROXY_ENDPOINT=http://<agelto>/api/desktop/v1/centrifugo/rpc`

Задайте `CENTRIFUGO_VAR_DESKTOP_PROXY_TOKEN` со значением секрета `DESKTOP_CENTRIFUGO_PROXY_TOKEN` в Laravel. Centrifugo передаёт Laravel этот секрет и токен станции из заголовка `Authorization` WebSocket Upgrade при подключении и при каждом RPC. Держите маршруты RPC во внутренней сети, а через TLS-прокси опубликуйте `/connection/websocket` с поддержкой `Upgrade` и сохранением `Authorization`. Если передаёте IP станции через `X-Forwarded-For`, HTTPS-прокси должен устанавливать его из адреса клиента, а Laravel — доверять прокси Centrifugo.

Чтобы включить уведомления об изменениях, задайте Laravel `DESKTOP_CENTRIFUGO_PUSH=true` и на Centrifugo `CENTRIFUGO_CONSUMERS_DESKTOP_ENABLED=true` вместе с `CENTRIFUGO_CONSUMERS_DESKTOP_POSTGRESQL_DSN`. Consumer читает `prc_desktop_centrifugo_outbox` из базы Agelto и использует `LISTEN/NOTIFY`. При PgBouncer в режиме транзакций укажите прямой DSN для LISTEN через `CENTRIFUGO_CONSUMERS_DESKTOP_POSTGRESQL_PARTITION_NOTIFICATION_DSN`. В режиме push воркер подписывается на собственный канал, сверяет состояние по уведомлению и планово раз в 15 секунд или реже, если `--interval-ms` больше. При потере подписки восстанавливается обычный интервал опроса.

Для нескольких экземпляров Centrifugo на разных хостах добавьте [compose.desktop-control-cluster.yml](../../docker/compose.desktop-control-cluster.yml) после `compose.desktop-control.yml` на каждом хосте. Направьте WebSocket через HTTPS-балансировщик на локальный ingress каждого экземпляра. У всех экземпляров должны совпадать секрет прокси и база приложения, из которой consumer читает outbox.

Создайте `local/secrets/desktop_control_cluster_dsn` на каждом хосте с правами `0640` и группой `33`. Укажите прямой DSN одной общей выделенной базы PostgreSQL под отдельной ролью с `CONNECT`, `USAGE` и `CREATE` для её схемы. Centrifugo создаёт собственные таблицы и функции брокера и контроллера. Этот DSN используют `CENTRIFUGO_BROKER_POSTGRES_DSN` и `CENTRIFUGO_CONTROLLER_POSTGRES_DSN`. Брокер доставляет push по каналу станции, контроллер распространяет принудительное отключение по всем экземплярам. PostgreSQL-режим Centrifugo экспериментальный. Перед включением в production проверьте доставку и отзыв доступа на стенде с несколькими экземплярами. [Документация Centrifugo](https://centrifugal.dev/docs/server/engines#postgresql-only-multi-node-deployment)

## Прямая загрузка через S3 Multipart

Задайте Laravel `DESKTOP_S3_UPLOAD_ENDPOINT` с HTTPS-адресом текущего диска документов, доступным рабочим станциям. Публичный и внутренний адреса должны обслуживать один бакет. В штатном Silo команда `make prod:storage:init` с включённым endpoint добавляет суточное удаление текущих и предыдущих версий объектов под `desktop-multipart/`. Незавершённые загрузки очищает фоновый процесс Silo. Для внешнего S3 задайте правила удаления временных объектов и прекращения незавершённых загрузок с учётом `root` диска. На воркере включите `AGELTO_SYNC_S3_MULTIPART=1`.

Воркер запрашивает подписанные URL на части по 8 МиБ в `/downloads/{id}/multipart/start`, отправляет до шести частей одновременно и вызывает `/downloads/{id}/multipart/complete`. Файлы до 8 МиБ передаются одной частью в том же протоколе. Laravel подписывает размер и SHA‑256 каждой части на срок до 10 минут, проверяет аренду перед завершением и сверяет итоговый файл перед публикацией. Предел S3 Multipart составляет 256 МиБ и дополнительно ограничен настройками задачи. При явном ответе `multipart_disabled` или размере свыше 256 МиБ воркер использует потоковый HTTP upload. Повторы завершения возвращают квитанцию той же аренды.

## Узел Windows

Соберите `agelto-desktop-worker.exe` для Windows и разместите каталог `extension` рядом с ним. Запускайте воркер под тем же интерактивным пользователем, что и Яндекс Браузер. Журнал по умолчанию находится в `%LOCALAPPDATA%\agelto\desktop\jobs.sqlite`.

1. Выполните `profile-create <имя>` для регистрации Native Messaging Host текущего пользователя. Установите подписанное расширение по политике вашей организации и проверьте её в `browser://policy`.
2. Передайте действующий токен станции через stdin в `store-token`. Воркер сохраняет его через DPAPI текущего пользователя. Расшифровка выполняется внутри `daemon`. Опция `--token-env` сохраняет прежний способ передачи токена через переменную окружения.
3. Запустите `agelto-desktop-worker.exe daemon --server https://agelto.example`. Управляйте профилями через `profile-start`, `profile-stop`, `profiles` и `doctor`. При пользовательском `--db` используйте тот же путь во всех командах.

Windows-узел использует локальный именованный канал для команд демона и Job Object для дерева каждого браузера. Для `yandex_mv3` отдельно настройте системную политику расширения и зарегистрируйте станцию.

Для `chromium_cdp` установите Chrome или Chromium с поддержкой `--remote-debugging-io-pipes`. Воркер ищет браузер в стандартных каталогах Windows. Путь можно задать через `AGELTO_CHROMIUM_BIN` или `--chromium-bin` в командах `daemon` и `doctor`. Драйвер передаёт CDP по двум наследуемым каналам процесса без TCP-порта.

Команда `cargo test --locked` на Windows проверяет DPAPI, завершение дерева процессов, обмен между CLI и демоном и наследование CDP-каналов. Для теста TLS-прокси нужен `openssl` в `PATH`. Тесты скачивания и захвата страниц используют локальный Chrome или Chromium, если он установлен. Сквозные сценарии CDP проверены на Windows Server 2022 с Chrome for Testing 159.0.8154.59.

## Проверка

1. **Rust unit & integration тесты:**
   ```sh
   cd tools/desktop-worker
   cargo fmt --check
   cargo clippy --all-targets -- -D warnings
   cargo test
   ```
2. **Проверка MV3-расширения (синтаксис и unit-тесты):**
   ```sh
   for f in tools/desktop-worker/extension/*.js tools/desktop-worker/extension/*.mjs; do node --check "$f"; done
   node --test tools/desktop-worker/tests/extension-download-utils.test.mjs
   ```
3. **Проверка двух одновременных профилей и Native Messaging (на изолированном дисплее после `cargo build --release --locked`):**
   `xvfb-run -a env WAYLAND_DISPLAY= XDG_SESSION_TYPE=x11 node tools/desktop-worker/tests/profiles.mjs`
4. **Проверка маршрута прокси (`browser/check-route.mjs`):**
   `xvfb-run -a env WAYLAND_DISPLAY= XDG_SESSION_TYPE=x11 node tools/desktop-worker/tests/route-auth.mjs`

## Журнал и доставка событий

По умолчанию журнал расположен в `$XDG_STATE_HOME/agelto/desktop/jobs.sqlite` (или `~/.local/state/agelto/desktop/jobs.sqlite`).

```sh
echo '{"stage":"detail"}' | agelto-desktop-worker --db jobs.sqlite start "$work"
echo '{"section":"documents"}' | agelto-desktop-worker --db jobs.sqlite checkpoint "$work" 1
echo '{"reason":"manual_review"}' | agelto-desktop-worker --db jobs.sqlite pause "$work" 2
agelto-desktop-worker --db jobs.sqlite recover
agelto-desktop-worker --db jobs.sqlite show "$work" 2
agelto-desktop-worker --db jobs.sqlite resume "$work" 3
agelto-desktop-worker --db jobs.sqlite finish "$work" 4 < result.json
```

`next` возвращает старейшее неподтверждённое событие или JSON `null`; `ack WORK REVISION` подтверждает доставку.
