# ЕИС · Полевой аудит H0 для H1b.2

Операторский сбор 21.12.2026 в открытой сессии Яндекс Браузера. База сравнения `47442bb33`. Сохранены пять примеров, 15 HTML и один XML. Статус H0 остаётся `PLAN_GAP`. Матрица описывает конкретные редакции, отсутствие поля в них не доказывает его отсутствие во всём реестре.

## Маршруты

Базовый адрес `https://zakupki.gov.ru`. В шаблонах N означает номер извещения, R — реестровый номер контракта, G — GUID извещения данной редакции, L — GUID лота. Номера хранятся строками.

| Каталог | HTML | Печатная форма |
|---|---|---|
| fz44-single | `/epz/order/notice/ea20/view/{common-info,documents}.html?regNumber=N` | `/epz/order/notice/printForm/viewXml.html?regNumber=N` → viewXml.xml |
| fz223 | `/epz/order/notice/notice223/common-info.html?regNumber=N`, `/epz/order/notice/notice223/{lot-list,documents}.html?purchaseNoticeNumber=N&noticeGuid=G` | `/epz/order/notice/notice223/printForm/view.html?purchaseNoticeGuid=G&purchaseNoticeNumber=N` открылась как HTML. Ссылка `rejection/printForm/viewXml.html` в документах относится к отмене. XML/JSON самого извещения не обнаружен |
| pp615 | `/epz/order/notice/ea615/view/{common-info,documents}.html?regNumber=N` | XML не исследован |
| contract-registry | `/epz/contract/contractCard/{common-info,process-info}.html?reestrNumber=R` | `/epz/contract/printForm/view.html?contractReestrNumber=R` открылась как HTML. Ссылка на XML в изученных вкладках не найдена |
| multi-lot | Те же маршруты notice223 плюс `/epz/order/notice/notice223/lot/lot-info.html?lotGuid=L&purchaseNoticeGuid=G&purchaseNoticeNumber=N` | XML не исследован |

## Что подтверждено

| Образец и закон | HTML карточки | Стороны и связь | Лоты, позиции и документы |
|---|---|---|---|
| fz44-single · 44-ФЗ · 0338200008726000058 | Определение поставщика завершено. НМЦК 12 538 211,84 ₽. Предмет, способ, начало и окончание подачи заявок, ИКЗ | Размещающая организация, регион текстом. ИНН/КПП также есть в платёжном блоке. Поставщик не установлен | Единый предмет без явного номера лота. 12 позиций в XML, ОКПД2 42.11.20.300. Самостоятельных данных КТРУ и характеристик не найдено. 6 ссылок HTML, 5 вложений XML |
| fz223 · 223-ФЗ · 32616684236 | Закупка отменена. В выдаче при сборе была подача заявок. Цена 334 800,04 ₽. Способ, предмет, редакция, даты размещения, подачи заявок и итогов | Организация, ИНН, КПП, ОГРН, адрес. ИКЗ и поставщик не выявлены | Одна ссылка на лот, цена и ОКПД2 в отдельной таблице. 2 ссылки на файлы |
| pp615 · 615-ПП · 200200000022600528 | Подача заявок. Электронный аукцион, предмет капремонта, виды работ, окончание подачи, рассмотрение и аукцион. Цена договора 5 763 299,50 ₽ | Фонд капремонта, ссылка с organizationCode, регион текстом. Отдельных ИНН/КПП, ИКЗ и поставщика не найдено | Явная разбивка на лоты, ОКПД2, КТРУ и характеристики не установлены. 6 ссылок, включая скрытый блок |
| contract-registry · 44-ФЗ · 3520100223026000009 | Исполнение. Цена контракта 4 698,96 ₽. Номер договора, даты заключения, начала и окончания исполнения, идентификатор этапа | Заказчик и поставщик с ИНН/КПП. ИКЗ 263520100223052010100100120015811244 и позиция плана-графика. Закупка у единственного поставщика. Связь с другими образцами не установлена | Суммы исполнения и оплаты по этапу, колонка подтверждающих документов. Состав позиций, ОКПД2, КТРУ, акты и допсоглашения не проверены |
| multi-lot · 223-ФЗ · 32616696425 | Работа комиссии. Предмет, редакция, сроки. Цены в списке лотов | Организация, ИНН/КПП, ОГРН и адрес. ИКЗ и поставщик не выявлены | Лоты 1, 2, 3 с ценами 228 200,00 / 3 686 320,00 / 2 025 558,00 ₽. ОКПД2 08.93.10.115 встречается во всех трёх. На отдельных страницах есть позиции, единицы и объёмы. 6 ссылок на уровне извещения |

В этих образцах не подтверждены явные поля `registry` и `region_code`. Не выводить регион из произвольного ИНН. Для 223-ФЗ отдельные данные КТРУ и характеристики не установлены. Для всех вкладок документов привязка файлов к отдельному лоту не доказана. В multi-lot у шести ссылок разные uid, в документах нет lotGuid, на трёх страницах лотов нет ссылок на скачивание. Упоминание лотов в общем предмете закупки не устанавливает область действия файла.

