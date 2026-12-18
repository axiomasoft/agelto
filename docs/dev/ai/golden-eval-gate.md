---
audience: dev
type: reference
status: living
---

# Golden Eval Gate

Golden Eval Gate (`GoldenEvalGateService`) прогоняет кандидата — инструкцию (промт), словарь
парсинга или политику маршрутизации — по эталонным сметам и решает, не стал ли результат хуже.
Гейт закрывается при любом сомнении: нет данных, симуляция, утечка контрольной выборки или
регрессия.

## Данные

[Подготовка корпуса и локальная проверка](../runbooks/document-corpus.md).

| Что | Где |
|:--|:--|
| Реестр эталонных файлов | таблица `prc_ai_fixtures`, манифест `resources/corpus/estimates/manifest.json` |
| Эталонные ответы (`gold`) | `resources/corpus/estimates/gold/<КОД>.gold.json` в git; примеры датасета — `prc_ai_dataset_examples` |
| Разбиение на `tune` и `holdout` | `resources/corpus/estimates/eval-splits.json` (`ai.fixtures.splits_path`) |
| Результаты прогонов | `prc_ai_eval_runs` и результаты по примерам |

`holdout` — контрольная выборка: на ней нельзя подбирать правки. Разбиение пересобирается
командой `estimate:eval:run --write-splits`.

## Что считается

Метрики считаются в BCMath: точность, полнота и F1 по строкам, покрытие строк, точное
совпадение итога до копейки, совпадение налогового режима, F1 по ресурсам, паспорту и
нормативной базе, стоимость и задержка. Для скрининга — отдельные метрики классификации.

## Условия отказа

Допуск запрещён (`reject`), если выполняется любое из условий:

- прогон — симуляция (`--dry-run`) или данных недостаточно;
- нет метрик, закреплённого набора версий промтов или `rules_hash`;
- датасет пуст или ни один пример не оценён успешно;
- нет файла разбиения, `holdout` пуст или пересекается с `tune`, есть утечка по общим
  версиям документов;
- на `holdout` нет оценённых примеров, метрика пропала или стала хуже, чем в базовом прогоне
  (`baseline`), или хуже стал отдельный эталон.

Полный прогон идёт через `SmartTargetResolver`, поэтому на него действуют те же лимиты расходов
и квоты, что и на боевые вызовы. Прогон дедуплицируется по отпечатку (кандидат, датасет,
правила); `--force` запускает заново.

## Запуск

Из админ-панели: действие «Прогнать на эталонах» на карточках инструкции, словаря и политики
маршрутизации (нужно право `AnalysisPermission::Create`; роли «Оператор» и «Супер-администратор»).
Из консоли:

```bash
php artisan estimate:eval:run --task=extraction --split=all --gate --queue
php artisan estimate:eval:run --prompt-id=<ID> --split=holdout
php artisan estimate:eval:run --dictionary-id=<ID>
php artisan estimate:eval:run --routing-policy-id=<ID>
php artisan estimate:eval:compare --base=<ID> --candidate=<ID> --criterion=patch
php artisan estimate:eval:diff --code=<КОД эталона>
```

| Опция `estimate:eval:run` | Назначение |
|:--|:--|
| `--task` | `extraction` (по умолчанию) или `screening` |
| `--split` | `tune`, `holdout` или `all` |
| `--limit` | Ограничить число эталонов |
| `--queue` | Выполнить как `EvalRunJob` в очереди порциями |
| `--gate` | Код выхода 0 только при вердикте «допуск» |
| `--dry-run` | Пустой прогон без LLM; гейт его не пропустит |
| `--force` | Игнорировать дедупликацию по отпечатку |
| `--dataset-version` | Метка версии датасета (по умолчанию `AI_EVAL_DATASET_VERSION`, `v1`) |
| `--run-id` | Заранее созданная запись `EvalRun` |
| `--write-splits` | Пересобрать `eval-splits.json` и выйти |

Результат прогона хранится в `prc_ai_eval_runs`: `ci_status`, метрики и вердикт
(`metrics.gate`: `verdict`, `passed`, `reasons`, `deltas`). Отдельного экрана для прогонов нет:
сравнивайте их командами `estimate:eval:compare` (режимы `patch`, `no-regression`, `noise-aware`)
и `estimate:eval:diff`. Эталонами и датасетом управляют команды `estimate:fixtures:*`,
`estimate:gold:*` и `estimate:dataset:*` ([команды](../commands.md)).

Гейт — проверка, а не замок: активация инструкции, словаря или политики в панели от вердикта
не зависит, решение остаётся за человеком. О качестве на реальных данных вердикт говорит
только при непустом реальном эталонном корпусе.
