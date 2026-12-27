# 01. Оптимизация CI: итоги волн 1–5

[Замеры и критерии](README.md) · [Приёмка](02-acceptance.md) · [Аудит тестов](03-test-relevance.md)

Все задачи оптимизации CI закрыты без удаления тестов и без ослабления проверок, порогов покрытия (`85.8%` / `55%`), бюджетов `tests/performance-budget.json`, `PlatformBootValidator`, `ScenarioTransfersInventoryTest` или `CI gate`.

## Волна 1 — PR #50 (`24372cb17`), стабилизация PR #51–#54

- [x] Пакетное восстановление последовательностей и проверка seed (`46af2fc40`).
- [x] Проверка чистоты Git до Pest, разделение ручных `full` по SHA и вывод топ-10 медленных файлов в JUnit (`f7faa3515`).
- [x] Сверка каталогов PostgreSQL без deparse DDL (`392b8ca69`).
- [x] Пропуск `TRUNCATE` пустых фикстур после чистого восстановления (`34c15176d`).
- [x] Нативные параметры PDO PostgreSQL (`92c3cf25e`; `# PROCESS_CORE_TEST=0` исправлено в [PR #51](https://github.com/axiomasoft/agelto/pull/51)).
- [x] `tmpfs`-тома PostgreSQL для изолированных CI-стендов (`8178974d4`).
- [x] Перекрытие сборки образов и расширение routine-матриц до 6 `tests` и 3 `faults` (`e7d4c7a5e`).
- [x] Проверка независимых страниц диаграмм в E2E в трёх параллельных вкладках (`4d554f7a1`).
- [x] Раздельные веса покрытия и routine (`a8e3e6b5d`, `bc48a5c45`).
- [x] Перенос 312 автономных Unit-тестов с Laravel на чистый Pest (`db15d485d`).
- [x] Запись фазовых таймингов app/DB в release-сэмплах (`71e4a4294`).

## Волна 2 — PR #55 (`1610cb348`) и аудит тестов PR #56 (`360b097a7`)

- [x] **4 фикса стабильности и дефектов CI:**
  1. [docker/scripts/ci-images-check.sh](../../docker/scripts/ci-images-check.sh): предзагрузка `trivy-java-db`, проверка свежести `db`/`java-db`, `cp -R --reflink=auto`, `--skip-db-update --skip-java-db-update`, ключ кеша `trivy-db-v2-`, таймаут `scheduler_smoke.py` `30s -> 60s`.
  2. [DocumentWorkRepository.php](../../app/Repositories/Procurement/Document/DocumentWorkRepository.php) + [DocumentDemandTest.php](../../tests/Feature/Procurement/Process/Liveness/DocumentDemandTest.php): `NOT EXISTS` → `(SELECT true ... LIMIT 1) IS NULL` и `ANALYZE` после массовой вставки 10 000 ссылок.
  3. [wire.py](../../tests/Fixtures/ProcessCore/ProxymaReplay/Http/wire.py) + [proxyma-contract-replay.json](../../tests/Fixtures/ProcessCore/proxyma-contract-replay.json): убран синхронный `os.fsync()` из `evidence()`.
  4. [tests/.pest/shards.json](../../tests/.pest/shards.json): пересобран по `coverage-1..4.xml` из `51958043833`.
- [x] Перенесены 53 PCOV-проверенных автономных Unit-файла (`11 -> 64` standalone, `Only in S: 0`).
- [x] Проведён доказательный аудит актуальности 896 тестов ([test-relevance-audit-20261226.md](test-relevance-audit-20261226.md)).

## Волна 3 — PR #57 (`fb7f3b2be`)

- [x] Пустой `StageRegistry` до boot в `TestCase.php`, неизменяемый per-env кеш `LoadConfiguration` (до 16 записей), per-PID `AzGuard` `CatalogCache`, очистка Facade/Container и `outbound/staged` в `tearDown()`.
- [x] Перенесены ещё 41 автономный Unit-файл (`64 -> 105` standalone).
- [x] Возвращён параллельный `ci-unit` (`CORE_TEST_PARALLEL: auto` в `.github/workflows/ci.yml`, `"ci-unit"` в `rig.py` и `test_rig.py`; джоб `unit` сократился с `6,63 мин` до **`3м35с`**).
- [x] Dataset-рефакторинг `BlobRetentionGcTest`, динамический baseline памяти в `GoldCommandMemoryTest` под PCOV, детерминированность `CleanupIntegrationTest` и `ExecutionSchedulingRegressionTest`.
- [x] Устранена зависимость PCOV 8.6 от порядка автозагрузки (`SEND_VAL`/`SEND_VAL_EX`): 5 многострочных тернарных выражений в аргументах вызова вынесены в локальные переменные (`compare-coverage-shards.py`: `coverage matches: 144979 statements`).
- [x] На PR #57 (`52016426519`): сумма `coverage-1..4` = **`3 356,75 с`**, `global_statement_coverage = 86,71%`, `CI gate` PASS.

## Волна 4 — PR #58 (`b29330160`) и PR #59 (`f74db6a0c`)

- [x] **Кеш discovery Filament в testing** ([AdminPanelProvider.php](../../app/Providers/Filament/AdminPanelProvider.php)): статический кеш `discoverResources`/`discoverPages`/`discoverWidgets`/`livewireComponents` + сохранение и воспроизведение `App\*::isDiscovered()` хуков (`discoveryHooks`) при попадании в кеш (исправлен пропуск `DiscoveryPermission` в `DocumentDiscoveryResource::isDiscovered()`).
- [x] **Ускорение `shortPolicy()` и `workers=2` для одиночных fault-тестов** (`AcceptanceRuntime.php`, `AcceptanceScenario.php`, `HorizonCrashScenarios.php`, `DatabaseDisconnectTest.php`, `RelayKillTest.php`, `PaidResponseKillTest.php`): `lease 44 -> 27 с`, `slice 36 -> 23 с`, `finalization_reserve_seconds=2` (`PlatformBootValidator` не изменён; вызов `shortPolicy()` в `PaidResponseKillTest` перенесён сразу после `new StructuredChainFixtures($server)`).
- [x] **Ленивый AST-парсинг и +2 standalone Unit** (`ProxymaOwnershipRules.php`, `ProxymaOwnershipBoundaryTest.php`, `tests/Pest.php`): переиспользование `PhpParser\Parser` и разбор AST только при `group_use` или `StreamingCurlPhysicalTransport.php` (`23,73 с -> 4,73 с` под PCOV); добавлены `DiscoveryValidatorTest.php` и `ProxymaOwnershipBoundaryTest.php` (`105 -> 107` standalone, `Only in S: 0`).
- [x] **Кеш неизменяемых `CanonicalSchema`** (`AiFixtures.php`).
- [x] **Исправлены 2 флейка из `52025796071`:**
  - `tools/agelto-supervisor/tests/supervisor_integration.rs`: `wait_until(5s)` для лога завершения `blue_pid`.
  - `tests/Feature/Llm/Accounting/LlmLedgerAndReceiptRegressionTest.php`: предзагрузка сервисов и измерение дельты PHP-кучи (`< 16 MiB`).
- [x] **Event-trigger DDL watcher в `TestDatabaseBaseline` ([PR #59](https://github.com/axiomasoft/agelto/pull/59), `f74db6a0c`):**
  - Изолированная схема `_agelto_baseline` (`ddl_epoch` + `ddl_command_end` + `sql_drop`, fallback для non-superuser).
  - Возвращена изоляция `fingerprint()` по `current_schema()::regnamespace` (устранены +195 лишних `migrate:fresh` в `ProxymaReplay`/`pxm_t_*`).
  - Добавлен `TestDatabaseBaseline::prepareWatcher()` в `RefreshTestDatabase::refreshTestDatabase()` до открытия транзакции.
  - Эффект в `52048737937`: `migration_begin` вернулся с `95` к `41`, `fingerprint` упал с `170,8 с` (`5 662` вызова) до **`34,9 с` (`1 324` вызова, 4,9× быстрее)**, а `profile` прошёл за `40м13с` wall.

## Волна 5 — PR #60 (`0bd3e5f03`)

- [x] **Replica-role batched `DELETE` и zero-detoast MVCC `digests()`** ([TestDatabaseBaseline.php](../../tests/Support/Postgres/TestDatabaseBaseline.php), [TestDatabaseBaselineTest.php](../../tests/Feature/Support/TestDatabaseBaselineTest.php)):
  - Для superuser и `!$restoreSeeded` (каждый 16-й restore по-прежнему выполняет `TRUNCATE ... CASCADE`): `SET LOCAL session_replication_role = 'replica'` + один пакетный `DELETE FROM ...` (автоматический откат роли в `'origin'` на commit/rollback).
  - `digests()` переведён с двойного `t::text` на `(xmin, ctid)` с обновлением `$baseline->digests` сразу после `copyFromArray()` внутри транзакции восстановления.
  - Эффект в зелёном `scope=full` [52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703):
    - `coverage-1..4` **`truncate`**: `214,5 с ->` **`13,48 с` (15,9× быстрее, −201,0 с)**!
    - `profile` **`truncate`**: `153,8 с ->` **`16,10 с` (9,6× быстрее, −137,7 с)**!
    - `coverage-1..4` **`fingerprint`**: `170,8 с ->` **`26,38 с` (6,5× быстрее)**!

## Запреты и сохранённые гарантии

Сохранены все 5 последовательных повторов, 3 случайных порядка, `profile`, 4 шарда `coverage`, `load (10/20)`, 3 `faults`, `e2e`, `rust`, PHPStan, Squawk, Trivy, ShellCheck, `PlatformBootValidator`, `ScenarioTransfersInventoryTest`, пороги покрытия `85,8% / 55%` и `CI gate`.

Незапланированное/опциональное: предложения C1–C3 из [test-relevance-audit-20261226.md](test-relevance-audit-20261226.md) и вывод `frozen-unidock-layer` на Этапе 5 остаются за пределами данного цикла.
