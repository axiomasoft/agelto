<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisProviderConnection;
use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\ScreeningInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StagePartial;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Network\ResponseKind;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Notifications\PipelineAlert;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Repositories\Procurement\Ai\AnalysisRequestRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisGeneration;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRecipeFactory;
use App\Services\Procurement\Extraction\Orchestration\ExtractionHandler;
use App\Services\Procurement\Extraction\Orchestration\SmartAnalysisTargetSelector;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Execution\ExecutionContextFactory;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Services\Procurement\Screening\ScreeningHandler;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\LlmRoutingSettings;
use Carbon\CarbonImmutable;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Application\Routing\Rules\BillingTierGuardRule;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\FailoverExecutionFailure;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Contracts\Bindings\BindingCommands;
use Proxyma\Contracts\Catalog\CatalogCommands;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\UpsertTargetCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BindSubjectPolicyCommand;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Cache\PolicyResolutionCache;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Proxyma\Infrastructure\Http\DnsResolver;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExtractionRuntimeFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;
use Tests\Support\ProcessCore\ScreeningRuntimeFixtures;

function setupTelegramWire(): WireFixture
{
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'process.diagnostic_thresholds.alert_antispam_minutes' => 60,
    ]);

    foreach ([
        'pipeline_alert:llm_all_routes_exhausted',
        'pipeline_alert_active:llm_all_routes_exhausted',
        'pipeline_alert:gemini_prepay_402_paused:gcp-prepay-group-1',
        'pipeline_alert_active:gemini_prepay_402_paused:gcp-prepay-group-1',
    ] as $key) {
        Cache::forget($key);
    }

    $wire = new WireFixture;
    new PermitFixtures($wire);
    $profile = TransportFixtures::profile([
        'code' => 'notification.telegram',
        'attempts' => 1,
        'distinct_routes' => 1,
        'delays_ms' => [],
        'redirects' => 0,
    ]);
    $origin = $wire->url('/')->origin;
    app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
        new ProviderKey('telegram'),
        [new SourceTargetDefinition('provider:telegram:notification', 'notification', $origin, [$profile])],
    ));
    ProxymaCallerFixtures::install($wire);
    config(['services.telegram.api_url' => $origin->value()]);
    app()->instance(TelegramOutbound::class, new TelegramOutbound($wire->policy()));

    return $wire;
}

function createCatalogTarget(
    Provider $provider,
    LlmModel $model,
    string $executionVia,
    string $label,
    string $billingMode,
    string $billingTier,
    array $accountOverrides = [],
    array $targetOverrides = [],
): ExecutionTarget {
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => $executionVia,
        'label' => $label,
        'credential_key' => $executionVia === 'direct_api' ? $provider->code : null,
        'budget_account_id' => $label,
        'billing_mode' => $billingMode,
        'billing_tier' => $billingTier,
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
        ...$accountOverrides,
    ]);

    if ($billingMode === 'metered_api' && ! app(AccountSpendWindowReader::class)->hasBudgetAccount($account->budget_account_id)) {
        app(FinancialReservationRepository::class)->configureAccount($account->budget_account_id, 'USD', 1, null, 'fixture', 'Изолированный выбор маршрута');
    }

    return ExecutionTarget::query()->create([
        'account_id' => $account->id,
        'model_id' => $model->id,
        'remote_model_id' => $model->model_key,
        'quota_group' => $model->vendor,
        'allowed_efforts' => $model->allowed_efforts,
        'default_effort' => $model->default_effort,
        'availability' => 'ready',
        'priority' => 10,
        'is_available_remote' => true,
        'locally_enabled' => true,
        ...$targetOverrides,
    ])->refresh();
}

test('SmartTargetResolver маршрутизирует >75 digital и >111 scanned страниц в Gemini 4, а однопроходный скан в gpt-6.1-terra', function (): void {
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $gemini = Provider::query()->where('code', 'gemini')->sole();

    $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    createCatalogTarget(
        provider: $openai,
        model: $terra,
        executionVia: 'direct_api',
        label: 'openai-direct-main',
        billingMode: 'metered_api',
        billingTier: 'paid_standard',
        accountOverrides: ['credit_deposited_micros' => 100_000_000],
    );
    createCatalogTarget(
        provider: $gemini,
        model: $hydrogen,
        executionVia: 'direct_api',
        label: 'gemini-direct-main',
        billingMode: 'metered_api',
        billingTier: 'paid_prepay',
        accountOverrides: ['credit_deposited_micros' => 100_000_000],
    );

    $resolver = app(SmartTargetResolver::class);

    // 1. Digital <= 75 pages -> gpt-6.1-terra wins (priority 2 vs 3 in seeder)
    $digitalUnder = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 50,
        expectedPrefixReuses: 2,
        isScanned: false,
    ));
    expect($digitalUnder)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($digitalUnder->model->model_key)->toBe('gpt-6.1-terra');

    // 2. Digital > 75 pages (76) -> Gemini 4 Hydrogen wins
    $digitalOver = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 76,
        expectedPrefixReuses: 2,
        isScanned: false,
    ));
    expect($digitalOver)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($digitalOver->model->model_key)->toBe('gemini-4-hydrogen');

    // 3. Scanned 80 pages (<= 111) -> boost to Gemini 4 NOT triggered for scanned threshold 111
    // Note: if terra has max_pages=75 in seeder, make a policy or check >111 scanned threshold directly:
    // At 112 scanned pages -> Gemini 4 MUST win.
    $scannedOver = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 112,
        expectedPrefixReuses: 2,
        isScanned: true,
    ));
    expect($scannedOver)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($scannedOver->model->model_key)->toBe('gemini-4-hydrogen');

    // 4. Scanned 90 pages (<= 111) with an unrestricted terra policy -> terra stays ahead of Gemini 4!
    DB::table('llm_routing_policies')
        ->where('model_id', $terra->id)
        ->where('purpose', 'extraction')
        ->where('complexity_tier', 'medium')
        ->where('preferred_execution_via', 'direct_api')
        ->update(['criteria->max_pages' => 120]);

    $scannedUnder = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 90,
        expectedPrefixReuses: 2,
        isScanned: true,
    ));
    expect($scannedUnder)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($scannedUnder->model->model_key)->toBe('gpt-6.1-terra');

    // 5. Single-pass chunk scan (expectedPrefixReuses=1) -> gpt-6.1-terra prioritized with plannedCacheTtl='none'
    $singlePass = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 10,
        expectedPrefixReuses: 1,
        isBackgroundRun: true,
    ));
    expect($singlePass)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($singlePass->model->model_key)->toBe('gpt-6.1-terra')
        ->and($singlePass->plannedCacheTtl)->toBe('none');
});

test('SmartTargetResolver фильтрует Free Tier, запрещённую модель, 272K порог OpenAI, квоты 5h/7d, cooldown и 10-min spend guard', function (): void {
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();

    $terra = LlmModel::query()->where('model_key', 'gpt-6.1-terra')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    // Проверяем запрет на двух уровнях. В БД такой аккаунт уже невозможно сохранить.
    $freeAccountId = (string) Str::uuid7();
    $freeAccount = [
        'id' => $freeAccountId,
        'provider_id' => $gemini->id,
        'execution_via' => 'direct_api',
        'label' => 'gemini-free-tier-forbidden',
        'budget_account_id' => 'gemini-free-tier-forbidden',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'free_noncommercial',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ];
    expect(fn () => DB::transaction(static fn () => DB::table('llm_accounts')->insert($freeAccount)))
        ->toThrow(QueryException::class, 'llm_accounts_banned_tier_check');
    $freeCandidate = new TargetCandidate(
        targetId: (string) Str::uuid7(),
        accountId: $freeAccountId,
        providerKey: $gemini->driver,
        modelKey: $hydrogen->model_key,
        billingTier: $freeAccount['billing_tier'],
        billingMode: $freeAccount['billing_mode'],
        effectiveContextTokens: $hydrogen->context_window_tokens,
        capabilities: [],
        priority: 1,
    );
    $verdict = app(BillingTierGuardRule::class)->evaluate($freeCandidate, new RoutingContext('extraction', 'medium', 'estimate'));
    expect($verdict->allowed)->toBeFalse()
        ->and($verdict->reasonCode)->toBe('banned_billing_tier');

    // Low 5h headroom subscription account (96% used -> 4% remaining <= 6% min_quota_5h_headroom)
    $lowQuotaTarget = createCatalogTarget(
        provider: $agenthub,
        model: $hydrogen,
        executionVia: 'agenthub_cli',
        label: 'agy-low-quota',
        billingMode: 'subscription_quota',
        billingTier: 'subscription_pro',
    );
    LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $lowQuotaTarget->account_id,
        'quota_group' => 'gemini',
        'window_5h_state' => 'active',
        'window_5h_used_fraction' => 0.96,
        'window_7d_state' => 'active',
        'window_7d_used_fraction' => 0.20,
    ]);

    // Healthy subscription account
    $healthyQuotaTarget = createCatalogTarget(
        provider: $agenthub,
        model: $hydrogen,
        executionVia: 'agenthub_cli',
        label: 'agy-healthy-quota',
        billingMode: 'subscription_quota',
        billingTier: 'subscription_pro',
    );
    LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $healthyQuotaTarget->account_id,
        'quota_group' => 'gemini',
        'window_5h_state' => 'active',
        'window_5h_used_fraction' => 0.20,
        'window_7d_state' => 'active',
        'window_7d_used_fraction' => 0.15,
    ]);

    // OpenAI direct_api account
    createCatalogTarget(
        provider: $openai,
        model: $terra,
        executionVia: 'direct_api',
        label: 'openai-direct-paid',
        billingMode: 'metered_api',
        billingTier: 'paid_standard',
        accountOverrides: ['credit_deposited_micros' => 50_000_000],
    );

    // Legitimate Gemini direct_api paid account
    $paidGeminiTarget = createCatalogTarget(
        provider: $gemini,
        model: $hydrogen,
        executionVia: 'direct_api',
        label: 'gemini-paid-prepay',
        billingMode: 'metered_api',
        billingTier: 'paid_prepay',
        accountOverrides: ['credit_deposited_micros' => 50_000_000],
    );

    $resolver = app(SmartTargetResolver::class);

    // 1. Priority 0 (agenthub_cli gemini-4-hydrogen): must skip lowQuota and select healthyQuota!
    $selectedSub = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 20,
    ));
    expect($selectedSub)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($selectedSub->account->label)->toBe('agy-healthy-quota');

    // 2. When subscription account is excluded & prompt > 240_000 tokens (272K guard),
    //    OpenAI direct_api must be rejected and Free Tier must NEVER be picked; paid Gemini wins!
    $over240k = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        estimatedInputTokens: 250_000,
        estimatedOutputTokens: 4_000,
        pageCount: 40,
        excludedAccountIds: [$healthyQuotaTarget->account_id, $lowQuotaTarget->account_id],
    ));
    expect($over240k)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($over240k->account->id)->toBe($paidGeminiTarget->account_id)
        ->and($over240k->account->billing_tier)->toBe('paid_prepay');

    // 3. Banned gemini-4-argon inserted via raw SQL is ALWAYS filtered out by SmartTargetResolver
    $argonModelId = DB::table('llm_models')->insertGetId([
        'model_key' => 'gemini-4-argon',
        'vendor' => 'gemini',
        'display_name' => 'Banned Argon',
        'complexity_tier' => 'medium',
        'context_window_tokens' => 1_048_576,
        'max_output_tokens' => 65_536,
        'allowed_efforts' => '["low","medium"]',
        'default_effort' => 'medium',
        'capabilities' => '{"raw_pdf_vision":true}',
        'pricing' => '{"schema_version":2,"currency":"USD","input_per_1m":100000,"output_per_1m":200000}',
        'is_active' => true,
        'sort_order' => 1,
    ]);
    DB::table('llm_execution_targets')->insert([
        'id' => (string) Str::uuid7(),
        'account_id' => $paidGeminiTarget->account_id,
        'model_id' => $argonModelId,
        'remote_model_id' => 'gemini-4-argon',
        'quota_group' => 'gemini',
        'allowed_efforts' => '["low","medium"]',
        'default_effort' => 'medium',
        'availability' => 'ready',
        'priority' => 1,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
    DB::table('llm_routing_policies')->insert([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => -1,
        'model_id' => $argonModelId,
        'preferred_execution_via' => 'direct_api',
        'input_mode' => 'whole_pdf_interactions',
        'effort' => 'medium',
        'is_active' => true,
    ]);

    $neverArgon = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 80,
        excludedAccountIds: [$healthyQuotaTarget->account_id, $lowQuotaTarget->account_id],
    ));
    expect($neverArgon)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($neverArgon->model->model_key)->not->toBe('gemini-4-argon')
        ->and($neverArgon->model->model_key)->toBe('gemini-4-hydrogen');

    // 4. ten_min_spend_guard_micros in SmartTargetResolver skips account whose remaining 10m budget < upperBound
    $paidGeminiTarget->account->update(['ten_min_spend_guard_micros' => 100]); // $0.000100 < estimated request bound
    $afterTenMinGuard = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        estimatedInputTokens: 50_000,
        estimatedOutputTokens: 4_000,
        pageCount: 40,
        excludedAccountIds: [$healthyQuotaTarget->account_id, $lowQuotaTarget->account_id],
    ));
    expect($afterTenMinGuard)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($afterTenMinGuard->account->label)->toBe('openai-direct-paid');
});

