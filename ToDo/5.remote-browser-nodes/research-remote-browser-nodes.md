# Архитектура распределённых браузерных узлов (Linux и Windows)

Инженерное исследование по масштабированию связки **Laravel + PostgreSQL + Filament ↔ `agelto-desktop-worker` (Rust)** на внешние рабочие станции с Linux и Windows за NAT.

---

## Резюме и ключевые решения

1. **Разделение плоскостей (Control Plane / Data Plane Split):**
   - **Control Plane:** исходящий WebSocket от агента к **Centrifugo v6** (`>= 6.9.0`, PostgreSQL-контроллер без Redis) поверх TCP 443.
   - **Data Plane:** прямая загрузка артефактов (до 256 МБ) напрямую с узла в S3-совместимое хранилище по presigned / multipart URL (части по 8 МБ), минуя PHP-FPM.
2. **Аутентификация узлов:** одноразовый enrollment-токен → локальная пара ключей **Ed25519** (Windows DPAPI `Scope::User` / Linux `systemd-creds` `LoadCredentialEncrypted`) → короткоживущие **JWT** (15 мин) с мгновенным принудительным разрывом (`disconnect`) в Centrifugo при отзыве узла.
3. **Локальный контур внутри узла (5–15 профилей):** единый Rust-демон держит встроенный HTTP-сервер обновлений `.crx` (`127.0.0.1:47890`), локальный per-profile прокси-форвардер (`127.0.0.1:<port>` для горячей смены upstream без рестарта браузера и без передачи паролей в CLI/расширение) и аутентифицированный loopback WebSocket-мост `127.0.0.1` (только для MV3 Service Worker).
4. **Критическое ограничение браузеров на недоменной Windows:** потребительский Яндекс Браузер запрещает `ExtensionInstallForcelist`, а корпоративный «Яндекс Браузер для организаций» (как Chrome и Edge) применяет `ExtensionInstallForcelist` / `ExtensionSettings` для сторонних `.crx` на Windows **только в домене AD или через платную Консоль управления Яндекса** (на Linux политики работают из локального JSON без домена). Альтернатива без прав администратора и домена на обеих ОС (если порталы не проверяют бренд `YaBrowser`) — небрендированный **Chromium-Gost** (`deemru/Chromium-Gost`, ветки Chromium 151–152) с `--load-extension`.
5. **Оптимизация памяти узла (расчётная модель для 15 профилей):** связка RAM Session-Broker + `chrome.tabs.discard()` + отключение лишних модулей браузера политиками + лимиты `cgroups v2` / Windows Job Objects снижает пиковое потребление RAM примерно на **45–55%** (~с 12,8 ГБ до ~5,8 ГБ) при сохранении полноценного окружения для JS/PoW-проверок.
6. **Конкурентный доступ на сервере:** вместо простых TTL-блокировок — атомарная аренда в PostgreSQL (`FOR UPDATE SKIP LOCKED`) с монотонным `fencing_token` и частичные уникальные индексы в pivot-таблице `browser_profile_proxies` без изменения внешней таблицы `proxies`.

---

## Рекомендованная архитектура и топология

Архитектура опирается на **Control Plane / Data Plane Split** и модель **Desired-State Reconciliation** (аналогично контуру `control plane ↔ kubelet`). Headless-сервер не открывает входящих соединений к узлам и не проксирует файлы через PHP-воркеры.

```mermaid
flowchart LR
    subgraph VPS["Headless VPS (Control Plane)"]
        LAR["Laravel + Filament\n(PHP-FPM / FrankenPHP)"]
        PG[("PostgreSQL\n(задачи, аренда, outbox, PG-брокер)")]
        CEN["Centrifugo v6 >= 6.9.0\n(PG-контроллер, без Redis)"]
        LAR <--> PG
        CEN <--> PG
        CEN <-->|"HTTP / gRPC RPC-прокси"| LAR
    end

    S3[("S3 / MinIO / Yandex OS\n(Staging-бакет, Lifecycle 24ч)")]

    subgraph NODE["Удалённый узел за NAT (Linux / Windows)"]
        subgraph RUST["agelto-desktop-worker (Rust / Tokio)"]
            CC["centrifuge-client\n(Outbound WSS + JWT)"]
            PF["Локальный прокси-форвардер\n127.0.0.1:port"]
            CRX["HTTP-сервер .crx\n127.0.0.1:47890"]
            WSM["Loopback WS-мост\n127.0.0.1 (token/Origin)"]
            SB["RAM Session-Broker"]
        end

        subgraph BR["Браузерные профили (5-15 окон)"]
            P1["Профиль 1..N\n(MV3 Service Worker)"]
        end

        P1 <-->|"WS (host_permissions)"| WSM
        P1 -->|"HTTP proxy (без auth)"| PF
        P1 -.->|"update.xml / .crx"| CRX
        WSM <--> SB
    end

    CC <-->|"TCP 443: WSS (Protobuf/JSON)\nfallback HTTP-streaming"| CEN
    RUST -->|"TCP 443: HTTPS PUT\nPresigned Multipart (8 МБ)"| S3
    PF -->|"Upstream proxy +\nProxy-Authorization"| EXT["Целевые порталы\n(JS/PoW, ГОСТ TLS)"]
```

