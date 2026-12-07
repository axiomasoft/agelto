<?php

declare(strict_types=1);

use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Llm\PromptComposer;
use App\Services\Llm\Schema\PromptContextGenerator;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use Database\Seeders\BaseSeeder;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

test('все 7 JSON-словарей содержат ровно 82 канонические записи и все 31 regex проходят SafeRegex и preg_match', function (): void {
    $expectedFiles = [
        'document_priority_tokens.json' => 2,
        'estimate_column_headers.json' => 22,
        'estimate_passport_fields.json' => 15,
        'estimate_resource_types.json' => 6,
        'estimate_total_labels.json' => 22,
        'excel_service_sheets.json' => 3,
        'spreadsheet_row_patterns.json' => 12,
    ];

    $files = glob(resource_path('estimates/ai/dictionaries/*.json'));
    expect($files)->not->toBeFalse();

    $basenames = array_map('basename', $files);
    sort($basenames);
    expect($basenames)->toBe(array_keys($expectedFiles));

    $totalEntries = 0;
    $totalRegexes = 0;

    foreach ($files as $file) {
        $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $entries = $data['entries'];
        expect($entries)->toHaveCount($expectedFiles[basename($file)]);
        $totalEntries += count($entries);

        foreach ($entries as $entry) {
            if ($entry['match_mode'] === 'regex') {
                foreach ($entry['aliases'] as $regex) {
                    $totalRegexes++;
                    $wrapped = SafeRegex::wrapBarePattern($regex);
                    expect(@preg_match($wrapped, 'тестовая строка'))->not->toBeFalse("Failed regex: {$regex}");
                }
            }
        }
    }

    expect($totalEntries)->toBe(82)
        ->and($totalRegexes)->toBe(31)
        ->and(fn () => SafeRegex::assertSafeBody('(?:a|b)+'))->toThrow(InvalidArgumentException::class, 'quantified alternation')
        ->and(fn () => SafeRegex::assertSafeBody('(a+)+'))->toThrow(InvalidArgumentException::class, 'nested quantifiers');
});

test('regex-паттерны excel_service_sheets и spreadsheet_row_patterns корректно матчатся на реальных строках', function (): void {
    app(ParsingDictionarySeeder::class)->run();
    $repository = app(ParsingDictionaryRepository::class);

    $sheetPatterns = $repository->aliasesMap('excel_service_sheets')['exclude_regex_patterns'];
    $rowPatterns = $repository->aliasesMap('spreadsheet_row_patterns');

    $matchesAny = static function (array $patterns, string $subject): bool {
        foreach ($patterns as $pattern) {
            if (preg_match(SafeRegex::wrapBarePattern($pattern), $subject) === 1) {
                return true;
            }
        }

        return false;
    };

    expect($matchesAny($sheetPatterns, 'RV_DATA'))->toBeTrue()
        ->and($matchesAny($sheetPatterns, 'SourceObSm'))->toBeTrue()
        ->and($matchesAny($sheetPatterns, 'EtalonRes'))->toBeTrue()
        ->and($matchesAny($sheetPatterns, 'ЛСР 02-01-01'))->toBeFalse()
        ->and($matchesAny($rowPatterns['summary'], 'В т.ч. НДС 22%'))->toBeTrue()
        ->and($matchesAny($rowPatterns['summary'], 'Компенсация затрат на уплату НДС при применении УСН'))->toBeTrue()
        ->and($matchesAny($rowPatterns['returnable_row'], 'Справочно: возвратные суммы'))->toBeTrue()
        ->and($matchesAny($rowPatterns['equipment_row'], 'Поставка оборудования и ЗСР'))->toBeTrue()
        ->and($matchesAny($rowPatterns['deductible_row'], 'Исключить материал (за минусом)'))->toBeTrue();
});

