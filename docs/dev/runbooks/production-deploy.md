---
audience: dev
type: runbook
status: living
---

# Production CD через GHCR и SSH

Этот порядок рассчитан на один Linux-хост с проектом `agelto_prod`, хостовым Nginx и базовым
`docker-compose.prod.yml` с дополнением `docker/compose.cd.yml`. В нём два HTTP-сервиса
`app` и `app-green`, один комплект воркеров и общие хранилища. Пока воркеры завершают
задания и запускаются заново, HTTP принимает запросы на прежнем порту. Очереди могут расти.
Внешние BrowseHub, AgentHub, дополнительные Compose-сервисы и обновление хранилищ в этот цикл не входят.

## 1. Доступ и выпуск образов

1. Защитите ветку `main` обязательным [CI gate](../ci.md). В GitHub создайте environment
   `production`, разрешите деплой только с `main`. Настройте проверку совместимости миграций
   при ревью. Для ручного допуска добавьте проверяющего окружения.
2. Создайте отдельную учётную запись развёртывания с доступом к Docker. Для ключа Actions
   выполните `ssh-keygen -t ed25519 -f agelto-prod-actions -N ''` на доверенной машине
   вне репозитория. Добавьте публичную часть в `~/.ssh/authorized_keys` пользователя сервера
   с префиксом `restrict`. Защитите каталог правами 0700, файл правами 0600. Доступ к Docker
   даёт широкие права на хосте. Не используйте личный ключ оператора.
3. Задайте секреты **окружения production** для SSH на порту 22.

| Секрет | Содержимое |
| --- | --- |
| `PROD_SSH_HOST` | DNS-имя или адрес сервера |
| `PROD_SSH_USER` | Пользователь развёртывания |
| `PROD_SSH_KEY` | Закрытый ключ целиком, с переводами строк |
| `PROD_SSH_KNOWN_HOSTS` | Строка known_hosts для того же имени, ключ сверьте по консоли сервера |

4. Для пакетов GHCR разрешите репозиторию запись через `GITHUB_TOKEN`. На сервере войдите
   под пользователем развёртывания с отдельным токеном чтения пакетов через
   `docker login ghcr.io -u "$GHCR_USER" --password-stdin < "$GHCR_TOKEN_FILE"`.
   Файл токена храните вне репозитория. Убедитесь, что доступны все четыре пакета.
5. Запустите CI на `main` с `scope=routine`, дождитесь успеха. В Actions → Production CD
   выберите ветку workflow `main`, полный SHA в поле `ref` и `publish_only=true`.
   Задача `publish` переносит уже проверенные образы с зависимостями и ассетами из
   `production-<sha>` в `ghcr.io/<owner>/agelto/{app,worker-prepare,doctor,postgres}:<sha>`.
   Укажите владельца в нижнем регистре. Существующие теги пропускаются. Ограничьте запись
   в пакеты этим процессом, не заменяйте теги и сохраняйте предыдущий комплект для отката.

## 2. Первоначальная установка

Подготовьте Docker Engine с Compose, поддерживающим `!override`, `--wait-timeout` и `--pull never`,
Bash, GNU coreutils, util-linux с `flock`, Make, ACL, OpenSSL, curl и [Nginx с TLS](../../operators/production/network-tls.md).
Для двух HTTP-контейнеров оставьте запас памяти и два свободных loopback-порта.
Установите проверенные файлы репозитория выбранного SHA в `/srv/agelto` с сохранением прав
исполнения. SSH вызывает уже установленный скрипт. Изменения Compose, Nginx и скриптов
доставляйте отдельно после проверки совместимости с обеими версиями.

Для нового сервера создайте `.env.production` из `.env.docker.production.example` с правами 0600.
Заполните или замените значения по образцу, проверьте свободные порты PostgreSQL, Redis и S3.

```dotenv
COMPOSE_PROJECT_NAME=agelto_prod
IMAGE_REGISTRY=ghcr.io/axiomasoft
APP_URL=https://agelto.example.org
APP_BIND_ADDRESS=127.0.0.1
APP_PORT=8080
APP_GREEN_PORT=8081
ADMIN_EMAIL=admin@example.org
DB_DATABASE=agelto
DB_USERNAME=agelto
HORIZON_STOP_GRACE_PERIOD=450s
```

Далее работайте в Bash под пользователем деплоя. Задайте `SHA` равным опубликованному
40-символьному хешу. Первая установка создаёт базовые данные и администратора.
На действующей базе пропустите этот блок. До подключения CD существующая установка должна
работать на проверенном GHCR-теге полного SHA со всеми сервисами базового Compose.

```bash
set -euo pipefail
cd /srv/agelto
export IMAGE_TAG="${SHA:?}" COMPOSE_PROJECT_NAME=agelto_prod ENV_FILE=.env.production
mkdir -p storage/backups local/cd
make secrets:init
EXPECTED_SOURCE_SHA="$SHA" make prod:image:promote
make prod:infra:up
make prod:storage:init
make prod:migrate OWNER_GATE=approved
make prod:seed-base
make prod:admin:create PASSWORD_FILE=local/secrets/admin_initial_password
make prod:app:up
make prod:workers:up
make prod:readiness
```

