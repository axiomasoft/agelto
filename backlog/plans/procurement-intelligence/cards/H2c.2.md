# H2c.2 · Принято

Задача принята в `2ce56cb7cc2c67f5124564342ea2ee633b37ae0c`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H2c.2",
  "title": "[PLAN_GAP] Оркестрация многотомных архивов (partN.rar, .r00, .z01) через PrepareHandler и Retention",
  "phase": "00b",
  "wave": 8,
  "after": [
    "H2c.1"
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
    "app/Services/Procurement/Document/PrepareHandler.php",
    "app/Repositories/Procurement/Document/PrepareSourceRepository.php",
    "app/Repositories/Procurement/Document/PrepareFinalizer.php",
    "app/Repositories/Procurement/Document/PrepareStorageRepository.php",
    "app/Repositories/Procurement/Document/DownloadFinalizer.php",
    "app/Repositories/Procurement/Document/BlobRetentionRepository.php",
    "app/Services/Procurement/Document/Retention/ArchiveMemberVerification.php",
    "app/Services/Procurement/Prepare/Archive/**",
    "app/Services/Procurement/Prepare/Tools/tool_supervisor.py",
    "tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "tests/Feature/Procurement/Document/Download/NestedBlobRetentionTest.php",
    "tests/Unit/Cleanup/ToolCleanupUnconfirmedTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/MultiVolumeArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/RarArchivePreparationTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Archive/ArchiveStorageAndRecursionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/NestedBlobRetentionTest.php",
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
  "impact_inventory_required": true,
  "preflight_required": true,
  "reviewer": {
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/H2c.2.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