### Матрица зон и границ изоляции

| Зона / уровень | Компоненты | Протокол и направление трафика | Ответственность и границы изоляции |
| --- | --- | --- | --- |
| **Сервер управления (Headless VPS)** | Laravel + Filament, PostgreSQL (очереди, аренда, outbox, PG-брокер), Centrifugo v6 (`>= 6.9.0`), S3 | Локальный HTTP/gRPC RPC-прокси Centrifugo → Laravel; SQL-транзакции в PostgreSQL; генерация presigned URL для S3 | Хранит желаемое состояние профилей, управляет арендой (`SKIP LOCKED` + `fencing_token`), распределяет прокси и авторизует загрузки. PHP-FPM не держит долгих сокетов и не буферизует файлы |
| **Граница NAT / Firewall** | Исходящие соединения узла строго на TCP 443 (TLS 1.3) | 1) Control Plane: двунаправленный исходящий WSS (Protobuf/JSON, короткоживущий JWT) к Centrifugo с фолбэком на HTTP-streaming. 2) Data Plane: прямой исходящий HTTPS PUT (multipart по 8 МБ, до 256 МБ) в S3 | Не требует белых IP, проброса портов и VPN; проходит через корпоративные HTTP-прокси и CGNAT |
| **Удалённый узел: Rust-демон (`agelto-desktop-worker`)** | 1) Клиент Centrifugo (`centrifuge-client` / Tokio); 2) Прокси-форвардер; 3) HTTP-сервер `.crx`; 4) Loopback WS-мост; 5) RAM Session-Broker | Все локальные сервисы слушают строго `127.0.0.1` с проверкой `Host`/`Origin` и одноразовыми токенами | Идемпотентно исполняет команды, изолирует процессы (`cgroups v2` / Job Objects), подставляет `Proxy-Authorization` на лету, раздаёт `.crx`, грузит артефакты напрямую в S3 |
| **Удалённый узел: Браузерные профили (5–15 окон)** | Изолированные `--user-data-dir` (Яндекс Браузер для организаций или Chromium-Gost) + MV3-расширение | Исходящий WS от MV3 Service Worker к `127.0.0.1`; локальный HTTP-прокси `127.0.0.1:<port>` → upstream | Проходят JS/PoW и ГОСТ TLS, синхронизируют cookies с RAM Session-Broker; в паузах вкладки выгружаются через `chrome.tabs.discard()` |

### Три устраняемых класса отказов

1. **Исчерпание воркеров PHP:** Laravel остаётся на PHP-FPM (или FrankenPHP в classic mode) без удержания долгоживущих сокетов.
2. **Лишний брокер сообщений:** встроенный PostgreSQL-контроллер в Centrifugo v6 (в OSS с мая 2026) позволяет запускать даже многоузловой real-time слой и публиковать команды транзакционно из PostgreSQL без Redis/NATS.
3. **Ограничения прокси в Chromium:** встроенный локальный прокси-форвардер (шаблон GOST) принимает неаутентифицированный трафик на `127.0.0.1:<port>` и добавляет `Proxy-Authorization` к upstream на лету. Это обходит запрет `--proxy-server=user:pass@host:port` (ошибка `ERR_NO_SUPPORTED_PROXIES`), скрывает пароли от `ps` и JS-контекста расширения и позволяет менять upstream-прокси без перезапуска браузера.

---

## 1. Схема связи «Сервер ↔ Удалённый Rust-демон»

### Сравнение транспортов поверх NAT

Инициатором всех TCP-соединений выступает агент по исходящему TCP 443. Ключевой фактор выбора — асимметрия стека (асинхронный Rust/Tokio на узле и PHP/Laravel на сервере).

| Критерий | Outbound WebSocket (`Centrifugo v6` + `centrifuge-rust`) | Outbound WebSocket (`Laravel Reverb`) | gRPC Bidirectional Streaming (`tonic` ↔ RoadRunner / Go-шлюз) | HTTP/2 Long-Polling / SSE + POST (PHP-FPM / FrankenPHP) |
| --- | --- | --- | --- | --- |
| **Проходимость через NAT и прокси** | Отличная: TCP 443 + автопереход на HTTP-streaming без sticky sessions | Хорошая (TCP 443), но без HTTP-фолбэка | Средняя: чувствителен к корпоративным HTTP-прокси и 60-сек. idle timeout Nginx/Cloudflare | Максимальная (чистый HTTP/1.1–2) |
| **Совместимость с Laravel** | Нативная: HTTP/gRPC RPC-прокси в Laravel + PostgreSQL-брокер без Redis | Хороша для server→client broadcast, слаба для двустороннего RPC | Низкая напрямую: официальный PHP gRPC — только клиент; RoadRunner рассчитан на unary RPC | Простая реализация, но PHP-FPM быстро исчерпывает пул воркеров |
| **Оценка RAM сервера (50 / 200 / 1 000 узлов)** | **~26 / 31 / 55 МБ** (Go; до 1 млн сокетов на узел в тестах вендора) | ~62 / 85 / 205 МБ (нужен `ext-uv` > 1 024 FD; деградация на 2 500 и сбой на 3 000 сокетах в тесте AnyCable) | ~13 / 15 / 27 МБ (при отдельном Rust `tonic`-шлюзе) | ~2 250 / 9 000 / 45 000 МБ на PHP-FPM; на FrankenPHP + Mercure низкое, но SSE однонаправленный |
| **Надёжность доставки и реконнект** | Восстановление потока по `offset`/`epoch`; конечный автомат `centrifuge-rust` проверен TLA+ | Best-effort, ручной реконнект, нет истории и очереди офлайн-сообщений | Требует ручной реализации курсоров, буферов и reconnect-loop поверх `tonic` | Видимые HTTP-ошибки, простой курсор, но задержки команд до десятков секунд |
| **Rust SDK и сериализация** | Официальный `centrifuge-client` (`0.1.x`, Protobuf/JSON, системный прокси, wake-detection) или `tokio-centrifuge` | Только Pusher JSON, нет официального Rust SDK | Отличная (`tonic` + `prost`), строгие `.proto`-контракты | `reqwest` (JSON/msgpack), повышенный оверхед HTTP-заголовков |
| **Крупные файлы (до 256 МБ)** | Вынос в S3 presigned multipart | Нельзя через WS (лимит PHP ~8 МБ) → вынос в S3 | Блокирует control-stream → вынос в S3 | Недопустимо через PHP → вынос в S3 |
| **Вердикт** | **Выбор №1 (рекомендовано)** | Не рекомендуется | Выбор №2 (если готовы поддерживать Rust-шлюз перед Laravel) | Только как резервный HTTP-канал сверки |

