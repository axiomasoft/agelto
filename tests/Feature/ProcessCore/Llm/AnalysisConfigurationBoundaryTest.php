<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\PricingSnapshot;
use App\Dto\Llm\Requests\ProviderUsage;
use App\Enums\Llm\OperationPurpose;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\Provider;
use App\Services\Procurement\Extraction\Orchestration\AnalysisConfiguration;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(LlmCatalogSeeder::class);
    config([
        'llm.profiles_json' => '{}',
        'llm.analysis_profile' => 'openai',
        'llm.credentials' => ['openai' => 'fixture-openai', 'gemini' => 'fixture-gemini'],
    ]);
});

test('явный профиль каталога формирует и регистрирует привязку без сетевых обращений', function (): void {
    $config = new AnalysisConfiguration;
    $registry = new AnalysisProviderConnections;
    $config->provision($registry);
    $connection = $registry->preferred();

    expect($config->selected)->toBe('openai')
        ->and($connection->context->provider)->toBe('openai')
        ->and($connection->context->model)->toBe('gpt-6-luna')
        ->and($connection->context->thinking)->toBe([])
        ->and($connection->credential())->toBe('fixture-openai')
        ->and($connection->origin)->toBe('https://api.openai.com')
        ->and($connection->pricing->schemaVersion)->toBe(2)
        ->and($connection->pricing->longContextThresholdTokens)->toBe(272_000)
        ->and($connection->pricing->longContextInputMultiplier)->toBe('2.0')
        ->and($connection->pricing->longContextOutputMultiplier)->toBe('1.5')
        ->and($connection->pricing->cacheWrite30mPerMillion)->toBe(125_000)
        ->and($connection->pricing->cacheWrite12hPerMillion)->toBe(250_000)
        ->and($connection->pricing->cachedInputPerMillion)->toBe(10_000)
        ->and($registry->named('openai'))->toBe($connection);

    config(['llm.analysis_profile' => 'gemini']);
    $gemini = (new AnalysisConfiguration)->connections['gemini'];
    expect($gemini->context->provider)->toBe('gemini')
        ->and($gemini->context->model)->toBe('gemini-4-hydrogen')
        ->and($gemini->context->thinking)->toBe(['level' => 'medium'])
        ->and($gemini->credential())->toBe('fixture-gemini')
        ->and($gemini->origin)->toBe('https://generativelanguage.googleapis.com');

    Http::assertNothingSent();
});

test('профиль каталога резолвит credential_key и budget_account_id настроенного прямого аккаунта', function (): void {
    $openai = Provider::query()->where('code', 'openai')->sole();
    LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'openai-prod-custom',
        'credential_key' => 'custom_openai_ref',
        'budget_account_id' => 'openai-budget-custom',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    config([
        'llm.analysis_profile' => 'openai',
        'llm.credentials' => ['custom_openai_ref' => 'secret-from-account-ref'],
    ]);

    $connection = (new AnalysisConfiguration)->connections['openai'];
    expect($connection->context->account)->toBe('openai-budget-custom')
        ->and($connection->credential())->toBe('secret-from-account-ref');
});

test('каталожный профиль не активируется при отсутствии обязательных данных', function (callable $mutate, string $message): void {
    $mutate();
    expect(fn () => new AnalysisConfiguration)->toThrow(InvalidArgumentException::class, $message);
    Http::assertNothingSent();
})->with([
    'empty credentials' => [fn () => config(['llm.credentials' => []]), 'unknown explicit profile'],
    'agenthub direct profile forbidden' => [fn () => config(['llm.analysis_profile' => 'agenthub']), 'no activated owning transport'],
    'missing provider origin' => [fn () => Provider::query()->where('code', 'openai')->update(['base_url' => '']), 'origin is required'],
    'no active catalog models' => [fn () => LlmModel::query()->where('vendor', 'openai')->update(['is_active' => false]), 'no active model'],
    'invalid profiles_json type' => [fn () => config(['llm.profiles_json' => []]), 'explicit profiles'],
]);

