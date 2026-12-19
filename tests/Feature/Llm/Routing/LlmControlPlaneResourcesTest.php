<?php

declare(strict_types=1);

use App\Filament\Pages\PipelineSettingsPage;
use App\Guards\Admin\Roles\AnalystRole;
use App\Guards\Admin\Roles\OperatorRole;
use App\Models\User;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubConnection;
use App\Services\Procurement\Process\Execution\ProcessAuthoritySync;
use App\Settings\AlertingAndDiagnosticsSettings;
use App\Settings\BudgetAndLimitsSettings;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use App\Settings\LlmRoutingSettings;
use App\Settings\PipelineConcurrencySettings;
use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Filament\Resources\LlmAccounts\Pages\CreateLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\Pages\EditLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\Pages\ListLlmAccounts;
use ControLlm\Filament\Resources\LlmAccounts\Pages\ViewLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\RelationManagers\QuotaSnapshotsRelationManager;
use ControLlm\Filament\Resources\LlmModels\Pages\CreateLlmModel;
use ControLlm\Filament\Resources\LlmModels\Pages\EditLlmModel;
use ControLlm\Filament\Resources\LlmModels\Pages\ListLlmModels;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\CreateLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ProcessCore\FinancialFixtures;

use function Pest\Laravel\actingAs;

function actingAsOperator(): User
{
    $operator = User::factory()->create(['email' => 'operator-llm@agelto.test']);
    $operator->assignRole(OperatorRole::class);
    actingAs($operator);

    return $operator;
}

function seedControlPlaneModel(string $modelKey = 'gemini-4-neon', array $overrides = []): LlmModel
{
    return LlmModel::query()->create(array_replace([
        'model_key' => $modelKey,
        'vendor' => str_starts_with($modelKey, 'gemini-') ? 'gemini' : 'openai',
        'display_name' => 'Model '.$modelKey,
        'complexity_tier' => 'high',
        'context_window_tokens' => 1_048_576,
        'long_context_threshold_tokens' => null,
        'max_output_tokens' => 65_536,
        'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
        'default_effort' => 'medium',
        'capabilities' => [
            'wire_protocol' => 'generate_content',
            'native_json_schema' => true,
            'strict_json_schema' => true,
            'raw_pdf_vision' => true,
            'files_api' => true,
            'explicit_context_cache' => false,
            'implicit_context_cache' => true,
            'allows_free_tier_commercial' => false,
        ],
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'USD',
            'input_per_1m' => 2_500_000,
            'cached_input_per_1m' => 125_000,
            'output_per_1m' => 15_000_000,
            'thinking_per_1m' => 15_000_000,
            'thinking_included_in_output' => false,
            'long_context_input_multiplier' => '1.0',
            'long_context_output_multiplier' => '1.0',
        ],
        'is_active' => true,
        'sort_order' => 10,
    ], $overrides));
}

function seedControlPlaneProvider(string $code = 'gemini-prod'): Provider
{
    return Provider::query()->firstOrCreate(
        ['code' => $code],
        [
            'driver' => 'gemini',
            'transport_kind' => 'direct_api',
            'base_url' => 'https://generativelanguage.googleapis.com',
            'connection_config' => [],
            'is_active' => true,
        ],
    );
}

test('LlmModelResource создаёт и редактирует модели, блокирует gemini-4-argon/gpt-6.1-tera и отключает explicit_context_cache для Gemini 4', function (): void {
    actingAsOperator();

    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => 'gemini-4-argon',
            'display_name' => 'Banned Argon',
            'vendor' => 'gemini',
            'complexity_tier' => 'high',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'high'],
            'sort_order' => 10,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_000_000,
                'cached_input_per_1m' => 100_000,
                'output_per_1m' => 2_000_000,
                'thinking_per_1m' => 2_000_000,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
            ],
            'capabilities' => [
                'wire_protocol' => 'generate_content',
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['model_key']);

    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => 'gpt-6.1-tera',
            'display_name' => 'Typo Tera',
            'vendor' => 'openai',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 400_000,
            'max_output_tokens' => 32_768,
            'allowed_efforts' => ['none', 'low'],
            'sort_order' => 10,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_000_000,
                'cached_input_per_1m' => 100_000,
                'output_per_1m' => 2_000_000,
                'thinking_per_1m' => 2_000_000,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
            ],
            'capabilities' => [
                'wire_protocol' => 'responses',
            ],
        ])
        ->call('create')
        ->assertHasFormErrors(['model_key']);

    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => 'gemini-4-neon',
            'display_name' => 'Gemini 4 Neon',
            'vendor' => 'gemini',
            'complexity_tier' => 'high',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => ['low', 'medium', 'high', 'xhigh'],
            'default_effort' => 'medium',
            'sort_order' => 5,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 2_500_000,
                'cached_input_per_1m' => 125_000,
                'cache_write_30m_per_1m' => 0,
                'cache_write_12h_per_1m' => 0,
                'output_per_1m' => 15_000_000,
                'thinking_per_1m' => 15_000_000,
                'thinking_included_in_output' => false,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
                'cache_storage_per_1m_hour' => 0,
            ],
            'capabilities' => [
                'wire_protocol' => 'generate_content',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'files_api' => true,
                'explicit_context_cache' => true,
                'implicit_context_cache' => true,
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $model = LlmModel::query()->where('model_key', 'gemini-4-neon')->sole();
    expect($model->supportsCapability('explicit_context_cache'))->toBeFalse()
        ->and($model->supportsCapability('allows_free_tier_commercial'))->toBeFalse()
        ->and($model->thinkingIncludedInOutput())->toBeFalse();

    Livewire::test(ListLlmModels::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$model])
        ->assertSee('$2.50 · $15.00');

    Livewire::test(EditLlmModel::class, ['record' => $model->getRouteKey()])
        ->fillForm([
            'display_name' => 'Gemini 4 Neon Updated',
            'eol_date' => '2027-06-01',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($model->fresh()->display_name)->toBe('Gemini 4 Neon Updated')
        ->and($model->fresh()->eol_date?->toDateString())->toBe('2027-06-01');
});

