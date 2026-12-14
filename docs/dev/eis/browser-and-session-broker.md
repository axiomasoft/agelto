---
audience: dev
type: explanation
status: living
---

# Браузерный контур и архитектура Session-Broker

В Agelto работа с ЕИС построена на **BrowseHub v1** (`browsehub-worker` + пакет `axiomasoft/browsehub-core`), что позволяет переключаться между браузерным режимом и быстрым потоковым скачиванием в Rust-демоне с переиспользованием браузерных сессий.

## 1. Настройки Яндекс Браузера на Linux: факты против мифов

| Параметр | Значимость для ЕИС | Почему это важно (или почему миф) |
| :--- | :--- | :--- |
| **Sticky IPv4-only** (без ротации IP и без IPv6) | **Критично** | JWT-cookie привязана к `X-Real-IP`. Смена IP или Happy Eyeballs IPv4 ↔ IPv6 сбрасывает сессию |
| `QuicAllowed: false` | **Критично** | HTTP CONNECT проксирует только TCP; QUIC/UDP может идти мимо прокси |
| Персистентный `--user-data-dir` | **Критично** | Сохраняет выданную JWT-куку между перезапусками браузера |
| `WebRtcIPHandling: disable_non_proxied_udp`, `DnsOverHttpsMode: off`, `NetworkPredictionOptions: 2`, `--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1` | **Важно (гигиена)** | Исключают утечки реального IP через STUN/UDP, локальный DNS и фоновый prefetch |
| `BackgroundModeEnabled: false`, `SyncDisabled: true`, `CloudDocumentsDisabled: true` | **Важно для бюджета** | Отключает фоновые обращения к `*.yandex.ru`/`*.yandex.net`, чтобы служебный трафик не расходовал лимиты прокси |
| Диагностика upstream в локальном прокси (`browsehub-core/src/proxy.rs`) | **Важно для отладки** | Логирует статус/причину отказа upstream и отдаёт `X-BrowseHub-Proxy-Error` вместо обезличенного `502` |
| Спуфинг Canvas / WebGL / Audio / шрифтов, эмуляция мыши | **Миф (для ЕИС)** | Страницы ЕИС — чистый SSR, а PoW-скрипт вычисляет только SHA-256 без поведенческой биометрии |
| Частая ротация IP по таймеру | **Вредный миф** | Мгновенно аннулирует JWT-куку и кратно увеличивает нагрузку PoW |

## 2. Установка политики и пересборка MV3-расширения (`.crx`)

Расширение (`dppclpdomednagohpngppiegpldkpofa`, с правом `"cookies"` и поддержкой `allow_html` для `detail_part`) устанавливается через managed-политику `browsehub-extension.json`, native host `org.axiomasoft.browsehub` и локальный `external_crx`:

1. **Упаковка подписанного `.crx`** (ключ хранится локально вне git, например `~/.config/agelto/agelto-extension.pem`):
   ```bash
   ~/projects/packages/browsehub/worker/packaging/pack-extension.sh \
     --key ~/.config/agelto/agelto-extension.pem \
     --id dppclpdomednagohpngppiegpldkpofa \
     --version 0.1.0 \
     --base-url http://127.0.0.1:8080/browsehub-extension \
     --out-dir public/browsehub-extension
   ```
2. **Первичная установка политики и локального `.crx`** (требует `sudo`):
   ```bash
   sudo ~/projects/packages/browsehub/worker/packaging/install-yandex-policy.sh \
     --extension-id dppclpdomednagohpngppiegpldkpofa \
     --dev-unpacked \
     --crx public/browsehub-extension/browsehub-extension.crx
   ```
   Скрипт записывает `/etc/opt/yandex/browser/policies/managed/browsehub-extension.json` и `/usr/share/YandexBrowser/extensions/dppclpdomednagohpngppiegpldkpofa.json`.
   Повторное обновление только `.crx` без перезаписи политики:
   ```bash
   sudo ~/projects/packages/browsehub/worker/packaging/install-yandex-policy.sh \
     --extension-id dppclpdomednagohpngppiegpldkpofa \
     --crx-only \
     --crx public/browsehub-extension/browsehub-extension.crx
   ```
3. **Активация новой версии в существующих профилях:**
   Chromium применяет `external_crx` в режиме *delayed update*: при **первом** перезапуске распаковывает новую версию рядом со старой, при **втором** переключает активную версию. Проверяйте через `browsehub-worker profiles` (`extensionUpToDate: true`) и `browsehub-worker doctor` (`managed_policy_valid: true`).

> При серверном запуске без монитора профили запускаются под `Xvfb` в `systemd`-сервисе с `cgroup`-лимитами и `/dev/shm` от 2 ГБ (~0.85 ГБ RAM и ~0.4 vCPU на постоянно открытый профиль).

## 3. Реализованный RAM-only Session-Broker (`browsehub-worker`)

