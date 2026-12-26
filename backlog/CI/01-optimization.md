# 01. Оптимизация CI: итоги волны 1 и план волны 2

[Замеры и критерии](README.md) · [Приёмка](02-acceptance.md) · [Аудит тестов](03-test-relevance.md)

## Волна 1 — выполнено и объединено в main (PR #50, merge SHA `24372cb17`)

- [x] Пакетное восстановление последовательностей и проверка seed (`46af2fc40`).
- [x] Проверка чистоты Git до Pest, разделение ручных `full` по SHA и вывод топ-10 медленных файлов в JUnit (`f7faa3515`).
- [x] Сверка каталогов PostgreSQL без deparse DDL (`392b8ca69`).
- [x] Пропуск `TRUNCATE` пустых фикстур после чистого восстановления (`34c15176d`).
- [x] Нативные параметры PDO PostgreSQL (`92c3cf25e`; запись `# PROCESS_CORE_TEST=0` в `.env.example` исправлена в [PR #51](https://github.com/axiomasoft/agelto/pull/51)).
- [x] `tmpfs`-тома PostgreSQL для изолированных CI-стендов (`8178974d4`).
- [x] Перекрытие сборки образов и расширение routine-матриц до 6 `tests` и 3 `faults` (`e7d4c7a5e`).
- [x] Проверка независимых страниц диаграмм в E2E в трёх параллельных вкладках (`4d554f7a1`).
- [x] Раздельные веса покрытия и routine (`a8e3e6b5d`, `bc48a5c45`).
- [x] Перенос 312 автономных Unit-тестов с Laravel на чистый Pest (`db15d485d`).
- [x] Запись фазовых таймингов app/DB в release-сэмплах (`71e4a4294`).

Стабилизация после PR #50: [PR #51](https://github.com/axiomasoft/agelto/pull/51)–[#54](https://github.com/axiomasoft/agelto/pull/54). Контрольный `scope=full` (`51958043833` на `f9169e47d`) зафиксирован в [02-acceptance.md](02-acceptance.md).

## Волна 2 — выполнено и результаты анализа (26.12.2026)

- [x] **P0. Снят актуальный профиль полного CI на `main` (`51958043833`).**
  - В `coverage-1..4` (`4 652,1 с`, `7 606` исполнений): `laravel` = `1 257,3 с` (27,0%, `172,4 мс/вызов`), `setup` = `1 862,8 с` (40,0%), `refresh` = `559,1 с` (12,0%).
  - Локальный профиль `createApplication()` под активным `\pcov\start()` (тёплый вызов): `BootProviders` = `19,00 мс` (`FilamentServiceProvider` `8,85 мс` — 47%, `PulseServiceProvider` `2,53 мс`, `LivewireServiceProvider` `1,19 мс`, `AzGuardServiceProvider` `0,95 мс`, `Packman` `0,70 мс`, `Proxyma` `0,14 мс`), `LoadConfiguration` = `5,86 мс`, `RegisterProviders` = `2,86 мс`; холодный первый вызов с автозагрузкой — `276,6 мс`.
  - В свежих JUnit `coverage` (`4 535,3 с`): `Feature` **3 320,1 с (73,2%)**, `Integration` **712,7 с (15,7%)**, `Unit` **502,5 с (11,1%)**.
  - Топ классов `coverage`: `HorizonCrashSendTest` (117,9 с), `HorizonCrashFinalizeTest` (112,1 с), `AgentHubAsyncDialogueExtractionTest` (107,5 с), `HorizonCrashTest` (106,0 с), `PaidResponseKillTest` (96,5 с), `DownloadHandlerTest` (57,0 с), `RoutingGoldenParityTest` (56,7 с), `DatabaseDisconnectTest` (55,6 с), `PrepareStageDispatcherTest` (49,0 с), `BlobRetentionGcTest` (47,3 с).
- [x] **P1. Исправлены 4 наблюдённых флейка и дефекта CI:**
  1. [docker/scripts/ci-images-check.sh](../../docker/scripts/ci-images-check.sh) + [.github/workflows/ci.yml](../../.github/workflows/ci.yml) + [docker/tests/ci_contract.py](../../docker/tests/ci_contract.py): однократная предзагрузка `trivy-java-db` (`--download-java-db-only`), проверка свежести `db` (≤ 24 ч) и `java-db` (≤ 7 дн), `cp -R --reflink=auto` обеих БД в очереди `a`/`b`, `--skip-db-update --skip-java-db-update`, ключ кеша `trivy-db-v2-`, запас таймаута `scheduler_smoke.py` `30s -> 60s`, отрицательный контрактный тест на протухшую `java-db`.
  2. [DocumentWorkRepository.php](../../app/Repositories/Procurement/Document/DocumentWorkRepository.php) + [DocumentDemandTest.php](../../tests/Feature/Procurement/Process/Liveness/DocumentDemandTest.php): переписаны два `NOT EXISTS` в `initialSources()` на `(SELECT true ... LIMIT 1) IS NULL` (`0,063 мс / 36 buffers` против `1,429 мс / 643 buffers` — 22× быстрее без миграций схемы) и добавлен `ANALYZE` после массовой вставки 10 000 ссылок в тесте (без ослабления 5 с `statement_timeout` и 10 000 ссылок).
  3. [wire.py](../../tests/Fixtures/ProcessCore/ProxymaReplay/Http/wire.py) + [proxyma-contract-replay.json](../../tests/Fixtures/ProcessCore/proxyma-contract-replay.json): убран синхронный `os.fsync()` из `evidence()` (оставлен `stream.flush()`), устраняющий 5–6 блокировок диска внутри окна `CURLOPT_CONNECTTIMEOUT_MS=500` для `authenticated CONNECT delimiters` под параллелизмом; проверено 4-процессным параллельным прогоном (`39 passed, 9,92 с`).
  4. [tests/.pest/shards.json](../../tests/.pest/shards.json): пересобран по свежим `coverage-1..4.xml` из `51958043833` (**895 классов**, `4 535,3 с`, добавлен `TypedIdentifiersTest`, `WARN ... out of date` устранён).
- [x] **P1. Перенесены 53 PCOV-проверенных автономных Unit-файла в [tests/Pest.php](../../tests/Pest.php):**
  - 379 тестов, 2 234 assertions (`11 -> 64` standalone-файлов). Clover-сверка показала `Only in S: 0`, `EXTRA-IN-SOLO: 0`, ускорение этой группы под PCOV **`37,97 с -> 1,21 с` (31,4×)**.
  - В CI-прогоне `51967707221` все 4 шарда `coverage-1..4` прошли (`7 606 passed, 0 failed`), число загрузок Laravel снизилось с `7 293` до `6 914` (−379).
- [ ] **P1 (отложено до Волны 3 / Этапа 5). Параллельный `ci-unit` (`CORE_TEST_PARALLEL=auto` в `ci.yml` + `"ci-unit"` в `rig.py` и `test_rig.py`):**
  - Проверен локально (3 последовательных прогона по 4 процесса: `31,3–32,1 с`, `2 401 passed`, `34 509 assertions` против `236,5 с` последовательно) и в CI (`51967707221`: джоб `unit` сократился с **`6,63 мин` до `4,32 мин`**, `−34,9%`, `2 401 passed`).
  - Отложен, так как правка `docker/tests/process-core/rig.py` включает обязательный `coverage-merge` (`<= 4 000 с`) на PR по `plan.py` (`COVERAGE`) и блокируется текущим дефицитом бюджета покрытия (`4 652–5 490 с > 4 000 с`) на `main`.
- [ ] **P0 (Волна 3). Закрыть остаток дефицита бюджета `coverage` (`652,1 с`) и `profile` (`10,14 мин`):**
  - В [03-test-relevance.md](03-test-relevance.md) выявлено ещё **70 автономных Unit-кандидатов** (`121,9 с` в `coverage`, требующих лишь снятия `base_path()`/`resource_path()`/`str()`), а также дорогие Feature-классы с избыточным per-case setup (`BlobRetentionGcTest`, `CanonicalContractTest`, `ProcurementSiblingDeduplicatorUnitTest`).
  - Значительная часть бюджета (`1 427 с` coverage / `14,7 мин` serial) уйдёт автоматически при выводе `frozen-unidock-layer` на Этапе 5.
  - В routine CI (`51957066264`, 14,3 мин) после ускорения `unit` критический путь определяется цепочкой `build-security` (5,8 мин) → `e2e` (4,4 мин) и `tests (1..6)` / `faults (1..3)` (5,9–6,4 мин).
- [ ] **P2 (заморожено / опционально). Выделенный одноразовый runner.** Разброс VM GitHub (`1,55×`, например `coverage-3` +550 с, `serial-3` +18 мин) подтверждён на `51958043833`. Возвращаться к решению только если после Волны 3 и Этапа 5 разброс VM останется единственным блокером.

## Минимальная проверка и запреты

Сохранить пять настоящих последовательных повторов, три случайных порядка, `profile`, `coverage`, `load`, `faults` и реальные сроки восстановления Horizon. Запрещены подмена часов, ослабление изоляции, сокращение набора тестов без согласования, ослабление PHPStan, Squawk, Trivy, ShellCheck, порогов и CI gate.
