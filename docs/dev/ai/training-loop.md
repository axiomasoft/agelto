---
audience: dev
type: explanation
status: living
---

# Обучающий контур

Контур от эталонного документа до строки в датасете локальной модели. Для каждого шага указано, зачем
он нужен и чем связан с соседним; точные контракты — в [извлечении смет](estimate-extraction.md).

```mermaid
flowchart TD
    Fixture["prc_ai_fixtures: эталон<br/>document_type + owner_document_type + type_profile"]
    Run["«Прогнать» на карточке эталона<br/>RunFixtureAnalysisAction"]
    Provision["WorkingCopyProvisioner: рабочая копия вне закупки"]
    Pipeline["Обычный конвейер: подготовка → скрининг → извлечение → публикация"]
    Result["«Результат»: вердикт, сводка, эталон рядом"]
    Spend["llm_provider_calls → расход<br/>LlmSpendChartWidget"]
    Reconcile["ai:cost-reconcile: сверка с биллингом"]
    EvalRun["estimate:eval:run<br/>EvalMetrics: F1 по полям, покрытие строк"]
    Diff["estimate:eval:diff: EstimateDiffReport"]
    Suggest["estimate:prompts:suggest<br/>PromptCritic → предложение pending"]
    Approve["«Правки инструкций»: решение человека"]
    Apply["ai:prompts:apply: файл + version; коммит и sync вручную"]
    Compare["estimate:eval:compare<br/>tune и holdout"]
    Export["estimate:dataset:export --format=sft или dpo"]

    Fixture --> Run --> Provision --> Pipeline --> Result
    Pipeline --> Spend --> Reconcile
    Result -->|"оператор нажал «Проверено»: GoldExampleRecorder"| Export
    Fixture --> EvalRun --> Diff --> Suggest --> Approve --> Apply
    Apply -->|"коммит + ai:prompts:sync"| EvalRun
    Diff --> Compare
```

## 1. Эталон

Реестр — `prc_ai_fixtures`, одно ядро для любого типа документа: `code`, `sha256`, `storage_path`,
`source_format` и две оси типа: `document_type` (фактический тип файла, он же ожидаемый вердикт скрининга
для негативных примеров) и `owner_document_type` (тип, чей анализатор владеет профилем). Профиль
(`type_profile jsonb`) валидирует анализатор владельца; для сметы это `class`, `form`,
`expected_estimates`, `expected_rows`, `gold_source`. В панели профиль редактируется обобщённым
JSON-редактором, поэтому второй тип документа не требует правки экрана.

[Структура корпуса и добавление примера](../runbooks/document-corpus.md).

Реестр — проекция манифеста `resources/corpus/estimates/manifest.json` (источник истины — git). Свежая БД
восстанавливается без платных вызовов тремя командами:

1. `estimate:fixtures:import` — манифест → файлы эталонов → `prc_ai_fixtures` (идемпотентно по `sha256`);
2. `estimate:gold:import --prepare` — рабочие копии вне закупки и `prc_ai_dataset_examples` из
   `<КОД>.gold.json` и `<КОД>.screening.json` (`source=deterministic`);
3. `estimate:fixtures:verify` — сверка манифеста, диска и реестра, ничего не правит.

Если манифест пуст или не читается, это повод для эскалации, а не для ручной сборки корпуса.

## 2. Прогон и результат

Кнопка «Прогнать» на карточке эталона (`ViewFixture`, право `AnalysisPermission::Create`, видна, если нет
активного прогона) вызывает `RunFixtureAnalysisAction::run()`: создаёт рабочую копию через
`WorkingCopyProvisioner`, проверяет, что нет активного прогона, и либо повторяет последний принятый
анализ, либо ставит подготовку документа в очередь. Дальше документ идёт тем же путём, что и при
сборе закупок.

Вкладка истории прогонов показывает статус, время, длительность и токены и цену из слепка прогона
(без пересчёта на лету; нет данных — подпись «нет данных», а не ноль). Окно «Результат» показывает вердикт
первичного анализа, сводку анализатора (общий рендер без знания предметной области) и эталон рядом с
предсказанием; править эталон отсюда нельзя.

