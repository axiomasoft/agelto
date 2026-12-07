<?php

declare(strict_types=1);

use App\Models\Llm\Provider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

test('llm:agenthub:register-webhook регистрирует endpoint, сохраняет только webhook_endpoint_id и не сохраняет секрет в БД', function (): void {
    config([
        'app.url' => 'http://app:8080',
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.agenthub.connections.default.webhook_secret_key' => 'agenthub_webhook_secret',
        'llm.credentials.agenthub_default' => 'client-token-123',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => ['api_version' => 'v1'],
        ],
    );

    $endpointId = 'aaaaaaaa-bbbb-4ccc-8ddd-111111111111';
    $signingSecret = str_repeat('ab', 32);

    Http::fake([
        'http://agenthub:8080/v1/webhooks' => Http::sequence()
            ->push(['data' => []], 200)
            ->push([
                'id' => $endpointId,
                'url' => 'http://app:8080/api/agenthub/v1/webhook',
                'enabled' => true,
                'signing_secret' => $signingSecret,
            ], 201),
    ]);

    $this->artisan('llm:agenthub:register-webhook')
        ->expectsOutputToContain($endpointId)
        ->expectsOutputToContain('AGENTHUB_WEBHOOK_SECRET='.$signingSecret)
        ->assertExitCode(0);

    $provider = Provider::query()->where('code', 'agenthub')->sole();
    $config = $provider->connection_config->all();

    expect($config['webhook_endpoint_id'] ?? null)->toBe($endpointId)
        ->and($config['webhook_secret_key'] ?? null)->toBe('agenthub_webhook_secret')
        ->and($config['api_version'] ?? null)->toBe('v1')
        ->and($config)->not->toHaveKey('signing_secret')
        ->and($config)->not->toHaveKey('webhook_secret')
        ->and(json_encode($config, JSON_THROW_ON_ERROR))->not->toContain($signingSecret);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://agenthub:8080/v1/webhooks'
        && $request->data()['url'] === 'http://app:8080/api/agenthub/v1/webhook'
        && $request->hasHeader('Authorization', 'Bearer client-token-123'));
});

test('llm:agenthub:register-webhook идемпотентен при уже зарегистрированном URL', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.credentials.agenthub_default' => 'client-token-123',
    ]);

    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'is_active' => true,
            'connection_config' => [],
        ],
    );

    $existingId = 'bbbbbbbb-cccc-4ddd-8eee-222222222222';
    Http::fake([
        'http://agenthub:8080/v1/webhooks' => Http::response([
            'data' => [
                [
                    'id' => $existingId,
                    'url' => 'http://agelto-app:8080/api/agenthub/v1/webhook',
                    'enabled' => true,
                    'created_at' => '2026-12-08T00:00:00Z',
                ],
            ],
        ], 200),
    ]);

    $this->artisan('llm:agenthub:register-webhook', [
        '--url' => 'http://agelto-app:8080/api/agenthub/v1/webhook/',
    ])
        ->expectsOutputToContain($existingId)
        ->assertExitCode(0);

    Http::assertSentCount(1);
    $provider = Provider::query()->where('code', 'agenthub')->sole();
    expect($provider->connection_config->get('webhook_endpoint_id'))->toBe($existingId);
});

test('llm:agenthub:register-webhook завершается ошибкой при отключённом AgentHub', function (): void {
    config(['llm.agenthub.enabled' => false]);

    $this->artisan('llm:agenthub:register-webhook')->assertExitCode(1);
});
