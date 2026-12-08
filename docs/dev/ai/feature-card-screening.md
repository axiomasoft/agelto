---
audience: dev
type: reference
status: living
---

# Карточка: скрининг

Первый ИИ-шаг документа: определить, что это за документ, сколько в нём смет и какой путь разбора выбрать.
Подробная схема подшагов — [скрининг и поиск структуры](../parsing/screening-and-discovery.md).

## Что делает

- Классифицирует `document_type` и число смет (`estimate_cardinality`: `single`, `multiple`, `none`, `unknown`) по
  **детерминированному превью**, а не по всему файлу (`ScreeningPreviewBuilder`, до 32 768 символов). Скрининг
  всегда текстовый: страницы-картинки модели не отправляются.
- Модель возвращает только факты: тип, число смет, уверенность, теги, сигналы сложности, краткое содержание.
  Судьбу документа решает бэкенд: `ScreeningPolicy` выбирает `disposition` (`extract`, `retain`, `review`, `ignore`).
- Результат сохраняется в `prc_analysis_runs` (`screening_result`, `screening_disposition`, `complexity_tier`,
  `analysis_track`) и в анализе документа. `unknown` — завершённый честный вердикт; пустое значение означает, что
  скрининг ещё не завершён.
- Для нативных XML-представлений вызова нет: результат строится из файла.

## Конфигурация и маршрут

- Модель выбирает `SmartTargetResolver` по политике маршрутизации для назначения `screening`
  ([выбор цели](../llm-catalog.md), [руководство по политикам](../../operators/panel/ai-walkthrough.md)).
- Инструкции: `resources/ai/prompts/{global,screening-global,screening-classify}/`, композиция —
  [промт-система](prompts.md). Схема ответа строится из Data-контракта.
- Порог неоднозначной уверенности — `ai.screening.confidence_low` и `ai.screening.confidence_high`
  (по умолчанию 0,4 и 0,6); действие для этой зоны — `ai.screening.borderline_action`.

## Сбои

| Симптом | Куда |
|:--|:--|
| Работа заблокирована `ai_response_invalid` или `semantic_review_required` | второй невалидный ответ после одного перезапроса; [неподдерживаемые документы](../../operators/how-to/handle-unprocessable-document.md) |
| Ошибки и квоты провайдера | [runbook ошибок Gemini](../runbooks/gemini-errors.md) |
| Работа зависла на стадии | [зависший анализ](../runbooks/stuck-analysis.md) |
| Массово `unknown` или `ignored` | подозрение на регрессию инструкции: [Golden Eval Gate](golden-eval-gate.md) |

Метрики скрининга считаются отдельно (`estimate:eval:run --task=screening`), если в датасете есть
`<КОД>.screening.json` ([обучающий контур](training-loop.md)).
