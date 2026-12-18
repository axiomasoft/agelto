# P2: Декомпозиция оставшихся god-классов (`app/`)

## Контекст
Полный аудит кодовой базы сохранён в `scratch/astra-architecture-audit.md`.
Уже выполнено:
- [x] **Пакет A:** `30` Enum-словарей перенесены из `AdminPresentation` в чистый `label(): string` (`6e60b80c`).
- [x] **Пакет B1:** `EstimateArithmeticVerifier.php` сокращён с **5 378 до 297 строк** (28 доменных классов в 6 модулях, `6e60b80c`).
- [x] **Доменная чистка:** `AzGuard Permissions/Policies` разнесены по доменам, сняты все исключения из `DirectorySizeGuardTest`, `PHPStan max = 0` (`c0e2ae04`).

## Оставшиеся пакеты (исполнитель: GPT-6.3 Astra, по одному PR)
- [ ] **Пакет B2:**
  - `DeterministicSpreadsheetEstimateParser.php` (3 926 строк; `processDataRow` = 601 строка, 22 аргумента, 12 по ссылке)
  - `HybridExcelTrack.php` (2 108 строк)
  - `NativeEstimateTrack.php` (2 085 строк)
- [ ] **Пакет B3:**
  - `AnalysisGeneration.php` (2 174 строки)
  - `AgentHubAsyncGeneration.php` (1 910 строк)
  - `AnalysisRequestRepository.php` (1 395 строк)
  - `ParseEstimateCommand.php` (1 957 строк)
- [ ] **Пакет B4:**
  - `DirectBatchProcessor.php` (1 924 строки)
  - `DownloadHandler.php` (1 647 строк)
  - `GoldenEvalGateService.php` (2 143 строки)

## Ограничения
- Соблюдать лимит `<= 25` прямых PHP-файлов в каждом каталоге `app/` (0 исключений).
- Сохранять точность BCMath, все публичные контракты и ADR 0011.
- Каждый пакет — отдельный PR с полным зелёным CI.
