<?php

declare(strict_types=1);

use App\Models\Llm\Provider;
use Database\Seeders\AiRoutingSeeder;

test('сидер создаёт провайдера gemini с transport_kind и connection_config', function (): void {
    (new AiRoutingSeeder)->run();

    $provider = Provider::query()->where('code', 'gemini')->sole();
    expect($provider->driver)->toBe('gemini')
        ->and($provider->transport_kind)->toBe('direct_api')
        ->and($provider->connection_config->all())->toBe([])
        ->and($provider->is_active)->toBeTrue();
});

test('сидер идемпотентен — повторный запуск не плодит дублей и не создаёт второго провайдера', function (): void {
    (new AiRoutingSeeder)->run();
    (new AiRoutingSeeder)->run();

    expect(Provider::query()->count())->toBe(1);
});
