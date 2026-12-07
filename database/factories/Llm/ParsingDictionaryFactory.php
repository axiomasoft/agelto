<?php

declare(strict_types=1);

namespace Database\Factories\Llm;

use App\Models\Llm\ParsingDictionary;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ParsingDictionary>
 */
final class ParsingDictionaryFactory extends Factory
{
    protected $model = ParsingDictionary::class;

    public function definition(): array
    {
        return [
            'code' => fake()->unique()->slug(2),
            'document_type' => 'estimate',
            'applies_to_steps' => ['extraction:rows'],
            'kind' => 'prompt_aliases',
            'title' => fake()->sentence(3),
            'description' => null,
            'is_active' => true,
            'sort_order' => 100,
        ];
    }
}
