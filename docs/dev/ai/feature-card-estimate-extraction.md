---
audience: dev
type: reference
status: living
---

# Карточка: извлечение смет

Второй ИИ-шаг: паспорт сметы (шапка), позиции и итоги. Подробности — [окна и сшивка](../parsing/windows-and-stitching.md),
[каналы провайдеров](../parsing/provider-wires.md), [контракт](estimate-extraction.md), [треки](estimate-tracks.md).

## Что делает

- Идёт одним из треков (нативный, табличный, ИИ) по результату скрининга; для документов длиннее одного окна
  страницы режутся на окна с перекрытием и сшиваются детерминированно.
- Ответ — плоский список строк с типом `row_type` (`section_header`, `subsection_header`, `item`, `subtotal`,
  `summary_row`), а не вложенное дерево: иерархию бэкенд восстанавливает из типа и полей раздела.
- Результат сначала хранится как неизменяемые чанки (`prc_analysis_chunks`), затем сшивается, проверяется и
  публикуется в `prc_estimates*` ([слои хранения](../parsing/storage-layers.md)).

## Проверка и перезапрос

`EstimateArithmeticVerifier` проверяет арифметику (сумма позиций раздела и итог, допуск 0,01) без второго вызова
модели. Расхождение не исправляется молча: сметa получает флаги проверки ([как напечатано](../../workflow/parsing/estimate-as-printed.md)),
а `ReaskPolicy` может запросить повторное чтение окна. Число повторных чтений ограничено ([предложения](../proposals.md)).

## Модель и инструкции

- Модель и эскалации выбирает `SmartTargetResolver` по политике для назначения и сложности документа.
- Инструкции — `resources/ai/prompts/global/` и `resources/estimates/ai/prompts/extraction-*/`.

## Сбои

| Симптом | Куда |
|:--|:--|
| Работа не двигается | [зависший анализ](../runbooks/stuck-analysis.md) |
| `Unprocessable` | [причины](../../operators/how-to/handle-unprocessable-document.md) |
| Ошибки провайдера, квоты, снятие модели | [runbook ошибок Gemini](../runbooks/gemini-errors.md) |
| Ответ обрезан по лимиту токенов | при `MAX_TOKENS` диапазон делится пополам (строки обрезанного ответа не принимаются); при исчерпании делений — `extraction_incomplete` |

## Оценка

`estimate:eval:run --task=extraction` и [Golden Eval Gate](golden-eval-gate.md); разбор расхождений —
[обучающий контур](training-loop.md).
