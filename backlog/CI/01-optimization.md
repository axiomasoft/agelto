# 01. Оптимизация CI: итоги волны 1 и план волны 2

[Замеры и критерии](README.md) · [Приёмка](02-acceptance.md) · [Аудит тестов](03-test-relevance.md)

Устаревший промпт от 22.12 по ветке `perf/ci-release-latency` снят — ветка объединена в `main` через [PR #50](https://github.com/axiomasoft/agelto/pull/50) и удалена. Актуальное задание для следующей сессии находится в [README.md](README.md#промпт-для-новой-сессии).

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

Стабилизация после PR #50: [PR #51](https://github.com/axiomasoft/agelto/pull/51) (починка `EnvExampleContractTest`, SQL-границы, `acceptance_inputs`, `eloquent-power-joins` `4.4.1`), [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`nesbot/carbon` `3.17.0`), [PR #53](https://github.com/axiomasoft/agelto/pull/53) (актуализация доков и защита `main`).

## Волна 2 — актуальные приоритеты оптимизации и надёжности

- [ ] **P0. Снять актуальный профиль полного CI на `main`.** Проанализировать фазовые тайминги (`71e4a4294`: загрузка Laravel, подготовка БД, тело тестов, PCOV) и JUnit из свежего `scope=full` ([02-acceptance.md](02-acceptance.md)) до внесения новых оптимизаций.
- [ ] **P0. Снизить стоимость загрузки Laravel и закрыть дефицит суммы покрытия (4 000 с).**
  - Отдельно профилировать построение реестров Proxyma и AzGuard: в локальном профиле [pilot-20261222.md](pilot-20261222.md) на два вызова ушло 7,06 из 11,46 с создания приложения под PCOV. Не разделять изменяемые контейнеры между тестами.
  - Проверить оставшиеся Unit-тесты, поднимающие полный Laravel (`tests/Unit` в [shards.json](../../tests/.pest/shards.json) занимает **863,5 с**, в том числе `ProxymaOwnershipBoundaryTest` 22,1 с, `CanonicalUnitTest` 17,6 с, `EnumPresentationTest` 11,5 с, `PiiRedactorTest` 9,3 с).
  - Разобрать самые дорогие Feature-классы: `AgentHubAsyncDialogueExtractionTest` (255,5 с), `PrepareStageDispatcherTest` (110,3 с), `BlobRetentionGcTest` (92,2 с), `RoutingGoldenParityTest` (87,1 с), `DownloadHandlerTest` (84,3 с), `AnalysisReuseIntegrityTest` (78,8 с).
  - Сохранить формулу бюджета и контроль покрытия дочерних процессов.
- [ ] **P0. Провести аудит актуальности и пересечений тестов.** См. [03-test-relevance.md](03-test-relevance.md): 75,4% веса покрытия приходится на 614 Feature-файлов; это главный долгосрочный рычаг ускорения ~60-минутного полного CI.
- [ ] **P1. Исправить наблюдённые флейки и дефекты CI (26.12.2026):**
  1. [docker/scripts/ci-images-check.sh](../../docker/scripts/ci-images-check.sh): `trivy image --download-db-only` скачивает только основную БД, после чего очереди `a` и `b` параллельно скачивают `trivy-java-db` (~974 МиБ дважды), перегружая runner и срывая `timeout 30s python3 docker/scripts/ci/scheduler_smoke.py` (PR #51 attempt 1). Предзагрузить/раздать `java-db` однократно (или исключить повторную загрузку без ослабления сканирования) и проверить запас по таймауту `scheduler_smoke.py`.
  2. [DocumentDemandTest.php](../../tests/Feature/Procurement/Process/Liveness/DocumentDemandTest.php) (10 000 ссылок): `statement timeout` PostgreSQL под 4-процессным параллелизмом `tests (5)` (run `51949705538` attempt 1).
  3. [ReplayPhysicalTransportTest.php](../../tests/Feature/Procurement/Network/Proxyma/ReplayPhysicalTransportTest.php) (`authenticated CONNECT delimiters`, строка 33): транзиентный `TransportFailure` под 4-процессным параллелизмом `tests (2)` (run `51943250583` attempt 1).
  4. [tests/.pest/shards.json](../../tests/.pest/shards.json): обновить веса после свежего `scope=full` и устранить предупреждение `out of date` (отсутствуют `LoadTest` и `TypedIdentifiersTest`).
- [ ] **P1. Сократить критический путь обычного CI (11,6 мин → 7–10 мин).** Разобрать, почему `unit` занял 6,6 мин в [51952880033](https://github.com/axiomasoft/agelto/actions/runs/51952880033) (самый долгий одиночный job), сбалансировать 6 шардов `tests` (4,4–6,4 мин) и 3 шарда `faults` (5,9–6,4 мин), оценить цепочку `build-security` (5,8 мин) → `e2e` (4,4 мин).
- [ ] **P2 (заморожено / опционально). Выделенный одноразовый runner.** Пока репозиторий публичный и стандартные минуты GitHub Actions бесплатны, приоритет у оптимизации тестов, загрузки Laravel и PCOV. Возвращаться к расчёту/пилоту саморазвёртываемых одноразовых VM (описан в [measurements-20261222.md](measurements-20261222.md)) только если после оптимизаций главным блокером бюджета останется разброс скорости VM GitHub. Не регистрировать runner и не менять инфраструктуру без отдельного решения.

## Минимальная проверка и запреты

Запускай подходящие к изменениям короткие проверки в изолированном дереве. Для workflow обязателен `bash docker/tests/ci-contract.sh`, для shell — ShellCheck. Для БД используй `make core-test-file TEST_FILE=tests/Feature/Support/TestDatabaseBaselineTest.php` и аналогично `WrapperlessTestDatabaseTest.php`. Добавляй отрицательные примеры к изменённым контрактам. Отдельно фиксируй непроверенные предположения.

Сохранить пять настоящих последовательных повторов, три случайных порядка, `profile`, `coverage`, `load`, `faults` и реальные сроки восстановления Horizon. Запрещены подмена часов, ослабление изоляции, сокращение набора тестов без согласования, обход планировщика, повторное использование результатов чужого SHA, ослабление PHPStan, Squawk, Trivy, ShellCheck, порогов и CI gate.
