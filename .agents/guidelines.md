# Agelto — Гайдлайны для AI-агентов

## 1. Дисциплина, тесты и безопасность

- Отвечай на русском, кратко. Опирайся только на проверенные факты из кода и стенда.
- Не сбрасывай dev/shared БД (`migrate:fresh`), не вызывай платные LLM API и не ослабляй проверки/тесты без подтверждения.
- **Запрет прямых SQL `UPDATE`/`DELETE` операционных таблиц:** никогда не правь напрямую через SQL `pxm_budgets`, `llm_providers`, `llm_execution_targets`, `prc_process_handler_holds`, `prc_control_scopes` — используй только валидируемые CLI-команды с аудитом и корреляционными ограничениями (`ops:budget`, `llm:agenthub:sync-url`, `llm:agenthub:sync`, `process:control`).
- Не коммить секреты: `resources/proxies/list.json`, `~/.config/agelto/*.pem`, `public/browsehub-extension/*.crx`.
- Тесты и качество ([стенд Process Core](../docs/dev/runbooks/process-test-rig.md)): `make core-quality`, `make core-test-file TEST_FILE=...`, `make core-manifest-sync` (после правки промптов в `resources/**/ai/prompts/` обнови SHA-256 в `tests/Fixtures/ProcessCore/runtime-inputs.json` и, для шагов приёмки, в `tests/Fixtures/ProcessCore/Llm/acceptance-v1.json`).

## 1.1. Работа при живых процессах

