<?php

declare(strict_types=1);

use ControLlm\Application\Actions\ActivateLlmAccountAction;
use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use App\Enums\Procurement\Process\Governance\ControlMode;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\Provider;
use App\Models\Procurement\Process\ControlScope;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Routing\SmartTargetResolver;
use Illuminate\Support\Facades\DB;

it('classifies provider error codes strictly via ProviderErrorCode enum', function (): void {
    $policy = new OpenAiReceiptPolicy;

    $hardLimit = $policy->classifyHttpError(
        429,
        json_encode(['error' => ['code' => 'billing_hard_limit_reached', 'type' => 'insufficient_quota']], JSON_THROW_ON_ERROR),
    );
    expect($hardLimit->kind)->toBe(ProviderErrorKind::BalanceExhausted)
        ->and($hardLimit->resolvedErrorCode())->toBe(ProviderErrorCode::BillingHardLimitReached)
        ->and($hardLimit->shouldFailFast)->toBeTrue();

    $quota = $policy->classifyHttpError(
        429,
        json_encode(['error' => ['code' => 'insufficient_quota']], JSON_THROW_ON_ERROR),
    );
    expect($quota->kind)->toBe(ProviderErrorKind::BalanceExhausted)
        ->and($quota->resolvedErrorCode())->toBe(ProviderErrorCode::InsufficientQuota);

    $paymentRequired = $policy->classifyHttpError(402, '');
    expect($paymentRequired->kind)->toBe(ProviderErrorKind::BalanceExhausted)
        ->and($paymentRequired->resolvedErrorCode())->toBe(ProviderErrorCode::PaymentRequired);

    $timeout = $policy->classifyHttpError(408, '');
    expect($timeout->kind)->toBe(ProviderErrorKind::Timeout)
        ->and($timeout->resolvedErrorCode())->toBe(ProviderErrorCode::Timeout)
        ->and($timeout->kind->isTransient())->toBeTrue();
});

it('deactivates last OpenAI account on balance exhaustion, pauses analysis scopes and opens incident', function (): void {
    $provider = Provider::query()->firstOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'http', 'is_active' => true],
    );

    // Деактивируем прочие существующие аккаунты, чтобы тестируемый был последним активным.
    LlmAccount::query()->update(['status' => 'disabled']);

    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'OpenAI Primary Guard Test',
        'credential_key' => 'openai_primary_test',
        'budget_account_id' => 'openai:primary-guard-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'max_concurrency' => 2,
    ]);

    /** @var SmartTargetResolver $resolver */
    $resolver = app(SmartTargetResolver::class);
    $resolver->handleProviderFailure(
        account: $account,
        providerCode: 'openai',
        httpStatus: 429,
        body: json_encode(['error' => ['code' => 'insufficient_quota', 'message' => 'You exceeded your current quota']], JSON_THROW_ON_ERROR),
    );

    $account->refresh();
    expect($account->status)->toBe('balance_exhausted')
        ->and($account->status_reason)->toBe(ProviderErrorCode::InsufficientQuota->value)
        ->and($account->balance_exhausted_at)->not->toBeNull();

    $screeningScope = ControlScope::query()->where('scope_key', 'documents:stage:screening')->first();
    $extractionScope = ControlScope::query()->where('scope_key', 'documents:stage:extraction')->first();
    expect($screeningScope?->desired_mode)->toBe(ControlMode::Paused)
        ->and($extractionScope?->desired_mode)->toBe(ControlMode::Paused);

    $openIncident = DB::table('prc_process_incidents')
        ->where('kind', 'llm_all_routes_exhausted')
        ->where('state', '<>', 'resolved')
        ->first();
    expect($openIncident)->not->toBeNull();

    // Пробуждение ключа через ActivateLlmAccountAction снимает блокировки и закрывает инцидент.
    $reactivated = app(ActivateLlmAccountAction::class)->execute(
        accountId: $account->id,
        actor: 'admin@agelto.test',
        reason: 'Баланс пополнен на $50',
    );

    expect($reactivated->status)->toBe('active')
        ->and($reactivated->locally_enabled)->toBeTrue()
        ->and($reactivated->balance_exhausted_at)->toBeNull()
        ->and($reactivated->status_reason)->toContain('admin@agelto.test');

    $stillOpen = DB::table('prc_process_incidents')
        ->where('kind', 'llm_all_routes_exhausted')
        ->where('state', '<>', 'resolved')
        ->exists();
    expect($stillOpen)->toBeFalse();
});

it('does not pause analysis scopes when another active LLM account remains available', function (): void {
    $provider = Provider::query()->firstOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'http', 'is_active' => true],
    );

    LlmAccount::query()->update(['status' => 'disabled']);

    $exhaustedAccount = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'OpenAI Key #1',
        'credential_key' => 'openai_key_1',
        'budget_account_id' => 'openai:key-1-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'max_concurrency' => 2,
    ]);

    LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'OpenAI Key #2',
        'credential_key' => 'openai_key_2',
        'budget_account_id' => 'openai:key-2-test',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'max_concurrency' => 2,
    ]);

    /** @var SmartTargetResolver $resolver */
    $resolver = app(SmartTargetResolver::class);
    $resolver->handleProviderFailure(
        account: $exhaustedAccount,
        providerCode: 'openai',
        httpStatus: 402,
        body: '',
    );

    $exhaustedAccount->refresh();
    expect($exhaustedAccount->status)->toBe('balance_exhausted');

    $screeningScope = ControlScope::query()->where('scope_key', 'documents:stage:screening')->first();
    expect($screeningScope?->desired_mode)->not->toBe(ControlMode::Paused);
});
