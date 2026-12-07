<?php

declare(strict_types=1);

use App\Models\Llm\Provider;
use Database\Seeders\AiRoutingSeeder;
use Illuminate\Support\Facades\DB;

test('сидер создаёт провайдера gemini с transport_kind и connection_config', function (): void {
    (new AiRoutingSeeder)->run();

    $provider = Provider::query()->where('code', 'gemini')->sole();
    $jsonType = DB::selectOne("SELECT jsonb_typeof(connection_config) AS kind FROM llm_providers WHERE code = 'gemini'");

    expect($provider->driver)->toBe('gemini')
        ->and($provider->transport_kind)->toBe('direct_api')
        ->and($provider->connection_config->all())->toBe([])
        ->and($jsonType?->kind)->toBe('object')
        ->and($provider->is_active)->toBeTrue();
});

test('сидер идемпотентен — повторный запуск не плодит дублей и сохраняет операторский connection_config', function (): void {
    (new AiRoutingSeeder)->run();

    Provider::query()->where('code', 'gemini')->update([
        'connection_config' => json_encode(['timeout_seconds' => 45], JSON_THROW_ON_ERROR),
    ]);

    (new AiRoutingSeeder)->run();

    $provider = Provider::query()->where('code', 'gemini')->sole();
    expect(Provider::query()->count())->toBe(1)
        ->and($provider->connection_config->all())->toBe(['timeout_seconds' => 45]);
});
