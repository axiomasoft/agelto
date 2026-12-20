# Трек H. Гигиена данных и структурированный приём (параллельно 01–04, до 07)

[Старт и порядок](../README.md) · [Журнал выполнения](../06-delivery.md) · [Исполнение и супервизор](../EXECUTION.md) · [Срез 20.12.2026](../01-evidence.md)

**Зачем отдельный трек.** Принцип системы — **100% учёт без молчаливых потерь (Zero Silent Loss)**: ни один документ не должен выпадать из анализа из-за ошибки конвертера/архиватора или незарегистрированного формата (допустим только явный осознанный `classified_skip` для подписей/памяток/пустых файлов, видимый в покрытии пакета). Аудит dev-БД и парсеров от 20.12.2026 показал три системные потери, которые нельзя компенсировать промптами LLM: (1) история версий/состава файлов не накапливается (`docs_with_multi_ver = 0`), (2) **24,8%** скачанных файлов (`8 376 / 33 749`) падают в `unprocessable` из-за 4 пробелов `prepare`, (3) `CommonInfoParser` / `EisXmlNoticeParser` / `EisDetailStoreRepository` отбрасывают уже разобранный `ikz` и ~15 существующих колонок `prc_eis_details`. Трек идёт **параллельно** фазам 01–04 по единому 18-шаговому DAG ([tasks.json](../tasks.json)) и закрывает основные потери до пилота 07.

**Единый строгий порядок трека H (синхронизировано с `tasks.json` и `EXECUTION.md`):**
- **Волна 4:** `H2b` (фикс `LibreOffice Signal 11` для `.doc`) + `H0` (полевое исследование ЕИС: лоты/совместные/223-ФЗ/КТРУ через штатный BrowseHub или фикстуры) — после `S0`.
- **Волна 5:** `H2a` (не-сметный `xml` + 141B `json`) + `H2c` (`unar /tmp` для `.rar` + `partN.rar`) — обе строго после merge `H2b` в `pi/integration` (`integrationAfter: ["H2b"]`), с непересекающимися `writeSet`.
- **Волна 6:** `H3-min` (`intel_package_membership_events`, **Рубеж `astra_r6a`**) — строго после `I0`, занимает migration lane Волны 6.
- **Волна 8:** `H1a` (доказанные потери парсеров ЕИС, **Рубеж `astra_r6b`**) — строго после `H3-min`.
- **Волна 9:** `H1b` (лоты `prc_lots` + миграция `intel_lot_profiles` + совместные закупки + КТРУ, **Рубеж `astra_r6c`**) — строго после `H0`, `H1a` и `I0`, занимает migration lane Волны 9.

## H0 · Полевое исследование ЕИС: лоты, совместные закупки, 223-ФЗ, КТРУ и правила краулинга (Волна 4)

