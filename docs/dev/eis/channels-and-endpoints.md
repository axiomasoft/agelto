---
audience: dev
type: reference
status: living
---

# Каналы данных, браузерный CSV-листинг и переключатели ЕИС

Справочник по всем доступным в 2026 году способам получения реестров, карточек закупок и файлов документации с `zakupki.gov.ru` — с разбором плюсов, ограничений, браузерного транспорта CSV и всех реализованных переключателей в Agelto.

## 1. Официальные интеграционные каналы

### Закрытый публичный FTP (`ftp.zakupki.gov.ru`)
Анонимный FTP (`free / free`) и старый сервис `getDocsLE2` **окончательно отключены с 1 января 2025 года**. Восстановление не планируется.

### Сервис отдачи информации и документов — СОДИ (`getDocsIP` / `getDocsLE`)
Официальная замена FTP на базе SOAP, отдающая ссылки на ZIP-архивы с XML-документами ЕИС.

- **Актуальные шлюзы после миграции марта 2026** (старые `int44.zakupki.gov.ru` и `int223.zakupki.gov.ru` закрыты):
  - `https://int.zakupki.gov.ru/eis-integration/services/getDocsIP` — единый шлюз 44-ФЗ + 223-ФЗ (физлица по токену `individualPerson_token`, поддерживаются обычные браузерные шифры, кроме ГОСТ-операций 44-ФЗ);
  - `https://int44-ttls-cert.zakupki.gov.ru` — выделенный шлюз с двусторонним ГОСТ TLS (юрлица, УКЭП, `stunnel` + КриптоПро CSP).
- **Регистрация:** через портал потребителя машиночитаемых данных `https://zakupki.gov.ru/pmd/auth/welcome` (вход через ЕСИА/УКЭП с обоснованием цели получения данных; токены из обычного ЛК ЕРУЗ для СОДИ не подходят). Запросы принимаются строго с российского IP.
- **Ограничения для SaaS:**
  - В дневные пики фиксируется **ошибка код 13** (глобальный лимит сервиса — 4 000 000 запросов в час от всех пользователей), плюс индивидуальные часовые квоты (подлежат верификации по актуальному Альбому ТФФ при получении токена).
  - Нет сквозного поиска по вложениям, нет выгрузки ПП РФ 615, технические коды статусов по 223-ФЗ.
  - **Главное:** СОДИ отдаёт только XML-метаданные, а сами бинарные файлы смет (до 256 МиБ) всё равно лежат в веб-хранилище `filestore` и на внешних ЭТП — без прямого RU-пула скачивания не обойтись.
- **Роль в Agelto:** опциональный будущий контур ночной сверки полноты реестра (`reconciliation`), не блокирующий основной сбор.

### Портал открытых данных (`opendata.gov.ru` / `/epz/opendata/`)
Содержит агрегированные наборы без прикреплённой документации и с нерегулярным обновлением. Для оперативного мониторинга закупок и анализа смет непригоден.

## 2. Публичный веб-контур `zakupki.gov.ru` (SSR)

Публичный сайт построен полностью на серверном рендеринге (SSR, без SPA). После получения валидной JWT-cookie Anubis на sticky RU IPv4 доступны следующие эндпоинты:

| Стадия Agelto | Эндпоинт ЕИС | Формат | Транспорт в Agelto | Статус и особенности |
| :--- | :--- | :--- | :--- | :--- |
| `listing` (основной) | `/epz/order/orderCsvSettings/download.html` | CSV (`Windows-1251`) | **`desktop_browser`** или `http` | До 500 строк на страницу, до 12 страниц на блок, бинарное дробление по цене. При активном Anubis использовать `EIS_LISTING_TRANSPORT=desktop_browser` |
| `listing` (альтернатива) | `/epz/order/extendedsearch/rss` | XML (RSS) | `http` (или `desktop_browser`) | Переключается `EIS_LISTING_SOURCE_MODE=rss` (`EisRssListingParser`). **Закрыт за Anubis (`d=5`)** (проверено 09.12.2026) |
| `detail` (основной) | `/epz/order/notice/{proc}/view/{common-info\|documents\|event-journal\|supplier-results}.html?regNumber=...` | HTML | **`desktop_browser`** или `http` | 4 вкладки + контрольное перечитывание + `StatusSource::refresh()` (`EisDetailSource`). При `EIS_DETAIL_TRANSPORT=desktop_browser` идёт через `prc_desktop_download_tasks` (`task_kind = 'detail_part'`) |
| `detail` (альтернатива 44-ФЗ) | `/epz/order/notice/printForm/viewXml.html?regNumber=...` | XML (`<ns2:export>`) | **`desktop_browser`** или `http` | Переключается `EIS_DETAIL_SOURCE_MODE=xml_with_html_fallback` / `xml` (`EisXmlNoticeParser`). Также автоматически использует `EIS_DETAIL_TRANSPORT=desktop_browser` |
| Справочник ОКПД2 | `/epz/api/nsi/okpd2/children.html?parentId=...` | JSON / HTML | Серверный HTTP (`Okpd2NodeSynchronizer`) | **Закрыт за Anubis (`d=5`)** |
| Организации 223-ФЗ | `/organization/view223/info.html?agencyId=...` | JSON | — | Готовый JSON карточки заказчика |
| Вложения 44-ФЗ | `/44fz/filestore/public/1.0/download/{priz\|rgk2\|btk\|rpec}/file.html?uid=<32-hex>` | Binary (до 256+ МиБ) | **`prc_desktop_download_tasks`** (`Session-Broker` + MV3) | Требует валидной куки Anubis с того же IP, согласованного `User-Agent` и `Referer` |
| Вложения 223-ФЗ / общие | `/223/purchase/public/download/download.html?id=...` и `/epz/main/public/download/downloadDocument.html?id=...` | Binary | `prc_desktop_download_tasks` | Часть документов 223-ФЗ размещена на внешних ЭТП (`rts-tender.ru`, `roseltorg.ru`, `sberbank-ast.ru`, `223.etp-ets.ru`), где нужен отдельный Cookie Jar |