### Оценка расхода RAM сервера и штрафа переотправки S3 (расчётная модель)

Модель построена из расчёта ~45 МБ на заблокированный PHP-FPM воркер против ~15–150 КБ на открытый WebSocket в Go/Rust/ReactPHP:

```text
[1] HTTP Long-Polling на PHP-FPM — расход RAM сервера (ГБ, ~45 МБ/воркер -> исчерпание пула)
     50 узлов  |██                                        |  2,25 ГБ
    200 узлов  |████████                                  |  9,00 ГБ
  1 000 узлов  |████████████████████████████████████████  | 45,00 ГБ

[2] Событийные шлюзы (Event-Driven) — расход RAM сервера (МБ, масштаб в ~200 раз меньше)
     50 узлов:  Laravel Reverb   |████████████            |  62 МБ
                Centrifugo v6    |█████                   |  26 МБ
                Rust (axum/tonic)|███                     |  13 МБ

    200 узлов:  Laravel Reverb   |████████████████        |  85 МБ
                Centrifugo v6    |██████                  |  31 МБ
                Rust (axum/tonic)|███                     |  15 МБ

  1 000 узлов:  Laravel Reverb   |████████████████████████████████████████| 205 МБ
                Centrifugo v6    |███████████             |  55 МБ
                Rust (axum/tonic)|█████                   |  27 МБ

[3] Штраф повторной передачи при обрыве NAT (файл 256 МБ в S3)
  Single Presigned PUT (1 запрос)       |████████████████████████████████| 256 МБ (100,0%)
  Multipart, части по 16 МБ (16 частей) |██                              |  16 МБ (  6,2%)
  Multipart, части по  8 МБ (32 части)  |█                               |   8 МБ (  3,1%) [Оптимально]
```

- **Эффект Control Plane:** Centrifugo v6 потребляет **26–55 МБ** (в ~800 раз меньше PHP-FPM на 1 000 узлах).
- **Эффект Data Plane:** S3 Multipart с чанками 8 МБ снижает объём переотправки при обрыве NAT с 256 МБ (100%) до 8 МБ (3,1%).

### Нюансы Centrifugo v6 и Rust SDK

- **Безопасность версии:** использовать строго **Centrifugo `>= 6.9.0`** (закрыта уязвимость копирования клиентского `protocol.ConnectRequest`, бюллетень CISA SB26-236).
- **Зрелость SDK:** официальный `centrifuge-client` (`centrifuge-rust`) находится в ветке `0.1.x` (спецификация в статусе draft, октябрь 2026), но верифицирован TLA+-моделью и хаос-тестами, поддерживает системные прокси, корпоративные CA, перехват выхода ОС из сна и автопереход на HTTP-streaming. Резервные варианты: `tokio-centrifuge` (`0.2.6`) или тонкий клиент поверх `tokio-tungstenite`.
- **Пояснение по Laravel Reverb:** с `ext-uv` (снимает лимит `stream_select` 1 024 FD) и Redis Reverb способен держать тысячи соединений, но проигрывает как агентский транспорт из-за протокола Pusher, отсутствия recovery пропущенных сообщений и слабой семантики client→server RPC.

### Прямая загрузка крупных файлов в S3 (до 256 МБ)

Применяется двухпороговая схема (Yandex Object Storage, MinIO или AWS S3):

- **Малые файлы (`< 32 МБ`):**
  1. Агент вызывает RPC `storage.request_upload`.
  2. Laravel авторизует задачу и выдаёт `Storage::disk('s3')->temporaryUploadUrl(...)` с TTL 5–10 минут, непредсказуемым staging-ключом `{node_id}/{job_id}/{uuid}` и подписанными `Content-Type` и `Content-Length`.
  3. Агент делает прямой `PUT` и подтверждает загрузку через RPC `storage.finalize` с `SHA-256`.