В пакете `browsehub` (`crates/browsehub-core/src/session_broker.rs`) реализовано разделение генерации браузерных сессий и потокового скачивания задач (`listing_csv`, `detail_part` и `document`):

```mermaid
flowchart LR
    subgraph Core["Agelto Core (BrowseHub v1)"]
        LAR["Laravel + PostgreSQL\nbh_tasks + bh_profile_bindings\n(namespace=eis)"]
        S3[("S3 / MinIO\nархивы до 256 МиБ")]
    end

    subgraph Worker["Rust browsehub-worker"]
        STORE[("RAM SessionStore\nZeroizing cookies\n+ proxy_generation + JWT exp")]
        HTTP["Session-Broker HTTP\nreqwest + BROWSEHUB_TRUSTED_CA_PEM\n+ Varnish 0-byte retry + 8 KiB guard"]
        YB["Яндекс Браузер + MV3\n(PoW + MV3 loopback fallback)"]
        HTTP <--> STORE
        YB -->|"chrome.cookies.getAll()\nNative Messaging org.axiomasoft.browsehub"| STORE
    end

    subgraph Egress["Sticky RU IPv4"]
        POOL["Локальный прокси 127.0.0.1:port\n-> vds-sprintbox* / vds-vintera"]
    end

    subgraph EIS["zakupki.gov.ru"]
        AN["PoW challenge (d=5)"]
        VAR["Varnish + CSV / HTML / Filestore"]
    end

    LAR ==>|"POST /api/browsehub/v1/tasks/next"| HTTP
    HTTP ==>|"GET + Cookie + User-Agent"| POOL
    POOL ==> VAR
    HTTP ==>|"upload + SHA-256 + X-Http-Content-Type"| LAR --> S3
    HTTP -. "нет сессии / challenge" .-> YB
    YB -. "PoW + загрузка" .-> POOL -.-> AN
```

### Ключевые гарантии безопасности и отказоустойчивости
1. **Только в RAM, никогда на диск:** заголовок `Cookie` хранится исключительно в памяти демона (`Zeroizing<String>`), не пишется в SQLite и не попадает в логи.
2. **Жёсткая привязка к `proxy_generation`:** каждая сессия связана с поколением маршрута профиля (`b3:r1:e2:c2`). При смене маршрута, IP или реквизитов демон инвалидирует сессию.
3. **Учёт JWT `exp`:** брокер декодирует полезную нагрузку cookie и считает сессию истёкшей за `60 секунд` до `exp`.
4. **Строгий TLS НУЦ Минцифры:** путь к корневому бандлу задаётся переменной `BROWSEHUB_TRUSTED_CA_PEM=docker/php/certs/russian-trusted-ca.pem` (без ослабления проверки сертификатов).
5. **Защита от Varnish 0-byte и challenge:** при `HTTP 200` с 0 байтами брокер повторяет запрос до 3 раз (`1 с → 2 с → 4 с`); первые 8 KiB потока проверяются на challenge и страницы техработ (`allow_html=true` для `detail_part` пропускает валидный HTML карточек). При срабатывании защиты сессия сбрасывается и задача уходит в fallback на MV3-браузер.
6. **Режим брокера (`BROWSEHUB_SESSION_BROKER_MODE`):**
   - `auto` *(по умолчанию)* — использует Session-Broker при валидной сессии, иначе переключается на MV3-браузер;
   - `browser_only` — отключает брокер, всё скачивание идёт строго через браузерный драйвер;
   - `broker_only` — только брокер (для отладки и нагрузочного тестирования).
7. **Диагностика активных сессий:**
   ```bash
   browsehub-worker sessions
   ```
   Выводит активный режим, путь к CA-бандлу и метаданные сессий (`active`, `cookie_count`, `proxy_generation`, `anubis_exp`, без раскрытия значений кук).

### Перспектива масштабирования (50+ потоков)
При росте нагрузки свыше 10–15 одновременных потоков следующий шаг — замена TLS-стека `reqwest` на `wreq` (BoringSSL с профилем Chrome JA4/H2), если ЕИС усилит TLS-фингерпринтинг.

## 4. Безопасные лимиты нагрузки (калибровка)

- **Текущий конфиг (`config/platforms/eis.php`):** `10 req/min` на 1 RU IP (`route_origin_budget` и `egress_origin_budget`), `max_inflight = 1`, `origin_budget = 50 req/min` и `max_inflight = 5`.
- **При расширении пула (напр. 7 живых VDS: 6 Sprintbox + `vds-vintera`):** `origin_budget` можно поднимать пропорционально (`N × 10 req/min`, `max_inflight: N`), сохраняя пер-IP лимит `10 req/min`.
- **Рабочий коридор (после проверки на канареечном IP):** `20–35 req/min` на 1 RU IP для лёгких запросов метаданных; для тяжёлых смет `filestore` — не более `1–2` одновременных скачиваний на IP.
- **Реакция на `429` или сброс JWT:** экспоненциальная пауза (`60 с → 5 мин → 15 мин`) для конкретного маршрута/IP, а не ротация IP.
