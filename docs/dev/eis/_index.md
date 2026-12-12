---
audience: dev
type: explanation
status: living
---

# ЕИС (`zakupki.gov.ru`): внутренняя кухня

> После выделения пакетов сверяйте команды, драйверы и состояние станции с [проверкой BrowseHub от 12 декабря](../audits/2026-12-12/browser.md). Упоминания встроенного desktop-worker и его флагов ниже относятся к прежней поставке.

Раздел описывает техническое устройство Единой информационной системы в сфере закупок (`zakupki.gov.ru`) с точки зрения инженерной интеграции Agelto: как устроен сетевой и защитный периметр портала, какие каналы данных и эндпоинты реально работают в 2025–2026 годах, какие прокси-маршруты проходят до ЕИС, как работает браузерный контур с RAM Session-Broker и какие «грабли» уже выявлены на практике.

## Сквозная карта взаимодействия

```mermaid
flowchart LR
    subgraph Agelto["Agelto (Laravel + Proxyma — Per-Platform Transport Hub)"]
        LST["EisListingSource\nCSV / RSS"]
        DET["EisDetailSource + Status\nHTML (4 вкладки) / viewXml.html"]
        DOC["Document Download\nfilestore (до 256 МиБ)"]
        Q[("prc_desktop_download_tasks\ntask_kind: listing_csv | detail_part | document")]
        PM["Proxyma\nпрямой HTTP / API для др. площадок"]
        LST -->|"EIS_LISTING_TRANSPORT=desktop_browser"| Q
        DET -->|"EIS_DETAIL_TRANSPORT=desktop_browser"| Q
        DOC --> Q
        LST -. "http (резерв / др. площадки)" .-> PM
        DET -. "http (резерв / др. площадки)" .-> PM
    end

    subgraph Worker["Рабочая станция (agelto-desktop-worker)"]
        SB["RAM Session-Broker\nreqwest + CA Минцифры\n(auto / broker_only / browser_only)"]
        YB["Реальный Яндекс Браузер + MV3 v1.2.2\n(PoW Anubis + fallback + cookie sync)"]
        Q <--> SB
        SB <-->|"cookie sync / fallback"| YB
    end

    subgraph Egress["Выходные каналы в РФ"]
        VDS["Multi-ASN RU VDS\n(ASSIGNED PA, IPv4-only)"]
        MOB["Резерв: RU 4G / корп. ISP\n(whitelist zakupki.gov.ru)"]
    end

    subgraph Perimeter["Периметр ЕИС (AS12389 Ростелеком)"]
        NET["Сетевой фильтр\n(гео / ASN / LEGACY DROP)"]
        TLS["TLS НУЦ Минцифры\n(RSA Root + Sub CA 2022/2024)"]
        ANU["Techaro Anubis\n(PoW fast d=5, JWT на X-Real-IP)"]
        VAR["Varnish Cache + NGENIX WAF\n(429, 0-байт cold cache)"]
        NET --> TLS --> ANU --> VAR
    end

    subgraph Origin["Сервисы ЕИС"]
        SSR["Публичный SSR\nCSV / RSS / HTML / viewXml.html"]
        FS["Filestore\nвложения и сметы до 256 МиБ"]
        SODI["СОДИ SOAP\nint.zakupki.gov.ru/getDocsIP"]
    end

    SB --> VDS
    YB --> VDS
    PM --> VDS
    VDS --> NET
    SB -. резерв .-> MOB -.-> NET
    VAR --> SSR
    VAR --> FS
```

## Фактическая готовность контуров при активном Anubis (на 09.12.2026)

Транспорт настраивается **независимо для каждой площадки** (единый хаб маршрутизации: браузерный контур / серверный HTTP через прокси / в будущем официальный API площадки). Для ЕИС весь боевой сбор переведён на браузерный контур + RAM Session-Broker:

