# agelto-estimates-kit

Быстрый статический CLI-инструмент на Rust для конвейера Agelto и агентского режима AgentHub (Grok, Antigravity, Codex, Claude).

## Команды

- `agelto-estimates-kit inspect <file>` — JSON-манифест документа (формат, sha256, листы/страницы, скрытые листы Smeta.ru, текстовый слой vs скан, сметные маркеры, рекомендация трека).
- `agelto-estimates-kit excel-dump <file> [--sheet <name>] [--max-rows <N>] [--format tsv|json]` — быстрый дамп `.xlsx/.xls/.xlsb/.ods` через `calamine` с координатами `sheet:S:row:R` и отсечкой пустых строк/столбцов.
- `agelto-estimates-kit pdf-extract <file> [--pages <start..end>] [--format tsv|json]` — извлечение табличного текста PDF (`pdftotext -layout`) с координатами `page:P:line:L`.
- `agelto-estimates-kit prepare-reference <file> [--max-bytes <N>]` — сборка компактного `reference`-дампа (манифест + координатный дамп) для передачи вторым вложением (`role: reference`) в AgentHub.
- `agelto-estimates-kit excel-prepare <file>` — проверка и подготовка таблицы, выдача `text_grid` и манифеста.
- `agelto-estimates-kit validate-estimate <json-file> [--config <config.json>]` — проверка смет v2/v3 и Compact Wire Format. С флагом `--diagnostic-json` можно передать смету через stdin и получить массив диагностик AgentHub.

В конфигурации валидатора `validation_mode` задаёт правила полноты. По умолчанию действует `full` и в каждой смете нужна хотя бы одна строка. В режиме `repair` достаточно строк, итогов или общей суммы хотя бы в одной смете. Для пустого фрагмента PDF режим `slice` допускает `{"estimates":[]}`. Параметр `"mode":"strict"` независимо включает предупреждения в диагностику AgentHub.

## Сборка

```bash
cd tools/estimates-kit
cargo build --release
cargo test
```