test('HTTP 402 паузит всю billing_group_id, шлёт gemini_prepay_402_paused -> failover -> 0 целей llm_all_routes_exhausted -> RecordAccountTopUpAction [RESOLVED]', function (): void {
    $wire = setupTelegramWire();

    try {
        (new LlmCatalogSeeder)->run();

        $gemini = Provider::query()->where('code', 'gemini')->sole();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
        $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

        // Two Gemini accounts sharing the same Prepay billing_group_id
        $gemTargetA = createCatalogTarget(
            provider: $gemini,
            model: $hydrogen,
            executionVia: 'direct_api',
            label: 'gemini-prepay-key-a',
            billingMode: 'metered_api',
            billingTier: 'paid_prepay',
            accountOverrides: [
                'billing_group_id' => 'gcp-prepay-group-1',
                'credit_deposited_micros' => 10_000_000,
            ],
            targetOverrides: ['priority' => 10],
        );
        $gemTargetB = createCatalogTarget(
            provider: $gemini,
            model: $hydrogen,
            executionVia: 'direct_api',
            label: 'gemini-prepay-key-b',
            billingMode: 'metered_api',
            billingTier: 'paid_prepay',
            accountOverrides: [
                'billing_group_id' => 'gcp-prepay-group-1',
                'credit_deposited_micros' => 10_000_000,
            ],
            targetOverrides: ['priority' => 20],
        );

        // OpenAI fallback account (gpt-6.2-sol handles >75 pages in LlmCatalogSeeder)
        $oaiTarget = createCatalogTarget(
            provider: $openai,
            model: $sol,
            executionVia: 'direct_api',
            label: 'openai-fallback-1',
            billingMode: 'metered_api',
            billingTier: 'paid_standard',
            accountOverrides: ['credit_deposited_micros' => 20_000_000],
        );

        // Queue up Telegram OK responses for: 1) 402 group pause, 2) all routes exhausted, 3) group recovered, 4) routes recovered
        for ($i = 0; $i < 6; $i++) {
            $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        }

        // Remove prc_settings and clear bound settings singletons to verify graceful fallback when unseeded!
        DB::table('prc_settings')->delete();
        app()->forgetInstance(LlmRoutingSettings::class);
        app()->forgetInstance(BudgetAndLimitsSettings::class);
        app()->forgetInstance(AlertingAndDiagnosticsSettings::class);

        $resolver = app(SmartTargetResolver::class);
        $request = new TargetSelectionRequest(
            docType: 'estimate',
            purpose: TaskPurpose::Rows,
            tier: ComplexityTier::Medium,
            pageCount: 80, // > 75 digital -> starts on Gemini 4!
            expectedPrefixReuses: 2,
        );

        // Step 1: Gemini Key A returns HTTP 402 -> pauses BOTH Key A and Key B in billing_group_id,
        //         sends gemini_prepay_402_paused alert, and fails over to OpenAI fallback!
        $visitedAccounts = [];
        $result = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $resolved) use (&$visitedAccounts): array|string {
            $visitedAccounts[] = $resolved->account->label;
            if (str_starts_with($resolved->account->label, 'gemini-prepay-')) {
                return ['ok' => false, 'status' => 402, 'body' => '{"error":{"code":402,"message":"Prepay balance depleted"}}'];
            }

            return 'ok:'.$resolved->account->label;
        });

        expect($result)->toBe('ok:openai-fallback-1')
            ->and($visitedAccounts)->toBe(['gemini-prepay-key-a', 'openai-fallback-1']) // Key B was skipped because entire group paused!
            ->and($gemTargetA->account->fresh()->status)->toBe('balance_exhausted')
            ->and($gemTargetB->account->fresh()->status)->toBe('balance_exhausted')
            ->and($gemTargetA->account->fresh()->status_reason)->toBe('gemini_prepay_402');

        expect($wire->receipts())->toHaveCount(1);
        $msg1 = json_decode((string) base64_decode((string) $wire->receipts()[0]['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'];
        expect($msg1)->toContain('gemini_prepay_402_paused')
            ->and($msg1)->toContain('gcp-prepay-group-1')
            ->and($msg1)->toContain('gemini-prepay-key-a')
            ->and($msg1)->toContain('gemini-prepay-key-b');

        // Step 2: OpenAI fallback also fails with 429 insufficient_quota -> 0 eligible targets remain!
        $exhausted = $resolver->handleProviderFailure(
            account: $oaiTarget->account,
            providerCode: 'openai',
            httpStatus: 429,
            body: '{"error":{"code":"insufficient_quota","type":"insufficient_quota"}}',
            failoverRequest: $request,
        );

        expect($exhausted)->toBeInstanceOf(AllTargetsExhausted::class)
            ->and($oaiTarget->account->fresh()->status)->toBe('balance_exhausted')
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'open')->count())->toBe(1);

        // Alert sent (1st for 402, 2nd for openai balance_exhausted, 3rd for llm_all_routes_exhausted)
        $texts = array_map(
            static fn (array $r): string => json_decode((string) base64_decode((string) $r['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'],
            $wire->receipts(),
        );
        expect(collect($texts)->contains(static fn (string $t): bool => str_contains($t, 'llm_all_routes_exhausted')))->toBeTrue();

        // Repeated resolve() must deduplicate Telegram alert (count stays unchanged)
        $receiptCountBeforeDedup = count($wire->receipts());
        $secondExhausted = $resolver->resolve($request);
        expect($secondExhausted)->toBeInstanceOf(AllTargetsExhausted::class)
            ->and(count($wire->receipts()))->toBe($receiptCountBeforeDedup);

        // Step 3: RecordAccountTopUpAction tops up Gemini Key A -> unpauses ENTIRE billing_group_id,
        //         records credit_top_up in llm_financial_actions, and sends group recovery confirmation
        //         WITHOUT prematurely resolving llm_all_routes_exhausted!
        $topUpAction = app(RecordAccountTopUpAction::class);
        $topUpAction->executeUsd($gemTargetA->account_id, '25.00', 'finops@agelto.test', 'Пополнение Prepay GCP');

        expect($gemTargetA->account->fresh()->credit_deposited_micros)->toBe(35_000_000)
            ->and($gemTargetA->account->fresh()->status)->toBe('active')
            ->and($gemTargetA->account->fresh()->balance_exhausted_at)->toBeNull()
            ->and($gemTargetB->account->fresh()->status)->toBe('active')
            ->and($gemTargetB->account->fresh()->balance_exhausted_at)->toBeNull()
            ->and(DB::table('llm_financial_actions')->where('action', 'credit_top_up')->count())->toBe(1)
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'open')->count())->toBe(1);

        $textsAfterTopUp = array_map(
            static fn (array $r): string => json_decode((string) base64_decode((string) $r['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'],
            $wire->receipts(),
        );
        expect(collect($textsAfterTopUp)->contains(static fn (string $t): bool => str_contains($t, '[RESOLVED]') && str_contains($t, 'gcp-prepay-group-1')))->toBeTrue()
            ->and(collect($textsAfterTopUp)->contains(static fn (string $t): bool => str_contains($t, 'Парсинг смет возобновлён')))->toBeFalse();

        // Step 4: resolve() alone does NOT resolve llm_all_routes_exhausted; confirmed launch DOES!
        $restored = $resolver->resolve($request);
        expect($restored)->toBeInstanceOf(ResolvedExecutionTarget::class)
            ->and($restored->account->billing_group_id)->toBe('gcp-prepay-group-1')
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'open')->count())->toBe(1);

        $launched = $resolver->resolveWithFailover($request, fn (ResolvedExecutionTarget $t): string => 'launched:'.$t->account->label);
        expect($launched)->toBe('launched:gemini-prepay-key-a')
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'resolved')->count())->toBe(1);

        $textsAfterLaunch = array_map(
            static fn (array $r): string => json_decode((string) base64_decode((string) $r['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'],
            $wire->receipts(),
        );
        expect(collect($textsAfterLaunch)->contains(static fn (string $t): bool => str_contains($t, '[RESOLVED]') && str_contains($t, 'Парсинг смет возобновлён')))->toBeTrue();
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('toPinnedContext производит строго валидные опции для OpenAI Responses, Gemini GenerateContent и Gemini Interactions с единым max_output_tokens', function (): void {
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();

    createCatalogTarget($openai, $luna, 'direct_api', 'oai-luna', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($openai, $sol, 'direct_api', 'oai-sol', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-hydrogen', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($gemini, $neon, 'direct_api', 'gem-neon', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 50_000_000]);

    $resolver = app(SmartTargetResolver::class);
    $codecs = ProviderCodecs::default();
    $schema = (new ProviderSchemaCompiler)->compile(new CanonicalSchema((object) [
        'type' => 'object',
        'properties' => (object) ['ok' => (object) ['type' => 'boolean']],
        'required' => ['ok'],
        'additionalProperties' => false,
    ]));
    $generation = new ProviderGenerationInput(new PromptSnapshot('system prompt', 1), 'user prompt', $schema, purpose: TaskPurpose::Rows);

    // 1. OpenAI Responses (N=1, effort=none on gpt-6-luna, zero estimatedOutputTokens -> unified max_output_tokens)
    $oaiSingle = $resolver->resolve(new TargetSelectionRequest(
        docType: 'any',
        purpose: TaskPurpose::Screening,
        tier: ComplexityTier::Triage,
        estimatedInputTokens: 1000,
        estimatedOutputTokens: 0,
        expectedPrefixReuses: 1,
    ));
    expect($oaiSingle)->toBeInstanceOf(ResolvedExecutionTarget::class);
    $oaiSingleCtx = SmartTargetResolver::toPinnedContext($oaiSingle);
    expect($oaiSingleCtx->options)->not->toHaveKeys(['input_mode', 'planned_cache_ttl'])
        ->and($oaiSingleCtx->options['max_output_tokens'])->toBe($oaiSingle->pricing->outputMaxTokens)
        ->and($oaiSingleCtx->thinking)->toBe(['effort' => 'none']);
    $oaiPlan1 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r1'), hash('sha256', 'i1'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $oaiSingleCtx,
        $oaiSingle->pricing,
        'corr-1',
        generation: $generation,
    );
    $oaiWire1 = $codecs->for('openai')->compileGeneration($oaiPlan1, 'https://api.openai.com');
    expect($oaiWire1->endpoint)->toContain('/v1/responses');

    // 2. OpenAI Responses (N>=2, prompt_cache_ttl='30m', effort='medium' on gpt-6.2-sol)
    $oaiCached = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        estimatedInputTokens: 12000,
        estimatedOutputTokens: 3000,
        pageCount: 20,
        expectedPrefixReuses: 3,
        preferredMode: 'windowed_structured',
    ));
    expect($oaiCached)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($oaiCached->model->model_key)->toBe('gpt-6.2-sol');
    $oaiCachedCtx = SmartTargetResolver::toPinnedContext($oaiCached);
    expect($oaiCachedCtx->options['max_output_tokens'])->toBe(3000)
        ->and($oaiCachedCtx->options['prompt_cache_ttl'])->toBe('30m')
        ->and($oaiCachedCtx->options['expected_prefix_reuses'])->toBe(3);
    $oaiPlan2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r2'), hash('sha256', 'i2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $oaiCachedCtx,
        $oaiCached->pricing,
        'corr-2',
        generation: new ProviderGenerationInput(
            $generation->system,
            $generation->user,
            $generation->schema,
            capabilities: new ProviderCapabilities(
                context: $oaiCachedCtx,
                apiSurface: 'responses',
                version: 'catalog/2',
                validUntil: gmdate('c', time() + 86400),
                files: false,
                explicitCache: false,
                implicitCache: false,
                minimumCacheTokens: $sol->capabilities['prompt_cache_min_tokens'],
                maximumFileBytes: ProviderCapabilities::MAX_ALLOWED_FILE_BYTES,
                maximumTtlSeconds: 43200,
                evidence: 'catalog:'.$sol->model_key,
                promptCacheTtls: explode(',', $oaiCachedCtx->options['prompt_cache_ttls']),
                promptCacheBreakpoints: $oaiCachedCtx->options['prompt_cache_breakpoints'],
            ),
            purpose: TaskPurpose::Rows,
        ),
    );
    $oaiWire2 = $codecs->for('openai')->compileGeneration($oaiPlan2, 'https://api.openai.com');
    $body = json_decode($oaiWire2->body, true, flags: JSON_THROW_ON_ERROR);
    expect($body['reasoning']['effort'])->toBe('medium')
        ->and($body['input'][0]['content'][0]['prompt_cache_breakpoint'])->toBe(['mode' => 'explicit', 'ttl' => '30m']);

    // 3. Gemini GenerateContent (screening windowed_structured)
    $oaiLunaAccount = LlmAccount::query()->where('label', 'oai-luna')->sole();
    $gemScreening = $resolver->resolve(new TargetSelectionRequest(
        docType: 'any',
        purpose: TaskPurpose::Screening,
        tier: ComplexityTier::Triage,
        estimatedInputTokens: 1000,
        estimatedOutputTokens: 1500,
        excludedAccountIds: [$oaiLunaAccount->id],
    ));
    expect($gemScreening)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($gemScreening->model->model_key)->toBe('gemini-4-hydrogen');
    $gemGenCtx = SmartTargetResolver::toPinnedContext($gemScreening);
    expect($gemGenCtx->options)->not->toHaveKeys(['input_mode', 'planned_cache_ttl', 'service_tier'])
        ->and($gemGenCtx->options['api_surface'])->toBe('generate_content')
        ->and($gemGenCtx->options['max_output_tokens'])->toBe(1500)
        ->and($gemGenCtx->thinking)->toBe(['level' => 'low']);
    $gemGenPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r3'), hash('sha256', 'i3'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $gemGenCtx,
        $gemScreening->pricing,
        'corr-3',
        generation: $generation,
    );
    $gemGenWire = $codecs->for('gemini')->compileGeneration($gemGenPlan, 'https://generativelanguage.googleapis.com');
    expect($gemGenWire->endpoint)->toContain(':generateContent');

    // 4. Gemini Interactions (whole_pdf_interactions -> api_surface = 'interactions')
    $gemInter = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::High,
        estimatedInputTokens: 20000,
        estimatedOutputTokens: 5000,
        pageCount: 80,
        expectedPrefixReuses: 2,
    ));
    expect($gemInter)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($gemInter->model->model_key)->toBe('gemini-4-neon');
    $gemInterCtx = SmartTargetResolver::toPinnedContext($gemInter);
    expect($gemInterCtx->options)->toBe(['max_output_tokens' => 5000, 'api_surface' => 'interactions'])
        ->and($gemInterCtx->thinking)->toBe(['level' => 'medium']);
    $gemInterPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r4'), hash('sha256', 'i4'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $gemInterCtx,
        $gemInter->pricing,
        'corr-4',
        generation: $generation,
    );
    $gemInterWire = $codecs->for('gemini')->compileGeneration($gemInterPlan, 'https://generativelanguage.googleapis.com');
    expect($gemInterWire->endpoint)->toContain('/v1/interactions')
        ->and(json_decode($gemInterWire->body, true)['generation_config']['thinking_level'])->toBe('medium');
});