test('LlmAccountResource отклоняет free_noncommercial, показывает QuotaSnapshots и выполняет RecordAccountTopUpAction', function (): void {
    $operator = actingAsOperator();
    $provider = seedControlPlaneProvider('gemini-prepay');

    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => 'Forbidden Free Account',
            'execution_via' => 'direct_api',
            'budget_account_id' => 'gemini-free-bad',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'free_noncommercial',
            'status' => 'active',
            'max_concurrency' => 2,
            'locally_enabled' => true,
            'is_available_remote' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['billing_tier']);

    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => 'Gemini Prepay Primary',
            'execution_via' => 'direct_api',
            'budget_account_id' => 'gemini-prepay-1',
            'billing_group_id' => 'billing-group-alpha',
            'credential_key' => 'gemini_prod',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_tier_1',
            'status' => 'balance_exhausted',
            'max_concurrency' => 4,
            'daily_budget_micros' => 20_000_000,
            'ten_min_spend_guard_micros' => 10_000_000,
            'locally_enabled' => true,
            'is_available_remote' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    /** @var LlmAccount $account */
    $account = LlmAccount::query()->where('budget_account_id', 'gemini-prepay-1')->sole();
    $account->update([
        'credit_deposited_micros' => 5_000_000,
        'ledger_spent_micros' => 5_000_000,
        'status_reason' => 'gemini_prepay_402',
        'balance_exhausted_at' => CarbonImmutable::now(),
    ]);

    /** @var LlmAccount $peer */
    $peer = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'label' => 'Gemini Prepay Peer',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'gemini-prepay-2',
        'billing_group_id' => 'billing-group-alpha',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_tier_1',
        'status' => 'balance_exhausted',
        'status_reason' => 'gemini_prepay_402',
        'balance_exhausted_at' => CarbonImmutable::now(),
        'max_concurrency' => 4,
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);

    LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'gemini-4-neon',
        'window_5h_used_fraction' => 0.42,
        'window_5h_state' => 'available',
        'window_5h_resets_at' => CarbonImmutable::now()->addHours(3),
        'window_7d_used_fraction' => 0.18,
        'window_7d_state' => 'available',
        'window_7d_resets_at' => CarbonImmutable::now()->addDays(4),
        'daily_budget_used_micros' => 2_500_000,
        'daily_budget_limit_micros' => 20_000_000,
        'probed_at' => CarbonImmutable::now(),
        'synced_at' => CarbonImmutable::now(),
    ]);
    LlmAccountQuotaSnapshot::query()->create([
        'account_id' => $account->id,
        'quota_group' => 'gemini-4-hydrogen',
        'window_5h_used_fraction' => 0.85,
        'window_5h_state' => 'warning',
        'window_7d_used_fraction' => 0.30,
        'window_7d_state' => 'available',
        'synced_at' => CarbonImmutable::now()->subMinute(),
    ]);

    Livewire::test(ListLlmAccounts::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$account, $peer])
        ->callTableAction('record_top_up', $account, [
            'amount_usd' => '25.50',
            'reason' => 'Invoice #INV-2026-42',
        ])
        ->assertHasNoTableActionErrors();

    $freshAccount = $account->fresh();
    $freshPeer = $peer->fresh();
    expect($freshAccount->credit_deposited_micros)->toBe(30_500_000)
        ->and($freshAccount->status)->toBe('active')
        ->and($freshAccount->balance_exhausted_at)->toBeNull()
        ->and($freshPeer->status)->toBe('active')
        ->and($freshPeer->balance_exhausted_at)->toBeNull();

    $actionRow = DB::table('llm_financial_actions')
        ->where('account_id', 'gemini-prepay-1')
        ->where('action', 'credit_top_up')
        ->sole();
    expect($actionRow->actor)->toBe('user:'.$operator->getAuthIdentifier())
        ->and($actionRow->reason)->toBe('Invoice #INV-2026-42')
        ->and(json_decode((string) $actionRow->details, true, flags: JSON_THROW_ON_ERROR)['amount_micros'])->toBe(25_500_000);

    Livewire::test(ViewLlmAccount::class, ['record' => $account->getRouteKey()])
        ->assertOk()
        ->assertSee('Gemini Prepay Primary')
        ->assertSee('$25.50')
        ->callAction('record_top_up', [
            'amount_usd' => '10.00',
            'reason' => 'Second top-up from View page',
        ])
        ->assertHasNoActionErrors();

    expect($account->fresh()->credit_deposited_micros)->toBe(40_500_000);

    Livewire::test(QuotaSnapshotsRelationManager::class, [
        'ownerRecord' => $account,
        'pageClass' => ViewLlmAccount::class,
    ])
        ->assertOk()
        ->assertSee('gemini-4-neon')
        ->assertSee('gemini-4-hydrogen')
        ->assertSee('42.0%');

    Livewire::test(EditLlmAccount::class, ['record' => $account->getRouteKey()])
        ->fillForm(['max_concurrency' => 8])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($account->fresh()->max_concurrency)->toBe(8);
});

