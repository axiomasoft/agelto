<?php

declare(strict_types=1);

use App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep;
use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use Database\Seeders\BaseSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ParsingDictionarySeeder;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\ConcurrentTransactions;

afterEach(function (): void {
    app(ParsingDictionaryRepository::class)->invalidateAll();
});

function withIsolatedDictionaryCachePrefix(string $prefixStem, Closure $callback): mixed
{
    $prefix = $prefixStem.'_'.bin2hex(random_bytes(6));
    $previousEnv = getenv('CACHE_PREFIX');
    $hadServerPrefix = array_key_exists('CACHE_PREFIX', $_SERVER);
    $previousServer = $_SERVER['CACHE_PREFIX'] ?? null;
    $hadEnvPrefix = array_key_exists('CACHE_PREFIX', $_ENV);
    $previousEnvArray = $_ENV['CACHE_PREFIX'] ?? null;

    putenv("CACHE_PREFIX={$prefix}");
    $_SERVER['CACHE_PREFIX'] = $prefix;
    $_ENV['CACHE_PREFIX'] = $prefix;

    try {
        return $callback($prefix);
    } finally {
        if ($previousEnv === false) {
            putenv('CACHE_PREFIX');
        } else {
            putenv("CACHE_PREFIX={$previousEnv}");
        }

        if ($hadServerPrefix) {
            $_SERVER['CACHE_PREFIX'] = $previousServer;
        } else {
            unset($_SERVER['CACHE_PREFIX']);
        }

        if ($hadEnvPrefix) {
            $_ENV['CACHE_PREFIX'] = $previousEnvArray;
        } else {
            unset($_ENV['CACHE_PREFIX']);
        }
    }
}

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
    // 1. Вне транзакции (реальные воркеры) кэш пишется с версионным ключом и инвалидируется строго после commit.
    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            app(\Database\Seeders\PromptSeeder::class)->run();
            app(\Database\Seeders\ParsingDictionarySeeder::class)->run();

            $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
            $generator = app(\App\Services\Procurement\ControLlm\Prompts\PromptContextGenerator::class);
            $composer = app(\ControLlm\Application\Prompts\PromptComposer::class);
            $redis = \Illuminate\Support\Facades\Cache::store('redis');

            $v1 = $repository->currentVersion();
            $stepKeyV1 = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForStep(
                'estimate',
                \App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows->value,
                $v1,
            );

            $initialBlock = $generator->generateForStep(\App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows);
            $initialComposed = $composer->compose(\App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows);
            $warmedPayload = $redis->get($stepKeyV1);

            $dictionary = \App\Models\Llm\ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
            $entry = \App\Models\Llm\ParsingDictionaryEntry::query()
                ->where('dictionary_id', $dictionary->id)
                ->where('canonical_key', 'position_no')
                ->firstOrFail();

            // Откаченная транзакция НЕ должна сдвигать версию кэша.
            $versionBeforeRollback = $repository->currentVersion();
            try {
                \Illuminate\Support\Facades\DB::transaction(static function () use ($entry): void {
                    $entry->update(['aliases' => [...$entry->aliases, 'RolledBackAlias']]);
                    throw new \RuntimeException('force rollback');
                });
            } catch (\RuntimeException) {
            }
            $versionAfterRollback = $repository->currentVersion();

            // Зафиксированная транзакция сдвигает версию только после commit.
            $versionInsideTxBeforeCommit = null;
            \Illuminate\Support\Facades\DB::transaction(static function () use ($entry, $repository, &$versionInsideTxBeforeCommit): void {
                $entry->update(['aliases' => [...$entry->aliases, 'ОператорскийНовыйАлиас_P42']]);
                $versionInsideTxBeforeCommit = $repository->currentVersion();
            });

            $v2 = $repository->currentVersion();
            $updatedBlock = $generator->generateForStep(\App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows);
            $updatedComposed = $composer->compose(\App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows);
            $stepKeyV2 = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForStep(
                'estimate',
                \App\Enums\Procurement\Analyzers\Estimate\EstimatePromptStep::ExtractionRows->value,
                $v2,
            );

            return [
                'warmed_is_non_empty_array' => is_array($warmedPayload) && $warmedPayload !== [],
                'version_before_rollback' => $versionBeforeRollback,
                'version_after_rollback' => $versionAfterRollback,
                'v1' => $v1,
                'version_inside_tx_before_commit' => $versionInsideTxBeforeCommit,
                'v2' => $v2,
                'block_changed' => $updatedBlock !== $initialBlock,
                'block_has_alias' => str_contains($updatedBlock, 'ОператорскийНовыйАлиас_P42'),
                'system_has_alias' => str_contains($updatedComposed->systemPart, 'ОператорскийНовыйАлиас_P42'),
                'hash_changed' => $updatedComposed->rulesHash !== $initialComposed->rulesHash,
                'v2_warmed' => is_array($redis->get($stepKeyV2)) && $redis->get($stepKeyV2) !== [],
            ];
        PHP);

        expect($result['warmed_is_non_empty_array'])->toBeTrue()
            ->and($result['version_after_rollback'])->toBe($result['version_before_rollback'])
            ->and($result['version_inside_tx_before_commit'])->toBe($result['v1'])
            ->and($result['v2'])->toBeString()->not->toBe('')
            ->and($result['v2'])->not->toBe($result['v1'])
            ->and($result['block_changed'])->toBeTrue()
            ->and($result['block_has_alias'])->toBeTrue()
            ->and($result['system_has_alias'])->toBeTrue()
            ->and($result['hash_changed'])->toBeTrue()
            ->and($result['v2_warmed'])->toBeTrue();
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \App\Models\Llm\ParsingDictionary::query()->delete();
            \ControLlm\Infrastructure\Eloquent\Prompt::query()->delete();
            app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
            return ['cleaned' => true];
        PHP);
    }

    // 2. Внутри активной транзакции (RefreshDatabase / DB::transaction) запись в Redis запрещена.
    app(ParsingDictionarySeeder::class)->run();
    $repository = app(ParsingDictionaryRepository::class);
    $versionInsideTx = $repository->currentVersion();
    $stepKeyInsideTx = ParsingDictionaryRepository::cacheKeyForStep('estimate', EstimatePromptStep::ExtractionRows->value, $versionInsideTx);
    Cache::store('redis')->forget($stepKeyInsideTx);

    $repository->activeForStep(EstimatePromptStep::ExtractionRows);
    expect(Cache::store('redis')->get($stepKeyInsideTx))->toBeNull();
});

