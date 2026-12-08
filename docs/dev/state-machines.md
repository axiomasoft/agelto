---
audience: dev
type: reference
status: living
---

# Оси состояния

Слова `status`, `stage`, `state` в проекте означают разные оси. Переходы нигде не объявлены на перечислении
(метода `allowedTransitions()` нет): их выполняют репозитории в одной транзакции с завершением работы
([Process Core](process-core.md)). Справочник показывает, какая ось что описывает, кто её пишет и что из значений
сейчас не пишется.

| Ось | Что описывает | Кто пишет |
|:--|:--|:--|
| `WorkState` | исполнение одной работы стадии | ядро Process Core (допуск, захват, финализация, восстановление) |
| `ProcessRunState` | запуск обхода (`prc_process_runs`) | ядро; производное от связанной работы |
| `DocumentStatus` | положение документа до анализа | подготовка, публикация версии, дедупликация |
| публикация прогона | результат анализа (`prc_analysis_runs.publication_status`) | `PublicationRepository` |
| `AnalysisStatus` | принятый результат (`prc_ai_analyses.status`) | проекция принятого результата |
| `ProcurementStatus` | этап закупки на площадке | не переход, а внешнее сопоставление |
| `StageCode`, `AnalysisStep` | не статус, а измерение (стадия, шаг) | — |

## WorkState и запуск

Состояния работы и владельцы переходов — в [Process Core](process-core.md#состояния-работы), диаграмма — в
[процессах](processes.md). Запуск (`ProcessRunState`): `requested`, `running`, `waiting`, `completed`,
`completed_with_issues`, `cancelled`; `terminal()` истинно для `completed`, `completed_with_issues`, `cancelled`.
Запуск не исполняет работу сам, а собирает связи `required` и `observes` с работой.

## DocumentStatus

Статус отражает подготовленность документа, а ход анализа живёт в прогоне и работе.

```mermaid
stateDiagram-v2
    [*] --> discovered: DocumentCatalogRepository
    discovered --> downloaded: DocumentVersionRepository.publishVersion
    downloaded --> prepared: PrepareFinalizer
    downloaded --> expanded: PrepareFinalizer
    downloaded --> unprocessable: PrepareFinalizer
    prepared --> deduplicated_sibling: ProcurementSiblingDeduplicator
    prepared --> downloaded: новая версия документа
    deduplicated_sibling --> prepared: новая версия канона или снятие подавления
    expanded --> [*]
    unprocessable --> [*]
```

| Значение | Когда | Где пишется |
|:--|:--|:--|
| `discovered` | документ найден в карточке; версии ещё нет | `DocumentCatalogRepository` |
| `downloaded` | опубликована новая версия (счётчик головы `head_generation` растёт) | `DocumentVersionRepository` |
| `prepared` | представление готово | `PrepareFinalizer` |
| `expanded` | архив распакован, дочерние документы зарегистрированы | `PrepareFinalizer` |
| `unprocessable` | терминальная причина (`unprocessable_reason`) | `PrepareFinalizer` |
| `deduplicated_sibling` | подавлен барьером дедупликации ([барьеры](parsing/dedup-barriers.md)) | `ProcurementSiblingDeduplicator` |
| `screened`, `extracted`, `ignored`, `failed` | значения перечисления, которые текущий код **не записывает** | читаются диагностикой и подписями панели |

Подробнее: [документы и сметы](document-pipeline.md). Статус документа после скрининга не продвигается: ход анализа
виден по прогону (`prc_analysis_runs`: решение скрининга, трек, публикация) и работе стадии.

## Прогон анализа и принятый результат

- `prc_analysis_runs.publication_status`: `unpublished` → `published` (одновременно заполняется `publication_digest`).
  Исполнение прогона — работа стадий `screening`, `extraction`, `publication`; состояние «выполняется» выводится из
  работы, а не хранится в строке прогона.
- `AnalysisStatus` (`pending`, `running`, `succeeded`, `failed`, `skipped`) описывает строку `prc_ai_analyses`. Эта
  строка создаётся проекцией **принятого результата** и всегда с `succeeded`; остальные значения не пишутся. Новый
  принятый результат замещает прежний (`superseded_at`), а ручная проверка — отдельная ось `ReviewStatus`
  (`unreviewed`, `approved`, `rejected`).

## ProcurementStatus: внешнее сопоставление

`ProcurementStatus` — `Bidding`, `Evaluation`, `Awarded`, `Completed`, `Cancelled`, `Unsuccessful`, `Unknown` — не
имеет внутреннего перехода. Значение целиком задаёт `StatusMappingService::resolve(registryId, sourceStage)`:
точное сопоставление реестра, затем умолчание платформы, иначе строка с `canonical_status = 'unknown'` в
`prc_status_mappings`, которую оператор исправляет в админке («Сопоставление статусов»). Результат пишется на каждой
ревизии через `ProcurementStoreRepository`; исправленное сопоставление подхватывает следующее обновление статуса
(`status_refresh`) или карточки, отдельного пересчёта существующих закупок нет. Порядок этапов (подача заявок → работа комиссии → завершение или отмена)
— процедура источника, а не граф приложения. Классификация: `isTerminal()` (`Completed`, `Cancelled`,
`Unsuccessful`), `isFailed()` (`Cancelled`, `Unsuccessful`), `isPositiveTerminal()`.

## Это не статус

`StageCode` (восемь стадий) и `AnalysisStep` (шаги скрининга и извлечения) — измерения: ключ работы, очереди и
политик, а не состояние сущности.
