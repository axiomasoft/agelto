# H2a.2 · Принято

Задача принята в `af6dd19d5330ebf80aeb65fb415109ad308eb6b8`. Карточка сохранена как узел графа supervisor; повторное исполнение не требуется.

<!-- CARD-META
{
  "id": "H2a.2",
  "title": "[PLAN_GAP] Детекция 121–141B JSON-ошибок filestore ЕИС на этапе Download и BrowseHub upload (часть 2/2 от H2a)",
  "phase": "00b",
  "wave": 6,
  "after": [
    "H2a.1"
  ],
  "integrationAfter": [],
  "executor": {
    "model": "gemini-helium-medium",
    "family": "gemini"
  },
  "review_gate": "auto_gate",
  "touches_migrations": false,
  "requires_rig": true,
  "writeSet": [
    "app/Services/Procurement/Document/Download/**",
    "app/Services/Procurement/Document/DownloadHandler.php",
    "app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php",
    "app/Enums/Procurement/Document/DesktopTaskError.php",
    "tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php"
  ],
  "new_test_files": [
    "tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php"
  ],
  "existing_regression_files": [
    "tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
    "tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php",
    "tests/Unit/Architecture/DirectorySizeGuardTest.php"
  ],
  "gate_commands": [
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/FilestoreJsonErrorDetectionTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Download/DownloadHandlerTest.php",
    "make core-test-file TEST_FILE=tests/Feature/Procurement/BrowseHub/DesktopDownloadControllerTest.php",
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
  "context_inventory": "context-inventory/H2a.2.json",
  "context_scout_required": true
}
CARD-META -->

## Контекст и материалы


## Жёсткая граница записи


## Механические шаги исполнителя


## Приёмка


## Gate-команды


## Единый чек-лист исполнителя и ревьюера
