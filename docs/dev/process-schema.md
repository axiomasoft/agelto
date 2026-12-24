---
audience: dev
type: reference
status: living
---

# Process schema: инвентарь схемы базы данных

Справочник схемы Process Core и связанных таблиц: какие таблицы есть, кто ими владеет, как долго
хранятся данные и какие ограничения действуют. Устройство ядра, писатели и жизненный цикл работ —
в [Process core](process-core.md).

## Как читать и обновлять

- Источник инвентаря — `tests/Support/ProcessCore/schema-inventory.json`. Блок между метками
  `schema-inventory:begin` и `schema-inventory:end` генерируется из него и содержит все таблицы,
  колонки, типы, nullable, значения по умолчанию, FK, CHECK, UNIQUE, индексы, владельцев и правила хранения.
- После ревью владельцев и правил хранения выполните `php tests/Support/ProcessCore/verify-schema.php --write`.
  Для обновления физических полей укажите после `--write` каталог отчёта с `schema.sql` и `catalog.json`:
  команда перезаписывает только физический срез таблицы (`definition`, `columns`, `constraints`, `indexes`),
  SHA-256 миграций, `provenance` и автогенерируемый блок документа. Семантические поля (`owner`,
  `retention`, `carriers`, `legacy`) проверяет человек и не заменяет снимок.
  В CI разрешены только режимы сверки (`--check` и `--catalog-stdin`), которые не изменяют файлы.
  Проверка `--check` сверяет файлы миграций, SHA-256 и весь блок документа.
- Пары `2026_10_25_100000` и `2026_12_18_130000` уже вошли в main. Сохраняйте их имена и порядок
  по имени файла. Preflight запрещает новые совпадения, удаление и переименование миграций.
- Инвентарь описывает каталог чистой установки: `core-test-install` дважды пересоздаёт `agelto_test`
  вместе со схемой partman, а проверка сверяет корневые таблицы, колонки, типы, FK, CHECK, UNIQUE,
  индексы и отсутствие PostgreSQL ENUM-типов, а также схемы и начальные строки двух установок.
- Дочерние партиции наследуют контракт родителя и входят в полный каталог установки, но в таблицах
  ниже не повторяются. Таблицы vendor и фреймворка включены со своим владельцем; представления,
  принадлежащие расширениям, таблицами приложения не считаются.

## Общие правила схемы

**Состояния работы.** `WorkState` содержит ровно `ready`, `admitted`, `running`, `deferred`, `blocked`,
`succeeded`, `failed_item`, `cancelled`, `superseded`. `partial` — исход, а `recovered`, `stale` и
`duplicate_delivery` — события.

**Удаление по связи.** `ON DELETE CASCADE` разрешён только для `prc_process_reservations.admission_group_id`
и `prc_network_permit_scopes.permit_id`. FK бюджета, спроса, попыток, работ, запросов и истории
сохраняют `RESTRICT`/`NO ACTION`.

**Стадии и владельцы.** `StageCode` содержит все восемь стадий, и все они поддерживаются схемой и
имеют активные обработчики (таблица «Schema support and handler activation» ниже). У каждой стадии
свой владелец работы: блок обхода, закупка, документ, версия документа, окно анализа или прогон
анализа (таблица «Concrete subjects and ancestors»). `SchemaSupportedStages` повторяет CHECK стадии
и кортеж владельца; неподдерживаемая стадия отвергается до INSERT. Наличие FK само по себе платный
обработчик не активирует: его разрешает отдельная запись полномочий обработчика.

**Порядок блокировок.** `SubjectLockSnapshot` загружается явным SELECT/JOIN до транзакции. Полный набор
субъектов берётся `FOR UPDATE` и сортируется по ключу таблицы и фактическому PK (bigint или UUID),
после чего повторно проверяются неизменяемые связи, головы, рецепт и поколение анализа. Достраивать
предков из одного `WorkItem` или брать более раннюю блокировку после работы нельзя. Общий префикс:

```text
control SHARE → handler eligibility SHARE → sorted lanes/storage UPDATE → sorted subjects UPDATE
→ work UPDATE → financial/request authorities
```

Heartbeat — единственный CAS только по работе. Финальный commit без внешних вызовов допускает
истёкший, но ещё не отозванный lease; новый send, checkpoint или heartbeat — нет.

**Восстановление.** Прогресс стадии и закреплённый план провайдера сохраняются вместе в
`WorkCheckpointEnvelope`. Для `provider_result_unknown` нужна точная связь логической и физической
операции и отдельный `provider_recovery_due_at`; обычный `due_at` остаётся NULL.

**Хранение.** Сроки хранения в инвентаре — проектные значения. Очистка не следует автоматически из
завершения запуска: нужны шлюз удаления и получения ссылок, ограждение поколений, проверенная очистка
и расчёт в исходном периоде. Освобождение группы допуска не освобождает неявно хранилище или платный резерв.

**Владелец исходящей операции.** Цель и операция могут принадлежать площадке (`platform_id`) или
провайдеру (`provider_key`, формат `[a-z][a-z0-9_.:-]{0,95}`); CHECK требует ровно одного из двух.
Ключи целей площадок и провайдеров имеют отдельные уникальные пары; ключ цели провайдера имеет вид
`provider:<provider_key>:<endpoint_key>`. `prc_control_scopes.scope_kind` включает `provider`
(`system → provider:<key>`), `prc_network_demands.traffic_class` — тоже.

## Проверки

| Что проверяется | Чем |
|:--|:--|
| Девять `WorkState` и восемь `StageCode` совпадают с CHECK в БД | `tests/Unit/Support/SchemaContractTest.php` |
| Владельцы субъектов по стадиям: `SubjectKind`, колонка владельца, тип и FK | тот же тест |
| Восемь вариантов входа, каноническое кодирование, идентичность работы, пять вариантов исхода | `ProcessCodecTest` |
| Конверт восстановления: сочетания режима, назначения и квитанции, отказ при чужом хеше входа | `CheckpointCodecTest` |
| Дрейф DDL, FK и каталога | `test_schema_inventory.py` |

Узкие проверки без БД:

```bash
php tests/Support/ProcessCore/verify-schema.php
python3 -B -m unittest discover -s docker/tests/process-core -p test_schema_inventory.py -v
```

Они подтверждают инвентарь и защиту схемы, но не реальную конкурентность и не работу обработчиков.

<!-- schema-inventory:begin -->
## Versioned inventory

Source: `tests/Support/ProcessCore/schema-inventory.json` (`process-schema-inventory/v1`).

### Retention

| Policy | Contract |
| --- | --- |
| business | Оригиналы, estimates, gold, provenance и справочники: отдельная domain policy; завершение run не разрешает удаление. |
| authority | Active work/attempt/incident, pending outbox, pinned evidence и referenced artifacts не удаляются. Terminal work_key tombstones бессрочно при unbounded rediscovery/replay. |
| journal | Transitions/admin audit/financial metadata минимум 365 дней; только после mandatory projection receipts; source pruning атомарно помечает history incomplete. |
| requests | Successful request details 30 дней; failed/stale 90 дней; dedup identity дольше максимального callback/replay horizon. |
| incidents | Resolved incidents 180 дней; active/acknowledged incidents и pinned evidence сохраняются. |
| technical | Technical logs 14 дней; не являются authority. |
| financial | Unknown requests и их reservations не удаляются; settlement original period; financial metadata минимум 365 дней. |
| artifacts | Mark + deletion generation под lock, object delete вне tx, CAS finalize. New refs используют общий deletion gate; staged objects живого intent/lease защищены; grace >= max lease + retry horizon. Для исходников документов evicted_at фиксирует подтверждённое удаление байтов с сохранением метаданных. Закреплённые документы и сметы защищены от удаления. |
| projection | Receipts обязательных consumers защищают source event; totals не уменьшаются от retention, active generation не удаляется; rebuild после source prune явно unavailable. |
| runtime | Кеш/queue/session/runtime TTL по framework policy; это не authority business work. |
| proxyma | По правилам Proxyma. Пакетная очистка после 30 дней удаляет только завершённые записи до авторизации, сохраняя факты отправки и результаты с неопределённым исходом. |

### Schema support and handler activation

| SchemaSupportedStages | Active real handlers | Fixture-only (testing) |
| --- | --- | --- |
| listing, detail, status_refresh, download, prepare, screening, extraction, publication | listing, detail, status_refresh, download, prepare, screening, extraction, publication |  |

### Concrete subjects and ancestors

| Stage | Owner FK / type | Full subject set | Fence |
| --- | --- | --- | --- |
| listing | crawl_block_id → prc_crawl_blocks.id / uuid | prc_crawl_blocks | head_generation/input_revision; cursor checkpoint не увеличивает head |
| detail | procurement_id → prc_procurements.id / bigint | prc_procurements | head_generation/incoming revision/detail cycle |
| status_refresh | procurement_id → prc_procurements.id / bigint | prc_procurements | head_generation/status_cycle_seq/next_status_due_at |
| download | document_id → prc_documents.id / bigint | prc_documents | head_generation/current_version_id/access_descriptor_version; revalidate остаётся download intent |
| prepare | document_version_id → prc_document_versions.id / bigint | prc_documents, prc_document_versions | document head, immutable version, pinned preparation recipe |
| screening | document_version_id → prc_document_versions.id / bigint | prc_documents, prc_document_versions | document head, immutable version/representation, recipe |
| extraction | analysis_window_id → prc_analysis_windows.id / uuid | prc_documents, prc_document_versions, prc_analysis_runs, prc_analysis_windows | document/version/run/window links, heads, recipe, analysis generation; attached document dialogue owns work by analysis_run_id and locks document, version and run |
| publication | analysis_run_id → prc_analysis_runs.id / uuid | prc_documents, prc_document_versions, prc_analysis_runs | document head + version analysis_generation/current_analysis_run_id |

### Migration disposition

| Migration | Disposition | Rule |
| --- | --- | --- |
| `0001_01_01_000000_create_users_table.php` | keep | Существующий CREATE, без изменений. |
| `0001_01_01_000001_create_cache_table.php` | keep | Существующий CREATE, без изменений. |
| `0001_01_01_000002_create_jobs_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100000_create_prc_platforms_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100001_create_prc_registries_table.php` | adapt | Canonical platform-scoped primary identity and single EIS extension writer baseline cutover. |
| `2026_07_04_100002_create_prc_status_mappings_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100005_create_ref_okpd2_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100006_create_ref_ktru_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100007_create_ref_okved2_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100008_create_ref_kbk_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100009_create_org_organizations_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100010_create_prc_procurement_parties_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100011_create_prc_procurements_table.php` | adapt_baseline | Atomic acquisition producer, profile, provenance and adapter owner cutover. |
| `2026_07_04_100012_create_prc_revisions_table.php` | adapt_baseline | Atomic acquisition producer, profile, provenance and adapter owner cutover. |
| `2026_07_04_100013_create_prc_events_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100014_create_prc_lots_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100015_create_prc_items_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100016_create_prc_financing_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100017_create_prc_eis_details_table.php` | adapt | Canonical platform-scoped primary identity and single EIS extension writer baseline cutover. |
| `2026_07_04_100018_create_prc_documents_table.php` | adapt_baseline | Atomic acquisition cutover; versioned source document reference descriptor. |
| `2026_07_04_100019_create_prc_document_versions_table.php` | rewrite-baseline | Complete canonical tuple/disk requirements, version bytea hash, immutable metadata and no legacy NULL tuple or partial uniqueness. |
| `2026_07_04_100020_create_prc_protocols_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100021_create_prc_bids_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100022_create_prc_awards_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100023_create_prc_clarifications_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100024_create_prc_cancellations_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100025_create_prc_ai_analyses_table.php` | rewrite | Canonical AI recipe/chunk/publication and provider-ledger consumer cutover. |
| `2026_07_04_100027_create_llm_providers_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100029_create_llm_prompts_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100030_create_prc_ai_dataset_examples_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100031_create_prc_ai_eval_runs_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100032_create_prc_ai_eval_results_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100033_create_prc_estimates_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100034_create_prc_estimate_sections_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100035_create_prc_estimate_items_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100036_create_prc_estimate_resources_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100037_create_prc_estimate_totals_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100038_create_prc_crawlers_table.php` | adapt_baseline | Atomic acquisition producer, profile, provenance and adapter owner cutover. |
| `2026_07_04_100044_create_prc_ignored_items_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_04_100047_setup_pg_partman.php` | rewrite | Canonical AI recipe/chunk/publication and provider-ledger consumer cutover. |
| `2026_07_09_000001_create_pulse_tables.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_09_100052_create_prc_ai_corrections_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_27_100053_create_prc_ai_fixtures_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_27_100055_create_prc_document_representations_table.php` | rewrite-baseline | Complete canonical tuple/disk requirements, version bytea hash, immutable metadata and no legacy NULL tuple or partial uniqueness. |
| `2026_07_27_100057_create_prc_estimate_work_types_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_07_28_100058_create_prc_ai_prompt_suggestions_table.php` | rewrite | Canonical AI recipe/chunk/publication and provider-ledger consumer cutover. |
| `2026_08_05_100068_enable_db_observability_extensions.php` | keep_infrastructure | Сохранить infrastructure; full DB reset удаляет partman metadata вне public. |
| `2026_08_07_100078_create_prc_okpd2_nodes_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_08_08_100085_create_prc_platform_checks_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_08_09_099999_create_prc_settings_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_10_08_100104_catalog_raw_artifacts.php` | keep | Существующий CREATE, без изменений. |
| `2026_10_23_100000_create_org_organization_identifiers_table.php` | keep | Существующий CREATE, без изменений. |
| `2026_10_25_100000_create_prc_process_ledger_tables.php` | adapt_baseline | Atomic acquisition producer, profile, provenance and adapter owner cutover. |
| `2026_10_25_100000_create_prc_process_network_tables.php` | adapt_baseline | Atomic acquisition producer, profile, provenance and adapter owner cutover. |
| `2026_10_25_100001_create_prc_request_observation_tables.php` | create | durable request attempt/observation carriers; network FKs добавляет. |
| `2026_10_28_100000_create_prc_process_projection_tables.php` | create | projection states, totals and receipts; exact isolated PostgreSQL catalog and schema captured. |
| `2026_10_28_100002_create_prc_acquisition_snapshot_tables.php` | create | Durable immutable detail observations and recurring status cycles; runtime binding remains. |
| `2026_10_31_100000_create_prc_acquisition_schedules_table.php` | create | Durable profile/kind schedule; allocation and next_due advancement share one transaction. |
| `2026_11_01_100000_create_prc_document_storage_tables.php` | rewrite-baseline | Complete canonical tuple/disk requirements, version bytea hash, immutable metadata and no legacy NULL tuple or partial uniqueness. |
| `2026_11_02_100000_create_prc_analysis_tables.php` | rewrite | Canonical AI recipe/chunk/publication and provider-ledger consumer cutover. |
| `2026_11_02_100001_create_llm_request_ledger.php` | rewrite | Canonical AI recipe/chunk/publication and provider-ledger consumer cutover. |
| `2026_11_02_100002_create_llm_assets.php` | create | Canonical files/cache identity and fenced physical creation ownership; no paid runtime activation. |
| `2026_11_11_100000_create_prc_proxyma_adapter_links.php` | create | Q1-approved getTable carrier imports only; original DDL and pinned baseline migrations retained. adds rollback for the owned schema objects. |
| `2026_11_28_100000_create_prc_parsing_rule_tables.php` | create | Create declarative parsing rule sets, immutable rule versions and append-only audit events. |
| `2026_11_30_100000_create_llm_execution_targets_and_async.php` | create and alter | Cache catalog targets, track asynchronous calls and commit immutable attached document results. |
| `2026_12_06_100000_create_prc_desktop_workstations_tables.php` | create | Create desktop workstation registrations, 1:1 Proxyma profile bindings and idempotent capture inbox. |
| `2026_12_08_100000_add_webhook_event_ids_to_llm_async_operations.php` | alter | Add durable webhook_event_ids jsonb deduplication column to llm_async_operations seeded from last_webhook_event_id. |
| `2026_12_08_100001_create_prc_desktop_download_tasks_table.php` | create | Create prc_desktop_download_tasks table for dual-plane MV3 desktop downloads. |
| `2026_12_08_100002_create_llm_parsing_dictionaries_tables.php` | create | Create llm_parsing_dictionaries and llm_parsing_dictionary_entries tables. |
| `2026_12_08_100007_create_prc_archive_entry_reservations_table.php` | create | Create prc_archive_entry_reservations table for atomic recursive archive entry/byte reservation across concurrent siblings. |
| `2026_12_08_100008_drop_removed_steps_from_parsing_dictionaries.php` | alter | Убрать удалённые шаги extraction:passport и extraction:totals из applies_to_steps сохранённых словарей llm_parsing_dictionaries (схема не меняется). |
| `2026_12_08_100009_drop_is_shadow_from_prc_ai_analyses.php` | alter | Убрать устаревшую колонку is_shadow из prc_ai_analyses. |
| `2026_12_08_100010_create_prc_pipeline_run_state_tables.php` | create | Создать таблицы runtime-состояний стадий конвейера (prc_work_runtime_states, prc_document_version_runtime_states, prc_analysis_run_states, llm_provider_call_states). |
| `2026_12_08_100011_create_prc_parsing_drift_signals_table.php` | create | Создать таблицу сигналов дрейфа правил парсинга prc_parsing_drift_signals. |
| `2026_12_09_100001_extend_prc_desktop_download_tasks_for_listing_csv.php` | alter | Расширить prc_desktop_download_tasks (task_kind, platform_code, context_payload, nullable document_id) для браузерного скачивания CSV листинга. |
| `2026_12_09_100002_extend_prc_desktop_download_tasks_for_detail_part.php` | alter | Разрешить task_kind = detail_part в prc_desktop_download_tasks для браузерного/брокерского скачивания карточек и статусов. |
| `2026_12_10_100000_add_multipart_upload_to_desktop_download_tasks.php` | alter | Хранить сессию S3 Multipart и квитанцию зафиксированной desktop-загрузки. |
| `2026_12_10_100001_create_prc_desktop_centrifugo_outbox.php` | create | Передавать Centrifugo зафиксированные уведомления о конфигурации и задачах desktop-воркеров. |
| `2026_12_11_235900_adopt_controllm_schema.php` | alter | Адаптировать существующие таблицы llm_* к контракту axiomasoft/controllm-core 1.0.0 (scope_key, criteria jsonb, llm_call_scopes). |
| `2026_12_11_235910_migrate_prc_desktop_to_browsehub.php` | alter | Перенести prc_desktop_* таблицы в контракт axiomasoft/browsehub-core 1.0.0 (bh_workstations, bh_profile_bindings, bh_tasks, bh_control_outbox, prc_browsehub_task_links). |
| `2026_12_12_000100_align_llm_call_scopes_timestamp_precision.php` | keep | Idempotently align llm_call_scopes timestamp columns to timestamptz(6) for fresh-vs-adopted parity. |
| `2026_12_12_000110_align_async_operation_kind_default.php` | keep | Align llm_async_operations.operation_kind default with neutral controllm v1.1.0 schema. |
| `2026_12_12_010000_add_document_blob_retention.php` | keep | Хранение оригиналов документов, отметка удаления, восстановление и индексы проверки ссылок. |
| `2026_12_12_010100_add_prc_ai_document_axis_checks.php` | keep | Ограничения CHECK для типов документов и этапов анализа в таблицах приложения. |
| `2026_12_12_010200_add_restore_work_to_storage_reservations.php` | keep | Привязка восстановления оригинала к работе и поколению для защиты от отмены. |
| `2026_12_12_010300_index_document_retention_ownership.php` | keep | Индексы для повторной сверки задания и использования представления при очистке. |
| `2026_12_12_010400_add_projection_apply_failures_to_process_outbox.php` | keep | Счётчик ошибок проекции независимо от выдач и переносов. |
| `2026_12_12_020000_add_process_failure_diagnostics.php` | keep | Диагностика попыток, карантин и ожидание прокси. |
| `2026_12_12_020100_create_prc_estimate_patches.php` | keep | Версии исправлений смет. |
| `2026_12_12_020200_archive_expired_document_representations.php` | keep | Архив метаданных заменённых представлений. |
| `2026_12_15_100000_create_prc_direct_batches_tables.php` | keep | Таблицы партий DirectBatch и подтверждений биллинга провайдеров. |
| `2026_12_17_100000_add_declared_coverage_v3_position_manifest.php` | keep | Версия 3 покрытия и неизменяемый манифест позиций. |
| `2026_12_17_110000_index_blob_gc_references.php` | keep | Индексы для проверки ссылок перед очисткой объектов. |
| `2026_12_17_120000_index_document_backpressure.php` | keep | Частичный индекс для проверки очередей загрузки и подготовки. |
| `2026_12_18_100000_create_cleanup_history.php` | keep | История прогонов очистки и результаты обработчиков. |
| `2026_12_18_110000_index_process_feeder_candidates.php` | keep | Приоритетная выдача свежих работ площадок без сортировки всей когорты. |
| `2026_12_18_130000_create_discovery_schema.php` | keep | Схема Discovery, история выборок, вызовов и решений. |
| `2026_12_18_130000_create_ops_supervisor.php` | keep | Проверки, инциденты и доставка уведомлений Ops. |
| `2026_12_18_130100_create_ops_supervisor_settings.php` | keep | Начальные настройки наблюдения Ops. |
| `2026_12_18_180000_tune_process_outbox_autovacuum.php` | keep | Порог autovacuum для очереди Process Outbox. |
| `2026_12_19_100000_index_analysis_problem_filters.php` | keep | Индексы для поиска проблемных анализов и ошибок провайдера в панели. |
| `2026_12_20_100000_analysis_recipes_add_hash.php` | keep | Словарь неизменяемых рецептов анализа, backfill по существующему recipe_hash, переходный sync-триггер и внешний ключ. |
| `2026_12_20_110000_operational_retention_tuning.php` | keep | Partial TTL-индексы для 4 операционных таблиц (admission_groups, storage_reservations, bh_tasks, detail_snapshots) и параметры хранения prc_admission_groups (fillfactor=75, autovacuum_vacuum_scale_factor=0.01). |
| `2026_12_20_120000_prc_detail_snapshots_compression_and_dedup.php` | keep | Добавление nullable payload_hash (SHA-256 32 байта) для дедупликации снимков и сжатие LZ4 на result_ref в prc_detail_snapshots. |
| `2026_12_20_130000_analysis_recipes_drop_json.php` | keep | Удаление дублирующей колонки prc_analysis_runs.recipe_json и переходного sync-триггера после fail-closed проверки 100% соответствия prc_analysis_recipes. |
| `2026_12_21_100000_prc_eis_details_nullable_booleans.php` | keep | Снятие NOT NULL и DEFAULT false с 5 булевых флагов prc_eis_details (bid_security_required, performance_security_required, is_smp_only, anti_dumping_applied, treasury_support) для различения NULL (не наблюдалось) и false (явно не требуется). |
| `2026_12_21_110000_partition_prc_process_outbox.php` | keep | Дневное партиционирование prc_process_outbox по RANGE (created_at) с PK (created_at, message_id), глобальная таблица идемпотентности prc_process_outbox_dedup, DLQ prc_process_outbox_dead и частичный индекс (dedup_key) WHERE published_at IS NULL. |
| `2026_12_21_120000_create_llm_cost_daily.php` | keep | Идемпотентная витрина дневных агрегатов стоимости и токенов LLM (llm_cost_daily) с PK (day, provider, model, billing_mode) и cost_micros = NULL для subscription_quota без партиционирования vendor-таблицы llm_provider_calls (M2.4). |
| `2026_12_21_130000_create_projection_checkpoints_and_tune_transition_indexes.php` | keep | Неизменяемые checkpoint-снимки проекций (prc_process_projection_checkpoints) и перевод prc_process_transitions_run_time_idx / work_time_idx в частичные индексы WHERE run_id/work_id IS NOT NULL по ADR 0012 (M3.1). |
| `2026_12_21_140000_update_prc_bids_lot_unique_indexes.php` | keep | Включение lot_id с NULLS NOT DISTINCT в оба частичных UNIQUE-индекса prc_bids (prc_bids_identified_participant_unique и prc_bids_anonymous_participant_unique) для поддержки подачи одного участника на разные лоты без PG 23505 (H1b.2). |
| `2026_12_21_150000_partition_transitions_and_receipts.php` | keep | Месячное партиционирование prc_process_transitions по occurred_at (PK (occurred_at, event_id), удаление occurred_idx, occurred_at в 4 *_seq_unique) и дневное партиционирование prc_process_projection_receipts по event_occurred_at (PK (projector_key, event_occurred_at, event_id), applied_generation, снятие FK ON DELETE RESTRICT) по ADR 0012 (M3.2). |
| `2026_12_21_160000_prc_process_attempts_retention.php` | keep | ADR 0013 (Вариант A): компактная сводка сбоев prc_process_failures (PK attempt_id, без FK), тюнинг autovacuum на prc_process_attempts и частичные индексы для FK-safe батч-очистки >30д (M2.3). |
| `2026_12_21_170000_process_work_and_intents_retention.php` | keep | M1.5b: частичные TTL-индексы на prc_process_work(updated_at, id) и prc_operation_intents(requested_at, id) и недостающие FK-индексы для FK-safe NOT EXISTS очистки при сохранении финансовых RESTRICT FK. |
| `2026_12_21_180000_create_eis_analytics_dictionaries.php` | keep | H1c: аналитические справочники ЕИС (ref_okei, ref_oktmo, ref_etp, ref_eis_doc_kinds, ref_eis_requirements, ref_pp615_work_types, ref_budget_levels, ref_okopf). |
| `2026_12_22_100000_preserve_reference_snapshot_fields.php` | keep | Срезы справочников ЕИС сохраняют происхождение, длинные наименования и отсутствие даты действия или национального обозначения. |
| `2026_12_22_110000_preserve_item_classifier_evidence.php` | keep | Сохранение исходных полей классификации и источника позиции независимо от полноты справочника. |
| `2026_12_23_100000_create_document_analysis_regions.php` | keep | Области общего IR, дочерние прогоны и предметные результаты. |
| `2026_12_23_110000_create_workbook_cursors.php` | keep | Атомарное продолжение обработки блоков книги для версии и потребителя. |
| `2026_12_23_120000_create_schedule_intervals.php` | keep | Проверенные относительные интервалы графика для версии, слепка и рецепта. |
| `2026_12_23_130000_create_workbook_checks.php` | keep | Независимые проверки книг по блокам и адресные наблюдения ВОР, ТЗ и спецификаций. |
| `2026_12_24_100000_validate_reference_snapshot_fields.php` | keep | Проверка дат и источников срезов после освобождения исключительных блокировок справочников. |

Параметры Process Outbox — `PARTITION BY RANGE (created_at);`

Начальные настройки Ops — `{"confirm_samples":2,"disk_clear_pct":82,"disk_critical_pct":90,"disk_warn_pct":85,"extraction_min_ready":10,"infrastructure_interval_minutes":1,"interval_minutes":5,"mode":"off","output_window_minutes":30,"recover_samples":2}`

Домен `discovery.sha256` — `CHECK ((VALUE ~ '^[0-9a-f]{64}$'::text))`

Представление `discovery.blacklist` — `SELECT t.id, t.kind, t.code, t.label, t.definition, n.normalized_name, n.original_name FROM (discovery.terms t LEFT JOIN discovery.names n ON ((n.term_id = t.id))) WHERE ((t.merged_into_id IS NULL) AND (t.status = 'ignored_forever'::text));`

### Legacy tables

| Table | Replacement |
| --- | --- |
| prc_crawler_runs | prc_process_runs + prc_crawl_runs/prc_crawl_blocks |
| prc_crawler_proxy | pxm_route_profiles + pxm_route_profile_members |
| prc_proxy_targets | pxm_route_target_health |
| prc_proxy_checks | pxm_attempts + prc_observations |
| prc_source_circuits | prc_control_scopes + network health; historical read-only UI |
| prc_source_incidents | prc_process_incidents; legacy sidebar/read API сохранить |
| prc_fetches | pxm_attempts + prc_observations |
| prc_operation_logs | prc_process_transitions + incidents |
| prc_ai_analysis_runs | prc_analysis_runs; existing AnalysisRun FQCN mapping прежний до atomic swap |
| llm_calls | llm_provider_calls; existing LlmCall FQCN mapping прежний до atomic swap |

### Future carriers

#### prc_control_scopes

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| scope_kind | text | no | scope_kind text NOT NULL |
| scope_key | text | no | scope_key text NOT NULL |
| parent_id | uuid | yes | parent_id uuid NULL REFERENCES prc_control_scopes(id) → prc_control_scopes(id) ON DELETE NO ACTION |
| desired_mode | text | no | desired_mode text NOT NULL DEFAULT 'enabled' |
| control_version | bigint | no | control_version bigint NOT NULL DEFAULT 1 CHECK (control_version >= 1) |
| changed_by | bigint | yes | changed_by bigint NULL REFERENCES users(id) → users(id) ON DELETE NO ACTION |
| change_reason | text | yes | change_reason text NULL |
| changed_at | timestamptz | yes | changed_at timestamptz NULL |

Constraints:
- `CONSTRAINT prc_control_scopes_changed_by_fkey FOREIGN KEY (changed_by) REFERENCES users(id)`
- `CONSTRAINT prc_control_scopes_control_version_check CHECK ((control_version >= 1))`
- `CONSTRAINT prc_control_scopes_parent_id_fkey FOREIGN KEY (parent_id) REFERENCES prc_control_scopes(id)`
- `CONSTRAINT prc_control_scopes_pkey PRIMARY KEY (id)`
- `CONSTRAINT prc_control_scopes_root_check CHECK (((scope_kind = 'system'::text) = (parent_id IS NULL)))`
- `CONSTRAINT prc_control_scopes_scope_key_unique UNIQUE (scope_key)`

Indexes:
- `CREATE UNIQUE INDEX prc_control_scopes_pkey ON public.prc_control_scopes USING btree (id)`
- `CREATE UNIQUE INDEX prc_control_scopes_scope_key_unique ON public.prc_control_scopes USING btree (scope_key)`

#### prc_process_lanes

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| lane_key | text | no | lane_key text NOT NULL |
| parent_lane_id | uuid | yes | parent_lane_id uuid NULL REFERENCES prc_process_lanes(id) → prc_process_lanes(id) ON DELETE NO ACTION |
| max_outstanding | integer | no | max_outstanding integer NOT NULL CHECK (max_outstanding > 0) |
| max_running | integer | no | max_running integer NOT NULL CHECK (max_running > 0 AND max_running <= max_outstanding) |
| low_watermark | integer | no | low_watermark integer NOT NULL CHECK (low_watermark >= 0 AND low_watermark < max_outstanding) |
| refill_max | integer | no | refill_max integer NOT NULL CHECK (refill_max > 0 AND refill_max <= max_outstanding) |
| policy_version | bigint | no | policy_version bigint NOT NULL DEFAULT 1 CHECK (policy_version >= 1) |
| fairness_cursor | jsonb | no | fairness_cursor jsonb NOT NULL DEFAULT '{}' |
| fairness_cursor_schema_version | smallint | no | fairness_cursor_schema_version smallint NOT NULL DEFAULT 1 |

Constraints:
- `CONSTRAINT prc_process_lanes_lane_key_unique UNIQUE (lane_key)`
- `CHECK (fairness_cursor_schema_version > 0)`

Indexes:

#### prc_process_runs

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| kind | text | no | kind text NOT NULL |
| trigger_key | text | yes | trigger_key text NULL |
| profile_id | bigint | yes | profile_id bigint NULL REFERENCES prc_crawlers(id) → prc_crawlers(id) ON DELETE NO ACTION |
| configuration_snapshot | jsonb | no | configuration_snapshot jsonb NOT NULL |
| configuration_schema_version | smallint | no | configuration_schema_version smallint NOT NULL |
| configuration_hash | bytea | no | configuration_hash bytea NOT NULL CHECK (octet_length(configuration_hash)=32) |
| requested_by | bigint | yes | requested_by bigint NULL REFERENCES users(id) → users(id) ON DELETE NO ACTION |
| requested_at | timestamptz | no | requested_at timestamptz NOT NULL |
| started_at | timestamptz | yes | started_at timestamptz NULL |
| finished_at | timestamptz | yes | finished_at timestamptz NULL |
| discovery_closed_at | timestamptz | yes | discovery_closed_at timestamptz NULL |
| cancel_requested_at | timestamptz | yes | cancel_requested_at timestamptz NULL |
| discovery_outcome | text | no | discovery_outcome text NOT NULL DEFAULT 'collecting' |
| discovery_reason_code | text | yes | discovery_reason_code text NULL |
| transition_seq | bigint | no | transition_seq bigint NOT NULL DEFAULT 0 CHECK (transition_seq >= 0) |
| projection_version | bigint | no | projection_version bigint NOT NULL DEFAULT 0 CHECK (projection_version >= 0) |

Constraints:
- `CONSTRAINT prc_process_runs_discovery_closed_check CHECK ((discovery_outcome = 'collecting') = (discovery_closed_at IS NULL))`
- `CONSTRAINT prc_process_runs_discovery_reason_check CHECK ((discovery_outcome = 'incomplete') = (discovery_reason_code IS NOT NULL))`
- `CONSTRAINT prc_process_runs_trigger_key_unique UNIQUE (trigger_key)`
- `CHECK (configuration_schema_version > 0)`

Indexes:
- `CREATE INDEX prc_process_runs_requested_idx ON public.prc_process_runs USING btree (requested_at DESC)`
- `CREATE INDEX prc_retention_manual_idx ON public.prc_process_runs USING btree (split_part(trigger_key, ':'::text, 2)) WHERE ((trigger_key ~~ 'document-analysis:%'::text) AND (discovery_outcome = 'collecting'::text) AND (cancel_requested_at IS NULL))`

#### prc_process_incidents

Owner: `Repositories/Procurement/Process`; retention: incidents.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| fingerprint | bytea | no | fingerprint bytea NOT NULL CHECK (octet_length(fingerprint)=32) |
| scope_key | text | no | scope_key text NOT NULL |
| health_epoch | bigint | yes | health_epoch bigint NULL |
| kind | text | no | kind text NOT NULL |
| state | text | no | state text NOT NULL |
| first_seen_at | timestamptz | no | first_seen_at timestamptz NOT NULL |
| last_seen_at | timestamptz | no | last_seen_at timestamptz NOT NULL |
| occurrences | bigint | no | occurrences bigint NOT NULL DEFAULT 1 CHECK (occurrences >= 1) |
| transition_seq | bigint | no | transition_seq bigint NOT NULL DEFAULT 0 CHECK (transition_seq >= 0) |
| evidence | jsonb | no | evidence jsonb NOT NULL |
| evidence_schema_version | smallint | no | evidence_schema_version smallint NOT NULL |
| acknowledged_by | bigint | yes | acknowledged_by bigint NULL REFERENCES users(id) → users(id) ON DELETE NO ACTION |
| resolved_at | timestamptz | yes | resolved_at timestamptz NULL |

Constraints:
- `CHECK (evidence_schema_version > 0)`

Indexes:
- `CREATE UNIQUE INDEX prc_process_incidents_active_fingerprint_unique ON prc_process_incidents (fingerprint) WHERE state <> 'resolved';`
- `CREATE INDEX prc_process_incidents_state_seen_idx ON public.prc_process_incidents USING btree (state, last_seen_at DESC)`

#### prc_process_handler_holds

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| stage | text | no | stage text NOT NULL |
| handler_version | text | no | handler_version text NOT NULL |
| state | text | no | state text NOT NULL DEFAULT 'healthy' |
| version | bigint | no | version bigint NOT NULL DEFAULT 1 CHECK (version >= 1) |
| fault_signature | bytea | yes | fault_signature bytea NULL CHECK (fault_signature IS NULL OR octet_length(fault_signature)=32) |
| incident_id | uuid | yes | incident_id uuid NULL REFERENCES prc_process_incidents(id) → prc_process_incidents(id) ON DELETE NO ACTION |
| held_at | timestamptz | yes | held_at timestamptz NULL |

Constraints:
- `CONSTRAINT prc_process_handler_holds_stage_version_unique UNIQUE (stage, handler_version)`
- `CONSTRAINT prc_process_handler_holds_held_check CHECK (state <> 'held' OR (fault_signature IS NOT NULL AND incident_id IS NOT NULL AND held_at IS NOT NULL))`

Indexes:

#### prc_crawl_runs

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| process_run_id | uuid | no | process_run_id uuid NOT NULL REFERENCES prc_process_runs(id) → prc_process_runs(id) ON DELETE NO ACTION |
| listing_kind | text | no | listing_kind text NOT NULL |
| filter_payload | jsonb | no | filter_payload jsonb NOT NULL |
| filter_schema_version | smallint | no | filter_schema_version smallint NOT NULL CHECK (filter_schema_version > 0) |
| filter_hash | bytea | no | filter_hash bytea NOT NULL CHECK (octet_length(filter_hash)=32) |
| access_policy_hash | bytea | no | access_policy_hash bytea NOT NULL CHECK (octet_length(access_policy_hash)=32) |
| adapter_version | text | no | adapter_version text NOT NULL |

Constraints:
- `CONSTRAINT prc_crawl_runs_process_run_id_unique UNIQUE (process_run_id)`

Indexes:

#### prc_crawl_blocks

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| crawl_run_id | uuid | no | crawl_run_id uuid NOT NULL REFERENCES prc_crawl_runs(id) → prc_crawl_runs(id) ON DELETE NO ACTION |
| parent_block_id | uuid | yes | parent_block_id uuid NULL REFERENCES prc_crawl_blocks(id) → prc_crawl_blocks(id) ON DELETE NO ACTION |
| block_key | text | no | block_key text NOT NULL |
| partition_payload | jsonb | no | partition_payload jsonb NOT NULL |
| partition_schema_version | smallint | no | partition_schema_version smallint NOT NULL CHECK (partition_schema_version > 0) |
| filter_hash | bytea | no | filter_hash bytea NOT NULL CHECK (octet_length(filter_hash)=32) |
| head_generation | bigint | no | head_generation bigint NOT NULL DEFAULT 1 CHECK (head_generation >= 1) |
| input_revision | bigint | no | input_revision bigint NOT NULL DEFAULT 1 CHECK (input_revision >= 1) |
| cursor | jsonb | no | cursor jsonb NOT NULL DEFAULT '{}' |
| cursor_schema_version | smallint | no | cursor_schema_version smallint NOT NULL DEFAULT 1 CHECK (cursor_schema_version > 0) |
| terminal_proof | jsonb | yes | terminal_proof jsonb NULL |
| terminal_proof_schema_version | smallint | yes | terminal_proof_schema_version smallint NULL |
| limitation_reason_code | text | yes | limitation_reason_code text NULL |

Constraints:
- `CONSTRAINT prc_crawl_blocks_run_key_unique UNIQUE (crawl_run_id, block_key)`
- `CONSTRAINT prc_crawl_blocks_proof_schema_check CHECK ((terminal_proof IS NULL) = (terminal_proof_schema_version IS NULL))`
- `CHECK (terminal_proof_schema_version > 0)`
- `CHECK ((terminal_proof IS NULL) = (terminal_proof_schema_version IS NULL))`

Indexes:

#### prc_operation_intents

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| intent_key | bytea | no | intent_key bytea NOT NULL CHECK (octet_length(intent_key)=32) |
| stage | text | no | stage text NOT NULL |
| subject_kind | text | no | subject_kind text NOT NULL |
| subject_id | text | no | subject_id text NOT NULL |
| semantic_policy_hash | bytea | no | semantic_policy_hash bytea NOT NULL CHECK (octet_length(semantic_policy_hash)=32) |
| access_policy_hash | bytea | no | access_policy_hash bytea NOT NULL CHECK (octet_length(access_policy_hash)=32) |
| cycle_seq | bigint | no | cycle_seq bigint NOT NULL DEFAULT 1 CHECK (cycle_seq >= 1) |
| expected_head_generation | bigint | no | expected_head_generation bigint NOT NULL CHECK (expected_head_generation >= 1) |
| state | text | no | state text NOT NULL |
| pending_reason | text | yes | pending_reason text NULL CHECK (pending_reason IS NULL OR (state='pending' AND pending_reason='handler_not_activated')) |
| requested_at | timestamptz | no | requested_at timestamptz NOT NULL |
| next_due_at | timestamptz | yes | next_due_at timestamptz NULL |

Constraints:
- `CONSTRAINT prc_operation_intents_intent_key_unique UNIQUE (intent_key)`

Indexes:
- `CREATE UNIQUE INDEX prc_operation_intents_one_active_unique ON prc_operation_intents (stage, subject_kind, subject_id) WHERE state = 'active';`
- `CREATE INDEX prc_operation_intents_state_due_idx ON public.prc_operation_intents USING btree (state, next_due_at)`
- `CREATE INDEX prc_retention_intents_idx ON public.prc_operation_intents USING btree (subject_kind, subject_id, state) WHERE (stage = ANY (ARRAY['download'::text, 'screening'::text]))`

#### prc_process_work

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| stage | text | no | stage text NOT NULL |
| work_key | bytea | no | work_key bytea NOT NULL CHECK (octet_length(work_key)=32) |
| work_identity | jsonb | no | work_identity jsonb NOT NULL |
| work_identity_schema_version | smallint | no | work_identity_schema_version smallint NOT NULL |
| intent_id | uuid | yes | intent_id uuid NULL REFERENCES prc_operation_intents(id) → prc_operation_intents(id) ON DELETE NO ACTION |
| input_revision | bigint | no | input_revision bigint NOT NULL CHECK (input_revision >= 1) |
| input_hash | bytea | no | input_hash bytea NOT NULL CHECK (octet_length(input_hash)=32) |
| input_payload | jsonb | no | input_payload jsonb NOT NULL |
| input_schema_version | smallint | no | input_schema_version smallint NOT NULL |
| state | text | no | state text NOT NULL |
| reason_code | text | yes | reason_code text NULL |
| due_at | timestamptz | yes | due_at timestamptz NULL |
| provider_recovery_due_at | timestamptz | yes | provider_recovery_due_at timestamptz NULL |
| priority | smallint | no | priority smallint NOT NULL DEFAULT 100 |
| platform_id | bigint | yes | platform_id bigint NULL REFERENCES prc_platforms(id) → prc_platforms(id) ON DELETE NO ACTION |
| cohort_key | text | no | cohort_key text NOT NULL |
| origin_run_id | uuid | yes | origin_run_id uuid NULL REFERENCES prc_process_runs(id) → prc_process_runs(id) ON DELETE NO ACTION |
| crawl_block_id | uuid | yes | crawl_block_id uuid NULL REFERENCES prc_crawl_blocks(id) → prc_crawl_blocks(id) ON DELETE NO ACTION |
| procurement_id | bigint | yes | procurement_id bigint NULL REFERENCES prc_procurements(id) → prc_procurements(id) ON DELETE NO ACTION |
| document_id | bigint | yes | document_id bigint NULL REFERENCES prc_documents(id) → prc_documents(id) ON DELETE NO ACTION |
| document_version_id | bigint | yes | document_version_id bigint NULL → prc_document_versions(id) ON DELETE NO ACTION |
| analysis_window_id | uuid | yes | analysis_window_id uuid NULL → prc_analysis_windows(id) ON DELETE NO ACTION |
| analysis_run_id | uuid | yes | analysis_run_id uuid NULL → prc_analysis_runs(id) ON DELETE NO ACTION |
| generation | bigint | no | generation bigint NOT NULL DEFAULT 0 CHECK (generation >= 0) |
| owner_token | uuid | yes | owner_token uuid NULL |
| lease_until | timestamptz | yes | lease_until timestamptz NULL |
| heartbeat_at | timestamptz | yes | heartbeat_at timestamptz NULL |
| dispatch_generation | bigint | no | dispatch_generation bigint NOT NULL DEFAULT 0 CHECK (dispatch_generation >= 0) |
| dispatch_claim_until | timestamptz | yes | dispatch_claim_until timestamptz NULL |
| checkpoint | jsonb | yes | checkpoint jsonb NULL |
| checkpoint_schema_version | smallint | yes | checkpoint_schema_version smallint NULL |
| checkpoint_seq | bigint | no | checkpoint_seq bigint NOT NULL DEFAULT 0 CHECK (checkpoint_seq >= 0) |
| execution_attempts | bigint | no | execution_attempts bigint NOT NULL DEFAULT 0 CHECK (execution_attempts >= 0) |
| transport_attempts | bigint | no | transport_attempts bigint NOT NULL DEFAULT 0 CHECK (transport_attempts >= 0) |
| semantic_reasks | bigint | no | semantic_reasks bigint NOT NULL DEFAULT 0 CHECK (semantic_reasks >= 0) |
| item_failures | integer | no | item_failures integer NOT NULL DEFAULT 0 CHECK (item_failures BETWEEN 0 AND 3) |
| infrastructure_interruptions | bigint | no | infrastructure_interruptions bigint NOT NULL DEFAULT 0 CHECK (infrastructure_interruptions >= 0) |
| transition_seq | bigint | no | transition_seq bigint NOT NULL DEFAULT 0 CHECK (transition_seq >= 0) |
| created_at | timestamptz | no | created_at timestamptz NOT NULL |
| updated_at | timestamptz | no | updated_at timestamptz NOT NULL |
| last_error_code | text | yes | last_error_code text |
| last_failure_attempt_id | uuid | yes | last_failure_attempt_id uuid |
| quarantine_tier | text | yes | quarantine_tier text |
| quarantined_at | timestamptz | yes | quarantined_at timestamptz |
| consecutive_deferrals | integer | no | consecutive_deferrals integer NOT NULL DEFAULT 0 |
| proxy_wait_since | timestamptz | yes | proxy_wait_since timestamptz |
| proxy_owner_generation | bigint | yes | proxy_owner_generation bigint |

Constraints:
- `CONSTRAINT prc_process_work_work_key_unique UNIQUE (work_key)`
- `CONSTRAINT prc_process_work_checkpoint_schema_check CHECK ((checkpoint IS NULL) = (checkpoint_schema_version IS NULL))`
- `CONSTRAINT prc_process_work_running_lease_check CHECK ((state = 'running' AND owner_token IS NOT NULL AND lease_until IS NOT NULL) OR (state <> 'running' AND owner_token IS NULL AND lease_until IS NULL))`
- `CONSTRAINT prc_process_work_admitted_claim_check CHECK ((state = 'admitted') = (dispatch_claim_until IS NOT NULL))`
- `CONSTRAINT prc_process_work_deferred_due_check CHECK (state <> 'deferred' OR due_at IS NOT NULL)`
- `CONSTRAINT prc_process_work_due_state_check CHECK (due_at IS NULL OR state = 'deferred')`
- `CONSTRAINT prc_process_work_provider_recovery_due_check CHECK ((state = 'blocked' AND reason_code = 'provider_result_unknown') = (provider_recovery_due_at IS NOT NULL))`
- `CONSTRAINT prc_process_work_reason_check CHECK (state NOT IN ('deferred','blocked','failed_item','cancelled','superseded') OR reason_code IS NOT NULL)`
- `CONSTRAINT prc_process_work_owner_check CHECK ((((stage = 'listing'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (crawl_block_id IS NOT NULL)) OR ((stage = ANY (ARRAY['detail'::text, 'status_refresh'::text])) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (procurement_id IS NOT NULL)) OR ((stage = ANY (ARRAY['prepare'::text, 'screening'::text])) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (document_version_id IS NOT NULL)) OR ((stage = 'extraction'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND ((analysis_window_id IS NOT NULL) OR (analysis_run_id IS NOT NULL))) OR ((stage = 'publication'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (analysis_run_id IS NOT NULL)) OR ((stage = 'download'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (document_id IS NOT NULL))))`
- `CHECK (work_identity_schema_version > 0)`
- `CHECK (input_schema_version > 0)`
- `CHECK (checkpoint_schema_version > 0)`
- `CHECK ((checkpoint IS NULL) = (checkpoint_schema_version IS NULL))`

Indexes:
- `CREATE INDEX prc_process_work_crawl_block_idx ON prc_process_work (crawl_block_id) WHERE crawl_block_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_procurement_idx ON prc_process_work (procurement_id) WHERE procurement_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_document_idx ON prc_process_work (document_id) WHERE document_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_document_version_idx ON prc_process_work (document_version_id) WHERE document_version_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_analysis_window_idx ON prc_process_work (analysis_window_id) WHERE analysis_window_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_analysis_run_idx ON prc_process_work (analysis_run_id) WHERE analysis_run_id IS NOT NULL;`
- `CREATE INDEX prc_process_work_due_idx ON prc_process_work (due_at, priority, id) WHERE state IN ('ready','deferred');`
- `CREATE INDEX prc_process_work_lease_idx ON prc_process_work (lease_until, id) WHERE state = 'running';`
- `CREATE INDEX prc_process_work_claim_idx ON prc_process_work (dispatch_claim_until, id) WHERE state = 'admitted';`
- `CREATE INDEX prc_process_work_fairness_idx ON prc_process_work (stage, cohort_key, created_at, id) WHERE state IN ('ready','deferred');`
- `CREATE INDEX prc_process_work_run_idx ON prc_process_work (origin_run_id, stage, state);`
- `CREATE INDEX prc_process_work_provider_recovery_due_idx ON prc_process_work(provider_recovery_due_at,id) WHERE state='blocked' AND reason_code='provider_result_unknown';`
- `CREATE INDEX prc_process_work_updated_idx ON public.prc_process_work USING btree (updated_at DESC)`
- `CREATE INDEX prc_process_work_detail_latest_idx ON public.prc_process_work USING btree (procurement_id, created_at DESC, id DESC) WHERE ((stage = 'detail'::text) AND (procurement_id IS NOT NULL))`
- `CREATE INDEX prc_work_intent_retention_idx ON prc_process_work (intent_id) WHERE intent_id IS NOT NULL`
- `CREATE INDEX prc_work_priority_idx ON public.prc_process_work USING btree (stage, cohort_key, priority, created_at, id) WHERE ((state = ANY (ARRAY['ready'::text, 'deferred'::text])) AND (cohort_key <> 'manual'::text))`
- `CREATE INDEX prc_work_proxy_queue_idx ON public.prc_process_work USING btree (proxy_wait_since, id) WHERE ((proxy_wait_since IS NOT NULL) OR (proxy_owner_generation IS NOT NULL))`
- `CREATE INDEX prc_work_quarantine_idx ON public.prc_process_work USING btree (quarantined_at, id) WHERE (quarantine_tier IS NOT NULL)`
- `CREATE INDEX prc_work_analysis_problem_idx ON public.prc_process_work USING btree (state, reason_code) WHERE ((state = ANY (ARRAY['blocked'::text, 'failed_item'::text, 'cancelled'::text])) AND ((analysis_run_id IS NOT NULL) OR (analysis_window_id IS NOT NULL) OR (stage = 'screening'::text)))`

#### prc_process_attempts

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| work_id | uuid | no | work_id uuid NOT NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| generation | bigint | no | generation bigint NOT NULL CHECK (generation >= 1) |
| owner_token_fingerprint | bytea | no | owner_token_fingerprint bytea NOT NULL CHECK (octet_length(owner_token_fingerprint)=32) |
| handler_version | text | no | handler_version text NOT NULL |
| fault_signature | bytea | yes | fault_signature bytea NULL CHECK (fault_signature IS NULL OR octet_length(fault_signature)=32) |
| fault_policy_checked_at | timestamptz | yes | fault_policy_checked_at timestamptz NULL |
| started_at | timestamptz | no | started_at timestamptz NOT NULL |
| finished_at | timestamptz | yes | finished_at timestamptz NULL |
| last_heartbeat_at | timestamptz | yes | last_heartbeat_at timestamptz NULL |
| last_checkpoint_at | timestamptz | yes | last_checkpoint_at timestamptz NULL |
| terminal_kind | text | yes | terminal_kind text NULL |
| worker_host | text | no | worker_host text NOT NULL |
| worker_pid | integer | no | worker_pid integer NOT NULL |
| adapter_health_id | uuid | yes | adapter_health_id uuid NULL REFERENCES prc_adapter_health(id) → prc_adapter_health(id) ON DELETE NO ACTION |
| adapter_health_epoch | bigint | yes | adapter_health_epoch bigint NULL CHECK(adapter_health_epoch IS NULL OR adapter_health_epoch >= 1) |
| failure_class | text | yes | failure_class text |
| error_code | text | yes | error_code text |
| error_summary | varchar(512) | yes | error_summary varchar(512) |
| peak_memory_bytes | bigint | yes | peak_memory_bytes bigint |
| failure_context | jsonb | yes | failure_context jsonb |
| failure_context_schema_version | smallint | yes | failure_context_schema_version smallint |

Constraints:
- `CONSTRAINT prc_process_attempts_work_generation_unique UNIQUE (work_id, generation)`
- `CONSTRAINT prc_attempt_work_pair UNIQUE (id, work_id)`
- `CONSTRAINT prc_process_attempts_adapter_pair CHECK((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL))`

Indexes:
- `CREATE INDEX prc_process_attempts_fault_idx ON prc_process_attempts (handler_version, fault_signature, finished_at) WHERE fault_signature IS NOT NULL;`
- `CREATE INDEX prc_process_attempts_work_fault_idx ON prc_process_attempts(work_id,handler_version) WHERE fault_signature IS NOT NULL AND finished_at IS NOT NULL;`
- `CREATE INDEX prc_process_attempts_fault_policy_pending_idx ON prc_process_attempts (finished_at,id) WHERE fault_signature IS NOT NULL AND fault_policy_checked_at IS NULL;`
- `CREATE INDEX prc_process_attempts_adapter_live ON prc_process_attempts(adapter_health_id, adapter_health_epoch) WHERE finished_at IS NULL AND adapter_health_id IS NOT NULL`
- `CREATE INDEX prc_attempts_error_work_idx ON public.prc_process_attempts USING btree (error_code, work_id) WHERE (error_code IS NOT NULL)`

#### prc_admission_groups

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| work_id | uuid | no | work_id uuid NOT NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| dispatch_generation | bigint | no | dispatch_generation bigint NOT NULL CHECK (dispatch_generation >= 1) |
| required_lane_set_hash | bytea | no | required_lane_set_hash bytea NOT NULL CHECK (octet_length(required_lane_set_hash)=32) |
| attempt_id | uuid | yes | attempt_id uuid NULL REFERENCES prc_process_attempts(id) → prc_process_attempts(id) ON DELETE NO ACTION |
| state | text | no | state text NOT NULL |
| version | bigint | no | version bigint NOT NULL DEFAULT 1 CHECK (version >= 1) |
| admitted_at | timestamptz | no | admitted_at timestamptz NOT NULL |
| released_at | timestamptz | yes | released_at timestamptz NULL |
| release_reason | text | yes | release_reason text NULL |

Constraints:

Indexes:
- `CREATE UNIQUE INDEX prc_admission_groups_active_work_unique ON prc_admission_groups (work_id) WHERE state <> 'released';`

#### prc_process_reservations

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| admission_group_id | uuid | no | admission_group_id uuid NOT NULL REFERENCES prc_admission_groups(id) ON DELETE CASCADE → prc_admission_groups(id) ON DELETE CASCADE |
| lane_id | uuid | no | lane_id uuid NOT NULL REFERENCES prc_process_lanes(id) → prc_process_lanes(id) ON DELETE NO ACTION |
| work_id | uuid | no | work_id uuid NOT NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| stage | text | no | stage text NOT NULL |
| state | text | no | state text NOT NULL |

Constraints:
- `PRIMARY KEY (admission_group_id, lane_id)`

Indexes:
- `CREATE INDEX prc_process_reservations_lane_state_idx ON prc_process_reservations (lane_id, state);`

#### prc_process_run_work

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| run_id | uuid | no | run_id uuid NOT NULL REFERENCES prc_process_runs(id) → prc_process_runs(id) ON DELETE NO ACTION |
| work_id | uuid | no | work_id uuid NOT NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| relation | text | no | relation text NOT NULL |
| accounting_role | text | no | accounting_role text NOT NULL |

Constraints:
- `PRIMARY KEY (run_id, work_id)`

Indexes:
- `CREATE INDEX prc_process_run_work_work_idx ON public.prc_process_run_work USING btree (work_id)`

#### prc_process_transitions

Owner: `Repositories/Procurement/Process`; retention: journal.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| event_id | uuid | no | event_id uuid NOT NULL |
| entity_kind | text | no | entity_kind text NOT NULL |
| work_id | uuid | yes | work_id uuid NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| run_id | uuid | yes | run_id uuid NULL REFERENCES prc_process_runs(id) → prc_process_runs(id) ON DELETE NO ACTION |
| control_id | uuid | yes | control_id uuid NULL REFERENCES prc_control_scopes(id) → prc_control_scopes(id) ON DELETE NO ACTION |
| incident_id | uuid | yes | incident_id uuid NULL REFERENCES prc_process_incidents(id) → prc_process_incidents(id) ON DELETE NO ACTION |
| entity_seq | bigint | no | entity_seq bigint NOT NULL CHECK (entity_seq >= 1) |
| previous_state | text | yes | previous_state text NULL |
| new_state | text | no | new_state text NOT NULL |
| reason_code | text | yes | reason_code text NULL |
| actor_kind | text | no | actor_kind text NOT NULL |
| actor_id | bigint | yes | actor_id bigint NULL |
| generation | bigint | yes | generation bigint NULL |
| details | jsonb | yes | details jsonb NULL |
| details_schema_version | smallint | yes | details_schema_version smallint NULL |
| occurred_at | timestamptz | no | occurred_at timestamptz NOT NULL DEFAULT clock_timestamp() |
| schema_version | smallint | no | schema_version smallint NOT NULL |

Constraints:
- `CONSTRAINT prc_process_transitions_pkey PRIMARY KEY (occurred_at, event_id)`
- `CONSTRAINT prc_process_transitions_entity_seq_check CHECK (entity_seq >= 1)`
- `CONSTRAINT prc_process_transitions_details_schema_check CHECK ((details IS NULL) = (details_schema_version IS NULL))`
- `CONSTRAINT prc_process_transitions_entity_check CHECK ( num_nonnulls(work_id, run_id, control_id, incident_id) = 1 AND ((entity_kind='work' AND work_id IS NOT NULL) OR (entity_kind='run' AND run_id IS NOT NULL) OR (entity_kind='control' AND control_id IS NOT NULL) OR (entity_kind='incident' AND incident_id IS NOT NULL)) )`
- `CONSTRAINT prc_process_transitions_details_schema_version_check CHECK (details_schema_version > 0)`
- `CONSTRAINT prc_process_transitions_schema_version_check CHECK (schema_version > 0)`

Indexes:
- `CREATE UNIQUE INDEX prc_process_transitions_control_seq_unique ON prc_process_transitions (control_id, entity_seq, occurred_at) WHERE control_id IS NOT NULL;`
- `CREATE INDEX prc_process_transitions_work_time_idx ON prc_process_transitions (work_id, occurred_at, event_id) WHERE work_id IS NOT NULL;`
- `CREATE UNIQUE INDEX prc_process_transitions_incident_seq_unique ON prc_process_transitions (incident_id, entity_seq, occurred_at) WHERE incident_id IS NOT NULL;`
- `CREATE UNIQUE INDEX prc_process_transitions_work_seq_unique ON prc_process_transitions (work_id, entity_seq, occurred_at) WHERE work_id IS NOT NULL;`
- `CREATE UNIQUE INDEX prc_process_transitions_run_seq_unique ON prc_process_transitions (run_id, entity_seq, occurred_at) WHERE run_id IS NOT NULL;`
- `CREATE INDEX prc_process_transitions_run_time_idx ON prc_process_transitions (run_id, occurred_at, event_id) WHERE run_id IS NOT NULL;`
- `CREATE INDEX prc_process_transitions_work_state_time_idx ON public.prc_process_transitions USING btree (entity_kind, new_state, occurred_at) WHERE (entity_kind = 'work'::text)`

#### prc_process_outbox

Owner: `Repositories/Procurement/Process`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| message_id | uuid | no | message_id uuid PRIMARY KEY |
| dedup_key | text | no | dedup_key text NOT NULL |
| kind | text | no | kind text NOT NULL |
| payload | jsonb | no | payload jsonb NOT NULL |
| payload_schema_version | smallint | no | payload_schema_version smallint NOT NULL |
| available_at | timestamptz | no | available_at timestamptz NOT NULL |
| claim_token | uuid | yes | claim_token uuid NULL |
| claim_until | timestamptz | yes | claim_until timestamptz NULL |
| published_at | timestamptz | yes | published_at timestamptz NULL |
| attempts | bigint | no | attempts bigint NOT NULL DEFAULT 0 CHECK (attempts >= 0) |
| last_error_code | text | yes | last_error_code text NULL |
| apply_failures | integer | no | apply_failures integer NOT NULL DEFAULT 0 CHECK (apply_failures >= 0) |
| created_at | timestamptz | no | created_at timestamptz NOT NULL DEFAULT clock_timestamp() |

Constraints:
- `CONSTRAINT prc_process_outbox_pkey PRIMARY KEY (created_at, message_id)`
- `CONSTRAINT prc_process_outbox_payload_schema_version_check CHECK (payload_schema_version > 0)`

Indexes:
- `CREATE INDEX prc_process_outbox_pending_idx ON prc_process_outbox (kind, available_at, message_id) WHERE published_at IS NULL;`
- `CREATE INDEX prc_process_outbox_published_idx ON public.prc_process_outbox USING btree (published_at, message_id) WHERE (published_at IS NOT NULL)`
- `CREATE INDEX prc_process_outbox_quarantined_idx ON public.prc_process_outbox USING btree (kind, available_at, message_id) WHERE ((published_at IS NULL) AND starts_with(last_error_code, 'quarantined_'::text))`
- `CREATE INDEX prc_process_outbox_pending_dedup_idx ON public.prc_process_outbox USING btree (dedup_key) WHERE (published_at IS NULL)`

#### prc_process_daemon_heartbeats

Owner: `Repositories/Procurement/Process`; retention: technical.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| instance_id | uuid | no | instance_id uuid PRIMARY KEY |
| daemon | text | no | daemon text NOT NULL |
| host | text | no | host text NOT NULL |
| pid | integer | no | pid integer NOT NULL |
| started_at | timestamptz | no | started_at timestamptz NOT NULL |
| last_tick_at | timestamptz | no | last_tick_at timestamptz NOT NULL |
| last_error_code | text | yes | last_error_code text NULL |

Constraints:

Indexes:

#### prc_outbound_operations

Owner: `Repositories/Procurement/Network`; retention: requests.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| operation_key | uuid | no | operation_key uuid NOT NULL UNIQUE |
| kind | text | no | kind text NOT NULL |
| platform_id | bigint | yes | platform_id bigint NULL REFERENCES prc_platforms(id) → prc_platforms(id) ON DELETE NO ACTION |
| provider_key | text | yes | provider_key text NULL CHECK(provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$') |
| adapter_health_id | uuid | yes | adapter_health_id uuid NULL REFERENCES prc_adapter_health(id) → prc_adapter_health(id) ON DELETE NO ACTION |
| adapter_health_epoch | bigint | yes | adapter_health_epoch bigint NULL CHECK(adapter_health_epoch >= 1) |
| parent_attempt_id | uuid | yes | parent_attempt_id uuid NULL REFERENCES prc_process_attempts(id) CHECK(parent_attempt_id IS NULL OR kind='probe') → prc_process_attempts(id) ON DELETE NO ACTION |
| caller_code | text | no | caller_code text NOT NULL |
| state | text | no | state text NOT NULL |
| owner_token | uuid | no | owner_token uuid NOT NULL |
| generation | bigint | no | generation bigint NOT NULL CHECK(generation>=1) |
| lease_until | timestamptz | no | lease_until timestamptz NOT NULL |
| deadline_at | timestamptz | no | deadline_at timestamptz NOT NULL |
| created_at | timestamptz | no | created_at timestamptz NOT NULL |
| finished_at | timestamptz | yes | finished_at timestamptz NULL |
| probe_token | uuid | yes | probe_token uuid NULL |
| policy_hash | bytea | no | policy_hash bytea NOT NULL CHECK(octet_length(policy_hash)=32) |

Constraints:
- `CONSTRAINT prc_outbound_operations_adapter_health_epoch_check CHECK (((adapter_health_epoch IS NULL) OR (adapter_health_epoch >= 1)))`
- `CONSTRAINT prc_outbound_operations_adapter_health_id_fkey FOREIGN KEY (adapter_health_id) REFERENCES prc_adapter_health(id)`
- `CONSTRAINT prc_outbound_operations_check CHECK (((platform_id IS NULL) OR (provider_key IS NULL)))`
- `CONSTRAINT prc_outbound_operations_check1 CHECK (((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL)))`
- `CONSTRAINT prc_outbound_operations_check2 CHECK ((lease_until <= deadline_at))`
- `CONSTRAINT prc_outbound_operations_check3 CHECK (((kind = 'probe'::text) = (probe_token IS NOT NULL)))`
- `CONSTRAINT prc_outbound_operations_check4 CHECK (((state = 'open'::text) = (finished_at IS NULL)))`
- `CONSTRAINT prc_outbound_operations_generation_check CHECK ((generation >= 1))`
- `CONSTRAINT prc_outbound_operations_operation_key_key UNIQUE (operation_key)`
- `CONSTRAINT prc_outbound_operations_pkey PRIMARY KEY (id)`
- `CONSTRAINT prc_outbound_operations_platform_id_fkey FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `CONSTRAINT prc_outbound_operations_policy_hash_check CHECK ((octet_length(policy_hash) = 32))`
- `CONSTRAINT prc_outbound_operations_provider_key_check CHECK (((provider_key IS NULL) OR (provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$'::text)))`

Indexes:
- `CREATE INDEX prc_outbound_operations_adapter_live ON public.prc_outbound_operations USING btree (adapter_health_id, adapter_health_epoch, lease_until) WHERE ((state = 'open'::text) AND (adapter_health_id IS NOT NULL))`
- `CREATE UNIQUE INDEX prc_outbound_operations_operation_key_key ON public.prc_outbound_operations USING btree (operation_key)`
- `CREATE UNIQUE INDEX prc_outbound_operations_pkey ON public.prc_outbound_operations USING btree (id)`
- `CREATE INDEX prc_outbound_operations_reap ON public.prc_outbound_operations USING btree (lease_until) WHERE (state = 'open'::text)`

#### prc_outbound_operation_controls

Owner: `Repositories/Procurement/Network`; retention: requests.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| operation_id | uuid | no | operation_id uuid NOT NULL REFERENCES prc_outbound_operations(id) → prc_outbound_operations(id) ON DELETE NO ACTION |
| control_scope_id | uuid | no | control_scope_id uuid NOT NULL REFERENCES prc_control_scopes(id) → prc_control_scopes(id) ON DELETE NO ACTION |
| control_version | bigint | no | control_version bigint NOT NULL |

Constraints:
- `PRIMARY KEY(operation_id,control_scope_id)`

Indexes:

#### prc_observations

Owner: `Repositories/Procurement/Network`; retention: requests.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| observation_id | uuid | no | observation_id uuid PRIMARY KEY |
| request_id | uuid | yes | request_id uuid NULL |
| attempt_id | uuid | yes | attempt_id uuid NULL REFERENCES prc_process_attempts(id) → prc_process_attempts(id) ON DELETE NO ACTION |
| kind | text | no | kind text NOT NULL |
| reason_code | text | no | reason_code text NOT NULL |
| input_hash | bytea | no | input_hash bytea NOT NULL CHECK(octet_length(input_hash)=32) |
| generation | bigint | no | generation bigint NOT NULL CHECK(generation>=0) |
| epochs | jsonb | no | epochs jsonb NOT NULL |
| epochs_schema_version | smallint | no | epochs_schema_version smallint NOT NULL |
| stale | boolean | no | stale boolean NOT NULL DEFAULT false |
| details | jsonb | yes | details jsonb NULL |
| details_schema_version | smallint | yes | details_schema_version smallint NULL |
| occurred_at | timestamptz | no | occurred_at timestamptz NOT NULL |

Constraints:
- `CHECK (epochs_schema_version > 0)`
- `CHECK (details_schema_version > 0)`
- `CHECK ((details IS NULL) = (details_schema_version IS NULL))`

Indexes:
- `CREATE INDEX prc_observations_attempt_idx ON public.prc_observations USING btree (attempt_id)`
- `CREATE INDEX prc_observations_occurred_idx ON public.prc_observations USING btree (occurred_at)`

#### prc_observation_applications

Owner: `Repositories/Procurement/Network`; retention: requests.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| observation_id | uuid | no | observation_id uuid NOT NULL REFERENCES prc_observations(observation_id) → prc_observations(observation_id) ON DELETE NO ACTION |
| projection_key | text | no | projection_key text NOT NULL |
| reducer_version | bigint | no | reducer_version bigint NOT NULL CHECK(reducer_version>=1) |
| applied_at | timestamptz | no | applied_at timestamptz NOT NULL |

Constraints:
- `PRIMARY KEY(observation_id,projection_key)`

Indexes:

#### prc_process_projection_states

Owner: `Repositories/Procurement/Process`; retention: projection.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| projector_key | text | no | projector_key text PRIMARY KEY |
| mode | text | no | mode text NOT NULL |
| active_generation | bigint | no | active_generation bigint NOT NULL CHECK(active_generation>0) |
| catalog_hash | bytea | no | catalog_hash bytea NOT NULL CHECK(octet_length(catalog_hash)=32) |
| history_complete | boolean | no | history_complete boolean NOT NULL DEFAULT true |
| history_pruned_at | timestamptz | yes | history_pruned_at timestamptz NULL |
| maintenance_token | uuid | yes | maintenance_token uuid NULL |
| maintenance_started_at | timestamptz | yes | maintenance_started_at timestamptz NULL |
| rebuilt_at | timestamptz | yes | rebuilt_at timestamptz NULL |

Constraints:
- `CHECK((mode='maintenance')=(maintenance_token IS NOT NULL))`
- `CHECK((mode='maintenance')=(maintenance_started_at IS NOT NULL))`
- `CHECK(history_complete=(history_pruned_at IS NULL))`

Indexes:

#### prc_process_metric_totals

Owner: `Repositories/Procurement/Process`; retention: projection.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| projector_key | text | no | projector_key text NOT NULL REFERENCES prc_process_projection_states(projector_key) → prc_process_projection_states(projector_key) ON DELETE NO ACTION |
| generation | bigint | no | generation bigint NOT NULL CHECK(generation>0) |
| metric_key | text | no | metric_key text NOT NULL |
| dimension_key | text | no | dimension_key text NOT NULL |
| value | bigint | no | value bigint NOT NULL CHECK(value>=0) |
| updated_at | timestamptz | no | updated_at timestamptz NOT NULL |

Constraints:
- `PRIMARY KEY(projector_key,generation,metric_key,dimension_key)`

Indexes:

#### prc_process_projection_receipts

Owner: `Repositories/Procurement/Process`; retention: projection.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| projector_key | text | no | projector_key text NOT NULL REFERENCES prc_process_projection_states(projector_key) → prc_process_projection_states(projector_key) ON DELETE NO ACTION |
| event_occurred_at | timestamptz | no | event_occurred_at timestamptz NOT NULL |
| event_id | uuid | no | event_id uuid NOT NULL |
| applied_generation | bigint | no | applied_generation bigint NOT NULL DEFAULT 1 |
| applied_at | timestamptz | no | applied_at timestamptz NOT NULL |

Constraints:
- `PRIMARY KEY (projector_key, event_occurred_at, event_id)`
- `CONSTRAINT prc_process_projection_receipts_applied_generation_check CHECK (applied_generation > 0)`

Indexes:
- `CREATE INDEX prc_process_projection_receipts_event_idx ON prc_process_projection_receipts (event_occurred_at, event_id)`

#### prc_source_targets

Owner: `Repositories/Procurement/Network`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| platform_id | bigint | yes | platform_id bigint NULL REFERENCES prc_platforms(id) → prc_platforms(id) ON DELETE NO ACTION |
| provider_key | text | yes | provider_key text NULL CHECK(provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$') |
| target_key | text | no | target_key text NOT NULL |
| canonical_origin | text | no | canonical_origin text NOT NULL |
| capability | text | no | capability text NOT NULL |
| endpoint_policy | jsonb | no | endpoint_policy jsonb NOT NULL |
| endpoint_policy_schema_version | smallint | no | endpoint_policy_schema_version smallint NOT NULL |
| policy_version | bigint | no | policy_version bigint NOT NULL CHECK(policy_version>=1) |
| retired_at | timestamptz | yes | retired_at timestamptz NULL |

Constraints:
- `CONSTRAINT prc_source_targets_check CHECK ((((platform_id IS NOT NULL) AND (provider_key IS NULL)) OR ((platform_id IS NULL) AND (provider_key IS NOT NULL) AND (provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$'::text))))`
- `CONSTRAINT prc_source_targets_endpoint_policy_schema_version_check CHECK ((endpoint_policy_schema_version > 0))`
- `CONSTRAINT prc_source_targets_pkey PRIMARY KEY (id)`
- `CONSTRAINT prc_source_targets_platform_id_fkey FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `CONSTRAINT prc_source_targets_platform_id_target_key_key UNIQUE (platform_id, target_key)`
- `CONSTRAINT prc_source_targets_policy_version_check CHECK ((policy_version >= 1))`
- `CONSTRAINT prc_source_targets_provider_key_target_key_key UNIQUE (provider_key, target_key)`

Indexes:
- `CREATE UNIQUE INDEX prc_source_targets_pkey ON public.prc_source_targets USING btree (id)`
- `CREATE UNIQUE INDEX prc_source_targets_platform_id_target_key_key ON public.prc_source_targets USING btree (platform_id, target_key)`
- `CREATE UNIQUE INDEX prc_source_targets_provider_key_target_key_key ON public.prc_source_targets USING btree (provider_key, target_key)`

#### prc_adapter_health

Owner: `Repositories/Procurement/Network`; retention: authority.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| platform_id | bigint | no | platform_id bigint NOT NULL REFERENCES prc_platforms(id) → prc_platforms(id) ON DELETE NO ACTION |
| capability | text | no | capability text NOT NULL |
| adapter_version | text | no | adapter_version text NOT NULL |
| contract_version | text | no | contract_version text NOT NULL |
| state | text | no | state text NOT NULL |
| health_epoch | bigint | no | health_epoch bigint NOT NULL CHECK(health_epoch>=1) |
| state_version | bigint | no | state_version bigint NOT NULL CHECK(state_version>=1) |
| reason_code | text | yes | reason_code text NULL |
| last_success_at | timestamptz | yes | last_success_at timestamptz NULL |
| last_failure_at | timestamptz | yes | last_failure_at timestamptz NULL |
| open_until | timestamptz | yes | open_until timestamptz NULL |
| probe_token | uuid | yes | probe_token uuid NULL |
| probe_until | timestamptz | yes | probe_until timestamptz NULL |
| stable_since | timestamptz | yes | stable_since timestamptz NULL |
| recent_openings | bigint | no | recent_openings bigint NOT NULL CHECK(recent_openings>=0) |

Constraints:
- `UNIQUE(platform_id,capability,adapter_version,contract_version)`

Indexes:

#### prc_detail_snapshots

Owner: `Repositories/Procurement/Crawler`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| procurement_id | bigint | no | procurement_id bigint NOT NULL REFERENCES prc_procurements(id) → prc_procurements(id) ON DELETE NO ACTION |
| input_revision | bigint | no | input_revision bigint NOT NULL CHECK(input_revision>=1) |
| part_key | text | no | part_key text NOT NULL |
| completeness | text | no | completeness text NOT NULL |
| result_ref | jsonb | no | result_ref jsonb NOT NULL |
| result_ref_schema_version | smallint | no | result_ref_schema_version smallint NOT NULL |
| source_version | text | yes | source_version text NULL |
| created_at | timestamptz | no | created_at timestamptz NOT NULL |
| payload_hash | bytea | yes | payload_hash bytea NULL CHECK (payload_hash IS NULL OR octet_length(payload_hash) = 32) |

Constraints:
- `UNIQUE(procurement_id,input_revision,part_key)`
- `CHECK (result_ref_schema_version = 1)`
- `CHECK (char_length(part_key) BETWEEN 1 AND 160)`
- `CHECK (jsonb_typeof(result_ref) = 'object')`
- `CHECK (payload_hash IS NULL OR octet_length(payload_hash) = 32)`

Indexes:
- `CREATE INDEX prc_detail_snapshots_published_idx ON public.prc_detail_snapshots USING btree (procurement_id, created_at DESC) WHERE ((completeness = 'complete'::text) AND (part_key ~~ '%:published'::text))`

#### prc_status_refreshes

Owner: `Repositories/Procurement/Crawler`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| procurement_id | bigint | no | procurement_id bigint NOT NULL REFERENCES prc_procurements(id) → prc_procurements(id) ON DELETE NO ACTION |
| intent_id | uuid | no | intent_id uuid NOT NULL REFERENCES prc_operation_intents(id) → prc_operation_intents(id) ON DELETE NO ACTION |
| cycle_seq | bigint | no | cycle_seq bigint NOT NULL CHECK(cycle_seq>=1) |
| next_due_at | timestamptz | no | next_due_at timestamptz NOT NULL |
| source_version | text | yes | source_version text NULL |
| observed_at | timestamptz | yes | observed_at timestamptz NULL |

Constraints:
- `UNIQUE(procurement_id,cycle_seq)`
- `UNIQUE(intent_id)`

Indexes:
- `CREATE INDEX prc_status_refreshes_next_due_idx ON public.prc_status_refreshes USING btree (next_due_at)`

#### prc_procurement_documents

Owner: `Repositories/Procurement/Document`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| procurement_id | bigint | no | procurement_id bigint NOT NULL REFERENCES prc_procurements(id) → prc_procurements(id) ON DELETE NO ACTION |
| document_id | bigint | no | document_id bigint NOT NULL REFERENCES prc_documents(id) → prc_documents(id) ON DELETE NO ACTION |
| observed_at | timestamptz | no | observed_at timestamptz NOT NULL |
| removed_at | timestamptz | yes | removed_at timestamptz NULL |

Constraints:
- `PRIMARY KEY(procurement_id,document_id)`

Indexes:

#### prc_storage_domains

Owner: `Repositories/Procurement/Document`; retention: artifacts.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| domain_key | text | no | domain_key text NOT NULL UNIQUE |
| capacity_bytes | bigint | no | capacity_bytes bigint NOT NULL CHECK(capacity_bytes>0) |
| high_watermark_bytes | bigint | no | high_watermark_bytes bigint NOT NULL CHECK(high_watermark_bytes>0 AND high_watermark_bytes<=capacity_bytes) |
| accounted_durable_bytes | bigint | no | accounted_durable_bytes bigint NOT NULL CHECK(accounted_durable_bytes>=0) |
| policy_version | bigint | no | policy_version bigint NOT NULL CHECK(policy_version>=1) |

Constraints:

Indexes:

#### prc_storage_reservations

Owner: `Repositories/Procurement/Document`; retention: artifacts.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| domain_id | uuid | no | domain_id uuid NOT NULL REFERENCES prc_storage_domains(id) → prc_storage_domains(id) ON DELETE NO ACTION |
| work_id | uuid | yes | work_id uuid NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| attempt_id | uuid | yes | attempt_id uuid NULL REFERENCES prc_process_attempts(id) → prc_process_attempts(id) ON DELETE NO ACTION |
| operation_id | uuid | yes | operation_id uuid NULL REFERENCES prc_outbound_operations(id) → prc_outbound_operations(id) ON DELETE NO ACTION |
| upload_intent_id | uuid | no | upload_intent_id uuid NOT NULL |
| owner_token | uuid | no | owner_token uuid NOT NULL |
| generation | bigint | no | generation bigint NOT NULL CHECK(generation>=1) |
| byte_upper_bound | bigint | no | byte_upper_bound bigint NOT NULL CHECK(byte_upper_bound>=0) |
| phase | text | no | phase text NOT NULL |
| status | text | no | status text NOT NULL |
| cleanup_verified_at | timestamptz | yes | cleanup_verified_at timestamptz NULL |
| repair_attempt_id | uuid | yes | repair_attempt_id uuid NULL REFERENCES prc_process_attempts(id) → prc_process_attempts(id) ON DELETE NO ACTION |
| repair_claimed_at | timestamptz | yes | repair_claimed_at timestamptz NULL |
| disk | text | no | disk text NOT NULL |
| object_key | text | no | object_key text NOT NULL |
| created_at | timestamptz | no | created_at timestamptz NOT NULL |
| repair_deletion_generation | bigint | yes | repair_deletion_generation bigint NULL |
| repair_restore_work_id | uuid | yes | repair_restore_work_id uuid NULL REFERENCES prc_process_work(id) → prc_process_work(id) ON DELETE NO ACTION |
| repair_restore_generation | bigint | yes | repair_restore_generation bigint NULL |

Constraints:
- `CONSTRAINT prc_storage_reservations_owner_check CHECK ((work_id IS NULL)=(attempt_id IS NULL) AND NOT(work_id IS NOT NULL AND operation_id IS NOT NULL))`
- `CONSTRAINT prc_storage_reservations_cleanup_check CHECK ((status='cleaned')=(cleanup_verified_at IS NOT NULL))`
- `CONSTRAINT prc_storage_reservations_attempt_work_fk FOREIGN KEY(attempt_id,work_id) REFERENCES prc_process_attempts(id,work_id)`
- `CHECK (repair_deletion_generation >= 0)`
- `CONSTRAINT prc_storage_reservations_restore_owner CHECK ((repair_restore_work_id IS NULL AND repair_restore_generation IS NULL) OR (repair_restore_work_id IS NOT NULL AND repair_restore_generation IS NOT NULL AND repair_restore_generation >= 0 AND status='writing' AND repair_deletion_generation IS NOT NULL))`

Indexes:
- `CREATE INDEX prc_storage_reservations_active_idx ON prc_storage_reservations(domain_id) WHERE status IN ('reserved','writing','staged','cleaning')`

#### prc_document_blobs

Owner: `Repositories/Procurement/Document`; retention: artifacts.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| storage_domain_id | uuid | no | storage_domain_id uuid NOT NULL REFERENCES prc_storage_domains(id) → prc_storage_domains(id) ON DELETE NO ACTION |
| content_hash | bytea | no | content_hash bytea NOT NULL CHECK(octet_length(content_hash)=32) |
| disk | text | no | disk text NOT NULL |
| object_key | text | no | object_key text NOT NULL |
| size_bytes | bigint | no | size_bytes bigint NOT NULL CHECK(size_bytes>=0) |
| verified_at | timestamptz | no | verified_at timestamptz NOT NULL |
| deletion_generation | bigint | no | deletion_generation bigint NOT NULL DEFAULT 0 CHECK(deletion_generation>=0) |
| deletion_marked_at | timestamptz | yes | deletion_marked_at timestamptz NULL |
| evicted_at | timestamptz | yes | evicted_at timestamptz NULL |

Constraints:
- `UNIQUE(storage_domain_id,content_hash)`
- `UNIQUE(disk,object_key)`
- `CONSTRAINT prc_document_blobs_eviction_mark CHECK (evicted_at IS NULL OR deletion_marked_at IS NOT NULL)`

Indexes:

#### prc_analysis_runs

Owner: `Repositories/Procurement/Ai`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| document_version_id | bigint | no | document_version_id bigint NOT NULL REFERENCES prc_document_versions(id) → prc_document_versions(id) ON DELETE NO ACTION |
| representation_id | bigint | no | representation_id bigint NOT NULL REFERENCES prc_document_representations(id) → prc_document_representations(id) ON DELETE NO ACTION |
| representation_hash | bytea | no | representation_hash bytea NOT NULL CHECK(octet_length(representation_hash)=32) |
| recipe_schema_version | smallint | no | recipe_schema_version smallint NOT NULL |
| recipe_hash | bytea | no | recipe_hash bytea NOT NULL CHECK(octet_length(recipe_hash)=32) → prc_analysis_recipes(recipe_hash) ON DELETE NO ACTION |
| generation | bigint | no | generation bigint NOT NULL CHECK(generation>=1) |
| expected_document_head_generation | bigint | no | expected_document_head_generation bigint NOT NULL CHECK(expected_document_head_generation>=1) |
| expected_analysis_generation | bigint | no | expected_analysis_generation bigint NOT NULL CHECK(expected_analysis_generation>=1) |
| requested_reason | text | no | requested_reason text NOT NULL |
| supersedes_run_id | uuid | yes | supersedes_run_id uuid NULL REFERENCES prc_analysis_runs(id) → prc_analysis_runs(id) ON DELETE NO ACTION |
| publication_status | text | no | publication_status text NOT NULL |
| run_role | text | no | run_role text NOT NULL DEFAULT 'default' |
| input_mode | text | no | input_mode text NOT NULL DEFAULT 'windowed_structured' |
| basis_run_id | uuid | yes | basis_run_id uuid NULL REFERENCES prc_analysis_runs(id) → prc_analysis_runs(id) ON DELETE NO ACTION |
| reused_from_run_id | uuid | yes | reused_from_run_id uuid NULL REFERENCES prc_analysis_runs(id) → prc_analysis_runs(id) ON DELETE NO ACTION |
| complexity_tier | text | yes | complexity_tier text NULL |
| analysis_track | text | yes | analysis_track text NULL |
| screening_result | jsonb | yes | screening_result jsonb NULL |
| screening_result_schema_version | smallint | yes | screening_result_schema_version smallint NULL |
| screening_disposition | text | yes | screening_disposition text NULL |
| declared_coverage | jsonb | yes | declared_coverage jsonb NULL |
| declared_coverage_schema_version | smallint | yes | declared_coverage_schema_version smallint NULL |
| publication_digest | bytea | yes | publication_digest bytea NULL |

Constraints:
- `CONSTRAINT prc_analysis_runs_coverage_pair CHECK (((declared_coverage IS NULL) = (declared_coverage_schema_version IS NULL)))`
- `CONSTRAINT prc_analysis_runs_coverage_schema CHECK (((declared_coverage_schema_version IS NULL) OR (declared_coverage_schema_version >= 1)))`
- `CONSTRAINT prc_analysis_runs_coverage_source CHECK (((declared_coverage_schema_version <> ALL (ARRAY[2, 3])) OR ((NOT (jsonb_typeof((declared_coverage -> 'source'::text)) IS DISTINCT FROM 'object'::text)) AND ((NOT (jsonb_typeof((declared_coverage -> 'estimates'::text)) IS DISTINCT FROM 'null'::text)) OR (NOT (jsonb_typeof((declared_coverage -> 'estimates'::text)) IS DISTINCT FROM 'array'::text))) AND ((declared_coverage_schema_version <> 3) OR ((NOT (jsonb_typeof((declared_coverage #> '{source,position_manifest}'::text[])) IS DISTINCT FROM 'object'::text)) AND (COALESCE((declared_coverage #>> '{source,position_manifest_sha256}'::text[]), ''::text) ~ '^[0-9a-f]{64}$'::text))))))`
- `CONSTRAINT prc_analysis_runs_document_version_id_fkey FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `CONSTRAINT prc_analysis_runs_expected_analysis_generation_check CHECK ((expected_analysis_generation >= 1))`
- `CONSTRAINT prc_analysis_runs_expected_document_head_generation_check CHECK ((expected_document_head_generation >= 1))`
- `CONSTRAINT prc_analysis_runs_generation_check CHECK ((generation >= 1))`
- `CONSTRAINT prc_analysis_runs_id_recipe_unique UNIQUE (id, recipe_hash)`
- `CONSTRAINT prc_analysis_runs_pkey PRIMARY KEY (id)`
- `CONSTRAINT prc_analysis_runs_publication_digest_check CHECK (((publication_digest IS NULL) OR (octet_length(publication_digest) = 32)))`
- `CONSTRAINT prc_analysis_runs_publication_pair CHECK (((publication_status = 'published'::text) = (publication_digest IS NOT NULL)))`
- `CONSTRAINT prc_analysis_runs_recipe_hash_check CHECK ((octet_length(recipe_hash) = 32))`
- `CONSTRAINT prc_analysis_runs_recipe_schema_version_check CHECK ((recipe_schema_version > 0))`
- `CONSTRAINT prc_analysis_runs_representation_hash_check CHECK ((octet_length(representation_hash) = 32))`
- `CONSTRAINT prc_analysis_runs_representation_id_fkey FOREIGN KEY (representation_id) REFERENCES prc_document_representations(id)`
- `CONSTRAINT prc_analysis_runs_representation_identity_fk FOREIGN KEY (representation_id, document_version_id, representation_hash) REFERENCES prc_document_representations(id, document_version_id, content_hash)`
- `CONSTRAINT prc_analysis_runs_screening_disposition_pair CHECK (((screening_result IS NULL) = (screening_disposition IS NULL)))`
- `CONSTRAINT prc_analysis_runs_screening_schema_check CHECK (((screening_result_schema_version IS NULL) OR (screening_result_schema_version >= 1)))`
- `CONSTRAINT prc_analysis_runs_screening_schema_pair CHECK (((screening_result IS NULL) = (screening_result_schema_version IS NULL)))`
- `CONSTRAINT prc_analysis_runs_supersedes_run_id_fkey FOREIGN KEY (supersedes_run_id) REFERENCES prc_analysis_runs(id)`
- `CONSTRAINT prc_analysis_runs_version_identity_unique UNIQUE (id, document_version_id)`
- `CONSTRAINT prc_analysis_runs_basis_run_id_fkey FOREIGN KEY (basis_run_id) REFERENCES prc_analysis_runs(id)`
- `CONSTRAINT prc_analysis_runs_recipe_hash_fkey FOREIGN KEY (recipe_hash) REFERENCES prc_analysis_recipes(recipe_hash)`

Indexes:
- `CREATE INDEX prc_analysis_runs_document_version_idx ON public.prc_analysis_runs USING btree (document_version_id)`
- `CREATE INDEX prc_analysis_runs_basis_idx ON public.prc_analysis_runs USING btree (basis_run_id) WHERE (basis_run_id IS NOT NULL)`
- `CREATE INDEX prc_analysis_runs_version_role_idx ON public.prc_analysis_runs USING btree (document_version_id, run_role, publication_status)`
- `CREATE INDEX prc_analysis_runs_reuse_idx ON public.prc_analysis_runs USING btree (recipe_hash, representation_hash, publication_status) WHERE ((publication_status = 'published'::text) OR (screening_disposition = ANY (ARRAY['ignore'::text, 'retain'::text])))`

#### prc_analysis_windows

Owner: `Repositories/Procurement/Ai`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| run_id | uuid | no | run_id uuid NOT NULL REFERENCES prc_analysis_runs(id) → prc_analysis_runs(id) ON DELETE NO ACTION |
| window_key | text | no | window_key text NOT NULL |
| input_hash | bytea | no | input_hash bytea NOT NULL CHECK(octet_length(input_hash)=32) |
| input_range | jsonb | no | input_range jsonb NOT NULL |
| input_range_schema_version | smallint | no | input_range_schema_version smallint NOT NULL |
| expected_coverage | jsonb | no | expected_coverage jsonb NOT NULL |
| expected_coverage_schema_version | smallint | no | expected_coverage_schema_version smallint NOT NULL |
| state | text | no | state text NOT NULL |
| checkpoint_version | bigint | no | checkpoint_version bigint NOT NULL CHECK(checkpoint_version>=0) |

Constraints:
- `UNIQUE(run_id,window_key)`
- `CHECK (input_range_schema_version > 0)`
- `CHECK (expected_coverage_schema_version > 0)`

Indexes:

#### prc_analysis_chunks

Owner: `Repositories/Procurement/Ai`; retention: business.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| run_id | uuid | no | run_id uuid NOT NULL REFERENCES prc_analysis_runs(id) → prc_analysis_runs(id) ON DELETE NO ACTION |
| window_id | uuid | no | window_id uuid NOT NULL REFERENCES prc_analysis_windows(id) → prc_analysis_windows(id) ON DELETE NO ACTION |
| window_key | text | no | window_key text NOT NULL |
| recipe_hash | bytea | no | recipe_hash bytea NOT NULL CHECK(octet_length(recipe_hash)=32) |
| subrange_key | bytea | no | subrange_key bytea NOT NULL CHECK(octet_length(subrange_key)=32) |
| output_ordinal | bigint | no | output_ordinal bigint NOT NULL CHECK(output_ordinal>=0) |
| output_ref | jsonb | no | output_ref jsonb NOT NULL |
| output_ref_schema_version | smallint | no | output_ref_schema_version smallint NOT NULL |
| output_hash | bytea | no | output_hash bytea NOT NULL CHECK(octet_length(output_hash)=32) |
| canonical_rows | jsonb | no | canonical_rows jsonb NOT NULL |
| canonical_rows_schema_version | smallint | no | canonical_rows_schema_version smallint NOT NULL |
| provenance | jsonb | no | provenance jsonb NOT NULL |
| provenance_schema_version | smallint | no | provenance_schema_version smallint NOT NULL |
| completed_at | timestamptz | no | completed_at timestamptz NOT NULL |

Constraints:
- `UNIQUE(run_id,window_key,recipe_hash,subrange_key,output_ordinal)`
- `CHECK (output_ref_schema_version > 0)`
- `CHECK (canonical_rows_schema_version > 0)`
- `CHECK (provenance_schema_version > 0)`

Indexes:

#### llm_provider_requests

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| logical_request_id | uuid | no | logical_request_id uuid NOT NULL |
| logical_key | bytea | no | logical_key bytea NOT NULL |
| recipe_hash | bytea | no | recipe_hash bytea NOT NULL |
| input_hash | bytea | no | input_hash bytea NOT NULL |
| purpose | text | no | purpose text NOT NULL |
| semantic_reask_ordinal | bigint | no | semantic_reask_ordinal bigint NOT NULL |
| replay_intent_id | uuid | no | replay_intent_id uuid NOT NULL |
| replay_of | uuid | yes | replay_of uuid → llm_provider_requests(logical_request_id) ON DELETE NO ACTION |
| command_id | uuid | yes | command_id uuid |
| replay_actor | text | yes | replay_actor text |
| replay_reason | text | yes | replay_reason text |
| state | text | no | state text NOT NULL |
| request_epoch | bigint | no | request_epoch bigint NOT NULL |
| idempotency_key | text | yes | idempotency_key text |
| consumer_correlation_id | text | no | consumer_correlation_id text NOT NULL |
| reservation_amount | numeric(24,8) | no | reservation_amount numeric(24,8) DEFAULT 0 NOT NULL |
| context_json | jsonb | no | context_json jsonb NOT NULL |
| context_schema_version | smallint | no | context_schema_version smallint NOT NULL |
| max_physical_attempts | bigint | no | max_physical_attempts bigint NOT NULL |

Constraints:
- `CONSTRAINT llm_provider_requests_check CHECK (((replay_of IS NULL) = (command_id IS NULL)))`
- `CONSTRAINT llm_provider_requests_check1 CHECK (((command_id IS NULL) = (replay_actor IS NULL)))`
- `CONSTRAINT llm_provider_requests_check2 CHECK (((command_id IS NULL) = (replay_reason IS NULL)))`
- `CONSTRAINT llm_provider_requests_command_id_key UNIQUE (command_id)`
- `CONSTRAINT llm_provider_requests_context_schema_version_check CHECK ((context_schema_version = 1))`
- `CONSTRAINT llm_provider_requests_input_hash_check CHECK ((octet_length(input_hash) = 32))`
- `CONSTRAINT llm_provider_requests_logical_key_check CHECK ((octet_length(logical_key) = 32))`
- `CONSTRAINT llm_provider_requests_logical_key_key UNIQUE (logical_key)`
- `CONSTRAINT llm_provider_requests_max_physical_attempts_check CHECK (((max_physical_attempts >= 1) AND (max_physical_attempts <= 10)))`
- `CONSTRAINT llm_provider_requests_pkey PRIMARY KEY (logical_request_id)`
- `CONSTRAINT llm_provider_requests_recipe_hash_check CHECK ((octet_length(recipe_hash) = 32))`
- `CONSTRAINT llm_provider_requests_replay_of_fkey FOREIGN KEY (replay_of) REFERENCES llm_provider_requests(logical_request_id)`
- `CONSTRAINT llm_provider_requests_request_epoch_check CHECK ((request_epoch >= 1))`
- `CONSTRAINT llm_provider_requests_reservation_amount_check CHECK ((reservation_amount >= (0)::numeric))`
- `CONSTRAINT llm_provider_requests_semantic_reask_ordinal_check CHECK (((semantic_reask_ordinal >= 0) AND (semantic_reask_ordinal <= 5)))`

Indexes:
- `CREATE UNIQUE INDEX llm_provider_requests_command_id_key ON public.llm_provider_requests USING btree (command_id)`
- `CREATE UNIQUE INDEX llm_provider_requests_logical_key_key ON public.llm_provider_requests USING btree (logical_key)`
- `CREATE UNIQUE INDEX llm_provider_requests_pkey ON public.llm_provider_requests USING btree (logical_request_id)`
- `CREATE INDEX llm_provider_requests_unknown_state_idx ON public.llm_provider_requests USING btree (logical_request_id) WHERE (state = ANY (ARRAY['unknown'::text, 'abandoned_unknown'::text]))`

#### llm_budget_periods

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid NOT NULL |
| account_id | text | no | account_id text NOT NULL |
| currency | text | no | currency text NOT NULL |
| period_start | timestamptz | no | period_start timestamptz NOT NULL |
| period_end | timestamptz | no | period_end timestamptz NOT NULL |
| cap | numeric(24,8) | no | cap numeric(24,8) NOT NULL |
| spent | numeric(24,8) | no | spent numeric(24,8) DEFAULT 0 NOT NULL |
| reserved | numeric(24,8) | no | reserved numeric(24,8) DEFAULT 0 NOT NULL |

Constraints:
- `CONSTRAINT llm_budget_periods_account_id_currency_fkey FOREIGN KEY (account_id, currency) REFERENCES llm_budget_accounts(account_id, currency)`
- `CONSTRAINT llm_budget_periods_acct_cur_win_uq UNIQUE (account_id, currency, period_start, period_end)`
- `CONSTRAINT llm_budget_periods_cap_check CHECK ((cap >= (0)::numeric))`
- `CONSTRAINT llm_budget_periods_check CHECK ((period_end > period_start))`
- `CONSTRAINT llm_budget_periods_check1 CHECK (((spent + reserved) <= cap))`
- `CONSTRAINT llm_budget_periods_pkey PRIMARY KEY (id)`
- `CONSTRAINT llm_budget_periods_reserved_check CHECK ((reserved >= (0)::numeric))`
- `CONSTRAINT llm_budget_periods_spent_check CHECK ((spent >= (0)::numeric))`

Indexes:
- `CREATE UNIQUE INDEX llm_budget_periods_acct_cur_win_uq ON public.llm_budget_periods USING btree (account_id, currency, period_start, period_end)`
- `CREATE UNIQUE INDEX llm_budget_periods_pkey ON public.llm_budget_periods USING btree (id)`

#### llm_budget_reservations

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid NOT NULL |
| operation_id | uuid | no | operation_id uuid NOT NULL → llm_provider_calls(physical_call_id) ON DELETE NO ACTION |
| period_id | uuid | no | period_id uuid NOT NULL → llm_budget_periods(id) ON DELETE NO ACTION |
| upper_bound | numeric(24,8) | no | upper_bound numeric(24,8) NOT NULL |
| state | text | no | state text NOT NULL |
| settled_amount | numeric(24,8) | yes | settled_amount numeric(24,8) |
| pricing_snapshot | jsonb | no | pricing_snapshot jsonb NOT NULL |
| pricing_snapshot_schema_version | smallint | no | pricing_snapshot_schema_version smallint NOT NULL |

Constraints:
- `CONSTRAINT llm_budget_reservations_check CHECK (((state = 'settled'::text) = (settled_amount IS NOT NULL)))`
- `CONSTRAINT llm_budget_reservations_check1 CHECK (((settled_amount >= (0)::numeric) AND (settled_amount <= upper_bound)))`
- `CONSTRAINT llm_budget_reservations_id_operation_id_key UNIQUE (id, operation_id)`
- `CONSTRAINT llm_budget_reservations_operation_id_fkey FOREIGN KEY (operation_id) REFERENCES llm_provider_calls(physical_call_id)`
- `CONSTRAINT llm_budget_reservations_operation_id_key UNIQUE (operation_id)`
- `CONSTRAINT llm_budget_reservations_period_id_fkey FOREIGN KEY (period_id) REFERENCES llm_budget_periods(id)`
- `CONSTRAINT llm_budget_reservations_pkey PRIMARY KEY (id)`
- `CONSTRAINT llm_budget_res_pricing_ver_check CHECK ((pricing_snapshot_schema_version >= 1))`
- `CONSTRAINT llm_budget_reservations_upper_bound_check CHECK ((upper_bound >= (0)::numeric))`

Indexes:
- `CREATE UNIQUE INDEX llm_budget_reservations_id_operation_id_key ON public.llm_budget_reservations USING btree (id, operation_id)`
- `CREATE UNIQUE INDEX llm_budget_reservations_operation_id_key ON public.llm_budget_reservations USING btree (operation_id)`
- `CREATE INDEX llm_budget_reservations_period_state_idx ON public.llm_budget_reservations USING btree (period_id, state)`
- `CREATE UNIQUE INDEX llm_budget_reservations_pkey ON public.llm_budget_reservations USING btree (id)`

#### llm_provider_calls

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| physical_call_id | uuid | no | physical_call_id uuid NOT NULL |
| logical_request_id | uuid | no | logical_request_id uuid NOT NULL → llm_provider_requests(logical_request_id) ON DELETE NO ACTION |
| ordinal | bigint | no | ordinal bigint NOT NULL |
| provider_id | bigint | no | provider_id bigint NOT NULL → llm_providers(id) ON DELETE NO ACTION |
| account_id | text | no | account_id text NOT NULL |
| api_surface | text | no | api_surface text NOT NULL |
| model | text | no | model text NOT NULL |
| resolved_model_version | text | yes | resolved_model_version text |
| request_epoch | bigint | no | request_epoch bigint NOT NULL |
| owner_attempt_id | uuid | no | owner_attempt_id uuid NOT NULL |
| owner_work_generation | bigint | no | owner_work_generation bigint NOT NULL |
| send_authorization_token | uuid | no | send_authorization_token uuid NOT NULL |
| send_claimed_at | timestamptz | yes | send_claimed_at timestamptz |
| sent_at | timestamptz | yes | sent_at timestamptz |
| response_at | timestamptz | yes | response_at timestamptz |
| wire_fingerprint | bytea | yes | wire_fingerprint bytea CHECK(octet_length(wire_fingerprint)=32) |
| http_status | smallint | yes | http_status smallint |
| finish_reason | text | yes | finish_reason text |
| usage_status | text | no | usage_status text NOT NULL |
| usage | jsonb | yes | usage jsonb |
| usage_schema_version | smallint | yes | usage_schema_version smallint |
| cost_estimate | numeric(24,8) | no | cost_estimate numeric(24,8) NOT NULL |
| cost_actual | numeric(24,8) | yes | cost_actual numeric(24,8) |
| receipt_id | uuid | yes | receipt_id uuid |
| receipt_state | text | no | receipt_state text NOT NULL |
| receipt_upload_key | text | no | receipt_upload_key text NOT NULL |
| receipt_disk | text | yes | receipt_disk text |
| receipt_key | text | yes | receipt_key text |
| receipt_hash | bytea | yes | receipt_hash bytea |
| receipt_schema_version | smallint | yes | receipt_schema_version smallint |
| reservation_id | uuid | no | reservation_id uuid NOT NULL → llm_budget_reservations(id) ON DELETE NO ACTION |
| outcome | text | yes | outcome text |
| charge_evidence | text | yes | charge_evidence text |
| failure_code | text | yes | failure_code text |
| timeout_phase | text | yes | timeout_phase text |

Constraints:
- `CONSTRAINT llm_provider_calls_check CHECK (((usage IS NULL) = (usage_schema_version IS NULL)))`
- `CONSTRAINT llm_provider_calls_check1 CHECK (((receipt_key IS NULL) = (receipt_hash IS NULL)))`
- `CONSTRAINT llm_provider_calls_check2 CHECK (((receipt_key IS NULL) = (receipt_schema_version IS NULL)))`
- `CONSTRAINT llm_provider_calls_check3 CHECK (((receipt_state = 'verified'::text) = (receipt_key IS NOT NULL)))`
- `CONSTRAINT llm_provider_calls_check4 CHECK (((receipt_state <> ALL (ARRAY['verified'::text, 'unknown'::text])) OR (send_claimed_at IS NOT NULL)))`
- `CONSTRAINT llm_provider_calls_check5 CHECK (((receipt_state <> 'not_sent'::text) OR ((send_claimed_at IS NULL) AND (cost_actual = (0)::numeric))))`
- `CONSTRAINT llm_provider_calls_check6 CHECK (((receipt_key IS NULL) OR (receipt_key = receipt_upload_key)))`
- `CONSTRAINT llm_provider_calls_cost_actual_check CHECK ((cost_actual >= (0)::numeric))`
- `CONSTRAINT llm_provider_calls_cost_estimate_check CHECK ((cost_estimate >= (0)::numeric))`
- `CONSTRAINT llm_provider_calls_http_status_check CHECK (((http_status >= 100) AND (http_status <= 599)))`
- `CONSTRAINT llm_provider_calls_logical_request_id_fkey FOREIGN KEY (logical_request_id) REFERENCES llm_provider_requests(logical_request_id)`
- `CONSTRAINT llm_provider_calls_logical_request_id_ordinal_key UNIQUE (logical_request_id, ordinal)`
- `CONSTRAINT llm_provider_calls_ordinal_check CHECK ((ordinal >= 1))`
- `CONSTRAINT llm_provider_calls_owner_work_generation_check CHECK ((owner_work_generation >= 1))`
- `CONSTRAINT llm_provider_calls_physical_call_id_logical_request_id_key UNIQUE (physical_call_id, logical_request_id)`
- `CONSTRAINT llm_provider_calls_pkey PRIMARY KEY (physical_call_id)`
- `CONSTRAINT llm_provider_calls_provider_id_fkey FOREIGN KEY (provider_id) REFERENCES llm_providers(id)`
- `CONSTRAINT llm_provider_calls_receipt_hash_check CHECK ((octet_length(receipt_hash) = 32))`
- `CONSTRAINT llm_provider_calls_receipt_id_key UNIQUE (receipt_id)`
- `CONSTRAINT llm_provider_calls_receipt_schema_version_check CHECK ((receipt_schema_version = 1))`
- `CONSTRAINT llm_provider_calls_receipt_upload_key_key UNIQUE (receipt_upload_key)`
- `CONSTRAINT llm_provider_calls_request_epoch_check CHECK ((request_epoch >= 1))`
- `CONSTRAINT llm_provider_calls_reservation_fk FOREIGN KEY (reservation_id, physical_call_id) REFERENCES llm_budget_reservations(id, operation_id) DEFERRABLE INITIALLY DEFERRED`
- `CONSTRAINT llm_provider_calls_reservation_id_key UNIQUE (reservation_id)`
- `CONSTRAINT llm_provider_calls_usage_schema_version_check CHECK ((usage_schema_version > 0))`
- `CONSTRAINT llm_provider_calls_wire_fingerprint_check CHECK ((octet_length(wire_fingerprint) = 32))`

Indexes:
- `CREATE INDEX llm_provider_calls_account_idx ON public.llm_provider_calls USING btree (account_id, logical_request_id)`
- `CREATE UNIQUE INDEX llm_provider_calls_logical_request_id_ordinal_key ON public.llm_provider_calls USING btree (logical_request_id, ordinal)`
- `CREATE UNIQUE INDEX llm_provider_calls_physical_call_id_logical_request_id_key ON public.llm_provider_calls USING btree (physical_call_id, logical_request_id)`
- `CREATE UNIQUE INDEX llm_provider_calls_pkey ON public.llm_provider_calls USING btree (physical_call_id)`
- `CREATE UNIQUE INDEX llm_provider_calls_receipt_id_key ON public.llm_provider_calls USING btree (receipt_id)`
- `CREATE UNIQUE INDEX llm_provider_calls_receipt_upload_key_key ON public.llm_provider_calls USING btree (receipt_upload_key)`
- `CREATE UNIQUE INDEX llm_provider_calls_reservation_id_key ON public.llm_provider_calls USING btree (reservation_id)`
- `CREATE INDEX llm_provider_calls_send_time_idx ON public.llm_provider_calls USING btree (COALESCE(sent_at, send_claimed_at))`
- `CREATE INDEX llm_calls_failure_call_idx ON public.llm_provider_calls USING btree (failure_code, physical_call_id) WHERE (failure_code IS NOT NULL)`

#### prc_analysis_llm_requests

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid NOT NULL |
| analysis_run_id | uuid | no | analysis_run_id uuid NOT NULL → prc_analysis_runs(id) ON DELETE NO ACTION |
| work_id | uuid | no | work_id uuid NOT NULL → prc_process_work(id) ON DELETE NO ACTION |
| attempt_id | uuid | no | attempt_id uuid NOT NULL → prc_process_attempts(id) ON DELETE NO ACTION |
| logical_request_id | uuid | no | logical_request_id uuid NOT NULL → llm_provider_requests(logical_request_id) ON DELETE NO ACTION |
| physical_call_id | uuid | no | physical_call_id uuid NOT NULL → llm_provider_calls(physical_call_id) ON DELETE NO ACTION |
| expected_input_hash | bytea | no | expected_input_hash bytea NOT NULL |
| recipe_hash | bytea | no | recipe_hash bytea NOT NULL |
| recovery_active | boolean | no | recovery_active boolean DEFAULT true NOT NULL |

Constraints:
- `CONSTRAINT prc_analysis_llm_requests_analysis_run_id_fkey FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `CONSTRAINT prc_analysis_llm_requests_analysis_run_id_recipe_hash_fkey FOREIGN KEY (analysis_run_id, recipe_hash) REFERENCES prc_analysis_runs(id, recipe_hash)`
- `CONSTRAINT prc_analysis_llm_requests_attempt_id_fkey FOREIGN KEY (attempt_id) REFERENCES prc_process_attempts(id)`
- `CONSTRAINT prc_analysis_llm_requests_expected_input_hash_check CHECK ((octet_length(expected_input_hash) = 32))`
- `CONSTRAINT prc_analysis_llm_requests_logical_request_id_fkey FOREIGN KEY (logical_request_id) REFERENCES llm_provider_requests(logical_request_id)`
- `CONSTRAINT prc_analysis_llm_requests_physical_call_id_fkey FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id)`
- `CONSTRAINT prc_analysis_llm_requests_physical_call_id_key UNIQUE (physical_call_id)`
- `CONSTRAINT prc_analysis_llm_requests_physical_call_id_logical_request_fkey FOREIGN KEY (physical_call_id, logical_request_id) REFERENCES llm_provider_calls(physical_call_id, logical_request_id)`
- `CONSTRAINT prc_analysis_llm_requests_pkey PRIMARY KEY (id)`
- `CONSTRAINT prc_analysis_llm_requests_recipe_hash_check CHECK ((octet_length(recipe_hash) = 32))`
- `CONSTRAINT prc_analysis_llm_requests_work_id_fkey FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `CREATE UNIQUE INDEX prc_analysis_llm_active_work ON public.prc_analysis_llm_requests USING btree (work_id) WHERE recovery_active`
- `CREATE UNIQUE INDEX prc_analysis_llm_requests_physical_call_id_key ON public.prc_analysis_llm_requests USING btree (physical_call_id)`
- `CREATE UNIQUE INDEX prc_analysis_llm_requests_pkey ON public.prc_analysis_llm_requests USING btree (id)`
- `CREATE INDEX prc_analysis_llm_work_idx ON public.prc_analysis_llm_requests USING btree (work_id, attempt_id)`
- `CREATE INDEX prc_analysis_llm_requests_run_call_idx ON public.prc_analysis_llm_requests USING btree (analysis_run_id, physical_call_id)`

#### llm_file_assets

Owner: `Services/Llm/Cache`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| provider_id | bigint | no | provider_id bigint NOT NULL REFERENCES llm_providers(id) → llm_providers(id) ON DELETE NO ACTION |
| account_id | text | no | account_id text NOT NULL |
| api_surface | text | no | api_surface text NOT NULL |
| content_hash | bytea | no | content_hash bytea NOT NULL CHECK(octet_length(content_hash)=32) |
| mime | text | no | mime text NOT NULL |
| provider_uri | text | yes | provider_uri text NULL |
| remote_file_id | text | yes | remote_file_id text NULL |
| file_size_bytes | bigint | yes | file_size_bytes bigint NULL |
| state | text | no | state text NOT NULL |
| expires_at | timestamptz | yes | expires_at timestamptz NULL |
| creation_token | uuid | yes | creation_token uuid NULL REFERENCES llm_provider_calls(physical_call_id) → llm_provider_calls(physical_call_id) ON DELETE NO ACTION |
| creation_lease_until | timestamptz | yes | creation_lease_until timestamptz NULL |

Constraints:
- `UNIQUE(provider_id,account_id,api_surface,content_hash,mime)`

Indexes:

#### llm_context_caches

Owner: `Services/Llm/Cache`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid PRIMARY KEY |
| provider_id | bigint | no | provider_id bigint NOT NULL REFERENCES llm_providers(id) → llm_providers(id) ON DELETE NO ACTION |
| account_id | text | no | account_id text NOT NULL |
| api_surface | text | no | api_surface text NOT NULL |
| model | text | no | model text NOT NULL |
| system_hash | bytea | no | system_hash bytea NOT NULL CHECK(octet_length(system_hash)=32) |
| schema_tool_policy_hash | bytea | no | schema_tool_policy_hash bytea NOT NULL CHECK(octet_length(schema_tool_policy_hash)=32) |
| representation_hash | bytea | no | representation_hash bytea NOT NULL CHECK(octet_length(representation_hash)=32) |
| content_ordering_hash | bytea | no | content_ordering_hash bytea NOT NULL CHECK(octet_length(content_ordering_hash)=32) |
| provider_name | text | yes | provider_name text NULL |
| expires_at | timestamptz | yes | expires_at timestamptz NULL |
| creation_state | text | no | creation_state text NOT NULL |
| creation_token | uuid | yes | creation_token uuid NULL REFERENCES llm_provider_calls(physical_call_id) → llm_provider_calls(physical_call_id) ON DELETE NO ACTION |
| creation_lease_until | timestamptz | yes | creation_lease_until timestamptz NULL |
| cost | numeric(24,8) | no | cost numeric(24,8) NOT NULL CHECK(cost>=0) |

Constraints:
- `UNIQUE(provider_id,account_id,api_surface,model,system_hash,schema_tool_policy_hash,representation_hash,content_ordering_hash)`

Indexes:

#### llm_budget_accounts

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| account_id | text | no | account_id text NOT NULL |
| currency | text | no | currency text NOT NULL |
| unknown_count_threshold | bigint | no | unknown_count_threshold bigint DEFAULT 1 NOT NULL |
| hard_exposure_cap | numeric(24,8) | yes | hard_exposure_cap numeric(24,8) |
| policy_version | bigint | no | policy_version bigint DEFAULT 1 NOT NULL |
| policy_actor | text | no | policy_actor text NOT NULL |
| policy_reason | text | no | policy_reason text NOT NULL |

Constraints:
- `CONSTRAINT llm_budget_accounts_account_id_key UNIQUE (account_id)`
- `CONSTRAINT llm_budget_accounts_currency_check CHECK ((currency ~ '^[A-Z]{3}$'::text))`
- `CONSTRAINT llm_budget_accounts_hard_exposure_cap_check CHECK ((hard_exposure_cap >= (0)::numeric))`
- `CONSTRAINT llm_budget_accounts_pkey PRIMARY KEY (account_id, currency)`
- `CONSTRAINT llm_budget_accounts_policy_version_check CHECK ((policy_version >= 1))`
- `CONSTRAINT llm_budget_accounts_unknown_count_threshold_check CHECK ((unknown_count_threshold >= 1))`

Indexes:
- `CREATE UNIQUE INDEX llm_budget_accounts_account_id_key ON public.llm_budget_accounts USING btree (account_id)`
- `CREATE UNIQUE INDEX llm_budget_accounts_pkey ON public.llm_budget_accounts USING btree (account_id, currency)`

#### llm_financial_actions

Owner: `Services/Llm/Execution/RequestLedger`; retention: financial.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| id | uuid | no | id uuid NOT NULL |
| account_id | text | no | account_id text NOT NULL |
| currency | text | no | currency text NOT NULL |
| physical_call_id | uuid | yes | physical_call_id uuid |
| action | text | no | action text NOT NULL |
| actor | text | no | actor text NOT NULL |
| reason | text | no | reason text NOT NULL |
| details | jsonb | no | details jsonb NOT NULL |
| details_schema_version | smallint | no | details_schema_version smallint NOT NULL |
| occurred_at | timestamptz | no | occurred_at timestamptz DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `CONSTRAINT llm_financial_actions_account_id_currency_fkey FOREIGN KEY (account_id, currency) REFERENCES llm_budget_accounts(account_id, currency)`
- `CONSTRAINT llm_financial_actions_actor_check CHECK ((length(actor) > 0))`
- `CONSTRAINT llm_financial_actions_details_schema_version_check CHECK ((details_schema_version = 1))`
- `CONSTRAINT llm_financial_actions_physical_call_id_fkey FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id)`
- `CONSTRAINT llm_financial_actions_pkey PRIMARY KEY (id)`
- `CONSTRAINT llm_financial_actions_reason_check CHECK ((length(reason) > 0))`

Indexes:
- `CREATE UNIQUE INDEX llm_financial_actions_pkey ON public.llm_financial_actions USING btree (id)`

#### prc_process_projection_checkpoints

Owner: `Repositories/Procurement/Process`; retention: projection.

| Column | Type | Nullable | Declaration / FK installed |
| --- | --- | --- | --- |
| projector_key | text | no | projector_key text NOT NULL REFERENCES prc_process_projection_states(projector_key) → prc_process_projection_states(projector_key) ON DELETE NO ACTION |
| checkpoint_generation | bigint | no | checkpoint_generation bigint NOT NULL CHECK (checkpoint_generation > 0) |
| covered_until | timestamptz | no | covered_until timestamptz NOT NULL |
| totals_json | jsonb | no | totals_json jsonb NOT NULL |
| event_count | bigint | no | event_count bigint NOT NULL CHECK (event_count >= 0) |
| digest | text | no | digest text NOT NULL |
| created_at | timestamptz | no | created_at timestamptz NOT NULL DEFAULT clock_timestamp() |

Constraints:
- `CONSTRAINT prc_process_projection_checkpoints_pkey PRIMARY KEY (projector_key, checkpoint_generation)`
- `CONSTRAINT prc_process_projection_checkpoints_covered_unique UNIQUE (projector_key, covered_until)`
- `CONSTRAINT prc_process_projection_checkpoints_totals_json_check CHECK (jsonb_typeof(totals_json) = 'array')`
- `CONSTRAINT prc_process_projection_checkpoints_digest_check CHECK (digest ~ '^[0-9a-f]{64}$')`

Indexes:

### Changes to retained baseline tables

#### prc_procurements

Initial subject head и durable cycle allocation под реальной procurement row.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| head_generation | bigint | no | head_generation bigint NOT NULL DEFAULT 1 CHECK(head_generation>=1) |
| detail_cycle_seq | bigint | no | detail_cycle_seq bigint NOT NULL DEFAULT 0 CHECK(detail_cycle_seq>=0) |
| status_cycle_seq | bigint | no | status_cycle_seq bigint NOT NULL DEFAULT 0 CHECK(status_cycle_seq>=0) |
| next_status_due_at | timestamptz | yes | next_status_due_at timestamptz NULL |

Remove at this cutover: none.

Constraints:

#### prc_documents

Initial download/revalidation owner.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| head_generation | bigint | no | head_generation bigint NOT NULL DEFAULT 1 CHECK(head_generation>=1) |
| acquisition_cycle_seq | bigint | no | acquisition_cycle_seq bigint NOT NULL DEFAULT 0 CHECK(acquisition_cycle_seq>=0) |
| next_revalidation_due_at | timestamptz | yes | next_revalidation_due_at timestamptz NULL |

Remove at this cutover: none.

Constraints:

#### prc_procurements

atomic identity reader/writer/extension cutover; old registry_id+registry_number unique заменён. Opaque value не нормализуется, JSON attrs не authority lookup.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| platform_id | bigint | no | platform_id bigint NOT NULL REFERENCES prc_platforms(id) |
| source_identity_type | text | no | source_identity_type text NOT NULL COLLATE "C" |
| source_identity_value | text | no | source_identity_value text NOT NULL COLLATE "C" |

Remove at this cutover: registry_number, etp_number, ikz, registry_guid.

Constraints:
- `UNIQUE(platform_id,source_identity_type,source_identity_value)`
- `FOREIGN KEY(registry_id,platform_id) REFERENCES prc_registries(id,platform_id) ON DELETE NO ACTION`
- `CHECK(source_identity_type ~ '^[a-z][a-z0-9_.:-]{0,95}$')`
- `CHECK(char_length(source_identity_value) BETWEEN 1 AND 200)`

#### prc_registries

Composite registry/platform FK target.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |

Remove at this cutover: none.

Constraints:
- `UNIQUE(id,platform_id)`

#### prc_eis_details

Только EisExtensionPersister пишет extension в caller finalize tx.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| ikz | text | yes | ikz text NULL |
| etp_number | text | yes | etp_number text NULL |
| registry_guid | text | yes | registry_guid text NULL |

Remove at this cutover: none.

Constraints:
- `INDEX(ikz)`
- `INDEX(registry_guid)`

#### prc_documents

Canonical references use platform/source key; CHECK requires the full descriptor/version/observation tuple. Nullable only for surviving manual/legacy document rows until. Observed title/external_id use existing columns. Access rotation increments descriptor version, not content head.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| source_document_key | text | yes | source_document_key text COLLATE "C" NULL |
| source_key_version | integer | yes | source_key_version integer NULL |
| access_descriptor | jsonb | yes | access_descriptor jsonb NULL |
| access_schema_version | integer | yes | access_schema_version integer NULL |
| access_descriptor_version | bigint | yes | access_descriptor_version bigint NULL |
| reference_observed_at | timestamptz | yes | reference_observed_at timestamptz NULL |

Remove at this cutover: none.

Constraints:
- `CHECK ((((source_document_key IS NULL) AND (source_key_version IS NULL) AND (access_descriptor IS NULL) AND (access_schema_version IS NULL) AND (access_descriptor_version IS NULL) AND (reference_observed_at IS NULL)) OR ((source_document_key IS NOT NULL) AND ((octet_length(source_document_key) >= 1) AND (octet_length(source_document_key) <= 1024)) AND (source_key_version IS NOT NULL) AND (source_key_version >= 1) AND (access_descriptor IS NOT NULL) AND (jsonb_typeof(access_descriptor) = 'object'::text) AND (access_schema_version IS NOT NULL) AND (access_schema_version = 1) AND (access_descriptor_version IS NOT NULL) AND (access_descriptor_version >= 1) AND (reference_observed_at IS NOT NULL))))`

#### prc_crawlers

Atomic network binding cutover; acquisition execution remains on existing owners until.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| route_profile_id | uuid | yes | route_profile_id uuid NULL |

Remove at this cutover: proxy_mode, proxy_country.

Constraints:

#### prc_crawlers

Profile/version/listing kind select typed capabilities through registered PlatformDefinition; prepared immutable configuration pins filter, route policy and adapter versions. No parallel mutable capability JSON.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| listing_kind | text | no | listing_kind text NOT NULL DEFAULT 'fresh' |
| profile_version | bigint | no | profile_version bigint NOT NULL DEFAULT 1 |

Remove at this cutover: mode, source_method, fallback_method, execution_lane, stop_policy, options.

Constraints:

#### prc_procurements

Status/fetched fields — projection; authoritative scheduler только Process work/intents.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |

Remove at this cutover: detail_attempts, detail_last_error, detail_next_retry_at, detail_failed.

Constraints:

#### prc_documents

Pointer changes under document head fence.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| current_version_id | bigint | yes | current_version_id bigint NULL REFERENCES prc_document_versions(id) |

Remove at this cutover: none.

Constraints:

#### prc_document_versions

A→B→A = три revisions и два blobs. Existing bigint PK/document/parent FK сохраняются; lineage и source validators не execution authority. Coordinator-authorized additive staging: legacy rows retain NULL canonical tuple and version content_hash hex text until. Canonical tuple CHECK + immutable/reference guards are strict now. MUST remove legacy predicates, require canonical tuple/explicit disk on ALL rows, convert versions.content_hash to bytea and remove legacy unique indexes with writer cutover.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| revision_no | bigint | yes | revision_no bigint NULL CHECK(revision_no>=1) |
| blob_id | uuid | yes | blob_id uuid NULL REFERENCES prc_document_blobs(id) |
| content_hash | text | no | content_hash text NOT NULL |
| etag | text | yes | etag text NULL |
| last_modified | timestamptz | yes | last_modified timestamptz NULL |
| first_seen_at | timestamptz | yes | first_seen_at timestamptz NULL |
| normalized_entry_path | text | yes | normalized_entry_path text NULL |
| child_ordinal | bigint | yes | child_ordinal bigint NULL CHECK(child_ordinal>=0) |

Remove at this cutover: none.

Constraints:
- `UNIQUE(document_id,revision_no)`
- `UNIQUE(parent_version_id,normalized_entry_path)`
- `DROP UNIQUE(document_id,content_hash)`

#### prc_document_representations

Existing bigint PK; explicit immutable disk/key/hash/range and complete source page coverage. Coordinator-authorized additive staging: legacy rows retain NULL canonical tuple and version content_hash hex text until. Canonical tuple CHECK + immutable/reference guards are strict now. MUST remove legacy predicates, require canonical tuple/explicit disk on ALL rows, convert versions.content_hash to bytea and remove legacy unique indexes with writer cutover.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| disk | text | yes | disk text NULL |
| preparation_recipe_hash | bytea | yes | preparation_recipe_hash bytea NULL CHECK(octet_length(preparation_recipe_hash)=32) |
| content_hash | bytea | yes | content_hash bytea NULL CHECK(octet_length(content_hash)=32) |
| range_key | text | yes | range_key text NULL |
| tool_version | text | yes | tool_version text NULL |
| coverage_manifest | jsonb | yes | coverage_manifest jsonb NULL |
| coverage_manifest_schema_version | smallint | yes | coverage_manifest_schema_version smallint NULL CHECK(coverage_manifest_schema_version>0) |
| blob_id | uuid | yes | blob_id uuid NULL REFERENCES prc_document_blobs(id) |

Remove at this cutover: none.

Constraints:
- `UNIQUE(document_version_id,preparation_recipe_hash,kind,range_key)`

#### prc_documents

Canonical procurement links уже в prc_procurement_documents; old execution fields удаляются с document pipeline cutover. Display status — projection.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |

Remove at this cutover: procurement_id, external_id, attempts, last_error, last_error_at, next_retry_at, failed_permanently, locked_by, locked_until.

Constraints:

#### prc_document_versions

Создание нового run увеличивает analysis_generation под version row lock, immutable bytes не меняются.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| analysis_generation | bigint | no | analysis_generation bigint NOT NULL DEFAULT 1 CHECK(analysis_generation>=1) |
| current_analysis_run_id | uuid | yes | current_analysis_run_id uuid NULL REFERENCES prc_analysis_runs(id) |

Remove at this cutover: none.

Constraints:

#### prc_ai_analyses

Result/review/correction row и bigint PK остаются; result/review_status/reviewed_by/reviewed_at/operator_comment/parent_analysis_id/provenance сохраняются. Execution/recipe/cache authority в work/analysis/LLM. Точный surviving FK map owning– проверяет до swap; legacy model не rebind.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| analysis_run_id | uuid | yes | analysis_run_id uuid NULL REFERENCES prc_analysis_runs(id) |

Remove at this cutover: locked_by, locked_until, attempts, last_error, last_error_at, next_retry_at, failed_permanently, cache_id, cache_expires_at, rules_hash, progress.

Constraints:

#### prc_raw_artifacts

Двухфазная retention, pending/pinned/ref gate; object I/O вне tx. Отложено к owning document/storage cutover: закрытый не менял raw artifacts, ограничен projection retention.

| Column | Type | Nullable | Target declaration |
| --- | --- | --- | --- |
| deletion_generation | bigint | no | deletion_generation bigint NOT NULL DEFAULT 0 CHECK(deletion_generation>=0) |
| deletion_marked_at | timestamptz | yes | deletion_marked_at timestamptz NULL |

Remove at this cutover: none.

Constraints:

### Installed baseline (before Process ledger)

#### azg_panel_state

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| panel | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| version | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| incarnation | character varying / varchar | NO | character varying(26) NOT NULL COLLATE pg_catalog."C" |
| updated_at | timestamp without time zone / timestamp | NO | timestamp(0) without time zone NOT NULL |
| epoch | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |

Constraints:
- `azg_panel_state_pkey`: `PRIMARY KEY (panel)`

Indexes:
- `azg_panel_state_pkey`: `CREATE UNIQUE INDEX azg_panel_state_pkey ON public.azg_panel_state USING btree (panel)`

#### azg_permission_grants

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| panel | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| tenant_key | character varying / varchar | NO | character varying(200) NOT NULL COLLATE pg_catalog."C" |
| tenant_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| tenant_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| permission | character varying / varchar | NO | character varying(255) NOT NULL COLLATE pg_catalog."C" |
| subject_type | character varying / varchar | NO | character varying(128) NOT NULL COLLATE pg_catalog."C" |
| subject_id | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| context_key | character varying / varchar | NO | character varying(200) NOT NULL COLLATE pg_catalog."C" |
| context_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| context_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| origin | character varying / varchar | NO | character varying(128) DEFAULT 'manual'::character varying NOT NULL COLLATE pg_catalog."C" |
| expires_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| actor_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| actor_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| actor_reason | text / text | YES | text |
| meta | json / json | YES | json |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `azg_permission_grants_pkey`: `PRIMARY KEY (id)`
- `azg_pg_context_pair`: `CHECK (((((context_key)::text = 'global'::text) = ((context_type IS NULL) AND (context_id IS NULL))) AND ((context_type IS NULL) = (context_id IS NULL))))`
- `azg_pg_identity`: `UNIQUE (panel, tenant_key, permission, subject_type, subject_id, context_key, origin)`
- `azg_pg_tenant_pair`: `CHECK (((((tenant_key)::text = 'global'::text) = ((tenant_type IS NULL) AND (tenant_id IS NULL))) AND ((tenant_type IS NULL) = (tenant_id IS NULL))))`

Indexes:
- `azg_permission_grants_pkey`: `CREATE UNIQUE INDEX azg_permission_grants_pkey ON public.azg_permission_grants USING btree (id)`
- `azg_pg_context`: `CREATE INDEX azg_pg_context ON public.azg_permission_grants USING btree (panel, tenant_key, context_type, context_id)`
- `azg_pg_expiry`: `CREATE INDEX azg_pg_expiry ON public.azg_permission_grants USING btree (expires_at)`
- `azg_pg_identity`: `CREATE UNIQUE INDEX azg_pg_identity ON public.azg_permission_grants USING btree (panel, tenant_key, permission, subject_type, subject_id, context_key, origin)`
- `azg_pg_origin`: `CREATE INDEX azg_pg_origin ON public.azg_permission_grants USING btree (panel, tenant_key, origin)`
- `azg_pg_subject`: `CREATE INDEX azg_pg_subject ON public.azg_permission_grants USING btree (panel, tenant_key, subject_type, subject_id, context_key)`

#### azg_permissions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| panel | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| tenant_key | character varying / varchar | NO | character varying(200) NOT NULL COLLATE pg_catalog."C" |
| tenant_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| tenant_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| name | character varying / varchar | NO | character varying(255) NOT NULL COLLATE pg_catalog."C" |
| label | character varying / varchar | YES | character varying(191) |
| group | character varying / varchar | YES | character varying(191) |
| description | text / text | YES | text |
| meta | json / json | YES | json |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `azg_permissions_pkey`: `PRIMARY KEY (id)`
- `azg_pm_identity`: `UNIQUE (panel, tenant_key, name)`
- `azg_pm_tenant_pair`: `CHECK (((((tenant_key)::text = 'global'::text) = ((tenant_type IS NULL) AND (tenant_id IS NULL))) AND ((tenant_type IS NULL) = (tenant_id IS NULL))))`

Indexes:
- `azg_permissions_pkey`: `CREATE UNIQUE INDEX azg_permissions_pkey ON public.azg_permissions USING btree (id)`
- `azg_pm_identity`: `CREATE UNIQUE INDEX azg_pm_identity ON public.azg_permissions USING btree (panel, tenant_key, name)`

#### azg_role_grants

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| panel | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| tenant_key | character varying / varchar | NO | character varying(200) NOT NULL COLLATE pg_catalog."C" |
| tenant_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| tenant_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| role | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| subject_type | character varying / varchar | NO | character varying(128) NOT NULL COLLATE pg_catalog."C" |
| subject_id | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| context_key | character varying / varchar | NO | character varying(200) NOT NULL COLLATE pg_catalog."C" |
| context_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| context_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| origin | character varying / varchar | NO | character varying(128) DEFAULT 'manual'::character varying NOT NULL COLLATE pg_catalog."C" |
| expires_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| actor_type | character varying / varchar | YES | character varying(128) COLLATE pg_catalog."C" |
| actor_id | character varying / varchar | YES | character varying(64) COLLATE pg_catalog."C" |
| actor_reason | text / text | YES | text |
| meta | json / json | YES | json |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `azg_rg_context_pair`: `CHECK (((((context_key)::text = 'global'::text) = ((context_type IS NULL) AND (context_id IS NULL))) AND ((context_type IS NULL) = (context_id IS NULL))))`
- `azg_rg_identity`: `UNIQUE (panel, tenant_key, role, subject_type, subject_id, context_key, origin)`
- `azg_rg_tenant_pair`: `CHECK (((((tenant_key)::text = 'global'::text) = ((tenant_type IS NULL) AND (tenant_id IS NULL))) AND ((tenant_type IS NULL) = (tenant_id IS NULL))))`
- `azg_role_grants_pkey`: `PRIMARY KEY (id)`

Indexes:
- `azg_rg_context`: `CREATE INDEX azg_rg_context ON public.azg_role_grants USING btree (panel, tenant_key, context_type, context_id)`
- `azg_rg_expiry`: `CREATE INDEX azg_rg_expiry ON public.azg_role_grants USING btree (expires_at)`
- `azg_rg_identity`: `CREATE UNIQUE INDEX azg_rg_identity ON public.azg_role_grants USING btree (panel, tenant_key, role, subject_type, subject_id, context_key, origin)`
- `azg_rg_origin`: `CREATE INDEX azg_rg_origin ON public.azg_role_grants USING btree (panel, tenant_key, origin)`
- `azg_rg_subject`: `CREATE INDEX azg_rg_subject ON public.azg_role_grants USING btree (panel, tenant_key, subject_type, subject_id, context_key)`
- `azg_role_grants_pkey`: `CREATE UNIQUE INDEX azg_role_grants_pkey ON public.azg_role_grants USING btree (id)`

#### azg_storage_state

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | smallint / int2 | NO | smallint NOT NULL |
| schema | json / json | NO | json NOT NULL |

Constraints:
- `azg_ss_singleton`: `CHECK ((id = 1))`
- `azg_storage_state_pkey`: `PRIMARY KEY (id)`

Indexes:
- `azg_storage_state_pkey`: `CREATE UNIQUE INDEX azg_storage_state_pkey ON public.azg_storage_state USING btree (id)`

#### azg_subject_revisions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| panel | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| subject_type | character varying / varchar | NO | character varying(128) NOT NULL COLLATE pg_catalog."C" |
| subject_id | character varying / varchar | NO | character varying(64) NOT NULL COLLATE pg_catalog."C" |
| revision | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |

Constraints:
- `azg_subject_revisions_pkey`: `PRIMARY KEY (panel, subject_type, subject_id)`

Indexes:
- `azg_subject_revisions_pkey`: `CREATE UNIQUE INDEX azg_subject_revisions_pkey ON public.azg_subject_revisions USING btree (panel, subject_type, subject_id)`

#### bh_control_outbox

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| method | text / text | NO | text NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| partition | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `bh_control_outbox_pkey`: `PRIMARY KEY (id)`

Indexes:
- `bh_control_outbox_partition_id_idx`: `CREATE INDEX bh_control_outbox_partition_id_idx ON public.bh_control_outbox USING btree (partition, id)`
- `bh_control_outbox_pkey`: `CREATE UNIQUE INDEX bh_control_outbox_pkey ON public.bh_control_outbox USING btree (id)`

#### bh_profile_bindings

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| workstation_id | uuid / uuid | NO | uuid NOT NULL |
| namespace | character varying / varchar | NO | character varying(32) DEFAULT 'default'::character varying NOT NULL |
| profile_name | character varying / varchar | NO | character varying(48) NOT NULL |
| route_ref | character varying / varchar | YES | character varying(191) |
| metadata | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| auto_managed | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| binding_revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| desired_generation | character varying / varchar | YES | character varying(128) |
| applied_generation | character varying / varchar | YES | character varying(128) |
| apply_status | character varying / varchar | NO | character varying(32) DEFAULT 'pending_sync'::character varying NOT NULL |
| apply_error | character varying / varchar | YES | character varying(255) |
| applied_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| last_seen_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `bh_profile_bindings_pkey`: `PRIMARY KEY (id)`
- `bh_profile_bindings_workstation_id_fkey`: `FOREIGN KEY (workstation_id) REFERENCES bh_workstations(id) ON DELETE CASCADE`
- `bh_profile_bindings_workstation_id_profile_name_unique`: `UNIQUE (workstation_id, profile_name)`

Indexes:
- `bh_profile_bindings_pkey`: `CREATE UNIQUE INDEX bh_profile_bindings_pkey ON public.bh_profile_bindings USING btree (id)`
- `bh_profile_bindings_route_ref_index`: `CREATE INDEX bh_profile_bindings_route_ref_index ON public.bh_profile_bindings USING btree (route_ref)`
- `bh_profile_bindings_workstation_id_profile_name_unique`: `CREATE UNIQUE INDEX bh_profile_bindings_workstation_id_profile_name_unique ON public.bh_profile_bindings USING btree (workstation_id, profile_name)`
- `bh_profile_bindings_ws_route_unique`: `CREATE UNIQUE INDEX bh_profile_bindings_ws_route_unique ON public.bh_profile_bindings USING btree (workstation_id, route_ref) WHERE (route_ref IS NOT NULL)`

#### bh_task_upload_locks

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| task_id | uuid / uuid | NO | uuid NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| workstation_id | uuid / uuid | YES | uuid |
| profile_name | character varying / varchar | YES | character varying(48) |
| lease_attempt | integer / int4 | YES | integer |
| acquired_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| expires_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `bh_task_upload_locks_expiry_check`: `CHECK ((expires_at > acquired_at))`
- `bh_task_upload_locks_lease_attempt_check`: `CHECK (((lease_attempt IS NULL) OR (lease_attempt >= 1)))`
- `bh_task_upload_locks_pkey`: `PRIMARY KEY (task_id)`

Indexes:
- `bh_task_upload_locks_expires_idx`: `CREATE INDEX bh_task_upload_locks_expires_idx ON public.bh_task_upload_locks USING btree (expires_at)`
- `bh_task_upload_locks_pkey`: `CREATE UNIQUE INDEX bh_task_upload_locks_pkey ON public.bh_task_upload_locks USING btree (task_id)`

#### bh_tasks

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| consumer_key | character varying / varchar | NO | character varying(64) NOT NULL |
| consumer_ref | character varying / varchar | NO | character varying(191) NOT NULL |
| idempotency_key | character varying / varchar | NO | character varying(191) NOT NULL |
| operation_kind | character varying / varchar | NO | character varying(32) NOT NULL |
| namespace | character varying / varchar | YES | character varying(32) |
| target_url | text / text | NO | text NOT NULL |
| referer_url | text / text | YES | text |
| allowed_redirect_hosts | jsonb / jsonb | YES | jsonb |
| expected_filename | text / text | YES | text |
| route_pool_key | character varying / varchar | NO | character varying(128) NOT NULL |
| challenge_profile_key | character varying / varchar | YES | character varying(64) |
| allow_html | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| max_bytes | bigint / int8 | NO | bigint DEFAULT 268435456 NOT NULL |
| context_payload | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| assigned_workstation_id | uuid / uuid | YES | uuid |
| assigned_profile_name | character varying / varchar | YES | character varying(48) |
| status | character varying / varchar | NO | character varying(24) DEFAULT 'pending'::character varying NOT NULL |
| transport_tier | character varying / varchar | YES | character varying(32) |
| attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_heartbeat_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| bytes_transferred | bigint / int8 | YES | bigint |
| artifact_ref | character varying / varchar | YES | character varying(255) |
| artifact_filename | text / text | YES | text |
| artifact_mime | text / text | YES | text |
| artifact_size_bytes | bigint / int8 | YES | bigint |
| artifact_sha256 | bytea / bytea | YES | bytea |
| error_code | character varying / varchar | YES | character varying(64) |
| error_detail | text / text | YES | text |
| multipart_upload | jsonb / jsonb | YES | jsonb |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `bh_tasks_allowed_redirect_hosts_check`: `CHECK (((allowed_redirect_hosts IS NULL) OR (jsonb_typeof(allowed_redirect_hosts) = 'array'::text)))`
- `bh_tasks_artifact_sha256_check`: `CHECK (((artifact_sha256 IS NULL) OR (octet_length(artifact_sha256) = 32)))`
- `bh_tasks_artifact_size_bytes_check`: `CHECK (((artifact_size_bytes IS NULL) OR (artifact_size_bytes >= 0)))`
- `bh_tasks_assigned_workstation_id_fkey`: `FOREIGN KEY (assigned_workstation_id) REFERENCES bh_workstations(id) ON DELETE SET NULL`
- `bh_tasks_attempts_check`: `CHECK ((attempts >= 0))`
- `bh_tasks_bytes_transferred_check`: `CHECK (((bytes_transferred IS NULL) OR (bytes_transferred >= 0)))`
- `bh_tasks_context_payload_check`: `CHECK ((pg_column_size(context_payload) <= 65536))`
- `bh_tasks_leased_check`: `CHECK ((((status)::text = 'leased'::text) = ((lease_until IS NOT NULL) AND (assigned_workstation_id IS NOT NULL) AND (assigned_profile_name IS NOT NULL))))`
- `bh_tasks_max_bytes_check`: `CHECK ((max_bytes > 0))`
- `bh_tasks_namespace_check`: `CHECK (((namespace IS NULL) OR ((namespace)::text ~ '^[a-z0-9_-]{1,32}$'::text)))`
- `bh_tasks_operation_kind_check`: `CHECK (((operation_kind)::text = ANY ((ARRAY['fetch_binary'::character varying, 'fetch_text'::character varying, 'browser_navigate'::character varying])::text[])))`
- `bh_tasks_pkey`: `PRIMARY KEY (id)`
- `bh_tasks_status_check`: `CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'leased'::character varying, 'uploaded'::character varying, 'consumed'::character varying, 'failed'::character varying])::text[])))`
- `bh_tasks_transport_tier_check`: `CHECK (((transport_tier IS NULL) OR ((transport_tier)::text = ANY ((ARRAY['session_broker'::character varying, 'browser_fetch'::character varying, 'browser_download'::character varying, 'mv3_loopback'::character varying, 'chrome_downloads'::character varying])::text[]))))`
- `bh_tasks_uploaded_check`: `CHECK ((((status)::text = ANY ((ARRAY['uploaded'::character varying, 'consumed'::character varying])::text[])) = ((artifact_ref IS NOT NULL) AND (artifact_sha256 IS NOT NULL) AND (artifact_size_bytes IS NOT NULL))))`

Indexes:
- `bh_tasks_active_idem_unique`: `CREATE UNIQUE INDEX bh_tasks_active_idem_unique ON public.bh_tasks USING btree (consumer_key, idempotency_key) WHERE ((status)::text = ANY ((ARRAY['pending'::character varying, 'leased'::character varying, 'uploaded'::character varying])::text[]))`
- `bh_tasks_assigned_ws_idx`: `CREATE INDEX bh_tasks_assigned_ws_idx ON public.bh_tasks USING btree (assigned_workstation_id) WHERE (assigned_workstation_id IS NOT NULL)`
- `bh_tasks_claim_idx`: `CREATE INDEX bh_tasks_claim_idx ON public.bh_tasks USING btree (route_pool_key, created_at, id) WHERE ((status)::text = 'pending'::text)`
- `bh_tasks_consumer_idx`: `CREATE INDEX bh_tasks_consumer_idx ON public.bh_tasks USING btree (consumer_key, consumer_ref)`
- `bh_tasks_lease_expiry_idx`: `CREATE INDEX bh_tasks_lease_expiry_idx ON public.bh_tasks USING btree (lease_until) WHERE ((status)::text = 'leased'::text)`
- `bh_tasks_pkey`: `CREATE UNIQUE INDEX bh_tasks_pkey ON public.bh_tasks USING btree (id)`
- `bh_tasks_retention_terminal_idx`: `CREATE INDEX bh_tasks_retention_terminal_idx ON public.bh_tasks USING btree (status, updated_at, id) WHERE ((status)::text = ANY ((ARRAY['consumed'::character varying, 'failed'::character varying])::text[]))`
- `prc_bh_artifact_gc_idx`: `CREATE INDEX prc_bh_artifact_gc_idx ON public.bh_tasks USING btree (artifact_ref) WHERE (artifact_ref IS NOT NULL)`

#### bh_workstations

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| name | character varying / varchar | NO | character varying(128) NOT NULL |
| route_pool_key | character varying / varchar | YES | character varying(128) |
| token_hash | character varying / varchar | NO | character varying(64) NOT NULL |
| enabled | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT clock_timestamp() NOT NULL |
| capabilities | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |

Constraints:
- `bh_workstations_name_key`: `UNIQUE (name)`
- `bh_workstations_pkey`: `PRIMARY KEY (id)`
- `bh_workstations_token_hash_key`: `UNIQUE (token_hash)`

Indexes:
- `bh_workstations_name_key`: `CREATE UNIQUE INDEX bh_workstations_name_key ON public.bh_workstations USING btree (name)`
- `bh_workstations_pkey`: `CREATE UNIQUE INDEX bh_workstations_pkey ON public.bh_workstations USING btree (id)`
- `bh_workstations_token_hash_key`: `CREATE UNIQUE INDEX bh_workstations_token_hash_key ON public.bh_workstations USING btree (token_hash)`

#### cache

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| key | character varying / varchar | NO | character varying(255) NOT NULL |
| value | text / text | NO | text NOT NULL |
| expiration | integer / int4 | NO | integer NOT NULL |

Constraints:
- `cache_pkey`: `PRIMARY KEY (key)`

Indexes:
- `cache_expiration_index`: `CREATE INDEX cache_expiration_index ON public.cache USING btree (expiration)`
- `cache_pkey`: `CREATE UNIQUE INDEX cache_pkey ON public.cache USING btree (key)`

#### cache_locks

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| key | character varying / varchar | NO | character varying(255) NOT NULL |
| owner | character varying / varchar | NO | character varying(255) NOT NULL |
| expiration | integer / int4 | NO | integer NOT NULL |

Constraints:
- `cache_locks_pkey`: `PRIMARY KEY (key)`

Indexes:
- `cache_locks_expiration_index`: `CREATE INDEX cache_locks_expiration_index ON public.cache_locks USING btree (expiration)`
- `cache_locks_pkey`: `CREATE UNIQUE INDEX cache_locks_pkey ON public.cache_locks USING btree (key)`

#### cleanup_handler_runs

Retention: technical.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| cleanup_run_id | bigint / int8 | NO | bigint NOT NULL |
| handler | character varying / varchar | NO | character varying(255) NOT NULL |
| status | character varying / varchar | NO | character varying(16) NOT NULL |
| started_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |
| duration_ms | integer / int4 | NO | integer NOT NULL |
| eligible | integer / int4 | NO | integer NOT NULL |
| deleted | integer / int4 | NO | integer NOT NULL |
| archived | integer / int4 | NO | integer NOT NULL |
| failed | integer / int4 | NO | integer NOT NULL |
| skipped | integer / int4 | NO | integer NOT NULL |
| candidate_bytes | bigint / int8 | NO | bigint NOT NULL |
| reason | character varying / varchar | YES | character varying(255) |
| policy | jsonb / jsonb | YES | jsonb |

Constraints:
- `cleanup_handler_runs_cleanup_run_id_foreign`: `FOREIGN KEY (cleanup_run_id) REFERENCES cleanup_runs(id) ON DELETE CASCADE`
- `cleanup_handler_runs_pkey`: `PRIMARY KEY (id)`

Indexes:
- `cleanup_handler_runs_cleanup_run_id_index`: `CREATE INDEX cleanup_handler_runs_cleanup_run_id_index ON public.cleanup_handler_runs USING btree (cleanup_run_id)`
- `cleanup_handler_runs_handler_started_at_index`: `CREATE INDEX cleanup_handler_runs_handler_started_at_index ON public.cleanup_handler_runs USING btree (handler, started_at)`
- `cleanup_handler_runs_pkey`: `CREATE UNIQUE INDEX cleanup_handler_runs_pkey ON public.cleanup_handler_runs USING btree (id)`

#### cleanup_runs

Retention: technical.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| status | character varying / varchar | NO | character varying(16) NOT NULL |
| started_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |

Constraints:
- `cleanup_runs_pkey`: `PRIMARY KEY (id)`

Indexes:
- `cleanup_runs_pkey`: `CREATE UNIQUE INDEX cleanup_runs_pkey ON public.cleanup_runs USING btree (id)`
- `cleanup_runs_started_at_index`: `CREATE INDEX cleanup_runs_started_at_index ON public.cleanup_runs USING btree (started_at)`

#### failed_jobs

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | character varying / varchar | NO | character varying(255) NOT NULL |
| connection | text / text | NO | text NOT NULL |
| queue | text / text | NO | text NOT NULL |
| payload | text / text | NO | text NOT NULL |
| exception | text / text | NO | text NOT NULL |
| failed_at | timestamp without time zone / timestamp | NO | timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |

Constraints:
- `failed_jobs_pkey`: `PRIMARY KEY (id)`
- `failed_jobs_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `failed_jobs_pkey`: `CREATE UNIQUE INDEX failed_jobs_pkey ON public.failed_jobs USING btree (id)`
- `failed_jobs_uuid_unique`: `CREATE UNIQUE INDEX failed_jobs_uuid_unique ON public.failed_jobs USING btree (uuid)`

#### job_batches

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | character varying / varchar | NO | character varying(255) NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| total_jobs | integer / int4 | NO | integer NOT NULL |
| pending_jobs | integer / int4 | NO | integer NOT NULL |
| failed_jobs | integer / int4 | NO | integer NOT NULL |
| failed_job_ids | text / text | NO | text NOT NULL |
| options | text / text | YES | text |
| cancelled_at | integer / int4 | YES | integer |
| created_at | integer / int4 | NO | integer NOT NULL |
| finished_at | integer / int4 | YES | integer |

Constraints:
- `job_batches_pkey`: `PRIMARY KEY (id)`

Indexes:
- `job_batches_pkey`: `CREATE UNIQUE INDEX job_batches_pkey ON public.job_batches USING btree (id)`

#### jobs

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| queue | character varying / varchar | NO | character varying(255) NOT NULL |
| payload | text / text | NO | text NOT NULL |
| attempts | smallint / int2 | NO | smallint NOT NULL |
| reserved_at | integer / int4 | YES | integer |
| available_at | integer / int4 | NO | integer NOT NULL |
| created_at | integer / int4 | NO | integer NOT NULL |

Constraints:
- `jobs_pkey`: `PRIMARY KEY (id)`

Indexes:
- `jobs_pkey`: `CREATE UNIQUE INDEX jobs_pkey ON public.jobs USING btree (id)`
- `jobs_queue_index`: `CREATE INDEX jobs_queue_index ON public.jobs USING btree (queue)`

#### llm_account_quota_snapshots

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| account_id | uuid / uuid | NO | uuid NOT NULL |
| quota_group | text / text | NO | text NOT NULL |
| window_5h_state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| window_5h_used_fraction | double precision / float8 | YES | double precision |
| window_5h_resets_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| window_7d_state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| window_7d_used_fraction | double precision / float8 | YES | double precision |
| window_7d_resets_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| extra_windows | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| daily_budget_used_micros | bigint / int8 | YES | bigint |
| daily_budget_limit_micros | bigint / int8 | YES | bigint |
| cooldown_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| synced_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_account_quota_snapshots_account_id_fkey`: `FOREIGN KEY (account_id) REFERENCES llm_accounts(id) ON DELETE CASCADE`
- `llm_account_quota_snapshots_daily_budget_used_micros_check`: `CHECK (((daily_budget_used_micros IS NULL) OR (daily_budget_used_micros >= 0)))`
- `llm_account_quota_snapshots_pkey`: `PRIMARY KEY (account_id, quota_group)`
- `llm_account_quota_snapshots_quota_group_check`: `CHECK (((length(quota_group) >= 1) AND (length(quota_group) <= 64)))`
- `llm_account_quota_snapshots_window_5h_used_fraction_check`: `CHECK (((window_5h_used_fraction IS NULL) OR ((window_5h_used_fraction >= (0)::double precision) AND (window_5h_used_fraction <= (1)::double precision))))`
- `llm_account_quota_snapshots_window_7d_used_fraction_check`: `CHECK (((window_7d_used_fraction IS NULL) OR ((window_7d_used_fraction >= (0)::double precision) AND (window_7d_used_fraction <= (1)::double precision))))`
- `llm_quota_snapshots_daily_limit_check`: `CHECK (((daily_budget_limit_micros IS NULL) OR (daily_budget_limit_micros > 0)))`

Indexes:
- `llm_account_quota_snapshots_pkey`: `CREATE UNIQUE INDEX llm_account_quota_snapshots_pkey ON public.llm_account_quota_snapshots USING btree (account_id, quota_group)`

#### llm_accounts

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| provider_id | bigint / int8 | NO | bigint NOT NULL |
| execution_via | text / text | NO | text NOT NULL |
| remote_connection_id | text / text | YES | text |
| remote_account_id | uuid / uuid | YES | uuid |
| remote_provider | text / text | YES | text |
| label | text / text | NO | text NOT NULL |
| credential_key | text / text | YES | text |
| budget_account_id | text / text | NO | text NOT NULL |
| billing_group_id | text / text | YES | text |
| billing_mode | text / text | NO | text NOT NULL |
| billing_tier | text / text | NO | text DEFAULT 'paid_standard'::text NOT NULL |
| status | text / text | NO | text DEFAULT 'active'::text NOT NULL |
| cooldown_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| status_reason | text / text | YES | text |
| max_concurrency | integer / int4 | NO | integer DEFAULT 4 NOT NULL |
| active_inflight | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| credit_deposited_micros | bigint / int8 | YES | bigint |
| ledger_spent_micros | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| ledger_reserved_micros | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| provider_reported_spent_micros | bigint / int8 | YES | bigint |
| provider_spend_synced_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| daily_budget_micros | bigint / int8 | YES | bigint |
| ten_min_spend_guard_micros | bigint / int8 | YES | bigint |
| billing_sync_config | jsonb / jsonb | YES | jsonb |
| balance_exhausted_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| is_available_remote | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| locally_enabled | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| last_synced_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_accounts_active_inflight_check`: `CHECK ((active_inflight >= 0))`
- `llm_accounts_banned_tier_check`: `CHECK ((billing_tier IS DISTINCT FROM 'free_noncommercial'::text))`
- `llm_accounts_billing_mode_check`: `CHECK (((length(billing_mode) >= 1) AND (length(billing_mode) <= 32)))`
- `llm_accounts_budget_account_id_check`: `CHECK (((length(budget_account_id) >= 1) AND (length(budget_account_id) <= 128)))`
- `llm_accounts_credit_deposited_micros_check`: `CHECK (((credit_deposited_micros IS NULL) OR (credit_deposited_micros >= 0)))`
- `llm_accounts_daily_budget_micros_check`: `CHECK (((daily_budget_micros IS NULL) OR (daily_budget_micros > 0)))`
- `llm_accounts_execution_via_check`: `CHECK (((length(execution_via) >= 1) AND (length(execution_via) <= 32)))`
- `llm_accounts_label_check`: `CHECK (((length(label) >= 1) AND (length(label) <= 128)))`
- `llm_accounts_label_key`: `UNIQUE (label)`
- `llm_accounts_ledger_reserved_micros_check`: `CHECK ((ledger_reserved_micros >= 0))`
- `llm_accounts_ledger_spent_micros_check`: `CHECK ((ledger_spent_micros >= 0))`
- `llm_accounts_max_concurrency_check`: `CHECK ((max_concurrency >= 1))`
- `llm_accounts_pkey`: `PRIMARY KEY (id)`
- `llm_accounts_provider_id_fkey`: `FOREIGN KEY (provider_id) REFERENCES llm_providers(id) ON DELETE RESTRICT`
- `llm_accounts_provider_reported_spent_micros_check`: `CHECK (((provider_reported_spent_micros IS NULL) OR (provider_reported_spent_micros >= 0)))`
- `llm_accounts_status_check`: `CHECK (((length(status) >= 1) AND (length(status) <= 32)))`
- `llm_accounts_ten_min_spend_guard_micros_check`: `CHECK (((ten_min_spend_guard_micros IS NULL) OR (ten_min_spend_guard_micros > 0)))`

Indexes:
- `llm_accounts_billing_group_idx`: `CREATE INDEX llm_accounts_billing_group_idx ON public.llm_accounts USING btree (billing_group_id) WHERE (billing_group_id IS NOT NULL)`
- `llm_accounts_label_key`: `CREATE UNIQUE INDEX llm_accounts_label_key ON public.llm_accounts USING btree (label)`
- `llm_accounts_pkey`: `CREATE UNIQUE INDEX llm_accounts_pkey ON public.llm_accounts USING btree (id)`
- `llm_accounts_remote_unique`: `CREATE UNIQUE INDEX llm_accounts_remote_unique ON public.llm_accounts USING btree (remote_connection_id, remote_account_id) WHERE ((remote_connection_id IS NOT NULL) AND (remote_account_id IS NOT NULL))`
- `llm_accounts_routing_idx`: `CREATE INDEX llm_accounts_routing_idx ON public.llm_accounts USING btree (execution_via, locally_enabled, is_available_remote, status)`

#### llm_async_operations

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| connection_id | text / text | NO | text NOT NULL |
| operation_kind | text / text | NO | text DEFAULT 'async_job'::text NOT NULL |
| idempotency_key | text / text | NO | text NOT NULL |
| request_sha256 | bytea / bytea | NO | bytea NOT NULL |
| remote_file_id | uuid / uuid | YES | uuid |
| remote_job_id | text / text | YES | text |
| remote_status | text / text | NO | text DEFAULT 'submitting'::text NOT NULL |
| poll_attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| next_poll_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| deadline_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_http_status | smallint / int2 | YES | smallint |
| last_error_code | text / text | YES | text |
| webhook_received_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_webhook_event_id | uuid / uuid | YES | uuid |
| terminal_receipt_body | text / text | YES | text |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| webhook_event_ids | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |

Constraints:
- `llm_async_operations_idempotency_key_key`: `UNIQUE (idempotency_key)`
- `llm_async_operations_physical_call_id_fkey`: `FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT`
- `llm_async_operations_pkey`: `PRIMARY KEY (physical_call_id)`
- `llm_async_operations_poll_attempts_check`: `CHECK ((poll_attempts >= 0))`
- `llm_async_operations_request_sha256_check`: `CHECK ((octet_length(request_sha256) = 32))`
- `llm_async_operations_terminal_receipt_body_check`: `CHECK ((octet_length(terminal_receipt_body) <= 1048576))`

Indexes:
- `llm_async_ingest_invalid_idx`: `CREATE INDEX llm_async_ingest_invalid_idx ON public.llm_async_operations USING btree (physical_call_id) WHERE ((last_error_code = 'ingest_invalid_input'::text) OR ( CASE WHEN (terminal_receipt_body IS JSON OBJECT) THEN COALESCE(NULLIF(((((terminal_receipt_body)::jsonb -> 'attempts'::text) -> '-1'::integer) ->> 'error_code'::text), ''::text), NULLIF(((terminal_receipt_body)::jsonb ->> 'error_code'::text), ''::text)) ELSE NULL::text END = 'ingest_invalid_input'::text))`
- `llm_async_operations_idempotency_key_key`: `CREATE UNIQUE INDEX llm_async_operations_idempotency_key_key ON public.llm_async_operations USING btree (idempotency_key)`
- `llm_async_operations_pkey`: `CREATE UNIQUE INDEX llm_async_operations_pkey ON public.llm_async_operations USING btree (physical_call_id)`
- `llm_async_operations_poll_idx`: `CREATE INDEX llm_async_operations_poll_idx ON public.llm_async_operations USING btree (remote_status, next_poll_at) WHERE (remote_status = ANY (ARRAY['submitting'::text, 'queued'::text, 'ingesting'::text, 'running'::text, 'validating'::text, 'repairing'::text]))`
- `llm_async_operations_remote_job_unique`: `CREATE UNIQUE INDEX llm_async_operations_remote_job_unique ON public.llm_async_operations USING btree (connection_id, remote_job_id) WHERE (remote_job_id IS NOT NULL)`

#### llm_budget_accounts

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| account_id | text / text | NO | text NOT NULL |
| currency | text / text | NO | text NOT NULL |
| unknown_count_threshold | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| hard_exposure_cap | numeric / numeric | YES | numeric(24,8) |
| policy_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| policy_actor | text / text | NO | text NOT NULL |
| policy_reason | text / text | NO | text NOT NULL |

Constraints:
- `llm_budget_accounts_account_id_key`: `UNIQUE (account_id)`
- `llm_budget_accounts_currency_check`: `CHECK ((currency ~ '^[A-Z]{3}$'::text))`
- `llm_budget_accounts_hard_exposure_cap_check`: `CHECK ((hard_exposure_cap >= (0)::numeric))`
- `llm_budget_accounts_pkey`: `PRIMARY KEY (account_id, currency)`
- `llm_budget_accounts_policy_version_check`: `CHECK ((policy_version >= 1))`
- `llm_budget_accounts_unknown_count_threshold_check`: `CHECK ((unknown_count_threshold >= 1))`

Indexes:
- `llm_budget_accounts_account_id_key`: `CREATE UNIQUE INDEX llm_budget_accounts_account_id_key ON public.llm_budget_accounts USING btree (account_id)`
- `llm_budget_accounts_pkey`: `CREATE UNIQUE INDEX llm_budget_accounts_pkey ON public.llm_budget_accounts USING btree (account_id, currency)`

#### llm_budget_periods

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| currency | text / text | NO | text NOT NULL |
| period_start | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| period_end | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| cap | numeric / numeric | NO | numeric(24,8) NOT NULL |
| spent | numeric / numeric | NO | numeric(24,8) DEFAULT 0 NOT NULL |
| reserved | numeric / numeric | NO | numeric(24,8) DEFAULT 0 NOT NULL |

Constraints:
- `llm_budget_periods_account_id_currency_fkey`: `FOREIGN KEY (account_id, currency) REFERENCES llm_budget_accounts(account_id, currency)`
- `llm_budget_periods_acct_cur_win_uq`: `UNIQUE (account_id, currency, period_start, period_end)`
- `llm_budget_periods_cap_check`: `CHECK ((cap >= (0)::numeric))`
- `llm_budget_periods_check`: `CHECK ((period_end > period_start))`
- `llm_budget_periods_check1`: `CHECK (((spent + reserved) <= cap))`
- `llm_budget_periods_pkey`: `PRIMARY KEY (id)`
- `llm_budget_periods_reserved_check`: `CHECK ((reserved >= (0)::numeric))`
- `llm_budget_periods_spent_check`: `CHECK ((spent >= (0)::numeric))`

Indexes:
- `llm_budget_periods_acct_cur_win_uq`: `CREATE UNIQUE INDEX llm_budget_periods_acct_cur_win_uq ON public.llm_budget_periods USING btree (account_id, currency, period_start, period_end)`
- `llm_budget_periods_pkey`: `CREATE UNIQUE INDEX llm_budget_periods_pkey ON public.llm_budget_periods USING btree (id)`

#### llm_budget_reservations

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| period_id | uuid / uuid | NO | uuid NOT NULL |
| upper_bound | numeric / numeric | NO | numeric(24,8) NOT NULL |
| state | text / text | NO | text NOT NULL |
| settled_amount | numeric / numeric | YES | numeric(24,8) |
| pricing_snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| pricing_snapshot_schema_version | smallint / int2 | NO | smallint NOT NULL |

Constraints:
- `llm_budget_res_pricing_ver_check`: `CHECK ((pricing_snapshot_schema_version >= 1))`
- `llm_budget_reservations_check`: `CHECK (((state = 'settled'::text) = (settled_amount IS NOT NULL)))`
- `llm_budget_reservations_check1`: `CHECK (((settled_amount >= (0)::numeric) AND (settled_amount <= upper_bound)))`
- `llm_budget_reservations_id_operation_id_key`: `UNIQUE (id, operation_id)`
- `llm_budget_reservations_operation_id_fkey`: `FOREIGN KEY (operation_id) REFERENCES llm_provider_calls(physical_call_id)`
- `llm_budget_reservations_operation_id_key`: `UNIQUE (operation_id)`
- `llm_budget_reservations_period_id_fkey`: `FOREIGN KEY (period_id) REFERENCES llm_budget_periods(id)`
- `llm_budget_reservations_pkey`: `PRIMARY KEY (id)`
- `llm_budget_reservations_upper_bound_check`: `CHECK ((upper_bound >= (0)::numeric))`

Indexes:
- `llm_budget_reservations_id_operation_id_key`: `CREATE UNIQUE INDEX llm_budget_reservations_id_operation_id_key ON public.llm_budget_reservations USING btree (id, operation_id)`
- `llm_budget_reservations_operation_id_key`: `CREATE UNIQUE INDEX llm_budget_reservations_operation_id_key ON public.llm_budget_reservations USING btree (operation_id)`
- `llm_budget_reservations_period_state_idx`: `CREATE INDEX llm_budget_reservations_period_state_idx ON public.llm_budget_reservations USING btree (period_id, state)`
- `llm_budget_reservations_pkey`: `CREATE UNIQUE INDEX llm_budget_reservations_pkey ON public.llm_budget_reservations USING btree (id)`

#### llm_call_scopes

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| provider_state | jsonb / jsonb | YES | jsonb |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| spend_scope_key | text / text | YES | text |

Constraints:
- `llm_call_scopes_expiry_check`: `CHECK (((expires_at IS NULL) OR (provider_state IS NOT NULL)))`
- `llm_call_scopes_physical_call_id_foreign`: `FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id) ON DELETE CASCADE`
- `llm_call_scopes_pkey`: `PRIMARY KEY (physical_call_id)`
- `llm_call_scopes_spend_scope_key_check`: `CHECK (((spend_scope_key IS NULL) OR ((char_length(spend_scope_key) >= 1) AND (char_length(spend_scope_key) <= 255))))`

Indexes:
- `llm_call_scopes_expires_at_idx`: `CREATE INDEX llm_call_scopes_expires_at_idx ON public.llm_call_scopes USING btree (expires_at) WHERE (expires_at IS NOT NULL)`
- `llm_call_scopes_pkey`: `CREATE UNIQUE INDEX llm_call_scopes_pkey ON public.llm_call_scopes USING btree (physical_call_id)`
- `llm_call_scopes_spend_scope_key_idx`: `CREATE INDEX llm_call_scopes_spend_scope_key_idx ON public.llm_call_scopes USING btree (spend_scope_key) WHERE (spend_scope_key IS NOT NULL)`

#### llm_context_caches

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| provider_id | bigint / int8 | NO | bigint NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| api_surface | text / text | NO | text NOT NULL |
| model | text / text | NO | text NOT NULL |
| system_hash | bytea / bytea | NO | bytea NOT NULL |
| schema_tool_policy_hash | bytea / bytea | NO | bytea NOT NULL |
| representation_hash | bytea / bytea | NO | bytea NOT NULL |
| content_ordering_hash | bytea / bytea | NO | bytea NOT NULL |
| provider_name | text / text | YES | text |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| creation_state | text / text | NO | text NOT NULL |
| creation_token | uuid / uuid | YES | uuid |
| creation_lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| cost | numeric / numeric | NO | numeric(24,8) NOT NULL |

Constraints:
- `llm_context_caches_check`: `CHECK (((creation_token IS NULL) = (creation_lease_until IS NULL)))`
- `llm_context_caches_check1`: `CHECK (((creation_state <> 'active'::text) OR ((provider_name IS NOT NULL) AND (expires_at IS NOT NULL))))`
- `llm_context_caches_content_ordering_hash_check`: `CHECK ((octet_length(content_ordering_hash) = 32))`
- `llm_context_caches_cost_check`: `CHECK ((cost >= (0)::numeric))`
- `llm_context_caches_creation_token_fkey`: `FOREIGN KEY (creation_token) REFERENCES llm_provider_calls(physical_call_id)`
- `llm_context_caches_identity_uq`: `UNIQUE (provider_id, account_id, api_surface, model, system_hash, schema_tool_policy_hash, representation_hash, content_ordering_hash)`
- `llm_context_caches_pkey`: `PRIMARY KEY (id)`
- `llm_context_caches_provider_id_fkey`: `FOREIGN KEY (provider_id) REFERENCES llm_providers(id)`
- `llm_context_caches_representation_hash_check`: `CHECK ((octet_length(representation_hash) = 32))`
- `llm_context_caches_schema_tool_policy_hash_check`: `CHECK ((octet_length(schema_tool_policy_hash) = 32))`
- `llm_context_caches_system_hash_check`: `CHECK ((octet_length(system_hash) = 32))`

Indexes:
- `llm_context_caches_identity_uq`: `CREATE UNIQUE INDEX llm_context_caches_identity_uq ON public.llm_context_caches USING btree (provider_id, account_id, api_surface, model, system_hash, schema_tool_policy_hash, representation_hash, content_ordering_hash)`
- `llm_context_caches_pkey`: `CREATE UNIQUE INDEX llm_context_caches_pkey ON public.llm_context_caches USING btree (id)`

#### llm_execution_targets

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| account_id | uuid / uuid | NO | uuid NOT NULL |
| model_id | bigint / int8 | NO | bigint NOT NULL |
| remote_model_id | text / text | NO | text NOT NULL |
| quota_group | text / text | NO | text NOT NULL |
| allowed_efforts | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| default_effort | text / text | YES | text |
| context_window_override | integer / int4 | YES | integer |
| capabilities_override | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| pricing_override | jsonb / jsonb | YES | jsonb |
| availability | text / text | NO | text DEFAULT 'ready'::text NOT NULL |
| cooldown_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| priority | integer / int4 | NO | integer DEFAULT 100 NOT NULL |
| catalog_revision | bigint / int8 | YES | bigint |
| is_available_remote | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| locally_enabled | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| synced_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_execution_targets_account_id_fkey`: `FOREIGN KEY (account_id) REFERENCES llm_accounts(id) ON DELETE CASCADE`
- `llm_execution_targets_account_id_model_id_key`: `UNIQUE (account_id, model_id)`
- `llm_execution_targets_availability_check`: `CHECK (((length(availability) >= 1) AND (length(availability) <= 32)))`
- `llm_execution_targets_context_window_override_check`: `CHECK (((context_window_override IS NULL) OR (context_window_override > 0)))`
- `llm_execution_targets_model_id_fkey`: `FOREIGN KEY (model_id) REFERENCES llm_models(id) ON DELETE RESTRICT`
- `llm_execution_targets_pkey`: `PRIMARY KEY (id)`
- `llm_execution_targets_quota_group_check`: `CHECK (((length(quota_group) >= 1) AND (length(quota_group) <= 64)))`
- `llm_execution_targets_remote_model_id_check`: `CHECK (((length(remote_model_id) >= 1) AND (length(remote_model_id) <= 128)))`

Indexes:
- `llm_execution_targets_account_id_model_id_key`: `CREATE UNIQUE INDEX llm_execution_targets_account_id_model_id_key ON public.llm_execution_targets USING btree (account_id, model_id)`
- `llm_execution_targets_pkey`: `CREATE UNIQUE INDEX llm_execution_targets_pkey ON public.llm_execution_targets USING btree (id)`
- `llm_execution_targets_route_idx`: `CREATE INDEX llm_execution_targets_route_idx ON public.llm_execution_targets USING btree (model_id, locally_enabled, is_available_remote, availability, priority)`

#### llm_file_assets

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| provider_id | bigint / int8 | NO | bigint NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| api_surface | text / text | NO | text NOT NULL |
| content_hash | bytea / bytea | NO | bytea NOT NULL |
| mime | text / text | NO | text NOT NULL |
| provider_uri | text / text | YES | text |
| remote_file_id | text / text | YES | text |
| file_size_bytes | bigint / int8 | YES | bigint |
| state | text / text | NO | text NOT NULL |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| creation_token | uuid / uuid | YES | uuid |
| creation_lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `llm_file_assets_check`: `CHECK (((creation_token IS NULL) = (creation_lease_until IS NULL)))`
- `llm_file_assets_check1`: `CHECK (((state <> ALL (ARRAY['PROCESSING'::text, 'ACTIVE'::text])) OR ((provider_uri IS NOT NULL) AND (expires_at IS NOT NULL))))`
- `llm_file_assets_content_hash_check`: `CHECK ((octet_length(content_hash) = 32))`
- `llm_file_assets_creation_token_fkey`: `FOREIGN KEY (creation_token) REFERENCES llm_provider_calls(physical_call_id)`
- `llm_file_assets_file_size_bytes_check`: `CHECK (((file_size_bytes IS NULL) OR (file_size_bytes > 0)))`
- `llm_file_assets_identity_uq`: `UNIQUE (provider_id, account_id, api_surface, content_hash, mime)`
- `llm_file_assets_pkey`: `PRIMARY KEY (id)`
- `llm_file_assets_provider_id_fkey`: `FOREIGN KEY (provider_id) REFERENCES llm_providers(id)`

Indexes:
- `llm_file_assets_identity_uq`: `CREATE UNIQUE INDEX llm_file_assets_identity_uq ON public.llm_file_assets USING btree (provider_id, account_id, api_surface, content_hash, mime)`
- `llm_file_assets_pkey`: `CREATE UNIQUE INDEX llm_file_assets_pkey ON public.llm_file_assets USING btree (id)`

#### llm_financial_actions

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| currency | text / text | NO | text NOT NULL |
| physical_call_id | uuid / uuid | YES | uuid |
| action | text / text | NO | text NOT NULL |
| actor | text / text | NO | text NOT NULL |
| reason | text / text | NO | text NOT NULL |
| details | jsonb / jsonb | NO | jsonb NOT NULL |
| details_schema_version | smallint / int2 | NO | smallint NOT NULL |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_financial_actions_account_id_currency_fkey`: `FOREIGN KEY (account_id, currency) REFERENCES llm_budget_accounts(account_id, currency)`
- `llm_financial_actions_actor_check`: `CHECK ((length(actor) > 0))`
- `llm_financial_actions_details_schema_version_check`: `CHECK ((details_schema_version = 1))`
- `llm_financial_actions_physical_call_id_fkey`: `FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id)`
- `llm_financial_actions_pkey`: `PRIMARY KEY (id)`
- `llm_financial_actions_reason_check`: `CHECK ((length(reason) > 0))`

Indexes:
- `llm_financial_actions_pkey`: `CREATE UNIQUE INDEX llm_financial_actions_pkey ON public.llm_financial_actions USING btree (id)`

#### llm_models

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| model_key | text / text | NO | text NOT NULL |
| vendor | text / text | NO | text NOT NULL |
| display_name | text / text | NO | text NOT NULL |
| complexity_tier | text / text | NO | text NOT NULL |
| context_window_tokens | integer / int4 | NO | integer NOT NULL |
| long_context_threshold_tokens | integer / int4 | YES | integer |
| max_output_tokens | integer / int4 | NO | integer NOT NULL |
| allowed_efforts | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| default_effort | text / text | YES | text |
| capabilities | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| pricing | jsonb / jsonb | NO | jsonb NOT NULL |
| knowledge_cutoff_date | date / date | YES | date |
| eol_date | date / date | YES | date |
| successor_model_key | text / text | YES | text |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| sort_order | integer / int4 | NO | integer DEFAULT 100 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_models_complexity_tier_check`: `CHECK (((length(complexity_tier) >= 1) AND (length(complexity_tier) <= 32)))`
- `llm_models_context_window_tokens_check`: `CHECK ((context_window_tokens > 0))`
- `llm_models_display_name_check`: `CHECK (((length(display_name) >= 1) AND (length(display_name) <= 128)))`
- `llm_models_long_context_threshold_tokens_check`: `CHECK (((long_context_threshold_tokens IS NULL) OR (long_context_threshold_tokens > 0)))`
- `llm_models_max_output_tokens_check`: `CHECK ((max_output_tokens > 0))`
- `llm_models_model_key_check`: `CHECK ((model_key ~ '^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$'::text))`
- `llm_models_model_key_key`: `UNIQUE (model_key)`
- `llm_models_pkey`: `PRIMARY KEY (id)`
- `llm_models_vendor_check`: `CHECK (((length(vendor) >= 1) AND (length(vendor) <= 32)))`

Indexes:
- `llm_models_model_key_key`: `CREATE UNIQUE INDEX llm_models_model_key_key ON public.llm_models USING btree (model_key)`
- `llm_models_pkey`: `CREATE UNIQUE INDEX llm_models_pkey ON public.llm_models USING btree (id)`
- `llm_models_vendor_tier_idx`: `CREATE INDEX llm_models_vendor_tier_idx ON public.llm_models USING btree (vendor, complexity_tier, is_active, sort_order)`

#### llm_parsing_dictionaries

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | text / text | NO | text NOT NULL |
| document_type | text / text | NO | text DEFAULT 'any'::text NOT NULL |
| applies_to_steps | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| kind | text / text | NO | text NOT NULL |
| title | text / text | NO | text NOT NULL |
| description | text / text | YES | text |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| sort_order | integer / int4 | NO | integer DEFAULT 100 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_parsing_dictionaries_code_key`: `UNIQUE (code)`
- `llm_parsing_dictionaries_pkey`: `PRIMARY KEY (id)`

Indexes:
- `llm_parsing_dictionaries_code_key`: `CREATE UNIQUE INDEX llm_parsing_dictionaries_code_key ON public.llm_parsing_dictionaries USING btree (code)`
- `llm_parsing_dictionaries_pkey`: `CREATE UNIQUE INDEX llm_parsing_dictionaries_pkey ON public.llm_parsing_dictionaries USING btree (id)`

#### llm_parsing_dictionary_entries

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| dictionary_id | bigint / int8 | NO | bigint NOT NULL |
| canonical_key | text / text | NO | text NOT NULL |
| description | text / text | YES | text |
| aliases | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| match_mode | text / text | NO | text DEFAULT 'semantic'::text NOT NULL |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| sort_order | integer / int4 | NO | integer DEFAULT 100 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_parsing_dictionary_entries_dictionary_id_canonical_key_key`: `UNIQUE (dictionary_id, canonical_key)`
- `llm_parsing_dictionary_entries_dictionary_id_fkey`: `FOREIGN KEY (dictionary_id) REFERENCES llm_parsing_dictionaries(id) ON DELETE CASCADE`
- `llm_parsing_dictionary_entries_pkey`: `PRIMARY KEY (id)`

Indexes:
- `llm_parsing_dict_entries_active_idx`: `CREATE INDEX llm_parsing_dict_entries_active_idx ON public.llm_parsing_dictionary_entries USING btree (dictionary_id, is_active, sort_order, canonical_key)`
- `llm_parsing_dictionary_entries_dictionary_id_canonical_key_key`: `CREATE UNIQUE INDEX llm_parsing_dictionary_entries_dictionary_id_canonical_key_key ON public.llm_parsing_dictionary_entries USING btree (dictionary_id, canonical_key)`
- `llm_parsing_dictionary_entries_pkey`: `CREATE UNIQUE INDEX llm_parsing_dictionary_entries_pkey ON public.llm_parsing_dictionary_entries USING btree (id)`

#### llm_prompts

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| scope_key | text / text | NO | text NOT NULL |
| key | text / text | NO | text NOT NULL |
| step | text / text | NO | text NOT NULL |
| content | text / text | NO | text NOT NULL |
| version | integer / int4 | NO | integer NOT NULL |
| priority | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| is_protected | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `llm_prompts_pkey`: `PRIMARY KEY (id)`
- `llm_prompts_scope_key_key_version_unique`: `UNIQUE (scope_key, key, version)`

Indexes:
- `llm_prompts_pkey`: `CREATE UNIQUE INDEX llm_prompts_pkey ON public.llm_prompts USING btree (id)`
- `llm_prompts_scope_key_key_version_unique`: `CREATE UNIQUE INDEX llm_prompts_scope_key_key_version_unique ON public.llm_prompts USING btree (scope_key, key, version)`

#### llm_provider_calls

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| logical_request_id | uuid / uuid | NO | uuid NOT NULL |
| ordinal | bigint / int8 | NO | bigint NOT NULL |
| provider_id | bigint / int8 | NO | bigint NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| api_surface | text / text | NO | text NOT NULL |
| model | text / text | NO | text NOT NULL |
| resolved_model_version | text / text | YES | text |
| request_epoch | bigint / int8 | NO | bigint NOT NULL |
| owner_attempt_id | uuid / uuid | NO | uuid NOT NULL |
| owner_work_generation | bigint / int8 | NO | bigint NOT NULL |
| send_authorization_token | uuid / uuid | NO | uuid NOT NULL |
| send_claimed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| sent_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| response_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| wire_fingerprint | bytea / bytea | YES | bytea |
| http_status | smallint / int2 | YES | smallint |
| finish_reason | text / text | YES | text |
| usage_status | text / text | NO | text NOT NULL |
| usage | jsonb / jsonb | YES | jsonb |
| usage_schema_version | smallint / int2 | YES | smallint |
| cost_estimate | numeric / numeric | NO | numeric(24,8) NOT NULL |
| cost_actual | numeric / numeric | YES | numeric(24,8) |
| receipt_id | uuid / uuid | YES | uuid |
| receipt_state | text / text | NO | text NOT NULL |
| receipt_upload_key | text / text | NO | text NOT NULL |
| receipt_disk | text / text | YES | text |
| receipt_key | text / text | YES | text |
| receipt_hash | bytea / bytea | YES | bytea |
| receipt_schema_version | smallint / int2 | YES | smallint |
| reservation_id | uuid / uuid | NO | uuid NOT NULL |
| outcome | text / text | YES | text |
| charge_evidence | text / text | YES | text |
| failure_code | text / text | YES | text |
| timeout_phase | text / text | YES | text |

Constraints:
- `llm_provider_calls_check`: `CHECK (((usage IS NULL) = (usage_schema_version IS NULL)))`
- `llm_provider_calls_check1`: `CHECK (((receipt_key IS NULL) = (receipt_hash IS NULL)))`
- `llm_provider_calls_check2`: `CHECK (((receipt_key IS NULL) = (receipt_schema_version IS NULL)))`
- `llm_provider_calls_check3`: `CHECK (((receipt_state = 'verified'::text) = (receipt_key IS NOT NULL)))`
- `llm_provider_calls_check4`: `CHECK (((receipt_state <> ALL (ARRAY['verified'::text, 'unknown'::text])) OR (send_claimed_at IS NOT NULL)))`
- `llm_provider_calls_check5`: `CHECK (((receipt_state <> 'not_sent'::text) OR ((send_claimed_at IS NULL) AND (cost_actual = (0)::numeric))))`
- `llm_provider_calls_check6`: `CHECK (((receipt_key IS NULL) OR (receipt_key = receipt_upload_key)))`
- `llm_provider_calls_cost_actual_check`: `CHECK ((cost_actual >= (0)::numeric))`
- `llm_provider_calls_cost_estimate_check`: `CHECK ((cost_estimate >= (0)::numeric))`
- `llm_provider_calls_failure_code_check`: `CHECK (((failure_code IS NULL) OR (failure_code ~ '^[a-z][a-z0-9_.]{0,63}$'::text)))`
- `llm_provider_calls_http_status_check`: `CHECK (((http_status >= 100) AND (http_status <= 599)))`
- `llm_provider_calls_logical_request_id_fkey`: `FOREIGN KEY (logical_request_id) REFERENCES llm_provider_requests(logical_request_id)`
- `llm_provider_calls_logical_request_id_ordinal_key`: `UNIQUE (logical_request_id, ordinal)`
- `llm_provider_calls_ordinal_check`: `CHECK ((ordinal >= 1))`
- `llm_provider_calls_owner_work_generation_check`: `CHECK ((owner_work_generation >= 1))`
- `llm_provider_calls_physical_call_id_logical_request_id_key`: `UNIQUE (physical_call_id, logical_request_id)`
- `llm_provider_calls_pkey`: `PRIMARY KEY (physical_call_id)`
- `llm_provider_calls_provider_id_fkey`: `FOREIGN KEY (provider_id) REFERENCES llm_providers(id)`
- `llm_provider_calls_receipt_hash_check`: `CHECK ((octet_length(receipt_hash) = 32))`
- `llm_provider_calls_receipt_id_key`: `UNIQUE (receipt_id)`
- `llm_provider_calls_receipt_schema_version_check`: `CHECK ((receipt_schema_version = 1))`
- `llm_provider_calls_receipt_upload_key_key`: `UNIQUE (receipt_upload_key)`
- `llm_provider_calls_request_epoch_check`: `CHECK ((request_epoch >= 1))`
- `llm_provider_calls_reservation_fk`: `FOREIGN KEY (reservation_id, physical_call_id) REFERENCES llm_budget_reservations(id, operation_id) DEFERRABLE INITIALLY DEFERRED`
- `llm_provider_calls_reservation_id_key`: `UNIQUE (reservation_id)`
- `llm_provider_calls_timeout_phase_check`: `CHECK (((timeout_phase IS NULL) OR (timeout_phase = ANY (ARRAY['connect'::text, 'tls'::text, 'response'::text, 'unknown'::text]))))`
- `llm_provider_calls_usage_schema_version_check`: `CHECK ((usage_schema_version > 0))`
- `llm_provider_calls_wire_fingerprint_check`: `CHECK ((octet_length(wire_fingerprint) = 32))`

Indexes:
- `llm_calls_failure_call_idx`: `CREATE INDEX llm_calls_failure_call_idx ON public.llm_provider_calls USING btree (failure_code, physical_call_id) WHERE (failure_code IS NOT NULL)`
- `llm_provider_calls_account_idx`: `CREATE INDEX llm_provider_calls_account_idx ON public.llm_provider_calls USING btree (account_id, logical_request_id)`
- `llm_provider_calls_logical_request_id_ordinal_key`: `CREATE UNIQUE INDEX llm_provider_calls_logical_request_id_ordinal_key ON public.llm_provider_calls USING btree (logical_request_id, ordinal)`
- `llm_provider_calls_physical_call_id_logical_request_id_key`: `CREATE UNIQUE INDEX llm_provider_calls_physical_call_id_logical_request_id_key ON public.llm_provider_calls USING btree (physical_call_id, logical_request_id)`
- `llm_provider_calls_pkey`: `CREATE UNIQUE INDEX llm_provider_calls_pkey ON public.llm_provider_calls USING btree (physical_call_id)`
- `llm_provider_calls_receipt_id_key`: `CREATE UNIQUE INDEX llm_provider_calls_receipt_id_key ON public.llm_provider_calls USING btree (receipt_id)`
- `llm_provider_calls_receipt_upload_key_key`: `CREATE UNIQUE INDEX llm_provider_calls_receipt_upload_key_key ON public.llm_provider_calls USING btree (receipt_upload_key)`
- `llm_provider_calls_reservation_id_key`: `CREATE UNIQUE INDEX llm_provider_calls_reservation_id_key ON public.llm_provider_calls USING btree (reservation_id)`
- `llm_provider_calls_send_time_idx`: `CREATE INDEX llm_provider_calls_send_time_idx ON public.llm_provider_calls USING btree (COALESCE(sent_at, send_claimed_at))`

#### llm_provider_requests

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| logical_request_id | uuid / uuid | NO | uuid NOT NULL |
| logical_key | bytea / bytea | NO | bytea NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| input_hash | bytea / bytea | NO | bytea NOT NULL |
| purpose | text / text | NO | text NOT NULL |
| semantic_reask_ordinal | bigint / int8 | NO | bigint NOT NULL |
| replay_intent_id | uuid / uuid | NO | uuid NOT NULL |
| replay_of | uuid / uuid | YES | uuid |
| command_id | uuid / uuid | YES | uuid |
| replay_actor | text / text | YES | text |
| replay_reason | text / text | YES | text |
| state | text / text | NO | text NOT NULL |
| request_epoch | bigint / int8 | NO | bigint NOT NULL |
| idempotency_key | text / text | YES | text |
| consumer_correlation_id | text / text | NO | text NOT NULL |
| reservation_amount | numeric / numeric | NO | numeric(24,8) DEFAULT 0 NOT NULL |
| context_json | jsonb / jsonb | NO | jsonb NOT NULL |
| context_schema_version | smallint / int2 | NO | smallint NOT NULL |
| max_physical_attempts | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `llm_provider_requests_check`: `CHECK (((replay_of IS NULL) = (command_id IS NULL)))`
- `llm_provider_requests_check1`: `CHECK (((command_id IS NULL) = (replay_actor IS NULL)))`
- `llm_provider_requests_check2`: `CHECK (((command_id IS NULL) = (replay_reason IS NULL)))`
- `llm_provider_requests_command_id_key`: `UNIQUE (command_id)`
- `llm_provider_requests_context_schema_version_check`: `CHECK ((context_schema_version = 1))`
- `llm_provider_requests_input_hash_check`: `CHECK ((octet_length(input_hash) = 32))`
- `llm_provider_requests_logical_key_check`: `CHECK ((octet_length(logical_key) = 32))`
- `llm_provider_requests_logical_key_key`: `UNIQUE (logical_key)`
- `llm_provider_requests_max_physical_attempts_check`: `CHECK (((max_physical_attempts >= 1) AND (max_physical_attempts <= 10)))`
- `llm_provider_requests_pkey`: `PRIMARY KEY (logical_request_id)`
- `llm_provider_requests_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `llm_provider_requests_replay_of_fkey`: `FOREIGN KEY (replay_of) REFERENCES llm_provider_requests(logical_request_id)`
- `llm_provider_requests_request_epoch_check`: `CHECK ((request_epoch >= 1))`
- `llm_provider_requests_reservation_amount_check`: `CHECK ((reservation_amount >= (0)::numeric))`
- `llm_provider_requests_semantic_reask_ordinal_check`: `CHECK (((semantic_reask_ordinal >= 0) AND (semantic_reask_ordinal <= 5)))`

Indexes:
- `llm_provider_requests_command_id_key`: `CREATE UNIQUE INDEX llm_provider_requests_command_id_key ON public.llm_provider_requests USING btree (command_id)`
- `llm_provider_requests_logical_key_key`: `CREATE UNIQUE INDEX llm_provider_requests_logical_key_key ON public.llm_provider_requests USING btree (logical_key)`
- `llm_provider_requests_pkey`: `CREATE UNIQUE INDEX llm_provider_requests_pkey ON public.llm_provider_requests USING btree (logical_request_id)`
- `llm_provider_requests_unknown_state_idx`: `CREATE INDEX llm_provider_requests_unknown_state_idx ON public.llm_provider_requests USING btree (logical_request_id) WHERE (state = ANY (ARRAY['unknown'::text, 'abandoned_unknown'::text]))`

#### llm_providers

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | text / text | NO | text NOT NULL |
| driver | text / text | NO | text NOT NULL |
| transport_kind | text / text | NO | text NOT NULL |
| base_url | text / text | YES | text |
| connection_config | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_providers_code_check`: `CHECK ((code ~ '^[a-z0-9][a-z0-9_-]{0,63}$'::text))`
- `llm_providers_code_key`: `UNIQUE (code)`
- `llm_providers_driver_check`: `CHECK (((length(driver) >= 1) AND (length(driver) <= 64)))`
- `llm_providers_pkey`: `PRIMARY KEY (id)`
- `llm_providers_transport_kind_check`: `CHECK (((length(transport_kind) >= 1) AND (length(transport_kind) <= 32)))`

Indexes:
- `llm_providers_code_key`: `CREATE UNIQUE INDEX llm_providers_code_key ON public.llm_providers USING btree (code)`
- `llm_providers_pkey`: `CREATE UNIQUE INDEX llm_providers_pkey ON public.llm_providers USING btree (id)`

#### llm_routing_policies

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| scope_key | text / text | NO | text NOT NULL |
| purpose | text / text | NO | text NOT NULL |
| complexity_tier | text / text | NO | text DEFAULT 'any'::text NOT NULL |
| priority | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| model_id | bigint / int8 | NO | bigint NOT NULL |
| preferred_execution_via | text / text | YES | text |
| pinned_account_id | uuid / uuid | YES | uuid |
| input_mode | text / text | NO | text NOT NULL |
| service_tier | text / text | NO | text DEFAULT 'standard'::text NOT NULL |
| effort | text / text | YES | text |
| max_output_tokens | integer / int4 | YES | integer |
| max_cost_usd_micros | bigint / int8 | YES | bigint |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| criteria | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| criteria_schema_version | smallint / int2 | NO | smallint DEFAULT 1 NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |

Constraints:
- `llm_routing_policies_complexity_tier_check`: `CHECK (((length(complexity_tier) >= 1) AND (length(complexity_tier) <= 32)))`
- `llm_routing_policies_criteria_check`: `CHECK (((jsonb_typeof(criteria) = 'object'::text) AND CASE WHEN (criteria ? 'min_pages'::text) THEN ((jsonb_typeof((criteria -> 'min_pages'::text)) = 'number'::text) AND ((criteria ->> 'min_pages'::text) ~ '^[0-9]{1,9}$'::text)) ELSE true END AND CASE WHEN (criteria ? 'max_pages'::text) THEN ((jsonb_typeof((criteria -> 'max_pages'::text)) = 'number'::text) AND ((criteria ->> 'max_pages'::text) ~ '^[0-9]{1,9}$'::text)) ELSE true END AND CASE WHEN (criteria ? 'requires_raw_pdf_vision'::text) THEN (jsonb_typeof((criteria -> 'requires_raw_pdf_vision'::text)) = 'boolean'::text) ELSE true END AND CASE WHEN (((criteria ->> 'min_pages'::text) ~ '^[0-9]{1,9}$'::text) AND ((criteria ->> 'max_pages'::text) ~ '^[0-9]{1,9}$'::text)) THEN (((criteria ->> 'min_pages'::text))::integer <= ((criteria ->> 'max_pages'::text))::integer) ELSE true END))`
- `llm_routing_policies_criteria_schema_version_check`: `CHECK ((criteria_schema_version = 1))`
- `llm_routing_policies_input_mode_check`: `CHECK (((length(input_mode) >= 1) AND (length(input_mode) <= 64)))`
- `llm_routing_policies_max_cost_usd_micros_check`: `CHECK (((max_cost_usd_micros IS NULL) OR (max_cost_usd_micros > 0)))`
- `llm_routing_policies_max_output_tokens_check`: `CHECK (((max_output_tokens IS NULL) OR (max_output_tokens > 0)))`
- `llm_routing_policies_model_id_fkey`: `FOREIGN KEY (model_id) REFERENCES llm_models(id) ON DELETE RESTRICT`
- `llm_routing_policies_pinned_account_id_fkey`: `FOREIGN KEY (pinned_account_id) REFERENCES llm_accounts(id) ON DELETE SET NULL`
- `llm_routing_policies_pkey`: `PRIMARY KEY (id)`
- `llm_routing_policies_purpose_check`: `CHECK (((length(purpose) >= 1) AND (length(purpose) <= 64)))`
- `llm_routing_policies_scope_key_check`: `CHECK (((length(scope_key) >= 1) AND (length(scope_key) <= 64)))`
- `llm_routing_policies_scope_uq`: `UNIQUE NULLS NOT DISTINCT (scope_key, purpose, complexity_tier, priority)`

Indexes:
- `llm_routing_policies_lookup_idx`: `CREATE INDEX llm_routing_policies_lookup_idx ON public.llm_routing_policies USING btree (scope_key, purpose, complexity_tier, is_active, priority)`
- `llm_routing_policies_pkey`: `CREATE UNIQUE INDEX llm_routing_policies_pkey ON public.llm_routing_policies USING btree (id)`
- `llm_routing_policies_scope_uq`: `CREATE UNIQUE INDEX llm_routing_policies_scope_uq ON public.llm_routing_policies USING btree (scope_key, purpose, complexity_tier, priority) NULLS NOT DISTINCT`

#### migrations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | integer / int4 | NO | integer NOT NULL |
| migration | character varying / varchar | NO | character varying(255) NOT NULL |
| batch | integer / int4 | NO | integer NOT NULL |

Constraints:
- `migrations_pkey`: `PRIMARY KEY (id)`

Indexes:
- `migrations_pkey`: `CREATE UNIQUE INDEX migrations_pkey ON public.migrations USING btree (id)`

#### org_organization_identifiers

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| organization_id | bigint / int8 | NO | bigint NOT NULL |
| platform_code | character varying / varchar | NO | character varying(64) NOT NULL |
| type | character varying / varchar | NO | character varying(64) NOT NULL |
| value | character varying / varchar | NO | character varying(255) NOT NULL |

Constraints:
- `org_identifier_identity_unique`: `UNIQUE (platform_code, type, value)`
- `org_identifier_owner_type_unique`: `UNIQUE (organization_id, platform_code, type)`
- `org_organization_identifiers_organization_id_foreign`: `FOREIGN KEY (organization_id) REFERENCES org_organizations(id) ON DELETE CASCADE`
- `org_organization_identifiers_pkey`: `PRIMARY KEY (id)`

Indexes:
- `org_identifier_identity_unique`: `CREATE UNIQUE INDEX org_identifier_identity_unique ON public.org_organization_identifiers USING btree (platform_code, type, value)`
- `org_identifier_owner_type_unique`: `CREATE UNIQUE INDEX org_identifier_owner_type_unique ON public.org_organization_identifiers USING btree (organization_id, platform_code, type)`
- `org_organization_identifiers_pkey`: `CREATE UNIQUE INDEX org_organization_identifiers_pkey ON public.org_organization_identifiers USING btree (id)`

#### org_organizations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| inn | character varying / varchar | YES | character varying(255) |
| kpp | character varying / varchar | YES | character varying(255) |
| ogrn | character varying / varchar | YES | character varying(255) |
| full_name | character varying / varchar | NO | character varying(255) NOT NULL |
| short_name | character varying / varchar | YES | character varying(255) |
| address_raw | text / text | YES | text |
| region_code | character varying / varchar | YES | character varying(255) |
| phone | character varying / varchar | YES | character varying(255) |
| email | character varying / varchar | YES | character varying(255) |
| attributes | jsonb / jsonb | YES | jsonb |
| attributes_observed_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `org_organizations_pkey`: `PRIMARY KEY (id)`
- `org_organizations_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `org_organizations_inn_index`: `CREATE INDEX org_organizations_inn_index ON public.org_organizations USING btree (inn)`
- `org_organizations_inn_kpp_unique`: `CREATE UNIQUE INDEX org_organizations_inn_kpp_unique ON public.org_organizations USING btree (inn, kpp) NULLS NOT DISTINCT WHERE (inn IS NOT NULL)`
- `org_organizations_pkey`: `CREATE UNIQUE INDEX org_organizations_pkey ON public.org_organizations USING btree (id)`
- `org_organizations_region_code_index`: `CREATE INDEX org_organizations_region_code_index ON public.org_organizations USING btree (region_code)`
- `org_organizations_uuid_unique`: `CREATE UNIQUE INDEX org_organizations_uuid_unique ON public.org_organizations USING btree (uuid)`

#### password_reset_tokens

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| email | character varying / varchar | NO | character varying(255) NOT NULL |
| token | character varying / varchar | NO | character varying(255) NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `password_reset_tokens_pkey`: `PRIMARY KEY (email)`

Indexes:
- `password_reset_tokens_pkey`: `CREATE UNIQUE INDEX password_reset_tokens_pkey ON public.password_reset_tokens USING btree (email)`

#### prc_acquisition_schedules

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| profile_id | bigint / int8 | NO | bigint NOT NULL |
| acquisition_kind | text / text | NO | text NOT NULL |
| cron | text / text | NO | text NOT NULL |
| timezone | text / text | NO | text NOT NULL |
| profile_version | bigint / int8 | NO | bigint NOT NULL |
| next_due_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_acquisition_schedules_cron_check`: `CHECK (((length(cron) >= 1) AND (length(cron) <= 200)))`
- `prc_acquisition_schedules_pkey`: `PRIMARY KEY (profile_id, acquisition_kind)`
- `prc_acquisition_schedules_profile_id_fkey`: `FOREIGN KEY (profile_id) REFERENCES prc_crawlers(id)`
- `prc_acquisition_schedules_profile_version_check`: `CHECK ((profile_version > 0))`
- `prc_acquisition_schedules_timezone_check`: `CHECK (((length(timezone) >= 1) AND (length(timezone) <= 100)))`

Indexes:
- `prc_acquisition_schedules_due_idx`: `CREATE INDEX prc_acquisition_schedules_due_idx ON public.prc_acquisition_schedules USING btree (next_due_at, profile_id, acquisition_kind)`
- `prc_acquisition_schedules_pkey`: `CREATE UNIQUE INDEX prc_acquisition_schedules_pkey ON public.prc_acquisition_schedules USING btree (profile_id, acquisition_kind)`

#### prc_adapter_health

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| capability | text / text | NO | text NOT NULL |
| adapter_version | text / text | NO | text NOT NULL |
| contract_version | text / text | NO | text NOT NULL |
| state | text / text | NO | text NOT NULL |
| health_epoch | bigint / int8 | NO | bigint NOT NULL |
| state_version | bigint / int8 | NO | bigint NOT NULL |
| reason_code | text / text | YES | text |
| last_success_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_failure_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| open_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| probe_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| stable_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| recent_openings | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `prc_adapter_health_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `prc_adapter_health_pkey`: `PRIMARY KEY (id)`
- `prc_adapter_health_platform_id_capability_adapter_version_c_key`: `UNIQUE (platform_id, capability, adapter_version, contract_version)`
- `prc_adapter_health_platform_id_fkey`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_adapter_health_recent_openings_check`: `CHECK ((recent_openings >= 0))`
- `prc_adapter_health_state_version_check`: `CHECK ((state_version >= 1))`

Indexes:
- `prc_adapter_health_pkey`: `CREATE UNIQUE INDEX prc_adapter_health_pkey ON public.prc_adapter_health USING btree (id)`
- `prc_adapter_health_platform_id_capability_adapter_version_c_key`: `CREATE UNIQUE INDEX prc_adapter_health_platform_id_capability_adapter_version_c_key ON public.prc_adapter_health USING btree (platform_id, capability, adapter_version, contract_version)`

#### prc_admission_groups

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| dispatch_generation | bigint / int8 | NO | bigint NOT NULL |
| required_lane_set_hash | bytea / bytea | NO | bytea NOT NULL |
| attempt_id | uuid / uuid | YES | uuid |
| state | text / text | NO | text NOT NULL |
| version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| admitted_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| released_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| release_reason | text / text | YES | text |

Constraints:
- `prc_admission_groups_attempt_id_fkey`: `FOREIGN KEY (attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_admission_groups_dispatch_generation_check`: `CHECK ((dispatch_generation >= 1))`
- `prc_admission_groups_pkey`: `PRIMARY KEY (id)`
- `prc_admission_groups_required_lane_set_hash_check`: `CHECK ((octet_length(required_lane_set_hash) = 32))`
- `prc_admission_groups_version_check`: `CHECK ((version >= 1))`
- `prc_admission_groups_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_admission_groups_active_work_unique`: `CREATE UNIQUE INDEX prc_admission_groups_active_work_unique ON public.prc_admission_groups USING btree (work_id) WHERE (state <> 'released'::text)`
- `prc_admission_groups_attempt_idx`: `CREATE INDEX prc_admission_groups_attempt_idx ON public.prc_admission_groups USING btree (attempt_id) WHERE (attempt_id IS NOT NULL)`
- `prc_admission_groups_pkey`: `CREATE UNIQUE INDEX prc_admission_groups_pkey ON public.prc_admission_groups USING btree (id)`
- `prc_admission_groups_retention_released_idx`: `CREATE INDEX prc_admission_groups_retention_released_idx ON public.prc_admission_groups USING btree (released_at, id) WHERE (released_at IS NOT NULL)`
- `prc_admission_groups_work_idx`: `CREATE INDEX prc_admission_groups_work_idx ON public.prc_admission_groups USING btree (work_id)`

#### prc_ai_analyses

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| analysis_run_id | uuid / uuid | YES | uuid |
| result | jsonb / jsonb | YES | jsonb |
| provider | text / text | YES | text |
| model | text / text | YES | text |
| prompt_tokens | integer / int4 | YES | integer |
| completion_tokens | integer / int4 | YES | integer |
| cached_tokens | integer / int4 | YES | integer |
| total_tokens | integer / int4 | YES | integer |
| cost_micros | bigint / int8 | YES | bigint |
| started_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| review_status | text / text | NO | text DEFAULT 'unreviewed'::text NOT NULL |
| reviewed_by | bigint / int8 | YES | bigint |
| reviewed_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| operator_comment | text / text | YES | text |
| parent_analysis_id | bigint / int8 | YES | bigint |
| superseded_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| document_type | text / text | YES | text |
| step | text / text | NO | text NOT NULL |
| status | text / text | NO | text NOT NULL |

Constraints:
- `prc_ai_analyses_analysis_run_fk`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_ai_analyses_document_type_check`: `CHECK ((document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text])))`
- `prc_ai_analyses_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_ai_analyses_parent_analysis_id_foreign`: `FOREIGN KEY (parent_analysis_id) REFERENCES prc_ai_analyses(id) ON DELETE SET NULL`
- `prc_ai_analyses_pkey`: `PRIMARY KEY (id)`
- `prc_ai_analyses_reviewed_by_foreign`: `FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL`
- `prc_ai_analyses_screening_result_schema_check`: `CHECK (((step <> 'screening'::text) OR (status <> 'succeeded'::text) OR (superseded_at IS NOT NULL) OR ((result IS NOT NULL) AND COALESCE(((result ->> 'schema_version'::text) = '2'::text), false) AND COALESCE((jsonb_typeof((result -> 'screening'::text)) = 'object'::text), false) AND COALESCE((jsonb_typeof((result -> 'decision'::text)) = 'object'::text), false))))`
- `prc_ai_analyses_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_ai_analyses_active_screening_cardinality_index`: `CREATE INDEX prc_ai_analyses_active_screening_cardinality_index ON public.prc_ai_analyses USING btree ((((result -> 'screening'::text) ->> 'estimate_cardinality'::text))) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_screening_disposition_index`: `CREATE INDEX prc_ai_analyses_active_screening_disposition_index ON public.prc_ai_analyses USING btree ((((result -> 'decision'::text) ->> 'disposition'::text))) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_screening_reason_index`: `CREATE INDEX prc_ai_analyses_active_screening_reason_index ON public.prc_ai_analyses USING btree ((((result -> 'decision'::text) ->> 'reason'::text))) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_screening_summary_search_index`: `CREATE INDEX prc_ai_analyses_active_screening_summary_search_index ON public.prc_ai_analyses USING gin (to_tsvector('russian'::regconfig, COALESCE((result #>> '{screening,summary}'::text[]), ''::text))) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_screening_tags_gin_index`: `CREATE INDEX prc_ai_analyses_active_screening_tags_gin_index ON public.prc_ai_analyses USING gin (((result #> '{screening,tags}'::text[]))) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_screening_type_index`: `CREATE INDEX prc_ai_analyses_active_screening_type_index ON public.prc_ai_analyses USING btree (document_type) WHERE ((step = 'screening'::text) AND (superseded_at IS NULL) AND ((result ->> 'schema_version'::text) = '2'::text))`
- `prc_ai_analyses_active_version_step_unique`: `CREATE UNIQUE INDEX prc_ai_analyses_active_version_step_unique ON public.prc_ai_analyses USING btree (document_version_id, step) WHERE (superseded_at IS NULL)`
- `prc_ai_analyses_analysis_run_id_index`: `CREATE INDEX prc_ai_analyses_analysis_run_id_index ON public.prc_ai_analyses USING btree (analysis_run_id)`
- `prc_ai_analyses_document_version_id_index`: `CREATE INDEX prc_ai_analyses_document_version_id_index ON public.prc_ai_analyses USING btree (document_version_id)`
- `prc_ai_analyses_parent_analysis_id_index`: `CREATE INDEX prc_ai_analyses_parent_analysis_id_index ON public.prc_ai_analyses USING btree (parent_analysis_id)`
- `prc_ai_analyses_pkey`: `CREATE UNIQUE INDEX prc_ai_analyses_pkey ON public.prc_ai_analyses USING btree (id)`
- `prc_ai_analyses_result_branch_reason_index`: `CREATE INDEX prc_ai_analyses_result_branch_reason_index ON public.prc_ai_analyses USING btree (((result ->> 'branch_reason'::text)))`
- `prc_ai_analyses_result_needs_review_index`: `CREATE INDEX prc_ai_analyses_result_needs_review_index ON public.prc_ai_analyses USING btree ((((result ->> 'needs_review'::text))::boolean))`
- `prc_ai_analyses_reviewed_by_index`: `CREATE INDEX prc_ai_analyses_reviewed_by_index ON public.prc_ai_analyses USING btree (reviewed_by)`
- `prc_ai_analyses_uuid_unique`: `CREATE UNIQUE INDEX prc_ai_analyses_uuid_unique ON public.prc_ai_analyses USING btree (uuid)`

#### prc_ai_corrections

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| analysis_id | bigint / int8 | NO | bigint NOT NULL |
| estimate_id | bigint / int8 | YES | bigint |
| document_type | text / text | NO | text NOT NULL |
| field_path | text / text | YES | text |
| reason | text / text | NO | text NOT NULL |
| content | text / text | NO | text NOT NULL |
| hint | text / text | YES | text |
| is_reusable | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| created_by | bigint / int8 | NO | bigint NOT NULL |
| applied_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_corrections_analysis_id_foreign`: `FOREIGN KEY (analysis_id) REFERENCES prc_ai_analyses(id) ON DELETE CASCADE`
- `prc_ai_corrections_created_by_foreign`: `FOREIGN KEY (created_by) REFERENCES users(id)`
- `prc_ai_corrections_document_type_check`: `CHECK ((document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text])))`
- `prc_ai_corrections_estimate_id_foreign`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id) ON DELETE SET NULL`
- `prc_ai_corrections_pkey`: `PRIMARY KEY (id)`
- `prc_ai_corrections_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_ai_corrections_analysis_id_index`: `CREATE INDEX prc_ai_corrections_analysis_id_index ON public.prc_ai_corrections USING btree (analysis_id)`
- `prc_ai_corrections_created_by_index`: `CREATE INDEX prc_ai_corrections_created_by_index ON public.prc_ai_corrections USING btree (created_by)`
- `prc_ai_corrections_estimate_id_index`: `CREATE INDEX prc_ai_corrections_estimate_id_index ON public.prc_ai_corrections USING btree (estimate_id)`
- `prc_ai_corrections_pkey`: `CREATE UNIQUE INDEX prc_ai_corrections_pkey ON public.prc_ai_corrections USING btree (id)`
- `prc_ai_corrections_uuid_unique`: `CREATE UNIQUE INDEX prc_ai_corrections_uuid_unique ON public.prc_ai_corrections USING btree (uuid)`

#### prc_ai_dataset_examples

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| fixture_id | bigint / int8 | YES | bigint |
| analysis_id | bigint / int8 | YES | bigint |
| document_type | text / text | NO | text NOT NULL |
| task | text / text | NO | text NOT NULL |
| gold | jsonb / jsonb | YES | jsonb |
| gold_ref | text / text | YES | text |
| source | text / text | NO | text NOT NULL |
| verified_by | bigint / int8 | YES | bigint |
| verified_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| version | integer / int4 | NO | integer DEFAULT 1 NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_dataset_examples_analysis_id_foreign`: `FOREIGN KEY (analysis_id) REFERENCES prc_ai_analyses(id) ON DELETE SET NULL`
- `prc_ai_dataset_examples_document_type_check`: `CHECK ((document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text])))`
- `prc_ai_dataset_examples_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_ai_dataset_examples_fixture_id_foreign`: `FOREIGN KEY (fixture_id) REFERENCES prc_ai_fixtures(id) ON DELETE SET NULL`
- `prc_ai_dataset_examples_pkey`: `PRIMARY KEY (id)`
- `prc_ai_dataset_examples_task_check`: `CHECK ((task = ANY (ARRAY['screening'::text, 'extraction'::text])))`
- `prc_ai_dataset_examples_verified_by_foreign`: `FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL`

Indexes:
- `prc_ai_dataset_examples_analysis_id_index`: `CREATE INDEX prc_ai_dataset_examples_analysis_id_index ON public.prc_ai_dataset_examples USING btree (analysis_id)`
- `prc_ai_dataset_examples_document_version_id_index`: `CREATE INDEX prc_ai_dataset_examples_document_version_id_index ON public.prc_ai_dataset_examples USING btree (document_version_id)`
- `prc_ai_dataset_examples_fixture_id_index`: `CREATE INDEX prc_ai_dataset_examples_fixture_id_index ON public.prc_ai_dataset_examples USING btree (fixture_id)`
- `prc_ai_dataset_examples_pkey`: `CREATE UNIQUE INDEX prc_ai_dataset_examples_pkey ON public.prc_ai_dataset_examples USING btree (id)`
- `prc_ai_dataset_examples_verified_by_index`: `CREATE INDEX prc_ai_dataset_examples_verified_by_index ON public.prc_ai_dataset_examples USING btree (verified_by)`

#### prc_ai_eval_results

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| eval_run_id | bigint / int8 | NO | bigint NOT NULL |
| dataset_example_id | bigint / int8 | NO | bigint NOT NULL |
| metric | text / text | NO | text NOT NULL |
| value | numeric / numeric | NO | numeric(18,6) NOT NULL |
| details | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_eval_results_dataset_example_id_foreign`: `FOREIGN KEY (dataset_example_id) REFERENCES prc_ai_dataset_examples(id)`
- `prc_ai_eval_results_eval_run_id_foreign`: `FOREIGN KEY (eval_run_id) REFERENCES prc_ai_eval_runs(id)`
- `prc_ai_eval_results_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_ai_eval_results_dataset_example_id_index`: `CREATE INDEX prc_ai_eval_results_dataset_example_id_index ON public.prc_ai_eval_results USING btree (dataset_example_id)`
- `prc_ai_eval_results_eval_run_id_index`: `CREATE INDEX prc_ai_eval_results_eval_run_id_index ON public.prc_ai_eval_results USING btree (eval_run_id)`
- `prc_ai_eval_results_pkey`: `CREATE UNIQUE INDEX prc_ai_eval_results_pkey ON public.prc_ai_eval_results USING btree (id)`

#### prc_ai_eval_runs

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_type | text / text | NO | text NOT NULL |
| task | text / text | NO | text NOT NULL |
| dataset_version | text / text | NO | text NOT NULL |
| provider | text / text | NO | text NOT NULL |
| model | text / text | NO | text NOT NULL |
| prompt_version_set | jsonb / jsonb | YES | jsonb |
| metrics | jsonb / jsonb | YES | jsonb |
| ci_status | text / text | NO | text NOT NULL |
| started_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_eval_runs_document_type_check`: `CHECK ((document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text, 'any'::text])))`
- `prc_ai_eval_runs_pkey`: `PRIMARY KEY (id)`
- `prc_ai_eval_runs_task_check`: `CHECK ((task = ANY (ARRAY['screening'::text, 'extraction'::text])))`

Indexes:
- `prc_ai_eval_runs_pkey`: `CREATE UNIQUE INDEX prc_ai_eval_runs_pkey ON public.prc_ai_eval_runs USING btree (id)`

#### prc_ai_fixtures

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | text / text | NO | text NOT NULL |
| document_type | text / text | NO | text NOT NULL |
| owner_document_type | text / text | NO | text NOT NULL |
| source_format | text / text | NO | text NOT NULL |
| storage_path | text / text | NO | text NOT NULL |
| disk | text / text | YES | text |
| sha256 | text / text | NO | text NOT NULL |
| size_bytes | bigint / int8 | NO | bigint NOT NULL |
| mime | text / text | NO | text NOT NULL |
| original_filename | text / text | NO | text NOT NULL |
| source_path | text / text | NO | text NOT NULL |
| generator | text / text | YES | text |
| cluster_id | text / text | YES | text |
| title | text / text | NO | text NOT NULL |
| quirks | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| type_profile | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| is_verified | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| document_id | bigint / int8 | YES | bigint |
| verified_by | bigint / int8 | YES | bigint |
| verified_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| notes | text / text | YES | text |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_fixtures_code_unique`: `UNIQUE (code)`
- `prc_ai_fixtures_document_id_foreign`: `FOREIGN KEY (document_id) REFERENCES prc_documents(id) ON DELETE SET NULL`
- `prc_ai_fixtures_document_id_unique`: `UNIQUE (document_id)`
- `prc_ai_fixtures_document_type_check`: `CHECK ((document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text])))`
- `prc_ai_fixtures_owner_document_type_check`: `CHECK ((owner_document_type = ANY (ARRAY['estimate'::text, 'tech_spec'::text, 'contract_draft'::text, 'protocol'::text, 'unknown'::text])))`
- `prc_ai_fixtures_pkey`: `PRIMARY KEY (id)`
- `prc_ai_fixtures_sha256_unique`: `UNIQUE (sha256)`
- `prc_ai_fixtures_verified_by_foreign`: `FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL`

Indexes:
- `prc_ai_fixtures_cluster_id_index`: `CREATE INDEX prc_ai_fixtures_cluster_id_index ON public.prc_ai_fixtures USING btree (cluster_id)`
- `prc_ai_fixtures_code_unique`: `CREATE UNIQUE INDEX prc_ai_fixtures_code_unique ON public.prc_ai_fixtures USING btree (code)`
- `prc_ai_fixtures_document_id_unique`: `CREATE UNIQUE INDEX prc_ai_fixtures_document_id_unique ON public.prc_ai_fixtures USING btree (document_id)`
- `prc_ai_fixtures_pkey`: `CREATE UNIQUE INDEX prc_ai_fixtures_pkey ON public.prc_ai_fixtures USING btree (id)`
- `prc_ai_fixtures_sha256_unique`: `CREATE UNIQUE INDEX prc_ai_fixtures_sha256_unique ON public.prc_ai_fixtures USING btree (sha256)`
- `prc_ai_fixtures_verified_by_index`: `CREATE INDEX prc_ai_fixtures_verified_by_index ON public.prc_ai_fixtures USING btree (verified_by)`
- `prc_fixtures_storage_gc_idx`: `CREATE INDEX prc_fixtures_storage_gc_idx ON public.prc_ai_fixtures USING btree (storage_path, disk)`

#### prc_ai_prompt_suggestions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| kind | text / text | NO | text NOT NULL |
| status | text / text | NO | text DEFAULT 'pending'::text NOT NULL |
| document_type | text / text | NO | text NOT NULL |
| analysis_step | text / text | YES | text |
| analysis_id | bigint / int8 | YES | bigint |
| fixture_id | bigint / int8 | YES | bigint |
| eval_run_id | bigint / int8 | YES | bigint |
| llm_call_id | uuid / uuid | YES | uuid |
| prompt_key | text / text | YES | text |
| prompt_step | text / text | YES | text |
| base_version | integer / int4 | YES | integer |
| proposed_content | text / text | YES | text |
| hint | text / text | YES | text |
| rationale | text / text | NO | text NOT NULL |
| evidence | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |
| decided_by | bigint / int8 | YES | bigint |
| decided_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| decision_note | text / text | YES | text |
| applied_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| applied_version | integer / int4 | YES | integer |
| reverted_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ai_prompt_suggestions_analysis_id_foreign`: `FOREIGN KEY (analysis_id) REFERENCES prc_ai_analyses(id) ON DELETE SET NULL`
- `prc_ai_prompt_suggestions_call_fk`: `FOREIGN KEY (llm_call_id) REFERENCES llm_provider_calls(physical_call_id)`
- `prc_ai_prompt_suggestions_decided_by_foreign`: `FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL`
- `prc_ai_prompt_suggestions_eval_run_id_foreign`: `FOREIGN KEY (eval_run_id) REFERENCES prc_ai_eval_runs(id) ON DELETE SET NULL`
- `prc_ai_prompt_suggestions_fixture_id_foreign`: `FOREIGN KEY (fixture_id) REFERENCES prc_ai_fixtures(id) ON DELETE SET NULL`
- `prc_ai_prompt_suggestions_pkey`: `PRIMARY KEY (id)`
- `prc_ai_prompt_suggestions_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_ai_prompt_suggestions_analysis_id_index`: `CREATE INDEX prc_ai_prompt_suggestions_analysis_id_index ON public.prc_ai_prompt_suggestions USING btree (analysis_id)`
- `prc_ai_prompt_suggestions_decided_by_index`: `CREATE INDEX prc_ai_prompt_suggestions_decided_by_index ON public.prc_ai_prompt_suggestions USING btree (decided_by)`
- `prc_ai_prompt_suggestions_eval_run_id_index`: `CREATE INDEX prc_ai_prompt_suggestions_eval_run_id_index ON public.prc_ai_prompt_suggestions USING btree (eval_run_id)`
- `prc_ai_prompt_suggestions_fixture_id_index`: `CREATE INDEX prc_ai_prompt_suggestions_fixture_id_index ON public.prc_ai_prompt_suggestions USING btree (fixture_id)`
- `prc_ai_prompt_suggestions_llm_call_id_index`: `CREATE INDEX prc_ai_prompt_suggestions_llm_call_id_index ON public.prc_ai_prompt_suggestions USING btree (llm_call_id)`
- `prc_ai_prompt_suggestions_pkey`: `CREATE UNIQUE INDEX prc_ai_prompt_suggestions_pkey ON public.prc_ai_prompt_suggestions USING btree (id)`
- `prc_ai_prompt_suggestions_prompt_key_index`: `CREATE INDEX prc_ai_prompt_suggestions_prompt_key_index ON public.prc_ai_prompt_suggestions USING btree (prompt_key)`
- `prc_ai_prompt_suggestions_status_index`: `CREATE INDEX prc_ai_prompt_suggestions_status_index ON public.prc_ai_prompt_suggestions USING btree (status)`
- `prc_ai_prompt_suggestions_uuid_unique`: `CREATE UNIQUE INDEX prc_ai_prompt_suggestions_uuid_unique ON public.prc_ai_prompt_suggestions USING btree (uuid)`

#### prc_analysis_chunks

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| run_id | uuid / uuid | NO | uuid NOT NULL |
| window_id | uuid / uuid | NO | uuid NOT NULL |
| window_key | text / text | NO | text NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| subrange_key | bytea / bytea | NO | bytea NOT NULL |
| output_ordinal | bigint / int8 | NO | bigint NOT NULL |
| output_ref | jsonb / jsonb | NO | jsonb NOT NULL |
| output_ref_schema_version | smallint / int2 | NO | smallint NOT NULL |
| output_hash | bytea / bytea | NO | bytea NOT NULL |
| canonical_rows | jsonb / jsonb | NO | jsonb NOT NULL |
| canonical_rows_schema_version | smallint / int2 | NO | smallint NOT NULL |
| provenance | jsonb / jsonb | NO | jsonb NOT NULL |
| provenance_schema_version | smallint / int2 | NO | smallint NOT NULL |
| completed_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_analysis_chunks_canonical_rows_schema_version_check`: `CHECK ((canonical_rows_schema_version > 0))`
- `prc_analysis_chunks_output_hash_check`: `CHECK ((octet_length(output_hash) = 32))`
- `prc_analysis_chunks_output_ordinal_check`: `CHECK ((output_ordinal >= 0))`
- `prc_analysis_chunks_output_ref_schema_version_check`: `CHECK ((output_ref_schema_version > 0))`
- `prc_analysis_chunks_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_chunks_provenance_schema_version_check`: `CHECK ((provenance_schema_version > 0))`
- `prc_analysis_chunks_recipe_fk`: `FOREIGN KEY (run_id, recipe_hash) REFERENCES prc_analysis_runs(id, recipe_hash)`
- `prc_analysis_chunks_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_analysis_chunks_run_id_fkey`: `FOREIGN KEY (run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_chunks_run_id_window_key_recipe_hash_subrange__key`: `UNIQUE (run_id, window_key, recipe_hash, subrange_key, output_ordinal)`
- `prc_analysis_chunks_subrange_key_check`: `CHECK ((octet_length(subrange_key) = 32))`
- `prc_analysis_chunks_window_id_fkey`: `FOREIGN KEY (window_id) REFERENCES prc_analysis_windows(id)`
- `prc_analysis_chunks_window_identity_fk`: `FOREIGN KEY (window_id, run_id, window_key) REFERENCES prc_analysis_windows(id, run_id, window_key)`

Indexes:
- `prc_analysis_chunks_pkey`: `CREATE UNIQUE INDEX prc_analysis_chunks_pkey ON public.prc_analysis_chunks USING btree (id)`
- `prc_analysis_chunks_run_id_window_key_recipe_hash_subrange__key`: `CREATE UNIQUE INDEX prc_analysis_chunks_run_id_window_key_recipe_hash_subrange__key ON public.prc_analysis_chunks USING btree (run_id, window_key, recipe_hash, subrange_key, output_ordinal)`
- `prc_chunks_output_gc_idx`: `CREATE INDEX prc_chunks_output_gc_idx ON public.prc_analysis_chunks USING btree (((output_ref ->> 'key'::text)), ((output_ref ->> 'disk'::text)))`

#### prc_analysis_document_results

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| remote_job_id | text / text | NO | text NOT NULL |
| source_blob_sha256 | bytea / bytea | NO | bytea NOT NULL |
| output_hash | bytea / bytea | NO | bytea NOT NULL |
| canonical_payload | jsonb / jsonb | NO | jsonb NOT NULL |
| canonical_payload_schema_version | smallint / int2 | NO | smallint NOT NULL |
| validation_summary | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| coverage_verified | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| completed_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_analysis_document_result_canonical_payload_schema_ver_check`: `CHECK ((canonical_payload_schema_version >= 1))`
- `prc_analysis_document_results_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id) ON DELETE RESTRICT`
- `prc_analysis_document_results_analysis_run_id_recipe_hash_fkey`: `FOREIGN KEY (analysis_run_id, recipe_hash) REFERENCES prc_analysis_runs(id, recipe_hash)`
- `prc_analysis_document_results_output_hash_check`: `CHECK ((octet_length(output_hash) = 32))`
- `prc_analysis_document_results_physical_call_id_fkey`: `FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id) ON DELETE RESTRICT`
- `prc_analysis_document_results_physical_call_id_key`: `UNIQUE (physical_call_id)`
- `prc_analysis_document_results_pkey`: `PRIMARY KEY (analysis_run_id)`
- `prc_analysis_document_results_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_analysis_document_results_source_blob_sha256_check`: `CHECK ((octet_length(source_blob_sha256) = 32))`

Indexes:
- `prc_analysis_document_results_physical_call_id_key`: `CREATE UNIQUE INDEX prc_analysis_document_results_physical_call_id_key ON public.prc_analysis_document_results USING btree (physical_call_id)`
- `prc_analysis_document_results_pkey`: `CREATE UNIQUE INDEX prc_analysis_document_results_pkey ON public.prc_analysis_document_results USING btree (analysis_run_id)`

#### prc_analysis_llm_requests

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| attempt_id | uuid / uuid | NO | uuid NOT NULL |
| logical_request_id | uuid / uuid | NO | uuid NOT NULL |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| expected_input_hash | bytea / bytea | NO | bytea NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| recovery_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |

Constraints:
- `prc_analysis_llm_requests_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_llm_requests_analysis_run_id_recipe_hash_fkey`: `FOREIGN KEY (analysis_run_id, recipe_hash) REFERENCES prc_analysis_runs(id, recipe_hash)`
- `prc_analysis_llm_requests_attempt_id_fkey`: `FOREIGN KEY (attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_analysis_llm_requests_expected_input_hash_check`: `CHECK ((octet_length(expected_input_hash) = 32))`
- `prc_analysis_llm_requests_logical_request_id_fkey`: `FOREIGN KEY (logical_request_id) REFERENCES llm_provider_requests(logical_request_id)`
- `prc_analysis_llm_requests_physical_call_id_fkey`: `FOREIGN KEY (physical_call_id) REFERENCES llm_provider_calls(physical_call_id)`
- `prc_analysis_llm_requests_physical_call_id_key`: `UNIQUE (physical_call_id)`
- `prc_analysis_llm_requests_physical_call_id_logical_request_fkey`: `FOREIGN KEY (physical_call_id, logical_request_id) REFERENCES llm_provider_calls(physical_call_id, logical_request_id)`
- `prc_analysis_llm_requests_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_llm_requests_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_analysis_llm_requests_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_analysis_llm_active_work`: `CREATE UNIQUE INDEX prc_analysis_llm_active_work ON public.prc_analysis_llm_requests USING btree (work_id) WHERE recovery_active`
- `prc_analysis_llm_requests_attempt_idx`: `CREATE INDEX prc_analysis_llm_requests_attempt_idx ON public.prc_analysis_llm_requests USING btree (attempt_id)`
- `prc_analysis_llm_requests_physical_call_id_key`: `CREATE UNIQUE INDEX prc_analysis_llm_requests_physical_call_id_key ON public.prc_analysis_llm_requests USING btree (physical_call_id)`
- `prc_analysis_llm_requests_pkey`: `CREATE UNIQUE INDEX prc_analysis_llm_requests_pkey ON public.prc_analysis_llm_requests USING btree (id)`
- `prc_analysis_llm_requests_run_call_idx`: `CREATE INDEX prc_analysis_llm_requests_run_call_idx ON public.prc_analysis_llm_requests USING btree (analysis_run_id, physical_call_id)`
- `prc_analysis_llm_work_idx`: `CREATE INDEX prc_analysis_llm_work_idx ON public.prc_analysis_llm_requests USING btree (work_id, attempt_id)`

#### prc_analysis_promotions

Retention: journal.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| selection_revision | bigint / int8 | NO | bigint NOT NULL |
| command_id | uuid / uuid | NO | uuid NOT NULL |
| from_run_id | uuid / uuid | YES | uuid |
| to_run_id | uuid / uuid | NO | uuid NOT NULL |
| to_publication_digest | bytea / bytea | NO | bytea NOT NULL |
| actor_id | bigint / int8 | YES | bigint |
| reason | text / text | NO | text NOT NULL |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_analysis_promotions_actor_id_fkey`: `FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL`
- `prc_analysis_promotions_command_id_key`: `UNIQUE (command_id)`
- `prc_analysis_promotions_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_analysis_promotions_from_run_id_fkey`: `FOREIGN KEY (from_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_promotions_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_promotions_reason_check`: `CHECK ((length(reason) > 0))`
- `prc_analysis_promotions_revision_unique`: `UNIQUE (document_version_id, selection_revision)`
- `prc_analysis_promotions_selection_revision_check`: `CHECK ((selection_revision >= 1))`
- `prc_analysis_promotions_to_publication_digest_check`: `CHECK ((octet_length(to_publication_digest) = 32))`
- `prc_analysis_promotions_to_run_id_document_version_id_fkey`: `FOREIGN KEY (to_run_id, document_version_id) REFERENCES prc_analysis_runs(id, document_version_id)`
- `prc_analysis_promotions_to_run_id_fkey`: `FOREIGN KEY (to_run_id) REFERENCES prc_analysis_runs(id)`

Indexes:
- `prc_analysis_promotions_command_id_key`: `CREATE UNIQUE INDEX prc_analysis_promotions_command_id_key ON public.prc_analysis_promotions USING btree (command_id)`
- `prc_analysis_promotions_pkey`: `CREATE UNIQUE INDEX prc_analysis_promotions_pkey ON public.prc_analysis_promotions USING btree (id)`
- `prc_analysis_promotions_revision_unique`: `CREATE UNIQUE INDEX prc_analysis_promotions_revision_unique ON public.prc_analysis_promotions USING btree (document_version_id, selection_revision)`
- `prc_analysis_promotions_version_rev_idx`: `CREATE INDEX prc_analysis_promotions_version_rev_idx ON public.prc_analysis_promotions USING btree (document_version_id, selection_revision DESC)`

#### prc_analysis_run_states

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| namespace | text / text | NO | text NOT NULL |
| state_key | text / text | NO | text DEFAULT ''::text NOT NULL |
| locked | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |

Constraints:
- `prc_analysis_run_states_analysis_run_id_foreign`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id) ON DELETE CASCADE`
- `prc_analysis_run_states_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_run_states_unique`: `UNIQUE (analysis_run_id, namespace, state_key)`

Indexes:
- `prc_analysis_run_states_expires_at_idx`: `CREATE INDEX prc_analysis_run_states_expires_at_idx ON public.prc_analysis_run_states USING btree (expires_at) WHERE (expires_at IS NOT NULL)`
- `prc_analysis_run_states_pkey`: `CREATE UNIQUE INDEX prc_analysis_run_states_pkey ON public.prc_analysis_run_states USING btree (id)`
- `prc_analysis_run_states_run_ns_idx`: `CREATE INDEX prc_analysis_run_states_run_ns_idx ON public.prc_analysis_run_states USING btree (analysis_run_id, namespace)`
- `prc_analysis_run_states_unique`: `CREATE UNIQUE INDEX prc_analysis_run_states_unique ON public.prc_analysis_run_states USING btree (analysis_run_id, namespace, state_key)`

#### prc_analysis_runs

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| representation_id | bigint / int8 | NO | bigint NOT NULL |
| representation_hash | bytea / bytea | NO | bytea NOT NULL |
| recipe_schema_version | smallint / int2 | NO | smallint NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| expected_document_head_generation | bigint / int8 | NO | bigint NOT NULL |
| expected_analysis_generation | bigint / int8 | NO | bigint NOT NULL |
| requested_reason | text / text | NO | text NOT NULL |
| supersedes_run_id | uuid / uuid | YES | uuid |
| publication_status | text / text | NO | text NOT NULL |
| run_role | text / text | NO | text DEFAULT 'default'::text NOT NULL |
| input_mode | text / text | NO | text DEFAULT 'windowed_structured'::text NOT NULL |
| basis_run_id | uuid / uuid | YES | uuid |
| reused_from_run_id | uuid / uuid | YES | uuid |
| complexity_tier | text / text | YES | text |
| analysis_track | text / text | YES | text |
| screening_result | jsonb / jsonb | YES | jsonb |
| screening_result_schema_version | smallint / int2 | YES | smallint |
| screening_disposition | text / text | YES | text |
| declared_coverage | jsonb / jsonb | YES | jsonb |
| declared_coverage_schema_version | smallint / int2 | YES | smallint |
| publication_digest | bytea / bytea | YES | bytea |

Constraints:
- `prc_analysis_runs_basis_run_id_fkey`: `FOREIGN KEY (basis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_runs_coverage_pair`: `CHECK (((declared_coverage IS NULL) = (declared_coverage_schema_version IS NULL)))`
- `prc_analysis_runs_coverage_schema`: `CHECK (((declared_coverage_schema_version IS NULL) OR (declared_coverage_schema_version >= 1)))`
- `prc_analysis_runs_coverage_source`: `CHECK (((declared_coverage_schema_version <> ALL (ARRAY[2, 3])) OR ((NOT (jsonb_typeof((declared_coverage -> 'source'::text)) IS DISTINCT FROM 'object'::text)) AND ((NOT (jsonb_typeof((declared_coverage -> 'estimates'::text)) IS DISTINCT FROM 'null'::text)) OR (NOT (jsonb_typeof((declared_coverage -> 'estimates'::text)) IS DISTINCT FROM 'array'::text))) AND ((declared_coverage_schema_version <> 3) OR ((NOT (jsonb_typeof((declared_coverage #> '{source,position_manifest}'::text[])) IS DISTINCT FROM 'object'::text)) AND (COALESCE((declared_coverage #>> '{source,position_manifest_sha256}'::text[]), ''::text) ~ '^[0-9a-f]{64}$'::text))))))`
- `prc_analysis_runs_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_analysis_runs_expected_analysis_generation_check`: `CHECK ((expected_analysis_generation >= 1))`
- `prc_analysis_runs_expected_document_head_generation_check`: `CHECK ((expected_document_head_generation >= 1))`
- `prc_analysis_runs_generation_check`: `CHECK ((generation >= 1))`
- `prc_analysis_runs_id_recipe_unique`: `UNIQUE (id, recipe_hash)`
- `prc_analysis_runs_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_runs_publication_digest_check`: `CHECK (((publication_digest IS NULL) OR (octet_length(publication_digest) = 32)))`
- `prc_analysis_runs_publication_pair`: `CHECK (((publication_status = 'published'::text) = (publication_digest IS NOT NULL)))`
- `prc_analysis_runs_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_analysis_runs_recipe_hash_fkey`: `FOREIGN KEY (recipe_hash) REFERENCES prc_analysis_recipes(recipe_hash)`
- `prc_analysis_runs_recipe_schema_version_check`: `CHECK ((recipe_schema_version > 0))`
- `prc_analysis_runs_representation_hash_check`: `CHECK ((octet_length(representation_hash) = 32))`
- `prc_analysis_runs_representation_id_fkey`: `FOREIGN KEY (representation_id) REFERENCES prc_document_representations(id)`
- `prc_analysis_runs_representation_identity_fk`: `FOREIGN KEY (representation_id, document_version_id, representation_hash) REFERENCES prc_document_representations(id, document_version_id, content_hash)`
- `prc_analysis_runs_reused_from_run_id_fkey`: `FOREIGN KEY (reused_from_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_runs_screening_disposition_pair`: `CHECK (((screening_result IS NULL) = (screening_disposition IS NULL)))`
- `prc_analysis_runs_screening_schema_check`: `CHECK (((screening_result_schema_version IS NULL) OR (screening_result_schema_version >= 1)))`
- `prc_analysis_runs_screening_schema_pair`: `CHECK (((screening_result IS NULL) = (screening_result_schema_version IS NULL)))`
- `prc_analysis_runs_supersedes_run_id_fkey`: `FOREIGN KEY (supersedes_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_runs_version_identity_unique`: `UNIQUE (id, document_version_id)`

Indexes:
- `prc_analysis_runs_basis_idx`: `CREATE INDEX prc_analysis_runs_basis_idx ON public.prc_analysis_runs USING btree (basis_run_id) WHERE (basis_run_id IS NOT NULL)`
- `prc_analysis_runs_document_version_idx`: `CREATE INDEX prc_analysis_runs_document_version_idx ON public.prc_analysis_runs USING btree (document_version_id)`
- `prc_analysis_runs_id_recipe_unique`: `CREATE UNIQUE INDEX prc_analysis_runs_id_recipe_unique ON public.prc_analysis_runs USING btree (id, recipe_hash)`
- `prc_analysis_runs_pkey`: `CREATE UNIQUE INDEX prc_analysis_runs_pkey ON public.prc_analysis_runs USING btree (id)`
- `prc_analysis_runs_reuse_idx`: `CREATE INDEX prc_analysis_runs_reuse_idx ON public.prc_analysis_runs USING btree (recipe_hash, representation_hash, publication_status) WHERE ((publication_status = 'published'::text) OR (screening_disposition = ANY (ARRAY['ignore'::text, 'retain'::text])))`
- `prc_analysis_runs_version_identity_unique`: `CREATE UNIQUE INDEX prc_analysis_runs_version_identity_unique ON public.prc_analysis_runs USING btree (id, document_version_id)`
- `prc_analysis_runs_version_role_idx`: `CREATE INDEX prc_analysis_runs_version_role_idx ON public.prc_analysis_runs USING btree (document_version_id, run_role, publication_status)`
- `prc_runs_reuse_gc_idx`: `CREATE INDEX prc_runs_reuse_gc_idx ON public.prc_analysis_runs USING btree (reused_from_run_id) WHERE (reused_from_run_id IS NOT NULL)`

#### prc_analysis_windows

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| run_id | uuid / uuid | NO | uuid NOT NULL |
| window_key | text / text | NO | text NOT NULL |
| input_hash | bytea / bytea | NO | bytea NOT NULL |
| input_range | jsonb / jsonb | NO | jsonb NOT NULL |
| input_range_schema_version | smallint / int2 | NO | smallint NOT NULL |
| expected_coverage | jsonb / jsonb | NO | jsonb NOT NULL |
| expected_coverage_schema_version | smallint / int2 | NO | smallint NOT NULL |
| state | text / text | NO | text NOT NULL |
| checkpoint_version | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `prc_analysis_windows_checkpoint_version_check`: `CHECK ((checkpoint_version >= 0))`
- `prc_analysis_windows_expected_coverage_schema_version_check`: `CHECK ((expected_coverage_schema_version > 0))`
- `prc_analysis_windows_identity_unique`: `UNIQUE (id, run_id, window_key)`
- `prc_analysis_windows_input_hash_check`: `CHECK ((octet_length(input_hash) = 32))`
- `prc_analysis_windows_input_range_schema_version_check`: `CHECK ((input_range_schema_version > 0))`
- `prc_analysis_windows_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_windows_run_id_fkey`: `FOREIGN KEY (run_id) REFERENCES prc_analysis_runs(id)`
- `prc_analysis_windows_run_id_window_key_key`: `UNIQUE (run_id, window_key)`

Indexes:
- `prc_analysis_windows_identity_unique`: `CREATE UNIQUE INDEX prc_analysis_windows_identity_unique ON public.prc_analysis_windows USING btree (id, run_id, window_key)`
- `prc_analysis_windows_pkey`: `CREATE UNIQUE INDEX prc_analysis_windows_pkey ON public.prc_analysis_windows USING btree (id)`
- `prc_analysis_windows_run_id_window_key_key`: `CREATE UNIQUE INDEX prc_analysis_windows_run_id_window_key_key ON public.prc_analysis_windows USING btree (run_id, window_key)`

#### prc_archive_entry_reservations

Retention: artifacts.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| root_version_id | bigint / int8 | NO | bigint NOT NULL |
| parent_version_id | bigint / int8 | NO | bigint NOT NULL |
| is_directory | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| member_key | text / text | NO | text NOT NULL |
| reserved_bytes | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |

Constraints:
- `prc_archive_entry_res_parent_dir_member_unique`: `UNIQUE (parent_version_id, is_directory, member_key)`
- `prc_archive_entry_reservations_parent_version_id_foreign`: `FOREIGN KEY (parent_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_archive_entry_reservations_pkey`: `PRIMARY KEY (id)`
- `prc_archive_entry_reservations_root_version_id_foreign`: `FOREIGN KEY (root_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`

Indexes:
- `prc_archive_entry_res_parent_dir_member_unique`: `CREATE UNIQUE INDEX prc_archive_entry_res_parent_dir_member_unique ON public.prc_archive_entry_reservations USING btree (parent_version_id, is_directory, member_key)`
- `prc_archive_entry_res_root_idx`: `CREATE INDEX prc_archive_entry_res_root_idx ON public.prc_archive_entry_reservations USING btree (root_version_id)`
- `prc_archive_entry_reservations_pkey`: `CREATE UNIQUE INDEX prc_archive_entry_reservations_pkey ON public.prc_archive_entry_reservations USING btree (id)`

#### prc_awards

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| lot_id | bigint / int8 | YES | bigint |
| winner_org_id | bigint / int8 | YES | bigint |
| final_price | numeric / numeric | YES | numeric(18,2) |
| currency | character / bpchar | YES | character(3) |
| status | text / text | NO | text NOT NULL |
| contract_registry_number | text / text | YES | text |
| awarded_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| payload | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_awards_lot_id_foreign`: `FOREIGN KEY (lot_id) REFERENCES prc_lots(id) ON DELETE SET NULL`
- `prc_awards_pkey`: `PRIMARY KEY (id)`
- `prc_awards_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`
- `prc_awards_uuid_unique`: `UNIQUE (uuid)`
- `prc_awards_winner_org_id_foreign`: `FOREIGN KEY (winner_org_id) REFERENCES org_organizations(id) ON DELETE SET NULL`

Indexes:
- `prc_awards_lot_id_index`: `CREATE INDEX prc_awards_lot_id_index ON public.prc_awards USING btree (lot_id)`
- `prc_awards_pkey`: `CREATE UNIQUE INDEX prc_awards_pkey ON public.prc_awards USING btree (id)`
- `prc_awards_procurement_id_index`: `CREATE INDEX prc_awards_procurement_id_index ON public.prc_awards USING btree (procurement_id)`
- `prc_awards_uuid_unique`: `CREATE UNIQUE INDEX prc_awards_uuid_unique ON public.prc_awards USING btree (uuid)`
- `prc_awards_winner_org_id_index`: `CREATE INDEX prc_awards_winner_org_id_index ON public.prc_awards USING btree (winner_org_id)`

#### prc_bids

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| lot_id | bigint / int8 | YES | bigint |
| protocol_id | bigint / int8 | YES | bigint |
| organization_id | bigint / int8 | YES | bigint |
| bid_number | text / text | YES | text |
| participant_ordinal | integer / int4 | YES | integer |
| price | numeric / numeric | YES | numeric(18,2) |
| status | text / text | NO | text NOT NULL |
| reject_reason | text / text | YES | text |
| final_rank | integer / int4 | YES | integer |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_bids_lot_id_foreign`: `FOREIGN KEY (lot_id) REFERENCES prc_lots(id) ON DELETE SET NULL`
- `prc_bids_organization_id_foreign`: `FOREIGN KEY (organization_id) REFERENCES org_organizations(id) ON DELETE SET NULL`
- `prc_bids_pkey`: `PRIMARY KEY (id)`
- `prc_bids_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`
- `prc_bids_protocol_id_foreign`: `FOREIGN KEY (protocol_id) REFERENCES prc_protocols(id) ON DELETE SET NULL`

Indexes:
- `prc_bids_anonymous_participant_unique`: `CREATE UNIQUE INDEX prc_bids_anonymous_participant_unique ON public.prc_bids USING btree (procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE ((organization_id IS NULL) AND (participant_ordinal IS NOT NULL))`
- `prc_bids_identified_participant_unique`: `CREATE UNIQUE INDEX prc_bids_identified_participant_unique ON public.prc_bids USING btree (procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE (organization_id IS NOT NULL)`
- `prc_bids_lot_id_index`: `CREATE INDEX prc_bids_lot_id_index ON public.prc_bids USING btree (lot_id)`
- `prc_bids_organization_id_index`: `CREATE INDEX prc_bids_organization_id_index ON public.prc_bids USING btree (organization_id)`
- `prc_bids_pkey`: `CREATE UNIQUE INDEX prc_bids_pkey ON public.prc_bids USING btree (id)`
- `prc_bids_procurement_id_index`: `CREATE INDEX prc_bids_procurement_id_index ON public.prc_bids USING btree (procurement_id)`
- `prc_bids_protocol_id_index`: `CREATE INDEX prc_bids_protocol_id_index ON public.prc_bids USING btree (protocol_id)`

#### prc_browsehub_task_links

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| task_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| document_id | bigint / int8 | YES | bigint |
| task_kind | text / text | NO | text NOT NULL |
| uploaded_blob_id | uuid / uuid | YES | uuid |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_bh_links_doc_kind_check`: `CHECK (((task_kind = 'document'::text) = (document_id IS NOT NULL)))`
- `prc_browsehub_task_links_document_id_fkey`: `FOREIGN KEY (document_id) REFERENCES prc_documents(id) ON DELETE RESTRICT`
- `prc_browsehub_task_links_pkey`: `PRIMARY KEY (task_id)`
- `prc_browsehub_task_links_task_kind_check`: `CHECK ((task_kind = ANY (ARRAY['document'::text, 'listing_csv'::text, 'detail_part'::text])))`
- `prc_browsehub_task_links_uploaded_blob_id_fkey`: `FOREIGN KEY (uploaded_blob_id) REFERENCES prc_document_blobs(id) ON DELETE SET NULL`
- `prc_browsehub_task_links_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id) ON DELETE RESTRICT`

Indexes:
- `prc_bh_links_active_work_unique`: `CREATE UNIQUE INDEX prc_bh_links_active_work_unique ON public.prc_browsehub_task_links USING btree (work_id) WHERE (is_active = true)`
- `prc_bh_links_blob_idx`: `CREATE INDEX prc_bh_links_blob_idx ON public.prc_browsehub_task_links USING btree (uploaded_blob_id) WHERE (uploaded_blob_id IS NOT NULL)`
- `prc_browsehub_task_links_pkey`: `CREATE UNIQUE INDEX prc_browsehub_task_links_pkey ON public.prc_browsehub_task_links USING btree (task_id)`
- `prc_browsehub_task_links_work_idx`: `CREATE INDEX prc_browsehub_task_links_work_idx ON public.prc_browsehub_task_links USING btree (work_id)`
- `prc_retention_tasks_idx`: `CREATE INDEX prc_retention_tasks_idx ON public.prc_browsehub_task_links USING btree (document_id) WHERE is_active`

#### prc_cancellations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| decision_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| reason | text / text | YES | text |
| document_version_id | bigint / int8 | YES | bigint |
| reverted_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_cancellations_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE SET NULL`
- `prc_cancellations_pkey`: `PRIMARY KEY (id)`
- `prc_cancellations_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`

Indexes:
- `prc_cancellations_document_version_id_index`: `CREATE INDEX prc_cancellations_document_version_id_index ON public.prc_cancellations USING btree (document_version_id)`
- `prc_cancellations_pkey`: `CREATE UNIQUE INDEX prc_cancellations_pkey ON public.prc_cancellations USING btree (id)`
- `prc_cancellations_procurement_id_index`: `CREATE INDEX prc_cancellations_procurement_id_index ON public.prc_cancellations USING btree (procurement_id)`

#### prc_clarifications

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| requested_at | date / date | YES | date |
| answered_at | date / date | YES | date |
| question | text / text | YES | text |
| answer | text / text | YES | text |
| document_version_id | bigint / int8 | YES | bigint |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_clarifications_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE SET NULL`
- `prc_clarifications_pkey`: `PRIMARY KEY (id)`
- `prc_clarifications_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`

Indexes:
- `prc_clarifications_document_version_id_index`: `CREATE INDEX prc_clarifications_document_version_id_index ON public.prc_clarifications USING btree (document_version_id)`
- `prc_clarifications_pkey`: `CREATE UNIQUE INDEX prc_clarifications_pkey ON public.prc_clarifications USING btree (id)`
- `prc_clarifications_procurement_id_index`: `CREATE INDEX prc_clarifications_procurement_id_index ON public.prc_clarifications USING btree (procurement_id)`

#### prc_control_scopes

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| scope_kind | text / text | NO | text NOT NULL |
| scope_key | text / text | NO | text NOT NULL |
| parent_id | uuid / uuid | YES | uuid |
| desired_mode | text / text | NO | text DEFAULT 'enabled'::text NOT NULL |
| control_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| changed_by | bigint / int8 | YES | bigint |
| change_reason | text / text | YES | text |
| changed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_control_scopes_changed_by_fkey`: `FOREIGN KEY (changed_by) REFERENCES users(id)`
- `prc_control_scopes_control_version_check`: `CHECK ((control_version >= 1))`
- `prc_control_scopes_parent_id_fkey`: `FOREIGN KEY (parent_id) REFERENCES prc_control_scopes(id)`
- `prc_control_scopes_pkey`: `PRIMARY KEY (id)`
- `prc_control_scopes_root_check`: `CHECK (((scope_kind = 'system'::text) = (parent_id IS NULL)))`
- `prc_control_scopes_scope_key_unique`: `UNIQUE (scope_key)`

Indexes:
- `prc_control_scopes_pkey`: `CREATE UNIQUE INDEX prc_control_scopes_pkey ON public.prc_control_scopes USING btree (id)`
- `prc_control_scopes_scope_key_unique`: `CREATE UNIQUE INDEX prc_control_scopes_scope_key_unique ON public.prc_control_scopes USING btree (scope_key)`

#### prc_crawl_blocks

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| crawl_run_id | uuid / uuid | NO | uuid NOT NULL |
| parent_block_id | uuid / uuid | YES | uuid |
| block_key | text / text | NO | text NOT NULL |
| partition_payload | jsonb / jsonb | NO | jsonb NOT NULL |
| partition_schema_version | smallint / int2 | NO | smallint NOT NULL |
| filter_hash | bytea / bytea | NO | bytea NOT NULL |
| head_generation | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| input_revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| cursor | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| cursor_schema_version | smallint / int2 | NO | smallint DEFAULT 1 NOT NULL |
| terminal_proof | jsonb / jsonb | YES | jsonb |
| terminal_proof_schema_version | smallint / int2 | YES | smallint |
| limitation_reason_code | text / text | YES | text |

Constraints:
- `prc_crawl_blocks_crawl_run_id_fkey`: `FOREIGN KEY (crawl_run_id) REFERENCES prc_crawl_runs(id)`
- `prc_crawl_blocks_cursor_schema_version_check`: `CHECK ((cursor_schema_version > 0))`
- `prc_crawl_blocks_filter_hash_check`: `CHECK ((octet_length(filter_hash) = 32))`
- `prc_crawl_blocks_head_generation_check`: `CHECK ((head_generation >= 1))`
- `prc_crawl_blocks_input_revision_check`: `CHECK ((input_revision >= 1))`
- `prc_crawl_blocks_parent_block_id_fkey`: `FOREIGN KEY (parent_block_id) REFERENCES prc_crawl_blocks(id)`
- `prc_crawl_blocks_partition_schema_version_check`: `CHECK ((partition_schema_version > 0))`
- `prc_crawl_blocks_pkey`: `PRIMARY KEY (id)`
- `prc_crawl_blocks_proof_schema_check`: `CHECK (((terminal_proof IS NULL) = (terminal_proof_schema_version IS NULL)))`
- `prc_crawl_blocks_run_key_unique`: `UNIQUE (crawl_run_id, block_key)`
- `prc_crawl_blocks_terminal_proof_schema_version_check`: `CHECK ((terminal_proof_schema_version > 0))`

Indexes:
- `prc_crawl_blocks_pkey`: `CREATE UNIQUE INDEX prc_crawl_blocks_pkey ON public.prc_crawl_blocks USING btree (id)`
- `prc_crawl_blocks_run_key_unique`: `CREATE UNIQUE INDEX prc_crawl_blocks_run_key_unique ON public.prc_crawl_blocks USING btree (crawl_run_id, block_key)`

#### prc_crawl_runs

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| process_run_id | uuid / uuid | NO | uuid NOT NULL |
| listing_kind | text / text | NO | text NOT NULL |
| filter_payload | jsonb / jsonb | NO | jsonb NOT NULL |
| filter_schema_version | smallint / int2 | NO | smallint NOT NULL |
| filter_hash | bytea / bytea | NO | bytea NOT NULL |
| access_policy_hash | bytea / bytea | NO | bytea NOT NULL |
| adapter_version | text / text | NO | text NOT NULL |

Constraints:
- `prc_crawl_runs_access_policy_hash_check`: `CHECK ((octet_length(access_policy_hash) = 32))`
- `prc_crawl_runs_filter_hash_check`: `CHECK ((octet_length(filter_hash) = 32))`
- `prc_crawl_runs_filter_schema_version_check`: `CHECK ((filter_schema_version > 0))`
- `prc_crawl_runs_pkey`: `PRIMARY KEY (id)`
- `prc_crawl_runs_process_run_id_fkey`: `FOREIGN KEY (process_run_id) REFERENCES prc_process_runs(id)`
- `prc_crawl_runs_process_run_id_unique`: `UNIQUE (process_run_id)`

Indexes:
- `prc_crawl_runs_pkey`: `CREATE UNIQUE INDEX prc_crawl_runs_pkey ON public.prc_crawl_runs USING btree (id)`
- `prc_crawl_runs_process_run_id_unique`: `CREATE UNIQUE INDEX prc_crawl_runs_process_run_id_unique ON public.prc_crawl_runs USING btree (process_run_id)`

#### prc_crawlers

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| registry_id | bigint / int8 | NO | bigint NOT NULL |
| name | text / text | NO | text NOT NULL |
| profile_version | bigint / int8 | NO | bigint DEFAULT '1'::bigint NOT NULL |
| filter | jsonb / jsonb | YES | jsonb |
| schedule | text / text | YES | text |
| route_profile_id | uuid / uuid | YES | uuid |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| listing_kind | text / text | NO | text DEFAULT 'fresh'::text NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_crawlers_pkey`: `PRIMARY KEY (id)`
- `prc_crawlers_registry_id_foreign`: `FOREIGN KEY (registry_id) REFERENCES prc_registries(id)`

Indexes:
- `prc_crawlers_pkey`: `CREATE UNIQUE INDEX prc_crawlers_pkey ON public.prc_crawlers USING btree (id)`
- `prc_crawlers_registry_id_index`: `CREATE INDEX prc_crawlers_registry_id_index ON public.prc_crawlers USING btree (registry_id)`

#### prc_desktop_captures

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| workstation_id | uuid / uuid | NO | uuid NOT NULL |
| work_uuid | uuid / uuid | NO | uuid NOT NULL |
| work_revision | bigint / int8 | NO | bigint NOT NULL |
| profile_name | character varying / varchar | NO | character varying(48) NOT NULL |
| route_id | uuid / uuid | YES | uuid |
| applied_generation | character varying / varchar | YES | character varying(128) |
| schema_name | character varying / varchar | NO | character varying(64) NOT NULL |
| reg_number | character varying / varchar | NO | character varying(32) NOT NULL |
| event_kind | character varying / varchar | NO | character varying(32) NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| accepted_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |

Constraints:
- `prc_desktop_captures_pkey`: `PRIMARY KEY (id)`
- `prc_desktop_captures_work_uuid_work_revision_unique`: `UNIQUE (work_uuid, work_revision)`

Indexes:
- `prc_desktop_captures_pkey`: `CREATE UNIQUE INDEX prc_desktop_captures_pkey ON public.prc_desktop_captures USING btree (id)`
- `prc_desktop_captures_work_uuid_work_revision_unique`: `CREATE UNIQUE INDEX prc_desktop_captures_work_uuid_work_revision_unique ON public.prc_desktop_captures USING btree (work_uuid, work_revision)`
- `prc_desktop_captures_workstation_id_profile_name_index`: `CREATE INDEX prc_desktop_captures_workstation_id_profile_name_index ON public.prc_desktop_captures USING btree (workstation_id, profile_name)`

#### prc_desktop_download_tasks_legacy

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| document_id | bigint / int8 | YES | bigint |
| source_url | text / text | NO | text NOT NULL |
| referer_url | text / text | YES | text |
| expected_filename | text / text | YES | text |
| route_profile_key | text / text | NO | text NOT NULL |
| max_bytes | bigint / int8 | NO | bigint DEFAULT 268435456 NOT NULL |
| assigned_workstation_id | uuid / uuid | YES | uuid |
| assigned_profile_name | text / text | YES | text |
| status | text / text | NO | text DEFAULT 'pending'::text NOT NULL |
| transport_tier | text / text | YES | text |
| attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_heartbeat_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| bytes_transferred | bigint / int8 | YES | bigint |
| uploaded_blob_id | uuid / uuid | YES | uuid |
| uploaded_filename | text / text | YES | text |
| uploaded_mime | text / text | YES | text |
| uploaded_size_bytes | bigint / int8 | YES | bigint |
| uploaded_sha256 | bytea / bytea | YES | bytea |
| error_code | text / text | YES | text |
| error_detail | text / text | YES | text |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| task_kind | text / text | NO | text DEFAULT 'document'::text NOT NULL |
| platform_code | text / text | YES | text |
| context_payload | jsonb / jsonb | YES | jsonb |
| multipart_upload | jsonb / jsonb | YES | jsonb |

Constraints:
- `prc_desktop_dl_tasks_document_kind_check`: `CHECK (((task_kind = 'document'::text) = (document_id IS NOT NULL)))`
- `prc_desktop_dl_tasks_kind_check`: `CHECK ((task_kind = ANY (ARRAY['document'::text, 'listing_csv'::text, 'detail_part'::text])))`
- `prc_desktop_dl_tasks_leased_check`: `CHECK (((status = 'leased'::text) = ((lease_until IS NOT NULL) AND (assigned_workstation_id IS NOT NULL) AND (assigned_profile_name IS NOT NULL))))`
- `prc_desktop_dl_tasks_platform_code_check`: `CHECK (((platform_code IS NULL) OR (platform_code ~ '^[a-z0-9_-]{1,32}$'::text)))`
- `prc_desktop_dl_tasks_uploaded_check`: `CHECK (((status = ANY (ARRAY['uploaded'::text, 'consumed'::text])) = ((uploaded_blob_id IS NOT NULL) AND (uploaded_sha256 IS NOT NULL) AND (uploaded_size_bytes IS NOT NULL))))`
- `prc_desktop_download_tasks_attempts_check`: `CHECK ((attempts >= 0))`
- `prc_desktop_download_tasks_bytes_transferred_check`: `CHECK (((bytes_transferred IS NULL) OR (bytes_transferred >= 0)))`
- `prc_desktop_download_tasks_max_bytes_check`: `CHECK ((max_bytes > 0))`
- `prc_desktop_download_tasks_pkey`: `PRIMARY KEY (id)`
- `prc_desktop_download_tasks_uploaded_sha256_check`: `CHECK (((uploaded_sha256 IS NULL) OR (octet_length(uploaded_sha256) = 32)))`
- `prc_desktop_download_tasks_uploaded_size_bytes_check`: `CHECK (((uploaded_size_bytes IS NULL) OR (uploaded_size_bytes >= 0)))`

Indexes:
- `prc_desktop_dl_tasks_active_work_unique`: `CREATE UNIQUE INDEX prc_desktop_dl_tasks_active_work_unique ON public.prc_desktop_download_tasks_legacy USING btree (work_id) WHERE (status = ANY (ARRAY['pending'::text, 'leased'::text, 'uploaded'::text]))`
- `prc_desktop_dl_tasks_claim_idx`: `CREATE INDEX prc_desktop_dl_tasks_claim_idx ON public.prc_desktop_download_tasks_legacy USING btree (route_profile_key, status, created_at) WHERE (status = ANY (ARRAY['pending'::text, 'leased'::text]))`
- `prc_desktop_dl_tasks_kind_work_idx`: `CREATE INDEX prc_desktop_dl_tasks_kind_work_idx ON public.prc_desktop_download_tasks_legacy USING btree (work_id, task_kind, created_at DESC, id DESC)`
- `prc_desktop_dl_tasks_lease_expiry_idx`: `CREATE INDEX prc_desktop_dl_tasks_lease_expiry_idx ON public.prc_desktop_download_tasks_legacy USING btree (lease_until) WHERE (status = 'leased'::text)`
- `prc_desktop_download_tasks_pkey`: `CREATE UNIQUE INDEX prc_desktop_download_tasks_pkey ON public.prc_desktop_download_tasks_legacy USING btree (id)`

#### prc_detail_snapshots

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| input_revision | bigint / int8 | NO | bigint NOT NULL |
| part_key | text / text | NO | text NOT NULL |
| completeness | text / text | NO | text NOT NULL |
| result_ref | jsonb / jsonb | NO | jsonb NOT NULL |
| result_ref_schema_version | smallint / int2 | NO | smallint NOT NULL |
| source_version | text / text | YES | text |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| payload_hash | bytea / bytea | YES | bytea |

Constraints:
- `prc_detail_snapshots_input_revision_check`: `CHECK ((input_revision >= 1))`
- `prc_detail_snapshots_part_key_check`: `CHECK (((char_length(part_key) >= 1) AND (char_length(part_key) <= 160)))`
- `prc_detail_snapshots_payload_hash_check`: `CHECK (((payload_hash IS NULL) OR (octet_length(payload_hash) = 32)))`
- `prc_detail_snapshots_pkey`: `PRIMARY KEY (id)`
- `prc_detail_snapshots_procurement_id_fkey`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id)`
- `prc_detail_snapshots_procurement_id_input_revision_part_key_key`: `UNIQUE (procurement_id, input_revision, part_key)`
- `prc_detail_snapshots_result_ref_check`: `CHECK ((jsonb_typeof(result_ref) = 'object'::text))`
- `prc_detail_snapshots_result_ref_schema_version_check`: `CHECK ((result_ref_schema_version = 1))`

Indexes:
- `prc_detail_snapshots_pkey`: `CREATE UNIQUE INDEX prc_detail_snapshots_pkey ON public.prc_detail_snapshots USING btree (id)`
- `prc_detail_snapshots_procurement_id_input_revision_part_key_key`: `CREATE UNIQUE INDEX prc_detail_snapshots_procurement_id_input_revision_part_key_key ON public.prc_detail_snapshots USING btree (procurement_id, input_revision, part_key)`
- `prc_detail_snapshots_published_idx`: `CREATE INDEX prc_detail_snapshots_published_idx ON public.prc_detail_snapshots USING btree (procurement_id, created_at DESC) WHERE ((completeness = 'complete'::text) AND (part_key ~~ '%:published'::text))`
- `prc_detail_snapshots_retention_created_idx`: `CREATE INDEX prc_detail_snapshots_retention_created_idx ON public.prc_detail_snapshots USING btree (created_at, id)`

#### prc_document_blobs

Retention: artifacts.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| storage_domain_id | uuid / uuid | NO | uuid NOT NULL |
| content_hash | bytea / bytea | NO | bytea NOT NULL |
| disk | text / text | NO | text NOT NULL |
| object_key | text / text | NO | text NOT NULL |
| size_bytes | bigint / int8 | NO | bigint NOT NULL |
| verified_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| deletion_generation | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| deletion_marked_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| evicted_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_document_blobs_content_hash_check`: `CHECK ((octet_length(content_hash) = 32))`
- `prc_document_blobs_deletion_generation_check`: `CHECK ((deletion_generation >= 0))`
- `prc_document_blobs_disk_check`: `CHECK ((length(disk) > 0))`
- `prc_document_blobs_disk_object_key_key`: `UNIQUE (disk, object_key)`
- `prc_document_blobs_eviction_mark`: `CHECK (((evicted_at IS NULL) OR (deletion_marked_at IS NOT NULL)))`
- `prc_document_blobs_object_key_check`: `CHECK ((length(object_key) > 0))`
- `prc_document_blobs_pkey`: `PRIMARY KEY (id)`
- `prc_document_blobs_size_bytes_check`: `CHECK ((size_bytes >= 0))`
- `prc_document_blobs_storage_domain_id_content_hash_key`: `UNIQUE (storage_domain_id, content_hash)`
- `prc_document_blobs_storage_domain_id_fkey`: `FOREIGN KEY (storage_domain_id) REFERENCES prc_storage_domains(id)`

Indexes:
- `prc_blobs_verified_gc_idx`: `CREATE INDEX prc_blobs_verified_gc_idx ON public.prc_document_blobs USING btree (verified_at, id) WHERE (evicted_at IS NULL)`
- `prc_document_blobs_disk_object_key_key`: `CREATE UNIQUE INDEX prc_document_blobs_disk_object_key_key ON public.prc_document_blobs USING btree (disk, object_key)`
- `prc_document_blobs_pkey`: `CREATE UNIQUE INDEX prc_document_blobs_pkey ON public.prc_document_blobs USING btree (id)`
- `prc_document_blobs_storage_domain_id_content_hash_key`: `CREATE UNIQUE INDEX prc_document_blobs_storage_domain_id_content_hash_key ON public.prc_document_blobs USING btree (storage_domain_id, content_hash)`

#### prc_document_representations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| kind | text / text | NO | text NOT NULL |
| blob_id | uuid / uuid | NO | uuid NOT NULL |
| preparation_recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| content_hash | bytea / bytea | NO | bytea NOT NULL |
| range_key | text / text | NO | text NOT NULL |
| tool_version | text / text | NO | text NOT NULL |
| coverage_manifest | jsonb / jsonb | NO | jsonb NOT NULL |
| coverage_manifest_schema_version | smallint / int2 | NO | smallint NOT NULL |
| storage_path | text / text | NO | text NOT NULL |
| disk | text / text | NO | text NOT NULL |
| size_bytes | bigint / int8 | NO | bigint NOT NULL |
| page_count | integer / int4 | YES | integer |
| token_estimate | integer / int4 | YES | integer |
| mime | text / text | NO | text NOT NULL |
| meta | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| generated_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_document_representations_analysis_unique`: `UNIQUE (id, document_version_id, content_hash)`
- `prc_document_representations_blob_fk`: `FOREIGN KEY (blob_id) REFERENCES prc_document_blobs(id)`
- `prc_document_representations_canonical_tuple_check`: `CHECK (((blob_id IS NOT NULL) AND (preparation_recipe_hash IS NOT NULL) AND (octet_length(preparation_recipe_hash) = 32) AND (content_hash IS NOT NULL) AND (octet_length(content_hash) = 32) AND (range_key IS NOT NULL) AND (length(range_key) > 0) AND (tool_version IS NOT NULL) AND (length(tool_version) > 0) AND (disk IS NOT NULL) AND (length(disk) > 0) AND (size_bytes IS NOT NULL) AND (size_bytes >= 0) AND (coverage_manifest IS NOT NULL) AND (jsonb_typeof(coverage_manifest) = 'object'::text) AND (coverage_manifest_schema_version IS NOT NULL) AND (coverage_manifest_schema_version = 1)))`
- `prc_document_representations_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_document_representations_pkey`: `PRIMARY KEY (id)`
- `prc_document_representations_recipe_range_unique`: `UNIQUE (document_version_id, preparation_recipe_hash, kind, range_key)`

Indexes:
- `prc_doc_repr_reuse_lookup_idx`: `CREATE INDEX prc_doc_repr_reuse_lookup_idx ON public.prc_document_representations USING btree (preparation_recipe_hash, kind, range_key, id DESC)`
- `prc_document_representations_analysis_unique`: `CREATE UNIQUE INDEX prc_document_representations_analysis_unique ON public.prc_document_representations USING btree (id, document_version_id, content_hash)`
- `prc_document_representations_document_version_id_index`: `CREATE INDEX prc_document_representations_document_version_id_index ON public.prc_document_representations USING btree (document_version_id)`
- `prc_document_representations_pkey`: `CREATE UNIQUE INDEX prc_document_representations_pkey ON public.prc_document_representations USING btree (id)`
- `prc_document_representations_recipe_range_unique`: `CREATE UNIQUE INDEX prc_document_representations_recipe_range_unique ON public.prc_document_representations USING btree (document_version_id, preparation_recipe_hash, kind, range_key)`
- `prc_repr_blob_idx`: `CREATE INDEX prc_repr_blob_idx ON public.prc_document_representations USING btree (blob_id) WHERE (blob_id IS NOT NULL)`
- `prc_repr_reuse_retention_idx`: `CREATE INDEX prc_repr_reuse_retention_idx ON public.prc_document_representations USING btree (((meta ->> 'reused_from_representation_id'::text))) WHERE ((meta ->> 'reused_from_representation_id'::text) IS NOT NULL)`

#### prc_document_version_runtime_states

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| namespace | text / text | NO | text NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |

Constraints:
- `prc_doc_ver_runtime_states_unique`: `UNIQUE (document_version_id, namespace)`
- `prc_document_version_runtime_states_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_document_version_runtime_states_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_doc_ver_runtime_states_expires_at_idx`: `CREATE INDEX prc_doc_ver_runtime_states_expires_at_idx ON public.prc_document_version_runtime_states USING btree (expires_at) WHERE (expires_at IS NOT NULL)`
- `prc_doc_ver_runtime_states_unique`: `CREATE UNIQUE INDEX prc_doc_ver_runtime_states_unique ON public.prc_document_version_runtime_states USING btree (document_version_id, namespace)`
- `prc_document_version_runtime_states_pkey`: `CREATE UNIQUE INDEX prc_document_version_runtime_states_pkey ON public.prc_document_version_runtime_states USING btree (id)`

#### prc_document_versions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_id | bigint / int8 | NO | bigint NOT NULL |
| revision_no | bigint / int8 | NO | bigint NOT NULL |
| blob_id | uuid / uuid | NO | uuid NOT NULL |
| etag | text / text | YES | text |
| last_modified | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |
| normalized_entry_path | text / text | YES | text |
| child_ordinal | bigint / int8 | YES | bigint |
| content_hash | bytea / bytea | NO | bytea NOT NULL |
| size_bytes | bigint / int8 | NO | bigint NOT NULL |
| filename | text / text | NO | text NOT NULL |
| extension | text / text | NO | text NOT NULL |
| mime | text / text | NO | text NOT NULL |
| storage_path | text / text | NO | text NOT NULL |
| disk | text / text | NO | text NOT NULL |
| downloaded_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| parent_version_id | bigint / int8 | YES | bigint |
| archive_entry_path | text / text | YES | text |
| analysis_generation | bigint / int8 | NO | bigint DEFAULT '1'::bigint NOT NULL |
| current_analysis_run_id | uuid / uuid | YES | uuid |
| published_analysis_run_id | uuid / uuid | YES | uuid |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_document_versions_analysis_generation_check`: `CHECK ((analysis_generation >= 1))`
- `prc_document_versions_blob_fk`: `FOREIGN KEY (blob_id) REFERENCES prc_document_blobs(id)`
- `prc_document_versions_canonical_tuple_check`: `CHECK (((revision_no IS NOT NULL) AND (revision_no >= 1) AND (blob_id IS NOT NULL) AND (first_seen_at IS NOT NULL) AND (disk IS NOT NULL) AND (length(disk) > 0) AND (octet_length(content_hash) = 32) AND (size_bytes >= 0) AND (((parent_version_id IS NULL) AND (normalized_entry_path IS NULL) AND (child_ordinal IS NULL)) OR ((parent_version_id IS NOT NULL) AND (normalized_entry_path IS NOT NULL) AND (length(normalized_entry_path) > 0) AND (child_ordinal IS NOT NULL) AND (child_ordinal >= 0)))))`
- `prc_document_versions_current_analysis_identity_fk`: `FOREIGN KEY (current_analysis_run_id, id) REFERENCES prc_analysis_runs(id, document_version_id)`
- `prc_document_versions_current_analysis_run_id_fkey`: `FOREIGN KEY (current_analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_document_versions_document_id_foreign`: `FOREIGN KEY (document_id) REFERENCES prc_documents(id)`
- `prc_document_versions_document_id_revision_no_unique`: `UNIQUE (document_id, revision_no)`
- `prc_document_versions_id_document_id_unique`: `UNIQUE (id, document_id)`
- `prc_document_versions_parent_version_id_foreign`: `FOREIGN KEY (parent_version_id) REFERENCES prc_document_versions(id)`
- `prc_document_versions_parent_version_id_normalized_entry_path_u`: `UNIQUE (parent_version_id, normalized_entry_path)`
- `prc_document_versions_pkey`: `PRIMARY KEY (id)`
- `prc_document_versions_published_analysis_identity_fk`: `FOREIGN KEY (published_analysis_run_id, id) REFERENCES prc_analysis_runs(id, document_version_id)`

Indexes:
- `prc_document_versions_content_hash_index`: `CREATE INDEX prc_document_versions_content_hash_index ON public.prc_document_versions USING btree (content_hash)`
- `prc_document_versions_document_id_index`: `CREATE INDEX prc_document_versions_document_id_index ON public.prc_document_versions USING btree (document_id)`
- `prc_document_versions_document_id_revision_no_unique`: `CREATE UNIQUE INDEX prc_document_versions_document_id_revision_no_unique ON public.prc_document_versions USING btree (document_id, revision_no)`
- `prc_document_versions_id_document_id_unique`: `CREATE UNIQUE INDEX prc_document_versions_id_document_id_unique ON public.prc_document_versions USING btree (id, document_id)`
- `prc_document_versions_parent_archive_entry_path_unique`: `CREATE UNIQUE INDEX prc_document_versions_parent_archive_entry_path_unique ON public.prc_document_versions USING btree (parent_version_id, archive_entry_path) WHERE ((parent_version_id IS NOT NULL) AND (archive_entry_path IS NOT NULL))`
- `prc_document_versions_parent_version_id_index`: `CREATE INDEX prc_document_versions_parent_version_id_index ON public.prc_document_versions USING btree (parent_version_id)`
- `prc_document_versions_parent_version_id_normalized_entry_path_u`: `CREATE UNIQUE INDEX prc_document_versions_parent_version_id_normalized_entry_path_u ON public.prc_document_versions USING btree (parent_version_id, normalized_entry_path)`
- `prc_document_versions_pkey`: `CREATE UNIQUE INDEX prc_document_versions_pkey ON public.prc_document_versions USING btree (id)`
- `prc_versions_blob_idx`: `CREATE INDEX prc_versions_blob_idx ON public.prc_document_versions USING btree (blob_id) WHERE (blob_id IS NOT NULL)`

#### prc_documents

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| procurement_id | bigint / int8 | YES | bigint |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| external_id | text / text | YES | text |
| source_document_key | text / text | YES | text COLLATE pg_catalog."C" |
| source_key_version | integer / int4 | YES | integer |
| access_descriptor | jsonb / jsonb | YES | jsonb |
| access_schema_version | integer / int4 | YES | integer |
| access_descriptor_version | bigint / int8 | YES | bigint |
| reference_observed_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| title | text / text | NO | text NOT NULL |
| extension | character varying / varchar | YES | character varying(16) |
| kind | text / text | YES | text |
| source_url | text / text | YES | text |
| status | text / text | NO | text NOT NULL |
| first_seen_revision_id | bigint / int8 | YES | bigint |
| removed_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| current_version_id | bigint / int8 | YES | bigint |
| last_error | text / text | YES | text |
| unprocessable_reason | character varying / varchar | YES | character varying(64) |
| last_error_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| next_retry_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| failed_permanently | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| locked_by | text / text | YES | text |
| locked_until | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| head_generation | bigint / int8 | NO | bigint DEFAULT '1'::bigint NOT NULL |
| acquisition_cycle_seq | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| next_revalidation_due_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| parent_document_id | bigint / int8 | YES | bigint |
| archive_depth | smallint / int2 | NO | smallint DEFAULT '0'::smallint NOT NULL |
| deduplicated_by_document_id | bigint / int8 | YES | bigint |
| deduplication_reason | text / text | YES | text |
| retention_pinned_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_documents_acquisition_cycle_seq_check`: `CHECK ((acquisition_cycle_seq >= 0))`
- `prc_documents_archive_depth_check`: `CHECK (((archive_depth >= 0) AND (archive_depth <= 10)))`
- `prc_documents_current_version_fk`: `FOREIGN KEY (current_version_id, id) REFERENCES prc_document_versions(id, document_id)`
- `prc_documents_dedup_pair_check`: `CHECK (((deduplicated_by_document_id IS NULL) = (deduplication_reason IS NULL)))`
- `prc_documents_deduplicated_by_document_id_foreign`: `FOREIGN KEY (deduplicated_by_document_id) REFERENCES prc_documents(id) ON DELETE SET NULL`
- `prc_documents_head_generation_check`: `CHECK ((head_generation >= 1))`
- `prc_documents_parent_document_id_foreign`: `FOREIGN KEY (parent_document_id) REFERENCES prc_documents(id)`
- `prc_documents_pkey`: `PRIMARY KEY (id)`
- `prc_documents_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_documents_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE RESTRICT`
- `prc_documents_reference_check`: `CHECK ((((source_document_key IS NULL) AND (source_key_version IS NULL) AND (access_descriptor IS NULL) AND (access_schema_version IS NULL) AND (access_descriptor_version IS NULL) AND (reference_observed_at IS NULL)) OR ((source_document_key IS NOT NULL) AND ((octet_length(source_document_key) >= 1) AND (octet_length(source_document_key) <= 1024)) AND (source_key_version IS NOT NULL) AND (source_key_version >= 1) AND (access_descriptor IS NOT NULL) AND (jsonb_typeof(access_descriptor) = 'object'::text) AND (access_schema_version IS NOT NULL) AND (access_schema_version = 1) AND (access_descriptor_version IS NOT NULL) AND (access_descriptor_version >= 1) AND (reference_observed_at IS NOT NULL))))`
- `prc_documents_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_documents_backpressure_idx`: `CREATE INDEX prc_documents_backpressure_idx ON public.prc_documents USING btree (status, current_version_id) WHERE ((status = ANY (ARRAY['downloaded'::text, 'prepared'::text])) AND (removed_at IS NULL) AND (NOT failed_permanently) AND (deduplicated_by_document_id IS NULL))`
- `prc_documents_deduplicated_by_document_id_index`: `CREATE INDEX prc_documents_deduplicated_by_document_id_index ON public.prc_documents USING btree (deduplicated_by_document_id)`
- `prc_documents_extension_index`: `CREATE INDEX prc_documents_extension_index ON public.prc_documents USING btree (extension)`
- `prc_documents_parent_document_id_index`: `CREATE INDEX prc_documents_parent_document_id_index ON public.prc_documents USING btree (parent_document_id)`
- `prc_documents_pkey`: `CREATE UNIQUE INDEX prc_documents_pkey ON public.prc_documents USING btree (id)`
- `prc_documents_platform_id_index`: `CREATE INDEX prc_documents_platform_id_index ON public.prc_documents USING btree (platform_id)`
- `prc_documents_procurement_external_id_unique`: `CREATE UNIQUE INDEX prc_documents_procurement_external_id_unique ON public.prc_documents USING btree (procurement_id, external_id) WHERE (external_id IS NOT NULL)`
- `prc_documents_procurement_id_index`: `CREATE INDEX prc_documents_procurement_id_index ON public.prc_documents USING btree (procurement_id)`
- `prc_documents_source_key_unique`: `CREATE UNIQUE INDEX prc_documents_source_key_unique ON public.prc_documents USING btree (platform_id, source_document_key) WHERE (source_document_key IS NOT NULL)`
- `prc_documents_unprocessable_reason_index`: `CREATE INDEX prc_documents_unprocessable_reason_index ON public.prc_documents USING btree (unprocessable_reason)`
- `prc_documents_uuid_unique`: `CREATE UNIQUE INDEX prc_documents_uuid_unique ON public.prc_documents USING btree (uuid)`

#### prc_eis_details

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| ikz | text / text | YES | text |
| etp_number | text / text | YES | text |
| registry_guid | text / text | YES | text |
| ikz_year | integer / int4 | YES | integer |
| ikz_customer_code | text / text | YES | text |
| ikz_plan_number | text / text | YES | text |
| ikz_plangraph_number | text / text | YES | text |
| ikz_okpd_class | text / text | YES | text |
| ikz_okpd_subclass | text / text | YES | text |
| ikz_okpd_group | text / text | YES | text |
| ikz_kvr | text / text | YES | text |
| plan_graph_position | text / text | YES | text |
| plan_graph_url | text / text | YES | text |
| bid_security_required | boolean / bool | YES | boolean |
| bid_security_percent | numeric / numeric | YES | numeric(5,2) |
| bid_security_amount | numeric / numeric | YES | numeric(18,2) |
| performance_security_required | boolean / bool | YES | boolean |
| performance_security_percent | numeric / numeric | YES | numeric(5,2) |
| performance_security_amount | numeric / numeric | YES | numeric(18,2) |
| is_smp_only | boolean / bool | YES | boolean |
| anti_dumping_applied | boolean / bool | YES | boolean |
| treasury_support | boolean / bool | YES | boolean |
| advantages | jsonb / jsonb | YES | jsonb |
| national_regime | jsonb / jsonb | YES | jsonb |
| participant_requirements | jsonb / jsonb | YES | jsonb |
| etp_name | text / text | YES | text |
| etp_url | text / text | YES | text |
| execution_starts_at | text / text | YES | text |
| execution_ends_at | text / text | YES | text |
| contact_person | jsonb / jsonb | YES | jsonb |
| print_form_urls | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_eis_details_pkey`: `PRIMARY KEY (procurement_id)`
- `prc_eis_details_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE RESTRICT`

Indexes:
- `prc_eis_details_ikz_index`: `CREATE INDEX prc_eis_details_ikz_index ON public.prc_eis_details USING btree (ikz)`
- `prc_eis_details_pkey`: `CREATE UNIQUE INDEX prc_eis_details_pkey ON public.prc_eis_details USING btree (procurement_id)`
- `prc_eis_details_registry_guid_index`: `CREATE INDEX prc_eis_details_registry_guid_index ON public.prc_eis_details USING btree (registry_guid)`

#### prc_estimate_items

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| estimate_id | bigint / int8 | NO | bigint NOT NULL |
| section_id | bigint / int8 | YES | bigint |
| row_index | integer / int4 | NO | integer NOT NULL |
| code | text / text | YES | text |
| name | text / text | NO | text NOT NULL |
| unit | text / text | YES | text |
| unit_base | text / text | YES | text |
| index_code | text / text | YES | text |
| source_position_number | text / text | YES | text |
| work_type_id | bigint / int8 | YES | bigint |
| attributes | jsonb / jsonb | YES | jsonb |
| quality | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| analysis_provenance | jsonb / jsonb | YES | jsonb |
| analysis_provenance_schema_version | smallint / int2 | YES | smallint |
| unit_multiplier | numeric / numeric | YES | numeric |
| quantity | numeric / numeric | YES | numeric |
| unit_price_base | numeric / numeric | YES | numeric |
| unit_price_curr | numeric / numeric | YES | numeric |
| total_price_base | numeric / numeric | YES | numeric |
| total_price_curr | numeric / numeric | YES | numeric |
| index_value | numeric / numeric | YES | numeric |

Constraints:
- `prc_estimate_items_estimate_id_foreign`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id) ON DELETE CASCADE`
- `prc_estimate_items_estimate_id_row_index_unique`: `UNIQUE (estimate_id, row_index)`
- `prc_estimate_items_pkey`: `PRIMARY KEY (id)`
- `prc_estimate_items_provenance_pair`: `CHECK (((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)))`
- `prc_estimate_items_provenance_schema`: `CHECK (((analysis_provenance_schema_version IS NULL) OR (analysis_provenance_schema_version >= 1)))`
- `prc_estimate_items_section_id_foreign`: `FOREIGN KEY (section_id) REFERENCES prc_estimate_sections(id) ON DELETE SET NULL`
- `prc_estimate_items_work_type_id_foreign`: `FOREIGN KEY (work_type_id) REFERENCES prc_estimate_work_types(id) ON DELETE SET NULL`

Indexes:
- `prc_estimate_items_estimate_id_index`: `CREATE INDEX prc_estimate_items_estimate_id_index ON public.prc_estimate_items USING btree (estimate_id)`
- `prc_estimate_items_estimate_id_row_index_unique`: `CREATE UNIQUE INDEX prc_estimate_items_estimate_id_row_index_unique ON public.prc_estimate_items USING btree (estimate_id, row_index)`
- `prc_estimate_items_pkey`: `CREATE UNIQUE INDEX prc_estimate_items_pkey ON public.prc_estimate_items USING btree (id)`
- `prc_estimate_items_quality_index`: `CREATE INDEX prc_estimate_items_quality_index ON public.prc_estimate_items USING btree (estimate_id) WHERE (quality IS NOT NULL)`
- `prc_estimate_items_section_id_index`: `CREATE INDEX prc_estimate_items_section_id_index ON public.prc_estimate_items USING btree (section_id)`
- `prc_estimate_items_work_type_id_index`: `CREATE INDEX prc_estimate_items_work_type_id_index ON public.prc_estimate_items USING btree (work_type_id)`

#### prc_estimate_resources

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| item_id | bigint / int8 | NO | bigint NOT NULL |
| resource_type | text / text | NO | text NOT NULL |
| is_deductible | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| code | text / text | YES | text |
| name | text / text | NO | text NOT NULL |
| unit | text / text | YES | text |
| unit_base | text / text | YES | text |
| index_code | text / text | YES | text |
| transport_cost | numeric / numeric | YES | numeric(18,4) |
| zsr_cost | numeric / numeric | YES | numeric(18,4) |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| analysis_provenance | jsonb / jsonb | YES | jsonb |
| analysis_provenance_schema_version | smallint / int2 | YES | smallint |
| unit_multiplier | numeric / numeric | YES | numeric |
| quantity | numeric / numeric | YES | numeric |
| price_base | numeric / numeric | YES | numeric |
| price_curr | numeric / numeric | YES | numeric |
| index_value | numeric / numeric | YES | numeric |

Constraints:
- `prc_estimate_resources_item_id_foreign`: `FOREIGN KEY (item_id) REFERENCES prc_estimate_items(id) ON DELETE CASCADE`
- `prc_estimate_resources_pkey`: `PRIMARY KEY (id)`
- `prc_estimate_resources_provenance_pair`: `CHECK (((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)))`
- `prc_estimate_resources_provenance_schema`: `CHECK (((analysis_provenance_schema_version IS NULL) OR (analysis_provenance_schema_version >= 1)))`

Indexes:
- `prc_estimate_resources_item_id_index`: `CREATE INDEX prc_estimate_resources_item_id_index ON public.prc_estimate_resources USING btree (item_id)`
- `prc_estimate_resources_pkey`: `CREATE UNIQUE INDEX prc_estimate_resources_pkey ON public.prc_estimate_resources USING btree (id)`

#### prc_estimate_sections

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| estimate_id | bigint / int8 | NO | bigint NOT NULL |
| parent_id | bigint / int8 | YES | bigint |
| position | integer / int4 | NO | integer NOT NULL |
| title | text / text | NO | text NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| analysis_provenance | jsonb / jsonb | YES | jsonb |
| analysis_provenance_schema_version | smallint / int2 | YES | smallint |

Constraints:
- `prc_estimate_sections_estimate_id_foreign`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id) ON DELETE CASCADE`
- `prc_estimate_sections_parent_id_foreign`: `FOREIGN KEY (parent_id) REFERENCES prc_estimate_sections(id) ON DELETE SET NULL`
- `prc_estimate_sections_pkey`: `PRIMARY KEY (id)`
- `prc_estimate_sections_provenance_pair`: `CHECK (((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)))`
- `prc_estimate_sections_provenance_schema`: `CHECK (((analysis_provenance_schema_version IS NULL) OR (analysis_provenance_schema_version >= 1)))`

Indexes:
- `prc_estimate_sections_estimate_id_index`: `CREATE INDEX prc_estimate_sections_estimate_id_index ON public.prc_estimate_sections USING btree (estimate_id)`
- `prc_estimate_sections_parent_id_index`: `CREATE INDEX prc_estimate_sections_parent_id_index ON public.prc_estimate_sections USING btree (parent_id)`
- `prc_estimate_sections_pkey`: `CREATE UNIQUE INDEX prc_estimate_sections_pkey ON public.prc_estimate_sections USING btree (id)`

#### prc_estimate_totals

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| estimate_id | bigint / int8 | NO | bigint NOT NULL |
| parent_id | bigint / int8 | YES | bigint |
| position | integer / int4 | NO | integer NOT NULL |
| label | text / text | NO | text NOT NULL |
| kind | text / text | YES | text |
| chapter_number | smallint / int2 | YES | smallint |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| analysis_provenance | jsonb / jsonb | YES | jsonb |
| analysis_provenance_schema_version | smallint / int2 | YES | smallint |
| source_node_id | text / text | YES | text |
| source_parent_node_id | text / text | YES | text |
| amount | numeric / numeric | YES | numeric |
| rate | numeric / numeric | YES | numeric |

Constraints:
- `prc_estimate_totals_estimate_id_foreign`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id) ON DELETE CASCADE`
- `prc_estimate_totals_parent_id_foreign`: `FOREIGN KEY (parent_id) REFERENCES prc_estimate_totals(id) ON DELETE SET NULL`
- `prc_estimate_totals_pkey`: `PRIMARY KEY (id)`
- `prc_estimate_totals_provenance_pair`: `CHECK (((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)))`
- `prc_estimate_totals_provenance_schema`: `CHECK (((analysis_provenance_schema_version IS NULL) OR (analysis_provenance_schema_version >= 1)))`
- `prc_estimate_totals_source_node_unique`: `UNIQUE (estimate_id, source_node_id)`

Indexes:
- `prc_estimate_totals_estimate_id_index`: `CREATE INDEX prc_estimate_totals_estimate_id_index ON public.prc_estimate_totals USING btree (estimate_id)`
- `prc_estimate_totals_parent_id_index`: `CREATE INDEX prc_estimate_totals_parent_id_index ON public.prc_estimate_totals USING btree (parent_id)`
- `prc_estimate_totals_pkey`: `CREATE UNIQUE INDEX prc_estimate_totals_pkey ON public.prc_estimate_totals USING btree (id)`
- `prc_estimate_totals_source_node_unique`: `CREATE UNIQUE INDEX prc_estimate_totals_source_node_unique ON public.prc_estimate_totals USING btree (estimate_id, source_node_id)`

#### prc_estimate_work_types

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| estimate_id | bigint / int8 | NO | bigint NOT NULL |
| parent_id | bigint / int8 | YES | bigint |
| position | integer / int4 | NO | integer NOT NULL |
| title | text / text | NO | text NOT NULL |
| overhead_code | text / text | YES | text |
| overhead_rate | numeric / numeric | YES | numeric(18,6) |
| overhead_rate_curr | numeric / numeric | YES | numeric(18,6) |
| profit_code | text / text | YES | text |
| profit_rate | numeric / numeric | YES | numeric(18,6) |
| profit_rate_curr | numeric / numeric | YES | numeric(18,6) |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_estimate_work_types_estimate_id_foreign`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id) ON DELETE CASCADE`
- `prc_estimate_work_types_parent_id_foreign`: `FOREIGN KEY (parent_id) REFERENCES prc_estimate_work_types(id) ON DELETE CASCADE`
- `prc_estimate_work_types_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_estimate_work_types_estimate_id_index`: `CREATE INDEX prc_estimate_work_types_estimate_id_index ON public.prc_estimate_work_types USING btree (estimate_id)`
- `prc_estimate_work_types_parent_id_index`: `CREATE INDEX prc_estimate_work_types_parent_id_index ON public.prc_estimate_work_types USING btree (parent_id)`
- `prc_estimate_work_types_pkey`: `CREATE UNIQUE INDEX prc_estimate_work_types_pkey ON public.prc_estimate_work_types USING btree (id)`

#### prc_estimates

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| analysis_id | bigint / int8 | YES | bigint |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | YES | bigint |
| platform_id | bigint / int8 | YES | bigint |
| ordinal | smallint / int2 | NO | smallint DEFAULT '1'::smallint NOT NULL |
| estimate_number | text / text | YES | text |
| currency | character / bpchar | YES | character(3) |
| base_year | integer / int4 | YES | integer |
| price_level | text / text | YES | text |
| regulatory_base | text / text | YES | text |
| calc_method | text / text | YES | text |
| document_number | text / text | YES | text |
| document_date | date / date | YES | date |
| period_start | date / date | YES | date |
| period_end | date / date | YES | date |
| passport | jsonb / jsonb | YES | jsonb |
| raw_result | jsonb / jsonb | YES | jsonb |
| raw_result_ref | text / text | YES | text |
| raw_result_disk | text / text | YES | text |
| rows_expected | integer / int4 | YES | integer |
| rows_extracted | integer / int4 | YES | integer |
| validation_status | text / text | NO | text NOT NULL |
| validation_notes | jsonb / jsonb | YES | jsonb |
| verified_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| verified_by | bigint / int8 | YES | bigint |
| source_sheet_name | text / text | YES | text |
| source_row_start | integer / int4 | YES | integer |
| source_row_end | integer / int4 | YES | integer |
| source_page_start | smallint / int2 | YES | smallint |
| source_page_end | smallint / int2 | YES | smallint |
| duplicate_of_estimate_id | bigint / int8 | YES | bigint |
| tax_regime | text / text | YES | text |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| analysis_provenance | jsonb / jsonb | YES | jsonb |
| analysis_provenance_schema_version | smallint / int2 | YES | smallint |
| analysis_run_id | uuid / uuid | YES | uuid |
| total_amount | numeric / numeric | YES | numeric |
| labor_hours_workers | numeric / numeric | YES | numeric |
| labor_hours_machinists | numeric / numeric | YES | numeric |

Constraints:
- `prc_estimates_analysis_id_foreign`: `FOREIGN KEY (analysis_id) REFERENCES prc_ai_analyses(id)`
- `prc_estimates_analysis_id_ordinal_unique`: `UNIQUE (analysis_id, ordinal)`
- `prc_estimates_analysis_owner_check`: `CHECK (((analysis_id IS NULL) <> (analysis_run_id IS NULL)))`
- `prc_estimates_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_estimates_analysis_run_ordinal_unique`: `UNIQUE (analysis_run_id, ordinal)`
- `prc_estimates_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_estimates_duplicate_of_estimate_id_foreign`: `FOREIGN KEY (duplicate_of_estimate_id) REFERENCES prc_estimates(id) ON DELETE SET NULL`
- `prc_estimates_pkey`: `PRIMARY KEY (id)`
- `prc_estimates_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_estimates_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE RESTRICT`
- `prc_estimates_provenance_pair`: `CHECK (((analysis_provenance IS NULL) = (analysis_provenance_schema_version IS NULL)))`
- `prc_estimates_provenance_schema`: `CHECK (((analysis_provenance_schema_version IS NULL) OR (analysis_provenance_schema_version >= 1)))`
- `prc_estimates_uuid_unique`: `UNIQUE (uuid)`
- `prc_estimates_verified_by_foreign`: `FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL`

Indexes:
- `prc_estimates_analysis_id_index`: `CREATE INDEX prc_estimates_analysis_id_index ON public.prc_estimates USING btree (analysis_id)`
- `prc_estimates_analysis_id_ordinal_unique`: `CREATE UNIQUE INDEX prc_estimates_analysis_id_ordinal_unique ON public.prc_estimates USING btree (analysis_id, ordinal)`
- `prc_estimates_analysis_run_ordinal_unique`: `CREATE UNIQUE INDEX prc_estimates_analysis_run_ordinal_unique ON public.prc_estimates USING btree (analysis_run_id, ordinal)`
- `prc_estimates_document_version_id_index`: `CREATE INDEX prc_estimates_document_version_id_index ON public.prc_estimates USING btree (document_version_id)`
- `prc_estimates_duplicate_of_estimate_id_index`: `CREATE INDEX prc_estimates_duplicate_of_estimate_id_index ON public.prc_estimates USING btree (duplicate_of_estimate_id)`
- `prc_estimates_pkey`: `CREATE UNIQUE INDEX prc_estimates_pkey ON public.prc_estimates USING btree (id)`
- `prc_estimates_platform_id_index`: `CREATE INDEX prc_estimates_platform_id_index ON public.prc_estimates USING btree (platform_id)`
- `prc_estimates_procurement_id_index`: `CREATE INDEX prc_estimates_procurement_id_index ON public.prc_estimates USING btree (procurement_id)`
- `prc_estimates_raw_gc_idx`: `CREATE INDEX prc_estimates_raw_gc_idx ON public.prc_estimates USING btree (raw_result_ref, raw_result_disk) WHERE (raw_result_ref IS NOT NULL)`
- `prc_estimates_tax_regime_index`: `CREATE INDEX prc_estimates_tax_regime_index ON public.prc_estimates USING btree (tax_regime)`
- `prc_estimates_uuid_unique`: `CREATE UNIQUE INDEX prc_estimates_uuid_unique ON public.prc_estimates USING btree (uuid)`
- `prc_estimates_verified_by_index`: `CREATE INDEX prc_estimates_verified_by_index ON public.prc_estimates USING btree (verified_by)`

#### prc_events

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| revision_id | bigint / int8 | YES | bigint |
| event_type | text / text | NO | text NOT NULL |
| entity_ref | jsonb / jsonb | YES | jsonb |
| field | text / text | YES | text |
| old_value | text / text | YES | text |
| new_value | text / text | YES | text |
| payload | jsonb / jsonb | YES | jsonb |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| created_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| updated_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_events_pkey`: `PRIMARY KEY (id, occurred_at)`
- `prc_events_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE RESTRICT`

Indexes:
- `prc_events_pkey`: `CREATE UNIQUE INDEX prc_events_pkey ON ONLY public.prc_events USING btree (id, occurred_at)`
- `prc_events_procurement_occurred_index`: `CREATE INDEX prc_events_procurement_occurred_index ON ONLY public.prc_events USING btree (procurement_id, occurred_at)`
- `prc_events_type_occurred_index`: `CREATE INDEX prc_events_type_occurred_index ON ONLY public.prc_events USING btree (event_type, occurred_at)`

#### prc_financing

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| lot_id | bigint / int8 | YES | bigint |
| kind | text / text | NO | text NOT NULL |
| kbk | text / text | YES | text |
| kbk_ref_id | bigint / int8 | YES | bigint |
| kvr | text / text | YES | text |
| receipt_code | text / text | YES | text |
| fiscal_year | integer / int4 | YES | integer |
| is_beyond_horizon | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| amount | numeric / numeric | NO | numeric(18,2) NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_financing_kbk_ref_id_foreign`: `FOREIGN KEY (kbk_ref_id) REFERENCES ref_kbk(id) ON DELETE SET NULL`
- `prc_financing_lot_id_foreign`: `FOREIGN KEY (lot_id) REFERENCES prc_lots(id) ON DELETE SET NULL`
- `prc_financing_pkey`: `PRIMARY KEY (id)`
- `prc_financing_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`

Indexes:
- `prc_financing_kbk_ref_id_index`: `CREATE INDEX prc_financing_kbk_ref_id_index ON public.prc_financing USING btree (kbk_ref_id)`
- `prc_financing_lot_id_index`: `CREATE INDEX prc_financing_lot_id_index ON public.prc_financing USING btree (lot_id)`
- `prc_financing_pkey`: `CREATE UNIQUE INDEX prc_financing_pkey ON public.prc_financing USING btree (id)`
- `prc_financing_procurement_id_index`: `CREATE INDEX prc_financing_procurement_id_index ON public.prc_financing USING btree (procurement_id)`

#### prc_ignored_items

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| registry_id | bigint / int8 | NO | bigint NOT NULL |
| registry_number | text / text | NO | text NOT NULL |
| reason_category | text / text | NO | text NOT NULL |
| reason | text / text | YES | text |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_ignored_items_pkey`: `PRIMARY KEY (id)`
- `prc_ignored_items_registry_id_foreign`: `FOREIGN KEY (registry_id) REFERENCES prc_registries(id)`
- `prc_ignored_items_registry_id_registry_number_unique`: `UNIQUE (registry_id, registry_number)`

Indexes:
- `prc_ignored_items_pkey`: `CREATE UNIQUE INDEX prc_ignored_items_pkey ON public.prc_ignored_items USING btree (id)`
- `prc_ignored_items_reason_category_index`: `CREATE INDEX prc_ignored_items_reason_category_index ON public.prc_ignored_items USING btree (reason_category)`
- `prc_ignored_items_registry_id_index`: `CREATE INDEX prc_ignored_items_registry_id_index ON public.prc_ignored_items USING btree (registry_id)`
- `prc_ignored_items_registry_id_registry_number_unique`: `CREATE UNIQUE INDEX prc_ignored_items_registry_id_registry_number_unique ON public.prc_ignored_items USING btree (registry_id, registry_number)`

#### prc_items

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| lot_id | bigint / int8 | YES | bigint |
| position_number | integer / int4 | YES | integer |
| name | text / text | NO | text NOT NULL |
| characteristics | text / text | YES | text |
| classifier_scheme | text / text | NO | text NOT NULL |
| classifier_code | text / text | YES | text |
| okpd2_ref_id | bigint / int8 | YES | bigint |
| ktru_ref_id | bigint / int8 | YES | bigint |
| quantity | numeric / numeric | YES | numeric(18,6) |
| unit | text / text | YES | text |
| unit_price | numeric / numeric | YES | numeric(18,2) |
| total_cost | numeric / numeric | YES | numeric(18,2) |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| classifier_evidence | jsonb / jsonb | YES | jsonb |

Constraints:
- `prc_items_ktru_ref_id_foreign`: `FOREIGN KEY (ktru_ref_id) REFERENCES ref_ktru(id) ON DELETE SET NULL`
- `prc_items_lot_id_foreign`: `FOREIGN KEY (lot_id) REFERENCES prc_lots(id) ON DELETE SET NULL`
- `prc_items_okpd2_ref_id_foreign`: `FOREIGN KEY (okpd2_ref_id) REFERENCES ref_okpd2(id) ON DELETE SET NULL`
- `prc_items_pkey`: `PRIMARY KEY (id)`
- `prc_items_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`

Indexes:
- `prc_items_classifier_code_index`: `CREATE INDEX prc_items_classifier_code_index ON public.prc_items USING btree (classifier_code)`
- `prc_items_ktru_ref_id_index`: `CREATE INDEX prc_items_ktru_ref_id_index ON public.prc_items USING btree (ktru_ref_id)`
- `prc_items_lot_id_index`: `CREATE INDEX prc_items_lot_id_index ON public.prc_items USING btree (lot_id)`
- `prc_items_okpd2_ref_id_index`: `CREATE INDEX prc_items_okpd2_ref_id_index ON public.prc_items USING btree (okpd2_ref_id)`
- `prc_items_pkey`: `CREATE UNIQUE INDEX prc_items_pkey ON public.prc_items USING btree (id)`
- `prc_items_procurement_id_index`: `CREATE INDEX prc_items_procurement_id_index ON public.prc_items USING btree (procurement_id)`

#### prc_lots

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| lot_number | integer / int4 | NO | integer NOT NULL |
| lot_guid | text / text | YES | text |
| subject | text / text | NO | text NOT NULL |
| status | text / text | NO | text NOT NULL |
| is_centralized | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| initial_price | numeric / numeric | YES | numeric(18,2) |
| currency | character / bpchar | YES | character(3) |
| okpd2_code | text / text | YES | text |
| okved_code | text / text | YES | text |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_lots_pkey`: `PRIMARY KEY (id)`
- `prc_lots_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`
- `prc_lots_procurement_id_lot_number_unique`: `UNIQUE (procurement_id, lot_number)`

Indexes:
- `prc_lots_pkey`: `CREATE UNIQUE INDEX prc_lots_pkey ON public.prc_lots USING btree (id)`
- `prc_lots_procurement_id_lot_number_unique`: `CREATE UNIQUE INDEX prc_lots_procurement_id_lot_number_unique ON public.prc_lots USING btree (procurement_id, lot_number)`
- `prc_lots_procurement_lot_guid_unique`: `CREATE UNIQUE INDEX prc_lots_procurement_lot_guid_unique ON public.prc_lots USING btree (procurement_id, lot_guid) WHERE (lot_guid IS NOT NULL)`

#### prc_observation_applications

Retention: requests.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| observation_id | uuid / uuid | NO | uuid NOT NULL |
| projection_key | text / text | NO | text NOT NULL |
| reducer_version | bigint / int8 | NO | bigint NOT NULL |
| applied_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_observation_applications_observation_id_fkey`: `FOREIGN KEY (observation_id) REFERENCES prc_observations(observation_id)`
- `prc_observation_applications_pkey`: `PRIMARY KEY (observation_id, projection_key)`
- `prc_observation_applications_reducer_version_check`: `CHECK ((reducer_version >= 1))`

Indexes:
- `prc_observation_applications_pkey`: `CREATE UNIQUE INDEX prc_observation_applications_pkey ON public.prc_observation_applications USING btree (observation_id, projection_key)`

#### prc_observations

Retention: requests.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| observation_id | uuid / uuid | NO | uuid NOT NULL |
| request_id | uuid / uuid | YES | uuid |
| attempt_id | uuid / uuid | YES | uuid |
| kind | text / text | NO | text NOT NULL |
| reason_code | text / text | NO | text NOT NULL |
| input_hash | bytea / bytea | NO | bytea NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| epochs | jsonb / jsonb | NO | jsonb NOT NULL |
| epochs_schema_version | smallint / int2 | NO | smallint NOT NULL |
| stale | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| details | jsonb / jsonb | YES | jsonb |
| details_schema_version | smallint / int2 | YES | smallint |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_observations_attempt_id_fkey`: `FOREIGN KEY (attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_observations_details_schema_check`: `CHECK (((details IS NULL) = (details_schema_version IS NULL)))`
- `prc_observations_details_schema_version_check`: `CHECK ((details_schema_version > 0))`
- `prc_observations_epochs_schema_version_check`: `CHECK ((epochs_schema_version > 0))`
- `prc_observations_generation_check`: `CHECK ((generation >= 0))`
- `prc_observations_input_hash_check`: `CHECK ((octet_length(input_hash) = 32))`
- `prc_observations_pkey`: `PRIMARY KEY (observation_id)`

Indexes:
- `prc_observations_attempt_idx`: `CREATE INDEX prc_observations_attempt_idx ON public.prc_observations USING btree (attempt_id)`
- `prc_observations_occurred_idx`: `CREATE INDEX prc_observations_occurred_idx ON public.prc_observations USING btree (occurred_at)`
- `prc_observations_pkey`: `CREATE UNIQUE INDEX prc_observations_pkey ON public.prc_observations USING btree (observation_id)`

#### prc_okpd2_nodes

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| external_id | character varying / varchar | NO | character varying(255) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(255) |
| level | smallint / int2 | NO | smallint NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| synced_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_okpd2_nodes_pkey`: `PRIMARY KEY (id)`
- `prc_okpd2_nodes_platform_id_code_unique`: `UNIQUE (platform_id, code)`
- `prc_okpd2_nodes_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id) ON DELETE CASCADE`

Indexes:
- `prc_okpd2_nodes_parent_code_index`: `CREATE INDEX prc_okpd2_nodes_parent_code_index ON public.prc_okpd2_nodes USING btree (parent_code)`
- `prc_okpd2_nodes_pkey`: `CREATE UNIQUE INDEX prc_okpd2_nodes_pkey ON public.prc_okpd2_nodes USING btree (id)`
- `prc_okpd2_nodes_platform_id_code_unique`: `CREATE UNIQUE INDEX prc_okpd2_nodes_platform_id_code_unique ON public.prc_okpd2_nodes USING btree (platform_id, code)`
- `prc_okpd2_nodes_platform_id_parent_code_index`: `CREATE INDEX prc_okpd2_nodes_platform_id_parent_code_index ON public.prc_okpd2_nodes USING btree (platform_id, parent_code)`

#### prc_operation_intents

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| intent_key | bytea / bytea | NO | bytea NOT NULL |
| stage | text / text | NO | text NOT NULL |
| subject_kind | text / text | NO | text NOT NULL |
| subject_id | text / text | NO | text NOT NULL |
| semantic_policy_hash | bytea / bytea | NO | bytea NOT NULL |
| access_policy_hash | bytea / bytea | NO | bytea NOT NULL |
| cycle_seq | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| expected_head_generation | bigint / int8 | NO | bigint NOT NULL |
| state | text / text | NO | text NOT NULL |
| pending_reason | text / text | YES | text |
| requested_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| next_due_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_operation_intents_access_policy_hash_check`: `CHECK ((octet_length(access_policy_hash) = 32))`
- `prc_operation_intents_check`: `CHECK (((pending_reason IS NULL) OR ((state = 'pending'::text) AND (pending_reason = 'handler_not_activated'::text))))`
- `prc_operation_intents_cycle_seq_check`: `CHECK ((cycle_seq >= 1))`
- `prc_operation_intents_expected_head_generation_check`: `CHECK ((expected_head_generation >= 1))`
- `prc_operation_intents_intent_key_check`: `CHECK ((octet_length(intent_key) = 32))`
- `prc_operation_intents_intent_key_unique`: `UNIQUE (intent_key)`
- `prc_operation_intents_pkey`: `PRIMARY KEY (id)`
- `prc_operation_intents_semantic_policy_hash_check`: `CHECK ((octet_length(semantic_policy_hash) = 32))`

Indexes:
- `prc_intents_active_gc_idx`: `CREATE INDEX prc_intents_active_gc_idx ON public.prc_operation_intents USING btree (subject_kind, subject_id) WHERE (state <> 'terminal'::text)`
- `prc_operation_intents_intent_key_unique`: `CREATE UNIQUE INDEX prc_operation_intents_intent_key_unique ON public.prc_operation_intents USING btree (intent_key)`
- `prc_operation_intents_one_active_unique`: `CREATE UNIQUE INDEX prc_operation_intents_one_active_unique ON public.prc_operation_intents USING btree (stage, subject_kind, subject_id) WHERE (state = 'active'::text)`
- `prc_operation_intents_pkey`: `CREATE UNIQUE INDEX prc_operation_intents_pkey ON public.prc_operation_intents USING btree (id)`
- `prc_operation_intents_retention_terminal_idx`: `CREATE INDEX prc_operation_intents_retention_terminal_idx ON public.prc_operation_intents USING btree (requested_at, id) WHERE (state = 'terminal'::text)`
- `prc_operation_intents_state_due_idx`: `CREATE INDEX prc_operation_intents_state_due_idx ON public.prc_operation_intents USING btree (state, next_due_at)`
- `prc_retention_intents_idx`: `CREATE INDEX prc_retention_intents_idx ON public.prc_operation_intents USING btree (subject_kind, subject_id, state) WHERE (stage = ANY (ARRAY['download'::text, 'screening'::text]))`

#### prc_outbound_operation_controls

Retention: requests.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| control_scope_id | uuid / uuid | NO | uuid NOT NULL |
| control_version | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `prc_outbound_operation_controls_control_scope_id_fkey`: `FOREIGN KEY (control_scope_id) REFERENCES prc_control_scopes(id)`
- `prc_outbound_operation_controls_operation_id_fkey`: `FOREIGN KEY (operation_id) REFERENCES prc_outbound_operations(id)`
- `prc_outbound_operation_controls_pkey`: `PRIMARY KEY (operation_id, control_scope_id)`

Indexes:
- `prc_outbound_operation_controls_pkey`: `CREATE UNIQUE INDEX prc_outbound_operation_controls_pkey ON public.prc_outbound_operation_controls USING btree (operation_id, control_scope_id)`

#### prc_outbound_operations

Retention: requests.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| operation_key | uuid / uuid | NO | uuid NOT NULL |
| kind | text / text | NO | text NOT NULL |
| platform_id | bigint / int8 | YES | bigint |
| provider_key | text / text | YES | text |
| adapter_health_id | uuid / uuid | YES | uuid |
| adapter_health_epoch | bigint / int8 | YES | bigint |
| parent_attempt_id | uuid / uuid | YES | uuid |
| caller_code | text / text | NO | text NOT NULL |
| state | text / text | NO | text NOT NULL |
| owner_token | uuid / uuid | NO | uuid NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| lease_until | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| deadline_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| policy_hash | bytea / bytea | NO | bytea NOT NULL |

Constraints:
- `prc_outbound_operations_adapter_health_epoch_check`: `CHECK (((adapter_health_epoch IS NULL) OR (adapter_health_epoch >= 1)))`
- `prc_outbound_operations_adapter_health_id_fkey`: `FOREIGN KEY (adapter_health_id) REFERENCES prc_adapter_health(id)`
- `prc_outbound_operations_check`: `CHECK (((platform_id IS NULL) OR (provider_key IS NULL)))`
- `prc_outbound_operations_check1`: `CHECK (((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL)))`
- `prc_outbound_operations_check2`: `CHECK (((parent_attempt_id IS NULL) OR (kind = 'probe'::text)))`
- `prc_outbound_operations_check3`: `CHECK ((lease_until <= deadline_at))`
- `prc_outbound_operations_check4`: `CHECK (((kind = 'probe'::text) = (probe_token IS NOT NULL)))`
- `prc_outbound_operations_check5`: `CHECK (((state = 'open'::text) = (finished_at IS NULL)))`
- `prc_outbound_operations_generation_check`: `CHECK ((generation >= 1))`
- `prc_outbound_operations_operation_key_key`: `UNIQUE (operation_key)`
- `prc_outbound_operations_parent_attempt_id_fkey`: `FOREIGN KEY (parent_attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_outbound_operations_pkey`: `PRIMARY KEY (id)`
- `prc_outbound_operations_platform_id_fkey`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_outbound_operations_policy_hash_check`: `CHECK ((octet_length(policy_hash) = 32))`
- `prc_outbound_operations_provider_key_check`: `CHECK (((provider_key IS NULL) OR (provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$'::text)))`

Indexes:
- `prc_outbound_operations_adapter_live`: `CREATE INDEX prc_outbound_operations_adapter_live ON public.prc_outbound_operations USING btree (adapter_health_id, adapter_health_epoch, lease_until) WHERE ((state = 'open'::text) AND (adapter_health_id IS NOT NULL))`
- `prc_outbound_operations_operation_key_key`: `CREATE UNIQUE INDEX prc_outbound_operations_operation_key_key ON public.prc_outbound_operations USING btree (operation_key)`
- `prc_outbound_operations_parent_attempt_idx`: `CREATE INDEX prc_outbound_operations_parent_attempt_idx ON public.prc_outbound_operations USING btree (parent_attempt_id) WHERE (parent_attempt_id IS NOT NULL)`
- `prc_outbound_operations_pkey`: `CREATE UNIQUE INDEX prc_outbound_operations_pkey ON public.prc_outbound_operations USING btree (id)`
- `prc_outbound_operations_reap`: `CREATE INDEX prc_outbound_operations_reap ON public.prc_outbound_operations USING btree (lease_until) WHERE (state = 'open'::text)`

#### prc_parsing_drift_signals

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| dedup_key | character / bpchar | NO | character(64) NOT NULL |
| bucket_date | date / date | NO | date NOT NULL |
| signal_code | text / text | NO | text NOT NULL |
| stage | text / text | NO | text NOT NULL |
| field_or_selector | text / text | NO | text NOT NULL |
| severity | text / text | NO | text NOT NULL |
| expected | text / text | YES | text |
| actual | text / text | YES | text |
| occurrences | bigint / int8 | NO | bigint DEFAULT '1'::bigint NOT NULL |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| expires_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |

Constraints:
- `prc_parsing_drift_signals_dedup_key_unique`: `UNIQUE (dedup_key)`
- `prc_parsing_drift_signals_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_parsing_drift_signals_dedup_key_unique`: `CREATE UNIQUE INDEX prc_parsing_drift_signals_dedup_key_unique ON public.prc_parsing_drift_signals USING btree (dedup_key)`
- `prc_parsing_drift_signals_expires_at_idx`: `CREATE INDEX prc_parsing_drift_signals_expires_at_idx ON public.prc_parsing_drift_signals USING btree (expires_at)`
- `prc_parsing_drift_signals_last_seen_idx`: `CREATE INDEX prc_parsing_drift_signals_last_seen_idx ON public.prc_parsing_drift_signals USING btree (last_seen_at)`
- `prc_parsing_drift_signals_pkey`: `CREATE UNIQUE INDEX prc_parsing_drift_signals_pkey ON public.prc_parsing_drift_signals USING btree (id)`
- `prc_parsing_drift_signals_severity_seen_idx`: `CREATE INDEX prc_parsing_drift_signals_severity_seen_idx ON public.prc_parsing_drift_signals USING btree (severity, last_seen_at)`

#### prc_parsing_rule_events

Retention: journal.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| rule_set_id | bigint / int8 | NO | bigint NOT NULL |
| rule_version_id | bigint / int8 | YES | bigint |
| event_type | text / text | NO | text NOT NULL |
| actor_type | text / text | NO | text NOT NULL |
| actor_id | bigint / int8 | YES | bigint |
| reason | text / text | NO | text NOT NULL |
| metadata | jsonb / jsonb | YES | jsonb |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |

Constraints:
- `prc_parsing_rule_events_actor_id_fkey`: `FOREIGN KEY (actor_id) REFERENCES users(id)`
- `prc_parsing_rule_events_pkey`: `PRIMARY KEY (id)`
- `prc_parsing_rule_events_rule_set_id_fkey`: `FOREIGN KEY (rule_set_id) REFERENCES prc_parsing_rule_sets(id)`
- `prc_parsing_rule_events_rule_version_id_fkey`: `FOREIGN KEY (rule_version_id) REFERENCES prc_parsing_rule_versions(id)`

Indexes:
- `prc_parsing_rule_events_occurred_at_idx`: `CREATE INDEX prc_parsing_rule_events_occurred_at_idx ON public.prc_parsing_rule_events USING btree (rule_set_id, occurred_at DESC)`
- `prc_parsing_rule_events_pkey`: `CREATE UNIQUE INDEX prc_parsing_rule_events_pkey ON public.prc_parsing_rule_events USING btree (id)`
- `prc_parsing_rule_events_type_occurred_at_idx`: `CREATE INDEX prc_parsing_rule_events_type_occurred_at_idx ON public.prc_parsing_rule_events USING btree (rule_set_id, event_type, occurred_at DESC)`

#### prc_parsing_rule_sets

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| stage | text / text | NO | text NOT NULL |
| registry_code | character varying / varchar | YES | character varying(64) |
| scope_key | character varying / varchar | NO | character varying(64) DEFAULT 'default'::character varying NOT NULL |
| active_version_id | bigint / int8 | YES | bigint |
| current_version_number | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| auto_heal_mode | text / text | NO | text DEFAULT 'propose'::text NOT NULL |
| description | text / text | YES | text |
| is_enabled | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |

Constraints:
- `prc_parsing_rule_sets_active_version_fk`: `FOREIGN KEY (id, active_version_id) REFERENCES prc_parsing_rule_versions(rule_set_id, id)`
- `prc_parsing_rule_sets_current_version_number_check`: `CHECK ((current_version_number >= 0))`
- `prc_parsing_rule_sets_pkey`: `PRIMARY KEY (id)`
- `prc_parsing_rule_sets_platform_id_fkey`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_parsing_rule_sets_uuid_key`: `UNIQUE (uuid)`

Indexes:
- `prc_parsing_rule_sets_active_lookup_idx`: `CREATE INDEX prc_parsing_rule_sets_active_lookup_idx ON public.prc_parsing_rule_sets USING btree (platform_id, stage, is_enabled)`
- `prc_parsing_rule_sets_pkey`: `CREATE UNIQUE INDEX prc_parsing_rule_sets_pkey ON public.prc_parsing_rule_sets USING btree (id)`
- `prc_parsing_rule_sets_scope_unique`: `CREATE UNIQUE INDEX prc_parsing_rule_sets_scope_unique ON public.prc_parsing_rule_sets USING btree (platform_id, stage, COALESCE(registry_code, ''::character varying), scope_key)`
- `prc_parsing_rule_sets_uuid_key`: `CREATE UNIQUE INDEX prc_parsing_rule_sets_uuid_key ON public.prc_parsing_rule_sets USING btree (uuid)`

#### prc_parsing_rule_versions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| rule_set_id | bigint / int8 | NO | bigint NOT NULL |
| version | integer / int4 | NO | integer NOT NULL |
| schema_id | character varying / varchar | NO | character varying(128) NOT NULL |
| schema_version | smallint / int2 | NO | smallint DEFAULT 1 NOT NULL |
| status | text / text | NO | text NOT NULL |
| rules_json | jsonb / jsonb | NO | jsonb NOT NULL |
| rules_hash | bytea / bytea | NO | bytea NOT NULL |
| source | text / text | NO | text DEFAULT 'manual'::text NOT NULL |
| change_summary | text / text | NO | text NOT NULL |
| validation_report | jsonb / jsonb | YES | jsonb |
| parent_version_id | bigint / int8 | YES | bigint |
| created_by | bigint / int8 | YES | bigint |
| activated_by | bigint / int8 | YES | bigint |
| activated_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| deactivated_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |

Constraints:
- `prc_parsing_rule_versions_activated_by_fkey`: `FOREIGN KEY (activated_by) REFERENCES users(id)`
- `prc_parsing_rule_versions_created_by_fkey`: `FOREIGN KEY (created_by) REFERENCES users(id)`
- `prc_parsing_rule_versions_lifecycle_check`: `CHECK ((((status = 'active'::text) AND (activated_at IS NOT NULL) AND (deactivated_at IS NULL)) OR ((status = 'superseded'::text) AND (activated_at IS NOT NULL) AND (deactivated_at IS NOT NULL) AND (deactivated_at >= activated_at)) OR ((status = ANY (ARRAY['draft'::text, 'validated'::text, 'rejected'::text])) AND (activated_at IS NULL) AND (deactivated_at IS NULL))))`
- `prc_parsing_rule_versions_parent_version_id_fkey`: `FOREIGN KEY (parent_version_id) REFERENCES prc_parsing_rule_versions(id)`
- `prc_parsing_rule_versions_pkey`: `PRIMARY KEY (id)`
- `prc_parsing_rule_versions_rule_set_id_fkey`: `FOREIGN KEY (rule_set_id) REFERENCES prc_parsing_rule_sets(id)`
- `prc_parsing_rule_versions_rule_set_id_id_key`: `UNIQUE (rule_set_id, id)`
- `prc_parsing_rule_versions_rule_set_id_version_key`: `UNIQUE (rule_set_id, version)`
- `prc_parsing_rule_versions_rules_hash_check`: `CHECK ((octet_length(rules_hash) = 32))`
- `prc_parsing_rule_versions_rules_json_check`: `CHECK ((jsonb_typeof(rules_json) = 'object'::text))`
- `prc_parsing_rule_versions_schema_version_check`: `CHECK ((schema_version >= 1))`
- `prc_parsing_rule_versions_uuid_key`: `UNIQUE (uuid)`
- `prc_parsing_rule_versions_version_check`: `CHECK ((version >= 1))`

Indexes:
- `prc_parsing_rule_versions_created_at_idx`: `CREATE INDEX prc_parsing_rule_versions_created_at_idx ON public.prc_parsing_rule_versions USING btree (rule_set_id, created_at DESC)`
- `prc_parsing_rule_versions_one_active_idx`: `CREATE UNIQUE INDEX prc_parsing_rule_versions_one_active_idx ON public.prc_parsing_rule_versions USING btree (rule_set_id) WHERE (status = 'active'::text)`
- `prc_parsing_rule_versions_pkey`: `CREATE UNIQUE INDEX prc_parsing_rule_versions_pkey ON public.prc_parsing_rule_versions USING btree (id)`
- `prc_parsing_rule_versions_rule_set_id_id_key`: `CREATE UNIQUE INDEX prc_parsing_rule_versions_rule_set_id_id_key ON public.prc_parsing_rule_versions USING btree (rule_set_id, id)`
- `prc_parsing_rule_versions_rule_set_id_version_key`: `CREATE UNIQUE INDEX prc_parsing_rule_versions_rule_set_id_version_key ON public.prc_parsing_rule_versions USING btree (rule_set_id, version)`
- `prc_parsing_rule_versions_status_idx`: `CREATE INDEX prc_parsing_rule_versions_status_idx ON public.prc_parsing_rule_versions USING btree (rule_set_id, status)`
- `prc_parsing_rule_versions_uuid_key`: `CREATE UNIQUE INDEX prc_parsing_rule_versions_uuid_key ON public.prc_parsing_rule_versions USING btree (uuid)`

#### prc_platform_checks

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| check_kind | text / text | NO | text NOT NULL |
| verdict | text / text | NO | text NOT NULL |
| measured | jsonb / jsonb | NO | jsonb NOT NULL |
| baseline_sha256 | text / text | YES | text |
| window_from | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| window_to | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| sample_size | integer / int4 | NO | integer NOT NULL |
| requests_used | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| message | text / text | NO | text NOT NULL |
| checked_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_platform_checks_pkey`: `PRIMARY KEY (id)`
- `prc_platform_checks_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`

Indexes:
- `prc_platform_checks_pkey`: `CREATE UNIQUE INDEX prc_platform_checks_pkey ON public.prc_platform_checks USING btree (id)`
- `prc_platform_checks_platform_id_check_kind_checked_at_index`: `CREATE INDEX prc_platform_checks_platform_id_check_kind_checked_at_index ON public.prc_platform_checks USING btree (platform_id, check_kind, checked_at)`

#### prc_platforms

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| base_url | character varying / varchar | YES | character varying(255) |
| is_active | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| is_public | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| throttle | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_platforms_code_unique`: `UNIQUE (code)`
- `prc_platforms_pkey`: `PRIMARY KEY (id)`
- `prc_platforms_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_platforms_code_unique`: `CREATE UNIQUE INDEX prc_platforms_code_unique ON public.prc_platforms USING btree (code)`
- `prc_platforms_pkey`: `CREATE UNIQUE INDEX prc_platforms_pkey ON public.prc_platforms USING btree (id)`
- `prc_platforms_uuid_unique`: `CREATE UNIQUE INDEX prc_platforms_uuid_unique ON public.prc_platforms USING btree (uuid)`

#### prc_process_attempts

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| owner_token_fingerprint | bytea / bytea | NO | bytea NOT NULL |
| handler_version | text / text | NO | text NOT NULL |
| fault_signature | bytea / bytea | YES | bytea |
| fault_policy_checked_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| started_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_heartbeat_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_checkpoint_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| terminal_kind | text / text | YES | text |
| worker_host | text / text | NO | text NOT NULL |
| worker_pid | integer / int4 | NO | integer NOT NULL |
| adapter_health_id | uuid / uuid | YES | uuid |
| adapter_health_epoch | bigint / int8 | YES | bigint |
| failure_class | text / text | YES | text |
| error_code | text / text | YES | text |
| error_summary | character varying / varchar | YES | character varying(512) |
| peak_memory_bytes | bigint / int8 | YES | bigint |
| failure_context | jsonb / jsonb | YES | jsonb |
| failure_context_schema_version | smallint / int2 | YES | smallint |

Constraints:
- `prc_attempt_context_version`: `CHECK ((((failure_context IS NULL) = (failure_context_schema_version IS NULL)) AND (failure_context_schema_version = 1) AND (jsonb_typeof(failure_context) = 'object'::text)))`
- `prc_attempt_work_pair`: `UNIQUE (id, work_id)`
- `prc_process_attempts_adapter_health_epoch_check`: `CHECK (((adapter_health_epoch IS NULL) OR (adapter_health_epoch >= 1)))`
- `prc_process_attempts_adapter_health_id_fkey`: `FOREIGN KEY (adapter_health_id) REFERENCES prc_adapter_health(id)`
- `prc_process_attempts_adapter_pair`: `CHECK (((adapter_health_id IS NULL) = (adapter_health_epoch IS NULL)))`
- `prc_process_attempts_fault_signature_check`: `CHECK (((fault_signature IS NULL) OR (octet_length(fault_signature) = 32)))`
- `prc_process_attempts_generation_check`: `CHECK ((generation >= 1))`
- `prc_process_attempts_owner_token_fingerprint_check`: `CHECK ((octet_length(owner_token_fingerprint) = 32))`
- `prc_process_attempts_peak_memory_bytes_check`: `CHECK ((peak_memory_bytes >= 0))`
- `prc_process_attempts_pkey`: `PRIMARY KEY (id)`
- `prc_process_attempts_work_generation_unique`: `UNIQUE (work_id, generation)`
- `prc_process_attempts_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_attempt_work_pair`: `CREATE UNIQUE INDEX prc_attempt_work_pair ON public.prc_process_attempts USING btree (id, work_id)`
- `prc_attempts_error_work_idx`: `CREATE INDEX prc_attempts_error_work_idx ON public.prc_process_attempts USING btree (error_code, work_id) WHERE (error_code IS NOT NULL)`
- `prc_process_attempts_adapter_live`: `CREATE INDEX prc_process_attempts_adapter_live ON public.prc_process_attempts USING btree (adapter_health_id, adapter_health_epoch) WHERE ((finished_at IS NULL) AND (adapter_health_id IS NOT NULL))`
- `prc_process_attempts_fault_idx`: `CREATE INDEX prc_process_attempts_fault_idx ON public.prc_process_attempts USING btree (handler_version, fault_signature, finished_at) WHERE (fault_signature IS NOT NULL)`
- `prc_process_attempts_fault_policy_pending_idx`: `CREATE INDEX prc_process_attempts_fault_policy_pending_idx ON public.prc_process_attempts USING btree (finished_at, id) WHERE ((fault_signature IS NOT NULL) AND (fault_policy_checked_at IS NULL))`
- `prc_process_attempts_pkey`: `CREATE UNIQUE INDEX prc_process_attempts_pkey ON public.prc_process_attempts USING btree (id)`
- `prc_process_attempts_retention_finished_idx`: `CREATE INDEX prc_process_attempts_retention_finished_idx ON public.prc_process_attempts USING btree (finished_at, id) WHERE ((finished_at IS NOT NULL) AND (terminal_kind IS NOT NULL))`
- `prc_process_attempts_work_fault_idx`: `CREATE INDEX prc_process_attempts_work_fault_idx ON public.prc_process_attempts USING btree (work_id, handler_version) WHERE ((fault_signature IS NOT NULL) AND (finished_at IS NOT NULL))`
- `prc_process_attempts_work_generation_unique`: `CREATE UNIQUE INDEX prc_process_attempts_work_generation_unique ON public.prc_process_attempts USING btree (work_id, generation)`

#### prc_process_daemon_heartbeats

Retention: technical.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| instance_id | uuid / uuid | NO | uuid NOT NULL |
| daemon | text / text | NO | text NOT NULL |
| host | text / text | NO | text NOT NULL |
| pid | integer / int4 | NO | integer NOT NULL |
| started_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_tick_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_error_code | text / text | YES | text |

Constraints:
- `prc_process_daemon_heartbeats_pkey`: `PRIMARY KEY (instance_id)`

Indexes:
- `prc_process_daemon_heartbeats_pkey`: `CREATE UNIQUE INDEX prc_process_daemon_heartbeats_pkey ON public.prc_process_daemon_heartbeats USING btree (instance_id)`

#### prc_process_handler_holds

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| stage | text / text | NO | text NOT NULL |
| handler_version | text / text | NO | text NOT NULL |
| state | text / text | NO | text DEFAULT 'healthy'::text NOT NULL |
| version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| fault_signature | bytea / bytea | YES | bytea |
| incident_id | uuid / uuid | YES | uuid |
| held_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_process_handler_holds_fault_signature_check`: `CHECK (((fault_signature IS NULL) OR (octet_length(fault_signature) = 32)))`
- `prc_process_handler_holds_held_check`: `CHECK (((state <> 'held'::text) OR ((fault_signature IS NOT NULL) AND (incident_id IS NOT NULL) AND (held_at IS NOT NULL))))`
- `prc_process_handler_holds_incident_id_fkey`: `FOREIGN KEY (incident_id) REFERENCES prc_process_incidents(id)`
- `prc_process_handler_holds_pkey`: `PRIMARY KEY (id)`
- `prc_process_handler_holds_stage_version_unique`: `UNIQUE (stage, handler_version)`
- `prc_process_handler_holds_version_check`: `CHECK ((version >= 1))`

Indexes:
- `prc_process_handler_holds_pkey`: `CREATE UNIQUE INDEX prc_process_handler_holds_pkey ON public.prc_process_handler_holds USING btree (id)`
- `prc_process_handler_holds_stage_version_unique`: `CREATE UNIQUE INDEX prc_process_handler_holds_stage_version_unique ON public.prc_process_handler_holds USING btree (stage, handler_version)`

#### prc_process_incidents

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| fingerprint | bytea / bytea | NO | bytea NOT NULL |
| scope_key | text / text | NO | text NOT NULL |
| health_epoch | bigint / int8 | YES | bigint |
| kind | text / text | NO | text NOT NULL |
| state | text / text | NO | text NOT NULL |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| occurrences | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| transition_seq | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| evidence | jsonb / jsonb | NO | jsonb NOT NULL |
| evidence_schema_version | smallint / int2 | NO | smallint NOT NULL |
| acknowledged_by | bigint / int8 | YES | bigint |
| resolved_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_process_incidents_acknowledged_by_fkey`: `FOREIGN KEY (acknowledged_by) REFERENCES users(id)`
- `prc_process_incidents_evidence_schema_version_check`: `CHECK ((evidence_schema_version > 0))`
- `prc_process_incidents_fingerprint_check`: `CHECK ((octet_length(fingerprint) = 32))`
- `prc_process_incidents_occurrences_check`: `CHECK ((occurrences >= 1))`
- `prc_process_incidents_pkey`: `PRIMARY KEY (id)`
- `prc_process_incidents_transition_seq_check`: `CHECK ((transition_seq >= 0))`

Indexes:
- `prc_process_incidents_active_fingerprint_unique`: `CREATE UNIQUE INDEX prc_process_incidents_active_fingerprint_unique ON public.prc_process_incidents USING btree (fingerprint) WHERE (state <> 'resolved'::text)`
- `prc_process_incidents_pkey`: `CREATE UNIQUE INDEX prc_process_incidents_pkey ON public.prc_process_incidents USING btree (id)`
- `prc_process_incidents_state_seen_idx`: `CREATE INDEX prc_process_incidents_state_seen_idx ON public.prc_process_incidents USING btree (state, last_seen_at DESC)`

#### prc_process_lanes

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| lane_key | text / text | NO | text NOT NULL |
| parent_lane_id | uuid / uuid | YES | uuid |
| max_outstanding | integer / int4 | NO | integer NOT NULL |
| max_running | integer / int4 | NO | integer NOT NULL |
| low_watermark | integer / int4 | NO | integer NOT NULL |
| refill_max | integer / int4 | NO | integer NOT NULL |
| policy_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| fairness_cursor | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| fairness_cursor_schema_version | smallint / int2 | NO | smallint DEFAULT 1 NOT NULL |

Constraints:
- `prc_process_lanes_check`: `CHECK (((max_running > 0) AND (max_running <= max_outstanding)))`
- `prc_process_lanes_check1`: `CHECK (((low_watermark >= 0) AND (low_watermark < max_outstanding)))`
- `prc_process_lanes_check2`: `CHECK (((refill_max > 0) AND (refill_max <= max_outstanding)))`
- `prc_process_lanes_fairness_cursor_schema_version_check`: `CHECK ((fairness_cursor_schema_version > 0))`
- `prc_process_lanes_lane_key_unique`: `UNIQUE (lane_key)`
- `prc_process_lanes_max_outstanding_check`: `CHECK ((max_outstanding > 0))`
- `prc_process_lanes_parent_lane_id_fkey`: `FOREIGN KEY (parent_lane_id) REFERENCES prc_process_lanes(id)`
- `prc_process_lanes_pkey`: `PRIMARY KEY (id)`
- `prc_process_lanes_policy_version_check`: `CHECK ((policy_version >= 1))`

Indexes:
- `prc_process_lanes_lane_key_unique`: `CREATE UNIQUE INDEX prc_process_lanes_lane_key_unique ON public.prc_process_lanes USING btree (lane_key)`
- `prc_process_lanes_pkey`: `CREATE UNIQUE INDEX prc_process_lanes_pkey ON public.prc_process_lanes USING btree (id)`

#### prc_process_metric_totals

Retention: projection.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| projector_key | text / text | NO | text NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| metric_key | text / text | NO | text NOT NULL |
| dimension_key | text / text | NO | text NOT NULL |
| value | bigint / int8 | NO | bigint NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_process_metric_totals_generation_check`: `CHECK ((generation > 0))`
- `prc_process_metric_totals_pkey`: `PRIMARY KEY (projector_key, generation, metric_key, dimension_key)`
- `prc_process_metric_totals_projector_key_fkey`: `FOREIGN KEY (projector_key) REFERENCES prc_process_projection_states(projector_key)`
- `prc_process_metric_totals_value_check`: `CHECK ((value >= 0))`

Indexes:
- `prc_process_metric_totals_pkey`: `CREATE UNIQUE INDEX prc_process_metric_totals_pkey ON public.prc_process_metric_totals USING btree (projector_key, generation, metric_key, dimension_key)`

#### prc_process_outbox

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| message_id | uuid / uuid | NO | uuid NOT NULL |
| dedup_key | text / text | NO | text NOT NULL |
| kind | text / text | NO | text NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| payload_schema_version | smallint / int2 | NO | smallint NOT NULL |
| available_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| claim_token | uuid / uuid | YES | uuid |
| claim_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| published_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| attempts | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| last_error_code | text / text | YES | text |
| apply_failures | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_process_outbox_apply_failures_check1`: `CHECK ((apply_failures >= 0))`
- `prc_process_outbox_attempts_check1`: `CHECK ((attempts >= 0))`
- `prc_process_outbox_payload_schema_version_check`: `CHECK ((payload_schema_version > 0))`
- `prc_process_outbox_pkey`: `PRIMARY KEY (created_at, message_id)`

Indexes:
- `prc_process_outbox_pending_dedup_idx`: `CREATE INDEX prc_process_outbox_pending_dedup_idx ON ONLY public.prc_process_outbox USING btree (dedup_key) WHERE (published_at IS NULL)`
- `prc_process_outbox_pending_idx`: `CREATE INDEX prc_process_outbox_pending_idx ON ONLY public.prc_process_outbox USING btree (kind, available_at, message_id) WHERE (published_at IS NULL)`
- `prc_process_outbox_pkey`: `CREATE UNIQUE INDEX prc_process_outbox_pkey ON ONLY public.prc_process_outbox USING btree (created_at, message_id)`
- `prc_process_outbox_published_idx`: `CREATE INDEX prc_process_outbox_published_idx ON ONLY public.prc_process_outbox USING btree (published_at, message_id) WHERE (published_at IS NOT NULL)`
- `prc_process_outbox_quarantined_idx`: `CREATE INDEX prc_process_outbox_quarantined_idx ON ONLY public.prc_process_outbox USING btree (kind, available_at, message_id) WHERE ((published_at IS NULL) AND starts_with(last_error_code, 'quarantined_'::text))`

#### prc_process_outbox_dead

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| message_id | uuid / uuid | NO | uuid NOT NULL |
| dedup_key | text / text | NO | text NOT NULL |
| kind | text / text | NO | text NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| payload_schema_version | smallint / int2 | NO | smallint NOT NULL |
| available_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| attempts | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| apply_failures | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| last_error_code | text / text | YES | text |
| source_partition | text / text | NO | text NOT NULL |
| dead_reason | text / text | NO | text NOT NULL |
| moved_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_process_outbox_dead_apply_failures_check`: `CHECK ((apply_failures >= 0))`
- `prc_process_outbox_dead_attempts_check`: `CHECK ((attempts >= 0))`
- `prc_process_outbox_dead_payload_schema_version_check`: `CHECK ((payload_schema_version > 0))`
- `prc_process_outbox_dead_pkey`: `PRIMARY KEY (message_id)`

Indexes:
- `prc_process_outbox_dead_moved_at_idx`: `CREATE INDEX prc_process_outbox_dead_moved_at_idx ON public.prc_process_outbox_dead USING btree (moved_at DESC)`
- `prc_process_outbox_dead_pkey`: `CREATE UNIQUE INDEX prc_process_outbox_dead_pkey ON public.prc_process_outbox_dead USING btree (message_id)`

#### prc_process_outbox_dedup

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| dedup_key | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_process_outbox_dedup_pkey`: `PRIMARY KEY (dedup_key)`

Indexes:
- `prc_process_outbox_dedup_created_at_idx`: `CREATE INDEX prc_process_outbox_dedup_created_at_idx ON public.prc_process_outbox_dedup USING btree (created_at)`
- `prc_process_outbox_dedup_pkey`: `CREATE UNIQUE INDEX prc_process_outbox_dedup_pkey ON public.prc_process_outbox_dedup USING btree (dedup_key)`

#### prc_process_projection_receipts

Retention: projection.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| projector_key | text / text | NO | text NOT NULL |
| event_occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| event_id | uuid / uuid | NO | uuid NOT NULL |
| applied_generation | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| applied_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `prc_process_projection_receipts_applied_generation_check`: `CHECK ((applied_generation > 0))`
- `prc_process_projection_receipts_pkey`: `PRIMARY KEY (projector_key, event_occurred_at, event_id)`
- `prc_process_projection_receipts_projector_key_fkey`: `FOREIGN KEY (projector_key) REFERENCES prc_process_projection_states(projector_key)`

Indexes:
- `prc_process_projection_receipts_event_idx`: `CREATE INDEX prc_process_projection_receipts_event_idx ON ONLY public.prc_process_projection_receipts USING btree (event_occurred_at, event_id)`
- `prc_process_projection_receipts_pkey`: `CREATE UNIQUE INDEX prc_process_projection_receipts_pkey ON ONLY public.prc_process_projection_receipts USING btree (projector_key, event_occurred_at, event_id)`

#### prc_process_projection_states

Retention: projection.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| projector_key | text / text | NO | text NOT NULL |
| mode | text / text | NO | text NOT NULL |
| active_generation | bigint / int8 | NO | bigint NOT NULL |
| catalog_hash | bytea / bytea | NO | bytea NOT NULL |
| history_complete | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| history_pruned_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| maintenance_token | uuid / uuid | YES | uuid |
| maintenance_started_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| rebuilt_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_process_projection_states_active_generation_check`: `CHECK ((active_generation > 0))`
- `prc_process_projection_states_catalog_hash_check`: `CHECK ((octet_length(catalog_hash) = 32))`
- `prc_process_projection_states_history_check`: `CHECK ((history_complete = (history_pruned_at IS NULL)))`
- `prc_process_projection_states_maintenance_started_check`: `CHECK (((mode = 'maintenance'::text) = (maintenance_started_at IS NOT NULL)))`
- `prc_process_projection_states_maintenance_token_check`: `CHECK (((mode = 'maintenance'::text) = (maintenance_token IS NOT NULL)))`
- `prc_process_projection_states_pkey`: `PRIMARY KEY (projector_key)`

Indexes:
- `prc_process_projection_states_pkey`: `CREATE UNIQUE INDEX prc_process_projection_states_pkey ON public.prc_process_projection_states USING btree (projector_key)`

#### prc_process_reservations

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| admission_group_id | uuid / uuid | NO | uuid NOT NULL |
| lane_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| stage | text / text | NO | text NOT NULL |
| state | text / text | NO | text NOT NULL |

Constraints:
- `prc_process_reservations_admission_group_id_fkey`: `FOREIGN KEY (admission_group_id) REFERENCES prc_admission_groups(id) ON DELETE CASCADE`
- `prc_process_reservations_lane_id_fkey`: `FOREIGN KEY (lane_id) REFERENCES prc_process_lanes(id)`
- `prc_process_reservations_pkey`: `PRIMARY KEY (admission_group_id, lane_id)`
- `prc_process_reservations_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_process_reservations_lane_state_idx`: `CREATE INDEX prc_process_reservations_lane_state_idx ON public.prc_process_reservations USING btree (lane_id, state)`
- `prc_process_reservations_pkey`: `CREATE UNIQUE INDEX prc_process_reservations_pkey ON public.prc_process_reservations USING btree (admission_group_id, lane_id)`
- `prc_process_reservations_work_idx`: `CREATE INDEX prc_process_reservations_work_idx ON public.prc_process_reservations USING btree (work_id)`

#### prc_process_run_work

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| run_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| relation | text / text | NO | text NOT NULL |
| accounting_role | text / text | NO | text NOT NULL |

Constraints:
- `prc_process_run_work_pkey`: `PRIMARY KEY (run_id, work_id)`
- `prc_process_run_work_run_id_fkey`: `FOREIGN KEY (run_id) REFERENCES prc_process_runs(id)`
- `prc_process_run_work_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_process_run_work_pkey`: `CREATE UNIQUE INDEX prc_process_run_work_pkey ON public.prc_process_run_work USING btree (run_id, work_id)`
- `prc_process_run_work_work_idx`: `CREATE INDEX prc_process_run_work_work_idx ON public.prc_process_run_work USING btree (work_id)`

#### prc_process_runs

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| kind | text / text | NO | text NOT NULL |
| trigger_key | text / text | YES | text |
| profile_id | bigint / int8 | YES | bigint |
| configuration_snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| configuration_schema_version | smallint / int2 | NO | smallint NOT NULL |
| configuration_hash | bytea / bytea | NO | bytea NOT NULL |
| requested_by | bigint / int8 | YES | bigint |
| requested_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| started_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| discovery_closed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| cancel_requested_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| discovery_outcome | text / text | NO | text DEFAULT 'collecting'::text NOT NULL |
| discovery_reason_code | text / text | YES | text |
| transition_seq | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| projection_version | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |

Constraints:
- `prc_process_runs_configuration_hash_check`: `CHECK ((octet_length(configuration_hash) = 32))`
- `prc_process_runs_configuration_schema_version_check`: `CHECK ((configuration_schema_version > 0))`
- `prc_process_runs_discovery_closed_check`: `CHECK (((discovery_outcome = 'collecting'::text) = (discovery_closed_at IS NULL)))`
- `prc_process_runs_discovery_reason_check`: `CHECK (((discovery_outcome = 'incomplete'::text) = (discovery_reason_code IS NOT NULL)))`
- `prc_process_runs_pkey`: `PRIMARY KEY (id)`
- `prc_process_runs_profile_id_fkey`: `FOREIGN KEY (profile_id) REFERENCES prc_crawlers(id)`
- `prc_process_runs_projection_version_check`: `CHECK ((projection_version >= 0))`
- `prc_process_runs_requested_by_fkey`: `FOREIGN KEY (requested_by) REFERENCES users(id)`
- `prc_process_runs_transition_seq_check`: `CHECK ((transition_seq >= 0))`
- `prc_process_runs_trigger_key_unique`: `UNIQUE (trigger_key)`

Indexes:
- `prc_process_runs_pkey`: `CREATE UNIQUE INDEX prc_process_runs_pkey ON public.prc_process_runs USING btree (id)`
- `prc_process_runs_requested_idx`: `CREATE INDEX prc_process_runs_requested_idx ON public.prc_process_runs USING btree (requested_at DESC)`
- `prc_process_runs_trigger_key_unique`: `CREATE UNIQUE INDEX prc_process_runs_trigger_key_unique ON public.prc_process_runs USING btree (trigger_key)`
- `prc_retention_manual_idx`: `CREATE INDEX prc_retention_manual_idx ON public.prc_process_runs USING btree (split_part(trigger_key, ':'::text, 2)) WHERE ((trigger_key ~~ 'document-analysis:%'::text) AND (discovery_outcome = 'collecting'::text) AND (cancel_requested_at IS NULL))`
- `prc_runs_manual_gc_idx`: `CREATE INDEX prc_runs_manual_gc_idx ON public.prc_process_runs USING btree (((configuration_snapshot ->> 'document_id'::text))) WHERE ((trigger_key ~~ 'document-analysis:%'::text) AND (discovery_outcome = 'collecting'::text))`

#### prc_process_transitions

Retention: journal.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| event_id | uuid / uuid | NO | uuid NOT NULL |
| entity_kind | text / text | NO | text NOT NULL |
| work_id | uuid / uuid | YES | uuid |
| run_id | uuid / uuid | YES | uuid |
| control_id | uuid / uuid | YES | uuid |
| incident_id | uuid / uuid | YES | uuid |
| entity_seq | bigint / int8 | NO | bigint NOT NULL |
| previous_state | text / text | YES | text |
| new_state | text / text | NO | text NOT NULL |
| reason_code | text / text | YES | text |
| actor_kind | text / text | NO | text NOT NULL |
| actor_id | bigint / int8 | YES | bigint |
| generation | bigint / int8 | YES | bigint |
| details | jsonb / jsonb | YES | jsonb |
| details_schema_version | smallint / int2 | YES | smallint |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| schema_version | smallint / int2 | NO | smallint NOT NULL |

Constraints:
- `prc_process_transitions_control_id_fkey`: `FOREIGN KEY (control_id) REFERENCES prc_control_scopes(id)`
- `prc_process_transitions_details_schema_check`: `CHECK (((details IS NULL) = (details_schema_version IS NULL)))`
- `prc_process_transitions_details_schema_version_check`: `CHECK ((details_schema_version > 0))`
- `prc_process_transitions_entity_check`: `CHECK (((num_nonnulls(work_id, run_id, control_id, incident_id) = 1) AND (((entity_kind = 'work'::text) AND (work_id IS NOT NULL)) OR ((entity_kind = 'run'::text) AND (run_id IS NOT NULL)) OR ((entity_kind = 'control'::text) AND (control_id IS NOT NULL)) OR ((entity_kind = 'incident'::text) AND (incident_id IS NOT NULL)))))`
- `prc_process_transitions_entity_seq_check`: `CHECK ((entity_seq >= 1))`
- `prc_process_transitions_incident_id_fkey`: `FOREIGN KEY (incident_id) REFERENCES prc_process_incidents(id)`
- `prc_process_transitions_pkey`: `PRIMARY KEY (occurred_at, event_id)`
- `prc_process_transitions_run_id_fkey`: `FOREIGN KEY (run_id) REFERENCES prc_process_runs(id)`
- `prc_process_transitions_schema_version_check`: `CHECK ((schema_version > 0))`
- `prc_process_transitions_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_process_transitions_control_seq_unique`: `CREATE UNIQUE INDEX prc_process_transitions_control_seq_unique ON ONLY public.prc_process_transitions USING btree (control_id, entity_seq, occurred_at) WHERE (control_id IS NOT NULL)`
- `prc_process_transitions_incident_seq_unique`: `CREATE UNIQUE INDEX prc_process_transitions_incident_seq_unique ON ONLY public.prc_process_transitions USING btree (incident_id, entity_seq, occurred_at) WHERE (incident_id IS NOT NULL)`
- `prc_process_transitions_pkey`: `CREATE UNIQUE INDEX prc_process_transitions_pkey ON ONLY public.prc_process_transitions USING btree (occurred_at, event_id)`
- `prc_process_transitions_run_seq_unique`: `CREATE UNIQUE INDEX prc_process_transitions_run_seq_unique ON ONLY public.prc_process_transitions USING btree (run_id, entity_seq, occurred_at) WHERE (run_id IS NOT NULL)`
- `prc_process_transitions_run_time_idx`: `CREATE INDEX prc_process_transitions_run_time_idx ON ONLY public.prc_process_transitions USING btree (run_id, occurred_at, event_id) WHERE (run_id IS NOT NULL)`
- `prc_process_transitions_work_seq_unique`: `CREATE UNIQUE INDEX prc_process_transitions_work_seq_unique ON ONLY public.prc_process_transitions USING btree (work_id, entity_seq, occurred_at) WHERE (work_id IS NOT NULL)`
- `prc_process_transitions_work_state_time_idx`: `CREATE INDEX prc_process_transitions_work_state_time_idx ON ONLY public.prc_process_transitions USING btree (entity_kind, new_state, occurred_at) WHERE (entity_kind = 'work'::text)`
- `prc_process_transitions_work_time_idx`: `CREATE INDEX prc_process_transitions_work_time_idx ON ONLY public.prc_process_transitions USING btree (work_id, occurred_at, event_id) WHERE (work_id IS NOT NULL)`

#### prc_process_work

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| stage | text / text | NO | text NOT NULL |
| work_key | bytea / bytea | NO | bytea NOT NULL |
| work_identity | jsonb / jsonb | NO | jsonb NOT NULL |
| work_identity_schema_version | smallint / int2 | NO | smallint NOT NULL |
| intent_id | uuid / uuid | YES | uuid |
| input_revision | bigint / int8 | NO | bigint NOT NULL |
| input_hash | bytea / bytea | NO | bytea NOT NULL |
| input_payload | jsonb / jsonb | NO | jsonb NOT NULL |
| input_schema_version | smallint / int2 | NO | smallint NOT NULL |
| state | text / text | NO | text NOT NULL |
| reason_code | text / text | YES | text |
| due_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| provider_recovery_due_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| priority | smallint / int2 | NO | smallint DEFAULT 100 NOT NULL |
| platform_id | bigint / int8 | YES | bigint |
| cohort_key | text / text | NO | text NOT NULL |
| origin_run_id | uuid / uuid | YES | uuid |
| crawl_block_id | uuid / uuid | YES | uuid |
| procurement_id | bigint / int8 | YES | bigint |
| document_id | bigint / int8 | YES | bigint |
| document_version_id | bigint / int8 | YES | bigint |
| analysis_window_id | uuid / uuid | YES | uuid |
| analysis_run_id | uuid / uuid | YES | uuid |
| generation | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| owner_token | uuid / uuid | YES | uuid |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| heartbeat_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| dispatch_generation | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| dispatch_claim_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| checkpoint | jsonb / jsonb | YES | jsonb |
| checkpoint_schema_version | smallint / int2 | YES | smallint |
| checkpoint_seq | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| execution_attempts | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| transport_attempts | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| semantic_reasks | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| item_failures | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| infrastructure_interruptions | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| transition_seq | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_error_code | text / text | YES | text |
| last_failure_attempt_id | uuid / uuid | YES | uuid |
| quarantine_tier | text / text | YES | text |
| quarantined_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| consecutive_deferrals | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| proxy_wait_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| proxy_owner_generation | bigint / int8 | YES | bigint |

Constraints:
- `prc_process_work_admitted_claim_check`: `CHECK (((state = 'admitted'::text) = (dispatch_claim_until IS NOT NULL)))`
- `prc_process_work_analysis_run_fk`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_process_work_analysis_window_fk`: `FOREIGN KEY (analysis_window_id) REFERENCES prc_analysis_windows(id)`
- `prc_process_work_checkpoint_schema_check`: `CHECK (((checkpoint IS NULL) = (checkpoint_schema_version IS NULL)))`
- `prc_process_work_checkpoint_schema_version_check`: `CHECK ((checkpoint_schema_version > 0))`
- `prc_process_work_checkpoint_seq_check`: `CHECK ((checkpoint_seq >= 0))`
- `prc_process_work_consecutive_deferrals_check`: `CHECK ((consecutive_deferrals >= 0))`
- `prc_process_work_crawl_block_id_fkey`: `FOREIGN KEY (crawl_block_id) REFERENCES prc_crawl_blocks(id)`
- `prc_process_work_deferred_due_check`: `CHECK (((state <> 'deferred'::text) OR (due_at IS NOT NULL)))`
- `prc_process_work_dispatch_generation_check`: `CHECK ((dispatch_generation >= 0))`
- `prc_process_work_document_id_fkey`: `FOREIGN KEY (document_id) REFERENCES prc_documents(id)`
- `prc_process_work_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_process_work_due_state_check`: `CHECK (((due_at IS NULL) OR (state = 'deferred'::text)))`
- `prc_process_work_execution_attempts_check`: `CHECK ((execution_attempts >= 0))`
- `prc_process_work_generation_check`: `CHECK ((generation >= 0))`
- `prc_process_work_infrastructure_interruptions_check`: `CHECK ((infrastructure_interruptions >= 0))`
- `prc_process_work_input_hash_check`: `CHECK ((octet_length(input_hash) = 32))`
- `prc_process_work_input_revision_check`: `CHECK ((input_revision >= 1))`
- `prc_process_work_input_schema_version_check`: `CHECK ((input_schema_version > 0))`
- `prc_process_work_intent_id_fkey`: `FOREIGN KEY (intent_id) REFERENCES prc_operation_intents(id)`
- `prc_process_work_item_failures_check`: `CHECK (((item_failures >= 0) AND (item_failures <= 3)))`
- `prc_process_work_last_failure_attempt_id_fkey`: `FOREIGN KEY (last_failure_attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_process_work_origin_run_id_fkey`: `FOREIGN KEY (origin_run_id) REFERENCES prc_process_runs(id)`
- `prc_process_work_owner_check`: `CHECK ((((stage = 'listing'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (crawl_block_id IS NOT NULL)) OR ((stage = ANY (ARRAY['detail'::text, 'status_refresh'::text])) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (procurement_id IS NOT NULL)) OR ((stage = ANY (ARRAY['prepare'::text, 'screening'::text])) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (document_version_id IS NOT NULL)) OR ((stage = 'extraction'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND ((analysis_window_id IS NOT NULL) OR (analysis_run_id IS NOT NULL))) OR ((stage = 'publication'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (analysis_run_id IS NOT NULL)) OR ((stage = 'download'::text) AND (num_nonnulls(crawl_block_id, procurement_id, document_id, document_version_id, analysis_window_id, analysis_run_id) = 1) AND (document_id IS NOT NULL))))`
- `prc_process_work_pkey`: `PRIMARY KEY (id)`
- `prc_process_work_platform_id_fkey`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_process_work_procurement_id_fkey`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id)`
- `prc_process_work_provider_recovery_due_check`: `CHECK ((((state = 'blocked'::text) AND (reason_code = 'provider_result_unknown'::text)) = (provider_recovery_due_at IS NOT NULL)))`
- `prc_process_work_quarantine_tier_check`: `CHECK ((quarantine_tier = ANY (ARRAY['auto_retry_exhausted'::text, 'structural'::text, 'resource_limit'::text])))`
- `prc_process_work_reason_check`: `CHECK (((state <> ALL (ARRAY['deferred'::text, 'blocked'::text, 'failed_item'::text, 'cancelled'::text, 'superseded'::text])) OR (reason_code IS NOT NULL)))`
- `prc_process_work_running_lease_check`: `CHECK ((((state = 'running'::text) AND (owner_token IS NOT NULL) AND (lease_until IS NOT NULL)) OR ((state <> 'running'::text) AND (owner_token IS NULL) AND (lease_until IS NULL))))`
- `prc_process_work_semantic_reasks_check`: `CHECK ((semantic_reasks >= 0))`
- `prc_process_work_transition_seq_check`: `CHECK ((transition_seq >= 0))`
- `prc_process_work_transport_attempts_check`: `CHECK ((transport_attempts >= 0))`
- `prc_process_work_work_identity_schema_version_check`: `CHECK ((work_identity_schema_version > 0))`
- `prc_process_work_work_key_check`: `CHECK ((octet_length(work_key) = 32))`
- `prc_process_work_work_key_unique`: `UNIQUE (work_key)`
- `prc_quarantine_pair`: `CHECK (((quarantined_at IS NULL) = (quarantine_tier IS NULL)))`

Indexes:
- `prc_process_work_analysis_run_idx`: `CREATE INDEX prc_process_work_analysis_run_idx ON public.prc_process_work USING btree (analysis_run_id) WHERE (analysis_run_id IS NOT NULL)`
- `prc_process_work_analysis_window_idx`: `CREATE INDEX prc_process_work_analysis_window_idx ON public.prc_process_work USING btree (analysis_window_id) WHERE (analysis_window_id IS NOT NULL)`
- `prc_process_work_claim_idx`: `CREATE INDEX prc_process_work_claim_idx ON public.prc_process_work USING btree (dispatch_claim_until, id) WHERE (state = 'admitted'::text)`
- `prc_process_work_crawl_block_idx`: `CREATE INDEX prc_process_work_crawl_block_idx ON public.prc_process_work USING btree (crawl_block_id) WHERE (crawl_block_id IS NOT NULL)`
- `prc_process_work_detail_latest_idx`: `CREATE INDEX prc_process_work_detail_latest_idx ON public.prc_process_work USING btree (procurement_id, created_at DESC, id DESC) WHERE ((stage = 'detail'::text) AND (procurement_id IS NOT NULL))`
- `prc_process_work_document_idx`: `CREATE INDEX prc_process_work_document_idx ON public.prc_process_work USING btree (document_id) WHERE (document_id IS NOT NULL)`
- `prc_process_work_document_version_idx`: `CREATE INDEX prc_process_work_document_version_idx ON public.prc_process_work USING btree (document_version_id) WHERE (document_version_id IS NOT NULL)`
- `prc_process_work_due_idx`: `CREATE INDEX prc_process_work_due_idx ON public.prc_process_work USING btree (due_at, priority, id) WHERE (state = ANY (ARRAY['ready'::text, 'deferred'::text]))`
- `prc_process_work_fairness_idx`: `CREATE INDEX prc_process_work_fairness_idx ON public.prc_process_work USING btree (stage, cohort_key, created_at, id) WHERE (state = ANY (ARRAY['ready'::text, 'deferred'::text]))`
- `prc_process_work_last_failure_attempt_idx`: `CREATE INDEX prc_process_work_last_failure_attempt_idx ON public.prc_process_work USING btree (last_failure_attempt_id) WHERE (last_failure_attempt_id IS NOT NULL)`
- `prc_process_work_lease_idx`: `CREATE INDEX prc_process_work_lease_idx ON public.prc_process_work USING btree (lease_until, id) WHERE (state = 'running'::text)`
- `prc_process_work_pkey`: `CREATE UNIQUE INDEX prc_process_work_pkey ON public.prc_process_work USING btree (id)`
- `prc_process_work_procurement_idx`: `CREATE INDEX prc_process_work_procurement_idx ON public.prc_process_work USING btree (procurement_id) WHERE (procurement_id IS NOT NULL)`
- `prc_process_work_provider_recovery_due_idx`: `CREATE INDEX prc_process_work_provider_recovery_due_idx ON public.prc_process_work USING btree (provider_recovery_due_at, id) WHERE ((state = 'blocked'::text) AND (reason_code = 'provider_result_unknown'::text))`
- `prc_process_work_retention_terminal_idx`: `CREATE INDEX prc_process_work_retention_terminal_idx ON public.prc_process_work USING btree (updated_at, id) WHERE (state = ANY (ARRAY['succeeded'::text, 'failed_item'::text, 'cancelled'::text, 'superseded'::text]))`
- `prc_process_work_run_idx`: `CREATE INDEX prc_process_work_run_idx ON public.prc_process_work USING btree (origin_run_id, stage, state)`
- `prc_process_work_updated_idx`: `CREATE INDEX prc_process_work_updated_idx ON public.prc_process_work USING btree (updated_at DESC)`
- `prc_process_work_work_key_unique`: `CREATE UNIQUE INDEX prc_process_work_work_key_unique ON public.prc_process_work USING btree (work_key)`
- `prc_work_analysis_problem_idx`: `CREATE INDEX prc_work_analysis_problem_idx ON public.prc_process_work USING btree (state, reason_code) WHERE ((state = ANY (ARRAY['blocked'::text, 'failed_item'::text, 'cancelled'::text])) AND ((analysis_run_id IS NOT NULL) OR (analysis_window_id IS NOT NULL) OR (stage = 'screening'::text)))`
- `prc_work_intent_retention_idx`: `CREATE INDEX prc_work_intent_retention_idx ON public.prc_process_work USING btree (intent_id) WHERE (intent_id IS NOT NULL)`
- `prc_work_priority_idx`: `CREATE INDEX prc_work_priority_idx ON public.prc_process_work USING btree (stage, cohort_key, priority, created_at, id) WHERE ((state = ANY (ARRAY['ready'::text, 'deferred'::text])) AND (cohort_key <> 'manual'::text))`
- `prc_work_proxy_queue_idx`: `CREATE INDEX prc_work_proxy_queue_idx ON public.prc_process_work USING btree (proxy_wait_since, id) WHERE ((proxy_wait_since IS NOT NULL) OR (proxy_owner_generation IS NOT NULL))`
- `prc_work_quarantine_idx`: `CREATE INDEX prc_work_quarantine_idx ON public.prc_process_work USING btree (quarantined_at, id) WHERE (quarantine_tier IS NOT NULL)`
- `prc_work_retry_gc_idx`: `CREATE INDEX prc_work_retry_gc_idx ON public.prc_process_work USING btree ((((work_identity -> 'manual_retry'::text) ->> 'retry_of_work_id'::text))) WHERE (((work_identity -> 'manual_retry'::text) ->> 'retry_of_work_id'::text) IS NOT NULL)`

#### prc_procurement_documents

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| document_id | bigint / int8 | NO | bigint NOT NULL |
| observed_at | timestamp with time zone / timestamptz | NO | timestamp(6) with time zone NOT NULL |
| removed_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |

Constraints:
- `prc_procurement_documents_document_id_foreign`: `FOREIGN KEY (document_id) REFERENCES prc_documents(id)`
- `prc_procurement_documents_pkey`: `PRIMARY KEY (procurement_id, document_id)`
- `prc_procurement_documents_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id)`

Indexes:
- `prc_procurement_documents_pkey`: `CREATE UNIQUE INDEX prc_procurement_documents_pkey ON public.prc_procurement_documents USING btree (procurement_id, document_id)`
- `prc_retention_links_idx`: `CREATE INDEX prc_retention_links_idx ON public.prc_procurement_documents USING btree (document_id)`

#### prc_procurement_parties

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| organization_id | bigint / int8 | NO | bigint NOT NULL |
| role | character varying / varchar | NO | character varying(255) NOT NULL |
| first_seen_revision_id | bigint / int8 | YES | bigint |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_procurement_parties_organization_id_foreign`: `FOREIGN KEY (organization_id) REFERENCES org_organizations(id) ON DELETE CASCADE`
- `prc_procurement_parties_pkey`: `PRIMARY KEY (id)`
- `prc_procurement_parties_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`
- `prc_procurement_parties_procurement_id_organization_id_role_uni`: `UNIQUE (procurement_id, organization_id, role)`

Indexes:
- `prc_procurement_parties_organization_id_index`: `CREATE INDEX prc_procurement_parties_organization_id_index ON public.prc_procurement_parties USING btree (organization_id)`
- `prc_procurement_parties_pkey`: `CREATE UNIQUE INDEX prc_procurement_parties_pkey ON public.prc_procurement_parties USING btree (id)`
- `prc_procurement_parties_procurement_id_index`: `CREATE INDEX prc_procurement_parties_procurement_id_index ON public.prc_procurement_parties USING btree (procurement_id)`
- `prc_procurement_parties_procurement_id_organization_id_role_uni`: `CREATE UNIQUE INDEX prc_procurement_parties_procurement_id_organization_id_role_uni ON public.prc_procurement_parties USING btree (procurement_id, organization_id, role)`

#### prc_procurements

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| registry_id | bigint / int8 | NO | bigint NOT NULL |
| source_identity_type | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| source_identity_value | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| title | text / text | NO | text NOT NULL |
| status | text / text | NO | text NOT NULL |
| source_stage | text / text | NO | text NOT NULL |
| procedure_type | text / text | YES | text |
| procedure_type_raw | text / text | YES | text |
| customer_org_id | bigint / int8 | YES | bigint |
| initial_price | numeric / numeric | YES | numeric(18,2) |
| currency | character / bpchar | YES | character(3) |
| advance_percent | numeric / numeric | YES | numeric(5,2) |
| okved_code | text / text | YES | text |
| okved_additional | text / text | YES | text |
| region_code | text / text | YES | text |
| published_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| source_updated_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| source_updated_has_day_precision | boolean / bool | YES | boolean |
| source_updated_before | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| source_observed_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |
| source_order_ambiguous | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| bidding_starts_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| bidding_ends_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| summary_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| detail_url | text / text | YES | text |
| succeeded_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| current_revision_id | bigint / int8 | YES | bigint |
| current_revision_detected_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| revision_count | integer / int4 | NO | integer DEFAULT 1 NOT NULL |
| ignored_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| ignore_reason | text / text | YES | text |
| attributes | jsonb / jsonb | YES | jsonb |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| head_generation | bigint / int8 | NO | bigint DEFAULT '1'::bigint NOT NULL |
| detail_cycle_seq | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| status_cycle_seq | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| next_status_due_at | timestamp with time zone / timestamptz | YES | timestamp(6) with time zone |

Constraints:
- `prc_procurements_customer_org_id_foreign`: `FOREIGN KEY (customer_org_id) REFERENCES org_organizations(id) ON DELETE SET NULL`
- `prc_procurements_detail_cycle_seq_check`: `CHECK ((detail_cycle_seq >= 0))`
- `prc_procurements_head_generation_check`: `CHECK ((head_generation >= 1))`
- `prc_procurements_pkey`: `PRIMARY KEY (id)`
- `prc_procurements_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_procurements_registry_platform_fk`: `FOREIGN KEY (registry_id, platform_id) REFERENCES prc_registries(id, platform_id)`
- `prc_procurements_source_identity_type_check`: `CHECK ((source_identity_type ~ '^[a-z][a-z0-9_.:-]{0,95}$'::text))`
- `prc_procurements_source_identity_unique`: `UNIQUE (platform_id, source_identity_type, source_identity_value)`
- `prc_procurements_source_identity_value_check`: `CHECK (((char_length(source_identity_value) >= 1) AND (char_length(source_identity_value) <= 200)))`
- `prc_procurements_status_cycle_seq_check`: `CHECK ((status_cycle_seq >= 0))`
- `prc_procurements_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_procurements_customer_org_id_index`: `CREATE INDEX prc_procurements_customer_org_id_index ON public.prc_procurements USING btree (customer_org_id)`
- `prc_procurements_okved_additional_index`: `CREATE INDEX prc_procurements_okved_additional_index ON public.prc_procurements USING btree (okved_additional)`
- `prc_procurements_okved_code_index`: `CREATE INDEX prc_procurements_okved_code_index ON public.prc_procurements USING btree (okved_code)`
- `prc_procurements_pkey`: `CREATE UNIQUE INDEX prc_procurements_pkey ON public.prc_procurements USING btree (id)`
- `prc_procurements_published_at_index`: `CREATE INDEX prc_procurements_published_at_index ON public.prc_procurements USING btree (published_at)`
- `prc_procurements_region_code_index`: `CREATE INDEX prc_procurements_region_code_index ON public.prc_procurements USING btree (region_code)`
- `prc_procurements_registry_id_status_published_at_index`: `CREATE INDEX prc_procurements_registry_id_status_published_at_index ON public.prc_procurements USING btree (registry_id, status, published_at)`
- `prc_procurements_source_identity_unique`: `CREATE UNIQUE INDEX prc_procurements_source_identity_unique ON public.prc_procurements USING btree (platform_id, source_identity_type, source_identity_value)`
- `prc_procurements_source_updated_at_index`: `CREATE INDEX prc_procurements_source_updated_at_index ON public.prc_procurements USING btree (source_updated_at)`
- `prc_procurements_status_bidding_ends_at_index`: `CREATE INDEX prc_procurements_status_bidding_ends_at_index ON public.prc_procurements USING btree (status, bidding_ends_at)`
- `prc_procurements_succeeded_at_index`: `CREATE INDEX prc_procurements_succeeded_at_index ON public.prc_procurements USING btree (succeeded_at) WHERE (succeeded_at IS NOT NULL)`
- `prc_procurements_uuid_unique`: `CREATE UNIQUE INDEX prc_procurements_uuid_unique ON public.prc_procurements USING btree (uuid)`

#### prc_protocols

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| type | text / text | NO | text NOT NULL |
| stage | text / text | YES | text |
| source_number | text / text | YES | text |
| signed_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| published_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| document_version_id | bigint / int8 | YES | bigint |
| payload | jsonb / jsonb | YES | jsonb |
| created_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |

Constraints:
- `prc_protocols_document_version_id_foreign`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE SET NULL`
- `prc_protocols_pkey`: `PRIMARY KEY (id)`
- `prc_protocols_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE CASCADE`
- `prc_protocols_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_protocols_document_version_id_index`: `CREATE INDEX prc_protocols_document_version_id_index ON public.prc_protocols USING btree (document_version_id)`
- `prc_protocols_pkey`: `CREATE UNIQUE INDEX prc_protocols_pkey ON public.prc_protocols USING btree (id)`
- `prc_protocols_procurement_id_index`: `CREATE INDEX prc_protocols_procurement_id_index ON public.prc_protocols USING btree (procurement_id)`
- `prc_protocols_uuid_unique`: `CREATE UNIQUE INDEX prc_protocols_uuid_unique ON public.prc_protocols USING btree (uuid)`

#### prc_proxyma_target_links

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| source_target_id | uuid / uuid | NO | uuid NOT NULL |
| tenant_key | text / text | NO | text NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| source_revision | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `prc_proxyma_target_links_pkey`: `PRIMARY KEY (source_target_id)`
- `prc_proxyma_target_links_source_target_id_foreign`: `FOREIGN KEY (source_target_id) REFERENCES prc_source_targets(id)`
- `prc_proxyma_target_links_valid`: `CHECK ((source_revision > 0))`
- `prc_pxm_target_identity`: `UNIQUE (tenant_key, target_id)`

Indexes:
- `prc_proxyma_target_links_pkey`: `CREATE UNIQUE INDEX prc_proxyma_target_links_pkey ON public.prc_proxyma_target_links USING btree (source_target_id)`
- `prc_pxm_target_identity`: `CREATE UNIQUE INDEX prc_pxm_target_identity ON public.prc_proxyma_target_links USING btree (tenant_key, target_id)`

#### prc_raw_artifacts

Retention: artifacts.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | character varying / varchar | NO | character varying(64) NOT NULL |
| deletion_generation | bigint / int8 | NO | bigint DEFAULT '0'::bigint NOT NULL |
| deletion_marked_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| disk | character varying / varchar | NO | character varying(255) NOT NULL |
| path | text / text | NO | text NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone NOT NULL |

Constraints:
- `prc_raw_artifacts_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_raw_artifacts_last_seen_at_index`: `CREATE INDEX prc_raw_artifacts_last_seen_at_index ON public.prc_raw_artifacts USING btree (last_seen_at)`
- `prc_raw_artifacts_pkey`: `CREATE UNIQUE INDEX prc_raw_artifacts_pkey ON public.prc_raw_artifacts USING btree (id)`

#### prc_registries

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| uuid | uuid / uuid | NO | uuid NOT NULL |
| platform_id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| settings | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_registries_id_platform_unique`: `UNIQUE (id, platform_id)`
- `prc_registries_pkey`: `PRIMARY KEY (id)`
- `prc_registries_platform_id_code_unique`: `UNIQUE (platform_id, code)`
- `prc_registries_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id) ON DELETE CASCADE`
- `prc_registries_uuid_unique`: `UNIQUE (uuid)`

Indexes:
- `prc_registries_id_platform_unique`: `CREATE UNIQUE INDEX prc_registries_id_platform_unique ON public.prc_registries USING btree (id, platform_id)`
- `prc_registries_pkey`: `CREATE UNIQUE INDEX prc_registries_pkey ON public.prc_registries USING btree (id)`
- `prc_registries_platform_id_code_unique`: `CREATE UNIQUE INDEX prc_registries_platform_id_code_unique ON public.prc_registries USING btree (platform_id, code)`
- `prc_registries_uuid_unique`: `CREATE UNIQUE INDEX prc_registries_uuid_unique ON public.prc_registries USING btree (uuid)`

#### prc_revisions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| revision_number | integer / int4 | NO | integer NOT NULL |
| source_edition | text / text | YES | text |
| change_reason | text / text | YES | text |
| snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| snapshot_hash | text / text | NO | text NOT NULL |
| source_updated_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| detected_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| process_run_id | uuid / uuid | YES | uuid |
| created_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| updated_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_revisions_pkey`: `PRIMARY KEY (id, detected_at)`
- `prc_revisions_process_run_fk`: `FOREIGN KEY (process_run_id) REFERENCES prc_process_runs(id)`
- `prc_revisions_procurement_id_foreign`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id) ON DELETE RESTRICT`

Indexes:
- `prc_revisions_pkey`: `CREATE UNIQUE INDEX prc_revisions_pkey ON ONLY public.prc_revisions USING btree (id, detected_at)`
- `prc_revisions_procurement_id_index`: `CREATE INDEX prc_revisions_procurement_id_index ON ONLY public.prc_revisions USING btree (procurement_id)`
- `prc_revisions_procurement_revision_detected_unique`: `CREATE UNIQUE INDEX prc_revisions_procurement_revision_detected_unique ON ONLY public.prc_revisions USING btree (procurement_id, revision_number, detected_at)`

#### prc_settings

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| group | character varying / varchar | NO | character varying(255) NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| locked | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| payload | json / json | NO | json NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_settings_group_name_unique`: `UNIQUE ("group", name)`
- `prc_settings_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_settings_group_name_unique`: `CREATE UNIQUE INDEX prc_settings_group_name_unique ON public.prc_settings USING btree ("group", name)`
- `prc_settings_pkey`: `CREATE UNIQUE INDEX prc_settings_pkey ON public.prc_settings USING btree (id)`

#### prc_source_targets

Retention: authority.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| platform_id | bigint / int8 | YES | bigint |
| provider_key | text / text | YES | text |
| target_key | text / text | NO | text NOT NULL |
| canonical_origin | text / text | NO | text NOT NULL |
| capability | text / text | NO | text NOT NULL |
| endpoint_policy | jsonb / jsonb | NO | jsonb NOT NULL |
| endpoint_policy_schema_version | smallint / int2 | NO | smallint NOT NULL |
| policy_version | bigint / int8 | NO | bigint NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_source_targets_check`: `CHECK ((((platform_id IS NOT NULL) AND (provider_key IS NULL)) OR ((platform_id IS NULL) AND (provider_key IS NOT NULL) AND (provider_key ~ '^[a-z][a-z0-9_.:-]{0,95}$'::text))))`
- `prc_source_targets_endpoint_policy_schema_version_check`: `CHECK ((endpoint_policy_schema_version > 0))`
- `prc_source_targets_pkey`: `PRIMARY KEY (id)`
- `prc_source_targets_platform_id_fkey`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id)`
- `prc_source_targets_platform_id_target_key_key`: `UNIQUE (platform_id, target_key)`
- `prc_source_targets_policy_version_check`: `CHECK ((policy_version >= 1))`
- `prc_source_targets_provider_key_target_key_key`: `UNIQUE (provider_key, target_key)`

Indexes:
- `prc_source_targets_pkey`: `CREATE UNIQUE INDEX prc_source_targets_pkey ON public.prc_source_targets USING btree (id)`
- `prc_source_targets_platform_id_target_key_key`: `CREATE UNIQUE INDEX prc_source_targets_platform_id_target_key_key ON public.prc_source_targets USING btree (platform_id, target_key)`
- `prc_source_targets_provider_key_target_key_key`: `CREATE UNIQUE INDEX prc_source_targets_provider_key_target_key_key ON public.prc_source_targets USING btree (provider_key, target_key)`

#### prc_status_mappings

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| registry_id | bigint / int8 | YES | bigint |
| platform_id | bigint / int8 | YES | bigint |
| source_stage | character varying / varchar | NO | character varying(255) NOT NULL |
| canonical_status | character varying / varchar | NO | character varying(255) NOT NULL |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `prc_status_mappings_exactly_one_applicability_check`: `CHECK (((platform_id IS NOT NULL) <> (registry_id IS NOT NULL)))`
- `prc_status_mappings_pkey`: `PRIMARY KEY (id)`
- `prc_status_mappings_platform_id_foreign`: `FOREIGN KEY (platform_id) REFERENCES prc_platforms(id) ON DELETE CASCADE`
- `prc_status_mappings_registry_id_foreign`: `FOREIGN KEY (registry_id) REFERENCES prc_registries(id) ON DELETE CASCADE`

Indexes:
- `prc_status_mappings_pkey`: `CREATE UNIQUE INDEX prc_status_mappings_pkey ON public.prc_status_mappings USING btree (id)`
- `prc_status_mappings_platform_source_stage_unique`: `CREATE UNIQUE INDEX prc_status_mappings_platform_source_stage_unique ON public.prc_status_mappings USING btree (platform_id, source_stage) WHERE (platform_id IS NOT NULL)`
- `prc_status_mappings_registry_source_stage_unique`: `CREATE UNIQUE INDEX prc_status_mappings_registry_source_stage_unique ON public.prc_status_mappings USING btree (registry_id, source_stage) WHERE (registry_id IS NOT NULL)`

#### prc_status_refreshes

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| procurement_id | bigint / int8 | NO | bigint NOT NULL |
| intent_id | uuid / uuid | NO | uuid NOT NULL |
| cycle_seq | bigint / int8 | NO | bigint NOT NULL |
| next_due_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| source_version | text / text | YES | text |
| observed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_status_refreshes_cycle_seq_check`: `CHECK ((cycle_seq >= 1))`
- `prc_status_refreshes_intent_id_fkey`: `FOREIGN KEY (intent_id) REFERENCES prc_operation_intents(id)`
- `prc_status_refreshes_intent_id_key`: `UNIQUE (intent_id)`
- `prc_status_refreshes_pkey`: `PRIMARY KEY (id)`
- `prc_status_refreshes_procurement_id_cycle_seq_key`: `UNIQUE (procurement_id, cycle_seq)`
- `prc_status_refreshes_procurement_id_fkey`: `FOREIGN KEY (procurement_id) REFERENCES prc_procurements(id)`

Indexes:
- `prc_status_refreshes_intent_id_key`: `CREATE UNIQUE INDEX prc_status_refreshes_intent_id_key ON public.prc_status_refreshes USING btree (intent_id)`
- `prc_status_refreshes_next_due_idx`: `CREATE INDEX prc_status_refreshes_next_due_idx ON public.prc_status_refreshes USING btree (next_due_at)`
- `prc_status_refreshes_pkey`: `CREATE UNIQUE INDEX prc_status_refreshes_pkey ON public.prc_status_refreshes USING btree (id)`
- `prc_status_refreshes_procurement_id_cycle_seq_key`: `CREATE UNIQUE INDEX prc_status_refreshes_procurement_id_cycle_seq_key ON public.prc_status_refreshes USING btree (procurement_id, cycle_seq)`

#### prc_storage_domains

Retention: artifacts.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| domain_key | text / text | NO | text NOT NULL |
| capacity_bytes | bigint / int8 | NO | bigint NOT NULL |
| high_watermark_bytes | bigint / int8 | NO | bigint NOT NULL |
| accounted_durable_bytes | bigint / int8 | NO | bigint NOT NULL |
| policy_version | bigint / int8 | NO | bigint NOT NULL |

Constraints:
- `prc_storage_domains_capacity_bytes_check`: `CHECK ((capacity_bytes > 0))`
- `prc_storage_domains_check`: `CHECK (((high_watermark_bytes > 0) AND (high_watermark_bytes <= capacity_bytes)))`
- `prc_storage_domains_check1`: `CHECK (((accounted_durable_bytes >= 0) AND (accounted_durable_bytes <= capacity_bytes)))`
- `prc_storage_domains_domain_key_key`: `UNIQUE (domain_key)`
- `prc_storage_domains_pkey`: `PRIMARY KEY (id)`
- `prc_storage_domains_policy_version_check`: `CHECK ((policy_version >= 1))`

Indexes:
- `prc_storage_domains_domain_key_key`: `CREATE UNIQUE INDEX prc_storage_domains_domain_key_key ON public.prc_storage_domains USING btree (domain_key)`
- `prc_storage_domains_pkey`: `CREATE UNIQUE INDEX prc_storage_domains_pkey ON public.prc_storage_domains USING btree (id)`

#### prc_storage_reservations

Retention: artifacts.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| domain_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | YES | uuid |
| attempt_id | uuid / uuid | YES | uuid |
| operation_id | uuid / uuid | YES | uuid |
| upload_intent_id | uuid / uuid | NO | uuid NOT NULL |
| owner_token | uuid / uuid | NO | uuid NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| byte_upper_bound | bigint / int8 | NO | bigint NOT NULL |
| phase | text / text | NO | text NOT NULL |
| status | text / text | NO | text NOT NULL |
| cleanup_verified_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| repair_attempt_id | uuid / uuid | YES | uuid |
| repair_claimed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| disk | text / text | NO | text NOT NULL |
| object_key | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| repair_deletion_generation | bigint / int8 | YES | bigint |
| repair_restore_work_id | uuid / uuid | YES | uuid |
| repair_restore_generation | bigint / int8 | YES | bigint |

Constraints:
- `prc_storage_reservations_attempt_id_fkey`: `FOREIGN KEY (attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_storage_reservations_attempt_work_fk`: `FOREIGN KEY (attempt_id, work_id) REFERENCES prc_process_attempts(id, work_id)`
- `prc_storage_reservations_byte_upper_bound_check`: `CHECK ((byte_upper_bound > 0))`
- `prc_storage_reservations_cleanup_check`: `CHECK (((status = 'cleaned'::text) = (cleanup_verified_at IS NOT NULL)))`
- `prc_storage_reservations_disk_check`: `CHECK ((length(disk) > 0))`
- `prc_storage_reservations_disk_object_key_key`: `UNIQUE (disk, object_key)`
- `prc_storage_reservations_domain_id_fkey`: `FOREIGN KEY (domain_id) REFERENCES prc_storage_domains(id)`
- `prc_storage_reservations_generation_check`: `CHECK ((generation >= 1))`
- `prc_storage_reservations_object_key_check`: `CHECK ((length(object_key) > 0))`
- `prc_storage_reservations_operation_id_fkey`: `FOREIGN KEY (operation_id) REFERENCES prc_outbound_operations(id)`
- `prc_storage_reservations_owner_check`: `CHECK ((((work_id IS NULL) = (attempt_id IS NULL)) AND (NOT ((work_id IS NOT NULL) AND (operation_id IS NOT NULL)))))`
- `prc_storage_reservations_pkey`: `PRIMARY KEY (id)`
- `prc_storage_reservations_repair_attempt_id_fkey`: `FOREIGN KEY (repair_attempt_id) REFERENCES prc_process_attempts(id)`
- `prc_storage_reservations_repair_deletion_generation_check`: `CHECK ((repair_deletion_generation >= 0))`
- `prc_storage_reservations_repair_restore_work_id_fkey`: `FOREIGN KEY (repair_restore_work_id) REFERENCES prc_process_work(id)`
- `prc_storage_reservations_restore_owner`: `CHECK ((((repair_restore_work_id IS NULL) AND (repair_restore_generation IS NULL)) OR ((repair_restore_work_id IS NOT NULL) AND (repair_restore_generation IS NOT NULL) AND (repair_restore_generation >= 0) AND (status = 'writing'::text) AND (repair_deletion_generation IS NOT NULL))))`
- `prc_storage_reservations_upload_intent_id_key`: `UNIQUE (upload_intent_id)`
- `prc_storage_reservations_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id)`

Indexes:
- `prc_storage_reservations_active_idx`: `CREATE INDEX prc_storage_reservations_active_idx ON public.prc_storage_reservations USING btree (domain_id) WHERE (status = ANY (ARRAY['reserved'::text, 'writing'::text, 'staged'::text, 'cleaning'::text]))`
- `prc_storage_reservations_attempt_idx`: `CREATE INDEX prc_storage_reservations_attempt_idx ON public.prc_storage_reservations USING btree (attempt_id)`
- `prc_storage_reservations_disk_object_key_key`: `CREATE UNIQUE INDEX prc_storage_reservations_disk_object_key_key ON public.prc_storage_reservations USING btree (disk, object_key)`
- `prc_storage_reservations_pkey`: `CREATE UNIQUE INDEX prc_storage_reservations_pkey ON public.prc_storage_reservations USING btree (id)`
- `prc_storage_reservations_repair_attempt_idx`: `CREATE INDEX prc_storage_reservations_repair_attempt_idx ON public.prc_storage_reservations USING btree (repair_attempt_id) WHERE (repair_attempt_id IS NOT NULL)`
- `prc_storage_reservations_repair_restore_work_idx`: `CREATE INDEX prc_storage_reservations_repair_restore_work_idx ON public.prc_storage_reservations USING btree (repair_restore_work_id) WHERE (repair_restore_work_id IS NOT NULL)`
- `prc_storage_reservations_retention_terminal_idx`: `CREATE INDEX prc_storage_reservations_retention_terminal_idx ON public.prc_storage_reservations USING btree (created_at, id) WHERE (status <> ALL (ARRAY['reserved'::text, 'writing'::text, 'staged'::text, 'cleaning'::text]))`
- `prc_storage_reservations_upload_intent_id_key`: `CREATE UNIQUE INDEX prc_storage_reservations_upload_intent_id_key ON public.prc_storage_reservations USING btree (upload_intent_id)`
- `prc_storage_reservations_work_idx`: `CREATE INDEX prc_storage_reservations_work_idx ON public.prc_storage_reservations USING btree (work_id) WHERE (work_id IS NOT NULL)`

#### prc_work_runtime_states

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| namespace | text / text | NO | text NOT NULL |
| state_key | text / text | NO | text DEFAULT ''::text NOT NULL |
| payload | jsonb / jsonb | NO | jsonb NOT NULL |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp(0) with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp(0) with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL |

Constraints:
- `prc_work_runtime_states_pkey`: `PRIMARY KEY (id)`
- `prc_work_runtime_states_unique`: `UNIQUE (work_id, namespace, state_key)`
- `prc_work_runtime_states_work_id_foreign`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id) ON DELETE CASCADE`

Indexes:
- `prc_work_runtime_states_expires_at_idx`: `CREATE INDEX prc_work_runtime_states_expires_at_idx ON public.prc_work_runtime_states USING btree (expires_at) WHERE (expires_at IS NOT NULL)`
- `prc_work_runtime_states_pkey`: `CREATE UNIQUE INDEX prc_work_runtime_states_pkey ON public.prc_work_runtime_states USING btree (id)`
- `prc_work_runtime_states_unique`: `CREATE UNIQUE INDEX prc_work_runtime_states_unique ON public.prc_work_runtime_states USING btree (work_id, namespace, state_key)`
- `prc_work_runtime_states_work_ns_idx`: `CREATE INDEX prc_work_runtime_states_work_ns_idx ON public.prc_work_runtime_states USING btree (work_id, namespace)`

#### pulse_aggregates

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| bucket | integer / int4 | NO | integer NOT NULL |
| period | integer / int4 | NO | integer NOT NULL |
| type | character varying / varchar | NO | character varying(255) NOT NULL |
| key | text / text | NO | text NOT NULL |
| key_hash | uuid / uuid | NO | uuid GENERATED ALWAYS AS ((md5(key))::uuid) STORED NOT NULL |
| aggregate | character varying / varchar | NO | character varying(255) NOT NULL |
| value | numeric / numeric | NO | numeric(20,2) NOT NULL |
| count | integer / int4 | YES | integer |

Constraints:
- `pulse_aggregates_bucket_period_type_aggregate_key_hash_unique`: `UNIQUE (bucket, period, type, aggregate, key_hash)`
- `pulse_aggregates_pkey`: `PRIMARY KEY (id)`

Indexes:
- `pulse_aggregates_bucket_period_type_aggregate_key_hash_unique`: `CREATE UNIQUE INDEX pulse_aggregates_bucket_period_type_aggregate_key_hash_unique ON public.pulse_aggregates USING btree (bucket, period, type, aggregate, key_hash)`
- `pulse_aggregates_period_bucket_index`: `CREATE INDEX pulse_aggregates_period_bucket_index ON public.pulse_aggregates USING btree (period, bucket)`
- `pulse_aggregates_period_type_aggregate_bucket_index`: `CREATE INDEX pulse_aggregates_period_type_aggregate_bucket_index ON public.pulse_aggregates USING btree (period, type, aggregate, bucket)`
- `pulse_aggregates_pkey`: `CREATE UNIQUE INDEX pulse_aggregates_pkey ON public.pulse_aggregates USING btree (id)`
- `pulse_aggregates_type_index`: `CREATE INDEX pulse_aggregates_type_index ON public.pulse_aggregates USING btree (type)`

#### pulse_entries

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| timestamp | integer / int4 | NO | integer NOT NULL |
| type | character varying / varchar | NO | character varying(255) NOT NULL |
| key | text / text | NO | text NOT NULL |
| key_hash | uuid / uuid | NO | uuid GENERATED ALWAYS AS ((md5(key))::uuid) STORED NOT NULL |
| value | bigint / int8 | YES | bigint |

Constraints:
- `pulse_entries_pkey`: `PRIMARY KEY (id)`

Indexes:
- `pulse_entries_key_hash_index`: `CREATE INDEX pulse_entries_key_hash_index ON public.pulse_entries USING btree (key_hash)`
- `pulse_entries_pkey`: `CREATE UNIQUE INDEX pulse_entries_pkey ON public.pulse_entries USING btree (id)`
- `pulse_entries_timestamp_index`: `CREATE INDEX pulse_entries_timestamp_index ON public.pulse_entries USING btree ("timestamp")`
- `pulse_entries_timestamp_type_key_hash_value_index`: `CREATE INDEX pulse_entries_timestamp_type_key_hash_value_index ON public.pulse_entries USING btree ("timestamp", type, key_hash, value)`
- `pulse_entries_type_index`: `CREATE INDEX pulse_entries_type_index ON public.pulse_entries USING btree (type)`

#### pulse_values

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| timestamp | integer / int4 | NO | integer NOT NULL |
| type | character varying / varchar | NO | character varying(255) NOT NULL |
| key | text / text | NO | text NOT NULL |
| key_hash | uuid / uuid | NO | uuid GENERATED ALWAYS AS ((md5(key))::uuid) STORED NOT NULL |
| value | text / text | NO | text NOT NULL |

Constraints:
- `pulse_values_pkey`: `PRIMARY KEY (id)`
- `pulse_values_type_key_hash_unique`: `UNIQUE (type, key_hash)`

Indexes:
- `pulse_values_pkey`: `CREATE UNIQUE INDEX pulse_values_pkey ON public.pulse_values USING btree (id)`
- `pulse_values_timestamp_index`: `CREATE INDEX pulse_values_timestamp_index ON public.pulse_values USING btree ("timestamp")`
- `pulse_values_type_index`: `CREATE INDEX pulse_values_type_index ON public.pulse_values USING btree (type)`
- `pulse_values_type_key_hash_unique`: `CREATE UNIQUE INDEX pulse_values_type_key_hash_unique ON public.pulse_values USING btree (type, key_hash)`

#### pxm_attempts

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| permit_id | uuid / uuid | NO | uuid NOT NULL |
| physical_attempt_id | uuid / uuid | NO | uuid NOT NULL |
| receipt_id | uuid / uuid | YES | uuid |
| wire_fingerprint | text / text | NO | text NOT NULL |
| status | text / text | NO | text NOT NULL |
| authorized_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| completed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| dispatch_outcome | text / text | YES | text DEFAULT 'unknown'::text |
| dispatch_refused_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| receipt_key | text / text | YES | text |
| receipt_digest | text / text | YES | text |
| result_digest | text / text | YES | text |
| result_summary | jsonb / jsonb | YES | jsonb |

Constraints:
- `pxm_attempts_check`: `CHECK (((NOT (dispatch_outcome IS DISTINCT FROM 'not_dispatched'::text)) = (dispatch_refused_at IS NOT NULL)))`
- `pxm_attempts_dispatch_outcome_check`: `CHECK (((dispatch_outcome IS NULL) OR ((length(dispatch_outcome) >= 1) AND (length(dispatch_outcome) <= 32))))`
- `pxm_attempts_pkey`: `PRIMARY KEY (id)`
- `pxm_attempts_receipt_digest_check`: `CHECK ((receipt_digest ~ '^[0-9a-f]{64}$'::text))`
- `pxm_attempts_receipt_key_check`: `CHECK ((receipt_key ~ '^[0-9a-f]{64}$'::text))`
- `pxm_attempts_result_digest_check`: `CHECK ((result_digest ~ '^[0-9a-f]{64}$'::text))`
- `pxm_attempts_snapshot_check`: `CHECK ((jsonb_typeof(snapshot) = 'object'::text))`
- `pxm_attempts_status_check`: `CHECK (((length(status) >= 1) AND (length(status) <= 64)))`
- `pxm_attempts_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_attempts_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_attempts_tenant_key_operation_id_physical_attempt_id_key`: `UNIQUE (tenant_key, operation_id, physical_attempt_id)`
- `pxm_attempts_tenant_key_permit_id_operation_id_physical_at_fkey`: `FOREIGN KEY (tenant_key, permit_id, operation_id, physical_attempt_id) REFERENCES pxm_permits(tenant_key, id, operation_id, physical_attempt_id)`
- `pxm_attempts_tenant_key_receipt_id_key`: `UNIQUE (tenant_key, receipt_id)`
- `pxm_attempts_wire_fingerprint_check`: `CHECK ((wire_fingerprint ~ '^[0-9a-f]{64}$'::text))`
- `pxm_receipt_key_unique`: `UNIQUE (tenant_key, receipt_key)`
- `pxm_receipt_pair`: `CHECK ((((receipt_key IS NULL) AND (receipt_digest IS NULL) AND (result_digest IS NULL)) OR ((receipt_key IS NOT NULL) AND (receipt_digest IS NOT NULL) AND (result_digest IS NOT NULL))))`

Indexes:
- `pxm_attempt_unknown_idx`: `CREATE INDEX pxm_attempt_unknown_idx ON public.pxm_attempts USING btree (tenant_key, authorized_at, id) WHERE (status = 'unknown_after_authorization'::text)`
- `pxm_attempts_pkey`: `CREATE UNIQUE INDEX pxm_attempts_pkey ON public.pxm_attempts USING btree (id)`
- `pxm_attempts_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_attempts_tenant_key_id_key ON public.pxm_attempts USING btree (tenant_key, id)`
- `pxm_attempts_tenant_key_operation_id_physical_attempt_id_key`: `CREATE UNIQUE INDEX pxm_attempts_tenant_key_operation_id_physical_attempt_id_key ON public.pxm_attempts USING btree (tenant_key, operation_id, physical_attempt_id)`
- `pxm_attempts_tenant_key_receipt_id_key`: `CREATE UNIQUE INDEX pxm_attempts_tenant_key_receipt_id_key ON public.pxm_attempts USING btree (tenant_key, receipt_id)`
- `pxm_receipt_key_unique`: `CREATE UNIQUE INDEX pxm_receipt_key_unique ON public.pxm_attempts USING btree (tenant_key, receipt_key)`

#### pxm_audit_events

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| actor_type | text / text | NO | text NOT NULL |
| actor_id | text / text | NO | text NOT NULL |
| reason | text / text | NO | text NOT NULL |
| ability | text / text | NO | text NOT NULL |
| entity_type | text / text | NO | text NOT NULL |
| entity_id | uuid / uuid | NO | uuid NOT NULL |
| previous_revision | bigint / int8 | NO | bigint NOT NULL |
| revision | bigint / int8 | NO | bigint NOT NULL |
| idempotency_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| command_hash | text / text | NO | text NOT NULL |
| result | jsonb / jsonb | NO | jsonb NOT NULL |
| event_kind | text / text | NO | text DEFAULT 'mutation'::text NOT NULL |

Constraints:
- `pxm_audit_events_actor_id_check`: `CHECK (((octet_length(actor_id) >= 1) AND (octet_length(actor_id) <= 128)))`
- `pxm_audit_events_actor_type_check`: `CHECK ((actor_type ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`
- `pxm_audit_events_check`: `CHECK ((((event_kind = 'mutation'::text) AND (revision = (previous_revision + 1))) OR ((event_kind = 'read'::text) AND (revision = previous_revision) AND (revision >= 0))))`
- `pxm_audit_events_command_hash_check`: `CHECK ((command_hash ~ '^[0-9a-f]{64}$'::text))`
- `pxm_audit_events_entity_type_check`: `CHECK ((entity_type ~ '^[a-z][a-z0-9_]{0,63}$'::text))`
- `pxm_audit_events_event_kind_check`: `CHECK (((length(event_kind) >= 1) AND (length(event_kind) <= 32)))`
- `pxm_audit_events_idempotency_key_check`: `CHECK ((idempotency_key ~ '^[!-~]{1,128}$'::text))`
- `pxm_audit_events_pkey`: `PRIMARY KEY (id)`
- `pxm_audit_events_previous_revision_check`: `CHECK ((previous_revision >= 0))`
- `pxm_audit_events_reason_check`: `CHECK (((octet_length(reason) >= 1) AND (octet_length(reason) <= 512)))`
- `pxm_audit_events_result_check`: `CHECK ((jsonb_typeof(result) = 'object'::text))`
- `pxm_audit_events_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_audit_events_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_audit_events_tenant_key_idempotency_key_key`: `UNIQUE (tenant_key, idempotency_key)`

Indexes:
- `pxm_audit_entity_idx`: `CREATE INDEX pxm_audit_entity_idx ON public.pxm_audit_events USING btree (tenant_key, entity_type, entity_id, revision)`
- `pxm_audit_events_pkey`: `CREATE UNIQUE INDEX pxm_audit_events_pkey ON public.pxm_audit_events USING btree (id)`
- `pxm_audit_events_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_audit_events_tenant_key_id_key ON public.pxm_audit_events USING btree (tenant_key, id)`
- `pxm_audit_events_tenant_key_idempotency_key_key`: `CREATE UNIQUE INDEX pxm_audit_events_tenant_key_idempotency_key_key ON public.pxm_audit_events USING btree (tenant_key, idempotency_key)`

#### pxm_binding_revisions

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL |
| binding_id | uuid / uuid | NO | uuid NOT NULL |
| revision | bigint / int8 | NO | bigint NOT NULL |
| policy_revision_id | uuid / uuid | NO | uuid NOT NULL |
| head_id | uuid / uuid | NO | uuid NOT NULL |
| profile_id | uuid / uuid | YES | uuid |
| policy_key | text / text | NO | text NOT NULL |
| retired | boolean / bool | NO | boolean NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `pxm_binding_revisions_pkey`: `PRIMARY KEY (id)`
- `pxm_binding_revisions_revision_check`: `CHECK ((revision >= 1))`
- `pxm_binding_revisions_tenant_key_binding_id_fkey`: `FOREIGN KEY (tenant_key, binding_id) REFERENCES pxm_bindings(tenant_key, id)`
- `pxm_binding_revisions_tenant_key_binding_id_revision_key`: `UNIQUE (tenant_key, binding_id, revision)`
- `pxm_binding_revisions_tenant_key_head_id_policy_revision_i_fkey`: `FOREIGN KEY (tenant_key, head_id, policy_revision_id) REFERENCES pxm_policy_revisions(tenant_key, head_id, id)`
- `pxm_binding_revisions_tenant_key_profile_id_fkey`: `FOREIGN KEY (tenant_key, profile_id) REFERENCES pxm_route_profiles(tenant_key, id)`

Indexes:
- `pxm_binding_revisions_pkey`: `CREATE UNIQUE INDEX pxm_binding_revisions_pkey ON public.pxm_binding_revisions USING btree (id)`
- `pxm_binding_revisions_tenant_key_binding_id_revision_key`: `CREATE UNIQUE INDEX pxm_binding_revisions_tenant_key_binding_id_revision_key ON public.pxm_binding_revisions USING btree (tenant_key, binding_id, revision)`

#### pxm_bindings

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| subject_type | text / text | NO | text NOT NULL |
| subject_id | text / text | NO | text NOT NULL |
| head_id | uuid / uuid | NO | uuid NOT NULL |
| profile_id | uuid / uuid | YES | uuid |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| panel_key | text / text | NO | text DEFAULT 'default'::text NOT NULL COLLATE pg_catalog."C" |
| slot_key | text / text | NO | text DEFAULT 'default'::text NOT NULL COLLATE pg_catalog."C" |
| policy_key | text / text | NO | text DEFAULT 'default'::text NOT NULL COLLATE pg_catalog."C" |

Constraints:
- `pxm_binding_scope_unique`: `UNIQUE (tenant_key, panel_key, subject_type, subject_id, slot_key)`
- `pxm_bindings_panel_key_check`: `CHECK ((panel_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_bindings_pkey`: `PRIMARY KEY (id)`
- `pxm_bindings_policy_key_check`: `CHECK ((policy_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_bindings_revision_check`: `CHECK ((revision >= 1))`
- `pxm_bindings_slot_key_check`: `CHECK ((slot_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_bindings_subject_id_check`: `CHECK (((octet_length(subject_id) >= 1) AND (octet_length(subject_id) <= 255)))`
- `pxm_bindings_subject_type_check`: `CHECK ((subject_type ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`
- `pxm_bindings_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_bindings_tenant_key_head_id_fkey`: `FOREIGN KEY (tenant_key, head_id) REFERENCES pxm_policy_heads(tenant_key, id) ON DELETE RESTRICT`
- `pxm_bindings_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_bindings_tenant_key_profile_id_fkey`: `FOREIGN KEY (tenant_key, profile_id) REFERENCES pxm_route_profiles(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_binding_scope_unique`: `CREATE UNIQUE INDEX pxm_binding_scope_unique ON public.pxm_bindings USING btree (tenant_key, panel_key, subject_type, subject_id, slot_key)`
- `pxm_bindings_pkey`: `CREATE UNIQUE INDEX pxm_bindings_pkey ON public.pxm_bindings USING btree (id)`
- `pxm_bindings_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_bindings_tenant_key_id_key ON public.pxm_bindings USING btree (tenant_key, id)`

#### pxm_budgets

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| scope_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| emission_interval_us | bigint / int8 | NO | bigint NOT NULL |
| burst | bigint / int8 | NO | bigint NOT NULL |
| max_inflight | bigint / int8 | NO | bigint NOT NULL |
| mandatory | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| tat | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT '-infinity'::timestamp with time zone NOT NULL |
| send_tat | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT '-infinity'::timestamp with time zone NOT NULL |
| inflight | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| hour_limit | bigint / int8 | YES | bigint |
| day_limit | bigint / int8 | YES | bigint |
| quota_policy_key | text / text | NO | text DEFAULT 'default'::text NOT NULL |
| traffic_class | text / text | YES | text |
| traffic_parent_id | uuid / uuid | YES | uuid |
| traffic_percent | integer / int4 | YES | integer |
| cooldown_until | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT '-infinity'::timestamp with time zone NOT NULL |

Constraints:
- `pxm_budget_lock_idx`: `UNIQUE (tenant_key, scope_key)`
- `pxm_budgets_burst_check`: `CHECK ((burst > 0))`
- `pxm_budgets_check`: `CHECK ((((traffic_class IS NULL) AND (traffic_parent_id IS NULL) AND (traffic_percent IS NULL)) OR ((traffic_class IS NOT NULL) AND (traffic_percent IS NOT NULL) AND (traffic_class ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text) AND (traffic_parent_id IS NOT NULL) AND (traffic_parent_id <> id) AND ((traffic_percent >= 0) AND (traffic_percent <= 100)))))`
- `pxm_budgets_day_limit_check`: `CHECK ((day_limit >= 0))`
- `pxm_budgets_emission_interval_us_check`: `CHECK ((emission_interval_us > 0))`
- `pxm_budgets_hour_limit_check`: `CHECK ((hour_limit >= 0))`
- `pxm_budgets_inflight_check`: `CHECK ((inflight >= 0))`
- `pxm_budgets_max_inflight_check`: `CHECK ((max_inflight > 0))`
- `pxm_budgets_pkey`: `PRIMARY KEY (id)`
- `pxm_budgets_quota_policy_key_check`: `CHECK ((quota_policy_key ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`
- `pxm_budgets_revision_check`: `CHECK ((revision >= 1))`
- `pxm_budgets_scope_key_check`: `CHECK ((scope_key ~ '^[a-z0-9][a-z0-9_.:-]{0,254}$'::text))`
- `pxm_budgets_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_budgets_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_budgets_tenant_key_traffic_parent_id_fkey`: `FOREIGN KEY (tenant_key, traffic_parent_id) REFERENCES pxm_budgets(tenant_key, id)`
- `pxm_cooldown_finite`: `CHECK ((cooldown_until <> 'infinity'::timestamp with time zone))`

Indexes:
- `pxm_budget_lock_idx`: `CREATE UNIQUE INDEX pxm_budget_lock_idx ON public.pxm_budgets USING btree (tenant_key, scope_key)`
- `pxm_budgets_pkey`: `CREATE UNIQUE INDEX pxm_budgets_pkey ON public.pxm_budgets USING btree (id)`
- `pxm_budgets_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_budgets_tenant_key_id_key ON public.pxm_budgets USING btree (tenant_key, id)`

#### pxm_catalog_command_receipts

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| audit_event_id | uuid / uuid | NO | uuid NOT NULL |
| idempotency_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| command_hash | text / text | NO | text NOT NULL |
| result | jsonb / jsonb | NO | jsonb NOT NULL |

Constraints:
- `pxm_catalog_command_receipts_command_hash_check`: `CHECK ((command_hash ~ '^[0-9a-f]{64}$'::text))`
- `pxm_catalog_command_receipts_pkey`: `PRIMARY KEY (id)`
- `pxm_catalog_command_receipts_result_check`: `CHECK ((jsonb_typeof(result) = 'object'::text))`
- `pxm_catalog_command_receipts_tenant_key_audit_event_id_fkey`: `FOREIGN KEY (tenant_key, audit_event_id) REFERENCES pxm_audit_events(tenant_key, id)`
- `pxm_catalog_command_receipts_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_catalog_command_receipts_tenant_key_idempotency_key_key`: `UNIQUE (tenant_key, idempotency_key)`

Indexes:
- `pxm_catalog_command_receipts_pkey`: `CREATE UNIQUE INDEX pxm_catalog_command_receipts_pkey ON public.pxm_catalog_command_receipts USING btree (id)`
- `pxm_catalog_command_receipts_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_catalog_command_receipts_tenant_key_id_key ON public.pxm_catalog_command_receipts USING btree (tenant_key, id)`
- `pxm_catalog_command_receipts_tenant_key_idempotency_key_key`: `CREATE UNIQUE INDEX pxm_catalog_command_receipts_tenant_key_idempotency_key_key ON public.pxm_catalog_command_receipts USING btree (tenant_key, idempotency_key)`

#### pxm_demand_scopes

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL |
| demand_id | uuid / uuid | NO | uuid NOT NULL |
| budget_tenant_key | text / text | NO | text NOT NULL |
| budget_id | uuid / uuid | NO | uuid NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `pxm_demand_scopes_budget_tenant_key_budget_id_fkey`: `FOREIGN KEY (budget_tenant_key, budget_id) REFERENCES pxm_budgets(tenant_key, id)`
- `pxm_demand_scopes_check`: `CHECK (((budget_tenant_key = tenant_key) OR (budget_tenant_key = 'system'::text)))`
- `pxm_demand_scopes_pkey`: `PRIMARY KEY (id)`
- `pxm_demand_scopes_tenant_key_demand_id_budget_tenant_key_bu_key`: `UNIQUE (tenant_key, demand_id, budget_tenant_key, budget_id)`
- `pxm_demand_scopes_tenant_key_demand_id_fkey`: `FOREIGN KEY (tenant_key, demand_id) REFERENCES pxm_demands(tenant_key, id)`
- `pxm_scope_exact_guard`: `TRIGGER DEFERRABLE INITIALLY DEFERRED`

Indexes:
- `pxm_demand_scope_conflict_idx`: `CREATE INDEX pxm_demand_scope_conflict_idx ON public.pxm_demand_scopes USING btree (budget_id, demand_id)`
- `pxm_demand_scopes_pkey`: `CREATE UNIQUE INDEX pxm_demand_scopes_pkey ON public.pxm_demand_scopes USING btree (id)`
- `pxm_demand_scopes_tenant_key_demand_id_budget_tenant_key_bu_key`: `CREATE UNIQUE INDEX pxm_demand_scopes_tenant_key_demand_id_budget_tenant_key_bu_key ON public.pxm_demand_scopes USING btree (tenant_key, demand_id, budget_tenant_key, budget_id)`

#### pxm_demands

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| profile_id | uuid / uuid | NO | uuid NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| purpose | text / text | NO | text NOT NULL |
| state | text / text | NO | text DEFAULT 'active'::text NOT NULL |
| sequence | bigint / int8 | NO | bigint NOT NULL |
| cost | bigint / int8 | NO | bigint NOT NULL |
| deadline | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| physical_attempt_id | uuid / uuid | YES | uuid |
| wire_fingerprint | text / text | YES | text |
| intent_hash | text / text | YES | text |
| scope_hash | text / text | YES | text |
| expires_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| admitted_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| traffic_class | text / text | NO | text DEFAULT 'default'::text NOT NULL |

Constraints:
- `pxm_demand_identity_check`: `CHECK ((((physical_attempt_id IS NULL) AND (wire_fingerprint IS NULL) AND (intent_hash IS NULL) AND (scope_hash IS NULL) AND (expires_at IS NULL)) OR ((physical_attempt_id IS NOT NULL) AND (wire_fingerprint ~ '^[0-9a-f]{64}$'::text) AND (wire_fingerprint IS NOT NULL) AND (intent_hash ~ '^[0-9a-f]{64}$'::text) AND (intent_hash IS NOT NULL) AND (scope_hash ~ '^[0-9a-f]{64}$'::text) AND (scope_hash IS NOT NULL) AND (expires_at IS NOT NULL) AND isfinite(expires_at) AND (expires_at <= deadline))))`
- `pxm_demand_physical_unique`: `UNIQUE (tenant_key, operation_id, physical_attempt_id)`
- `pxm_demand_scope_exact_guard`: `TRIGGER DEFERRABLE INITIALLY DEFERRED`
- `pxm_demands_cost_check`: `CHECK ((cost > 0))`
- `pxm_demands_deadline_check`: `CHECK (isfinite(deadline))`
- `pxm_demands_pkey`: `PRIMARY KEY (id)`
- `pxm_demands_purpose_check`: `CHECK (((length(purpose) >= 1) AND (length(purpose) <= 32)))`
- `pxm_demands_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_demands_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_demands_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_demands_tenant_key_id_operation_id_target_id_key`: `UNIQUE (tenant_key, id, operation_id, target_id)`
- `pxm_demands_tenant_key_operation_id_profile_id_target_id_fkey`: `FOREIGN KEY (tenant_key, operation_id, profile_id, target_id) REFERENCES pxm_operations(tenant_key, id, profile_id, target_id)`
- `pxm_demands_traffic_class_check`: `CHECK ((traffic_class ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`

Indexes:
- `pxm_demand_deadline_idx`: `CREATE INDEX pxm_demand_deadline_idx ON public.pxm_demands USING btree (tenant_key, deadline, id) WHERE (state = ANY (ARRAY['active'::text, 'admitted'::text]))`
- `pxm_demand_fifo_active_idx`: `CREATE INDEX pxm_demand_fifo_active_idx ON public.pxm_demands USING btree (sequence, id) WHERE ((physical_attempt_id IS NOT NULL) AND (state = 'active'::text))`
- `pxm_demand_fifo_idx`: `CREATE INDEX pxm_demand_fifo_idx ON public.pxm_demands USING btree (tenant_key, profile_id, target_id, sequence) WHERE (state = 'active'::text)`
- `pxm_demand_physical_unique`: `CREATE UNIQUE INDEX pxm_demand_physical_unique ON public.pxm_demands USING btree (tenant_key, operation_id, physical_attempt_id)`
- `pxm_demands_pkey`: `CREATE UNIQUE INDEX pxm_demands_pkey ON public.pxm_demands USING btree (id)`
- `pxm_demands_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_demands_tenant_key_id_key ON public.pxm_demands USING btree (tenant_key, id)`
- `pxm_demands_tenant_key_id_operation_id_target_id_key`: `CREATE UNIQUE INDEX pxm_demands_tenant_key_id_operation_id_target_id_key ON public.pxm_demands USING btree (tenant_key, id, operation_id, target_id)`

#### pxm_encrypted_secrets

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| reference | text / text | NO | text NOT NULL |
| endpoint_id | uuid / uuid | NO | uuid NOT NULL |
| version | bigint / int8 | NO | bigint NOT NULL |
| ciphertext | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `pxm_encrypted_secrets_ciphertext_check`: `CHECK ((octet_length(ciphertext) > 0))`
- `pxm_encrypted_secrets_pkey`: `PRIMARY KEY (tenant_key, reference)`
- `pxm_encrypted_secrets_reference_check`: `CHECK ((reference ~ '^[0-9a-f-]{36}$'::text))`
- `pxm_encrypted_secrets_tenant_key_endpoint_id_fkey`: `FOREIGN KEY (tenant_key, endpoint_id) REFERENCES pxm_endpoints(tenant_key, id) ON DELETE RESTRICT`
- `pxm_encrypted_secrets_tenant_key_endpoint_id_key`: `UNIQUE (tenant_key, endpoint_id)`
- `pxm_encrypted_secrets_version_check`: `CHECK ((version >= 1))`

Indexes:
- `pxm_encrypted_secrets_pkey`: `CREATE UNIQUE INDEX pxm_encrypted_secrets_pkey ON public.pxm_encrypted_secrets USING btree (tenant_key, reference)`
- `pxm_encrypted_secrets_tenant_key_endpoint_id_key`: `CREATE UNIQUE INDEX pxm_encrypted_secrets_tenant_key_endpoint_id_key ON public.pxm_encrypted_secrets USING btree (tenant_key, endpoint_id)`

#### pxm_endpoints

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| protocol | text / text | NO | text NOT NULL |
| host | text / text | NO | text NOT NULL |
| port | integer / int4 | NO | integer NOT NULL |
| credential_ref | text / text | YES | text |
| credential_version | bigint / int8 | YES | bigint |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_endpoints_check`: `CHECK (((credential_ref IS NULL) = (credential_version IS NULL)))`
- `pxm_endpoints_credential_ref_check`: `CHECK ((((octet_length(credential_ref) >= 1) AND (octet_length(credential_ref) <= 255)) AND (credential_ref !~ '[[:space:]]'::text)))`
- `pxm_endpoints_credential_version_check`: `CHECK ((credential_version >= 1))`
- `pxm_endpoints_host_check`: `CHECK ((((length(host) >= 1) AND (length(host) <= 253)) AND (host = lower(host)) AND (host !~ '[[:space:]]'::text)))`
- `pxm_endpoints_pkey`: `PRIMARY KEY (id)`
- `pxm_endpoints_port_check`: `CHECK (((port >= 1) AND (port <= 65535)))`
- `pxm_endpoints_protocol_check`: `CHECK (((length(protocol) >= 1) AND (length(protocol) <= 32)))`
- `pxm_endpoints_revision_check`: `CHECK ((revision >= 1))`
- `pxm_endpoints_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_endpoints_tenant_key_id_key`: `UNIQUE (tenant_key, id)`

Indexes:
- `pxm_endpoints_pkey`: `CREATE UNIQUE INDEX pxm_endpoints_pkey ON public.pxm_endpoints USING btree (id)`
- `pxm_endpoints_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_endpoints_tenant_key_id_key ON public.pxm_endpoints USING btree (tenant_key, id)`

#### pxm_observation_applications

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| observation_id | uuid / uuid | NO | uuid NOT NULL |
| application_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| health_epoch | bigint / int8 | NO | bigint NOT NULL |
| reducer_allowed | boolean / bool | NO | boolean DEFAULT true NOT NULL |

Constraints:
- `pxm_observation_applications_application_key_check`: `CHECK ((application_key ~ '^[a-z0-9][a-z0-9_.:-]{0,254}$'::text))`
- `pxm_observation_applications_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `pxm_observation_applications_pkey`: `PRIMARY KEY (id)`
- `pxm_observation_applications_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_observation_applications_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_observation_applications_tenant_key_observation_id_appl_key`: `UNIQUE (tenant_key, observation_id, application_key)`
- `pxm_observation_applications_tenant_key_observation_id_fkey`: `FOREIGN KEY (tenant_key, observation_id) REFERENCES pxm_observations(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_application_window_idx`: `CREATE INDEX pxm_application_window_idx ON public.pxm_observation_applications USING btree (application_key, health_epoch, observation_id) WHERE (reducer_allowed = true)`
- `pxm_observation_applications_pkey`: `CREATE UNIQUE INDEX pxm_observation_applications_pkey ON public.pxm_observation_applications USING btree (id)`
- `pxm_observation_applications_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_observation_applications_tenant_key_id_key ON public.pxm_observation_applications USING btree (tenant_key, id)`
- `pxm_observation_applications_tenant_key_observation_id_appl_key`: `CREATE UNIQUE INDEX pxm_observation_applications_tenant_key_observation_id_appl_key ON public.pxm_observation_applications USING btree (tenant_key, observation_id, application_key)`

#### pxm_observations

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| attempt_id | uuid / uuid | NO | uuid NOT NULL |
| receipt_id | uuid / uuid | NO | uuid NOT NULL |
| classification | text / text | NO | text NOT NULL |
| evidence | jsonb / jsonb | NO | jsonb NOT NULL |
| observed_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |

Constraints:
- `pxm_observations_classification_check`: `CHECK (((octet_length(classification) >= 1) AND (octet_length(classification) <= 64)))`
- `pxm_observations_evidence_check`: `CHECK ((jsonb_typeof(evidence) = 'object'::text))`
- `pxm_observations_pkey`: `PRIMARY KEY (id)`
- `pxm_observations_tenant_key_attempt_id_fkey`: `FOREIGN KEY (tenant_key, attempt_id) REFERENCES pxm_attempts(tenant_key, id) ON DELETE RESTRICT`
- `pxm_observations_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_observations_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_observations_tenant_key_receipt_id_key`: `UNIQUE (tenant_key, receipt_id)`

Indexes:
- `pxm_observation_attempt_idx`: `CREATE INDEX pxm_observation_attempt_idx ON public.pxm_observations USING btree (tenant_key, attempt_id)`
- `pxm_observation_kind_once`: `CREATE UNIQUE INDEX pxm_observation_kind_once ON public.pxm_observations USING btree (tenant_key, attempt_id, classification)`
- `pxm_observations_pkey`: `CREATE UNIQUE INDEX pxm_observations_pkey ON public.pxm_observations USING btree (id)`
- `pxm_observations_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_observations_tenant_key_id_key ON public.pxm_observations USING btree (tenant_key, id)`
- `pxm_observations_tenant_key_receipt_id_key`: `CREATE UNIQUE INDEX pxm_observations_tenant_key_receipt_id_key ON public.pxm_observations USING btree (tenant_key, receipt_id)`

#### pxm_operations

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| profile_id | uuid / uuid | NO | uuid NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| owner_type | text / text | NO | text NOT NULL |
| owner_id | text / text | NO | text NOT NULL |
| owner_token | text / text | NO | text NOT NULL |
| owner_generation | bigint / int8 | NO | bigint NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| status | text / text | NO | text DEFAULT 'active'::text NOT NULL |
| deadline | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| revoked_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| connect_timeout_ms | integer / int4 | NO | integer DEFAULT 1000 NOT NULL |
| request_timeout_ms | integer / int4 | NO | integer DEFAULT 10000 NOT NULL |
| max_physical_attempts | integer / int4 | NO | integer NOT NULL |
| authorized_attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| external_operation_key | text / text | YES | text |
| parent_attempt_id | uuid / uuid | YES | uuid |
| intent_hash | text / text | YES | text |
| purpose | text / text | NO | text DEFAULT 'ordinary'::text NOT NULL |
| probe_token | uuid / uuid | YES | uuid |

Constraints:
- `pxm_operation_correlation_check`: `CHECK (((external_operation_key IS NULL) OR (((octet_length(external_operation_key) >= 1) AND (octet_length(external_operation_key) <= 255)) AND (external_operation_key !~ '[[:space:]]'::text))))`
- `pxm_operation_intent_check`: `CHECK (((intent_hash IS NULL) OR (intent_hash ~ '^[0-9a-f]{64}$'::text)))`
- `pxm_operation_probe_token_check`: `CHECK (((purpose = 'probe'::text) = (probe_token IS NOT NULL)))`
- `pxm_operations_check`: `CHECK (((request_timeout_ms > 0) AND (request_timeout_ms >= connect_timeout_ms)))`
- `pxm_operations_check1`: `CHECK (((authorized_attempts >= 0) AND (authorized_attempts <= max_physical_attempts)))`
- `pxm_operations_connect_timeout_ms_check`: `CHECK ((connect_timeout_ms > 0))`
- `pxm_operations_deadline_check`: `CHECK (isfinite(deadline))`
- `pxm_operations_max_physical_attempts_check`: `CHECK ((max_physical_attempts > 0))`
- `pxm_operations_owner_generation_check`: `CHECK ((owner_generation >= 1))`
- `pxm_operations_owner_id_check`: `CHECK (((octet_length(owner_id) >= 1) AND (octet_length(owner_id) <= 255)))`
- `pxm_operations_owner_token_check`: `CHECK (((octet_length(owner_token) >= 1) AND (octet_length(owner_token) <= 255)))`
- `pxm_operations_owner_type_check`: `CHECK (((octet_length(owner_type) >= 1) AND (octet_length(owner_type) <= 64)))`
- `pxm_operations_pkey`: `PRIMARY KEY (id)`
- `pxm_operations_purpose_check`: `CHECK (((length(purpose) >= 1) AND (length(purpose) <= 32)))`
- `pxm_operations_revision_check`: `CHECK ((revision >= 1))`
- `pxm_operations_status_check`: `CHECK (((length(status) >= 1) AND (length(status) <= 32)))`
- `pxm_operations_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_operations_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_operations_tenant_key_id_profile_id_target_id_key`: `UNIQUE (tenant_key, id, profile_id, target_id)`
- `pxm_operations_tenant_key_profile_id_fkey`: `FOREIGN KEY (tenant_key, profile_id) REFERENCES pxm_route_profiles(tenant_key, id) ON DELETE RESTRICT`
- `pxm_operations_tenant_key_target_id_fkey`: `FOREIGN KEY (tenant_key, target_id) REFERENCES pxm_targets(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_operation_deadline_idx`: `CREATE INDEX pxm_operation_deadline_idx ON public.pxm_operations USING btree (tenant_key, deadline, id) WHERE (status = 'active'::text)`
- `pxm_operations_pkey`: `CREATE UNIQUE INDEX pxm_operations_pkey ON public.pxm_operations USING btree (id)`
- `pxm_operations_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_operations_tenant_key_id_key ON public.pxm_operations USING btree (tenant_key, id)`
- `pxm_operations_tenant_key_id_profile_id_target_id_key`: `CREATE UNIQUE INDEX pxm_operations_tenant_key_id_profile_id_target_id_key ON public.pxm_operations USING btree (tenant_key, id, profile_id, target_id)`

#### pxm_permits

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| demand_id | uuid / uuid | NO | uuid NOT NULL |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| physical_attempt_id | uuid / uuid | NO | uuid NOT NULL |
| wire_fingerprint | text / text | NO | text NOT NULL |
| state | text / text | NO | text DEFAULT 'reserved'::text NOT NULL |
| cost | bigint / int8 | NO | bigint NOT NULL |
| not_before | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| expires_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| authorized_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| completed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| claim_id | uuid / uuid | YES | uuid |
| reservation_intent | text / text | YES | text |
| reservation_evidence | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| reservation_limits | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| lease_released_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_permit_artifact_identity`: `UNIQUE (tenant_key, id, operation_id)`
- `pxm_permit_reservation_intent_check`: `CHECK (((reservation_intent IS NULL) OR (reservation_intent ~ '^[0-9a-f]{64}$'::text)))`
- `pxm_permits_check`: `CHECK ((isfinite(not_before) AND isfinite(expires_at) AND (expires_at > not_before)))`
- `pxm_permits_check1`: `CHECK ((((state = ANY (ARRAY['reserved'::text, 'cancelled_before_send'::text, 'expired_before_send'::text])) AND (authorized_at IS NULL) AND (claim_id IS NULL)) OR ((state = ANY (ARRAY['authorized'::text, 'completed'::text, 'unknown_after_authorization'::text])) AND (authorized_at IS NOT NULL) AND (claim_id IS NOT NULL))))`
- `pxm_permits_check2`: `CHECK (((state = 'completed'::text) = (completed_at IS NOT NULL)))`
- `pxm_permits_cost_check`: `CHECK ((cost > 0))`
- `pxm_permits_pkey`: `PRIMARY KEY (id)`
- `pxm_permits_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 64)))`
- `pxm_permits_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_permits_tenant_key_claim_id_key`: `UNIQUE (tenant_key, claim_id)`
- `pxm_permits_tenant_key_demand_id_key`: `UNIQUE (tenant_key, demand_id)`
- `pxm_permits_tenant_key_demand_id_operation_id_target_id_fkey`: `FOREIGN KEY (tenant_key, demand_id, operation_id, target_id) REFERENCES pxm_demands(tenant_key, id, operation_id, target_id)`
- `pxm_permits_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_permits_tenant_key_id_operation_id_physical_attempt_id_key`: `UNIQUE (tenant_key, id, operation_id, physical_attempt_id)`
- `pxm_permits_tenant_key_operation_id_fkey`: `FOREIGN KEY (tenant_key, operation_id) REFERENCES pxm_operations(tenant_key, id) ON DELETE RESTRICT`
- `pxm_permits_tenant_key_operation_id_physical_attempt_id_key`: `UNIQUE (tenant_key, operation_id, physical_attempt_id)`
- `pxm_permits_tenant_key_route_id_fkey`: `FOREIGN KEY (tenant_key, route_id) REFERENCES pxm_routes(tenant_key, id) ON DELETE RESTRICT`
- `pxm_permits_tenant_key_target_id_fkey`: `FOREIGN KEY (tenant_key, target_id) REFERENCES pxm_targets(tenant_key, id) ON DELETE RESTRICT`
- `pxm_permits_wire_fingerprint_check`: `CHECK ((wire_fingerprint ~ '^[0-9a-f]{64}$'::text))`

Indexes:
- `pxm_permit_artifact_identity`: `CREATE UNIQUE INDEX pxm_permit_artifact_identity ON public.pxm_permits USING btree (tenant_key, id, operation_id)`
- `pxm_permit_due_idx`: `CREATE INDEX pxm_permit_due_idx ON public.pxm_permits USING btree (tenant_key, expires_at, id) WHERE (state = ANY (ARRAY['reserved'::text, 'authorized'::text]))`
- `pxm_permit_operation_idx`: `CREATE INDEX pxm_permit_operation_idx ON public.pxm_permits USING btree (tenant_key, operation_id, id)`
- `pxm_permits_pkey`: `CREATE UNIQUE INDEX pxm_permits_pkey ON public.pxm_permits USING btree (id)`
- `pxm_permits_tenant_key_claim_id_key`: `CREATE UNIQUE INDEX pxm_permits_tenant_key_claim_id_key ON public.pxm_permits USING btree (tenant_key, claim_id)`
- `pxm_permits_tenant_key_demand_id_key`: `CREATE UNIQUE INDEX pxm_permits_tenant_key_demand_id_key ON public.pxm_permits USING btree (tenant_key, demand_id)`
- `pxm_permits_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_permits_tenant_key_id_key ON public.pxm_permits USING btree (tenant_key, id)`
- `pxm_permits_tenant_key_id_operation_id_physical_attempt_id_key`: `CREATE UNIQUE INDEX pxm_permits_tenant_key_id_operation_id_physical_attempt_id_key ON public.pxm_permits USING btree (tenant_key, id, operation_id, physical_attempt_id)`
- `pxm_permits_tenant_key_operation_id_physical_attempt_id_key`: `CREATE UNIQUE INDEX pxm_permits_tenant_key_operation_id_physical_attempt_id_key ON public.pxm_permits USING btree (tenant_key, operation_id, physical_attempt_id)`
- `pxm_recovery_permit_idx`: `CREATE INDEX pxm_recovery_permit_idx ON public.pxm_permits USING btree (operation_id, expires_at) WHERE (lease_released_at IS NULL)`

#### pxm_policy_heads

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| scope_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| current_revision_id | uuid / uuid | YES | uuid |

Constraints:
- `pxm_policy_current_fk`: `FOREIGN KEY (tenant_key, id, current_revision_id) REFERENCES pxm_policy_revisions(tenant_key, head_id, id) DEFERRABLE INITIALLY DEFERRED`
- `pxm_policy_heads_pkey`: `PRIMARY KEY (id)`
- `pxm_policy_heads_revision_check`: `CHECK ((revision >= 1))`
- `pxm_policy_heads_scope_key_check`: `CHECK ((scope_key ~ '^[a-z0-9][a-z0-9_.:-]{0,254}$'::text))`
- `pxm_policy_heads_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_policy_heads_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_policy_heads_tenant_key_scope_key_key`: `UNIQUE (tenant_key, scope_key)`

Indexes:
- `pxm_policy_heads_pkey`: `CREATE UNIQUE INDEX pxm_policy_heads_pkey ON public.pxm_policy_heads USING btree (id)`
- `pxm_policy_heads_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_policy_heads_tenant_key_id_key ON public.pxm_policy_heads USING btree (tenant_key, id)`
- `pxm_policy_heads_tenant_key_scope_key_key`: `CREATE UNIQUE INDEX pxm_policy_heads_tenant_key_scope_key_key ON public.pxm_policy_heads USING btree (tenant_key, scope_key)`

#### pxm_policy_revisions

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| head_id | uuid / uuid | NO | uuid NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| definition | jsonb / jsonb | NO | jsonb NOT NULL |

Constraints:
- `pxm_policy_revisions_definition_check`: `CHECK ((jsonb_typeof(definition) = 'object'::text))`
- `pxm_policy_revisions_pkey`: `PRIMARY KEY (id)`
- `pxm_policy_revisions_revision_check`: `CHECK ((revision >= 1))`
- `pxm_policy_revisions_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_policy_revisions_tenant_key_head_id_fkey`: `FOREIGN KEY (tenant_key, head_id) REFERENCES pxm_policy_heads(tenant_key, id) ON DELETE RESTRICT`
- `pxm_policy_revisions_tenant_key_head_id_id_key`: `UNIQUE (tenant_key, head_id, id)`
- `pxm_policy_revisions_tenant_key_head_id_revision_key`: `UNIQUE (tenant_key, head_id, revision)`
- `pxm_policy_revisions_tenant_key_id_key`: `UNIQUE (tenant_key, id)`

Indexes:
- `pxm_policy_revisions_pkey`: `CREATE UNIQUE INDEX pxm_policy_revisions_pkey ON public.pxm_policy_revisions USING btree (id)`
- `pxm_policy_revisions_tenant_key_head_id_id_key`: `CREATE UNIQUE INDEX pxm_policy_revisions_tenant_key_head_id_id_key ON public.pxm_policy_revisions USING btree (tenant_key, head_id, id)`
- `pxm_policy_revisions_tenant_key_head_id_revision_key`: `CREATE UNIQUE INDEX pxm_policy_revisions_tenant_key_head_id_revision_key ON public.pxm_policy_revisions USING btree (tenant_key, head_id, revision)`
- `pxm_policy_revisions_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_policy_revisions_tenant_key_id_key ON public.pxm_policy_revisions USING btree (tenant_key, id)`

#### pxm_probe_claims

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| epochs | jsonb / jsonb | NO | jsonb NOT NULL |
| purpose | text / text | NO | text DEFAULT 'probe'::text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| expires_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| physical_attempt_id | uuid / uuid | YES | uuid |

Constraints:
- `pxm_probe_claims_check`: `CHECK ((isfinite(created_at) AND isfinite(expires_at) AND (expires_at > created_at) AND (expires_at <= (created_at + '00:05:00'::interval))))`
- `pxm_probe_claims_epochs_check`: `CHECK (((jsonb_typeof(epochs) = 'object'::text) AND (epochs <> '{}'::jsonb)))`
- `pxm_probe_claims_pkey`: `PRIMARY KEY (id)`
- `pxm_probe_claims_purpose_check`: `CHECK ((purpose = 'probe'::text))`
- `pxm_probe_claims_tenant_key_operation_id_fkey`: `FOREIGN KEY (tenant_key, operation_id) REFERENCES pxm_operations(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_probe_claims_pkey`: `CREATE UNIQUE INDEX pxm_probe_claims_pkey ON public.pxm_probe_claims USING btree (id)`

#### pxm_profile_health

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| profile_id | uuid / uuid | NO | uuid NOT NULL |
| state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| health_epoch | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| state_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| consecutive_failures | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| recent_openings | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| reason_code | text / text | YES | text |
| last_success_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_failure_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| open_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| probe_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| stable_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_profile_health_check`: `CHECK (((probe_token IS NULL) = (probe_until IS NULL)))`
- `pxm_profile_health_consecutive_failures_check`: `CHECK ((consecutive_failures >= 0))`
- `pxm_profile_health_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `pxm_profile_health_pkey`: `PRIMARY KEY (id)`
- `pxm_profile_health_recent_openings_check`: `CHECK ((recent_openings >= 0))`
- `pxm_profile_health_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_profile_health_state_version_check`: `CHECK ((state_version >= 1))`
- `pxm_profile_health_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_profile_health_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_profile_health_tenant_key_profile_id_fkey`: `FOREIGN KEY (tenant_key, profile_id) REFERENCES pxm_route_profiles(tenant_key, id) ON DELETE RESTRICT`
- `pxm_profile_health_tenant_key_profile_id_key`: `UNIQUE (tenant_key, profile_id)`

Indexes:
- `pxm_profile_health_pkey`: `CREATE UNIQUE INDEX pxm_profile_health_pkey ON public.pxm_profile_health USING btree (id)`
- `pxm_profile_health_probe_idx`: `CREATE INDEX pxm_profile_health_probe_idx ON public.pxm_profile_health USING btree (tenant_key, open_until, id) WHERE (state = ANY (ARRAY['open'::text, 'half_open'::text]))`
- `pxm_profile_health_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_profile_health_tenant_key_id_key ON public.pxm_profile_health USING btree (tenant_key, id)`
- `pxm_profile_health_tenant_key_profile_id_key`: `CREATE UNIQUE INDEX pxm_profile_health_tenant_key_profile_id_key ON public.pxm_profile_health USING btree (tenant_key, profile_id)`

#### pxm_quota_reservations

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| permit_id | uuid / uuid | NO | uuid NOT NULL |
| budget_tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| budget_id | uuid / uuid | NO | uuid NOT NULL |
| window_id | uuid / uuid | NO | uuid NOT NULL |
| cost | bigint / int8 | NO | bigint NOT NULL |
| state | text / text | NO | text NOT NULL |

Constraints:
- `pxm_quota_reservations_budget_tenant_key_window_id_budget__fkey`: `FOREIGN KEY (budget_tenant_key, window_id, budget_id) REFERENCES pxm_quota_windows(tenant_key, id, budget_id)`
- `pxm_quota_reservations_check`: `CHECK (((budget_tenant_key = tenant_key) OR (budget_tenant_key = 'system'::text)))`
- `pxm_quota_reservations_cost_check`: `CHECK ((cost > 0))`
- `pxm_quota_reservations_pkey`: `PRIMARY KEY (id)`
- `pxm_quota_reservations_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_quota_reservations_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_quota_reservations_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_quota_reservations_tenant_key_permit_id_fkey`: `FOREIGN KEY (tenant_key, permit_id) REFERENCES pxm_permits(tenant_key, id)`
- `pxm_quota_reservations_tenant_key_permit_id_window_id_key`: `UNIQUE (tenant_key, permit_id, window_id)`

Indexes:
- `pxm_quota_reservations_pkey`: `CREATE UNIQUE INDEX pxm_quota_reservations_pkey ON public.pxm_quota_reservations USING btree (id)`
- `pxm_quota_reservations_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_quota_reservations_tenant_key_id_key ON public.pxm_quota_reservations USING btree (tenant_key, id)`
- `pxm_quota_reservations_tenant_key_permit_id_window_id_key`: `CREATE UNIQUE INDEX pxm_quota_reservations_tenant_key_permit_id_window_id_key ON public.pxm_quota_reservations USING btree (tenant_key, permit_id, window_id)`

#### pxm_quota_windows

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| budget_id | uuid / uuid | NO | uuid NOT NULL |
| starts_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| ends_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| quota_limit | bigint / int8 | NO | bigint NOT NULL |
| reserved | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| spent | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| window_kind | text / text | NO | text DEFAULT 'hour'::text NOT NULL |
| policy_key | text / text | NO | text DEFAULT 'default'::text NOT NULL |

Constraints:
- `pxm_quota_windows_check`: `CHECK ((isfinite(starts_at) AND isfinite(ends_at) AND (ends_at > starts_at)))`
- `pxm_quota_windows_check1`: `CHECK (((starts_at = (date_trunc(window_kind, (starts_at AT TIME ZONE 'UTC'::text)) AT TIME ZONE 'UTC'::text)) AND (ends_at = (starts_at + CASE window_kind WHEN 'hour'::text THEN '01:00:00'::interval ELSE '24:00:00'::interval END))))`
- `pxm_quota_windows_pkey`: `PRIMARY KEY (id)`
- `pxm_quota_windows_policy_key_check`: `CHECK ((policy_key ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`
- `pxm_quota_windows_quota_limit_check`: `CHECK ((quota_limit >= 0))`
- `pxm_quota_windows_reserved_check`: `CHECK ((reserved >= 0))`
- `pxm_quota_windows_spent_check`: `CHECK ((spent >= 0))`
- `pxm_quota_windows_tenant_key_budget_id_fkey`: `FOREIGN KEY (tenant_key, budget_id) REFERENCES pxm_budgets(tenant_key, id) ON DELETE RESTRICT`
- `pxm_quota_windows_tenant_key_budget_id_window_kind_starts_a_key`: `UNIQUE (tenant_key, budget_id, window_kind, starts_at, policy_key)`
- `pxm_quota_windows_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_quota_windows_tenant_key_id_budget_id_key`: `UNIQUE (tenant_key, id, budget_id)`
- `pxm_quota_windows_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_quota_windows_window_kind_check`: `CHECK (((length(window_kind) >= 1) AND (length(window_kind) <= 32)))`

Indexes:
- `pxm_quota_windows_pkey`: `CREATE UNIQUE INDEX pxm_quota_windows_pkey ON public.pxm_quota_windows USING btree (id)`
- `pxm_quota_windows_tenant_key_budget_id_window_kind_starts_a_key`: `CREATE UNIQUE INDEX pxm_quota_windows_tenant_key_budget_id_window_kind_starts_a_key ON public.pxm_quota_windows USING btree (tenant_key, budget_id, window_kind, starts_at, policy_key)`
- `pxm_quota_windows_tenant_key_id_budget_id_key`: `CREATE UNIQUE INDEX pxm_quota_windows_tenant_key_id_budget_id_key ON public.pxm_quota_windows USING btree (tenant_key, id, budget_id)`
- `pxm_quota_windows_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_quota_windows_tenant_key_id_key ON public.pxm_quota_windows USING btree (tenant_key, id)`

#### pxm_reconcile_cursors

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL |
| after_id | uuid / uuid | YES | uuid |
| lease_token | uuid / uuid | YES | uuid |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_reconcile_cursors_check`: `CHECK (((lease_token IS NULL) = (lease_until IS NULL)))`
- `pxm_reconcile_cursors_lease_until_check`: `CHECK (isfinite(lease_until))`
- `pxm_reconcile_cursors_pkey`: `PRIMARY KEY (id)`
- `pxm_reconcile_cursors_tenant_key_key`: `UNIQUE (tenant_key)`

Indexes:
- `pxm_reconcile_cursors_pkey`: `CREATE UNIQUE INDEX pxm_reconcile_cursors_pkey ON public.pxm_reconcile_cursors USING btree (id)`
- `pxm_reconcile_cursors_tenant_key_key`: `CREATE UNIQUE INDEX pxm_reconcile_cursors_tenant_key_key ON public.pxm_reconcile_cursors USING btree (tenant_key)`

#### pxm_reservations

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| permit_id | uuid / uuid | NO | uuid NOT NULL |
| budget_id | uuid / uuid | NO | uuid NOT NULL |
| quota_window_id | uuid / uuid | YES | uuid |
| cost | bigint / int8 | NO | bigint NOT NULL |
| state | text / text | NO | text NOT NULL |
| budget_tenant_key | text / text | NO | text NOT NULL |

Constraints:
- `pxm_reservation_budget_owner_fk`: `FOREIGN KEY (budget_tenant_key, budget_id) REFERENCES pxm_budgets(tenant_key, id)`
- `pxm_reservation_owner_check`: `CHECK (((budget_tenant_key = tenant_key) OR (budget_tenant_key = 'system'::text)))`
- `pxm_reservation_window_owner_fk`: `FOREIGN KEY (budget_tenant_key, quota_window_id, budget_id) REFERENCES pxm_quota_windows(tenant_key, id, budget_id)`
- `pxm_reservations_cost_check`: `CHECK ((cost > 0))`
- `pxm_reservations_pkey`: `PRIMARY KEY (id)`
- `pxm_reservations_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_reservations_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_reservations_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_reservations_tenant_key_permit_id_budget_id_key`: `UNIQUE (tenant_key, permit_id, budget_id)`
- `pxm_reservations_tenant_key_permit_id_fkey`: `FOREIGN KEY (tenant_key, permit_id) REFERENCES pxm_permits(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_active_budget_reservations_idx`: `CREATE INDEX pxm_active_budget_reservations_idx ON public.pxm_reservations USING btree (budget_id, permit_id) WHERE (state = ANY (ARRAY['reserved'::text, 'spent'::text]))`
- `pxm_reservation_budget_idx`: `CREATE INDEX pxm_reservation_budget_idx ON public.pxm_reservations USING btree (tenant_key, budget_id, state)`
- `pxm_reservations_pkey`: `CREATE UNIQUE INDEX pxm_reservations_pkey ON public.pxm_reservations USING btree (id)`
- `pxm_reservations_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_reservations_tenant_key_id_key ON public.pxm_reservations USING btree (tenant_key, id)`
- `pxm_reservations_tenant_key_permit_id_budget_id_key`: `CREATE UNIQUE INDEX pxm_reservations_tenant_key_permit_id_budget_id_key ON public.pxm_reservations USING btree (tenant_key, permit_id, budget_id)`

#### pxm_route_health

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| health_epoch | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| state_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| consecutive_failures | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| recent_openings | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| reason_code | text / text | YES | text |
| last_success_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_failure_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| open_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| probe_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| stable_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| credential_endpoint_id | uuid / uuid | YES | uuid |
| credential_version | bigint / int8 | YES | bigint |

Constraints:
- `pxm_credential_hold_identity`: `CHECK ((((credential_endpoint_id IS NULL) = (credential_version IS NULL)) AND (credential_version >= 1)))`
- `pxm_route_health_check`: `CHECK (((probe_token IS NULL) = (probe_until IS NULL)))`
- `pxm_route_health_consecutive_failures_check`: `CHECK ((consecutive_failures >= 0))`
- `pxm_route_health_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `pxm_route_health_pkey`: `PRIMARY KEY (id)`
- `pxm_route_health_recent_openings_check`: `CHECK ((recent_openings >= 0))`
- `pxm_route_health_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_route_health_state_version_check`: `CHECK ((state_version >= 1))`
- `pxm_route_health_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_route_health_tenant_key_credential_endpoint_id_fkey`: `FOREIGN KEY (tenant_key, credential_endpoint_id) REFERENCES pxm_endpoints(tenant_key, id) ON DELETE RESTRICT`
- `pxm_route_health_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_route_health_tenant_key_route_id_fkey`: `FOREIGN KEY (tenant_key, route_id) REFERENCES pxm_routes(tenant_key, id) ON DELETE RESTRICT`
- `pxm_route_health_tenant_key_route_id_key`: `UNIQUE (tenant_key, route_id)`

Indexes:
- `pxm_route_health_pkey`: `CREATE UNIQUE INDEX pxm_route_health_pkey ON public.pxm_route_health USING btree (id)`
- `pxm_route_health_probe_idx`: `CREATE INDEX pxm_route_health_probe_idx ON public.pxm_route_health USING btree (tenant_key, open_until, id) WHERE (state = ANY (ARRAY['open'::text, 'half_open'::text]))`
- `pxm_route_health_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_route_health_tenant_key_id_key ON public.pxm_route_health USING btree (tenant_key, id)`
- `pxm_route_health_tenant_key_route_id_key`: `CREATE UNIQUE INDEX pxm_route_health_tenant_key_route_id_key ON public.pxm_route_health USING btree (tenant_key, route_id)`

#### pxm_route_profile_members

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| profile_id | uuid / uuid | NO | uuid NOT NULL |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| position | integer / int4 | NO | integer NOT NULL |
| route_owner_tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| shared_grant_id | uuid / uuid | YES | uuid |

Constraints:
- `pxm_route_profile_members_check`: `CHECK ((((route_owner_tenant_key = tenant_key) AND (shared_grant_id IS NULL)) OR ((route_owner_tenant_key <> tenant_key) AND (shared_grant_id IS NOT NULL))))`
- `pxm_route_profile_members_pkey`: `PRIMARY KEY (id)`
- `pxm_route_profile_members_position_check`: `CHECK (("position" >= 0))`
- `pxm_route_profile_members_route_owner_tenant_key_route_id_fkey`: `FOREIGN KEY (route_owner_tenant_key, route_id) REFERENCES pxm_routes(tenant_key, id)`
- `pxm_route_profile_members_route_owner_tenant_key_tenant_ke_fkey`: `FOREIGN KEY (route_owner_tenant_key, tenant_key, route_id, shared_grant_id) REFERENCES pxm_shared_route_grants(tenant_key, consumer_tenant_key, route_id, id)`
- `pxm_route_profile_members_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_route_profile_members_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_route_profile_members_tenant_key_profile_id_fkey`: `FOREIGN KEY (tenant_key, profile_id) REFERENCES pxm_route_profiles(tenant_key, id) ON DELETE RESTRICT`
- `pxm_route_profile_members_tenant_key_profile_id_position_key`: `UNIQUE (tenant_key, profile_id, "position")`
- `pxm_route_profile_members_tenant_key_profile_id_route_id_key`: `UNIQUE (tenant_key, profile_id, route_id)`

Indexes:
- `pxm_member_route_idx`: `CREATE INDEX pxm_member_route_idx ON public.pxm_route_profile_members USING btree (tenant_key, route_id)`
- `pxm_route_profile_members_pkey`: `CREATE UNIQUE INDEX pxm_route_profile_members_pkey ON public.pxm_route_profile_members USING btree (id)`
- `pxm_route_profile_members_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_route_profile_members_tenant_key_id_key ON public.pxm_route_profile_members USING btree (tenant_key, id)`
- `pxm_route_profile_members_tenant_key_profile_id_position_key`: `CREATE UNIQUE INDEX pxm_route_profile_members_tenant_key_profile_id_position_key ON public.pxm_route_profile_members USING btree (tenant_key, profile_id, "position")`
- `pxm_route_profile_members_tenant_key_profile_id_route_id_key`: `CREATE UNIQUE INDEX pxm_route_profile_members_tenant_key_profile_id_route_id_key ON public.pxm_route_profile_members USING btree (tenant_key, profile_id, route_id)`

#### pxm_route_profiles

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| profile_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| strategy_key | text / text | NO | text NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_route_profiles_pkey`: `PRIMARY KEY (id)`
- `pxm_route_profiles_profile_key_check`: `CHECK ((profile_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_route_profiles_revision_check`: `CHECK ((revision >= 1))`
- `pxm_route_profiles_strategy_key_check`: `CHECK ((strategy_key ~ '^[a-z][a-z0-9_.:-]{0,63}$'::text))`
- `pxm_route_profiles_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_route_profiles_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_route_profiles_tenant_key_profile_key_key`: `UNIQUE (tenant_key, profile_key)`

Indexes:
- `pxm_route_profiles_pkey`: `CREATE UNIQUE INDEX pxm_route_profiles_pkey ON public.pxm_route_profiles USING btree (id)`
- `pxm_route_profiles_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_route_profiles_tenant_key_id_key ON public.pxm_route_profiles USING btree (tenant_key, id)`
- `pxm_route_profiles_tenant_key_profile_key_key`: `CREATE UNIQUE INDEX pxm_route_profiles_tenant_key_profile_key_key ON public.pxm_route_profiles USING btree (tenant_key, profile_key)`

#### pxm_route_target_health

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| health_epoch | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| state_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| consecutive_failures | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| recent_openings | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| reason_code | text / text | YES | text |
| last_success_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_failure_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| open_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| probe_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| stable_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_route_target_health_check`: `CHECK (((probe_token IS NULL) = (probe_until IS NULL)))`
- `pxm_route_target_health_consecutive_failures_check`: `CHECK ((consecutive_failures >= 0))`
- `pxm_route_target_health_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `pxm_route_target_health_pkey`: `PRIMARY KEY (id)`
- `pxm_route_target_health_recent_openings_check`: `CHECK ((recent_openings >= 0))`
- `pxm_route_target_health_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_route_target_health_state_version_check`: `CHECK ((state_version >= 1))`
- `pxm_route_target_health_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_route_target_health_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_route_target_health_tenant_key_route_id_fkey`: `FOREIGN KEY (tenant_key, route_id) REFERENCES pxm_routes(tenant_key, id) ON DELETE RESTRICT`
- `pxm_route_target_health_tenant_key_route_id_target_id_key`: `UNIQUE (tenant_key, route_id, target_id)`
- `pxm_route_target_health_tenant_key_target_id_fkey`: `FOREIGN KEY (tenant_key, target_id) REFERENCES pxm_targets(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_route_target_health_pkey`: `CREATE UNIQUE INDEX pxm_route_target_health_pkey ON public.pxm_route_target_health USING btree (id)`
- `pxm_route_target_health_probe_idx`: `CREATE INDEX pxm_route_target_health_probe_idx ON public.pxm_route_target_health USING btree (tenant_key, open_until, id) WHERE (state = ANY (ARRAY['open'::text, 'half_open'::text]))`
- `pxm_route_target_health_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_route_target_health_tenant_key_id_key ON public.pxm_route_target_health USING btree (tenant_key, id)`
- `pxm_route_target_health_tenant_key_route_id_target_id_key`: `CREATE UNIQUE INDEX pxm_route_target_health_tenant_key_route_id_target_id_key ON public.pxm_route_target_health USING btree (tenant_key, route_id, target_id)`
- `pxm_route_target_target_idx`: `CREATE INDEX pxm_route_target_target_idx ON public.pxm_route_target_health USING btree (tenant_key, target_id, route_id)`

#### pxm_routes

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| route_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| kind | text / text | NO | text NOT NULL |
| endpoint_id | uuid / uuid | YES | uuid |
| enabled | boolean / bool | NO | boolean DEFAULT true NOT NULL |
| egress_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| conservative_pool | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| independence_group | text / text | YES | text |
| shared_grant | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_routes_check`: `CHECK ((((kind = 'proxy'::text) AND (endpoint_id IS NOT NULL)) OR ((kind = 'direct'::text) AND (endpoint_id IS NULL))))`
- `pxm_routes_check1`: `CHECK (((egress_key <> route_key) AND ((independence_group IS NULL) OR (egress_key <> independence_group))))`
- `pxm_routes_egress_key_check`: `CHECK ((egress_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_routes_independence_group_check`: `CHECK ((independence_group ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_routes_pkey`: `PRIMARY KEY (id)`
- `pxm_routes_revision_check`: `CHECK ((revision >= 1))`
- `pxm_routes_route_key_check`: `CHECK ((route_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_routes_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_routes_tenant_key_endpoint_id_fkey`: `FOREIGN KEY (tenant_key, endpoint_id) REFERENCES pxm_endpoints(tenant_key, id) ON DELETE RESTRICT`
- `pxm_routes_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_routes_tenant_key_route_key_key`: `UNIQUE (tenant_key, route_key)`

Indexes:
- `pxm_route_endpoint_idx`: `CREATE INDEX pxm_route_endpoint_idx ON public.pxm_routes USING btree (tenant_key, endpoint_id)`
- `pxm_routes_pkey`: `CREATE UNIQUE INDEX pxm_routes_pkey ON public.pxm_routes USING btree (id)`
- `pxm_routes_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_routes_tenant_key_id_key ON public.pxm_routes USING btree (tenant_key, id)`
- `pxm_routes_tenant_key_route_key_key`: `CREATE UNIQUE INDEX pxm_routes_tenant_key_route_key_key ON public.pxm_routes USING btree (tenant_key, route_key)`

#### pxm_shared_route_grants

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| consumer_tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| route_id | uuid / uuid | NO | uuid NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `pxm_shared_route_grants_check`: `CHECK ((tenant_key <> consumer_tenant_key))`
- `pxm_shared_route_grants_consumer_tenant_key_check`: `CHECK ((consumer_tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_shared_route_grants_pkey`: `PRIMARY KEY (id)`
- `pxm_shared_route_grants_revision_check`: `CHECK ((revision >= 1))`
- `pxm_shared_route_grants_tenant_key_consumer_tenant_key_rout_key`: `UNIQUE (tenant_key, consumer_tenant_key, route_id, id)`
- `pxm_shared_route_grants_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_shared_route_grants_tenant_key_route_id_fkey`: `FOREIGN KEY (tenant_key, route_id) REFERENCES pxm_routes(tenant_key, id) ON DELETE RESTRICT`

Indexes:
- `pxm_grant_active_idx`: `CREATE UNIQUE INDEX pxm_grant_active_idx ON public.pxm_shared_route_grants USING btree (tenant_key, route_id, consumer_tenant_key) WHERE (retired_at IS NULL)`
- `pxm_grant_consumer_idx`: `CREATE INDEX pxm_grant_consumer_idx ON public.pxm_shared_route_grants USING btree (consumer_tenant_key, route_id) WHERE (retired_at IS NULL)`
- `pxm_shared_route_grants_pkey`: `CREATE UNIQUE INDEX pxm_shared_route_grants_pkey ON public.pxm_shared_route_grants USING btree (id)`
- `pxm_shared_route_grants_tenant_key_consumer_tenant_key_rout_key`: `CREATE UNIQUE INDEX pxm_shared_route_grants_tenant_key_consumer_tenant_key_rout_key ON public.pxm_shared_route_grants USING btree (tenant_key, consumer_tenant_key, route_id, id)`
- `pxm_shared_route_grants_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_shared_route_grants_tenant_key_id_key ON public.pxm_shared_route_grants USING btree (tenant_key, id)`

#### pxm_target_health

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| target_id | uuid / uuid | NO | uuid NOT NULL |
| state | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |
| health_epoch | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| state_version | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| consecutive_failures | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| recent_openings | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| reason_code | text / text | YES | text |
| last_success_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| last_failure_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| open_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| probe_token | uuid / uuid | YES | uuid |
| probe_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| stable_since | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| availability | text / text | NO | text DEFAULT 'unknown'::text NOT NULL |

Constraints:
- `pxm_target_health_availability_check`: `CHECK (((length(availability) >= 1) AND (length(availability) <= 32)))`
- `pxm_target_health_check`: `CHECK (((probe_token IS NULL) = (probe_until IS NULL)))`
- `pxm_target_health_consecutive_failures_check`: `CHECK ((consecutive_failures >= 0))`
- `pxm_target_health_health_epoch_check`: `CHECK ((health_epoch >= 1))`
- `pxm_target_health_pkey`: `PRIMARY KEY (id)`
- `pxm_target_health_recent_openings_check`: `CHECK ((recent_openings >= 0))`
- `pxm_target_health_state_check`: `CHECK (((length(state) >= 1) AND (length(state) <= 32)))`
- `pxm_target_health_state_version_check`: `CHECK ((state_version >= 1))`
- `pxm_target_health_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_target_health_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_target_health_tenant_key_target_id_fkey`: `FOREIGN KEY (tenant_key, target_id) REFERENCES pxm_targets(tenant_key, id) ON DELETE RESTRICT`
- `pxm_target_health_tenant_key_target_id_key`: `UNIQUE (tenant_key, target_id)`

Indexes:
- `pxm_target_health_pkey`: `CREATE UNIQUE INDEX pxm_target_health_pkey ON public.pxm_target_health USING btree (id)`
- `pxm_target_health_probe_idx`: `CREATE INDEX pxm_target_health_probe_idx ON public.pxm_target_health USING btree (tenant_key, open_until, id) WHERE (state = ANY (ARRAY['open'::text, 'half_open'::text]))`
- `pxm_target_health_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_target_health_tenant_key_id_key ON public.pxm_target_health USING btree (tenant_key, id)`
- `pxm_target_health_tenant_key_target_id_key`: `CREATE UNIQUE INDEX pxm_target_health_tenant_key_target_id_key ON public.pxm_target_health USING btree (tenant_key, target_id)`

#### pxm_targets

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| tenant_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| target_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| canonical_origin | text / text | NO | text NOT NULL |
| destination_policy_key | text / text | NO | text NOT NULL COLLATE pg_catalog."C" |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| retired_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `pxm_targets_canonical_origin_check`: `CHECK (((octet_length(canonical_origin) <= 280) AND (canonical_origin = lower(canonical_origin)) AND (canonical_origin ~ '^https?://[^/@[:space:]]+:[1-9][0-9]{0,4}$'::text) AND ((("substring"(canonical_origin, ':([0-9]+)$'::text))::integer >= 1) AND (("substring"(canonical_origin, ':([0-9]+)$'::text))::integer <= 65535))))`
- `pxm_targets_destination_policy_key_check`: `CHECK ((destination_policy_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_targets_pkey`: `PRIMARY KEY (id)`
- `pxm_targets_revision_check`: `CHECK ((revision >= 1))`
- `pxm_targets_target_key_check`: `CHECK ((target_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_targets_tenant_key_check`: `CHECK ((tenant_key ~ '^[a-z0-9][a-z0-9_.:-]{0,127}$'::text))`
- `pxm_targets_tenant_key_id_key`: `UNIQUE (tenant_key, id)`
- `pxm_targets_tenant_key_target_key_key`: `UNIQUE (tenant_key, target_key)`

Indexes:
- `pxm_targets_pkey`: `CREATE UNIQUE INDEX pxm_targets_pkey ON public.pxm_targets USING btree (id)`
- `pxm_targets_tenant_key_id_key`: `CREATE UNIQUE INDEX pxm_targets_tenant_key_id_key ON public.pxm_targets USING btree (tenant_key, id)`
- `pxm_targets_tenant_key_target_key_key`: `CREATE UNIQUE INDEX pxm_targets_tenant_key_target_key_key ON public.pxm_targets USING btree (tenant_key, target_key)`

#### pxm_temporary_artifacts

Retention: proxyma.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| tenant_key | text / text | NO | text NOT NULL |
| operation_id | uuid / uuid | NO | uuid NOT NULL |
| permit_id | uuid / uuid | NO | uuid NOT NULL |
| ownership_token | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| delete_pending | boolean / bool | NO | boolean DEFAULT false NOT NULL |

Constraints:
- `pxm_temporary_artifacts_ownership_token_check`: `CHECK ((ownership_token ~ '^[0-9a-f]{64}$'::text))`
- `pxm_temporary_artifacts_pkey`: `PRIMARY KEY (id)`
- `pxm_temporary_artifacts_tenant_key_permit_id_operation_id_fkey`: `FOREIGN KEY (tenant_key, permit_id, operation_id) REFERENCES pxm_permits(tenant_key, id, operation_id)`

Indexes:
- `pxm_temporary_artifacts_pkey`: `CREATE UNIQUE INDEX pxm_temporary_artifacts_pkey ON public.pxm_temporary_artifacts USING btree (id)`

#### ref_budget_levels

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(10) NOT NULL |
| name | text / text | NO | text NOT NULL |
| group_code | text / text | NO | text NOT NULL |

Constraints:
- `ref_budget_levels_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_budget_levels_pkey`: `CREATE UNIQUE INDEX ref_budget_levels_pkey ON public.ref_budget_levels USING btree (code)`

#### ref_eis_doc_kinds

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(32) NOT NULL |
| name | text / text | NO | text NOT NULL |
| canonical_role | text / text | NO | text NOT NULL |

Constraints:
- `ref_eis_doc_kinds_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_eis_doc_kinds_pkey`: `CREATE UNIQUE INDEX ref_eis_doc_kinds_pkey ON public.ref_eis_doc_kinds USING btree (code)`

#### ref_eis_requirements

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(32) NOT NULL |
| law | text / text | NO | text NOT NULL |
| kind | text / text | NO | text NOT NULL |
| name | text / text | NO | text NOT NULL |
| normative_ref | text / text | YES | text |

Constraints:
- `ref_eis_requirements_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_eis_requirements_pkey`: `CREATE UNIQUE INDEX ref_eis_requirements_pkey ON public.ref_eis_requirements USING btree (code)`

#### ref_etp

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | text / text | NO | text NOT NULL |
| name | text / text | NO | text NOT NULL |
| url | text / text | YES | text |
| aliases | jsonb / jsonb | NO | jsonb DEFAULT '[]'::jsonb NOT NULL |

Constraints:
- `ref_etp_aliases_array_check`: `CHECK ((jsonb_typeof(aliases) = 'array'::text))`
- `ref_etp_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_etp_pkey`: `CREATE UNIQUE INDEX ref_etp_pkey ON public.ref_etp USING btree (code)`

#### ref_kbk

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(255) |
| level | integer / int4 | NO | integer NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| valid_from | date / date | NO | date NOT NULL |
| valid_to | date / date | YES | date |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `ref_kbk_code_unique`: `UNIQUE (code)`
- `ref_kbk_pkey`: `PRIMARY KEY (id)`

Indexes:
- `ref_kbk_code_unique`: `CREATE UNIQUE INDEX ref_kbk_code_unique ON public.ref_kbk USING btree (code)`
- `ref_kbk_parent_code_index`: `CREATE INDEX ref_kbk_parent_code_index ON public.ref_kbk USING btree (parent_code)`
- `ref_kbk_pkey`: `CREATE UNIQUE INDEX ref_kbk_pkey ON public.ref_kbk USING btree (id)`

#### ref_ktru

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(255) |
| level | integer / int4 | NO | integer NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| okpd2_code | character varying / varchar | YES | character varying(255) |
| valid_from | date / date | NO | date NOT NULL |
| valid_to | date / date | YES | date |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `ref_ktru_code_unique`: `UNIQUE (code)`
- `ref_ktru_pkey`: `PRIMARY KEY (id)`

Indexes:
- `ref_ktru_code_unique`: `CREATE UNIQUE INDEX ref_ktru_code_unique ON public.ref_ktru USING btree (code)`
- `ref_ktru_parent_code_index`: `CREATE INDEX ref_ktru_parent_code_index ON public.ref_ktru USING btree (parent_code)`
- `ref_ktru_pkey`: `CREATE UNIQUE INDEX ref_ktru_pkey ON public.ref_ktru USING btree (id)`

#### ref_okei

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(10) NOT NULL |
| national_code | text / text | YES | text |
| name | text / text | NO | text NOT NULL |
| base_unit_code | character varying / varchar | YES | character varying(10) |
| si_factor | numeric / numeric | YES | numeric(18,6) |

Constraints:
- `ref_okei_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_okei_pkey`: `CREATE UNIQUE INDEX ref_okei_pkey ON public.ref_okei USING btree (code)`

#### ref_okopf

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(10) NOT NULL |
| name | text / text | NO | text NOT NULL |
| group_code | text / text | NO | text NOT NULL |

Constraints:
- `ref_okopf_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_okopf_pkey`: `CREATE UNIQUE INDEX ref_okopf_pkey ON public.ref_okopf USING btree (code)`

#### ref_okpd2

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(255) |
| level | integer / int4 | NO | integer NOT NULL |
| name | text / text | NO | text NOT NULL |
| valid_from | date / date | YES | date |
| valid_to | date / date | YES | date |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `ref_okpd2_code_unique`: `UNIQUE (code)`
- `ref_okpd2_known_validity_or_snapshot`: `CHECK (((valid_from IS NOT NULL) OR ((valid_to IS NULL) AND (((attributes ->> 'source_sha256'::text) ~ '^[0-9a-f]{64}$'::text) IS TRUE) AND (((attributes ->> 'source_revision'::text) <> ''::text) IS TRUE) AND (((attributes ->> 'source_url'::text) <> ''::text) IS TRUE))))`
- `ref_okpd2_pkey`: `PRIMARY KEY (id)`

Indexes:
- `ref_okpd2_code_unique`: `CREATE UNIQUE INDEX ref_okpd2_code_unique ON public.ref_okpd2 USING btree (code)`
- `ref_okpd2_parent_code_index`: `CREATE INDEX ref_okpd2_parent_code_index ON public.ref_okpd2 USING btree (parent_code)`
- `ref_okpd2_pkey`: `CREATE UNIQUE INDEX ref_okpd2_pkey ON public.ref_okpd2 USING btree (id)`

#### ref_oktmo

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | character varying / varchar | NO | character varying(11) NOT NULL |
| region_code | character / bpchar | NO | character(2) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(11) |
| name | text / text | NO | text NOT NULL |
| level | smallint / int2 | NO | smallint NOT NULL |

Constraints:
- `ref_oktmo_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_oktmo_pkey`: `CREATE UNIQUE INDEX ref_oktmo_pkey ON public.ref_oktmo USING btree (code)`

#### ref_okved2

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| code | character varying / varchar | NO | character varying(255) NOT NULL |
| parent_code | character varying / varchar | YES | character varying(255) |
| level | integer / int4 | NO | integer NOT NULL |
| name | text / text | NO | text NOT NULL |
| valid_from | date / date | YES | date |
| valid_to | date / date | YES | date |
| attributes | jsonb / jsonb | YES | jsonb |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `ref_okved2_code_unique`: `UNIQUE (code)`
- `ref_okved2_known_validity_or_snapshot`: `CHECK (((valid_from IS NOT NULL) OR ((valid_to IS NULL) AND (((attributes ->> 'source_sha256'::text) ~ '^[0-9a-f]{64}$'::text) IS TRUE) AND (((attributes ->> 'source_revision'::text) <> ''::text) IS TRUE) AND (((attributes ->> 'source_url'::text) <> ''::text) IS TRUE))))`
- `ref_okved2_pkey`: `PRIMARY KEY (id)`

Indexes:
- `ref_okved2_code_unique`: `CREATE UNIQUE INDEX ref_okved2_code_unique ON public.ref_okved2 USING btree (code)`
- `ref_okved2_parent_code_index`: `CREATE INDEX ref_okved2_parent_code_index ON public.ref_okved2 USING btree (parent_code)`
- `ref_okved2_pkey`: `CREATE UNIQUE INDEX ref_okved2_pkey ON public.ref_okved2 USING btree (id)`

#### ref_pp615_work_types

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| code | text / text | NO | text NOT NULL |
| name | text / text | NO | text NOT NULL |

Constraints:
- `ref_pp615_work_types_pkey`: `PRIMARY KEY (code)`

Indexes:
- `ref_pp615_work_types_pkey`: `CREATE UNIQUE INDEX ref_pp615_work_types_pkey ON public.ref_pp615_work_types USING btree (code)`

#### sessions

Retention: runtime.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | character varying / varchar | NO | character varying(255) NOT NULL |
| user_id | bigint / int8 | YES | bigint |
| ip_address | character varying / varchar | YES | character varying(45) |
| user_agent | text / text | YES | text |
| payload | text / text | NO | text NOT NULL |
| last_activity | integer / int4 | NO | integer NOT NULL |

Constraints:
- `sessions_pkey`: `PRIMARY KEY (id)`

Indexes:
- `sessions_last_activity_index`: `CREATE INDEX sessions_last_activity_index ON public.sessions USING btree (last_activity)`
- `sessions_pkey`: `CREATE UNIQUE INDEX sessions_pkey ON public.sessions USING btree (id)`
- `sessions_user_id_index`: `CREATE INDEX sessions_user_id_index ON public.sessions USING btree (user_id)`

#### users

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| name | character varying / varchar | NO | character varying(255) NOT NULL |
| email | character varying / varchar | NO | character varying(255) NOT NULL |
| email_verified_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| password | character varying / varchar | NO | character varying(255) NOT NULL |
| remember_token | character varying / varchar | YES | character varying(100) |
| created_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |
| updated_at | timestamp without time zone / timestamp | YES | timestamp(0) without time zone |

Constraints:
- `users_email_unique`: `UNIQUE (email)`
- `users_pkey`: `PRIMARY KEY (id)`

Indexes:
- `users_email_unique`: `CREATE UNIQUE INDEX users_email_unique ON public.users USING btree (email)`
- `users_pkey`: `CREATE UNIQUE INDEX users_pkey ON public.users USING btree (id)`

#### prc_estimate_patches

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| estimate_id | bigint / int8 | NO | bigint NOT NULL |
| revision | integer / int4 | NO | integer NOT NULL |
| actor_id | bigint / int8 | NO | bigint NOT NULL |
| reason | character varying / varchar | NO | character varying(512) NOT NULL |
| base_hash | character varying / varchar | NO | character varying(64) NOT NULL |
| operations | jsonb / jsonb | NO | jsonb NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_estimate_patches_actor_id_fkey`: `FOREIGN KEY (actor_id) REFERENCES users(id)`
- `prc_estimate_patches_base_hash_check`: `CHECK (((base_hash)::text ~ '^[0-9a-f]{64}$'::text))`
- `prc_estimate_patches_estimate_id_fkey`: `FOREIGN KEY (estimate_id) REFERENCES prc_estimates(id)`
- `prc_estimate_patches_operations_check`: `CHECK (((jsonb_typeof(operations) = 'array'::text) AND ((jsonb_array_length(operations) >= 1) AND (jsonb_array_length(operations) <= 100))))`
- `prc_estimate_patches_pkey`: `PRIMARY KEY (estimate_id, revision)`
- `prc_estimate_patches_reason_check`: `CHECK ((btrim((reason)::text) <> ''::text))`
- `prc_estimate_patches_revision_check`: `CHECK ((revision > 0))`

Indexes:
- `prc_estimate_patches_pkey`: `CREATE UNIQUE INDEX prc_estimate_patches_pkey ON public.prc_estimate_patches USING btree (estimate_id, revision)`

#### prc_document_representation_retirements

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| retired_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_document_representation_retirements_check`: `CHECK (((jsonb_typeof(snapshot) = 'object'::text) AND (((snapshot ->> 'id'::text))::bigint = id)))`
- `prc_document_representation_retirements_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_document_representation_retirements_pkey`: `CREATE UNIQUE INDEX prc_document_representation_retirements_pkey ON public.prc_document_representation_retirements USING btree (id)`

#### prc_direct_batches

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| compatibility_key | character / bpchar | NO | character(64) NOT NULL |
| provider | text / text | NO | text NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| catalog_account_id | uuid / uuid | YES | uuid |
| model | text / text | NO | text NOT NULL |
| api_version | text / text | NO | text NOT NULL |
| origin | text / text | NO | text NOT NULL |
| context_json | jsonb / jsonb | NO | jsonb NOT NULL |
| prompt_family | text / text | NO | text NOT NULL |
| state | text / text | NO | text NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| processor_token | uuid / uuid | YES | uuid |
| processor_lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| manifest_hash | character / bpchar | YES | character(64) |
| submit_attempt_id | uuid / uuid | YES | uuid |
| item_count | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| total_wire_bytes | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| remote_input_file_id | text / text | YES | text |
| remote_job_id | text / text | YES | text |
| remote_status | text / text | YES | text |
| remote_output_file_id | text / text | YES | text |
| remote_error_file_id | text / text | YES | text |
| remote_job_artifact_disk | text / text | YES | text |
| remote_job_artifact_key | text / text | YES | text |
| remote_job_artifact_sha256 | character / bpchar | YES | character(64) |
| remote_output_artifact_disk | text / text | YES | text |
| remote_output_artifact_key | text / text | YES | text |
| remote_output_artifact_sha256 | character / bpchar | YES | character(64) |
| remote_error_artifact_disk | text / text | YES | text |
| remote_error_artifact_key | text / text | YES | text |
| remote_error_artifact_sha256 | character / bpchar | YES | character(64) |
| submit_started_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| submitted_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| next_poll_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| provider_deadline_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| work_wait_deadline_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| financial_recovery_deadline_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| poll_attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| reconcile_attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| last_http_status | smallint / int2 | YES | smallint |
| last_error_code | text / text | YES | text |
| sealed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| completed_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_direct_batches_item_count_check`: `CHECK (((item_count >= 0) AND (item_count <= 1000)))`
- `prc_direct_batches_pkey`: `PRIMARY KEY (id)`
- `prc_direct_batches_poll_attempts_check`: `CHECK ((poll_attempts >= 0))`
- `prc_direct_batches_provider_check`: `CHECK ((provider = ANY (ARRAY['openai'::text, 'gemini'::text])))`
- `prc_direct_batches_reconcile_attempts_check`: `CHECK ((reconcile_attempts >= 0))`
- `prc_direct_batches_revision_check`: `CHECK ((revision >= 1))`
- `prc_direct_batches_state_check`: `CHECK ((state = ANY (ARRAY['collecting'::text, 'sealed'::text, 'uploading'::text, 'uploaded'::text, 'submitting'::text, 'submit_reconciling'::text, 'polling'::text, 'downloading'::text, 'settling'::text, 'completed'::text, 'failed'::text, 'expired'::text, 'cancelled_before_submit'::text, 'ambiguous_unknown'::text])))`
- `prc_direct_batches_total_wire_bytes_check`: `CHECK ((total_wire_bytes >= 0))`

Indexes:
- `prc_direct_batches_account_state_idx`: `CREATE INDEX prc_direct_batches_account_state_idx ON public.prc_direct_batches USING btree (provider, account_id, state)`
- `prc_direct_batches_collecting_unique`: `CREATE UNIQUE INDEX prc_direct_batches_collecting_unique ON public.prc_direct_batches USING btree (compatibility_key) WHERE (state = 'collecting'::text)`
- `prc_direct_batches_pkey`: `CREATE UNIQUE INDEX prc_direct_batches_pkey ON public.prc_direct_batches USING btree (id)`
- `prc_direct_batches_poll_idx`: `CREATE INDEX prc_direct_batches_poll_idx ON public.prc_direct_batches USING btree (state, next_poll_at)`
- `prc_direct_batches_remote_job_unique`: `CREATE UNIQUE INDEX prc_direct_batches_remote_job_unique ON public.prc_direct_batches USING btree (provider, account_id, remote_job_id) WHERE (remote_job_id IS NOT NULL)`

#### prc_direct_batch_items

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| batch_id | uuid / uuid | NO | uuid NOT NULL |
| physical_call_id | uuid / uuid | NO | uuid NOT NULL |
| logical_request_id | uuid / uuid | NO | uuid NOT NULL |
| reservation_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| owner_attempt_id | uuid / uuid | NO | uuid NOT NULL |
| authorized_work_generation | bigint / int8 | NO | bigint NOT NULL |
| request_epoch | bigint / int8 | NO | bigint NOT NULL |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| expected_input_hash | bytea / bytea | NO | bytea NOT NULL |
| logical_key | character / bpchar | NO | character(64) NOT NULL |
| wire_fingerprint | character / bpchar | NO | character(64) NOT NULL |
| wire_disk | text / text | NO | text NOT NULL |
| wire_key | text / text | NO | text NOT NULL |
| wire_sha256 | character / bpchar | NO | character(64) NOT NULL |
| wire_bytes | integer / int4 | NO | integer NOT NULL |
| wire_meta_json | jsonb / jsonb | NO | jsonb NOT NULL |
| financial_state | text / text | NO | text NOT NULL |
| consumer_state | text / text | NO | text NOT NULL |
| receipt_outcome | text / text | YES | text |
| settled_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_direct_batch_items_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id) ON DELETE RESTRICT`
- `prc_direct_batch_items_authorized_work_generation_check`: `CHECK ((authorized_work_generation >= 1))`
- `prc_direct_batch_items_batch_id_fkey`: `FOREIGN KEY (batch_id) REFERENCES prc_direct_batches(id) ON DELETE RESTRICT`
- `prc_direct_batch_items_batch_id_logical_key_key`: `UNIQUE (batch_id, logical_key)`
- `prc_direct_batch_items_consumer_state_check`: `CHECK ((consumer_state = ANY (ARRAY['waiting'::text, 'woken'::text, 'consumed'::text, 'superseded'::text, 'cancelled'::text])))`
- `prc_direct_batch_items_expected_input_hash_check`: `CHECK ((octet_length(expected_input_hash) = 32))`
- `prc_direct_batch_items_financial_state_check`: `CHECK ((financial_state = ANY (ARRAY['queued'::text, 'claimed'::text, 'receipt_recorded'::text, 'not_sent'::text, 'unknown_unresolved'::text])))`
- `prc_direct_batch_items_logical_request_id_fkey`: `FOREIGN KEY (logical_request_id) REFERENCES llm_provider_requests(logical_request_id) ON DELETE RESTRICT`
- `prc_direct_batch_items_physical_call_id_fkey`: `FOREIGN KEY (physical_call_id) REFERENCES prc_analysis_llm_requests(physical_call_id) ON DELETE RESTRICT`
- `prc_direct_batch_items_physical_call_id_key`: `UNIQUE (physical_call_id)`
- `prc_direct_batch_items_physical_call_id_logical_request_id_fkey`: `FOREIGN KEY (physical_call_id, logical_request_id) REFERENCES llm_provider_calls(physical_call_id, logical_request_id)`
- `prc_direct_batch_items_pkey`: `PRIMARY KEY (id)`
- `prc_direct_batch_items_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_direct_batch_items_request_epoch_check`: `CHECK ((request_epoch >= 1))`
- `prc_direct_batch_items_reservation_id_fkey`: `FOREIGN KEY (reservation_id) REFERENCES llm_budget_reservations(id) ON DELETE RESTRICT`
- `prc_direct_batch_items_reservation_id_key`: `UNIQUE (reservation_id)`
- `prc_direct_batch_items_wire_bytes_check`: `CHECK ((wire_bytes > 0))`
- `prc_direct_batch_items_work_id_fkey`: `FOREIGN KEY (work_id) REFERENCES prc_process_work(id) ON DELETE RESTRICT`

Indexes:
- `prc_direct_batch_items_batch_financial_idx`: `CREATE INDEX prc_direct_batch_items_batch_financial_idx ON public.prc_direct_batch_items USING btree (batch_id, financial_state)`
- `prc_direct_batch_items_batch_id_logical_key_key`: `CREATE UNIQUE INDEX prc_direct_batch_items_batch_id_logical_key_key ON public.prc_direct_batch_items USING btree (batch_id, logical_key)`
- `prc_direct_batch_items_physical_call_id_key`: `CREATE UNIQUE INDEX prc_direct_batch_items_physical_call_id_key ON public.prc_direct_batch_items USING btree (physical_call_id)`
- `prc_direct_batch_items_pkey`: `CREATE UNIQUE INDEX prc_direct_batch_items_pkey ON public.prc_direct_batch_items USING btree (id)`
- `prc_direct_batch_items_reservation_id_key`: `CREATE UNIQUE INDEX prc_direct_batch_items_reservation_id_key ON public.prc_direct_batch_items USING btree (reservation_id)`
- `prc_direct_batch_items_work_consumer_idx`: `CREATE INDEX prc_direct_batch_items_work_consumer_idx ON public.prc_direct_batch_items USING btree (work_id, consumer_state)`

#### prc_llm_billing_confirmations

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| source | text / text | NO | text NOT NULL |
| provider | text / text | NO | text NOT NULL |
| account_id | text / text | NO | text NOT NULL |
| project_id | text / text | YES | text |
| period_start | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| period_end | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| currency | text / text | NO | text NOT NULL |
| confirmed_micros | bigint / int8 | NO | bigint NOT NULL |
| import_version | integer / int4 | NO | integer DEFAULT 1 NOT NULL |
| import_fingerprint | character / bpchar | NO | character(64) NOT NULL |
| details_json | jsonb / jsonb | NO | jsonb DEFAULT '{}'::jsonb NOT NULL |
| confirmed_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_llm_billing_confirmations_check`: `CHECK ((period_end > period_start))`
- `prc_llm_billing_confirmations_confirmed_micros_check`: `CHECK ((confirmed_micros >= 0))`
- `prc_llm_billing_confirmations_import_version_check`: `CHECK ((import_version >= 1))`
- `prc_llm_billing_confirmations_pkey`: `PRIMARY KEY (id)`
- `prc_llm_billing_confirmations_source_check`: `CHECK ((source = ANY (ARRAY['openai_costs_api'::text, 'billing_csv_export'::text, 'gemini_billing_export'::text])))`

Indexes:
- `prc_llm_billing_confirmations_dedup_unique`: `CREATE UNIQUE INDEX prc_llm_billing_confirmations_dedup_unique ON public.prc_llm_billing_confirmations USING btree (source, provider, account_id, COALESCE(project_id, ''::text), period_start, period_end, currency, import_fingerprint)`
- `prc_llm_billing_confirmations_lookup_idx`: `CREATE INDEX prc_llm_billing_confirmations_lookup_idx ON public.prc_llm_billing_confirmations USING btree (provider, account_id, period_start, period_end)`
- `prc_llm_billing_confirmations_pkey`: `CREATE UNIQUE INDEX prc_llm_billing_confirmations_pkey ON public.prc_llm_billing_confirmations USING btree (id)`

#### discovery.analyses

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| job_id | uuid / uuid | NO | uuid NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| input_hash | text / text | NO | discovery.sha256 NOT NULL |
| source_snapshot | jsonb / jsonb | NO | jsonb NOT NULL |
| schema_version | text / text | NO | text NOT NULL |
| clean_result | jsonb / jsonb | NO | jsonb NOT NULL |
| summary | text / text | NO | text NOT NULL |
| search_text | text / text | NO | text NOT NULL |
| coverage | jsonb / jsonb | NO | jsonb NOT NULL |
| review_state | text / text | NO | text DEFAULT 'pending'::text NOT NULL |
| review_revision | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| accepted_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| superseded_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `analyses_clean_result_check`: `CHECK ((((jsonb_typeof((clean_result -> 'nodes'::text)) = 'array'::text) AND (jsonb_typeof((clean_result -> 'edges'::text)) = 'array'::text) AND ((clean_result ->> 'outcome'::text) = ANY (ARRAY['found'::text, 'excluded'::text]))) IS TRUE))`
- `analyses_clean_result_check1`: `CHECK ((((clean_result ->> 'outcome'::text) <> 'excluded'::text) OR (((length((clean_result ->> 'excluded_code'::text)) > 0) AND (length((clean_result #>> '{evidence,fragment}'::text[])) > 0) AND ((clean_result #>> '{evidence,quote}'::text[]) ~ '[^[:space:]]'::text)) IS TRUE)))`
- `analyses_job_id_document_version_id_fkey`: `FOREIGN KEY (job_id, document_version_id) REFERENCES discovery.jobs(id, document_version_id)`
- `analyses_job_id_key`: `UNIQUE (job_id)`
- `analyses_pkey`: `PRIMARY KEY (id)`
- `analyses_review_state_check`: `CHECK ((review_state = ANY (ARRAY['pending'::text, 'verified'::text, 'disputed'::text])))`

Indexes:
- `analyses_history`: `CREATE INDEX analyses_history ON discovery.analyses USING btree (document_version_id, accepted_at)`
- `analyses_job_id_key`: `CREATE UNIQUE INDEX analyses_job_id_key ON discovery.analyses USING btree (job_id)`
- `analyses_pkey`: `CREATE UNIQUE INDEX analyses_pkey ON discovery.analyses USING btree (id)`
- `analyses_search`: `CREATE INDEX analyses_search ON discovery.analyses USING gin (to_tsvector('russian'::regconfig, search_text))`
- `current_full_version`: `CREATE UNIQUE INDEX current_full_version ON discovery.analyses USING btree (document_version_id) WHERE ((superseded_at IS NULL) AND ((coverage -> 'complete'::text) = 'true'::jsonb))`

#### discovery.calls

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| job_id | uuid / uuid | NO | uuid NOT NULL |
| fragment_key | text / text | NO | text NOT NULL |
| attempt | integer / int4 | NO | integer NOT NULL |
| request_key | text / text | NO | discovery.sha256 NOT NULL |
| payload_hash | text / text | NO | discovery.sha256 NOT NULL |
| target | text / text | NO | text NOT NULL |
| provider_ref | text / text | YES | text |
| receipt_ref | text / text | YES | text |
| outcome | text / text | NO | text NOT NULL |
| usage | jsonb / jsonb | NO | jsonb NOT NULL |
| raw_ref | text / text | YES | text |
| raw_hash | text / text | YES | discovery.sha256 |
| masked_response | jsonb / jsonb | YES | jsonb |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `calls_attempt_check`: `CHECK (((attempt >= 1) AND (attempt <= 2)))`
- `calls_job_id_fkey`: `FOREIGN KEY (job_id) REFERENCES discovery.jobs(id)`
- `calls_job_id_fragment_key_attempt_key`: `UNIQUE (job_id, fragment_key, attempt)`
- `calls_masked_response_check`: `CHECK ((octet_length((masked_response)::text) <= 131072))`
- `calls_outcome_check`: `CHECK ((outcome = ANY (ARRAY['reserved'::text, 'submitted'::text, 'accepted'::text, 'invalid'::text, 'refused'::text, 'unknown'::text, 'failed'::text])))`
- `calls_pkey`: `PRIMARY KEY (id)`
- `calls_request_key_key`: `UNIQUE (request_key)`

Indexes:
- `calls_job_id_fragment_key_attempt_key`: `CREATE UNIQUE INDEX calls_job_id_fragment_key_attempt_key ON discovery.calls USING btree (job_id, fragment_key, attempt)`
- `calls_pkey`: `CREATE UNIQUE INDEX calls_pkey ON discovery.calls USING btree (id)`
- `calls_request_key_key`: `CREATE UNIQUE INDEX calls_request_key_key ON discovery.calls USING btree (request_key)`
- `single_active_call`: `CREATE UNIQUE INDEX single_active_call ON discovery.calls USING btree ((true)) WHERE (outcome = ANY (ARRAY['reserved'::text, 'submitted'::text, 'unknown'::text]))`

#### discovery.clusters

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| algorithm_version | text / text | NO | text NOT NULL |
| signature | text / text | NO | discovery.sha256 NOT NULL |
| family | text / text | NO | text NOT NULL |
| features | jsonb / jsonb | NO | jsonb NOT NULL |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `clusters_algorithm_version_signature_key`: `UNIQUE (algorithm_version, signature)`
- `clusters_pkey`: `PRIMARY KEY (id)`

Indexes:
- `cluster_family`: `CREATE INDEX cluster_family ON discovery.clusters USING btree (family)`
- `cluster_tokens`: `CREATE INDEX cluster_tokens ON discovery.clusters USING gin (((features -> 'tokens'::text)))`
- `clusters_algorithm_version_signature_key`: `CREATE UNIQUE INDEX clusters_algorithm_version_signature_key ON discovery.clusters USING btree (algorithm_version, signature)`
- `clusters_pkey`: `CREATE UNIQUE INDEX clusters_pkey ON discovery.clusters USING btree (id)`

#### discovery.decisions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| term_id | uuid / uuid | YES | uuid |
| analysis_id | uuid / uuid | YES | uuid |
| command_id | uuid / uuid | NO | uuid NOT NULL |
| actor_id | bigint / int8 | NO | bigint NOT NULL |
| reason | text / text | NO | text NOT NULL |
| old_state | jsonb / jsonb | NO | jsonb NOT NULL |
| new_state | jsonb / jsonb | NO | jsonb NOT NULL |
| revision | bigint / int8 | NO | bigint NOT NULL |
| policy_revision | bigint / int8 | NO | bigint NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `decisions_analysis_id_fkey`: `FOREIGN KEY (analysis_id) REFERENCES discovery.analyses(id)`
- `decisions_analysis_id_revision_key`: `UNIQUE (analysis_id, revision)`
- `decisions_check`: `CHECK ((num_nonnulls(term_id, analysis_id) = 1))`
- `decisions_command_id_key`: `UNIQUE (command_id)`
- `decisions_pkey`: `PRIMARY KEY (id)`
- `decisions_term_id_fkey`: `FOREIGN KEY (term_id) REFERENCES discovery.terms(id)`
- `decisions_term_id_revision_key`: `UNIQUE (term_id, revision)`

Indexes:
- `decisions_analysis_id_revision_key`: `CREATE UNIQUE INDEX decisions_analysis_id_revision_key ON discovery.decisions USING btree (analysis_id, revision)`
- `decisions_command_id_key`: `CREATE UNIQUE INDEX decisions_command_id_key ON discovery.decisions USING btree (command_id)`
- `decisions_pkey`: `CREATE UNIQUE INDEX decisions_pkey ON discovery.decisions USING btree (id)`
- `decisions_term_id_revision_key`: `CREATE UNIQUE INDEX decisions_term_id_revision_key ON discovery.decisions USING btree (term_id, revision)`

#### discovery.jobs

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| run_id | uuid / uuid | NO | uuid NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| content_hash | text / text | NO | discovery.sha256 NOT NULL |
| size_bytes | bigint / int8 | NO | bigint NOT NULL |
| cluster_id | uuid / uuid | YES | uuid |
| rank | integer / int4 | YES | integer |
| selection_reason | text / text | NO | text NOT NULL |
| scope | jsonb / jsonb | NO | jsonb NOT NULL |
| state | text / text | NO | text NOT NULL |
| reason | text / text | YES | text |
| lease_token | uuid / uuid | YES | uuid |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| next_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| checkpoint | jsonb / jsonb | NO | jsonb NOT NULL |
| input_hash | text / text | YES | discovery.sha256 |
| policy_revision | bigint / int8 | NO | bigint NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `jobs_check`: `CHECK (((lease_token IS NULL) = (lease_until IS NULL)))`
- `jobs_cluster_id_fkey`: `FOREIGN KEY (cluster_id) REFERENCES discovery.clusters(id)`
- `jobs_id_document_version_id_key`: `UNIQUE (id, document_version_id)`
- `jobs_pkey`: `PRIMARY KEY (id)`
- `jobs_run_id_document_version_id_key`: `UNIQUE (run_id, document_version_id)`
- `jobs_run_id_fkey`: `FOREIGN KEY (run_id) REFERENCES discovery.runs(id)`
- `jobs_size_bytes_check`: `CHECK ((size_bytes >= 0))`
- `jobs_state_check`: `CHECK ((state = ANY (ARRAY['queued'::text, 'leased'::text, 'awaiting_receipt'::text, 'reconciling'::text, 'retry_wait'::text, 'validating'::text, 'succeeded'::text, 'partial'::text, 'skipped'::text, 'failed'::text])))`

Indexes:
- `jobs_busy_cluster`: `CREATE UNIQUE INDEX jobs_busy_cluster ON discovery.jobs USING btree (cluster_id) WHERE ((state <> ALL (ARRAY['succeeded'::text, 'partial'::text, 'skipped'::text, 'failed'::text])) AND (selection_reason <> 'manual'::text))`
- `jobs_busy_hash`: `CREATE UNIQUE INDEX jobs_busy_hash ON discovery.jobs USING btree (content_hash) WHERE (state <> ALL (ARRAY['succeeded'::text, 'partial'::text, 'skipped'::text, 'failed'::text]))`
- `jobs_busy_version`: `CREATE UNIQUE INDEX jobs_busy_version ON discovery.jobs USING btree (document_version_id) WHERE (state <> ALL (ARRAY['succeeded'::text, 'partial'::text, 'skipped'::text, 'failed'::text]))`
- `jobs_cluster`: `CREATE INDEX jobs_cluster ON discovery.jobs USING btree (cluster_id)`
- `jobs_hash`: `CREATE INDEX jobs_hash ON discovery.jobs USING btree (content_hash)`
- `jobs_id_document_version_id_key`: `CREATE UNIQUE INDEX jobs_id_document_version_id_key ON discovery.jobs USING btree (id, document_version_id)`
- `jobs_pkey`: `CREATE UNIQUE INDEX jobs_pkey ON discovery.jobs USING btree (id)`
- `jobs_queue`: `CREATE INDEX jobs_queue ON discovery.jobs USING btree (state, next_at, id)`
- `jobs_run_id_document_version_id_key`: `CREATE UNIQUE INDEX jobs_run_id_document_version_id_key ON discovery.jobs USING btree (run_id, document_version_id)`

#### discovery.mentions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| analysis_id | uuid / uuid | NO | uuid NOT NULL |
| term_id | uuid / uuid | NO | uuid NOT NULL |
| confidence | numeric / numeric | NO | numeric NOT NULL |
| novelty | text / text | NO | text NOT NULL |
| evidence | jsonb / jsonb | NO | jsonb NOT NULL |
| proposed_label | character varying / varchar | NO | character varying(200) NOT NULL |
| rationale | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `mentions_analysis_id_fkey`: `FOREIGN KEY (analysis_id) REFERENCES discovery.analyses(id)`
- `mentions_confidence_check`: `CHECK (((confidence >= (0)::numeric) AND (confidence <= (1)::numeric)))`
- `mentions_novelty_check`: `CHECK ((novelty = ANY (ARRAY['new'::text, 'known'::text, 'enriched'::text, 'probable_alias'::text])))`
- `mentions_pkey`: `PRIMARY KEY (analysis_id, term_id)`
- `mentions_term_id_fkey`: `FOREIGN KEY (term_id) REFERENCES discovery.terms(id)`

Indexes:
- `mentions_pkey`: `CREATE UNIQUE INDEX mentions_pkey ON discovery.mentions USING btree (analysis_id, term_id)`
- `mentions_term`: `CREATE INDEX mentions_term ON discovery.mentions USING btree (term_id, analysis_id)`

#### discovery.names

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| term_id | uuid / uuid | NO | uuid NOT NULL |
| kind | text / text | NO | text NOT NULL |
| normalized_name | character varying / varchar | NO | character varying(200) NOT NULL |
| original_name | character varying / varchar | NO | character varying(200) NOT NULL |
| is_primary | boolean / bool | NO | boolean NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `names_pkey`: `PRIMARY KEY (kind, normalized_name)`
- `names_term_id_kind_fkey`: `FOREIGN KEY (term_id, kind) REFERENCES discovery.terms(id, kind)`

Indexes:
- `names_pkey`: `CREATE UNIQUE INDEX names_pkey ON discovery.names USING btree (kind, normalized_name)`
- `names_primary`: `CREATE UNIQUE INDEX names_primary ON discovery.names USING btree (term_id) WHERE is_primary`
- `names_term`: `CREATE INDEX names_term ON discovery.names USING btree (term_id)`

#### discovery.policy

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | smallint / int2 | NO | smallint NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| blacklist_hash | text / text | NO | discovery.sha256 NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `policy_id_check`: `CHECK ((id = 1))`
- `policy_pkey`: `PRIMARY KEY (id)`
- `policy_revision_check`: `CHECK ((revision > 0))`

Indexes:
- `policy_pkey`: `CREATE UNIQUE INDEX policy_pkey ON discovery.policy USING btree (id)`

#### discovery.purge_log

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| command_id | uuid / uuid | NO | uuid NOT NULL |
| actor_id | bigint / int8 | NO | bigint NOT NULL |
| reason | text / text | NO | text NOT NULL |
| manifest_hash | text / text | NO | discovery.sha256 NOT NULL |
| target_ids | jsonb / jsonb | NO | jsonb NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| outcome | text / text | NO | text NOT NULL |
| bytes | bigint / int8 | NO | bigint NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `purge_log_bytes_check`: `CHECK ((bytes >= 0))`
- `purge_log_command_id_ordinal_key`: `UNIQUE (command_id, ordinal)`
- `purge_log_ordinal_check`: `CHECK ((ordinal >= 0))`
- `purge_log_pkey`: `PRIMARY KEY (id)`
- `purge_log_reason_check`: `CHECK ((btrim(reason) <> ''::text))`

Indexes:
- `purge_log_command_id_ordinal_key`: `CREATE UNIQUE INDEX purge_log_command_id_ordinal_key ON discovery.purge_log USING btree (command_id, ordinal)`
- `purge_log_pkey`: `CREATE UNIQUE INDEX purge_log_pkey ON discovery.purge_log USING btree (id)`

#### discovery.runs

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| command_id | uuid / uuid | NO | uuid NOT NULL |
| mode | text / text | NO | text NOT NULL |
| goal | text / text | YES | text |
| target_count | integer / int4 | YES | integer |
| year | integer / int4 | YES | integer |
| seed | bigint / int8 | YES | bigint |
| selection | jsonb / jsonb | NO | jsonb NOT NULL |
| limits | jsonb / jsonb | NO | jsonb NOT NULL |
| progress | jsonb / jsonb | NO | jsonb NOT NULL |
| recipe_hash | text / text | NO | discovery.sha256 NOT NULL |
| actor_id | bigint / int8 | NO | bigint NOT NULL |
| status | text / text | NO | text NOT NULL |
| stop_reason | text / text | YES | text |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `runs_check`: `CHECK ((((mode = 'more'::text) = (goal IS NOT NULL)) AND ((goal IS NULL) = (target_count IS NULL))))`
- `runs_check1`: `CHECK (((mode = 'manual'::text) OR ((year IS NOT NULL) AND (seed IS NOT NULL))))`
- `runs_command_id_key`: `UNIQUE (command_id)`
- `runs_goal_check`: `CHECK ((goal = ANY (ARRAY['types'::text, 'documents'::text])))`
- `runs_mode_check`: `CHECK ((mode = ANY (ARRAY['sample'::text, 'more'::text, 'manual'::text])))`
- `runs_pkey`: `PRIMARY KEY (id)`
- `runs_status_check`: `CHECK ((status = ANY (ARRAY['planned'::text, 'running'::text, 'paused'::text, 'completed'::text, 'cancelled'::text, 'failed'::text])))`
- `runs_target_count_check`: `CHECK ((target_count > 0))`
- `runs_year_check`: `CHECK ((year = ANY (ARRAY[2025, 2026])))`

Indexes:
- `runs_command_id_key`: `CREATE UNIQUE INDEX runs_command_id_key ON discovery.runs USING btree (command_id)`
- `runs_pkey`: `CREATE UNIQUE INDEX runs_pkey ON discovery.runs USING btree (id)`
- `runs_status`: `CREATE INDEX runs_status ON discovery.runs USING btree (status, created_at)`

#### discovery.terms

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid DEFAULT gen_random_uuid() NOT NULL |
| kind | text / text | NO | text NOT NULL |
| code | text / text | NO | text NOT NULL |
| label | character varying / varchar | NO | character varying(200) NOT NULL |
| definition | text / text | NO | text NOT NULL |
| status | text / text | NO | text DEFAULT 'candidate'::text NOT NULL |
| revision | bigint / int8 | NO | bigint DEFAULT 1 NOT NULL |
| first_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| first_analysis_id | uuid / uuid | NO | uuid NOT NULL |
| last_seen_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| merged_into_id | uuid / uuid | YES | uuid |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT now() NOT NULL |

Constraints:
- `terms_check`: `CHECK ((merged_into_id <> id))`
- `terms_code_check`: `CHECK ((code ~ '^[a-z][a-z0-9_]{0,62}$'::text))`
- `terms_first_analysis_id_fkey`: `FOREIGN KEY (first_analysis_id) REFERENCES discovery.analyses(id)`
- `terms_id_kind_key`: `UNIQUE (id, kind)`
- `terms_kind_check`: `CHECK ((kind = ANY (ARRAY['type'::text, 'tag'::text])))`
- `terms_kind_code_key`: `UNIQUE (kind, code)`
- `terms_merged_into_id_kind_fkey`: `FOREIGN KEY (merged_into_id, kind) REFERENCES discovery.terms(id, kind)`
- `terms_pkey`: `PRIMARY KEY (id)`
- `terms_status_check`: `CHECK ((status = ANY (ARRAY['candidate'::text, 'approved_for_pipeline'::text, 'ignored_forever'::text])))`

Indexes:
- `terms_id_kind_key`: `CREATE UNIQUE INDEX terms_id_kind_key ON discovery.terms USING btree (id, kind)`
- `terms_kind_code_key`: `CREATE UNIQUE INDEX terms_kind_code_key ON discovery.terms USING btree (kind, code)`
- `terms_pkey`: `CREATE UNIQUE INDEX terms_pkey ON discovery.terms USING btree (id)`
- `terms_status`: `CREATE INDEX terms_status ON discovery.terms USING btree (kind, status, first_seen_at, id)`

#### prc_ops_checks

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| environment | text / text | NO | text NOT NULL |
| checker | text / text | NO | text NOT NULL |
| scheduled_for | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| as_of | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| policy_version | character / bpchar | NO | character(64) NOT NULL |
| token | uuid / uuid | NO | uuid NOT NULL |
| lease_until | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| status | text / text | NO | text NOT NULL |
| gap | boolean / bool | NO | boolean DEFAULT false NOT NULL |
| results | jsonb / jsonb | YES | jsonb |
| duration_ms | integer / int4 | YES | integer |
| finished_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_ops_checks_environment_checker_scheduled_for_key`: `UNIQUE (environment, checker, scheduled_for)`
- `prc_ops_checks_pkey`: `PRIMARY KEY (id)`
- `prc_ops_checks_status_check`: `CHECK ((status = ANY (ARRAY['running'::text, 'completed'::text])))`

Indexes:
- `prc_ops_checks_environment_checker_scheduled_for_key`: `CREATE UNIQUE INDEX prc_ops_checks_environment_checker_scheduled_for_key ON public.prc_ops_checks USING btree (environment, checker, scheduled_for)`
- `prc_ops_checks_finished`: `CREATE INDEX prc_ops_checks_finished ON public.prc_ops_checks USING btree (finished_at)`
- `prc_ops_checks_pkey`: `CREATE UNIQUE INDEX prc_ops_checks_pkey ON public.prc_ops_checks USING btree (id)`

#### prc_ops_deliveries

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| event_id | uuid / uuid | NO | uuid NOT NULL |
| environment | text / text | NO | text NOT NULL |
| recipient_id | uuid / uuid | NO | uuid NOT NULL |
| channel | text / text | NO | text NOT NULL |
| delivery_key | character / bpchar | NO | character(64) NOT NULL |
| state | text / text | NO | text DEFAULT 'pending'::text NOT NULL |
| attempts | integer / int4 | NO | integer DEFAULT 0 NOT NULL |
| next_attempt_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| lease_until | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| lease_token | uuid / uuid | YES | uuid |
| receipt | jsonb / jsonb | YES | jsonb |

Constraints:
- `prc_ops_deliveries_delivery_key_key`: `UNIQUE (delivery_key)`
- `prc_ops_deliveries_event_id_channel_recipient_id_key`: `UNIQUE (event_id, channel, recipient_id)`
- `prc_ops_deliveries_event_id_fkey`: `FOREIGN KEY (event_id) REFERENCES prc_ops_events(id)`
- `prc_ops_deliveries_pkey`: `PRIMARY KEY (id)`
- `prc_ops_deliveries_recipient_id_environment_channel_fkey`: `FOREIGN KEY (recipient_id, environment, channel) REFERENCES prc_ops_recipients(id, environment, channel)`
- `prc_ops_deliveries_state_check`: `CHECK ((state = ANY (ARRAY['pending'::text, 'sending'::text, 'accepted'::text, 'retry_wait'::text, 'ambiguous'::text, 'failed'::text, 'cancelled'::text])))`

Indexes:
- `prc_ops_deliveries_delivery_key_key`: `CREATE UNIQUE INDEX prc_ops_deliveries_delivery_key_key ON public.prc_ops_deliveries USING btree (delivery_key)`
- `prc_ops_deliveries_due`: `CREATE INDEX prc_ops_deliveries_due ON public.prc_ops_deliveries USING btree (next_attempt_at) WHERE (state = ANY (ARRAY['pending'::text, 'retry_wait'::text]))`
- `prc_ops_deliveries_event_id_channel_recipient_id_key`: `CREATE UNIQUE INDEX prc_ops_deliveries_event_id_channel_recipient_id_key ON public.prc_ops_deliveries USING btree (event_id, channel, recipient_id)`
- `prc_ops_deliveries_pkey`: `CREATE UNIQUE INDEX prc_ops_deliveries_pkey ON public.prc_ops_deliveries USING btree (id)`

#### prc_ops_events

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| incident_id | uuid / uuid | NO | uuid NOT NULL |
| incident_version | integer / int4 | NO | integer NOT NULL |
| event_type | text / text | NO | text NOT NULL |
| schema_version | text / text | NO | text DEFAULT 'ops.event.v1'::text NOT NULL |
| occurred_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| snapshot | jsonb / jsonb | NO | jsonb NOT NULL |

Constraints:
- `prc_ops_events_incident_id_fkey`: `FOREIGN KEY (incident_id) REFERENCES prc_ops_incidents(id)`
- `prc_ops_events_incident_id_incident_version_key`: `UNIQUE (incident_id, incident_version)`
- `prc_ops_events_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_ops_events_incident_id_incident_version_key`: `CREATE UNIQUE INDEX prc_ops_events_incident_id_incident_version_key ON public.prc_ops_events USING btree (incident_id, incident_version)`
- `prc_ops_events_pkey`: `CREATE UNIQUE INDEX prc_ops_events_pkey ON public.prc_ops_events USING btree (id)`

#### prc_ops_incidents

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| environment | text / text | NO | text NOT NULL |
| rule_id | text / text | NO | text NOT NULL |
| scope | text / text | NO | text NOT NULL |
| fingerprint | character / bpchar | NO | character(64) NOT NULL |
| state | text / text | NO | text NOT NULL |
| severity | text / text | NO | text NOT NULL |
| version | integer / int4 | NO | integer NOT NULL |
| observations | integer / int4 | NO | integer NOT NULL |
| breaches | integer / int4 | NO | integer NOT NULL |
| recoveries | integer / int4 | NO | integer NOT NULL |
| first_seen | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| last_seen | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| opened_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| resolved_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| acknowledged_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_ops_incidents_check`: `CHECK (((state = 'resolved'::text) = (resolved_at IS NOT NULL)))`
- `prc_ops_incidents_pkey`: `PRIMARY KEY (id)`
- `prc_ops_incidents_severity_check`: `CHECK ((severity = ANY (ARRAY['warning'::text, 'critical'::text])))`
- `prc_ops_incidents_state_check`: `CHECK ((state = ANY (ARRAY['pending'::text, 'open'::text, 'recovering'::text, 'resolved'::text])))`

Indexes:
- `prc_ops_incidents_active`: `CREATE UNIQUE INDEX prc_ops_incidents_active ON public.prc_ops_incidents USING btree (fingerprint) WHERE (resolved_at IS NULL)`
- `prc_ops_incidents_pkey`: `CREATE UNIQUE INDEX prc_ops_incidents_pkey ON public.prc_ops_incidents USING btree (id)`

#### prc_ops_recipients

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| environment | text / text | NO | text NOT NULL |
| channel | text / text | NO | text NOT NULL |
| address | text / text | NO | text NOT NULL |
| mask | text / text | NO | text NOT NULL |
| verified_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |
| revoked_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_ops_recipients_channel_check`: `CHECK ((channel = ANY (ARRAY['telegram'::text, 'mail'::text])))`
- `prc_ops_recipients_id_environment_channel_key`: `UNIQUE (id, environment, channel)`
- `prc_ops_recipients_pkey`: `PRIMARY KEY (id)`

Indexes:
- `prc_ops_recipients_id_environment_channel_key`: `CREATE UNIQUE INDEX prc_ops_recipients_id_environment_channel_key ON public.prc_ops_recipients USING btree (id, environment, channel)`
- `prc_ops_recipients_pkey`: `CREATE UNIQUE INDEX prc_ops_recipients_pkey ON public.prc_ops_recipients USING btree (id)`

#### prc_ops_subscriptions

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | uuid / uuid | NO | uuid NOT NULL |
| recipient_id | uuid / uuid | NO | uuid NOT NULL |
| group_key | text / text | NO | text NOT NULL |
| rule_id | text / text | NO | text NOT NULL |
| severity | text / text | NO | text NOT NULL |
| event_type | text / text | NO | text NOT NULL |
| revoked_at | timestamp with time zone / timestamptz | YES | timestamp with time zone |

Constraints:
- `prc_ops_subscriptions_event_type_check`: `CHECK ((event_type = ANY (ARRAY['opened'::text, 'escalated'::text, 'resolved'::text])))`
- `prc_ops_subscriptions_pkey`: `PRIMARY KEY (id)`
- `prc_ops_subscriptions_recipient_id_fkey`: `FOREIGN KEY (recipient_id) REFERENCES prc_ops_recipients(id)`
- `prc_ops_subscriptions_recipient_id_group_key_rule_id_severi_key`: `UNIQUE (recipient_id, group_key, rule_id, severity, event_type)`
- `prc_ops_subscriptions_severity_check`: `CHECK ((severity = ANY (ARRAY['warning'::text, 'critical'::text])))`

Indexes:
- `prc_ops_routes`: `CREATE INDEX prc_ops_routes ON public.prc_ops_subscriptions USING btree (rule_id, severity, event_type) WHERE (revoked_at IS NULL)`
- `prc_ops_subscriptions_pkey`: `CREATE UNIQUE INDEX prc_ops_subscriptions_pkey ON public.prc_ops_subscriptions USING btree (id)`
- `prc_ops_subscriptions_recipient_id_group_key_rule_id_severi_key`: `CREATE UNIQUE INDEX prc_ops_subscriptions_recipient_id_group_key_rule_id_severi_key ON public.prc_ops_subscriptions USING btree (recipient_id, group_key, rule_id, severity, event_type)`

#### prc_analysis_recipes

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| recipe_hash | bytea / bytea | NO | bytea NOT NULL |
| recipe_json | jsonb / jsonb | NO | jsonb NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_analysis_recipes_pkey`: `PRIMARY KEY (recipe_hash)`
- `prc_analysis_recipes_recipe_hash_check`: `CHECK ((octet_length(recipe_hash) = 32))`
- `prc_analysis_recipes_recipe_json_check`: `CHECK ((jsonb_typeof(recipe_json) = 'object'::text))`

Indexes:
- `prc_analysis_recipes_pkey`: `CREATE UNIQUE INDEX prc_analysis_recipes_pkey ON public.prc_analysis_recipes USING btree (recipe_hash)`

#### llm_cost_daily

Retention: financial.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| day | date / date | NO | date NOT NULL |
| provider | text / text | NO | text NOT NULL |
| model | text / text | NO | text NOT NULL |
| billing_mode | text / text | NO | text NOT NULL |
| calls_count | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| input_tokens | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| output_tokens | bigint / int8 | NO | bigint DEFAULT 0 NOT NULL |
| cost_micros | bigint / int8 | YES | bigint |
| updated_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `llm_cost_daily_billing_mode_check`: `CHECK ((billing_mode <> ''::text))`
- `llm_cost_daily_calls_count_check`: `CHECK ((calls_count >= 0))`
- `llm_cost_daily_cost_micros_check`: `CHECK (((cost_micros IS NULL) OR (cost_micros >= 0)))`
- `llm_cost_daily_input_tokens_check`: `CHECK ((input_tokens >= 0))`
- `llm_cost_daily_model_check`: `CHECK ((model <> ''::text))`
- `llm_cost_daily_output_tokens_check`: `CHECK ((output_tokens >= 0))`
- `llm_cost_daily_pkey`: `PRIMARY KEY (day, provider, model, billing_mode)`
- `llm_cost_daily_provider_check`: `CHECK ((provider <> ''::text))`
- `llm_cost_daily_subscription_cost_null_check`: `CHECK (((billing_mode <> 'subscription_quota'::text) OR (cost_micros IS NULL)))`

Indexes:
- `llm_cost_daily_pkey`: `CREATE UNIQUE INDEX llm_cost_daily_pkey ON public.llm_cost_daily USING btree (day, provider, model, billing_mode)`

#### prc_process_projection_checkpoints

Retention: projection.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| projector_key | text / text | NO | text NOT NULL |
| checkpoint_generation | bigint / int8 | NO | bigint NOT NULL |
| covered_until | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| totals_json | jsonb / jsonb | NO | jsonb NOT NULL |
| event_count | bigint / int8 | NO | bigint NOT NULL |
| digest | text / text | NO | text NOT NULL |
| created_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_process_projection_checkpoints_checkpoint_generation_check`: `CHECK ((checkpoint_generation > 0))`
- `prc_process_projection_checkpoints_covered_unique`: `UNIQUE (projector_key, covered_until)`
- `prc_process_projection_checkpoints_digest_check`: `CHECK ((digest ~ '^[0-9a-f]{64}$'::text))`
- `prc_process_projection_checkpoints_event_count_check`: `CHECK ((event_count >= 0))`
- `prc_process_projection_checkpoints_pkey`: `PRIMARY KEY (projector_key, checkpoint_generation)`
- `prc_process_projection_checkpoints_projector_key_fkey`: `FOREIGN KEY (projector_key) REFERENCES prc_process_projection_states(projector_key)`
- `prc_process_projection_checkpoints_totals_json_check`: `CHECK ((jsonb_typeof(totals_json) = 'array'::text))`

Indexes:
- `prc_process_projection_checkpoints_covered_unique`: `CREATE UNIQUE INDEX prc_process_projection_checkpoints_covered_unique ON public.prc_process_projection_checkpoints USING btree (projector_key, covered_until)`
- `prc_process_projection_checkpoints_pkey`: `CREATE UNIQUE INDEX prc_process_projection_checkpoints_pkey ON public.prc_process_projection_checkpoints USING btree (projector_key, checkpoint_generation)`

#### prc_process_failures

Retention: incidents.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| attempt_id | uuid / uuid | NO | uuid NOT NULL |
| work_id | uuid / uuid | NO | uuid NOT NULL |
| generation | bigint / int8 | NO | bigint NOT NULL |
| handler_version | text / text | NO | text NOT NULL |
| terminal_kind | text / text | YES | text |
| fault_signature | bytea / bytea | YES | bytea |
| failure_class | text / text | YES | text |
| error_code | text / text | YES | text |
| error_summary | character varying / varchar | YES | character varying(512) |
| peak_memory_bytes | bigint / int8 | YES | bigint |
| failure_context | jsonb / jsonb | YES | jsonb |
| failure_context_schema_version | smallint / int2 | YES | smallint |
| started_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| finished_at | timestamp with time zone / timestamptz | NO | timestamp with time zone NOT NULL |
| archived_at | timestamp with time zone / timestamptz | NO | timestamp with time zone DEFAULT clock_timestamp() NOT NULL |

Constraints:
- `prc_process_failures_context_version_check`: `CHECK ((((failure_context IS NULL) = (failure_context_schema_version IS NULL)) AND ((failure_context_schema_version IS NULL) OR ((failure_context_schema_version = 1) AND (jsonb_typeof(failure_context) = 'object'::text)))))`
- `prc_process_failures_fault_signature_check`: `CHECK (((fault_signature IS NULL) OR (octet_length(fault_signature) = 32)))`
- `prc_process_failures_generation_check`: `CHECK ((generation >= 1))`
- `prc_process_failures_peak_memory_bytes_check`: `CHECK ((peak_memory_bytes >= 0))`
- `prc_process_failures_pkey`: `PRIMARY KEY (attempt_id)`

Indexes:
- `prc_process_failures_error_code_idx`: `CREATE INDEX prc_process_failures_error_code_idx ON public.prc_process_failures USING btree (error_code, finished_at DESC) WHERE (error_code IS NOT NULL)`
- `prc_process_failures_finished_idx`: `CREATE INDEX prc_process_failures_finished_idx ON public.prc_process_failures USING btree (finished_at DESC, attempt_id)`
- `prc_process_failures_pkey`: `CREATE UNIQUE INDEX prc_process_failures_pkey ON public.prc_process_failures USING btree (attempt_id)`
- `prc_process_failures_work_gen_idx`: `CREATE INDEX prc_process_failures_work_gen_idx ON public.prc_process_failures USING btree (work_id, generation)`

#### prc_analysis_regions

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| id | bigint / int8 | NO | bigint NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| prepared_hash | text / text | NO | text NOT NULL |
| ir_hash | text / text | NO | text NOT NULL |
| planner | text / text | NO | text NOT NULL |
| analyzer | text / text | NO | text NOT NULL |
| addresses | jsonb / jsonb | NO | jsonb NOT NULL |
| evidence | text / text | NO | text NOT NULL |
| input_hash | text / text | NO | text NOT NULL |
| input_bytes | integer / int4 | NO | integer NOT NULL |

Constraints:
- `prc_analysis_regions_addresses_check`: `CHECK ((jsonb_array_length(addresses) > 0))`
- `prc_analysis_regions_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id)`
- `prc_analysis_regions_document_version_id_prepared_hash_ir_h_key`: `UNIQUE (document_version_id, prepared_hash, ir_hash, planner, analyzer, input_hash)`
- `prc_analysis_regions_id_document_version_id_key`: `UNIQUE (id, document_version_id)`
- `prc_analysis_regions_input_bytes_check`: `CHECK ((input_bytes > 0))`
- `prc_analysis_regions_input_hash_check`: `CHECK ((input_hash ~ '^[0-9a-f]{64}$'::text))`
- `prc_analysis_regions_ir_hash_check`: `CHECK ((ir_hash ~ '^[0-9a-f]{64}$'::text))`
- `prc_analysis_regions_pkey`: `PRIMARY KEY (id)`
- `prc_analysis_regions_prepared_hash_check`: `CHECK ((prepared_hash ~ '^[0-9a-f]{64}$'::text))`

Indexes:
- `prc_analysis_regions_document_version_id_prepared_hash_ir_h_key`: `CREATE UNIQUE INDEX prc_analysis_regions_document_version_id_prepared_hash_ir_h_key ON public.prc_analysis_regions USING btree (document_version_id, prepared_hash, ir_hash, planner, analyzer, input_hash)`
- `prc_analysis_regions_id_document_version_id_key`: `CREATE UNIQUE INDEX prc_analysis_regions_id_document_version_id_key ON public.prc_analysis_regions USING btree (id, document_version_id)`
- `prc_analysis_regions_pkey`: `CREATE UNIQUE INDEX prc_analysis_regions_pkey ON public.prc_analysis_regions USING btree (id)`

#### prc_region_runs

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| region_id | bigint / int8 | NO | bigint NOT NULL |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| parent_run_id | uuid / uuid | NO | uuid NOT NULL |
| analysis_run_id | uuid / uuid | YES | uuid |
| reason | text / text | YES | text |

Constraints:
- `prc_region_runs_analysis_run_id_document_version_id_fkey`: `FOREIGN KEY (analysis_run_id, document_version_id) REFERENCES prc_analysis_runs(id, document_version_id)`
- `prc_region_runs_check`: `CHECK (((analysis_run_id IS NULL) = (reason IS NOT NULL)))`
- `prc_region_runs_parent_run_id_document_version_id_fkey`: `FOREIGN KEY (parent_run_id, document_version_id) REFERENCES prc_analysis_runs(id, document_version_id)`
- `prc_region_runs_pkey`: `PRIMARY KEY (parent_run_id, region_id)`
- `prc_region_runs_region_id_document_version_id_fkey`: `FOREIGN KEY (region_id, document_version_id) REFERENCES prc_analysis_regions(id, document_version_id)`

Indexes:
- `prc_region_runs_child`: `CREATE UNIQUE INDEX prc_region_runs_child ON public.prc_region_runs USING btree (analysis_run_id) WHERE (analysis_run_id <> parent_run_id)`
- `prc_region_runs_pkey`: `CREATE UNIQUE INDEX prc_region_runs_pkey ON public.prc_region_runs USING btree (parent_run_id, region_id)`
- `prc_region_runs_region`: `CREATE INDEX prc_region_runs_region ON public.prc_region_runs USING btree (region_id)`
- `prc_region_runs_run`: `CREATE INDEX prc_region_runs_run ON public.prc_region_runs USING btree (analysis_run_id)`

#### prc_technical_requirements

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| fact_kind | text / text | NO | text NOT NULL |
| source_address | text / text | NO | text NOT NULL |
| fact | jsonb / jsonb | NO | jsonb NOT NULL |

Constraints:
- `prc_technical_requirements_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_technical_requirements_ordinal_check`: `CHECK ((ordinal >= 0))`
- `prc_technical_requirements_pkey`: `PRIMARY KEY (analysis_run_id, ordinal)`
- `prc_technical_requirements_source_address_check`: `CHECK ((source_address <> ''::text))`

Indexes:
- `prc_technical_requirements_pkey`: `CREATE UNIQUE INDEX prc_technical_requirements_pkey ON public.prc_technical_requirements USING btree (analysis_run_id, ordinal)`

#### prc_contract_terms

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| analysis_run_id | uuid / uuid | NO | uuid NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| fact_kind | text / text | NO | text NOT NULL |
| source_address | text / text | NO | text NOT NULL |
| fact | jsonb / jsonb | NO | jsonb NOT NULL |

Constraints:
- `prc_contract_terms_analysis_run_id_fkey`: `FOREIGN KEY (analysis_run_id) REFERENCES prc_analysis_runs(id)`
- `prc_contract_terms_ordinal_check`: `CHECK ((ordinal >= 0))`
- `prc_contract_terms_pkey`: `PRIMARY KEY (analysis_run_id, ordinal)`
- `prc_contract_terms_source_address_check`: `CHECK ((source_address <> ''::text))`

Indexes:
- `prc_contract_terms_pkey`: `CREATE UNIQUE INDEX prc_contract_terms_pkey ON public.prc_contract_terms USING btree (analysis_run_id, ordinal)`

#### prc_workbook_cursors

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| receipt_hash | character / bpchar | NO | character(64) NOT NULL |
| consumer | character varying / varchar | NO | character varying(128) NOT NULL |
| next_block | integer / int4 | NO | integer NOT NULL |

Constraints:
- `prc_workbook_cursors_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_workbook_cursors_next_block_check`: `CHECK (((next_block >= 0) AND (next_block <= 4096)))`
- `prc_workbook_cursors_pkey`: `PRIMARY KEY (document_version_id, receipt_hash, consumer)`

Indexes:
- `prc_workbook_cursors_pkey`: `CREATE UNIQUE INDEX prc_workbook_cursors_pkey ON public.prc_workbook_cursors USING btree (document_version_id, receipt_hash, consumer)`

#### prc_schedule_intervals

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| ir_hash | character / bpchar | NO | character(64) NOT NULL |
| recipe | text / text | NO | text NOT NULL |
| region_address | text / text | NO | text NOT NULL |
| source_address | text / text | NO | text NOT NULL |
| activity | text / text | NO | text NOT NULL |
| first_day | integer / int4 | NO | integer NOT NULL |
| last_day | integer / int4 | NO | integer NOT NULL |
| days | integer / int4 | NO | integer NOT NULL |

Constraints:
- `prc_schedule_intervals_check`: `CHECK ((last_day >= first_day))`
- `prc_schedule_intervals_check1`: `CHECK ((days = ((last_day - first_day) + 1)))`
- `prc_schedule_intervals_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_schedule_intervals_first_day_check`: `CHECK ((first_day >= 1))`
- `prc_schedule_intervals_pkey`: `PRIMARY KEY (document_version_id, ir_hash, recipe, source_address)`

Indexes:
- `prc_schedule_intervals_pkey`: `CREATE UNIQUE INDEX prc_schedule_intervals_pkey ON public.prc_schedule_intervals USING btree (document_version_id, ir_hash, recipe, source_address)`

#### prc_workbook_formula_checks

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| receipt_hash | character / bpchar | NO | character(64) NOT NULL |
| consumer | character varying / varchar | NO | character varying(128) NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| source_sheet | integer / int4 | NO | integer NOT NULL |
| first_cell | character varying / varchar | NO | character varying(10) NOT NULL |
| last_cell | character varying / varchar | NO | character varying(10) NOT NULL |
| checked | integer / int4 | NO | integer NOT NULL |
| issues | integer / int4 | NO | integer NOT NULL |
| sealed | text / text | NO | text NOT NULL |

Constraints:
- `prc_workbook_formula_checks_check`: `CHECK (((issues >= 0) AND (issues <= checked)))`
- `prc_workbook_formula_checks_checked_check`: `CHECK (((checked >= 0) AND (checked <= 2048)))`
- `prc_workbook_formula_checks_document_version_id_receipt_ha_fkey`: `FOREIGN KEY (document_version_id, receipt_hash, consumer) REFERENCES prc_workbook_cursors(document_version_id, receipt_hash, consumer) ON DELETE CASCADE`
- `prc_workbook_formula_checks_ordinal_check`: `CHECK (((ordinal >= 0) AND (ordinal <= 4095)))`
- `prc_workbook_formula_checks_pkey`: `PRIMARY KEY (document_version_id, receipt_hash, consumer, ordinal)`
- `prc_workbook_formula_checks_sealed_check`: `CHECK (((octet_length(sealed) >= 1) AND (octet_length(sealed) <= 2097152)))`
- `prc_workbook_formula_checks_source_sheet_check`: `CHECK (((source_sheet >= 1) AND (source_sheet <= 1024)))`

Indexes:
- `prc_workbook_formula_checks_pkey`: `CREATE UNIQUE INDEX prc_workbook_formula_checks_pkey ON public.prc_workbook_formula_checks USING btree (document_version_id, receipt_hash, consumer, ordinal)`

#### prc_workbook_amount_checks

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| receipt_hash | character / bpchar | NO | character(64) NOT NULL |
| consumer | character varying / varchar | NO | character varying(128) NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| source_sheet | integer / int4 | NO | integer NOT NULL |
| first_cell | character varying / varchar | NO | character varying(10) NOT NULL |
| last_cell | character varying / varchar | NO | character varying(10) NOT NULL |
| checked | integer / int4 | NO | integer NOT NULL |
| issues | integer / int4 | NO | integer NOT NULL |
| sealed | text / text | NO | text NOT NULL |

Constraints:
- `prc_workbook_amount_checks_check`: `CHECK (((issues >= 0) AND (issues <= checked)))`
- `prc_workbook_amount_checks_checked_check`: `CHECK (((checked >= 0) AND (checked <= 2048)))`
- `prc_workbook_amount_checks_document_version_id_receipt_has_fkey`: `FOREIGN KEY (document_version_id, receipt_hash, consumer) REFERENCES prc_workbook_cursors(document_version_id, receipt_hash, consumer) ON DELETE CASCADE`
- `prc_workbook_amount_checks_ordinal_check`: `CHECK (((ordinal >= 0) AND (ordinal <= 4095)))`
- `prc_workbook_amount_checks_pkey`: `PRIMARY KEY (document_version_id, receipt_hash, consumer, ordinal)`
- `prc_workbook_amount_checks_sealed_check`: `CHECK (((octet_length(sealed) >= 1) AND (octet_length(sealed) <= 2097152)))`
- `prc_workbook_amount_checks_source_sheet_check`: `CHECK (((source_sheet >= 1) AND (source_sheet <= 1024)))`

Indexes:
- `prc_workbook_amount_checks_pkey`: `CREATE UNIQUE INDEX prc_workbook_amount_checks_pkey ON public.prc_workbook_amount_checks USING btree (document_version_id, receipt_hash, consumer, ordinal)`

#### prc_specification_observations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| ir_hash | character / bpchar | NO | character(64) NOT NULL |
| recipe | character varying / varchar | NO | character varying(80) NOT NULL |
| source_address | character varying / varchar | NO | character varying(96) NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| sealed | text / text | NO | text NOT NULL |

Constraints:
- `prc_specification_observation_document_version_id_ir_hash_r_key`: `UNIQUE (document_version_id, ir_hash, recipe, source_address)`
- `prc_specification_observations_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_specification_observations_ordinal_check`: `CHECK (((ordinal >= 0) AND (ordinal <= 4095)))`
- `prc_specification_observations_pkey`: `PRIMARY KEY (document_version_id, ir_hash, recipe, ordinal)`
- `prc_specification_observations_sealed_check`: `CHECK (((octet_length(sealed) >= 1) AND (octet_length(sealed) <= 65536)))`

Indexes:
- `prc_specification_observation_document_version_id_ir_hash_r_key`: `CREATE UNIQUE INDEX prc_specification_observation_document_version_id_ir_hash_r_key ON public.prc_specification_observations USING btree (document_version_id, ir_hash, recipe, source_address)`
- `prc_specification_observations_pkey`: `CREATE UNIQUE INDEX prc_specification_observations_pkey ON public.prc_specification_observations USING btree (document_version_id, ir_hash, recipe, ordinal)`

#### prc_vor_observations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| ir_hash | character / bpchar | NO | character(64) NOT NULL |
| recipe | character varying / varchar | NO | character varying(80) NOT NULL |
| source_address | character varying / varchar | NO | character varying(96) NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| sealed | text / text | NO | text NOT NULL |

Constraints:
- `prc_vor_observations_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_vor_observations_document_version_id_ir_hash_recipe_sou_key`: `UNIQUE (document_version_id, ir_hash, recipe, source_address)`
- `prc_vor_observations_ordinal_check`: `CHECK (((ordinal >= 0) AND (ordinal <= 4095)))`
- `prc_vor_observations_pkey`: `PRIMARY KEY (document_version_id, ir_hash, recipe, ordinal)`
- `prc_vor_observations_sealed_check`: `CHECK (((octet_length(sealed) >= 1) AND (octet_length(sealed) <= 65536)))`

Indexes:
- `prc_vor_observations_document_version_id_ir_hash_recipe_sou_key`: `CREATE UNIQUE INDEX prc_vor_observations_document_version_id_ir_hash_recipe_sou_key ON public.prc_vor_observations USING btree (document_version_id, ir_hash, recipe, source_address)`
- `prc_vor_observations_pkey`: `CREATE UNIQUE INDEX prc_vor_observations_pkey ON public.prc_vor_observations USING btree (document_version_id, ir_hash, recipe, ordinal)`

#### prc_requirement_observations

Retention: business.

| Column | PostgreSQL type | Nullable | Exact column definition |
| --- | --- | --- | --- |
| document_version_id | bigint / int8 | NO | bigint NOT NULL |
| ir_hash | character / bpchar | NO | character(64) NOT NULL |
| recipe | character varying / varchar | NO | character varying(80) NOT NULL |
| source_address | character varying / varchar | NO | character varying(96) NOT NULL |
| ordinal | integer / int4 | NO | integer NOT NULL |
| sealed | text / text | NO | text NOT NULL |

Constraints:
- `prc_requirement_observations_document_version_id_fkey`: `FOREIGN KEY (document_version_id) REFERENCES prc_document_versions(id) ON DELETE CASCADE`
- `prc_requirement_observations_document_version_id_ir_hash_re_key`: `UNIQUE (document_version_id, ir_hash, recipe, source_address)`
- `prc_requirement_observations_ordinal_check`: `CHECK (((ordinal >= 0) AND (ordinal <= 4095)))`
- `prc_requirement_observations_pkey`: `PRIMARY KEY (document_version_id, ir_hash, recipe, ordinal)`
- `prc_requirement_observations_sealed_check`: `CHECK (((octet_length(sealed) >= 1) AND (octet_length(sealed) <= 65536)))`

Indexes:
- `prc_requirement_observations_document_version_id_ir_hash_re_key`: `CREATE UNIQUE INDEX prc_requirement_observations_document_version_id_ir_hash_re_key ON public.prc_requirement_observations USING btree (document_version_id, ir_hash, recipe, source_address)`
- `prc_requirement_observations_pkey`: `CREATE UNIQUE INDEX prc_requirement_observations_pkey ON public.prc_requirement_observations USING btree (document_version_id, ir_hash, recipe, ordinal)`

<!-- schema-inventory:end -->