## Селекторы HTML

Перед сравнением заголовков нормализовать пробелы, в том числе неразрывные. В следующих XPath вместо X подставлять точную подпись. Читать текст со всеми потомками.

- S(X) для ea20, ea615 и контракта — `//span[@class="section__title" and normalize-space(.)="X"]/following-sibling::span[1]`.
- C(X) для notice223 — `//div[@class="common-text__title" and normalize-space(.)="X"]/following-sibling::div[1]`.
- В ea20, ea615 и контракте номер, статус и цена — `.cardMainInfo__purchaseLink`, `.cardMainInfo__state`, `.cardMainInfo__content.cost`. Для notice223 закон и способ — `.registry-entry__header-top__title`, номер — `.registry-entry__header-mid__number`, статус — `.registry-entry__header-mid__title`. В fz223 сумма есть в `.price-block__value`, для многолотового примера читать цены строк.
- В documents искать `a[href*="/filestore/public/1.0/download/"]`, сохранять href, uid, текст и title при наличии. Для ea20 и ea615 контейнер `.attachment`, ссылка `.section__value a[href]`, учитывать `.closedFilesDocs`. Для notice223 блок `.card-attachments__block` и подписи `.attachment__text`. Не принимать ссылки подписей и печатных форм за вложения.

| Вкладка | Извлечение |
|---|---|
| ea20 common-info | S(Наименование объекта закупки), S(Идентификационный код закупки (ИКЗ)), S(Организация, осуществляющая размещение), S(Регион), S(Дата и время начала срока подачи заявок), S(Дата и время окончания срока подачи заявок). `//table[.//th[normalize-space(.)="Код позиции"]]//tr[td]/td[2]` — код позиции. `//span[@class="greyText" and normalize-space(.)="ИНН:"]/following-sibling::span[1]` и аналогично КПП относятся к реквизитам счёта |
| notice223 common-info | C(Реестровый номер извещения), C(Способ осуществления закупки), C(Наименование закупки), C(Наименование организации), C(Редакция), C(Дата размещения извещения), C(Дата начала срока подачи заявок), C(Дата подведения итогов). `//div[normalize-space(.)="ИНН"]/following-sibling::div[1]` и аналогично КПП и ОГРН |
| notice223 lot-list | `//tr[td/a[contains(@href,"/lot/lot-info.html")]]`. Внутри строки `td[1]/a/@href` даёт lotGuid, `td[1]/a/text()[1]` номер, далее предмет. `td[3]` цена, `td[4]` ОКПД2, `td[5]` ОКВЭД2. Вложенные таблицы критериев исключить |
| notice223 lot-info | C(Номер лота), C(Наименование предмета договора (лота)), C(Начальная (максимальная) цена договора (цена лота)). `//table[.//th[contains(.,"Классификация по ОКПД2")]]//tr[td]`, столбцы 2, 4, 5 — классификация, единица, объём |
| ea615 common-info | S(Способ определения поставщика (подрядчика, исполнителя, подрядной организации)), S(Предмет электронного аукциона), S(Наименование организации), S(Регион), S(Дата проведения электронного аукциона), S(Начальная (максимальная) цена договора, рублей) |
| contractCard common-info | S(Реестровый номер контракта), S(Статус контракта), S(Идентификационный код закупки (ИКЗ)), S(Полное наименование заказчика), S(ИНН), S(КПП), S(Цена контракта), S(Дата заключения контракта), S(Дата начала исполнения контракта), S(Дата окончания исполнения контракта). Поставщик — `tbody.tableBlock__body td.tableBlock__col_first`, внутри строки `.grey-main-light + span` после подписей ИНН и КПП |
| contractCard process-info | `//tr[td//span[contains(@data-url,"contract-execution-info.html")]]`. В td[2] период и идентификатор, td[3] исполнено, td[4] оплачено, td[5] документы. `.general-chevron-handler[data-url]` содержит ссылку на детализацию |

## XML 44-ФЗ

Корень `epNotificationEF2020`. Ниже пути по локальным именам относительно корня. Для XPath 1.0 каждый шаг с пространством имён выбирать через local-name(), например `//*[local-name()="attachmentInfo"]/*[local-name()="docKindInfo"]/*[local-name()="code"]`.

- `commonInfo/purchaseNumber`, `commonInfo/purchaseObjectInfo`, `commonInfo/placingWay/name`, `commonInfo/publishDTInEIS`. Внутри ИКЗ встречается другой purchaseNumber. Не выбирать произвольный номер по всему дереву.
- `purchaseResponsibleInfo/responsibleOrgInfo` содержит fullName, INN и KPP ответственной организации. Отдельное текущее состояние карточки и победитель не подтверждены.
- В `notificationInfo` сроки — `procedureInfo/collectingInfo/startDT` и `endDT`, общая цена — `contractConditionsInfo/maxPriceInfo/maxPrice`. В `customerRequirementsInfo/customerRequirementInfo/contractConditionsInfo` цена повторяется, ИКЗ лежит в `IKZInfo/purchaseCode`. Не складывать обе цены.
- `notificationInfo/purchaseObjectsInfo/notDrugPurchaseObjectsInfo/purchaseObject/OKPD2/OKPDCode` — код позиции. Код из IKZInfo имеет другую детализацию. Узлы lot и KTRU не найдены.
- `attachmentsInfo/attachmentInfo` содержит fileName, url, docDescription и docKindInfo/code, docKindInfo/name. Например, код MRJ соответствует обоснованию НМЦК. В текущем `EisXmlNoticeParser.php` kind заполняется нормализованным docDescription. Хранить исходный код вида отдельно при сопоставлении. Сверять HTML и XML по uid.

