---
audience: dev
type: explanation
status: living
---

# Браузерный контур и архитектура Session-Broker

В Agelto работа с ЕИС построена так, чтобы иметь свободу переключения между полностью браузерным режимом (для ручной проверки и fallback) и высокопроизводительным HTTP-контуром с переиспользованием браузерных сессий Anubis.

## 1. Настройки Яндекс Браузера на Linux: факты против мифов

| Параметр | Значимость для ЕИС | Почему это важно (или почему миф) |
| :--- | :--- | :--- |
| **Sticky IPv4-only** (без ротации IP и без IPv6) | **Критично** | JWT-cookie Anubis привязана к `X-Real-IP`. Смена IP или переключение Happy Eyeballs IPv4 ↔ IPv6 сбрасывает сессию |
| `QuicAllowed: false` | **Критично** | HTTP CONNECT проксирует только TCP; разрешённый QUIC/UDP может идти мимо прокси или вызывать миграцию IP |
| Персистентный `--user-data-dir` | **Критично** | Сохраняет выданную JWT-куку Anubis между перезапусками браузера |
| `WebRtcIPHandling: disable_non_proxied_udp`, `DnsOverHttpsMode: off`, `NetworkPredictionOptions: 2`, `--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1` | **Важно (гигиена)** | Исключают утечки реального IP через STUN/UDP, локальный DNS и фоновый prefetch |
| `BackgroundModeEnabled: false`, `SyncDisabled: true`, `CloudDocumentsDisabled: true` | **Важно для бюджета** | Отключает фоновые обращения Яндекс Браузера к `*.yandex.ru`/`*.yandex.net`, чтобы служебный трафик не расходовал пер-прокси лимиты |
| Диагностика upstream в `tools/desktop-worker/src/proxy.rs` | **Важно для отладки** | Логирует реальный HTTP-статус/причину отказа upstream (`403 access to this resource is blocked`, коды SOCKS5 RFC 1928) и отдаёт `X-Agelto-Proxy-Error` вместо обезличенного `502` |
| Спуфинг Canvas / WebGL / Audio / шрифтов, эмуляция мыши | **Миф (для ЕИС)** | Страницы ЕИС — чистый SSR, а клиентский код Anubis вычисляет только SHA-256 PoW без поведенческой биометрии |
| Частая ротация IP по таймеру | **Вредный миф** | Мгновенно аннулирует JWT-куку и кратно увеличивает нагрузку PoW |

Политика устанавливается один раз на станцию скриптом `tools/desktop-worker/packaging/install-yandex-policy.sh` в `/etc/opt/yandex/browser/policies/managed/agelto-extension.json` и проверяется через `agelto-desktop-worker doctor` и на странице `browser://policy`.

> При серверном запуске на Linux без физического монитора профили запускаются под `Xvfb` внутри `systemd`-сервиса с `cgroup`-ограничениями памяти/CPU и разделом `/dev/shm` от 2 ГБ (из расчёта ~0.85 ГБ RAM и ~0.4 vCPU на один постоянно открытый профиль).

## 2. Целевая архитектура Session-Broker (масштабирование до 50+ потоков)

Текущий режим `browser_only` / `desktop_browser` надёжен для 5–10 потоков и ручной работы оператора, но на 50 потоках требует ~45+ ГБ RAM только под процессы браузера. Архитектура **Session-Broker** разделяет две роли:

```mermaid
flowchart LR
    subgraph Core["Agelto Core"]
        LAR["Laravel + PostgreSQL\nProcess Core"]
        PM["Proxyma\nвыбор маршрута и бюджет"]
        S3[("S3 / MinIO\nархивы до 256 МиБ")]
        LAR --> PM
    end

    subgraph Worker["Linux Worker (agelto-desktop-worker)"]
        CACHE[("Session Store\n1 sticky IPv4 = 1 Cookie Jar + exp\n+ Single-Flight Lock")]
        HTTP["Быстрый HTTP-клиент\nRust wreq (BoringSSL, Chrome JA4/H2)\n+ CA НУЦ Минцифры"]
        YB["Реальный Яндекс Браузер + MV3\n(поднимается только при PoW)"]
        HTTP <--> CACHE
        YB <-->|"экспорт HttpOnly cookies\nчерез Native Messaging"| CACHE
    end

    subgraph Egress["Sticky RU IPv4"]
        POOL["Multi-ASN RU VDS\n+ 4G резерв"]
    end

    subgraph EIS["zakupki.gov.ru"]
        AN["Anubis PoW (d=5)"]
        VAR["Varnish + SSR / viewXml / Filestore"]
    end

    PM ==>|"задачи listing/detail/download"| HTTP
    HTTP ==>|"основной трафик с JWT-cookie"| POOL
    POOL ==> VAR
    VAR ==>|"стриминг 256 МиБ"| S3
    YB -. "1 раз при холодном IP / сбросе JWT" .-> POOL
    POOL -. "прохождение PoW" .-> AN
```

### Принцип работы Session-Broker
1. **Жёсткая связка `1 sticky RU IPv4 = 1 Session Context`:** в оперативной памяти / Redis хранится контекст конкретного выходного IP (`cookies`, `User-Agent`, `exp` JWT-токена, мьютекс обновления).
2. **Браузер как «фабрика сессий»:** при отсутствии куки или получении страницы `#anubis_challenge` захватывается per-IP мьютекс (`Single-Flight Lock`), профиль Яндекс Браузера проходит проверку Anubis и через MV3 (`chrome.cookies.getAll` → Native Messaging) обновляет Cookie Jar.
3. **Массовый сбор и стриминг в Rust `wreq`:** все запросы (CSV/RSS, HTML/`viewXml.html`, потоковое скачивание 256 МиБ с `filestore`) выполняет асинхронный клиент `wreq` (собран на BoringSSL — родной TLS-библиотеке Chromium/Яндекс Браузера) с того же sticky IPv4, повторяя 0-байтные ответы Varnish (до 3 раз с backoff) и проверяя первые байты потока на подмену HTML/Anubis.
4. **Переключаемые режимы:** все режимы (`http_only`, `session_broker`, `http_then_browser_fallback`, `browser_only`) остаются переключаемыми через конфигурацию, чтобы при любых изменениях на стороне ЕИС можно было мгновенно сменить стратегию без простоя.

## 3. Безопасные лимиты нагрузки (калибровка)

- **Старт (консервативно, как сейчас в `config/platforms/eis.php`):** `10 req/min` на 1 RU IP, `max_inflight = 1`.
- **Рабочий коридор (после подтверждения стабильного JWT):** `20–35 req/min` (`~0.35–0.6 req/s`) на 1 RU IP для лёгких запросов метаданных со случайным джиттером ±25%; для скачивания смет `filestore` — не более `1–2` одновременных потоков на IP.
- **Реакция на `429` или внезапный сброс JWT:** экспоненциальная пауза (`60 с → 5 мин → 15 мин`) для конкретного маршрута/IP, **не** ротация IP на каждый запрос.
