# agelto-doc-kit

Быстрый статический CLI-инструмент на Rust для конвейера Agelto и агентского режима AgentHub (Grok, Antigravity, Codex, Claude).

## Команды

- `agelto-doc-kit inspect <file>` — JSON-манифест документа (формат, sha256, листы/страницы, скрытые листы Smeta.ru, текстовый слой vs скан, сметные маркеры, рекомендация трека).
- `agelto-doc-kit excel-dump <file> [--sheet <name>] [--max-rows <N>] [--format tsv|json]` — быстрый дамп `.xlsx/.xls/.xlsb/.ods` через `calamine` с координатами `sheet:S:row:R` и отсечкой пустых строк/столбцов.
- `agelto-doc-kit pdf-extract <file> [--pages <start..end>] [--format tsv|json]` — извлечение табличного текста PDF (`pdftotext -layout`) с координатами `page:P:line:L`.
- `agelto-doc-kit prepare-reference <file> [--max-bytes <N>]` — сборка компактного `reference`-дампа (манифест + координатный дамп) для передачи вторым вложением (`role: reference`) в AgentHub.
- `agelto-doc-kit validate-estimate <json-file>` — локальная валидация канонического JSON v2/v3 и Compact Wire Format (обязательные поля, десятичный формат, уникальность `row_index`, построчная арифметика `qty * price = total` ±0.05 ₽, сходимость итогов).

## Сборка

```bash
cd tools/doc-kit
cargo build --release
cargo test
```
