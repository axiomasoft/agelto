<?php

declare(strict_types=1);

use App\Enums\Procurement\Ai\TaskPurpose;
use App\Filament\Support\AnalysisTargetFields;
use App\Services\Procurement\Extraction\Provider\DirectAnalysisModels;
use App\Services\Procurement\Network\SourceCatalogSync;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Database\Seeders\LlmEstimateSeeder;
use Illuminate\Support\Facades\DB;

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

test('профиль смет выбирает только GPT по стадии и сложности до открытия бюджета', function (): void {
    config(['llm.credentials.openai' => 'fixture-only']);
    $this->seed(LlmEstimateSeeder::class);
    $this->seed(LlmEstimateSeeder::class);
    $this->seed(LlmCatalogSeeder::class);

    $account = LlmAccount::query()->sole();
    expect($account->credential_key)->toBe('openai')
        ->and(DB::table('llm_budget_periods')->count())->toBe(0);

    app(FinancialReservationRepository::class)->configureAccount($account->budget_account_id, 'USD', 1, null, 'fixture', 'Только выбор маршрута');
    expect(DB::table('llm_budget_periods')->count())->toBe(0);

    foreach ([
        ['any', TaskPurpose::Screening, ComplexityTier::Triage, 120, 'gpt-6-luna', 'none'],
        ['estimate', TaskPurpose::ColumnMapper, ComplexityTier::Low, 1, 'gpt-6-luna', 'none'],
        ['estimate', TaskPurpose::Discovery, ComplexityTier::Medium, 10, 'gpt-6-luna', 'none'],
        ['estimate', TaskPurpose::Rows, ComplexityTier::Low, 1, 'gpt-6.1-terra', 'low'],
        ['estimate', TaskPurpose::Rows, ComplexityTier::Medium, 25, 'gpt-6.1-terra', 'low'],
        ['estimate', TaskPurpose::Rows, ComplexityTier::Medium, 76, 'gpt-6.2-sol', 'medium'],
        ['estimate', TaskPurpose::Rows, ComplexityTier::High, 120, 'gpt-6.2-sol', 'medium'],
        ['estimate', TaskPurpose::Repair, ComplexityTier::High, 3, 'gpt-6.2-sol', 'medium'],
    ] as [$docType, $purpose, $tier, $pages, $model, $effort]) {
        $route = app(SmartTargetResolver::class)->resolve(new TargetSelectionRequest(
            docType: $docType, purpose: $purpose, tier: $tier, pageCount: $pages,
        ));
        expect($route)->toBeInstanceOf(ResolvedExecutionTarget::class)
            ->and($route->model->model_key)->toBe($model)
            ->and($route->resolvedEffort)->toBe($effort)
            ->and($route->account->id)->toBe($account->id);
    }

    $activeModels = DB::table('llm_routing_policies as p')
        ->join('llm_models as m', 'p.model_id', '=', 'm.id')
        ->where('p.is_active', true)->distinct()->pluck('m.model_key')->all();
    expect($activeModels)->toEqualCanonicalizing(['gpt-6-luna', 'gpt-6.1-terra', 'gpt-6.2-sol']);
});

test('синхронизация анализа принимает явно указанный аккаунт каталога при пустом ENV-профиле', function (): void {
    config(['llm.analysis_profile' => null, 'llm.credentials.openai' => 'fixture-only']);
    $this->seed(LlmEstimateSeeder::class);
    $this->artisan('process:sync-analysis', [
        '--profile' => 'openai-estimates',
        '--cap' => '0',
        '--period-start' => '2026-12-01',
        '--period-end' => '2027-01-01',
        '--reason' => 'Проверка каталога',
    ])->assertSuccessful();

    $target = DB::table('prc_source_targets')->where('provider_key', 'openai')
        ->where('canonical_origin', 'https://api.openai.com:443')->whereNull('retired_at');
    $version = $target->value('policy_version');
    $this->artisan('platform:sync-catalog', ['--provider' => ['openai']])->assertSuccessful();
    $profiles = json_decode($target->value('endpoint_policy'), true, flags: JSON_THROW_ON_ERROR)['profiles'];
    expect(DB::table('llm_budget_periods')->where('account_id', 'openai-estimates')->exists())->toBeTrue()
        ->and($target->value('policy_version'))->toBe($version)
        ->and(array_column($profiles, 'code'))->toEqualCanonicalizing(['network.probe', 'provider.analysis', 'provider.batch', 'provider.response']);

    $geminiCatalog = SourceCatalogSync::directApiTargets('gemini', ['https://generativelanguage.googleapis.com'], []);
    app(SourceCatalogSync::class)->syncProvider($geminiCatalog);
    $geminiTarget = DB::table('prc_source_targets')->where('provider_key', 'gemini')
        ->where('canonical_origin', 'https://generativelanguage.googleapis.com:443')->whereNull('retired_at');
    $geminiProfiles = json_decode($geminiTarget->value('endpoint_policy'), true, flags: JSON_THROW_ON_ERROR)['profiles'];
    expect(array_column($geminiProfiles, 'code'))->toEqualCanonicalizing(['network.probe', 'provider.analysis', 'provider.batch', 'provider.response']);
});