test('Unknown (500/502/504) и FileProcessing никогда не делают failover, а max_failover_hops=0 возвращает явную ошибку лимита хопов', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

    createCatalogTarget($gemini, $neon, 'direct_api', 'gem-neon-1', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($openai, $sol, 'direct_api', 'oai-sol-2', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 50_000_000]);

    $resolver = app(SmartTargetResolver::class);
    $request = new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::High,
        pageCount: 80,
        expectedPrefixReuses: 2,
    );

    // 1. HTTP 500 Unknown -> NEVER fail over to second account
    $visited500 = [];
    $res500 = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $t) use (&$visited500): array {
        $visited500[] = $t->account->label;

        return ['ok' => false, 'status' => 500, 'body' => '{"error":{"message":"Internal error"}}'];
    });
    expect($res500)->toBeInstanceOf(FailoverExecutionFailure::class)
        ->and($res500->reason)->toBe('unknown_outcome_preserved')
        ->and($res500->preserveReservation)->toBeTrue()
        ->and($res500->attemptsExecuted)->toBe(1)
        ->and($visited500)->toBe(['gem-neon-1']);

    // 2. HTTP 502 and 504 Unknown -> NEVER fail over to second account
    foreach ([502 => 'Bad Gateway', 504 => 'Gateway Timeout'] as $unknownStatus => $unknownBody) {
        $visitedUnknown = [];
        $resUnknown = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $t) use (&$visitedUnknown, $unknownStatus, $unknownBody): array {
            $visitedUnknown[] = $t->account->label;

            return ['ok' => false, 'status' => $unknownStatus, 'body' => $unknownBody];
        });
        expect($resUnknown)->toBeInstanceOf(FailoverExecutionFailure::class)
            ->and($resUnknown->reason)->toBe('unknown_outcome_preserved')
            ->and($resUnknown->preserveReservation)->toBeTrue()
            ->and($resUnknown->attemptsExecuted)->toBe(1)
            ->and($visitedUnknown)->toBe(['gem-neon-1']);
    }

    // 3. FileProcessing 400 FAILED_PRECONDITION -> returns prescribed delay without failover/resend
    $visitedFp = [];
    $resFp = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $t) use (&$visitedFp): array {
        $visitedFp[] = $t->account->label;

        return ['ok' => false, 'status' => 400, 'body' => '{"error":{"status":"FAILED_PRECONDITION","message":"File is PROCESSING"}}'];
    });
    expect($resFp)->toBeInstanceOf(FailoverExecutionFailure::class)
        ->and($resFp->reason)->toBe('file_processing_delay')
        ->and($resFp->retryAfterSeconds)->toBe(3)
        ->and($visitedFp)->toBe(['gem-neon-1']);

    // 4. max_failover_hops = 0 with 2 healthy accounts -> explicit hop-limit failure preserving 429 outcome!
    $visitedHops0 = [];
    $resHops0 = $resolver->resolveWithFailover($request, function (ResolvedExecutionTarget $t) use (&$visitedHops0): array {
        $visitedHops0[] = $t->account->label;

        return ['ok' => false, 'status' => 429, 'body' => '{"error":{"status":"RESOURCE_EXHAUSTED"}}', 'headers' => ['Retry-After' => '45']];
    }, maxHops: 0);
    expect($resHops0)->toBeInstanceOf(FailoverExecutionFailure::class)
        ->and($resHops0->reason)->toBe('max_failover_hops_reached')
        ->and($resHops0->attemptsExecuted)->toBe(1)
        ->and($resHops0->lastOutcome['status'] ?? null)->toBe(429)
        ->and($resHops0->retryAfterSeconds)->toBe(45)
        ->and($visitedHops0)->toBe(['gem-neon-1']);
});

test('Gemini 4 (>75 digital и >111 scanned) имеет строгий приоритет над preferredMode и legacy gemini-2.5-*', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

    $legacyGem = LlmModel::query()->create([
        'model_key' => 'gemini-2.5-pro',
        'vendor' => 'gemini',
        'display_name' => 'Gemini 2.5 Pro',
        'complexity_tier' => 'high',
        'context_window_tokens' => 1_048_576,
        'max_output_tokens' => 65_536,
        'allowed_efforts' => ['low', 'medium', 'high'],
        'default_effort' => 'medium',
        'capabilities' => ['raw_pdf_vision' => true, 'supports_attachments' => true],
        'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_250_000, 'output_per_1m' => 10_000_000],
        'is_active' => true,
        'sort_order' => 1,
    ]);
    LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'high',
        'priority' => -10,
        'model_id' => $legacyGem->id,
        'preferred_execution_via' => 'direct_api',
        'input_mode' => 'windowed_structured',
        'effort' => 'medium',
        'is_active' => true,
    ]);

    createCatalogTarget($gemini, $neon, 'direct_api', 'gem-neon-p6', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($gemini, $legacyGem, 'direct_api', 'gem-25-p6', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 50_000_000]);
    createCatalogTarget($openai, $sol, 'direct_api', 'oai-sol-p6', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 50_000_000]);

    $resolver = app(SmartTargetResolver::class);

    // 76-page digital PDF even with preferredMode='windowed_structured' -> gemini-4-neon beats gpt-6.2-sol & gemini-2.5-pro!
    $digital76 = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::High,
        pageCount: 76,
        expectedPrefixReuses: 2,
        preferredMode: 'windowed_structured',
        isScanned: false,
    ));
    expect($digital76)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($digital76->model->model_key)->toBe('gemini-4-neon');

    // 112-page scanned PDF -> gemini-4-neon beats gemini-2.5-pro (even though 2.5 has priority=-10)!
    $scan112 = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::High,
        pageCount: 112,
        expectedPrefixReuses: 2,
        preferredMode: 'windowed_structured',
        isScanned: true,
    ));
    expect($scan112)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($scan112->model->model_key)->toBe('gemini-4-neon');
});

test('max_cost_per_document_usd и un-sent резервы атомарно соблюдаются в SmartTargetResolver и RequestRepository', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('oai-atomic-1', 'USD', 10, null, 'test', 'atomic budget test');
    $period = $finance->openPeriod('oai-atomic-1', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    // Daily budget $1.50; each request below costs ~$1.00 (100k output tokens * $10/1M = $1.00)
    $target = createCatalogTarget(
        provider: $openai,
        model: $sol,
        executionVia: 'direct_api',
        label: 'oai-atomic-1',
        billingMode: 'metered_api',
        billingTier: 'paid_standard',
        accountOverrides: [
            'credit_deposited_micros' => 10_000_000,
            'daily_budget_micros' => 1_500_000,
            'ten_min_spend_guard_micros' => 1_500_000,
        ],
    );

    DB::table('llm_routing_policies')
        ->where('model_id', $sol->id)
        ->where('purpose', 'extraction')
        ->where('complexity_tier', 'medium')
        ->update(['max_output_tokens' => 128_000]);

    $settings = app(BudgetAndLimitsSettings::class);
    $settings->max_cost_per_document_usd = '1.20';
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    $resolver = app(SmartTargetResolver::class);

    // 1. max_cost_per_document_usd ($1.20) rejects a $1.28 call!
    $overDocCap = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        estimatedInputTokens: 0,
        estimatedOutputTokens: 130_000,
        pageCount: 10,
        expectedPrefixReuses: 1,
    ));
    expect($overDocCap)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($overDocCap->diagnostics['rejections'][0]['reason'])->toBe('max_cost_per_scope_exceeded');

    $settings->max_cost_per_document_usd = '2.50';
    $settings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    // 2. Atomic resolveAndReserve admits 1st $1.00 request (with sent_at=NULL) and rejects 2nd $1.00 request ($1.00+$1.00 > $1.50)!
    $requests = app(RequestRepository::class);
    $req = new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        estimatedInputTokens: 0,
        estimatedOutputTokens: 100_000,
        pageCount: 10,
        expectedPrefixReuses: 1,
    );

    $first = $resolver->resolveAndReserve($req, function (ResolvedExecutionTarget $t) use ($requests, $period): void {
        $plan = new ProviderOperationPlan(
            new RequestIdentity(hash('sha256', 'r:first'), hash('sha256', 'i:first'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
            SmartTargetResolver::toPinnedContext($t),
            $t->pricing,
            'worker:first',
        );
        $requests->authorize($plan, (string) Str::uuid7(), 1, $period);
    });
    expect($first)->toBeInstanceOf(ResolvedExecutionTarget::class);

    $second = $resolver->resolveAndReserve($req, static function (): void {
        throw new RuntimeException('Second worker must not reach reservation callback.');
    });
    expect($second)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($second->diagnostics['rejections'][0]['reason'])->toBe('account_daily_budget_exceeded');

    // Verify un-sent reservation (sent_at IS NULL, send_claimed_at IS NULL) IS counted in daily, 10m, and remaining balance!
    $spendReader = app(AccountSpendWindowReader::class);
    $freshAccount = $target->account->fresh();
    expect($freshAccount->ledger_reserved_micros)->toBe(1_000_000)
        ->and($spendReader->accountDailySpentMicros($freshAccount, CarbonImmutable::now('UTC')))->toBe('1000000')
        ->and($spendReader->accountTenMinSpentMicros($freshAccount, CarbonImmutable::now('UTC')))->toBe('1000000')
        ->and($spendReader->accountRemainingMicros($freshAccount))->toBe('9000000');
});

