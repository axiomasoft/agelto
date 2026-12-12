<?php

declare(strict_types=1);

use App\Repositories\Health\ReleaseStateRepository;
use App\Services\Health\ReleaseStateReadiness;
use ControLlm\Application\Prompts\PromptCanonSynchronizer;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use Database\Seeders\BaseSeeder;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;

test('LlmCatalogSeeder создаёт 3 провайдера, 8 активных моделей (включая grok-4.7) и 24 политики маршрутизации', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();
    $jsonType = DB::selectOne("SELECT jsonb_typeof(connection_config) AS kind FROM llm_providers WHERE code = 'gemini'");

    expect(Provider::query()->count())->toBe(3)
        ->and($gemini->driver)->toBe('gemini')
        ->and($gemini->transport_kind)->toBe('direct_api')
        ->and($gemini->connection_config->all())->toBe([
            'api_version' => 'v1',
            'wire_protocol' => 'generate_content',
            'supports_interactions_api' => true,
        ])
        ->and($jsonType?->kind)->toBe('object')
        ->and($openai->transport_kind)->toBe('direct_api')
        ->and($agenthub->transport_kind)->toBe('agenthub_gateway');

    $modelKeys = LlmModel::query()->where('is_active', true)->orderBy('sort_order')->pluck('model_key')->all();

    expect($modelKeys)->toBe([
        'gpt-6-luna',
        'gpt-6.1-terra',
        'gemini-4-hydrogen',
        'grok-4.7',
        'gpt-6.2-sol',
        'gpt-6.1-sol',
        'gemini-4-neon',
        'gpt-6.2-astra',
    ])->and(LlmModel::query()->where('model_key', 'gemini-4-argon')->exists())->toBeFalse()
        ->and(LlmRoutingPolicy::query()->where('is_active', true)->count())->toBe(24)
        ->and(DB::table('llm_budget_accounts')->where('account_id', 'agenthub-default')->exists())->toBeTrue();

    /** @var LlmModel $terra */
    $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();
    expect($terra->pricingSchemaVersion())->toBe(2)
        ->and($terra->long_context_threshold_tokens)->toBe(272_000)
        ->and($terra->cacheWrite30mPer1mMicros())->toBe(1_250_000)
        ->and($terra->cacheWrite12hPer1mMicros())->toBe(2_500_000)
        ->and($terra->longContextInputMultiplier())->toBe('2.0')
        ->and($terra->longContextOutputMultiplier())->toBe('1.5')
        ->and($terra->supportsCapability('allows_free_tier_commercial'))->toBeFalse();

    /** @var LlmRoutingPolicy $repairMax */
    $repairMax = LlmRoutingPolicy::query()
        ->where('scope_key', 'estimate')
        ->where('purpose', 'repair')
        ->where('priority', 2)
        ->sole();

    expect($repairMax->model->model_key)->toBe('gpt-6.2-astra')
        ->and($repairMax->minPages())->toBe(1)
        ->and($repairMax->maxPages())->toBe(5)
        ->and($repairMax->max_cost_usd_micros)->toBe(1_500_000);
});

test('LlmCatalogSeeder идемпотентен и сохраняет операторские правки при повторном запуске', function (): void {
    (new LlmCatalogSeeder)->run();

    Provider::query()->where('code', 'gemini')->update([
        'connection_config' => json_encode(['timeout_seconds' => 45], JSON_THROW_ON_ERROR),
    ]);
    LlmModel::query()->where('model_key', 'gpt-6.1-terra')->update(['is_active' => false]);
    LlmRoutingPolicy::query()
        ->where('scope_key', 'any')
        ->where('purpose', 'screening')
        ->where('priority', 0)
        ->update(['effort' => 'low']);

    (new LlmCatalogSeeder)->run();

    expect(Provider::query()->count())->toBe(3)
        ->and(LlmModel::query()->count())->toBe(8)
        ->and(LlmRoutingPolicy::query()->count())->toBe(24)
        ->and(Provider::query()->where('code', 'gemini')->sole()->connection_config->all())->toBe(['timeout_seconds' => 45])
        ->and(LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole()->is_active)->toBeFalse()
        ->and(LlmRoutingPolicy::query()->where('scope_key', 'any')->where('purpose', 'screening')->where('priority', 0)->sole()->effort)->toBe('low');
});

