---
audience: dev
type: howto
status: living
---

# Выкладка

Приложение выкладывают неизменяемой парой образов `agelto/app` + `agelto/doctor` с одним SHA. На сервере образы не
собираются, исходники в контейнеры не монтируются, `vendor` и frontend входят в образ. Порядок для оператора без CI —
[ручное развёртывание](../../operators/production/manual-deployment.md); здесь — механика и проверки.

## Как выкатывается релиз

Для выкладки через реестр задайте `COMPOSE_PROJECT_NAME`, путь к существующему `ENV_FILE`, неизменяемый `IMAGE_TAG` и
`IMAGE_REGISTRY` (имя хоста или `хост:порт`). `docker/scripts/release-deploy.sh` подтягивает образы и пересоздаёт сервисы
`app`, `horizon`, `horizon-prepare`, `scheduler` и демоны Process Core (`process-relay`, `process-reconciler`,
`process-feeder`, `process-projector`), а при включённом дополнении — `agelto-supervisor`, командой `up -d --no-build
--wait --remove-orphans`, затем выполняет `php artisan app:readiness --format=agent` в контейнере `app`. Схема БД и
перезапуск очередей — отдельные процедуры оператора.

| Команда | Когда |
|:--|:--|
| `make prod:deploy:code` | изменился код |
| `make prod:deploy:php-deps` | изменились PHP-зависимости (Composer на сервере не запускается) |
| `make prod:deploy:frontend` | изменились frontend-артефакты |
| `make prod:deploy:runtime` | изменилась среда исполнения |
| `make prod:image:promote` | подтянуть готовый тег без пересоздания и сборки |
| `make prod:deploy:image` | подтянуть готовый тег и пересоздать сервисы |

Все они требуют `IMAGE_TAG` и `COMPOSE_PROJECT_NAME`; класс выбирает намерение и предпроверку, но не способ сборки.

Документация — часть образа приложения. Перед продвижением релиза, затрагивающего `docs/` или границу приватной
документации, выполните `make documentation:acceptance` на закоммиченном кандидате: оно записывает SHA кандидата и
digest образа ([приватная документация](../private-documentation.md)). Развёртывание одних исходников документацию не
публикует.

## Очереди и остановка

`stop_grace_period` контейнера `horizon` (`HORIZON_STOP_GRACE_PERIOD`, по умолчанию 450 с) должен превышать самый
длинный таймаут супервизора из `config/horizon.php`: стандартные 10 секунд Docker убили бы задание. Полная цепочка
`таймаут задания < таймаут супервизора < stop_grace_period < retry_after` — в [Process Core](../process-core.md#стадии-очереди-и-таймауты)
и [затор Horizon](../runbooks/horizon-backlog.md).

## Проверки после выкладки

1. После `--wait` проверьте `/up` и статус сервисов выбранного Compose-проекта. Зелёный `/up` сам по себе выкладку не
   подтверждает.
2. `make prod:readiness` (то же, что `app:readiness`) проверяет БД, кеш, хранилище, состояние релиза, ассеты Filament,
   Horizon и сердцебиение планировщика.
3. После миграции, одобренной владельцем (`make prod:migrate OWNER_GATE=approved`), выполните идемпотентное начальное
   наполнение `make prod:seed-base` и создайте администратора `make prod:admin:create PASSWORD_FILE=<файл>`. Пароль не
   передаётся опцией CLI, а сброс пароля не входит в выкладку.
4. `make prod:doctor IMAGE_TAG=<тег>` запускает одноразовый образ `doctor`: он возвращает ненулевой код и при
   предупреждении, ничего не исправляет и удаляется после проверки.

## Смежное

- [Docker в проде](../docker/production.md) — устройство стека.
- [Команды](../commands.md) и [реестр команд оператора](../../operators/production/commands.md#current-command-inventory).