test('Разделение single-account vs group пауз, сохранение 402 при позднем 429, сохранение spend_limit_exceeded при top-up и авто-снятие истёкшей quota_exhausted', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

    $gemA = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-sep-a', 'metered_api', 'paid_prepay', [
        'billing_group_id' => 'grp-sep',
        'credit_deposited_micros' => 10_000_000,
    ]);
    $gemB = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-sep-b', 'metered_api', 'paid_prepay', [
        'billing_group_id' => 'grp-sep',
        'credit_deposited_micros' => 10_000_000,
    ]);
    $oaiSharedGroup = createCatalogTarget($openai, $sol, 'direct_api', 'oai-sep-a', 'metered_api', 'paid_standard', [
        'billing_group_id' => 'grp-oai-unrelated',
        'credit_deposited_micros' => 10_000_000,
    ]);
    $oaiPeer = createCatalogTarget($openai, $sol, 'direct_api', 'oai-sep-b', 'metered_api', 'paid_standard', [
        'billing_group_id' => 'grp-oai-unrelated',
        'credit_deposited_micros' => 10_000_000,
    ]);

    $resolver = app(SmartTargetResolver::class);

    // 1. Disabling gemini_prepay_auto_pause_on_402 pauses ONLY gemA, NOT gemB!
    $budgetSettings = app(BudgetAndLimitsSettings::class);
    $budgetSettings->gemini_prepay_auto_pause_on_402 = false;
    $budgetSettings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    $resolver->handleProviderFailure($gemA->account, 'gemini', 402, '{"error":{"code":402}}');
    expect($gemA->account->fresh()->status)->toBe('balance_exhausted')
        ->and($gemB->account->fresh()->status)->toBe('active');

    // OpenAI single-account balance exhaustion NEVER pauses oaiPeer even if sharing billing_group_id!
    $resolver->handleProviderFailure($oaiSharedGroup->account, 'openai', 402, '{"error":{"code":"credit_balance_exhausted"}}');
    expect($oaiSharedGroup->account->fresh()->status)->toBe('balance_exhausted')
        ->and($oaiPeer->account->fresh()->status)->toBe('active');

    // 2. Re-enable auto_pause_on_402 -> late transient 429 on gemA MUST NOT reset balance_exhausted back to active!
    $budgetSettings->gemini_prepay_auto_pause_on_402 = true;
    $budgetSettings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    $resolver->handleProviderFailure($gemA->account->fresh(), 'gemini', 429, '{"error":{"status":"RESOURCE_EXHAUSTED"}}', ['Retry-After' => '30']);
    expect($gemA->account->fresh()->status)->toBe('balance_exhausted')
        ->and($gemA->account->fresh()->cooldown_until)->not->toBeNull();

    // 3. RecordAccountTopUpAction preserves spend_limit_exceeded hold on gemB!
    $gemB->account->update(['status' => 'spend_limit_exceeded', 'status_reason' => 'daily_budget_exceeded']);
    app(RecordAccountTopUpAction::class)->executeUsd($gemA->account_id, '15.00', 'finops@agelto.test', 'Top-up check');
    expect($gemA->account->fresh()->status)->toBe('active')
        ->and($gemB->account->fresh()->status)->toBe('spend_limit_exceeded');

    // 4. Expired quota_exhausted automatically reactivates once cooldown_until <= now!
    $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
    $gemB->account->update([
        'status' => 'quota_exhausted',
        'status_reason' => 'PerDay',
        'cooldown_until' => $now->subMinute(),
    ]);
    $gemA->account->update(['locally_enabled' => false]);
    $oaiPeer->account->update(['locally_enabled' => false]);

    $recovered = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 80,
        expectedPrefixReuses: 2,
    ), $now);
    expect($recovered)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($recovered->account->id)->toBe($gemB->account_id)
        ->and($gemB->account->fresh()->status)->toBe('active');
});

test('Живой admission (AnalysisFeeder -> SmartAnalysisTargetSelector -> ScreeningHandler -> AnalysisGeneration) обрабатывает реальный HTTP 402 и паузит группу', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'process.diagnostic_thresholds.alert_antispam_minutes' => 60,
        'llm.credentials.gemini' => 'test-gemini-key',
        'llm.credentials.openai' => 'test-openai-key',
    ]);
    Cache::flush();

    $wire = new WireFixture;

    try {
        [$preparedRun] = PageRuntimeFixtures::prepared();
        (new LlmCatalogSeeder)->run();
        new PermitFixtures($wire);

        // Telegram OK responses (402 alert + all exhausted if needed)
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);

        $geminiOrigin = $wire->url('/')->origin;
        $gemini = Provider::query()->where('code', 'gemini')->sole();
        $gemini->update([
            'base_url' => $geminiOrigin->value(),
            'connection_config' => ['api_version' => 'v1', 'wire_protocol' => 'generate_content'],
        ]);
        $openai = Provider::query()->where('code', 'openai')->sole();
        $openai->update([
            'base_url' => $geminiOrigin->value(),
            'connection_config' => ['api_version' => 'v1', 'wire_protocol' => 'responses'],
        ]);
        $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
        $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('gem-live-a', 'USD', 1, null, 'test', 'live 402 test');
        $finance->openPeriod('gem-live-a', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
        $finance->configureAccount('oai-live-fallback', 'USD', 1, null, 'test', 'live 402 fallback');
        $finance->openPeriod('oai-live-fallback', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        $gemA = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-live-a', 'metered_api', 'paid_prepay', [
            'billing_group_id' => 'live-prepay-grp',
            'credit_deposited_micros' => 10_000_000,
        ], ['priority' => 1]);
        $gemB = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-live-b', 'metered_api', 'paid_prepay', [
            'billing_group_id' => 'live-prepay-grp',
            'credit_deposited_micros' => 10_000_000,
        ], ['priority' => 2]);
        createCatalogTarget($openai, $luna, 'direct_api', 'oai-live-fallback', 'metered_api', 'paid_standard', [
            'credit_deposited_micros' => 20_000_000,
        ], ['priority' => 10]);

        // Make Gemini primary for screening in this test so AnalysisFeeder selects gem-live-a
        DB::table('llm_routing_policies')->where('purpose', 'screening')->where('model_id', $luna->id)->update(['priority' => 5]);
        DB::table('llm_routing_policies')->where('purpose', 'screening')->where('model_id', $hydrogen->id)->where('preferred_execution_via', 'direct_api')->update(['priority' => 0]);

        $analysisProfile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);

        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('gemini'),
            [new SourceTargetDefinition('provider:gemini:generate', 'provider', $geminiOrigin, [$analysisProfile], new OriginBudgetPolicy(600, 1, 2))],
        ));
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('openai'),
            [new SourceTargetDefinition('provider:openai:generate', 'provider', $geminiOrigin, [$analysisProfile], new OriginBudgetPolicy(600, 1, 2))],
        ));
        $gemTargetId = DB::table('prc_source_targets')->where('provider_key', 'gemini')->sole()->id;
        ProxymaProviderFixtures::installTarget(
            $gemTargetId,
            $geminiOrigin->value(),
            providerCode: 'gemini',
        );
        $oaiSource = DB::table('prc_source_targets')->where('provider_key', 'openai')->sole();
        $pxmTables = PackageSchema::tables();
        $routeId = new Uuid(DB::table($pxmTables['routes'])->soleValue('id'));
        $profileId = new Uuid(DB::table($pxmTables['route_profiles'])->soleValue('id'));
        $pxmTenant = TenantKey::system();
        $pxmOrigin = CanonicalOrigin::fromUrl($geminiOrigin->value());
        $pxmActor = static fn (): CatalogMutationActor => new CatalogMutationActor(new ActorRef('worker', 'fixture-provider'), 'openai fallback', 0, Uuid::random()->value);
        app(CatalogCommands::class)->upsertTarget(new UpsertTargetCommand(
            new Uuid($oaiSource->id),
            $pxmTenant,
            'fixture-provider-openai',
            $pxmOrigin,
            'default',
            $pxmActor(),
            [
                new BudgetConstraint($pxmOrigin->budgetScopeKey(), 100_000, 10, 10, true),
                new BudgetConstraint($pxmOrigin->routeScopeKey($routeId), 100_000, 10, 10, true),
            ],
        ));
        DB::table((new TargetLink)->getTable())->insert([
            'source_target_id' => $oaiSource->id,
            'tenant_key' => TenantKey::SYSTEM,
            'target_id' => $oaiSource->id,
            'source_revision' => $oaiSource->policy_version,
        ]);
        app(BindingCommands::class)->bindPolicy(new BindSubjectPolicyCommand(
            new SubjectRef($pxmTenant, 'provider', 'openai'),
            $profileId,
            'fixture-provider',
            $pxmActor(),
            panelKey: 'agelto.provider',
            slotKey: 'llm',
        ));
        foreach (['route_health', 'route_target_health', 'profile_health', 'target_health'] as $healthTable) {
            DB::table($pxmTables[$healthTable])->where('tenant_key', $pxmTenant->value)->update(
                $healthTable === 'target_health' ? ['state' => 'closed', 'availability' => 'available'] : ['state' => 'closed']);
        }
        app(PolicyResolutionCache::class)->invalidateGlobal();
        app()->instance(DestinationResolver::class, new DestinationPolicy(
            new DnsResolver(app(ConnectionScope::class), static fn (): array => ['127.0.0.1']),
            [$gemTargetId => [$pxmOrigin->host => ['127.0.0.1']], $oaiSource->id => [$pxmOrigin->host => ['127.0.0.1']]],
            [$pxmOrigin->port],
        ));
        app(AnalysisProviderConnections::class)->registerUrlPolicy($geminiOrigin->value(), $wire->policy());

        // Capture Telegram alerts without colliding with ProxymaProviderFixtures' pxm_* reset
        $recordedAlerts = [];
        app()->instance(LlmAlertNotifier::class, new class($recordedAlerts) implements LlmAlertNotifier
        {
            /** @param array<int, array<string, mixed>> $recorded */
            public function __construct(private array &$recorded) {}

            public function notifyAllRoutesExhausted(array $accountSummaries, int $pendingDocuments, ?CarbonImmutable $nextRetryAt): void
            {
                $this->recorded[] = ['type' => 'exhausted'];
            }

            public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void
            {
                $this->recorded[] = ['type' => 'recovered'];
            }

            public function notifyBillingGroupPaused(string $billingGroupId, array $affectedLabels, string $reason): void
            {
                $this->recorded[] = ['type' => '402_paused', 'group' => $billingGroupId, 'labels' => $affectedLabels, 'reason' => $reason];
            }

            public function notifyBillingGroupRecovered(string $billingGroupId, array $recoveredLabels, string $topUpUsd, string $actor): void {}

            public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void {}

            public function notifyBillingDriftWarning(string $accountId, string $accountLabel, string $driftPct, string $ledgerUsd, string $providerUsd): void {}

            public function notifyLowBalance(string $accountId, string $accountLabel, string $remainingUsd, bool $critical): void {}

            public function notifyTopUpRecorded(string $accountLabel, string $topUpUsd, string $actor, string $currentStatus): void {}
        });
        app()->forgetInstance(SmartTargetResolver::class);
        app()->forgetInstance(SmartAnalysisTargetSelector::class);
        app()->forgetInstance(AnalysisFeeder::class);
        app()->forgetInstance(AnalysisGeneration::class);
        app()->forgetInstance(ScreeningHandler::class);

        // Gemini returns HTTP 402 Prepay Exhausted; OpenAI fallback returns valid screening JSON!
        $wire->respond(
            '/v1/models/gemini-4-hydrogen:generateContent',
            '{"error":{"code":402,"status":"PAYMENT_REQUIRED","message":"Prepay credit balance exhausted"}}',
            status: 402,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );
        $wire->respond(
            '/v1/responses',
            json_encode([
                'id' => 'resp_fallback_1',
                'status' => 'completed',
                'model' => 'gpt-6-luna',
                'output' => [[
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [['type' => 'output_text', 'text' => ScreeningRuntimeFixtures::raw()]],
                ]],
                'usage' => ['input_tokens' => 120, 'output_tokens' => 45, 'total_tokens' => 165],
            ], JSON_THROW_ON_ERROR),
            status: 200,
            headers: ['Content-Type' => 'application/json'],
            method: 'POST',
        );

        expect(app(AnalysisTargetSelector::class))->toBeInstanceOf(SmartAnalysisTargetSelector::class);

        expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);

        $work = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
        $runId = DB::table('prc_analysis_runs')->soleValue('id');
        $run = app(AnalysisRepository::class)->getRun(new ProcessUuid($runId));
        expect($run->recipe->llm->account)->toBe('gem-live-a');

        // Tick 1: commits source manifest
        $lease1 = FinalizeFixtures::running($work);
        $input = new ScreeningInput($run->documentVersionId, $run->representationHash, $run->recipe->hash);
        $out1 = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease1));
        app(WorkFinalizer::class)->finish($lease1, $out1);

        // Tick 2: executes live HTTP POST to Gemini -> receives 402 -> pauses group AND persists live fallback onto oai-live-fallback (NEVER policy_review!)
        $lease2 = FinalizeFixtures::running($work);
        $out2 = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease2));
        expect($out2)->toBeInstanceOf(StageDeferred::class)
            ->and($out2->reason->value)->toBe('target_cooldown');
        app(WorkFinalizer::class)->finish($lease2, $out2);

        expect($gemA->account->fresh()->status)->toBe('balance_exhausted')
            ->and($gemB->account->fresh()->status)->toBe('balance_exhausted')
            ->and($gemA->account->fresh()->status_reason)->toBe('gemini_prepay_402')
            ->and($recordedAlerts)->toContain(['type' => '402_paused', 'group' => 'live-prepay-grp', 'labels' => ['gem-live-a', 'gem-live-b'], 'reason' => 'HTTP 402 (gemini_prepay_402)']);

        // Tick 3: SAME work item wakes up after cooldown and succeeds on oai-live-fallback!
        DB::table('pxm_budgets')->update(['tat' => DB::raw('clock_timestamp()'), 'send_tat' => DB::raw('clock_timestamp()')]);
        $lease3 = FinalizeFixtures::rerun($work);
        $out3 = app(ScreeningHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease3));
        expect($out3)->toBeInstanceOf(StagePartial::class)
            ->and($out3->checkpoint->blocked)->toBeNull()
            ->and($out3->checkpoint->result?->document_type->value)->toBe('estimate');
        app(WorkFinalizer::class)->finish($lease3, $out3);

        // Next prepared document automatically admits onto oai-live-fallback (skipping paused live-prepay-grp)!
        $document2 = DocumentStorageFixtures::document();
        $domain2 = DocumentStorageFixtures::domain();
        $version2 = DocumentStorageFixtures::observe(new DocumentHead($document2->id, 1, null), DocumentStorageFixtures::upload('second PDF bytes', $domain2));
        $text2 = "[page:1]\nСмета второй документ\n";
        $upload2 = DocumentStorageFixtures::upload($text2, $domain2);
        $coverage2 = new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], [], [new PreparePage(1, PageTextStatus::NativeText)], 'complete');
        app(ProcessTransaction::class)->run(function () use ($domain2, $version2, $upload2, $preparedRun, $coverage2): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain2]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $version2->head,
                $upload2,
                $preparedRun->recipe->preparationHash,
                RepresentationKind::Text,
                'complete',
                'fixture/2',
                'text/plain',
                $coverage2,
            );
        });

        expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
        $secondRun = app(AnalysisRepository::class)->getRun(
            new ProcessUuid(DB::table('prc_analysis_runs')->where('id', '<>', $runId)->soleValue('id')),
        );
        expect($secondRun->recipe->llm->account)->toBe('oai-live-fallback')
            ->and($secondRun->recipe->llm->model)->toBe('gpt-6-luna');
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('PipelineAlert::notifyResolved сохраняет active маркер при сбое Telegram, досылает при ретрае и дедуплицирует конкурентные отправки', function (): void {
    $wire = setupTelegramWire();

    try {
        $key = 'test_durable_resolved_alert';
        Cache::forget("pipeline_alert:{$key}");
        Cache::forget("pipeline_alert_active:{$key}");
        Cache::forget("pipeline_alert_resolving:{$key}");

        // 1. Incident alert succeeds -> active marker set
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', status: 200, method: 'POST', recordBody: true);
        $alert = new PipelineAlert;
        expect($alert->notifyIncident($key, 'Test Incident', 'Something broke'))->toBeTrue()
            ->and(Cache::has("pipeline_alert_active:{$key}"))->toBeTrue();

        // 2. First notifyResolved fails (HTTP 500) -> active marker MUST remain so retry succeeds!
        $wire->respond('/bottest-token/sendMessage', '{"ok":false}', status: 500, method: 'POST', recordBody: true);
        expect($alert->notifyResolved($key, 'Test Incident Resolved', 'Recovered'))->toBeFalse()
            ->and(Cache::has("pipeline_alert_active:{$key}"))->toBeTrue();

        // 3. Retry succeeds (HTTP 200) -> active marker cleared & [RESOLVED] delivered!
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', status: 200, method: 'POST', recordBody: true);
        expect($alert->notifyResolved($key, 'Test Incident Resolved', 'Recovered'))->toBeTrue()
            ->and(Cache::has("pipeline_alert_active:{$key}"))->toBeFalse();

        // 4. Subsequent non-forced call is a no-op; concurrent lock also blocks duplicate sends
        expect($alert->notifyResolved($key, 'Test Incident Resolved', 'Recovered'))->toBeFalse();
        Cache::put("pipeline_alert_active:{$key}", true, now()->addHour());
        Cache::put("pipeline_alert_resolving:{$key}", true, now()->addSeconds(30));
        expect($alert->notifyResolved($key, 'Test Incident Resolved', 'Recovered'))->toBeFalse();
        Cache::forget("pipeline_alert_resolving:{$key}");
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('LlmRoutingPolicyRepository сортирует page-range specificity раньше numeric priority', function (): void {
    (new LlmCatalogSeeder)->run();

    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();

    DB::table('llm_routing_policies')->delete();

    // Unbounded policy with priority=0
    LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'high',
        'priority' => 0,
        'model_id' => $sol->id,
        'input_mode' => 'windowed_structured',
        'is_active' => true,
    ]);

    // Bounded page-range policy (10..50) with worse numeric priority=10 -> MUST rank FIRST!
    LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'high',
        'priority' => 10,
        'model_id' => $neon->id,
        'input_mode' => 'whole_pdf_interactions',
        'criteria' => ['min_pages' => 10, 'max_pages' => 50],
        'is_active' => true,
    ]);

    $candidates = app(LlmRoutingPolicyRepository::class)->candidatesFor('estimate', 'extraction', 'high', 25);
    expect($candidates)->toHaveCount(2)
        ->and($candidates[0]->model_id)->toBe($neon->id)
        ->and($candidates[1]->model_id)->toBe($sol->id);
});

