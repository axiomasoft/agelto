---
audience: dev
type: explanation
status: living
---

# ЕИС (`zakupki.gov.ru`): внутренняя кухня

Раздел описывает техническое устройство Единой информационной системы в сфере закупок (`zakupki.gov.ru`) с точки зрения интеграции Agelto: сетевой и защитный периметр, рабочие эндпоинты, RU VDS прокси-маршруты, браузерный контур **BrowseHub v1** (`browsehub-worker` + RAM Session-Broker) и практические «грабли».

## Сквозная карта взаимодействия

```mermaid
flowchart LR
    subgraph PC["ProcessCore (Agelto + Proxyma)"]
        LST["EisListingSource\nCSV / RSS"]
        DET["EisDetailSource + Status\nHTML (4 вкладки) / viewXml.html"]
        DOC["Document Download\nfilestore (до 256 МиБ)"]
        Q[("bh_tasks + bh_profile_bindings\nnamespace=eis · /api/browsehub/v1")]
        PM["Proxyma\nHTTP / API для др. площадок"]
        LST -->|"EIS_LISTING_TRANSPORT=desktop_browser"| Q
        DET -->|"EIS_DETAIL_TRANSPORT=desktop_browser"| Q
        DOC --> Q
        LST -. "http (резерв)" .-> PM
        DET -. "http (резерв)" .-> PM
    end

    subgraph BH["BrowseHub (browsehub-worker)"]
        SB["RAM Session-Broker\nreqwest + BROWSEHUB_TRUSTED_CA_PEM\n(auto / broker_only / browser_only)"]
        YB["Яндекс Браузер + MV3\n(browsehub-extension.json,\norg.axiomasoft.browsehub)"]
        Q <--> SB
        SB <-->|"cookie sync / fallback"| YB
    end

    subgraph VDS["RU VDS SOCKS5 (Multi-ASN)"]
        POOL["vds-sprintbox* / vds-vintera\n(ASSIGNED PA, IPv4-only)"]
    end

    subgraph EIS["Периметр и сервисы ЕИС"]
        PER["Ростелеком + TLS НУЦ Минцифры\n+ antibot/PoW + Varnish/WAF"]
        ORIG["SSR (CSV / HTML / viewXml) + Filestore"]
        PER --> ORIG
    end

    SB --> POOL
    YB --> POOL
    PM --> POOL
    POOL --> PER
```

## Фактическая готовность контуров при активной защите ЕИС

Транспорт настраивается независимо для каждой площадки. Для ЕИС весь боевой сбор переведён на браузерный контур **BrowseHub v1** + RAM Session-Broker (в работе профили `vds-sprintbox`, `vds-sprintbox-2..6`, `vds-vintera` на станции `ws-local` с `namespace=eis`):

| Контур сбора | Текущий транспорт в коде | Работает с RU VDS? | Примечание |
| :--- | :--- | :--- | :--- |
| **Листинг CSV** (`EisListingSource`) | `desktop_browser` (`bh_tasks`, `task_kind = 'listing_csv'`) или `http` | **Да** (`EIS_LISTING_TRANSPORT=desktop_browser`) | В локальном `.env` включён `desktop_browser`; работает через RAM Session-Broker с авто-fallback в MV3 |
| **Карточки и статусы** (`EisDetailSource`, `StatusSource`) | `desktop_browser` (`bh_tasks`, `task_kind = 'detail_part'`) или `http` | **Да** (`EIS_DETAIL_TRANSPORT=desktop_browser`) | Все 4 HTML-вкладки, `viewXml.html`, контрольное перечитывание и `StatusSource::refresh()`; валидный HTML пропускается (`allow_html=true`), challenge и страницы техработ отсекаются |
| **Документы / сметы** (`filestore`) | `bh_tasks` (`task_kind = 'document'`) → `Session-Broker` (`auto`) + MV3 | **Да** | Потоковая загрузка до 256 МиБ с контролем SHA-256 и проверкой первых 8 KiB на challenge |
| **Справочник ОКПД2** (`Okpd2NodeSynchronizer`) | Серверный HTTP (`PlatformOutbound`) | **Нет при активной защите** | Редкая разовая синхронизация дерева ОКПД2 (не участвует в ежедневном сборе закупок) |

## Ключевые вехи инфраструктуры ЕИС (2025–2026)

| Дата | Изменение на стороне ЕИС | Последствия для Agelto |
| :--- | :--- | :--- |
| **1 января 2025** | Отключён анонимный `ftp.zakupki.gov.ru` и `getDocsLE2` | Массовая выгрузка перешла в авторизованный SOAP СОДИ (`getDocsIP`/`getDocsLE`) или в веб-контур |
| **Март 2026** | Закрыты раздельные домены `int44.*` / `int223.*` СОДИ | Единая точка SOAP — `https://int.zakupki.gov.ru/eis-integration/services/getDocsIP` |
| **4 июля 2026** | Перевод публичного `zakupki.gov.ru` на TLS-сертификаты **НУЦ Минцифры** | HTTP-клиенты подключают бандл `docker/php/certs/russian-trusted-ca.pem` (`SourceTlsTrust` / `BROWSEHUB_TRUSTED_CA_PEM`); в Яндекс Браузере корни встроены |
| **4 декабря 2026** | Включена автоматическая PoW-проверка запросов | Все публичные пути под `zakupki.gov.ru` требуют PoW-решения и JWT-cookie, привязанной к `X-Real-IP` |

## Главы раздела

1. [Периметр защиты: сеть, TLS, PoW и Varnish](perimeter-and-anubis.md) — фильтрация `LEGACY`-подсетей, устройство PoW (`difficulty = 5`, куки, `X-Real-IP`) и 0-байтные ответы кэша Varnish.
2. [Каналы данных, браузерный CSV-листинг и переключатели](channels-and-endpoints.md) — СОДИ, публичный SSR, браузерный транспорт (`DesktopBrowserListingTransport`), RSS, `viewXml.html`, `filestore` и переключатели `.env`.
3. [Сеть, прокси и инфраструктура каналов](network-and-proxies.md) — блокировки зарубежных резидентских прокси, экономика смет 256 МиБ, Multi-ASN RU VDS, `MTU/MSS` и `scripts/proxy-preflight.py`.
4. [Выбор RU VDS и подинструкции по хостерам](vds-providers-guide.md) — отбор VDS, конвейер установки 3proxy и проверенные площадки (Sprintbox СПб vs МСК, Timeweb, IHOR).
5. [Браузерный контур и Session-Broker](browser-and-session-broker.md) — настройки Яндекс Браузера, RAM Session-Broker (`browsehub-worker`), MV3-расширение и упаковка `.crx`.
6. [Грабли, диагностика и операционный чек-лист](pitfalls-and-runbook.md) — практические инциденты и пошаговый онбординг RU VDS.

## Смежные разделы Agelto

- [Сбор закупок: устройство](../crawling-pipeline.md)
- [Сетевой слой: Proxyma и исходящие вызовы](../network-layer.md)
- [BrowseHub-воркер и резервное скачивание](../desktop-worker.md)
- [Ранбук локальной репетиции и запуска обхода ЕИС](../runbooks/archive-run.md)
