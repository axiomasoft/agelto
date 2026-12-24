# H2b · Принято

Задача принята в `bdbe0909d3d559771de7f356585a97f43c79ef06`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H2b",
  "title": "[PLAN_GAP] Починка LibreOffice Signal 11 для .doc (2700 conversion_failed в horizon-prepare)",
  "phase": "00b",
  "wave": 5,
  "after": [
    "S0"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/Strategies/WordStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/WordPrepareStrategy.php",
    "app/Services/Procurement/Prepare/Dispatcher/LibreOfficeTextPreparer.php",
    "app/Services/Procurement/Prepare/Tools/LibreOfficeConverter.php",
    "app/Services/Procurement/Prepare/Tools/libreoffice_export.py",
    "app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "app/Services/Procurement/Prepare/LibreOfficeRetryPolicy.php",
    "tests/Fixtures/Documents/Prepare/**",
    "tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Prepare/LibreOfficeConverterTest.php",
    "tests/Feature/Procurement/Document/Prepare/LibreOfficeKitTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php",
    "tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/WordDocConversionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeConverterTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/LibreOfficeKitTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareStageDispatcherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PrepareRecoveryTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/GsfxAndWordStrategyTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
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
  "context_inventory": "context-inventory/H2b.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
