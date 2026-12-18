---
audience: dev
type: reference
status: living
---

# Статический анализ (PHPStan и Larastan)

## Политика

`phpstan.neon` анализирует `app/` на уровне `max` и включает дополнительные проверки (`checkMissingCallableSignature`,
`checkTooWideReturnTypesInProtectedAndPublicMethods`, `reportWrongPhpDocTypeInVarTag`, `checkBenevolentUnionTypes`).
В репозитории **нет** `phpstan-baseline.neon`, `ignoreErrors` и `excludePaths`: новую ошибку исправляют в реальном
контракте кода. Тест стенда (`rig.py`) автоматически проверяет отсутствие baseline и послаблений в `phpstan.neon` и
`phpstan-strict-offsets.neon`, а также запрещает директивы `@phpstan-ignore` во всех файлах `app/**/*.php` при
запуске `make core-quality`.

Pint и PHPStan запускает `make core-quality` в изолированном стенде; в CI это задача `Quality and static analysis`, а
быстрая проверка (Pint, PHPStan, строгие смещения) разделена между задачами `lint` и `phpstan` ([CI](ci.md)).

## Что запрещено

- точечный `@phpstan-ignore`, `excludePaths`, понижение `level`, `reportUnmatchedIgnoredErrors: false`, baseline;
- «лечить» ошибку приведением типа без проверки: тип должен отражать фактический контракт.

## Что делать, когда PHPStan краснеет

1. Запустите `docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=2G`.
2. Если ошибка о модели Eloquent (`property.notFound`), опишите реальную схему и связи докблоками
   `@property` и `@property-read` на модели.
3. Иначе исправьте код: уточните тип, добавьте проверку или форму массива `array{...}`.
4. Нашли настоящий дефект рядом (не ложное срабатывание): не чините «заодно», а зафиксируйте отдельной задачей.

## Строгие проверки доступа к элементам массива

`phpstan-strict-offsets.neon` подключает `phpstan.neon` и включает
`reportPossiblyNonexistentGeneralArrayOffset` и `reportPossiblyNonexistentConstantArrayOffset`.
Глобально флаги дают около 420 замечаний, поэтому они включаются по каталогам: список каталогов
задан списком `STRICT_OFFSETS_DIRS` в `docker/tests/process-core/rig.py`.

Сейчас проверяются 28 каталогов в `app/` (все 10 каталогов `Process`, а также `app/Support/Process`,
`app/Actions`, `app/Doctor`, `app/Services/Health`, `app/Services/Platforms/Eis`,
`app/Services/Procurement/BrowseHub`, `app/Services/Procurement/Screening`,
`app/Services/Procurement/Parsing`, `app/Services/Procurement/Acquisition`,
`app/Services/Procurement/Prepare`, `app/Services/Procurement/Extraction`, `app/Repositories/Procurement/Ai`,
`app/Repositories/Procurement/Estimate`, `app/Repositories/Procurement/Document`,
`app/Repositories/Procurement/Crawler`, `app/Support/Numbers`, `app/Support/Config`, `app/Support/Telemetry`).
Замечания там сняты без `ignoreErrors`:

- конфигурация читается как `$section['key'] ?? null` после проверки закрытого набора ключей,
  затем значение проверяется по типу; отсутствующий ключ даёт то же исключение с путём конфигурации;
- стабильные идентификаторы recovery описаны формой `StableIds` (`@phpstan-type` в
  `RecoveryReconciler`), а не `array<string, ProcessUuid>`;
- инварианты «ключ обязан существовать» читаются как `$map[$key] ?? throw new \LogicException(...)`;
- наборы идентификаторов в репозиториях описаны формой `array{...}` в PHPDoc параметра, а не
  `array<string, ...>`: вызывающий код обязан передать все ключи.

Чтобы включить следующий каталог, исправьте его замечания (`phpstan analyse -c
phpstan-strict-offsets.neon <каталог>`) и добавьте путь в `STRICT_OFFSETS_DIRS`.