- **Исполнитель:** Helium (`high`) · **Ревью:** `auto_gate` (проверка полноты матрицы и обезличенных фикстур).
- **Вход:** `S0`.
- **Цель:** обследовать 12–15 реальных карточек ЕИС (HTML-вкладки + `printForm/viewXml.html`) разных типов, чтобы выявить **все реальные схемы хранения лотов, совместных закупок, позиций КТРУ, документов и связей с контрактами** и выдать готовую спецификацию правил краулинга для `H1b` (`agelto.prc_lots` + `intel.intel_lot_profiles`).
- **Канал доступа (ОБЯЗАТЕЛЬНО):** прямой headless-опрос `zakupki.gov.ru` закрыт antibot/challenge; обход или решение challenge запрещены. Съём выполняется **только** через штатную открытую пользовательскую сессию / BrowseHub (или по сохранённым из неё HTML/XML-файлам), без `profile-open`, без скачивания бинарных вложений и без ПДн в артефактах.
- **Обязательная выборка из 5 классов (вкл. кандидатов из dev-БД 2025 г.):**
  1. **44-ФЗ с «Лот №N» в названии/документах** (в dev-БД найдено `1 874` закупок и `112` закупок с лотами в файлах; готовые кандидаты: `0373200017525000126`, `0848600005325000009`, `0372100009925000003`, `0373200640125000014`, серия `0174500001125001259..1261`) — отличить явный `<lot>` в XML/HTML от серии отдельных `regNumber` и от «виртуальных лотов» внутри ТЗ.
  2. **44-ФЗ совместная закупка** (несколько заказчиков в одном извещении) — как хранятся доли НМЦК, таблицы объёмов по каждому заказчику, привязка протоколов и N раздельных контрактов.
  3. **44-ФЗ многопозиционная закупка с КТРУ** (кандидаты: `0173200001425000035`, `0507300000125000006` + 2–3 свежие товарные закупки с КТРУ) — структура таблицы характеристик КТРУ (min/max/единица/обязательность), этапов, сроков, обеспечений, нацрежима (ПП № 1875) и аванса в HTML и `viewXml.html`.
  4. **223-ФЗ многолотовая закупка (2+ лотов с разными статусами/исходами)** — вкладка «Сведения о лотах», XML 223-ФЗ, `lot_guid`/`lot_number`, привязка позиций, документов, протоколов, заявок и договоров к конкретному лоту, случай «один лот состоялся, второй отменён».
  5. **615-ПП и Реестр контрактов** — переходы из извещения в 1 или N контрактов (`contract_registry_number`), поставщик (ИНН/КПП/ОГРН), спецификация контракта, допсоглашения, акты приёмки (УПД/КС-2: постатейные vs только сумма) и оплаты.
- **Выходной артефакт:**
  - `backlog/plans/procurement-intelligence/evidence/eis-lots-and-fields-audit.md` — матрица `режим (44-ФЗ/223-ФЗ/615-ПП) × тип лотовости × вкладка/XML × селектор/XPath × отображение в prc_lots / prc_items / prc_bids / prc_awards / prc_documents / intel_lot_profiles × крайние комбинации`;
  - комплект обезличенных HTML/XML-фикстур в `tests/Fixtures/Platforms/Eis/field-audit/` для прямого использования в тестах `H1b`.

## H2b · Починка `LibreOffice Signal 11` для `.doc` (`2 700` `conversion_failed`, Волна 4)

- **Исполнитель:** Neon (`medium`) · **Ревью:** `auto_gate`.
- **Вход:** `S0`.
- **Задача:** все `2 700 / 2 700` провалов `.doc` в dev-БД (47% обработанных закупок) вызваны одной причиной: `LibreOffice-конвертация провалилась: Fatal exception: Signal 11` в `horizon-prepare` (профиль `HOME`/права `/tmp`/env `soffice` в контейнере). Воспроизвести в изолированном стенде, исправить запуск `soffice` в `WordStrategy` / `WordPrepareStrategy` / `LibreOfficeConverter` / `libreoffice_export.py` (без ослабления sandbox-ограничений) и дополнительно проверить случаи RTF/HTML под расширением `.doc`.
- **Проверка (L0 через `rig-gate.sh`):** новый `tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php` на реальном инструменте `soffice` + регрессии `LibreOfficeConverterTest.php`, `PrepareSandboxTest.php`, `DirectorySizeGuardTest.php`.

## H2a · Развязка не-сметного `xml` и диагностика 141-байтных `.json` ответов ЕИС (Волна 5)

- **Исполнитель:** Helium (`medium`) · **Ревью:** `auto_gate`.
- **Вход:** `S0`, `integrationAfter: ["H2b"]`.
- **Задача:**
  - устранить потерю `393`+`23` реальных `.xml` (3 КБ–13 МБ) в [DocumentFormatRegistry](../../../../app/Services/Procurement/Prepare/DocumentFormatRegistry.php): маршрутизировать `xml` по корневому элементу / namespace — сметные форматы (`.gge`, `.gsfx`, сметный XML) остаются в `NativeEstimateStrategy` (`structured_xml`), а не-сметные структурированные XML ЕИС (извещения, ООЗ, протоколы, контракты) переводятся в безопасное текстовое/структурированное представление;
  - проверить содержимое типового 121–141-байтного `application/json` ответа (`2 444` файла): если это отказ/ошибка `filestore` ЕИС, детектировать её на этапе `DownloadHandler` (как отказ/повтор, не сохраняя JSON-ошибку как `DocumentVersion`).