test('BaseSeeder запускает LlmCatalogSeeder вместо удалённого AiRoutingSeeder', function (): void {
    $this->seed(BaseSeeder::class);

    expect(Provider::query()->where('is_active', true)->count())->toBe(3)
        ->and(LlmModel::query()->where('is_active', true)->count())->toBe(8)
        ->and(LlmRoutingPolicy::query()->where('is_active', true)->count())->toBe(24)
        ->and(app(ReleaseStateRepository::class)->hasBaseData())->toBeTrue()
        ->and(app(PromptCanonSynchronizer::class)->drift())->toBe([])
        ->and(app(ReleaseStateReadiness::class)->baseDataIsReady())->toBeTrue();
});

test('каталог отклоняет gemini-4-argon, суффиксы *-latest/*-healthcare/*-cyber, опечатку gpt-6.1-tera и free_noncommercial', function (): void {
    $provider = Provider::query()->create([
        'code' => 'guard-gemini',
        'driver' => 'gemini',
        'transport_kind' => 'direct_api',
        'is_active' => true,
    ]);

    foreach (['gemini-4-argon', 'gpt-6.1-tera', 'gpt-6-luna-latest', 'gpt-6.2-sol-healthcare', 'gpt-6.2-sol-cyber'] as $banned) {
        expect(fn () => LlmModel::query()->create([
            'model_key' => $banned,
            'vendor' => 'gemini',
            'display_name' => $banned,
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 100_000, 'output_per_1m' => 500_000],
        ]))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'forbidden-free-tier',
        'budget_account_id' => 'forbidden-free-tier',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'free_noncommercial',
    ]))->toThrow(InvalidArgumentException::class);
});

test('LlmCatalogSeeder сохраняет изменённый оператором priority политики без дублирования правил', function (): void {
    (new LlmCatalogSeeder)->run();

    $policy = LlmRoutingPolicy::query()
        ->where('scope_key', 'any')
        ->where('purpose', 'screening')
        ->where('complexity_tier', 'triage')
        ->where('priority', 0)
        ->sole();

    $policy->update(['priority' => 10]);

    (new LlmCatalogSeeder)->run();

    expect(LlmRoutingPolicy::query()->count())->toBe(24)
        ->and(LlmRoutingPolicy::query()->whereKey($policy->id)->sole()->priority)->toBe(10);
});

test('ReleaseStateReadiness остаётся ready при отключении A/B-резерва gpt-6.1-sol и fallback-политики', function (): void {
    $this->seed(BaseSeeder::class);

    LlmModel::query()->where('model_key', 'gpt-6.1-sol')->update(['is_active' => false]);
    LlmRoutingPolicy::query()
        ->where('scope_key', 'estimate')
        ->where('purpose', 'repair')
        ->where('priority', 2)
        ->update(['is_active' => false]);

    expect(app(ReleaseStateReadiness::class)->baseDataIsReady())->toBeTrue();
});

test('ReleaseStateReadiness остаётся ready при паузе обоих прямых провайдеров, всех моделей и всех политик маршрутизации', function (): void {
    $this->seed(BaseSeeder::class);

    Provider::query()->whereIn('code', ['gemini', 'openai'])->update(['is_active' => false]);
    LlmModel::query()->update(['is_active' => false]);
    LlmRoutingPolicy::query()->update(['is_active' => false]);

    expect(app(ReleaseStateReadiness::class)->baseDataIsReady())->toBeTrue();
});