- **Крупные файлы (`32–256 МБ`):**
  - Порог снижен со стандартных рекомендаций AWS (100 МБ) до **32 МБ** из-за нестабильных резидентских каналов за NAT.
  - Laravel вызывает `CreateMultipartUpload` и выдаёт набор presigned `UploadPart` URL на чанки по **8 МБ** (стандарт AWS CLI; 32 части для 256 МБ при минимуме S3 в 5 МБ).
  - Параллельная загрузка 6 частей ускоряет передачу примерно на **38%** относительно одиночного PUT; при обрыве переотправляется лишь 1 часть (8 МБ / 3,1%).
  - После проверки контрольных сумм (`SHA-256` / `CRC32C`) и сбора `ETag` Laravel вызывает `CompleteMultipartUpload`.
  - Lifecycle-правило бакета автоматически удаляет незавершённые multipart-сессии через **24 часа**.

### Аутентификация, онбординг, ротация и отзыв узла

**Почему Ed25519 PoP + короткоживущие JWT вместо mTLS:** классический mTLS требует терминации клиентского сертификата на периметре. Cloudflare и типовые L7-балансировщики не пробрасывают клиентский сертификат до Nginx без платного Cloudflare API Shield/mTLS или TCP-проброса (Spectrum), а также требуют сопровождения Private CA и CRL/OCSP. Базовая модель — Proof-of-Possession на Ed25519 + JWT (поверх при желании можно добавить mTLS на прямом субдомене Nginx с `ssl_verify_client on`).

Жизненный цикл доверия узла (4 этапа):

1. **Одноразовый онбординг (Enrollment):**
   - Администратор в Filament выпускает одноразовый токен (256 бит энтропии, TTL 15–30 минут; в БД хранится только `SHA-256` хэш).
   - Rust-агент при первом запуске генерирует пару Ed25519 локально (приватный ключ не покидает узел) и защищает его:
     - **Windows:** DPAPI (`windows-dpapi`, `Scope::User`).
     - **Linux:** `systemd-creds` (`LoadCredentialEncrypted`) либо файл `0600` пользователя `agelto`.
   - Агент отправляет `POST /api/v1/nodes/enroll` (токен, публичный ключ, метаданные ОС); сервер атомарно гасит токен (`WHERE used_at IS NULL`) и фиксирует `node_id`.
2. **Сессионные JWT без долгих bearer-секретов:**
   - Агент подписывает приватным Ed25519-ключом кортеж `(node_id, timestamp, nonce)` и обменивает подпись на `POST /api/v1/nodes/token` на JWT (TTL **15 минут**) с доступом строго к каналу `node:{node_id}`.
   - Callback `get_token` в `centrifuge-rust` обновляет JWT до истечения без разрыва сокета.
   - Ключи подписи клиентских JWT и ключи административного Server API Centrifugo (`jwks`) **должны быть разными**, чтобы скомпрометированный узел не получил доступ к Server API.
3. **Плановая ротация (каждые 30 дней):**
   - Агент генерирует `key_v2`, подписывает запрос смены ключом `key_v1`; сервер принимает оба публичных ключа в течение 5-минутного окна, затем отключает `key_v1`.
4. **Мгновенный отзыв (Revocation):**
   - Действие «Отозвать узел» в Filament: `nodes.revoked_at = NOW()` + вызов Centrifugo Server API `disconnect` для субъекта `node:{node_id}` + запрет выпуска JWT. Активное соединение рвётся за `< 1` секунды.

### Надёжная доставка команд и телеметрия

- **PostgreSQL Outbox + идемпотентность:** любая команда (`CREATE_PROFILE`, `START_PROFILE`, `STOP_PROFILE`, `UPDATE_PROXY`, `UPDATE_EXTENSION`, `RECYCLE_PROFILE`) пишется в `node_commands` (UUID, `fencing_token`, статус `pending`) и в той же транзакции публикуется в канал `node:{id}` (через PG-брокер Centrifugo или после коммита с 5-минутным ключом идемпотентности Centrifugo).
- **Подтверждение:** агент сразу шлёт RPC `ACK`, идемпотентно исполняет команду и возвращает `completed` / `failed`.
- **Сверка после реконнекта:** при каждом переподключении агент вызывает RPC `node.reconcile` и получает полный снимок желаемого состояния всех профилей, целевую версию `.crx` и очередь неподтверждённых команд.
- **Keepalive и Heartbeat:**
  - Транспортный `ping/pong` каждые **15–20 с** (таймаут **10 с**) — защита от 30–60 с idle timeout NAT и Nginx.
  - Прикладной `node.heartbeat` каждые **20–30 с** (CPU, свободная RAM, диск, графический бэкенд, массив профилей с `actual_state`, `rss_mb`, `extension_version`, флагом свежести cookies в Session-Broker) → обновляет `nodes.metrics` и `nodes.last_heartbeat_at`.

---

## 2. Установка расширения, политики и обновления (Linux и Windows)

### Сравнение способов доставки MV3-расширения

