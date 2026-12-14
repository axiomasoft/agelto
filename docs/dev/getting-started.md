---
audience: dev
type: howto
status: living
---

# Требования и локальный запуск

## Требования

- Docker + Docker Compose v2 (`docker compose`, не легаси `docker-compose`).
- `make` (обёртка над `docker/Makefile`, см. [`commands.md`](commands.md)).
- Docker + Make достаточно для текущего dev command surface. Frontend использует закреплённый
  `pnpm` (версия в `packageManager` файла `package.json`); production запускает только заранее собранный immutable `IMAGE_TAG` через
  явный Compose project — build на production host не выполняется.

## Первый запуск

```bash
cp .env.example .env
make bootstrap MODE=dev ENV_FILE=.env COMPOSE_PROJECT_NAME=agelto_dev
# vendor → create-only file secrets → preflight → immutable image → dev dependencies → migrate → base seed → health
```

Bootstrap возобновляем: он записывает только этап, статус и SHA исходников в игнорируемый
`local/secrets/.bootstrap-progress`, сохраняет существующие байты секретов и именованные volumes и
после неудачного этапа печатает точную команду повтора. В dev он применяет миграции и
идемпотентные базовые данные; он никогда не сбрасывает пароли, не развёртывает, не чистит и не
удаляет volumes. Демо-данные включаются явно через `make dev:seed-demo` и требуют непустого
локального `DEV_SEED_PASSWORD`.

Чтобы создать первого администратора, передайте пароль только через читаемый файл; он никогда
не передаётся значением CLI и не выводится:

```bash
make bootstrap MODE=dev ENV_FILE=.env COMPOSE_PROJECT_NAME=agelto_dev \
  ADMIN_PASSWORD_FILE=/secure/path/initial-admin-password
```

`local/vendors/{azguard,proxyma,packman}` — игнорируемые вложенные checkout, а не submodule.
Отслеживаемый lock-манифест (`docker/private-vendors.lock.json`) закрепляет для каждого
репозитория origin, полный SHA коммита и allowlist пакетов Composer. Получите их командой
`make vendor:sync`. Перед сборкой выполните `make vendor:check`: он отказывает при
отсутствующем checkout, чужом origin, неверном SHA или грязном рабочем дереве пакета.

`infra:preflight` нужен несекретный env-файл Compose и сгенерированные файлы `local/secrets/`.
Он никогда не печатает значения и не создаёт ресурсы Docker; используйте `MODE=prod-build` перед
сборкой образа и `MODE=prod-runtime` перед работой с уже собранным production-стеком.

Для кандидата production-образа bootstrap останавливается перед любой мутацией хоста:

```bash
make bootstrap MODE=prod-build ENV_FILE=.env.production IMAGE_TAG=<immutable-tag> COMPOSE_PROJECT_NAME=agelto_build
```

Он только собирает и проверяет контракт неизменяемого образа и Compose. Подготовка хоста, pull,
миграции, релиз, откат и резервное копирование остаются работой оператора production.

Релизные образы всегда идут парой: `agelto/app` и `agelto/doctor` получают один и тот же
неизменяемый тег, ревизию исходников и аттестацию lock приватных vendors. Собирайте и публикуйте
эту пару только из чистого checkout на машине сборки; носитель отклоняет `latest` и проверяет push
в локальный registry с последующим чистым pull, прежде чем тег можно передать в production.

Проверка живости: `make dev:ps`, `curl http://localhost:8080/up` (healthcheck-эндпоинт, тот же, что
слушает Docker `healthcheck` — см. [`docs/dev/docker/index.md`](docker/index.md)).

## `.env`: ключевые группы

- Стандартные Laravel/DB/Redis/S3(MinIO) — как в любом Laravel-проекте, см. `.env.example`.
- Ключи провайдеров ИИ (см. [контур LLM](llm-providers.md)): `GEMINI_API_KEY`, `OPENAI_API_KEY`, токены AgentHub
  (`AGENTHUB_*`). `config/llm.php` читает их как значения секретов, которые аккаунты провайдеров в админке
  ссылаются по имени; сами ключи в репозиторий не попадают. Ключ Gemini получают в
  [Google AI Studio](https://aistudio.google.com/) — для локальной разработки это личный ключ.
- Маршрут исходящих вызовов задаётся профилями маршрутов пакета Proxyma, а не переменной окружения
  ([сетевой слой](network-layer.md)): для провайдеров ИИ — профиль `llm` (`OUTBOUND_PROVIDER_ROUTE_PROFILE`).
  Для локальной разработки обычно не нужен.
- Автоматический конвейер, «Перезапустить разбор», массовый повтор сбойных и `estimate:parse` без
  `--profile` выбирают модель и аккаунт по политикам маршрутизации в БД; `LLM_ANALYSIS_PROFILE` участвует
  только при явном выборе (`--profile`, ручной запуск кандидата с карточки сметы). Работа только с ключом API —
  в [запуске только с ключом API](parsing/api-key-only.md).
- Прочие пороги и пределы читаются из `config/*.php` и из [настроек панели](runtime-settings.md); справочник
  ключей окружения — `.env.example` и `config/`.

## Тесты

```bash
make agent:artisan ARGS="test --compact" # non-TTY Laravel test run
make test:parallel PROCESSES=4           # isolation proof; 2..16 processes
```

Изоляция от рабочих и dev-БД — гейт `Tests\Support\TestEnvironmentGuard`; правила и стенд — в
[тестировании](process/testing.md). Параллельный воркер проверяет токен БД до первой миграции, а все диски приложения
остаются под `storage/framework/testing`.

## Дальше

- [`architecture.md`](architecture.md) — домены и раскладка `app/**`.
- Пайплайн своей задачи — [`document-pipeline.md`](document-pipeline.md),
  [`llm-providers.md`](llm-providers.md), [`crawling-pipeline.md`](crawling-pipeline.md).
- [`commands.md`](commands.md) — шпаргалка команд одним листом.
- [`docs/dev/docker/index.md`](docker/index.md) — устройство контейнерного стека подробнее.
# Local secrets

Перед запуском Compose выполните `make secrets:init`. Он создаёт игнорируемые файлы
`local/secrets/` с режимом 0600 и никогда не печатает их значения. Повторный запуск сохраняет
значения; `docker/scripts/secrets-init.sh --root . --rotate <name>` используйте только для
подготовки `<name>.next`.