---
audience: dev
type: reference
status: living
---

# Чтение таблиц и экспорт Filament · 23.12.2026

В исходном lock OpenSpout 4.33.0 блокировал аудит. По [GHSA-84qc-g7hh-cwgg](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg) исправление вышло в 5.16.1, выпуск для 4.x не планируется. Новый lock фиксирует **5.16.2** (`bbda0e3b10d717aa4851e1a4a8402bae9b36e546`). В изоляции Composer 2.11.2 установил зависимости из lock. Оба режима аудита прошли. Исключение старой проверки CSV удалено, новых исключений нет.

## Граница совместимости

[Filament Actions 5.12.1](https://github.com/filamentphp/actions/blob/v5.12.1/composer.json) и проверенная версия [5.12.7](https://github.com/filamentphp/actions/blob/v5.12.7/composer.json) требуют OpenSpout `^4.23`. В проекте остался Filament 5.12.1. Временный корневой [псевдоним Composer](https://getcomposer.org/doc/articles/aliases.md#require-inline-alias) `5.16.2 as 4.99.99` позволяет установить проверяемую версию. Значение справа существует только для разрешения зависимостей. **Официальной совместимости с 5.x у этой пары нет.**

- Оба читателя используют неизменяемые параметры конструктора и `Row::$cells`. Перед чтением действует `XlsxResourceGuard`. Для недоверенных данных сохранять ограничения памяти, времени и изоляцию работника. Обновление библиотеки не доказывает полноту извлечения.
- В очереди экспорта Filament передаёт стиль вторым аргументом [Row::fromValues](https://github.com/filamentphp/actions/blob/v5.12.1/src/Exports/Exporter.php#L274). В [OpenSpout 5.16.2](https://github.com/openspout/openspout/blob/v5.16.2/src/Common/Entity/Row.php#L139) это высота строки. Для экспорта через Filament наследовать [SpreadsheetExporter](https://github.com/axiomasoft/agelto/blob/main/app/Filament/Support/SpreadsheetExporter.php). Адаптер отдельно передаёт стиль, запрещает преобразование текста CSV в формулы. Наследование напрямую от стандартного `Exporter` оставляет несовместимость. Проверены задача `CreateXlsxFile` и генерация из CSV до готовности XLSX. Стандартный потоковый генератор Filament обходил экспортёр и преобразовал текст `=1+1` в формулу. Контейнер приложения теперь подставляет `SpreadsheetStream`, который формирует строки тем же методом `SpreadsheetExporter::csvRow`. Действующий экспорт закупок `ProcurementEstimateExporter` использует PhpSpreadsheet.
- При смене Filament сначала сверить контракт экспорта и наличие поддержки 5.x. Когда ограничение позволит, заменить псевдоним обычным требованием, обновить lock в изоляции и проверить тесты с теми же данными. Сохранить защиту строк от интерпретации как формул.

## Проверка и откат

В контейнере без сети с отдельным vendor [тест совместимости](https://github.com/axiomasoft/agelto/blob/main/tests/Unit/Procurement/Document/Prepare/OpenSpoutCompatibilityTest.php) сначала выявил ошибки записи в readonly и передачи стиля. В обеих книгах скрытая позиция второго листа после фильтрации первого получала адрес первого. В XLSX с неполным диапазоном и физическим пропуском I4 терялась сумма L4. После исправления получены `sheet:2:row:4` и `361.5`. Заголовок со стилем и текстовые поля `=1+1`, `0012` прочитаны независимым PhpSpreadsheet. После проверки двух режимов экспорта прошли три теста, 24 утверждения, Pint и PHPStan max по изменённым классам.

На [изолированном стенде](runbooks/process-test-rig.md) с согласованными lock и vendor повторить проверки по одному файлу.

```bash
composer show --locked openspout/openspout
composer show openspout/openspout
composer audit --locked
composer audit
make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/OpenSpoutCompatibilityTest.php
make core-test-file TEST_FILE=tests/Unit/Procurement/Document/Prepare/DeterministicSpreadsheetEstimateParserTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Document/Prepare/TextGridRendererTest.php
make core-test-file TEST_FILE=tests/Feature/Procurement/Registry/ViewProcurementSummaryTest.php
```

Установленный образ ЕИС не обновлялся. Для выпуска и отката собирать согласованные образы приложения и подготовки с кодом и lock одной ревизии. Не подменять vendor работающих процессов. При откате по [протоколу](runbooks/live-development.md) на версию с уязвимым читателем оставить разбор недоверенных книг на паузе, сохранить оригиналы и контрольные точки. Схема БД от этой замены библиотеки не зависит.