| Способ доставки | Linux (без AD) | Windows (без AD) | Права админа (`sudo` / UAC) | Мгновенное автообновление | Ключевые ограничения 2025–2026 |
| --- | --- | --- | --- | --- | --- |
| **1. Яндекс Браузер для организаций + `ExtensionSettings` (`override_update_url: true`)** | Да (`/etc/opt/yandex/browser/policies/managed/agelto.json`) | Только в AD-домене ИЛИ через платную Консоль управления Яндекса | 1 раз при установке агента (далее 0 раз через локальный `127.0.0.1`) | Да (`requestUpdateCheck()` + `reload()`) | Потребительский ЯБ запрещает `ExtensionInstallForcelist`. При базе Chromium 149+ потребуется `DeveloperToolsAvailability = 1` или allowlist |
| **2. Google Chrome / Edge + `ExtensionSettings` (self-hosted `.crx`)** | Да (`/etc/opt/chrome/policies/managed/`) | Нет без AD-домена или корпоративного MDM / Cloud Management | 1 раз при установке | Да (через `127.0.0.1` + `requestUpdateCheck`) | Обходы через «Fake MDM» в реестре ненадёжны из-за ужесточения проверок доверенного управления Chromium в 2026 |
| **3. Chrome Web Store (Unlisted) + External Extensions** | Да (`external_update_url` в JSON) | Да, но без GPO требует ручного подтверждения при 1-м запуске | Не обязательны (`HKCU` / `~/.config`) | Нет (задержка модерации CWS) | Непригодно для закрытого кода и быстрых фиксов под антибот |
| **4. Небрендированный `Chromium-Gost` / Chromium + `--load-extension=<dir>`** | Да (нативно, без политик) | Да (нативно, без AD и реестра) | Не требуются (Zero-Admin) | Мгновенно: распаковать папку и перезапустить профиль | Брендированные Chrome 137+ и Edge удалили `--load-extension`, Chrome 142 убрал обход `--disable-features`. `Chromium-Gost` требует отдельной установки КриптоПро CSP + корневых сертификатов в ОС и имеет UA Chromium |

### Выбор браузерной стратегии

- **Сценарий А — требуется реальный Яндекс Браузер** (проверка бренда `YaBrowser` или встроенные сертификаты НУЦ Минцифры без ручного импорта):
  - Ставить строго **«Яндекс Браузер для организаций»** (не потребительскую сборку).
  - Фиксировать версию браузера: `UpdateAllowed = false` на Windows, `apt-mark hold` / `dnf versionlock` на Linux.
  - На Linux: однократная запись `/etc/opt/yandex/browser/policies/managed/agelto.json` с `sudo`.
  - На недоменной Windows: единственные стабильные легальные пути для `ExtensionSettings` / `ExtensionInstallForcelist` — регистрация в Консоли управления Яндекса (однократная запись токена `YandexCloudEnrollment`) либо ввод узлов в лёгкий AD / Samba AD поверх VPN.
- **Сценарий Б — достаточно Chromium с ГОСТ TLS и российскими корнями:**
  - Переход на **Chromium-Gost** (`deemru/Chromium-Gost`: официальные `.msi` для Windows и `.deb`/`.rpm` для Linux, актуальные ветки Chromium 151–152).
  - Поддерживает `--load-extension=<dir> --disable-extensions-except=<dir>` (обязательно перепроверить на целевом релизе перед миграцией).
  - Фиксированное поле `"key"` в `manifest.json` закрепляет постоянный Extension ID — полностью отпадают права администратора, `.crx`-упаковка, политики реестра и AD.

### Устранение проблемы Delayed Update `.crx`

Три причины задержек обновления в корпоративных политиках Chromium:
1. Автопроверка `update_url` идёт в первые минуты после старта и далее раз в **~5 часов**.
2. Без `"override_update_url": true` в `ExtensionSettings` URL из политики используется только при первичной установке, а обновления запрашиваются по адресу из старого `manifest.json`.
3. Скачав `.crx`, Chromium откладывает установку до состояния `idle` (остановка MV3 Service Worker и закрытие внутренних страниц). Пока Service Worker держит постоянный сокет с агентом, обновление зависает до перезапуска браузера.

**Решение:** один раз при инсталляции прописать в политике локальный HTTP-сервер внутри `agelto-desktop-worker` (`http://127.0.0.1` считается Chromium доверенным транспортом для политик), а при выходе новой версии `.crx` дёргать из расширения `chrome.runtime.requestUpdateCheck()` → `chrome.runtime.reload()`.

Пример управляемой политики (`/etc/opt/yandex/browser/policies/managed/agelto.json`):

```json
{
  "ExtensionSettings": {
    "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa": {
      "installation_mode": "force_installed",
      "update_url": "http://127.0.0.1:47890/ext/update.xml",
      "override_update_url": true
    }
  },
  "DeveloperToolsAvailability": 1,
  "BackgroundModeEnabled": false,
  "HighEfficiencyModeEnabled": true,
  "SavingBrowserHistoryDisabled": true,
  "TranslateEnabled": false,
  "YandexAliceMsgDisable": true
}
```

---

## 3. Модель данных, аренда профилей и Failover (PostgreSQL + Laravel)

### Схема БД (PostgreSQL)

Связь с внешней таблицей `proxies` вынесена в отдельную pivot-таблицу `browser_profile_proxies` с частичными уникальными индексами (гарантия `1:1` среди активных `primary`-назначений без изменения схемы внешней таблицы).

