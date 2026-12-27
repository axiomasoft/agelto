# Ускорение Agelto CI

[Бэклог](../README.md) · [Правила CI](../../docs/dev/ci.md) · [Изолированный стенд](../../docs/dev/runbooks/process-test-rig.md)

Цель — быстрее получать достоверный результат при том же составе проверок (**0 удалённых тестов, 0 ослабленных проверок, порогов, бюджетов и gates**). Все оптимизации Волн 1–5 объединены в `main` ([PR #50](https://github.com/axiomasoft/agelto/pull/50)–[#60](https://github.com/axiomasoft/agelto/pull/60)) и подтверждены **100% зелёным контрольным `scope=full`** ([run 52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703) на `0bd3e5f03`, `release-quality`: PASS, `coverage-merge`: PASS, `CI gate`: PASS).

## Карта задач и актуальность (на 27.12.2026)

| Файл | Статус | Что внутри |
| --- | --- | --- |
| [02-acceptance.md](02-acceptance.md) | **Закрыто: GO** | Контрольный `scope=full` [52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703) на `0bd3e5f03`: wall **61,82 мин**, медиана `serial` **48,44 мин** (≤ 60 мин), `profile` **48,74 мин** (≤ 50 мин), сумма `coverage` **3 381,71 с** (≤ 4 000 с), **86,71%** покрытия, 0 падений. |
| [01-optimization.md](01-optimization.md) | **Закрыто (Волны 1–5 в `main`)** | Все 4 фикса стабильности, 96 новых standalone Unit-файлов (`11 -> 107`), параллельный `ci-unit`, кеш `StageRegistry`/`LoadConfiguration`/`AzGuard`/`AdminPanelProvider`, `shortPolicy` (27 с) + `workers=2`, event-trigger DDL watcher, replica-role `DELETE` (15,9× быстрее `TRUNCATE`) и zero-detoast MVCC digests. |
| [03-test-relevance.md](03-test-relevance.md) | **Этап 1 объединён в `main`** | Доказательный аудит 896 файлов (5 370 объявлений, 7 606 исполнений JUnit), эксперименты с дефектами C1–C3 (не удалены без отдельного решения владельца), теги `permanent-core` / `frozen-unidock-layer`. |
| [measurements-20261222.md](measurements-20261222.md) | Исторические замеры (22.12.2026) | Архивный контекст до merge PR #50. |
| [pilot-20261222.md](pilot-20261222.md) | Исторические замеры (22.12.2026) | Архивный отчёт пилота до merge PR #50. |

## Итоговые показатели (до PR #50 vs актуальный `main`)

- Репозиторий `axiomasoft/agelto` — **публичный** (`visibility: public`), стандартные Linux-минуты GitHub Actions бесплатны.
- Цепочка merge в `main`:
  - Волна 1: [PR #50](https://github.com/axiomasoft/agelto/pull/50) (`24372cb17`), стабилизация [PR #51](https://github.com/axiomasoft/agelto/pull/51) (`26bbd8d32`), [PR #52](https://github.com/axiomasoft/agelto/pull/52) (`1bcc29b20`), [PR #53](https://github.com/axiomasoft/agelto/pull/53) (`76196a838`), [PR #54](https://github.com/axiomasoft/agelto/pull/54) (`f9169e47d`).
  - Волна 2: [PR #55](https://github.com/axiomasoft/agelto/pull/55) (`1610cb348`), аудит тестов [PR #56](https://github.com/axiomasoft/agelto/pull/56) (`360b097a7`).
  - Волна 3 (категория B + параллельный `ci-unit`): [PR #57](https://github.com/axiomasoft/agelto/pull/57) (`fb7f3b2be`).
  - Волна 4 (Filament cache, `shortPolicy`, lazy AST, 2 флейка): [PR #58](https://github.com/axiomasoft/agelto/pull/58) (`b29330160`).
  - Волна 4b (изоляция `fingerprint()` по `current_schema()` + активация DDL watcher): [PR #59](https://github.com/axiomasoft/agelto/pull/59) (`f74db6a0c`).
  - Волна 5 (replica-role `DELETE` + zero-detoast MVCC digests): [PR #60](https://github.com/axiomasoft/agelto/pull/60) (`0bd3e5f03`).
- Актуальный обычный `push` CI на `main` (`0bd3e5f03`): [run 52057417465](https://github.com/axiomasoft/agelto/actions/runs/52057417465) — **success** (`CI gate` PASS, `tests (4)` 5м55с, `e2e` 4м08с). На PR #59 routine CI [52047731980](https://github.com/axiomasoft/agelto/actions/runs/52047731980) прошёл за **8м25с**.
- Зелёный контрольный `scope=full` на `main` (`0bd3e5f03`): [run 52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703) — **success**, wall **61,82 мин** (`1h1m49s`):

| Метрика | База `51047990209` (`474d34cdb`) | Волна 1 `51958043833` (`f9169e47d`) | Итог `52057423703` (`0bd3e5f03`) | Лимит (`budget / 1,5`) | Статус |
| --- | ---: | ---: | ---: | ---: | --- |
| Wall time | 161,85 мин (103,42 чисто) | 78,12 мин | **61,82 мин** | — | **PASS** |
| Медиана `serial` (из 5) | 65,21 мин | 52,48 мин | **48,44 мин** (`2 906 452 мс`) | ≤ 60,00 мин (`5 400 000 мс`) | **PASS** |
| `profile` | 97,88 мин (fail) | 60,14 мин (fail) | **48,74 мин** (`2 924 415 мс`) | ≤ 50,00 мин (`4 500 000 мс`) | **PASS** |
| Сумма `coverage` (4 шарда) | 6 836,181 с | 4 652,149 с (fail) | **3 381,708 с** (`56,36 мин`) | ≤ 4 000,00 с (`6 000 000 мс`) | **PASS (−618,3 с запас)** |
| Глобальное покрытие | ≥ 85,8% | 86,70% | **86,71%** | ≥ 85,8% | **PASS** |
| Критичные файлы (15 шт.) | ≥ 55% | 60,0%–100,0% | **60,0%–100,0%** | ≥ 55% | **PASS** |

### Незакрытые опциональные решения (не блокируют CI)

- Предложения **C1–C3** из [test-relevance-audit-20261226.md](test-relevance-audit-20261226.md) (~30–33 с экономии `coverage`) намеренно **не применялись** без отдельного подтверждения владельца.
- Вывод `frozen-unidock-layer` на Этапе 5 дополнительно снимет **`~1 427 с`** `coverage` и **`~14,7 мин`** `serial`/`profile`.
