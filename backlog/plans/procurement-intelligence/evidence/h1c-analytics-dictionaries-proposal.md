# H1c (новая задача) · Аналитические поля ЕИС и справочники (`ref_*`)

- **Статус:** `DRAFT` (ожидает завершения волны `H1b.2 → 06.2`)
- **Исполнитель:** `gemini-4-neon-high`
- **Основание:** аудит 16 фикстур `H0` (`tests/Fixtures/Platforms/Eis/field-audit/`, `evidence/eis-lots-and-fields-audit.md`)

## 1. Новые справочники в `agelto`
1. `ref_okei` (`code PK`, `national_code`, `name`, `base_unit_code NULL`, `si_factor NULL`) — нормализация единиц измерения между 44-ФЗ, 223-ФЗ и сметами.
2. `ref_oktmo` (`code PK`, `region_code`, `parent_code NULL`, `name`, `level`) — нормализация регионов и мест поставки/бюджетов.
3. `ref_etp` (`code PK`, `name`, `url NULL`, `aliases text[]`) — склейка площадок между 44-ФЗ, 223-ФЗ и 615-ПП.
4. `ref_eis_doc_kinds` (`code PK`, `name`, `canonical_role`) — коды `docKindInfo/code` (`MRJ`, `CP`, `POD`, `CAR`, `AD`).
5. `ref_eis_requirements` (`code PK`, `law`, `kind`, `name`, `normative_ref NULL`) — коды требований к участникам (ПП № 2571) и оснований ст. 93.
6. `ref_pp615_work_types` (`code PK`, `name`) — виды работ капремонта по ч. 1 ст. 166 ЖК РФ.
7. `ref_budget_levels` (`code PK`, `name`, `group_code`) и `ref_okopf` (`code PK`, `name`, `group_code`).

## 2. Новые аналитические поля для извлечения
- **44-ФЗ (`viewXml.xml`):** `OKEI/code`, `OKEI/nationalCode`, `type`, `volumeSpecifyingMethod`, `quantityUndefined`, `GARGuid`, `countryCode`, `budgetInfo/code`, `budgetLevelInfo/code`, `OKTMOInfo`, `biddingDate`, `placingWay/code`, `ETP/code`, `requirementsInfo/shortName`, `addRequirements/shortName`, `docKindInfo/code`, `docDate`, `regNum`/`consRegistryNum` (в существующую `org_organization_identifiers`).
- **223-ФЗ (`fz223/`, `multi-lot/`):** критерии оценки заявок (`lot-list.html`), география/условия на уровне лота, `okved_code` позиции, признак «только для МСП», связь с планом.
- **615-ПП (`pp615/`):** виды работ по ч. 1 ст. 166 ЖК РФ, адресный перечень МКД, шаг аукциона, даты стадий, суммы обеспечения.
- **Реестр контрактов (`contract-registry/`):** отдельная таблица контрактов и этапов исполнения (факт исполнения vs факт оплаты, неустойки, основание ст. 93, ОКОПФ/ОКПО заказчика).

## 3. Примечание
Файл лежит в `evidence/`, чтобы не ломать текущую проверку `validate-plan.py` (`PLAN_OK tasks=56 cards=56`). После завершения `H1b.2`–`06.2` перенести в полноценную карточку `cards/H1c.md` + `tasks.json` + `context-inventory/H1c.json` с `SchemaInventory` и `agelto_core_test` gates.
