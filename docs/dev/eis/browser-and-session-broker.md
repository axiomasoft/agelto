---
audience: dev
type: explanation
status: living
---

# Браузерный контур и архитектура Session-Broker

В Agelto работа с ЕИС построена так, чтобы иметь свободу переключения между полностью браузерным режимом (для ручной проверки и fallback) и быстрым потоковым скачиванием в Rust-демоне с переиспользованием браузерных сессий Anubis.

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

## 2. Установка политики и пересборка MV3-расширения (`.crx`)

Расширение (`dppclpdomednagohpngppiegpldkpofa`, начиная с **v1.2.1** включает право `"cookies"`, с **v1.2.2** — поддержку `allow_html` для `detail_part`) устанавливается через managed-политику и локальный `external_crx`:

1. **Упаковка подписанного `.crx`** (ключ хранится локально вне git в `~/.config/agelto/agelto-extension.pem`):
   ```bash
   ./tools/desktop-worker/packaging/pack-extension.sh \
     --base-url http://127.0.0.1:8080/desktop-extension \
     --out-dir public/desktop-extension
   ```
2. **Установка политики и `external_crx`** (требует `sudo`):
   ```bash
   sudo ./tools/desktop-worker/packaging/install-yandex-policy.sh \
     --dev-unpacked \
     --crx public/desktop-extension/agelto-extension.crx
   ```
   Скрипт записывает `/etc/opt/yandex/browser/policies/managed/agelto-extension.json` и `/usr/share/YandexBrowser/extensions/dppclpdomednagohpngppiegpldkpofa.json`.
   Повторный релиз, когда политика уже стоит, публикует только новый пакет и не переписывает JSON политики:
   ```bash
   sudo ./tools/desktop-worker/packaging/install-yandex-policy.sh \
     --crx-only \
     --crx public/desktop-extension/agelto-extension.crx
   ```
3. **Активация новой версии в уже существующих профилях (важно!):**
   Chromium применяет обновление `external_crx` в режиме *delayed update*:
   - при **первом** перезапуске профиля распаковывает `1.2.1_0` рядом со старой `1.2.0_0`;
   - при **втором** перезапуске переключает активную версию на `1.2.1_0`.
   Проверяйте фактическую версию через `agelto-desktop-worker profiles` (`extensionUpToDate: true`) и `agelto-desktop-worker doctor` (`managed_policy_valid: true`).

> При серверном запуске на Linux без физического монитора профили запускаются под `Xvfb` внутри `systemd`-сервиса с `cgroup`-ограничениями памяти/CPU и разделом `/dev/shm` от 2 ГБ (из расчёта ~0.85 ГБ RAM и ~0.4 vCPU на один постоянно открытый профиль).

## 3. Реализованный RAM-only Session-Broker (`agelto-desktop-worker`)

В `tools/desktop-worker/src/session_broker.rs` и `src/daemon.rs` реализовано разделение генерации браузерных сессий и потокового скачивания всех типов задач ЕИС (`listing_csv`, `detail_part` и `document`):

```mermaid
flowchart LR
    subgraph Core["Agelto Core"]
        LAR["Laravel + PostgreSQL\nprc_desktop_download_tasks\n(listing_csv + detail_part + document)"]
        S3[("BlobStore / S3\nархивы до 256 МиБ")]
    end

    subgraph Worker["Rust agelto-desktop-worker"]
        STORE[("RAM SessionStore\nZeroizing<String> cookies\n+ proxy_generation + JWT exp")]
        HTTP["Session-Broker HTTP\nreqwest + russian-trusted-ca.pem\n+ Varnish 0-byte retry + 8 KiB guard"]
        YB["Реальный Яндекс Браузер + MV3 v1.2.2\n(PoW Anubis + MV3 loopback fallback)"]
        HTTP <--> STORE
        YB -->|"chrome.cookies.getAll()\n→ Native Messaging session_cookies"| STORE
    end

    subgraph Egress["Sticky RU IPv4"]
        POOL["Локальный прокси-мост 127.0.0.1:<port>\n→ Multi-ASN RU VDS"]
    end

    subgraph EIS["zakupki.gov.ru"]
        AN["Anubis PoW (d=5)"]
        VAR["Varnish + CSV / Filestore"]
    end

    LAR ==>|"claimNext()"| HTTP
    HTTP ==>|"GET + Cookie + User-Agent"| POOL
    POOL ==> VAR
    HTTP ==>|"upload + SHA-256 + X-Http-Content-Type"| LAR --> S3
    HTTP -. "нет сессии / #anubis_challenge" .-> YB
    YB -. "прохождение PoW + загрузка" .-> POOL -.-> AN
```

