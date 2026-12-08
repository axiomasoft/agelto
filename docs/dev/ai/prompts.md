---
audience: dev
type: explanation
status: living
---

# Промт-система

Системная инструкция каждого шага собирается из версионируемых файлов репозитория, операторских
дополнений и словарей из БД. Результат детерминирован: он образует кэшируемый префикс запроса и
хеш правил `rules_hash`.

```mermaid
flowchart LR
    F[Файлы resources/**/ai/prompts] -- ai:prompts:sync / db:seed --> DB[(llm_prompts)]
    OP[Операторские дополнения<br/>панель] --> DB
    DB --> C[PromptComposer]
    DICT[(Словари парсинга)] --> C
    C --> SP[Системная часть + rules_hash]
    SCH[Схема ответа<br/>JsonSchemaGenerator] --> REQ
    SP --> REQ[Запрос к модели]
    REQ --> CALL[(llm_provider_calls)]
```

## Файлы и каталоги

Источник истины — git. Два корня канона:

| Корень | Что в нём |
|:--|:--|
| `resources/ai/prompts/<шаг>/` | шаги для любого типа документа: `global`, `screening-global`, `screening-classify`, `prompt-critic` |
| `resources/estimates/ai/prompts/<шаг>/` | шаги сметы: `extraction-global`, `-discovery`, `-rows`, `-column-mapper`, `-attached-full`, `-repair` |

Файл — front-matter (`key`, `step`, `version`, `priority`, `is_active`) и markdown-текст. Правила
написания — в `resources/ai/prompts/README.md`. `php artisan ai:prompts:sync` (с `--check` — только сверка
дрейфа) загружает дерево в `llm_prompts` по `(key, version)`; для полного развёртывания достаточно
`php artisan db:seed`.

Шаги задают `PromptStep`: ядерный `CorePromptStep` и типовой `EstimatePromptStep` (`extraction:global`,
`extraction:discovery`, `extraction:rows`, `extraction:column_mapper`, `extraction:attached_full`, `extraction:repair`).

Канонические записи защищены (`is_protected`): в панели они только читаются, операторы создают
дополняющие записи поверх канона ([каталог инструкций](../../operators/panel/ai-setup.md#инструкции)).

## Композиция

`PromptComposer::compose()` берёт активные записи цепочки шага `global → step-global → шаг`,
внутри уровня — по `priority` по возрастанию, и склеивает их через разделитель. К правилам
добавляется блок словарей синонимов: `PromptContextGenerator` строит его из активных словарей парсинга,
привязанных к шагу (`sort_order`, затем `code`). Итог — `systemPart`; `rulesHash = sha1(systemPart)`,
`promptVersionSet` — карта «ключ → версия» участвовавших записей.

Структуру ответа (типы, обязательность, `description` каждого поля) несёт не промт, а **схема
ответа**: `JsonSchemaGenerator` строит её из Data-контрактов по атрибутам `#[Description]`
(читает `ContractAttributeReader`), порядок свойств — порядок параметров конструктора, и
провайдерский компилятор схем (`ProviderSchemaCompiler`) передаёт её отдельным каналом запроса. Два
носителя одной структуры расходились бы, поэтому в системную часть структура не печатается.

Любое изменение текста, версии записи или словаря меняет `rules_hash` и инвалидирует кэш префикса
провайдера один раз; править хеш вручную нельзя. Поведение вызова определяется тройкой «версия
промта + модель + схема»: `rules_hash` и модель сохраняются вместе с вызовом, поэтому любой результат
можно связать с точной комбинацией — это нужно для эталонов и `EvalRun.prompt_version_set`
(`estimate:eval:run`).

В панели: «Инструкции» показывают тексты версий, «Сборка инструкции» — итог для выбранного типа
документа и шага (без словарей), «Финальный промт» на карточке анализа — реально отправленный
запрос.

## Очередь предложений и критик

Носитель — `prc_ai_prompt_suggestions` (`PromptSuggestion`), отдельно от коррекций анализа: коррекция
описывает ошибку конкретного разбора, предложение — это текст системной инструкции, который должен
пройти аудит, прежде чем стать файлом. Виды (`PromptSuggestionKind`): `prompt_patch` — новый текст
тела файла; `correction_hint` — переиспользуемая подсказка (`prc_ai_corrections`, `is_reusable`).

Критик — шаг `prompt:critic` (`resources/ai/prompts/prompt-critic/`), обычный версионируемый
защищённый промт. Вызов идёт без инструментов, его системная часть состоит только из промта критика, а
отчёт о расхождениях и текущая композиция шага передаются как пользовательская часть. Текст критика
в систему автоматически не попадает.

`estimate:prompts:suggest {--code=} {--analysis=} {--step=*} {--dry-run}` строит отчёт расхождений
(`EstimateDiffReport`, [контур обучения](training-loop.md)) по эталону и для каждого шага зовёт
`PromptCritic`; дубликаты по паре «ключ промта + нормализованный текст» не создаются.

Решение принимает только человек (`pending` → `approved` / `rejected` → `applied` / `reverted`) на экране
«Правки инструкций»: он только читает записи и принимает решение. Одобренная запись показывает команду
`php artisan ai:prompts:apply <id>`, которую человек запускает отдельным шагом. Команда работает только с
`approved`: для `prompt_patch` поднимает `version` в front-matter и заменяет тело файла, для
`correction_hint` создаёт запись коррекции с `is_reusable = true`. Коммит файла и `ai:prompts:sync`
выполняются вручную: автоматического пути «критик предложил → промт в проде» нет.

Коррекции оператора и подсказки критика в запрос повторного разбора не подмешиваются: их читает только
`GoldExampleRecorder` (пометка `source=corrected` у примера датасета), а не сборка промта.

## Смежное

- Как менеджеры и операторы читают промт-систему — [промты и качество](../../workflow/prompts-and-quality.md).
- Словари — [словари парсинга](parsing-dictionaries.md); проверка правок — [Golden Eval Gate](golden-eval-gate.md).
- Карточки шагов — [скрининг](feature-card-screening.md), [извлечение смет](feature-card-estimate-extraction.md).
- Приёмы формулировок — [промт-инженерия](prompt-engineering.md).