test('json профиль сохраняет явно заданные тарифы, таймауты и секрет', function (): void {
    config(['llm.credentials' => ['example-key' => 'fixture-only'], 'llm.analysis_profile' => 'example']);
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

test('json профиль с валидными credentials отклоняет запрещённую модель gemini-4-argon и EOL модели', function (string $badModel): void {
    config(['llm.credentials' => ['example-key' => 'fixture-only'], 'llm.analysis_profile' => 'example']);
    $context = new PinnedLlmContext('gemini', 'fixture-account', 'v1', $badModel, 'route/1', ['max_output_tokens' => 100], ['level' => 'low']);
    $profile = [
        'context' => json_decode($context->json, flags: JSON_THROW_ON_ERROR),
        'origin' => 'https://generativelanguage.googleapis.com', 'period_id' => '', 'credential_key' => 'example-key',
        'pricing' => [
            'currency' => 'USD', 'version' => 'fixture/1', 'input_max_tokens' => 1000,
            'output_max_tokens' => 100, 'thinking_max_tokens' => 0, 'thinking_included_in_output' => false,
            'input_per_million' => 10, 'output_per_million' => 20, 'thinking_per_million' => 20,
            'fixed_charge' => 0, 'bound_evidence' => 'fixture', 'valid_until' => '2099-01-01T00:00:00Z',
        ],
    ];
    config(['llm.profiles_json' => json_encode(['example' => $profile], JSON_THROW_ON_ERROR)]);

    expect(fn () => new AnalysisConfiguration)->toThrow(InvalidArgumentException::class);
})->with(['gemini-4-argon', 'gpt-6.1-tera', 'gemini-4-hydrogen-latest']);

test('PricingSnapshot поддерживает round-trip v1 и v2 со всеми полями и множителями long-context', function (): void {
    $v1 = new PricingSnapshot(
        currency: 'USD', version: 'v1/1', purpose: OperationPurpose::Generate,
        inputMaxTokens: 100_000, outputMaxTokens: 4_000, thinkingMaxTokens: 0, thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000, outputPerMillion: 5_000_000, thinkingPerMillion: 0,
        fixedCharge: 0, cacheCreateCharge: 0, storageTokenHoursMax: 0, storagePerTokenHour: 0,
        boundEvidence: 'fixture:v1', validUntil: '2099-01-01T00:00:00Z', cachedInputPerMillion: 50_000,
    );
    $v1Restored = PricingSnapshot::restore($v1->json);
    expect($v1Restored->schemaVersion)->toBe(1)
        ->and($v1Restored->upperBound)->toBe('0.12000000')
        ->and($v1Restored->longContextThresholdTokens)->toBeNull();

    $v2 = new PricingSnapshot(
        currency: 'USD', version: 'catalog/2', purpose: OperationPurpose::Generate,
        inputMaxTokens: 300_000, outputMaxTokens: 10_000, thinkingMaxTokens: 10_000, thinkingIncludedInOutput: true,
        inputPerMillion: 1_000_000, outputPerMillion: 5_000_000, thinkingPerMillion: 5_000_000,
        fixedCharge: 0, cacheCreateCharge: 0, storageTokenHoursMax: 0, storagePerTokenHour: 0,
        boundEvidence: 'db:llm_models:gpt-6.1-terra', validUntil: '2099-01-01T00:00:00Z',
        cachedInputPerMillion: 50_000,
        schemaVersion: 2,
        cacheWrite30mPerMillion: 1_250_000,
        cacheWrite12hPerMillion: 2_500_000,
        longContextThresholdTokens: 272_000,
        longContextInputMultiplier: '2.0',
        longContextOutputMultiplier: '1.5',
        serviceTier: 'standard',
        tierMultiplier: '1.0',
        regionalMultiplier: '1.1',
        plannedCacheTtl: '30m',
    );
    $v2Restored = PricingSnapshot::restore($v2->json);
    expect($v2Restored->schemaVersion)->toBe(2)
        ->and($v2Restored->cacheWrite30mPerMillion)->toBe(1_250_000)
        ->and($v2Restored->cacheWrite12hPerMillion)->toBe(2_500_000)
        ->and($v2Restored->longContextThresholdTokens)->toBe(272_000)
        ->and($v2Restored->longContextInputMultiplier)->toBe('2.0')
        ->and($v2Restored->longContextOutputMultiplier)->toBe('1.5')
        ->and($v2Restored->serviceTier)->toBe('standard')
        ->and($v2Restored->tierMultiplier)->toBe('1.0')
        ->and($v2Restored->regionalMultiplier)->toBe('1.1')
        ->and($v2Restored->plannedCacheTtl)->toBe('30m')
        ->and($v2Restored->upperBound)->toBe('0.90750000')
        ->and($v2Restored->calculateActualCost(new ProviderUsage(300_000, 0, 10_000, 0, 0, false)))->toBe('0.74250000');
});
