---
audience: dev
type: reference
status: living
---

# Проверка исправлений BrowseHub и ControLlm

Патчи подготовлены для отдельных репозиториев поставщиков на ревизиях из `docker/private-vendors.lock.json`. Они содержат исходный код и тесты. Рабочие зависимости Agelto не менялись. До выпуска пакетов и обновления привязок описанные ошибки сохраняются в текущей поставке.

| Пакет | База | Патчи |
|---|---|---|
| BrowseHub 1.0.0 | `96949df08e9dec53c9d15d5c5da18d5ea78b08bf` | [Аренда, владелец, multipart](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/lease-recovery.patch) |
| ControLlm 1.1.0 | `340e708ad86e08d4d8bf0784e6069cf23e798492` | [Квитанции](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/controllm-receipts.patch) и [клиенты OpenAI](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/controllm-openai-clients.patch) |

## Что воспроизвели

**BrowseHub.** В корневом API пакета после `leaseGraceSeconds + 5` запрос heartbeat получал HTTP 200 и продлевал просроченную аренду. Отмена владельца после выдачи оставляла право на загрузку. В патче проверка опирается на `clock_timestamp()` PostgreSQL и учитывает тот же допуск, что и возврат зависшей задачи в очередь. Просроченная попытка получает HTTP 409, не сохраняет multipart и не может опубликовать результат. В пределах допуска поздний heartbeat принимается. Повторный захват создаёт следующую попытку. Условия приостановки владельца и ограничение предлагаемого решения разобраны в [аудите краулинга](acquisition.md).

**Квитанции ControLlm.** При 429 терялась задержка `Retry-After`. При подсчёте входных токенов без платной генерации списывался резерв 0,02148000 USD. Клиент возвращал генерацию вместе с уже включёнными токенами рассуждения, а расчёт стоимости прибавлял их ещё раз. В контрольном примере с 1000 входных токенов, 200 чтения из кеша, 500 выходных и 100 рассуждения это меняло итог с 0,00114000 до 0,00130000 USD. Патч отделяет запись кеша на 30 минут и 12 часов от обычного ввода, восстанавливает обработку подтверждённых операций с файлами и классификацию ошибок. Проверены обе схемы расхода. Исторические записи и суммы в базе этим патчем не пересчитываются.

**Клиенты ControLlm.** После выделения пакета исчезли методы расчёта TTL, подсчёта входных токенов, чтения сведений о файле и удаления по привязанному объекту. Для последнего операция с одним ID не позволяет проверить соответствие `ProviderFileAsset` и `FileAssetKey`. В патче восстановлены эти контракты. При одном использовании префикса нет точки записи кеша. При повторном использовании проверяются разрешённый срок, возможности модели и совпадение срока с тарифом, по которому рассчитан резерв. Для старых квитанций Chat Completions используется соответствующий декодер. Неполный ответ Responses больше не передаёт фрагмент JSON парсеру, а ответ с вызовом инструмента не считается готовым результатом. Оба клиента применяют строгую схему при `strict=true`. Значение `max` теперь передаётся при заданном `thinking.effort` или `thinking.level`, неизвестное значение отклоняется. До исправления клиент Chat Completions молча терял максимальный уровень рассуждения. На фикстурах проверены суммарный размер вложений, обработка PDF и лимит дополнительной памяти. Совместимость этих полей с внешним провайдером определяется отдельной проверкой. Платные запросы не выполнялись.

**Привязка Agelto.** Там, где штатный API сохранился, обновлены вызовы в тестах. Для загрузки используется `OpenAiFileClient::upload` с явно заданным префиксом multipart `agelto-` из `config/controllm.php` и именем файла по SHA-256. Для теста подмены возможностей копируется `spendScopeKey`. Транспорт передаёт `transportAttachment` и отдельно сообщает о полученных заголовках ответа. Для 429 используется `assessWithHeaders`, для диагностики Gemini передаётся PSR-логгер. В шаблонах сравнения разборов и управления процессом обновлены ссылки на `ReportMoney` и `ComplexityTier`. Стоимость подписки отображается как «— (подписка)».

## Как применить и проверить

Начать в корне Agelto. Переменные `BH` и `CL` указывают на отдельные чистые копии репозиториев пакетов с указанными выше ревизиями и установленными зависимостями. В каждой копии нужен PHP 8.4 и отдельный одноразовый PostgreSQL 17 с тестовой БД. Набор запускает миграции. Задать для каждого запуска собственные `PGSQL_HOST`, `PGSQL_PORT`, `PGSQL_DATABASE`, `PGSQL_USERNAME`, `PGSQL_PASSWORD`. Имя базы должно проходить `TestDatabaseGuard`, например `browsehub_test` и `controllm_test`. На проверке использовались временные контейнеры с данными в памяти.

```bash
set -e
audit="$PWD/docs/dev/audits/2026-12-12"
test "$(git -C "$BH" rev-parse HEAD)" = 96949df08e9dec53c9d15d5c5da18d5ea78b08bf
test "$(git -C "$CL" rev-parse HEAD)" = 340e708ad86e08d4d8bf0784e6069cf23e798492
git -C "$BH" apply --check "$audit/lease-recovery.patch"
git -C "$CL" apply --check "$audit/controllm-receipts.patch" "$audit/controllm-openai-clients.patch"
git -C "$BH" apply "$audit/lease-recovery.patch"
git -C "$CL" apply "$audit/controllm-receipts.patch" "$audit/controllm-openai-clients.patch"
```

Для каждой копии из её корня с собственными параметрами БД запустить следующие команды.