test('удаление или деактивация записи и словаря также мгновенно инвалидируют Redis-кэш', function (): void {
    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            app(\Database\Seeders\ParsingDictionarySeeder::class)->run();

            $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
            $v1 = $repository->currentVersion();
            $codeKeyV1 = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForCode('estimate_total_labels', $v1);

            $before = $repository->findByCode('estimate_total_labels');
            $warmed = \Illuminate\Support\Facades\Cache::store('redis')->get($codeKeyV1);

            $dictionary = \App\Models\Llm\ParsingDictionary::query()->where('code', 'estimate_total_labels')->firstOrFail();
            $dictionary->update(['is_active' => false]);

            $v2 = $repository->currentVersion();
            $after = $repository->findByCode('estimate_total_labels');

            return [
                'before_not_null' => $before !== null,
                'warmed_is_array' => is_array($warmed),
                'v1' => $v1,
                'v2' => $v2,
                'after_is_null' => $after === null,
            ];
        PHP);

        expect($result['before_not_null'])->toBeTrue()
            ->and($result['warmed_is_array'])->toBeTrue()
            ->and($result['v2'])->toBeString()->not->toBe('')
            ->and($result['v2'])->not->toBe($result['v1'])
            ->and($result['after_is_null'])->toBeTrue();
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \App\Models\Llm\ParsingDictionary::query()->delete();
            app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
            return ['cleaned' => true];
        PHP);
    }

    // Проверка отсутствия PG ENUM и closed CHECK IN на таблицах словарей.
    $checks = DB::select(<<<'SQL'
        SELECT conname, pg_get_constraintdef(oid) AS def
        FROM pg_constraint
        WHERE conrelid IN ('llm_parsing_dictionaries'::regclass, 'llm_parsing_dictionary_entries'::regclass)
          AND contype = 'c'
    SQL);
    expect($checks)->toBe([]);
});

