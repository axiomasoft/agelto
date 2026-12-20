# Карточка H1a.2 · Парсеры ЕИС (2/2): сквозная передача docDescription/kind, inn/kpp из XML/ИКЗ и region_code (с теневой сверкой)

<!-- CARD-META
{
  "id": "H1a.2",
  "title": "Парсеры ЕИС (2/2): сквозная передача docDescription/kind, inn/kpp из XML/ИКЗ и region_code (с теневой сверкой)",
  "phase": "00b",
  "wave": 9,
  "after": [
    "H1a.1"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-helium-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6b",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Platforms/Eis/Card/DocumentsParser.php",
    "app/Services/Platforms/Eis/Card/PartiesParser.php",
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Platforms/Eis/EisDetailSource.php",
    "app/Dto/Procurement/Details/CommonInfoData.php",
    "app/Dto/Procurement/Details/DocumentData.php",
    "app/Dto/Procurement/Details/OrganizationData.php",
    "app/Dto/Procurement/Document/Download/DocumentReference.php",
    "app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "app/Services/Procurement/Acquisition/Detail/HeadSnapshot.php",
    "app/Repositories/Procurement/Crawler/DetailFinalizer.php",
    "app/Repositories/Procurement/Document/DocumentCatalogRepository.php",
    "app/Services/Organization/OrganizationResolver.php",
    "tests/Unit/Platforms/Eis/Card/DocumentsParserTest.php",
    "tests/Unit/Platforms/Eis/Card/PartiesParserTest.php",
    "tests/Feature/Procurement/Acquisition/Details/EisMetadataPropagationTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/EisMetadataPropagationTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php",
    "tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisMetadataPropagationTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/DocumentsParserTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/PartiesParserTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00b-hygiene.md",
    "specs/07-sources.md",
    "specs/14-invariants-and-non-regression.md"
  ],
  "card_contract": {
    "self_contained": true,
    "mechanical_scope": true,
    "max_fix_rounds": 2,
    "semantic_blocked_terminal": true,
    "review_same_candidate_sha": true,
    "review_findings_must_reference_acceptance_item": true,
    "r2_new_requirements_forbidden": true
  },
  "impact_inventory_required": true,
  "preflight_required": true,
  "reviewer": {
    "model": "gpt-6.3-astra",
    "reasoning_effort": "high",
    "family": "codex"
  },
  "context_inventory": "context-inventory/H1a.2.json",
  "context_scout_required": true
}
CARD-META -->

**Статус аудита (Neon):** `GREEN` — готова к механическому выполнению после прохождения `after` и preflight.

## Результат
Протянуть `docDescription`/`kind` через все 4 слоя (`DocumentsParser`/`EisXmlNoticeParser` -> `DocumentReference` -> `EisDetailSource` -> `DocumentCatalogRepository` -> `prc_documents.kind`), извлекать валидированные по контрольной сумме `inn`/`kpp` из XML и 20-значного `customer_code` ИКЗ (Приказ Минфина 55н) с безопасным обогащением существующих `org_organizations` без падения на конфликте `org_organizations_inn_kpp_unique`, и протянуть `region_code` до `prc_procurements.region_code` и `org_organizations.region_code`.

## Контекст и материалы
- Фаза: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`phases/00b-hygiene.md`](../phases/00b-hygiene.md)
- Нормативный материал: [`specs/07-sources.md`](../specs/07-sources.md)
- Нормативный материал: [`specs/14-invariants-and-non-regression.md`](../specs/14-invariants-and-non-regression.md)
- Контекстный инвентарь (14 полей): [`context-inventory/H1a.2.json`](../context-inventory/H1a.2.json)

### Минимальный список стартового чтения (Minimal Starting Reads)
- app/Services/Platforms/Eis/Card/{DocumentsParser,PartiesParser,EisXmlNoticeParser}.php
- app/Dto/Procurement/Document/Download/DocumentReference.php & app/Services/Platforms/Eis/EisDetailSource.php (L480 — теряет $document->kind!)
- app/Repositories/Procurement/Document/DocumentCatalogRepository.php (L46-60 — не пишет prc_documents.kind!)
- app/Dto/Procurement/Details/{CommonInfoData,OrganizationData}.php, app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php, app/Services/Procurement/Acquisition/Detail/{DetailValueCodec,HeadSnapshot}.php, app/Repositories/Procurement/Crawler/DetailFinalizer.php
- app/Services/Organization/OrganizationResolver.php (L98-100 конфликт 2 разных записей при одновременном organization_code + (inn,kpp)!, L157-168 region_code)
- tests/Unit/Platforms/Eis/Card/{DocumentsParserTest,PartiesParserTest}.php (L28 kind->toBeNull(), L24-25 inn->toBeNull() — явное S14-обновление!)

