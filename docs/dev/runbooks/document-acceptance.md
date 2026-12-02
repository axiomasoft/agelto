---
audience: dev
type: runbook
status: living
---

# Приёмка документного контура

Download и PDF prepare активированы через `DocumentRuntime`. Общие Process owners выполняют
admission/claim/checkpoint/finalize/recovery; `DocumentFeeder` только создаёт ready work.
Скачивание создаёт отдельный prepare run с required membership, а prepare атомарно сохраняет
representations и pending screening intent.

## Проверяемые инварианты

| Инвариант | Реальные assertions |
| --- | --- |
| Reference → download → prepare → fixture result | `Documents/DocumentRuntimeTest.php`: canonical reference, локальный HTTP через network ledger, immutable bytes, настоящий registered PDF handler со stub tools, hash подготовленного representation в screening input, guarded fixture sink; повторная доставка не дублирует result, всего один download request |
| Один analyzer contract после bytes | `Documents/DocumentAcceptanceTest.php`: два platform cohorts и manual, acquisition paused и targets retired; один handler читает реальный complete representation, не выбирает ветку по площадке |
| Полное покрытие исходника | Там же: exact anchored text/hash, source count, covered/missing ranges, native/OCR page anchors. `PrepareManifestTest.php` и `RealToolsTest.php`: restart/split/singleton/truncation/failed required pages/exit0 timeout/реальные mixed PDF tools; incomplete не создаёт complete representation |
| Head и атомарность | `DocumentAcceptanceTest.php`: новая source revision после анализа → fenced superseded, ноль fixture publications; отказ mandatory journal → rollback sink/state/slot release, затем одна успешная финализация |
| Ссылки и schema | `CanonicalSchemaTest.php`, `StoredDocumentWriterTest.php`: обязательные blob/disk/hash/recipe/range, immutable tuples. Acceptance проверяет version/representation/run membership/pending-intent head; download runtime проверяет отдельные run IDs |
| Transport и revalidation | `DownloadRevalidationTest.php`: реальные requests, bounded failures без item charge, signed refresh, recurring cycle и fencing. `DocumentStorageTest.php`: A→B→A = 3 revisions/2 blobs, current-head CAS, GC/reference race |
| Два feeder и W/C | `Concurrency/DocumentFeederConcurrencyTest.php`: отдельные PHP processes/PG connections, W10/W20, parent+child reservations, running C, cohorts/immutable age; `DocumentFeederTest.php`: defer/recovery освобождают всю группу |
| Единственные владельцы | `Architecture/DocumentCutoverTest.php`: удалённые writers/jobs/downstream flag и запрет app imports historical harness. `ProcessCoreArchTest.php` и platform boundary tests: направления зависимостей |

Fixture sink — PostgreSQL temporary table, существующая только в PHP test connection. Запись
проходит настоящий `WorkFinalizer` и откатывается вместе с mandatory journal. Это не production
estimate publication, analysis-window/chunk implementation или финансовый/provider protocol.
Test-only stage binding не активирует и не поглощает реальный pending screening intent.

## Границы приёмки

Исторические сценарии восстановления ИИ (recovery, orphan, retry, ручной перезапуск) сохранены в
`tests/Support/ProcessCore/Historical/AnalysisRecoveryHarness.php` и исполняются в полном
регрессионном прогоне без TIA. Их прохождение подтверждает совместимость со старой реализацией,
а не работу нового production AI. Их имена и зафиксированные хэши лежат в
`tests/Fixtures/ProcessCore/Documents/p35-semantic-dispositions.json`.

PDF — текущий типизированный runtime подготовки. Остальные форматы сохраняют детерминированный
корпус стратегий и безопасности и в runtime явно заблокированы. Stub-семантика страниц
дополняет тесты с реальными инструментами, но не заменяет их; точность OCR и ИИ ими не
доказывается. Production-развёртывание и платные запросы в приёмку не входят.

## Команды и evidence

После подготовки стенда выполнить последовательно на неизменном кандидате:

```bash
make core-test-env
make core-test-install
make core-test-documents
make core-test-concurrency
make core-quality
make core-test-regression
```

`core-test-install` выполняет два guarded clean install. Regression запускает весь существующий
PHP corpus без TIA и сверяет original scenarios с их исполняемыми replacements. Не принимать
skip/empty suite или отчёт от другого input tree. Команды используют только isolated Compose
project `agelto_core_test` и его БД `agelto_test`; точный DB guard описан в
[process-test-rig](process-test-rig.md).

Отчёт стадии пишется в `storage/app/testing/process-core/`: логи команд, пути результатов, JUnit и
сценариев, отпечатки HEAD, дерева и фикстур, изменённые файлы, история технических повторов и
ограничения. Отчёт не коммитится.
