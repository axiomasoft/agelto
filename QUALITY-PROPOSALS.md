# Предложения по качеству

Крупные изменения и решения на уровне политики, которые не вошли в компактные ветки. Номера закреплены за потоками:
- 1–11 — CI, quality gates и тестовая инфраструктура;
- 12–18 — краулинг, desktop-worker, очередь загрузок, архивы и разбор документов;
- 20–29 — безопасность, миграции, транзакции и биллинг;
- 30–37 — новые гейты CI и глубокие проверки.

## CI и quality gates

### 1. Опубликовать в Proxyma типизированное истечение окна отправки (`DispatchWindowExpired`, `MAX_TICKET_TTL_MS`)
Корень падения `ProviderJointSendTest` («latest-start истёкший после commit») был в Proxyma: поздний отказ отправки
(`dispatch_outcome=not_dispatched`) не освобождал lease, `inflight` висел до реконсилера после `expires_at`.
Исправлено в `axiomasoft/proxyma` (коммиты `181c7c0`, `357d879` из ветки `fix/release-lease-on-not-dispatched`, влитой в `main` merge-коммитом без squash), пин в
`docker/private-vendors.lock.json` и `runtime-inputs.json` поднят на `357d879`.
Оставшееся из исходного замечания: типизированный `DispatchWindowExpired` и константа `QueueLimits::MAX_TICKET_TTL_MS`
в Proxyma так и не появились — код `agelto` их не использует, отдельное предложение к Proxyma.

### 2. Общий shellcheck-гейт для всех скриптов
Решено: шаг `ShellCheck (all shell scripts)` добавлен в `preflight` (`.github/workflows/ci.yml`) и закреплён в
`docker/tests/ci-contract.sh` (`shellcheck -S warning` для `docker/scripts/*.sh`, `scripts/*.sh`,
`docker/php/entrypoint.d/*.sh`, `docker/postgres/*.sh`).

### 3. Сборка desktop-worker под Windows и раннее обнаружение падения Chrome
Перенесено во внешний репозиторий `axiomasoft/browsehub` (вместе с воркером `browsehub-worker`).

### 4. Дешёвая сборка документации в preflight
Решено: быстрый шаг `vendor/bin/pest --no-tia --compact tests/Unit/Docs/DocsIntegrityTest.php` добавлен в `preflight`
(`.github/workflows/ci.yml`) при изменении `docs` или `php`, при сохранении обязательной проверки в `make core-quality` (`rig.py`).

### 5. Автоматический подсчёт сигнальных счётчиков
`test_schema_inventory.py`, канарейка периметра ядра и матрица админ-маршрутов требуют ручной правки чисел при
каждом новом файле. Лучше хранить сгенерированный инвентарь и проверять его через `--check`, как OpenAPI-снимок.

### 6. Rust: пин тулчейна в крейтах и аудит зависимостей
Решено: в `tools/agelto-supervisor/rust-toolchain.toml` и `tools/estimates-kit/rust-toolchain.toml` закреплён
тулчейн `1.100.1`, а в CI (`rust-supply-chain` и `deep-checks.yml`) работает `cargo-deny` по общей политике `tools/deny.toml`.

### 7. Красный main и TIA baseline не должны жить долго
main и TIA baseline были красными несколько дней подряд: изменения вливались без зелёного CI. Предлагается
защита ветки main с обязательным `CI gate` и TIA baseline, а также ночной прогон TIA на main.

### 8. Линтер и тесты для JS расширения desktop-worker
Перенесено во внешний репозиторий `axiomasoft/browsehub`.