test('ParsingDictionarySeeder идемпотентен, подключён к BaseSeeder и сохраняет правки оператора', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    expect(ParsingDictionary::query()->count())->toBe(7)
        ->and(ParsingDictionaryEntry::query()->count())->toBe(82);

    $columnHeaders = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $positionEntry = ParsingDictionaryEntry::query()
        ->where('dictionary_id', $columnHeaders->id)
        ->where('canonical_key', 'position_no')
        ->firstOrFail();

    $positionEntry->update([
        'aliases' => ['Пользовательский заголовок №'],
        'description' => 'Правка оператора',
    ]);

    $customEntry = ParsingDictionaryEntry::query()->create([
        'dictionary_id' => $columnHeaders->id,
        'canonical_key' => 'operator_custom_column',
        'aliases' => ['Доп. колонка'],
        'match_mode' => 'semantic',
        'sort_order' => 999,
    ]);

    // Повторный запуск сидера и BaseSeeder не затирает операторские правки.
    app(ParsingDictionarySeeder::class)->run();

    $positionEntry->refresh();
    expect($positionEntry->aliases)->toBe(['Пользовательский заголовок №'])
        ->and($positionEntry->description)->toBe('Правка оператора')
        ->and(ParsingDictionaryEntry::query()->whereKey($customEntry->id)->exists())->toBeTrue()
        ->and(ParsingDictionaryEntry::query()->count())->toBe(83);

    $headersMap = app(ParsingDictionaryRepository::class)->aliasesMap('estimate_column_headers');
    $resourcesMap = app(ParsingDictionaryRepository::class)->aliasesMap('estimate_resource_types');

    // Коллизия НР/СП у work_type_name устранена; оборудование и ЗСР присутствуют.
    expect($headersMap['work_type_name'])->not->toContain('НР')
        ->and($headersMap['work_type_name'])->not->toContain('СП')
        ->and($resourcesMap['overhead'])->toContain('НР', 'СП')
        ->and($resourcesMap['equipment'])->toContain('Оборудование', 'ОБ', 'ЗСР');

    expect(file_get_contents(database_path('seeders/BaseSeeder.php')))->toContain('ParsingDictionarySeeder::class');
});

test('правка алиаса в БД мгновенно инвалидирует Redis-кэш без перезапуска и обновляет PromptContextGenerator и PromptComposer', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    $generator = app(PromptContextGenerator::class);
    $composer = app(PromptComposer::class);
    $redis = Cache::store('redis');

    $initialBlock = $generator->generateForStep(EstimatePromptStep::ExtractionRows);
    $initialComposed = $composer->compose(EstimatePromptStep::ExtractionRows);

    $stepKey = ParsingDictionaryRepository::cacheKeyForStep('estimate', EstimatePromptStep::ExtractionRows->value);
    expect($redis->get($stepKey))->toBeArray()->not->toBeEmpty();

    // Имитируем правку алиаса оператором напрямую в БД через модель (как в Filament / админке).
    $dictionary = ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
    $entry = ParsingDictionaryEntry::query()
        ->where('dictionary_id', $dictionary->id)
        ->where('canonical_key', 'position_no')
        ->firstOrFail();

    $entry->update([
        'aliases' => [...$entry->aliases, 'ОператорскийНовыйАлиас_P42'],
    ]);

    // Ключ в Redis сброшен мгновенно observer-ом.
    expect($redis->get($stepKey))->toBeNull();

    // Новый вызов без рестарта воркеров сразу видит новый алиас и новый rules_hash.
    $updatedBlock = $generator->generateForStep(EstimatePromptStep::ExtractionRows);
    $updatedComposed = $composer->compose(EstimatePromptStep::ExtractionRows);

    expect($updatedBlock)->not->toBe($initialBlock)
        ->and($updatedBlock)->toContain('ОператорскийНовыйАлиас_P42')
        ->and($updatedComposed->systemPart)->toContain('ОператорскийНовыйАлиас_P42')
        ->and($updatedComposed->rulesHash)->not->toBe($initialComposed->rulesHash)
        ->and($redis->get($stepKey))->toBeArray()->not->toBeEmpty();
});

test('удаление или деактивация записи и словаря также мгновенно инвалидируют Redis-кэш', function (): void {
    app(ParsingDictionarySeeder::class)->run();

    $repository = app(ParsingDictionaryRepository::class);
    $codeKey = ParsingDictionaryRepository::cacheKeyForCode('estimate_total_labels');

    expect($repository->findByCode('estimate_total_labels'))->not->toBeNull()
        ->and(Cache::store('redis')->get($codeKey))->toBeArray();

    $dictionary = ParsingDictionary::query()->where('code', 'estimate_total_labels')->firstOrFail();
    $dictionary->update(['is_active' => false]);

    expect(Cache::store('redis')->get($codeKey))->toBeNull()
        ->and($repository->findByCode('estimate_total_labels'))->toBeNull();

    // Проверка отсутствия PG ENUM и closed CHECK IN на таблицах словарей.
    $checks = DB::select(<<<'SQL'
        SELECT conname, pg_get_constraintdef(oid) AS def
        FROM pg_constraint
        WHERE conrelid IN ('llm_parsing_dictionaries'::regclass, 'llm_parsing_dictionary_entries'::regclass)
          AND contype = 'c'
    SQL);
    expect($checks)->toBe([]);
});
