<?php

declare(strict_types=1);

use App\Services\Health\ReleaseStateReadiness;
use App\Services\Procurement\Process\Diagnostics\PipelineDiagnosticsInspector;
use Carbon\CarbonImmutable;
use ControLlm\Application\Providers\LlmProviderFactory;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;

test('связи Eloquent моделей каталога работают двусторонне и считают остаток депозита аккаунта', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $model = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    $account = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gemini-prepay-1',
        'credential_key' => 'gemini',
        'budget_account_id' => 'gemini-prepay-1',
        'billing_group_id' => 'gcp-billing-01',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'active',
        'credit_deposited_micros' => 10_000_000,
        'ledger_spent_micros' => 2_500_000,
        'provider_reported_spent_micros' => 3_000_000,
        'ledger_reserved_micros' => 500_000,
    ]);

    $snapshot = LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'default',
        'window_5h_state' => 'active',
        'window_5h_used_fraction' => 0.25,
    ]);

    $target = ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => 'gemini-4-hydrogen',
        'quota_group' => 'default',
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'availability' => 'ready',
    ]);

    expect($gemini->accounts()->pluck('id')->all())->toBe([$account->id])
        ->and($account->provider->is($gemini))->toBeTrue()
        ->and($account->quotaSnapshots()->pluck('quota_group')->all())->toBe([$snapshot->quota_group])
        ->and($snapshot->account->is($account))->toBeTrue()
        ->and($target->account->is($account))->toBeTrue()
        ->and($target->model->is($model))->toBeTrue()
        ->and($model->executionTargets()->pluck('id')->all())->toBe([$target->id])
        ->and($model->routingPolicies()->count())->toBeGreaterThan(0)
        ->and($account->estimatedRemainingMicros())->toBe(6_500_000);

    $subscriptionAccount = new LlmAccount(['credit_deposited_micros' => null]);
    expect($subscriptionAccount->estimatedRemainingMicros())->toBeNull();
});

test('LlmAccountRepository::markBalanceExhausted паузит всю billing_group_id, recordTopUp и updateProviderSpend обновляют учёт', function (): void {
    (new LlmCatalogSeeder)->run();
    $gemini = Provider::query()->where('code', 'gemini')->sole();

    $accA = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gemini-key-a',
        'budget_account_id' => 'gemini-key-a',
        'billing_group_id' => 'shared-gcp-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'credit_deposited_micros' => 1_000_000,
        'ledger_spent_micros' => 1_000_000,
    ]);
    $accB = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gemini-key-b',
        'budget_account_id' => 'gemini-key-b',
        'billing_group_id' => 'shared-gcp-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'credit_deposited_micros' => 1_000_000,
        'ledger_spent_micros' => 0,
    ]);
    $other = LlmAccount::query()->create([
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gemini-key-independent',
        'budget_account_id' => 'gemini-key-independent',
        'billing_group_id' => 'other-gcp-group',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
    ]);

    $repo = app(LlmAccountRepository::class);
    $affected = $repo->markBalanceExhausted($accA->id, 'HTTP 402 Prepay depleted');

    expect($affected)->toBe(2)
        ->and($accA->fresh()->status)->toBe('balance_exhausted')
        ->and($accB->fresh()->status)->toBe('balance_exhausted')
        ->and($other->fresh()->status)->toBe('active');

    $repo->recordTopUp($accA->id, 5_000_000, 'operator@agelto.test', 'Пополнение баланса');
    $syncedAt = CarbonImmutable::parse('2026-12-08T00:00:00Z');
    $repo->updateProviderSpend($accA->id, 1_200_000, $syncedAt);

    $refreshed = $accA->fresh();
    expect($refreshed->credit_deposited_micros)->toBe(6_000_000)
        ->and($refreshed->status)->toBe('active')
        ->and($refreshed->provider_reported_spent_micros)->toBe(1_200_000)
        ->and($refreshed->estimatedRemainingMicros())->toBe(4_800_000);
});

test('LlmRoutingPolicyRepository::candidatesFor сортирует кандидатов и проверяет ограничения БД', function (): void {
    (new LlmCatalogSeeder)->run();

    expect(LlmModel::query()->where('is_active', true)->pluck('model_key')->all())->toEqualCanonicalizing([
        'gemini-4-hydrogen',
        'gemini-4-neon',
        'gpt-6-luna',
        'gpt-6.1-sol',
        'gpt-6.1-terra',
        'gpt-6.2-astra',
        'gpt-6.2-sol',
        'grok-4.7',
    ])
        ->and(fn () => LlmModel::assertAllowedModelKey('gemini-4-argon'))->toThrow(InvalidArgumentException::class);

    $policies = app(LlmRoutingPolicyRepository::class);

    $under75 = $policies->candidatesFor('estimate', 'extraction', 'medium', 20);
    expect($under75->pluck('priority')->all())->toBe([2, 0, 1, 3, 4])
        ->and($under75->first()->minPages())->toBe(1)
        ->and($under75->first()->maxPages())->toBe(75)
        ->and($policies->candidatesFor('estimate', 'extraction', 'medium', 75)->modelKeys())->toBe($under75->modelKeys());

    $over75 = $policies->candidatesFor('estimate', 'extraction', 'medium', 120);
    expect($over75->pluck('priority')->all())->toBe([0, 1, 3, 4])
        ->and($policies->candidatesFor('estimate', 'extraction', 'medium', 76)->modelKeys())->toBe($over75->modelKeys());

    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->firstOrFail();
    expect(LedgerFixtures::sqlState(fn () => DB::table('llm_routing_policies')->insert([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'any',
        'priority' => 99,
        'model_id' => $luna->id,
        'input_mode' => 'windowed_structured',
        'criteria' => json_encode(['min_pages' => 10, 'max_pages' => 5], JSON_THROW_ON_ERROR),
    ])))->toBe('23514');
});