test('2-worker race: медленный cache-miss читателя не перезаписывает свежезафиксированную правку', function (): void {
    withIsolatedDictionaryCachePrefix('agelto_p42_race', static function (string $racePrefix): void {
        try {
            $setup = ConcurrentTransactions::execute(<<<'PHP'
                \App\Models\Llm\ParsingDictionary::query()->delete();
                app(\Database\Seeders\ParsingDictionarySeeder::class)->run();
                $redis = \Illuminate\Support\Facades\Cache::store('redis');
                $redis->forget('p42:race:editor_armed');
                $redis->forget('p42:race:reader_paused');
                $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
                $repository->invalidateAll();
                return [
                    'v_start' => $repository->currentVersion(),
                    'cache_prefix' => config('cache.prefix'),
                ];
            PHP);

            $vStart = (string) $setup['v_start'];
            expect($setup['cache_prefix'])->toBe($racePrefix);

            $slowReader = <<<'PHP'
                $redis = \Illuminate\Support\Facades\Cache::store('redis');
                $deadline = hrtime(true) + \Tests\Support\Barrier::nanoseconds();
                while (! $redis->get('p42:race:editor_armed')) {
                    if (hrtime(true) > $deadline) {
                        throw new \RuntimeException('Timed out waiting for editor arm.');
                    }
                    usleep(5_000);
                }

                $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
                $vBefore = $repository->currentVersion();
                $intercepted = false;

                \Illuminate\Support\Facades\DB::listen(static function (\Illuminate\Database\Events\QueryExecuted $query) use (&$intercepted, $redis): void {
                    if ($intercepted || ! str_contains($query->sql, 'llm_parsing_dictionary_entries')) {
                        return;
                    }
                    $intercepted = true;
                    $redis->put('p42:race:reader_paused', 1, 30);
                    // Блокируемся до завершения коммита и инвалидации воркера editor.
                    \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(818422)');
                    \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(818422)');
                });

                $staleInFlight = $repository->findByCode('estimate_column_headers');
                $vAfter = $repository->currentVersion();
                $staleSlotAfterWriteAttempt = $redis->get(\App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForCode('estimate_column_headers', $vBefore));
                $freshAfterRace = $repository->findByCode('estimate_column_headers');

                $freshAliases = [];
                foreach ($freshAfterRace['entries'] ?? [] as $entry) {
                    if ($entry['canonical_key'] === 'position_no') {
                        $freshAliases = $entry['aliases'];
                    }
                }

                return [
                    'cache_prefix' => config('cache.prefix'),
                    'intercepted' => $intercepted,
                    'v_before' => $vBefore,
                    'v_after' => $vAfter,
                    'stale_slot_is_null' => $staleSlotAfterWriteAttempt === null,
                    'stale_in_flight_had_winner' => str_contains(json_encode($staleInFlight, JSON_THROW_ON_ERROR), 'RaceWinner_P42'),
                    'fresh_has_winner' => in_array('RaceWinner_P42', $freshAliases, true),
                ];
            PHP;

            $editor = <<<'PHP'
                $redis = \Illuminate\Support\Facades\Cache::store('redis');
                \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_lock(818422)');
                try {
                    $redis->put('p42:race:editor_armed', 1, 30);

                    $deadline = hrtime(true) + \Tests\Support\Barrier::nanoseconds();
                    while (! $redis->get('p42:race:reader_paused')) {
                        if (hrtime(true) > $deadline) {
                            throw new \RuntimeException('Timed out waiting for slow reader pause.');
                        }
                        usleep(5_000);
                    }

                    \Illuminate\Support\Facades\DB::transaction(static function (): void {
                        $dictionary = \App\Models\Llm\ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
                        $entry = \App\Models\Llm\ParsingDictionaryEntry::query()
                            ->where('dictionary_id', $dictionary->id)
                            ->where('canonical_key', 'position_no')
                            ->firstOrFail();
                        $entry->update(['aliases' => [...$entry->aliases, 'RaceWinner_P42']]);
                    });
                } finally {
                    \Illuminate\Support\Facades\DB::selectOne('SELECT pg_advisory_unlock(818422)');
                }

                $fresh = app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->findByCode('estimate_column_headers');
                $aliases = [];
                foreach ($fresh['entries'] ?? [] as $entry) {
                    if ($entry['canonical_key'] === 'position_no') {
                        $aliases = $entry['aliases'];
                    }
                }

                return [
                    'cache_prefix' => config('cache.prefix'),
                    'editor_sees_winner' => in_array('RaceWinner_P42', $aliases, true),
                ];
            PHP;

            $results = ConcurrentTransactions::concurrently([
                'slow_reader' => $slowReader,
                'editor' => $editor,
            ]);

            expect($results['slow_reader']['cache_prefix'])->toBe($racePrefix)
                ->and($results['editor']['cache_prefix'])->toBe($racePrefix)
                ->and($results['slow_reader']['intercepted'])->toBeTrue()
                ->and($results['slow_reader']['v_before'])->toBe($vStart)
                ->and($results['slow_reader']['v_after'])->not->toBe($vStart)
                ->and($results['slow_reader']['stale_slot_is_null'])->toBeTrue()
                ->and($results['slow_reader']['stale_in_flight_had_winner'])->toBeFalse()
                ->and($results['slow_reader']['fresh_has_winner'])->toBeTrue()
                ->and($results['editor']['editor_sees_winner'])->toBeTrue();
        } finally {
            ConcurrentTransactions::execute(<<<'PHP'
                $redis = \Illuminate\Support\Facades\Cache::store('redis');
                $redis->forget('p42:race:editor_armed');
                $redis->forget('p42:race:reader_paused');
                $redis->forget(\App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY);
                \App\Models\Llm\ParsingDictionary::query()->delete();
                app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
                return ['cleaned' => true];
            PHP);
        }
    });
});

