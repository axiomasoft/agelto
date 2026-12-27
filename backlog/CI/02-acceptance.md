# 02. Приёмка оптимизации CI

[Замеры и критерии](README.md) · [План оптимизаций](01-optimization.md) · [Аудит тестов](03-test-relevance.md)

## Итоговый зелёный контрольный `scope=full` на `main` (27.12.2026)

- **SHA:** `0bd3e5f03a6ce4e21c5d182a50ae29d1ca5eea3c` (Merge [PR #60](https://github.com/axiomasoft/agelto/pull/60))
- **Run ID:** [52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703) (`attempt: 1`, `workflow_dispatch`, `scope=full`)
- **Статус:** **`success`** — **`release-quality`: PASS**, **`coverage-merge`: PASS**, **`CI gate`: PASS**
- **Wall time:** **`61,82 мин`** (`1h1m49s`, `04:34:11Z -> 05:35:48Z`)
- **Пост-merge `push` CI на том же SHA (`0bd3e5f03`):** [52057417465](https://github.com/axiomasoft/agelto/actions/runs/52057417465) — **`success`** (`CI gate` PASS, `tests (4)` 5м55с, `e2e` 4м08с, `shards.json` обновлён).
- **Функциональные проверки:** **0 падений** во всех 38 джобах (`7 580 passed` в каждом из 5 `serial`, 3 `random`, `profile`, `1 804 + 1 886 + 1 955 + 1 934` в `coverage-1..4`; `faults 1..3`, `load 10/20`, `e2e`, `build-security`, `quality`, `phpstan`, `lint`, `schema`, `rust (agelto-supervisor)`, `rust (estimates-kit)`, `kit-build`, `kit-contract`, `docs`, `manifest` — все `success`).

### Сравнение: База → Волна 1 → Итог (Волны 1–5)

| Метрика | База `51047990209` (`474d34cdb`) | Волна 1 `51958043833` (`f9169e47d`) | Итог `52057423703` (`0bd3e5f03`) | Изменение к базе (к Волне 1) | Эффективный лимит (`budget / 1,5`) | Статус |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Wall time | 161,85 мин (103,42 чисто) | 78,12 мин | **61,82 мин** | −61,8% (−20,9%) | — | **PASS** |
| `serial-1..5` (мин) | 59,30 / 66,16 / 59,98 / 85,76 / 65,21 | 60,21 / 52,48 / 70,75 / 50,22 / 45,27 | **48,44 / 40,52 / 45,40 / 54,67 / 48,58** | — | — | Все `success` |
| Медиана `serial` | 65,21 мин | 52,48 мин | **48,44 мин** (`2 906 452 мс`) | **−25,7%** (−7,7%) | ≤ 60,00 мин (`5 400 000 мс`) | **PASS** |
| `random-104729/130363/155921` | — | 49,60 / 62,55 / 73,15 мин | **47,10 / 37,91 / 47,75 мин** | — | — | Все `success` |
| `profile` | 97,88 мин (fail) | 60,14 мин (fail) | **48,74 мин** (`2 924 415 мс`) | **−50,2%** (−19,0%) | ≤ 50,00 мин (`4 500 000 мс`) | **PASS** |
| `coverage-1..4` (с) | — | 1 011,8 / 1 053,0 / 1 574,8 / 1 012,5 | **759,05 / 1 147,09 / 775,97 / 699,60** | — | — | Все `success` |
| Сумма `coverage` (с) | 6 836,181 с | 4 652,149 с (fail) | **3 381,708 с** (`56,36 мин`) | **−50,5%** (−27,3%) | ≤ 4 000,00 с (`6 000 000 мс`) | **PASS (−618,3 с)** |
| `load (10)` / `load (20)` | — | 33,33 / 32,90 мин | **33,13 / 32,90 мин** (`04:36:12Z -> 05:09:20Z` / `04:36:14Z -> 05:09:08Z`) | — | — | **PASS** |
| `faults (1..3)` | — | 5,9 / 6,4 / 6,0 мин | **6,10 / 5,53 / 4,83 мин** | — | — | **PASS** |
| `e2e` | — | 4,4 мин | **4,27 мин** (`4m16s`) | — | — | **PASS** |
| Покрытие глобальное | ≥ 85,8% | 86,70% | **86,71%** | — | ≥ 85,8% | **PASS** |
| Критичные файлы (15 шт.) | ≥ 55% | 60,0%–100,0% | **60,0%–100,0%** (min `UrlPolicy.php`) | — | ≥ 55% | **PASS** |

### Покрытие 15 критичных файлов (`52057423703`)

| Файл | Statement coverage | Порог |
| --- | ---: | ---: |
| `app/Services/Procurement/Prepare/Archive/ArchiveEntryValidator.php` | 100,00% | ≥ 55% |
| `app/Repositories/Procurement/Crawler/ListingFinalizer.php` | 94,20% | ≥ 55% |
| `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php` | 93,45% | ≥ 55% |
| `app/Services/Procurement/Screening/ScreeningPolicy.php` | 93,08% | ≥ 55% |
| `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php` | 92,61% | ≥ 55% |
| `app/Repositories/Procurement/Ai/ScreeningFinalizer.php` | 91,01% | ≥ 55% |
| `app/Services/Procurement/Process/Daemons/RecoveryReconciler.php` | 91,01% | ≥ 55% |
| `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php` | 89,67% | ≥ 55% |
| `app/Services/Documentation/PrivateDocumentationLocator.php` | 89,32% | ≥ 55% |
| `app/Services/Procurement/Proxyma/Catalog/ProfileResolver.php` | 85,71% | ≥ 55% |
| `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php` | 83,98% | ≥ 55% |
| `app/Services/Procurement/Process/Execution/WorkRunner.php` | 81,56% | ≥ 55% |
| `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php` | 79,75% | ≥ 55% |
| `app/Services/Health/ApplicationReadiness.php` | 78,89% | ≥ 55% |
| `app/Services/Procurement/Network/UrlPolicy.php` | 60,00% | ≥ 55% |

### Фазовые тайминги app/DB (`52057423703`, `AGELTO_PHASES_NS`)

| Сэмпл | `Duration`, с | `laravel`, с | `setup`, с | `refresh`, с | `restore`, с | `fingerprint`, с (вызовы) | `truncate`, с (вызовы) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `coverage-1..4` (сумма под PCOV) | 3 381,71 | 401,91 | 721,31 | 272,81 | 89,91 | **26,38 (1 324)** | **13,48 (1 923)** |
| `profile` | 2 922,56 | 244,88 | 637,46 | 343,85 | 108,75 | **36,51 (1 321)** | **16,10 (1 923)** |
| `serial-1` (медиана) | 2 904,16 | 235,92 | 627,90 | 342,22 | 105,78 | 38,52 (1 321) | 14,70 (1 923) |

Для сравнения с Волной 1 (`51958043833`):
- `coverage-1..4` `laravel`: `1 257,3 с -> 401,9 с` (**−68,0%, 3,1× быстрее**);
- `coverage-1..4` `setup`: `1 862,8 с -> 721,3 с` (**−61,3%, 2,6× быстрее**);
- `coverage-1..4` `fingerprint`: `220,5 с -> 26,4 с` (**−88,0%, 8,4× быстрее**);
- `coverage-1..4` `truncate`: `154,4 с -> 13,5 с` (**−91,3%, 11,4× быстрее**).

### История контрольных `scope=full` прогонов Волн 3–5

| Run ID | Commit | `migration_begin` (`cov`) | `fingerprint` (`cov`) | `truncate` (`cov`) | `coverage` сумма | `profile` | Результат |
| --- | --- | ---: | ---: | ---: | ---: | ---: | --- |
| [52025796071](https://github.com/axiomasoft/agelto/actions/runs/52025796071) | `fb7f3b2be` (PR #57) | 41 | 170,8 с | 197,1 с | 4 504,55 с (FAIL) | 51,92 мин (FAIL) | Флейки + медленные VM |
| [52039819301](https://github.com/axiomasoft/agelto/actions/runs/52039819301) | `b29330160` (PR #58) | 95 (регрессия) | 74,4 с | 161,8 с | 3 853,80 с (PASS) | 51,51 мин (FAIL) | Unscoped `fingerprint()` |
| [52048737937](https://github.com/axiomasoft/agelto/actions/runs/52048737937) | `f74db6a0c` (PR #59) | 41 | 34,9 с | 214,5 с | 4 332,37 с (FAIL) | 40,22 мин wall (PASS) | Slow-VM draw на `cov-1/3` |
| [52057423703](https://github.com/axiomasoft/agelto/actions/runs/52057423703) | `0bd3e5f03` (PR #60) | **41** | **26,38 с** | **13,48 с** | **3 381,71 с (PASS)** | **48,74 мин (PASS)** | **100% GREEN** |

## Итоговый вердикт приёмки

**Вердикт: GO.** Все критерии `backlog/CI/` и `tests/performance-budget.json` выполнены с запасом без удаления тестов и без ослабления проверок.
