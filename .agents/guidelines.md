# Agelto — Гайдлайны для AI-агентов

## 1. Общая дисциплина

- Все ответы и документация — на русском языке, кратко и по делу.
- Не сбрасывать dev/shared БД (`migrate:fresh`), не вызывать платные LLM API и не ослаблять проверки/тесты без явного подтверждения пользователя.
- Никогда не коммитить секреты: `resources/proxies/list.json`, `~/.config/agelto/*.pem`, `public/desktop-extension/*.crx`.
- Тесты запускать через изолированный контур (`docs/dev/runbooks/process-test-rig.md`): `make core-quality`, `make core-test-file TEST_FILE=...`.

## 2. Архитектура (кратко)

- **5 доменов в `app/**`**: `Procurement` (`prc_*`), `Reference` (`ref_*`), `Organization` (`org_*`), `Llm` (`llm_*`), `Platforms/<Code>` (без source-specific веток и имён вроде `anubis` в общем коде — в общем ядре и `desktop-worker` используйте нейтральные `antibot`/`challenge`).
- **Per-platform транспорт**: каждая площадка настраивает транспорт независимо (`desktop_browser` / `http` / `api`). Для ЕИС листинг (`listing_csv`), карточки/статусы (`detail_part`) и документы (`document`) работают через `prc_desktop_download_tasks` + RAM Session-Broker (`docs/dev/eis/_index.md`).
- **Process Core**: 8 стадий (`listing`, `detail`, `status_refresh`, `download`, `prepare`, `screening`, `extraction`, `publication`), 4 демона (`relay`, `reconcile`, `feed`, `project`). Никаких HTTP/S3 вызовов внутри транзакций БД; дедлайны — через `clock_timestamp()`.
- **Парсинг документов, AgentHub и честный учёт LLM:**
  - Для CLI-агентов AgentHub (`agy`, `grok`, `codex`, `claude`) используется Rust-тулкит `tools/doc-kit` (`agelto-doc-kit`: `inspect`, `excel-dump`, `pdf-extract`, `prepare-reference`, `validate-estimate`); при `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` компактный координатный дамп прикладывается вторым вложением (`role: reference`).
  - Для подписок (`subscription_quota`) не считайте и не выводите денежные суммы — только `— (подписка)` и фактические токены/вызовы; для Direct API источником правды по расходу является биллинг API провайдера, а зависшие `unknown`-резервы освобождаются через `php artisan llm:reservations:reconcile`.
  - При изменении канонических промптов в `resources/**/ai/prompts/` обязательно обновляйте SHA-256 пины в `tests/Fixtures/ProcessCore/runtime-inputs.json` и синхронизируйте манифест (`make core-manifest-sync`).
- **Сеть и TLS**: весь исходящий трафик идёт через `OutboundExecutor` + Proxyma (`ProxyResolver`). `SourceTlsTrust` — единственный источник TLS-доверия (`verify => false` запрещён).

## 3. Desktop-worker и профили браузера (ОБЯЗАТЕЛЬНО)

- **Никогда не запускайте браузеры дочерними процессами агента (`profile-open`).** Владельцем процессов браузера всегда является `agelto-desktop-worker daemon` (предпочтительно как `systemd --user` сервис `agelto-desktop-worker.service`).
- Управление профилями — только через короткие идемпотентные команды:
  - Локально: `agelto-desktop-worker profile-start <имя>|--all`, `profile-stop <имя>|--all`, `profiles`, `sessions`, `doctor`.
  - При обновлении системного `.crx` требуется поднять `version` и перезапустить активные профили **дважды** (delayed update Chromium).
  - Через PHP/сервер: `php artisan desktop:workstation start-profiles|stop-profiles|release-profiles --workstation=<UUID> [--profile=<имя>]`.
- Перед запуском любого парсинга обязательно выполнить `agelto-desktop-worker doctor` и убедиться, что `sync_agent_running: true`, `managed_policy_valid: true`, `profile_native_hosts_ok: true`, `extension_versions_ok: true`.
- Если `sync_agent_running: false` (например, после перезагрузки ПК):
  1. Если установлен `systemd --user` сервис `agelto-desktop-worker.service` — запусти его (`systemctl --user start agelto-desktop-worker.service`).
  2. Иначе (локальный dev-стенд без `systemd`): **самостоятельно запусти `daemon` в фоне**, подгрузив `~/.config/agelto/desktop-worker.env`:
     ```sh
     set -a && source ~/.config/agelto/desktop-worker.env && set +a
     setsid tools/desktop-worker/target/release/agelto-desktop-worker daemon --interval-ms 2000 --max-open-profiles 10 >/tmp/agelto-daemon.log 2>&1 < /dev/null &
     ```
     (Если `~/.config/agelto/desktop-worker.env` отсутствует — попроси токен или зарегистрируй станцию через `php artisan desktop:workstation register`).

## 4. Запуск и тихий мониторинг парсинга ЕИС

- Опирайтесь на ранбук [docs/dev/runbooks/archive-run.md](../docs/dev/runbooks/archive-run.md).
- Платный ИИ локально **не включать**: держать `documents` (или `documents:stage:screening` + `documents:stage:extraction`) на паузе, если пользователь не просил анализ смет.
- **Тихий мониторинг без траты контекста:**
  - Запустив прогон (`php artisan process:run ...`), проверяйте прогресс периодически (таймером `schedule` раз в 2–5 минут, никогда не в `sleep`-цикле и без частых опросов).
  - На каждой проверке делайте ровно 1–2 компактных вызова (`php artisan process:status --platform=eis` и `agelto-desktop-worker profiles`).
  - Не выводите простыни логов — пишите пользователю только при смене этапа, завершении прогона или при ошибке/деградации (с указанием конкретной причины).

## 5. Ключевые ссылки

- Сбор закупок и стадии: `docs/dev/crawling-pipeline.md`, `docs/dev/runbooks/archive-run.md`
- ЕИС (`zakupki.gov.ru`), периметр и Session-Broker: `docs/dev/eis/_index.md`, `docs/dev/eis/pitfalls-and-runbook.md`
- Выбор и поднятие RU VDS прокси (гайд по хостерам + скрипты): `docs/dev/eis/vds-providers-guide.md`, `scripts/setup-ru-vds-proxy.sh`, `scripts/proxy-preflight.py`
- Desktop-worker и API супервизора: `docs/dev/desktop-worker.md`, `tools/desktop-worker/README.md`
- Управление паузами и восстановлением: `docs/dev/runbooks/process-controls.md`, `docs/dev/runbooks/process-recovery.md`