- Следуй [локальному протоколу](../docs/dev/runbooks/live-development.md). До и после работы обязательны `docker ps` и `php artisan process:daemon <роль> --health` для relay, reconcile, feed и project. При недоступном стенде работай изолированно.
- Перед изменением выдачи, транспорта или очистки прочитай [инварианты конвейера](../docs/dev/runbooks/live-development.md#инварианты-конвейера). После правок `app/` в dev перезапусти обе роли Horizon и все четыре `process-*` в согласованное окно.
- Сохрани паузы и состав сервисов. Не меняй `vendor/`, autoload или ветку под живыми потребителями. Используй отдельное дерево либо останови выдачу, дождись штатной остановки scheduler, четырёх демонов, обеих ролей Horizon и HTTP. После обновления подними прежние сервисы, проверь [Liveness](../docs/dev/runbooks/process-recovery.md#liveness) и продвижение работ. Снимай только свои паузы.
- Для [CleanupPipeline](../docs/dev/cleanup-pipeline.md) сначала `cleanup:run --dry-run`. [DocumentBackpressure](../docs/dev/runbooks/document-retention.md#маленький-диск-и-backpressure) ограничивает download и prepare. Сохраняй работу анализа, публикации и очистки. При изменении выдачи запускай тесты из `tests/Feature/Procurement/Process/Liveness/`.
- Для [AzGuard](../docs/dev/admin-panel.md#авторизация-azguard) проверяй разрешённый и запрещённый вызов действия. Изменения workflow проверяй через `bash docker/tests/ci-contract.sh`. В [Production CD](../docs/dev/runbooks/production-deploy.md) передавай только SHA зелёного [CI](../docs/dev/ci.md) и обратно совместимые миграции.

## 2. Архитектура и команды

- **5 доменов в `app/**`**: `Procurement` (`prc_*`), `Reference` (`ref_*`), `Organization` (`org_*`), `Llm` (`llm_*`), `Platforms/<Code>` (в общем коде и общей документации — только нейтральные `antibot`/`challenge`).
- **Process Core и транспорт**: 8 стадий, 4 демона (`relay`, `reconcile`, `feed`, `project`); без HTTP/S3 внутри транзакций БД, дедлайны через `clock_timestamp()`. Для ЕИС транспорт настроен через BrowseHub v1 (`bh_tasks`, `bh_profile_bindings`, `/api/browsehub/v1`, `namespace=eis`, RAM Session-Broker). Сеть — `OutboundExecutor` + Proxyma (`SourceTlsTrust`, `verify => false` запрещён).
- **Актуальные команды Artisan** (в dev: `docker exec agelto_dev-app-1 php artisan ...`):
  - `platform:sync-catalog` — синхронизация каталога площадок, целей и бюджетов;
  - `ops:budget audit|set|presets` — аудит и валидируемое изменение `pxm_budgets` с корреляционными ограничениями («бегунками») и пресетами баланса;
  - `process:control` — паузы/отмена/повтор/карантин/снятие hold (`pause|resume|cancel-work|cancel-run|retry-fault|retry-quarantine|retry-failed-item|release-reviewed-listing|ack-incident`), а для снятия hold: `php artisan process:control release-handler-hold <stage>:<handler_version> --user=1 --expected=<v> --reason="..."` (`pool_busy` больше не вешает `handler_hold`);
  - `llm:agenthub:sync`, `llm:agenthub:sync-url`, `llm:agenthub:register-webhook` — синхронизация целей, `base_url` и квот AgentHub;
  - `llm:reservations:reconcile` — освобождение зависших `unknown`-резервов.
- **AgentHub, тулкит и приоритет `extraction > screening`**:
  - Нативный хостовый режим: `execution_mode = "host"`, `config/agenthub.host.toml`, `AGENTHUB_BASE_URL=http://172.20.0.1:8095`, webhook обратных событий на `http://127.0.0.1:8080/api/agenthub/v1/webhook` (`AGENTHUB_WEBHOOK_CALLBACK_BASE_URL=http://127.0.0.1:8080`).
  - Для CLI-агентов (`agy`, `grok`, `codex`, `claude`) используется собранный release-бинарник `tools/estimates-kit/target/release/agelto-estimates-kit` (`AGENTHUB_ATTACH_REFERENCE_BUNDLE=true` → `agelto_reference.txt` только для прежних диалоговых заданий, валидатор `agelto_estimate_v3`); типовые TextGrid (`low`/`medium`, включая `xlsb`) и скрытые листы Smeta.ru разбираются через `Track 2a` (`HybridExcelTrack` + BCMath).
  - Сквозной приоритет `extraction > screening`: `WorkFeeder` (`ProcessPolicy::PRIORITY_STAGES_BY_PARENT`), Horizon `supervisor-process-ai` (`balance => 'off'`, очереди `ExtractionQueueGroup::queues()` перед `process-ai`), AgentHub (`priority = 100` для extraction, `50` для `column_mapper`, `0` для screening).
  - Для `subscription_quota` не считай и не выводи USD — только `— (подписка)`, вызовы и токены; для `metered_api` источник правды — биллинг API провайдера.

### Извлечение и публикация смет

- [Корпус документов](../docs/dev/runbooks/document-corpus.md) хранится в `resources/corpus/<тип>/`. Для смет используй `resources/corpus/estimates/`. Проверь уникальность примера и SHA-256, обнови манифесты и запусти `EstimateCorpusTest`.
- В `app/` не более 25 прямых PHP-файлов на каталог. Проверяй `DirectorySizeGuardTest`.
- [ADR 0011](../docs/dev/adr/0011-position-manifest-and-unified-windowing.md) закрепляет `PositionManifest` до генерации. Только `exact` определяет обязательные позиции. Не подставляй `candidate_rows` или `candidate_physical_rows` в `rows_expected`.
- Для `estimate-positions/3` используй единый план и до 40 логических позиций на вызов. Полная книга и полный reference в `rows` и `repair` запрещены. Заголовки `read_only` не извлекай. Принятые интервалы не запрашивай повторно.
- Проверяй всю партию до публикации. При `extraction_incomplete` следуй [инструкции](../docs/dev/runbooks/estimate-review.md).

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
- Прогресс парсинга проверяй таймером `schedule` раз в 2–5 минут (без `sleep`-циклов) командами `php artisan process:status --platform=eis` и `browsehub-worker profiles`; при активном разборе смет на каждом тике обязателен `bash scripts/ops/archive-observer-check.sh` (`exit 2` = ALARM, см. [.agents/skills/archive-observer/SKILL.md](skills/archive-observer/SKILL.md)). Пиши пользователю только при срабатывании ALARM, смене этапа, завершении или сбое.

## 5. Ключевые ссылки

- Контур ЕИС и RU VDS: [docs/dev/eis/_index.md](../docs/dev/eis/_index.md), [docs/dev/eis/vds-providers-guide.md](../docs/dev/eis/vds-providers-guide.md)
- BrowseHub и воркер: [docs/dev/desktop-worker.md](../docs/dev/desktop-worker.md), [docs/dev/eis/browser-and-session-broker.md](../docs/dev/eis/browser-and-session-broker.md)
- LLM и AgentHub: [docs/dev/llm-catalog.md](../docs/dev/llm-catalog.md)
- Паузы и восстановление: [docs/dev/runbooks/process-controls.md](../docs/dev/runbooks/process-controls.md), [docs/dev/runbooks/process-recovery.md](../docs/dev/runbooks/process-recovery.md)