```sql
CREATE TABLE nodes (
    id UUID PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'enrolling', -- enrolling|online|degraded|draining|offline|revoked
    os VARCHAR(16) NOT NULL,                         -- linux|windows
    arch VARCHAR(16) NOT NULL,                       -- x86_64|aarch64
    agent_version VARCHAR(32) NOT NULL,
    browser_flavor VARCHAR(32) NOT NULL,             -- yandex_corp|chromium_gost
    browser_version VARCHAR(64),
    max_profiles SMALLINT NOT NULL DEFAULT 10,
    public_key_ed25519 TEXT NOT NULL,
    key_version INT NOT NULL DEFAULT 1,
    capabilities JSONB NOT NULL DEFAULT '{}'::jsonb, -- has_gpu, display_backend, gost_tls
    metrics JSONB NOT NULL DEFAULT '{}'::jsonb,      -- cpu_pct, ram_free_mb, active_profiles
    last_heartbeat_at TIMESTAMPTZ,
    revoked_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE browser_profiles (
    id UUID PRIMARY KEY,
    node_id UUID REFERENCES nodes(id) ON DELETE SET NULL,
    name VARCHAR(120) NOT NULL,
    desired_state VARCHAR(24) NOT NULL DEFAULT 'running', -- running|stopped|recycling|deleting
    actual_state VARCHAR(24) NOT NULL DEFAULT 'creating', -- creating|starting|ready|busy|warming_pow|degraded|stopped|crashed|orphaned
    extension_version VARCHAR(32),
    ram_rss_mb INT,
    last_pow_passed_at TIMESTAMPTZ,
    last_used_at TIMESTAMPTZ,
    leased_by_job_id BIGINT,
    leased_at TIMESTAMPTZ,
    lease_expires_at TIMESTAMPTZ,
    fencing_token BIGINT NOT NULL DEFAULT 0,
    error_message TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX idx_profiles_claimable
    ON browser_profiles (last_used_at ASC NULLS FIRST)
    WHERE desired_state = 'running' AND actual_state = 'ready';

CREATE TABLE browser_profile_proxies (
    id BIGSERIAL PRIMARY KEY,
    browser_profile_id UUID NOT NULL REFERENCES browser_profiles(id) ON DELETE CASCADE,
    proxy_id BIGINT NOT NULL REFERENCES proxies(id) ON DELETE RESTRICT,
    role VARCHAR(16) NOT NULL DEFAULT 'primary', -- primary|standby
    assigned_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    released_at TIMESTAMPTZ,
    release_reason VARCHAR(32)                   -- reassigned|proxy_dead|node_offline|manual
);

CREATE UNIQUE INDEX uq_bpp_active_profile
    ON browser_profile_proxies (browser_profile_id)
    WHERE released_at IS NULL AND role = 'primary';

CREATE UNIQUE INDEX uq_bpp_active_proxy
    ON browser_profile_proxies (proxy_id)
    WHERE released_at IS NULL AND role = 'primary';

CREATE TABLE node_commands (
    id UUID PRIMARY KEY,
    node_id UUID NOT NULL REFERENCES nodes(id) ON DELETE CASCADE,
    browser_profile_id UUID REFERENCES browser_profiles(id) ON DELETE SET NULL,
    command_type VARCHAR(40) NOT NULL,
    payload JSONB NOT NULL DEFAULT '{}'::jsonb,
    status VARCHAR(20) NOT NULL DEFAULT 'pending', -- pending|acked|completed|failed|expired
    fencing_token BIGINT NOT NULL DEFAULT 0,
    attempts SMALLINT NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    acked_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ
);
```

### Связь с внешней моделью `Proxy` без правки пакета

В `AppServiceProvider::boot()` регистрируется динамическая связь через `resolveRelationUsing`:

```php
\Vendor\ProxyPackage\Models\Proxy::resolveRelationUsing('activeProfileAssignment', function ($proxyModel) {
    return $proxyModel->hasOne(\App\Models\BrowserProfileProxy::class, 'proxy_id')
        ->whereNull('released_at')
        ->where('role', 'primary');
});
```

Это позволяет в Filament выбирать свободные прокси через `whereDoesntHave('activeProfileAssignment')`, показывать текущий узел/профиль и запускать массовое перераспределение прокси.

### Атомарный захват профиля, fencing и Failover

Захват свободного профиля под задачу (`listing_csv`, `detail_part`, `document`) — одной короткой транзакцией PostgreSQL:

```sql
WITH candidate AS (
    SELECT bp.id
    FROM browser_profiles bp
    JOIN nodes n ON n.id = bp.node_id
    JOIN browser_profile_proxies bpp
      ON bpp.browser_profile_id = bp.id AND bpp.released_at IS NULL AND bpp.role = 'primary'
    WHERE n.status = 'online'
      AND n.last_heartbeat_at > NOW() - INTERVAL '45 seconds'
      AND bp.desired_state = 'running'
      AND bp.actual_state = 'ready'
      AND (bp.lease_expires_at IS NULL OR bp.lease_expires_at < NOW())
    ORDER BY bp.last_used_at ASC NULLS FIRST
    LIMIT 1
    FOR UPDATE OF bp SKIP LOCKED
)
UPDATE browser_profiles bp
SET actual_state = 'busy',
    leased_by_job_id = :job_id,
    leased_at = NOW(),
    lease_expires_at = NOW() + INTERVAL '60 seconds',
    fencing_token = bp.fencing_token + 1,
    updated_at = NOW()
FROM candidate
WHERE bp.id = candidate.id
RETURNING bp.id, bp.node_id, bp.fencing_token;
```

