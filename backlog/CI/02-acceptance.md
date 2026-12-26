# 02. Приёмка оптимизации CI

[Замеры и критерии](README.md) · [План оптимизаций](01-optimization.md) · [Аудит тестов](03-test-relevance.md)

Оптимизации волны 1 объединены в [PR #50](https://github.com/axiomasoft/agelto/pull/50), merge SHA `24372cb1714c0c81308df1352e6e7ba7d2e55054`. На этом SHA [push CI 51560007724](https://github.com/axiomasoft/agelto/actions/runs/51560007724) завершился ошибкой `unit` и `CI gate`.

## Выполнено (26.12.2026)

1. **Причина отказа `unit` и `CI gate` на `24372cb17` установлена и исправлена** без ослабления проверок:
   - В `diagnostics-junit-unit-51560007724-1` (а также `51564377728` и `51565402016`) падал единственный тест из 2 396 — `Tests\Unit\Config\EnvExampleContractTest` (`tests/Unit/Config/EnvExampleContractTest.php:57`): `missing = ['PROCESS_CORE_TEST']` (переменная добавлена в `config/database.php:15` коммитом `92c3cf25e` из PR #50, но не отражена в `.env.example`).
   - В [PR #51](https://github.com/axiomasoft/agelto/pull/51) (`f4dbc0fb9`, merge SHA `26bbd8d32`) добавлена `# PROCESS_CORE_TEST=0` в `.env.example`, восстановлены 67 baselined SQL-выражений в 17 файлах без ослабления `history.py`, обновлены 6 устаревших `acceptance_inputs` (от `f732da075`) и пропатчен `kirschbaum-development/eloquent-power-joins` `4.4.0 -> 4.4.1` (`GHSA-x2qr-f49m-x39g`).
   - В [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`13539d239`, merge SHA `1bcc29b20`) точечно обновлён `nesbot/carbon` `3.16.1 -> 3.17.0` для двух advisory от 26.12.2026 11:54 UTC (`GHSA-5cvh-686p-h46c`, `GHSA-3hfg-7jjg-93f8`).
   - В [PR #53](https://github.com/axiomasoft/agelto/pull/53) (merge SHA `76196a838`) зафиксировано включение защиты `main` (ruleset `main-ci-gate`, ID `30558318`, обязательный статус-чек `CI gate`, `strict_required_status_checks_policy: true`).
2. **Обычный CI на `main` (`76196a838`) — зелёный с первой попытки:**
   - [push CI 51952880033](https://github.com/axiomasoft/agelto/actions/runs/51952880033): `success` (attempt 1), wall **11,6 мин** (698 с), сумма jobs **79,0 мин** (29 jobs), `CI gate: success`, `failed: []`.
   - На предыдущих запусках зафиксированы три флейка/дефекта под параллелизмом: `DocumentDemandTest` (`statement timeout` в `51949705538` attempt 1), `ReplayPhysicalTransportTest:33` (`TransportFailure` в `51943250583` attempt 1) и `timeout 30s` на `scheduler_smoke.py` под параллельной загрузкой `trivy-java-db` в `ci-images-check.sh` — перенесены в [01-optimization.md](01-optimization.md).
3. **Статус запуска `scope=full`:**
   - Репозиторий `axiomasoft/agelto` **публичный** (`private: false`, `visibility: public`), стандартные Linux-минуты GitHub Actions бесплатны. Запуск `scope=full` осознанно перенесён в отдельную сессию по оптимизации CI и аудиту тестов.
   - Логи исторических запусков от 22.12 — [51047990209](https://github.com/axiomasoft/agelto/actions/runs/51047990209) (база `474d34cdb`), [51063476394](https://github.com/axiomasoft/agelto/actions/runs/51063476394) (`20f0f3a93`) и [51076002865](https://github.com/axiomasoft/agelto/actions/runs/51076002865) (`2d58329c1`) — больше не отдаются GitHub API; сохранились длительности jobs и сводки в [measurements-20261222.md](measurements-20261222.md) и [pilot-20261222.md](pilot-20261222.md). Свежий `scope=full` на `main` нужен и для закрытия приёмки PR #50, и как чистый источник фазовых замеров и JUnit для волны 2 и аудита тестов.
   - Текущий вердикт: **GO с ограничениями** — обычный CI и защита `main` полностью зелёные; финальная приёмка `scope=full` открыта.

## Осталось

1. Запустить полный прогон на актуальном `main`:
   ```bash
   gh workflow run ci.yml --ref main -f scope=full
   ```
   Зафиксировать SHA, run ID, attempt, время очереди, wall time, критический путь, 5× `serial` (и медиану против лимита 60 мин), 3× `random`, `profile` (против 50 мин), 4× `coverage-shards` и их сумму (против 4 000 с), `coverage-merge` (глобальный ≥ 85,8%, критичные файлы ≥ 55%, дочерние PHP-процессы), `load (10/20)`, `release-quality`, фазовые тайминги (`71e4a4294`) и все отказы/флейки.
2. Сравнить с базовым [51047990209](https://github.com/axiomasoft/agelto/actions/runs/51047990209) по [методике](README.md) и вынести итоговый вердикт (GO без ограничений или точный список оставшихся блокеров бюджета).
3. Передать собранные JUnit и фазовые данные в волну 2 ([01-optimization.md](01-optimization.md)) и аудит тестов ([03-test-relevance.md](03-test-relevance.md)).
