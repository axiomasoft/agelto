---
audience: dev
type: reference
status: living
---

# Docker: стек

## Сервисы (`docker-compose.yml` / `docker-compose.prod.yml`)

```mermaid
flowchart LR
    U[Браузер] --> APP[app<br/>PHP-FPM + Nginx]
    APP --> PG[(postgres)]
    APP --> R[(redis)]
    APP --> RC[(redis-cache)]
    APP --> S3[(minio / Silo)]
    SCH[scheduler] --> R
    H[horizon<br/>ядро: всё, кроме подготовки] --> PG
    H --> R
    HP[horizon-prepare<br/>только подготовка файлов<br/>без секретов ИИ] --> R
    HP -. сеть document-sandbox .-> S3
    D[process-relay · reconciler<br/>feeder · projector] --> PG
```

| Сервис | Роль |
|:--|:--|
| `app` | PHP-FPM + Nginx (`serversideup/php`), HTTP и проверка `/up` |
| `horizon` | Очереди ядра (`php artisan horizon`, окружение `local-core` / `production-core`): `process-listing`, `process-acquisition`, `process-download`, `process-ai`, `process-publication` и `default`. Очередь `process-prepare` в нём отключена |
| `horizon-prepare` | Отдельный worker только для очереди `process-prepare` (окружение `prepare`, до `HORIZON_PREPARE_MAX_PROCESSES` процессов, по умолчанию 8). Не получает ключей ИИ, Telegram и исходящих прокси: недоверенные документы конвертируются без секретов. Образ `worker-prepare` с утилитами подготовки. Живёт в сети `document-sandbox` без выхода наружу |
| `scheduler` | `php artisan schedule:work`: расписания сбора, хранение, отчёт о здоровье, обслуживание партиций, heartbeat |
| `process-relay`, `process-reconciler`, `process-feeder`, `process-projector` | Демоны `process:daemon` (`relay`, `reconcile`, `feed`, `project`): доставка outbox, восстановление, допуск задач и проекции. Готовность проверяет их heartbeat ([ядро процессов](../process-core.md)) |
| `postgres` | `agelto_postgres:19-partman`: PostgreSQL 19 и `pg_partman` для партиционируемых журналов |
| `redis` | Очереди Horizon и блокировки; в production — журнал AOF и `noeviction` |
| `redis-cache` | Кэш без сохранения на диск (`allkeys-lru`) |
| `redis-session` | Сессии (только production; в dev сессии лежат в БД 2 сервиса `redis`) |
| `minio` | Silo, S3-совместимое хранилище (`FILESYSTEM_DISK=s3`): документы и объёмные блобы. Имя сервиса осталось прежним, чтобы не менять `AWS_ENDPOINT` |
| `vite` | Только dev: Vite HMR на Node 26 |
| `doctor` | Профиль `doctor`: одноразовая проверка готовности (`make prod:doctor`, `php artisan doctor`) |
| `browser` | Пустой контейнер-заготовка под будущий рендер-сервис для площадок с клиентским рендерингом; в конвейере не участвует |

## Runtime-образ

Dev-сервисы собирают именованную цель `development`. Исходники — bind mount с хоста;
bootstrap/cache, runtime фреймворка и Pest Tia — именованные volumes в рамках проекта.
`COMPOSE_PROJECT_NAME` по умолчанию `agelto_dev`; к сервисам обращаются через Compose, фиксированный
`container_name` не используется.

Production использует стадию `application` без root и требует явных `COMPOSE_PROJECT_NAME` и
неизменяемого `IMAGE_TAG`; исходники и `vendor` никогда не монтируются с хоста. Приватные
зависимости Composer и итоговая готовность ассетов фреймворка проверяются отдельными gates, а не
считаются свойствами самого образа. Команды релиза production выбирают явный класс инвалидации
(`code`, `php-deps`, `frontend`, `runtime`, `image-promotion`), но все пути используют готовый тег и
`--no-build`.

## Здоровье

`healthcheck` на `app` — `curl /up`, на `scheduler` — `pgrep schedule:work`; `horizon` / `horizon-prepare` — `horizon:role-status` для своей роли и окружения, демоны — `process:daemon <роль> --health`;
`postgres`/`redis`/`minio` — штатные `pg_isready`/`redis-cli ping`/`/minio/health/live`.

## Смежное

- [`development.md`](development.md) — dev-режим, bind-mount, override.
- [`production.md`](production.md) — prebuilt image, секреты Compose, деплой с живыми очередями.
- [`troubleshooting.md`](troubleshooting.md) — типичные сбои контейнеров.
- `../getting-started.md` — первый запуск.
- [текущий inventory команд](../../operators/production/commands.md#current-command-inventory)
  — сгенерированный реестр всех публичных Make targets и режимов скриптов.
