<?php

declare(strict_types=1);

use App\Dto\Llm\Routing\AllTargetsExhausted;
use App\Dto\Llm\Routing\ResolvedExecutionTarget;
use App\Dto\Llm\Routing\TargetSelectionRequest;
use App\Enums\Llm\ComplexityTier;
use App\Enums\Llm\TaskPurpose;
use App\Models\Llm\ExecutionTarget;
use App\Models\Llm\LlmAccount;
use App\Models\Llm\LlmModel;
use App\Models\Llm\Provider;
use App\Repositories\Llm\Catalog\ExecutionTargetRepository;
use App\Services\Llm\Routing\SmartTargetResolver;
use Database\Seeders\LlmCatalogSeeder;

function directApiOnlyAccount(): LlmAccount
{
    (new LlmCatalogSeeder)->run();
    $openai = Provider::query()->where('code', 'openai')->sole();

    return LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'openai-key-only',
        'credential_key' => 'openai',
        'budget_account_id' => 'openai-key-only',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        'credit_deposited_micros' => 100_000_000,
    ]);
}

function rowsRequest(): TargetSelectionRequest
{
    return new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 50,
        expectedPrefixReuses: 2,
        isScanned: false,
    );
}

test('аккаунт direct_api с одним API-ключом становится маршрутом для политик после выдачи целей', function (): void {
    $account = directApiOnlyAccount();
    $resolver = app(SmartTargetResolver::class);

    expect($resolver->resolve(rowsRequest()))->toBeInstanceOf(AllTargetsExhausted::class);

    $created = app(ExecutionTargetRepository::class)->provisionDirectApi();

    $openaiModels = LlmModel::query()->where('vendor', 'openai')->where('is_active', true)->count();
    expect($created)->toBe($openaiModels)
        ->and(ExecutionTarget::query()->where('account_id', $account->id)->count())->toBe($openaiModels);

    $resolved = $resolver->resolve(rowsRequest());
    expect($resolved)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($resolved->account->id)->toBe($account->id)
        ->and($resolved->model->vendor)->toBe('openai');
});

test('повторная выдача целей идемпотентна и не включает отключённые оператором цели', function (): void {
    $account = directApiOnlyAccount();
    $targets = app(ExecutionTargetRepository::class);
    $targets->provisionDirectApi(accountId: $account->id);

    $disabled = ExecutionTarget::query()->where('account_id', $account->id)->orderBy('id')->firstOrFail();
    $disabled->update(['locally_enabled' => false]);

    expect($targets->provisionDirectApi())->toBe(0)
        ->and($disabled->fresh()?->locally_enabled)->toBeFalse();
});