## 3. Браузерный транспорт листинга и карточек (`DesktopBrowserListingTransport`)

Чтобы первичный листинг (`orderCsvSettings/download.html`), вкладки карточек (`common-info`, `documents`, `event-journal`, `supplier-results`, `viewXml.html`) и обновление статусов проходили через периметр Anubis так же надёжно, как скачивание вложений, в Agelto реализован единый асинхронный браузерный транспорт `App\Services\Procurement\Acquisition\Listing\DesktopBrowserListingTransport` поверх очереди `prc_desktop_download_tasks` (миграции `2026_12_09_100001` и `2026_12_09_100002`, типы задач `listing_csv`, `detail_part` и `document`).

Принцип per-platform маршрутизации: каждая площадка в своей политике сама выбирает транспорт (`desktop_browser`, прямой `http` через прокси или в будущем официальный `api`). Для ЕИС на рабочем стенде оба транспорта (`EIS_LISTING_TRANSPORT` и `EIS_DETAIL_TRANSPORT`) переводятся в `desktop_browser`, полностью исключая прямые серверные HTTP-запросы к `zakupki.gov.ru`.

### Как проходит одна задача (`listing_csv` или `detail_part`)
1. **`EisListingSource::fetch()` / `EisDetailSource::executePlan()`** при `*_transport = desktop_browser` вместо серверного HTTP вызывает `DesktopBrowserListingTransport::fetch(...)`.
2. **Постановка в очередь:** проверяется наличие активного профиля рабочей станции в целевом пуле (`DesktopWorkstationSyncService::hasEligibleDownloadProfile`). Если живого профиля нет — работа откладывается с `NetworkDeferralReason::NoRoute`. Иначе создаётся задача в `prc_desktop_download_tasks` (`task_kind = 'listing_csv'` или `'detail_part'`, `document_id = NULL`), а работа Process Core освобождает воркер с `TransportDeferred(WaitingRemoteJob)`.
3. **Забор и скачивание на рабочей станции (`agelto-desktop-worker`):**
   - `DesktopDownloadController::next()` выдаёт задачу по `claimableRouteProfileContext` с полем `task_kind`.
   - Воркер выставляет флаг `allow_html = (task_kind == "detail_part")` и пробрасывает его в **RAM Session-Broker**, локальный loopback **`ingest`** и **MV3 `offscreen.js` (`v1.2.2`)**: для `detail_part` валидный HTML карточки пропускается, а страницы `#anubis_challenge` и техработ отсекаются как и раньше.
   - В режиме `AGELTO_SESSION_BROKER_MODE=auto` задача скачивается напрямую через RAM Session-Broker без открытия вкладки, а при отсутствии сессии или Anubis автоматически уходит в fallback на MV3-браузер.
4. **Проверка и пробуждение Process Core (`DesktopDownloadController::upload()`):**
   - Сервер проверяет потоковый `SHA-256`, `max_bytes`, запрещает пустой файл (`empty_payload`), бинарные `\0` для текстовых задач и страницы Anubis/техработ (при `task_kind = 'detail_part'` валидный HTML/XML разрешён). Сохраняет `charset` из `X-Http-Content-Type`, пишет blob в `BlobStore` и будит `prc_process_work` через `markUploadedAndWakeWork()`.
5. **Потребление и многовкладочные карточки (`detail_part`):**
   - Для `detail_part` после успешного чтения и декодирования blob задача переводится в статус `consumed` (`markTaskConsumed`), освобождая слот `work_id` в уникальном индексе — благодаря этому `DetailHandler` последовательно скачивает все 4 вкладки карточки и контрольное перечитывание `common-info` на одном `work_id` без гонок.
   - При Varnish 0-byte, WAF/Anubis или ошибке парсинга вызывается `desktopTransport->reject()` (переводит задачу из `uploaded`/`consumed` в `failed`), и следующая попытка ставит новую задачу (до лимита `max_attempts`).

## 4. Сводка всех переключателей ЕИС (`.env` / `config/platforms/eis.php`)

