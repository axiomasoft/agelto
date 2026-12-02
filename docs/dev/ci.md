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

## Локальные проверки

| Что | Команда |
|---|---|
| Стиль | `vendor/bin/pint --test` |
| Статический анализ | `vendor/bin/phpstan analyse` (уровень max, без baseline) |
| Один файл тестов на стенде | `make core-test-file TEST_FILE=tests/...` |
| Полное качество | `make core-quality` |
