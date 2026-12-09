---
audience: dev
type: explanation
status: living
---

# ЕИС (`zakupki.gov.ru`): внутренняя кухня

Раздел описывает техническое устройство Единой информационной системы в сфере закупок (`zakupki.gov.ru`) с точки зрения инженерной интеграции Agelto: как устроен сетевой и защитный периметр портала, какие каналы данных и эндпоинты реально работают в 2025–2026 годах, какие прокси-маршруты проходят до ЕИС и как строится устойчивый контур сбора карточек и смет до 256 МиБ.

## Сквозная карта взаимодействия

```mermaid
flowchart LR
    subgraph Agelto["Agelto (Laravel + Proxyma + Desktop Worker)"]
        PC["Process Core\nlisting / detail / download"]
        PM["Proxyma\nмаршруты и бюджеты"]
        DW["Rust agelto-desktop-worker\nлокальный мост + браузер"]
        PC --> PM --> DW
    end

    subgraph Egress["Выходные каналы в РФ"]
        VDS["Multi-ASN RU VDS\n(ASSIGNED PA, IPv4-only)"]
        MOB["Резерв: RU 4G / корп. ISP\n(whitelist zakupki.gov.ru)"]
    end

    subgraph Perimeter["Периметр ЕИС (AS12389 Ростелеком)"]
        NET["Сетевой фильтр\n(гео / ASN / LEGACY DROP)"]
        TLS["TLS НУЦ Минцифры\n(RSA Root + Sub CA 2022/2024)"]
        ANU["Techaro Anubis\n(PoW fast, JWT на X-Real-IP)"]
        VAR["Varnish Cache + NGENIX WAF\n(429, 0-байт cold cache)"]
        NET --> TLS --> ANU --> VAR
    end

    subgraph Origin["Сервисы ЕИС"]
        SSR["Публичный SSR\nCSV / RSS / HTML / viewXml.html"]
        FS["Filestore\nвложения и сметы до 256 МиБ"]
        SODI["СОДИ SOAP\nint.zakupki.gov.ru/getDocsIP"]
    end

    DW --> VDS --> NET
    DW -. резерв .-> MOB -.-> NET
    VAR --> SSR
    VAR --> FS
```

## Ключевые вехи инфраструктуры ЕИС (2025–2026)

| Дата | Изменение на стороне ЕИС | Последствия для Agelto |
| :--- | :--- | :--- |
| **1 января 2025** | Отключён анонимный `ftp.zakupki.gov.ru` и `getDocsLE2` | Массовая выгрузка перешла в авторизованный SOAP СОДИ (`getDocsIP`/`getDocsLE`) или в веб-контур |
| **Март 2026** | Закрыты раздельные домены `int44.*` / `int223.*` СОДИ | Единая точка SOAP — `https://int.zakupki.gov.ru/eis-integration/services/getDocsIP` |
| **4 июля 2026** | Перевод публичного `zakupki.gov.ru` на TLS-сертификаты **НУЦ Минцифры** | HTTP-клиенты обязаны подключать RSA-бандл `docker/php/certs/russian-trusted-ca.pem` (`SourceTlsTrust`); в Яндекс Браузер корни уже встроены |
| **4 декабря 2026** | Включена автоматическая проверка запросов **Techaro Anubis** | Все публичные пути под `zakupki.gov.ru` требуют однократного PoW-решения и валидной JWT-cookie, привязанной к `X-Real-IP` |

## Главы раздела

1. [Периметр защиты: сеть, TLS, Anubis и Varnish](perimeter-and-anubis.md) — как трафик доходит до ЕИС, почему режутся `LEGACY`-подсети, как устроен PoW Anubis (`difficulty = 5`, куки, `X-Real-IP`) и что такое пустые 0-байтные ответы кэша Varnish.
2. [Каналы данных и эндпоинты ЕИС](channels-and-endpoints.md) — СОДИ, публичный SSR, CSV-листинг, RSS, XML-печатная форма `viewXml.html`, JSON организаций 223-ФЗ, файловые хранилища `filestore` и ограничения коммерческих API.
3. [Сеть, прокси и инфраструктура каналов](network-and-proxies.md) — почему зарубежные резидентские прокси отдают `403`, экономика смет 256 МиБ, Multi-ASN RU VDS, риски SIM-ферм, `MTU/MSS` и автоматический чек-лист `scripts/proxy-preflight.py`.
4. [Браузерный контур и Session-Broker](browser-and-session-broker.md) — настройки Яндекс Браузера (факты vs мифы), отключение фонового шума `*.yandex.*`, разделение генерации JWT-сессий и потокового скачивания (`wreq`).

## Смежные разделы Agelto

- [Сбор закупок: устройство](../crawling-pipeline.md)
- [Сетевой слой: Proxyma и исходящие вызовы](../network-layer.md)
- [Desktop-воркер и резервное скачивание](../desktop-worker.md)
- [Ранбук локальной репетиции и запуска обхода ЕИС](../runbooks/archive-run.md)
