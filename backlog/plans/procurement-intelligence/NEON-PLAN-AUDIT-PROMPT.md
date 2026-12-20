# Промпт для Neon в Antigravity

Скопируй весь текст ниже в новую сессию Antigravity на модели Neon.

```text
/goal Выполнить независимый аудит и додетализацию плана
backlog/plans/procurement-intelligence до состояния, при котором helium/neon смогут выполнять карточки почти механически.

Ты работаешь как PLAN AUDITOR и CONTEXT SCOUT. Прикладной код Agelto не реализуй. Воркеры, rig-gate и длинные тестовые suites не запускай. Меняй только материалы плана, карточки, tasks.json, context-inventory и отчёт аудита.

Цель — не подтвердить план формально, а найти каждую дыру до старта исполнения.

Обязательные материалы:
- AGENTS.md
- .agents/guidelines.md
- docs/dev/runbooks/live-development.md
- backlog/plans/procurement-intelligence/PLAN-CONTRACT.md
- backlog/plans/procurement-intelligence/CONTEXT-SCOUT.md
- backlog/plans/procurement-intelligence/EXECUTION.md
- backlog/plans/procurement-intelligence/PHASE-CARDS.md
- backlog/plans/procurement-intelligence/tasks.json
- все cards/<ID>.md
- все context-inventory/<ID>.json
- применимые specs и phase-файлы
- план проекта Aifina в /home/vostrikov/projects/aifina/plan/phases как эталон структуры

Сначала выполни:
1. docker ps
2. health relay/reconcile/feed/project через docker exec agelto_dev-app-1
3. python3 backlog/plans/procurement-intelligence/validate-plan.py

Если validator не зелёный, сначала исправь сам план.

Правила анализа кода:
1. Если в репозитории есть .codegraph, сначала используй CodeGraph для каждого важного класса, метода, таблицы и call path. Затем подтверди результат чтением файлов.
2. Для каждой из 37 карточек проверь отдельно:
   - цель и один связный результат
   - точные starting reads
   - все readers, writers и прямые SQL-ссылки
   - миграции, индексы, FK, enum и конфигурацию
   - writeSet closure
   - существующие и новые тесты
   - отрицательные и конкурентные сценарии
   - идемпотентность, rollback и порядок merge
   - соответствие executor/reviewer acceptance checklist
3. Нельзя считать glob вроде app/** достаточной детализацией. В inventory должны быть перечислены конкретные файлы и символы.
4. Если карточка затрагивает больше одного независимого архитектурного результата, раздели её на новые карточки и обнови DAG. Особенно проверь M2 и M3.
5. Если reader или тест находится вне writeSet, выбери одно из двух решений: расширь writeSet с обоснованием или раздели карточку. Не оставляй дыру.
6. Если gate-команда ссылается на отсутствующий тест, исправь путь или добавь его в new_test_files. Не маскируй проблему WAITING_FOR_CARD.
7. Не ослабляй существующие тесты и не меняй vendor, основной checkout, секреты или production-код.
8. Не объявляй карточку GREEN при открытых вопросах. Используй PLAN_GAP и запиши точную причину.

Формат context-inventory/<ID>.json:
- id
- status
- exact_starting_reads
- symbols_to_change_or_verify
- readers
- writers
- direct_sql_references
- migrations_and_indexes
- tests_and_gates
- negative_cases
- concurrency_cases
- rollback_and_idempotency
- write_set_closure
- open_questions

Для каждой карточки обнови её markdown, если текущего текста недостаточно. В карточке должны быть точные starting reads и acceptance items, по которым reviewer может вынести verdict без полного повторного исследования проекта.

После аудита создай:
backlog/plans/procurement-intelligence/NEON-PLAN-AUDIT.md

В отчёте укажи:
- дату и commit SHA анализа
- результат по каждой карточке
- изменённые карточки
- разделённые карточки
- найденные PLAN_GAP
- оставшиеся блокеры среды
- команду, которой проверен итоговый план

Финальная проверка обязательна:
python3 backlog/plans/procurement-intelligence/validate-plan.py
python3 -m json.tool backlog/plans/procurement-intelligence/tasks.json

Финальный ответ выдай кратко в формате:
PLAN_AUDIT=GREEN|PLAN_GAP
CARDS=<число>
INVENTORIES=<число>
OPEN_GAPS=<число>
REPORT=backlog/plans/procurement-intelligence/NEON-PLAN-AUDIT.md
```
