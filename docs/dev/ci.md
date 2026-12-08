---
audience: dev
type: reference
status: living
---

# CI

Основной workflow — `.github/workflows/ci.yml`. Все сторонние actions закреплены по SHA, у каждой
задачи есть `timeout-minutes`, параллельные запуски одной ветки или PR отменяются (`concurrency`).
Обязательная проверка для защиты ветки одна — `CI gate`.

## Когда что запускается

| Событие | Путь |
|---|---|
| `pull_request`, `push` в `main` | По изменённым областям (`dorny/paths-filter`): `php`, `docs`, `browser`, `image` |
| `schedule` (понедельник 04:00 UTC), `release`, `workflow_dispatch` | Полный путь: все задачи, включая релизные выборки, покрытие, faults и load |

Пуш в другие ветки CI не запускает. Чтобы прогнать полный путь на ветке, используйте
`workflow_dispatch` с `--ref <ветка>`.

## Граф задач

```mermaid
flowchart LR
    C[changes] --> PF[preflight<br/>lint, PHPStan, unit-тесты стенда]
    C --> BS[build-security<br/>образы + Trivy]
    PF --> Q[quality<br/>PR/push]
    PF --> T[tests ×4 шарда<br/>PR/push]
    PF --> RS[release-samples<br/>serial, selected, profile, random]
    PF --> CS[coverage-shards ×4] --> CM[coverage-merge<br/>пороги покрытия]
    RS --> RQ[release-quality]
    CM --> RQ
    PF --> FA[faults]
    PF --> LO[load ширина 10, 20]
    PF --> E2[e2e Playwright]
    Q & T & RQ & FA & LO & E2 & BS --> G[CI gate]
```

`CI gate` принимает `success` и `skipped` для задач, не нужных этому изменению. Для
`schedule`, `workflow_dispatch` и `release` обязательны все релизные задачи.

## Стоимость

Полный путь занимает несколько часов машинного времени: самая длинная задача — выборка `serial`
(около 3,5 часа), затем `selected`, нагрузочные наборы и шарды покрытия. После перехода
репозитория в закрытый режим минуты Actions платные, поэтому полный путь запускается раз в
неделю, на релиз и вручную. При падении перезапускайте только упавшие задачи
(`gh run rerun <id> --failed`).

## Дополнительные workflow

- `coverage-shards.yml` — на PR, меняющих сборку покрытия, сравнивает шардированное покрытие с
  нешардированным.
- `tia-baseline.yml` — записывает граф Test Impact Analysis при изменении PHP-кода в `main` и раз
  в неделю.

## Preflight и кэши

`preflight` — быстрый барьер без тестового стенда: actionlint и контракт CI, unit-тесты
инструментов стенда, Pint и оба прогона PHPStan. Дорогие задачи ждут его, поэтому ошибка стиля
или типов стоит минуты, а не часы.

| Кэш | Где | Ключ | Кто пишет |
|---|---|---|---|
| Composer | `preflight` | `composer.lock` | только `push` в `main` |
| Результаты PHPStan | `preflight`, `$RUNNER_TEMP/phpstan` | `composer.lock`, обе конфигурации PHPStan, коммит | только `push` в `main` |
| Образы и зависимости стенда | `setup-core-test` | входы образа | только `push` в `main` |

Pull request только читает кэши. PHPStan сам проверяет сохранённый результат и заново
анализирует изменённые файлы и всё, что от них зависит, поэтому восстановленный кэш не скрывает
ошибки. У строгой конфигурации `phpstan-strict-offsets.neon` отдельный файл результата, чтобы
два прогона не сбрасывали кэш друг друга.

## Локальные проверки

Полный путь CI локально не повторяют. Достаточно проверить то, что затронуто изменением, а
полный набор оставить CI.

Подготовка: PHP 8.6, `composer install` и три приватных vendor-репозитория (`azguard`,
`proxyma`, `packman`) в `local/vendors` на коммитах из `docker/private-vendors.lock.json`
(см. [Начало работы](getting-started.md)).

### Перед каждым коммитом

| Что | Команда | Время |
|---|---|---|
| Стиль изменённых файлов | `vendor/bin/pint --dirty` | секунды |
| Статический анализ | `vendor/bin/phpstan analyse` | ~30 с холодный, секунды с кэшем |
| Строгие обращения к массивам, если менялся `app/**/Process` | команда из шага CI `PHPStan strict array offsets` | секунды с кэшем |
| Затронутые тесты | `make core-test-file TEST_FILE=tests/...` | минуты |

### Перед пушем, если менялись CI, Docker или стенд

| Что изменилось | Команда |
|---|---|
| `.github/**` | `bash docker/tests/ci-contract.sh` (нужен Docker для actionlint) |
| `docker/tests/process-core/**`, `docker/scripts/**` | `python3 -B -m unittest discover -s docker/tests/process-core -p 'test_*.py'` |
| `composer.json`, `composer.lock` | `php docker/tests/php-platform-contract.php` |
| vendor-репозитории, `.dockerignore`, Dockerfile | `bash docker/tests/vendor-contract.sh` (собирает образ) |
| скрипты развёртывания | `bash docker/tests/deploy-repositories-contract.sh` |

### Только в CI

Шарды полного набора, выборки релизного качества, покрытие, faults, load и Playwright
запускает CI. Локально `make core-quality` повторяет задачу `quality` целиком; запускайте её,
когда меняете архитектурные тесты, документацию со ссылками на код или схему.

Тестовый стенд использует фиксированный Compose-проект `agelto_core_test`. Два стенда на одной
машине мешают друг другу: перед `make core-test-up` проверьте `docker ps`, после работы
выполните `make core-test-down`.

### Для агентов

Агент действует так же: точечные проверки по таблицам выше, без полного прогона CI. Если CI
упал, перезапускайте только упавшие задачи: `gh run rerun <id> --failed`.