| Контур сбора | Текущий транспорт в коде | Проходит Anubis `d=5` с RU VDS? | Примечание |
| :--- | :--- | :--- | :--- |
| **Листинг CSV** (`EisListingSource`) | `desktop_browser` (`prc_desktop_download_tasks`, `task_kind = 'listing_csv'`) или `http` | **Да** (`EIS_LISTING_TRANSPORT=desktop_browser`) | В локальном `.env` включён `desktop_browser`; работает через RAM Session-Broker с авто-fallback в MV3 |
| **Карточки и статусы** (`EisDetailSource`, `StatusSource`) | `desktop_browser` (`prc_desktop_download_tasks`, `task_kind = 'detail_part'`) или `http` | **Да** (`EIS_DETAIL_TRANSPORT=desktop_browser`) | Все 4 HTML-вкладки, `viewXml.html`, контрольное перечитывание и `StatusSource::refresh()`; валидный HTML пропускается (`allow_html=true`), Anubis и страницы техработ отсекаются |
| **Документы / сметы** (`filestore`) | `prc_desktop_download_tasks` (`task_kind = 'document'`) → `Session-Broker` (`auto`) + MV3 | **Да** | Потоковая загрузка до 256 МиБ с контролем SHA-256 и 8 KiB Anubis guard |
| **Справочник ОКПД2** (`Okpd2NodeSynchronizer`) | Серверный HTTP (`PlatformOutbound`) | **Нет при активном Anubis** | Редкая разовая синхронизация дерева ОКПД2 (не участвует в ежедневном сборе закупок) |

## Ключевые вехи инфраструктуры ЕИС (2025–2026)

| Дата | Изменение на стороне ЕИС | Последствия для Agelto |
| :--- | :--- | :--- |
| **1 января 2025** | Отключён анонимный `ftp.zakupki.gov.ru` и `getDocsLE2` | Массовая выгрузка перешла в авторизованный SOAP СОДИ (`getDocsIP`/`getDocsLE`) или в веб-контур |
| **Март 2026** | Закрыты раздельные домены `int44.*` / `int223.*` СОДИ | Единая точка SOAP — `https://int.zakupki.gov.ru/eis-integration/services/getDocsIP` |
| **4 июля 2026** | Перевод публичного `zakupki.gov.ru` на TLS-сертификаты **НУЦ Минцифры** | HTTP-клиенты обязаны подключать RSA-бандл `docker/php/certs/russian-trusted-ca.pem` (`SourceTlsTrust`); в Яндекс Браузер корни уже встроены |
| **4 декабря 2026** | Включена автоматическая проверка запросов **Techaro Anubis** | Все публичные пути под `zakupki.gov.ru` требуют однократного PoW-решения и валидной JWT-cookie, привязанной к `X-Real-IP` |

## Главы раздела

1. [Периметр защиты: сеть, TLS, Anubis и Varnish](perimeter-and-anubis.md) — как трафик доходит до ЕИС, почему режутся `LEGACY`-подсети, как устроен PoW Anubis (`difficulty = 5`, куки, `X-Real-IP`) и что такое пустые 0-байтные ответы кэша Varnish.
2. [Каналы данных, браузерный CSV-листинг и переключатели](channels-and-endpoints.md) — СОДИ, публичный SSR, браузерный транспорт CSV (`DesktopBrowserListingTransport`), RSS, XML `viewXml.html`, `filestore`, ограничения коммерческих API и таблица всех переключателей `.env`.
3. [Сеть, прокси и инфраструктура каналов](network-and-proxies.md) — почему зарубежные резидентские прокси отдают `403`, экономика смет 256 МиБ, Multi-ASN RU VDS, риски SIM-ферм, `MTU/MSS` и автоматический чек-лист `scripts/proxy-preflight.py`.
4. [Выбор RU VDS и подинструкции по хостерам](vds-providers-guide.md) — правила отбора VDS, общий конвейер установки прокси и проверенные вживую особенности конкретных площадок (Sprintbox СПб vs МСК, Timeweb, IHOR, кандидаты).
5. [Браузерный контур и Session-Broker](browser-and-session-broker.md) — настройки Яндекс Браузера (факты vs мифы), отключение фонового шума `*.yandex.*`, реализованный RAM-only Session-Broker (`session_broker.rs`), MV3 расширение `v1.2.2` и упаковка `.crx`.
6. [Грабли, диагностика и операционный чек-лист](pitfalls-and-runbook.md) — концентрат всех практических проблем, с которыми уже столкнулись (от `LEGACY`-подсетей и split-VPN UFW до delayed update `.crx`) + пошаговый онбординг новых RU VDS.

## Смежные разделы Agelto

- [Сбор закупок: устройство](../crawling-pipeline.md)
- [Сетевой слой: Proxyma и исходящие вызовы](../network-layer.md)
- [Desktop-воркер и резервное скачивание](../desktop-worker.md)
- [Ранбук локальной репетиции и запуска обхода ЕИС](../runbooks/archive-run.md)