```bash
set -e
export DB_CONNECTION=pgsql
export DB_HOST="${PGSQL_HOST:?}" DB_PORT="${PGSQL_PORT:?}"
export DB_DATABASE="${PGSQL_DATABASE:?}" DB_USERNAME="${PGSQL_USERNAME:?}" DB_PASSWORD="${PGSQL_PASSWORD:?}"
./bin/php84 vendor/bin/phpstan analyse --no-progress --memory-limit=1G
./bin/php84 vendor/bin/pest
```

| Изолированная проверка от 12 декабря | Результат |
|---|---|
| BrowseHub, PHP, PostgreSQL 17 | 47 тестов, 374 проверки |
| ControLlm с обоими патчами, PHP, PostgreSQL 17 | 78 тестов, 1879 проверок |
| PHPStan пакетов и Pint изменённых файлов | Успешно в обеих копиях |
| Пять тестовых файлов Agelto в копии ControLlm | 59 тестов, 426 проверок |
| Сценарий `isPreSendFailure` в той же копии | 1 тест, 15 проверок |
| `LlmTransportHardeningTest.php` в общем стенде Agelto | 5 из 5, отчёт `20261212T055129.508118Z-2861795` |

Каждый патч проверен через `git apply --check` и сопоставление результата с протестированными файлами на второй копии. Для изолированной проверки пяти файлов использованы `OpenAiChatCompletionsClientTest`, `OpenAiResponsesClientTest`, `OpenAiFileAndCostsClientTest`, `OpenAiReceiptPolicyTest`, `ProviderReceiptPoliciesV2Test` из `tests/Unit/Llm`. Загружены DTO Agelto и зависимости из временной копии ControLlm.

После выпуска обновить закреплённые версии в Agelto, пересобрать тестовое окружение по [инструкции стенда](../../runbooks/process-test-rig.md) и запустить `make core-test-file TEST_FILE=...` для пяти файлов и следующих интеграционных сценариев.

- `tests/Feature/ProcessCore/Acquisition/ListingCoverageTest.php`
- `tests/Feature/ProcessCore/Acquisition/SourceContractsAndDesktopRecoveryTest.php`
- `tests/Feature/ProcessCore/Network/DesktopDownloadControllerTest.php`
- `tests/Feature/ProcessCore/LlmTransportHardeningTest.php`
- `tests/Feature/ProcessCore/Llm/OpenAiStructuredChainTest.php`
- `tests/Feature/ProcessCore/Llm/CandidateRunsAndPrimarySelectionTest.php`
- `tests/Feature/ProcessCore/Llm/ExtractionIssueTelemetryTest.php`
- `tests/Feature/Llm/GeminiBillingAndReceiptPolicyTest.php`
- `tests/Feature/Llm/LlmLedgerAndReceiptRegressionTest.php`
- `tests/Feature/Procurement/Ai/MultimodalExtractionRegressionTest.php`

## Дополнительные исправления на стыке пакетов

| Куда применять | Изменение | Контроль |
|---|---|---|
| Proxyma 1.1.0 | [Освобождение резерва](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/proxyma-1.1.0-release-refused-lease.patch) при отклонённой отправке | Повторный отказ не должен дважды уменьшать счётчик активных разрешений. Потраченная квота сохраняется |
| Proxyma 1.1.0 | [Заголовки диапазона](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/proxyma-content-range.patch) | Транспорт доставляет приложению фактические границы участка. [Примеры на пяти ответах](documents.md) |
| ControLlm 1.1.0 | [Условная запись в S3](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/controllm-s3.patch) | Клиент сохраняет префикс, настройки шифрования и требование записи только в отсутствующий ключ. Проверяется совпадение хеша при HTTP 412 |
| ControLlm Filament из того же репозитория | [Редактор модели и локализация навигации](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/controllm-filament.patch) | Редактирование списка TTL не удаляет дополнительные свойства JSONB и произвольные поля тарифа. Новый список целиком заменяет прежний |
| Agelto после обновления ControLlm Filament | [Разделение групп навигации](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/agelto-navigation.patch) | Инструкции, выбор модели и подключения показаны раздельно. До выпуска пакета вызовы новых методов в основной код не включены |

Таблица проверок пакетов выше относится к первым трём патчам, указанным в начале документа. Дополнительные изменения проверены по контрактам приложения отдельно. Для правок в S3, чтении заголовков и Filament требуется также перенести соответствующие тесты в проекты владельцев.

## Повторная проверка в Agelto

На подготовленном [изолированном стенде](../../runbooks/process-test-rig.md) из корня проекта запустить следующую команду без работающих тестов в той же тестовой базе.

```bash
python3 -B docs/dev/audits/2026-12-12/verify_packages.py
```

[Скрипт](https://github.com/axiomasoft/agelto/blob/main/docs/dev/audits/2026-12-12/verify_packages.py) использует блокировку, проверки сети и базы данных и остановку тестовых воркеров из `rig.py`. Временные копии отдельных PHP-файлов проходят `git apply --check`. В контейнере тестов они подключаются только для чтения. Не меняются тестовые ожидания, исходный код установленных зависимостей и файлы фиксации версий. Данные в тестовой базе меняются, как при обычном запуске Pest. Команда печатает путь к локальному отчёту с результатами, хешами патчей и JUnit. Проверка не применяет патч Rust, для него есть [самостоятельный сценарий с Chrome](browser.md).

Для выпуска сначала следует проверить патчи на ветках владельцев, включая тесты совместимости с их потребителями. После публикации обновить версии и манифесты обычным процессом проекта и перепроверить полный набор на установленных зависимостях. Временное наложение патчей не входит в запуск приложения или CI.