test('DI-контейнер чисто резолвит все репозитории и сервисы каталога без legacy LlmRoute классов', function (): void {
    expect(app(LlmAccountRepository::class))->toBeInstanceOf(LlmAccountRepository::class)
        ->and(app(LlmRoutingPolicyRepository::class))->toBeInstanceOf(LlmRoutingPolicyRepository::class)
        ->and(app(ExecutionTargetRepository::class))->toBeInstanceOf(ExecutionTargetRepository::class)
        ->and(app(LlmProviderFactory::class))->toBeInstanceOf(LlmProviderFactory::class)
        ->and(app(PipelineDiagnosticsInspector::class))->toBeInstanceOf(PipelineDiagnosticsInspector::class)
        ->and(app(ReleaseStateReadiness::class))->toBeInstanceOf(ReleaseStateReadiness::class);
});

test('LlmAccountQuotaSnapshot обновляет, перечитывает и удаляет строго по составному ключу (account_id, quota_group)', function (): void {
    (new LlmCatalogSeeder)->run();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();

    $account = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'label' => 'agy-multi-group',
        'budget_account_id' => 'agy-multi-group',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_pro',
    ]);

    $geminiQuota = LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'gemini',
        'window_5h_state' => 'healthy',
        'window_5h_used_fraction' => 0.15,
    ]);
    $claudeQuota = LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'claude_gpt',
        'window_5h_state' => 'healthy',
        'window_5h_used_fraction' => 0.25,
    ]);

    $geminiQuota->window_5h_used_fraction = 0.85;
    $geminiQuota->save();

    expect($geminiQuota->fresh()->window_5h_used_fraction)->toBe(0.85)
        ->and($claudeQuota->refresh()->window_5h_used_fraction)->toBe(0.25);

    $geminiQuota->delete();

    expect(LlmAccountQuotaSnapshot::query()->where('account_id', $account->id)->where('quota_group', 'gemini')->exists())->toBeFalse()
        ->and(LlmAccountQuotaSnapshot::query()->where('account_id', $account->id)->where('quota_group', 'claude_gpt')->sole()->window_5h_used_fraction)->toBe(0.25);
});

test('ExecutionTarget::selectable отсекает выключенную модель, выключенного провайдера, paused-аккаунт и активный cooldown', function (): void {
    (new LlmCatalogSeeder)->run();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();
    $model = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    $account = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'remote_connection_id' => 'default',
        'remote_account_id' => '11111111-1111-4111-8111-111111111112',
        'remote_provider' => 'agy',
        'label' => 'agy-selectable-guard',
        'budget_account_id' => 'agy-selectable-guard',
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
        'allowed_efforts' => ['low', 'medium'],
        'default_effort' => 'medium',
        'availability' => 'ready',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeTrue();

    // 1) Выключенная модель
    $model->update(['is_active' => false]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse()
        ->and(fn () => DB::transaction(fn () => app(ExecutionTargetRepository::class)->selectable($target->id)))->toThrow(InvalidArgumentException::class);
    $model->update(['is_active' => true]);

    // 2) Выключенный провайдер
    $agenthub->update(['is_active' => false]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse();
    $agenthub->update(['is_active' => true]);

    // 3) Paused-аккаунт и аккаунт в cooldown
    $account->update(['status' => 'paused']);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse();
    $account->update(['status' => 'active', 'cooldown_until' => CarbonImmutable::now()->addMinutes(5)]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse();
    $account->update(['cooldown_until' => CarbonImmutable::now()->subMinute()]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeTrue();

    // 4) Цель в cooldown (активный) vs истёкший cooldown
    $target->update(['availability' => 'cooldown', 'cooldown_until' => CarbonImmutable::now()->addMinutes(5)]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeFalse();
    $target->update(['availability' => 'ready', 'cooldown_until' => CarbonImmutable::now()->subMinute()]);
    expect(ExecutionTarget::query()->selectable()->whereKey($target->id)->exists())->toBeTrue();
});
