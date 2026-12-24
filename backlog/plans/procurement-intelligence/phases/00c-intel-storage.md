# Фаза 00c · Карточка `I0`. Внешняя БД `agelto_intel`, `AnalysisPayloadStore` и тестовый контур `agelto_intel_test`

Карточки [I0.1](../cards/I0.1.md), [I0.2](../cards/I0.2.md) приняты. Контракты и ограничения для последующих изменений — в [спецификации](../specs/11-intel-storage.md); оставшиеся испытания — в [фазе 07](07-pilot.md).

## Шаги реализации

### 1. Подключение `intel` и переменные окружения

### 2. Единые `SMALLINT`-словари и `AnalysisPayloadStore`

### 3. Миграции владения `I0` в `database/migrations/intel/` (ровно 4 таблицы из 16 по матрице [S11 §2](../specs/11-intel-storage.md))

### 4. Расширение изолированного тестового стенда `agelto_core_test` (закрытие P0.4 и P1.6)

### 5. Обязательный тест `tests/Feature/Procurement/Intelligence/IntelDatabaseIsolationTest.php`

## Приёмка
