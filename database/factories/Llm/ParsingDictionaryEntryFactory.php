<?php

declare(strict_types=1);

namespace Database\Factories\Llm;

use App\Models\Llm\ParsingDictionary;
use App\Models\Llm\ParsingDictionaryEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ParsingDictionaryEntry>
 */
final class ParsingDictionaryEntryFactory extends Factory
{
    protected $model = ParsingDictionaryEntry::class;

    public function definition(): array
    {
        return [
            'dictionary_id' => ParsingDictionary::factory(),
            'canonical_key' => fake()->unique()->slug(2),
            'description' => fake()->sentence(4),
            'aliases' => ['Алиас 1', 'Алиас 2'],
            'match_mode' => 'semantic',
            'is_active' => true,
            'sort_order' => 100,
        ];
    }
}
