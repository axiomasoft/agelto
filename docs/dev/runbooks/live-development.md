---
audience: dev
type: runbook
status: living
---

# Локальная работа при живых процессах

До правок и после запуска проверь контейнеры и строгое здоровье каждой роли. В dev используй тот же проект и файл окружения, с которыми поднимали стек. Пример для стандартного проекта из корня репозитория

```bash
dev=(docker compose -p agelto_dev --env-file .env -f docker-compose.yml)
docker ps
"${dev[@]}" ps -a
for role in relay reconcile feed project; do
    "${dev[@]}" exec -T app php artisan process:daemon "$role" --health
done
```

- При недоступном Docker, отсутствующей роли или ошибке проверь логи и [восстановление](process-recovery.md). Не считай стенд исправным по одному `/up`. Без доступа к стенду работай изолированно.
- Сохрани список работающих сервисов, паузы и текущие запуски. Dev монтирует исходники. При активном обходе, разборе смет или отсутствии окна обслуживания используй отдельное дерево с собственными зависимостями и [тестовый стенд](process-test-rig.md). Не запускай в живом дереве смену ветки, замену `local/vendors/`, Composer, генерацию autoload или массовое удаление файлов.
- При согласованном обслуживании останови поступление работы по [правилам управления](process-controls.md). Выполни `"${dev[@]}" stop scheduler process-feeder process-relay process-reconciler process-projector horizon horizon-prepare`, дождись завершения заданий без принудительного kill. Останови остальные потребители этого дерева, включая HTTP. Не сокращай `stop_grace_period`. При ошибке остановки не меняй зависимости.
- После обновления зависимостей подними прежние сервисы через `up -d --wait` с их именами, проверь обе роли Horizon, scheduler и повтори проверки выше. После изменения PHP-кода перезапусти затронутые долгоживущие процессы. Сними только свои паузы после проверки движения работ. Не удаляй тома и не запускай сброс БД.
- [CI](../ci.md) выбирает проверки через `docker/scripts/ci/plan.py`. Обязателен зелёный CI gate. После правок workflow запускай `bash docker/tests/ci-contract.sh`, для shell — ShellCheck. В [Production CD](production-deploy.md) используй только проверенный SHA и совместимые с предыдущей версией миграции.

## Безопасная синхронизация хостового `vendor/`

Не перезаписывай `vendor/` и `autoload` под работающими процессами `agelto_dev`: несовпадение классов между OPcache, долгоживущими воркерами и новыми файлами вызывает ложные отказы и `handler_hold`.

1. **Сними исходное состояние** и сохрани текущие паузы (`acquisition`, `documents` и прочие — снимать можно только свои):

   ```bash
   dev=(docker compose -p agelto_dev --env-file .env -f docker-compose.yml)
   docker ps
   "${dev[@]}" exec -T app php artisan process:status
   for role in relay reconcile feed project; do
       "${dev[@]}" exec -T app php artisan process:daemon "$role" --health
   done
   ```

2. **Штатно останови всех потребителей хостового дерева.** При активном обходе или разборе смет сначала поставь/подтверди паузы через `process:control`, затем дождись завершения задач без принудительного kill и без сокращения `stop_grace_period`:

   ```bash
   "${dev[@]}" stop scheduler process-feeder process-relay process-reconciler process-projector horizon horizon-prepare app
   "${dev[@]}" ps -a
   ```

   Если хотя бы один потребитель не остановился штатно, обновление `vendor/` запрещено.

3. **Проверь приватные вендоры и обнови `vendor/` строго по `composer.lock`.** При отсутствии нужных расширений PHP (например, `ext-zip`) на хосте не используй `--ignore-platform-reqs` — запускай Composer внутри образа PHP 8.6 стенда с текущим UID:GID:

   ```bash
   bash docker/scripts/vendor-sync.sh --check
   docker run --rm --network bridge --cap-drop=ALL --security-opt=no-new-privileges \
       --user "$(id -u):$(id -g)" --workdir /var/www/html \
       -e COMPOSER_HOME=/tmp/composer -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
       --mount "type=bind,src=$PWD,dst=/var/www/html" \
       --entrypoint composer agelto_core_test_php:local \
       install --no-interaction --prefer-dist --no-progress
   docker run --rm --network bridge --cap-drop=ALL --security-opt=no-new-privileges \
       --user "$(id -u):$(id -g)" --workdir /var/www/html \
       -e COMPOSER_HOME=/tmp/composer -e COMPOSER_CACHE_DIR=/tmp/composer-cache \
       --mount "type=bind,src=$PWD/composer.json,dst=/var/www/html/composer.json,readonly" \
       --mount "type=bind,src=$PWD/composer.lock,dst=/var/www/html/composer.lock,readonly" \
       --entrypoint composer agelto_core_test_php:local \
       audit --locked --no-interaction
   ```

   Для работы без перерыва используй отдельный `git worktree` с собственным `vendor/` и [изолированным стендом](process-test-rig.md).

