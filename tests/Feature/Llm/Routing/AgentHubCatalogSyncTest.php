<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubCatalogSynchronizer;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentOptions;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubPricing;
use App\Services\Procurement\ControLlm\AgentHub\Contracts\AgentHubCatalogTransport;
use App\Services\Procurement\ControLlm\AgentHub\ExecutionTargetSnapshot;
use App\Services\Procurement\ControLlm\Providers\AnalysisContextFactory;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Database\Seeders\LlmCatalogSeeder;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;

pest()->group('analysis-execution', 'provider-and-worker-recovery');

/** @param list<array<string, mixed>> $targets */
function syncAgentHubCatalogTargets(int $revision, string $observedAt, array $targets): int
{
    return app(AgentHubCatalogSynchronizer::class)->sync(catalogPayload: [
        'revision' => $revision,
        'observed_at' => $observedAt,
        'targets' => $targets,
    ]);
}

test('некорректный каталог AgentHub отвергается до записи целей', function (string $error): void {
    $catalog = AgentHubFixtures::catalog();
    switch ($error) {
        case 'unknown_field':
            $catalog['targets'][0]['extra'] = 1;
            break;
        case 'invalid_quota':
            $catalog['targets'][0]['quota_summary'] = [
                'active_inflight' => 1, 'max_concurrency' => 2, 'window_5h' => ['window_seconds' => -1],
            ];
            break;
        case 'invalid_default':
            $catalog['targets'][0]['default_effort'] = 'medium';
            break;
        case 'duplicate':
            $catalog['targets'][] = $catalog['targets'][0];
            break;
    }

    $before = ExecutionTarget::query()->count();
    expect(fn () => app(AgentHubCatalogSynchronizer::class)->sync(catalogPayload: $catalog))
        ->toThrow(UnexpectedValueException::class)
        ->and(ExecutionTarget::query()->count())->toBe($before);
})->with(['unknown_field', 'invalid_quota', 'invalid_default', 'duplicate']);

test('выбранная маршрутизатором цель AgentHub сохраняет тариф и учётную запись после добавления контракта', function (): void {
    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections' => ['fixture' => [
            'origin' => 'https://agenthub.example',
            'budget_account' => 'agenthub-fixture',
            'credential_key' => 'fixture',
        ]],
        'llm.credentials.fixture' => 'fixture-only',
    ]);
    $provider = (new Provider)->forceFill([
        'driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway',
        'base_url' => 'https://agenthub.example', 'connection_config' => [],
    ]);
    $account = (new LlmAccount)->forceFill([
        'id' => '22222222-2222-4222-8222-222222222222',
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'remote_connection_id' => 'fixture',
        'budget_account_id' => 'agenthub-fixture', 'remote_provider' => 'gemini',
        'billing_mode' => 'metered_api', 'billing_tier' => 'paid_standard',
    ])->setRelation('provider', $provider);
    $pricing = [
        'currency' => 'USD', 'input_per_million_usd' => '1.00', 'output_per_million_usd' => '8.00',
        'cached_input_per_million_usd' => '0.20', 'max_cost_usd' => '1.250000',
    ];
    $resolved = new ResolvedExecutionTarget(
        account: $account,
        model: (new LlmModel)->forceFill(['model_key' => 'fixture-model']),
        target: (new ExecutionTarget)->forceFill(['pricing_override' => $pricing]),
        policy: new LlmRoutingPolicy,
        pricing: AgentHubPricing::metered($pricing),
        inputMode: 'attached_document_dialogue',
        plannedCacheTtl: 'none',
        resolvedEffort: 'low',
        score: 1.0,
    );

    $pinned = AnalysisContextFactory::fromTarget($resolved);
    $context = AnalysisContextFactory::withOptions($pinned, ['attached_schema' => '{}', 'rules_hash' => 'fixture']);
    $connections = app(AnalysisProviderConnections::class);
    $restored = $connections->for(PinnedLlmContext::restore($context->json));
    expect($restored->context->options)->toHaveKey('agenthub_pricing')->not->toHaveKey('external_pricing')
        ->and($restored->context->options['rules_hash'])->toBe('fixture')
        ->and($restored->context->thinking)->toBe(['effort' => 'low'])
        ->and($restored->context->catalogAccountId)->toBe($account->id)
        ->and($restored->context->billingMode)->toBe('metered_api')
        ->and($restored->context->billingTier)->toBe('paid_standard')
        ->and($restored->pricing->upperBound)->toBe('1.25000000');

    // Older runs used the generic external driver format. Reuse only the pinned tariff.
    $legacy = SmartTargetResolver::toPinnedContext($resolved);
    expect($legacy->options)->toHaveKey('external_pricing')
        ->and($connections->for(PinnedLlmContext::restore($legacy->json))->pricing->upperBound)->toBe('1.25000000')
        ->and(fn () => $connections->for(AnalysisContextFactory::withOptions($legacy, ['external_pricing' => '{}'])))
        ->toThrow(OperationDenied::class, 'provider_configuration_hold')
        ->and(fn () => $connections->for(AnalysisContextFactory::withOptions($legacy, ['origin' => 'https://other.example'])))
        ->toThrow(OperationDenied::class, 'provider_configuration_hold');
});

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
        $conn = AgeltoAgentHubConnection::configured('default');
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context($conn->account, $conn->origin, 'attached_document_dialogue');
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

