---
audience: dev
type: runbook
status: living
---

# Корпус документов

[Матрица и проверка источников](../universal-matrix.md) · [Изолированный замер и повтор](../universal-measurement.md) · [Публикация результатов](../universal-documents.md)

Общий индекс `resources/corpus/common/manifest.json` подключает 51 сметный вход по ссылке. Файл `common/splits.json` закрепляет родственные источники вместе. Сначала назначьте семейство и разбиение, проверьте SHA и только затем независимо разметьте исходник. В `common/gold/` храните адреса и структуру, в каталоге назначения — поля с владельцем и источниками. Для связей копий, редакций и закупок есть `common/packages.json`. Сверяйте через `python3 -B scripts/corpus/universal.py` и тесты из матрицы. Не переносите вывод парсера в разметку. Старый формат смет остаётся самостоятельным.

У каждого типа документов свой каталог `resources/corpus/<тип>/`. Сметы лежат в
`resources/corpus/estimates/`. Для технических заданий и контрактов предусмотрены соседние
`technical_specs/` и `contracts/`. Манифест смет нужен и Artisan, и тестам.

| Путь в каталоге типа | Содержимое |
| --- | --- |
| `manifest.json` | Код, формат, исходное имя, SHA-256 и размер распакованного файла, кластер и путь к разметке |
| `sources/` | Один gzip на оригинал или последовательность частей `.001.gz`, `.002.gz` и далее |
| `gold/` | По коду документа хранятся разбор `.gold.json`, профиль книги `.profile.json` и результат классификации `.screening.json`, когда они есть |
| `eval-splits.json` | Выборки `tune`, `holdout` и подмножество `hard` |
| `samples/` | Небольшие входы тестов форматов и конвертации. Они не входят в оценку модели |

В сметах 36 положительных и 15 отрицательных примеров. Из 32 эталонных разборов
семь воспроизводит `GoldBuilder`, восемь имеют отдельную синтетическую разметку. Её и уже
сохранённый скрининг этих новых примеров сборка gold пропускает. В tune семь примеров,
в holdout 25, из них 22 в hard. [Поиск документов](corpus-discovery.md) и
[результаты](../corpus-discovery.md) описывают происхождение дополнения. Для проверки PDF-сканов используется `EST-PDF-SCAN-003`.
Тесты строят ZIP с книгой из `EST-XLSX-GRID-001.xlsx` и собирают вложенные архивы во время
прогона. XML и свойства синтетической сметы читаются из `EST-GSFX-SYNTHETIC-001.gsfx`.

## Локальная проверка

Из корня проекта в подготовленном [изолированном окружении](process-test-rig.md) выполните

```bash
make core-test-file TEST_FILE=tests/Unit/Procurement/Estimate/EstimateCorpusTest.php
php artisan estimate:parse EST-XLSX-LSR-001 --profile=openai --dry-run --json
php artisan estimate:fixtures:import --dry-run
```

Команда разбора принимает также путь к PDF, XLSX, XLS или GSFX. Для кода документа
`CorpusSource` распаковывает только нужный оригинал, сверяет размер и SHA-256 и удаляет
временный файл после использования. Импорт сначала проверяет хранилище. Через
`--source-dir` можно передать каталог обычных файлов. После импорта сборка gold и оценка
используют реестр и диск эталонов. Порядок загрузки описан в [цикле обучения](../ai/training-loop.md).

В тестовом Compose весь каталог `resources/` смонтирован для чтения. В сборку образа
`sources/` и `samples/` не входят. Отчёты CLI по умолчанию попадают в
`storage/app/private/corpus/estimates/reports/`. Путь меняет `AI_FIXTURES_REPORTS_DIR`.

## Добавление уникального случая

1. Проверьте право на хранение файла, отсутствие секретов и персональных данных. Сравните
   SHA-256 с манифестом и объясните в `notes`, какой сценарий ещё не покрыт. Для варианта
   существующего документа сохраните его `cluster_id`, чтобы одно семейство не попало в обе выборки.
2. Выберите свободный код по `Fixture::CODE_PATTERN`, например `EST-XLSX-LSR-008`.
   Для отрицательных примеров используйте `NEG`. Сохраните оригинальное имя в
   `original_filename`, а в `source_path` укажите имя вида `EST-XLSX-LSR-008.xlsx` без gzip-суффикса.
   `storage_path` строится отдельно через `Fixture::storagePathFor()`.
3. Упакуйте файл без метки времени. Для небольшого файла в Bash подставьте путь к оригиналу и новый код.

   ```bash
   input=/tmp/new.xlsx
   name=EST-XLSX-LSR-008.xlsx
   dest=resources/corpus/estimates/sources
   sha256sum "$input"
   wc -c < "$input"
   (set -o noclobber && gzip -n -9 -c "$input" > "$dest/$name.gz")
   ```

   Для файла больше 48 МиБ вместо последней строки разделите оригинал командой
   `split -b 48M -d --numeric-suffixes=1 -a 3 "$input" "$dest/$name."` и сожмите
   каждую часть командой `gzip -n -9 "$dest/$name".???`. Размер и хэш относятся ко всему оригиналу.
4. Добавьте запись в `manifest.json` и разметку по коду. Проверяйте путь `gold_path` от
   корня репозитория. До появления разбора он равен `null`. Для детерминированных таблиц
   добавьте профиль версии 2. Проверьте состав выборок, включая `hard`, и отсутствие пересечения семейств.
5. Добавьте новые файлы разметки в `tests/Fixtures/ProcessCore/runtime-inputs.json`
   с одинаковыми `source` и `runtime`. В `tests/Fixtures/ProcessCore/Llm/acceptance-v1.json`
   обновите `inputs` с SHA-256 изменённых файлов, `eval_inventory` в порядке манифеста и
   `eval_counts`. Затем выполните `make core-manifest-sync` и проверки выше. Дополнительно
   запустите `AcceptanceManifestTest`, `GoldValidatorTest` и тесты нового сценария.
6. Для отдельной проверки парсера или конвертера достаточно образца в `samples/` и теста
   с явным ожидаемым результатом. Архивные сценарии проверяют `ArchivePipelineTest`
   и `ArchiveStorageAndRecursionTest`. Сценарии GGE и GSFX проверяют
   `NativeParsersRegressionTest` и `GsfxGoldMapperTest`.