test('LlmRoutingPolicyResource валидирует allowed_efforts модели, диапазон страниц и уникальность приоритета', function (): void {
    actingAsOperator();

    $luna = seedControlPlaneModel('gpt-6-luna', [
        'vendor' => 'openai',
        'complexity_tier' => 'triage',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
    ]);

    Livewire::test(CreateLlmRoutingPolicy::class)
        ->fillForm([
            'scope_key' => 'estimate',
            'purpose' => 'screening',
            'complexity_tier' => 'triage',
            'priority' => 0,
            'model_id' => $luna->id,
            'preferred_execution_via' => 'direct_api',
            'input_mode' => 'windowed_structured',
            'service_tier' => 'standard',
            'effort' => 'xhigh',
            'criteria.min_pages' => 10,
            'criteria.max_pages' => 5,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['effort', 'criteria.max_pages']);

    Livewire::test(CreateLlmRoutingPolicy::class)
        ->fillForm([
            'scope_key' => 'estimate',
            'purpose' => 'screening',
            'complexity_tier' => 'triage',
            'priority' => 0,
            'model_id' => $luna->id,
            'preferred_execution_via' => 'direct_api',
            'input_mode' => 'windowed_structured',
            'service_tier' => 'standard',
            'effort' => 'none',
            'criteria.min_pages' => 1,
            'criteria.max_pages' => 100,
            'max_output_tokens' => 4096,
            'max_cost_usd_micros' => 250_000,
            'criteria.requires_raw_pdf_vision' => false,
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $policy = LlmRoutingPolicy::query()->sole();
    expect($policy->effort)->toBe('none')
        ->and($policy->max_cost_usd_micros)->toBe(250_000);

    // Duplicate (scope_key, purpose, complexity_tier, priority) must fail validation cleanly.
    Livewire::test(CreateLlmRoutingPolicy::class)
        ->fillForm([
            'scope_key' => 'estimate',
            'purpose' => 'screening',
            'complexity_tier' => 'triage',
            'priority' => 0,
            'model_id' => $luna->id,
            'input_mode' => 'windowed_structured',
            'service_tier' => 'standard',
            'effort' => 'low',
            'is_active' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['priority']);

    Livewire::test(ListLlmRoutingPolicies::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$policy])
        ->assertSee('gpt-6-luna')
        ->assertSee('$0.25');

    Livewire::test(EditLlmRoutingPolicy::class, ['record' => $policy->getRouteKey()])
        ->fillForm([
            'effort' => 'low',
            'is_active' => false,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($policy->fresh()->effort)->toBe('low')
        ->and($policy->fresh()->is_active)->toBeFalse();
});

test('PipelineSettingsPage рендерит все 6 вкладок, синхронизирует prc_process_lanes вживую и блокирует превышение потолка Horizon', function (): void {
    actingAsOperator();
    app(ProcessAuthoritySync::class)->ensureBaseline();
    seedControlPlaneModel('gpt-6-luna', ['vendor' => 'openai', 'complexity_tier' => 'triage']);
    seedControlPlaneModel('gpt-6.1-terra', ['vendor' => 'openai', 'complexity_tier' => 'medium']);

    config()->set('horizon.defaults.supervisor-process-download.maxProcesses', 10);
    config()->set('horizon.defaults.supervisor-process-prepare.maxProcesses', 8);
    config()->set('horizon.defaults.supervisor-process-ai.maxProcesses', 24);
    config()->set('horizon.defaults.supervisor-process-publication.maxProcesses', 6);

    $beforeDownloadVersion = (int) DB::table('prc_process_lanes')->where('lane_key', 'download')->soleValue('policy_version');
    $beforeAnalysisVersion = (int) DB::table('prc_process_lanes')->where('lane_key', 'analysis')->soleValue('policy_version');

    // 1. Render all 6 tabs + live save concurrency settings + live prc_process_lanes sync.
    Livewire::test(PipelineSettingsPage::class)
        ->assertOk()
        ->assertSee('Пул и параллелизм')
        ->assertSee('Маршрутизация LLM')
        ->assertSee('Парсинг смет')
        ->assertSee('Скачивание и архивы')
        ->assertSee('Бюджет и лимиты')
        ->assertSee('Алерты и диагностика')
        ->assertSet('data.estimate_parsing.api_window_pages', 10)
        ->call('save')
        ->assertHasFormErrors(['estimate_parsing.api_window_pages'])
        ->fillForm([
            'estimate_parsing.api_window_pages' => 8,
            'pipeline_concurrency.auto_analysis_enabled' => false,
            'pipeline_concurrency.download_max_parallel' => 6,
            'pipeline_concurrency.prepare_max_parallel' => 5,
            'pipeline_concurrency.analysis_max_parallel_documents' => 14,
            'pipeline_concurrency.publication_max_parallel' => 4,
            'pipeline_concurrency.max_concurrent_windows_per_document' => 3,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(PipelineConcurrencySettings::class);
    $concurrency = app(PipelineConcurrencySettings::class);
    expect($concurrency->auto_analysis_enabled)->toBeFalse()
        ->and($concurrency->download_max_parallel)->toBe(6)
        ->and($concurrency->prepare_max_parallel)->toBe(5)
        ->and($concurrency->analysis_max_parallel_documents)->toBe(14)
        ->and($concurrency->publication_max_parallel)->toBe(4)
        ->and($concurrency->max_concurrent_windows_per_document)->toBe(3);

    $downloadLane = DB::table('prc_process_lanes')->where('lane_key', 'download')->sole();
    $analysisLane = DB::table('prc_process_lanes')->where('lane_key', 'analysis')->sole();
    $screeningLane = DB::table('prc_process_lanes')->where('lane_key', 'analysis.screening')->sole();
    $extractionLane = DB::table('prc_process_lanes')->where('lane_key', 'analysis.extraction')->sole();
    $publicationLane = DB::table('prc_process_lanes')->where('lane_key', 'publication')->sole();

    expect((int) $downloadLane->max_running)->toBe(6)
        ->and((int) $downloadLane->max_outstanding)->toBe(12)
        ->and((int) $downloadLane->policy_version)->toBe($beforeDownloadVersion + 1)
        ->and((int) $analysisLane->max_running)->toBe(14)
        ->and((int) $analysisLane->policy_version)->toBe($beforeAnalysisVersion + 1)
        ->and((int) $screeningLane->max_running)->toBe(14)
        ->and((int) $extractionLane->max_running)->toBe(14)
        ->and((int) $publicationLane->max_running)->toBe(4);

    // 2. Horizon ceiling validation feedback (download_max_parallel = 10 exceeds maxProcesses - 1 = 9) rolls back atomically.
    Livewire::test(PipelineSettingsPage::class)
        ->fillForm([
            'pipeline_concurrency.download_max_parallel' => 10,
            'budget_limits.unknown_exposure_cap_usd' => '9.99',
        ])
        ->call('save')
        ->assertHasFormErrors(['pipeline_concurrency.download_max_parallel']);

    app()->forgetInstance(PipelineConcurrencySettings::class);
    app()->forgetInstance(BudgetAndLimitsSettings::class);
    expect(app(PipelineConcurrencySettings::class)->download_max_parallel)->toBe(6)
        ->and(app(BudgetAndLimitsSettings::class)->unknown_exposure_cap_usd)->toBe('5.00')
        ->and((int) DB::table('prc_process_lanes')->where('lane_key', 'download')->soleValue('max_running'))->toBe(6);

    // 3. Cross-tab save across the remaining 5 Spatie Settings groups.
    Livewire::test(PipelineSettingsPage::class)
        ->fillForm([
            'llm_routing.triage_model_key' => 'gpt-6.1-terra',
            'llm_routing.max_failover_hops' => 4,
            'estimate_parsing.allowed_vat_rates' => ['0.22', '0.10', '0.00'],
            'estimate_parsing.usn_input_vat_rate' => '0.22',
            'estimate_parsing.max_reasks_per_document' => 0,
            'document_acquisition.download_max_mb' => 512,
            'document_acquisition.skip_extensions' => ['sig', 'exe', 'bat'],
            'budget_limits.unknown_exposure_cap_usd' => '7.50',
            'budget_limits.openai_data_residency_multiplier' => '1.1',
            'alerting_diagnostics.ca_cert_expiry_warn_days' => 75,
            'alerting_diagnostics.ca_cert_expiry_critical_days' => 20,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    foreach ([
        LlmRoutingSettings::class,
        EstimateParsingSettings::class,
        DocumentAcquisitionSettings::class,
        BudgetAndLimitsSettings::class,
        AlertingAndDiagnosticsSettings::class,
    ] as $class) {
        app()->forgetInstance($class);
    }

    expect(app(LlmRoutingSettings::class)->triage_model_key)->toBe('gpt-6.1-terra')
        ->and(app(LlmRoutingSettings::class)->max_failover_hops)->toBe(4)
        ->and(app(EstimateParsingSettings::class)->allowed_vat_rates)->toBe([0.22, 0.1, 0.0])
        ->and(app(EstimateParsingSettings::class)->max_reasks_per_document)->toBe(0)
        ->and(app(DocumentAcquisitionSettings::class)->download_max_mb)->toBe(512)
        ->and(app(DocumentAcquisitionSettings::class)->skip_extensions)->toBe(['sig', 'exe', 'bat'])
        ->and(app(BudgetAndLimitsSettings::class)->unknown_exposure_cap_usd)->toBe('7.50')
        ->and(app(BudgetAndLimitsSettings::class)->openai_data_residency_multiplier)->toBe('1.1')
        ->and(app(AlertingAndDiagnosticsSettings::class)->ca_cert_expiry_warn_days)->toBe(75)
        ->and(app(AlertingAndDiagnosticsSettings::class)->ca_cert_expiry_critical_days)->toBe(20);
});

test('PipelineSettingsPage закрыта для AnalystRole через AzGuard', function (): void {
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);

    $this->get(PipelineSettingsPage::getUrl())->assertForbidden();
});

// =========================================================================
// =========================================================================
test('PipelineSettingsPage проверяет права на save/reset, делает diff-save между двумя вкладками, сохраняет 0.075 VAT и провязывает AgentHub TTL', function (): void {
    app(ProcessAuthoritySync::class)->ensureBaseline();
    seedControlPlaneModel('gpt-6-luna', ['sort_order' => 1, 'is_active' => true]);
    seedControlPlaneModel('inactive-triage', ['sort_order' => 2, 'is_active' => false]);

    // 1. Unauthorized AnalystRole calling save() or reset_state gets 403!
    $analyst = User::factory()->create();
    $analyst->assignRole(AnalystRole::class);
    actingAs($analyst);
    $unauthorizedPage = new PipelineSettingsPage;
    expect(fn () => $unauthorizedPage->save())->toThrow(HttpException::class);

    actingAsOperator();

    app(EstimateParsingSettings::class)->fill(['api_window_pages' => 8])->save();

    // 2. Concurrent tabs: Tab A saves budget_limits.unknown_exposure_cap_usd = '7.50';
    //    Tab B (opened before Tab A saved) saves llm_routing.max_failover_hops = 5 without overwriting Tab A!
    $tabA = Livewire::test(PipelineSettingsPage::class);
    $tabB = Livewire::test(PipelineSettingsPage::class);

    // Also verify triageModelOptions filters out inactive models!
    expect($tabA->html())->toContain('gpt-6-luna')
        ->and($tabA->html())->not->toContain('inactive-triage');

    $tabA->fillForm(['budget_limits.unknown_exposure_cap_usd' => '7.50'])
        ->call('save')
        ->assertHasNoFormErrors();

    $tabB->fillForm(['llm_routing.max_failover_hops' => 5])
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(BudgetAndLimitsSettings::class);
    app()->forgetInstance(LlmRoutingSettings::class);
    expect(app(BudgetAndLimitsSettings::class)->unknown_exposure_cap_usd)->toBe('7.50')
        ->and(app(LlmRoutingSettings::class)->max_failover_hops)->toBe(5);

    // Conflicting edit on the SAME field by a stale tab is rejected!
    $tabStale = Livewire::test(PipelineSettingsPage::class);
    $tabFresh = Livewire::test(PipelineSettingsPage::class);
    $tabFresh->fillForm(['budget_limits.unknown_exposure_cap_usd' => '8.25'])
        ->call('save')
        ->assertHasNoFormErrors();
    $tabStale->fillForm(['budget_limits.unknown_exposure_cap_usd' => '9.00'])
        ->call('save')
        ->assertHasFormErrors(['budget_limits.unknown_exposure_cap_usd']);

    // 3. allowed_vat_rates preserves 3-decimal precision (0.075) across hydrate -> save -> reload!
    $parsing = app(EstimateParsingSettings::class);
    $parsing->allowed_vat_rates = [0.22, 0.075, 0.0];
    $parsing->save();
    app()->forgetInstance(EstimateParsingSettings::class);

    Livewire::test(PipelineSettingsPage::class)
        ->assertSet('data.estimate_parsing.allowed_vat_rates', ['0.22', '0.075', '0.0'])
        ->fillForm(['llm_routing.max_failover_hops' => 6])
        ->call('save')
        ->assertHasNoFormErrors();
    app()->forgetInstance(EstimateParsingSettings::class);
    expect(app(EstimateParsingSettings::class)->allowed_vat_rates)->toBe([0.22, 0.075, 0.0]);

    // 4. LlmRoutingSettings::$agenthub_max_wait_seconds & $agenthub_recovery_max_hours wire into AgentHubConnection & AsyncOperationRepository
    //    while preserving deadline_at on existing jobs!
    config()->set('llm.agenthub.enabled', true);
    config()->set('llm.credentials.r2_settings_tok', 'tok');
    config()->set('llm.agenthub.connections.r2_settings', [
        'origin' => 'https://hub.r2-settings.test',
        'credential_key' => 'r2_settings_tok',
        'budget_account' => 'r2-set-acc',
    ]);
    Provider::query()->firstOrCreate(
        ['code' => 'agenthub'],
        [
            'driver' => 'agenthub',
            'transport_kind' => 'agenthub_gateway',
            'base_url' => 'https://hub.r2-settings.test',
            'connection_config' => [],
            'is_active' => true,
        ],
    );
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('r2-set-acc', 'USD', 1, null, 'test', 'r2 #11');
    $period = $finance->openPeriod('r2-set-acc', 'USD', '2026-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '10.00');
    $requests = app(RequestRepository::class);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r2-11-r'), hash('sha256', 'r2-11-i'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        new PinnedLlmContext('agenthub', 'r2-set-acc', 'v1', 'gemini-4-neon', 'policy/1', [], []),
        FinancialFixtures::pricing(),
        'r2-11-corr',
    );
    $opOld = DB::transaction(fn () => $requests->authorize($plan, (string) Str::uuid7(), 1, $period));
    $asyncRepo = app(AsyncOperationRepository::class);
    $asyncRepo->create($opOld->physicalCallId, 'r2_settings', hash('sha256', 'req-old'), null, 540);
    $oldDeadline = DB::table('llm_async_operations')->where('physical_call_id', $opOld->physicalCallId)->soleValue('deadline_at');
    DB::table('llm_async_operations')->where('physical_call_id', $opOld->physicalCallId)
        ->update(['created_at' => DB::raw("clock_timestamp() - interval '3 hours'")]);

    Livewire::test(PipelineSettingsPage::class)
        ->fillForm([
            'llm_routing.agenthub_max_wait_seconds' => 1800,
            'llm_routing.agenthub_recovery_max_hours' => 2,
        ])
        ->call('save')
        ->assertHasNoFormErrors();
    app()->forgetInstance(LlmRoutingSettings::class);

    expect(AgeltoAgentHubConnection::configured('r2_settings')->maxWait)->toBe(1800)
        ->and(DB::table('llm_async_operations')->where('physical_call_id', $opOld->physicalCallId)->soleValue('deadline_at'))->toBe($oldDeadline)
        ->and($asyncRepo->get($opOld->physicalCallId)?->bool('recovery_expired'))->toBeTrue();
});

test('повторная отправка RecordAccountTopUpUiAction с тем же submission_id идемпотентна без двойного зачисления', function (): void {
    actingAsOperator();
    $provider = seedControlPlaneProvider('gemini-r2-topup');
    $account = LlmAccount::query()->create([
        'id' => (string) Str::uuid7(),
        'provider_id' => $provider->id,
        'label' => 'R2 Idempotent TopUp',
        'execution_via' => 'direct_api',
        'budget_account_id' => 'r2-topup-acc',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_prepay',
        'status' => 'balance_exhausted',
        'credit_deposited_micros' => 1_000_000,
        'ledger_spent_micros' => 1_000_000,
        'max_concurrency' => 4,
    ]);

    $submissionId = (string) Str::uuid7();
    Livewire::test(ListLlmAccounts::class)
        ->callTableAction('record_top_up', $account, [
            'submission_id' => $submissionId,
            'amount_usd' => '15.00',
            'reason' => 'Payment #R2-99',
        ])
        ->assertHasNoTableActionErrors();

    // Retry exact same submission_id (simulates timed-out form resubmit) -> must NOT double-credit!
    Livewire::test(ListLlmAccounts::class)
        ->callTableAction('record_top_up', $account, [
            'submission_id' => $submissionId,
            'amount_usd' => '15.00',
            'reason' => 'Payment #R2-99',
        ])
        ->assertHasNoTableActionErrors();

    expect($account->fresh()->credit_deposited_micros)->toBe(16_000_000)
        ->and(DB::table('llm_financial_actions')->where('account_id', 'r2-topup-acc')->where('action', 'credit_top_up')->count())->toBe(1);
});

test('EditLlmModel сохраняет неразмапленные ключи JSONB capabilities/pricing и валидирует DDL и PricingSnapshot', function (): void {
    actingAsOperator();
    $model = seedControlPlaneModel('gpt-6-r2-model', [
        'capabilities' => [
            'wire_protocol' => 'responses',
            'native_json_schema' => true,
            'strict_json_schema' => true,
            'raw_pdf_vision' => true,
            'files_api' => true,
            'explicit_context_cache' => false,
            'implicit_context_cache' => false,
            'prompt_cache_breakpoints' => true,
            'prompt_cache_ttls' => ['30m', '12h'],
            'prompt_cache_min_tokens' => 1024,
            'supports_temperature_only_when_effort_none' => true,
            'allows_free_tier_commercial' => false,
        ],
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'USD',
            'input_per_1m' => 100_000,
            'cached_input_per_1m' => 10_000,
            'output_per_1m' => 500_000,
            'thinking_per_1m' => 500_000,
            'thinking_included_in_output' => true,
            'long_context_input_multiplier' => '2.0',
            'long_context_output_multiplier' => '1.5',
            'custom_unmapped_pricing_flag' => 'keep-me',
        ],
    ]);

    // 1. Editing preserves unmapped capabilities & pricing keys and updates prompt_cache_ttls.
    Livewire::test(EditLlmModel::class, ['record' => $model->getRouteKey()])
        ->fillForm([
            'display_name' => 'GPT-6 R2 Edited',
            'capabilities' => [
                'prompt_cache_ttls' => ['30m'],
            ],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $model->fresh();
    expect($fresh->capabilities['prompt_cache_min_tokens'] ?? null)->toBe(1024)
        ->and($fresh->capabilities['supports_temperature_only_when_effort_none'] ?? null)->toBeTrue()
        ->and($fresh->capabilities['prompt_cache_ttls'] ?? null)->toBe(['30m'])
        ->and($fresh->pricing['custom_unmapped_pricing_flag'] ?? null)->toBe('keep-me');

    // 2. DDL & PricingSnapshot field-level rejections.
    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => '-bad key with spaces!',
            'display_name' => str_repeat('A', 129),
            'vendor' => 'openai',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 128_000,
            'max_output_tokens' => 8192,
            'allowed_efforts' => ['low', 'medium'],
            'default_effort' => 'xhigh', // not in allowed_efforts!
            'sort_order' => 10,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 9,
                'currency' => 'usd',
                'input_per_1m' => 100_000,
                'cached_input_per_1m' => 10_000,
                'output_per_1m' => 200_000,
                'thinking_per_1m' => 200_000,
                'long_context_input_multiplier' => '0',
                'long_context_output_multiplier' => '1.0',
            ],
            'capabilities' => ['wire_protocol' => 'responses'],
        ])
        ->call('create')
        ->assertHasFormErrors([
            'model_key',
            'display_name',
            'default_effort',
            'pricing.schema_version',
            'pricing.currency',
            'pricing.long_context_input_multiplier',
        ]);
});

test('LlmAccountForm поддерживает paid_prepay/subscription_ultra, проверяет совместимость tier с billing_mode и DDL-ограничения', function (): void {
    actingAsOperator();
    $provider = seedControlPlaneProvider('r2-acc-form');
    $remoteUuid = (string) Str::uuid7();

    // Valid paid_prepay + metered_api succeeds.
    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => 'R2 Valid Prepay Account',
            'execution_via' => 'agenthub_api',
            'remote_connection_id' => 'conn-r2',
            'remote_account_id' => $remoteUuid,
            'budget_account_id' => 'r2-prepay-valid',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'status' => 'active',
            'max_concurrency' => 4,
            'daily_budget_micros' => 1_000_000,
            'ten_min_spend_guard_micros' => 500_000,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Valid subscription_ultra + subscription_quota succeeds.
    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => 'R2 Valid Ultra Sub',
            'execution_via' => 'agenthub_cli',
            'budget_account_id' => 'r2-ultra-valid',
            'billing_mode' => 'subscription_quota',
            'billing_tier' => 'subscription_ultra',
            'status' => 'active',
            'max_concurrency' => 2,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    // Rejects mismatched tier/mode, duplicate label, >128 char label, non-UUID remote_account_id, duplicate (remote_connection_id, remote_account_id), and 0 budgets!
    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => 'R2 Valid Prepay Account', // duplicate label
            'execution_via' => 'agenthub_api',
            'remote_connection_id' => 'conn-r2',
            'remote_account_id' => 'not-a-uuid',
            'budget_account_id' => 'r2-bad',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'subscription_ultra', // incompatible with metered_api!
            'status' => 'active',
            'max_concurrency' => 4,
            'daily_budget_micros' => 0,
            'ten_min_spend_guard_micros' => 0,
        ])
        ->call('create')
        ->assertHasFormErrors([
            'label',
            'remote_account_id',
            'billing_tier',
            'daily_budget_micros',
            'ten_min_spend_guard_micros',
        ]);

    // Composite unique (remote_connection_id, remote_account_id) rejected cleanly!
    Livewire::test(CreateLlmAccount::class)
        ->fillForm([
            'provider_id' => $provider->id,
            'label' => str_repeat('L', 129), // > 128 chars
            'execution_via' => 'agenthub_api',
            'remote_connection_id' => 'conn-r2',
            'remote_account_id' => $remoteUuid, // duplicate pair!
            'budget_account_id' => 'r2-dup-remote',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'prepay_paid',
            'status' => 'active',
            'max_concurrency' => 4,
        ])
        ->call('create')
        ->assertHasFormErrors(['label', 'remote_account_id']);
});

test('LlmModelForm ограничивает schema_version=2 и валидирует PricingSnapshot, а PipelineSettingsPage защищает triage_model_key и точность VAT float', function (): void {
    actingAsOperator();

    // #9a: CreateLlmModel rejects pricing.schema_version = 1 and rejects unbounded upperBound (> 1e15 microUSD).
    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => 'gpt-6-astra-v1-bad',
            'display_name' => 'V1 Bad Model',
            'vendor' => 'openai',
            'complexity_tier' => 'medium',
            'context_window_tokens' => 128_000,
            'max_output_tokens' => 8192,
            'allowed_efforts' => ['low', 'medium'],
            'sort_order' => 10,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 1,
                'currency' => 'USD',
                'input_per_1m' => 100_000,
                'cached_input_per_1m' => 10_000,
                'output_per_1m' => 200_000,
                'thinking_per_1m' => 200_000,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
            ],
            'capabilities' => ['wire_protocol' => 'responses'],
        ])
        ->call('create')
        ->assertHasFormErrors(['pricing.schema_version']);

    Livewire::test(CreateLlmModel::class)
        ->fillForm([
            'model_key' => 'gpt-6-astra-unbounded',
            'display_name' => 'Unbounded Model',
            'vendor' => 'openai',
            'complexity_tier' => 'high',
            'context_window_tokens' => 2_000_000_000,
            'max_output_tokens' => 1_000_000,
            'allowed_efforts' => ['low', 'high'],
            'sort_order' => 10,
            'is_active' => true,
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_000_000_000_000,
                'cached_input_per_1m' => 0,
                'output_per_1m' => 1_000_000_000_000,
                'thinking_per_1m' => 0,
                'thinking_included_in_output' => true,
                'long_context_input_multiplier' => '1.0',
                'long_context_output_multiplier' => '1.0',
            ],
            'capabilities' => ['wire_protocol' => 'responses'],
        ])
        ->call('create')
        ->assertHasFormErrors(['pricing.schema_version']);

    // #9b: EditLlmModel rejects merged pricing exceeding PricingSnapshot upperBound!
    $validModel = seedControlPlaneModel('gpt-6-astra-edit-guard', [
        'vendor' => 'openai',
        'context_window_tokens' => 100_000,
        'max_output_tokens' => 8192,
    ]);
    Livewire::test(EditLlmModel::class, ['record' => $validModel->getRouteKey()])
        ->fillForm([
            'context_window_tokens' => 2_000_000_000,
            'pricing' => [
                'input_per_1m' => 1_000_000_000_000,
            ],
        ])
        ->call('save')
        ->assertHasFormErrors(['pricing.schema_version']);

    // #10a: PipelineSettingsPage rejects changing triage_model_key to an inactive/nonexistent model (never injecting mutable $data into options).
    $activeTriage = seedControlPlaneModel('gpt-6-astra-active-triage', ['vendor' => 'openai', 'is_active' => true]);
    $inactiveTriage = seedControlPlaneModel('gpt-6-astra-inactive-triage', ['vendor' => 'openai', 'is_active' => false]);

    $routing = app(LlmRoutingSettings::class);
    $routing->triage_model_key = $activeTriage->model_key;
    $routing->save();
    app()->forgetInstance(LlmRoutingSettings::class);

    Livewire::test(PipelineSettingsPage::class)
        ->set('data.llm_routing.triage_model_key', $inactiveTriage->model_key)
        ->call('save')
        ->assertHasFormErrors(['llm_routing.triage_model_key']);

    // #10b: PipelineSettingsPage preserves exact round-trip representation for stored VAT floats (0.07500000001) without false conflict!
    $parsing = app(EstimateParsingSettings::class);
    $parsing->api_window_pages = 8;
    $parsing->allowed_vat_rates = [0.0, 0.07500000001, 0.2];
    $parsing->save();
    app()->forgetInstance(EstimateParsingSettings::class);

    Livewire::test(PipelineSettingsPage::class)
        ->set('data.llm_routing.max_failover_hops', 3)
        ->call('save')
        ->assertHasNoFormErrors();

    app()->forgetInstance(EstimateParsingSettings::class);
    expect(app(EstimateParsingSettings::class)->allowed_vat_rates)->toBe([0.0, 0.07500000001, 0.2]);
});
