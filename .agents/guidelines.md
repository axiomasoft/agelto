# Agelto — Гайдлайны для AI-агентов

## 1. Дисциплина, тесты и безопасность

- Отвечай на русском, кратко. Опирайся только на проверенные факты из кода и стенда.
- Не сбрасывай dev/shared БД (`migrate:fresh`), не вызывай платные LLM API и не ослабляй проверки/тесты без подтверждения.
- Не коммить секреты: `resources/proxies/list.json`, `~/.config/agelto/*.pem`, `public/browsehub-extension/*.crx`.
- Тесты и качество ([стенд Process Core](../docs/dev/runbooks/process-test-rig.md)): `make core-quality`, `make core-test-file TEST_FILE=...`, `make core-manifest-sync` (обязателен после правки промптов в `resources/**/ai/prompts/` и SHA-256 в `tests/Fixtures/ProcessCore/runtime-inputs.json`).

## 2. Архитектура и команды

- **5 доменов в `app/**`**: `Procurement` (`prc_*`), `Reference` (`ref_*`), `Organization` (`org_*`), `Llm` (`llm_*`), `Platforms/<Code>` (в общем коде и общей документации — только нейтральные `antibot`/`challenge`).
- **Process Core и транспорт**: 8 стадий, 4 демона (`relay`, `reconcile`, `feed`, `project`); без HTTP/S3 внутри транзакций БД, дедлайны через `clock_timestamp()`. Для ЕИС транспорт настроен через BrowseHub v1 (`bh_tasks`, `bh_profile_bindings`, `/api/browsehub/v1`, `namespace=eis`, RAM Session-Broker). Сеть — `OutboundExecutor` + Proxyma (`SourceTlsTrust`, `verify => false` запрещён).
- **Актуальные команды Artisan** (в dev: `docker exec agelto_dev-app-1 php artisan ...`):
  - `platform:sync-catalog` — синхронизация каталога площадок, целей и бюджетов;
  - `process:control` — паузы/отмена/повтор/карантин (`pause|resume|cancel-work|cancel-run|retry-fault|retry-quarantine|retry-failed-item|release-reviewed-listing|ack-incident`);
  - `llm:agenthub:sync`, `llm:agenthub:register-webhook` — синхронизация целей и квот AgentHub;
  - `llm:reservations:reconcile` — освобождение зависших `unknown`-резервов.
- **AgentHub и учёт LLM**:
  - Нативный хостовый режим: `execution_mode = "host"`, `config/agenthub.host.toml`, `AGENTHUB_BASE_URL=http://172.20.0.1:8095`.
  - Для CLI-агентов (`agy`, `grok`, `codex`, `claude`) используется Rust-тулкит `tools/estimates-kit` (`agelto-estimates-kit`, fallback `tools/doc-kit`) и `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` (вложение `role: reference`).
  - Для `subscription_quota` не считай и не выводи USD — только `— (подписка)`, вызовы и токены; для `metered_api` источник правды — биллинг API провайдера.

## 3. BrowseHub-worker и профили браузера (ОБЯЗАТЕЛЬНО)

- **Никогда не запускай браузеры дочерними процессами агента (`profile-open`).** Владельцем процессов является `browsehub-worker daemon` (`systemd --user` сервис или фон через `setsid`).
- **Управление профилями:**
  - Локально: `browsehub-worker profile-start <имя>|--all`, `profile-stop <имя>|--all`, `profiles`, `sessions`, `doctor`.
  - Через PHP/сервер: `php artisan browsehub:workstation status|start-profiles|stop-profiles|release-profiles|bind --workstation=<UUID> [--profile=<имя>] [--namespace=eis]`.
- **Локальный запуск и MV3 `.crx`:**
  - Перед парсингом проверь `browsehub-worker doctor` (`sync_agent_running`, `managed_policy_valid`, `profile_native_hosts_ok`, `extension_versions_ok`).
  - При `sync_agent_running: false` запусти `daemon` с `BROWSEHUB_SYNC_URL`, `BROWSEHUB_SYNC_TOKEN`, `BROWSEHUB_TRUSTED_CA_PEM=docker/php/certs/russian-trusted-ca.pem`, `--driver yandex_mv3`:
    ```sh
    setsid browsehub-worker daemon --driver yandex_mv3 --interval-ms 3000 --max-open-profiles 10 >/tmp/browsehub-daemon.log 2>&1 < /dev/null &
    ```
  - Установка локального `.crx` (managed-политика `browsehub-extension.json`, native host `org.axiomasoft.browsehub`): `install-yandex-policy.sh --extension-id <ID> --dev-unpacked --crx public/browsehub-extension/browsehub-extension.crx`. При обновлении версии `.crx` перезапусти активные профили **дважды** (delayed update).

## 4. Тихий мониторинг парсинга ЕИС

- Опирайся на [ранбук запуска](../docs/dev/runbooks/archive-run.md); платный ИИ держи на паузе (`documents` или `documents:stage:screening` + `documents:stage:extraction`), если не запрошен разбор смет.
- Прогресс проверяй таймером `schedule` раз в 2–5 минут (без `sleep`-циклов) 1–2 командами: `php artisan process:status --platform=eis` и `browsehub-worker profiles`. Пиши пользователю только при смене этапа, завершении или сбое.

## 5. Ключевые ссылки

- Контур ЕИС и RU VDS: [docs/dev/eis/_index.md](../docs/dev/eis/_index.md), [docs/dev/eis/vds-providers-guide.md](../docs/dev/eis/vds-providers-guide.md)
- BrowseHub и воркер: [docs/dev/desktop-worker.md](../docs/dev/desktop-worker.md), [docs/dev/eis/browser-and-session-broker.md](../docs/dev/eis/browser-and-session-broker.md)
- LLM и AgentHub: [docs/dev/llm-catalog.md](../docs/dev/llm-catalog.md)
- Паузы и восстановление: [docs/dev/runbooks/process-controls.md](../docs/dev/runbooks/process-controls.md), [docs/dev/runbooks/process-recovery.md](../docs/dev/runbooks/process-recovery.md)
