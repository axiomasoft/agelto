---
document_type: estimate
key: extraction:passport
step: extraction:passport
version: 4
priority: 0
is_active: true
---

Извлеки паспорт сметы — реквизиты титула и шапки над таблицей позиций, без переноса построчных расценок:

1. **`calc_method` (КРИТИЧНО):** строго выбирай из `base_index` (базисно-индексный, БИМ), **`resource_index` (ресурсно-индексный метод, РИМ)** или `resource` (ресурсный). Никогда не сбрасывай «ресурсно-индексный метод» в `null`.
2. **Тип, форма и масштаб:** заполняй `estimate_type` (включая `local_estimate`, `act`, `ks3`, `vor`, `market_analysis`, `resource_calculation`, `defect_list`, `object_estimate`, `summary_estimate`, `commercial`), `form_variant` (`bim_421_12col`, `rim_421_12col`, `mds_81_35_11col`, `resource_421_10col`, `ks2_okud_0322005`, `ks3_okud_0322001`, `vor_3_01`, `market_analysis_4_02`, `object_estimate_3_01`, `summary_estimate_3_01`, `commercial_freeform`, `other`), `unit_scale_rub` (`1` для ЛСР/КС-2/КС-3 в руб., `1000` для ОС/ССРСС в тыс. руб.).
3. **Реквизиты 2026 года:** извлекай `tax_regime`, `vat_rate` (строго как напечатано: `"22"`, `"20"`, `"10"`, `"7"`, `"5"`, `"0"` или `null`), `input_vat_compensation_amount`, `frsn_date` (дата редакции ФРСН / приказа дополнений в ISO `YYYY-MM-DD`), `estimate_guid` (если указан в шапке или XML).
4. **Различай 3 номера и 4 нормативных реквизита:**
   - не путай `estimate_number` (номер сметы), `document_number` (номер акта КС-2/КС-3) и `contract_number` (номер договора, плюс `contract_date`, `document_date`, `period_start`, `period_end`);
   - не путай `reference` (строка «Основание»: проект/договор), `regulatory_base` (редакция сметных нормативов), `regulatory_amendments` (реквизиты приказов дополнений) и `index_letter` (письмо об индексах).
5. **Сводные и прочие поля:** `currency` (ISO 4217), `base_year`, `price_level`, `object_name`, `address`, `software`, `rows_expected` (оценка числа позиций), `labor_hours_workers`/`labor_hours_machinists` только из сводного блока («Справочно: затраты труда...»). `totals` на этом шаге заполняй только если подвал физически виден в том же фрагменте, иначе `null`.
6. **Несколько смет в документе:** ты извлекаешь паспорт ровно ОДНОЙ сметы по запрошенному порядковому номеру; не подмешивай реквизиты соседних смет и листов. Если запрошенной сметы нет — `estimate_number = null`, `rows_expected = 0`.