## 3. Расход

Каждый вызов (`llm_provider_calls`) несёт токены и стоимость; итог сворачивается в слепок анализа и прогона.
На главной странице админки виджет `LlmSpendChartWidget` показывает расход по дням в разрезе провайдера
и модели. Сверка с реальным биллингом — `ai:cost-reconcile {--from} {--to} {--file}`
([runbook](../runbooks/billing-reconcile.md); взгляд оператора — [дашборд расхода](../../operators/how-to/read-spend-dashboard.md)).

## 4. Оценка и разбор расхождений

`estimate:eval:run --task=extraction` прогоняет текущий конвейер по всем эталонам с gold-примером и
сравнивает результат с `gold.estimates[]` (`EvalMetrics`): точность, полнота и F1 по полям, покрытие строк,
паспорт и итоги. Результат — агрегат `prc_ai_eval_runs` и построчные `prc_ai_eval_results`.
`estimate:eval:diff --code=<КОД>` строит `EstimateDiffReport`: сопоставление смет (по номеру, адресу, позиции),
расхождения строк (`missing`, `extra`, `field_mismatch`), паспорта и итогов, отдельную проверку арифметики
предсказания и gold. Полный набор проверок и условия отказа — в [Golden Eval Gate](golden-eval-gate.md).

## 5. Патч промта

`estimate:prompts:suggest --code=<КОД> --step=<шаг>` собирает diff-отчёт и текущую композицию шага, зовёт
`PromptCritic` и заводит предложение (`pending`): `prompt_patch` или `correction_hint`. Решает только человек на
экране «Правки инструкций»; одобренное не значит применённое: запись показывает команду
`ai:prompts:apply <id>`, а коммит файла и `ai:prompts:sync` выполняются вручную
([промты](prompts.md#очередь-предложении-и-критик)).

## 6. Что значит «стало лучше»

Эталоны делятся на `tune` и `holdout` (`resources/corpus/estimates/eval-splits.json`, `estimate:eval:run --write-splits`,
по оси формы). `estimate:eval:compare --base=<id> --candidate=<id> --criterion=patch|no-regression|noise-aware`
сравнивает два прогона числом. Для критерия `patch` одновременно: рост F1 на `tune` не меньше 0,01; падение F1 на
`holdout` не больше 0,005; падение покрытия строк на `holdout` не больше 0,005; падение по отдельному эталону не
больше 0,05 F1 (`EvalGateEvaluator`).

## 7. Датасет для локальной модели

`estimate:dataset:export --format=sft|dpo` выгружает `prc_ai_dataset_examples` в chat-JSONL; шаблон чата целевой
модели в экспорт не входит. Вход строит один `DatasetInputBuilder` (текст представления, а не ссылка). Запись
экспортируется, только если `source='deterministic'` или `verified_at` заполнено: непроверенный вывод модели в
датасет не попадает. SFT берёт последнюю версию gold для пары «документ + задача»; DPO строит пару `chosen`
(gold) и `rejected` (вывод предыдущего анализа записи) — она есть только у записей `source='corrected'`.

## Ограничения

- Обучение локальной модели не входит в систему; экспорт готовит вход ([задел](local-llm-training.md)).
- Экспортируется только задача извлечения; скрининг не выгружается.
- Документ с текстом больше `ai.dataset_export.max_input_chars` (по умолчанию 300 000 символов) пропускается
  целиком, а не режется на строки.
- `estimate:dataset:import` создаёт рабочую копию эталона собственной реализацией, не через
  `WorkingCopyProvisioner`.

## Смежное

- [Извлечение смет](estimate-extraction.md), [промты](prompts.md), [выбор представления входа](../adr/0010-input-representation.md).
- Операторские шаги: [прогон эталона](../../operators/how-to/run-fixture-analysis.md), [расходы](../../operators/how-to/read-spend-dashboard.md),
  [промты](../../operators/how-to/manage-prompts.md), [проверка анализа](../../operators/how-to/check-ai-analysis.md),
  [ревью сметы](../../operators/how-to/review-estimate.md).
