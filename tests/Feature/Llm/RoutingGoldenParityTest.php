<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\Settings\SpatieLlmRoutingSettingsAdapter;
use Carbon\CarbonImmutable;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Events\NullLlmIncidentGateway;
use ControLlm\Infrastructure\Events\PsrLogLlmAlertNotifier;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;

test('SmartTargetResolver matches routing-golden.v1.json byte-for-byte across all 4200 scenarios', function (): void {
    $fixturePath = base_path('tests/Fixtures/Llm/routing-golden.v1.json');
    expect(is_file($fixturePath))->toBeTrue();

    /** @var array{
     *   schema_version: int,
     *   clock: string,
     *   policies_count: int,
     *   targets: list<array{target_id: string, account_id: string, label: string, provider_code: string, model_key: string, execution_via: string, billing_mode: string, billing_tier: string}>,
     *   cases_count: int,
     *   cases: list<array{doc_type: string, purpose: string, tier: string, page_count: ?int, scanned: bool, expected_prefix_reuses: int, allow_paid_api_fallback: bool, ordered_target_ids: list<string>, ordered_targets: list<array{target_id: string, account_id: string, model_key: string, execution_via: string, input_mode: string, policy_priority: int}>, rejected_reasons: list<string>}>
     * } $fixture
     */
    $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);
    expect($fixture['schema_version'])->toBe(1)
        ->and(count($fixture['cases']))->toBe($fixture['cases_count']);

    DB::statement('TRUNCATE llm_execution_targets, llm_account_quota_snapshots, llm_accounts, llm_routing_policies, llm_models, llm_providers, llm_budget_periods, llm_budget_accounts CASCADE');

    $this->seed(LlmCatalogSeeder::class);

    expect(DB::table('llm_routing_policies')->count())->toBe($fixture['policies_count']);

    $providersByCode = Provider::query()->get()->keyBy('code');
    $modelsByKey = LlmModel::query()->get()->keyBy('model_key');
    $budget = app(FinancialReservationRepository::class);

    foreach ($fixture['targets'] as $t) {
        $provider = $providersByCode->get($t['provider_code']);
        $model = $modelsByKey->get($t['model_key']);
        expect($provider)->not->toBeNull("Missing provider {$t['provider_code']}")
            ->and($model)->not->toBeNull("Missing model {$t['model_key']}");

        $budgetAccountId = 'golden:'.$t['account_id'];
        $budget->configureAccount($budgetAccountId, 'USD', 5, null, 'golden', 'Golden routing test');
        $budget->openPeriod($budgetAccountId, 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '999999');

        DB::table('llm_accounts')->insert([
            'id' => $t['account_id'],
            'provider_id' => $provider->id,
            'execution_via' => $t['execution_via'],
            'label' => $t['label'],
            'budget_account_id' => $budgetAccountId,
            'billing_mode' => $t['billing_mode'],
            'billing_tier' => $t['billing_tier'],
            'status' => 'active',
            'is_available_remote' => true,
            'locally_enabled' => true,
            'max_concurrency' => 2,
            'created_at' => $fixture['clock'],
            'updated_at' => $fixture['clock'],
        ]);

        DB::table('llm_execution_targets')->insert([
            'id' => $t['target_id'],
            'account_id' => $t['account_id'],
            'model_id' => $model->id,
            'remote_model_id' => $model->model_key,
            'quota_group' => $model->vendor,
            'allowed_efforts' => json_encode($model->allowed_efforts, JSON_THROW_ON_ERROR),
            'default_effort' => $model->default_effort,
            'capabilities_override' => '{}',
            'availability' => 'ready',
            'priority' => 10,
            'is_available_remote' => true,
            'locally_enabled' => true,
            'synced_at' => $fixture['clock'],
            'created_at' => $fixture['clock'],
            'updated_at' => $fixture['clock'],
        ]);
    }

    $clock = CarbonImmutable::parse($fixture['clock'])->utc();
    $baseRouting = app(SpatieLlmRoutingSettingsAdapter::class)->routing();
    $routingBox = new class($baseRouting) implements RoutingSettingsProvider
    {
        /** @param array<string, mixed> $values */
        public function __construct(public array $values) {}

        /** @return array<string, mixed> */
        public function routing(): array
        {
            /** @var array{
             *     triage_model_key: string,
             *     triage_effort: string,
             *     prefer_subscription_quota_over_api: bool,
             *     allow_paid_api_fallback: bool,
             *     max_failover_hops: int,
             *     min_quota_5h_headroom: float,
             *     min_quota_7d_headroom: float,
             *     account_cooldown_default_seconds: int,
             *     external_gateway_enabled: bool,
             *     async_webhooks_enabled: bool,
             *     async_poll_interval_seconds: int,
             *     async_max_wait_seconds: int,
             *     async_recovery_max_hours: int,
             *     enable_openai_prompt_caching: bool,
             *     openai_prompt_cache_ttl: string,
             *     openai_background_mode_tier: string,
             *     openai_max_prompt_tokens: int,
             *     gemini_whole_pdf_min_pages: int,
             *     enable_gemini_legacy_explicit_cache: bool
             * } $values
             */
            $values = $this->values;

            return $values;
        }
    };
    app()->instance(RoutingSettingsProvider::class, $routingBox);
    app()->instance(LlmAlertNotifier::class, new PsrLogLlmAlertNotifier(new NullLogger));
    app()->instance(LlmIncidentGateway::class, new NullLlmIncidentGateway);
    $resolver = app(SmartTargetResolver::class);

    $mismatches = [];

    $groupedIndices = [true => [], false => []];
    foreach ($fixture['cases'] as $index => $case) {
        $groupedIndices[$case['allow_paid_api_fallback']][] = $index;
    }

    foreach ([true, false] as $allowPaidFallback) {
        $routingBox->values['allow_paid_api_fallback'] = $allowPaidFallback;

        foreach ($groupedIndices[$allowPaidFallback] as $index) {
            $case = $fixture['cases'][$index];

            $request = new TargetSelectionRequest(
                docType: $case['doc_type'],
                purpose: $case['purpose'],
                tier: $case['tier'],
                pageCount: $case['page_count'] ?? 1,
                expectedPrefixReuses: $case['expected_prefix_reuses'],
                isScanned: $case['scanned'],
            );

            $orderedIds = [];
            $orderedTargets = [];
            $currentRequest = $request;

            for ($hop = 0; $hop < 20; $hop++) {
                $result = $resolver->resolve($currentRequest, $clock);
                if ($result instanceof AllTargetsExhausted) {
                    break;
                }
                $orderedIds[] = $result->target->id;
                $orderedTargets[] = [
                    'target_id' => $result->target->id,
                    'account_id' => $result->account->id,
                    'model_key' => $result->model->model_key,
                    'execution_via' => $result->account->execution_via,
                    'input_mode' => $result->policy->input_mode,
                    'policy_priority' => (int) $result->policy->priority,
                ];
                $currentRequest = $currentRequest->withExcludedTargetId($result->target->id);
            }

            if ($orderedIds !== $case['ordered_target_ids'] || $orderedTargets !== $case['ordered_targets']) {
                $mismatches[] = [
                    'index' => $index,
                    'case' => [
                        'purpose' => $case['purpose'],
                        'tier' => $case['tier'],
                        'page_count' => $case['page_count'],
                        'scanned' => $case['scanned'],
                        'reuses' => $case['expected_prefix_reuses'],
                        'fallback' => $case['allow_paid_api_fallback'],
                    ],
                    'expected_ids' => $case['ordered_target_ids'],
                    'actual_ids' => $orderedIds,
                ];
                if (count($mismatches) >= 5) {
                    break 2;
                }
            }
        }
    }

    expect($mismatches)->toBe([], 'Golden routing mismatches: '.json_encode($mismatches, JSON_UNESCAPED_UNICODE));
});
