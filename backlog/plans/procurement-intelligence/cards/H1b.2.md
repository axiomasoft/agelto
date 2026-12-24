# H1b.2 · Принято

Задача принята в `329a2b3eff1cb7064b4dd7b5d537746a851a8165`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H1b.2",
  "title": "Парсеры ЕИС (по итогам H0): лоты prc_lots + фикс UNIQUE prc_bids + intel_lot_profiles + совместные закупки (часть 2/2 от H1b)",
  "phase": "00b",
  "wave": 10,
  "after": [
    "H0",
    "H1b.1",
    "I0.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "astra_r6c",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/*_prc_bids_lot_unique*",
    "database/migrations/intel/*_intel_lot_profiles*",
    "app/Dto/Procurement/Details/**",
    "app/Dto/Procurement/Acquisition/Detail/ProcurementSnapshot.php",
    "app/Services/Procurement/Acquisition/Detail/DetailValueCodec.php",
    "app/Services/Platforms/Eis/Card/CommonInfoParser.php",
    "app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php",
    "app/Services/Platforms/Eis/Card/PartiesParser.php",
    "app/Services/Platforms/Eis/Card/SupplierResultsParser.php",
    "app/Services/Platforms/Eis/EisDetailSource.php",
    "app/Services/Procurement/Detail/CommonInfoProcessor.php",
    "app/Services/Procurement/Detail/OrganizationPartiesProcessor.php",
    "app/Services/Procurement/Detail/SupplierResultsProcessor.php",
    "app/Repositories/Procurement/ProcurementDetailStoreRepository.php",
    "app/Repositories/Procurement/Crawler/DetailFinalizer.php",
    "app/Repositories/Procurement/Intelligence/Lots/**",
    "tests/Support/ProcessCore/SchemaInventory.php",
    "tests/Support/ProcessCore/schema-inventory.json",
    "docs/dev/process-schema.md",
    "docker/tests/process-core/test_schema_inventory.py",
    "tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Acquisition/Details/SupplierResultsProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "tests/Feature/Procurement/Acquisition/Details/ProtocolAwardTest.php",
    "tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-manifest-check",
    "python3 -B -m unittest docker/tests/process-core/test_schema_inventory.py",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/EisLotsAndJointProcurementTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/CommonInfoProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/SupplierResultsProcessorTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Acquisition/Details/ProtocolAwardTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Platforms/Eis/Card/SupplierResultsParserTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00b-hygiene.md",
    "specs/07-sources.md",
    "specs/11-intel-storage.md",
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
  "context_inventory": "context-inventory/H1b.2.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
