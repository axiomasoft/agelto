# H1a.1 · Принято

Задача принята в `269e9ccf198380d5e2251b2e40e6eb95f520d5ac`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H1a.1",
  "title": "Парсеры ЕИС (1/2): полная строка ikz, 17 колонок prc_eis_details (nullable 5 bool) и обратная совместимость DetailValueCodec",
  "phase": "00b",
  "wave": 8,
  "after": [
    "H3-min",
    "M1.7"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-helium-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6b",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/*_prc_eis_details_nullable_booleans*",
    "app/Dto/Platforms/Eis/EisDetailExtension.php",
    "app/Repositories/Platforms/Eis/EisDetailStoreRepository.php",
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/CardDomHelper.php",
    "app/Services/Platforms/Eis/Card/EisIkzParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "tests/Support/ProcessCore/SchemaInventory.php",
    "tests/Support/ProcessCore/schema-inventory.json",
    "docs/dev/process-schema.md",
    "docker/tests/process-core/test_schema_inventory.py",
    "tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php"
  ],
  "new_test_files": [
    "tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php"
  ],
  "existing_regression_files": [
    "tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-manifest-check",
    "python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/EisDetailsExtractionTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/CommonInfoParserTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisAlternativeSourcesTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/EisParsersHardeningTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ExtensionSingleWriterTest.php",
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
  "context_inventory": "context-inventory/H1a.1.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
