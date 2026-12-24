# H2a.1 · Принято

Задача принята в `6d0b5ff034e91be293cc5dfa5e58b5e4720e6762`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H2a.1",
  "title": "Маршрутизация не-сметного .xml (извещения/протоколы/ООЗ) в безопасный text/plain без ломки NativeEstimateStrategy (часть 1/2 от H2a)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "S0"
  ],
  "integrationAfter": [
    "H2b"
  ],
  "executor": {
    "model": "gemini-helium-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/DocumentFormatRegistry.php",
    "app/Services/Procurement/Prepare/DocumentFormatInspector.php",
    "app/Services/Procurement/Prepare/NativeEstimateFormatDetector.php",
    "app/Services/Procurement/Prepare/NativeEstimateParser.php",
    "app/Services/Procurement/Prepare/Strategies/NativeEstimateStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/NativeEstimatePrepareStrategy.php",
    "app/Services/Procurement/Prepare/PrepareStageDispatcher.php",
    "app/Services/Procurement/Prepare/DocumentPreparer.php",
    "app/Services/Procurement/Document/DocumentExtensionDetector.php",
    "app/Services/Procurement/Prepare/Tools/GenericXmlTextExtractor.php",
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Prepare/DocumentFormatContractTest.php",
    "tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "tests/Unit/Architecture/DocumentFormatRegistryTest.php",
    "tests/Unit/Architecture/ScreeningContractTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatRoutingTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/DocumentFormatContractTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/GsfxStrategyTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DocumentFormatRegistryTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/ScreeningContractTest.php",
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
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/H2a.1.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