- **Предохранитель:** никаких прямых SQL `UPDATE`; переобработка документов в dev запускается пачками строго через штатный `process:control` (`retry-failed-item`) после прогона тестов на изолированном стенде и проверки `DocumentBackpressure`.
- **Проверка (L0 через `rig-gate.sh`):** новый `tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php` + регрессии `DocumentFormatContractTest.php`, `GsfxStrategyTest.php`, `DownloadHandlerTest.php`, `DirectorySizeGuardTest.php`.

## H2c · Починка `unar` (`/tmp` Permission denied) для `.rar` (`1 396` `archive_unsupported`) и многотомные архивы (Волна 5)

- **Исполнитель:** Neon (`high`) · **Ревью:** `auto_gate`.
- **Вход:** `S0`, `integrationAfter: ["H2b"]`.
- **Задача:** все `1 396 / 1 396` провалов `.rar` в dev-БД (20% обработанных закупок) вызваны одной ошибкой окружения `unar` (`gnustep-base`): `sh: 1: cannot create /tmp/gs.dpkg-architecture.*: Permission denied` (и чтение `/proc/<pid>/cmdline`). Передать изолированный `TMPDIR` / `GNUSTEP_USER_ROOT` в `RarArchiveAdapter` / `ArchiveWorkspaceHelper` / `ArchiveStrategy` (или переключить распаковку RAR/RAR5 на `7z`/корректный sandbox), а также поддержать группировку многотомных архивов (`*.part1.rar`, `*.part2.rar`, `*.z01`) с сохранением жёстких лимитов `config/ai.php` (`max_depth`, `max_files`, `max_total_mb`, `max_entry_mb`, `max_ratio`).
- **Проверка (L0 через `rig-gate.sh`):** новый `tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php` (реальный `unar`/`7z`, многотомный архив полный/неполный, `ZipBomb`, `ArchiveDepthExceeded`) + регрессии `ArchiveStrategyTest.php`, `ArchiveStorageAndRecursionTest.php`, `DirectorySizeGuardTest.php`.

## H3-min · Append-only события членства документов в пакете (`intel_package_membership_events`, Волна 6)

- **Исполнитель:** Neon (`high`) · **Ревью:** **`astra_r6a`** (GPT-6.3 Astra `high`).
- **Вход:** `I0` (занимает migration lane Волны 6).
- **Задача:** создать партиционированную по `epoch_month` таблицу `intel_package_membership_events` в `database/migrations/intel/` (владелец по матрице [S11 §2](../specs/11-intel-storage.md)) и фиксировать неизменяемые события изменения состава документов закупки (`added | removed | hash_changed | restored`) при синхронизации `detail` (`DocumentIndexer` / `DetailFinalizer`) **во внешней БД `agelto_intel`**, чтобы не нагружать основную БД. Потребителей на этом шаге нет — события закладывают доказательную базу для `05.4` (`PackageDiff`) и `as_of`-запросов (`S06`).
- **Предохранитель:** запись идёт вне транзакции `pgsql` и вне критического пути обхода (fail-open): если внешняя БД `agelto_intel` недоступна или запись события упала, синхронизация `detail` не падает, инкрементируется метрика/лог ошибки. Тест использует трейт `RefreshesIntelDatabase`.
- **Проверка (L0 через `rig-gate.sh`):** новый `tests/Feature/Procurement/Acquisition/Details/PackageMembershipEventsTest.php` (добавление, снятие, замена хеша, повтор без изменений, отказ `intel` без срыва `detail`) + `CommonInfoProcessorTest.php` + `DirectorySizeGuardTest.php` → ревью `astra_r6a`.

