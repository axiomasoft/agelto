---
audience: dev
type: reference
status: living
---

# Команды — шпаргалка

Полный список целей: `make help`. Корневой `Makefile` только делегирует в `docker/Makefile`; цели
называются `<область>:<действие>` и не переключают окружение скрытой переменной.

## make: локальная разработка

| Команда | Что делает |
|:--|:--|
| `make vendor:sync` / `vendor:check` | Клонирует закреплённые коммиты приватных пакетов (AzGuard, Proxyma) из `docker/private-vendors.lock.json` / проверяет их без изменений |
| `make secrets:init` | Создаёт игнорируемые файлы внутренних секретов Compose |
| `make infra:preflight MODE=dev ENV_FILE=.env.example` | Проверяет Docker, vendor, env, секреты и порты без запуска, сборки и загрузки образов |
| `make bootstrap MODE=dev\|prod-build ENV_FILE=<файл>` | Возобновляемая начальная настройка: vendor → секреты → проверка → образы и зависимости → миграции, базовые сиды и проверка здоровья |
| `make dev:up` / `dev:down` / `dev:ps` / `dev:health` | Жизненный цикл dev-стека и проверка `/up` |
| `make dev:logs [SERVICE=app]` / `dev:shell` | Логи и `bash` внутри `app` |
| `make dev:artisan ARGS="..."` / `dev:composer ARGS="..."` | Artisan или Composer внутри `app` |
| `make agent:artisan ARGS="..."` | Artisan без TTY (для скриптов и агентов) |
| `make dev:migrate` / `dev:seed-base` / `dev:seed-demo` | Миграции, базовые сиды, демо-учётные записи (нужен `DEV_SEED_PASSWORD`; существующих пользователей не трогает) |
| `make dev:admin-create PASSWORD_FILE=<путь>` / `dev:admin-reset` | Создать или сбросить пароль SuperAdmin; пароль читается из файла, а не из аргументов |
| `make doctor:local` | Laravel Doctor для локальной среды (только чтение) |
| `make readiness:check` | Активная проверка БД, кэша, хранилища, релиза, ассетов, Horizon и планировщика; `/up` её не заменяет |
| `make assets:check` / `assets:sync` / `assets:repair` | Проверка и восстановление ассетов Filament (образ, секреты и БД не меняются) |
| `make documentation:check` | Собирает VitePress и проверяет границы закрытой документации в образе |

Тесты и контроль качества — в [тестировании](process/testing.md): `make test:edit` (быстрый
цикл с Pest TIA), `make test:full` (полный набор без TIA), `make quality` (аудит Composer, PHPStan,
Pint, Rector в режиме проверки и весь набор тестов).

## make: образ и production

| Команда | Что делает |
|:--|:--|
| `make image:build IMAGE_TAG=<неизменяемый-тег>` | Собирает пару образов `app` + `doctor` из одного SHA; тег `latest` запрещён |
| `make prod:config ENV_FILE=.env.production` | Только отрисовка production-Compose |
| `make prod:doctor IMAGE_TAG=<тег>` | Одноразовый Doctor на образе, без `--fix` |
| `make prod:deploy:{code,php-deps,frontend,runtime}` | Подтягивает готовый образ и пересоздаёт сервисы выбранного класса; нужны `IMAGE_TAG` и `COMPOSE_PROJECT_NAME` |
| `make prod:image:promote` / `prod:deploy:image` | Подтянуть готовый тег без сборки на хосте / то же с пересозданием runtime |
| `make host:check` / `host:preflight` / `host:apply` | Проверка и настройка чистого Ubuntu-хоста по профилю ([операторам: развёртывание](../operators/production/manual-deployment.md)) |