| Переменная окружения | Значения | Дефолт в коде | Рекомендация при Anubis | Назначение |
| :--- | :--- | :--- | :--- | :--- |
| `EIS_LISTING_TRANSPORT` | `http` \| `desktop_browser` | `http` | **`desktop_browser`** | Транспорт первичного листинга (браузер/брокер vs серверный HTTP) |
| `EIS_DETAIL_TRANSPORT` | `http` \| `desktop_browser` | `http` | **`desktop_browser`** | Транспорт карточек (4 HTML-вкладки, `viewXml.html`, контрольный проход и `StatusSource::refresh()`) |
| `EIS_LISTING_DESKTOP_ROUTE_PROFILE` | ключ пула Proxyma | `stage_route_profiles.listing` | `eis.audit` (или `eis-listing`) | Пул маршрутов станции для `listing_csv` |
| `EIS_DETAIL_DESKTOP_ROUTE_PROFILE` | ключ пула Proxyma | наследует `listing_desktop` → `eis-detail` | `eis.audit` (или `eis-detail`) | Пул маршрутов станции для `detail_part` |
| `EIS_LISTING_DESKTOP_POLL_DEFER_SECONDS` / `EIS_DETAIL_DESKTOP_POLL_DEFER_SECONDS` | `5..300` | `30` | `30` | Интервал отсрочки `prc_process_work` в ожидании загрузки воркером |
| `EIS_LISTING_DESKTOP_MAX_ATTEMPTS` / `EIS_DETAIL_DESKTOP_MAX_ATTEMPTS` | `1..10` | `3` | `3` | Максимум неудавшихся desktop-задач на одну работу/вкладку перед `PolicyReview` |
| `EIS_LISTING_DESKTOP_ALLOW_DIRECT` / `EIS_DETAIL_DESKTOP_ALLOW_DIRECT` | `true` \| `false` | `false` | `false` | Разрешать ли профили без прокси (только для отладки) |
| `EIS_LISTING_SOURCE_MODE` | `csv` \| `rss` | `csv` | `csv` | Формат первичного листинга: табличный CSV (до 500/блок) или запасной RSS-фид |
| `EIS_DETAIL_SOURCE_MODE` | `html` \| `xml_with_html_fallback` \| `xml` | `html` | `html` (или `xml_with_html_fallback`) | Источник карточки 44-ФЗ: 4 HTML-вкладки или печатная XML-форма `viewXml.html` |
| `EIS_VARNISH_EMPTY_RETRY_SECONDS` | `1..60` | `4` | `4` | Пауза перед повтором при 0-байтном `HTTP 200` от холодного кэша Varnish |
| `AGELTO_SESSION_BROKER_MODE` *(env демона)* | `auto` \| `broker_only` \| `browser_only` | `auto` | **`auto`** | Режим `agelto-desktop-worker`: прямой HTTP с RAM-куками + авто-fallback в браузер (`auto`), только брокер или только браузер |

## 5. Важные ловушки данных ЕИС

1. **Рамочные многолетние контракты в HTML `common-info.html`:** на закупках с неопределённым объёмом толерантный HTML-парсер может захватить «Максимальное значение цены договора» вместо НМЦК конкретной позиции. Переключение на `viewXml.html` + строгая валидация цен закрывают этот риск.
2. **Три идентификатора одного заказчика:** в разных разделах ЕИС одно юрлицо проходит под `ИНН` (10/12 цифр), внутренним `organizationId` (5–8 цифр) и 11-значным `organizationCode` (например, `01795000003`). При связывании контрактов и закупок необходима таблица алиасов по всем трём ключам.

## 6. Коммерческие API-агрегаторы (почему не база для SaaS)

| Сервис | Главные ограничения для SaaS-платформы смет |
| :--- | :--- |
| **Контур.Закупки API** | П. 3.4 лицензионного договора запрещает передачу данных третьим лицам без отдельного согласия; жёсткие суточные лимиты (≤10 тыс. торгов/сутки на шаблон) |
| **ZAKUPKI.API (ДаМИА)** | Малые годовые квоты (30 тыс. извещений/год на тарифе КОРП); на документы отдаёт прямые ссылки первоисточника (скачивать сметы всё равно нужно самим) |
| **Seldon.API** | Ограничения на сублицензирование в публичном SaaS (нужен индивидуальный OEM-контракт), выгрузка документации — отдельная лицензия |
| **TenderGuru API** | На 50 потоках стоит ~60 тыс. ₽/мес (общий TCO ~88 тыс. ₽/мес — более чем вдвое дороже собственного Multi-ASN RU VDS пула), при этом лимит 256 МиБ и лаг требуют отдельной проверки |
| **ГосПлан API** | Полезен как эталон нормализации и open-source утилита `dars` для справочников НСИ, но без публичного enterprise-SLA и собственного хостинга смет |

Прямой автоматизированный сбор открытых реестров ЕИС в бережном темпе опирается на ст. 4 и ст. 7 № 44-ФЗ, ст. 5 № 223-ФЗ, ст. 5 и ст. 7 № 149-ФЗ и п. 11 ч. 1 ст. 6 № 152-ФЗ.
