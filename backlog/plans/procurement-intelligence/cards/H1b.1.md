# H1b.1 · Принято

Задача принята в `ed4203333c2be582b73eff1211354e593589c7e7`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H1b.1",
  "title": "Парсеры ЕИС: структурированные характеристики КТРУ/ОКПД2 в prc_items.characteristics (часть 1/2 от H1b, без H0 и без миграций)",
  "phase": "00b",
  "wave": 9,
  "after": [
    "H1a.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6c",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Platforms/Eis/Card/CardDomHelper.php",
    "app/Dto/Procurement/Details/PurchaseItemRowData.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "app/Services/Procurement/Detail/CommonInfoProcessor.php",
    "tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php"
  ],
  "existing_regression_files": [
    "tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisKtruCharacteristicsTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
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
  "impact_inventory_required": false,
  "preflight_required": true,
  "reviewer": {
    "model": "gpt-6.3-astra",
    "reasoning_effort": "high",
    "family": "codex"
  },
  "context_inventory": "context-inventory/H1b.1.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