test('код словаря _index и другие спецкоды не конфликтуют с метаданными Redis-кэша', function (): void {
    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
            $redis = \Illuminate\Support\Facades\Cache::store('redis');

            $dict = \App\Models\Llm\ParsingDictionary::factory()->create([
                'code' => '_index',
                'document_type' => 'estimate',
                'applies_to_steps' => ['extraction:rows'],
                'is_active' => true,
            ]);
            \App\Models\Llm\ParsingDictionaryEntry::factory()->create([
                'dictionary_id' => $dict->id,
                'canonical_key' => 'special_entry',
                'aliases' => ['СпецАлиас'],
                'is_active' => true,
            ]);

            $v1 = $repository->currentVersion();
            $loaded = $repository->findByCode('_index');
            $preview = $repository->findForPreview($dict->id);

            $codeKey = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForCode('_index', $v1);
            $previewKey = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForPreview($dict->id, $v1);
            $metaVersionBefore = $redis->get(\App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY);

            $repository->invalidateAll();
            $v2 = $repository->currentVersion();

            return [
                'code_key' => $codeKey,
                'preview_key' => $previewKey,
                'version_key' => \App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY,
                'loaded_code' => $loaded['code'] ?? null,
                'preview_code' => $preview['code'] ?? null,
                'code_cached_is_array' => is_array($redis->get($codeKey)),
                'preview_cached_is_array' => is_array($redis->get($previewKey)),
                'meta_version_token' => is_string($metaVersionBefore) && $metaVersionBefore !== '',
                'v1' => $v1,
                'v2' => $v2,
            ];
        PHP);

        expect($result['code_key'])->toBe("llm:parsing_dict:v{$result['v1']}:code:_index")
            ->and($result['preview_key'])->toStartWith("llm:parsing_dict:v{$result['v1']}:preview:")
            ->and($result['version_key'])->toBe('llm:parsing_dict:meta:version')
            ->and($result['code_key'])->not->toBe($result['version_key'])
            ->and($result['loaded_code'])->toBe('_index')
            ->and($result['preview_code'])->toBe('_index')
            ->and($result['code_cached_is_array'])->toBeTrue()
            ->and($result['preview_cached_is_array'])->toBeTrue()
            ->and($result['meta_version_token'])->toBeTrue()
            ->and($result['v2'])->toBeString()->not->toBe('')
            ->and($result['v2'])->not->toBe($result['v1']);
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \App\Models\Llm\ParsingDictionary::query()->delete();
            app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
            return ['cleaned' => true];
        PHP);
    }
});

