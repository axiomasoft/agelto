# 07a · Требовать успешный CI gate для main

[P1 · Качество](README.md) · Ответственный за настройки репозитория Agelto

## Что проверено

22.12.2026 GitHub для `axiomasoft/agelto` вернул `protected=false` у `main`, пустой список применимых правил и `Branch not protected` для классической защиты. В [CI](../../.github/workflows/ci.yml) уже есть задача с именем `CI gate` для `pull_request`, `merge_group` и push в `main`. Она проверяет обязательные результаты по [плану](../../docker/scripts/ci/plan.py). Пока правила нет, красный итог не препятствует прямой записи в ветку.

Перед проверкой зелёного сценария сверить состояние базовой ветки. На `294c61966` в изолированной копии [DocsIntegrityTest](../../tests/Unit/Docs/DocsIntegrityTest.php) обнаружил, что [ADR 0013](../../docs/dev/adr/0013-process-attempts-retention-strategy.md) недостижим из оглавления. Текущую базовую ветку нужно проверить заново.

## Что сделать

1. Сохранить исходные настройки и получить имена проверок на недавнем PR. Сверить точное имя итоговой проверки и приложение, которое её публикует. Проверить, какие боты и процессы пишут прямо в `main`, включая сценарии с пропуском CI.
2. Настроить для `main` слияние через PR с обязательным `CI gate` от GitHub Actions. Проверить действующие правила организации и исключения. Исключить обычный прямой push в обход проверки. Зафиксировать согласованный порядок экстренного доступа.
3. Оставить выбор отдельных заданий за планом. Условные `e2e`, `rust` и [ручной TIA baseline](../../docs/dev/ci.md) нельзя требовать для каждого PR. Сохранить действующий [CD по SHA](../../docs/dev/runbooks/production-deploy.md).
4. Добавить в [инструкцию CI](../../docs/dev/ci.md) способ сверить правило после переименования workflow, восстановить предыдущие настройки и диагностировать отсутствие результата для текущего SHA.

## Статус выполнения (26.12.2026)

- **Правила до включения:** `branches/main` → `{"protected":false,"protection":{"enabled":false,"required_status_checks":{"checks":[],"contexts":[],"enforcement_level":"off"}}}`, `rules/branches/main` → `[]`, `rulesets` → `[]`.
- **Созданный ruleset:** `main-ci-gate` (ID `30558318`, `enforcement: active`, `target: branch`, `refs/heads/main`, без `bypass_actors`):
  - `deletion`
  - `non_fast_forward`
  - `pull_request` (`required_approving_review_count: 0`, `allowed_merge_methods: ["merge","squash","rebase"]`)
  - `required_status_checks` (`strict_required_status_checks_policy: true`, `required_status_checks: [{"context":"CI gate","integration_id":15368}]` — GitHub Actions)
- **Правила после включения:** `branches/main` → `protected: true`; `rules/branches/main` возвращает 4 активных правила от `ruleset_id: 30558318`. Условные задания (`e2e`, `rust`, `schema`, `coverage-shards`) и ручной `tia-baseline` в правило не включены; выбор остаётся за [plan.py](../../docker/scripts/ci/plan.py).
- **Проверенные прогоны и PR:**
  - [PR #51](https://github.com/axiomasoft/agelto/pull/51) (`f4dbc0fb9`) → зелёный [CI 51943250583](https://github.com/axiomasoft/agelto/actions/runs/51943250583) (attempt 2), слит в `26bbd8d32`.
  - [CI skip canary 51947852247](https://github.com/axiomasoft/agelto/actions/runs/51947852247) → `success` (подтверждён отказ gate при пропуске обязательного `e2e`).
  - [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`13539d239`, `nesbot/carbon 3.17.0`): сразу после открытия `mergeStateStatus: BLOCKED` до `CI gate`, после зелёного [CI 51947967443](https://github.com/axiomasoft/agelto/actions/runs/51947967443) → `CLEAN`, слит в `1bcc29b20`.
  - Push [CI 51949705538](https://github.com/axiomasoft/agelto/actions/runs/51949705538) (attempt 2) на `1bcc29b20` → `success` (`CI gate`), [Production CD 51951171557](https://github.com/axiomasoft/agelto/actions/runs/51951171557) → `skipped` (`PRODUCTION_AUTO_DEPLOY` не задана).
  - Markdown-only [PR #53](https://github.com/axiomasoft/agelto/pull/53) (`b9f0698c4`): сразу после открытия `BLOCKED`, затем [CI 51952175112](https://github.com/axiomasoft/agelto/actions/runs/51952175112) (`CI gate: success`, `e2e`/`rust`/`tests`/`faults`/`load`/`build-security` — `skipped`) → `CLEAN`; повторный коммит сбрасывает статус обратно в `BLOCKED` до нового `CI gate`.
- **Документация:** раздел `## Защита ветки main` в [docs/dev/ci.md](../../docs/dev/ci.md) (откат, переименование, диагностика отсутствующего статуса) актуален.

## Приёмка

- [x] Приложены обезличенные данные о правилах до и после. Для обычного участника недоступно слияние с ожидающим, отсутствующим, отменённым или неуспешным итогом (`mergeStateStatus: BLOCKED` проверен на PR #52 и markdown-only PR #53).
- [x] На тестовом PR смена SHA требует нового результата (проверено повторным коммитом в PR #53). На PR только с Markdown успешный итог допускает слияние без ожидания пропущенных по плану заданий (`51952175112` → `CLEAN`).
- [x] Отрицательный сценарий с пропуском обязательного задания проверяется [канарейкой CI](../../.github/workflows/ci-canary.yml) (`51947852247` — `success`). Отдельно проверена реальная блокировка в GitHub. Для проверки не нужно сливать неисправный код.
- [x] При использовании очереди слияния итог доступен и для `merge_group`. Правило не запускает деплой (`Production CD` — `skipped`).

## Проверка

```bash
gh api repos/axiomasoft/agelto/branches/main --jq '{protected, protection}'
gh api repos/axiomasoft/agelto/rules/branches/main
bash docker/tests/ci-contract.sh
```

Контракт в репозитории проверяет поведение CI. Приложить к нему ссылки на проверенные PR и результат проверки правил ветки.
