<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Llm\Provider;
use Illuminate\Database\Seeder;

/**
 * Временный сидер Phase 0 для `llm_providers` после удаления `llm_routes`.
 * Полный каталог моделей, аккаунтов и политик маршрутизации (`LlmCatalogSeeder`)
 * и удаление этого сидера выполняются в P2.1.
 */
final class AiRoutingSeeder extends Seeder
{
    public function run(): void
    {
        Provider::query()->firstOrCreate(
            ['code' => 'gemini'],
            [
                'driver' => 'gemini',
                'transport_kind' => 'direct_api',
                'base_url' => null,
                'is_active' => true,
            ],
        );
    }
}
