# Исполнение procurement-intelligence

Это короткий операционный контракт. Реестр задач — [`tasks.json`](tasks.json) (**56 карточек**), отдельные карточки — [`cards/`](cards/), 14-польные инвентари — [`context-inventory/`](context-inventory/), отчёт аудита — [`NEON-PLAN-AUDIT.md`](NEON-PLAN-AUDIT.md), правила — [`PLAN-CONTRACT.md`](PLAN-CONTRACT.md), реестр фаз — [`PHASE-CARDS.md`](PHASE-CARDS.md).

## До первого запуска

0. Нельзя запускать воркеров на всём плане, пока `PLAN_STATE.json` имеет `allow_execution=false` (`status=PLAN_GAP`, открытых блокеров: **9** — см. [`NEON-PLAN-AUDIT.md`](NEON-PLAN-AUDIT.md)). Перед общим запуском должны быть закрыты `PLAN_GAP`-карточки (или владелец явно разрешает точечный запуск только автономных `GREEN`-веток без `PLAN_GAP`-предков) и обновлены `NEON-PLAN-AUDIT.md` + `PLAN_STATE.json` с маркером `PLAN_AUDIT=GREEN`.
1. Устранить блокеры окружения из [`NEON-PLAN-AUDIT.md`](NEON-PLAN-AUDIT.md) (Ubuntu 24.04 хост):
   ```bash
   # Установить shellcheck на хосте (обязателен для gate #2 в S0)
   sudo apt-get update && sudo apt-get install -y shellcheck && shellcheck --version

   # Восстановить изолированный тестовый стенд (agelto_core_test-app-1 был unhealthy)
   make core-test-up && make core-test-reset
   ```
2. Проверить живой стенд `docker ps` и health для `relay`, `reconcile`, `feed`, `project` (`docker exec agelto_dev-app-1 php artisan process:daemon <role> --health`).
3. Выполнить `python3 backlog/plans/procurement-intelligence/validate-plan.py` (должен вернуть `PLAN_OK tasks=56 cards=56`).
4. Создать отдельное интеграционное дерево `~/.local/state/agelto-supervisor/integration` на ветке `pi/integration`. Основной checkout и `vendor/` не трогать; `progress.json` хранить строго вне git-репозитория (`${SUPERVISOR_STATE_DIR:-$HOME/.local/state/agelto-supervisor}`).
5. Supervisor запускает только карточки со статусом инвентаря `GREEN` и принятыми `after`, не более двух worktree одновременно. Миграционная полоса (`touches_migrations: true`) всегда одна.

## Один цикл карточки

1. `progress.py next` выдаёт готовый ID (только `status === "GREEN"` в `context-inventory/<ID>.json` и принятые `after`).
2. Supervisor передаёт воркеру только карточку `cards/<ID>.md`, инвентарь `context-inventory/<ID>.json`, материалы и `writeSet`.
3. Воркер делает preflight, `impact inventory` при `impact_inventory_required=true`, механические изменения и узкие gates через `rig-gate.sh`.
4. Воркер обязан создать commit. `STATUS=BLOCKED` или `STATUS=PLAN_GAP` является блокировкой независимо от exit code процесса.
5. Ревьюер получает read-only bundle с тем же candidate SHA и той же таблицей приёмки (`AC-1..AC-N`). Новые требования вне карточки запрещены.
6. После зелёного verdict выполняется `git merge --ff-only` в integration tree. При смене SHA gate запускается заново.

## Раунды

Разрешены R1 и один delta-R2. R2 не может добавлять новые требования. После этого сохраняются receipt и RCA, а карточка получает `BLOCKED` или `PLAN_GAP`. Автоматический повтор без изменения причины запрещён.

## Протокол поведения супервизора и исполнителя при `PLAN_GAP` и нештатных ситуациях (анти-перерасход)

Чтобы не сжигать токены, время rig и не оставлять поломанных веток:

1. **9 известных `PLAN_GAP` (`H0`, `H2b`, `H2a.2`, `H2c.2`, `M3.2`, `M2.2`, `M2.3`, `M1.5b`, `M1.5c`):**
   - `progress.py next` и `run-slice.sh` **не запускают воркера** на карточках, у которых `context-inventory/<ID>.json -> status !== "GREEN"`.
   - Эти карточки (и зависимые от них потомки, пока предок не переведён в `GREEN`) автоматически паркуются в `PLAN_GAP` с выводом `open_questions` из инвентаря; супервизор продолжает исполнять независимые `GREEN`-карточки (до 2 worktree, 1 миграционная полоса).
2. **Если непредвиденный блокер случился внутри `GREEN`-карточки** — исполнитель действует строго по матрице, без догадок и без выхода за `writeSet`:

| Нештатная ситуация | Действие исполнителя | Действие супервизора |
|---|---|---|
| Нужен файл вне `writeSet` или неизвестная схема/контракт | Не редактировать файл вне `writeSet`, не делать коммит; вернуть `STATUS=PLAN_GAP` + точный путь/символ + `UNBLOCK_ACTION`. | Паркует карточку (0 повторов R2), пишет RCA `SPEC_OR_PLAN_GAP`, переходит к другой `GREEN`-карточке. |
| Падает `existing_regression_files` из-за конфликта S14 (не ошибка реализации) | Не ослаблять и не переписывать регрессию; вернуть `STATUS=PLAN_GAP` с именем теста и строкой конфликта. | Паркует карточку, эскалирует владельцу на правку карточки (S14). |
| Не хватает бинарника на хосте (`shellcheck`), упал Docker/rig/`agelto_core_test` | Не чинить инфраструктуру вслепую и не подменять gate; вернуть `STATUS=ENVIRONMENT` с точной командой восстановления. | Паркует карточку (`ENVIRONMENT`), не запускает R2 до восстановления среды. |
| Внешний ресурс за antibot/challenge или нужна правка `local/vendors/**` / `vendor/**` | Немедленно остановиться без обхода защиты и без правок `vendor/`; вернуть `STATUS=PLAN_GAP`. | Паркует карточку, ждёт операторских фикстур или upstream-релиза. |
| Обычный баг реализации внутри `writeSet` (падает свой тест / `DirectorySizeGuard` / `check-domain-boundaries`) | Исправить внутри `writeSet` в рамках R1 (или дельты R2 по тем же `AC-*`), повторить адресный gate. | Допускает строго R1 + 1 delta-R2; после R2 паркует в `BLOCKED` с RCA `IMPLEMENTATION`. |

## Тестовый режим

На карточке запускаются только адресные тесты из её `gate_commands`. Полные suites (`core-quality`, regression, e2e, load, faults и большие document/platform/AI наборы) запускаются один раз последовательно на итоговом SHA после принятия всех 56 карточек. Отсутствующий новый тест даёт `WAITING_FOR_CARD`, а не новый прогон сломанного gate.

## Завершение

После финального L2 повторить `docker ps` и health всех четырёх ролей. Перенос в живой checkout выполнять отдельным согласованным окном. После работы снова проверить `docker ps` и health.
