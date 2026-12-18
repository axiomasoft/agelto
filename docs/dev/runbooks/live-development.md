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

## Контроль конвейера

- [CleanupPipeline](../cleanup-pipeline.md) работает по политикам обработчиков. Сначала `php artisan cleanup:run --dry-run`, применение только в рамках согласованной очистки. Учитывай защиту оригиналов и повторяй проверку кандидатов перед удалением.
- [DocumentBackpressure](document-retention.md#маленький-диск-и-backpressure) ограничивает выдачу download и prepare. Сохраняй возможность разгрузки через screening, extraction, publication и очистку. Проверь паузы, флаг `auto_analysis_enabled`, квоты и очереди до изменения порогов.
- [Liveness](process-recovery.md#liveness) проверяй при изменении выдачи, lease и лимитов. Запусти тесты из `tests/Feature/Procurement/Process/Liveness/` через `make core-test-file TEST_FILE=...`. `--alive` допускает degraded, для приёмки нужен `--health`.
- [AzGuard](../admin-panel.md#авторизация-azguard) проверяет права панели и решения политик. Для новой операции проверь разрешённый и запрещённый сценарии, включая прямой вызов действия.