## H1a · Добор уже доказанных потерь в парсерах ЕИС (`ikz`, `prc_eis_details`, `docDescription`, `region_code`, Волна 8)

- **Исполнитель:** Helium (`high`) · **Ревью:** **`astra_r6b`** (GPT-6.3 Astra `high`).
- **Вход:** `H3-min` (не ждёт `H0`, т.к. все дефекты уже доказаны по коду и локальным фикстурам).
- **Задача:**
  1. Передать полную 36-значную строку `ikz` в `new EisDetailExtension(...)` в `CommonInfoParser` и `EisXmlNoticeParser`.
  2. Расширить `EisDetailExtension` и `EisDetailStoreRepository::write()` на уже существующие колонки `prc_eis_details` (обеспечения заявки/исполнения, сроки исполнения, нацрежим, преимущества, доптребования, позиция плана-графика, `print_form_urls`), без подмены `NULL` на «нет требования».
  3. Сохранять `docDescription` / `kind` в `EisXmlNoticeParser` и `DocumentsParser` (секция/редакция/ЭП), а также проследить потерю `inn`/`kpp` организаций и выведение `region_code`.
- **Предохранитель:** сначала **теневой режим** на сохранённых сырых XML и локальных фикстурах (отчёт о расхождениях со старым парсером), переключение только после ревью `astra_r6b`. Никакой массовой перевыгрузки из ЕИС — обновление БД идёт в обычном ритме через штатный BrowseHub.
- **Проверка (L0 через `rig-gate.sh`):** `CommonInfoParserTest.php`, `CommonInfoProcessorTest.php`, `ExtensionSingleWriterTest.php`, `DirectorySizeGuardTest.php` → ревью `astra_r6b`.

## H1b · Парсинг лотов (`prc_lots` + `intel_lot_profiles`), совместных закупок и характеристик КТРУ (Волна 9)

- **Исполнитель:** Neon (`high`) · **Ревью:** **`astra_r6c`** (GPT-6.3 Astra `high`).
- **Вход:** `H0`, `H1a`, `I0` (занимает migration lane Волны 9).
- **Задача:**
  1. Создать миграцию `intel_lot_profiles` в `database/migrations/intel/` (владелец по матрице [S11 §2](../specs/11-intel-storage.md), колонка `primary_category_term_id INTEGER NULL` — внешний ключ к `intel_taxonomy_terms` добавляется в `04.2, 04.3`).
  2. Реализовать извлечение и сохранение явных лотов в существующую таблицу `agelto.prc_lots` (`lot_number`, `lot_guid`, `subject`, `status`, `is_centralized`, `initial_price`, `currency`, `okpd2_code`, `okved_code`, `attributes`) и привязку `lot_id` в `prc_items`, `prc_bids`, `prc_awards` (плюс раздельные статусы лотов и совместные закупки с несколькими заказчиками), строго без создания фиктивных лотов при их отсутствии в источнике.
  3. Разобрать структурированные характеристики КТРУ/ОКПД2 в `prc_items.characteristics` (и в `intel_searchable_facts` на фазе `04.2, 04.3`).
  4. Заполнять базовый профиль лота в `intel.intel_lot_profiles` (fail-open, как `H3-min`).
- **Проверка (L0 через `rig-gate.sh`):** новые `tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php` и `EisKtruCharacteristicsTest.php` (с `RefreshesIntelDatabase`) на обезличенных фикстурах из `H0` + `SupplierResultsProcessorTest.php`, `CommonInfoProcessorTest.php`, `DirectorySizeGuardTest.php` → ревью `astra_r6c`.

## Вне рамок трека H

- Классификация содержимого «Электронный документ, полученный из внешней системы» (это задача скрининга и фазы 02).
- OCR чертежей ПСД и штампов (вынесено в `E03`).
- Ретро-восстановление версий прошлых файлов и прямой обход antibot/challenge на `zakupki.gov.ru` (запрещено).