test('ParsingDictionarySeeder под WithoutModelEvents (как в DatabaseSeeder) сбрасывает прогретый Redis-кэш', function (): void {
    expect(in_array(WithoutModelEvents::class, class_uses_recursive(DatabaseSeeder::class), true))->toBeTrue();

    try {
        $result = ConcurrentTransactions::execute(<<<'PHP'
            \App\Models\Llm\ParsingDictionary::query()->delete();
            $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
            $repository->invalidateAll();

            // Прогреваем Redis-кэш до запуска сидера (фиксирует null/пусто в кэше v_before).
            $vBefore = $repository->currentVersion();
            $beforeCode = $repository->findByCode('estimate_column_headers');
            $beforeStep = $repository->forStep('estimate', 'extraction:rows');
            $codeKeyVBefore = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForCode('estimate_column_headers', $vBefore);
            $warmedEmpty = \Illuminate\Support\Facades\Cache::store('redis')->get($codeKeyVBefore);

            // Запускаем сидер с отключёнными модельными событиями (идентично DatabaseSeeder::WithoutModelEvents).
            $seeder = new class extends \Illuminate\Database\Seeder {
                use \Illuminate\Database\Console\Seeds\WithoutModelEvents;

                public function run(): void
                {
                    $this->call(\Database\Seeders\ParsingDictionarySeeder::class);
                }
            };
            $seeder->setContainer(app())->__invoke();

            $vAfter = $repository->currentVersion();
            $afterCode = $repository->findByCode('estimate_column_headers');
            $afterStep = $repository->forStep('estimate', 'extraction:rows');

            return [
                'before_code_is_null' => $beforeCode === null,
                'before_step_empty' => $beforeStep === [],
                'warmed_empty_array' => $warmedEmpty === [],
                'v_before' => $vBefore,
                'v_after' => $vAfter,
                'after_entries_count' => count($afterCode['entries'] ?? []),
                'after_step_count' => count($afterStep),
            ];
        PHP);

        expect($result['before_code_is_null'])->toBeTrue()
            ->and($result['before_step_empty'])->toBeTrue()
            ->and($result['warmed_empty_array'])->toBeTrue()
            ->and($result['v_after'])->toBeString()->not->toBe('')
            ->and($result['v_after'])->not->toBe($result['v_before'])
            ->and($result['after_entries_count'])->toBe(22)
            ->and($result['after_step_count'])->toBeGreaterThan(0);
    } finally {
        ConcurrentTransactions::execute(<<<'PHP'
            \App\Models\Llm\ParsingDictionary::query()->delete();
            app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
            return ['cleaned' => true];
        PHP);
    }
});

