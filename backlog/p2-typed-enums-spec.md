# P2. Типизация строковых идентификаторов Agelto

Спецификация для ревью по [исходной задаче](p2-typed-enums-replace-magic-strings.md). Проверенный SHA `4f3ac3e221f1a5b328212879361e1ff257365b18` от 19 декабря 2026 года. Изменения приложения, схемы, конфигурации и тестов в этот аудит не входят.

## Резюме

**Начать с реестра очистки, встроенных доменов хранения и пропущенных обращений к существующим enum.** Для составных ключей определить фабрики и сохранить строковые представления. Классификацию LLM и маршрутизацию очередей менять отдельно после проверки совместимости.

В четырёх каталогах проверено 1 479 PHP-файлов. Ниже 171 карточка привязок. В 63 карточках используются 62 существующих типа или класса. `AnalysisStep` встречается в двух независимых контрактах. В число карточек входят уже защищённые связи, граничные адаптеры и локальные кандидаты для отбора. Число карточек не задаёт число новых классов.

| Карта | Область | Карточек | Есть тип или класс | Вхождений | Риск | Решение |
|---|---|---:|---:|---:|---|---|
| [A](#map-a) | Очистка | 7 | 1 | 105 | средний | A1 и A3 первыми. Реестр открыт для расширения, TTL и порядок обязательны. |
| [B](#map-b) | Домены хранения и резервы | 8 | 1 | 148 | высокий | Два встроенных домена и импорт. Сохранить UUID, CAS и правила GC. |
| [C](#map-c) | Стадии, полосы и управление | 11 | 8 | 621 | высокий | Существующие типы для стадий и причин. Составной ключ области требует VO. |
| [D](#map-d) | Площадки, транспорт, BrowseHub и Proxyma | 31 | 10 | 765 | высокий | Коды площадок расширяемы. Режимы транспорта, владение и состояния разделить. |
| [E](#map-e) | Провайдеры и биллинг | 10 | 2 | 244 | высокий | Идентичность, драйвер, транспорт, канал исполнения и тариф проверять независимо. |
| [F](#map-f) | Отказы, квитанции и восстановление | 27 | 10 | 1098 | критический | Самый чувствительный участок. Требуется проверка каждого перехода и права на повтор. |
| [G](#map-g) | Horizon, доставка и демоны | 14 | 2 | 161 | высокий | Настройки и имена как строки. Сохранить текущие задания, маршруты и приоритеты. |
| [H](#map-h) | События, проекции и диагностика | 16 | 5 | 295 | высокий | Сохранить отпечатки, дедупликацию, старые записи и правила оповещений. |
| [I](#map-i) | Состояния и переходы Process | 15 | 9 | 793 | высокий | Переиспользовать типы в SQL. Разделить работу, попытку, намерение, запуск и инцидент. |
| [J](#map-j) | Документы, анализ и контекст LLM | 19 | 12 | 380 | высокий | Сохранить идентичность анализа, checkpoint, отбор и результаты публикации. |
| [K](#map-k) | Оценка качества и Discovery | 13 | 3 | 229 | средний | Изолированные контракты CLI, eval и выборок. Выделить в самостоятельные изменения. |

### Что меняет исходный план

- В [реестре очистки](../config/cleanup.php#L23) 13 ключей, включая отключённый `analysis.drift`. В dev-истории встречаются 12. У некоторых обработчиков единственный литерал находится в config, а потребитель получает переменный ключ. Сохранять все 13 в порядке объявления.
- В [конфигурации документов](../config/documents.php#L65) долговечному хранилищу соответствует **`documents.originals`**. В четырёх каталогах нет `documents.durable`. Временный домен и обработчик очистки независимо используют `documents.temporary`. Импорт имеет формат `documents.import:<disk>`.
- В ядре уже есть `BlockedReason`, `DeferralReason`, `StageCode`, `OutboxKind`, `EventCode`. Имени `BlockReason` для блокировок Process вводить не нужно. `monitoring` — область управления вида `stage` без стадии исполнения. Она не входит в восемь `StageCode`.
- `agenthub` может быть кодом или драйвером. Транспорт каталога называется `agenthub_gateway`, исполнение — `agenthub_cli` либо `agenthub_api`. Для сети действует собственный `ProviderKey`. Менять только по полю и владельцу.
- **`not_dispatched` не встречается в четырёх каталогах.** Его пишет Proxyma. У вызова LLM есть `not_sent`, у состояния квитанции также есть отдельное `pre_send_not_sent`. Универсальное перечисление для этих полей даст ошибочное разрешение на повтор.
- У шести базовых очередей четыре соединения. Группа extraction даёт ещё семь имён. Менять G1–G6 согласованно, проверять обе ветви флага подтипов.

### Границы и чтение карты

Сканирование охватило `app/Services/` (774), `app/Repositories/` (204), `app/Console/Commands/` (75) и `app/Dto/` (426). Пропущены три файла презентационного слоя в `app/Services/Procurement/ControLlm/Filament/`. Тесты, CRUD Filament, свободные сообщения, секреты, текст промптов и произвольные пользовательские строки не входят в поиск. Пути тестов ниже служат планом будущей проверки.

Метод — CodeGraph для связей, токенизация отслеживаемых PHP-файлов без комментариев, сверка строк в SQL, константах, массивах, конструкторах, сравнениях, `match`, config и динамической сборке. Дополнительно проверены определения enum приложения и пакетов, места сериализации, модели, агрегаты dev-БД. Условие включения — заданный набор известных значений или шаблон, который создаётся и интерпретируется хотя бы в двух точках. Обе точки могут быть в одном файле, например в валидации и диспетчеризации CLI. Для внешних контрактов второй точкой может быть пакет, конфигурация, существующий enum или наблюдатель. Словарь известных ответов внешней системы закрыт только для соответствующего распознавателя.

- В таблицах показаны **лексические вхождения** отобранных строк в указанных точках, включая связанные определения в config. Повторы на одной строке учитываются. Интерполяция, шаблоны, ссылки на case, типизированные участки и дополнительные строки сигнатур не дают автоматической прибавки. У каждого значения указана частота. Значение без совпадений обозначено ×0 и сохраняется из контракта, правила валидации или сборки.
- Два разных контракта могут использовать один и тот же литерал. Например, в `REQUIRED_LANES` ключ относится к C1, значение — к C2. Числа описывают область поиска и пересекаются. Складывать их как число уникальных правок нельзя.
- Пути полные от корня. После двоеточия перечислены точные номера и включительные диапазоны на указанном SHA. В списки включены выражения замены и точки передачи значения. Внутри диапазона менять только названное поле. Уже типизированные ветки, SQL-алиасы, ключи публичных массивов и сигнатуры, которые нельзя менять, служат проверкой совместимости. Файл определения указан отдельно. Код пакетов, Jobs и Rust служит контрольной границей.
- **Есть** означает переиспользование без дублирующего enum. **Enum** означает предлагаемый PHP `enum …: string` с точным FQCN. **VO** означает неизменяемый тип с фабриками и явной выдачей строк или пары ID. **Условно** означает оставить локальную константу, подмножество или валидатор до решения ревью. Каждый новый файл следует PSR-4 по указанному FQCN. Для новых enum создавать только случаи значений, оставляя префиксы и результаты конкатенации в фабриках. Для входных псевдонимов сохранить явное соответствие там, где они разбираются.
- Для внешних полей и динамических ключей список характеризует **встроенную часть**. Статический аудит не перечисляет значения из неустановленных расширений, иных окружений и будущих ответов сервисов. Старые строки, открытые реестры и необязательные поля должны по-прежнему читаться.

## Инварианты для каждой карточки

| Граница | Обязательное условие | Как проверить |
|---|---|---|
| PHP и публичные методы | Внутренние параметры и результаты типизированы, сравнение case с case. В уже опубликованных интерфейсах сохранить имена аргументов, nullable, типы упаковки и вызываемые методы. | Поиск всех реализаций и вызовов, PHPStan max и проверка строгих сравнений. |
| БД и Eloquent | Без DDL, миграций данных, новых casts, переименования или удаления case. В запросах Query Builder, PDO и raw SQL передавать `->value`, у VO извлекать исходный скаляр. | Повторить счётчики по значениям и NULL. Проверить чтение старых строк, SQL, bindings, частичные индексы и сравнение с уже приведённым полем модели. |
| SQL и конкуренция | Не менять условия CAS, порядок захвата, `FOR UPDATE`, `SKIP LOCKED`, проверку поколения, владельца и lease. В выражениях с постоянным предикатом частичного индекса сохранить эквивалентный SQL и план. | Снять SQL и план до и после в изоляции. Значения связывать параметрами, где это безопасно для плана. Структурные идентификаторы выбирать из статической карты. Не интерполировать внешний ввод. |
| JSON, config, CLI | Сохранить регистр, разделители, null, пустую строку, типы и порядок ключей. Внешний ввод разбирать на границе с тем же результатом при ошибке. На выходе явно брать `->value` для БД, CLI, JSON и config. В заголовках и кодах возврата сохранять прежние скаляры. | Сравнить байты JSON, вывод и коды CLI, значения до и после кеширования конфигурации. Не сериализовать объект enum как ключ массива. |
| Идентичность и восстановление | Вызывать существующий код канонизации после преобразования к исходным скалярам. Не менять UUID, хеши, дедупликацию, lock, namespace, state_key, версии checkpoint, отпечатки событий и типы значений в `serialize()`. | Одинаковые входы и исторические образцы дают идентичные байты, ID, последовательность переходов и результат повторного чтения. |
| Неизвестные строки | Для закрытого внутреннего значения допустим строгий разбор. Для исторических, открытых и внешних полей — `tryFrom` или фабрика с исходной ветвью ошибки. Не нормализовать регистр, пробелы или алиасы глобально. | По одному отрицательному примеру на источник. Неизвестное значение не должно расширить допуск, разрешить дополнительное списание, отправку или очистку. |
| Домены | Общие Process, storage и network не зависят от реализации ЕИС, контракта конкретной модели или Ops. Enum пакета использовать в адаптере. Маппинг в доменный тип явный. | Провести проверку зависимостей и соответствий. Сохранить публичные типы входа интеграций и нейтральную лексику `antibot` и `challenge`. |

### Существующие casts и чтение

В `vendor/laravel/framework/src/Illuminate/Database/Eloquent/Concerns/HasAttributes.php:907,956,1304,1326-1329` Laravel получает case через `::from($value)`. Неизвестная сохранённая строка может прервать чтение. Уже приведённые атрибуты сравнивать с case. Результат `DB::table`, `LedgerRow`, JSON, исходные атрибуты и аргументы CLI считать скалярными на соответствующей границе.

| Модель, только контроль | Действующие связи |
|---|---|
| `app/Models/Procurement/Process/WorkItem.php:110-114` | stage → C1, state → I1 |
| `app/Models/Procurement/Process/ControlScope.php:46-50` | scope_kind → ScopeKind, desired_mode → C6. Сам scope_key составной. |
| `app/Models/Procurement/Process/HandlerHold.php:38-42` | stage → C1, state → C7 |
| `app/Models/Procurement/Process/OperationIntent.php:40-44` | stage → C1, state → I2 |
| `app/Models/Procurement/Process/ProcessRun.php:62-65` | kind → I10 |
| `app/Models/Procurement/Process/RunWork.php:39-43` | relation → I12, accounting_role → I11 |
| `app/Models/Procurement/Document/Document.php:89-93` | status → J17, unprocessable_reason → существующий `App\Enums\Procurement\Document\UnprocessableReason` |
| `app/Models/Procurement/Document/DocumentRepresentation.php:55-61` | kind → J18 |
| `app/Models/Procurement/Ai/AnalysisRun.php:49-53` | вычисляемый execution_state → I1. Сохранить значения CASE в AnalysisRunReadRepository. |

Не вводить общий cast на `reason_code`, `last_error_code`, `failure_code`, `scope_key`, `domain_key`, `outcome` и поля поставщиков. Для каждого нового cast в будущем сначала сверить все фактические строки на целевой базе, в том числе устаревшие, установить владельца схемы и проверить всех читателей.

### Точная схема переходов для отправки

- На входе `OperationDenied` различать исходное сообщение, его интерпретацию в F1, детальные данные F2/F3, отказ отправки F6 и итог процесса C8/C9. `App\Enums\Procurement\Ai\LlmFailure` — отдельная классификация для аналитики. Сохранить её частичное соответствие причинам. Поле исключения может содержать произвольное сообщение.
- В `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:177-219` оставить следующий приоритет. Отзыв полномочий → `LeaseLost`. Затем задержка при совпадении с таблицей. Затем `slice_exhausted` → `StagePartial` с прежним MissingParts. Затем блокировка. Прежняя задержка — заданный retryAfterSeconds с нижней границей 0 либо 30 секунд.

| Входные строки отказа | Сохранённый результат |
|---|---|
| `consumer_send_authority_revoked`, `consumer_authority_missing` | `LeaseLost` |
| `provider_budget`, `pricing_or_period_expired`, `pricing_or_reservation_expired` | C9 `provider_budget` |
| `no_route`, `llm_all_routes_exhausted` | C9 `no_route` |
| `rate_limit` | C9 `rate_limit` |
| `provider_failover_retry`, `account_cooldown`, `target_cooldown` | C9 `target_cooldown` |
| `capacity_wait`, `pool_busy`, `concurrent_job_limit`, `direct_batch_account_limit_reached` | C9 `capacity_wait` |
| `provider_send_not_sent`, `provider_unavailable`, `route_unavailable`, `no_eligible_route`, `node_unavailable`, `provider_file_processing` | C9 `provider_unavailable` |
| `provider_upload_unavailable` | C9 `provider_upload_unavailable` |
| `paused`, `handler_hold`, `ai_response_invalid` | C8 с тем же значением |
| `context_length_exceeded` | C8 `model_response_incomplete` |
| `provider_result_unknown`, `invalid_receipt_capture` | C8 `provider_result_unknown` |
| `agenthub_upload_input_rejected`, `inline_pdf_memory_limit`, `document_quality` | C8 `document_quality` |
| `agenthub_upload_attempts_exhausted`, `provider_error_review`, `max_failover_hops_reached`, `policy_review`, `physical_attempt_budget_exhausted`, `account_unknown_hold`, `account_exposure_hold`, `billing_group_balance_exhausted`, `account_balance_exhausted`, `account_spend_limit_exceeded`, `account_disabled`, `account_unavailable_remote`, `account_unavailable`, `target_disabled`, `target_unavailable_remote`, `max_cost_per_document_exceeded`, `repair_budget_exceeded` | C8 `policy_review` |
| `agenthub_upload_access_denied`, `invalid_recipe_configuration` и default этой ветви | C8 `invalid_recipe_configuration` |

`app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:113-134` применяет `strtolower(trim(...))` и может вернуть null. В `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:325-340` вход имеет другой источник. Сохранить его отдельный default `ProviderSendDenial::Configuration`, обработку `owner_paused`, отзыва владельца и ограничений финансов.

**Контроль отсутствия отправки.** В пакете `vendor/axiomasoft/proxyma-core/src/Application/Admission/ClaimSend.php:338` записывается `dispatch_outcome='not_dispatched'`. Проверка находится в `vendor/axiomasoft/proxyma-core/src/Infrastructure/Database/DatabaseAttemptProofQueries.php:28`. В приложении сохранить `AnalysisProviderSendGate.php:255-264,310-321`, проверку действительности активации, системного tenant, совпадения operationId и physicalAttemptId с physicalCallId, доказательства отказа и повторной проверки полномочий, wire и аккаунта под блокировкой. Только после подтверждения допустим `interruptLocked(..., provedNotSent: true)`. Дальше `not_sent` даёт Dependency, прочий результат — PolicyReview. Отдельная строка `final_send_cas_denied` сама по себе не доказывает отсутствие отправки. Запретить автоматическую повторную отправку при неопределённом исходе. Не расширять фильтры по F9–F11, F21 и F23.

### Очереди и сериализованные задания

| Стадия C1 | Соединение G2 | Очередь G1 | Supervisor G5 |
|---|---|---|---|
| listing | `process_long` | `process-listing` | `supervisor-process-listing` |
| detail, status_refresh | `process_short` | `process-acquisition` | `supervisor-process-acquisition` |
| download | `process_download` | `process-download` | `supervisor-process-download` |
| prepare | `process_long` | `process-prepare` | `supervisor-process-prepare` |
| screening, extraction | `process_ai` | `process-ai` и G3 для extraction | `supervisor-process-ai` |
| publication | `process_short` | `process-publication` | `supervisor-process-publication` |

При включённой группе сначала `process-ai-extraction`, далее имена из шести pack в порядке `SubtypePromptPack::availablePacks()`, затем `process-ai`. Сохранить `balance=off` для этого режима и `auto` без группы, приоритет extraction перед screening, отдельные пороги ожидания `connection:queue` в `config/horizon.php:136-143`. Общие `redis:default`, `supervisor-1` и произвольные имена соединений Redis не добавлять в Process. У `app/Dto/Procurement/Process/Execution/QueueRoute.php:17-30` сохраняется `slice < jobTimeout < horizonTimeout < retryAfter < lease`.

- `app/Services/Procurement/Process/Execution/QueueWorkWakePublisher.php:21-31` передаёт скаляры в `app/Jobs/Procurement/Process/ExecuteWorkJob.php:32-55`. Не трогать класс, атрибуты, свойства, `string workId`, `int dispatchGeneration`, `string messageId`, `int queueSchemaVersion`, `DeliveryEnvelope::SCHEMA_VERSION`, назначение timeout и одну попытку. В pushOn передавать строку только после разрешения группы.
- `app/Console/Commands/Procurement/Analyzers/Estimate/EvalRunCommand.php:167` и `app/Jobs/Procurement/Analyzers/Estimate/EvalRunJob.php:29-44,91,108` должны сохранить `task='extraction'`, `split='all'`, остальные свойства и типы. Восстанавливать тип внутри обработчика, оставив сериализуемые параметры строками.
- На изолированной очереди прочитать задания и отложенные сообщения предыдущей версии новым кодом, затем проверить обратную совместимость при откате. Не очищать Redis, outbox или историю для прохождения проверки.

## Проверка сохранённых значений

Срез подключённой dev-БД `agelto` на 19.12.2026 10:22:35 UTC. Только чтение, 35 агрегатов одним запросом. В таблице приведены все возвращённые группы, составные ключи разделены знаком `/`. NULL вынесен отдельно. Это фактические данные одного окружения. Отсутствие значения в срезе не разрешает его удаление.

| Поля | Значения и число строк |
|---|---|
| `prc_storage_domains.domain_key` | `documents.import:s3=1`, `documents.originals=1`, `documents.temporary=1` |
| `cleanup_handler_runs.handler` | `analysis.diagnostics=29`, `analysis.states=29`, `documents.blobs=1586`, `documents.non_estimates=1537`, `documents.representations=29`, `documents.temporary=29`, `llm.caches=114`, `process.outbox=1065`, `process.raw=29`, `process.staged=29`, `process.transitions=29`, `proxyma.retention=29` |
| `cleanup_handler_runs.status` | `failed=140`, `success=4394` |
| `prc_process_handler_holds.state` | `healthy=10`, `held=3` |
| `prc_control_scopes.scope_kind,desired_mode` | `acquisition/enabled=1`, `documents/paused=1`, `platform/enabled=2`, `provider/enabled=2`, `provider/paused=1`, `stage/enabled=9`, `system/enabled=1` |
| `prc_process_work.stage` | `detail=301758`, `download=36642`, `extraction=5320`, `listing=2500`, `prepare=34356`, `publication=787`, `screening=22250`, `status_refresh=5822` |
| `prc_process_work.state` | `admitted=10`, `blocked=20385`, `cancelled=8976`, `deferred=32`, `ready=282725`, `succeeded=97304`, `superseded=3` |
| `prc_process_work.reason_code` | `ai_response_invalid=199`, `cancelled=8958`, `chunk_conflict=5`, `converter_policy_incompatible=42`, `deferral_limit=251`, `document_quality=1207`, `extraction_incomplete=263`, `handler_fault_limit=114`, `input_invalidated=3`, `invalid_recipe_configuration=2853`, `model_response_incomplete=18`, `NULL=380039`, `operator_cancelled=14`, `paused=15`, `pdf_extraction_route_unavailable=48`, `policy_review=13783`, `provider_result_unknown=1039`, `provider_unavailable=1`, `proxy_wait=26`, `semantic_review_required=552`, `target_cooldown=1`, `waiting_remote_job=4` |
| `prc_process_work.last_error_code` | `ai_response_invalid=67`, `chunk_conflict=4`, `converter_policy_incompatible=37`, `converter_unavailable=7`, `dependency_unavailable=4`, `document_quality=662`, `extraction_incomplete=258`, `handler_fault=28`, `handler_fault_limit=99`, `handler_hold=17`, `invalid_recipe_configuration=824`, `lease_recovery=6`, `NULL=398113`, `paused=3`, `pdf_extraction_route_unavailable=48`, `policy_review=6364`, `provider_result_unknown=108`, `provider_unavailable=2278`, `provider_upload_unavailable=1`, `semantic_review_required=251`, `storage_unavailable=256` |
| `prc_operation_intents.stage` | `detail=301755`, `download=169518`, `screening=44843`, `status_refresh=5822` |
| `prc_operation_intents.state` | `active=221973`, `pending=208793`, `terminal=91172` |
| `prc_operation_intents.subject_kind` | `prc_documents=169518`, `prc_document_versions=44843`, `prc_procurements=307577` |
| `prc_process_runs.kind` | `manual=409`, `profile=92948`, `recovery=367`, `schedule=11035` |
| `prc_process_runs.discovery_outcome` | `collecting=263`, `complete=104493`, `incomplete=3` |
| `prc_process_run_work.relation` | `created=105510`, `discovered=305346` |
| `prc_process_run_work.accounting_role` | `observes=3`, `required=410853` |
| `prc_storage_reservations.status` | `cleaned=192485`, `staged=156`, `transferred=135224` |
| `prc_storage_reservations.phase` | `prepare=327865` |
| `prc_documents.status` | `deduplicated_sibling=83`, `discovered=135610`, `downloaded=782`, `expanded=1880`, `prepared=22510`, `unprocessable=8355` |
| `prc_document_representations.kind` | `structured_xml=302`, `text=29171`, `text_grid=4574` |
| `prc_analysis_runs.run_role` | `candidate=106`, `default=22810` |
| `prc_analysis_runs.input_mode` | `attached_document_dialogue=106`, `windowed_structured=22810` |
| `prc_analysis_runs.publication_status` | `published=737`, `unpublished=22179` |
| `prc_direct_batches.state` | 0 строк |
| `llm_providers.code,driver,transport_kind` | `agenthub/agenthub/agenthub_gateway=1`, `gemini/gemini/direct_api=1`, `openai/openai/direct_api=1` |
| `llm_accounts.execution_via,billing_mode` | `agenthub_cli/subscription_quota=3`, `direct_api/metered_api=1` |
| `llm_accounts.status` | `active=3`, `disabled=1` |
| `llm_async_operations.last_error_code` | `NULL=56611`, `recovery_ttl_expired=3`, `registration_pending=42`, `remote_poll_unavailable=281`, `result_unavailable=908` |
| `llm_provider_calls.failure_code` | `NULL=94086`, `pool_busy=23264`, `unsupported_parameter=5`, `upload_limit=44` |
| `llm_provider_calls.outcome,receipt_state` | `billed_error/verified=258`, `known_retryable_nonbillable/verified=23384`, `not_sent/not_sent=67481`, `not_sent/pre_send_not_sent=1250`, `NULL/pending=585`, `success/verified=23396`, `unknown/unknown=1037`, `unknown/verified=8` |
| `llm_provider_requests.state` | `abandoned_unknown=1025`, `completed=23396`, `failed_known=11223`, `sending=585`, `unknown=20` |
| `prc_browsehub_task_links.task_kind` | `detail_part=76308`, `document=28632`, `listing_csv=1483` |
| `prc_process_outbox.kind` | `feeder_wake=116669`, `projection=3793261`, `work_wake=1170618` |
| `prc_process_outbox.last_error_code` | `NULL=5080548` |
| `prc_work_runtime_states.namespace` | `llm_work_capacity_epoch=1738`, `llm_work_escalated_context=57`, `llm_work_failover=26` |

В дополнительной сверке 17 ключей областей включают `system`, `acquisition`, `documents`, восемь `<purpose>:stage:<stage>`, `monitoring`, по одной области `platform:eis` на каждое направление и три `provider:<key>` для agenthub, gemini, openai. Для когорты manual сохранить код даже при отсутствии строк.

У 14 работ есть прежний `operator_cancelled`. В `llm_provider_calls.failure_code` сохранён и `upload_limit`. Не сводить весь столбец к распознаваемым сейчас сообщениям. Для `not_sent` обнаружены 67 481 строки с одноимённым receipt_state и 1 250 с `pre_send_not_sent`. Также есть восемь `unknown/verified`. Состояние квитанции само по себе не доказывает разрешение на повтор.

Для воспроизведения на целевой базе выполнить только агрегирование по указанным колонкам, включая NULL. Пример для самого рискованного сочетания полей

```sql
SELECT outcome, receipt_state, count(*) AS rows_count
FROM llm_provider_calls
GROUP BY outcome, receipt_state
ORDER BY outcome, receipt_state;
```

## Лимит PHP-файлов и размещение

Посчитаны прямые PHP-файлы в каждом затронутом каталоге. Верхняя оценка включает даже условные предложения по одному файлу на новый тип. Расширение существующего типа не добавляет файла. Сейчас в `app/Repositories/Procurement/Ai` и `app/Services/Procurement/Platform/Contracts` по 25 файлов. В `app/Services/Procurement/Extraction/Orchestration` их 24. В эти каталоги добавлений нет.

| Каталог | Сейчас | Добавится максимум | Итого | Карточки |
|---|---:|---:|---:|---|
| `app/Dto/Procurement/Ai/Batch` | 4 | 1 | 5 | F27 |
| `app/Dto/Procurement/Ai/Execution` | 17 | 2 | 19 | E9, J6 |
| `app/Dto/Procurement/Document/Storage` | 13 | 2 | 15 | B2, B8 |
| `app/Dto/Procurement/Process/Authority` | 16 | 1 | 17 | C4 |
| `app/Dto/Procurement/Process/Execution` | 17 | 2 | 19 | G3, G11 |
| `app/Dto/Procurement/Process/Provider` | 5 | 1 | 6 | F10 |
| `app/Enums/Cleanup` | 0 | 6 | 6 | A1, A2, A4, A5, A6, A7 |
| `app/Enums/Llm` | 0 | 14 | 14 | E2, E4, E5, E6, E7, E10, F1, F2, F11, F13, F14, F19, F23, F25 |
| `app/Enums/Platforms/Eis` | 2 | 5 | 7 | D2, D5, D6, D8, D10 |
| `app/Enums/Procurement/Ai` | 22 | 1 | 23 | G4 |
| `app/Enums/Procurement/Ai/Batch` | 3 | 2 | 5 | E3, F26 |
| `app/Enums/Procurement/Ai/Diagnostics` | 0 | 2 | 2 | H10, H11 |
| `app/Enums/Procurement/Ai/Evaluation` | 0 | 2 | 2 | K2, K3 |
| `app/Enums/Procurement/Ai/Execution` | 0 | 8 | 8 | F17, F18, J3, J4, J5, J7, J11, J19 |
| `app/Enums/Procurement/BrowseHub` | 0 | 2 | 2 | D11, D12 |
| `app/Enums/Procurement/Crawler` | 4 | 1 | 5 | I9 |
| `app/Enums/Procurement/Discovery` | 0 | 8 | 8 | K4, K5, K6, K8, K9, K10, K11, K12 |
| `app/Enums/Procurement/Document` | 12 | 6 | 18 | B1, B4, B5, B6, B7, D7 |
| `app/Enums/Procurement/Network` | 12 | 7 | 19 | D14, D15, D17, D19, D20, D25, D27 |
| `app/Enums/Procurement/Platform` | 5 | 2 | 7 | D4, D9 |
| `app/Enums/Procurement/Process/Core` | 11 | 3 | 14 | C2, F24, I3 |
| `app/Enums/Procurement/Process/Delivery` | 0 | 6 | 6 | G1, G2, G5, G6, G10, G13 |
| `app/Enums/Procurement/Process/Governance` | 13 | 6 | 19 | C10, G8, G12, G14, H6, I14 |
| `app/Enums/Procurement/Process/Outcomes` | 14 | 4 | 18 | F15, I4, I5, I7 |
| `app/Enums/Procurement/Process/Projection` | 5 | 3 | 8 | H1, H2, H3 |
| `app/Enums/Procurement/Proxy` | 1 | 6 | 7 | D21, D22, D23, D31, F3, F4 |
| `app/Services/Ops/Data` | 12 | 5 | 17 | H7, H9, H14, H15, H16 |

## Безопасные партии внедрения

Каждая строка задаёт границу независимой поставки. Крупные партии делить по карточкам, сохраняя производителя и читателя одного значения в одном изменении. Сначала зафиксировать поведение скалярного входа и выхода, затем заменить внутреннее представление, проверить прежний контракт и лишь после этого убирать дублирующие сравнения.

| Порядок | Карточки | Проверка перед продвижением и существующие точки запуска |
|---|---|---|
| 0 | Все | Повторить подсчёты и сверку SHA, получить эталонные скалярные результаты, проверить сериализацию, лимит каталогов и прежние некорректные входы. `tests/Unit/Architecture/DirectorySizeGuardTest.php` |
| 1 | A1–A6, A7 по решению ревью | Сравнить 13 регистраций, фильтры CLI, отчёты, overrides, блокировки, preview, задержки и TTL в изоляции. `tests/Unit/Cleanup/CleanupPipelineTest.php`, `tests/Feature/Cleanup/CleanupIntegrationTest.php` |
| 2 | B1–B3, затем B4–B8 | Два встроенных ключа, импорт с произвольным диском, существующий UUID, отличающиеся роли, CAS, недоступная ёмкость, удержание и отсутствие лишнего удаления. `tests/Feature/Procurement/Document/Storage/BlobRetentionGcTest.php`, `tests/Feature/Procurement/Document/Storage/RepresentationRetentionTest.php` |
| 3 | C1–C3, C6–C11 и I1–I6, I8–I13, I15 | Существующие типы в SQL и CLI, слева и справа карт, гонки admission, lease, повтор и карантин. `tests/Feature/Procurement/Process/Control/ProcessControlCommandTest.php`, `tests/Feature/Procurement/Process/Projection/RetentionServiceTest.php` |
| 4 | C4–C5, I7, I14 | Разобрать и собрать каждую область, проверить обе ветви manual/platform, monitoring и provider. Сверить родителей, паузы, снятие блокировок и старые причины. `tests/Feature/Procurement/Process/Control/DaemonControlFoundationTest.php`, `tests/Feature/Procurement/Process/Recovery/BlockedProviderRecoveryTest.php` |
| 5 | D1–D12, затем D13–D31 | Проверить обе площадочные ветви транспорта, неизвестную площадку, профиль, имена потребителей, состояние задачи, canary и право на запрос. `tests/Feature/Platforms/Eis/Listing/EisPolicyTest.php`, `tests/Feature/Procurement/BrowseHub/DesktopControlProxyTest.php`, `tests/Feature/Procurement/Network/Proxyma/AdapterCallerValidationTest.php` |
| 6 | E1–E10, J1–J9 | Сверить routing, input hash и wire, квитанции обоих тарифов, приоритеты AgentHub 100/50/0, scope и старые checkpoint. `tests/Unit/Llm/AgentHub/AgentHubReceiptPolicyTest.php`, `tests/Feature/Procurement/Screening/ScreeningRunIdentityTest.php` |
| 7 | F5–F12 и F19–F23, F25, затем F1–F4, F13–F18, F24, F26–F27 | Сначала существующие enum и именованные предикаты. Затем адаптеры отказов. Проверить каждую строку таблицы, неизвестные коды, оба not_sent, unknown/verified, конкурирующее восстановление и отсутствие второго списания. `tests/Feature/Llm/Recovery/ProviderRecoveryConcurrencyTest.php`, `tests/Feature/Llm/Batch/DirectBatchSendGateAndWakeTest.php`, `tests/Feature/Llm/Batch/DirectBatchEdgeCasesAndReplayTest.php` |
| 8 | G1–G6, G13, затем G7–G12, G14 | Матрица маршрутов, оба режима подтипов, readiness, таймауты, исходные задания и сообщения при смешанных версиях. `tests/Feature/Procurement/Process/Control/HorizonRoleStatusCommandTest.php`, `tests/Integration/Procurement/E2e/HorizonPipelineTest.php`, `tests/Feature/Procurement/Process/Recovery/DaemonResilienceTest.php` |
| 9 | H1–H16 | Сравнить проекции и повторное применение, digest, dedup, диагностические коды, события Ops и чтение старых журналов. `tests/Feature/Procurement/Process/Projection/ProjectionRebuildTest.php`, `tests/Feature/Ops/IncidentsTest.php`, `tests/Feature/Ops/DeliveryTest.php` |
| 10 | J10–J19, отдельно K1–K3 и K4–K13 | Сверить результаты и публикацию, GC, CLI, задания eval и выборки Discovery. `tests/Feature/Procurement/Extraction/ScreeningRetentionTest.php`, `tests/Feature/Procurement/Evaluation/EvalRunTest.php`, `tests/Feature/Procurement/Discovery/DiscoveryTest.php` |

**Приёмка.** Для каждой партии запускать `make core-test-file TEST_FILE=<путь>` на изолированном стенде с указанными файлами и новыми проверками контракта. Перед слиянием — `make core-quality`, полный Pest, PHPStan max и Pint по процедуре проекта. Вновь проверить каждый отобранный литерал с учётом поля. Разрешённый остаток — декларация значения, открытая граница, гарантированно неизменный внешний контракт или явно документированная локальная константа. Проверять счётчики наборов и отсутствие новых неизвестных значений, не требовать неизменности числа строк на живой БД.

**Остановка и откат.** Остановить партию при несовпадении скаляров или байтов, изменении маршрута, числа вызовов, допуска, плана критичного SQL, преждевременной очистке, изменении статуса при чтении или превышении лимита файлов. Вернуть предыдущую поставку кода штатным способом, перепроверить старые сообщения и health. Схема, данные, префиксы, очереди и настройки не требуют обратной миграции. Не перезаписывать vendor под живыми процессами, не запускать платные запросы и не менять операционные таблицы вручную. До и после каждой реализации — `docker ps` и `php artisan process:daemon <роль> --health` для relay, reconcile, feed и project. Для production действует CD по SHA.

## Вопросы Opus 5.5 High

1. Сохранить возможность добавлять произвольный зарегистрированный обработчик? Предлагается проверять встроенную часть A1 через enum, расширения — через текущий реестр, CLI и скалярный фасад.
2. Утвердить отдельные B1 и B2 с сохранением двух способов получения UUID? B8 имеет смысл только при реальной пользе для вызывающих методов.
3. Оставить C4 единственной фабрикой ключей управления с поддержкой monitoring, числового platformId и старых форм? Проверку допустимости операции оставить за текущим каталогом и блокировками.
4. Ограничить F1–F4 известными ветвями, сохранив исходное сообщение и контекст на границе? Рекомендуется не расширять enum пакетов, не объединять финансовые исходы с транспортными и не добавлять casts.
5. Достаточно ли деклараций G1–G2 для базовых очередей и VO G3 для динамических имён при сохранении строковых интерфейсов? Предлагается проверить совместимость с закешированным config и обеими версиями заданий до выкладки.
6. Какие локальные карточки оставить как константы? По умолчанию отложить отмеченные «Условно», сохранить типизированную H5, вынести K в самостоятельную очередь работ. Новые enum допустимы только при проверяемой пользе на обеих сторонах контракта.
7. Подтвердить границы изменений SQL с частичными индексами и правило неизменности отпечатков проекций? Предлагается требовать сравнения планов и повторного чтения записей предыдущей версии до принятия соответствующей партии.

## Карта замен

В каждой карточке первая строка задаёт владельца типа и число вхождений. Далее даны значения, связка производителя с потребителем, исключения и адреса. Риск и границы совместимости из сводной таблицы и раздела инвариантов распространяются на все карточки своей группы.

<a id="map-a"></a>

## A. Очистка

### A1 · `App\Enums\Cleanup\CleanupHandlerKey`

**Enum** · вхождений 47

`process.outbox` ×10, `analysis.states` ×1, `analysis.drift` ×1, `documents.blobs` ×8, `documents.representations` ×5, `documents.non_estimates` ×4, `documents.temporary` ×6, `process.transitions` ×2, `process.raw` ×3, `process.staged` ×2, `analysis.diagnostics` ×3, `proxyma.retention` ×1, `llm.caches` ×1

Реестр config → выбор CLI, политики, диспетчер, история и сигналы. Преобразовать встроенные идентификаторы до вызова, оставить индексы карт и параметры CLI строками. Зарегистрированный дополнительный ключ допустим и сейчас. Если расширение используется, оставить совместимый вход через проверку в реестре. Сохранить порядок, удаление дублей, пустой список и отдельный lock `cleanup.pipeline.process.outbox`.

- `app/Console/Commands/Cleanup/CleanupStatusCommand.php:25-33`
- `app/Console/Commands/Cleanup/RunCleanupCommand.php:20-22,28-40`
- `app/Console/Commands/Process/ProcessRetentionCommand.php:24-36`
- `app/Console/Commands/Procurement/DocumentBlobGcCommand.php:43,46`
- `app/Console/Commands/Procurement/DocumentRepresentationGcCommand.php:33-34`
- `app/Console/Commands/Procurement/DocumentsPurgeTempCommand.php:22,35`
- `app/Repositories/Cleanup/CleanupHistory.php:18-25,35-37,53-61`
- `app/Repositories/Cleanup/CleanupPolicyRepository.php:32-36,38-40,43,51-56`
- `app/Repositories/Cleanup/CleanupSignals.php:17-25,31,60,74,82-85,93`
- `app/Repositories/Cleanup/OutboxCleanup.php:135`
- `app/Services/Cleanup/CleanupFailureReport.php:16-23`
- `app/Services/Cleanup/CleanupPipeline.php:33-42,51-53,60,73-77,84-89,97-101,107-108,115,119-131`
- `app/Services/Cleanup/CleanupRegistry.php:13-21,29-40`
- `app/Services/Cleanup/Handlers/DocumentBlobs.php:105`
- `app/Services/Cleanup/Handlers/NonEstimateRepresentations.php:50`
- `app/Services/Cleanup/Handlers/PublishedOutbox.php:20`
- `app/Services/Cleanup/Handlers/Representations.php:41`
- `app/Services/Ops/Checks/PipelineBalance.php:153`
- `app/Services/Procurement/Document/Retention/DocumentBlobEviction.php:38,47`
- `app/Services/Procurement/Document/Retention/DocumentRepresentationEviction.php:21`
- `config/cleanup.php:24-36`

### A2 · `App\Enums\Cleanup\CleanupRetentionMode`

**Enum** · вхождений 4

`immediate` ×2, `ttl` ×1, `disabled` ×1

Фабрика config → валидация политики и расчёт часов. Сохранить `enabled`, порядок валидации, нулевой TTL и скалярный settings payload.

- `app/Services/Cleanup/CleanupPolicy.php:13,20-24,30-35,39-43,50-57`
- `config/cleanup.php:12`

### A3 · `App\Enums\Procurement\Document\RetentionMode`

**Есть enum** · вхождений 2 · `app/Enums/Procurement/Document/RetentionMode.php`

`after_analysis` ×1, `combined` ×1, `after_processing` ×0, `after_closure` ×0

Политика оригиналов → TTL по `after_analysis`. Остальные три режима не перестают действовать. Сохранить обработку неверного env и сравнения с уже типизированным значением.

- `app/Console/Commands/Procurement/DocumentBlobGcCommand.php:30-45`
- `app/Repositories/Cleanup/CleanupPolicyRepository.php:36`
- `app/Services/Cleanup/Handlers/DocumentBlobs.php:31-45`
- `config/documents.php:47`

### A4 · `App\Enums\Cleanup\CleanupHandlerStatus`

**Enum** · вхождений 13

`success` ×9, `skipped` ×1, `failed` ×3

Результат обработчика → история, метрики, CLI. Приоритет `failed` выше `skipped`. Внешний `status()` можно сохранить строковым фасадом. `cleanup_runs` имеет собственный `running` и не принимает статус пропуска.

- `app/Console/Commands/Cleanup/RunCleanupCommand.php:39-42`
- `app/Console/Commands/Procurement/DocumentBlobGcCommand.php:50`
- `app/Console/Commands/Procurement/DocumentRepresentationGcCommand.php:38`
- `app/Console/Commands/Procurement/DocumentsPurgeTempCommand.php:23`
- `app/Repositories/Cleanup/CleanupHistory.php:37,61`
- `app/Repositories/Cleanup/CleanupSignals.php:29,44,47`
- `app/Repositories/Cleanup/OutboxCleanup.php:135`
- `app/Services/Cleanup/CleanupResult.php:25-27`
- `app/Services/Ops/Checks/PipelineBalance.php:153,155`

### A5 · `App\Enums\Cleanup\CleanupReason`

**Enum** · вхождений 23

`busy` ×4, `partial_budget` ×4, `maintenance` ×3, `denied` ×3, `disabled` ×2, `not_due` ×1, `storage_disabled` ×4, `preview_unavailable` ×2

Бюджет и обработчики → сигналы и история. Типизировать известные причины через фабрику. Оставить `null`, имя класса исключения и неизвестное историческое значение в строковом поле. Не смешивать с состоянием сигнала.

- `app/Repositories/Cleanup/CleanupHistory.php:68`
- `app/Repositories/Cleanup/CleanupSignals.php:17-19,61-64,73`
- `app/Repositories/Cleanup/OutboxCleanup.php:39`
- `app/Services/Cleanup/CleanupBudget.php:15,28-38`
- `app/Services/Cleanup/CleanupPipeline.php:51,53,86-89,99,108,120-123`
- `app/Services/Cleanup/CleanupResult.php:14`
- `app/Services/Cleanup/Handlers/DocumentBlobs.php:34`
- `app/Services/Cleanup/Handlers/LlmCaches.php:20`
- `app/Services/Cleanup/Handlers/NonEstimateRepresentations.php:24`
- `app/Services/Cleanup/Handlers/ProxymaRetention.php:28,37`
- `app/Services/Cleanup/Handlers/PublishedOutbox.php:22`
- `app/Services/Cleanup/Handlers/Representations.php:24`
- `app/Services/Cleanup/Handlers/Transitions.php:41`

### A6 · `App\Enums\Cleanup\CleanupSignalState`

**Enum** · вхождений 13

`disabled` ×2, `busy` ×1, `maintenance` ×2, `partial_budget` ×1, `denied` ×1, `failing` ×1, `failed` ×1, `saturated` ×1, `pending` ×1, `idle_no_candidates` ×1, `ok` ×1

Ветви расчёта → фильтр тревог и JSON. Четыре кода возвращаются через `$reason`, а `storage_disabled` даёт `disabled`. Сохранить два успешных прохода для снятия тревоги.

- `app/Console/Commands/Cleanup/CleanupStatusCommand.php:27-28,36`
- `app/Repositories/Cleanup/CleanupSignals.php:61-78`

### A7 · `App\Enums\Cleanup\CleanupRunStatus`

**Enum · Условно** · вхождений 3

`running` ×1, `failed` ×1, `success` ×1

Старт и завершение → run_status в истории. Оставить отдельно от A4. Достаточно локального представления, если статус запуска больше никто не интерпретирует.

- `app/Repositories/Cleanup/CleanupHistory.php:50,76,81-84`

<a id="map-b"></a>

## B. Домены хранения и резервы

### B1 · `App\Enums\Procurement\Document\StorageDomainKey`

**Enum** · вхождений 9

`documents.originals` ×5, `documents.temporary` ×4

Два предустановленных ключа config → sync, расчёт лимитов и CLI смет. Роль `durable` и свойство `durable_domain` указывают на `documents.originals`. Строка `documents.durable` в этом контракте отсутствует. `documents.temporary` в A1 принадлежит другому типу.

- `app/Console/Commands/Process/SyncDocumentsCommand.php:24-31`
- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1124-1138`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:69`
- `config/documents.php:65-66,86-87,94-95`

### B2 · `App\Dto\Procurement\Document\Storage\StorageDomainRef`

**VO** · вхождений 4

`documents.import:` ×2, `storage-domain:` ×2

VO для произвольного допустимого ключа (нынешний шаблон `^[a-z][a-z0-9_.:-]{0,95}$` с модификатором D), со входами из B1 и `documents.import:<disk>`. Для sync и CLI UUID получен из `storage-domain:<key>`, для импорта из самого `documents.import:<disk>`. Сравнивать строки по значению. В контроле нагрузки сохранить `documents.import:%`, порядок durable перед temporary и особую семантику `strict`. Идентификатор домена остаётся `ProcessUuid`.

- `app/Console/Commands/Process/SyncDocumentsCommand.php:24-31`
- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1124-1138`
- `app/Repositories/Procurement/Ai/OutputStorageRepository.php:43-44,124-126`
- `app/Repositories/Procurement/Analyzers/Estimate/EvaluationRepository.php:29-31`
- `app/Repositories/Procurement/Document/DownloadStorageRepository.php:40-41,119-122`
- `app/Repositories/Procurement/Document/PrepareStorageRepository.php:43-44,93,152-155`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:280-286,295`
- `app/Repositories/Procurement/Document/Storage/PrepareReuseRepository.php:37,62`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:25-26,31-42,63-75,263-268`
- `app/Services/Procurement/Document/DownloadPolicy.php:16-18,28-32`
- `app/Services/Procurement/Document/PreparePolicy.php:50-52,105-106,125`
- `app/Services/Procurement/Prepare/PrepareReuseService.php:163`

### B3 · `App\Enums\Procurement\Document\StoragePhase`

**Есть enum** · вхождений 4 · `app/Enums/Procurement/Document/StoragePhase.php`

`download` ×0, `prepare` ×4

Запрос резерва → SQL восстановления по `phase`. Сохранить различие с `w.stage` в соседнем предикате.

- `app/Repositories/Procurement/Document/Admission/ResumeBudget.php:19`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:214`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:25,165-167,221,263,283`

### B4 · `App\Enums\Procurement\Document\StorageReservationStatus`

**Enum** · вхождений 84

`reserved` ×16, `writing` ×23, `staged` ×17, `cleaning` ×12, `cleaned` ×5, `transferred` ×11

Создание и CAS резерва → учёт ёмкости, проверка записи, перенос, GC. Сохранить разницу активных и переданных байтов, частичный индекс и подтверждение остановки владельца перед освобождением. В `PrepareWorkspace` сравнивать status резерва.

- `app/Repositories/Procurement/Document/Admission/ResumeBudget.php:19`
- `app/Repositories/Procurement/Document/ArtifactGcRepository.php:102,105-106,132,135,147,150,184,208`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:126,138,184,186,193,214,231,245,268`
- `app/Repositories/Procurement/Document/ArtifactRepository.php:29,44,51`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:126,310,332,335`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:65,160`
- `app/Repositories/Procurement/Document/PrepareStorageRepository.php:100`
- `app/Repositories/Procurement/Document/RepresentationRetentionRepository.php:93`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:293`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:49,117,128,155,158,165,176,179,186,189,200-202,212,237,252,263,321-323`
- `app/Services/Procurement/Document/PrepareWorkspace.php:85,230,244,268`

### B5 · `App\Enums\Procurement\Document\AdmissionStopReason`

**Enum** · вхождений 16

`capacity_unknown` ×5, `bytes` ×2, `inodes` ×1, `downloaded` ×1, `prepared` ×1, `slots` ×1, `automatic_disabled` ×1, `paused` ×2, `operator_full` ×1, `awaiting_full` ×1

DiskBudget и запрос состояния → AdmissionSnapshot → ограничение выдачи. `null` разрешает работу. Сохранить приоритет причин. В конструктор и кеш передавать строки, поскольку от `serialize` зависит идентификатор.

- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:50-51,206,211,213,218-225,270`
- `app/Services/Procurement/Document/Admission/AdmissionSnapshot.php:11-43,79-96,98-105`
- `app/Services/Procurement/Document/Admission/DiskBudget.php:36,42-43,56`

### B6 · `App\Enums\Procurement\Document\DocumentHoldClass`

**Enum** · вхождений 9

`active` ×3, `operator` ×3, `awaiting_resume` ×3

Классификация удержания в SQL → раздельные счётчики и лимиты. Строка `operator` здесь обозначает класс удержания.

- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:71-73`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:187-191`

### B7 · `App\Enums\Procurement\Document\BlockDisposition`

**Enum** · вхождений 8

`active` ×5, `gate` ×2, `operator` ×1

Значения реестра `BlockedReason` → классификатор B6. Для неизвестной причины оставить `active`, для `gate` сохранить вычисление ключа рецепта.

- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:63-73,79-82`
- `app/Services/Procurement/Document/Admission/BlockRegistry.php:17,20,25`

### B8 · `App\Dto\Procurement\Document\Storage\StorageDomainIds`

**VO · Условно** · вхождений 14

`durable` ×8, `temporary` ×6

Вместо доступа по ключам к паре UUID дать локальному DTO два типизированных поля ProcessUuid. Входные имена ролей и существующая конфигурация не меняются. Можно оставить локальную пару под проверяемым PHPStan array shape.

- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:704,706,1121-1126,1141,1169-1170,1198`
- `app/Services/Procurement/Document/DownloadPolicy.php:28-32`
- `app/Services/Procurement/Document/PreparePolicy.php:105-108`

<a id="map-c"></a>

## C. Стадии, полосы и управление

### C1 · `App\Enums\Procurement\Process\Core\StageCode`

**Есть enum** · вхождений 286 · `app/Enums/Procurement/Process/Core/StageCode.php`

`listing` ×26, `detail` ×43, `status_refresh` ×21, `download` ×58, `prepare` ×39, `screening` ×43, `extraction` ×38, `publication` ×18

Ключи стадий в расписании, очередях, профилях, запросах work и intent → admission и диагностика. В `REQUIRED_LANES` слева стадия, справа C2. Сохранить восемь стадий, подмножества, порядок и пропуски карт. Поля `step`, `task_purpose`, `phase` и endpoint обрабатываются своими типами. В PipelineStatus заменить две ссылки на AnalysisStep там, где индексом служит стадия.

- `app/Console/Commands/Procurement/PipelineStatus.php:80-84`
- `app/Dto/Platforms/Eis/EisPolicy.php:168,193,234,240-241`
- `app/Dto/Procurement/Acquisition/Control/AcquisitionConfiguration.php:40`
- `app/Repositories/Ops/PipelineReadRepository.php:32`
- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:118,132,196`
- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:30`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:235,247,306,319,565`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:35,859`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:21,419`
- `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:33,117`
- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:138,142`
- `app/Repositories/Procurement/Ai/Execution/ExtractionQueueGroup.php:30`
- `app/Repositories/Procurement/Ai/Execution/WorkFailureSql.php:17`
- `app/Repositories/Procurement/Ai/PublicationRepository.php:111-112`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:194,362,400`
- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:120`
- `app/Repositories/Procurement/BrowseHub/BrowseHubWorkRepository.php:23`
- `app/Repositories/Procurement/BrowseHub/DesktopQueueReadRepository.php:63`
- `app/Repositories/Procurement/Crawler/AdapterDiagnosticRepository.php:44`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php:178`
- `app/Repositories/Procurement/Crawler/DetailSnapshotRepository.php:51`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:266-267,288,298`
- `app/Repositories/Procurement/Crawler/RefreshRepository.php:72,77,82,91,121,126,155`
- `app/Repositories/Procurement/Crawler/StatusFinalizer.php:49,70,84`
- `app/Repositories/Procurement/Document/Admission/DetachedDemand.php:22`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:43,58,60,62`
- `app/Repositories/Procurement/Document/Admission/ResumeBudget.php:20`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:31-32,37,47,77`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:313,359,363,368,370,383,403-404`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:66,76,102`
- `app/Repositories/Procurement/Document/DocumentActionRepository.php:34`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:73,80`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:75,160,162,189-190,195,203-204,216,229,259,261,308,330,334,351,411,439,448,495,499,568,590,606`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php:80`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:156-159,164`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:264`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:169`
- `app/Repositories/Procurement/Estimate/PipelineQueueReadRepository.php:25-29`
- `app/Repositories/Procurement/Process/Diagnostics/AttemptFailureRepository.php:90`
- `app/Repositories/Procurement/Process/Diagnostics/PipelineDiagnosticsRepository.php:90,108,128,157`
- `app/Repositories/Procurement/Process/Diagnostics/WorkChainReadRepository.php:152,245`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:199,203,206`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:100,127,130,137`
- `app/Repositories/Procurement/Process/Projection/RunReadRepository.php:75,89`
- `app/Repositories/Procurement/Process/Work/IntentRepository.php:70,74,87`
- `app/Services/Ops/Checks/PipelineBalance.php:50,52,55,60,69,74-75,79-80,126`
- `app/Services/Ops/Checks/PipelineMeasurements.php:73,77`
- `app/Services/Ops/Checks/Rules.php:94`
- `app/Services/Platforms/Eis/EisDetailSource.php:235,262`
- `app/Services/Platforms/Eis/EisListingSource.php:142,161`
- `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php:234,315,551,611`
- `app/Services/Procurement/Acquisition/Orchestration/AcquisitionProvenance.php:21`
- `app/Services/Procurement/Document/Admission/AdmissionSnapshot.php:50-52`
- `app/Services/Procurement/Network/ProxyPool.php:89-90`
- `app/Services/Procurement/Network/ProxySlotLedger.php:42`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:339-340`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:134-141,146-153`
- `app/Services/Procurement/Process/Execution/SchemaSupportedStages.php:21-28`
- `app/Services/Procurement/Process/Execution/StageQueueMap.php:38-46`
- `app/Services/Procurement/Process/Infrastructure/ProcessPolicy.php:24-33,36-45,49,54,319-323`
- `config/process.php:76-83,91,94-101,154-155`

### C2 · `App\Enums\Procurement\Process\Core\LaneKey`

**Enum** · вхождений 73

`acquisition` ×7, `acquisition.listing` ×2, `acquisition.detail` ×2, `acquisition.status_refresh` ×2, `download` ×24, `prepare` ×18, `analysis` ×7, `analysis.screening` ×3, `analysis.extraction` ×3, `publication` ×5

Десять штатных полос → вычисление родителя, набор обязательных полос, ограничения выдачи и чтение нагрузки. Из `REQUIRED_LANES` брать только значения. Хеш `required-lanes:v1:` считать по тем же строкам после прежней сортировки SORT_STRING. Внешние ключи конфигурации проверять прежним валидатором.

- `app/Console/Commands/Procurement/PipelineStatus.php:80-81,84`
- `app/Dto/Procurement/Process/Authority/LanePolicy.php:11-24`
- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:33`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:50-51,65,223,225,261,270`
- `app/Repositories/Procurement/Estimate/PipelineQueueReadRepository.php:15-20`
- `app/Services/Procurement/Document/Admission/AdmissionSnapshot.php:81,84,88,90,93,100,110`
- `app/Services/Procurement/Document/Admission/DiskBudget.php:56-57,98-99`
- `app/Services/Procurement/Process/Execution/WorkFeeder.php:69-84,90,121-135`
- `app/Services/Procurement/Process/Infrastructure/ProcessPolicy.php:25-32,54,136-154,164-175,218-221,239-240,268-285`
- `config/process.php:51-60`

### C3 · `App\Enums\Procurement\Process\Core\ManagedLane`

**Есть enum** · вхождений 37 · `app/Enums/Procurement/Process/Core/ManagedLane.php`

`download` ×19, `prepare` ×14, `analysis` ×1, `analysis.screening` ×1, `analysis.extraction` ×1, `publication` ×1

Подмножество C2, управляемое настройками → синхронизация и отчёт. Использовать существующие шесть случаев для управляемых лимитов, связывать по `->value`. Добавление acquisition в `ManagedLane::cases()` изменило бы область синхронизации.

- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:50-51,65,223,225,261,270`
- `app/Repositories/Procurement/Estimate/PipelineQueueReadRepository.php:15-20`
- `app/Services/Procurement/Document/Admission/AdmissionSnapshot.php:81,84,88,90,93,100,110`
- `app/Services/Procurement/Document/Admission/DiskBudget.php:56-57,98-99`
- `app/Services/Procurement/Process/Execution/WorkFeeder.php:84,90,133`
- `app/Services/Procurement/Process/Policy/ProcessLaneSettingsSynchronizer.php:39-50,90-92,125-139`

### C4 · `App\Dto\Procurement\Process\Authority\ControlScopeKey`

**VO** · вхождений 92

`system` ×33, `acquisition` ×5, `documents` ×6, `monitoring` ×11, `acquisition:stage:listing` ×3, `acquisition:stage:detail` ×3, `acquisition:stage:status_refresh` ×3, `documents:stage:download` ×2, `documents:stage:prepare` ×0, `documents:stage:screening` ×2, `documents:stage:extraction` ×2, `documents:stage:publication` ×1, `acquisition:platform:` ×7, `documents:platform:` ×2, `provider:` ×7, `provider:openai` ×1, `provider:agenthub` ×2, `provider:telegram` ×1, `cohort:manual` ×1

Фабрики поверх `App\Enums\Procurement\Process\Governance\ScopeKind` и `StageCode`. Ровно три acquisition и пять documents стадий, плюс `monitoring` с родителем `system` и видом `stage`. Шаблоны `<purpose>:platform:<code>`, `<purpose>:cohort:manual`, `provider:<key>`. Сохранить исторический поиск по числовому platformId, шаблоны LIKE, порядок блокировок COLLATE "C" и условие полного набора предков. Не применять к `scope_key` бюджета, парсинга или инцидента. Публичный ввод проверять по материализованным строкам. Включить в проверку `acquisition:cohort:manual`, `documents:cohort:manual`, `acquisition:platform:eis`, `documents:platform:eis` и `provider:gemini`. Код источника и ключ target с тем же префиксом отделять от scope. Вид области уже типизирован. Его значения — `system`, `acquisition`, `documents`, `platform`, `provider`, `cohort`, `stage` из `app/Enums/Procurement/Process/Governance/ScopeKind.php`.

- `app/Console/Commands/Process/PlatformReadinessCommand.php:92`
- `app/Console/Commands/Process/ProcessControlCommand.php:39-45,69-70`
- `app/Dto/Procurement/Process/Authority/ControlSnapshot.php:13-15`
- `app/Dto/Procurement/Process/Authority/ScopeDefinition.php:16-23`
- `app/Repositories/Procurement/Ai/Execution/AnalysisIncidentReadRepository.php:35-37`
- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:104,108-110,116-117,119-121`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:21`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:170`
- `app/Repositories/Procurement/Network/AdapterHealthRepository.php:175,229,249`
- `app/Repositories/Procurement/Network/OutboundOperationRepository.php:38,58-61,166-175`
- `app/Repositories/Procurement/Network/OwnerFenceRepository.php:16`
- `app/Repositories/Procurement/Network/SourceCatalogSqlHelper.php:150`
- `app/Repositories/Procurement/Process/Authority/AuthorityRepository.php:137-143,248-256,270,288,366-374`
- `app/Repositories/Procurement/Process/Authority/ControlRepository.php:43-68,80-83,97,114-124,166-188`
- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:43,124,150`
- `app/Repositories/Procurement/Process/Diagnostics/PipelineDiagnosticsRepository.php:172-174`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:78-81`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:82-87,187,222-227,231`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:302-305,374,420-421,440-446`
- `app/Repositories/Procurement/Process/Support/SubjectRowLoader.php:56-58,69-79,183-203,210-218`
- `app/Services/Ops/Checks/PipelineMeasurements.php:77`
- `app/Services/Platforms/Eis/Filters/Okpd2NodeSynchronizer.php:325`
- `app/Services/Procurement/Acquisition/Diagnostics/AcquisitionDiagnostic.php:75`
- `app/Services/Procurement/Acquisition/Diagnostics/AcquisitionValidation.php:80`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:294,830`
- `app/Services/Procurement/Discovery/Execution/Admission.php:36`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:223,232,407,421`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:220`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:159`
- `app/Services/Procurement/Extraction/Provider/ProcessLlmIncidentGateway.php:48,93-97,108-115,135-137,144-151`
- `app/Services/Procurement/Health/PlatformCertificateCheck.php:244`
- `app/Services/Procurement/Network/NetworkOwnerFence.php:47,108-110`
- `app/Services/Procurement/Network/NetworkProbeReconcileCategory.php:34,51`
- `app/Services/Procurement/Network/ProxySlotLedger.php:42-52`
- `app/Services/Procurement/Network/SourceCatalogSync.php:84-86,197-201`
- `app/Services/Procurement/Network/StandaloneOutboundRunner.php:43,58`
- `app/Services/Procurement/Platform/ExecutorPlatformOutbound.php:73`
- `app/Services/Procurement/Process/Diagnostics/ProcessOperatorCommands.php:44-51,111-114`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:132,173`
- `app/Services/Procurement/Process/Execution/ProcessAuthoritySync.php:42`
- `app/Services/Procurement/Process/Execution/WorkFeeder.php:349,375`
- `app/Services/Procurement/Process/Infrastructure/ProcessPolicy.php:184-205,251-259`
- `app/Services/Procurement/Proxyma/Caller/OpenAiCostsOutbound.php:89`
- `app/Services/Procurement/Proxyma/Caller/TelegramOutbound.php:44`

### C5 · `App\Dto\Procurement\Process\Authority\CohortKey`

**Есть класс** · вхождений 32 · `app/Dto/Procurement/Process/Authority/CohortKey.php`

`manual` ×15, `platform:` ×17

Расширить существующий валидатор фабрикой `platform:<code>`. Применять `MANUAL` к когорте. Сохранить отдельные ограничения `CohortKey::assert` и более узкий шаблон `MetricCatalog::platformOf`.

- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:467,632`
- `app/Dto/Procurement/Process/Authority/CohortKey.php:13-29`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:268`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:654`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:163,178,184,209`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:29`
- `app/Repositories/Procurement/Process/Projection/RunReadRepository.php:30`
- `app/Repositories/Procurement/Process/Work/AdmissionRepository.php:252,270`
- `app/Services/Procurement/Acquisition/Orchestration/AcquisitionScheduler.php:142`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:373`
- `app/Services/Procurement/Extraction/Orchestration/LaunchCandidateAnalysisAction.php:172`
- `app/Services/Procurement/Network/ProxySlotLedger.php:52`
- `app/Services/Procurement/Process/Execution/ExecutionCorrelation.php:47-48`
- `app/Services/Procurement/Process/Infrastructure/ProcessPolicy.php:186-202`
- `app/Services/Procurement/Process/Projection/MetricCatalog.php:51,63-70`

### C6 · `App\Enums\Procurement\Process\Governance\ControlMode`

**Есть enum** · вхождений 13 · `app/Enums/Procurement/Process/Governance/ControlMode.php`

`enabled` ×2, `paused` ×11

Значение `desired_mode` → барьер выдачи и чтение пауз. Сохранить версии, аудит и состав причины `manual_` + mode. Для `reason_code` использовать C8.

- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:101`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:21`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:169`
- `app/Repositories/Procurement/Process/Authority/ControlRepository.php:83,136-156`
- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:124`
- `app/Repositories/Procurement/Process/Diagnostics/PipelineDiagnosticsRepository.php:170`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:76,137,184`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:190`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:372`
- `app/Services/Procurement/Discovery/Execution/Admission.php:37`
- `app/Services/Procurement/Network/NetworkOwnerFence.php:127`
- `app/Services/Procurement/Network/ProxySlotLedger.php:50`

### C7 · `App\Enums\Procurement\Process\Governance\HandlerEligibility`

**Есть enum** · вхождений 8 · `app/Enums/Procurement/Process/Governance/HandlerEligibility.php`

`healthy` ×3, `held` ×5

Запись hold → проверка запуска и чтение активных hold. Не смешивать с состоянием адаптера или здоровьем демона.

- `app/Repositories/Procurement/Process/Authority/HandlerAuthorityRepository.php:72,108`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:69,143`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:403`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:604,620-621`

### C8 · `App\Enums\Procurement\Process\Outcomes\BlockedReason`

**Есть enum** · вхождений 30 · `app/Enums/Procurement/Process/Outcomes/BlockedReason.php`

`deferral_limit` ×0, `paused` ×7, `handler_hold` ×1, `handler_not_activated` ×2, `provider_result_unknown` ×13, `handler_fault_limit` ×1, `document_quality` ×1, `converter_policy_incompatible` ×0, `preparation_recipe_mismatch` ×1, `policy_review` ×3, `pdf_extraction_route_unavailable` ×0, `invalid_recipe_configuration` ×1, `ai_response_invalid` ×0, `model_refusal` ×0, `model_response_incomplete` ×0, `unsupported_provider_outcome` ×0, `extraction_incomplete` ×0, `semantic_review_required` ×0, `chunk_conflict` ×0

Уже есть `BlockedReason` с окончанием ed. Использовать для причин блокировки Process, включая SQL. Сохранять разницу между `handler_hold` и `handler_fault_limit`. Внешние ошибки проходят через F1 и F2.

- `app/Repositories/Procurement/Ai/Execution/AnalysisWorkRepository.php:103`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:65`
- `app/Repositories/Procurement/Document/ArtifactGcRepository.php:189`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:92`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:465`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:195`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:40,49,108,118`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:81,99,218`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:507,633`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:90,496`
- `app/Services/Procurement/Acquisition/Diagnostics/BlockedBrowserUploads.php:22`
- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:104,146`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:86,191,240,242`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessWake.php:168`
- `app/Services/Procurement/Extraction/Provider/AgentHubProcessWake.php:82`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:95-98,150-156,205-220`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:554`

### C9 · `App\Enums\Procurement\Process\Outcomes\DeferralReason`

**Есть enum** · вхождений 24 · `app/Enums/Procurement/Process/Outcomes/DeferralReason.php`

`proxy_wait` ×4, `no_route` ×1, `target_cooldown` ×0, `rate_limit` ×1, `capacity_wait` ×2, `status_refresh_budget` ×1, `attempts_exhausted` ×0, `dependency_unavailable` ×0, `item_retry` ×0, `storage_unavailable` ×2, `converter_unavailable` ×0, `provider_unavailable` ×1, `provider_upload_unavailable` ×0, `provider_budget` ×0, `waiting_remote_job` ×7, `waiting_reference` ×1, `lease_recovery` ×3, `slice_exhausted` ×1, `handler_fault` ×0

Причина отсрочки → фильтры SQL, восстановление и пояснения. Сохранить дедлайн и отделить `capacity_wait` в admission/transition от результата обращения к провайдеру. `MissingParts` и имя счётчика не становятся причиной автоматически.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:1001`
- `app/Repositories/Procurement/Ai/Execution/AnalysisWorkRepository.php:67,91`
- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:81`
- `app/Repositories/Procurement/BrowseHub/BrowseHubWorkRepository.php:114`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:330`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:109-111`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:219-220,249`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:291`
- `app/Repositories/Procurement/Proxy/ProxyPoolRepository.php:36`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:128,131`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:58-64,137-147,186-199`
- `app/Services/Procurement/Network/ProxySlotLedger.php:47`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:158-162`

### C10 · `App\Enums\Procurement\Process\Governance\ControlAction`

**Enum** · вхождений 25

`pause` ×2, `resume` ×2, `cancel-work` ×2, `cancel-run` ×2, `retry-fault` ×2, `retry-quarantine` ×4, `retry-failed-item` ×3, `release-reviewed-listing` ×2, `release-reviewed-work` ×2, `ack-incident` ×2, `release-handler-hold` ×2

Список CLI → проверка и dispatch. Сохранить все 11 действий, обе ветки retry, `--expected`, `--command-id`, сообщения и коды возврата. `--reason` остаётся текстом.

- `app/Console/Commands/Process/ProcessControlCommand.php:27-30,39-46,67-78`
- `app/Console/Commands/Process/ProcessQuarantineCommand.php:31`

### C11 · `App\Enums\Procurement\Process\Governance\OperatorCommandStatus`

**Есть enum** · вхождений 1 · `app/Enums/Procurement/Process/Governance/OperatorCommandStatus.php`

`applied` ×0, `unchanged` ×0, `duplicate` ×0, `version_conflict` ×1, `not_found` ×0, `terminal` ×0, `not_eligible` ×0, `provider_unresolved` ×0, `snapshot_changed` ×0

Результат команды → подсказка при конфликте. Сравнить case напрямую. Сохранить проверку отсутствия `controlVersion`.

- `app/Console/Commands/Process/ProcessControlCommand.php:96-108`

<a id="map-d"></a>

## D. Площадки, транспорт, BrowseHub и Proxyma

### D1 · `App\Dto\Procurement\Platform\Identity\PlatformCode`

**Есть класс** · вхождений 26 · `app/Dto/Procurement/Platform/Identity/PlatformCode.php`

`eis` ×26

Фабрика или именованная константа известного кода в существующем VO → каталог, фильтры, идентичность источника и параметры адаптера. Реестр открыт. Сохранить регистр и шаблон VO, не сужать имена профилей, namespace BrowseHub, поля сторонних DTO и CLI. В config сохранить строку после кеширования. Предлагается именованная фабрика для eis в существующем типе, с отдельной проверкой соответствия адаптера каталогу.

- `app/Dto/Procurement/Platform/Identity/PlatformCode.php:9-16`
- `app/Repositories/Health/ReleaseStateRepository.php:22`
- `app/Repositories/Platforms/Eis/EisCatalogRepository.php:19,27`
- `app/Services/Platforms/Eis/Card/EisXmlNoticeParser.php:331`
- `app/Services/Platforms/Eis/Card/PartiesParser.php:233-235,248,267`
- `app/Services/Platforms/Eis/Csv/EisSummaryParser.php:92`
- `app/Services/Platforms/Eis/Documents/PlatformChallengeProfileProvider.php:27-28,31`
- `app/Services/Platforms/Eis/EisDefinition.php:54,81,88`
- `app/Services/Platforms/Eis/EisDetailSource.php:92,247`
- `app/Services/Platforms/Eis/EisListingSource.php:151`
- `app/Services/Platforms/Eis/Filters/Okpd2NodeSynchronizer.php:41`
- `app/Services/Platforms/Eis/Listing/EisProfilePreparer.php:42`
- `app/Services/Platforms/Eis/Listing/EisRssListingParser.php:136`
- `config/documents.php:45`
- `config/platforms.php:41`
- `config/process.php:13,41`

### D2 · `App\Enums\Platforms\Eis\EisRegistryCode`

**Enum · Условно** · вхождений 10

`fz44` ×10

Определение реестра → выбор профиля и фильтры ЕИС. Можно оставить именованным значением у адаптера, без общей схемы всех реестров.

- `app/Repositories/Health/ReleaseStateRepository.php:24`
- `app/Repositories/Platforms/Eis/EisCatalogRepository.php:18`
- `app/Services/Platforms/Eis/EisDefaultParsingRules.php:128`
- `app/Services/Platforms/Eis/EisDefinition.php:90`
- `app/Services/Platforms/Eis/EisDetailSource.php:92`
- `app/Services/Platforms/Eis/EisListingSource.php:94,104,400`
- `app/Services/Platforms/Eis/Listing/EisProfilePreparer.php:42`

### D3 · `App\Dto\Procurement\Platform\Identity\SourceIdentifierType`

**Есть класс** · вхождений 4 · `app/Dto/Procurement/Platform/Identity/SourceIdentifierType.php`

`registry:44fz` ×4

Идентичность источника из определения → парсеры и проверка карточки. Хранить конкретное значение в адаптере. Не подменять код реестра из D2.

- `app/Dto/Procurement/Platform/Identity/SourceIdentifierType.php:9-15`
- `app/Services/Platforms/Eis/Csv/EisSummaryParser.php:92`
- `app/Services/Platforms/Eis/EisDefinition.php:90`
- `app/Services/Platforms/Eis/EisDetailSource.php:93`
- `app/Services/Platforms/Eis/Listing/EisRssListingParser.php:137`

### D4 · `App\Enums\Procurement\Platform\SourceTransport`

**Enum** · вхождений 12

`http` ×6, `desktop_browser` ×6

Выбор транспорта listing/detail → источники и учёт слотов. Значение по умолчанию в обоих случаях `http`. Общий ProxyPool читает эту же настройку, разместить тип в нейтральном пространстве платформ. Исключить схемы URL и ключи HTTP-клиента.

- `app/Dto/Platforms/Eis/EisPolicy.php:48,58,180-184,218-222`
- `app/Services/Platforms/Eis/EisDetailSource.php:175,228`
- `app/Services/Platforms/Eis/EisListingSource.php:131`
- `app/Services/Procurement/Network/ProxyPool.php:88-94`
- `config/platforms/eis.php:66,68`

### D5 · `App\Enums\Platforms\Eis\ListingSourceMode`

**Enum** · вхождений 9

`csv` ×3, `rss` ×6

Настройка → выбор запроса и подготовка профиля. `SourceMethod` не содержит `rss`.

- `app/Dto/Platforms/Eis/EisPolicy.php:70,263-267`
- `app/Services/Platforms/Eis/EisListingSource.php:107,137,202,254`
- `app/Services/Platforms/Eis/Listing/EisProfilePreparer.php:122`
- `config/platforms/eis.php:70`

### D6 · `App\Enums\Platforms\Eis\DetailSourceMode`

**Enum** · вхождений 13

`html` ×3, `xml_with_html_fallback` ×5, `xml` ×5

Настройка → ветви загрузки и возврат к HTML для отдельных вкладок. Сохранить политику повторов и последовательность частей.

- `app/Dto/Platforms/Eis/EisPolicy.php:72,269-273`
- `app/Services/Platforms/Eis/EisDetailSource.php:173-174,628,630,647,656,664`
- `config/platforms/eis.php:72`

### D7 · `App\Enums\Procurement\Document\DownloadTransportMode`

**Enum** · вхождений 6

`http_then_browser_fallback` ×5, `http_only` ×0, `browser_only` ×1

Правило settings → загрузка. `http_only` проходит по ветке без явного сравнения. Проверять значение на прежней границе. Конфигурация обработчика при недоступности настроек остаётся `http_then_browser_fallback`.

- `app/Services/Procurement/Document/DownloadHandler.php:112,116,505,534,568,1631,1641`
- `app/Settings/DocumentAcquisitionSettings.php:9,56`

### D8 · `App\Enums\Platforms\Eis\EndpointKey`

**Enum** · вхождений 25

`listing` ×7, `card` ×9, `document` ×5, `diagnostic` ×4

Каталог → lookup endpoint и объявление возможностей. В D14 `card` сопоставляется `detail`, `document` сопоставляется `download`. Оставить динамическую строку для общего каталога.

- `app/Dto/Platforms/Eis/EisPolicy.php:140`
- `app/Services/Platforms/Eis/Card/DocumentsParser.php:240`
- `app/Services/Platforms/Eis/EisDefinition.php:46-47,66,77,92-95,98`
- `app/Services/Platforms/Eis/EisDetailSource.php:109,390,591`
- `app/Services/Platforms/Eis/EisListingSource.php:106,259,328`
- `config/platforms/eis.php:14,95,114,133`

### D9 · `App\Enums\Procurement\Platform\CardTab`

**Enum** · вхождений 59

`common-info` ×19, `documents` ×20, `event-journal` ×12, `supplier-results` ×8

Канонические вкладки → маршрутизация и разбор частей. Оставить входные алиасы `common_info`, `event_journal`, `journal`, `supplier_results` и отсутствие URL у отдельных процедур. Ключи массива ответа и имена `SnapshotPart` не менять.

- `app/Dto/Platforms/Eis/EisCardRoutes.php:18-19`
- `app/Services/Platforms/Eis/Card/EisCardCatalog.php:52-53,68,74`
- `app/Services/Platforms/Eis/EisDetailSource.php:74,160,172,209-210,371-372,431-433,445,452,656,664,674`
- `app/Services/Procurement/Parsing/Engine/UniversalCardUrlRouter.php:20-23,61,64,67,70`
- `app/Services/Procurement/Parsing/Healing/CandidateDiscovery.php:53-55`
- `app/Services/Procurement/Parsing/Healing/ParsingRuleDryRunVerifier.php:377-379,403,407,411`
- `app/Services/Procurement/Platform/Contracts/DocumentRefererResolver.php:14`

### D10 · `App\Enums\Platforms\Eis\ProcedureRouteCode`

**Enum · Условно** · вхождений 21

`ea20` ×4, `zk20` ×4, `ok20` ×4, `ezt20` ×3, `ea615` ×3, `po615` ×3

Таблица меток и сопоставление `App\Enums\Platforms\Eis\EisProcedureType` → выбор URL. Сохранить много-к-одному и резервную ссылку поиска. Допустимо локализовать в каталоге.

- `app/Services/Platforms/Eis/Card/EisCardCatalog.php:23,25-26,29-30,33-34,36-37,57,63,83,86,88-91`

### D11 · `App\Enums\Procurement\BrowseHub\TaskKind`

**Enum** · вхождений 58

`document` ×9, `listing_csv` ×19, `detail_part` ×15, `agelto:document` ×5, `agelto:listing_csv` ×3, `agelto:detail_part` ×3, `agelto:` ×4

Первые три строки — случаи `prc_browsehub_task_links.task_kind`. Из них метод `consumerKey()` строит три следующих значения, используя последний префикс. Текущие константы `KIND_*` можно сохранить как скалярные алиасы. Внешний `BrowseHub` принимает строки. Не подменять `OperationKind`, `TransferMode` или baseline JSON.

- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:36,78,86,106,114,119`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskReadRepository.php:77,95,107,116,142,160,173,179-183,188-192,197,215,226,236`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskRepository.php:61-69,171,191,216,254`
- `app/Repositories/Procurement/BrowseHub/BrowseHubWorkRepository.php:22,25,36-38,53`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:187,203`
- `app/Services/Platforms/Eis/EisDetailSource.php:179,254`
- `app/Services/Procurement/Acquisition/Diagnostics/BlockedBrowserUploads.php:26`
- `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php:67-81,195-202,228,257,310,548,574-579,604-611`
- `app/Services/Procurement/Acquisition/Orchestration/AcquisitionPlatformOutbound.php:86-88,106-108,119-125`
- `app/Services/Procurement/BrowseHub/AgeltoBlobArtifactStorage.php:164,172,190,241-242,249`
- `app/Services/Procurement/BrowseHub/AgeltoBrowseHubTasks.php:28-32,69,97-107,114-121,167-171,176-180,185-189,254,274,293-295,307-309,327,344`
- `app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php:77`
- `app/Services/Procurement/Platform/Contracts/DesktopListingTransport.php:32-39`
- `app/Services/Procurement/Process/Diagnostics/DesktopQueueInspector.php:44`

### D12 · `App\Enums\Procurement\BrowseHub\ExpectedFormat`

**Enum** · вхождений 27

`csv` ×6, `rss` ×7, `html` ×7, `xml` ×7

Формат ожидаемой загрузки → чтение контекста, MIME и расширение. При отсутствии или неизвестном значении оставить эвристику по виду задания и имени. Не менять ранее записанный JSON.

- `app/Services/Platforms/Eis/EisDetailSource.php:234,256`
- `app/Services/Platforms/Eis/EisListingSource.php:138-139,158`
- `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php:78,231,257-258,313,462-464,521-523,574-599`
- `app/Services/Procurement/Acquisition/Orchestration/AcquisitionPlatformOutbound.php:88,108`
- `app/Services/Procurement/Platform/Contracts/DesktopListingTransport.php:34`

### D13 · `BrowseHub\Domain\Enums\TaskStatus`

**Есть enum** · вхождений 114 · `vendor/axiomasoft/browsehub-core/src/Domain/Enums/TaskStatus.php`

`pending` ×26, `leased` ×23, `uploaded` ×35, `consumed` ×10, `failed` ×20

Использовать enum пакета для состояний задач → lease, приём файла, чтение нагрузки. Одинаково названные ключи агрегатов и алиасы SQL сохранять строковыми.

- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:35,48,87`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskReadRepository.php:54,77-78,96,108,130,136,138,154,156,169,209,224,234`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskRepository.php:82,84,106,115,141,162,169,189,211,236,250,282,316,324`
- `app/Repositories/Procurement/BrowseHub/BrowseHubWorkRepository.php:24,49`
- `app/Repositories/Procurement/BrowseHub/DesktopQueueReadRepository.php:20-27,29,32`
- `app/Repositories/Procurement/Document/ArtifactGcRepository.php:232,236`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:177-178`
- `app/Repositories/Procurement/Proxy/ProxyPoolRepository.php:30`
- `app/Services/Procurement/Acquisition/Diagnostics/BlockedBrowserUploads.php:27`
- `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php:86,93,110,160,166`
- `app/Services/Procurement/Document/DownloadHandler.php:608,650,654,668,672,690`
- `app/Services/Procurement/Network/ProxySlotLedger.php:29-30`
- `app/Services/Procurement/Process/Diagnostics/DesktopQueueInspector.php:70-72,74,95-99,108-110,112,142,146,159-163`

### D14 · `App\Enums\Procurement\Network\SourceCapability`

**Enum** · вхождений 61

`listing` ×11, `detail` ×11, `download` ×8, `reference_sync` ×4, `diagnostic` ×6, `provider` ×17, `notification` ×4

Встроенные возможности → каталог целей, диагностика и политика отправки. Проверять только известное сопоставление, оставить открытый `SourceTargetDefinition` и прежний отказ на неподдерживаемую возможность. `TrafficClass` различает виды listing и не заменяет capability.

- `app/Dto/Procurement/Network/AdapterValidation/AdapterContractRef.php:15-17,29-30`
- `app/Dto/Procurement/Platform/Definition/SourceTargetDefinition.php:33-40`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:180`
- `app/Repositories/Procurement/Health/PlatformHealthReadRepository.php:28,41,54`
- `app/Repositories/Procurement/Network/SourceCatalogRepository.php:113`
- `app/Repositories/Procurement/Proxy/TargetMappingRepository.php:66`
- `app/Services/Platforms/Eis/EisDefinition.php:46-47,53,60,66,77`
- `app/Services/Platforms/Eis/Filters/Okpd2NodeSynchronizer.php:323`
- `app/Services/Procurement/Acquisition/Diagnostics/AdapterDiagnosticRunner.php:66,78,112,114`
- `app/Services/Procurement/Document/CatalogDocumentAccess.php:72`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:206`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:191`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:136,281,368`
- `app/Services/Procurement/Health/PlatformCertificateCheck.php:240`
- `app/Services/Procurement/Network/SourceCatalogSync.php:112,168`
- `app/Services/Procurement/Platform/PlatformBootValidator.php:50-51,67-68`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:129,139,150,154,161`
- `app/Services/Procurement/Proxyma/Caller/CallerPolicyContext.php:28-36`
- `app/Services/Procurement/Proxyma/Caller/OpenAiCostsOutbound.php:55`
- `app/Services/Procurement/Proxyma/Catalog/SourceTargetProxymaSynchronizer.php:244,248`
- `app/Services/Procurement/Proxyma/Catalog/TargetCatalogAdapter.php:30`
- `app/Services/Procurement/Proxyma/Panel/SettingsSections.php:47-50`

### D15 · `App\Enums\Procurement\Network\AdapterHealthState`

**Enum** · вхождений 23

`validating` ×6, `healthy` ×4, `suspect` ×5, `held` ×8

Переходы здоровья адаптера → правила canary, удержание и допуск. Не менять epoch и логику сброса. `HandlerEligibility` содержит лишь часть этих значений.

- `app/Repositories/Procurement/Network/AdapterHealthRepository.php:56,87,109,165-166,234,259`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:150-151,347,404,412`
- `app/Services/Procurement/Acquisition/Diagnostics/AcquisitionValidation.php:64,73,93`
- `app/Services/Procurement/Network/StandaloneOutboundClient.php:80,94`

### D16 · `App\Enums\Procurement\Document\DesktopTaskError`

**Есть enum** · вхождений 27 · `app/Enums/Procurement/Document/DesktopTaskError.php`

`max_bytes_exceeded` ×2, `payload_too_large` ×1, `owner_terminal` ×9, `superseded_reading` ×8, `antibot_or_html_payload` ×3, `challenge_or_html_payload` ×1, `upstream_error_page` ×1, `upstream_empty_body` ×1, `invalid_csv_payload` ×1

Коды причины неуспеха задачи → фильтры повторов и классификация. Пакетные коды с префиксом `browsehub.` и неизвестные ответы сохранять дословно. Текст сообщения не типизировать. Перечислены только совпадения для замены. Сохранить все исторические случаи в объявлении.

- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskReadRepository.php:137,155,168,210,225,235`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskRepository.php:334`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:178`
- `app/Services/Procurement/Acquisition/Listing/DesktopBrowserListingTransport.php:169,446,472,503`
- `app/Services/Procurement/BrowseHub/AgeltoBlobArtifactStorage.php:88,95,118`
- `app/Services/Procurement/BrowseHub/AgeltoPayloadValidator.php:73,79`
- `app/Services/Procurement/BrowseHub/AgeltoProcessCoreTaskObserver.php:80`
- `app/Services/Procurement/Document/DownloadHandler.php:812,1426`

### D17 · `App\Enums\Procurement\Network\OutboundOperationState`

**Enum** · вхождений 16

`open` ×14, `closed` ×1, `expired` ×1

Создание и закрытие операции → контроль lease и уборка. Отличать от одноимённых состояний circuit breaker, инцидента и резерва.

- `app/Repositories/Procurement/Document/ArtifactGcRepository.php:219`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:241,244,338`
- `app/Repositories/Procurement/Network/AdapterHealthRepository.php:213`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:46,75,104,297`
- `app/Repositories/Procurement/Network/OutboundOperationRepository.php:66,98,121-122,141-142`
- `app/Services/Procurement/Network/NetworkOwnerFence.php:121`

### D18 · `Proxyma\Domain\Health\CircuitState`

**Есть enum** · вхождений 29 · `vendor/axiomasoft/proxyma-core/src/Domain/Health/CircuitState.php`

`unknown` ×3, `closed` ×7, `open` ×12, `half_open` ×7

Состояния Proxyma → расчёт cooldown. Применить package enum только в запросах состояния circuit breaker.

- `app/Repositories/Procurement/Proxy/CallerEvidenceRepository.php:28,33,37,39,51`
- `app/Repositories/Procurement/Proxy/OutboundAttemptRepository.php:29-30,39-40,52-53,65-66`
- `app/Repositories/Procurement/Proxy/ProbeHealthRepository.php:19,22-23,25,62,66-67,69`
- `app/Repositories/Procurement/Proxy/ProxyDiagnosticsRepository.php:45`

### D19 · `App\Enums\Procurement\Network\OutboundCallerCode`

**Enum** · вхождений 39

`reference.sync` ×2, `network.probe` ×3, `acquisition.diagnostic` ×1, `acquisition.contract_canary` ×1, `notification.telegram` ×2, `llm.agenthub.catalog` ×1, `llm.agenthub.job` ×1, `llm.agenthub.webhooks` ×4, `llm.openai.costs` ×2, `eval.standalone` ×2, `eval.agenthub.read` ×2, `eval.agenthub.upload` ×2, `llm.direct_batch.upload` ×3, `llm.direct_batch.poll` ×3, `llm.direct_batch.download` ×3, `llm.direct_batch.reconcile` ×3, `llm.direct_batch.submit` ×1, `platform.readiness` ×2, `platform.certificate_crl` ×1

Встроенные callerCode → проверка владельца и разрешённой операции. Коды `llm.agenthub.catalog` и `llm.agenthub.job` собираются из `llm.` и базового профиля. Оставить произвольные допустимые коды общего API. Не расширять допуск submit в соседних ветках. Для platform.certificate_crl есть только общий диспетчер. Не добавлять специальное правило.

- `app/Console/Commands/Process/PlatformReadinessCommand.php:88`
- `app/Repositories/Procurement/Network/OutboundOperationRepository.php:49-51`
- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:146`
- `app/Services/Platforms/Eis/Filters/Okpd2NodeSynchronizer.php:322`
- `app/Services/Procurement/Acquisition/Diagnostics/AcquisitionDiagnostic.php:74`
- `app/Services/Procurement/Acquisition/Diagnostics/AcquisitionValidation.php:83`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:292,498,801`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:470,958,1158`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:230`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:72-74,133,177`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:92,99,117-123,158`
- `app/Services/Procurement/Health/PlatformCertificateCheck.php:237`
- `app/Services/Procurement/Network/NetworkProbeReconcileCategory.php:47`
- `app/Services/Procurement/Network/StandaloneOutboundClient.php:154`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:129-180,466-509`
- `app/Services/Procurement/Proxyma/Caller/OpenAiCostsOutbound.php:87,153`
- `app/Services/Procurement/Proxyma/Caller/TelegramOutbound.php:44`

### D20 · `App\Enums\Procurement\Network\RequestProfileCode`

**Enum** · вхождений 28

`provider.analysis` ×2, `provider.response` ×2, `provider.batch` ×3, `network.probe` ×6, `agenthub.job` ×5, `agenthub.catalog` ×9, `notification.telegram` ×1

Профили каталога → точное разрешение запроса. Для AgentHub это базовые имена. Сохранить при различающихся таймаутах суффикс `.c_` + первые 12 hex SHA-256 идентификатора. Пользовательские профили остаются строковыми. Профиль `eis.reference` в `app/Services/Platforms/Eis/EisDefinition.php:61` объявлен только в адаптере, исключить из общего enum.

- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1457`
- `app/Dto/Procurement/Ai/Execution/AnalysisProviderConnection.php:32`
- `app/Dto/Procurement/Platform/Definition/SourceTargetDefinition.php:43-55,95`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:79`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:48`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:71,87,92,99,117,121-123,138,195,200,222-223,231,235,258-259,287,294-301,319-349`
- `app/Services/Procurement/Network/NetworkProbeReconcileCategory.php:48`
- `app/Services/Procurement/Network/SourceCatalogSync.php:113,162-163,166`
- `app/Services/Procurement/Network/StandaloneOutboundClient.php:245`
- `app/Services/Procurement/Proxyma/Caller/OpenAiCostsOutbound.php:153`

### D21 · `App\Enums\Procurement\Proxy\ProxyPanel`

**Enum** · вхождений 14

`agelto.acquisition` ×5, `agelto.document` ×2, `agelto.reference` ×2, `agelto.provider` ×4, `agelto.notification` ×1

Сборка `agelto.` + имя в реестре → выбор панели для вызова и профиля. Сохранить идентичность политики Proxyma.

- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:198`
- `app/Services/Procurement/Proxyma/Caller/CallerPolicyContext.php:29-35,42`
- `app/Services/Procurement/Proxyma/Panel/PanelProvider.php:24-32`
- `app/Services/Procurement/Proxyma/Panel/SettingsSections.php:47-50`
- `app/Services/Procurement/Proxyma/Transport/ProviderNetwork.php:91`

### D22 · `App\Enums\Procurement\Proxy\ProxySlot`

**Enum** · вхождений 37

`listing` ×5, `detail` ×5, `status_refresh` ×4, `diagnostic` ×4, `direct_health` ×2, `download` ×5, `reference` ×4, `llm` ×4, `notification` ×4

Регистрация слотов по панелям → `CallerPolicyContext` и чтение настроек. Сохранить особый `direct_health`, а также переход detail → status_refresh по `TrafficClass`.

- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:198`
- `app/Services/Procurement/Proxyma/Caller/CallerPolicyContext.php:29-35,46,48`
- `app/Services/Procurement/Proxyma/Panel/PanelProvider.php:26`
- `app/Services/Procurement/Proxyma/Panel/SettingsSections.php:47-50`
- `app/Services/Procurement/Proxyma/Transport/ProviderNetwork.php:91`

### D23 · `App\Enums\Procurement\Proxy\ProxySubjectType`

**Enum** · вхождений 23

`crawler` ×3, `procurement` ×2, `registry` ×3, `platform` ×7, `provider` ×5, `system` ×3

Регистрация subject → построение цепочки и разрешение привязки. Строковые идентификаторы сущностей и ключ `network` остаются прежними.

- `app/Services/Procurement/Proxyma/Caller/CallerPolicyContext.php:35,41,43,55,57,61`
- `app/Services/Procurement/Proxyma/Catalog/BindingAdapter.php:51,54,57,60,63,73-74`
- `app/Services/Procurement/Proxyma/Panel/PanelProvider.php:25`
- `app/Services/Procurement/Proxyma/Panel/SettingsSections.php:39`
- `app/Services/Procurement/Proxyma/Transport/ProviderNetwork.php:90`

### D24 · `App\Dto\Procurement\Platform\Definition\CanonicalOrigin`

**Есть класс** · вхождений 8 · `app/Dto/Procurement/Platform/Definition/CanonicalOrigin.php`

`origin:` ×3, `probe:` ×1, `route-origin:` ×2, `egress-origin:` ×2

Существующие фабрики ключей бюджета → распознавание в guard и CLI. Сохранить `origin:v1:`, hex, разделители и распознавание старых URL. Не смешивать с ControlScopeKey.

- `app/Console/Commands/Ops/OpsBudgetCommand.php:75-84,145-153`
- `app/Dto/Procurement/Platform/Definition/CanonicalOrigin.php:53-82`
- `app/Services/Procurement/Proxyma/Budget/ProxymaBudgetGuard.php:70-97,116-117`
- `app/Services/Procurement/Proxyma/Catalog/SourceTargetProxymaSynchronizer.php:249-276`

### D25 · `App\Enums\Procurement\Network\CallerOwnerType`

**Enum** · вхождений 9

`process_attempt` ×5, `outbound_operation` ×4

Преобразование lease → проверка owner_type в SQL Proxyma и при сохранении. У `AdapterValidationOwnerKind` первый случай имеет значение `work_attempt`, сохранить явное соответствие.

- `app/Repositories/Procurement/Document/DownloadStorageRepository.php:90`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:165,180,195`
- `app/Repositories/Procurement/Proxy/CallerEvidenceRepository.php:85`
- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:44`
- `app/Services/Procurement/Proxyma/Catalog/ProcessOwnerAuthority.php:74`

### D26 · `App\Enums\Procurement\Network\AdapterVerdict`

**Есть enum** · вхождений 12 · `app/Enums/Procurement/Network/AdapterVerdict.php`

`accepted` ×4, `partial` ×0, `contract_failure` ×7, `handler_fault` ×1

Запись наблюдения → сигнал ошибки контракта, доля ошибок и canary. Фильтровать details.verdict. Код handler_fault здесь относится к адаптеру.

- `app/Repositories/Procurement/Health/PlatformHealthReadRepository.php:37-38,49-51`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:58,63,239-249,271,326`

### D27 · `App\Enums\Procurement\Network\AdapterObservationKind`

**Enum** · вхождений 10

`adapter_validation` ×7, `adapter_validation_reset` ×3

Запись результата и сброса → выборка наблюдений. Не подменять код перехода adapter_validation_reset из I7 или ключ источника.

- `app/Repositories/Procurement/Health/PlatformHealthReadRepository.php:40,53`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:57,62-63,246,270,276,326,354`

### D28 · `Proxyma\Domain\Execution\DemandState`

**Есть enum** · вхождений 2 · `vendor/axiomasoft/proxyma-core/src/Domain/Execution/DemandState.php`

`active` ×1, `admitted` ×1, `completed` ×0, `cancelled` ×0, `expired` ×0

Пакет Proxyma → проверка живого спроса перед отправкой. Ограничить замену колонкой d.state и сохранить узкую пару разрешённых значений.

- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:55-64`

### D29 · `Proxyma\Domain\Health\TargetAvailability`

**Есть enum** · вхождений 4 · `vendor/axiomasoft/proxyma-core/src/Domain/Health/TargetAvailability.php`

`unknown` ×3, `available` ×0, `suspect` ×0, `unavailable` ×1

Доступность цели Proxyma → допуск начальной проверки. Использовать только availability. Одноимённые строки в state и probe_state принадлежат D18 и D31.

- `app/Repositories/Procurement/Proxy/CallerEvidenceRepository.php:33`
- `app/Repositories/Procurement/Proxy/ProbeHealthRepository.php:19,65,67`

### D30 · `Proxyma\Domain\Health\HealthScope`

**Есть enum** · вхождений 26 · `vendor/axiomasoft/proxyma-core/src/Domain/Health/HealthScope.php`

`profile_health` ×3, `route_health` ×6, `route_target_health` ×9, `target_health` ×8

Набор областей здоровья Proxyma → выбор таблицы через PackageSchema. Использовать значения как заранее известные ключи карты, оставить фактические физические имена таблиц в пакете. Не смешивать с C4. Сравнить ключи таблиц текущей версии пакета с HealthScope. Применять тип только при тождестве соответствия.

- `app/Repositories/Procurement/Proxy/CallerEvidenceRepository.php:27,32,37-38,56-58`
- `app/Repositories/Procurement/Proxy/OutboundAttemptRepository.php:26,36,46-47,59`
- `app/Repositories/Procurement/Proxy/ProbeHealthRepository.php:36,38,48,50,59-61,64`
- `app/Repositories/Procurement/Proxy/ProxyDiagnosticsRepository.php:43`
- `app/Repositories/Procurement/Proxy/SourceTargetRepository.php:79,88`
- `app/Repositories/Procurement/Proxy/TransactionalCatalogRepository.php:88,94`

### D31 · `App\Enums\Procurement\Proxy\ProbeState`

**Enum** · вхождений 13

`due` ×5, `closed` ×2, `unknown` ×3, `blocked` ×3

Результат CASE по D18 и D29 → выбор маршрута проверки. Сохранить default blocked, исключение credential_hold, приоритет восстановления цели, затем маршрута, затем первичной проверки.

- `app/Repositories/Procurement/Proxy/ProbeHealthRepository.php:17-29,33-41,45-53`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:334-354`

<a id="map-e"></a>

## E. Провайдеры и биллинг

### E1 · `App\Dto\Procurement\Network\Control\ProviderKey`

**Есть класс** · вхождений 71 · `app/Dto/Procurement/Network/Control/ProviderKey.php`

`agenthub` ×41, `openai` ×15, `gemini` ×10, `telegram` ×5

Фабрики известных сетевых ключей → каталог, источники и транспорт. `telegram` принадлежит только сетевому пути. Для `PinnedLlmContext` и каталога LLM именованные скаляры преобразовывать в E2 на границе. Не сужать синтаксис ProviderKey, не заменять `--agenthub`, имена секретов, подстроки поиска и `remote_provider`.

- `app/Console/Commands/Process/SyncAnalysisCommand.php:91`
- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1865`
- `app/Dto/Procurement/Network/Control/ProviderKey.php:8-15`
- `app/Repositories/Health/ReleaseStateRepository.php:26-27`
- `app/Repositories/Llm/AgentHubProviderRepository.php:14`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:446`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:346`
- `app/Repositories/Procurement/Ai/Execution/ProviderCatalogRepository.php:25,178`
- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:135`
- `app/Repositories/Procurement/Proxy/TargetMappingRepository.php:65`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:35`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:151,178,855`
- `app/Services/Procurement/ControLlm/AgeltoControLlmPlugin.php:79`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubCatalogSynchronizer.php:93`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubDocumentRead.php:16`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubProviderDriver.php:37`
- `app/Services/Procurement/ControLlm/AgentHub/ExecutionTargetSnapshot.php:101`
- `app/Services/Procurement/ControLlm/Providers/AgeltoProviderNetworkCatalog.php:43-44`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:108,110,635`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisConfiguration.php:89`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:256`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:324,404,407,483,550,836,1290`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:534`
- `app/Services/Procurement/Extraction/Orchestration/RerunAnalysisAction.php:113`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:1342,1349`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:136,160,211,368`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:82,135,190`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php:79,269`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:102`
- `app/Services/Procurement/Network/SourceCatalogSync.php:111,121,165`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:129,139,150,167,172,466,474,487-488,492,508-509`
- `app/Services/Procurement/Proxyma/Caller/OpenAiCostsOutbound.php:55,93`
- `app/Services/Procurement/Proxyma/Caller/TelegramOutbound.php:54`
- `app/Services/Procurement/Screening/ScreeningHandler.php:216,289`

### E2 · `App\Enums\Llm\BuiltinProvider`

**Enum** · вхождений 52

`agenthub` ×36, `openai` ×8, `gemini` ×8

Реестр кодов встроенных провайдеров и известных значений драйвера → ветви маршрутизации и кодеков. Контракт каталога открыт. Различать `code` и `driver`, не выводить один из другого. Для проверки конкретного драйвера использовать его собственный идентификатор. Не менять настройку vendor модели. Сетевые сравнения по provider_key относятся к E1, проверка driver в LLM — к E2.

- `app/Console/Commands/Process/SyncAnalysisCommand.php:91`
- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1865`
- `app/Repositories/Health/ReleaseStateRepository.php:26-27`
- `app/Repositories/Llm/AgentHubProviderRepository.php:14`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:446`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:346`
- `app/Repositories/Procurement/Ai/Execution/ProviderCatalogRepository.php:25,162,178`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:35`
- `app/Services/Procurement/Analyzers/Estimate/Eval/LiveEvalPredictionGateway.php:56`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:151,178`
- `app/Services/Procurement/ControLlm/AgeltoControLlmPlugin.php:79`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubCatalogSynchronizer.php:93`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubDocumentRead.php:16`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubProviderDriver.php:37`
- `app/Services/Procurement/ControLlm/AgentHub/ExecutionTargetSnapshot.php:101`
- `app/Services/Procurement/ControLlm/Providers/AgeltoProviderNetworkCatalog.php:27,43-44`
- `app/Services/Procurement/Discovery/AgentHub/ControLlmGateway.php:42`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:108,110,635`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisConfiguration.php:89`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:256`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:324,404,407,483,550,836,1290`
- `app/Services/Procurement/Extraction/Orchestration/CatalogProfileBuilder.php:194`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:534`
- `app/Services/Procurement/Extraction/Orchestration/RerunAnalysisAction.php:113`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:1342,1349`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:82,135,190`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php:79,269`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:102,439-440`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:444`
- `app/Services/Procurement/Screening/ScreeningHandler.php:216,289`

### E3 · `App\Enums\Procurement\Ai\Batch\DirectBatchProvider`

**Enum** · вхождений 29

`openai` ×20, `gemini` ×9

Закрытая пара direct batch → ключ совместимости, repository, маппер, транспорт и процессор. Сохранить значения в JSON манифеста и его хеше. Обычный каталог E2 шире.

- `app/Dto/Procurement/Ai/Batch/DirectBatchCompatibilityKey.php:33`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:353-354`
- `app/Services/Procurement/Extraction/Batch/DirectBatchPolicy.php:104,153,162,190`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:147,163,771,804,860,1025,1050,1098,1708,1720`
- `app/Services/Procurement/Extraction/Batch/DirectBatchReceiptMapper.php:36-37`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:111,117`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:67,124,168,295,302`

### E4 · `App\Enums\Llm\TransportKind`

**Enum** · вхождений 3

`agenthub_gateway` ×2, `direct_api` ×1

Запись `transport_kind` → фильтр профиля. `direct_api` также существует у execution_via с иным набором.

- `app/Repositories/Procurement/Ai/Execution/ProviderCatalogRepository.php:25`
- `app/Services/Procurement/Extraction/Orchestration/CatalogProfileBuilder.php:194`

### E5 · `App\Enums\Llm\ExecutionVia`

**Enum** · вхождений 15

`agenthub_cli` ×7, `agenthub_api` ×3, `direct_api` ×5

Синхронизация и фильтры `execution_via` → приоритет, wire и учёт. Строгий разбор допустим для собственных записей. Сторонний код и отсутствие поля не должны изменить fallback.

- `app/Repositories/Llm/LlmAccountReadRepository.php:16`
- `app/Repositories/Procurement/Ai/Execution/ProviderCatalogRepository.php:41,51,122,161`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubCatalogSynchronizer.php:95-96`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:231`
- `app/Services/Procurement/ControLlm/AgentHub/ExecutionTargetSnapshot.php:40-41`
- `app/Services/Procurement/Extraction/Orchestration/EscalationTargetSelector.php:114-115`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:870`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:209`

### E6 · `App\Enums\Llm\BillingMode`

**Enum** · вхождений 30

`subscription_quota` ×19, `metered_api` ×11

Расчёт цены и снимок цели → проверка квитанции, SQL учёта и отчёты. Сохранить разницу между `null`, `options.billing_mode` и полем верхнего уровня. Для подписки не выводить USD. При `metered_api` использовать биллинг API.

- `app/Console/Commands/Procurement/Ai/CostReportCommand.php:154`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:305,345-346`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchBillingRepository.php:145,152`
- `app/Repositories/Procurement/Ai/Execution/AnalysisCatalogRepository.php:42,106`
- `app/Repositories/Procurement/Ai/Execution/TargetOptionsRepository.php:36,44`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:114`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubDocumentRead.php:17`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubProviderDriver.php:93,111,159`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:220-222,230`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubWireCodec.php:154`
- `app/Services/Procurement/ControLlm/AgentHub/ExecutionTargetSnapshot.php:44,49`
- `app/Services/Procurement/Extraction/Batch/DirectBatchPolicy.php:157-158`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:870`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:98,100`

### E7 · `App\Enums\Llm\AgentHubRemoteKind`

**Enum · Условно** · вхождений 4

`cli` ×2, `api` ×2

Преобразование способа исполнения → проверка пары `cli` + `subscription_quota`, `api` + `metered_api`. Оставить отдельным сопоставлением E5, если отдельный тип не нужен.

- `app/Services/Procurement/ControLlm/AgentHub/ExecutionTargetSnapshot.php:39-49`

### E8 · `ControLlm\Domain\Enums\LlmAccountStatus`

**Есть enum** · вхождений 7 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/LlmAccountStatus.php`

`active` ×4, `balance_exhausted` ×2, `spend_limit_exceeded` ×1, `quota_exhausted` ×0, `auth_expired` ×0, `disabled` ×0

Статус аккаунта пакета → фильтры и перевод в коды отказа. Сохранить общий отказ `account_unavailable` для остальных состояний.

- `app/Repositories/Llm/LlmAccountReadRepository.php:19`
- `app/Repositories/Procurement/Ai/Execution/AnalysisCatalogRepository.php:122`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:155,177`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:279,281-282`

### E9 · `App\Dto\Procurement\Ai\Execution\DocumentSpendScope`

**VO** · вхождений 20

`doc_ver:` ×20

Фабрика `doc_ver:<documentVersionId>` → извлечение scope и ограничение затрат. Использовать текущий resolver для разбора, не менять hash и обработку отсутствующего ID.

- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:921`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:290,449`
- `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:932,954,976`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:172`
- `app/Services/Procurement/ControLlm/Billing/AgeltoSpendScopeResolver.php:15-38`
- `app/Services/Procurement/Extraction/Batch/DirectBatchWireStorage.php:112,202`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:660,1072,1785,1887,2014`
- `app/Services/Procurement/Extraction/Orchestration/EscalationTargetSelector.php:80`
- `app/Services/Procurement/Extraction/Orchestration/SmartAnalysisTargetSelector.php:97`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:1296`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:320`
- `app/Services/Procurement/Extraction/Provider/LegacyAttachmentTransport.php:330`
- `app/Services/Procurement/Screening/ComplexityGuard.php:226`

### E10 · `App\Enums\Llm\ProviderApiSurface`

**Enum** · вхождений 13

`responses` ×2, `interactions` ×6, `generateContent` ×5

Выбор endpoint → сборка wire и проверка совместимости batch. Сохранить регистр, default, приоритет файловых операций и разбор пути. Не закрывать всё поле options.

- `app/Services/Procurement/Extraction/Batch/DirectBatchPolicy.php:163`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:324,408,487,862,1628`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:439,447-451`

<a id="map-f"></a>

## F. Отказы, квитанции и восстановление

### F1 · `App\Enums\Llm\OperationDenialCode`

**Enum** · вхождений 389

`consumer_send_authority_revoked` ×2, `consumer_authority_missing` ×2, `slice_exhausted` ×6, `paused` ×6, `handler_hold` ×5, `provider_budget` ×6, `pricing_or_period_expired` ×3, `pricing_or_reservation_expired` ×4, `no_route` ×4, `llm_all_routes_exhausted` ×15, `rate_limit` ×4, `provider_failover_retry` ×5, `account_cooldown` ×5, `target_cooldown` ×4, `capacity_wait` ×7, `pool_busy` ×4, `concurrent_job_limit` ×4, `direct_batch_account_limit_reached` ×4, `provider_send_not_sent` ×5, `provider_unavailable` ×17, `route_unavailable` ×4, `no_eligible_route` ×4, `node_unavailable` ×4, `provider_file_processing` ×6, `provider_upload_unavailable` ×7, `billing_group_balance_exhausted` ×5, `account_balance_exhausted` ×5, `account_spend_limit_exceeded` ×5, `context_length_exceeded` ×5, `provider_result_unknown` ×34, `invalid_receipt_capture` ×3, `ai_response_invalid` ×3, `agenthub_upload_input_rejected` ×15, `document_quality` ×1, `inline_pdf_memory_limit` ×7, `agenthub_upload_access_denied` ×4, `invalid_recipe_configuration` ×2, `agenthub_upload_attempts_exhausted` ×3, `provider_error_review` ×6, `max_failover_hops_reached` ×6, `policy_review` ×1, `physical_attempt_budget_exhausted` ×6, `account_unknown_hold` ×3, `account_exposure_hold` ×3, `account_disabled` ×5, `account_unavailable_remote` ×5, `account_unavailable` ×5, `target_disabled` ×5, `target_unavailable_remote` ×5, `max_cost_per_document_exceeded` ×3, `repair_budget_exceeded` ×2, `already_claimed` ×3, `sealed_wire_conflict` ×2, `full_timeout_does_not_fit` ×3, `network_wait_exhausted` ×3, `authorization_revoked` ×2, `financial_reservation_not_active` ×1, `consumer_operation_drift` ×5, `provider_configuration_hold` ×21, `agenthub_upload_integrity_mismatch` ×5, `provider_receipt_identity_drift` ×5, `unsafe_provider_retry` ×3, `provider_linkage_changed` ×2, `provider_owner_changed` ×3, `column_mapper_route_missing` ×6, `file_asset_unavailable` ×3, `reask_exhausted` ×6, `budget_cap_exceeded` ×5, `budget_pricing_unavailable` ×4, `provider_target_missing` ×7, `missing_agenthub_generation` ×2, `direct_batch_revision_conflict` ×10, `eval_attached_source_missing` ×4

Известные строки `OperationDenied` → обработчики, политика повтора, классификация и журнал. Вынести распознавание в типизированный адаптер. Сохранить оригинал и прежний default у каждого потребителя. Не отождествлять `getMessage()` с закрытым полем. Сравнение дословно в `deniedOutcome`, trim только в `describeFailure`. Алиасы кода остаются отдельными случаями. Есть пересечения с F2 и F3 по строке, различать источник. Для специализированных причин batch см. F26–F27. Проверка допуска до отправки и сообщение после отказа могут использовать один код.

- `app/Dto/Procurement/Ai/Extraction/RepairDeclined.php:14`
- `app/Enums/Procurement/Ai/LlmFailure.php:109-181`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:1150,1155,1166,1171,1182,1187,1232,1246`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:77`
- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:83,97,108,125,149`
- `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:959,981`
- `app/Services/Procurement/Analyzers/Estimate/Eval/LiveEvalPredictionGateway.php:321,361`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:137,183,187,408,421,426,448,471,476,658,663,667,712,724,728,735,741,751,759,772,776,859,894`
- `app/Services/Procurement/ControLlm/AgentHub/AgeltoAgentHubClient.php:40,66,71,85,92,95,104,110,116,187,213,216,224`
- `app/Services/Procurement/ControLlm/AgentHub/AgeltoAgentHubConnection.php:39,50,58,145`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubWireCodec.php:35`
- `app/Services/Procurement/Extraction/Batch/DirectBatchCoordinator.php:169,180,199,223,227`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:396,462,511,569,1002,1040,1102,1184,1207`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:194-195,200,208,313,315-316,372,482,559,584,662`
- `app/Services/Procurement/Extraction/Batch/DirectBatchTransport.php:192,266,283`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php:142,199`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:704,899,920,941,977,980,1010,1024,1151,1741,1749,1801,1834,1841,1873,1894,1944,1951,1954,2026,2038,2042,2062,2085`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:218-219,222`
- `app/Services/Procurement/Extraction/Orchestration/SmartAnalysisTargetSelector.php:118`
- `app/Services/Procurement/Extraction/Pipeline/DiscoveryStep.php:87,90`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:87,156,163,175,233,252,266,319,497,509,556,596,652,806,1009,1146,1152,1155,1174,1183,1314,1330,1337,1388,1394,1417,1424,1459,1617`
- `app/Services/Procurement/Extraction/Provider/AgentHubNetwork.php:114,137,190,369,416`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:99,107,112,145,148,401,490`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderConnections.php:85,89,101,104,115,120,271,274,277,281-283,290,294,298,303,306,311`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php:99`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:104,115,126-146,365,376,379,382`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:53-70,107-127,177-220`
- `app/Services/Procurement/Extraction/Provider/LegacyAttachmentTransport.php:75,100,108,132-133,138,149,170,173,223,247`
- `app/Services/Procurement/Extraction/Tracks/HybridExcelTrack.php:272,276-277,282`
- `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php:171,182,186,194`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:265-274`
- `app/Services/Procurement/Tuning/PromptCritic.php:71`

### F2 · `App\Enums\Llm\AgentHubErrorCode`

**Enum** · вхождений 131

`pool_busy` ×9, `concurrent_job_limit` ×9, `route_unavailable` ×9, `no_eligible_route` ×9, `node_unavailable` ×9, `rate_limit` ×6, `rate_limit_exceeded` ×5, `too_many_requests` ×5, `quota_exhausted` ×5, `provider_error` ×6, `service_unavailable` ×5, `timeout` ×5, `gateway_timeout` ×4, `print_timeout` ×4, `upstream_error` ×3, `upstream_unavailable` ×3, `ingest_invalid_input` ×11, `validation_failed` ×3, `invalid_request` ×3, `unsupported_parameter` ×2, `quota_budget_exceeded` ×2, `auth_required` ×2, `invalid_token` ×2, `unauthorized` ×2, `invalid_api_key` ×2, `context_length_exceeded` ×1, `billing_hard_limit_reached` ×1, `payment_required` ×1, `credit_balance_exhausted` ×1, `insufficient_quota` ×1, `policy_denied` ×1

Подмножество сигналов, распознаваемых AgentHub → retry, HTTP, классификация ControLlm и диагностика. Точно повторить нормализацию каждой ветви. Для неизвестного входа оставить сырой providerCode, fallback через `ProviderErrorCode::tryFromSignal` или HTTP 502 по месту. Не объединять списки временного отказа submit, подписки и структурной ошибки.

- `app/Enums/Procurement/Ai/LlmFailure.php:141-142,147-149`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:254,256,261,270-271,278`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:36-37,42-44,49-59,64-79,84-87,108-134,138-162,311-334`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:853,944-945,1379,1472-1484,1615-1616`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:112-113,191-192`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:264,266-268,274`

### F3 · `App\Enums\Procurement\Proxy\AdmissionReason`

**Enum** · вхождений 101

`already_claimed` ×1, `permit_already_claimed` ×1, `provider_route_unavailable` ×3, `no_route` ×1, `health_unavailable` ×1, `route_health_unavailable` ×1, `target_health_unavailable` ×1, `owner_paused` ×3, `handler_hold` ×3, `configuration_hold` ×4, `policy_review` ×3, `url_policy_denied` ×3, `cross_tenant_denied` ×1, `shared_grant_changed` ×1, `shared_grant_missing_or_retired` ×1, `direct_not_allowed` ×1, `direct_profile_required` ×2, `capacity_unavailable` ×1, `target_cooldown` ×1, `send_budget_unavailable` ×3, `quota_exhausted` ×1, `quota_window_exhausted` ×1, `operation_deadline` ×1, `operation_deadline_out_of_bounds` ×1, `slice_exhausted` ×6, `work_budget_exhausted` ×1, `reservation_cost_or_work_conflict` ×1, `reservation_deadline` ×3, `claim_deadline` ×1, `final_send_cas_denied` ×2, `demand_terminal` ×2, `policy_revision_changed` ×1, `policy_or_binding_changed` ×1, `policy_snapshot_stale` ×1, `claim_evidence_changed` ×2, `profile_membership_changed` ×1, `route_revision_changed` ×1, `target_revision_changed` ×1, `endpoint_revision_changed` ×1, `route_scope_snapshot_changed` ×1, `conflict_set_changed` ×1, `owner_lost` ×6, `owner_deadline` ×1, `owner_snapshot_stale` ×1, `operation_owner_lost` ×1, `operation_not_active` ×1, `probe_ownership_lost` ×1, `credential_hold` ×2, `target_retired` ×2, `target_missing` ×3, `target_capability_unknown` ×1, `probe_expired_backoff` ×1, `probe_not_due` ×1, `probe_already_owned` ×1, `probe_route_missing` ×2, `provider_owner_required` ×1, `profile_missing` ×1, `provider_target_mismatch` ×1, `provider_profile_missing` ×1, `provider_proxy_missing` ×1, `provider_proxy_credential_missing` ×1, `network_wait_exhausted` ×2, `full_timeout_does_not_fit` ×2

Распознаваемая часть строкового `AdmissionRejected` Proxyma → `ProviderSendDenial` и сетевые причины. Не все значения принадлежат `Proxyma\Domain\Execution\ClaimDenialReason`. В местах с готовым package enum использовать его напрямую. Сохранить fallback Configuration, отдельные `owner_lost` и `owner_paused`, строгое сравнение массива safeDetails. В CallerOutbound сохранить отдельный перевод в `App\Enums\Procurement\Network\NetworkBlockedReason` и `App\Enums\Procurement\Network\NetworkDeferralReason`, включая четыре причины probe → TargetCooldown. Прежняя ветвь неизвестного owner даёт OwnerLost.

- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:315,372,506,559`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:241,257-264,310-321,325-340`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:115,181,199,214,217,233`
- `app/Services/Procurement/Proxyma/Caller/CallerOutbound.php:85,91,94,97,299-309`
- `app/Services/Procurement/Proxyma/Caller/CallerPolicyContext.php:27,36,60,62`
- `app/Services/Procurement/Proxyma/Caller/CallerSendFacts.php:34`
- `app/Services/Procurement/Proxyma/Caller/RuntimeCaller.php:66,75-82,87`
- `app/Services/Procurement/Proxyma/Catalog/ProcessOwnerAuthority.php:149`
- `app/Services/Procurement/Proxyma/Transport/ProviderNetwork.php:87,92,113,126-127,134,139,230,270`

### F4 · `App\Enums\Procurement\Proxy\DemandWaitReason`

**Enum** · вхождений 15

`rate_wait` ×3, `budget_wait` ×1, `capacity_wait` ×1, `fifo_predecessor` ×1, `fifo_predecessor_wait` ×1, `fifo_skip_bound` ×1, `queue_full` ×1, `quota_window_wait` ×1, `quota_exhausted` ×1, `slice_exhausted` ×3, `work_budget_exhausted` ×1

Причины ожидания → разрешение ждать и классификация. Оставить собственное соответствие `quota_exhausted` финансовому отказу. Не переносить в этот путь правила F2/F3.

- `app/Services/Procurement/Proxyma/Caller/ProviderAdmissionPolicy.php:34,42,49-54`
- `app/Services/Procurement/Proxyma/Transport/ProviderNetwork.php:113,182,264,270`

### F5 · `App\Enums\Procurement\Ai\LlmFailure`

**Есть enum** · вхождений 11 · `app/Enums/Procurement/Ai/LlmFailure.php`

`provider_unavailable` ×1, `provider_upload_unavailable` ×0, `provider_budget` ×1, `target_cooldown` ×0, `no_route` ×1, `rate_limit` ×1, `capacity_wait` ×1, `provider_result_unknown` ×1, `ai_response_invalid` ×1, `model_refusal` ×1, `model_response_incomplete` ×1, `unsupported_provider_outcome` ×1, `schema_retry` ×0, `semantics_retry` ×0, `invalid_semantics` ×0, `split_required` ×0, `wire_mismatch` ×0, `policy_review` ×0, `already_claimed` ×0, `configuration` ×0, `account_balance_exhausted` ×1, `context_length_exceeded` ×0, `upload_input_rejected` ×0, `inline_pdf_memory_limit` ×0, `upload_attempts_exhausted` ×0

Уже типизированный результат классификации → метаданные отказа. В `fromProcessReason` сохранить ровно текущее подмножество. `fromOperationDeniedCode` использует F1. Механическая замена на `tryFrom` изменила бы соответствие и ветви `null`.

- `app/Enums/Procurement/Ai/LlmFailure.php:17-43,82-109,182-194`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:133-135,160-171,182-185`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:265-266,268,271-273`

### F6 · `ControLlm\Domain\Enums\ProviderSendDenial`

**Есть enum** · вхождений 7 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/ProviderSendDenial.php`

`already_claimed` ×2, `revoked` ×0, `network` ×0, `financial` ×0, `wire_mismatch` ×0, `unsupported` ×0, `dependency` ×0, `slice_exhausted` ×2, `rate_limit` ×0, `capacity_wait` ×0, `target_cooldown` ×0, `paused` ×2, `handler_hold` ×1, `policy_review` ×0, `configuration` ×0

Контракт отправки → `SendClaimResult` и policy. На входе F1/F3 сохранить точные причины, внутри передавать существующие cases. Не подменять код отказа нормализованным кодом процесса.

- `app/Enums/Procurement/Ai/LlmFailure.php:82-106`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:126-146,325-340`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:55-77,131-156,201,206-207`

### F7 · `ControLlm\Domain\Enums\ProviderErrorCode`

**Есть enum** · вхождений 15 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/ProviderErrorCode.php`

`credit_balance_exhausted` ×1, `insufficient_quota` ×1, `billing_hard_limit_reached` ×1, `payment_required` ×1, `gemini_prepay_balance_exhausted` ×0, `organization_spend_limit_exceeded` ×0, `project_spend_limit_exceeded` ×0, `api_key_spend_limit_exceeded` ×0, `organization_usage_limit_exceeded` ×0, `rate_limit_exceeded` ×3, `daily_quota_exhausted` ×0, `auth_expired` ×0, `invalid_api_key` ×2, `context_length_exceeded` ×1, `service_unavailable` ×2, `timeout` ×3

Нормализованный код ControLlm после разбора F2 → kind, диагностика и retry. Повторно использовать точные совпадения только при той же семантике. Остальные псевдонимы F2 должны сохранить исходное написание.

- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:311-334`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:1475-1476,1478-1479,1481`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:264,268`

### F8 · `ControLlm\Domain\Enums\ProviderErrorKind`

**Есть enum** · вхождений 3 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/ProviderErrorKind.php`

`transient_rate_limit` ×0, `balance_exhausted` ×0, `spend_limit_exceeded` ×0, `daily_quota_exhausted` ×0, `auth_expired` ×0, `context_length_exceeded` ×1, `file_processing` ×0, `service_unavailable` ×1, `timeout` ×1, `client_rejected` ×0, `unknown` ×0

Группа ошибки после нормализации → стратегия реакции. Внутри классификатора сравнивать `kind` как enum. Значения из wire остаются кодами F2.

- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:330-334`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:1739-1759`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:944-945`

### F9 · `ControLlm\Domain\Enums\ReceiptOutcome`

**Есть enum** · вхождений 25 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/ReceiptOutcome.php`

`success` ×4, `known_nonbillable_cache_miss` ×7, `known_retryable_nonbillable` ×9, `billed_error` ×0, `unknown` ×5

Оценка receipt → решения о повторе и расчёте. Для полученной квитанции уже существует `ReceiptOutcome`. Поле `c.outcome` шире, см. F10. При сравнении колонки вызова использовать предикат F10 с подмножеством F9.

- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:262,285`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:258,1095,1113,1242`
- `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:97`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:30`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:31`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:169-182`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:1850,1935,2084`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:165,181-236,1759-1764`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:106,328,398,413`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php:124-150`

### F10 · `App\Dto\Procurement\Process\Provider\ProviderCallOutcome`

**VO** · вхождений 47

`not_sent` ×17, `success` ×4, `known_nonbillable_cache_miss` ×7, `known_retryable_nonbillable` ×9, `billed_error` ×0, `unknown` ×10

VO с предикатами над `ReceiptOutcome` плюс `not_sent`. Сохранить `null` до ответа, проверку claimed, charge_evidence, разные списки безопасных исходов и привязку к тому же physicalCallId. F9 и F10 пересекаются в SQL. Не расширять перечень допустимых повторов.

- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:262,285`
- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:112`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:376`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:158,198,217-222,258,1095,1113,1242`
- `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:97`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchBillingRepository.php:152`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:24`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:197`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessHealthReadRepository.php:67`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:30`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:31`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:1850,1935,2084`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:165,380`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:102-107,328,395-413`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderRecoveryResolver.php:133,136,191`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:257-264,310-321`

### F11 · `App\Enums\Llm\ProviderReceiptState`

**Enum** · вхождений 9

`pending` ×1, `verified` ×4, `unknown` ×2, `not_sent` ×2, `pre_send_not_sent` ×0

Чтение `receipt_state` в приложении → проверка доказательств и очистка. Владелец записи ControLlm. У `not_sent` и `pre_send_not_sent` разные условия. Не расширять фильтр на второе значение там, где допускается только первое. `vendor/axiomasoft/controllm-core/src/Infrastructure/Repositories/Request/RequestRepository.php:472,829` — контрольные точки пакета.

- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:262,285`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:218,1112`
- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:107`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:30`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:32`

### F12 · `ControLlm\Domain\Enums\AsyncOperationStatus`

**Есть enum** · вхождений 7 · `vendor/axiomasoft/controllm-core/src/Domain/Enums/AsyncOperationStatus.php`

`uploading` ×0, `submitting` ×0, `queued` ×0, `ingesting` ×0, `running` ×0, `validating` ×0, `repairing` ×0, `completed` ×4, `failed` ×1, `validation_failed` ×1, `cancelled` ×1, `unknown_outcome` ×0

Статус асинхронной операции → SQL и правила терминальности. Строки БД в нижнем регистре. Wire статусы `COMPLETED`, `FAILED`, `CANCELLED`, `VALIDATION_FAILED`, `UNKNOWN_OUTCOME` проверять существующим `fromHub` с сохранением строгой проверки регистра. `SUCCEEDED` в отдельном чтении не терять.

- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:262,285`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:1111`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessHealthReadRepository.php:76-77`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:32`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubDocumentRead.php:76`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubReceiptPolicy.php:144,192-195,213,221,233`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubWireCodec.php:193`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:861,924,1589,1839-1845`

### F13 · `App\Enums\Llm\AsyncPollError`

**Enum** · вхождений 30

`registration_pending` ×5, `metadata_unavailable` ×2, `result_unavailable` ×9, `remote_poll_unavailable` ×4, `terminal_receipt_unavailable` ×3, `recovery_ttl_expired` ×7

Повторный опрос и recovery → `last_error_code`, пробуждение и диагностика. Сохранить время ожидания и смысл `null`. Допускать новые коды пакета без исключения.

- `app/Repositories/Procurement/Ai/Execution/AnalysisWorkRepository.php:122`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessHealthReadRepository.php:76-77`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:199`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:547`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:500-505,528,531,592,594,599,622,643,663,666,687,1025-1037,1746,1833-1849`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:265-266`

### F14 · `App\Enums\Llm\UnknownOutcomeReason`

**Enum** · вхождений 12

`registration_pending` ×1, `identity_mismatch` ×5, `result_unavailable` ×3, `receipt_unavailable` ×2, `execution_timeout` ×1

Перевод недоступности в `unknown_reason` → recovery state и журнал. Отличать `terminal_receipt_unavailable` от `receipt_unavailable`.

- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:210-212,452,493,500-505,536,539,551,632,648,1833-1849,1875-1882`

### F15 · `App\Enums\Procurement\Process\Outcomes\ProviderRecoveryState`

**Enum** · вхождений 14

`active` ×4, `cold` ×5, `lost` ×5

Режим JSON в `provider_recovery` → расписание, удержание улик, объявление потери и запрет повтора. `ProviderRecoveryMode` описывает план исполнения и содержит другой набор.

- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:114,136-137,166-167`
- `app/Services/Procurement/Analysis/Recovery/LogicalRetry.php:19`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:29`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:90,106,143-160,177,204,218`

### F16 · `App\Services\Procurement\Analysis\Recovery\MissingLinkage`

**Есть класс** · вхождений 5 · `app/Services/Procurement/Analysis/Recovery/MissingLinkage.php`

`missing_linkage` ×4, `evidence_changed` ×1

Текущий `REASON` → предикаты неизменности и сброс. В SQL использовать готовую константу и отдельный код смены свидетельств. Не закрывать все причины единым типом.

- `app/Services/Procurement/Analysis/Recovery/MissingLinkage.php:10`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:78,141-160,204-218,247`

### F17 · `App\Enums\Procurement\Ai\Execution\RepairDeclineReason`

**Enum** · вхождений 18

`reask_exhausted` ×6, `budget_cap_exceeded` ×5, `budget_pricing_unavailable` ×5, `provider_budget` ×1, `max_cost_per_document_exceeded` ×1

Причины отказа от ремонта до отправки → DTO, checkpoint и повторное чтение. `RepairDeclined::REASONS` уже объединяет значения. Сохранить проверку доказанного отсутствия отправки.

- `app/Dto/Procurement/Ai/Execution/CanonicalEstimateDocument.php:693`
- `app/Dto/Procurement/Ai/Extraction/ExtractionProgress.php:68`
- `app/Dto/Procurement/Ai/Extraction/RepairDeclined.php:14-20`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:1150,1155,1166,1171,1182,1187,1232,1246`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:248`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:194`
- `app/Services/Procurement/Extraction/Orchestration/Repair/AssembledRepairGuard.php:22-30`
- `app/Services/Procurement/Extraction/Pipeline/ChunkCommitter.php:108,158`
- `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php:171,182,186,194`

### F18 · `App\Enums\Procurement\Ai\Execution\TemporaryRouteRejection`

**Enum · Условно** · вхождений 11

`account_cooldown` ×1, `target_cooldown` ×1, `quota_group_cooldown` ×1, `quota_exhausted` ×1, `account_status:quota_exhausted` ×1, `target_unavailable:quota_exhausted` ×1, `quota_5h_headroom_low` ×1, `quota_7d_headroom_low` ×1, `account_daily_budget_exceeded` ×1, `global_daily_spend_cap_exceeded` ×1, `ten_min_spend_guard_exceeded` ×1

Контракт внешнего роутера → фильтр временных отказов. Список закрыт только для этой проверки. При единственном локальном использовании оставить централизованный список. В P2 по умолчанию не создавать файл, пока локального списка достаточно.

- `app/Services/Procurement/Screening/ExtractionRoutePolicy.php:20-23,50-53`

### F19 · `App\Enums\Llm\FileAssetState`

**Enum** · вхождений 4

`PROCESSING` ×4, `ACTIVE` ×0, `FAILED` ×0

Состояние файла → lookup и ожидание. Сохранить верхний регистр в `llm_file_assets`. Пограничную проверку оставить совместимой с моделью пакета. Все три значения проверяются в `vendor/axiomasoft/controllm-core/src/Infrastructure/Repositories/Cache/AssetRepository.php:40`. Сохранить FAILED в известном наборе без добавления новой ветви в приложение.

- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:917,976`
- `app/Services/Procurement/Extraction/Provider/AnalysisAssetRecovery.php:82`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:452`

### F20 · `App\Enums\Procurement\Ai\Batch\DirectBatchState`

**Есть enum** · вхождений 77 · `app/Enums/Procurement/Ai/Batch/DirectBatchState.php`

`collecting` ×10, `sealed` ×9, `uploading` ×6, `uploaded` ×3, `submitting` ×6, `submit_reconciling` ×5, `polling` ×6, `downloading` ×4, `settling` ×3, `completed` ×5, `failed` ×5, `expired` ×5, `cancelled_before_submit` ×5, `ambiguous_unknown` ×5

Создание и CAS пакета → выдача и завершение. Внешние `JOB_STATE_*` в `DirectBatchProcessor` остаются протоколом провайдера.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:51,68,116,129,157,311,329,344,349,371,373,397,529,537,554,560,584,593,611,618,646,651,658,690,699,733,744,831,838,876,971,994,1102,1136,1166,1174`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:1325-1333`

### F21 · `App\Enums\Procurement\Ai\Batch\DirectBatchItemFinancialState`

**Есть enum** · вхождений 16 · `app/Enums/Procurement/Ai/Batch/DirectBatchItemFinancialState.php`

`queued` ×5, `claimed` ×3, `receipt_recorded` ×1, `not_sent` ×3, `unknown_unresolved` ×4

Финансовое состояние строки → допуск, расчёт и удержание свидетельств. Сравнивать только `financial_state`, включая его собственный `not_sent`.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:972-973,997,1077,1098`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:25`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:610`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:34`

### F22 · `App\Enums\Procurement\Ai\Batch\DirectBatchItemConsumerState`

**Есть enum** · вхождений 7 · `app/Enums/Procurement/Ai/Batch/DirectBatchItemConsumerState.php`

`waiting` ×4, `woken` ×3, `consumed` ×0, `superseded` ×0, `cancelled` ×0

Доставка результата → фильтрация строк пакета и GC при `waiting` или `woken`. Разделять consumer и financial state.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:512,998`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:25`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:34`

### F23 · `App\Enums\Llm\ProviderRequestState`

**Enum** · вхождений 18

`prepared` ×1, `sending` ×7, `unknown` ×5, `abandoned_unknown` ×2, `completed` ×2, `failed_known` ×1

Состояние логического запроса в ControLlm → разрешение отправки и фильтры GC. Писатель `vendor/axiomasoft/controllm-core/src/Infrastructure/Repositories/Request/RequestRepository.php:308,479,484,646`. Брать q.state и requestState. На тех же строках c.outcome относится к F10.

- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:112`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:376`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:24`
- `app/Repositories/Procurement/Proxy/CallerOwnershipRepository.php:108`
- `app/Services/Procurement/Analysis/Recovery/LogicalRetry.php:20`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:26`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:33`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:270,447,451`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:381`

### F24 · `App\Enums\Procurement\Process\Core\RecoveryNamespace`

**Enum** · вхождений 23

`provider_recovery` ×11, `provider_recovery_plan` ×12

План и состояние восстановления → условия выборки, повтор и удержание доказательств. Оставить рабочую запись `provider_recovery` отдельно от `provider_recovery_plan` в checkpoint и запросах. Это два ключа в разных структурах, сохранить границу между namespace и полем JSON.

- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:194,198,278`
- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:114,136,166`
- `app/Services/Procurement/Analysis/Recovery/LogicalRetry.php:19`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:25,28`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:28,43,83-84,147,177,190,206,218,237`
- `app/Services/Procurement/Process/Infrastructure/ProcessPayloadCodec.php:142,152,156`

### F25 · `App\Enums\Llm\BudgetReservationState`

**Enum** · вхождений 9

`reserved` ×3, `settled` ×4, `released` ×2

Резерв бюджета ControLlm → стоимость, завершённость платежа и удержание свидетельств. Сохранить различие между upper_bound и settled_amount, способ округления и фильтр пары settled/released. Колонки B4 и I3 имеют других владельцев. Контрольные точки пакета в `vendor/axiomasoft/controllm-core/src/Infrastructure/Repositories/Request/FinancialReservationRepository.php:335,343,383,389`.

- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:228`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:328`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchBillingRepository.php:146`
- `app/Repositories/Procurement/Analyzers/Estimate/EvaluationRepository.php:66-67`
- `app/Services/Procurement/Analysis/Recovery/ProviderEvidenceRetention.php:24`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:37`

### F26 · `App\Enums\Procurement\Ai\Batch\DirectBatchDenial`

**Enum** · вхождений 44

`direct_batch_not_found` ×1, `direct_batch_invalid_state` ×1, `direct_batch_input_file_missing` ×1, `direct_batch_item_count_mismatch` ×3, `direct_batch_wire_fingerprint_mismatch` ×1, `direct_batch_item_not_waiting` ×2, `direct_batch_duplicate_work` ×1, `direct_batch_manifest_drift` ×2, `direct_batch_claim_rejected` ×2, `direct_batch_snapshot_missing` ×1, `direct_batch_prefix_missing` ×1, `direct_batch_work_not_active` ×1, `direct_batch_scope_disabled` ×1, `direct_batch_work_not_deferred` ×1, `direct_batch_input_drift` ×1, `direct_batch_request_link_drift` ×1, `direct_batch_item_state_drift` ×2, `direct_batch_financial_identity_drift` ×1, `direct_batch_financial_claim_denied` ×1, `direct_batch_revision_conflict` ×10, `direct_batch_cancelled_before_submit` ×2, `direct_batch_empty` ×2, `direct_batch_pruned_empty` ×1, `direct_batch_manifest_invalid` ×1, `direct_batch_wire_invalid` ×1, `direct_batch_not_collecting` ×1, `direct_batch_item_limit_reached` ×1

Проверки batch → отмена до submit или явный отказ. У direct_batch_cancelled_before_submit особая ветвь с немедленным возвратом. Повторяющийся direct_batch_revision_conflict локализовать здесь и сопоставить с F1 при выходе. Не присваивать общее значение всем исключениям.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:222,225`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:222,311,353,364,396,409,417,429,435,462,511,561-567,1002,1040,1102,1184,1207`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:108,115,118,123,142,149,160,172,175,354,415-416,419,422,426,432,444,452,466,470,482,566,584,590,596-600,623-631`

### F27 · `App\Dto\Procurement\Ai\Batch\DirectBatchError`

**VO** · вхождений 50

`direct_batch_work_authority_gap:` ×1, `direct_batch_admission_rejected:` ×2, `direct_batch_prefix_failure:` ×1, `upload_` ×3, `upload_outbound_unavailable` ×1, `upload_rejected_http_` ×1, `upload_http_` ×1, `invalid_upload_json` ×1, `invalid_upload_file_id` ×1, `reservation_deferred` ×1, `provider_unavailable` ×3, `submit_exception` ×1, `submit_http_` ×1, `submit_` ×1, `ambiguous` ×1, `submit_rejected_http_` ×1, `submit_interrupted` ×1, `reconcile_missing_manifest` ×1, `reconcile_` ×2, `reconcile_outbound_unavailable` ×1, `reconcile_http_` ×1, `reconcile_invalid_json` ×2, `reconcile_invalid_openai_list` ×1, `reconcile_invalid_gemini_list` ×1, `reconcile_binding_conflict` ×1, `reconcile_multiple_matches` ×1, `reconcile_not_found` ×2, `reconcile_deadline_exceeded` ×1, `polling_missing_remote_job_id` ×1, `polling_missing_items` ×1, `poll_outbound_unavailable` ×1, `poll_` ×1, `poll_http_` ×1, `poll_invalid_job_json` ×1, `provider_deadline_exceeded` ×2, `download_` ×2, `download_outbound_unavailable` ×1, `download_http_` ×1, `download_deadline_exceeded` ×1, `immutable_receipt_conflict` ×1

Фабрики по этапу операции → обработчик неуспеха, повтор, `last_error_code`. У префиксов с двоеточием или конечным подчёркиванием сохранить дошедший до ветви суффикс, HTTP-статус и прежнее усечение substr до 128 там, где оно выполняется. Допускать исходное сообщение и F26.

- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:587,653,694,739,868,1129,1169`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessor.php:449,453,472,476,484,488,496,503,518,562-570,574,620,624,706,714,745,754,775,779,785,793,799,807,834,888,896,901,904,909,935,942,961,965,972,982,991,1070,1073,1117,1161,1165,1172,1214,1217,1414,1553`
- `app/Services/Procurement/Extraction/Batch/DirectBatchSendGate.php:155,313,316,319,410,561,596,623-631`

<a id="map-g"></a>

## G. Horizon, доставка и демоны

### G1 · `App\Enums\Procurement\Process\Delivery\ProcessQueue`

**Enum** · вхождений 18

`process-listing` ×3, `process-acquisition` ×4, `process-download` ×3, `process-prepare` ×2, `process-ai` ×4, `process-publication` ×2

Ключи по умолчанию → конфигурация Horizon и publisher. `listing` → `process-listing`, `detail` и `status_refresh` → `process-acquisition`, `download` → `process-download`, `prepare` → `process-prepare`, `screening` и базовый `extraction` → `process-ai`, `publication` → `process-publication`. Массивы config и `pushOn` остаются строковыми. Динамические имена проверять через G3.

- `app/Dto/Procurement/Process/Execution/QueueRoute.php:17-30`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:123-137,247,258,269`
- `app/Services/Procurement/Process/Execution/QueueWorkWakePublisher.php:24-31`
- `app/Services/Procurement/Process/Execution/StageQueueMap.php:33-61,80-88,100-112,147-165`
- `config/horizon.php:137-143,267,281,295,309,323,337`
- `config/process.php:94-101`
- `config/queue.php:90,99,108,117`

### G2 · `App\Enums\Procurement\Process\Delivery\ProcessConnection`

**Enum** · вхождений 18

`process_short` ×6, `process_long` ×5, `process_download` ×3, `process_ai` ×4

Соединение очереди → Redis retry_after и выбор supervisor. `process_long` обслуживает listing и prepare, `process_short` — acquisition и publication. Остальные связи однозначны. Не переименовывать составные ключи ожидания Horizon `connection:queue`.

- `app/Dto/Procurement/Process/Execution/QueueRoute.php:19-29`
- `app/Services/Procurement/Process/Diagnostics/RedisMemoryInspector.php:65-75`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:127,136,247,258,269`
- `app/Services/Procurement/Process/Execution/QueueWorkWakePublisher.php:31`
- `app/Services/Procurement/Process/Execution/StageQueueMap.php:45-60,136-165`
- `config/horizon.php:137-143,266,280,294,308,322,336`
- `config/process.php:94-101`
- `config/queue.php:87,96,105,114`

### G3 · `App\Dto\Procurement\Process\Execution\QueueName`

**VO** · вхождений 3

`process-ai-extraction` ×1, `process-ai-` ×2, `process-ai-lsr_rim` ×0, `process-ai-lsr_bim` ×0, `process-ai-ks2_ks3` ×0, `process-ai-vor_p11` ×0, `process-ai-os_ssrss` ×0, `process-ai-kac_comm` ×0

VO валидирует зарегистрированное имя. Второе значение — префикс, остальные — полные имена. Генерировать список из G4 с `DEFAULT_QUEUE` первым. Сохранить публичный `WorkQueueGroup` с `?string`, null fallback, порядок, проверку дублей, включение флагом `PROCESS_AI_SUBTYPE_QUEUES` и `balance` по флагу. При выключении сохранять базовую очередь.

- `app/Repositories/Procurement/Ai/Execution/ExtractionQueueGroup.php:15-22,25-36`
- `app/Services/Procurement/Process/Contracts/WorkQueueGroup.php:12-14`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:123-137`
- `app/Services/Procurement/Process/Execution/QueueWorkWakePublisher.php:31`
- `app/Services/Procurement/Process/Execution/StageQueueMap.php:71-91,95-112`
- `config/horizon.php:9,143,323-324`
- `config/process.php:90-92`

### G4 · `App\Enums\Procurement\Ai\EstimatePromptPack`

**Enum** · вхождений 16

`lsr_rim` ×4, `lsr_bim` ×3, `ks2_ks3` ×2, `vor_p11` ×2, `os_ssrss` ×3, `kac_comm` ×2

Ключи массива подсказок → resolvePackKey и имена G3. Упаковка и `EstimateSubtype` имеют разные множества. `null` и Other у queue resolver дают `process-ai-extraction`, default собственного `resolvePackKey` остаётся `lsr_rim`. Не трогать текст подсказок.

- `app/Repositories/Procurement/Ai/Execution/ExtractionQueueGroup.php:21,32-36`
- `app/Services/Procurement/Extraction/Prompts/SubtypePromptPack.php:22,29,34,39,44,49,55-59,63-73,77-79`

### G5 · `App\Enums\Procurement\Process\Delivery\ProcessSupervisor`

**Enum** · вхождений 21

`supervisor-process-listing` ×2, `supervisor-process-acquisition` ×2, `supervisor-process-download` ×4, `supervisor-process-prepare` ×6, `supervisor-process-ai` ×4, `supervisor-process-publication` ×3

Объявления и overrides → проверка параметров, имени с префиксом master и таймаута prepare. `supervisor-1` обслуживает иную группу.

- `app/Services/Health/HorizonRoleStatus.php:91`
- `app/Services/Procurement/Document/PreparePolicy.php:118`
- `app/Services/Procurement/Process/Policy/ProcessLaneSettingsSynchronizer.php:23-26,144-153`
- `config/horizon.php:265,279,293,307,321,335,365,377,381,387,396,399,402,406,411,414`

### G6 · `App\Enums\Procurement\Process\Delivery\HorizonRole`

**Enum** · вхождений 16

`core` ×6, `prepare` ×10

Опция и environment fallback → readiness. Сохранить `production-core`, `staging-core`, `local-core`, `production`, `staging`, `local` и `prepare` как имена окружений, включая нынешние подмножества.

- `app/Console/Commands/HorizonRoleStatusCommand.php:60-79`
- `app/Services/Health/HorizonRoleStatus.php:11-13,29,75,97,111-117`
- `app/Services/Ops/Checks/Measurements.php:65`
- `config/horizon.php:77,359,376,392`

### G7 · `App\Enums\Procurement\Process\Governance\DaemonKind`

**Есть enum** · вхождений 12 · `app/Enums/Procurement/Process/Governance/DaemonKind.php`

`relay` ×3, `reconcile` ×3, `feed` ×3, `project` ×3

Строгий CLI и роли демонов уже типизированы. Синхронизировать статический список и индексы в policy с именами разделов config. Имена локальных массивов UUID `feed`, `projection` не относятся к ролям.

- `app/Console/Commands/Process/ProcessDaemonCommand.php:43-49`
- `app/Services/Procurement/Process/Daemons/DaemonPolicy.php:63,78,88,93,101`
- `config/process.php:114-116,118`

### G8 · `App\Enums\Procurement\Process\Governance\SupervisorEvent`

**Enum** · вхождений 5

`ready` ×1, `heartbeat` ×1, `tick_start` ×1, `tick_done` ×1, `stopping` ×1

Цикл → JSON-уведомление и наблюдатель `tools/agelto-supervisor/src/supervisor.rs:193-204`. Сохранить даже события, для которых достаточно факта получения, ключи payload и переменную роли.

- `app/Services/Procurement/Process/Daemons/DaemonLoop.php:78,88,99,129,156,209-226`

### G9 · `App\Enums\Procurement\Process\Core\OutboxKind`

**Есть enum** · вхождений 6 · `app/Enums/Procurement/Process/Core/OutboxKind.php`

`work_wake` ×2, `feeder_wake` ×2, `projection` ×2

Вставки и дедупликация → claim/доставка. Сохранить envelope, schema и отдельные ключи `wake:`, `feed:`, `feed:work:`, `project:`. Не менять внутренние массивы UUID.

- `app/Dto/Procurement/Process/Execution/ClaimedOutboxMessage.php:20`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:316`
- `app/Repositories/Procurement/Process/Work/OutboxRepository.php:45-46,61,77-78,89,121-122,208,287-291,321-322`
- `app/Services/Procurement/Process/Daemons/FeederDaemon.php:75`
- `app/Services/Procurement/Process/Daemons/OutboxDelivery.php:37-42,58-60`
- `app/Services/Procurement/Process/Daemons/ProjectorDaemon.php:57`
- `app/Services/Procurement/Process/Daemons/RelayDaemon.php:53`

### G10 · `App\Enums\Procurement\Process\Delivery\OutboxFailure`

**Enum** · вхождений 12

`relay_stopped` ×1, `relay_quarantine_failed` ×1, `relay_route_failed` ×1, `redis_publish_failed` ×3, `relay_mark_failed` ×1, `project_stopped` ×1, `projection_apply_failed` ×1, `projection_maintenance` ×1, `feed_stopped` ×1, `feed_tick_failed` ×1

Причины release/defer → `last_error_code` и задержка relay. Сохранить `PROJECTION_APPLY_FAILED` и отказ от перезаписи карантина. Новые коды из прежних сообщений принимать как строки.

- `app/Repositories/Procurement/Process/Work/OutboxRepository.php:152-159,196-198,221-224`
- `app/Services/Procurement/Process/Daemons/FeederDaemon.php:147`
- `app/Services/Procurement/Process/Daemons/OutboxDelivery.php:26,68-74,125-134`
- `app/Services/Procurement/Process/Daemons/ProjectorDaemon.php:68-69,131`
- `app/Services/Procurement/Process/Daemons/RelayDaemon.php:67,77,83,89,100,113`

### G11 · `App\Dto\Procurement\Process\Execution\OutboxQuarantineCode`

**VO** · вхождений 13

`quarantined_` ×1, `projection_` ×1, `payload_too_large` ×1, `schema_unsupported` ×2, `payload_invalid` ×4, `route_missing` ×1, `lane_missing` ×1, `apply_failed` ×2, `schema_invalid` ×0, `catalog_mismatch` ×0

Первые две строки — компоненты. Формат `quarantined_<reason>` для wake и `quarantined_projection_<reason>` для projection. Общие ошибки payload, `route_missing` у relay, `lane_missing` у feed, `apply_failed` и три результата `ProjectionApplyStatus::quarantined()` у project. Не менять fingerprint, `starts_with` и выбор причины.

- `app/Enums/Procurement/Process/Projection/ProjectionApplyStatus.php:31-35`
- `app/Repositories/Procurement/Process/Work/OutboxRepository.php:158-159,221-230,243-248,291,309-311`
- `app/Services/Procurement/Process/Daemons/FeederDaemon.php:189,195,222`
- `app/Services/Procurement/Process/Daemons/OutboxDelivery.php:50-53,84-87,95-106`
- `app/Services/Procurement/Process/Daemons/ProjectorDaemon.php:88-95,111,119-126`
- `app/Services/Procurement/Process/Daemons/RelayDaemon.php:130,133,136,141`

### G12 · `App\Enums\Procurement\Process\Governance\DaemonErrorCode`

**Enum** · вхождений 6

`database_unavailable` ×1, `tick_failed` ×1, `outbox_quarantined` ×1, `redis_publish_failed` ×2, `reconcile_category_failed` ×1

Типизировать причины `DaemonTick` на выходе к heartbeat и supervisor. Readiness использует `null` и возраст. Оставить возможность прочесть исторический код и не переносить сюда ошибки отдельных логов.

- `app/Dto/Procurement/Process/Governance/DaemonTick.php:13-20,31`
- `app/Repositories/Procurement/Process/Authority/DaemonHeartbeatRepository.php:24-34,39-42,68-72,87`
- `app/Services/Procurement/Process/Daemons/DaemonLoop.php:118-131,177-183,226,236-240`
- `app/Services/Procurement/Process/Daemons/OutboxDelivery.php:60`
- `app/Services/Procurement/Process/Daemons/ReconcileDaemon.php:79`
- `app/Services/Procurement/Process/Daemons/RelayDaemon.php:89,113`

### G13 · `App\Enums\Procurement\Process\Delivery\StageQueueStatus`

**Enum** · вхождений 11

`paused` ×1, `storage_unavailable` ×1, `no_route` ×1, `waiting_remote_job` ×1, `no_work` ×2, `unconsumed_queue` ×1, `stalled_progress` ×3, `active_backlog` ×1

Инспектор → вывод и правила T04/T06. При нуле доступных работ сохранить порядок paused, storage_unavailable, no_route, waiting_remote_job, no_work. Различать отсутствие потребителя и остановку прогресса. Значения C8/C9 в work — другой контракт. Диагностические ключи `stage_queue_<stage>`, `stage_stalled_<stage>` и `horizon_down` не переименовывать.

- `app/Services/Ops/Checks/Measurements.php:87-94`
- `app/Services/Ops/Checks/Rules.php:61-73`
- `app/Services/Procurement/Process/Diagnostics/StageQueueInspector.php:66,73-74,79,135-138,194-220`

### G14 · `App\Enums\Procurement\Process\Governance\DaemonStopReason`

**Enum · Условно** · вхождений 4

`signal` ×1, `max_runtime` ×1, `memory_limit` ×1, `max_ticks` ×1

Причины возврата цикла уже централизованы константами STOP_*. Для CLI сохранить строку. Условный кандидат только при типизации результата run(), до этого оставить константы.

- `app/Console/Commands/Process/ProcessDaemonCommand.php:76-77`
- `app/Services/Procurement/Process/Daemons/DaemonLoop.php:34,36,38,40,62,81,95,138,143,146,162-174`

<a id="map-h"></a>

## H. События, проекции и диагностика

### H1 · `App\Enums\Procurement\Process\Projection\TransitionEntityKind`

**Enum** · вхождений 26

`work` ×12, `run` ×4, `control` ×5, `incident` ×5

Запись перехода → выбор reducer и retention. Для SQL-идентификатора `<kind>_id` использовать только закрытое соответствие. Сохранить привязку generation исключительно к work и порядок хеширования.

- `app/Dto/Procurement/Process/Projection/ProjectedEvent.php:19,30`
- `app/Repositories/Procurement/Process/Diagnostics/PipelineDiagnosticsRepository.php:90,108,218`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:163`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:161`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:73-75,82-92,193,208,223,312,400`
- `app/Repositories/Procurement/Process/Projection/TransitionRepository.php:30-53,59-65`
- `app/Repositories/Procurement/Process/Projection/TransitionRetentionRepository.php:28,30,32-33`
- `app/Services/Procurement/Process/Contracts/ProjectionReducer.php:26`
- `app/Services/Procurement/Process/Projection/GovernanceMetricReducer.php:27,38-39`
- `app/Services/Procurement/Process/Projection/MetricProjector.php:51,118`
- `app/Services/Procurement/Process/Projection/ProjectionRebuilder.php:121`
- `app/Services/Procurement/Process/Projection/ProjectionRegistry.php:19,41-47,69,80-84`
- `app/Services/Procurement/Process/Projection/ProjectionRetention.php:41`
- `app/Services/Procurement/Process/Projection/RunMetricReducer.php:30`
- `app/Services/Procurement/Process/Projection/WorkMetricReducer.php:35`

### H2 · `App\Enums\Procurement\Process\Projection\MetricKey`

**Enum** · вхождений 20

`work_transition_total` ×4, `stage_deferred_total` ×4, `run_transition_total` ×4, `control_transition_total` ×4, `incident_transition_total` ×4

Каталог → три reducer, инкремент и rebuild. Сохранить набор и порядок измерений, сериализацию v1 и строковые индексы. Не пересчитывать существующие подписи.

- `app/Dto/Procurement/Process/Projection/MetricDelta.php:12-16`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:131-139,181`
- `app/Services/Procurement/Process/Contracts/ProjectionReducer.php:29`
- `app/Services/Procurement/Process/Projection/GovernanceMetricReducer.php:32,38-39`
- `app/Services/Procurement/Process/Projection/MetricCatalog.php:31-34,41-59,76-84,92-103`
- `app/Services/Procurement/Process/Projection/MetricProjector.php:130`
- `app/Services/Procurement/Process/Projection/ProjectionRebuilder.php:153`
- `app/Services/Procurement/Process/Projection/ProjectionRegistry.php:35-39,78-85`
- `app/Services/Procurement/Process/Projection/RunMetricReducer.php:35,40`
- `app/Services/Procurement/Process/Projection/WorkMetricReducer.php:41,58,62`

### H3 · `App\Enums\Procurement\Process\Projection\ProjectorKey`

**Enum** · вхождений 6

`work_transitions` ×4, `run_transitions` ×1, `governance_transitions` ×1

Имена штатных reducer → реестр и диагностика по `projector_key`. Поддержать динамическую регистрацию и оставить `ProjectionReducer::key()` совместимым.

- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:69,109,163`
- `app/Services/Procurement/Process/Contracts/ProjectionReducer.php:20`
- `app/Services/Procurement/Process/Projection/GovernanceMetricReducer.php:17`
- `app/Services/Procurement/Process/Projection/MetricProjector.php:39,55-61`
- `app/Services/Procurement/Process/Projection/ProjectionRegistry.php:27-32,47,63,84`
- `app/Services/Procurement/Process/Projection/RunMetricReducer.php:20`
- `app/Services/Procurement/Process/Projection/WorkMetricReducer.php:24`

### H4 · `App\Enums\Procurement\Process\Projection\ProjectionMode`

**Есть enum** · вхождений 5 · `app/Enums/Procurement/Process/Projection/ProjectionMode.php`

`active` ×4, `maintenance` ×1

Начальная запись и maintenance → условные обновления поколений и проверка режима. Оставить CAS и maintenance_token.

- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:40,235-236,248,261`

### H5 · `App\Enums\Procurement\Process\Projection\EventCode`

**Есть, без замены** · вхождений 0 · `app/Enums/Procurement/Process/Projection/EventCode.php`

`work.succeeded` ×0, `work.partial` ×0, `work.deferred` ×0, `work.blocked` ×0, `work.failed_item` ×0, `work.cancelled` ×0, `work.superseded` ×0

Уже закрыт и типизирован. Сохранить `forState`, `Ready` → `work.partial`, null для `Admitted` и `Running`. Здесь замена не требуется. Разделять событие, вид сущности и вид outbox.

- `app/Dto/Procurement/Process/Projection/ProcessEventEnvelope.php:19-29,49-61`
- `app/Services/Procurement/Process/Execution/WorkFinalizer.php:194-213`

### H6 · `App\Enums\Procurement\Process\Governance\IncidentState`

**Enum** · вхождений 20

`open` ×7, `acknowledged` ×4, `resolved` ×9

Открытие, подтверждение и снятие инцидента → фильтры, retention и каталог измерений. Сохранить точный порядок в подписи. Отдельно от Ops.

- `app/Repositories/Procurement/Process/Authority/IncidentRepository.php:62-63,76,112,115,122,131-132,150,162,173`
- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:123,162`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:20,27,191`
- `app/Repositories/Procurement/Process/Projection/TransitionRetentionRepository.php:30`
- `app/Services/Procurement/Process/Projection/MetricCatalog.php:28`

### H7 · `App\Services\Ops\Data\IncidentEventType`

**Enum** · вхождений 21

`pending` ×2, `opened` ×4, `escalated` ×4, `relapsed` ×1, `interrupted` ×1, `discarded` ×1, `resolved` ×6, `recovering` ×1, `acknowledged` ×1

Жизненный цикл → подписки и уведомления. Отправлять только `opened`, `escalated`, `resolved` при прежнем режиме. `acknowledged` остаётся событием оператора. Не менять ключ дедупликации.

- `app/Services/Ops/Delivery/DeliverOpsNotifications.php:73,82,85`
- `app/Services/Ops/Delivery/OpsIncidentNotification.php:39,43`
- `app/Services/Ops/IncidentLifecycle.php:61,118-130,147,152,161,164,173,185,190`
- `app/Services/Ops/PlanOpsDeliveries.php:30,36,38-39,54`

### H8 · `App\Services\Ops\Data\DeliveryState`

**Есть enum** · вхождений 18 · `app/Services/Ops/Data/DeliveryState.php`

`pending` ×4, `sending` ×7, `accepted` ×2, `retry_wait` ×4, `ambiguous` ×0, `failed` ×0, `cancelled` ×1

Лизинг доставки и suppression → запись состояния Ops. Для вывода агрегатов действует H9.

- `app/Services/Ops/Delivery/DeliverOpsNotifications.php:83`
- `app/Services/Ops/Delivery/DeliveryOutbox.php:21,36-37,42,53,63,90`
- `app/Services/Ops/PlanOpsDeliveries.php:39-40,46`

### H9 · `App\Services\Ops\Data\DeliveryOutcomeKey`

**Enum** · вхождений 9

`sent` ×2, `suppressed` ×2, `failed` ×2, `retry_wait` ×1, `ambiguous` ×2

Состояние → счётчики доставки. `accepted` выдаёт `sent`, `cancelled` выдаёт `suppressed`. Оставить JSON скалярным.

- `app/Services/Ops/Delivery/DeliverOpsNotifications.php:33-53`
- `app/Services/Ops/Delivery/DeliveryResult.php:32-38`

### H10 · `App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptEvent`

**Enum** · вхождений 45

`attempt_started` ×3, `attempt_denied` ×2, `attempt_completed` ×4, `attempt_failed` ×8, `remote_submitted` ×2, `failover_scheduled` ×3, `retry_scheduled` ×2, `submit_send_denied` ×1, `submit_rejected` ×2, `remote_job_discovered` ×1, `transport_blocked` ×1, `poll_deferred` ×1, `recovery_ttl_expired` ×1, `recovery_receipt_captured` ×1, `stage_blocked` ×4, `validation_blocked` ×5, `stage_failure` ×3, `stage_succeeded` ×1

Точки записи journal → определение события по умолчанию, fingerprint и перечитывание JSONL. Типизировать только машинное поле `event`. Сохранить старые неизвестные значения и алгоритм дедупликации.

- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:122,145,357,492,553,659,676,704`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:398,439,728,773,815,1830,2141`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:274,390,575`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:160,202,230,246-247,343,359,377,403-404,435,568,587,1037,1095-1096,1149,1179,1206,1334,1385,1421,1674,1723,1748,1774`
- `app/Services/Procurement/Extraction/Publication/EstimatePublicationHandler.php:43`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:209-213,295,366-371,483-490`
- `app/Services/Procurement/Screening/ScreeningHandler.php:232,313`

### H11 · `App\Enums\Procurement\Ai\Diagnostics\AnalysisAttemptOutcome`

**Enum** · вхождений 71

`started` ×5, `queued` ×5, `waiting_remote_job` ×4, `completed` ×9, `succeeded` ×5, `failed` ×4, `blocked` ×19, `unknown` ×8, `failover_retry` ×4, `deferred` ×6, `partial` ×2

Политика и вызовы анализа → выбор следующего действия, lifecycle и H10. `partial` сохраняется как результат журнала. Не менять строки `failed_retained`, `completed`, `active`, формат файлов и обработку старых записей.

- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:117,140,351,486,549`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:390,435,724,768,808,1821,2128`
- `app/Services/Procurement/Extraction/Orchestration/EstimateExtractionHandler.php:234,265,380`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:153,200,226,336,354,369,427,467,546,563,579,990,1030,1145,1173,1200,1329,1378,1416,1660,1709,1738,1760-1763,1773`
- `app/Services/Procurement/Extraction/Provider/AnalysisSendPolicy.php:74-76,89,101,117-121`
- `app/Services/Procurement/Extraction/Publication/EstimatePublicationHandler.php:41`
- `app/Services/Procurement/Process/Diagnostics/AnalysisAttemptJournal.php:227,241,257,275,295,370,475-489`
- `app/Services/Procurement/Screening/ScreeningHandler.php:303`

### H12 · `App\Enums\Procurement\ProcurementEventType`

**Есть enum** · вхождений 1 · `app/Enums/Procurement/ProcurementEventType.php`

`discovered` ×0, `revision_published` ×0, `status_changed` ×1, `price_changed` ×0, `dates_changed` ×0, `document_added` ×0, `document_replaced` ×0, `document_removed` ×0, `lot_changed` ×0, `protocol_published` ×0, `clarification_published` ×0, `cancelled` ×0, `restored` ×0, `award_made` ×0, `succeeded` ×0, `ignored` ×0, `document_screened` ×0, `estimate_extracted` ×0

Событие закупки → расчёт срока хранения при смене статуса. В SQL брать только event_type, оставить field и правила извлечения.

- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:272`
- `app/Services/Procurement/Detail/EventJournalProcessor.php:135,154`

### H13 · `App\Services\Ops\Data\Severity`

**Есть enum** · вхождений 3 · `app/Services/Ops/Data/Severity.php`

`warning` ×0, `critical` ×3

Снимок события → приоритет очереди и представление оповещения. Сохранить строку в JSON и сравнение для critical.

- `app/Services/Ops/Delivery/DeliveryOutbox.php:22,45`
- `app/Services/Ops/Delivery/OpsIncidentNotification.php:36`

### H14 · `App\Services\Ops\Data\CheckCode`

**Enum** · вхождений 17

`T02` ×5, `T03` ×3, `T04` ×3, `T05` ×1, `T06` ×1, `T07` ×3, `T14` ×1

Правила и сборщики → fingerprint, подтверждения и формат уведомления. Две области T04 различаются наличием stage. Сохранить регистр, ведущий ноль и прежние числа подтверждений.

- `app/Services/Ops/Checks/Measurements.php:48,59,71`
- `app/Services/Ops/Checks/PipelineBalance.php:190`
- `app/Services/Ops/Checks/Rules.php:21,32,50,56,69,72,90`
- `app/Services/Ops/Data/CheckResult.php:31-44,48-55`
- `app/Services/Ops/Delivery/OpsIncidentNotification.php:65-66`
- `app/Services/Ops/Supervisor.php:114`

### H15 · `App\Services\Ops\Data\BalanceIssue`

**Enum · Условно** · вхождений 28

`no_estimates_30m` ×1, `missing_lane` ×1, `lane_over_capacity` ×1, `blocked_without_output` ×1, `blocked_exceed_output` ×1, `expired_lease` ×1, `no_progress_30m` ×1, `queue_age_30m` ×1, `queue_depth` ×1, `errors_ge_10pct` ×1, `retries_ge_20pct` ×1, `browsehub_failures` ×1, `no_live_profiles` ×1, `no_new_procurements` ×1, `no_document_links` ×1, `no_source_capacity` ×1, `source_slots_waiting_prepare` ×1, `source_slots_waiting_screening` ×1, `pending_download_without_output` ×1, `handler_version_mismatch` ×1, `max_downloaded` ×2, `max_prepared` ×1, `download_bytes` ×2, `prepare_bytes` ×2, `check_cleanup` ×1

Условия T14 → список issues и diagnostic_code. Сохранить порядок и соединение через запятую, null при отсутствии проблем. Четыре кода лимитов поступают из ключей карты. Не менять одноимённые ключи счётчиков.

- `app/Services/Ops/Checks/PipelineBalance.php:77,93,95,98,100,103,106,108,111,114,117,120,123,126,130-133,137,165-178,188-192`
- `app/Services/Ops/Data/CheckResult.php:55`

### H16 · `App\Services\Ops\Data\CheckDiagnostic`

**Enum · Условно** · вхождений 5

`disk_unavailable` ×1, `hysteresis` ×1, `paused_or_held` ×1, `insufficient_ready` ×1, `warming_up` ×1

Причины T03 и T07 → поле diagnostic_code результата. Оставить null для штатной ветви. Для T14 действуют составные строки H15.

- `app/Services/Ops/Checks/Rules.php:21,39,83,85-86`
- `app/Services/Ops/Data/CheckResult.php:48-55`

<a id="map-i"></a>

## I. Состояния и переходы Process

### I1 · `App\Enums\Procurement\Process\Core\WorkState`

**Есть enum** · вхождений 470 · `app/Enums/Procurement/Process/Core/WorkState.php`

`ready` ×44, `admitted` ×45, `running` ×82, `deferred` ×56, `blocked` ×67, `succeeded` ×46, `failed_item` ×61, `cancelled` ×36, `superseded` ×33

Смена состояния work → проверка lease, диагностика, удержания и агрегаты. Типизировать фильтры по work, включая previous_state/new_state для work и вычисляемое поле execution_state для AnalysisRun. Не менять алиасы, ключи агрегатов и приоритет ветвей CASE.

- `app/Console/Commands/Process/ProcessQuarantineCommand.php:31`
- `app/Console/Commands/Process/ProcessRunStatusCommand.php:57-59`
- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:1380`
- `app/Repositories/Procurement/Ai/AnalysisDocumentResultRepository.php:118`
- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:21,23,31,93,182`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:329,335,344,385,392,565`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:36,53,56,203,230,248-249,298-302,348,350-353,419`
- `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:33,117`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:1000`
- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:139`
- `app/Repositories/Procurement/Ai/Execution/AnalysisWorkRepository.php:65,67,81,90,103`
- `app/Repositories/Procurement/Ai/OutputStorageRepository.php:114`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:32,274`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:194,400`
- `app/Repositories/Procurement/BrowseHub/AgeltoProcessCoreTaskGate.php:80-81`
- `app/Repositories/Procurement/BrowseHub/BrowseHubTaskRepository.php:47,214,253,317`
- `app/Repositories/Procurement/BrowseHub/BrowseHubWorkRepository.php:26,50,124,129`
- `app/Repositories/Procurement/BrowseHub/DesktopQueueReadRepository.php:30`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php:178`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:114,289,361`
- `app/Repositories/Procurement/Crawler/RefreshRepository.php:91,127`
- `app/Repositories/Procurement/Crawler/StatusFinalizer.php:49`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:44,54`
- `app/Repositories/Procurement/Document/Admission/ResumeBudget.php:20`
- `app/Repositories/Procurement/Document/ArtifactGcRepository.php:186,188,213,233,236`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:48-49,79-80,205,305`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:360,370,408,411,414`
- `app/Repositories/Procurement/Document/DocumentActionRepository.php:37,39`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:189,197-198,202,216,229,330,442,571,573,585`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php:59`
- `app/Repositories/Procurement/Document/DownloadStorageRepository.php:52`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:78,82,170`
- `app/Repositories/Procurement/Document/PrepareFinalizer.php:124`
- `app/Repositories/Procurement/Document/PrepareStorageRepository.php:62`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:185`
- `app/Repositories/Procurement/Document/StorageCapacityRepository.php:240,264,331,350`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:170`
- `app/Repositories/Procurement/Estimate/EstimateTableRepository.php:45-46,97,124`
- `app/Repositories/Procurement/Estimate/PipelineQueueReadRepository.php:80-85,92,94,113-118,121,134,136`
- `app/Repositories/Procurement/Network/AdapterHealthSqlHelper.php:83,296,299`
- `app/Repositories/Procurement/Network/OwnerFenceRepository.php:55`
- `app/Repositories/Procurement/Process/Authority/AuthorityRepository.php:217,321`
- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:59,61,95,98-99`
- `app/Repositories/Procurement/Process/Diagnostics/PipelineDiagnosticsRepository.php:24,92-93,109,158,220`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessHealthReadRepository.php:16,49`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:39,48,100-101,108-111,113-114,117-118,163`
- `app/Repositories/Procurement/Process/Diagnostics/QuarantineReadRepository.php:15,25`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:152,161,177,199,206`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:312`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:41,61,81,92,193,218`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:207,290,292,332,341,344,419-420,507,633`
- `app/Repositories/Procurement/Process/Projection/RunReadRepository.php:188`
- `app/Repositories/Procurement/Process/Projection/TransitionRepository.php:25,53`
- `app/Repositories/Procurement/Process/Projection/TransitionRetentionRepository.php:12`
- `app/Repositories/Procurement/Process/Work/AdmissionRepository.php:56-57,131,141,441,451,512,531,592,595`
- `app/Repositories/Procurement/Process/Work/IntentRepository.php:74,149`
- `app/Repositories/Procurement/Process/Work/OutboxRepository.php:276,294-295`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:291,294`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:88,90,222,229,488,492,496`
- `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php:101,185,191`
- `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:63,71,273,277,344,379`
- `app/Repositories/Procurement/Proxy/ProxyPoolRepository.php:25,34-36,48`
- `app/Services/Ops/Checks/PipelineMeasurements.php:73`
- `app/Services/Procurement/Acquisition/Diagnostics/BlockedBrowserUploads.php:27`
- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:103,142,146,148,152`
- `app/Services/Procurement/Analysis/Recovery/ProviderRecoverySchedule.php:86,122,188,191,242`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:83,137,482`
- `app/Services/Procurement/Network/NetworkOwnerFence.php:76`
- `app/Services/Procurement/Network/ProxySlotLedger.php:36,45-47,63,87,106,117,128`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:368,489,550,554,845,851,857`

### I2 · `App\Enums\Procurement\Process\Governance\IntentState`

**Есть enum** · вхождений 82 · `app/Enums/Procurement/Process/Governance/IntentState.php`

`pending` ×25, `active` ×35, `terminal` ×22

Создание и переключение намерений → допуск, восстановление и GC. Сохранить IS DISTINCT FROM и условия для отсутствующего intent.

- `app/Repositories/Ops/PipelineReadRepository.php:32`
- `app/Repositories/Procurement/Ai/Batch/DirectBatchRepository.php:1003`
- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:142`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:362`
- `app/Repositories/Procurement/Crawler/DetailFinalizer.php:196,206`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:268,273,294,298`
- `app/Repositories/Procurement/Crawler/RefreshRepository.php:72,77,82,91,113,121,127,155`
- `app/Repositories/Procurement/Crawler/StatusFinalizer.php:70,78`
- `app/Repositories/Procurement/Document/Admission/DetachedDemand.php:22,29`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:42`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:313,363,402`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:66`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:74,81`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:75,160,162,215,259,261,336,352,412,495,499,505,606`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php:79-80`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:73`
- `app/Repositories/Procurement/Process/Authority/AuthorityRepository.php:253,258,371,376`
- `app/Repositories/Procurement/Process/Diagnostics/ProcessLedgerReadRepository.php:105`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:203`
- `app/Repositories/Procurement/Process/Work/AdmissionRepository.php:58`
- `app/Repositories/Procurement/Process/Work/IntentRepository.php:37-38,69-70,74,77,102,110,130,208`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:445`
- `app/Services/Procurement/Network/ProxySlotLedger.php:49`

### I3 · `App\Enums\Procurement\Process\Core\AdmissionGroupState`

**Enum** · вхождений 34

`admitted` ×14, `running` ×12, `released` ×8

Захват и освобождение группы → сверка состава и лимитов. В prc_process_reservations допускается только пара admitted/running, при освобождении строки удаляются. Не переносить сюда статусы B4.

- `app/Repositories/Procurement/Estimate/PipelineQueueReadRepository.php:42`
- `app/Repositories/Procurement/Process/Authority/AuthorityRepository.php:237,353,417`
- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:63,87,109,113`
- `app/Repositories/Procurement/Process/Authority/LaneRepository.php:84`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:488`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:144,275,316,333,345,370`
- `app/Repositories/Procurement/Process/Support/SubjectRowLoader.php:270,510`
- `app/Repositories/Procurement/Process/Work/AdmissionRepository.php:578,586`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:248`
- `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php:362`
- `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:242-243,290-291,295,345,351`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:86,140,484`
- `app/Services/Procurement/Network/NetworkOwnerFence.php:80`

### I4 · `App\Enums\Procurement\Process\Outcomes\AttemptTerminalKind`

**Enum** · вхождений 18

`blocked` ×4, `deferred` ×5, `succeeded` ×1, `partial` ×1, `failed_item` ×2, `interrupted` ×2, `cancelled` ×1, `superseded` ×2

Финализация попытки → terminal_kind, причины освобождения и диагностика. `partial` у попытки оставляет работу готовой. Канал release_reason также принимает причины без завершённой попытки.

- `app/Dto/Procurement/Process/Outcomes/FinalizationDecision.php:18-21`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:110-111`
- `app/Repositories/Procurement/Process/Diagnostics/AttemptFailureRepository.php:42`
- `app/Repositories/Procurement/Process/Diagnostics/WorkChainReadRepository.php:285,303`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:215`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:185,305-307,317,413,423,435,447,460,484,495,505,522,532`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:235`
- `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php:196,201`
- `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:237-244`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:567`

### I5 · `App\Enums\Procurement\Process\Outcomes\QuarantineTier`

**Enum** · вхождений 8

`structural` ×3, `auto_retry_exhausted` ×3, `resource_limit` ×2

Классификатор → подсказка, карантин и фильтр ручного повтора. Сохранить nullable tier, независимые error_code, failure class и текст оператора.

- `app/Console/Commands/Process/ProcessQuarantineCommand.php:27-34`
- `app/Repositories/Procurement/Process/Diagnostics/AttemptFailureRepository.php:61-69,119-122`
- `app/Repositories/Procurement/Process/Diagnostics/QuarantineReadRepository.php:14-16,22-25`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:400,496`
- `app/Services/Procurement/Process/Diagnostics/WorkChainDiagnostics.php:378,406`
- `app/Services/Procurement/Process/Execution/FailurePolicy.php:40,43,50-51,57,63,68-70`

### I6 · `App\Enums\Procurement\Process\Outcomes\ClaimStatus`

**Есть enum** · вхождений 4 · `app/Enums/Procurement/Process/Outcomes/ClaimStatus.php`

`claimed` ×0, `stale_delivery` ×0, `duplicate_delivery` ×0, `paused` ×0, `handler_held` ×0, `capacity_wait` ×2, `claim_expired` ×2, `work_terminal` ×0, `invariant_violation` ×0

Claim → release и код перехода. `claim_expired` при чтении bool — SQL-алиас. `capacity_wait` при admitted → admitted не подлежит проекции. Сохранить фильтр и в метриках.

- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:161`
- `app/Repositories/Procurement/Process/Projection/ProjectionRepository.php:312`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:319,350,358`
- `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php:356`

### I7 · `App\Enums\Procurement\Process\Outcomes\TransitionReason`

**Enum · Условно** · вхождений 21

`input_invalidated` ×2, `cancelled` ×5, `manual_retry` ×2, `claim_redelivery` ×1, `control_released` ×1, `provider_outcome_verified` ×1, `provider_result_lost` ×1, `provider_logical_retry` ×1, `manual_acknowledge` ×1, `agenthub_webhook` ×1, `direct_batch` ×1, `llm_routes_restored` ×1, `desktop_download_uploaded` ×1, `desktop_download_failed` ×1, `adapter_validation_reset` ×1

Фиксированные причины мутаций, пробуждения и действий оператора → запись перехода. Дополнительно собирать `manual_` + C6 и `<stage>_policy_reviewed` из C1. Поле reason_code также принимает C8, C9, I6, I14, старые строки и null. Не менять ключ JSON `manual_retry` и значение work.state в том же SQL.

- `app/Dto/Procurement/Process/Governance/TransitionData.php:17-22`
- `app/Repositories/Procurement/Network/AdapterHealthRepository.php:274`
- `app/Repositories/Procurement/Process/Authority/ControlRepository.php:153`
- `app/Repositories/Procurement/Process/Authority/IncidentRepository.php:133`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:382,431,518`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:98,222,253,299,312,492,508`
- `app/Repositories/Procurement/Process/Work/WorkStoreRepository.php:185,210`
- `app/Services/Procurement/Analysis/Recovery/DeclareProviderLoss.php:153`
- `app/Services/Procurement/BrowseHub/AgeltoProcessCoreTaskObserver.php:67,86`
- `app/Services/Procurement/Extraction/Batch/DirectBatchProcessWake.php:150`
- `app/Services/Procurement/Extraction/Provider/AgentHubProcessWake.php:68`
- `app/Services/Procurement/Extraction/Provider/ProcessLlmIncidentGateway.php:70`

### I8 · `App\Enums\Procurement\Process\Core\DiscoveryOutcome`

**Есть enum** · вхождений 42 · `app/Enums/Procurement/Process/Core/DiscoveryOutcome.php`

`collecting` ×26, `complete` ×10, `incomplete` ×6

Открытие и закрытие discovery → чтение состояния run и переходы. Для доказательства обхода отдельный набор I9.

- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:132,191,198,213`
- `app/Repositories/Procurement/Ai/Execution/PreparedAnalysisQuery.php:138`
- `app/Repositories/Procurement/Crawler/ListingCoverageRepository.php:112`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:370-371,379`
- `app/Repositories/Procurement/Crawler/RefreshRepository.php:199,205-206`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:52,85`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:381,406`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:31`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:45,390,492,733,739-740`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:77`
- `app/Repositories/Procurement/Process/Projection/RunStoreRepository.php:44,56,73,81-82,92-93,102-103`
- `app/Repositories/Procurement/Process/Projection/TransitionRetentionRepository.php:33`
- `app/Repositories/Procurement/Process/Work/WorkMutationRepository.php:297,299`
- `app/Services/Procurement/Acquisition/Orchestration/AcquisitionScheduler.php:152-153,160`

### I9 · `App\Enums\Procurement\Crawler\ListingProofOutcome`

**Enum** · вхождений 38

`page` ×3, `pass` ×5, `split` ×3, `observed` ×8, `complete` ×8, `incomplete` ×11

ListingReceipt и финализатор → проверка terminal_proof и покрытие. `TerminalProof` описывает признак конца страницы. Сохранить долг по observed/incomplete и точный формат JSON.

- `app/Dto/Procurement/Acquisition/Listing/ListingReceipt.php:23-24`
- `app/Repositories/Procurement/Crawler/ListingCoverageRepository.php:20-21,24-25,36`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:185,192,200,205,208,216,228,231,233,235,238,363`
- `app/Repositories/Procurement/Crawler/ListingStoreRepository.php:59`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:128-129,142,145`

### I10 · `App\Enums\Procurement\Process\Core\RunKind`

**Есть enum** · вхождений 10 · `app/Enums/Procurement/Process/Core/RunKind.php`

`profile` ×1, `schedule` ×0, `manual` ×9, `recovery` ×0, `eval` ×0

Вид запуска → доступ к документам и повторная подготовка. Здесь только условия kind запуска. Сохранить ограничения requested_by и trigger_key.

- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:132`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:51,77,84`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:376`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:30,47`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:44,389,491`
- `app/Repositories/Procurement/Process/Projection/RunStoreRepository.php:35-46`

### I11 · `App\Enums\Procurement\Process\Core\AccountingRole`

**Есть enum** · вхождений 6 · `app/Enums/Procurement/Process/Core/AccountingRole.php`

`required` ×6, `observes` ×0

Вставка связи → расчёт обязательного состава и retention. При конфликте роль required имеет приоритет.

- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:366`
- `app/Repositories/Procurement/Process/Projection/RunReadRepository.php:187`
- `app/Repositories/Procurement/Process/Projection/TransitionRetentionRepository.php:35`
- `app/Repositories/Procurement/Process/Work/WorkFinalizationRepository.php:585`
- `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:232`

### I12 · `App\Enums\Procurement\Process\Core\RunWorkRelation`

**Есть enum** · вхождений 1 · `app/Enums/Procurement/Process/Core/RunWorkRelation.php`

`created` ×1, `discovered` ×0, `observes` ×0

Передача вида связи → фильтр created. Оставить SQL-алиас и JSON-ключ агрегата. `observes` в I11 относится к другой колонке.

- `app/Repositories/Procurement/Process/Projection/RunReadRepository.php:150`
- `app/Repositories/Procurement/Process/Work/WorkStoreSqlHelper.php:220-233`

### I13 · `App\Enums\Procurement\Process\Core\SubjectKind`

**Есть enum** · вхождений 43 · `app/Enums/Procurement/Process/Core/SubjectKind.php`

`prc_crawl_blocks` ×0, `prc_procurements` ×15, `prc_documents` ×22, `prc_document_versions` ×6, `prc_analysis_runs` ×0, `prc_analysis_windows` ×0

Строки в колонке subject_kind → проверка субъекта intent. Совпадающие имена таблиц и внешние ключи не типизировать по этому перечню.

- `app/Repositories/Procurement/Ai/DocumentAnalysisRequestRepository.php:141`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:362`
- `app/Repositories/Procurement/Crawler/ListingFinalizer.php:267,286,297`
- `app/Repositories/Procurement/Crawler/ListingStoreRepository.php:248`
- `app/Repositories/Procurement/Crawler/RefreshRepository.php:71,76,81,90,112,120,126,155`
- `app/Repositories/Procurement/Crawler/StatusFinalizer.php:69`
- `app/Repositories/Procurement/Document/Admission/DetachedDemand.php:22`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:312,362,367,382,403-404`
- `app/Repositories/Procurement/Document/DocumentAccessReadRepository.php:68,102`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:72,80`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:74,159,161,258,260,335,352,412,448,494,499,606`
- `app/Repositories/Procurement/Document/DownloadFinalizer.php:80`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:74-75`
- `app/Repositories/Procurement/Process/Projection/PlatformMetricsReadRepository.php:201`
- `app/Repositories/Procurement/Process/Work/IntentRepository.php:73,100-104`

### I14 · `App\Enums\Procurement\Process\Governance\IncidentKind`

**Enum · Условно** · вхождений 9

`handler_hold` ×1, `provider_unknown_linkage_missing` ×2, `admission_membership_mismatch` ×1, `projection_schema_error` ×1, `outbox_quarantine` ×1, `queue_schema_unsupported` ×1, `llm_all_routes_exhausted` ×1, `adapter_contract_held` ×1

Штатные источники инцидентов → kind и reasonCode перехода. Вход допускает другие значения, в том числе коды инвариантов. Не менять fingerprint, `scope_key` инцидента и данные журнала.

- `app/Repositories/Procurement/Network/AdapterHealthRepository.php:175`
- `app/Repositories/Procurement/Process/Authority/IncidentRepository.php:40,52,61-66,77`
- `app/Repositories/Procurement/Process/Projection/RecoveryRepository.php:471,614`
- `app/Services/Procurement/Extraction/Provider/ProcessLlmIncidentGateway.php:49`
- `app/Services/Procurement/Process/Daemons/OutboxDelivery.php:105`
- `app/Services/Procurement/Process/Daemons/RecoveryReconciler.php:435`
- `app/Services/Procurement/Process/Execution/WorkRunner.php:283`

### I15 · `App\Enums\Procurement\Process\Governance\InvariantKind`

**Есть enum** · вхождений 7 · `app/Enums/Procurement/Process/Governance/InvariantKind.php`

`invariant_group_membership` ×1, `invariant_dispatch_generation` ×1, `invariant_work_state` ×1, `invariant_attempt_state` ×1, `invariant_released_members` ×1, `invariant_lane_outstanding` ×1, `invariant_lane_running` ×1

SQL выдаёт коды проверок → разбор результата. Сохранить порядок и отдельную трактовку группы и резервов.

- `app/Repositories/Procurement/Process/Authority/InvariantRepository.php:92,94-95,97,106,116-117,132`

<a id="map-j"></a>

## J. Документы, анализ и контекст LLM

### J1 · `App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep`

**Есть enum** · вхождений 8 · `app/Enums/Procurement/Analyzers/Estimate/EstimatePromptStep.php`

`extraction:global` ×0, `extraction:discovery` ×1, `extraction:rows` ×1, `extraction:column_mapper` ×2, `extraction:attached_full` ×1, `extraction:repair` ×3

Подсказка → сопоставление шага у анализатора и стратегии исправления. Формат ключа включает двоеточие. Не менять текст и версию промпта.

- `app/Services/Procurement/Analyzers/Estimate/Core/EstimateAnalyzer.php:81,86,91,96`
- `app/Services/Procurement/Extraction/Orchestration/AttachedEstimateContract.php:138`
- `app/Services/Procurement/Extraction/Orchestration/Repair/WindowRepairPlanner.php:97`
- `app/Services/Procurement/Extraction/Tracks/HybridExcelTrack.php:225`
- `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php:30`

### J2 · `App\Enums\Procurement\Ai\TaskPurpose`

**Есть enum** · вхождений 22 · `app/Enums/Procurement/Ai/TaskPurpose.php`

`screening` ×4, `discovery` ×4, `rows` ×3, `repair` ×3, `column_mapper` ×5, `attached_full` ×3

Назначение задачи → идентичность, приоритет, валидация и разрешение batch. Выделить случаи из текущего enum. Поле `validation_mode` и ключи prompt не менять. Учитывать расширения J3.

- `app/Dto/Procurement/Ai/Execution/AnalysisRunSnapshot.php:45,63,89`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubWireCodec.php:86,116,255-257`
- `app/Services/Procurement/ControLlm/Rules/AgeltoPurposeAliasResolver.php:19,23`
- `app/Services/Procurement/Extraction/Batch/DirectBatchPolicy.php:68`
- `app/Services/Procurement/Extraction/Tracks/HybridExcelTrack.php:262,285`
- `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php:28`

### J3 · `App\Enums\Procurement\Ai\Execution\EscalatedPurpose`

**Enum** · вхождений 22

`screening:second_opinion` ×11, `extraction:second_opinion` ×9, `extraction:repair_escalated` ×2

Значение taskPurpose в wire → сопоставление с J4. Сохранить регистр и двоеточие. Не расширять TaskPurpose::cases(), перебираемый для обычных задач.

- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:849-851`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubWireCodec.php:86,255,257`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:95`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:267`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:292,1273-1274`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:159,193,263-264,311-312`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:352`
- `app/Services/Procurement/Extraction/Provider/LegacyAttachmentTransport.php:281`

### J4 · `App\Enums\Procurement\Ai\Execution\FailoverScope`

**Enum** · вхождений 31

`screening_second_opinion` ×13, `extraction_second_opinion` ×9, `extraction_repair` ×9, `column_mapper` ×0

Нормализация J3 → сохранённый контекст, разрешение повторного запроса и хеш. `column_mapper` приходит из J2. Сохранить пустую строку по умолчанию, алиасы с подчёркиванием и порядок выбора контекста.

- `app/Dto/Procurement/Ai/Execution/AnalysisRunSnapshot.php:52`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:829,833,845-854,897`
- `app/Repositories/Procurement/Ai/ScreeningFinalizer.php:122`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:90-91,95`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:268`
- `app/Services/Procurement/Extraction/Provider/AgentHubAsyncGeneration.php:1273-1274`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:263-264,268`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:96-97,353-354`
- `app/Services/Procurement/Proxyma/Caller/CallerExecutionPort.php:439`
- `app/Services/Procurement/Screening/ScreeningHandler.php:364,379`

### J5 · `App\Enums\Procurement\Ai\Execution\UploadEscalationMode`

**Enum** · вхождений 13

`repair_escalated` ×5, `second_opinion` ×8

Checkpoint загрузки → возобновление и выбор J4. Разрешить null. `second_opinion` как ключ вложенного JSON оставить строкой.

- `app/Dto/Procurement/Ai/Extraction/AttachedDocumentUpload.php:35,40`
- `app/Services/Procurement/Extraction/Legacy/AttachedWorkRecovery.php:90-91,246,309`
- `app/Services/Procurement/Extraction/Provider/AnalysisCallCoordinator.php:156,268`
- `app/Services/Procurement/Extraction/Provider/AnalysisProviderSendGate.php:96-97,353-354`
- `app/Services/Procurement/Extraction/Provider/LegacyAttachmentTransport.php:278`

### J6 · `App\Dto\Procurement\Ai\Execution\InteractionScope`

**VO** · вхождений 16

`screening` ×2, `discovery` ×9, `work:` ×5

Фабрики для screening, discovery и `work:<workId>` → lookup взаимодействия. Сохранить исключение screening, legacy-вариант ключа без catalogAccountId, NUL-разделители и текущее хеширование.

- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:428,516,520,582,594,672,675`
- `app/Services/Procurement/Extraction/Orchestration/AnalysisGeneration.php:409,1468,1496,1523,1538`

### J7 · `App\Enums\Procurement\Ai\Execution\RuntimeNamespace`

**Enum** · вхождений 20

`llm_doc_routing_inputs` ×2, `llm_run_extraction_context` ×2, `llm_run_column_mapper_context` ×2, `llm_run_gemini_interaction` ×1, `llm_gemini_file_poll` ×1, `llm_work_failover` ×2, `llm_work_capacity_epoch` ×1, `hybrid_excel_result` ×1, `hybrid_excel_escalation` ×1, `llm_run_repair_state` ×2, `llm_doc_repair_state` ×1, `llm_work_escalated_context` ×2, `llm_run_second_opinion` ×2

Константы репозитория → SQL восстановления и исключения из удаления. Внутри ограничить допустимые значения по владельцу run, work и document version. Сохранить namespace каждого вызова. Внешний generic API может остаться строковым.

- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:40,42,44,46,48,50,52,54,56,60,62,64,66`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:36-41,51-63,119-126,166-172,181-192,269,272`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:108,113,130`

### J8 · `App\Enums\Procurement\Ai\AnalysisRunRole`

**Есть enum** · вхождений 17 · `app/Enums/Procurement/Ai/AnalysisRunRole.php`

`default` ×11, `candidate` ×6

Вид анализа → выбор current/candidate, условия publication и retention. У candidate отдельные условия привязки версии.

- `app/Repositories/Procurement/Ai/AnalysisRepository.php:136,431,487`
- `app/Repositories/Procurement/Ai/AnalysisRequestRepository.php:35,38`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:21,350,389,394,400`
- `app/Repositories/Procurement/Ai/Execution/WorkFailureSql.php:16`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:262`
- `app/Repositories/Procurement/Ai/PublicationRepository.php:58,67`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:319,397`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:69`
- `app/Repositories/Procurement/Process/Projection/RecoveryQueryRepository.php:127,137`

### J9 · `App\Enums\Procurement\Ai\AnalysisInputMode`

**Есть enum** · вхождений 7 · `app/Enums/Procurement/Ai/AnalysisInputMode.php`

`windowed_structured` ×3, `attached_document_dialogue` ×4

Снимок входа → разбор payload, выбор драйвера и eval. Сохранить алиасы назначения и отсутствие поля. В ControLlmGateway явно допускается ещё `text`, оставить его отдельным значением внешнего контракта.

- `app/Services/Procurement/Analyzers/Estimate/Eval/LiveEvalPredictionGateway.php:55,69,139`
- `app/Services/Procurement/Analyzers/Estimate/Eval/StandaloneLlmCallRunner.php:186`
- `app/Services/Procurement/ControLlm/AgentHub/AgentHubProviderDriver.php:145`
- `app/Services/Procurement/ControLlm/Rules/AgeltoPurposeAliasResolver.php:23`
- `app/Services/Procurement/Discovery/AgentHub/ControLlmGateway.php:42`

### J10 · `App\Enums\Procurement\Ai\AnalysisStep`

**Есть enum** · вхождений 9 · `app/Enums/Procurement/Ai/AnalysisStep.php`

`screening` ×9, `extraction` ×0

Запись результата → фильтр `prc_ai_analyses.step`. Сохранить область действия superseded_at.

- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:203,210`
- `app/Repositories/Procurement/Ai/AnalysisResultProjectionRepository.php:30,140`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:76,148`
- `app/Repositories/Procurement/Ai/Reuse/AnalysisReuseRepository.php:95`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:394`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:25,72`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:119`

### J11 · `App\Enums\Procurement\Ai\Execution\PublicationStatus`

**Enum** · вхождений 23

`published` ×15, `unpublished` ×8

Публикация, переключение кандидата и ремонт → доступ к результату и удержание. Не путать с состоянием work стадии publication и датой публикации RSS.

- `app/Repositories/Procurement/Ai/AnalysisPromotionRepository.php:69`
- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:25`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:145,456`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:348`
- `app/Repositories/Procurement/Ai/AssembledRepairRepository.php:137`
- `app/Repositories/Procurement/Ai/Execution/CandidateAnalysisRepository.php:46`
- `app/Repositories/Procurement/Ai/PipelineRunStateRepository.php:262`
- `app/Repositories/Procurement/Ai/PublicationRepository.php:61,80,95`
- `app/Repositories/Procurement/Ai/Reuse/AnalysisReuseRepository.php:64,130,246-247`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:20`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:339,397`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:69`
- `app/Repositories/Procurement/Estimate/Dedup/EstimateSiblingRepository.php:32`
- `app/Repositories/Procurement/Estimate/EstimateComparisonRepository.php:54`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:168`

### J12 · `App\Enums\Procurement\Ai\ScreeningDisposition`

**Есть enum** · вхождений 28 · `app/Enums/Procurement/Ai/ScreeningDisposition.php`

`extract` ×7, `retain` ×6, `review` ×7, `ignore` ×8

Правила screening → фильтры UI-запросов, повторное использование, retention и выбор очереди. Не расширять набор разрешённых комбинаций с J13 и J14.

- `app/Repositories/Procurement/Ai/AnalysisReadRepository.php:204,211`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:486`
- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:71,143,348`
- `app/Repositories/Procurement/Ai/Execution/ExtractionQueueGroup.php:31`
- `app/Repositories/Procurement/Ai/Reuse/AnalysisReuseRepository.php:56,58,129`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:20`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:338`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:162`
- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:56,62-63,169,180`
- `app/Services/Procurement/Screening/ScreeningPolicy.php:31-37,75`

### J13 · `App\Enums\Procurement\Ai\ScreeningDecisionReason`

**Есть enum** · вхождений 3 · `app/Enums/Procurement/Ai/ScreeningDecisionReason.php`

`ignore_rule` ×1, `low_confidence` ×0, `borderline_confidence` ×0, `unknown_type` ×1, `known_type_no_analyzer` ×1, `analyzer_available` ×0

Решение политики → повторная проверка в GC. Прежние схемы и неизвестные значения должны оставлять данные защищёнными.

- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:62`
- `app/Services/Procurement/Screening/ScreeningPolicy.php:31-37,75`

### J14 · `App\Enums\Procurement\Ai\AiDocumentType`

**Есть enum** · вхождений 12 · `app/Enums/Procurement/Ai/AiDocumentType.php`

`estimate` ×7, `tech_spec` ×1, `contract_draft` ×1, `protocol` ×1, `unknown` ×2

Проекция → отбор смет и проверка удаления. Поле назначения LLM с `any` имеет другую семантику.

- `app/Console/Commands/Procurement/Ai/SelectHardEstimatesBenchmarkCommand.php:70`
- `app/Repositories/Procurement/Ai/AnalysisRepository.php:489`
- `app/Repositories/Procurement/Ai/AnalysisResultProjectionRepository.php:30-31,53`
- `app/Repositories/Procurement/Ai/Benchmark/HardEstimateCandidateRepository.php:65`
- `app/Repositories/Procurement/Ai/Execution/ExtractionQueueGroup.php:30`
- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:54-55,180-181`
- `app/Services/Procurement/Screening/ScreeningPolicy.php:35,92`

### J15 · `App\Enums\Procurement\Ai\EstimateCardinality`

**Есть enum** · вхождений 7 · `app/Enums/Procurement/Ai/EstimateCardinality.php`

`none` ×3, `single` ×2, `multiple` ×2, `unknown` ×0

Правила результата → проверка кандидата и удержание. Не выводить из одного document_type и не терять unknown.

- `app/Dto/Procurement/Ai/Screening/ScreeningBaseRulesV1.php:24,28,32`
- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:60,72,94,182-183`

### J16 · `App\Enums\Procurement\Ai\AnalysisTrack`

**Есть enum** · вхождений 21 · `app/Enums/Procurement/Ai/AnalysisTrack.php`

`track_1_native` ×6, `track_2a_hybrid_excel` ×3, `track_2a_smeta_ru_structured` ×3, `track_2b_excel_llm` ×2, `track_3_llm` ×2, `non_estimate` ×5

Назначение маршрута → ограничения, проверка повтора и аналитика. Не менять порядок треков, их JSON и default для non_estimate.

- `app/Dto/Procurement/Ai/Execution/CanonicalEstimateDocument.php:318,606,612`
- `app/Repositories/Procurement/Estimate/EstimatePipelineReadRepository.php:45-50`
- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:65,100`
- `app/Services/Procurement/Extraction/Verification/ReaskPolicy.php:43-45`
- `app/Services/Procurement/Screening/ComplexityGuard.php:36,38,40,42,44,46`

### J17 · `App\Enums\Procurement\Document\DocumentStatus`

**Есть enum** · вхождений 61 · `app/Enums/Procurement/Document/DocumentStatus.php`

`discovered` ×2, `downloaded` ×7, `expanded` ×15, `prepared` ×24, `deduplicated_sibling` ×4, `unprocessable` ×9

Дедупликация и подготовка → выдача, архивы, GC и диагностика. Сохранить разницу между статусом документа, результатом подготовки и статусом версии.

- `app/Repositories/Procurement/Ai/AnalysisRunReadRepository.php:189`
- `app/Repositories/Procurement/Ai/Execution/PreparedAnalysisQuery.php:135`
- `app/Repositories/Procurement/Document/Admission/DocumentHolds.php:17`
- `app/Repositories/Procurement/Document/Admission/ResumeBudget.php:23`
- `app/Repositories/Procurement/Document/ArtifactRepairRepository.php:81`
- `app/Repositories/Procurement/Document/BlobRetentionRepository.php:52,80,199,203,255,281,319,338,342-343,350,356,385,390`
- `app/Repositories/Procurement/Document/Dedup/DocumentSiblingRepository.php:117,147,151`
- `app/Repositories/Procurement/Document/DocumentCatalogRepository.php:131,135`
- `app/Repositories/Procurement/Document/DocumentVersionRepository.php:94,98`
- `app/Repositories/Procurement/Document/DocumentWorkRepository.php:190,203-204,292,302,549`
- `app/Repositories/Procurement/Document/EvictedDocumentRepository.php:20,88,162`
- `app/Repositories/Procurement/Document/PrepareFinalizer.php:278,300,397`
- `app/Repositories/Procurement/Document/Storage/DocumentBackpressure.php:25`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:86,89-90,131,136`
- `app/Services/Procurement/Document/Retention/BlobRetentionPolicy.php:192-193,205,211,218,221`

### J18 · `App\Enums\Procurement\Document\RepresentationKind`

**Есть enum** · вхождений 40 · `app/Enums/Procurement/Document/RepresentationKind.php`

`pdf` ×0, `pdf_ocr` ×0, `text` ×11, `text_grid` ×17, `structured_xml` ×12, `pdf_alt` ×0

Записанный вид представления → выбор по приоритету, повторное использование и чтение. Отдельно оставить расширение файла, schema_family и варианты бенчмарка.

- `app/Dto/Procurement/Ai/Execution/PreparedAnalysisCandidate.php:24`
- `app/Repositories/Procurement/Ai/Execution/AnalysisInputRepository.php:143,150-151`
- `app/Repositories/Procurement/Ai/Execution/PreparedAnalysisQuery.php:19,22,29,34,45,49`
- `app/Repositories/Procurement/Ai/Reuse/AnalysisReuseRepository.php:59`
- `app/Repositories/Procurement/Document/Dedup/DocumentSiblingRepository.php:67,69,107,109`
- `app/Repositories/Procurement/Document/Storage/PrepareReuseRepository.php:51-53`
- `app/Repositories/Procurement/Estimate/Dedup/EstimateSiblingRepository.php:103`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:46`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:115,181`
- `app/Services/Procurement/Extraction/Provider/PreparedReference.php:44,48`

### J19 · `App\Enums\Procurement\Ai\Execution\ParseStageOption`

**Enum · Условно** · вхождений 20

`screening` ×8, `discovery` ×8, `all` ×4

Приём опции CLI → допустимый объём авторизации и раннее завершение. Внутренний список `all` включает extraction. Не менять состав MissingParts и тексты этапов.

- `app/Console/Commands/Procurement/Analyzers/Estimate/ParseEstimateCommand.php:202-203,533,540,599,606,1312,1318-1320`

<a id="map-k"></a>

## K. Оценка качества и Discovery

### K1 · `App\Enums\Procurement\Ai\AnalysisStep`

**Есть enum** · вхождений 22 · `app/Enums/Procurement/Ai/AnalysisStep.php`

`screening` ×12, `extraction` ×10

CLI и job → выбор задачи eval. Повторно использовать пару J10 через локальное сопоставление и фиксированное подмножество. Оставить публичный task строкой, сохранить проверку повтора и тип задания в БД.

- `app/Console/Commands/Procurement/Analyzers/Estimate/EvalRunCommand.php:78,110,167,334`
- `app/Console/Commands/Procurement/Analyzers/Estimate/GoldImportCommand.php:104,117`
- `app/Jobs/Procurement/Analyzers/Estimate/EvalRunJob.php:29-31,44`
- `app/Repositories/Procurement/Analyzers/Estimate/EvaluationRepository.php:145`
- `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:82,96,111,202,372,482,924-926,944,966,1019,1218,1500`

### K2 · `App\Enums\Procurement\Ai\Evaluation\EvalSplit`

**Enum** · вхождений 49

`tune` ×14, `holdout` ×26, `all` ×9

Параметр CLI → planner и проверка метрик. Значение all задаёт выбор совокупности. Разделы набора tune и holdout остаются прежними. Ключи статистики не переименовывать.

- `app/Console/Commands/Procurement/Analyzers/Estimate/EvalRunCommand.php:86,167,239,352`
- `app/Jobs/Procurement/Analyzers/Estimate/EvalRunJob.php:29-31,44`
- `app/Services/Procurement/Analyzers/Estimate/Eval/DatasetExporter.php:220,291,302`
- `app/Services/Procurement/Analyzers/Estimate/Eval/EvalSplitPlanner.php:69-70,78,95-96`
- `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:83,100,105,109,608,613,615,627,650,670-671,880-881,1187,1190,1208,1536,1541,1546,1557,1988`
- `app/Services/Procurement/Tuning/EvalGateEvaluator.php:252,284`

### K3 · `App\Enums\Procurement\Ai\Evaluation\EvalCiStatus`

**Enum** · вхождений 37

`queued` ×8, `running` ×9, `pass` ×6, `fail` ×5, `dry_run` ×4, `insufficient_data` ×5

Постановка и итог → фильтры существующего запуска, отказ от повторной постановки и итог CLI. Поле passed в метриках — bool, insufficient_data там же может быть ключом.

- `app/Console/Commands/Procurement/Analyzers/Estimate/EvalRunCommand.php:129,159,190,192`
- `app/Jobs/Procurement/Analyzers/Estimate/EvalRunJob.php:91,108`
- `app/Repositories/Procurement/Ai/EvalRunReadRepository.php:32,48,71`
- `app/Repositories/Procurement/Ai/EvalRunStoreRepository.php:37,59`
- `app/Services/Procurement/Analyzers/Estimate/Eval/GoldenEvalGateService.php:114,228,342,519,574,579,844,907,1326,1369,1420,1459,1492`

### K4 · `App\Enums\Procurement\Discovery\RunStatus`

**Enum** · вхождений 19

`planned` ×5, `running` ×5, `paused` ×2, `completed` ×3, `failed` ×3, `cancelled` ×1

Состояние discovery.runs → проверка продолжения и ручная очередь. Сохранить CAS по cursor и отдельную паузу.

- `app/Services/Procurement/Discovery/Execution/Runner.php:80,104,119-120,124,217,273,370`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:84,132-133,173`
- `app/Services/Procurement/Discovery/Repositories/CallRepository.php:146`

### K5 · `App\Enums\Procurement\Discovery\JobState`

**Enum** · вхождений 23

`queued` ×6, `skipped` ×3, `reconciling` ×3, `awaiting_receipt` ×4, `succeeded` ×1, `partial` ×1, `failed` ×3, `manual_review` ×1, `unknown` ×1

Состояние discovery.jobs → резервирование, возобновление и закрытие. Не менять lease, причину и обработку поздней квитанции.

- `app/Services/Procurement/Discovery/AgentHub/ControLlmGateway.php:53`
- `app/Services/Procurement/Discovery/Execution/Runner.php:272,283,290,305,317,346,353,360`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:92,168-169`
- `app/Services/Procurement/Discovery/Repositories/CallRepository.php:65,90,139`

### K6 · `App\Enums\Procurement\Discovery\CallOutcome`

**Enum** · вхождений 21

`reserved` ×8, `submitted` ×5, `unknown` ×4, `accepted` ×1, `invalid` ×1, `refused` ×1, `failed` ×1

Резервирование → проверка discovery.calls и завершение. App\Services\Procurement\Discovery\Execution\CallResolution отдельно определяет решение, записываемое в usage.resolution, и не охватывает все исходы.

- `app/Services/Procurement/Discovery/AgentHub/ControLlmGateway.php:51`
- `app/Services/Procurement/Discovery/Execution/Runner.php:318,340,352`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:167`
- `app/Services/Procurement/Discovery/Repositories/CallRepository.php:27,29,37,46,65,83,86-94,133-140`

### K7 · `App\Services\Procurement\Discovery\Validation\Outcome`

**Есть enum** · вхождений 12 · `app/Services/Procurement/Discovery/Validation/Outcome.php`

`found` ×5, `excluded` ×5, `insufficient` ×2

Проверка результата → clean_result.outcome и исключения выборки. Внешний fixture остаётся скалярным.

- `app/Services/Procurement/Discovery/Execution/FixtureTransport.php:31,38,45`
- `app/Services/Procurement/Discovery/Execution/Runner.php:336,339,346-347`
- `app/Services/Procurement/Discovery/Operator/Decision.php:48`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:75,120`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:105,109,150,152,244`

### K8 · `App\Enums\Procurement\Discovery\ReviewAction`

**Enum · Условно** · вхождений 9

`verified` ×4, `disputed` ×5

Ручная проверка исключения → повторная выборка. Типизировать две принимаемые команды. У статуса до проверки собственное значение, сохранить legacy-чтение.

- `app/Services/Procurement/Discovery/Operator/Decision.php:48-54`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:74,119`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:105,108,149,152,244`

### K9 · `App\Enums\Procurement\Discovery\TermStatus`

**Enum · Условно** · вхождений 8

`ignored_forever` ×3, `candidate` ×3, `approved_for_pipeline` ×2

Решение по термину → включение в словарь или стоп-лист. Остальные входящие статусы и поле confirmed оставить без изменений.

- `app/Services/Procurement/Discovery/Operator/Decision.php:65-67,88,92,94-95,97,106`
- `app/Services/Procurement/Discovery/Taxonomy/Taxonomy.php:23,33`

### K10 · `App\Enums\Procurement\Discovery\SelectionReason`

**Enum · Условно** · вхождений 16

`novel` ×2, `variant` ×2, `control` ×8, `manual` ×4

Выборка → профиль, квота и статистика новых документов. Сохранить алгоритм ранжирования и JSON выборки.

- `app/Services/Procurement/Discovery/Execution/Runner.php:225,281,289,336`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:57,91`
- `app/Services/Procurement/Discovery/Sampling/Catalog.php:151,238`
- `app/Services/Procurement/Discovery/Sampling/NoveltySampler.php:93,99,120-122,127,144-146`

### K11 · `App\Enums\Procurement\Discovery\RunMode`

**Enum · Условно** · вхождений 6

`sample` ×2, `more` ×1, `manual` ×3

Построение запроса → отдельная ветка ручного прогона. В RunRequest оставить разрешёнными только sample и more.

- `app/Services/Procurement/Discovery/Execution/Runner.php:77,98`
- `app/Services/Procurement/Discovery/Execution/RunRequest.php:17,23-24`
- `app/Services/Procurement/Discovery/Operator/ManualQueue.php:84,132`

### K12 · `App\Enums\Procurement\Discovery\RunGoal`

**Enum · Условно** · вхождений 6

`types` ×3, `documents` ×3

Валидация цели more → критерий завершения. Сохранить null и массивы статистики под одноимёнными ключами.

- `app/Services/Procurement/Discovery/Execution/Runner.php:69,77,79,114,335-337`
- `app/Services/Procurement/Discovery/Execution/RunRequest.php:24`

### K13 · `App\Services\Procurement\Discovery\Taxonomy\Novelty`

**Есть enum** · вхождений 1 · `app/Services/Procurement/Discovery/Taxonomy/Novelty.php`

`new` ×0, `known` ×0, `enriched` ×0, `probable_alias` ×1

Записанная новизна → запрет смены состояния для probable_alias. Применить имеющийся тип только к полю novelty.

- `app/Services/Procurement/Discovery/Operator/Decision.php:56-59`
