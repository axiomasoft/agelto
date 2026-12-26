# 02. Приёмка оптимизации CI

Оптимизации объединены в [PR #50](https://github.com/axiomasoft/agelto/pull/50), merge SHA `24372cb1714c0c81308df1352e6e7ba7d2e55054`. На этом SHA [push CI 51560007724](https://github.com/axiomasoft/agelto/actions/runs/51560007724) завершился ошибкой `unit` и `CI gate`. До этого [push CI 51558894023](https://github.com/axiomasoft/agelto/actions/runs/51558894023) на `6006afe9b` прошёл. Эти запуски не подтверждают успешную полную приёмку объединённого SHA.

## Выполнено (26.12.2026)

1. **Причина отказа `unit` и `CI gate` на `24372cb17` установлена и исправлена** без ослабления проверок:
   - В `diagnostics-junit-unit-51560007724-1` (а также `51564377728` и `51565402016`) падал единственный тест из 2396 — `Tests\Unit\Config\EnvExampleContractTest` (`tests/Unit/Config/EnvExampleContractTest.php:57`): `missing = ['PROCESS_CORE_TEST']` (добавлена в `config/database.php:15` коммитом `92c3cf25e` из PR #50, но не отражена в `.env.example`).
   - В [PR #51](https://github.com/axiomasoft/agelto/pull/51) (`f4dbc0fb9`, merge SHA `26bbd8d32`) добавлена `# PROCESS_CORE_TEST=0` в `.env.example`, восстановлены 67 baselined SQL-выражений в 17 файлах без ослабления `history.py`, обновлены 6 устаревших `acceptance_inputs` (от `f732da075`) и пропатчен `kirschbaum-development/eloquent-power-joins` `4.4.0 -> 4.4.1` (`GHSA-x2qr-f49m-x39g`).
   - В [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`13539d239`, merge SHA `1bcc29b20`) точечно обновлён `nesbot/carbon` `3.16.1 -> 3.17.0` для двух advisory от 26.12.2026 11:54 UTC (`GHSA-5cvh-686p-h46c`, `GHSA-3hfg-7jjg-93f8`).
   - **Обычный CI на `main` (`1bcc29b20fc592f66c0c04c7caad29438171ba89`) — зелёный:** [push CI 51949705538](https://github.com/axiomasoft/agelto/actions/runs/51949705538) (attempt 2, `CI gate: success`, `failed: []`). На attempt 1 был единичный таймаут `DocumentDemandTest` (10 000 строк под 4 параллельными воркерами `tests (5)`), на PR #51 attempt 1 — единичный флейк `ReplayPhysicalTransportTest:33` и `timeout 30s` на `scheduler_smoke.py` под параллельной загрузкой `trivy-java-db`.
   - Текущий вердикт по задаче: **GO с ограничениями** — обычный CI и защита `main` полностью зелёные; сравнительный полный прогон (`scope=full`) против `51047990209` не запускался без отдельной команды владельца из-за стоимости платных минут.

## Осталось

1. По решению владельца запустить полный прогон для сравнительных замеров с [базовым full 51047990209](https://github.com/axiomasoft/agelto/actions/runs/51047990209) по [методике](README.md):
   ```bash
   gh workflow run ci.yml --ref main -f scope=full
   ```
   Зафиксировать SHA, attempt, состав проверок, время очереди, критический путь, длительности шардов, медиану serial, сумму покрытия и runner-минуты; указать отказы и отмены.
2. Проверить бюджеты и полноту покрытия, включая дочерние процессы, на итоговом SHA.
3. Закрыть итоговый GO без ограничений (или зафиксировать оставшиеся риски). Отдельная задача — [аудит актуальности тестов](03-test-relevance.md); также стоит учесть нестабильность под параллельной нагрузкой (`DocumentDemandTest`, `ReplayPhysicalTransportTest`, `timeout 30s` на `scheduler_smoke.py`).
