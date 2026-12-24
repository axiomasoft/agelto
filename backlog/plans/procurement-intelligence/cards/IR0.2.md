# IR0.2 · Принято

Задача принята в `431275127ba790f2e800cbcd6376f63d3a4e22c0`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "IR0.2",
  "title": "Команда intel:replay:from-ir и расширяемый реестр IrReplayAdapter (часть 2/2 от IR0, после 03.2)",
  "phase": "00d",
  "wave": 12,
  "after": [
    "IR0.1",
    "03.2"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Repositories/Procurement/Intelligence/Ir/ReplayCandidateRepository.php",
    "app/Services/Procurement/Intelligence/Ir/Replay/**",
    "app/Console/Commands/Procurement/Intelligence/ReplayFromIrCommand.php",
    "tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/ReplayFromIrTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00d-document-ir.md",
    "specs/12-document-ir-and-promotion.md",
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
  "context_inventory": "context-inventory/IR0.2.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