Сохраните секреты и резервную копию вне хоста. Проверьте права чтения подготовленных
секретов для UID 33. При ошибке ACL исправьте доступ до запуска воркеров.
Если scheduler ещё не успел записать heartbeat, проверьте логи и повторите проверку готовности.

## 3. Переключение HTTP

В TLS-блоке хостового шаблона `docker/host/nginx/agelto.conf` подключите
`include /srv/agelto/docker/host/nginx/cd.conf;`. Во **всех** location приложения, включая
загрузки и API, замените `proxy_pass http://127.0.0.1:8080;` на `proxy_pass http://$agelto_backend;`.
Сохраните отдельный upstream WebSocket. Если порты изменились, синхронизируйте оба с `cd.conf`.
Дайте Nginx право прохода к `/srv/agelto/local/cd/current/green`, оставьте `local/secrets`
закрытым. Проверьте конфигурацию через `nginx -t`, затем выполните `systemctl reload nginx`.
Убедитесь, что `/up` по HTTPS на этом хосте возвращает 200 и заголовок `X-Agelto-Slot: app`.

Запустите `/srv/agelto/docker/scripts/deploy-prod.sh "$SHA"` с текущей версией.
Первый запуск принимает только здоровый комплект, записывает SHA в `local/cd/app/sha`
и создаёт ссылку `local/cd/current`. Повтор на здоровом SHA проверяет готовность без рестарта.

## 4. Обновление

До выпуска проверьте [резервную копию](../../operators/production/backups.md) и совместимость
схемы, формата очередей и общих файлов с предыдущим релизом. Разрешены только аддитивные
миграции. Отложите удаление и переименование столбцов, смену типов и обязательные поля без
совместимых значений до окончания окна отката. `migrate --force` выполняет все ожидающие
миграции, проверка их семантики остаётся за ревью. Не совмещайте выпуск с ротацией секретов,
ручным Compose-деплоем и восстановлением данных.

- Вручную запустите Production CD на `main` с `ref` и выключенным `publish_only`.
  Ref разрешается в SHA успешного push или ручного CI на `main`. Если артефакт истёк
  или CI пропустил сборку, для ещё не опубликованного текущего коммита повторите CI с `scope=routine`.
- Для автоматики задайте переменную **репозитория** `PRODUCTION_AUTO_DEPLOY=true`.
  Автозапуск учитывает успешные push в `main` этого репозитория с артефактом образов.
  Устаревший SHA пропускается. Для выключения удалите переменную.

Скрипт берёт `flock`, проверяет локальную пару для отката, скачивает четыре образа,
сверяет ревизию и метки зависимостей. Затем он останавливает scheduler и демоны, обе роли
Horizon через SIGTERM с их `stop_grace_period`. Не сокращайте стандартные 450 секунд Horizon.
Если воркер завершился с кодом 137, выпуск прерывается до миграций. Проверьте OOM и таймауты.
После `php artisan migrate --force` запускаются свободный HTTP-сервис и воркеры.
PostgreSQL, три Redis и S3 остаются на своих контейнерах. Doctor запускается отдельно по требованию.

Приёмка проверяет все пять сервисов данных, новый HTTP, семь фоновых сервисов и четыре роли
`process:daemon`. Атомарная замена ссылки `current` переключает новые запросы Nginx.
Следом скрипт проверяет HTTPS, заголовок активного сервиса и здоровье ещё раз.
Старый HTTP остаётся доступен текущим запросам до следующего выпуска. Перед следующим
переключением дождитесь завершения длинных загрузок на старом порту.

## 5. Откат и диагностика

При ошибке до остановки воркеров живой стек продолжает работу. При ошибке с начала остановки
до окончания проверок скрипт возвращает ссылку, поднимает локальные образы прежнего SHA,
проверяет сервисы и HTTPS, затем останавливает неудачный HTTP-контейнер. Даже успешный откат
оставляет задачу красной. Проверьте строку `Restored` в журнале. Схема БД сохраняется.

Для ручного отката отключите автозапуск, проверьте совместимость и запустите workflow с прежним
SHA или на сервере выполните

```bash
cd /srv/agelto
docker/scripts/deploy-prod.sh "$(cat local/cd/current/previous)"
```

Запись `previous` появляется после первого обновления. При прерывании питания или отсутствии
подтверждения отката сверьте SHA с журналом последнего успешного выпуска, проверьте
состояние контейнеров и повторите скрипт с известным рабочим SHA. Не удаляйте lock-файл,
тома и образы. При несовместимой схеме остановите выпуск и привлеките ответственного за БД.

```bash
cd /srv/agelto
IMAGE_TAG=$(cat local/cd/current/sha)
export IMAGE_TAG
slot=$(readlink local/cd/current)
prod=(docker compose -p agelto_prod --env-file .env.production -f docker-compose.prod.yml -f docker/compose.cd.yml)
docker ps
"${prod[@]}" ps -a
for role in relay reconcile feed project; do
    "${prod[@]}" exec -T "$slot" php artisan process:daemon "$role" --health -v
done
"${prod[@]}" exec -T "$slot" php artisan app:readiness --format=agent
```

После восстановления проверьте [продвижение работ и аренды](process-recovery.md#liveness),
очереди обеих ролей Horizon, панель и загрузку ассетов. При сбое сохраните SHA, стадию
и обезличенные логи затронутых сервисов.
