# P1: Бесшовный Production CD (CI + SSH) и 3-уровневая документация

## Часть 1. Бесшовный Production CD
### Проблема
В системе постоянно работают длинные фоновые процессы (Process Core, Horizon, `horizon-prepare`, `schedule:work`, парсинг ЕИС, анализ смет). Нельзя делать `git pull` и `composer install` поверх живого `vendor/` (это уже уронило воркеры с `include(): Failed to open stream`).

### Что нужно реализовать (Astra XH → Opus 5.5 High → Astra)
1. **Immutable Docker-образы:** после зелёного CI собирать и пушить в GHCR образы с тегом `<sha>` (`vendor/` и ассеты уже внутри, живой код никогда не перезаписывается на лету).
2. **CD-пайплайн `.github/workflows/deploy.yml` + идемпотентный `deploy.sh` по SSH:**
   - Блокировка от параллельного двойного деплоя (`flock`).
   - **Graceful Drain:** аккуратная остановка/пауза воркеров (`SIGTERM` / `horizon:terminate` с `stop_grace_period`), чтобы текущие задачи сохранили чекпоинт и освободили lease без потерь.
   - **Аддитивные миграции** (`php artisan migrate --force`) строго до старта новых воркеров.
   - **Atomic Switch + Healthcheck:** переключение контейнеров на новый `<sha>`, проверка `health` всех сервисов + `php artisan process:daemon --health`.
   - **Auto-Rollback:** если healthcheck не прошёл — автоматический откат на предыдущий рабочий `<sha>`.
3. **Ранбук** `docs/dev/runbooks/production-deploy.md` (первоначальное развёртывание сервера, настройка SSH-ключа и секретов GitHub Actions, процедура деплоя и отката).

## Часть 2. 3-уровневая система документации
1. **`AGENTS.md` (корневой, максимально компактный):**
   - Краткая карта всего репозитория и всех ключевых процессов (в допустимом компактном объёме).
   - Жёсткое правило работы при живых фоновых процессах (не ломать `vendor/` без рестарта воркеров, всегда проверять `docker ps` и `process:daemon --health`).
   - Ссылки на `.agents/guidelines.md` и ключевые ранбуки.
2. **`.agents/guidelines.md` (инструкции для AI-агентов):**
   - Детальные протоколы локальной разработки при запущенных процессах.
   - Правила по CI, `CleanupPipeline`, `DocumentBackpressure`, `AzGuard`, ADR 0011, `browsehub`/`agenthub`.
3. **`docs/dev/` (полная документация для человека и агента):**
   - Полные актуальные ранбуки: `ci.md`, `cleanup-pipeline.md`, `runbooks/document-retention.md`, `runbooks/archive-run.md`, `runbooks/production-deploy.md`.
