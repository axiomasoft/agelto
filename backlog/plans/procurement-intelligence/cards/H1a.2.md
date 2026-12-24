# H1a.2 · Принято

Задача принята в `5b247b9b387272e7d91233c15cc8be68c650e3d2`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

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

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