test('Cumulative max_cost_per_document_usd отклоняет второй вызов на тот же документ даже если каждый вызов по отдельности в пределах лимита', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $budgetSettings = app(BudgetAndLimitsSettings::class);
    $budgetSettings->max_cost_per_document_usd = '2.50';
    $budgetSettings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    $openai = Provider::query()->where('code', 'openai')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('oai-doc-cap', 'USD', 5, null, 'test', 'Cumulative document cap test');
    $period = $finance->openPeriod('oai-doc-cap', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    $account = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-doc-cap',
        'budget_account_id' => 'oai-doc-cap',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 20_000_000,
    ]);

    $requests = app(RequestRepository::class);
    $ctx = new PinnedLlmContext('openai', 'oai-doc-cap', 'v1', 'gpt-6-luna', 'responses', ['max_output_tokens' => 150_000], ['effort' => 'low'], $account->id);
    $pricing150 = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog:doccap',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 0,
        outputMaxTokens: 150_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 0,
        outputPerMillion: 10_000_000, // $1.50 per call
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:doccap',
        validUntil: '2099-01-01T00:00:00Z',
    );

    $documentVersionId = 900_001;
    $plan1 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:dc1'), hash('sha256', 'i:dc1'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $ctx,
        $pricing150,
        'dc:1',
        spendScopeKey: 'doc_ver:'.$documentVersionId,
    );
    DB::transaction(static fn () => $requests->authorize($plan1, (string) Str::uuid7(), 1, $period));

    $plan2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:dc2'), hash('sha256', 'i:dc2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $ctx,
        $pricing150,
        'dc:2',
        spendScopeKey: 'doc_ver:'.$documentVersionId,
    );
    expect(fn () => DB::transaction(static fn () => $requests->authorize($plan2, (string) Str::uuid7(), 1, $period)))
        ->toThrow(OperationDenied::class, 'max_cost_per_document_exceeded');
});

test('Точная идентичность catalogAccountId и ревалидация 402/hold в authorize() и claimFinancialLocked()', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('shared-budget-acct', 'USD', 5, null, 'test', 'Shared budget account');
    $period = $finance->openPeriod('shared-budget-acct', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    // Sibling A: subscription_quota (listed first by ID if arbitrary!) sharing budget_account_id
    $subSibling = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'shared-sub-sibling',
        'budget_account_id' => 'shared-budget-acct',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription',
        'credit_deposited_micros' => null,
    ]);
    // Sibling B: metered_api with tight $1.00 daily budget sharing the same budget_account_id
    $meteredSibling = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'shared-metered-sibling',
        'budget_account_id' => 'shared-budget-acct',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 10_000_000,
        'daily_budget_micros' => 1_000_000,
    ]);

    $requests = app(RequestRepository::class);
    $pricing100 = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog:shared',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 0,
        outputMaxTokens: 100_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 0,
        outputPerMillion: 10_000_000, // $1.00
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:shared',
        validUntil: '2099-01-01T00:00:00Z',
    );

    // 1. Pinned context pointing to $meteredSibling->id reserves ONLY on meteredSibling (not subscription sibling!)
    $meteredCtx = new PinnedLlmContext('openai', 'shared-budget-acct', 'v1', 'gpt-6-luna', 'responses', ['max_output_tokens' => 100_000], ['effort' => 'low'], $meteredSibling->id);
    $plan1 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:sh1'), hash('sha256', 'i:sh1'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $meteredCtx,
        $pricing100,
        'sh:1',
    );
    $op1 = DB::transaction(static fn () => $requests->authorize($plan1, (string) Str::uuid7(), 1, $period));
    expect($meteredSibling->fresh()->ledger_reserved_micros)->toBe(1_000_000)
        ->and($subSibling->fresh()->ledger_reserved_micros)->toBe(0);

    // Second $1.00 call on meteredSibling MUST be blocked ($1 daily limit reached — subscription sibling NEVER lets metered skip cap checks!)
    $plan2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:sh2'), hash('sha256', 'i:sh2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $meteredCtx,
        $pricing100,
        'sh:2',
    );
    expect(fn () => DB::transaction(static fn () => $requests->authorize($plan2, (string) Str::uuid7(), 1, $period)))
        ->toThrow(OperationDenied::class, 'provider_budget');

    // 2. Raise daily budget to authorize an unclaimed send, commit a 402 hold BEFORE claimFinancialLocked() -> unclaimed send is blocked, while already-claimed calls can still recover receipts!
    $meteredSibling->update(['daily_budget_micros' => 10_000_000]);
    $plan3 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:sh3'), hash('sha256', 'i:sh3'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $meteredCtx,
        $pricing100,
        'sh:3',
    );
    $op3 = DB::transaction(static fn () => $requests->authorize($plan3, (string) Str::uuid7(), 1, $period));

    // Also claim op1 BEFORE the 402 hold so we prove already-claimed calls can still settle receipts!
    DB::transaction(static function () use ($requests, $op1): void {
        $requests->claimFinancialLocked($op1);
    });

    // Now commit 402 balance_exhausted on meteredSibling!
    app(LlmAccountRepository::class)->markAccountBalanceExhausted($meteredSibling->id, 'insufficient_quota');

    // Unclaimed op3 MUST be stopped in claimFinancialLocked()!
    expect(fn () => DB::transaction(static function () use ($requests, $op3): void {
        $requests->claimFinancialLocked($op3);
    }))->toThrow(OperationDenied::class, 'account_balance_exhausted');

    // Already-sent/claimed op1 MUST still recover & settle receipt without hold interference!
    DB::transaction(static function () use ($requests, $op1, $finance): void {
        $lockedAccount = null;
        $locked = $requests->lock($requests->get($op1->physicalCallId), $lockedAccount);
        $finance->settleLocked($locked, '1.00000000', hash('sha256', 'recover-op1'));
    });
    expect($meteredSibling->fresh()->ledger_spent_micros)->toBe(1_000_000);
});

