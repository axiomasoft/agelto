# Исполнение procurement-intelligence

Автоматическое исполнение закрыто: [PLAN_STATE.json](PLAN_STATE.json), `allow_execution=false`. По локальному состоянию supervisor 55 карточек приняты; остаётся [H0](cards/H0.md). Материалы и непроверенные классы ЕИС — в [полевом аудите](evidence/eis-lots-and-fields-audit.md).

Перед возобновлением сверить реальное состояние и привести инвентарь H0 в соответствие с результатами. Сохранять связи в [tasks.json](tasks.json), не переисполнять принятые карточки. Открывать общий допуск только после отдельного решения и проверки инвариантов [S14](specs/14-invariants-and-non-regression.md).

```bash
python3 scripts/supervisor/progress.py validate
python3 scripts/supervisor/progress.py status
```