test('список LLM поддерживает несколько ключей и альтернативу по стадии', function (): void {
    $models = config()->array('llm.estimate_models');
    $models['screening'][] = 'gemini-4-hydrogen';
    config([
        'llm.estimate_models' => $models,
        'llm.estimate_accounts' => [
            'openai' => ['provider' => 'openai', 'key_env' => 'OPENAI_API_KEY'],
            'openai_second' => ['provider' => 'openai', 'key_env' => 'OPENAI_SECOND_API_KEY'],
            'gemini' => ['provider' => 'gemini', 'key_env' => 'GEMINI_API_KEY'],
        ],
        'llm.credentials' => ['openai' => 'test-a', 'openai_second' => 'test-b', 'gemini' => 'test-c'],
    ]);
    $this->seed(LlmEstimateSeeder::class);
    $this->seed(LlmEstimateSeeder::class);
    expect(LlmAccount::query()->pluck('credential_key')->all())->toEqualCanonicalizing(['openai', 'openai_second', 'gemini'])
        ->and(DB::table('llm_budget_periods')->count())->toBe(0);
    $enabled = DB::table('llm_routing_policies as p')->join('llm_models as m', 'p.model_id', '=', 'm.id')
        ->where('p.is_active', true)->where('p.purpose', 'screening')->pluck('m.model_key')->all();
    expect($enabled)->toEqualCanonicalizing(['gpt-6-luna', 'gemini-4-hydrogen']);
});

test('аккаунт direct_api с одним API-ключом становится маршрутом для политик после выдачи целей', function (): void {
    $account = directApiOnlyAccount();
    $resolver = app(SmartTargetResolver::class);

    expect($resolver->resolve(rowsRequest()))->toBeInstanceOf(AllTargetsExhausted::class);

    $created = app(ExecutionTargetRepository::class)->provisionDirectApi();

    $openaiModels = LlmModel::query()->where('vendor', 'openai')->where('is_active', true)->count();
    expect($created)->toBe($openaiModels)
        ->and(ExecutionTarget::query()->where('account_id', $account->id)->count())->toBe($openaiModels);

    $missingBudget = $resolver->resolve(rowsRequest());
    expect($missingBudget)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($missingBudget->diagnostics['rejections'], 'reason'))->toContain('budget_account_missing');
    app(FinancialReservationRepository::class)->configureAccount($account->budget_account_id, 'USD', 1, null, 'fixture', 'Только выбор маршрута');

    $resolved = $resolver->resolve(rowsRequest());
    expect($resolved)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($resolved->account->id)->toBe($account->id)
        ->and($resolved->model->vendor)->toBe('openai');
});

test('ручной разбор закрепляет выбранную Astra и повторно проверяет доступность аккаунта', function (): void {
    config(['llm.credentials.openai' => 'fixture-only']);
    $this->seed(LlmEstimateSeeder::class);
    $target = ExecutionTarget::query()->whereHas('model', fn ($query) => $query->where('model_key', 'gpt-6.2-astra'))->sole();
    $ref = 'direct:'.$target->id;
    expect(AnalysisTargetFields::modelOptions('Astra')['Модели по API'])->toHaveKey($ref);
    $context = AnalysisTargetFields::resolveContext(['model' => $ref]);
    expect($context->model)->toBe('gpt-6.2-astra')->and($context->catalogAccountId)->toBe($target->account_id);
    $target->update(['locally_enabled' => false]);
    expect(DirectAnalysisModels::options())->not->toHaveKey($ref)
        ->and(fn () => DirectAnalysisModels::resolve($ref))->toThrow(InvalidArgumentException::class);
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
