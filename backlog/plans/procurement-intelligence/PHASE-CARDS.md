# Реестр фазовых карточек

Машиночитаемый порядок находится в [`tasks.json`](tasks.json) (**56 узлов**, 55 приняты в локальном состоянии, открыта H0). Отчёт независимого аудита — [`NEON-PLAN-AUDIT.md`](NEON-PLAN-AUDIT.md). Фазовые документы описывают контекст, карточки описывают исполнимую работу.

| Фаза/трек | Фазовый документ | Карточки |
|---|---|---|
| 00 | [baseline](phases/00-baseline.md) · [EXECUTION](EXECUTION.md) | [S0](cards/S0.md) |
| 00c | [intel storage](phases/00c-intel-storage.md) | [I0.1](cards/I0.1.md) · [I0.2](cards/I0.2.md) |
| 00d | [document IR](phases/00d-document-ir.md) | [IR0.1](cards/IR0.1.md) · [IR0.2](cards/IR0.2.md) |
| 00e | [DB hygiene](phases/00e-db-hygiene.md) | [M1.1](cards/M1.1.md) · [M1.2](cards/M1.2.md) · [M1.3](cards/M1.3.md) · [M1.4a](cards/M1.4a.md) · [M1.4b](cards/M1.4b.md) · [M1.5a](cards/M1.5a.md) · [M1.6](cards/M1.6.md) · [M1.7](cards/M1.7.md) · [M2.0](cards/M2.0.md) · [M2.1](cards/M2.1.md) · [M2.4](cards/M2.4.md) · [M3.1](cards/M3.1.md) · [M3.2](cards/M3.2.md) *(GAP)* · [M2.2](cards/M2.2.md) *(GAP)* · [M2.3](cards/M2.3.md) *(GAP)* · [M1.5b](cards/M1.5b.md) *(GAP)* · [M1.5c](cards/M1.5c.md) *(GAP)* |
| 00b | [hygiene](phases/00b-hygiene.md) | [H0](cards/H0.md) *(GAP)* · [H2b](cards/H2b.md) *(GAP)* · [H2a.1](cards/H2a.1.md) · [H2a.2](cards/H2a.2.md) *(GAP)* · [H2c.1](cards/H2c.1.md) · [H2c.2](cards/H2c.2.md) *(GAP)* · [H3-min](cards/H3-min.md) · [H1a.1](cards/H1a.1.md) · [H1a.2](cards/H1a.2.md) · [H1b.1](cards/H1b.1.md) · [H1b.2](cards/H1b.2.md) |
| 01 | [package](phases/01-package.md) | [01.1](cards/01.1.md) · [01.2](cards/01.2.md) · [01.3](cards/01.3.md) |
| 02 | [evidence](phases/02-evidence.md) | [02.1](cards/02.1.md) · [02.2a](cards/02.2a.md) · [02.2b](cards/02.2b.md) · [02.3](cards/02.3.md) |
| 03 | [tech spec](phases/03-tech-spec.md) | [03.1a](cards/03.1a.md) · [03.1b](cards/03.1b.md) · [03.2](cards/03.2.md) · [03.3](cards/03.3.md) |
| 04 | [search](phases/04-search.md) | [04.1](cards/04.1.md) · [04.2](cards/04.2.md) · [04.3](cards/04.3.md) |
| 05 | [reconcile](phases/05-reconcile.md) | [05.1](cards/05.1.md) · [05.2a](cards/05.2a.md) · [05.2b](cards/05.2b.md) · [05.2c](cards/05.2c.md) · [05.3](cards/05.3.md) · [05.4](cards/05.4.md) |
| 06 | [agents](phases/06-agents.md) | [06.1a](cards/06.1a.md) · [06.1b](cards/06.1b.md) · [06.2](cards/06.2.md) |

## Проверка перед запуском

```bash
python3 backlog/plans/procurement-intelligence/validate-plan.py
```

Команда должна вернуть `PLAN_OK tasks=56 cards=56`. Любая ошибка означает, что supervisor не имеет права запускать воркера.
