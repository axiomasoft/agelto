# Исследование: легковесный мультипрофильный виртуальный браузер (Anubis v1.28+ и PKI Минцифры РФ)

> **Статус:** синтез технического исследования (данные и замеры 2025–2026 гг.) для эволюции `agelto-desktop-worker`.

## Резюме и главные выводы

Переход с десятков изолированных профилей Яндекс Браузера на гибридную архитектуру **«Rust Session-Broker (`wreq` / BoringSSL) + шардированный пул виртуального браузера по требованию (on-demand)»** позволяет:

- **Сократить потребление RAM в ~22 раза на 20 профилях** (`8,8–14,7 ГБ` → `0,46–0,61 ГБ`) и в **~47 раз на 100 профилях** (`44,0–73,2 ГБ` → `0,96–1,54 ГБ`).
- **Полностью отказаться от MV3-расширений (`.crx`)**, групповых политик ОС и прав администратора (`sudo`/UAC).
- Сохранить **100% совместимость с веб-стандартами**, BoringSSL/JA4, WebAssembly PoW, CHIPS cookies и веб-сертификатами НУЦ Минцифры РФ на Linux (headless) и Windows.

### Выбор движка

- **Фаворит №1 (рекомендован для PoC):** шардированный **Chromium `--headless=new`** (сборка *Chrome for Testing*), управляемый из Rust по «тихому» сырому CDP поверх `--remote-debugging-pipe` (без `Runtime.enable` и без TCP-порта) + встроенный в Rust локальный прокси-форвардер.
- **Фаворит №2 (резерв при жёстком детекте среды):** вынесенный дочерний воркер на **CEF OSR** (Alloy-стиль поверх Chrome bootstrap на C++ или `cef-rs`). Дороже в разработке и сопровождении (4–8 недель против 1–2 недель) и имеет скрытые ограничения API по CHIPS и сертификатам подресурсов.
- **Ультралёгкие альтернативы не подходят** против актуального Anubis (`v1.28.2` / `v1.29.0-pre1`):
  - **Lightpanda 1.0** заблокирован в дефолтных правилах Anubis, программно отвергает `"Mozilla"` в `User-Agent`, игнорирует `partitionKey` (CHIPS), ходит через `libcurl/OpenSSL` и не имеет нативной сборки под Windows.
  - **WebView2 + WebKitGTK (`wry`)** не поддерживает per-profile прокси на Windows, требует `Xvfb`/`Weston` на Linux и палится редким TLS-отпечатком `libsoup/GnuTLS` без `Sec-Ch-Ua`.
  - **Чистый V8 / QuickJS / Deno + `jsdom`/`happy-dom`**, **Servo v0.4.0**, **Ladybird Alpha** — непригодны для продакшена (нет реального DOM/TLS/CHIPS, уязвимости побега из песочницы, альфа-статус).

> **Ключевой архитектурный принцип:** экономия памяти достигается не заменой Blink на урезанный DOM-эмулятор, а выносом **98%+ трафика в Rust-клиент `wreq`** при кратковременном подъёме настоящего браузерного контекста (на 0,5–3 с) исключительно для прохождения челленджа и экспорта сессии.

### Четыре критических фактора конца 2026 года

1. **Регрессия памяти Chromium `151.0.7922.108+` (`WebUIOmniboxPopup`):** каждый активный `BrowserContext` вырос со `~120 МБ` до `~289 МБ` (`+169 МБ`) из-за лишнего UI-рендерера адресной строки; лечится парой флагов `--disable-features=WebUIOmniboxPopup,WebUIOmniboxAimPopup`.
2. **Всплеск WASM-памяти на `Argon2id` в Anubis `v1.28+`:** каждый Web Worker аллоцирует `19 МиБ` (`19456 KiB`); неконтролируемый параллельный запуск 10–20 задач даёт скачок `+1,5–3,0 ГБ` RAM и 100% утилизацию CPU.
3. **Ловушка `OnCertificateError` в CEF:** жёсткое правило `if (!is_main_frame_request) -> DENY` в `libcef/browser/certificate_query.cc` обрывает XHR/fetch/`.wasm`/`.mjs` подресурсы без вызова коллбэка — доверять сертификатам Минцифры в CEF нельзя через этот хук.
4. **Отсутствие CHIPS в стандартных Rust cookie-jar:** популярные крейты (`cookie_store`, `reqwest_cookie_store`) не поддерживают двойное ключирование партиционированных cookies; требуется собственная реализация `wreq::cookie::CookieStore`.

---

## 1. Сводная сравнительная таблица движков и архитектур