## Предусловия
- Принятые зависимости (`after`): `H1a.1`.
- Миграции БД: `нет`; изолированный rig: `да`; `impact_inventory_required`: `да`.
- До старта воркера supervisor проверяет `PLAN_STATE.json`, `context-inventory/H1a.2.json` (`status === 'GREEN'`), существование материалов и отсутствие дрейфа `writeSet`. При нехватке контракта воркер немедленно возвращает `STATUS=PLAN_GAP` без коммита.

## Жёсткая граница записи
Исполнитель может создавать и изменять **только** перечисленные пути (`writeSet`):
- `app/Services/Platforms/Eis/Card/DocumentsParser.php`
- `app/Services/Platforms/Eis/Card/PartiesParser.php`
- `app/Services/Platforms/Eis/Card/CommonInfoParser.php`
- `app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php`
- `app/Services/Platforms/Eis/EisDetailSource.php`
- `app/Dto/Procurement/Details/CommonInfoData.php`
- `app/Dto/Procurement/Details/DocumentData.php`
- `app/Dto/Procurement/Details/OrganizationData.php`
- `app/Dto/Procurement/Document/Download/DocumentReference.php`
- `app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php`
- `app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php`
- `app/Services/Procurement/Acquisition/Detail/HeadSnapshot.php`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php`
- `app/Services/Organization/OrganizationResolver.php`
- `tests/Unit/Platforms/Eis/Card/DocumentsParserTest.php`
- `tests/Unit/Platforms/Eis/Card/PartiesParserTest.php`
- `tests/Feature/Procurement/Acquisition/Details/EisMetadataPropagationTest.php`

Запрещено: `.env`, `vendor/**`, `local/vendors/**`, секреты (`resources/proxies/list.json`, `*.pem`, `*.crx`), правки вне `writeSet`, ослабление `existing_regression_files`, прямой SQL вне `app/Repositories/**` / `app/Models/**` (`scripts/check-domain-boundaries.php`), и превышение лимита `<= 25` PHP-файлов на каталог (`DirectorySizeGuardTest`).

## Точные символы, читатели, писатели и SQL-инварианты
### Изменяемые / создаваемые / проверяемые символы
- DocumentsParser & EisXmlNoticeParser -> DocumentData -> DocumentReference (+ ?string $kind = null) -> EisDetailSource -> DocumentCatalogRepository (persists prc_documents.kind)
- PartiesParser::buildRealParties & EisXmlNoticeParser::extractParties: extract validated INN-10/12 + KPP-9 (strict checksum validation!) and 2-digit region_code from KPP/region label
- CommonInfoData (+ ?string $regionCode = null) -> ProcurementSnapshot -> HeadSnapshot -> DetailFinalizer (updates prc_procurements.region_code when null/changed)
- OrganizationData (+ ?string $regionCode = null) -> OrganizationResolver (persists org_organizations.region_code; safely enriches existing customer_code-only org with (inn, kpp) without throwing conflict when distinct org row does not exist)
- DocumentsParserTest & PartiesParserTest: explicit S14 updates matching new kind & INN/KPP extraction
### Читатели
- DetailValueCodec::unpack() (backwards-compatible optional $kind and $regionCode for legacy snapshots)
- HeadSnapshot::make()
### Писатели
- DocumentCatalogRepository -> writes prc_documents.kind
- DetailFinalizer -> writes prc_procurements.region_code
- OrganizationResolver -> writes org_organizations.{inn,kpp,region_code}
### Прямые SQL-ссылки и инварианты БД
- org_organizations_inn_kpp_unique: UNIQUE (inn, kpp) NULLS NOT DISTINCT WHERE inn IS NOT NULL (2026_07_04_100009_create_org_organizations_table.php:34)
- DocumentCatalogRepository::upsertReference(): UPDATE prc_documents SET kind = COALESCE(EXCLUDED.kind, prc_documents.kind)

## Механические шаги исполнителя
1. Создать worktree карточки от принятого `after` SHA, выполнить preflight и сохранить `impact-inventory.json` (если `impact_inventory_required=true`).
2. Протянуть опциональное `?string $kind = null` через `DocumentsParser` / `EisXmlNoticeParser` -> `DocumentData` -> `DocumentReference` -> `EisDetailSource` -> `DocumentCatalogRepository` (запись `prc_documents.kind`, не затирая `NULL`-ом) + обратная совместимость в `DetailValueCodec`.
3. В `PartiesParser` и `EisXmlNoticeParser` извлекать валидированные по контрольной сумме `inn`/`kpp` (в т.ч. из 20-значного `customer_code` ИКЗ по Приказу Минфина 55н) и 2-значный `region_code` (из КПП / блока «Регион»). Проверить безопасное обогащение существующих записей `org_organizations` (с `inn = NULL`) в `OrganizationResolver` + запись `org_organizations.region_code`.
4. Протянуть `?string $regionCode = null` через `CommonInfoData` -> `ProcurementSnapshot` -> `HeadSnapshot` -> `DetailFinalizer` -> `prc_procurements.region_code`.
5. Явно обновить `DocumentsParserTest.php` и `PartiesParserTest.php` (по S14 + Astra `r6b`), написать `EisMetadataPropagationTest.php` и прогнать все 8 gate-команд.
6. Проверить `git diff --name-only` против `writeSet`, прогнать все команды из раздела `Gate-команды` через `rig-gate.sh`, сделать один атомарный commit и вернуть `STATUS=OK` только при зелёном gate receipt (иначе `STATUS=BLOCKED` с кодом `AC-*`).

## Приёмка
| ID | Критерий приёмки | Проверка / тест |
|---|---|---|
| `AC-1` | `docDescription`/`kind` сквозным образом записывается в `prc_documents.kind`, `region_code` — в `prc_procurements.region_code` и `org_organizations.region_code`, валидированные `inn`/`kpp` — в `org_organizations`. | `EisMetadataPropagationTest` |
| `AC-2` | Невалидная контрольная сумма ИНН/битый ИКЗ не фабрикуют реквизиты; старые снимки `DetailValueCodec` декодируются без ошибок; гонка `lockTaxResolution` и отказ автослияния разных записей работают корректно. | `EisMetadataPropagationTest` |
| `AC-3` | Все 8 gate-тестов зелёные (вердикт Astra `r6b`). | gate suite + Astra `r6b` |

### Обязательные негативные, конкурентные и rollback-сценарии
- **Негатив:** Битый ИКЗ / неверная контрольная сумма ИНН -> inn/kpp/region_code остаются null (не фабрикуются!)
- **Негатив:** Отсутствующий docDescription в documents.html -> prc_documents.kind остаётся null без падения
- **Негатив:** Две реально разные существующие записи org_organizations (одна по organization_code, другая по (inn, kpp)) -> по-прежнему явный отказ слияния (без молчаливой порчи данных!), а обогащение одной записи с inn=NULL проходит чисто
- **Негатив:** Старый снимок DocumentReference/CommonInfoData без kind/regionCode декодируется DetailValueCodec без ошибки
- **Конкурентность / нагрузка:** Конкурентный OrganizationResolver для одного (inn, kpp) сериализуется через lockTaxResolution без 23505
- **Порядок миграций:** Нет миграций БД.
- **Идемпотентность:** Повторный detail sync с тем же docDescription/INN/KPP/region_code не плодит дублей и не стирает заполненные поля на NULL.
- **Откат:** Откатить коммит H1a.2.

## Gate-команды
Команды запускаются последовательно через supervisor (`rig-gate.sh`). Длинные полные suites на уровне карточки запрещены.
```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisMetadataPropagationTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/DocumentsParserTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/PartiesParserTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/DocumentIndexerTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php
make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisParsersHardeningTest.php
make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php
```

## Единый чек-лист исполнителя и ревьюера
| Проверка | Исполнитель | Ревьюер | Доказательство |
|---|---|---|---|
| `candidate SHA` совпадает | [ ] | [ ] | `git rev-parse HEAD` |
| diff строго внутри `writeSet` (нет секретов/vendor) | [ ] | [ ] | `git diff --name-only` + write-set receipt |
| все `AC-1..AC-N`, негативные и конкурентные тесты выполнены | [ ] | [ ] | лог `rig-gate` на каждый `AC-*` |
| `existing_regression_files` зелёные без ослабления | [ ] | [ ] | gate receipt |
| замечания ревьюера привязаны к `AC-*`, нет новых требований в R2 | [ ] | [ ] | verdict `APPROVED` |

## Ограниченный цикл исправления
- Round 1 исправляет только замечания, привязанные к конкретному `AC-*`.
- Round 2 допускает только дельту по тем же замечаниям. Новые требования в R2 запрещены.
- После 2 раундов supervisor сохраняет candidate, переводит карточку в `BLOCKED` с RCA (`SPEC_OR_PLAN_GAP` | `IMPLEMENTATION` | `ENVIRONMENT`) и не запускает бесконечный цикл.
