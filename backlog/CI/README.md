# Ускорение Agelto CI

[Бэклог](../README.md) · [Правила CI](../../docs/dev/ci.md) · [Изолированный стенд](../../docs/dev/runbooks/process-test-rig.md)

Цель — быстрее получать достоверный результат при том же составе проверок. Волна 1 оптимизаций объединена в `main` ([PR #50](https://github.com/axiomasoft/agelto/pull/50)) и стабилизирована в [PR #51](https://github.com/axiomasoft/agelto/pull/51)–[#53](https://github.com/axiomasoft/agelto/pull/53). Остались контрольный прогон `scope=full` на `main`, волна 2 оптимизаций и аудит актуальности тестов.

## Карта задач и актуальность (на 26.12.2026)

| Файл | Статус | Что внутри |
| --- | --- | --- |
| [02-acceptance.md](02-acceptance.md) | **Закрыто: GO с ограничениями** | Контрольный `scope=full` [51958043833](https://github.com/axiomasoft/agelto/actions/runs/51958043833) на `f9169e47d`: wall 78,12 мин (−51,7%), медиана `serial` 52,48 мин (PASS), 0 функциональных падений, 86,7% покрытия; остаются дефициты `coverage` (+652,1 с) и `profile` (+10,14 мин). |
| [01-optimization.md](01-optimization.md) | **Волна 2 объединена в `main`** | Исправлены 4 флейка/дефекта CI (`ci-images-check.sh`, `DocumentDemandTest`, `ReplayPhysicalTransportTest`, `shards.json`) и перенесены 53 standalone Unit-файла; параллельный `ci-unit` (`rig.py`) отложен до закрытия бюджета покрытия `<= 4 000 с`. |
| [03-test-relevance.md](03-test-relevance.md) | **Этап 1 объединён в `main`** | Доказательный аудит 896 файлов (5 370 объявлений, 7 606 исполнений JUnit), эксперименты с дефектами C1–C3, теги `permanent-core` / `frozen-unidock-layer` и ранжированная таблица экономии. |
| [measurements-20261222.md](measurements-20261222.md) | Исторические замеры (22.12.2026) | Архивный контекст до merge PR #50. |
| [pilot-20261222.md](pilot-20261222.md) | Исторические замеры (22.12.2026) | Архивный отчёт пилота до merge PR #50. |

## Текущее состояние и базовые цифры

- Репозиторий `axiomasoft/agelto` — **публичный** (`visibility: public`, `private: false`), стандартные Linux-минуты GitHub Actions бесплатны. Запуск `scope=full` не ограничен стоимостью минут.
- Волна 1 объединена в [PR #50](https://github.com/axiomasoft/agelto/pull/50) (`24372cb17`), стабилизирована в [PR #51](https://github.com/axiomasoft/agelto/pull/51) (`26bbd8d32`), [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`1bcc29b20`) и [PR #53](https://github.com/axiomasoft/agelto/pull/53) (`76196a838`).
- Актуальный обычный `push` CI на `main` (`76196a838`): [run 51952880033](https://github.com/axiomasoft/agelto/actions/runs/51952880033) — `success` с первой попытки, wall **11,6 мин** (698 с), сумма jobs **79,0 мин** (29 jobs). Самые долгие jobs: `unit` (6,6 мин), `tests (1)` (6,4 мин), `faults (2)` (6,4 мин), `faults (3)` (6,0 мин), `faults (1)` (5,9 мин), `build-security` (5,8 мин) → `e2e` (4,4 мин).
- Базовый `scope=full` до PR #50: [run 51047990209](https://github.com/axiomasoft/agelto/actions/runs/51047990209) (`474d34cdb`, 22.12) — wall **161,85 мин** (включая **58,4 мин** стартовой очереди; чистое исполнение **103,42 мин**), сумма jobs **904,0 мин**, `serial-1..5` (`.milliseconds`) **59,30 / 66,16 / 59,98 / 85,76 / 65,21 мин** (медиана **65,21 мин**), `profile` **97,88 мин** (failure), сумма 4 шардов покрытия **6 836,181 с** (113,9 мин) против эффективного лимита **4 000 с** (66 мин 40 с).
- Промежуточный `scope=full` кандидата PR #50: [run 51076002865](https://github.com/axiomasoft/agelto/actions/runs/51076002865) (`2d58329c1`, 22.12) — wall **81,0 мин**, `serial-1..5` **48,5–60,2 мин**, `profile` **58,7 мин** — завершился ошибкой в `release-sample` до фикса `EnvExampleContractTest` в PR #51. Честного зелёного `scope=full` на объединённом `main` ещё нет.
- Актуальные веса [tests/.pest/shards.json](../../tests/.pest/shards.json) (обновлено по `51958043833`): **895 классов**, суммарный вес покрытия **4 535,3 с (75,6 мин)** — `Feature` **3 320,1 с (73,2%)**, `Integration` **712,7 с (15,7%)**, `Unit` **502,5 с (11,1%)**. Добавлен `TypedIdentifiersTest` (`LoadTest` — отдельный release-набор), предупреждение `WARN ... out of date` устранено.

### Где действует бюджет

По [проверке бюджета](../../docker/scripts/check-release-quality.py) требуется запас `max(1,5 × время, время + 5 с)`. При [текущих лимитах](../../tests/performance-budget.json):
- медиана `serial` (из 5 запусков): `5 400 000 мс` → эффективный лимит **≤ 60 мин**;
- `profile`: `4 500 000 мс` → эффективный лимит **≤ 50 мин**;
- сумма 4 шардов `coverage`: `6 000 000 мс` → эффективный лимит **≤ 66 мин 40 с (4 000 с)**;
- пороги покрытия: `global_statement_floor: 85.8%`, `critical_file_floor: 55%` по 15 критичным файлам.

Старая сумма покрытия `6 836,181 с` требует значительного сокращения суммарной работы, а не только балансировки шардов. Балансировка снижает максимум критического пути, но не сумму.

### Цели и методика сравнения

| Метрика | Ориентир | Как проверить |
| --- | ---: | --- |
| Точечное воспроизведение | 10–60 с | Отдельно указать время подготовки стенда |
| Быстрые проверки | 2–4 мин | От старта первого задания до `fast-gate` |
| Обычный CI | 7–10 мин | От старта до успешного `CI gate` |
| Полный CI | 40–55 мин | От старта до успешного `CI gate` при сохранении всех бюджетов |

Для каждого сравнения записывать SHA, run ID, attempt, класс исполнителя, состояние кеша, ожидание в очереди до первого задания, время до gate, критический путь с зависимостями и сумму минут исполнителей. Не считать ускорением пропущенные задания, отмену или раннее падение.

## Промпт для новой сессии

```text
Выполни приёмку полного CI, анализ/оптимизацию скорости CI и аудит актуальности тестов Agelto по backlog/CI/.

Сначала прочитай из main (не переключай живое дерево /home/vostrikov/projects/agelto/agelto — оно должно остаться на feat/unidock-integration):
- AGENTS.md
- .agents/guidelines.md
- docs/dev/runbooks/live-development.md
- backlog/CI/README.md
- backlog/CI/01-optimization.md
- backlog/CI/02-acceptance.md
- backlog/CI/03-test-relevance.md

Правила работы:
1. До и после работы проверь docker ps и php artisan process:daemon <роль> --health для relay, reconcile, feed, project (через scripts/ops/eis-local) и process:status. Паузы acquisition и documents не снимай, dev БД не сбрасывай, audit/ не трогай, хостовый vendor/ не перезаписывай.
2. Все правки в main — только в отдельном git worktree от main и через PR (на main активна защита ruleset main-ci-gate, ID 30558318). Не ослабляй PHPStan, Squawk, Trivy, ShellCheck, пороги покрытия, бюджеты времени, 5 serial, 3 random, profile, coverage, faults, load и CI gate.
3. Репозиторий axiomasoft/agelto публичный, стандартные Linux-минуты GitHub Actions бесплатны.

Выполни 3 трека по порядку:

Трек 1 (backlog/CI/02-acceptance.md) — приёмка scope=full на актуальном main:
- Запусти `gh workflow run ci.yml --ref main -f scope=full`.
- Собери артефакты JUnit, фазовые тайминги app/DB (71e4a4294) и отчёт покрытия (включая дочерние PHP-процессы).
- Сравни с базовым 51047990209 и бюджетами tests/performance-budget.json (serial медиана <= 60 мин, profile <= 50 мин, сумма coverage <= 4000 с, global >= 85.8%, critical >= 55%).
- Зафиксируй SHA, run ID, attempt, очередь, wall time, критический путь, runner-минуты и вердикт приёмки PR #50 (GO / GO с ограничениями / NO-GO).

Трек 2 (backlog/CI/01-optimization.md, Волна 2) — оптимизация и устранение флейков CI:
- На данных свежего scope=full и routine CI (51952880033, 11.6 мин) разбери главные пожиратели времени: загрузка Laravel + построение реестров Proxyma и AzGuard под PCOV, Unit-тесты на полном Laravel, топ Feature-классы и дефицит бюджета покрытия (4000 с).
- Проверь и подготовь безопасные точечные исправления для 4 наблюдённых проблем:
  1) docker/scripts/ci-images-check.sh (повторная параллельная загрузка trivy-java-db ~974 МиБ в очередях a/b → таймаут 30s scheduler_smoke.py);
  2) tests/Feature/Procurement/Process/Liveness/DocumentDemandTest.php (statement timeout PostgreSQL на 10 000 ссылок под 4-процессным параллелизмом);
  3) tests/Feature/Procurement/Network/Proxyma/ReplayPhysicalTransportTest.php:33 (транзиентный TransportFailure под параллелизмом);
  4) tests/.pest/shards.json (обновить веса по свежему scope=full и убрать предупреждение out of date для LoadTest и TypedIdentifiersTest).
- Проверь критический путь routine CI (unit 6.6 мин, tests/faults, build-security -> e2e).

Трек 3 (backlog/CI/03-test-relevance.md) — доказательный аудит актуальности и полезности тестов:
- Проведи инвентаризацию 896 *Test.php файлов (~5396 объявлений test()/it(), 7258+ исполнений JUnit), сверив перечисление Pest с JUnit свежего scope=full, coverage и routine.
- Начни с самых дорогих Feature-областей (Document, Extraction, Process, Acquisition, Network, Llm/Routing) и тяжёлых Unit-классов.
- Разложи находки по категориям A (оставить) / B (удешевить без потери покрытия) / C (объединить/параметризовать/убрать дубль) / D (кандидат на вывод/retire) и пометь каждый кластер тегом permanent-core или frozen-unidock-layer (не предлагать удаление уникальных регрессий замороженного слоя до паритета unidock).
- Проверь совместимость с tests/Fixtures/ProcessCore/original-executed-scenarios.json, scenario-transfers.json (ScenarioTransfersInventoryTest) и порогами покрытия (85.8% / 55%).
- Приложи воспроизводимый скрипт (без секретов и содержимого документов), доказательства (для каждого C/D — эксперимент/регрессия) и ранжированную таблицу экономии отдельно для JUnit, суммы покрытия и критического пути.
- ВАЖНО: на первом этапе тесты НЕ удаляй и CI gate НЕ меняй — все удаления и объединения вынеси на согласование владельца в отчёте.

В конце убери временные worktree/стенды, перепроверь здоровье agelto_dev и дай короткий отчёт с результатами всех трёх треков, ссылками на прогоны/артефакты/PR и списком решений, требующих согласования.
```