test('AccountSpendWindowReader фильтрует снапшоты по суточному окну и прибавляет unsent резервы сверх снапшота', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('oai-snap-unsent', 'USD', 5, null, 'test', 'Snapshot + unsent test');
    $period = $finance->openPeriod('oai-snap-unsent', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    $account = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-snap-unsent',
        'budget_account_id' => 'oai-snap-unsent',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 20_000_000,
        'daily_budget_micros' => 10_000_000, // $10.00 daily cap
    ]);

    // Авторизация резервов читает часы PostgreSQL. Отсчёт суточного лимита должен совпасть.
    $now = CarbonImmutable::parse((string) DB::scalar('SELECT clock_timestamp()::text'))->utc();
    CarbonImmutable::setTestNow($now);
    try {
        $spendReader = app(AccountSpendWindowReader::class);

        // Yesterday's snapshot ($50) MUST be ignored!
        $staleSnapshot = LlmAccountQuotaSnapshot::query()->create([
            'account_id' => $account->id,
            'quota_group' => 'openai',
            'daily_budget_used_micros' => 50_000_000,
            'daily_budget_limit_micros' => 100_000_000,
            'probed_at' => $now->subDay(),
            'synced_at' => $now->subDay(),
        ]);
        expect($spendReader->accountDailySpentMicros($account->fresh(), $now))->toBe('0');

        // Today's snapshot at $9.00 (same primary key (account_id, quota_group) updated to today)
        $staleSnapshot->update([
            'daily_budget_used_micros' => 9_000_000,
            'daily_budget_limit_micros' => 10_000_000,
            'probed_at' => $now->subMinutes(5)->max($now->startOfDay()),
            'synced_at' => $now->subMinutes(5)->max($now->startOfDay()),
        ]);

        // Authorize $1.00 unsent reservation (sent_at IS NULL, send_claimed_at IS NULL) -> $9 + $1 = $10!
        $requests = app(RequestRepository::class);
        $ctx = new PinnedLlmContext('openai', 'oai-snap-unsent', 'v1', 'gpt-6-luna', 'responses', ['max_output_tokens' => 100_000], ['effort' => 'low'], $account->id);
        $pricing100 = new PricingSnapshot('USD', 'catalog:snap', OperationPurpose::Generate, 0, 100_000, 0, true, 0, 10_000_000, 0, 0, 0, 0, 0, 'catalog:snap', '2099-01-01T00:00:00Z');
        DB::transaction(static fn () => $requests->authorize(
            new ProviderOperationPlan(new RequestIdentity(hash('sha256', 'r:sn1'), hash('sha256', 'i:sn1'), OperationPurpose::Generate, 0, (string) Str::uuid7()), $ctx, $pricing100, 'sn:1'),
            (string) Str::uuid7(),
            1,
            $period,
        ));

        expect($spendReader->accountDailySpentMicros($account->fresh(), $now))->toBe('10000000');

        // Second $1.00 reservation MUST be blocked against $10.00 daily cap!
        expect(fn () => DB::transaction(static fn () => $requests->authorize(
            new ProviderOperationPlan(new RequestIdentity(hash('sha256', 'r:sn2'), hash('sha256', 'i:sn2'), OperationPurpose::Generate, 0, (string) Str::uuid7()), $ctx, $pricing100, 'sn:2'),
            (string) Str::uuid7(),
            1,
            $period,
        )))->toThrow(OperationDenied::class, 'provider_budget');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('Пустой каталог в production НЕ обходит SmartTargetResolver и canonical coverage_manifest управляет admission 76p digital и 112p scanned', function (): void {
    [$preparedRun] = PageRuntimeFixtures::prepared();
    $connections = app(AnalysisProviderConnections::class);
    $profile = new RequestProfile('fixture.analysis', 1, 2, 3, 8000000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
    $connections->register(new AnalysisProviderConnection($preparedRun->recipe->llm, 'https://fixture.test', FinancialFixtures::pricing(), DB::table('llm_budget_periods')->soleValue('id'), $profile, 'fixture-secret'), preferred: true);

    // Empty catalog MUST throw llm_all_routes_exhausted (NOT fall back to DefaultEnvTargetSelector!)
    $prepared = app(AnalysisRepository::class)->preparedBacklog()[0];
    expect(fn () => app(AnalysisTargetSelector::class)->selectForDocument($prepared))
        ->toThrow(OperationDenied::class, 'llm_all_routes_exhausted');
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(0);

    // Now seed catalog targets with Gemini 4 + OpenAI priority=0
    (new LlmCatalogSeeder)->run();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();

    createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-manifest-test', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 10_000_000], ['priority' => 2]);
    createCatalogTarget($openai, $luna, 'direct_api', 'oai-manifest-test', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 10_000_000], ['priority' => 1]);
    DB::table('llm_routing_policies')->where('purpose', 'screening')->where('model_id', $luna->id)->update(['priority' => 0]);

    // Create 76-page digital & 112-page scanned documents using DocumentRepresentationRepository::storeLocked() (NULL page_count/token_estimate columns -> reads canonical coverage_manifest!)
    foreach ([[76, PageTextStatus::NativeText], [112, PageTextStatus::OcrText]] as [$pages, $status]) {
        $doc = DocumentStorageFixtures::document();
        $domain = DocumentStorageFixtures::domain();
        $version = DocumentStorageFixtures::observe(new DocumentHead($doc->id, 1, null), DocumentStorageFixtures::upload("pdf {$pages}", $domain));
        $upload = DocumentStorageFixtures::upload(str_repeat("[page]\nтекст сметы ", $pages), $domain);
        $coverage = new RepresentationCoverage(
            CoverageUnit::Page,
            $pages,
            [new DocumentRange(0, $pages)],
            [],
            array_map(static fn (int $p): PreparePage => new PreparePage($p, $status), range(1, $pages)),
            'complete',
        );
        app(ProcessTransaction::class)->run(function () use ($domain, $version, $upload, $preparedRun, $coverage): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $version->head,
                $upload,
                $preparedRun->recipe->preparationHash,
                RepresentationKind::Text,
                'complete',
                'fixture/manifest',
                'text/plain',
                $coverage,
            );
        });
    }

    // Reconcile all 3 documents (1 original 4p digital -> OpenAI; 76p digital & 112p scanned -> Gemini 4!)
    expect(app(AnalysisFeeder::class)->reconcile())->toBe(3);

    $runs = DB::table('prc_analysis_runs')->orderBy('document_version_id')->pluck('id');
    expect($runs)->toHaveCount(3);
    // Original 4p document picks priority=0 OpenAI, while BOTH 76p digital AND 112p scanned select Gemini 4!
    expect(app(AnalysisRepository::class)->getRun(new ProcessUuid($runs[0]))->recipe->llm->model)->toBe('gpt-6-luna')
        ->and(app(AnalysisRepository::class)->getRun(new ProcessUuid($runs[1]))->recipe->llm->model)->toBe('gemini-4-hydrogen')
        ->and(app(AnalysisRepository::class)->getRun(new ProcessUuid($runs[2]))->recipe->llm->model)->toBe('gemini-4-hydrogen');
});

test('Large-PDF Gemini 4 действует при expectedPrefixReuses=1 и preferredMode=windowed_structured, отклоняет invalid effort/agenthub max_output_tokens, и резервирует thinking tokens', function (): void {
    (new LlmCatalogSeeder)->run();

    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
    $neon = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $sol = LlmModel::query()->where('model_key', 'gpt-6.2-sol')->sole();

    createCatalogTarget($gemini, $hydrogen, 'direct_api', 'gem-prec', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 10_000_000], ['priority' => 2]);
    $oaiPrec = createCatalogTarget($openai, $luna, 'direct_api', 'oai-prec', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 10_000_000], ['priority' => 1]);

    // 1. Both 76p digital and 112p scanned with expectedPrefixReuses=1 AND preferredMode='windowed_structured' MUST pick gemini-4-* first!
    $resolver = app(SmartTargetResolver::class);
    $res76 = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 76,
        isScanned: false,
        expectedPrefixReuses: 1,
        preferredMode: 'windowed_structured',
    ));
    $res112 = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 112,
        isScanned: true,
        expectedPrefixReuses: 1,
        preferredMode: 'windowed_structured',
    ));
    expect($res76)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($res76->model->model_key)->toBe('gemini-4-hydrogen')
        ->and($res112)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($res112->model->model_key)->toBe('gemini-4-hydrogen');

    // 2. Separately billed Gemini 4 thinkingMaxTokens (> 0) is reserved in BOTH SmartTargetResolver AND AnalysisProviderConnections
    config(['llm.credentials.gemini' => 'test-gemini-key']);
    $neon->update(['thinking_included_in_output' => false, 'thinking_price_per_million_micros' => 3_500_000]);
    createCatalogTarget($gemini, $neon, 'direct_api', 'gem-neon-think', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 10_000_000], ['priority' => 0]);
    $resThink = $resolver->resolve(new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::High,
        pageCount: 80,
        expectedPrefixReuses: 2,
    ));
    expect($resThink)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($resThink->pricing->thinkingIncludedInOutput)->toBeFalse()
        ->and($resThink->pricing->thinkingMaxTokens)->toBeGreaterThan(0);

    $pinnedThink = SmartTargetResolver::toPinnedContext($resThink);
    $connThink = app(AnalysisProviderConnections::class)->for($pinnedThink);
    expect($connThink->pricing->thinkingIncludedInOutput)->toBeFalse()
        ->and($connThink->pricing->thinkingMaxTokens)->toBeGreaterThan(0);

    // 3. Full OpenAI effort allowlist: reject effort='none' on dated gpt-6.2-sol-2026-06-01 & o3-mini, and 'minimal' on gpt-6-luna -> fallback to next valid candidate!
    expect(OpenAiResponsesClient::isAllowedEffort('gpt-6.2-sol-2026-06-01', 'none'))->toBeFalse()
        ->and(OpenAiResponsesClient::isAllowedEffort('o3-mini', 'none'))->toBeFalse()
        ->and(OpenAiResponsesClient::isAllowedEffort('gpt-6-luna', 'minimal'))->toBeFalse();

    DB::table('llm_routing_policies')->delete();
    $oaiSub = createCatalogTarget($openai, $sol, 'direct_api', 'oai-bad-effort', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 10_000_000], ['priority' => 0]);
    $oaiSub->update(['remote_model_id' => 'gpt-6.2-sol-2026-06-01']);
    $oaiGood = createCatalogTarget($openai, $luna, 'direct_api', 'oai-good-effort', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 10_000_000], ['priority' => 1]);
    LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 0, 'model_id' => $sol->id, 'input_mode' => 'windowed_structured', 'effort' => 'none', 'is_active' => true]);
    LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 1, 'model_id' => $luna->id, 'input_mode' => 'windowed_structured', 'effort' => 'low', 'is_active' => true]);

    $effortRes = $resolver->resolve(new TargetSelectionRequest(docType: 'estimate', purpose: TaskPurpose::Rows, tier: ComplexityTier::Medium, pageCount: 10));
    expect($effortRes)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($effortRes->model->model_key)->toBe('gpt-6-luna')
        ->and($effortRes->account->id)->not->toBe($oaiSub->account_id);

    // 4. AgentHubWireCodec rejects max_output_tokens when protocol cannot enforce it, and SmartTargetResolver falls back from un-enforceable agenthub policy!
    $oaiPrec->update(['locally_enabled' => false]);
    $oaiGood->update(['locally_enabled' => false]);
    $hubProvider = Provider::query()->where('code', 'agenthub')->first()
        ?? Provider::query()->create(['code' => 'agenthub', 'name' => 'AgentHub', 'driver' => 'agenthub', 'is_active' => true]);
    $hubTarget = createCatalogTarget($hubProvider, $luna, 'agent_hub', 'hub-maxout', 'subscription_quota', 'subscription', ['credit_deposited_micros' => null], ['priority' => 0]);
    $directTarget = createCatalogTarget($openai, $luna, 'direct_api', 'direct-maxout', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 10_000_000], ['priority' => 5]);
    DB::table('llm_routing_policies')->delete();
    LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 0, 'model_id' => $luna->id, 'preferred_execution_via' => 'agent_hub', 'input_mode' => 'windowed_structured', 'max_output_tokens' => 8192, 'effort' => 'low', 'is_active' => true]);
    LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'medium', 'priority' => 1, 'model_id' => $luna->id, 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'max_output_tokens' => 8192, 'effort' => 'low', 'is_active' => true]);

    $hubOrDirect = $resolver->resolve(new TargetSelectionRequest(docType: 'estimate', purpose: TaskPurpose::Rows, tier: ComplexityTier::Medium, pageCount: 10));
    expect($hubOrDirect)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($hubOrDirect->account->id)->toBe($directTarget->account_id);

    $badHubCtx = new PinnedLlmContext(
        'agenthub',
        'hub-maxout',
        'v1',
        'gpt-6-luna',
        'jobs',
        [
            'remote_account_id' => (string) Str::uuid7(),
            'failover_policy' => 'none',
            'max_output_tokens' => 4096,
        ],
        [],
        $hubTarget->account_id,
    );
    $codecPlan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:hub'), hash('sha256', 'i:hub'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $badHubCtx,
        $hubOrDirect->pricing,
        'hub:1',
        generation: new ProviderGenerationInput(new PromptSnapshot('sys', 1), 'usr', (new ProviderSchemaCompiler)->compile(new CanonicalSchema(['type' => 'object', 'additionalProperties' => false, 'properties' => ['a' => ['type' => 'string']], 'required' => ['a']])), purpose: TaskPurpose::Rows),
    );
    expect(fn () => (new AgentHubWireCodec)->compileGeneration($codecPlan, 'https://hub.example'))
        ->toThrow(OperationDenied::class, 'agenthub_max_output_tokens_unsupported');

    // 5. LlmRoutingPolicyRepository mixed purposes: bounded exact doc+tier 'extraction' beats unbounded 'any'+'any' 'rows'!
    DB::table('llm_routing_policies')->delete();
    LlmRoutingPolicy::query()->create(['scope_key' => 'any', 'purpose' => 'rows', 'complexity_tier' => 'any', 'priority' => 0, 'model_id' => $sol->id, 'input_mode' => 'windowed_structured', 'is_active' => true]);
    LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 20, 'model_id' => $luna->id, 'input_mode' => 'windowed_structured', 'criteria' => ['min_pages' => 5, 'max_pages' => 50], 'is_active' => true]);

    $mixed = app(LlmRoutingPolicyRepository::class)->candidatesFor('estimate', 'rows', 'high', 25);
    expect($mixed)->toHaveCount(2)
        ->and($mixed[0]->model_id)->toBe($luna->id)
        ->and($mixed[1]->model_id)->toBe($sol->id);
});

