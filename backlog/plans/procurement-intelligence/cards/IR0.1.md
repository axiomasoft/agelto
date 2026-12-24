# IR0.1 · Принято

Задача принята в `8b36a8a4f42b059cc988ccd64a474c9c18609e54`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "IR0.1",
  "title": "Канонический слепок document-ir/1 (intel_document_ir), DocumentIrStore и fail-open хуки PrepareHandler + RepresentationWriter (часть 1/2 от IR0)",
  "phase": "00d",
  "wave": 11,
  "after": [
    "I0.2",
    "02.2a",
    "H2a.1",
    "H2b",
    "H2c.1"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-4-neon-high",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": true,
  "requires_rig": true,
  "writeSet": [
    "database/migrations/intel/*_intel_document_ir*",
    "config/intel.php",
    ".env.example",
    "app/Repositories/Procurement/Intelligence/Ir/DocumentIrRepository.php",
    "app/Services/Procurement/Intelligence/Ir/**",
    "app/Services/Procurement/Document/PrepareHandler.php",
    "app/Services/Procurement/Prepare/RepresentationWriter.php",
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php",
    "tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php",
    "tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php",
    "tests/Feature/Procurement/Document/Dedup/PrepareAndAnalysisReuseTest.php",
    "tests/Feature/Procurement/Document/Prepare/PrepareManifestTest.php",
    "tests/Unit/Procurement/Document/Prepare/PreparedArtifactPublisherTest.php",
    "tests/Unit/Config/EnvExampleContractTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "php scripts/check-domain-boundaries.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Intelligence/DocumentIrStoreTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationContractTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/RepresentationStorageFaultInjectionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Storage/StoredDocumentWriterTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Dedup/PrepareAndAnalysisReuseTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/PrepareManifestTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/PreparedArtifactPublisherTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Config/EnvExampleContractTest.php",
    "make core-test-file TEST_FILE=tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "materials": [
    "phases/00d-document-ir.md",
    "specs/12-document-ir-and-promotion.md",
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
    "mode": "rig-gate",
    "family": "supervisor",
    "model": "rig-gate"
  },
  "context_inventory": "context-inventory/IR0.1.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