## Границы для H1b.2

В `EisDetailSource.php:93–94` проверяются fz44 и registry:44fz, в `EisPlatformSeeder.php:26` задан fz44. Единый обработчик этих маршрутов не покрывает notice223, ea615 и contractCard.

| Назначение | Основание и ограничения |
|---|---|
| prc_lots | Для 223-ФЗ взять номер извещения, GUID редакции, lotGuid и номер лота из строки. Для 44-ФЗ нет явного lot, пустой lotId не является ключом |
| prc_items | Для 44-ФЗ читать purchaseObject, для 223-ФЗ связывать строки lot-info с родительским lotGuid |
| prc_documents | Хранить принадлежность к извещению, uid и описание. Не создавать три связи на каждый файл без подтверждения |
| prc_bids | Заявки по лотам не исследованы. Потребуется соответствующий протокол |
| prc_awards | Поставщик контракта сам по себе не подтверждает победившую заявку. Нужна явная связь протокола с лотом и контрактом |
| intel_lot_profiles | Разделять три цены и набора позиций. Общий статус комиссии не переносить в исходы лотов |

## Приёмка

Числовой порог команды H0 выполнен. По [карточке](../cards/H0.md), [инвентарю](../context-inventory/H0.json) и [фазе](../phases/00b-hygiene.md) AC-1 и AC-2 остаются открыты. Обследовано 5 из требуемых 12–15 карточек. Использованы каталоги операторского задания. Для покрытия классов инвентаря остаются 44-ФЗ с «Лот №N» в тексте, совместная закупка с долями заказчиков, многопозиционная 44-ФЗ с КТРУ и характеристиками, 223-ФЗ с разными исходами лотов. Требуются проверка связи заявок, протоколов, договоров и документов с лотами, переходов к контрактам, актов, оплат и дополнительных соглашений. Успех проверки количества файлов не заменяет эти наблюдения.

## Файлы и SHA-256

Пути относительно `tests/Fixtures/Platforms/Eis/field-audit/`. Хеши рассчитаны после обезличивания. В HTML удалены комментарии, служебные метаданные токенов, содержимое встроенных скриптов и пустые строки. Контакты заменены, в XML также заменено значение personalAccount. Вложения не скачивались.

```text
76fa667e513dc2c0b2630652baaf566a0dd94853162139d8bb11b42078b8c443  contract-registry/common-info.html
09671e48d268f1544b8cc4749e6f1e1346ed8d986b12e09f2acc8f42e2df2bec  contract-registry/process-info.html
0092b26dda3ee359ab386bb16649048d0ce5917db2fb8f1f139eadb15f4f8b9d  fz223/common-info.html
4f2a712c71ccfb8142ac11d34e609d963ecaa8d8d255e5fc5ea81b444f750ac1  fz223/documents.html
786d6d36a7ff0db301be2bb46c1a8dc300eebfe089079ff59d6611fd45e87b8f  fz223/lot-list.html
07edfe37ea20c501a05bc801bbaaf6616c1daf5db70255171369b40ed1be5d14  fz44-single/common-info.html
f15e1124ca6feaa694e3bc6769b60ce1931f2cecd90b1fc8839e14ea4d76c603  fz44-single/documents.html
8f5853e28c90e3ae5bbd7bdb3b6c2b7ee7eba862ee46a83064e80e1043e543cc  fz44-single/viewXml.xml
1d05332df49b0c5bc4c540541953862adc34c97c729c749bfe14c23c2ecb8603  multi-lot/common-info.html
4c4f18a5714797609541e6820aad152df7616eb18715a6f4f06acf0a821da4db  multi-lot/documents.html
986f9a5c1caba73b5b5bb83ede2250a7a1ebb960b4ce349814c45191e969d44d  multi-lot/lot-1.html
22ab2c93e24e359ce36ac11bebfa6c05ca449c34ac8e14c6b17add428a0a8025  multi-lot/lot-2.html
c14bb318d55c2c8ca0cf3179d29d41f60ceabf1b3bd7bf236f126df572d80c80  multi-lot/lot-3.html
35cc6afd2aabfd12734aefeb00eff637e2c982512a7f635e6e8c5db9147e58c0  multi-lot/lot-list.html
3e8638d7ed7759cd5e65ffe3dc73bbe85f34a3063248e513b35d4afddf0c30a9  pp615/common-info.html
c809eca1e79aa5a9706722f79e39f3528566637a3c92b50e77b95a1c35f9ba84  pp615/documents.html
```