Независимого единого бенчмарка всех перечисленных движков на одном железе в режиме 20–100 профилей нет. Оценки RAM на 20 профилей — расчётная модель на базе публичных замеров 2025–2026 гг. (Notebookcheck 2025 для Яндекс Браузера; BotBrowser окт. 2026 для Chromium 151; GoLogin окт.–нояб. 2026 для `chrome-headless-shell` и Lightpanda; Docker-замеры из трекера Camoufox #87).

| Движок / архитектура | RAM на 20 профилей (активные вкладки / гибрид on-demand) | Сложность (Rust / C++) | Прохождение Anubis v1.28+ (PoW, WASM, заголовки, JA4) | Per-profile proxy + auth (HTTP / SOCKS5) | CHIPS / Partitioned cookies | Кастомный CA (Минцифры РФ) без OS root store | Linux headless + Windows |
| --- | --- | --- | --- | --- | --- | --- | --- |
| **База: Яндекс Браузер** (20 отд. профилей + MV3 `.crx`) | `8,8–14,7 ГБ` (`450–750 МБ`/профиль) / гибрид затруднён (тяжёлый старт) | Низкая (уже работает), но дорогая поддержка `.crx`, политик и UAC | Высокое (реальный Chromium + BoringSSL) | MV3 `onAuthRequired` (HTTP); для SOCKS5 нужен форвардер | Полная (Chromium 115+) | Из коробки (вшит в браузер) | Плохо на Linux VPS (GUI/Xvfb, высокий расход); Windows — стабильно |
| **A1. Chromium `--headless=new` + «тихий» CDP** *(Фаворит №1)* | `2,3–3,0 ГБ` (с фиксом `WebUIOmniboxPopup`) / **`0,46–0,61 ГБ`** в гибриде | Низкая–средняя (Rust: тонкий CDP поверх pipe или `chaser-oxide`; **1–2 нед.**) | Надёжное при подмене `HeadlessChrome`, `--disable-blink-features=AutomationControlled` и отказе от `Runtime.enable` | HTTP/HTTPS через `Target.createBrowserContext` + `Fetch.authRequired`; HTTP + SOCKS5 универсально через Rust loopback-форвардер | Полная: нативный экспорт `partitionKey` и `hasCrossSiteAncestor` через `Storage.getCookies` | Да: `--ignore-certificate-errors-spki-list` (+ `--user-data-dir`); на Linux также изолированный `$HOME` NSSDB | Нативно на обеих ОС (Linux без X11; опционально Xvfb для headed) |
| **A2. `chrome-headless-shell`** (Chrome for Testing) | `1,6–2,5 ГБ` / сопоставимо с A1 в гибриде | Низкая (тот же CDP; нет линковки с `libcups`) | Условное (риск деградации): проходит текущий PoW/WASM при подмене UA, но нет `window.chrome`, PDF-плагинов, кодеков и WebGL | То же, что A1 | Полная (`Storage.getCookies`) | Да: `--ignore-certificate-errors-spki-list` (+ `--user-data-dir`) | Нативно на Linux headless и Windows |
| **B. Кастомный воркер на CEF OSR** (Alloy-стиль + Chrome bootstrap) *(Фаворит №2)* | `1,9–2,7 ГБ` / сопоставимо с A1 в гибриде (база ниже на `~10–15%`) | Высокая (C++ или сырой FFI `cef-rs`, баги Alloy OSR, тяжёлая поставка CEF; **4–8 нед.**) | Максимальное: реальный Chromium без внешнего дебаггера и без `navigator.webdriver` | Нативно per-context через `CefRequestContext::SetPreference("proxy")` + `GetAuthCredentials` (HTTP); SOCKS5 — через форвардер | Внутри сети работает, но `CefCookieManager` не отдаёт `partitionKey` — нужен внутренний `ExecuteDevToolsMethod("Storage.getCookies")` | Да, с ловушкой: **только** `--ignore-certificate-errors-spki-list` (или NSSDB); `OnCertificateError` режет XHR/WASM | Windows — нативно; Linux CPU OSR — `--ozone-platform=headless` или Xvfb (GPU shared textures требуют X11/Wayland) |
| **C. Системный WebView** (WebView2 + WebKitGTK / `wry`) | Нет единой модели (на Win плодятся процессы; оценка `≥ 2–3,5 ГБ`) | Высокая (два несовместимых движка, разные FFI/event loop, Xvfb на Linux) | Непригодно на Linux: `libsoup/GnuTLS` (редкий JA4), нет `Sec-Ch-Ua`, аномальный WebKit-профиль | Провал на Windows: WebView2 не имеет per-profile proxy API (только на весь процесс); Linux `WebKitNetworkSession` умеет per-session | Неподтверждено / нестабильно (`libsoup` не подтверждён; в Safari 18.5 CHIPS отключался из-за бага) | WebView2 — ОС или `--ignore-certificate-errors-spki-list`; WebKitGTK — по хостам (`allow_tls_certificate_for_host`) | Непригодно: Linux требует GTK + Xvfb/Weston; Windows требует Win32 message pump |
| **D1. Lightpanda 1.0** (Zig + V8 15.5 + `html5ever` + `libcurl`) | `0,38–0,63 ГБ` (`554 МБ` на 25 сессиях в замере GoLogin) | Низкая (CDP), но лицензия **AGPL-3.0** ограничивает закрытые форки | **Провал:** заблокирован в дефолтном Anubis, запрещает `"Mozilla"` в UA, TLS от `libcurl/OpenSSL`, нет WebGL, один стат. отпечаток | Поддерживает `proxyServer` с `user:pass` в `Target.createBrowserContext` и `Fetch.authRequired` (v1.0) | **Нет:** `partitionKey` явно игнорируется в `storage.zig` | Зависит от `libcurl/OpenSSL` (CA-бандл настраиваем, но движок не проходит Anubis) | Нет нативного Windows (только WSL2) и нет `musl`/Alpine |
| **D2. Camoufox / Firefox (Gecko)** (`NewContext` / BiDi `userContextId`) | `2,5–3,5 ГБ` (`339–497 МБ`/инстанс в Docker-тестах #87) | Средняя–высокая для Rust (привязка к Python/Juggler, нет CDP; `2,4 ГБ` на диске) | Хорошее (C++-подмена отпечатков, NSS TLS), но SHA-256 PoW в **~5× медленнее** Chromium и риск отставания форка | Да: `NewContext()` (Camoufox 0.5.7+) и BiDi `browser.createUserContext` (Firefox 141+) | Полная (Total Cookie Protection + CHIPS) | Отлично: `distribution/policies.json` (`Certificates.Install`) рядом с бинарником, без прав админа | Нативно на Linux headless и Windows |
| **D3. Servo (v0.4.0) / Ladybird (Alpha)** | Неприменимо (нет продакшен-замеров) | Критическая (сырой embedding API, нет готового headless-пула) | Непригодно: BWA-готовность Servo — `19,8%` (март 2026); Ladybird Alpha (нояб. 2026) с уникальным отпечатком и падениями | Нет промышленного per-context API | Не подтверждена | Не стандартизировано | Ladybird не поддерживает Windows (только Linux и Apple Silicon) |
| **D4. Чистый V8 / QuickJS / Deno + `jsdom`/`happy-dom`** | `~0,1–0,3 ГБ` (без рендерера) | Средняя (постоянные поломки при изменении страниц) | Недостаточно: нет DOM/WebGL/Workers/CHIPS и браузерного TLS; в `happy-dom` RCE/escape (`CVE-2025-61927`) | Полный контроль на уровне хост-клиента | Ручная реализация CHIPS | Нативно в сетевом клиенте (`wreq::CertStore`) | Нативно на любых ОС |

---

## 2. Топ-2 фаворита, гибридная архитектура и отказ от MV3-расширений

В `agelto-desktop-worker` уже есть RAM Session-Broker на Rust. Anubis по умолчанию выдаёт Ed25519 JWT со сроком действия **168 часов (7 суток)**; даже при сокращении TTL до 1–24 часов решение челленджа занимает **0,5–3 с**. Держать десятки процессов Blink/V8 ради хранения нескольких килобайт cookies нецелесообразно: **98%+ HTTP-запросов** обслуживает Rust-клиент `wreq` (BoringSSL) с точно согласованным профилем TLS и HTTP/2, а виртуальный браузер работает как on-demand пул прохождения челленджей.

### Схема гибридной архитектуры

```mermaid
flowchart TB
    subgraph Worker["agelto-desktop-worker (Rust)"]
        WREQ["wreq (BoringSSL HTTP/2)"]
        CHIPS["Хранилище CHIPS Cookies"]
        CERT["CertStore (Минцифры РФ)"]
        SF["Шлюз Singleflight"]
        FWD["Локальный прокси-форвардер"]
    end

    subgraph Pool["Пул браузеров (On-Demand): Chromium --headless=new / CEF OSR"]
        C1["Контекст 1"]
        C2["Контекст 2"]
        CK["Контекст K"]
    end

    PROXY["Пул прокси (IP 1 ... IP N)"]
    TARGET["Портал за Anubis (PKI Минцифры)"]

    SF <-. "Тихий CDP pipe: челлендж" .-> C2
    C2 -- "Экспорт CHIPS и закрытие" --> CHIPS
    CK -- "Прокси HTTP и SOCKS5" --> FWD
    FWD --> PROXY
    WREQ --> PROXY
    PROXY -- "Основной трафик (JWT)" --> TARGET
```

### Фаворит №1: Шардированный Chromium `--headless=new` + «тихий» CDP из Rust

Начиная с Chrome 132, флаг `--headless` запускает унифицированный `--headless=new` — полноценную кодовую базу `//chrome` без GUI (подлинный BoringSSL, актуальный V8, WASM, WebCrypto, CHIPS). Команда `Target.createBrowserContext({ proxyServer, proxyBypassList: "<-loopback>" })` за **~10–12 мс** создаёт изолированный инкогнито-контекст со своим cookie jar (включая CHIPS), `localStorage`, IndexedDB, Service Workers и прокси. Контексты не сохраняются на диск после перезапуска процесса, что идеально сочетается с хранением сессий в Rust Session-Broker.

Вместо Node.js/Python ради Patchright (у которого нет Rust-драйвера) его патчи воспроизводятся прямо в Rust (`chaser-oxide` или ~300 строк JSON-RPC поверх `tokio` по образцу `surf`). Канал CDP сам по себе невидим для песочницы V8 — антиботы ловят побочные эффекты классических драйверов. Они закрываются четырьмя мерами:

1. **Транспорт `--remote-debugging-pipe` вместо TCP-порта.** Команды идут по унаследованным файловым дескрипторам (`fd 3` и `fd 4` на POSIX), браузер не открывает локальный WebSocket/HTTP-порт. В Chrome 136+ **обязателен** выделенный `--user-data-dir`, иначе флаги отладки молча игнорируются.
2. **Отказ от `Runtime.enable` и `Debugger.enable`.** Хотя утечка `Error.stack` через `console.debug` закрыта в V8 в мае 2025 г., в 2026 г. коммерческие WAF ловят активный `Runtime.enable` через передачу объекта с `Proxy`-прототипом в `console.groupEnd(obj)` (инспектор синхронно дёргает перехватчик при сериализации). Для Anubis достаточно `Page.enable` и `Storage.getCookies`. Если нужен JS в контексте страницы — создаём изолированный мир `Page.createIsolatedWorld` и исполняем код по `executionContextId` без следов в main world.
3. **Чистые флаги запуска и фикс регрессии памяти:**
   ```text
   --headless=new
   --remote-debugging-pipe
   --user-data-dir=<isolated-dir>
   --disable-blink-features=AutomationControlled
   --window-size=1920,1080
   --ignore-certificate-errors-spki-list=<RootSPKI>,<SubSPKI>,<Sub2024SPKI>
   --disable-features=WebUIOmniboxPopup,WebUIOmniboxAimPopup
   ```
   *(Без `--enable-automation`; размер окна `1920,1080` вместо дефолтного `800×600`, выдающего headless.)*
4. **Согласованность UA, Client Hints и графического стека.** `--headless=new` подставляет токен `HeadlessChrome/` (мгновенный `DENY` в Anubis). После создания вкладки вызываются:
   - `Network.setUserAgentOverride` с десктопным UA той же версии Chrome и точным `userAgentMetadata` (бренды Google Chrome / Chromium, платформа);
   - `Emulation.setTimezoneOverride` и `Emulation.setLocaleOverride` под географию прокси.
   - **Ограничение:** headless оставляет программный WebGL (SwiftShader). При жёстких GPU-проверках тот же бинарник без изменения драйвера можно перевести в оконный режим под `Xvfb` на Linux (~2× RAM на шард, что в гибриде всё равно единицы шардов).

### Фаворит №2: Вынесенный воркер на CEF OSR (Alloy-стиль поверх Chrome bootstrap)

**Преимущества:** встроенный Chromium без внешнего отладочного протокола и без `navigator.webdriver`; потоковый перехват сетевых ответов через `CefResourceRequestHandler::GetResourceResponseFilter` в памяти (без JSON/base64); экономия `~10–15%` базовой RAM в OSR; изоляция через `CefRequestContext::CreateContext` + `SetPreference("proxy", ...)` на UI-потоке.

**Четыре причины проигрыша «тихому» Chromium в 2026 г.:**

1. **Удаление старого Alloy bootstrap (M128):** OSR-браузеры теперь работают в Alloy-стиле поверх полного Chrome bootstrap, что порождает баги совместимости (падение `PaymentRequest.show()` в `#4165`, убийство рендереров после закрытия DevTools в `#4353`).
2. **Невозможность встроить в долгоживущий демон:** `CefInitialize()` и `CefShutdown()` вызываются строго один раз за жизнь процесса ОС, а Chromium не освобождает всю кучу до завершения процесса → CEF всё равно придётся выносить в перезапускаемые дочерние процессы-шарды с IPC.
3. **Сырость Rust-биндингов (`tauri-apps/cef-rs`):** ветка `156.x` (`cef` / `cef-dll-sys`) всё ещё закрывает FFI-ошибки `CefString`/`CefStringList` (`#517`, `#507`) и утечки VRAM в OSR (`#417`).
4. **Ограничение OSR на Linux:** аппаратные shared-текстуры (`OnAcceleratedPaint`) не работают с `--ozone-platform=headless` (`#4356` закрыт как *not planned*) — без Xvfb/Wayland доступен только CPU-рендеринг `OnPaint`.

### Замена MV3-расширения (`.crx`) логикой хост-приложения

В Chrome 137 Google удалил флаг `--load-extension` из брендовых сборок, усложнив подгрузку расширений без политик ОС. Все функции `.crx` полностью переносятся в Rust-демон и нативные API движка:

| Функция текущего MV3 `.crx` | Фаворит №1 (Rust + «тихий» CDP) | Фаворит №2 (CEF OSR) | Практическая рекомендация |
| --- | --- | --- | --- |
| Per-profile прокси с auth (HTTP и SOCKS5) | `Target.createBrowserContext({ proxyServer })` + `Fetch.authRequired` / `Fetch.continueWithAuth` (только HTTP/HTTPS; auth для SOCKS5 Chrome не поддерживает) | `CefRequestContext::SetPreference("proxy", ...)` + `CefRequestHandler::GetAuthCredentials` (только HTTP/HTTPS) | **Встроенный Rust loopback-форвардер (`127.0.0.1:<port>`):** каждый контекст ходит в свой локальный порт без пароля, а `agelto-desktop-worker` сам добавляет `Proxy-Authorization` или туннелирует в upstream HTTP/SOCKS5. Плюс: не нужен `Fetch.enable`, который отключает HTTP-кэш Chromium. |
| Чтение всех cookies (`HttpOnly` + CHIPS) | `Storage.getCookies({ browserContextId })` — атомарно возвращает `httpOnly`, `secure`, `sameSite` и `partitionKey` (`topLevelSite`, `hasCrossSiteAncestor`) | `CefBrowserHost::ExecuteDevToolsMethod("Storage.getCookies", ...)` (нативный `CefCookieManager` в CEF 145 не экспонирует `partitionKey`) | `Storage.getCookies` полностью заменяет `chrome.cookies.getAll` и не требует `Runtime.enable`. |
| Перехват ответов, заголовков и загрузок | Точечный `Network.enable` + `Network.getResponseBody` или `Fetch.enable` на стадии `Response`; загрузки через `Browser.setDownloadBehavior` | `CefResourceRequestHandler::GetResourceResponseFilter` (потоково, без base64) + `CefDownloadHandler` | В гибриде 98% ответов и файлов качает `wreq` напрямую; браузерный перехват нужен только в редких сценариях. |
| Выполнение `fetch()` в контексте страницы | `Page.createIsolatedWorld` → `Runtime.evaluate({ contextId, awaitPromise: true })` (без main world и без `Runtime.enable`) | `CefFrame::ExecuteJavaScript` + возврат через `CefProcessMessage` из `CefRenderProcessHandler` | Изолированный мир в CDP или нативный IPC в CEF дают доступ к сессии и CORS без контент-скриптов `.crx`. |

### Пять подводных камней гибридной схемы и способы их закрыть

1. **Синхронизация версий и отпечатка TLS/HTTP2 между Chromium и `wreq`.** Несовпадение версий (например, браузер Chromium 151 + `wreq-util` с `Emulation::Chrome137`) даёт смену JA4 и HTTP/2 `SETTINGS` в рамках одного JWT и IP. Версию Chrome for Testing необходимо жёстко пинить под точно поддерживаемый профиль `wreq-util` (`wreq 0.16.x` / `wreq-util 0.2.x` поддерживают до `Chrome147`; специализированные форки — до `Chrome154/155`). На PoC отдельно проверить два открытых нюанса `wreq`: `#1320` (вес HTTP/2 `HEADERS` 220 против 256 при навигации Chrome) и `#1299` (обработка заголовка `Critical-CH`).
2. **Побайтовое совпадение заголовков и sticky-IP для Anubis.** Политики `WEIGH` и привязка токена (`JWT_RESTRICTION_HEADER=X-Real-IP`) проверяют `User-Agent`, `Sec-Ch-Ua*`, `Sec-Fetch-*`, `Accept-Language`, `Accept-Encoding` (`br/zstd`) и IP прокси. `wreq` обязан переиспользовать строго те же заголовки и тот же sticky-прокси, с которого получен JWT.
3. **Собственный CHIPS-совместимый `CookieStore` в Rust.** Стандартные `cookie_store` / `reqwest_cookie_store` не хранят ключ партиционирования (в части систем, например Trawl, Partitioned cookies оставляют на браузерный fallback). Нужна реализация трейта `wreq::cookie::CookieStore`, индексирующая записи по кортежу:
   ```text
   (domain, path, name, partition_key: Option<(top_level_site, has_cross_site_ancestor)>)
   ```
   с подстановкой актуального `top_level_site` навигации при сборке заголовка `Cookie`.
4. **Защита от эффекта «громового стада» (Thundering Herd).** При истечении JWT 10–20 параллельных корутин на одном прокси одновременно получат `200 OK` с HTML-челленджем и попытаются поднять 20 контекстов. Решение — шлюз **Singleflight** на ключ `(proxy_id, origin)` (`tokio::sync::Mutex` + `tokio::sync::watch`): первый поток ставит одну задачу в браузерный пул, остальные ждут уведомления и повторяют запрос в `wreq` с новым токеном.
5. **Изоляция символов BoringSSL при сборке.** `wreq` линкуется с BoringSSL (`btls`), что требует `CMake 3.15+`, `Perl`, `libclang-dev` и свежий Rust (`MSRV 1.100` / Rust 2024). При наличии `openssl-sys` в дереве зависимостей возможен конфликт C-символов вплоть до segfault: обязательно включать Cargo-фичу **`wreq/prefix-symbols`** (добавляет префикс `wreq_boringssl_`) и никогда не линковать `libcef` в один процесс ОС с `wreq`.

---

## 3. Механика Anubis v1.28+, доверие к PKI Минцифры РФ и провал «слишком лёгких» движков

### Как работает Anubis в конце 2026 года и куда эволюционирует

Актуальные ветки (`TecharoHQ/anubis`: стабильный `v1.28.2`, пре-релиз `v1.29.0-pre1`) — это Go reverse-proxy с YAML-движком политик и Rust/WebAssembly вычислительными ядрами.

- **Детекция перехвата:** по умолчанию и `CHALLENGE`, и `DENY` возвращают **`HTTP 200 OK`** (`status_codes: CHALLENGE: 200, DENY: 200`). Перехват определяется по телу и cookies: префикс ассетов `/.within.website/x/cmd/anubis`, встроенные JSON-теги состояния челленджа, cookie `techaro.lol-anubis*` (или кастомный `COOKIE_PREFIX`).
- **Политики (`botPolicies.yaml`: `ALLOW`, `DENY`, `CHALLENGE`, `WEIGH`):**
  - Дефолтный `data/bots/headless-browsers.yaml` жёстко блокирует `HeadlessChrome`, `HeadlessChromium`, `LightPanda` (в `User-Agent` и `Sec-Ch-Ua`), пустой `User-Agent` (`#2029`) и заголовок `CF-Worker`.
  - `WEIGH` штрафует аномалии (`chrome-without-sec-ch-ua` — `Chrome/` без `Sec-Ch-Ua`) и поощряет полный набор браузерных заголовков (`Sec-Ch-Ua` с `"Chromium"`, `Sec-Ch-Ua-Mobile`, `Sec-Fetch-Mode`, `Sec-Fetch-Site`, `Accept-Language`, `Accept-Encoding: br/zstd`).
  - **Нюанс `#2054`:** веса пересчитываются повторно на `/api/pass-challenge` — изменение `Referer` или `Sec-Fetch-*` между выдачей и сдачей задачи способно вызвать тихий `403`.
- **Вычислительная часть:**
  - Классические `fast` / `slow`: перебор десятичного `nonce` в пуле Web Workers через `crypto.subtle.digest("SHA-256", ...)` (требует Secure Context, иначе падает в медленный pure-JS), чтобы `hex(sha256(randomData || nonce))` начинался с `difficulty` нулевых hex-символов (нибблов по 4 бита; дефолт `4` = 16 бит ≈ 65 536 хэшей; под нагрузкой операторы ставят `6–8`, сложность масштабируется как $16^{\text{difficulty}}$).
  - С **`v1.28.0`** (PR `#1904`) добавлены три Rust/WASM-алгоритма: **`sha256`**, **`hashx`** и память-ёмкий **`argon2id`** (`Argon2id v1.3`: `m = 19456 KiB` ≈ `19 МиБ`, `t = 2`, `p = 1`).
  - Устаревший `preact`-челлендж убран из дефолта; для клиентов без JS оставлен `metarefresh` с контролем минимальной задержки; с нояб. 2026 (`#2135`) отклоняются некорректные значения `elapsedTime`.
  - **Выходной токен:** подписанный Ed25519 (или HS512) JWT-cookie (дефолт `168h`), опциональная привязка к IP (`JWT_RESTRICTION_HEADER=X-Real-IP`), `HttpOnly` и `Partitioned` (`COOKIE_PARTITIONED=true` — CHIPS, требует `Secure` и `SameSite=None`).
- **Четыре направления эволюции:**
  1. WebGPU PoW для семейства SHA-256 (`#2105` — ускорение на реальных GPU при сохранении `argon2id`/`hashx` на WASM).
  2. JA4 / JA4H и анализ HTTP/2 `SETTINGS` на уровне reverse-proxy перед Anubis.
  3. Закрытие разрыва IP между `issue` и `pass-challenge` (`CHALLENGE_RESTRICTION_HEADER=X-Real-IP`, `#2086`).
  4. Сокращение TTL cookie + вероятностные вторичные проверки + DOM/Canvas/тайминги коммерческих WAF.

### Доверие к сертификатам Минцифры РФ без системного хранилища ОС

Российские порталы на национальной PKI используют стандартные веб-TLS X.509-сертификаты (RSA/ECDSA), подписанные `Russian Trusted Sub CA` или `Russian Trusted Sub CA 2024` (корень — `Russian Trusted Root CA`).

> **Важное разграничение:** речь идёт именно о веб-TLS сертификатах НУЦ Минцифры, **не** о ГОСТ-криптографии (для ГОСТ одного корня недостаточно — требуется криптопровайдер вроде CryptoPro).

На октябрь 2026 г. `Russian Trusted Root CA` отсутствует в Chrome Root Store (95 корней) и Mozilla NSS → стандартные Chromium/CEF возвращают `ERR_CERT_AUTHORITY_INVALID`. Решение на уровне процессов без `sudo`/UAC:

- **Rust `wreq` (Linux и Windows):** сборка хранилища в памяти через `wreq::tls::trust::CertStore::builder()` или `CertStore::from_pem_stack`, объединяя встроенные `chromium-roots` с PEM-цепочкой Минцифры (`Root CA`, `Sub CA`, `Sub CA 2024`).
- **Chromium / `chrome-headless-shell` / CEF (кроссплатформенно):** флаг `--ignore-certificate-errors-spki-list=<hashes>` (`services/network/ignore_errors_cert_verifier.h` → `IgnoreErrorsCertVerifier`). В отличие от небезопасного `--ignore-certificate-errors`, он:
  - сохраняет полноценный **Secure Context** (критично для `crypto.subtle` в PoW и для `Secure; Partitioned` CHIPS cookies);
  - не вызывает повторного TCP-переподключения и не ломает кэш;
  - ограничивает доверие строго ключами Минцифры.
  - **Два обязательных условия:**
    1. Передать **`--user-data-dir`** (без него `MaybeWrapCertVerifier` молча отключает белый список).
    2. Включить base64 SHA-256 SPKI-хэши **всех трёх сертификатов** (`Root CA`, `Sub CA`, `Sub CA 2024`), т.к. многие серверы не присылают корень в handshake (только `leaf → Sub CA`).
- **Дополнительный путь на Linux (без root):** приватный `$HOME` для дочернего Chromium + пользовательская база NSSDB (`$HOME/.local/share/pki/nssdb` начиная с M146, или `$HOME/.pki/nssdb` если каталог уже существует) с импортом `Russian Trusted Root CA` через `certutil`. Даёт автоматическое доверие к будущим выпускающим Sub CA.
- **Firefox / Camoufox (справочно):** файл `distribution/policies.json` (`Certificates.Install`) рядом с бинарником.
- **Критическая ловушка CEF:** попытка доверять Минцифры через `CefRequestHandler::OnCertificateError` неработоспособна — в `libcef/browser/certificate_query.cc` зашито `if (!is_main_frame_request) -> DENY`, из-за чего подресурсы (XHR, fetch, `.wasm`, `.mjs` Web Worker) обрываются на сетевом уровне без вызова коллбэка.

### Почему «слишком лёгкие» решения ломаются на Anubis

Низкое потребление памяти достигается отказом от подсистем рендеринга, сетевого паритета и изоляции состояния, которые антиботы проверяют на каждом из пяти рубежей.

#### Матрица прохождения 5 рубежей защиты Anubis по движкам

| Рубеж проверки | V8 / `jsdom` | Lightpanda 1.0 | WebKitGTK | `chrome-headless-shell` | Chromium / CEF |
| --- | --- | --- | --- | --- | --- |
| **1. TLS JA4 и HTTP/2** | **FAIL** — чужой TLS и нет DOM | Проходит частично (`libcurl/OpenSSL` — не-браузерный JA4) | **FAIL** — `GnuTLS` JA4 и нет `Sec-Ch-Ua` | OK | OK |
| **2. Заголовки и политики (`UA`, `Sec-Ch-Ua`)** | — | **FAIL** — жёсткий блок `Lightpanda` в политике, запрет `"Mozilla"` | — | OK (при подмене UA) | OK (при подмене `HeadlessChrome`) |
| **3. Исполнение PoW (WebCrypto, WASM)** | — | Ограничено (workers выключены по умолчанию) | — | OK | OK |
| **4. CHIPS Cookies и привязка IP** | — | **FAIL** — нет CHIPS (`partitionKey` игнорируется) | — | OK | OK |
| **5. Среда браузера (WebGL, WebGPU)** | — | — | — | **WARN** — нет WebGL и `window.chrome` | OK |
| **Итог** | **Блокировка** | **Блокировка** | **Блокировка** | **Риск деградации** | **Валидный JWT-токен** |

#### Детальные причины отсева

- **Lightpanda 1.0 (Zig + V8 15.5):** несмотря на впечатляющую память (`27–63 МБ`/сессия, `554 МБ` на 25 сессиях против `4,25 ГБ` у `chrome-headless-shell` в замере GoLogin), ломается на пяти уровнях:
  1. Самоидентификация `Lightpanda/1.0` в `User-Agent` и `Sec-Ch-Ua` + программный запрет подстроки `"Mozilla"` во флаге `--user-agent`, а дефолтный Anubis режет `(?i:lightpanda)`; закрытый форк блокируется лицензией **AGPL-3.0**.
  2. В `src/server/cdp/domains/storage.zig` поле `partitionKey` для CHIPS — заглушка и прямо игнорируется.
  3. Сетевой стек `libcurl + OpenSSL (libcrypto)` даёт не-браузерный TLS/HTTP2; тест GoLogin (окт. 2026) зафиксировал одинаковый статический FingerprintJS ID (`7b8990f5…`) на всех 19 сессиях и падения на антибот-скриптах.
  4. Нет WebGL/Canvas (и WebGPU), workers и iframes выключены до `--load-resources`, покрытие WPT (за вычетом таблиц кодировок) ~`57%` от Chrome (оценка Bright Data).
  5. Нет нативной сборки под Windows (только WSL2) и нет `musl`/Alpine.
- **Системные WebView (WebView2 + WebKitGTK / `wry`):**
  - WebView2 (Windows): нет per-profile proxy API (`--proxy-server` глобален на весь `CoreWebView2Environment` и не меняется в рантайме), нужен Win32 message pump, нет встроенного сохранения session cookies, привязка к системному хранилищу сертификатов.
  - WebKitGTK (Linux): нет нативного headless (нужен Xvfb/headless Weston), утечки `WebKitWebProcess` и сбои композитора, сетевой стек `libsoup + GnuTLS` (экзотический JA4 без `Sec-Ch-Ua`), нет подтверждённого промышленного CHIPS (в Safari 18.5 CHIPS отключался из-за бага).
- **Чистый V8 / QuickJS / Deno + `jsdom`/`happy-dom`:** нет движка вёрстки, WebGL/Canvas, полноценных Web Workers, Secure Context `SubtleCrypto` и CHIPS. Сторонние решатели вроде Go `anubis-fetch` ломаются при любом сдвиге портала в DOM/Canvas/WebGPU (`#2105`) или WAF. Критический риск безопасности: уязвимости побега из `node:vm` и RCE в `happy-dom` (`CVE-2025-61927`, `CVE-2025-62410`).
- **Границы применимости пограничных кандидатов:**
  - `chrome-headless-shell`: в гибриде экономит лишь `~100 МБ` на один тёплый шард ценой потери `window.chrome`, PDF-плагинов, кодеков и WebGL — невыгодный размен.
  - `Camoufox / Firefox`: завязан на Python и Juggler (нет CDP), весит `2,4 ГБ` на диске, пережил годовой перерыв в поддержке, в Docker расходует `339–497 МБ`/инстанс (выше маркетинговых `~200 МБ`), а SHA-256 PoW проходит примерно в **5× медленнее** Chromium (замер 2025 г. на Ryzen 9 7950X).
  - `Servo v0.4.0` (`19,8%` готовности BWA, март 2026) и `Ladybird Alpha` (релиз 23 нояб. 2026, без Windows) — слишком ранние для продакшена.

---

## 4. Ресурсоёмкость (10 / 20 / 50 / 100 профилей), шардирование и стабильность

Главное ограничение узла — **RAM**, а не CPU. Нагрузка по CPU бимодальна: в установившемся режиме `wreq` снижает CPU на порядок (нет DOM/стилей/V8), но при массовом решении PoW/WASM Web Workers мгновенно утилизируют все ядра.

### Модельные оценки RAM и всплески Argon2id

**Ключевые показатели экономии (против Яндекс Браузера):**

| Метрика | Значение | Сравнение |
| --- | --- | --- |
| Экономия на 20 профилях | **21,9×** | `11,7 ГБ` (сред.) → `0,54 ГБ` (сред.) |
| Экономия на 100 профилях | **46,9×** | `58,6 ГБ` (сред.) → `1,25 ГБ` (сред.) |
| Пик `Argon2id` (10 задач × 8 воркеров) | **+1,48 ГБ** | `+1 520 МБ` кратковременной WASM RAM |

**Потребление RAM по архитектурам (диапазон min–max, масштаб — 20 изолированных профилей на одном узле):**

| Архитектура | RAM на 20 профилей (min–max) | Примечание |
| --- | --- | --- |
| Яндекс Браузер (`1 процесс/профиль + MV3`) | `8,79–14,65 ГБ` | База (10 проф.: `4,4–7,3 ГБ`; 15 проф.: `6,6–11,0 ГБ`; 100 проф.: `44,0–73,2 ГБ`) |
| Chromium 151 (**без фикса** `WebUIOmniboxPopup`) | `5,47–6,54 ГБ` | Регрессия `+169 МБ`/контекст (50 активных: `13,5–16,1 ГБ`) |
| Camoufox / Firefox (изолированные контейнеры) | `2,46–3,52 ГБ` | По Docker-замерам `#87` (`339–497 МБ`/инстанс) |
| Chromium `--headless=new` (**с фиксом** `WebUIOmniboxPopup`) | `2,25–3,03 ГБ` | 20 постоянно активных контекстов (50 активных: `5,4–7,3 ГБ`; 100 активных: `10,6–14,4 ГБ`) |
| CEF OSR (Alloy-стиль, без UI/omnibox, CPU OSR) | `1,88–2,66 ГБ` | База ниже на `~10–15%` при активных контекстах |
| **Гибрид `wreq` + On-Demand** (Rust-брокер + пул `K=2..4`) | **`0,46–0,61 ГБ`** | На 100 профилях: **`0,96–1,54 ГБ`** (маржинальная цена профиля в `wreq`: `~1–2 МБ`) |

**Всплеск дополнительной WASM-памяти при параллельном решении `Argon2id` (Anubis `v1.28+`, `19 МиБ` на Web Worker):**

| Одновременных челленджей (`K`) | 4 Web Workers / челлендж | 8 Web Workers / челлендж | Зона эксплуатации |
| --- | --- | --- | --- |
| `K = 2` | `+152 МБ` | `+304 МБ` | Безопасный лимит пула (`K ≤ 4`) |
| `K = 4` | `+304 МБ` | `+608 МБ` | Верхняя граница безопасного лимита (`K ≤ 4`) |
| `K = 10` | `+760 МБ` | `+1 520 МБ` (`+1,48 ГБ`) | **Риск OOM** |
| `K = 20` | `+1 520 МБ` | `+3 040 МБ` (`~3,0 ГБ`) | **Высокий риск OOM + блок CPU** |

### База Яндекс Браузера и три скрытых драйвера RAM

- **База Яндекс Браузера:** каждый профиль поднимает свой комплект процессов (`Browser`, `GPU`, `Network`, `Storage`, фоновые сервисы, процесс MV3). По замерам Notebookcheck (март 2025, Windows) 1 экземпляр с 4 вкладками занимает `1 194 МБ`; оценка PandaStack (2026) для одного дерева Chromium — `250–350 МБ` на простой странице и `400–700 МБ` на SPA. При консервативных `450–750 МБ`/профиль 10–20 профилей уходят в `4,4–14,7 ГБ`. В стресс-тестах Gadgetisimo (2026) Яндекс Браузер достигает 97% RAM раньше стокового Chrome.
- **Драйвер 1 — Site Isolation:** мультиконтекстный Chromium амортизирует только базовые процессы (`~180–250 МБ`), но каждая открытая вкладка создаёт отдельный рендерер со своей кучей V8 (`~80–130 МБ` для лёгкой страницы, `150–250 МБ` для SPA). Закрытие контекста сразу после выгрузки cookies снижает маржинальную цену профиля до `~1–2 МБ` (TLS session cache, пул HTTP/2 и CHIPS jar в Rust).
- **Драйвер 2 — регрессия Chromium `151.0.7922.108+` (`WebUIOmniboxPopup`):** по замеру BotBrowser (окт. 2026, Linux x64), каждый `BrowserContext` начал поднимать UI-рендерер адресной строки (`~250–280 МБ`), увеличив цену контекста со `~120 МБ` до `~289 МБ`. Нужно отключать **обе** фичи сразу: `--disable-features=WebUIOmniboxPopup,WebUIOmniboxAimPopup` (отключение одной не помогает). Так как гарантий стабильности флагов в будущих ветках нет, замер RSS на целевой сборке обязателен.
- **Драйвер 3 — всплески WASM `argon2id`:** на 8-ядерном узле один челлендж добавляет `+152 МБ`, а 20 параллельных — `+3,0 ГБ` и полную блокировку CPU. Ограничение семафором **`K = 2–4`** на узел (плюс опциональное ограничение `hardwareConcurrency` до `2–4` в контексте) удерживает пик в пределах `152–608 МБ`.

### Риски монопроцессности, шардирование и системный тюнинг

Упаковка 50–100 профилей в один процесс браузера — и тем более флаг `--single-process` (отключает песочницу, не переживает падение рендерера, не поддерживается Chromium) — недопустимы из-за широкого радиуса поражения (*crash blast radius*). Пять правил устойчивой эксплуатации:

1. **Шардирование и лимит параллелизма:** при постоянных вкладках — 1 процесс Chromium на 10–20 контекстов; в гибридной схеме достаточно **1–2 тёплых шардов на узел**, каждый принимает не более **`K = 2–4`** одновременных челлендж-контекстов через семафор.
2. **Плановая ротация шардов (draining):** дожидаться завершения текущих челленджей и перезапускать процесс-шард по любому из порогов: **200–500 челленджей**, **4–6 часов аптайма** или **RSS > 1,2 ГБ**.
3. **Строгая цепочка закрытия и таймауты:** закрывать строго **`close page → disposeBrowserContext`** (закрытие только страницы даёт утечку `~100 МиБ` за 60 задач). Жёсткий wall-clock таймаут на челлендж — **45–60 с**; мониторить осиротевшие процессы `--type=renderer`.
4. **Тюнинг `/dev/shm` и файловых дескрипторов (Linux):**
   - Монтировать **`--shm-size=2g`** в Docker (дефолтные `64 МБ` вызывают скрытые падения и зомби-процессы).
   - Поднять лимит FD до **`ulimit -n 65536`** (дефолт `1024` не хватает: `~50–80 FD` на процесс + `~15–30 FD` на контекст = `2 000–3 500 FD` на 100 контекстах).
5. **Защита от исчерпания эфемерных портов (`TIME_WAIT`):** дефолтный диапазон Linux `32768–60999` (`28 232` порта) при 60-секундном `TIME_WAIT` упирается в потолок `~470 новых conn/s`. Держать персистентный пул HTTP/2 (1–2 мультиплексированных сокета на прокси) и при высоких RPS расширить `net.ipv4.ip_local_port_range = 1024 65535`.

---

## 5. Пошаговый план PoC-песочницы (1–2 дня) и критерии Go / No-Go

### Стек песочницы

- **Рантайм:** Rust (`tokio`), без Python/Node-прослоек.
- **HTTP-брокер:** `wreq = "0.16"` (фичи `tokio-rt`, `cookies`, `prefix-symbols`, `chromium-roots`) + `wreq-util = "0.2"` с профилем под точную версию браузера (например, `Emulation::Chrome147`).
- **Кандидат №1:** зафиксированная сборка **Chrome for Testing** той же версии с флагами:
  - `--headless=new`
  - `--remote-debugging-pipe`
  - `--user-data-dir=<dir>`
  - `--disable-blink-features=AutomationControlled`
  - `--window-size=1920,1080`
  - `--ignore-certificate-errors-spki-list=<Root+Sub+Sub2024>`
  - `--disable-features=WebUIOmniboxPopup,WebUIOmniboxAimPopup`
- **Драйвер CDP:** тонкий JSON-RPC клиент поверх pipe или `chaser-oxide` (без `Runtime.enable`).
- **Прокси-форвардер:** минимальный локальный HTTP CONNECT-форвардер в Rust (`127.0.0.1:0`) с пробросом авторизации в upstream HTTP и SOCKS5.
- **Опционально (конец 2-го дня):** контрольный OSR-стенд на `cef` (`tauri-apps/cef-rs`) только для замера базовой разницы RAM и проверки `ExecuteDevToolsMethod("Storage.getCookies")`.

### Пошаговый эксперимент

#### День 1 — Локальный стенд Anubis + PKI и сквозной цикл (6–8 ч)

1. **Docker-полигон:** `Nginx` с двухуровневой цепочкой `MockRootCA → MockSubCA → target.local` (без отправки корня сервером) и передачей `X-Real-IP` перед официальным `ghcr.io/techarohq/anubis:v1.28.2`. Включить строгие параметры:
   ```env
   COOKIE_PARTITIONED=true
   COOKIE_HTTP_ONLY=true
   COOKIE_SECURE=true
   COOKIE_SAME_SITE=None
   JWT_RESTRICTION_HEADER=X-Real-IP
   ```
   Поочерёдно протестировать алгоритмы `fast` (сложность 4–5) и WASM `argon2id` + `hashx`.
2. **Проверка PKI:** вычислить base64 SHA-256 SPKI-хэши `MockRootCA` и `MockSubCA`, запустить Chrome for Testing с `--ignore-certificate-errors-spki-list` + `--user-data-dir`. Убедиться в четырёх условиях:
   - `0` ошибок TLS;
   - `window.isSecureContext === true` и доступность `crypto.subtle.digest`;
   - корректная загрузка `.wasm`/`.mjs` подресурсов;
   - успешная валидация той же цепочки в `wreq::tls::trust::CertStore::from_pem_stack`.
3. **Сквозной цикл (отдельно для авторизованных HTTP и SOCKS5 прокси):** создать `BrowserContext` через локальный Rust-форвардер → пройти челлендж Anubis → выгрузить cookies через `Storage.getCookies({ browserContextId })` → проверить `httpOnly` и `partitionKey` → импортировать в кастомный `PartitionedCookieStore` в `wreq` → уничтожить контекст (`Target.disposeBrowserContext`) → выполнить **50 последовательных запросов** из `wreq` без повторного челленджа.
4. **Сетевой паритет:** сверить браузер и `wreq` через `https://tls.peet.ws/api/all` (или локальный инспектор JA4/HTTP2) — посимвольное совпадение JA4, `User-Agent`, `Sec-Ch-Ua*`, `Accept-Language` и HTTP/2 `SETTINGS` (включая проверку веса `HEADERS` из `wreq#1320`).

#### День 2 — Целевые стенды, замеры RAM и 4-часовой soak-тест (6–8 ч)

1. **Проверка на разрешённых целевых порталах** с Anubis и сертификатами Минцифры РФ (подставить SPKI-хэши `Russian Trusted Root CA`, `Russian Trusted Sub CA`, `Russian Trusted Sub CA 2024`) через рабочие прокси. Проверить отсутствие `navigator.webdriver` и несрабатывание детекторов `Runtime.enable`.
2. **Замер суммарного PSS и RSS** всего дерева процессов (`smem` / `/proc/<pid>/smaps_rollup` на Linux; Working Set на Windows) в 4 точках:
   - 1 активный профиль;
   - 20 профилей в гибриде (20 `wreq`-клиентов + 1 тёплый Chromium-шард с `K = 3`);
   - 20 одновременно активных контекстов (с флагами против `WebUIOmniboxPopup` и без них);
   - пик RAM при 3 одновременных WASM `argon2id` челленджах.
3. **4-часовой soak-тест:** 300 циклов создания/решения/закрытия контекстов + имитация одновременного протухания JWT под нагрузкой 20 параллельных корутин на один прокси. Зафиксировать тренд RSS, число открытых FD (`/proc/<pid>/fd`), работу Singleflight и отсутствие осиротевших `--type=renderer`.

### Критерии принятия решения (Go / No-Go)

| Критерий | Безусловный GO (переход на гибрид) | Условный GO (тюнинг `wreq`, Xvfb или проверка CEF) | NO-GO (остаёмся на Яндекс Браузере / Chromium) |
| --- | --- | --- | --- |
| **Прохождение Anubis** (вкл. WASM `argon2id`/`hashx`) | `≥ 98%` проходов с 1-й попытки; JWT принимается `wreq` на `≥ 50` запросах подряд без ре-челленджа | Браузер проходит `≥ 98%`, но `wreq` ловит ре-челлендж или `403` из-за расхождения HTTP/2/заголовков (лечится тюнингом `wreq` или частичным fallback в контекст) | `< 90%` проходов даже в `--headless=new` и под Xvfb; либо порталы требуют ГОСТ-криптографию (не только сертификат Минцифры) |
| **CHIPS (`Partitioned`) и `HttpOnly` cookies** | 100% cookies из `Storage.getCookies` сохраняют `partitionKey` и корректно применяются в `wreq` | Top-level CHIPS стабильны, но для кросс-сайтовых iframe нужен браузерный fallback | Потеря или коллизия партиционированных токенов ведёт к циклу ре-челленджей |
| **PKI Минцифры РФ без OS root store** | `--ignore-certificate-errors-spki-list` + `wreq::CertStore` дают `0` ошибок TLS на документах, XHR и WASM на Linux и Windows | Работает на Linux (NSSDB + SPKI), но на Windows нужно автообновление SPKI при ротации Sub CA | Порталы требуют клиентских mTLS-сертификатов на токенах/CryptoPro, привязанных к ОС |
| **RAM на 20 профилях** (гибрид, Linux + Windows) | `≤ 1,0 ГБ` суммарно (экономия `≥ 10×`) и пик на 3 одновременных `argon2id` `≤ 1,6 ГБ` | `1,0–2,5 ГБ` (при более долгом удержании контекстов) — всё ещё выигрыш `4–8×` | `> 4 ГБ` на 20 профилях из-за невозможности вынести основной трафик в `wreq` |
| **Прокси с auth (HTTP + SOCKS5)** | 100% трафика (без утечек IP и DNS) идёт через прокси профиля без `407` через Rust-форвардер | HTTP стабилен, но нужны доработки таймаутов/ретраев для нестабильных SOCKS5 | Утечка IP хоста или невозможность изолировать маршрутизацию между контекстами |
| **Стабильность** (4 ч / 300 челленджей) | `0` осиротевших рендереров, дрейф RSS `< 15%` за 4 ч (снимается плановым рестартом), FD стабильны, Singleflight запускает ровно 1 челлендж на прокси | Редкие падения рендереров (`< 1%`), автоматически восстанавливаемые перезапуском шарда без потери задач | Линейная утечка (`> 50 МБ` на закрытый контекст) или частые падения Browser-процесса |

### Итоговая рекомендация

Начинать 2-дневный PoC с **Фаворита №1**: `agelto-desktop-worker` (Rust) + `wreq` + встроенный loopback-форвардер + *Chrome for Testing* `--headless=new` поверх `--remote-debugging-pipe` без `Runtime.enable`. Инвестировать 4–8 недель в **Фаворита №2** (вынесенный воркер на CEF OSR) имеет смысл **только** если PoC выявит, что целевые порталы детектируют даже «тихий» `--remote-debugging-pipe` без `Runtime.enable`.
