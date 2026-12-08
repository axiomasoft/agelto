<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Parsing\Validation\SafeRegex;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Идемпотентный сидер 7 канонических словарей парсинга (`resources/estimates/ai/dictionaries/*.json`).
 *
 * Использует строго `firstOrCreate` — никогда не перезаписывает правки и дополнения оператора в БД.
 */
final class ParsingDictionarySeeder extends Seeder
{
    /**
     * Exact legacy stock alias snapshots superseded in later releases; if a DB entry still matches
     * an untouched legacy stock snapshot, upgrade it without clobbering operator edits.
     *
     * @var array<string, array<string, list<list<string>>>>
     */
    public const array LEGACY_STOCK_ALIASES = [
        'spreadsheet_row_patterns' => [
            'section' => [
                ['^\\s*раздел\\b'],
            ],
            'subtotal' => [
                ['(?:итого|всего)\\s+по\\s+(?:под)?разделу', '^\\s*итого\\b'],
            ],
        ],
        'estimate_total_labels' => [
            'section_subtotal' => [
                ['итого по разделу', 'всего по разделу', 'итого по подразделу', 'всего по подразделу'],
            ],
            'grand_total' => [
                ['всего по смете', 'итого по смете с ндс', 'всего с ндс', 'всего по смете с учетом ндс', 'всего по смете (ндс не облагается)', 'всего по акту с ндс', 'итого с учетом ндс'],
            ],
        ],
    ];

    public function run(): void
    {
        $directory = resource_path('estimates/ai/dictionaries');
        $files = glob($directory.'/*.json');

        if ($files === false || $files === []) {
            throw new RuntimeException("No dictionary seed files found in {$directory}.");
        }

        sort($files);

        DB::transaction(static function () use ($files): void {
            foreach ($files as $file) {
                $raw = file_get_contents($file);
                if ($raw === false) {
                    throw new RuntimeException("Failed to read dictionary seed file: {$file}.");
                }

                /** @var array{
                 *     code: string,
                 *     document_type?: string,
                 *     applies_to_steps?: list<string>,
                 *     kind: string,
                 *     title: string,
                 *     description?: ?string,
                 *     is_active?: bool,
                 *     sort_order?: int,
                 *     entries: list<array{
                 *         canonical_key: string,
                 *         description?: ?string,
                 *         aliases?: list<string>,
                 *         match_mode?: string,
                 *         is_active?: bool,
                 *         sort_order?: int,
                 *     }>
                 * } $payload */
                $payload = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);

                $dictionary = ParsingDictionary::query()->firstOrCreate(
                    ['code' => $payload['code']],
                    [
                        'document_type' => $payload['document_type'] ?? 'any',
                        'applies_to_steps' => $payload['applies_to_steps'] ?? [],
                        'kind' => $payload['kind'],
                        'title' => $payload['title'],
                        'description' => $payload['description'] ?? null,
                        'is_active' => $payload['is_active'] ?? true,
                        'sort_order' => $payload['sort_order'] ?? 100,
                    ],
                );

                foreach ($payload['entries'] as $entry) {
                    $matchMode = $entry['match_mode'] ?? 'semantic';
                    $aliases = $entry['aliases'] ?? [];

                    if ($matchMode === 'regex') {
                        foreach ($aliases as $regex) {
                            SafeRegex::assertSafeBody($regex);
                        }
                    }

                    $existing = ParsingDictionaryEntry::query()->firstOrCreate(
                        [
                            'dictionary_id' => $dictionary->id,
                            'canonical_key' => $entry['canonical_key'],
                        ],
                        [
                            'description' => $entry['description'] ?? null,
                            'aliases' => $aliases,
                            'match_mode' => $matchMode,
                            'is_active' => $entry['is_active'] ?? true,
                            'sort_order' => $entry['sort_order'] ?? 100,
                        ],
                    );

                    if (! $existing->wasRecentlyCreated) {
                        $legacySets = self::LEGACY_STOCK_ALIASES[$payload['code']][$entry['canonical_key']] ?? [];
                        if ($legacySets !== [] && in_array($existing->aliases, $legacySets, true)) {
                            $existing->update([
                                'aliases' => $aliases,
                                'description' => $entry['description'] ?? $existing->description,
                            ]);
                        }
                    }
                }
            }

            // DatabaseSeeder использует WithoutModelEvents, поэтому observer не срабатывает при сидировании —
            // сбрасываем версионный кэш строго после коммита всех записей.
            DB::afterCommit(static fn () => app(ParsingDictionaryRepository::class)->invalidateAll());
        });
    }
}