Остальные цели `prod:*`, `backup:check`, `release:check`, `rollback:check`, `restore:check`,
`rotation:check` описаны в [инвентаре команд](../operators/production/commands.md#current-command-inventory);
он генерируется из кода и является единственным контрактом команд, а этот документ объясняет
отдельные из них.

## artisan: конвейер процессов

| Команда | Назначение |
|:--|:--|
| `process:status [--platform=]` | Охват площадок и воспроизводимые метрики без запуска работы |
| `process:run-status {run} [--details]` | Снимок одного запуска из журнала в JSON |
| `process:run {profile} [--kind=fresh] [--from= --to=] [--preview]` | Ручной запуск обхода по профилю; `--preview` показывает окно без постановки работы |
| `process:control {action} {target}` | Команды оператора: `pause`, `resume`, `cancel-work`, `cancel-run`, `retry-fault`, `retry-failed-item`, `release-reviewed-listing`, `ack-incident` (`--user`, `--reason`, `--expected`) |
| `process:daemon {relay\|reconcile\|feed\|project} [--health\|--alive]` | Демоны Process Core |
| `process:schedule-acquisition` | Планирование обходов по расписанию (запускает планировщик) |
| `process:sync-documents`, `process:sync-analysis` | Регистрация обработчиков и ёмкостей хранилища для скачивания и подготовки документов; `process:sync-analysis` также открывает период бюджета и создаёт недостающие цели исполнения для аккаунтов `direct_api` (выполняются при развёртывании) |
| `process:diagnose {platform?} [--kind=] [--proxy-budgets] [--work-id=] [--trace-id=] [--chain --procurement-id=] [--json]` | Проверки площадки по штатным данным; `--proxy-budgets` — бюджеты прокси и нагрузка; `--work-id`, `--trace-id`, `--chain --procurement-id=` — графовая диагностика цепочки работ и первопричины отказа (`--json` для машинного вывода) |
| `process:diagnostics [--json]` | Поиск зависших и аномальных состояний с агрегированным алертом |
| `process:health-report [--sli] [--json]` | Отчёт о состоянии и операционные SLI |
| `process:platform-readiness {platform} [--local]` | Проверка готовности площадки (сертификаты и доступность) |
| `cleanup:run [--handler=] [--dry-run] [--apply] [--due] [--limit=]` | [Единая очистка](cleanup-pipeline.md). По умолчанию только просмотр |
| `process:retention`, `process:prune-history` | Для переходов разрешён только --dry-run на партиционированной схеме. Снятие через partitions:maintain |
| `process:metrics-rebuild {projector}`, `process:metrics-rebuild-resume` | Пересборка счётчиков проекции и снятие зависшей блокировки |
| `pipeline:status` | Срез по статусам документов и анализа |
| `horizon:role-status --role=core\|prepare` | Проверка, что Horizon нужной роли запущен |
| `app:readiness [--only=] [--format=agent\|json]` | Активные проверки готовности приложения |
| `partitions:maintain` | Создаёт партиции `prc_events` и `prc_revisions` на 3 месяца вперёд |
| `documents:purge-temp [--seconds=]` | Удаляет устаревшие временные файлы конвейера |

## artisan: площадки и правила

| Команда | Назначение |
|:--|:--|
| `platform:validate [code]` | Проверка определения площадки и политик без обращения к БД и сети |
| `platform:sync-catalog [--platform=] [--provider=]` | Идемпотентная синхронизация каталога источников |
| `parsing-rules:{validate,publish,export,history,rollback,auto-heal} {platform} {stage}` | Жизненный цикл правил разбора площадки: проверка, публикация или черновик, выгрузка JSON/схемы, история, откат, автоподбор правила по сломанному образцу |
| `crawler:okpd2-sync [--dry-run]` | Обновляет дерево ОКПД2 из НСИ |
| `crawler:verify-document-uid` | Авторизованная проверка идентификаторов вложений ЕИС |
| `ref:load-classifiers [okpd2\|ktru\|okved2\|kbk]` | Загрузка справочников `ref_*` |
| `desktop:workstation {register\|bind\|unbind\|status\|disable\|enable\|rotate-token}` | Рабочие станции desktop-воркера ([desktop-воркер](desktop-worker.md)) |

## artisan: LLM и ИИ

| Команда | Назначение |
|:--|:--|
| `llm:agenthub:sync [connection]` | Синхронизация каталога AgentHub (по расписанию каждую минуту) |
| `llm:agenthub:register-webhook [--connection=] [--url=]` | Регистрация webhook в AgentHub |
| `llm:billing:sync [--days=7]` | Сверка расходов аккаунтов с API провайдеров и проверка лимитов расхода (по расписанию каждый час) |
| `ai:cost-report [--days=7] [--currency=USD]` | Учтённая стоимость и незакрытые резервы |
| `ai:cost-reconcile --from= --to= --file=` | Сверка с выгрузкой биллинга ([сверка](runbooks/billing-reconcile.md)) |
| `ai:prompts:sync [--check]` | Синхронизация файловых промтов в БД; `--check` только сверяет |
| `ai:prompts:apply {id} [--dry-run]` | Применить одобренное предложение по промту |
| `ai:caches {list\|prune}` | Кэш контекста: список и очистка |
| `ai:storage:lifecycle` | Применяет правила жизненного цикла объектов на бакете |
| `ai:tools:doctor` | Наличие и версии системных бинарей подготовки документов |
| `estimate:parse {source} [--dry-run\|--live --cap=]` | Локальный разбор сметы; `--live` идёт через общий журнал запросов и требует бюджетный потолок. Без `--profile` цель выбирается по политикам маршрутизации, как в конвейере; `--profile=<имя>` задаёт явный профиль (конфигурация или каталог) |
| `estimate:eval:run`, `estimate:eval:compare`, `estimate:eval:diff` | Прогон по эталонам, сравнение прогонов, построчный diff ([Golden Eval Gate](ai/golden-eval-gate.md)) |
| `estimate:fixtures:{manifest,import,verify}`, `estimate:gold:{build,import}` | Эталонный корпус: манифест, импорт, проверка, золото |
| `estimate:dataset:{import,export}` | Импорт и экспорт обучающих примеров (JSONL: `sft` или `dpo`) |
| `estimate:fields:audit`, `estimate:bench:formats` | Заполненность полей позиций; сравнение вариантов представления документа |
| `estimate:prompts:suggest` | Критик промтов по diff-отчётам: кладёт предложения в очередь |
| `procurement:convert-xlsx-to-pdf {in} {out}`, `procurement:parse-gsfx` | Служебные конвертеры, которые вызывает подготовка документов |
| `admin:create-initial`, `admin:reset-password` | Первый SuperAdmin и сброс пароля (`--password-file`) |

## Расписание

В `routes/console.php` каждую минуту запускаются сердцебиение планировщика, `process:schedule-acquisition`,
`llm:agenthub:sync` и `cleanup:run --due --apply`. Интервалы отдельных [политик очистки](cleanup-pipeline.md)
задаются в Filament. Каждые 5 минут выполняются `process:health-report`, `process:diagnostics` и `horizon:snapshot`.
Ежечасно запускается `llm:billing:sync`, ежедневно — `partitions:maintain`, еженедельно — `process:platform-readiness eis`.
