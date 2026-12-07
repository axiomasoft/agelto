<?php

declare(strict_types=1);

use App\Dto\Llm\AgentHub\ExecutionTargetSnapshot;
use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\Provider;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Services\Llm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Llm\AgentHub\AgentHubConnection;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

pest()->group('analysis-execution', 'provider-and-worker-recovery');

test('платная цель AgentHub принимает вложение только с поддержкой вложений и нормализации', function (array $capabilities): void {
    $account = new LlmAccount;
    $account->forceFill([
        'execution_via' => 'agenthub_api',
        'billing_mode' => 'metered_api',
    ]);
    $model = new LlmModel;
    $model->forceFill([
        'capabilities' => [],
    ]);
    $target = new ExecutionTarget;
    $target->forceFill([
        'allowed_efforts' => [],
        'capabilities_override' => $capabilities,
    ]);
    $target->setRelation('account', $account);
    $target->setRelation('model', $model);

    expect(fn () => ExecutionTargetSnapshot::select($target, null, true))
        ->toThrow(InvalidArgumentException::class, 'Цель AgentHub не поддерживает этот режим, усилие или условия тарификации.');
})->with([
    'нет нормализации' => [['supports_attachments' => true]],
    'нормализация отключена' => [['supports_attachments' => true, 'normalized_files' => false]],
    'вложения отключены' => [['supports_attachments' => false, 'normalized_files' => true]],
]);

test('каталог скрывает недоступную учётку для новых запусков и хранит снимок старого запуска', function (string $availability): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        $updated = AgentHubFixtures::catalog(2);
        $updated['targets'][0]['availability'] = $availability;
        AgentHubFixtures::json($wire, '/v1/catalog', $updated);

        $sync = app(AgentHubCatalogSynchronizer::class);
        expect($sync->sync())->toBe(1);
        $target = ExecutionTarget::query()->selectable()->sole();
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context(AgentHubConnection::configured('default'), 'attached_document_dialogue');
        AgentHubFixtures::tickRemote($target->id);

        expect($sync->sync())->toBe(1)
            ->and($target->fresh()->getAttribute('availability'))->toBe($availability)
            ->and($target->fresh()->is_available_remote)->toBeFalse()
            ->and(ExecutionTarget::query()->selectable()->exists())->toBeFalse()
            ->and(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($target->id)))
            ->toThrow(InvalidArgumentException::class);
        $restored = app(AnalysisProviderConnections::class)->for(PinnedLlmContext::restore($context->json));
        expect($restored->context->options['remote_account_id'])->toBe(AgentHubFixtures::ACCOUNT)
            ->and($restored->context->model)->toBe($target->remote_model_id)
            ->and(ExecutionTarget::query()->sole()->id)->toBe($target->id);
    } finally {
        $wire->stop();
    }
})->with(['истекла авторизация' => 'auth_expired', 'учётка отключена' => 'disabled']);

test('сбой каталога сохраняет кэш, исчезнувшая модель скрывается, её снимок восстанавливается', function (): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        $wire->respond('/v1/catalog', 'temporarily unavailable', 503);
        AgentHubFixtures::json($wire, '/v1/catalog', [...AgentHubFixtures::catalog(2), 'targets' => []]);

        $periods = DB::table('llm_budget_periods')->count();
        $sync = app(AgentHubCatalogSynchronizer::class);
        expect($sync->sync())->toBe(1);
        $target = ExecutionTarget::query()->sole();
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context(AgentHubConnection::configured('default'), 'attached_document_dialogue');
        $target->locally_enabled = false;
        $target->save();
        $before = $target->fresh()->getAttributes();

        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        expect(fn () => $sync->sync())->toThrow(RuntimeException::class)
            ->and($target->fresh()->getAttributes())->toBe($before);

        foreach (['pxm_route_health', 'pxm_route_target_health', 'pxm_profile_health', 'pxm_target_health'] as $table) {
            DB::table($table)->update($table === 'pxm_target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed']);
        }
        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        expect($sync->sync())->toBe(0)
            ->and($target->fresh()->is_available_remote)->toBeFalse()
            ->and($target->fresh()->locally_enabled)->toBeFalse()
            ->and(DB::table('llm_budget_periods')->count())->toBe($periods);
        expect(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($target->id)))
            ->toThrow(InvalidArgumentException::class);
        $restored = app(AnalysisProviderConnections::class)->for(PinnedLlmContext::restore($context->json));
        expect($restored->context->options['remote_account_id'])->toBe(AgentHubFixtures::ACCOUNT)
            ->and($restored->context->thinking['effort'])->toBe('low')
            ->and($restored->pricing->upperBound)->toBe('0.00000000');
    } finally {
        $wire->stop();
    }
});