- **Fencing:** `fencing_token` уходит агенту с задачей. Продление аренды (каждые **20 с**) и запись результата проверяют `WHERE id = :profile_id AND fencing_token = :token`. Если воркер завис и задачу подхватил другой узел, устаревший `UPDATE` затронет 0 строк (`LeaseLost`), и запоздалый ответ безопасно отбрасывается.
- **Двухфазный Failover (Reaper каждые 15 с):**
  - **Фаза 1 (45 с без heartbeat):** узел → `offline`, профили → `orphaned`, просроченные задачи возвращаются в `pending` (при `attempts < max_attempts`). Прокси удерживаются **3–5 минут (grace-период)**, чтобы пережить кратковременный обрыв роутера без лишнего прогрева PoW на другом узле.
  - **Фаза 2 (после grace-периода или по кнопке «Эвакуировать узел» в Filament):** в одной транзакции закрываются `browser_profile_proxies` (`released_at = NOW()`, `release_reason = 'node_offline'`), выбирается наименее загруженный здоровый узел (`active_profiles < max_profiles`), создаётся профиль с освободившимся прокси и отправляется `START_PROFILE`.
- **Горячая смена прокси на живом профиле:** транзакция закрывает старую запись в `browser_profile_proxies`, создаёт новую и ставит `UPDATE_PROXY` в `node_commands`. Rust-агент переключает upstream в локальном форвардере без рестарта браузера и сигнализирует расширению сбросить IP-привязанные cookies и заново пройти PoW.

---

## 4. Пошаговый UX онбординга нового узла

Целевой поток: «скачал один файл → ввёл токен → узел `online` в Filament». Повышение прав (`sudo` / UAC) требуется максимум 1 раз при установке (с `Chromium-Gost` — 0 раз).

### 1) Подготовка в Filament (~10 секунд)

- **Узлы → Добавить узел:** задать имя (например, `msk-office-win-04`), лимит `max_profiles = 10` → «Выпустить токен».
- Панель выдаёт одноразовый enrollment-токен (TTL 30 мин), однострочную команду для Linux и прямую ссылку на подписанный `.msi` для Windows.

### 2) Онбординг на Linux (Ubuntu / Debian / Astra / ALT Linux)

1. Оператор запускает однострочник (скачивает статический бинарник или `.deb`/`.rpm` с проверкой SHA-256):
   ```bash
   curl -fsSL https://panel.example.com/install.sh | sudo bash -s -- \
     --server https://panel.example.com \
     --token "aglt_enroll_9f3c..." \
     --browser yandex-corp
   ```
2. Скрипт однократно с `sudo`:
   - Проверяет/ставит «Яндекс Браузер для организаций» (или `chromium-gost`).
   - Проверяет `/dev/dri/renderD128` (GPU); при отсутствии ставит `xvfb` + Mesa (`libgl1-mesa-dri`).
   - Создаёт пользователя `agelto`, включает `loginctl enable-linger agelto`, поднимает общий дисплей-сервис `agelto-display.service` (`Xvfb :99` или `labwc` headless).
   - Пишет статическую политику `/etc/opt/yandex/browser/policies/managed/agelto.json` со ссылкой на `http://127.0.0.1:47890/ext/update.xml` и `"override_update_url": true`.
3. От имени `agelto` генерирует Ed25519, защищает ключ через `systemd-creds` (`LoadCredentialEncrypted`) или файл `0600` в `/var/lib/agelto/node.key`, вызывает `POST /api/v1/nodes/enroll` и запускает `agelto-worker.service` (`Restart=always`, `Delegate=yes` для `cgroups v2`).
4. Через 2–3 с агент подключается по `wss://` к Centrifugo v6, отправляет первый `node.heartbeat` (CPU/RAM/GPU) и появляется в Filament в статусе `online`.

### 3) Онбординг на Windows 10 / 11 / Server

1. CI собирает `.msi` через `cargo-wix` и подписывает Authenticode (Azure Artifact Signing или OV-сертификат на облачном HSM).
2. Оператор запускает `agelto-worker-setup.msi`, 1 раз подтверждает UAC, вводит URL сервера, enrollment-токен и при необходимости включает «Автономный режим: Autologon + виртуальный дисплей».
3. Инсталлятор:
   - Проверяет «Яндекс Браузер для организаций» (или распаковывает `Chromium-Gost`).
   - Для ЯБ записывает в `HKLM\SOFTWARE\Policies\YandexBrowser` токен Консоли управления и политики (`UpdateAllowed = 0`, `BackgroundModeEnabled = 0`, `YandexAliceMsgDisable = 1`).
   - Добавляет `C:\ProgramData\Agelto\profiles` в исключения Microsoft Defender.
   - Регистрирует задачу в **Windows Task Scheduler** с триггером «При входе пользователя» (интерактивная сессия, отключён 72-часовой таймаут завершения, автоперезапуск при сбое); при выбранной опции ставит IddCx Virtual Display Driver и отключает сон ОС.
