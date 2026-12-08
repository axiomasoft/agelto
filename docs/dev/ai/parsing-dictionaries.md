---
audience: dev
type: reference
status: living
---

# Словари парсинга

Названия колонок, служебные листы, шаблоны строк, метки итогов и слова-признаки хранятся в
базе, а не в коде. Оператор правит их в админ-панели («ИИ · Инструкции» → «Словари парсинга»), и
изменение действует сразу, без релиза.

## Что хранится

Словарь (`llm_parsing_dictionaries`) состоит из записей (`llm_parsing_dictionary_entries`):
каноническое значение и список псевдонимов.

| Код словаря | Вид (`kind`) | Для чего | Кто читает |
|:--|:--|:--|:--|
| `estimate_column_headers` | `prompt_aliases` | Заголовки колонок сметных таблиц (БИМ/РИМ, КС-2, КС-3, ВОР) | Промты `column_mapper`, `rows`, `attached_full`; `HybridExcelTrack` |
| `estimate_passport_fields` | `prompt_aliases` | Реквизиты паспорта сметы, актов и ВОР | Промты `column_mapper`, `attached_full` |
| `estimate_resource_types` | `prompt_aliases` | Категории ресурсов позиций | Промты `rows`, `attached_full` |
| `estimate_total_labels` | `validator_labels` | Метки итогов, налогов и справочных строк | Промт `attached_full`; `EstimateArithmeticVerifier` |
| `excel_service_sheets` | `sheet_filter` | Служебные и скрытые листы Excel-выгрузок | Подготовка Excel |
| `spreadsheet_row_patterns` | `row_patterns` | Классификация строк, детектор БИМ/РИМ | `DeterministicSpreadsheetEstimateParser` |
| `document_priority_tokens` | `priority_tokens` | Слова-признаки для очерёдности документов | `DocumentPriorityScorer` |

Начальное содержимое лежит в `resources/estimates/ai/dictionaries/*.json` и загружается
`ParsingDictionarySeeder`. Сидер идемпотентен (`firstOrCreate`): он никогда не затирает правки
оператора; устаревшие нетронутые «заводские» псевдонимы обновляются, изменённые вручную — нет.

По той же причине уже сохранённые словари не обновляются повторным сидом. Поэтому миграция данных
`2026_12_08_100008_drop_removed_steps_from_parsing_dictionaries` убирает из `applies_to_steps` ссылки на удалённые
шаги `extraction:passport` и `extraction:totals`. Она затрагивает только эти два значения, остальные шаги и записи
словаря не меняет; откат у миграции пустой.

## Режимы сопоставления

У каждой записи свой `match_mode`:

| Режим | Смысл |
|:--|:--|
| `semantic` | Решает модель по смыслу; запись попадает в блок промта |
| `exact_ci` | Точное совпадение без учёта регистра |
| `contains_ci` | Вхождение подстроки без учёта регистра |
| `regex` | Регулярное выражение, выполняется через `SafeRegex` |

## Как это работает во время выполнения

```mermaid
flowchart LR
    UI[Админ-панель] -->|сохранение| DB[(llm_parsing_dictionaries)]
    DB -->|Observer: сброс кэша| Cache[(Redis)]
    Repo[ParsingDictionaryRepository] --> Cache
    Repo --> DB
    Repo --> Prompt[PromptContextGenerator: блок промта]
    Repo --> Parser[Детерминированные парсеры и верификатор]
```

- `ParsingDictionaryRepository` читает словари из Redis-кэша; `ParsingDictionaryObserver`
  сбрасывает его при любом сохранении или удалении словаря или записи.
- Если словарь отсутствует или пуст, потребители используют встроенные значения по умолчанию
  (например, `DocumentPriorityScorer`), поэтому пустая БД не ломает конвейер.
- Для промтов словарь превращается в детерминированный текстовый блок. Его хеш
  (`rules_hash`) входит в закреплённый рецепт анализа, поэтому после правки новые анализы
  идут по новым правилам, а старые остаются воспроизводимыми.
- Действие «Предпросмотр блока в промпте» на карточке словаря показывает итоговый текст и хеш.

## Безопасное изменение

1. Откройте словарь, добавьте или измените запись, при необходимости отключите её
   (`is_active`), не удаляя.
2. Нажмите «Предпросмотр блока в промпте» и убедитесь, что текст ожидаемый.
3. Запустите «Прогнать на эталонах» (Golden Eval Gate) — см. [Golden Eval Gate](golden-eval-gate.md);
   гейт проверяет кандидата словаря на эталонных сметах, не меняя боевые правила.

Пошаговая инструкция для оператора: [как менять словари парсинга](../../operators/how-to/manage-parsing-dictionaries.md).

## Расширение

Новый вид словаря добавляется в `ParsingDictionary::KINDS`, затем в JSON-сид, затем потребителю
нужно читать его через `ParsingDictionaryRepository`; жёстко прошитые списки в коде допустимы
только как значение по умолчанию.
