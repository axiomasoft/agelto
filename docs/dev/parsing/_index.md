---
audience: dev
type: explanation
status: living
---

# Парсинг документов: карта для разработчика

Этот раздел — сквозной разбор пайплайна от блоба до публикации сметы: какие стадии работают,
какие вызовы ИИ они делают, как устроены окна, кэши и хранение. Бизнес-версия — в
[общей схеме](../../workflow/parsing/_index.md); Process Core, очереди и замки — в
[документах и сметах](../document-pipeline.md) и [Process Core](../process-core.md).

## Сквозной путь

```mermaid
flowchart TD
    Blob[(Блоб документа)] --> Prep[prepare: PrepareHandler]
    Prep --> Rep[(prc_document_representations<br/>+ объект в хранилище)]
    Rep --> Feed[AnalysisFeeder: рецепт и прогон]
    Feed --> S0
    subgraph Scr[Стадия screening]
        direction TB
        S0{Нативный XML?} -- да --> S1[Синтетический скрининг, 0 вызовов]
        S0 -- нет --> S2[Вызов скрининга по превью]
        S2 --> S3{Disposition = extract?}
        S3 -- Excel, eligible --> S4[Маппер колонок]
        S3 -- есть источник страниц --> S5[DiscoveryStep: страница → смета]
    end
    S1 --> Pub
    S4 -- ≤5 % ошибок --> Pub
    S4 -- escalated --> S5
    S5 --> Plan[ScreeningFinalizer: план окон по сметам]
    Plan --> Win[extraction: окно из 8 страниц]
    Plan --> Att[extraction: вложение файла, AgentHub]
    Win --> Chunk[(prc_analysis_chunks)]
    Att --> Doc[(prc_analysis_document_results)]
    Chunk --> Pub[publication: EstimatePublisher]
    Doc --> Pub
    Pub --> Est[(prc_estimates и дети)]
```

Стадии работают как рабочие элементы Process Core: `PrepareInput` → `ScreeningInput` →
`ExtractionWindowInput` (по одному на окно) или `DocumentExtractionInput` (диалоговый маршрут) →
`PublicationInput`. Каждый вызов ИИ — отдельная доставка с чекпойнтом: после падения воркера
повторяется только неподтверждённая операция, а принятые части не пересчитываются.

## Страницы раздела

| Тема | Страница |
|:--|:--|
| Скрининг, превью, поиск структуры, решение по документу | [Скрининг и поиск структуры](screening-and-discovery.md) |
| Выбор трека и нативные треки | [Треки разбора смет](../ai/estimate-tracks.md) |
| Окна, перекрытие, деление, склейка | [Окна и склейка](windows-and-stitching.md) |
| Gemini Files и Interactions, кэш OpenAI, резка PDF через qpdf | [Провайдеры и кэши](provider-wires.md) |
| Колонки Excel и контекст заголовков | [Контекст колонок и заголовков](column-context.md) |
| Сканы и чтение страниц моделью | [Сканы и чтение PDF «глазами»](scans-and-vision.md) |
| Несколько смет в одном файле | [Несколько смет в одном PDF](multi-estimate.md) |
| Архивы, изображения, Word и RTF | [Форматы и архивы](formats-and-archives.md) |
| Дубликаты и повторное использование | [Барьеры дедупликации](dedup-barriers.md) |
| Что где хранится | [Слои хранения](storage-layers.md) |
| Запуск без подписок, только ключ API | [Запуск только с ключом API](api-key-only.md) |
| Проверка арифметики и переспрос | [Треки: проверка арифметики](../ai/estimate-tracks.md#проверка-арифметики) |
| Выбор модели и учёт денег | [Каталог LLM](../llm-catalog.md), [LLM-провайдеры](../llm-providers.md) |

## Классы по стадиям

| Стадия | Основные классы | Путь |
|:--|:--|:--|
| Подготовка | `PrepareHandler`, `PrepareStageDispatcher`, стратегии | `app/Services/Procurement/Prepare/` |
| Запуск анализа | `AnalysisFeeder`, `AnalysisRecipeFactory`, `SmartAnalysisTargetSelector` | `app/Services/Procurement/Extraction/Orchestration/` |
| Скрининг | `ScreeningHandler`, `ScreeningPreviewBuilder`, `ComplexityGuard`, `ScreeningFinalizer` | `app/Services/Procurement/Screening/`, `app/Repositories/Procurement/Ai/` |
| Структура | `DiscoveryStep`, `WindowPlanner`, `AnalysisPlanRepository` | `app/Services/Procurement/Extraction/Pipeline/` |
| Извлечение | `ExtractionHandler`, `AnalysisGeneration`, `WindowExtractionTask`, `ExtractionSemanticValidator` | `app/Services/Procurement/Extraction/` |
| Треки | `NativeEstimateTrack`, `HybridExcelTrack` | `app/Services/Procurement/Extraction/Tracks/` |
| Проверка | `EstimateArithmeticVerifier`, `ReaskPolicy` | `app/Services/Procurement/Extraction/Verification/` |
| Публикация | `EstimatePublisher`, `ChunkStitcher`, `EstimateMaterializationRepository` | `app/Services/Procurement/Extraction/Publication/`, `Pipeline/`, `app/Repositories/Procurement/Estimate/Publication/` |
| Модели и учёт | `SmartTargetResolver`, `StructuredCallExecutor`, `ReceiptStore` | `app/Services/Llm/` |

## Тестирование

Базовые проверки пайплайна запускаются через `make test:edit` (быстрый набор по изменённым
областям) и `make test:full` (полный набор); подробности — в [тестировании Process Core](../process/testing.md)
и [CI](../ci.md). Для проверки качества разбора на реальных документах используется
[Golden Eval Gate](../ai/golden-eval-gate.md).
