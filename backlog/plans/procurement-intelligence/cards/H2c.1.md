# H2c.1 · Принято

Задача принята в `c15dbda8e482b8c9514a25bc7338d2303d14f004`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H2c.1",
  "title": "Починка распаковки однотомных .rar (RAR4/RAR5) под строгим Landlock+Seccomp sandbox (часть 1/2 от H2c)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "S0"
  ],
  "integrationAfter": [
    "H2b"
  ],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Prepare/Archive/RarArchiveAdapter.php",
    "app/Services/Procurement/Prepare/Archive/ArchiveAdapterSupport.php",
    "app/Services/Procurement/Prepare/Tools/BoundedToolProcess.php",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "docker/php/Dockerfile",
    "docker/tests/document-preparation-contract.sh",
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Archive/ArchiveStrategyTest.php",
    "tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "bash docker/tests/ci-contract.sh",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStrategyTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareSandboxTest.php",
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
  "context_inventory": "context-inventory/H2c.1.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
