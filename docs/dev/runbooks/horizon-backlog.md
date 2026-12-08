---
audience: dev
type: runbook
status: living
---

# Затор Horizon

Длина очереди Redis и статус Horizon не показывают, что ждёт и что завершено: это определяют работа, попытки и outbox в
PostgreSQL ([восстановление](process-recovery.md), [управление стадиями](process-controls.md)).

1. `process:status` и детализация работы: что находится в `ready`, `admitted`, `running`, `deferred` и `blocked`.
2. Проверьте готовность демонов `relay`, `reconcile`, `feed`, `project` и скоупы паузы. Если очередь растёт, а работа
   допущена, смотрите супервизор нужной очереди (`supervisor-process-listing`, `-acquisition`, `-download`, `-prepare`, `-ai`,
   `-publication`) и его таймаут в `config/horizon.php`.
3. Число воркеров допущенную ёмкость не увеличивает: полосы W и C ограничены резервами в БД
   ([стадии и очереди](../process-core.md#стадии-очереди-и-таймауты)).
4. `stop_grace_period` контейнера `horizon` (по умолчанию 450 с) обязан превышать самый долгий таймаут супервизора, иначе
   остановка убьёт задание ([выкладка](../process/deploy.md#очереди-и-остановка)).
5. Истёкшее владение восстанавливает `reconcile`; ручной повтор — действие `retry-fault` или `retry-failed-item`.
