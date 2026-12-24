<?php

declare(strict_types=1);

namespace App\Console\Commands\Reference;

use App\Repositories\Reference\ClassifierRepository;
use App\Services\Reference\ClassifierImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Наполняет справочники `ref_*` (ОКПД2/КТРУ/ОКВЭД2/КБК) из официальной выгрузки —
 * идемпотентный upsert по `code`. Путь выгрузки — из `config('reference.classifiers')`;
 * production-наполнение реальными файлами — операторская задача, команда лишь
 * предупреждает и пропускает классификатор без сконфигурированного/существующего пути.
 */
#[Description('Наполняет справочники ref_* из официальной выгрузки (идемпотентный upsert по code)')]
#[AsCommand(name: 'ref:load-classifiers')]
#[Signature('ref:load-classifiers {classifier? : okpd2|ktru|okved2|kbk — по умолчанию все} {--strict : Требовать полную выгрузку без повторяющихся кодов} {--snapshot : Срез без дат действия с обязательным источником}')]
final class LoadClassifiers extends Command
{
    public function handle(ClassifierImporter $importer): int
    {
        $classifiers = $this->resolveClassifiers();

        if ($classifiers->isEmpty()) {
            $this->error('Неизвестный классификатор.');

            return self::FAILURE;
        }

        $totals = DB::transaction(function () use ($classifiers, $importer): array {
            $totals = [];
            foreach ($classifiers as $key => $config) {
                $imported = $this->importClassifier(importer: $importer, key: $key, config: $config);
                if ($imported !== null) {
                    $totals[$key] = $imported;
                }
            }

            return $totals;
        });

        foreach ($totals as $key => $imported) {
            $this->info("Классификатор «{$key}»: обработано {$imported} строк.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{model: class-string<Model>, source_path: string|null}  $config
     */
    private function importClassifier(ClassifierImporter $importer, string $key, array $config): ?int
    {
        $path = $config['source_path'];
        $snapshot = $this->option('snapshot') === true;
        if ($snapshot && ! in_array($key, ['okpd2', 'okved2'], true)) {
            throw new \RuntimeException('Для среза укажите okpd2 или okved2.');
        }
        $strict = $snapshot || $this->option('strict') === true;
        if ($strict && ($path === null || ! is_file($path) || ! is_readable($path))) {
            throw new \RuntimeException("Классификатор «{$key}» недоступен.");
        }

        if ($path === null || $path === '') {
            $this->warn("Классификатор «{$key}»: путь выгрузки не сконфигурирован, пропуск.");

            return null;
        }

        if (! is_file($path)) {
            $this->warn("Классификатор «{$key}»: файл выгрузки не найден ({$path}), пропуск.");

            return null;
        }

        $modelClass = $config['model'];
        if ($snapshot) {
            app(ClassifierRepository::class)->lockSnapshotTarget($modelClass);
        }
        $columns = $this->columnsFor(key: $key);
        $chunkSize = config('reference.import_chunk_size', 500);

        if (! is_int($chunkSize) || $chunkSize <= 0) {
            throw new \UnexpectedValueException('reference.import_chunk_size must be a positive integer.');
        }
        $imported = 0;
        $seen = [];

        LazyCollection::make(function () use ($importer, $path): \Generator {
            yield from $importer->rows(path: $path);
        })
            ->chunk($chunkSize)
            ->each(function (LazyCollection $chunk) use ($modelClass, $columns, $key, $strict, $snapshot, &$seen, &$imported): void {
                $now = now();
                $chunkRows = $chunk->collect();
                if ($strict) {
                    foreach ($chunkRows as $row) {
                        $code = $row['code'];
                        if (! is_string($code) || ! is_string($row['name'])) {
                            throw new \RuntimeException("Некорректный код или название классификатора «{$key}».");
                        }
                        if (isset($seen[$code])) {
                            throw new \RuntimeException("Классификатор «{$key}» содержит повтор кода «{$code}».");
                        }
                        if (trim($code) !== $code || trim($row['name']) === '' || (! $snapshot && $row['valid_from'] === null)
                            || ($snapshot && ($row['valid_from'] !== null || $row['valid_to'] !== null))
                            || ($row['valid_to'] !== null && $row['valid_to'] < $row['valid_from'])) {
                            throw new \RuntimeException("Некорректная запись классификатора «{$key}» для кода «{$code}».");
                        }
                        $seen[$code] = true;
                    }
                }
                $duplicates = $chunkRows->duplicatesStrict('code')->uniqueStrict();
                if ($duplicates->isNotEmpty()) {
                    $this->warn("Классификатор «{$key}»: повторяющиеся коды в чанке: {$duplicates->implode(', ')}.");
                }

                $rows = $chunkRows
                    ->map(fn (array $row) => [
                        ...array_intersect_key($row, array_flip($columns)),
                        'attributes' => $row['attributes'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])
                    ->keyBy('code')
                    ->values()
                    ->all();

                if ($rows === []) {
                    return;
                }

                app(ClassifierRepository::class)->store($modelClass, $rows, $columns);

                $imported += count($rows);
            });

        if ($strict && $imported === 0) {
            throw new \RuntimeException("Классификатор «{$key}» пуст.");
        }

        return $imported;
    }

    /**
     * @return list<string>
     */
    private function columnsFor(string $key): array
    {
        $base = ['code', 'parent_code', 'level', 'name', 'valid_from', 'valid_to'];

        return $key === 'ktru' ? [...$base, 'okpd2_code'] : $base;
    }

    /**
     * @return Collection<string, array{model: class-string<Model>, source_path: string|null}>
     */
    private function resolveClassifiers(): Collection
    {
        $config = config('reference.classifiers', []);

        if (! is_array($config)) {
            return $this->emptyClassifiers();
        }

        /** @var array<string, array{model: class-string<Model>, source_path: string|null}> $resolved */
        $resolved = [];

        foreach ($config as $key => $classifier) {
            if (! is_string($key) || ! is_array($classifier)) {
                continue;
            }

            $model = $classifier['model'] ?? null;
            $sourcePath = $classifier['source_path'] ?? null;

            if (! is_string($model) || ! is_a($model, Model::class, allow_string: true) || ($sourcePath !== null && ! is_string($sourcePath))) {
                continue;
            }

            /** @var class-string<Model> $model */
            $resolved[$key] = ['model' => $model, 'source_path' => $sourcePath];
        }

        /** @var Collection<string, array{model: class-string<Model>, source_path: string|null}> $all */
        $all = new Collection($resolved);
        $requested = $this->argument('classifier');

        if ($requested === null) {
            return $all;
        }

        return $all->only([$requested]);
    }

    /**
     * @return Collection<string, array{model: class-string<Model>, source_path: string|null}>
     */
    private function emptyClassifiers(): Collection
    {
        /** @var Collection<string, array{model: class-string<Model>, source_path: string|null}> $classifiers */
        $classifiers = new Collection;

        return $classifiers;
    }
}
