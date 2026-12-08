# Локальный сбор карточек и двухконтурный MV3 Download-Bridge ЕИС (`tools/desktop-worker`)

> **Главный принцип архитектуры (`PARSER_BROWSER_MODE=real` по умолчанию)**: живая работа с ЕИС (`zakupki.gov.ru`) выполняется **ТОЛЬКО в реальном видимом Яндекс Браузере оператора через MV3-расширение** (`chrome.proxy` + `chrome.offscreen` + `chrome.declarativeNetRequest` + `chrome.downloads` + `chrome.tabs` + `chrome.scripting` + Native Messaging). Режим `PARSER_BROWSER_MODE=headless` предназначен исключительно для локальных офлайн-тестов на фикстурах и **не используется** против живого `zakupki.gov.ru`. Команда `agelto-desktop-worker doctor` проверяет `PARSER_BROWSER_MODE` и все условия готовности окружения.

Исполнитель для Linux (`agelto-desktop-worker`) обеспечивает:
- **Сбор карточек ЕИС** («Общая информация» по 44-ФЗ, схема `eis.common_info_fields.v1`) и идемпотентную доставку результатов на сервер (`/api/desktop/v1/captures`);
  - **Блокировка тяжёлых ресурсов в фоновых вкладках (`declarativeNetRequest`, session rule `910004`)**: при открытии фоновой рабочей вкладки (`ensureWorkTab`) вкладка создаётся на `about:blank`, до начала навигации (`tabs.update`) на её `tabId` вешается правило блокировки `image`, `media`, `font`, а после захвата/ошибки/таймаута или закрытия вкладки (`chrome.tabs.onRemoved`) правило снимается. Обычные вкладки оператора и вкладки прохождения проверок/капчи не затрагиваются. `script` и `stylesheet` намеренно не блокируются: JS нужен для проверок ЕИС/Anubis, а CSS влияет на `innerText` при чтении полей карточки;
- **Единый Rust-демон (`agelto-desktop-worker daemon`)** с динамической синхронизацией прокси из Proxyma в именованные профили Яндекс Браузера и локальными прозрачными HTTP/HTTPS CONNECT-прокси (`127.0.0.1:0` с поддержкой `tokio-rustls` для `https` upstream);
- **Двухконтурный MV3 Download-Bridge** для резервного скачивания вложений ЕИС (до `256 MiB`) без двойного S3 PUT:
  - **Control Plane:** постоянный порт `connectNative('ru.agelto.desktop')` (`< 1 MiB`), одноразовый 256-bit Bearer-токен хранится **строго в RAM** (`daemon`/`ingest.rs`, никогда не пишется в SQLite или на диск) и передаётся по `sync.sock` (`0600`, `SO_PEERCRED`);
  - **Data Plane Tier-1 (основной):** локальный эфемерный HTTP/1.1 ingest-сервер (`src/ingest.rs`, `127.0.0.1:0`) принимает потоковые `4 MiB` `PUT`-чанки от `extension/offscreen.js` (с временным `Referer` через `declarativeNetRequest`, ручной валидацией редиректов до 3 хопов и Probe-and-Adapt `Range`), проверяя на каждом запросе точный `Host: 127.0.0.1:<port>`, точный `Origin: chrome-extension://dppclpdomednagohpngppiegpldkpofa`, `Sec-Fetch-Site` (`none`/`same-origin`), `Authorization: Bearer` через `subtle::ConstantTimeEq`, потолок размера (`413`) и **8 KiB Anubis/HTML guard (`422`)** до записи `.part` (`0600`) и потоковой загрузки в `POST /api/desktop/v1/downloads/{task}/upload`;
  - **Data Plane Tier-2 (fallback):** `chrome.downloads.download()` в изолированный `<profile_root>/downloads/agelto-jobs/<job_id>.bin` (`0700`) с контролем карантина Яндекс Protect, проверкой containment через `canonicalize()`, 8 KiB Anubis guard и `SHA-256`;
- **Офлайн-импорт сохранённого HTML** (`import-card`) встроенным Rust-парсером (`src/html_card.rs`, без PHP-подпроцесса).

## Режимы работы

| Режим | Зависимости | Команда запуска | Собственник окна | Хранение результата | Признак успеха | Восстановление |
|---|---|---|---|---|---|---|
| **1. Именованный профиль + расширение MV3 + `daemon`** (основной) | Release-бинарник Rust, обычный Яндекс Браузер, расширение (`extension/`) | `daemon`, `profile-create ИМЯ`, `profile-open ИМЯ`, `queue-card UUID proc num --profile ИМЯ` | Оператор (открывает, переключает и закрывает окно сам) | SQLite (`jobs.sqlite`) + `jobs.results/<UUID>.json` | В popup: «Карточка № … сохранена в Agelto.»; `show UUID` → `finished` и наличие JSON | При перезапуске браузера повторно включить расширение (или установить managed-политику) и проверить `profiles` (`connected: true`); при `source_unavailable` выполнить `resume UUID REV` |
| **2. Ручной импорт HTML (`import-card`)** (аварийный / после `verification_failed`) | Только Rust-бинарник `agelto-desktop-worker` | `import-card UUID /путь/к/карточке.html` | Нет (офлайн-разбор локального файла без сети) | SQLite (`jobs.sqlite`) + `jobs.results/<UUID>.json` | JSON в stdout с `revision`, `show UUID` → `finished`, JSON записан | Повторный вызов `import-card` с тем же файлом идемпотентен; при ошибке номера/ИКЗ исходный статус сохраняется |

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
   При необходимости конкретный профиль можно привязать или отвязать вручную:
   ```sh
   php artisan desktop:workstation bind --workstation=<UUID> --profile=eis-1 --route=<ROUTE_UUID>
   php artisan desktop:workstation unbind --workstation=<UUID> --profile=eis-1
   ```
2. **Запуск локального Rust-демона на рабочей станции** (рекомендуется через `systemd --user`, чтобы демон и профили браузера жили независимо от терминала и AI-агента; токен передаётся **только** через переменную окружения, не в `argv`; правило `<-loopback>` в `--bypass` строго запрещено):
   ```sh
   # Автономный user-сервис (без sudo):
   ./tools/desktop-worker/packaging/install-systemd-user.sh \
     --server https://agelto.example \
     --token "<TOKEN>" \
     --max-open-profiles 10 \
     --enable

   # Или вручную для отладки:
   AGELTO_SYNC_URL=https://agelto.example AGELTO_SYNC_TOKEN=<TOKEN> \
     target/release/agelto-desktop-worker daemon --interval-ms 2000 --max-open-profiles 10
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
   Для локального dev-стенда (`127.0.0.1:8080`) укажите `--base-url http://127.0.0.1:8080/desktop-extension`.
2. **Разовая установка системной managed-политики Яндекс Браузера** (один раз на машину, действует сразу на все текущие и будущие профили):
   ```sh
   sudo ./tools/desktop-worker/packaging/install-yandex-policy.sh \
     --update-url https://agelto.example/desktop-extension/updates.xml
   ```
   Политика записывается в `/etc/opt/yandex/browser/policies/managed/agelto-extension.json` (`0644`) и дополнительно фиксирует `NativeMessagingAllowlist`, `WebRtcIPHandling=disable_non_proxied_udp`, `QuicAllowed=false`, `DnsOverHttpsMode=off`.
   При последующем добавлении новых профилей или обновлении версии `.crx`/`updates.xml` повторно запускать `sudo` не требуется.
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