4. В контексте текущего пользователя запускается `agelto-worker.exe --enroll`: генерируется Ed25519, шифруется через DPAPI (`Scope::User`), выполняется регистрация, агент сворачивается в трей и появляется в Filament в статусе `online`.

---

## 5. Подводные камни и меры противодействия

### 1. Windows Session 0 Isolation и отключение GPU после RDP

- **Проблема:** запуск из Windows Service (Session 0) отрезает Chromium от интерактивной оконной станции и аппаратного GPU. В пользовательской сессии закрытие окна RDP крестиком блокирует рабочий стол и демонтирует Microsoft Remote Display Adapter — WebGL и автоматизация ломаются. По умолчанию Task Scheduler убивает задачи через **72 часа**.
- **Противодействие:**
  - Запускать агент строго в консольной интерактивной сессии (Sysinternals Autologon) с отключённым 72-часовым лимитом задачи.
  - На машинах без физического монитора ставить виртуальный монитор **IddCx**.
  - Администрировать через VNC/RustDesk к консольной сессии; при выходе из RDP использовать скрипт `tscon <session_id> /dest:console` (возвращает рабочий стол на консоль без блокировки).

### 2. Антивирусы, SmartScreen и подпись кода Windows (2026)

- **Проблема:** неподписанный Rust-бинарник, который скачивает файлы, спавнит браузеры и открывает локальные прокси, гарантированно ловит SmartScreen и эвристику Defender. EV-сертификаты больше не дают мгновенного доверия SmartScreen (репутация копится постепенно, как у OV). С 1 марта 2026 года максимальный срок действия CA-сертификатов подписи кода — **460 дней**. Azure Artifact Signing ($9,99/мес за 5 000 подписей, 72ч эфемерные сертификаты) доступен только компаниям из США, Канады, ЕС и Великобритании.
- **Противодействие:** для компаний вне этих юрисдикций — OV-сертификат на облачном HSM (например, Certum Cloud / SimplySign) с неизменным Publisher Name во всех релизах для накопления репутации SmartScreen, отправка новых `.msi` в Microsoft Security Intelligence и исключение `C:\ProgramData\Agelto\profiles` в Defender.

### 3. Ужесточения политик расширений Chromium и ЯБ (2025–2026)

- **Проблема:**
  - Потребительский ЯБ запрещает `ExtensionInstallForcelist`; корпоративный ЯБ, Chrome и Edge на недоменной Windows не принимают self-hosted `.crx` через реестр без AD или облачной консоли.
  - Chrome 137+ и Edge удалили `--load-extension`; Chrome 142 убрал обход `--disable-features=DisableLoadExtensionCommandLineSwitch`.
  - В Chrome/Edge 149 (июнь 2026) ограничена работа расширений из `ExtensionInstallForcelist` без явного `DeveloperToolsAvailability = 1` (или allowlist).
  - В Chrome 147–156 вступили в силу ограничения **Local Network Access (LNA)** на WebSocket к `127.0.0.1`.
- **Противодействие:** жёсткая фиксация версии браузера (`UpdateAllowed = false` / hold пакетов), обязательный `DeveloperToolsAvailability = 1` в политике, на недоменной Windows — Консоль Яндекса / AD либо `Chromium-Gost`, а все обращения к `127.0.0.1` — строго из MV3 Service Worker с явными `host_permissions`.

### 4. NAT, «тихие» обрывы сокетов и Thundering Herd

- **Проблема:** домашние роутеры, CGNAT, Nginx и Cloudflare закрывают простаивающие TCP-соединения через 30–60 с без уведомления (полуоткрытые сокеты). Рестарт сервера вызывает одновременный шторм реконнектов и перегрузку эндпоинта выдачи JWT.
- **Противодействие:** `ping/pong` каждые 15–20 с (таймаут 10 с), exponential backoff с **full jitter** при реконнекте, обязательный `node.reconcile` после каждого переподключения, вынос файлов до 256 МБ в S3 Multipart (8 МБ).

### 5. Утечки памяти, ловушка `SingletonLock` и повреждение профилей

- **Проблема:**
  - Второй экземпляр Chromium на занятом `--user-data-dir` молча передаёт аргументы первому и выходит с `exit(0)`, сбивая супервизор.
  - После аварийного выключения или смены hostname остаётся симлинк `SingletonLock` (`hostname-PID`), блокирующий запуск профиля.
  - После жёсткого убийства в `Preferences` остаётся `"exit_type": "Crashed"`, вызывая диалог «Восстановить страницы?».
  - Падение агента на Windows без Job Object оставляет осиротевшие процессы браузера.
- **Противодействие:**
  - Перед стартом профиля считывать цель симлинка `SingletonLock` (или PID-файл), проверять завершение старого процесса и только затем удалять `SingletonLock`, `SingletonSocket`, `SingletonCookie`.
  - Делать merge-write `"exit_type": "Normal"` в `Preferences`.
  - Изолировать дерево процессов каждого профиля: на Linux — `cgroups v2` (`MemoryHigh=700M`, `MemoryMax=1024M`), на Windows — **Job Object** (`JOB_OBJECT_LIMIT_KILL_ON_JOB_CLOSE`).
  - Плановый ресайклинг профилей каждые **6–12 часов** или при превышении порога RSS в окне простоя между задачами.
