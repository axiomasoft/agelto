# Agelto — Schema, Lock-Order & Pipeline Cheat-Sheet

## Рабочий компьютер и маршруты браузера

**Ключевой принцип для всех агентов (`PARSER_BROWSER_MODE=real` по умолчанию, задано в `.env.example` и проверяется `agelto-desktop-worker doctor`)**: живая работа и проверки на `zakupki.gov.ru` выполняются **ТОЛЬКО в реальном видимом Яндекс Браузере оператора через MV3-расширение** (`chrome.proxy` + `chrome.tabs` + `chrome.scripting` + Native Messaging). **Никогда не используйте `PARSER_BROWSER_MODE=headless`, Playwright или `xvfb-run` для живого ЕИС** — ЕИС детектирует и блокирует автоматизированные браузеры; `headless`/Playwright/`xvfb-run` используются только для офлайн-автотестов на локальных фикстурах (`tools/desktop-worker/tests/*.mjs`).

Локальный исполнитель (`tools/desktop-worker`) работает в двух независимых режимах (схема `eis.common_info_fields.v1` — вкладка «Общая информация» 44-ФЗ; полная 4-вкладочная стадия Process Core `detail` не закрывается по одной вкладке):
1. **Именованные профили + расширение MV3 + динамическая синхронизация прокси** (основной рабочий режим):
   - Оператор держит открытыми реальные профили Яндекс Браузера; расширение само применяет прокси из Proxyma, само открывает вкладку назначенной карточки (`chrome.tabs.create`), читает её DOM (`card.mjs`), сохраняет результат в Rust и закрывает созданную вкладку (а если требуется ручная проверка — оставляет вкладку оператору).
   - Сервер (`DesktopWorkstationSyncService`, таблицы `prc_desktop_workstations`, `prc_desktop_profile_bindings`, `prc_desktop_captures`, API `/api/desktop/v1/{config,ack,captures}`, CLI `php artisan desktop:workstation`) владеет привязкой станции к профилю маршрутов Proxyma (`eis-detail`) или конкретным маршрутам. При добавлении прокси в Proxyma новый профиль `pxm-<id>` создаётся автоматически; при удалении/отключении/нездоровье маршрута профиль переходит в fail-closed `blocked` без молчаливого прямого выхода.
   - Локальный Rust-демон `agelto-desktop-worker daemon` опрашивает сервер по Bearer-токену (`AGELTO_SYNC_TOKEN`, никогда не в `argv`), предварительно сохраняет привязку прокси в SQLite (`desktop_profile_proxies`) и создаёт профили, пишет только несекретные ревизии (`b<bind>:r<route>:e<ep>:c<cred>`), поднимает локальный прозрачный HTTP CONNECT-прокси на `127.0.0.1` и loopback ingest (храня креды и токены строго в RAM и передавая в `native-host` через `0600` Unix-сокет `jobs.sync.sock` только порт локального прокси без паролей) и доставляет ACK, результаты карточек и файлы документов на сервер.
   - Расширение MV3 (`permissions`: `proxy`, `tabs`, `webRequest`, `webRequestAuthProvider`) применяет `chrome.proxy.settings.set`, обрабатывает `onAuthRequired` в памяти (при повторном 407 → `proxy_auth_failed`, при внешнем изменении → `proxy_conflict`), уважает `pending_drain` на границе активной карточки и поддерживает установку через managed policy (`packaging/install-yandex-policy.sh`) для сохранения активности после перезапуска.
   - `agelto-desktop-worker doctor` на новом ПК сразу проверяет готовность окружения (браузер, политика расширения, `sync.sock`, подключённые профили, синхронизация прокси); `profiles` (`connected: true`) проверяет PID + 90-секундное окно heartbeat; `proxy-status` показывает желаемую и фактически применённую ревизию прокси.
2. **Офлайн-импорт (`import-card`)**: разбор сохранённого HTML через встроенный Rust-парсер (`html_card`) без сети и без внешнего PHP-процесса; доступен в том числе после `verification_failed`. (Прежний Playwright-адаптер удалён из CLI.)

При проверке интеграции открывайте карточку ЕИС по адресу задания в одном выделенном окне. Проверка внешнего IP (`browser/check-route.mjs` использует `https://whatismyip.ru/api/ip`, не `2ip.ru`) относится только к отдельной сетевой диагностике и не входит в штатный сбор карточки. Во всех режимах проверяются однозначный DOM-номер `.cardMainInfo__purchaseLink` и 36-значный ИКЗ. HTTP 200 и заголовок «Произошла ошибка» требуют проверки содержимого: явные технические работы приостанавливают локальную очередь ЕИС (`source_unavailable`, `maintenance`), внутренняя ошибка карточки приостанавливает её задание (`eis_error_page`), отказ проверки пользователя фиксирует `verification_failed` (даже если на той же странице упомянута внутренняя ошибка сервера).