test('AnalysisProviderConnections сохраняет priority_multiplier и regionalMultiplier, а AnalysisGeneration учитывает схему в input bound', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
    $luna->update([
        'context_window_tokens' => 200_000,
        'max_output_tokens' => 100_000,
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'USD',
            'input_per_1m' => 1_000_000,
            'output_per_1m' => 10_000_000,
            'priority_multiplier' => '2.0',
        ],
    ]);
    $budgetSettings = app(BudgetAndLimitsSettings::class);
    $budgetSettings->openai_data_residency_multiplier = '1.1';
    $budgetSettings->save();
    app()->forgetInstance(BudgetAndLimitsSettings::class);

    config(['llm.credentials.openai' => 'test-openai-key']);
    $account = createCatalogTarget($openai, $luna, 'direct_api', 'oai-priority-test', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 50_000_000])->account;
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('oai-priority-test', 'USD', 5, null, 'test', 'Priority multiplier test');
    $finance->openPeriod('oai-priority-test', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    $ctx = new PinnedLlmContext('openai', 'oai-priority-test', 'v1', 'gpt-6-luna', 'responses', ['max_output_tokens' => 100_000, 'service_tier' => 'priority'], ['effort' => 'low'], $account->id);
    $conn = app(AnalysisProviderConnections::class)->for($ctx);
    expect($conn->pricing->serviceTier)->toBe('priority')
        ->and($conn->pricing->tierMultiplier)->toBe('2.0')
        ->and($conn->pricing->regionalMultiplier)->toBe('1.1');

    // Reserve 200k input * $1/M + 100k output * $10/M = $1.20 base * 2.0 priority * 1.1 regional = $2.64
    expect($conn->pricing->upperBound)->toBe('2.64000000');

    // Also test AnalysisGeneration::tightenCatalogPricing includes compiled structured-output schema + framing bytes!
    $props = [];
    $reqFields = [];
    for ($i = 0; $i < 80; $i++) {
        $field = "field_number_{$i}";
        $props[$field] = ['type' => 'string', 'description' => str_repeat('D', 50)];
        $reqFields[] = $field;
    }
    $largeSchema = new CanonicalSchema(['type' => 'object', 'additionalProperties' => false, 'properties' => $props, 'required' => $reqFields]);
    $generation = new ProviderGenerationInput(new PromptSnapshot('sys', 1), 'usr', (new ProviderSchemaCompiler)->compile($largeSchema), purpose: TaskPurpose::Rows);
    $strictBytes = strlen(CanonicalJson::encode((new OpenAiStrictSchemaCompiler)->strictify($generation->schema->definition)));

    $gen = app(AnalysisGeneration::class);
    $tighter = (new ReflectionMethod($gen, 'tightenCatalogPricing'))->invoke($gen, $conn->pricing, 'sys', 'usr', $generation, 'openai');
    expect($tighter->inputMaxTokens)->toBe(min($conn->pricing->inputMaxTokens, max(4096, 3 + 3 + $strictBytes + 512)))
        ->and($tighter->inputMaxTokens)->toBeGreaterThan(4096);
});

test('Изоляция pause_scope при top-up, сохранность spend_limit_exceeded, и live FAILED_PRECONDITION / context_length_exceeded + AgentHub submit 402 + durable Telegram retry', function (): void {
    (new LlmCatalogSeeder)->run();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $hydrogen = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();

    // 1. Pause scope isolation: group hold on A+C NEVER clears unrelated single_account hold on B!
    $a = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'iso-a', 'metered_api', 'paid_prepay', ['billing_group_id' => 'iso-grp', 'credit_deposited_micros' => 1_000_000])->account;
    $b = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'iso-b', 'metered_api', 'paid_prepay', ['billing_group_id' => 'iso-grp', 'credit_deposited_micros' => 1_000_000])->account;
    $c = createCatalogTarget($gemini, $hydrogen, 'direct_api', 'iso-c', 'metered_api', 'paid_prepay', ['billing_group_id' => 'iso-grp', 'credit_deposited_micros' => 1_000_000])->account;

    $repo = app(LlmAccountRepository::class);
    $repo->markAccountBalanceExhausted($b->id, 'single_402'); // B paused under single_account scope
    $repo->markBillingGroupBalanceExhausted($a->id, 'gemini_prepay_402', 'iso-grp'); // Group 402 pauses A+C under billing_group scope
    app(RecordAccountTopUpAction::class)->executeUsd($a->id, '10.00', 'ops@agelto.test', 'Group topup');
    expect($a->fresh()->status)->toBe('active')
        ->and($c->fresh()->status)->toBe('active')
        ->and($b->fresh()->status)->toBe('balance_exhausted'); // B's single_account hold MUST stay intact!

    // 2. Live OpenAI 400 context_length_exceeded splits ExtractionHandler range [0, 4) -> [0, 2), [2, 4)!
    PermitFixtures::clean();
    config(['llm.credentials.openai' => 'test-openai-key', 'llm.credentials.gemini' => 'test-gemini-key']);
    $wire = new WireFixture;
    try {
        [$work, $lease, $window, $period] = ExtractionRuntimeFixtures::work(
            coverage: new RepresentationCoverage(CoverageUnit::Page, 4, [new DocumentRange(0, 4)], [], array_map(static fn (int $p): PreparePage => new PreparePage($p, PageTextStatus::NativeText), range(1, 4)), 'complete'),
            sealPlan: true,
        );
        (new LlmCatalogSeeder)->run();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $openai->update(['base_url' => $wire->url('/')->origin->value(), 'connection_config' => ['api_version' => 'v1', 'wire_protocol' => 'responses']]);
        new PermitFixtures($wire);
        $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();
        $oaiTarget = createCatalogTarget($openai, $luna, 'direct_api', 'oai-split-live', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 20_000_000]);
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('oai-split-live', 'USD', 5, null, 'test', 'split test');
        $oaiPeriod = $finance->openPeriod('oai-split-live', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        // Re-point run's llm to oai-split-live via failoverState on this workId
        $splitPolicy = new LlmRoutingPolicy(['purpose' => 'extraction', 'complexity_tier' => 'medium', 'input_mode' => 'windowed_structured', 'max_output_tokens' => 4096]);
        $splitCtx = SmartTargetResolver::toPinnedContext(new ResolvedExecutionTarget($oaiTarget->account, $luna, $oaiTarget, $splitPolicy, FinancialFixtures::pricing(), 'windowed_structured', 'none', 'low', 1.0));
        app(AnalysisRequestRepository::class)->persistFailoverState($work, $splitCtx, 0, []);

        $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('openai'), [new SourceTargetDefinition('provider:openai:generate', 'provider', $wire->url('/')->origin, [$profile], new OriginBudgetPolicy(600, 1, 2))]));
        ProxymaProviderFixtures::installTarget(DB::table('prc_source_targets')->where('provider_key', 'openai')->sole()->id, $wire->url('/')->origin->value(), providerCode: 'openai');
        app(AnalysisProviderConnections::class)->registerUrlPolicy($wire->url('/')->origin->value(), $wire->policy());

        $wire->respond('/v1/responses', '{"error":{"code":"context_length_exceeded","message":"Input too long"}}', status: 400, headers: ['Content-Type' => 'application/json'], method: 'POST');
        $input = new ExtractionWindowInput($window->run->id, $window->windowKey, $window->run->recipe->hash);
        $splitOut = app(ExtractionHandler::class)->execute($input, app(ExecutionContextFactory::class)->open($lease));
        expect($splitOut)->toBeInstanceOf(StagePartial::class)
            ->and($splitOut->checkpoint)->toBeInstanceOf(ExtractionProgress::class)
            ->and($splitOut->checkpoint->checkpoint->pending)->toHaveCount(2)
            ->and($splitOut->checkpoint->checkpoint->splitCount)->toBe(1);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }

    // 2b. Live Gemini 400 FAILED_PRECONDITION propagates as StageDeferred(ProviderUnavailable), NOT policy_review!
    PermitFixtures::clean();
    app()->instance(StageRegistry::class, new StageRegistry);
    $wireGem = new WireFixture;
    try {
        [$preparedRun] = PageRuntimeFixtures::prepared();
        (new LlmCatalogSeeder)->run();
        $geminiProvider = Provider::query()->where('code', 'gemini')->sole();
        $geminiProvider->update(['base_url' => $wireGem->url('/')->origin->value(), 'connection_config' => ['api_version' => 'v1', 'wire_protocol' => 'generate_content']]);
        new PermitFixtures($wireGem);

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('gem-fileproc', 'USD', 5, null, 'test', 'file processing test');
        $finance->openPeriod('gem-fileproc', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
        $hydrogenModel = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->sole();
        createCatalogTarget($geminiProvider, $hydrogenModel, 'direct_api', 'gem-fileproc', 'metered_api', 'paid_prepay', ['credit_deposited_micros' => 10_000_000], ['priority' => 0]);
        DB::table('llm_routing_policies')->where('purpose', 'screening')->delete();
        LlmRoutingPolicy::query()->create(['scope_key' => 'any', 'purpose' => 'screening', 'complexity_tier' => 'triage', 'priority' => 0, 'model_id' => $hydrogenModel->id, 'preferred_execution_via' => 'direct_api', 'input_mode' => 'windowed_structured', 'max_output_tokens' => 4096, 'effort' => 'low', 'is_active' => true]);

        $profile = new RequestProfile('provider.analysis', 5, 180, 240, 8_000_000, null, 0, 1, 1, [], ResponseKind::Binary, null, 1);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(new ProviderKey('gemini'), [new SourceTargetDefinition('provider:gemini:generate', 'provider', $wireGem->url('/')->origin, [$profile], new OriginBudgetPolicy(600, 1, 2))]));
        ProxymaProviderFixtures::installTarget(DB::table('prc_source_targets')->where('provider_key', 'gemini')->sole()->id, $wireGem->url('/')->origin->value(), providerCode: 'gemini');
        app(AnalysisProviderConnections::class)->registerUrlPolicy($wireGem->url('/')->origin->value(), $wireGem->policy());

        $wireGem->respond('/v1/models/gemini-4-hydrogen:generateContent', '{"error":{"code":400,"status":"FAILED_PRECONDITION","message":"File is still processing"}}', status: 400, headers: ['Content-Type' => 'application/json'], method: 'POST');

        expect(app(AnalysisFeeder::class)->reconcile())->toBe(1);
        $w = new WorkId(new ProcessUuid(DB::table('prc_process_work')->where('stage', 'screening')->soleValue('id')));
        $r = app(AnalysisRepository::class)->getRun(new ProcessUuid(DB::table('prc_analysis_runs')->soleValue('id')));
        $inp = new ScreeningInput($r->documentVersionId, $r->representationHash, $r->recipe->hash);

        $l1 = FinalizeFixtures::running($w);
        app(WorkFinalizer::class)->finish($l1, app(ScreeningHandler::class)->execute($inp, app(ExecutionContextFactory::class)->open($l1)));

        $l2 = FinalizeFixtures::running($w);
        $fpOut = app(ScreeningHandler::class)->execute($inp, app(ExecutionContextFactory::class)->open($l2));
        expect($fpOut)->toBeInstanceOf(StageDeferred::class)
            ->and($fpOut->reason->value)->toBe('provider_unavailable');
    } finally {
        $wireGem->stop();
        PermitFixtures::clean();
    }

    // 3. Durable Telegram [RESOLVED] survives missing credentials & Cache::flush(), and retries via retryPendingResolved() / schedule!
    Cache::flush();
    DB::table('prc_settings')->whereIn('group', ['pipeline_alert_active', 'pipeline_alert_pending_resolved'])->delete();
    config(['services.telegram.bot_token' => '', 'services.telegram.chat_id' => '']);

    $alert = new PipelineAlert;
    expect($alert->notifyIncident('dur_res_key', 'Broken', 'Details'))->toBeFalse()
        ->and($alert->notifyResolved('dur_res_key', 'Fixed', 'Now ok'))->toBeFalse()
        ->and(DB::table('prc_settings')->where('group', 'pipeline_alert_pending_resolved')->count())->toBe(1);

    Cache::flush();

    $wire2 = setupTelegramWire();
    try {
        $wire2->respond('/bottest-token/sendMessage', '{"ok":true}', status: 200, method: 'POST', recordBody: true);
        expect($alert->retryPendingResolved())->toBe(1)
            ->and(DB::table('prc_settings')->where('group', 'pipeline_alert_pending_resolved')->count())->toBe(0)
            ->and(DB::table('prc_settings')->where('group', 'pipeline_alert_active')->count())->toBe(0);
    } finally {
        $wire2->stop();
        PermitFixtures::clean();
    }

    $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->description ?? $e->command ?? '')->all();
    expect(collect($events)->contains(fn (string $d): bool => str_contains($d, 'pipeline-alerts-retry-resolved')))->toBeTrue();
});

