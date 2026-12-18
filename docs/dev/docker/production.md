---
audience: dev
type: howto
status: living
---

# Docker: production

Для обновления живой установки следуйте [ранбуку Production CD](../runbooks/production-deploy.md).

## Prebuilt image, не build-on-deploy

`docker-compose.prod.yml` требует оба значения: `COMPOSE_PROJECT_NAME` и неизменяемый `IMAGE_TAG`.
Веб, `horizon` (ядро), scheduler и четыре демона используют `agelto/app:${IMAGE_TAG}` на основе `app-base`.
`horizon-prepare` использует `agelto/worker-prepare:${IMAGE_TAG}` с утилитами подготовки документов и без секретов ИИ;
PostgreSQL — `agelto/postgres:${IMAGE_TAG}`, одноразовая проверка — `agelto/doctor:${IMAGE_TAG}`.
`IMAGE_REGISTRY` задаёт необязательный префикс реестра в обеих командах promotion и deploy.
Production использует promoted неизменяемый `IMAGE_TAG` без bind mount исходников, `vendor` и frontend и никогда не собирает образы на хосте: он загружает образы и ждёт их готовности с `up -d --wait --no-build`.
Два Compose-проекта изолированы. Исходники и `vendor` входят в образ приложения.

## Private Composer packages

Перед сборкой выполните `make vendor:sync`. Он клонирует неизменяемые коммиты AzGuard, Proxyma и
Packman из `docker/private-vendors.lock.json` в игнорируемые `local/vendors/{azguard,proxyma,packman}`;
checkout не является ни submodule, ни runtime-артефактом образа. Dockerfile копирует в стадию зависимостей только пути
пакетов из allowlist и исключает сырой checkout из финальной стадии `application`. Образы app,
worker и Doctor несут точный SHA манифеста как OCI label и несекретную аттестацию сборки;
production Doctor проверяет эту аттестацию и установленные пакеты из allowlist без checkout и
`.git` в образе.

## Секреты (file-backed Compose)

Чувствительные значения (`APP_KEY`, `DB_PASSWORD`, `REDIS_PASSWORD`, `MINIO_ROOT_PASSWORD` для
S3-совместимого хранилища Silo) живут только в игнорируемых файлах `local/secrets/` и монтируются
явными грантами Compose `secrets:` в `/run/secrets/*`; `entrypoint.d/10-secrets.sh` читает
объявленные пути `*_FILE`. `.env.production` содержит только несекретную конфигурацию.
Недостающие файлы создайте через `make secrets:init`; повторные запуски сохраняют их байты. Не
используйте команды секретов Swarm и fallback на значения окружения.

Локальный Compose сохраняет владельца и режим `0600` смонтированного файла. Поэтому старт образа
выполняет короткую предзагрузку от root только для фиксированных путей секретов, а затем
переключается на `www-data` до entrypoint ServersideUp и команды приложения; процесс приложения
никогда не работает от root.

`make bootstrap MODE=prod-build ENV_FILE=.env.production IMAGE_TAG=<immutable-tag> COMPOSE_PROJECT_NAME=agelto_build`
безопасен на машине сборки: он проверяет vendors, секреты и preflight, собирает неизменяемый образ
и рендерит контракт production. Он не готовит хост, не делает pull и пересоздание сервисов, не
применяет миграции, не ротирует учётные данные, не откатывает и не удаляет volumes.

## Release classes

Полная матрица команд — [`../process/deploy.md`](../process/deploy.md). Каждый путь требует
`IMAGE_TAG` (не `latest`) и `COMPOSE_PROJECT_NAME`: `code`, `php-deps`, `frontend` и `runtime`
делают `pull` + `up -d --no-build`, а `image-promotion` только получает готовый tag. Ни один из
них не запускает build, не монтирует source/vendor/frontend artifacts и не удаляет volumes.
Ключевой prod-специфичный момент: `stop_grace_period` контейнеров `horizon` и `horizon-prepare` —
`${HORIZON_STOP_GRACE_PERIOD:-450s}` (Docker default 10s убил бы многоминутную задачу); инвариант
`job timeout < supervisor timeout < queue.retry_after` — `../runbooks/horizon-backlog.md`.

После миграций, базовых данных и создания первого администратора выполните явный gate
приложения, прежде чем объявлять релиз готовым: `php artisan app:readiness --format=agent` в
контексте app, затем `make prod:doctor IMAGE_TAG=<immutable-tag>`. `/up` проверяет только
живость и их не заменяет.

## Устойчивость Redis

Три отдельных экземпляра Redis с разной политикой:

| Сервис | Назначение | Политика |
|:--|:--|:--|
| `redis` | Очереди Horizon, блокировки | AOF (`appendfsync everysec`), 1 ГБ, `noeviction`: ключи очереди нельзя вытеснять |
| `redis-cache` | Кэш | Без диска, 512 МБ, `allkeys-lru` |
| `redis-session` | Сессии | AOF, 256 МБ, `volatile-lru` |

Без AOF сбой или OOM потеряли бы очередь Horizon; `redis` поэтому всегда с журналом. Доступ — по ACL-файлу из секрета `redis_acl`.

## Бэкапы

Резервные копии создаёт таймер хоста, установленный `docker/scripts/host-provision.sh apply --confirm` (скрипт
`backup-production.sh`): проверка восстановления PostgreSQL, шифрование через age и отправка в Restic. `make backup:check`
проверяет только контракт, `restore-production.sh` восстанавливает в отдельную БД. Настройка, права и порядок
восстановления — в [бэкапах](../../operators/production/backups.md) и
[откате и восстановлении](../../operators/production/rollback-restore.md).

## Смежное

- [`../process/deploy.md`](../process/deploy.md) — команды деплоя одним местом.
- [`troubleshooting.md`](troubleshooting.md) — типичные сбои prod-контейнеров.
# File-backed secrets

Production Compose использует те же игнорируемые файлы `local/secrets/`, созданные
`make secrets:init`. `.env.docker.production` намеренно несекретный; сервисы получают только
объявленные для них монтирования секретов Docker.