### 9. Сквозная трассировка цепочки обработки
Решено внутри `agelto`: сквозной `trace_id` (32-hex, `TraceId` / `ExecutionCorrelation`) пробрасывается от листинга до публикации — через payload и наблюдатель задач BrowseHub (`AgeltoBrowseHubTasks`, `AgeltoProcessCoreTaskObserver`), `BoundedToolProcess` и `tool_supervisor.py` (`AGELTO_TRACE_ID`), `tools/estimates-kit --trace-id`, а также корреляцию событий Proxyma и LLM (`CallerExecutionPort`, `ProviderNetwork`, `WorkFinalizer`); типизированные отказы и графовая диагностика подключены (см. #16, #17).
Ограничение: приём и проброс `trace_id` внутри внешних вендорных репозиториев (`axiomasoft/browsehub`, `axiomasoft/agenthub`, `axiomasoft/controllm`) остаётся вне скоупа `agelto`.

### 10. Вернуть запись чтений файлов в TIA без поломки нативных дескрипторов
Pest TIA при записи графа подменяет `file://` пользовательской обёрткой `ReadCapture`: PHP не умеет `fsync()` по её
потокам и не передаёт их в `proc_open()` как `'file'`-дескрипторы. Поэтому `TestCase` сейчас останавливает захват чтений
до загрузки приложения (граф строится по покрытию и watch-паттернам, без точечных чтений не-PHP файлов). Варианты вернуть
точность: инъектируемый порт долговечной записи для `ReceiptStore` и readiness-проба без `'file'`-дескрипторов либо
доработка `ReadCapture` в самом Pest (наследовать нативный поток и отдавать настоящий fd).

### 11. Порог покрытия 85.8% оставлен без изменений; найден и закрыт «молчаливый» долг по командам
Глобальное покрытие просело до 85.28% не из‑за ветки, а из‑за кода, добавленного в `main` без тестов (Sprintbox, команды
`ai:benchmark:*`, `llm:reservations:reconcile`, чтение заголовков листов). Порог не снижался: добавлены реальные тесты.
Они сразу вскрыли три SQL‑ошибки в командах, которые не запускались ни в одном тесте (несуществующие колонки
`llm_provider_calls.created_at`, `prc_procurements.external_id`, `prc_analysis_runs.screening_json/created_at`) — исправлены.
Предложение: считать покрытие по подпроцессам (`IsolatedPhpRunner`, `ZipArchiveAdapter`), иначе крупные модули выглядят
непокрытыми, хотя тесты на них есть; а также гейт «новый файл без единого теста» в preflight.

## Безопасность, миграции, транзакции и биллинг

### 20. Поздний чек после `release_stale_unknown_reserve`
Решено: учёт и закрытие зависших резервов (`llm:reservations:reconcile`) согласованы с жизненным циклом леджера.

### 21. Асимметрия учёта `llm_accounts.ledger_reserved_micros`
Решено: движение счётчика `ledger_reserved_micros` привязано к конкретному `catalog_account_id`.

### 22. Outbox Centrifugo без очистки и с общей ролью БД
Решено: добавлена диагностика возраста старейшей строки `bh_control_outbox` (`BrowseHubTaskRepository::oldestControlOutboxAgeSeconds()`,
`controlOutboxBacklog()` и `ProcessLedgerInspector::staleControlOutbox()`), а также SQL-шаблон ограниченной роли
`bh_control_outbox_reader` в `docker/postgres/init-browsehub-outbox-role.sql` (только `SELECT, DELETE` на `public.bh_control_outbox`).

### 23. Сессионные advisory-локи загрузки
Перенесено во внешний репозиторий `axiomasoft/browsehub`.

### 24. Брошенные multipart-загрузки в S3
Решено: истечение `staging/` настроено в `docker/scripts/storage-bootstrap.sh`, lifecycle-правила управляются через
`MinioLifecycleManager`, а очистка незавершённых multipart/staging при терминальных владельцах выполняется в `BrowseHubTaskRepository`.

### 25. Sprintbox: типизированные ошибки и подтверждение разрушающих действий
Решено: добавлен enum причин `SprintboxErrorReason` в `SprintboxException`/`SprintboxClient`, а разрушающие действия
`sprintbox:boxes delete` защищены `--force`/подтверждением.

### 26. Секреты и цепочка поставки в `setup-ru-vds-proxy.sh`
Решено: добавлены `--password-file`/`--password-stdin`, установка Docker из официального apt-репозитория с GPG-ключом,
маскирование пароля в stdout и защита SSH-порта под `sudo`; в Docker-режиме в `scripts/setup-ru-vds-proxy.sh` образ
закреплён по digest (`3proxy/3proxy:0.9.5@sha256:6088165319625fe36ffe816613e36a9d0b004c911261103e1c0e733ca89000a9`).

### 27. AgentHub webhook и выбор секрета по `connection`
Частично выполнено в `AgentHubWebhookController`: неизвестный `?connection=` возвращает `401`, ограничен размер тела
(`65536` байт), возвращается `503` при `LockTimeoutException`/Redis и заданы таймауты. Осталось: подпись
`connection_id` со стороны `axiomasoft/agenthub`.

### 28. Единая таксономия ошибок desktop API
Перенесено во внешний репозиторий `axiomasoft/browsehub`.

### 29. Откат миграции `detail_part` удаляет данные
Решено: `down()` миграции `2026_12_09_100002_extend_prc_desktop_download_tasks_for_detail_part.php` проверяет наличие
строк с `task_kind = 'detail_part'` и прерывает откат исключением `LogicException`.

## Краулинг, загрузка и разбор документов

### 12. Явная причина во всех `ArchiveValidationException`
Решено: параметр `ArchiveViolation` сделан обязательным во всех адаптерах архивов (7z/ZIP/RAR), `StoredDocumentWriter`
и `NativeEstimateParser`.

### 13. Общая схема кодов ошибок Rust ↔ PHP
Перенесено во внешний репозиторий `axiomasoft/browsehub`.

### 14. Типизированный статус desktop-задачи
Перенесено во внешний репозиторий `axiomasoft/browsehub`.

### 15. Таймаут и завершение дочерних процессов doc-kit
Частично выполнено: `DocKitRunner` в `agelto` переведён на `BoundedToolProcess` (`tool_supervisor.py`).
Осталось: внутренний таймаут и управление группой процессов `pdftotext` во внешнем репозитории `axiomasoft/agenthub`.

### 16. `ClassifiedFailure` для LLM-провайдеров и анализа сметы
Решено: добавлены узлы `FailureNode::Llm` и `FailureNode::Estimate`, перечисления `LlmFailure` и `EstimatePipelineFailure`,
метод `NativeParseException::failure()`, `FailureClassifier`, а также диагностическая интеграция в обработчики стадий и
`AttemptFailureRepository`.

### 17. Сквозной correlation id от листинга до разбора
Решено: сквозной `trace_id` пробрасывается от листинга до разбора внутри `agelto` (см. #9), а построение цепочки и
первопричин реализовано в `WorkChainReadRepository`, `WorkChainDiagnostics` и команде
`process:diagnose --work-id|--trace-id|--chain --procurement-id [--json]`.

### 18. Метрики отказов разбора ЕИС
Решено: для XML и RSS разбора ЕИС добавлена классификация `EisXmlParseFailure::UnexpectedSchema` с политикой
`FailureRecovery::Escalate` и сигналом/метрикой эскалации.

## Новые гейты CI и глубокие проверки

### 30. desktop-worker: перейти на sqlx 0.9 ради исправленного SQLite
Перенесено во внешний репозиторий `axiomasoft/browsehub`; устаревший `ignore` для `RUSTSEC-2026-0459` удалён из `tools/deny.toml`.

### 31. `lock_timeout` для прогона миграций
Решено: в `config/database.php` добавлены настраиваемые `migration_lock_timeout` (`DB_MIGRATION_LOCK_TIMEOUT`, по
умолчанию `'5s'`) и `migration_statement_timeout` (`DB_MIGRATION_STATEMENT_TIMEOUT`, по умолчанию `'60s'`). Подписчики
на `MigrationsStarted`/`MigrationsEnded`/`NoPendingMigrations`/`MigrationFailed` в `AppServiceProvider` через
`MigrationSessionTimeoutRepository` задают сессионные таймауты на `pgsql` (без слепого retry), чтобы локальные
`SET LOCAL` внутри отдельных миграций сохраняли приоритет, а по завершении сессия сбрасывается через `RESET`.

### 32. Добить выжившие мутанты в расчёте стоимости LLM
Решено: исправлен `docker/scripts/mutation-run.py`, добавлены unit-тесты на граничные условия `PricingSnapshot`, `CostMath`
и `DatabaseFailureClassifier`; в `tests/mutation-profiles.json` установлены пороги `min_score: 100` для
`process-db-failures` и `min_score: 87` для `llm-cost`.

### 33. estimates-kit: поднять `agenthub-doc-kit` до тега с calamine 0.40
Решено: ветка `refactor/ci-polish-20261212` репозитория `axiomasoft/agenthub` влита в `main` (`a47e7ee`) и
выпущен тег `v1.2.0-rc.2`; `tools/estimates-kit` закреплён на `tag = "v1.2.0-rc.2"` (`calamine 0.40.0`,
`zip 9.9.0`, `quick-xml 0.42.0`); `cargo-deny-tools.sh` и osv-scanner чистые.

### 34. Packman: не запрещать действия Filament на страницах без ресурса (вход в панель)
Решено: ветка `fix/allow-resourceless-filament-actions` репозитория `axiomasoft/packman` влита в `main`
(`144fdae`). Правило приведено к поведению AzGuard: для компонента без ресурса действует ответ Filament
по умолчанию, иначе разрешение, а запрет остаётся только для виджетов, которые панель не исключила. Узкого
исключения для SimplePage было мало: ресурсы ControLlm не используют `AuthorizesResource` (их закрывают
собственные `canX()`), поэтому на `/admin/ai/providers/create` пропадали кнопки «Создать» и «Отмена».
Пин Packman закреплён на merge-коммите `144fdae`, обход в `AdminPanelProvider` удалён.

### 35. `ProviderJointSendTest`: fences потребителя не перепроверяются после ожидания слота
Решено: Proxyma выдаёт permit только в окне 1 с до слота, а `ProviderNetwork::await()` после `16e241e5` спал
на `DemandWait` до самого `retryAt`, поэтому permit появлялся в момент claim и изменение в конце ожидания
проигрывало гонку. Теперь после каждого шага ожидания (≤500 мс) резерв повторяется, permit берётся заранее,
и транзакция claim перепроверяет fences владельца после ожидания.

### 36. Playwright: сценарии e2e не обновлены под ControLlm (английские подписи, новый путь prompts)
Решено в e2e: сценарии используют подписи формы ControLlm и путь `/admin/ai/prompts` (редирект со старого
пути намеренно не покрывает prompts).

### 37. ControLlm: перевести подписи форм и карточек на русский
Формы и карточки ресурсов ControLlm (15 файлов, около 200 подписей: «Provider code», «API Base URL»,
«Prompt Settings» и т. д.) заданы английскими строками в коде, хотя у пакета есть `resources/lang/ru`, а
`docs/operators/panel/ai-setup.md` описывает русские подписи («Код провайдера», «Адрес API»). Предлагается
перевести подписи в ControLlm через `__('controllm::…')` с файлами en/ru, затем вернуть русские селекторы в
`e2e/operator-workflow.spec.ts` и `e2e/admin-navigation-responsive.spec.ts`.
