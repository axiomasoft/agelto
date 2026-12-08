---
audience: dev
type: explanation
status: living
---

# Скрининг и поиск структуры

Стадия `screening` — не один вызов, а машина состояний внутри `ScreeningHandler`. Один рабочий
элемент проходит несколько подшагов, прогресс хранится в чекпойнте (`ScreeningProgress`), поэтому
каждый шаг подтверждается отдельно и не повторяется после сбоя.

```mermaid
stateDiagram-v2
    [*] --> Native: структурированный XML
    [*] --> Preview: остальные форматы
    Native --> Done: синтетический результат, 0 вызовов
    Preview --> Screened: один вызов по превью
    Screened --> Mapper: Excel и disposition extract
    Screened --> Discovery: есть источник страниц
    Screened --> Done: не смета
    Mapper --> Done: ≤5 % ошибок
    Mapper --> Discovery: эскалация
    Discovery --> Discovery: следующий диапазон
    Discovery --> Done: все страницы распределены
    Done --> [*]: ScreeningFinalizer выбирает трек и создаёт работу извлечения
```

## Превью

`ScreeningPreviewBuilder` собирает детерминированную выжимку не длиннее 32 768 символов, чтобы
дешёвая модель классифицировала документ, не получая сотни страниц.

| Вход | Что попадает в превью |
|:--|:--|
| Постраничный текст | первые 4 страницы, последние 2, середина обрезается маркером «omitted N middle pages» |
| Таблица Excel | до 3 листов, по 30 строк с начала и 25 с конца |
| Метрики | число страниц, доля OCR, число страниц с низкой уверенностью, наличие векторного текстового слоя |

Скрининг всегда текстовый: файл или страницы-картинки модели на этом шаге не отправляются.

## Ответ и решение

Модель возвращает тип документа, число смет (`single`/`multiple`), уверенность, теги, сигналы
сложности (в т. ч. «нужно читать PDF глазами») и краткое содержание. `ScreeningPolicy` превращает
ответ в `disposition`: `extract` (читать), `retain` (оставить без извлечения), `review` (на ручной разбор) или `ignore` (например, не смета). Невалидный ответ (схема или
смысл) повторяется один раз с `reaskOrdinal=1`; второй провал блокирует работу с причиной
`ai_response_invalid` или `semantic_review_required`. Отказ модели, неполный ответ и
неподдержанный исход блокируют сразу.

Для нативных XML-представлений вызова нет: `NativeEstimateTrack::buildSyntheticScreening` строит
результат из файла; при ошибке разбора (`NativeParseException`) идёт обычный путь с моделью.

## Охранник сложности и маршрут

После принятого скрининга `ScreeningFinalizer` вызывает `ComplexityGuard` (сигналы описаны в
[треках](../ai/estimate-tracks.md#как-выбирается-трек)), сохраняет в `prc_analysis_runs` поля
`screening_result`, `screening_disposition`, `complexity_tier`, `analysis_track` и выбирает
маршрут извлечения: строит `TargetSelectionRequest` с типом документа, сложностью, числом
страниц, признаком скана и ожидаемым числом повторных использований префикса (числом окон), а
`SmartTargetResolver` подбирает [политику и цель](../llm-catalog.md). Входы маршрутизации
запоминаются для документа (`storeDocumentRoutingInputs`), так что повторные вызовы окон
используют тот же выбор и тот же признак `requires_raw_pdf_vision`.

От результата зависит, какие рабочие элементы создаются дальше:

| Результат | Следующий шаг |
|:--|:--|
| Трек 1 (нативный) или Трек 2a (гибрид) завершены | сразу `PublicationInput` |
| Окна страниц | по одному `ExtractionWindowInput` на окно из плана |
| Маршрут с режимом `attached_document_dialogue` (AgentHub) | `DocumentExtractionInput`: целый файл или срезы |
| Не смета | работа заканчивается без извлечения |

## Поиск структуры (Discovery)

`DiscoveryStep` — отдельный вызов модели (назначение `discovery`), который для каждой страницы
источника называет номер сметы (`estimate_ordinal`). Он выполняется, когда у прогона есть
независимый манифест страниц: для PDF, Word и изображений — настоящие страницы, для таблиц Excel —
«логические страницы» по 500 строк.

- Диапазон начинается как весь документ `[0, pageCount)`. Если ответ — `SplitRequired` или
  модель не помещается в контекст (`context_length_exceeded`), диапазон делится пополам. Границы
  деления: `minSpan`, `maxDepth` (16), `maxSplits` (255) из стратегии покрытия; при их исчерпании
  работа блокируется с `extraction_incomplete`.
- Ответ проверяет `DiscoverySemanticValidator`: страницы диапазона названы целиком (`coverage_gap`),
  нет неоднозначных границ (`ambiguous_estimate_boundary`), а номера смет идут подряд: первая страница —
  смета 1, дальше номер либо остаётся, либо растёт на единицу (`estimate_identity_gap`). Поэтому
  каждая смета — непрерывный диапазон страниц. Один повтор разрешён.
- Для режима Gemini Interactions идентификатор ответа Discovery сохраняется и становится
  общим предком для вызовов извлечения ([подробнее](provider-wires.md#interactions)).
- По итогам `AnalysisPlanRepository::sealDiscoveryLocked` фиксирует планы окон для каждой сметы
  (`WindowPlanner`), см. [окна и склейка](windows-and-stitching.md) и
  [несколько смет](multi-estimate.md).

## Где смотреть в коде

| Тема | Класс |
|:--|:--|
| Подшаги стадии | `ScreeningHandler::execute` |
| Превью | `ScreeningPreviewBuilder::buildForRun` |
| Политика решения | `ScreeningPolicy`, `ScreeningSemanticValidator` |
| Выбор трека и маршрута | `ScreeningFinalizer::storeResult`, `ComplexityGuard` |
| Структура | `DiscoveryStep`, `DiscoverySemanticValidator` |
