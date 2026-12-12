# 13. Нагрузочное тестирование Process Core и финальная приёмка (Hydrogen)

## 1. Контекст и исходная точка

Базовый коммит после завершения модульного перехода и функциональных проверок:
- `agelto`: `1f04a35ec8ba8e98fa6f81b9517ca85fa42efc1b` (`main`)
- `agenthub`: `59ca6fa11796ff97b3486d0cfdf1e30f9251bf0f` (`main`, `v1.2.0-rc.1`)
- `packman`: `3acb1e0d95488d493919d2d20ea7d73b07c1dfc6` (`main`, `v0.1.4`)
- `azguard`: `4d37134a38bbd675dabb926d8e96682815153f9d` (`origin/main`)
- `browsehub` (`992261dc`, `v1.0.1`), `controllm` (`9f0f487a`, `v1.2.0`), `proxyma` (`68e3c896`, `v1.2.0`)

На коммите `1f04a35e` уже подтверждены:
- `make core-quality`, `core-test-unit`, `core-test-execution`, `core-test-concurrency`, `core-test-network`, `core-test-platforms`, `core-test-acquisition`, `core-test-documents`, `core-test-ai`, `core-test-observability`, `core-test-e2e`, `core-test-faults`, `core-test-regression` (`5174` Unit/Feature + `126` Integration + `scenario_proof`).
- `agelto_dev` перенесён на миграции `010100` и `010400` и запущен штатно на исходных томах с сохранёнными паузами (`acquisition:stage:detail`, `documents:stage:screening`, `documents:stage:extraction` = `paused`).

**Важно:** CI (GitHub Actions) запускать и отслеживать **не нужно** — этим занимается отдельный контур (Grokbot).

---

## 2. Обязательные предусловия и ограничения

1. **Изоляция стенда:** работать строго в проекте `agelto_core_test` (БД `agelto_test`, отдельные тома и сети). Запрещено трогать тома `agelto_dev_*`, делать `down -v`, `migrate:fresh` на `dev`, сбрасывать рабочую БД или снимать паузы платного ИИ / краулинга в `dev`.
2. **Свободное место на диске `/`:** перед запуском `WIDTH=10` / `WIDTH=20` / `core-test-release` проверить `df -h /`. При дефиците места (< 10 GB) не запускать параллельные Docker-сборки, не копить лишние артефакты; при необходимости временно остановить `agelto_dev` (`docker compose -p agelto_dev stop`, **без `down -v`**) на время нагрузочного прогона и затем вернуть в работу.
3. **Инструментарий (`Python 3.14` + `PHP 8.6`):** запускать из `/home/vostrikov/projects/agelto/agelto` с обёртками в `PATH`:
   ```bash
   export PATH="/tmp/astra-tooling:$PATH"
   ```
   (Если `/tmp/astra-tooling` отсутствует после перезагрузки, пересоздать симлинк `python3 -> ~/.local/bin/python3.14` и обёртку `php8.6` / `composer` поверх `agelto_core_test_php:local` с `-v "$PWD:$PWD:rw" -w "$PWD"`).

---

## 3. План нагрузочного тестирования (последовательно)

Запускать строго последовательно (один координатор):

```bash
cd /home/vostrikov/projects/agelto/agelto
export PATH="/tmp/astra-tooling:$PATH"

# 1. Проверить готовность стенда на актуальном HEAD
CORE_TEST_PREBUILT=1 make core-test-up
make core-test-env
make core-test-install

# 2. Нагрузочный профиль WIDTH=10 (1 000 документов, лимит 1 800 с)
make core-test-load WIDTH=10

# 3. Нагрузочный профиль WIDTH=20 (1 000 документов, лимит 1 800 с)
make core-test-load WIDTH=20

# 4. Релизная серия (13 прогонов) и итоговый отчёт
make core-test-release
make core-test-report
```

### Критерии приёмки нагрузочных испытаний
Для обоих профилей (`WIDTH=10` и `WIDTH=20`) и серии `core-test-release` проверить по `load-validation.json` и `summary.json`:
- обработано `1 000` документов в пределах `1 800` секунд;
- **0 потерь** и **0 дублей**;
- соблюдён порядок **FIFO**;
- **0 зависших резервов** (`prc_process_reservations`, LLM-резервов) и **0 необработанных записей outbox** после завершения;
- зафиксированы пути к каталогам отчётов `storage/app/testing/process-core/reports/...` и SHA-256 итогового `summary.json`.

---

## 4. Дополнительные проверки приёмки (при необходимости доводки)

1. **Ограничение 4 первичных загрузок и восстановление маршрута:**
   - На `100` ссылках проверить лимит 4 одновременных первичных загрузок, отмену, повторную выдачу и сценарий, когда все 4 слота заняты заблокированными/ожидающими (`DOWNLOAD` / `SCREENING` / `prepare`) заданиями без доступного маршрута, с последующим восстановлением при возврате маршрута без роста очереди.
2. **План 12 / PR 5.2 (операционная устойчивость):**
   - При недоступности маршрутов LLM: пауза `30–60` секунд, автоматическое восстановление, агрегация одинаковых уведомлений за 15 минут, рост логов **< 1 МБ/час** при очереди от `1 000` работ.
3. **Рабочая станция и 13 профилей (`browsehub-worker`):**
   - Проверить установку managed-политики для `yandex_mv3` (`/etc/opt/yandex/browser/policies/managed/browsehub-extension.json`), перенос/синхронизацию 13 профилей (включая профиль №11 `chromium_cdp` без `route_ref`), работу MinIO/multipart/Centrifugo/Nginx/RPC. До подтверждения 24 часов чистого штатного трафика совместимость BrowseHub v1 не отключать.
4. **Корпус смет (`estimates/manifest.json`):**
   - Текущее покрытие: `43` документа (`30` `est`, `13` `neg`), `24` эталона. При поступлении размеченных материалов довести выборку до `60` независимых документов (минимум `10` на основной формат) без передачи реальных документов во внешние контуры.
5. **Чистый клон и финальный отчёт:**
   - Проверить установку `agelto` из чистого клона по опубликованным коммитам/тегам (`composer.json`, `composer.lock`, `docker/private-vendors.lock.json`).
   - При выявлении ошибок исправить в соответствующем репозитории, прогнать затронутые тесты, зафиксировать коммиты и `git push origin main`.
