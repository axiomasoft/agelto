<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'llm.profiles_json' => '{}',
        'llm.analysis_profile' => 'example',
        'llm.credentials' => ['example-key' => 'fixture-only'],
        'llm.profiles' => ['example' => [
            'credential_key' => 'example-key', 'provider' => 'openai',
            'origin' => 'https://api.openai.com', 'model' => 'fixture-model',
            'reasoning_effort' => 'low', 'max_output_tokens' => 100,
            'input_max_tokens' => 1000, 'thinking_max_tokens' => 50,
            'low_speed_seconds' => 10, 'request_timeout_seconds' => 30,
        ]],
        'llm.model_pricing' => ['fixture-model' => [
            'currency' => 'USD', 'input_per_million' => 10,
            'output_per_million' => 20, 'thinking_per_million' => 5,
            'cached_input_per_million' => 2, 'thinking_included_in_output' => true,
        ]],
    ]);
});

test('явный встроенный профиль формирует и регистрирует привязку без сетевых обращений', function (): void {
    $config = new AnalysisConfiguration;
    $registry = new AnalysisProviderConnections;
    $config->provision($registry);
    $connection = $registry->preferred();

    expect($config->selected)->toBe('example')
        ->and($connection->context->provider)->toBe('openai')
        ->and($connection->context->model)->toBe('fixture-model')
        ->and($connection->context->thinking)->toBe(['effort' => 'low'])
        ->and($connection->credential())->toBe('fixture-only')
        ->and($connection->origin)->toBe('https://api.openai.com')
        ->and($connection->pricing->cachedInputPerMillion)->toBe(2)
        ->and($registry->named('example'))->toBe($connection);
    Http::assertNothingSent();
});

test('встроенный профиль не активируется при отсутствии обязательных данных', function (string $key, mixed $value, string $message): void {
    config([$key => $value]);
    expect(fn () => new AnalysisConfiguration)->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    ['llm.credentials', [], 'unknown explicit profile'],
    ['llm.profiles.example.provider', 'agenthub', 'no activated owning transport'],
    ['llm.profiles.example.origin', '', 'origin is required'],
    ['llm.model_pricing', [], 'missing pricing catalog entry'],
    ['llm.profiles_json', [], 'explicit profiles'],
]);

test('json профиль сохраняет явно заданные тарифы, таймауты и секрет', function (): void {
    $context = new PinnedLlmContext('openai', 'fixture-account', 'v1', 'fixture-model', 'route/1', ['max_output_tokens' => 100], []);
    $profile = [
        'context' => json_decode($context->json, flags: JSON_THROW_ON_ERROR),
        'origin' => 'https://api.openai.com', 'period_id' => '', 'credential_key' => 'example-key',
        'low_speed_seconds' => 10, 'request_timeout_seconds' => 30,
        'pricing' => [
            'currency' => 'USD', 'version' => 'fixture/1', 'input_max_tokens' => 1000,
            'output_max_tokens' => 100, 'thinking_max_tokens' => 0, 'thinking_included_in_output' => true,
            'input_per_million' => 10, 'output_per_million' => 20, 'thinking_per_million' => 0,
            'fixed_charge' => 0, 'bound_evidence' => 'fixture', 'valid_until' => '2099-01-01T00:00:00Z',
            'cached_input_per_million' => 2,
        ],
    ];
    config(['llm.profiles_json' => json_encode(['example' => $profile], JSON_THROW_ON_ERROR)]);
    $connection = (new AnalysisConfiguration)->connections['example'];
    expect($connection->context->json)->toBe($context->json)
        ->and($connection->credential())->toBe('fixture-only')
        ->and($connection->pricing->cachedInputPerMillion)->toBe(2)
        ->and($connection->periodId)->toBe('');

    $profile['unexpected'] = true;
    config(['llm.profiles_json' => json_encode(['example' => $profile], JSON_THROW_ON_ERROR)]);
    expect(fn () => new AnalysisConfiguration)->toThrow(InvalidArgumentException::class, 'closed schema');
    Http::assertNothingSent();
});