### Ключевые гарантии безопасности и отказоустойчивости
1. **Только в RAM, никогда на диск:** заголовок `Cookie` хранится исключительно в оперативной памяти демона в типе `Zeroizing<String>` (затирается при удалении/перезапуске, не пишется в SQLite и не попадает в логи).
2. **Жёсткая привязка к `proxy_generation`:** каждая сохранённая сессия связана с конкретным поколением прокси-маршрута профиля (`b1:r1:e2:c2`). При любой смене маршрута, IP или реквизитов прокси демон немедленно инвалидирует сессию профиля, не позволяя отправлять старую JWT-куку с нового IP.
3. **Учёт JWT `exp`:** брокер декодирует полезную нагрузку `techaro.lol-anubis-auth-*` и автоматически считает сессию истёкшей за `60 секунд` до `exp`.
4. **Строгий TLS НУЦ Минцифры:** `reqwest`-клиент брокера загружает корневой бандл `docker/php/certs/russian-trusted-ca.pem` (без ослабления проверки сертификатов).
5. **Защита от Varnish 0-byte и подмены Anubis:** при `HTTP 200` с 0 байтами брокер повторяет запрос до 3 раз (`1 с → 2 с → 4 с`); первые 8 KiB потока проверяются на `#anubis_challenge` и страницы техработ (для `detail_part` флаг `allow_html=true` пропускает валидный HTML карточек, но всё так же рубит Anubis и ошибки; для `document` и `listing_csv` любой HTML запрещён). При срабатывании защиты сессия профиля сбрасывается и задача **в том же цикле** автоматически уходит в fallback на MV3-браузер.
6. **Переключение режимов через env демона (`AGELTO_SESSION_BROKER_MODE`):**
   - `auto` *(по умолчанию)* — использует Session-Broker при наличии валидной сессии, иначе или при ошибке/Anubis переключается на MV3-браузер;
   - `browser_only` — отключает брокер, всё скачивание идёт строго через MV3-браузер;
   - `broker_only` — только брокер (удобно для нагрузочного тестирования и отладки).
7. **Диагностика активных сессий:**
   ```bash
   agelto-desktop-worker sessions
   ```
   Выводит активный режим, путь к CA-бандлу и метаданные сессий по профилям (`active`, `cookie_count`, `proxy_generation`, `anubis_exp`, без раскрытия значений самих кук).

### Перспектива масштабирования (50+ потоков)
При росте нагрузки свыше 10–15 одновременных потоков следующий шаг развития брокера — замена TLS-стека `reqwest` на `wreq` (BoringSSL с браузерным профилем Chrome JA4/H2), если ЕИС усилит TLS-фингерпринтинг.

## 4. Безопасные лимиты нагрузки (калибровка)

- **Старт (консервативно, как сейчас в `config/platforms/eis.php`):** `10 req/min` на 1 RU IP (`route_origin_budget` и `egress_origin_budget`), `max_inflight = 1`, `origin_budget = 50 req/min` и `max_inflight = 5` (под 5 VDS).
- **При расширении пула сверх 5 VDS:** пропорционально увеличить `origin_budget` (`rate_per_minute = N * 10`, `max_inflight = N`), сохраняя пер-IP лимит `10 req/min`.
- **Рабочий коридор (после полевой проверки на канареечном IP):** `20–35 req/min` (`~0.35–0.6 req/s`) на 1 RU IP для лёгких запросов метаданных; для тяжёлых смет `filestore` — не более `1–2` одновременных скачиваний на IP.
- **Реакция на `429` или внезапный сброс JWT:** экспоненциальная пауза (`60 с → 5 мин → 15 мин`) для конкретного маршрута/IP, **не** ротация IP на каждый запрос.