test('неизвестный metered Gemini аккаунт при sync помечается unknown_unverified и не включается автоматически', function (): void {
    (new LlmCatalogSeeder)->run();
    $repo = app(ExecutionTargetRepository::class);

    $repo->sync('default', 1, '2026-12-08T00:00:00Z', [[
        'account_id' => '22222222-2222-4222-8222-222222222222',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'api',
        'provider' => 'gemini',
        'label' => 'gemini-unverified-1',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'pricing' => ['currency' => 'USD', 'input_per_million_usd' => '1.50', 'output_per_million_usd' => '7.50', 'max_cost_usd' => '1.00'],
        'quota_group' => 'gemini',
        'billing_mode' => 'metered_api',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-unverified-1')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();

    expect($account->billing_tier)->toBe('unknown_unverified')
        ->and($account->locally_enabled)->toBeFalse()
        ->and($target->locally_enabled)->toBeFalse()
        ->and(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse()
        ->and(ExecutionTarget::query()->agentHubSelectable()->whereKey($target->id)->exists())->toBeFalse();
});

test('sync сохраняет фактический vendor (grok/claude), не активирует неизвестные модели и нормализует тарифные ключи шлюза', function (): void {
    (new LlmCatalogSeeder)->run();
    $repo = app(ExecutionTargetRepository::class);

    $repo->sync('default', 1, '2026-12-08T00:00:00Z', [
        [
            'account_id' => '33333333-3333-4333-8333-333333333333',
            'model_id' => 'grok-4.7',
            'kind' => 'cli',
            'provider' => 'grok',
            'label' => 'grok-cli-1',
            'display_name' => 'Grok 4.7',
            'allowed_efforts' => ['low', 'medium'],
            'default_effort' => 'medium',
            'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
            'pricing' => null,
            'quota_group' => 'grok',
            'billing_mode' => 'subscription_quota',
            'availability' => 'ready',
            'cooldown_until' => null,
        ],
        [
            'account_id' => '44444444-4444-4444-8444-444444444444',
            'model_id' => 'claude-4.5-sonnet',
            'kind' => 'api',
            'provider' => 'claude',
            'label' => 'claude-api-1',
            'display_name' => 'Claude 4.5 Sonnet',
            'allowed_efforts' => ['low', 'high'],
            'default_effort' => 'low',
            'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
            'pricing' => [
                'currency' => 'USD',
                'input_per_million_usd' => '3.00',
                'cached_input_per_million_usd' => '0.30',
                'output_per_million_usd' => '15.00',
                'max_cost_usd' => '2.00',
            ],
            'quota_group' => 'claude',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'availability' => 'ready',
            'cooldown_until' => null,
        ],
    ]);

    $grok = LlmModel::query()->where('model_key', 'grok-4.7')->sole();
    $claude = LlmModel::query()->where('model_key', 'claude-4.5-sonnet')->sole();

    expect($grok->vendor)->toBe('grok')
        ->and($grok->is_active)->toBeFalse()
        ->and($grok->pricing['pricing_status'] ?? null)->toBe('unverified')
        ->and($grok->pricing)->not->toHaveKey('input_per_1m')
        ->and($claude->vendor)->toBe('claude')
        ->and($claude->is_active)->toBeFalse()
        ->and($claude->inputPer1mMicros())->toBe(3_000_000)
        ->and($claude->cachedInputPer1mMicros())->toBe(300_000)
        ->and($claude->outputPer1mMicros())->toBe(15_000_000)
        ->and(ExecutionTarget::query()->selectable()->whereIn('remote_model_id', ['grok-4.7', 'claude-4.5-sonnet'])->exists())->toBeFalse();
});

test('AgentHub picker/launch исключает direct_api цели и требует непустые remote_connection_id и remote_account_id', function (): void {
    (new LlmCatalogSeeder)->run();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();
    $model = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();

    $directAccount = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'openai-direct-only',
        'credential_key' => 'openai',
        'budget_account_id' => 'openai-direct-only',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $directTarget = ExecutionTarget::query()->create([
        'account_id' => $directAccount->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'api',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'low',
        'pricing_override' => ['currency' => 'USD', 'input_per_million_usd' => '0.10', 'output_per_million_usd' => '0.50', 'max_cost_usd' => '1.00'],
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    expect(ExecutionTarget::query()->agentHubSelectable()->whereKey($directTarget->id)->exists())->toBeFalse()
        ->and(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($directTarget->id)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExecutionTargetSnapshot::select($directTarget->load(['account', 'model']), 'low', false))->toThrow(InvalidArgumentException::class, 'agenthub_cli');

    $missingRemoteAccount = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => null,
        'remote_account_id' => null,
        'label' => 'agenthub-missing-remote-ids',
        'budget_account_id' => 'agenthub-missing-remote-ids',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $missingRemoteTarget = ExecutionTarget::query()->create([
        'account_id' => $missingRemoteAccount->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'codex',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'low',
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    expect(ExecutionTarget::query()->agentHubSelectable()->whereKey($missingRemoteTarget->id)->exists())->toBeFalse()
        ->and(fn () => ExecutionTargetSnapshot::select($missingRemoteTarget->load(['account', 'model']), 'low', false))->toThrow(InvalidArgumentException::class, 'remote_connection_id');

    $emptyRemoteAccount = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => '',
        'remote_account_id' => '88888888-8888-4888-8888-888888888888',
        'label' => 'agenthub-empty-remote-ids',
        'budget_account_id' => 'agenthub-empty-remote-ids',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    $emptyRemoteTarget = ExecutionTarget::query()->create([
        'account_id' => $emptyRemoteAccount->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gpt-6-luna',
        'quota_group' => 'codex',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'low',
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    expect(ExecutionTarget::query()->agentHubSelectable()->whereKey($emptyRemoteTarget->id)->exists())->toBeFalse();
});

test('пересинхронизация при смене billing_mode с subscription_quota на metered_api без подтверждённого tier отправляет аккаунт и цель в карантин', function (): void {
    (new LlmCatalogSeeder)->run();
    $repo = app(ExecutionTargetRepository::class);

    $repo->sync('default', 1, '2026-12-08T00:00:00Z', [[
        'account_id' => '55555555-5555-4555-8555-555555555555',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'cli',
        'provider' => 'agy',
        'label' => 'gemini-cli-transition',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'pricing' => null,
        'quota_group' => 'gemini',
        'billing_mode' => 'subscription_quota',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-cli-transition')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();
    expect($account->locally_enabled)->toBeTrue()
        ->and($account->billing_tier)->toBe('subscription_pro')
        ->and($target->locally_enabled)->toBeTrue()
        ->and(ExecutionTarget::query()->agentHubSelectable()->whereKey($target->id)->exists())->toBeTrue();

    $repo->sync('default', 2, '2026-12-08T00:05:00Z', [[
        'account_id' => '55555555-5555-4555-8555-555555555555',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'api',
        'provider' => 'gemini',
        'label' => 'gemini-cli-transition',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'pricing' => ['currency' => 'USD', 'input_per_million_usd' => '1.50', 'output_per_million_usd' => '7.50', 'max_cost_usd' => '1.00'],
        'quota_group' => 'gemini',
        'billing_mode' => 'metered_api',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account->refresh();
    $target->refresh();
    expect($account->billing_mode)->toBe('metered_api')
        ->and($account->billing_tier)->toBe('unknown_unverified')
        ->and($account->locally_enabled)->toBeFalse()
        ->and($target->locally_enabled)->toBeFalse()
        ->and(ExecutionTarget::query()->agentHubSelectable()->whereKey($target->id)->exists())->toBeFalse();
});

test('metered цель без max_cost_usd не включается автоматически и не попадает в AgentHub picker', function (): void {
    (new LlmCatalogSeeder)->run();
    $repo = app(ExecutionTargetRepository::class);

    $repo->sync('default', 1, '2026-12-08T00:00:00Z', [[
        'account_id' => '66666666-6666-4666-8666-666666666666',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'api',
        'provider' => 'gemini',
        'label' => 'gemini-missing-max-cost',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'pricing' => ['currency' => 'USD', 'input_per_million_usd' => '1.50', 'output_per_million_usd' => '7.50'],
        'quota_group' => 'gemini',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-missing-max-cost')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();
    expect($account->locally_enabled)->toBeTrue()
        ->and($target->locally_enabled)->toBeFalse()
        ->and(ExecutionTarget::query()->agentHubSelectable()->whereKey($target->id)->exists())->toBeFalse();
});

test('ExecutionTargetRepository::normalizePricing отклоняет расходящиеся тарифы input_per_1m и input_per_million_usd', function (): void {
    expect(fn () => ExecutionTargetRepository::normalizePricing([
        'currency' => 'USD',
        'input_per_1m' => 100_000,
        'input_per_million_usd' => '5.00',
        'output_per_1m' => 500_000,
        'max_cost_usd' => '1.00',
    ]))->toThrow(InvalidArgumentException::class, 'Conflicting pricing rates');
});

test('AgentHub ExecutionTarget сохраняет явно переданные allowed_efforts=[] и default_effort=null без отката к модели', function (): void {
    (new LlmCatalogSeeder)->run();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();
    $model = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    $account = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => 'default',
        'remote_account_id' => '77777777-7777-4777-8777-777777777777',
        'remote_provider' => 'agy',
        'label' => 'agy-empty-efforts',
        'budget_account_id' => 'agy-empty-efforts',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $target = ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gemini-4-hydrogen',
        'quota_group' => 'gemini',
        'allowed_efforts' => [],
        'default_effort' => null,
        'capabilities_override' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ])->load(['account', 'model']);

    expect($target->effectiveAllowedEfforts())->toBe([])
        ->and($target->effectiveDefaultEffort())->toBeNull();

    $snapshot = ExecutionTargetSnapshot::select($target, null, true);
    expect($snapshot->effort)->toBeNull();

    expect(fn () => ExecutionTargetSnapshot::select($target, 'low', true))
        ->toThrow(InvalidArgumentException::class);
});