test('AgentHubAsyncGeneration::submit вызывает SmartTargetResolver::handleProviderFailure при submit-time HTTP 402 и сохраняет точный catalogAccountId и failover', function (): void {
    PermitFixtures::clean();
    config(['llm.credentials.openai' => 'test-openai-key']);
    $wire = new WireFixture;
    try {
        app()->instance(StageRegistry::class, new StageRegistry);
        (new LlmCatalogSeeder)->run();

        $hubProvider = Provider::query()->where('code', 'agenthub')->first()
            ?? Provider::query()->create(['code' => 'agenthub', 'name' => 'AgentHub', 'driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []]);
        $openai = Provider::query()->where('code', 'openai')->sole();
        $model = LlmModel::query()->where('model_key', 'fixture-model')->first()
            ?? LlmModel::query()->create([
                'model_key' => 'fixture-model',
                'vendor' => 'gemini',
                'display_name' => 'Модель стенда',
                'complexity_tier' => 'medium',
                'context_window_tokens' => 1_048_576,
                'max_output_tokens' => 65_536,
                'allowed_efforts' => ['low', 'high'],
                'default_effort' => 'high',
                'capabilities' => ['schema_mode' => 'native_file', 'normalized_files' => true, 'supports_attachments' => true],
                'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1_000_000, 'output_per_1m' => 8_000_000],
                'is_active' => true,
                'sort_order' => 100,
            ]);
        $luna = LlmModel::query()->where('model_key', 'gpt-6-luna')->sole();

        // Two AgentHub catalog accounts sharing same budget_account_id='agenthub-fixture':
        // Sibling 1 (decoy) vs Sibling 2 (pinned in catalogAccountId -> ONLY Sibling 2 must get paused on submit 402!)
        $decoyHub = createCatalogTarget($hubProvider, $model, 'agent_hub', 'hub-submit-decoy', 'subscription_quota', 'subscription_pro', ['budget_account_id' => 'agenthub-fixture', 'credit_deposited_micros' => null])->account;
        $selectedHub = createCatalogTarget($hubProvider, $model, 'agent_hub', 'hub-submit-exact', 'subscription_quota', 'subscription_pro', ['budget_account_id' => 'agenthub-fixture', 'credit_deposited_micros' => null])->account;

        $hubCtx = new PinnedLlmContext(
            'agenthub',
            'agenthub-fixture',
            'v1',
            'fixture-model',
            'jobs',
            [
                'connection_id' => 'default',
                'remote_account_id' => AgentHubFixtures::ACCOUNT,
                'failover_policy' => 'none',
                'billing_mode' => 'subscription_quota',
            ],
            [],
            $selectedHub->id,
        );
        $baseRecipe = AiFixtures::recipe($hubCtx);
        $recipe = (new AnalysisRecipeFactory)->make(
            $baseRecipe->preparationHash,
            $hubCtx,
            new CoverageStrategy(20, 1),
        );
        [, $lease, $window] = ExtractionRuntimeFixtures::work(recipe: $recipe, sealPlan: true);
        AgentHubFixtures::install($wire);
        $oaiFallback = createCatalogTarget($openai, $luna, 'direct_api', 'hub-submit-fallback', 'metered_api', 'paid_standard', ['credit_deposited_micros' => 20_000_000], ['priority' => 20])->account;

        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('agenthub-fixture', 'USD', 5, null, 'test', 'AgentHub submit 402 test');
        $finance->openPeriod('agenthub-fixture', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        app(AnalysisRequestRepository::class)->storeDocumentRoutingInputs($window->run->documentVersionId, new TargetSelectionRequest(docType: 'estimate', purpose: TaskPurpose::Rows, tier: ComplexityTier::High, pageCount: 30, expectedPrefixReuses: 1));

        DB::table('llm_routing_policies')->delete();
        LlmRoutingPolicy::query()->create(['scope_key' => 'estimate', 'purpose' => 'extraction', 'complexity_tier' => 'high', 'priority' => 5, 'model_id' => $luna->id, 'input_mode' => 'windowed_structured', 'criteria' => ['min_pages' => 10, 'max_pages' => 60], 'is_active' => true]);

        $taskSnapshot = $window->run->recipe->tasks->task(TaskPurpose::Rows);
        $plan = new ProviderOperationPlan(
            new RequestIdentity($window->run->recipe->hash->hex, $window->subrangeInputHash($window->range)->hex, OperationPurpose::Generate, 0, $window->run->id->value),
            $hubCtx,
            app(AnalysisProviderConnections::class)->for($hubCtx)->pricing,
            $lease->workId->value->value,
            generation: new ProviderGenerationInput($taskSnapshot->prompt, 'usr', (new ProviderSchemaCompiler)->compile($taskSnapshot->schema), purpose: TaskPurpose::Rows),
            spendScopeKey: 'doc_ver:'.$window->run->documentVersionId,
        );
        $wireReq = app(AgentHubWireCodec::class)->compileGeneration($plan, $wire->url('/')->origin->value());

        AgentHubFixtures::json($wire, '/v1/jobs', ['error' => ['code' => 'balance_exhausted', 'message' => 'Insufficient credit balance']], status: 402, method: 'POST');

        expect(fn () => app(AgentHubAsyncGeneration::class)->submit($window->run, app(ExecutionContextFactory::class)->open($lease), $wireReq))
            ->toThrow(OperationDenied::class, 'provider_failover_retry');

        expect($selectedHub->fresh()->status)->toBe('balance_exhausted')
            ->and($decoyHub->fresh()->status)->toBe('active');

        $failoverState = app(AnalysisRequestRepository::class)->failoverState($lease->workId);
        expect($failoverState)->not->toBeNull()
            ->and($failoverState['context']->catalogAccountId)->toBe($oaiFallback->id)
            ->and($failoverState['hop_count'])->toBe(1);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('resolveForCandidatePolicy разделяет производственные предикаты (purpose, scope, tier, page bounds) и ослабляет только is_active', function (): void {
    PermitFixtures::clean();
    (new LlmCatalogSeeder)->run();

    $provider = Provider::query()->where('code', 'gemini')->firstOrFail();
    $model = LlmModel::query()->where('model_key', 'gemini-4-hydrogen')->firstOrFail();
    $account = createCatalogTarget($provider, $model, 'direct_api', 'cand-policy-acc', 'metered_api', 'paid_standard', [
        'credit_deposited_micros' => 50_000_000,
    ])->account;

    DB::table('llm_routing_policies')->delete();

    $matchingInactive = LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => 1,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'windowed_structured',
        'criteria' => ['min_pages' => 5, 'max_pages' => 25],
        'is_active' => false,
    ]);
    $wrongPurpose = LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'screening',
        'complexity_tier' => 'medium',
        'priority' => 2,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'windowed_structured',
        'is_active' => false,
    ]);
    $wrongScope = LlmRoutingPolicy::query()->create([
        'scope_key' => 'tech_spec',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => 3,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'windowed_structured',
        'is_active' => false,
    ]);
    $wrongPages = LlmRoutingPolicy::query()->create([
        'scope_key' => 'estimate',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => 4,
        'model_id' => $model->id,
        'pinned_account_id' => $account->id,
        'input_mode' => 'windowed_structured',
        'criteria' => ['min_pages' => 30, 'max_pages' => 100],
        'is_active' => false,
    ]);

    $resolver = app(SmartTargetResolver::class);
    $request = new TargetSelectionRequest(
        docType: 'estimate',
        purpose: TaskPurpose::Rows,
        tier: ComplexityTier::Medium,
        pageCount: 10,
    );

    $ok = $resolver->resolveForCandidatePolicy($request, $matchingInactive);
    $rejPurpose = $resolver->resolveForCandidatePolicy($request, $wrongPurpose);
    $rejScope = $resolver->resolveForCandidatePolicy($request, $wrongScope);
    $rejPages = $resolver->resolveForCandidatePolicy($request, $wrongPages);

    expect($ok)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($ok->policy->id)->toBe($matchingInactive->id)
        ->and($rejPurpose)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($rejPurpose->diagnostics['rejections'][0]['reason'] ?? null)->toBe('policy_purpose_mismatch')
        ->and($rejScope)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($rejScope->diagnostics['rejections'][0]['reason'] ?? null)->toBe('policy_scope_key_mismatch')
        ->and($rejPages)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($rejPages->diagnostics['rejections'][0]['reason'] ?? null)->toBe('policy_page_range_mismatch');
});