Очередью, временными файлами и результатами (`jobs.sqlite`, `jobs.results/<UUID>.json`) владеет локальный Rust-процесс. При выборе браузерного маршрута сверяйте включённых участников фактического профиля стадии в Proxyma (`eis-detail` для карточек). Запись в каталоге подтверждает конфигурацию, успешная загрузка страницы через этот маршрут подтверждает соединение. Chromium поддерживает авторизацию для HTTP(S)-прокси, а встроенный SOCKS5-клиент не поддерживает логин и пароль. Проверяйте доступные HTTP(S)-входы прежде, чем проектировать преобразование протокола. [Поддержка прокси в Chromium](https://chromium.googlesource.com/chromium/src/+/HEAD/net/docs/proxy.md)

- По конфигурации этой рабочей станции российские назначения идут вне VPN. При запросе «с прокси и без» меняется настройка прокси браузера. Начните с указанного маршрута. Проверку VPN проводите только при конкретном расхождении с ожидаемым маршрутом или по просьбе оператора.
- Для показа маршрута используйте `tools/desktop-worker/browser/check-route.mjs` (одно видимое диагностическое окно, `https://whatismyip.ru/api/ip`, прокси затем напрямую). Личные окна оператора сохраняйте. Значение `PLAYWRIGHT_MCP_PROXY_SERVER` относится к отдельному launcher MCP; вывод о нём нельзя переносить на `eis-detail`.
- Успех теста на HTML-фикстуре подтверждает разбор и сохранение, но не заменяет проверку живого маршрута и сертификатов ЕИС. При HTTP 407 или `ERR_INVALID_AUTH_CREDENTIALS` установите, передавались ли браузеру учётные данные именно выбранного входа, и отдельно фиксируйте прямой выход, авторизованный выход и проверку самой площадки. Подробности: `tools/desktop-worker/README.md`.

## 1. Canonical Lock Order (Deadlock Prevention)

- **Process subject prefix** (`SubjectLockResolver`): lock `prc_control_scopes` (`ORDER BY scope_key`), then subject rows in fixed stage prefix order (`prc_crawl_runs` → `prc_crawl_blocks` / `prc_procurements` → `prc_documents` → `prc_document_versions` → `prc_analysis_runs` → `prc_analysis_windows`), then `prc_operation_intents`, then `prc_process_work` / `prc_process_attempts`.
- **LLM ledger lock order** (`RequestRepository` / `FinancialReservationRepository` / `AssetRepository`):
  `llm_budget_accounts` → `llm_budget_periods` → `llm_provider_requests` → `llm_provider_calls` → `llm_file_assets` / `llm_context_caches`.
- **Rule**: Never perform object storage I/O (`Storage::disk(...)`) or HTTP calls inside an open DB transaction (`DB::transactionLevel() === 0` is enforced by `ReceiptStore` and `AnalysisProviderSendGate`). Always use PostgreSQL `clock_timestamp()` for leases, permits, and deadlines.

## 2. Process Stages & Owner Subjects (`prc_process_work`)

| Stage (`StageCode`) | Owner Subject (`SubjectKind`) | Work FK Column | Queue (`connection:queue`) | Chain (`slice < job < horizon < retry_after < lease`) |
|---|---|---|---|---|
| `listing` | `prc_crawl_blocks` | `crawl_block_id` | `process_long:process-listing` | `230 < 260 < 280 < 330 < 360` |
| `detail` | `prc_procurements` | `procurement_id` | `process_short:process-acquisition` | `90 < 110 < 120 < 150 < 180` |
| `status_refresh` | `prc_procurements` | `procurement_id` | `process_short:process-acquisition` | `90 < 110 < 120 < 150 < 180` |
| `download` | `prc_documents` | `document_id` | `process_download:process-download` | `290 < 320 < 340 < 390 < 420` |
| `prepare` | `prc_document_versions` | `document_version_id` | `process_long:process-prepare` | `230 < 260 < 280 < 330 < 360` |
| `screening` | `prc_document_versions` | `document_version_id` | `process_ai:process-ai` | `260 < 290 < 310 < 360 < 390` |
| `extraction` | `prc_analysis_windows` | `analysis_window_id` | `process_ai:process-ai` | `260 < 290 < 310 < 360 < 390` |
| `publication` | `prc_analysis_runs` | `analysis_run_id` | `process_short:process-publication` | `90 < 110 < 120 < 150 < 180` |

## 3. Core Tables by Domain

- **Process (`prc_process_*`, `prc_operation_intents`)**: `prc_process_runs`, `prc_operation_intents` (at most 1 `active` + 1 `pending` per `(subject_kind, subject_id, stage)`), `prc_process_work`, `prc_process_attempts` (lease + `owner_token`), `prc_admission_groups`, `prc_process_reservations`, `prc_process_outbox` (`work_wake`, `feeder_wake`, `projection`), `prc_process_transitions` (append-only audit), `prc_process_incidents`, `prc_control_scopes`, `prc_process_daemon_heartbeats`.
- **Network (`prc_network_*`, `prc_source_targets`, `prc_*_health`)**: `prc_source_targets`, `prc_network_routes`, `prc_network_route_profiles`, `prc_network_demands`, `prc_network_permits` (`reserved` → `sent` → `completed`/`expired`), `prc_request_attempts`, `prc_route_health`, `prc_target_health`, `prc_route_target_health`, `prc_adapter_health`.
- **Acquisition & Documents (`prc_*`)**: `prc_crawl_runs`, `prc_crawl_blocks` (`terminal_proof`), `prc_procurements` (`head_generation`), `prc_revisions`, `prc_events`, `prc_documents` (`head_generation`, `current_version_id`), `prc_document_versions` (`preparation_status`, `screening_status`, `published_analysis_run_id`), `prc_document_blobs`, `prc_document_representations`, `prc_storage_reservations`.
- **AI & LLM Ledger (`prc_analysis_*`, `prc_estimate*`, `llm_*`)**: `prc_analysis_runs`, `prc_analysis_windows`, `prc_analysis_chunks` (immutable), `prc_analysis_llm_requests`, `prc_estimates` / `prc_estimate_items` / `prc_estimate_sections` / `prc_estimate_resources` / `prc_estimate_totals`, `llm_budget_accounts`, `llm_budget_periods`, `llm_provider_requests`, `llm_provider_calls` (sealed wire fingerprint + immutable receipt), `llm_budget_reservations`, `llm_financial_actions`, `llm_file_assets`, `llm_context_caches`.
- **Organization & Reference (`org_*`, `ref_*`)**: `org_organizations`, `org_organization_identifiers` (`platform_code`, `type`, `value`), `prc_procurement_parties`, `ref_okpd2`, `ref_ktru`, `ref_okved2`, `ref_kbk`.

## 4. Fast Verification & Diagnostic Tricks

- **Isolated rig lifecycle**: `make core-test-up` → `make core-quality` → `make core-test-file TEST_FILE=tests/Feature/...` or suite targets (`make core-test-execution`, `core-test-concurrency`, `core-test-network`, `core-test-platforms`, `core-test-acquisition`, `core-test-documents`, `core-test-ai`, `core-test-observability`, `core-test-install`, `core-test-regression`).
- **Fixture and schema updates**:
  - Run `make core-manifest-sync` after an intentional change to a contract fixture or an `estimates/gold/` file. The baseline manifest checks the bytes of immutable fixtures and keeps scenario inventory for code and tests.
  - Sync other staged input hashes in `tests/Fixtures/ProcessCore/runtime-inputs.json` when their contents change. Update `tests/Support/ProcessCore/schema-inventory.json` when changing migrations.
  - If adding/removing classes under `App\{Enums,Exceptions,Dto,Repositories}\Procurement` or core namespaces, check `DomainLayoutTest.php` and `CoreKnowsNoDocumentTypeTest.php`.
- **CLI diagnostics**: `php artisan process:status --platform=eis`, `php artisan process:run-status <run_uuid> --details`, `php artisan process:diagnose eis --dry-run`, `php artisan process:control {pause|resume|cancel-run|cancel-work|retry-fault|retry-failed-item|ack-incident}`.

## 5. Local Pipeline Rehearsal & Stage Gating (No Paid AI)

- **Provisioning without LLM spend**: seed base catalogs (`BaseSeeder`, `EisCrawlerProxySeeder`, `EisAuditSeeder`), then run `php artisan platform:sync-catalog` and `php artisan process:sync-documents`. **Do not** run `php artisan process:sync-analysis` locally (leaves `screening`/`extraction`/`publication` handler holds unregistered and `llm_budget_periods` closed). Legacy `.env` flags (`AI_SCREENING_ENABLED`, `CRAWLER_DOWNSTREAM_ENABLED`) do not gate Process Core stages.
- **VDS proxy**: `EisCrawlerProxySeeder` binds `PLAYWRIGHT_MCP_PROXY_SERVER` to route profiles `eis.audit` and `default` (routing `listing`, `detail`, `status_refresh`, and `download`).
- **Iterative stage-by-stage verification** (log each iteration in `audits/local/`):
  1. **Listing only**: pause `acquisition:stage:detail` and `documents` via `php artisan process:control pause <scope> --user=<id> --reason="..." --expected=<ver>`. Run a bounded window (`php artisan process:run <profile_id> --kind=archive --from=YYYY-MM-DD --to=YYYY-MM-DD`), check `discovery` on that run and the listing receipts in `prc_crawl_blocks.terminal_proof`. For an authorised source comparison use the same filters and count distinct linked procurements for that run.
  2. **Detail cards**: `process:control resume acquisition:stage:detail ...` (keep `documents` paused or pause `documents:stage:prepare` / `documents:stage:screening`). Verify 4 card tabs + control pass, `prc_revisions`, `prc_procurement_parties`, `prc_events`, and `prc_documents` / `prc_document_versions`.
  3. **Change tracking (`fresh` / `delta` & `status_refresh`)**: test `AcquisitionKind::Delta` (`sortBy = UPDATE_DATE`) and `php artisan process:schedule-acquisition` (`next_status_due_at <= now()`); verify `prc_procurements.head_generation` increments and updated cards/documents are re-ingested. Full runbook: `docs/dev/runbooks/archive-run.md`.
