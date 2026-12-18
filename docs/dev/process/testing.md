---
audience: dev
type: howto
status: living
---

# Тестирование

## Запуск

Поднимите изолированный стенд `agelto_core_test` и выберите файл или предметную группу.

```bash
make core-test-up
make core-test-file TEST_FILE=tests/Feature/Admin/Panel/FilamentTableContractTest.php
make core-test-observability
make core-quality
```

Раннер привязывает команды к отдельным PostgreSQL, Redis и объектному хранилищу,
блокирует внешний трафик и сохраняет JUnit и вывод в
`storage/app/testing/process-core/reports/`. Остальные цели перечислены в [ранбуке стенда](../runbooks/process-test-rig.md).

`make core-manifest-sync` обновляет SHA-256 контрактных фикстур и `resources/corpus/estimates/gold/`.
Манифест сохраняет инвентарь сценариев и историческое происхождение исходников. При изменении
других staged inputs обновите их записи в `tests/Fixtures/ProcessCore/runtime-inputs.json`.
Для миграций используется собственный inventory схемы и проверка каталога PostgreSQL.

### Уровни наборов

| Когда | Что входит | Команда |
|---|---|---|
| После правки | изменённые файлы и их предметная группа | `make core-test-file TEST_FILE=tests/...`, `make core-test-<группа>` |
| Перед пушем | наборы `Unit` и `Feature` параллельно | `make core-test-fast` |
| Только чистые тесты | `tests/Unit` без миграций домена | `CORE_TEST_PARALLEL=4 make core-test-unit` |
| CI на PR | наборы `Unit`, `Feature`, `Integration` (выбор по умолчанию в `phpunit.xml`) | `SHARD=1/4 make core-test-shard` … `4/4` |
| Сбои процессов | `tests/Integration/Procurement/Faults` и связанные файлы | `make core-test-faults` |
| Нагрузка | набор `Load`; в обычный выбор не входит | `make core-test-load` |
| Полная регрессия | все наборы, включая `Load` на малом корпусе, и сверка исходных сценариев | `make core-test-regression` |

`make core-test-fast` запускает столько процессов Pest, сколько ядер доступно (от 2 до 16).
`CORE_TEST_PARALLEL=N` задаёт число явно, например `CORE_TEST_PARALLEL=3` на загруженной машине.
Каждый процесс получает свою базу `agelto_test_test_<N>`: Laravel создаёт её и применяет
миграции один раз на процесс, тесты внутри откатываются транзакцией. Тесты replay работают в
собственной схеме, поэтому общего состояния между процессами нет.

При переносе тестов сверяйте два полных прогона регрессии, включая Load и последовательный проход.
Команда `python3 docker/tests/process-core/compare_test_moves.py --before before/junit*.xml --after after/junit*.xml`
читает записи `domain-layout` из `tests/Fixtures/ProcessCore/platforms-move-map.json`. Проверяются все файлы
партии, полные имена с параметрами, число утверждений и успешное выполнение каждого сценария без дублей.

Набор `Integration` остаётся последовательным: его тесты запускают отдельные ОС-процессы
(Horizon, демоны, конкурентные транзакции) против базы `agelto_test`. Поэтому в него включён и
тест `tests/Integration/Procurement/E2e/ProcessPipelineE2eTest.php` с дочерним Horizon.
Для него `tests/Pest.php` сохраняет `RefreshTestDatabase` при последовательном запуске.
Новые тесты с отдельными процессами размещайте в `tests/Integration`. Тесты `Faults` ждут
реальные сроки аренды (около 45 с на сценарий), поэтому весь набор идёт несколько минут.

PostgreSQL стенда уже настроен для тестов: `fsync`, `synchronous_commit` и `full_page_writes`
выключены, WAL минимальный.

### Браузерные сценарии

Сценарии Playwright (`playwright test`, на стенде — через `core-test-e2e`) используют отдельные сохранённые состояния входа
SuperAdmin, Operator и Analyst. Проверяются права оператора, поиск и открытие соответствия статусов и правка адреса
провайдера ИИ без обращения к провайдеру.

Релизная проверка `bash docker/tests/clean-install-e2e.sh` использует отдельную копию точного `HEAD`, одноразовый Compose
project, свои БД, тома и учётные данные; `E2E_ADMIN_EMAIL` и `E2E_ADMIN_PASSWORD_FILE` задают тестовые данные входа явно.

`make documentation:acceptance` — приёмка приватной документации без внешних учётных данных: отклонение активных SVG, целевой
корпус Pest, проверки vendor, VitePress и образа, изолированный прогон Playwright на хеши, заголовки, выход и отзыв прав
([приватная документация](../private-documentation.md)).

## Правила

- Тесты изолированы от рабочих и dev-БД и media: гейт `Tests\Support\TestEnvironmentGuard` прерывает прогон на «не той»
  БД. Если тест упал по этой причине, сначала проверьте окружение, а не обходите гейт.
- Формат: только `test('<намерение по-русски>', fn)`, без `it()`.
- LLM-вызовы — только через тестовые двойники и локальный HTTP-сервер; живых запросов к провайдерам нет, внешний трафик
  стенда заблокирован.
- Модели создаются фабриками `X::factory()`; для статусов и связей используйте состояния фабрик и `->for()` / `->has()`.

## TIA (Test Impact Analysis)

`make core-test-tia` записывает граф зависимостей на изолированном стенде и служит для диагностики затронутых тестов. Для
приёмки используйте `core-test-*`: целевые файлы, предметные и регрессионные наборы запускаются с `--no-tia`, а результат
подтверждает выполнение выбранных тестов на текущем дереве.

Постоянные проверки поведения хранятся в `tests/`; одноразовый эксперимент допустим только в изолированном тестовом контексте
и с фейками внешних сервисов.

## Структурированный вывод для агентов

`laravel/pao` — единственный форматировщик такого вывода. Цели Make передают в контейнер `app` маркеры агентов
(`CLAUDECODE`, `CURSOR_AGENT`, `AI_AGENT`), и Pest, Paratest и PHPStan возвращают один структурированный JSON-результат;
`php artisan test` делегирует Pest и даёт тот же контракт, остальные команды Artisan выводят обычный текст. Второй
обёртки вывода не добавляйте и не считайте наличие маркера доказательством: контракт проверяет схему фактического stdout
при успехе и при ошибке (`tests/Support/PaoParatestContractTest.php`).

## Стиль кода

`make core-quality` запускает Pint в режиме проверки, PHPStan на `level: max`, архитектурные тесты и проверки
документации ([статический анализ](../static-analysis.md)).

## Смежное

- [Первый прогон тестов после клонирования](../getting-started.md).
- [Реестр команд](../../operators/production/commands.md#current-command-inventory) — целевые команды тестов и качества.