test('сбой каталога сохраняет кэш, исчезнувшая модель скрывается, её снимок восстанавливается', function (bool $validEnvelope): void {
    $wire = new WireFixture;
    try {
        PermitFixtures::clean();
        AgentHubFixtures::install($wire);
        AgentHubFixtures::json($wire, '/v1/catalog', AgentHubFixtures::catalog());
        if ($validEnvelope) {
            AgentHubFixtures::json($wire, '/v1/catalog', [...AgentHubFixtures::catalog(3), 'targets' => []], 503);
        } else {
            $wire->respond('/v1/catalog', 'temporarily unavailable', 503);
        }
        AgentHubFixtures::json($wire, '/v1/catalog', [...AgentHubFixtures::catalog(2), 'targets' => []]);

        $periods = DB::table('llm_budget_periods')->count();
        $sync = app(AgentHubCatalogSynchronizer::class);
        expect($sync->sync())->toBe(1);
        $target = ExecutionTarget::query()->sole();
        $conn = AgeltoAgentHubConnection::configured('default');
        $context = ExecutionTargetSnapshot::select($target, 'low', true)
            ->context($conn->account, $conn->origin, 'attached_document_dialogue');
        $target->locally_enabled = false;
        $target->save();
        $before = $target->fresh()->getAttributes();

        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        expect(fn () => $sync->sync())->toThrow(OperationDenied::class, 'agenthub_catalog_http_503')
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
})->with(['обычная ошибка' => false, 'корректный JSON при ошибке HTTP' => true]);

test('неизвестный metered Gemini аккаунт при sync помечается unknown_unverified и не включается автоматически', function (): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [[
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
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeFalse();
});

test('sync сохраняет фактический vendor (grok/claude), не активирует неизвестные модели и нормализует тарифные ключи шлюза', function (): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [
        [
            'account_id' => '33333333-3333-4333-8333-333333333333',
            'model_id' => 'grok-4.6',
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

    $grok = LlmModel::query()->where('model_key', 'grok-4.6')->sole();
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
        ->and(ExecutionTarget::query()->selectable()->whereIn('remote_model_id', ['grok-4.6', 'claude-4.5-sonnet'])->exists())->toBeFalse();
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

    expect(ExecutionTarget::query()->remoteSelectable()->whereKey($directTarget->id)->exists())->toBeFalse()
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

    expect(ExecutionTarget::query()->remoteSelectable()->whereKey($missingRemoteTarget->id)->exists())->toBeFalse()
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

    expect(ExecutionTarget::query()->remoteSelectable()->whereKey($emptyRemoteTarget->id)->exists())->toBeFalse();
});

test('пересинхронизация при смене billing_mode с subscription_quota на metered_api без подтверждённого tier отправляет аккаунт и цель в карантин', function (): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [[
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
        'billing_tier' => 'subscription_pro',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-cli-transition')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();
    expect($account->locally_enabled)->toBeTrue()
        ->and($account->billing_tier)->toBe('subscription_pro')
        ->and($target->locally_enabled)->toBeTrue()
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeTrue();

    syncAgentHubCatalogTargets(2, '2026-12-08T00:05:00Z', [[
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
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeFalse();
});

test('metered цель без max_cost_usd не включается автоматически и не попадает в AgentHub picker', function (): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [[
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
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeFalse();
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

test('AgentHubCatalogSynchronizer синхронизирует quota_summary по композитному ключу, выставляет context_window_override и фильтрует запрещённые модели', function (): void {
    (new LlmCatalogSeeder)->run();
    Log::spy();

    config([
        'llm.agenthub.enabled' => true,
        'llm.agenthub.connections.default.origin' => 'http://agenthub:8080',
        'llm.agenthub.connections.default.credential_key' => 'agenthub_default',
        'llm.credentials.agenthub_default' => 'fixture-token',
    ]);

    $payloadRev1 = [
        'revision' => 10,
        'observed_at' => '2026-12-08T01:00:00Z',
        'targets' => [
            [
                'account_id' => '55555555-5555-4555-8555-555555555555',
                'kind' => 'cli',
                'provider' => 'agy',
                'label' => 'agy-pro-1',
                'model_id' => 'gemini-4-hydrogen',
                'display_name' => 'Gemini 4 Hydrogen',
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'gemini-pro',
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
                'quota_summary' => [
                    'window_5h' => [
                        'window_seconds' => 18000,
                        'used_ratio' => 0.35,
                        'remaining_ratio' => 0.65,
                        'resets_at' => '2026-12-08T06:00:00Z',
                        'window_state' => 'ACTIVE',
                    ],
                    'window_7d' => [
                        'window_seconds' => 604800,
                        'used_ratio' => 0.12,
                        'remaining_ratio' => 0.88,
                        'resets_at' => '2026-12-15T00:00:00Z',
                        'window_state' => 'ACTIVE',
                    ],
                    'extra_windows' => [
                        [
                            'window_seconds' => 86400,
                            'used_ratio' => 0.10,
                            'remaining_ratio' => 0.90,
                            'resets_at' => null,
                            'window_state' => 'ACTIVE',
                        ],
                    ],
                    'daily_budget_used_usd' => '1.250000',
                    'daily_budget_limit_usd' => '25.000000',
                    'active_inflight' => 2,
                    'max_concurrency' => 6,
                    'probed_at' => '2026-12-08T00:59:50Z',
                ],
            ],
            [
                'account_id' => '66666666-6666-4666-8666-666666666666',
                'kind' => 'cli',
                'provider' => 'codex',
                'label' => 'codex-pro-1',
                'model_id' => 'gpt-6.1-sol',
                'display_name' => 'GPT-6.1 Sol',
                'allowed_efforts' => ['low', 'medium', 'high'],
                'default_effort' => 'medium',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'codex-pro',
                'billing_mode' => 'subscription_quota',
                'billing_tier' => 'subscription_pro',
                'availability' => 'ready',
                'cooldown_until' => null,
            ],
            [
                'account_id' => '66666666-6666-4666-8666-666666666666',
                'kind' => 'api',
                'provider' => 'openai',
                'label' => 'codex-pro-1',
                'model_id' => 'gpt-6.1-terra',
                'display_name' => 'GPT-6.1 Terra',
                'allowed_efforts' => ['none', 'low', 'medium'],
                'default_effort' => 'low',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'pricing' => ['currency' => 'USD', 'input_per_million_usd' => '0.50', 'output_per_million_usd' => '2.00'],
                'quota_group' => 'openai-api',
                'billing_mode' => 'metered_api',
                'billing_tier' => 'paid_standard',
                'availability' => 'ready',
                'cooldown_until' => null,
            ],
            // Запрещённые модели и Free Tier должны отфильтровываться с warning без срыва sync:
            [
                'account_id' => '77777777-7777-4777-8777-777777777777',
                'kind' => 'api',
                'provider' => 'gemini',
                'label' => 'banned-argon',
                'model_id' => 'gemini-4-argon',
                'display_name' => 'Gemini 4 Argon',
                'allowed_efforts' => ['low'],
                'default_effort' => 'low',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'gemini',
                'billing_mode' => 'metered_api',
                'billing_tier' => 'paid_standard',
                'availability' => 'ready',
                'cooldown_until' => null,
            ],
            [
                'account_id' => '88888888-8888-4888-8888-888888888888',
                'kind' => 'api',
                'provider' => 'gemini',
                'label' => 'banned-latest',
                'model_id' => 'gemini-4-hydrogen-latest',
                'display_name' => 'Gemini Latest',
                'allowed_efforts' => ['low'],
                'default_effort' => 'low',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'gemini',
                'billing_mode' => 'metered_api',
                'billing_tier' => 'paid_standard',
                'availability' => 'ready',
                'cooldown_until' => null,
            ],
            [
                'account_id' => '99999999-9999-4999-8999-999999999999',
                'kind' => 'api',
                'provider' => 'gemini',
                'label' => 'free-tier-gemini',
                'model_id' => 'gemini-4-hydrogen',
                'display_name' => 'Gemini Free',
                'allowed_efforts' => ['low'],
                'default_effort' => 'low',
                'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
                'quota_group' => 'gemini',
                'billing_mode' => 'metered_api',
                'billing_tier' => 'free_noncommercial',
                'availability' => 'ready',
                'cooldown_until' => null,
            ],
        ],
    ];

    $payloadRev2 = $payloadRev1;
    $payloadRev2['revision'] = 11;
    $payloadRev2['observed_at'] = '2026-12-08T01:01:00Z';
    $payloadRev2['targets'][0]['quota_summary']['window_5h']['used_ratio'] = 0.72;
    $payloadRev2['targets'][0]['quota_summary']['active_inflight'] = 4;

    $responses = [
        new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode($payloadRev1, JSON_THROW_ON_ERROR))),
        new Response(new PsrResponse(200, ['Content-Type' => 'application/json'], json_encode($payloadRev2, JSON_THROW_ON_ERROR))),
    ];

    app()->bind(AgentHubCatalogTransport::class, static function () use (&$responses): AgentHubCatalogTransport {
        return new class($responses) implements AgentHubCatalogTransport
        {
            /** @param array<int, Response> $responses */
            public function __construct(private array &$responses) {}

            /** @return array<string, mixed> */
            public function fetchCatalog(string $connectionId): array
            {
                $decoded = array_shift($this->responses)?->json();

                return is_array($decoded) ? $decoded : [];
            }
        };
    });

    $sync = app(AgentHubCatalogSynchronizer::class);
    expect($sync->sync())->toBe(3);

    $agyAccount = LlmAccount::query()->where('label', 'agy-pro-1')->sole();
    expect($agyAccount->active_inflight)->toBe(2)
        ->and($agyAccount->max_concurrency)->toBe(6);

    $snapshot = LlmAccountQuotaSnapshot::query()
        ->where('account_id', $agyAccount->id)
        ->where('quota_group', 'gemini-pro')
        ->sole();

    expect($snapshot->window_5h_state)->toBe('active')
        ->and($snapshot->window_5h_used_fraction)->toBe(0.35)
        ->and($snapshot->window_7d_state)->toBe('active')
        ->and($snapshot->window_7d_used_fraction)->toBe(0.12)
        ->and($snapshot->extra_windows)->toHaveCount(1)
        ->and($snapshot->daily_budget_used_micros)->toBe(1_250_000)
        ->and($snapshot->daily_budget_limit_micros)->toBe(25_000_000);

    $agyTarget = ExecutionTarget::query()->where('account_id', $agyAccount->id)->sole();
    $codexTarget = ExecutionTarget::query()->where('remote_model_id', 'gpt-6.1-sol')->sole();
    $terraTarget = ExecutionTarget::query()->where('remote_model_id', 'gpt-6.1-terra')->sole();

    expect($agyTarget->context_window_override)->toBe(512_000)
        ->and($agyTarget->effectiveContextWindow())->toBe(512_000)
        ->and($codexTarget->context_window_override)->toBe(500_000)
        ->and($codexTarget->effectiveContextWindow())->toBe(500_000)
        ->and($terraTarget->remote_model_id)->toBe('gpt-6.1-terra')
        ->and(ExecutionTarget::query()->whereIn('remote_model_id', ['gemini-4-argon', 'gemini-4-hydrogen-latest'])->exists())->toBeFalse()
        ->and(LlmAccount::query()->whereIn('label', ['banned-argon', 'banned-latest', 'free-tier-gemini'])->exists())->toBeFalse();

    // Повторная синхронизация обновляет тот же composite snapshot (account_id, quota_group) без дублей.
    expect($sync->sync())->toBe(3);
    expect($agyAccount->fresh()->active_inflight)->toBe(4)
        ->and($snapshot->fresh()->window_5h_used_fraction)->toBe(0.72)
        ->and(LlmAccountQuotaSnapshot::query()->where('account_id', $agyAccount->id)->count())->toBe(1);

    // Прямой вызов ExecutionTargetRepository::sync всё так же строго отвергает запрещённые модели.
    expect(fn () => app(ExecutionTargetRepository::class)->sync('default', 99, '2026-12-08T02:00:00Z', [[
        'account_id' => '77777777-7777-4777-8777-777777777777',
        'kind' => 'api',
        'provider' => 'gemini',
        'label' => 'direct-banned',
        'model_id' => 'gemini-4-argon',
        'display_name' => 'Gemini 4 Argon',
        'allowed_efforts' => ['low'],
        'default_effort' => 'low',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'quota_group' => 'gemini',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]], providerCode: 'agenthub'))->toThrow(InvalidArgumentException::class);
});

test('непроверенный Gemini CLI (subscription_quota) без подтверждённого billing_tier отправляется в карантин', function (?string $rawTier): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [[
        'account_id' => '12121212-1212-4121-8121-121212121212',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'cli',
        'provider' => 'agy',
        'label' => 'gemini-cli-unverified',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'quota_group' => 'gemini',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => $rawTier,
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-cli-unverified')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();

    expect($account->billing_tier)->toBe('unknown_unverified')
        ->and($account->locally_enabled)->toBeFalse()
        ->and($target->locally_enabled)->toBeFalse()
        ->and(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse()
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeFalse();
})->with(['отсутствующий billing_tier' => null, 'неподтверждённый billing_tier' => 'unknown_unverified', 'неизвестный тир' => 'trial_unverified']);

test('подтверждённый Gemini CLI (subscription_quota) с billing_tier=subscription_pro активируется корректно', function (): void {
    (new LlmCatalogSeeder)->run();

    syncAgentHubCatalogTargets(1, '2026-12-08T00:00:00Z', [[
        'account_id' => '13131313-1313-4131-8131-131313131313',
        'model_id' => 'gemini-4-hydrogen',
        'kind' => 'cli',
        'provider' => 'agy',
        'label' => 'gemini-cli-pro',
        'display_name' => 'Gemini 4 Hydrogen',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'capabilities' => ['schema_mode' => 'native_inline', 'normalized_files' => true, 'supports_attachments' => true],
        'quota_group' => 'gemini',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
        'availability' => 'ready',
        'cooldown_until' => null,
    ]]);

    $account = LlmAccount::query()->where('label', 'gemini-cli-pro')->sole();
    $target = ExecutionTarget::query()->where('account_id', $account->id)->sole();

    expect($account->billing_tier)->toBe('subscription_pro')
        ->and($account->locally_enabled)->toBeTrue()
        ->and($target->locally_enabled)->toBeTrue()
        ->and(ExecutionTarget::query()->remoteSelectable()->whereKey($target->id)->exists())->toBeTrue();
});

test('конверт 1.1 без billing_tier сохраняет возможности ревизии без автоматического допуска CLI', function (): void {
    (new LlmCatalogSeeder)->run();
    $payload = AgentHubFixtures::catalog(82);
    $payload['api_version'] = '1.1';
    $payload['capability_packs'] = [['id' => 'agelto-estimates-kit', 'version' => '1.2.3', 'enabled' => true]];
    $payload['server_features'] = ['capability_packs', 'external_validators', 'validator_config'];
    $payload['validators'] = ['agelto_estimate_v3'];
    $payload['targets'][0]['pricing'] = null;
    $payload['targets'][0]['capabilities'] += ['raw_pdf_vision' => false, 'enforces_output_token_cap' => false];
    unset($payload['targets'][0]['billing_tier']);
    $sync = app(AgentHubCatalogSynchronizer::class);
    $sync->sync(catalogPayload: $payload);
    $target = ExecutionTarget::query()->where('remote_model_id', 'fixture-model')->sole();
    expect($target->account->billing_tier)->toBe('unknown_unverified')
        ->and($target->account->locally_enabled)->toBeFalse()
        ->and($target->locally_enabled)->toBeFalse();
    config(['llm.agenthub.connections.default.estimate_validator_preset' => 'verified-estimates']);
    $options = AgentHubDocumentOptions::pin($target, 'default', '');
    expect($options['agenthub_api_version'])->toBe('1.1')
        ->and($options['agenthub_catalog_revision'])->toBe(82)
        ->and($options['agenthub_capability_packs'])->toBe('["agelto-estimates-kit"]')
        ->and($options['agenthub_pack_version'])->toBe('1.2.3')
        ->and($options['agenthub_preset'])->toBe('verified-estimates');

    $payload['revision'] = 81;
    $payload['capability_packs'][0]['enabled'] = false;
    $sync->sync(catalogPayload: $payload);
    expect(AgentHubDocumentOptions::pin($target->fresh(), 'default', ''))->toBe($options);
    $payload['revision'] = 83;
    $sync->sync(catalogPayload: $payload);
    expect(fn () => AgentHubDocumentOptions::pin($target->fresh(), 'default', ''))
        ->toThrow(OperationDenied::class, 'agenthub_estimate_pack_unavailable');
});

test('обязательный внешний валидатор не деградирует до обычного JSON Schema', function (string $version, array $validators, array $packs): void {
    config(['llm.agenthub.connections.fixture.estimate_validator_preset' => 'verified-estimates']);
    $target = (new ExecutionTarget)->forceFill(['catalog_revision' => 1, 'capabilities_override' => ['agenthub_server' => [
        'api_version' => $version, 'revision' => 1, 'connection' => 'fixture', 'validators' => $validators,
        'server_features' => ['capability_packs', 'external_validators'], 'capability_packs' => $packs,
    ]]]);
    expect(fn () => AgentHubDocumentOptions::pin($target, 'fixture', ''))
        ->toThrow(OperationDenied::class);
})->with([
    ['1.0', ['agelto_estimate_v3'], [['id' => 'agelto-estimates-kit', 'version' => '1', 'enabled' => true]]],
    ['1.1', ['agelto_estimate_v3'], [['id' => 'agelto-estimates-kit', 'version' => ' ', 'enabled' => true]]],
    ['1.1', ['agelto_estimate_v3'], []],
    ['1.1', [], [['id' => 'agelto-estimates-kit', 'version' => '1', 'enabled' => true]]],
]);

test('обычный пресет с пробелами не может подменить внешний валидатор', function (): void {
    config(['llm.agenthub.connections.fixture.estimate_validator_preset' => ' structured-document-extractor ']);

    expect(fn () => AgentHubDocumentOptions::pin(new ExecutionTarget, 'fixture', ''))
        ->toThrow(OperationDenied::class, 'agenthub_estimate_preset_invalid');
});
