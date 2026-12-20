# Procurement intelligence · исполнимый план

План прошёл независимый аудит Neon (`commit 48587d080d37ae88b2aaa08e3605a2fd9f1c5657`) и перестроен как DAG из **56 самодостаточных карточек** (**47 `GREEN`**, **9 `PLAN_GAP`**). У каждого ID есть отдельный файл `cards/<ID>.md` и проверенный 14-польный инвентарь `context-inventory/<ID>.json`.

- [Отчёт аудита Neon](NEON-PLAN-AUDIT.md) — вердикт по всем 56 карточкам, список 14 разделений, 9 блокеров `PLAN_GAP` и 4 блокера окружения.
- [База знаний аудита Neon](NEON-KNOWLEDGE-BASE.md) — полная сводка всех проверенных фактов кода, живой БД, `DirectorySizeGuard`, `SchemaInventory`, `recipe_json`, `acceptance-v1`, vendor-границ и пошаговых рецептов разблокировки для запуска в новой сессии.
- [Состояние плана](PLAN_STATE.json) — сейчас `PLAN_GAP` (`allow_execution=false` для всего плана до закрытия 9 блокеров `PLAN_GAP`; перечень автономных `GREEN`-веток указан в отчёте).
- [Контракт исполнения](PLAN-CONTRACT.md) задаёт статусы, единый candidate SHA, два ограниченных раунда и RCA.
- [Context-scout](CONTEXT-SCOUT.md) требует точные readers, writers, symbols и тестовые границы до запуска воркера.
- [Реестр фазовых карточек](PHASE-CARDS.md) связывает фазовые документы с отдельными задачами.
- [Машиночитаемый DAG](tasks.json) используется supervisor.
- [Операционный запуск](EXECUTION.md) описывает preflight, merge и финальный L2.
- [Спецификации](specs/README.md) остаются нормативными материалами конкретных карточек.

## Что изменено в структуре после аудита Neon

1. **14 составных карточек разделены на 33 атомарные подкарточки** (`37 - 14 + 33 = 56`):
   - `I0` → `I0.1`, `I0.2`; `IR0` → `IR0.1`, `IR0.2`;
   - `M1.4` → `M1.4a`, `M1.4b`; `M1.5` → `M1.5a` *(GREEN)*, `M1.5b` *(GAP)*, `M1.5c` *(GAP)*;
   - `M2` → `M2.0`, `M2.1`, `M2.4` *(GREEN)* + `M2.2`, `M2.3` *(GAP)*;
   - `M3` → `M3.1` *(GREEN)* + `M3.2` *(GAP)*;
   - `H2a` → `H2a.1` *(GREEN)*, `H2a.2` *(GAP)*; `H2c` → `H2c.1` *(GREEN)*, `H2c.2` *(GAP)*;
   - `H1a` → `H1a.1`, `H1a.2`; `H1b` → `H1b.1`, `H1b.2`;
   - `02.2` → `02.2a`, `02.2b`; `03.1` → `03.1a`, `03.1b`; `05.2` → `05.2a`, `05.2b`, `05.2c`; `06.1` → `06.1a`, `06.1b` (+ пересобранная `06.2`).
2. Все 56 файлов `context-inventory/<ID>.json` приведены к строгой 14-польной схеме без общих глобов `app/**` / `database/**` и с точными символами, читателями, писателями, SQL-ссылками, негативными и конкурентными сценариями.
3. Закрыты выявленные нарушения архитектурных гардов: `DirectorySizeGuardTest` (`<= 25` PHP-файлов, в т.ч. `Repositories/Procurement/Ai/` 25/25 и `Orchestration/` 24/25), `scripts/check-domain-boundaries.php`, `EnvExampleContractTest`, `SchemaInventory` / `acceptance-v1.json` / `runtime-inputs.json`, S14-запрет `->form(` в `RevisionsRelationManager.php` и запрет правок `local/vendors/**`.
4. В каждой волне (`W01`–`W26`) гарантировано отсутствие коллизий `writeSet` и строго не более одной параллельной миграционной полосы (`touches_migrations: true`).

## Проверка плана

```bash
python3 backlog/plans/procurement-intelligence/validate-plan.py
```

Ожидаемый результат — `PLAN_OK tasks=56 cards=56`.
