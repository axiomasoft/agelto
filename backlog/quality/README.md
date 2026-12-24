# Качество кода и интеграций

[Весь бэклог](../README.md) · [Исходная ревизия Agelto](https://github.com/axiomasoft/agelto/tree/294c61966968e07cf63b28d7504913aa67b49e7c) · Проверено 22 декабря 2026 года

Номера сохранены из [исходного списка предложений](https://github.com/axiomasoft/agelto/blob/294c61966968e07cf63b28d7504913aa67b49e7c/QUALITY-PROPOSALS.md). Буквы обозначают части, которые можно принять отдельно. Приоритеты предложены по риску для выпуска, обработки документов и работы оператора.

## P1 · Защита выпуска и надёжность обработки

| Задача | Где менять | Что предъявить при приёмке |
|---|---|---|
| [07a. Требовать успешный CI gate для main](07a-main-protection.md) | GitHub · Agelto | Действующее правило и проверка блокировки слияния |

## Продолжения

Сквозная трассировка описана в [Wave 2](../wave2/07-observability-apm.md).

## Задачи BrowseHub

Карточки находятся в отдельном репозитории [axiomasoft/browsehub](https://github.com/axiomasoft/browsehub), в каталоге `backlog/`. Индекс — `backlog/README.md`. Сверено с кодом BrowseHub на `c92aeb1`.

| № | Что осталось | Файл в BrowseHub |
|---|---|---|
| 3 | Завершение команд CDP при выходе браузера | `backlog/03-cdp-process-exit.md` |
| 8 | Линтер для расширения MV3 | `backlog/08-extension-lint.md` |
| 13 | Согласование кодов отказов воркера и повторов | `backlog/13-worker-failure-codes.md` |
| 14 | Типизированный результат `markFailed` | `backlog/14-task-failure-result.md` |
| 23 | Владение загрузкой при смене соединения с БД | `backlog/23-upload-ownership.md` |
| 28 | Обработка кодов HTTP API в воркере | `backlog/28-api-errors.md` |

Пункт 30 закрыт в [BrowseHub 15f55be](https://github.com/axiomasoft/browsehub/commit/15f55be). Переход на sqlx 0.9 подтверждён в [Cargo.lock](https://github.com/axiomasoft/browsehub/blob/c92aeb13f2233e8cf50e45d00e53d9e4136ae57a/worker/Cargo.lock).