4. **Подними прежние сервисы и перепроверь здоровье** (без `migrate:fresh` и без удаления томов):

   ```bash
   "${dev[@]}" up -d --wait scheduler process-feeder process-relay process-reconciler process-projector horizon horizon-prepare app
   docker ps
   "${dev[@]}" exec -T app php artisan process:status
   for role in relay reconcile feed project; do
       "${dev[@]}" exec -T app php artisan process:daemon "$role" --health
   done
   ```

   Убедись, что паузы сохранились, а `vendor/composer/installed.json` соответствует `composer.lock`.

## Инварианты конвейера

1. **Слоты прокси (`67f75a1a3`).** Старые `detail` в `deferred(proxy_wait)` вытесняли работающие download, screening и extraction. Даже при наступившем `due_at` они не могут занять слот. В `ProxySlotLedger::ranked` за свободные места конкурируют только `running` с действующим lease. Сохраняй `proxy_wait_since` для диагностики и приоритета после claim. Это касается и `admitted`. Учитывай отдельно уже занятые слоты BrowseHub.
2. **Загрузки и буфер (`760e3e774`).** Медленные prepare и screening занимали весь лимит первичных загрузок. В `AutomaticDownloadPolicy` и `AdmissionSnapshot` разделяй число загрузок и общее число источников. При четырёх загрузках и буфере 2 допустимы ещё два источника в prepare/screening. Пятый download запрещён. Как только загрузка переходит дальше, восполняй освободившееся место в пределах [лимитов и дискового бюджета](document-retention.md#маленький-диск-и-backpressure). Сохраняй возможность разгрузки через screening и extraction.
3. **Ложный `handler_hold` (`166b355a9`).** Временный отказ Proxyma до отправки (`final_send_cas_denied`) и доказанное истечение окна активации после commit дают `not_sent`, расчёт резерва с нулевой суммой и `deferred(provider_unavailable)`. После claim требуй подтверждение `not_dispatched` для той же попытки. При неизвестном исходе не повторяй POST вслепую. Если CLI и воркер с разными UID не могут писать в один дневной лог, `DailyLogFallback` направляет очищенную запись в stderr. Ни один из этих сбоев не должен расходовать бюджет `handler_fault`.
4. **Временный диск (`d681635e7`).** После гибели воркера резерв `documents.temporary` может остаться в `writing`. Истечение lease само по себе не доказывает остановку инструмента. После потери владельца `RecoveryReconciler::recoverPrepareWrites` повторяет очистку. Пустой доступный каталог без владельца и блокировок допускает очистку через `PrepareStorageRepository::stoppedWithoutOwnerFile`. При `tool-*.active` со значением `unconfirmed` сохраняй резерв и свидетельства для `PrepareWorkspace`. Возвращай байты только после проверки удаления. Не обнуляй резервы вручную.

После правок `app/` в dev в согласованное окно штатно перезапусти `horizon-1`, `horizon-prepare-1` и все `process-*` (relay, reconciler, feeder, projector). Старый код в долгоживущих процессах и OPcache может вызвать ложный `handler_hold`. Повтори `--health` и проверь продвижение работ до снятия своих пауз. Если перезапуск запрещён, сообщи, что процессы ещё не перечитали изменения.

Быстрая проверка на изолированном стенде

```bash
make core-test-file TEST_FILE=tests/Feature/Procurement/Process/Liveness/PipelineConcurrencyInvariantsTest.php
```

## Контроль конвейера

- [CleanupPipeline](../cleanup-pipeline.md) работает по политикам обработчиков. Сначала `php artisan cleanup:run --dry-run`, применение только в рамках согласованной очистки. Учитывай защиту оригиналов и повторяй проверку кандидатов перед удалением.
- [DocumentBackpressure](document-retention.md#маленький-диск-и-backpressure) ограничивает выдачу download и prepare. Сохраняй возможность разгрузки через screening, extraction, publication и очистку. Проверь паузы, флаг `auto_analysis_enabled`, квоты и очереди до изменения порогов.
- [Liveness](process-recovery.md#liveness) проверяй при изменении выдачи, lease и лимитов. Запусти тесты из `tests/Feature/Procurement/Process/Liveness/` через `make core-test-file TEST_FILE=...`. `--alive` допускает degraded, для приёмки нужен `--health`.
- [AzGuard](../admin-panel.md#авторизация-azguard) проверяет права панели и решения политик. Для новой операции проверь разрешённый и запрещённый сценарии, включая прямой вызов действия.
