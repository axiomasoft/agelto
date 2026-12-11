<?php

declare(strict_types=1);

namespace Database\Factories\Llm;

use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Provider>
 */
final class ProviderFactory extends Factory
{
    protected $model = Provider::class;

    public function definition(): array
    {
        return [
            'code' => strtolower(substr(fake()->unique()->slug(3), 0, 64)),
            'driver' => 'gemini',
            'transport_kind' => static fn (array $attributes): string => ($attributes['driver'] ?? 'gemini') === 'agenthub'
                ? 'agenthub_gateway'
                : 'direct_api',
            'base_url' => null,
            'is_active' => true,
        ];
    }
}