test('удаление meta:version при allkeys-lru не воскрешает кэш старого поколения A', function (): void {
    withIsolatedDictionaryCachePrefix('agelto_p42_evict', static function (): void {
        try {
            $result = ConcurrentTransactions::execute(<<<'PHP'
                \App\Models\Llm\ParsingDictionary::query()->delete();
                app(\Database\Seeders\ParsingDictionarySeeder::class)->run();

                $repository = app(\App\Repositories\Llm\ParsingDictionaryRepository::class);
                $redis = \Illuminate\Support\Facades\Cache::store('redis');

                // 1. Прогреваем поколение A.
                $tokenA = $repository->currentVersion();
                $keyA = \App\Repositories\Llm\ParsingDictionaryRepository::cacheKeyForCode('estimate_column_headers', $tokenA);
                $warmA = $repository->findByCode('estimate_column_headers');
                $cachedA = $redis->get($keyA);

                // 2. Обновляем БД и инвалидируем кэш в поколение B.
                $dictionary = \App\Models\Llm\ParsingDictionary::query()->where('code', 'estimate_column_headers')->firstOrFail();
                $entry = \App\Models\Llm\ParsingDictionaryEntry::query()
                    ->where('dictionary_id', $dictionary->id)
                    ->where('canonical_key', 'position_no')
                    ->firstOrFail();
                $entry->update(['aliases' => [...$entry->aliases, 'FreshAfterEviction_P42']]);

                $tokenB = $repository->currentVersion();

                // 3. Эмулируем вытеснение ONLY meta:version политикой allkeys-lru, пока payload поколения A ещё в Redis.
                $redis->forget(\App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY);
                $metaAfterEviction = $redis->get(\App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY);
                $stalePayloadStillCached = is_array($redis->get($keyA))
                    && ! str_contains(json_encode($redis->get($keyA), JSON_THROW_ON_ERROR), 'FreshAfterEviction_P42');

                // 4. Чтение после потери meta:version должно сгенерировать новый токен C и вернуть свежие данные из БД.
                $afterEviction = $repository->findByCode('estimate_column_headers');
                $tokenC = $repository->currentVersion();

                return [
                    'token_a' => $tokenA,
                    'token_b' => $tokenB,
                    'token_c' => $tokenC,
                    'warm_a_had_fresh' => str_contains(json_encode($warmA, JSON_THROW_ON_ERROR), 'FreshAfterEviction_P42'),
                    'cached_a_is_array' => is_array($cachedA),
                    'meta_after_eviction_is_null' => $metaAfterEviction === null,
                    'stale_payload_still_cached' => $stalePayloadStillCached,
                    'after_eviction_has_fresh' => str_contains(json_encode($afterEviction, JSON_THROW_ON_ERROR), 'FreshAfterEviction_P42'),
                ];
            PHP);

            expect($result['warm_a_had_fresh'])->toBeFalse()
                ->and($result['cached_a_is_array'])->toBeTrue()
                ->and($result['token_b'])->toBeString()->not->toBe('')
                ->and($result['token_b'])->not->toBe($result['token_a'])
                ->and($result['meta_after_eviction_is_null'])->toBeTrue()
                ->and($result['stale_payload_still_cached'])->toBeTrue()
                ->and($result['token_c'])->toBeString()->not->toBe('')
                ->and($result['token_c'])->not->toBe($result['token_a'])
                ->and($result['token_c'])->not->toBe($result['token_b'])
                ->and($result['after_eviction_has_fresh'])->toBeTrue();
        } finally {
            ConcurrentTransactions::execute(<<<'PHP'
                $redis = \Illuminate\Support\Facades\Cache::store('redis');
                $redis->forget(\App\Repositories\Llm\ParsingDictionaryRepository::VERSION_KEY);
                \App\Models\Llm\ParsingDictionary::query()->delete();
                app(\App\Repositories\Llm\ParsingDictionaryRepository::class)->invalidateAll();
                return ['cleaned' => true];
            PHP);
        }
    });
});
