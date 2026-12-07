<?php

declare(strict_types=1);

namespace Database\Factories\Llm;

use App\Models\Llm\Provider;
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
            'transport_kind' => 'direct_api',
            'base_url' => null,
            'connection_config' => [],
            'is_active' => true,
        ];
    }
}
