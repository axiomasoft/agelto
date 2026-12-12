<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Network\Control\ProviderTargetDefinitions;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\OpenAiCostsOutbound;
use App\Services\Procurement\Proxyma\Caller\TelegramOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Settings\BudgetAndLimitsSettings;
use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\OpenAiCostsClient;
use ControLlm\Application\Billing\ProviderBillingSyncService;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaProviderFixtures;

function insertLedgerCallForAccount(
    Provider $provider,
    string $budgetAccountId,
    string $periodId,
    string $upperBoundUsd,
    string $costActualUsd,
    CarbonImmutable $sentAt,
    string $requestState = 'completed',
    string $reservationState = 'settled',
): void {
    $logicalId = (string) Str::uuid7();
    $physicalId = (string) Str::uuid7();
    $reservationId = (string) Str::uuid7();
    $receiptId = (string) Str::uuid7();

    DB::transaction(static function () use (
        $logicalId,
        $physicalId,
        $reservationId,
        $receiptId,
        $provider,
        $budgetAccountId,
        $periodId,
        $upperBoundUsd,
        $costActualUsd,
        $sentAt,
        $requestState,
        $reservationState,
    ): void {
        DB::insert(
            'INSERT INTO llm_provider_requests
             (logical_request_id, logical_key, recipe_hash, input_hash, purpose, semantic_reask_ordinal, replay_intent_id, state, request_epoch, consumer_correlation_id, context_json, context_schema_version, max_physical_attempts)
             VALUES (?, decode(?, \'hex\'), decode(?, \'hex\'), decode(?, \'hex\'), \'generate\', 0, ?, ?, 1, ?, \'{}\'::jsonb, 1, 3)',
            [
                $logicalId,
                hash('sha256', 'logical:'.$logicalId),
                hash('sha256', 'recipe:'.$logicalId),
                hash('sha256', 'input:'.$logicalId),
                (string) Str::uuid7(),
                $requestState,
                'corr:'.$logicalId,
            ],
        );

        DB::insert(
            'INSERT INTO llm_provider_calls
             (physical_call_id, logical_request_id, ordinal, provider_id, account_id, api_surface, model, request_epoch, owner_attempt_id, owner_work_generation, send_authorization_token, send_claimed_at, sent_at, usage_status, cost_estimate, cost_actual, receipt_id, receipt_state, receipt_upload_key, receipt_disk, reservation_id, outcome)
             VALUES (?, ?, 1, ?, ?, \'v1\', \'gpt-6.1-terra\', 1, ?, 1, ?, ?::timestamptz, ?::timestamptz, \'known\', ?, ?, ?, \'pending\', ?, \'local\', ?, ?)',
            [
                $physicalId,
                $logicalId,
                $provider->id,
                $budgetAccountId,
                (string) Str::uuid7(),
                (string) Str::uuid7(),
                $sentAt->toIso8601String(),
                $sentAt->toIso8601String(),
                $upperBoundUsd,
                $reservationState === 'settled' ? $costActualUsd : null,
                $receiptId,
                'llm/receipts/'.$physicalId.'/response',
                $reservationId,
                $reservationState === 'settled' ? 'success' : 'unknown',
            ],
        );

        DB::insert(
            'INSERT INTO llm_budget_reservations
             (id, operation_id, period_id, upper_bound, state, settled_amount, pricing_snapshot, pricing_snapshot_schema_version)
             VALUES (?, ?, ?, ?, ?, ?, \'{}\'::jsonb, 1)',
            [
                $reservationId,
                $physicalId,
                $periodId,
                $upperBoundUsd,
                $reservationState,
                $reservationState === 'settled' ? $costActualUsd : null,
            ],
        );
    });
}

test('сверка наследует только openai_admin и сохраняет приоритет настроек и явное отключение ControLlm', function (): void {
    config([
        'controllm.credentials' => [],
        'controllm_credentials' => [],
        'llm.credentials' => ['openai_admin' => 'fixture-billing', 'openai' => 'fixture-generation'],
    ]);

    $resolver = app(CredentialResolver::class);
    expect($resolver->resolve('openai_admin'))->toBe('fixture-billing')
        ->and($resolver->resolve('openai'))->toBeNull();

    config(['controllm_credentials.openai_admin' => 'fixture-package']);
    expect($resolver->resolve('openai_admin'))->toBe('fixture-package');

    config(['controllm.credentials.openai_admin' => 'fixture-primary']);
    expect($resolver->resolve('openai_admin'))->toBe('fixture-primary');

    config(['controllm.credentials.openai_admin' => '', 'controllm_credentials' => []]);
    expect($resolver->resolve('openai_admin'))->toBeNull();

    config(['controllm.credentials' => [], 'controllm_credentials.openai_admin' => null]);
    expect($resolver->resolve('openai_admin'))->toBeNull();

    config(['controllm_credentials' => [], 'llm.credentials.openai_admin' => '  ']);
    expect($resolver->resolve('openai_admin'))->toBeNull();
});

test('SyncProviderBillingCommand сверяет OpenAI Costs API в BCMath, защищает от лага и шлёт drift-алерт в Telegram', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'llm.credentials.openai_admin' => 'sk-admin-test-key',
    ]);
    Cache::flush();

    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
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
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);

        (new LlmCatalogSeeder)->run();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('openai-main', 'USD', 1, null, 'test', 'billing sync test');
        $periodId = $finance->openPeriod('openai-main', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        $account = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'openai-main',
            'credential_key' => 'openai',
            'budget_account_id' => 'openai-main',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 100_000_000,
            'ledger_spent_micros' => 10_000_000,
            'billing_sync_config' => ['project_id' => 'proj_main'],
        ]);

        insertLedgerCallForAccount(
            provider: $openai,
            budgetAccountId: 'openai-main',
            periodId: $periodId,
            upperBoundUsd: '10.00000000',
            costActualUsd: '10.00000000',
            sentAt: CarbonImmutable::now('UTC')->subHours(2),
        );

        $page1Body = json_encode([
            'data' => [
                [
                    'start_time' => CarbonImmutable::now('UTC')->subDay()->getTimestamp(),
                    'end_time' => CarbonImmutable::now('UTC')->getTimestamp(),
                    'results' => [
                        [
                            'amount' => ['value' => '12.500000', 'currency' => 'USD'],
                            'project_id' => 'proj_main',
                            'api_key_id' => 'key_1',
                            'line_item' => 'input',
                        ],
                    ],
                ],
            ],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR);

        app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
            transport: new class($page1Body) implements OpenAiCostsTransport
            {
                public function __construct(private string $body) {}

                public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                {
                    return ['status' => 200, 'body' => $this->body];
                }
            },
        ));

        $this->artisan('llm:billing:sync', ['--days' => 7])
            ->assertSuccessful();

        $fresh = $account->fresh();
        expect($fresh->provider_reported_spent_micros)->toBe(12_500_000)
            ->and($fresh->provider_spend_synced_at)->not->toBeNull()
            ->and($wire->receipts())->toHaveCount(1);

        $alertText = json_decode((string) base64_decode((string) $wire->receipts()[0]['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'];
        expect($alertText)->toContain('Расхождение биллинга OpenAI')
            ->and($alertText)->toContain('20.00%');

        // Sliding window lag protection: smaller reported spend ($5.00) must NOT overwrite $12.50
        $smallerBody = json_encode([
            'data' => [
                [
                    'start_time' => CarbonImmutable::now('UTC')->subDay()->getTimestamp(),
                    'end_time' => CarbonImmutable::now('UTC')->getTimestamp(),
                    'results' => [
                        [
                            'amount' => ['value' => '5.00', 'currency' => 'USD'],
                            'project_id' => 'proj_main',
                        ],
                    ],
                ],
            ],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR);
        app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
            transport: new class($smallerBody) implements OpenAiCostsTransport
            {
                public function __construct(private string $body) {}

                public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                {
                    return ['status' => 200, 'body' => $this->body];
                }
            },
        ));

        $this->artisan('llm:billing:sync', ['--days' => 7])
            ->assertSuccessful();

        expect($account->fresh()->provider_reported_spent_micros)->toBe(12_500_000);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('10-минутный spend guard и лимиты BudgetAndLimitsSettings автоматически ставят аккаунты/группы на паузу в BCMath', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'llm.credentials.openai_admin' => '',
    ]);
    Cache::flush();

    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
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
        for ($i = 0; $i < 6; $i++) {
            $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        }

        (new LlmCatalogSeeder)->run();
        $gemini = Provider::query()->where('code', 'gemini')->sole();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('gem-10m-1', 'USD', 1, null, 'test', '10m guard test');
        $periodGem = $finance->openPeriod('gem-10m-1', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
        $finance->configureAccount('gem-daily-1', 'USD', 1, null, 'test', 'daily guard test');
        $periodGemDaily = $finance->openPeriod('gem-daily-1', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');
        $finance->configureAccount('oai-low-bal', 'USD', 1, null, 'test', 'low bal test');

        // 1. Account breaching 10-minute spend guard ($10.000001 >= $10.000000) -> pauses entire billing_group_id!
        $gemTenMinA = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-10m-1',
            'budget_account_id' => 'gem-10m-1',
            'billing_group_id' => 'gcp-10m-guard',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 100_000_000,
            'ten_min_spend_guard_micros' => 10_000_000,
        ]);
        $gemTenMinB = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-10m-2',
            'budget_account_id' => 'gem-10m-2',
            'billing_group_id' => 'gcp-10m-guard',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 100_000_000,
            'ten_min_spend_guard_micros' => 10_000_000,
        ]);

        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        insertLedgerCallForAccount($gemini, 'gem-10m-1', $periodGem, '10.00000100', '10.00000100', $now->subMinutes(3));

        // 2. Account breaching daily budget
        $gemDaily = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-daily-1',
            'budget_account_id' => 'gem-daily-1',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 100_000_000,
            'daily_budget_micros' => 5_000_000,
        ]);
        insertLedgerCallForAccount($gemini, 'gem-daily-1', $periodGemDaily, '5.00000000', '5.00000000', $now->subMinutes(30));

        // 3. Low balance critical account ($3.50 <= $5.00)
        $oaiLowBal = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'oai-low-bal',
            'budget_account_id' => 'oai-low-bal',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 10_000_000,
            'ledger_spent_micros' => 6_500_000,
        ]);

        // Set global daily cap high enough not to pause oaiLowBal in this assertion
        if (DB::table('prc_settings')->where('group', BudgetAndLimitsSettings::group())->exists()) {
            $budget = app(BudgetAndLimitsSettings::class);
            $budget->global_daily_spend_cap_usd = '50.00';
            $budget->save();
        }

        $result = app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: $now);

        expect($gemTenMinA->fresh()->status)->toBe('spend_limit_exceeded')
            ->and($gemTenMinA->fresh()->status_reason)->toBe('ten_min_spend_guard_exceeded')
            ->and($gemTenMinB->fresh()->status)->toBe('spend_limit_exceeded')
            ->and($gemDaily->fresh()->status)->toBe('spend_limit_exceeded')
            ->and($gemDaily->fresh()->status_reason)->toBe('daily_budget_exceeded')
            ->and($oaiLowBal->fresh()->status)->toBe('active')
            ->and($result->lowBalanceAccountIds)->toContain($oaiLowBal->id);

        $texts = array_map(
            static fn (array $r): string => json_decode((string) base64_decode((string) $r['body_base64'], true), true, flags: JSON_THROW_ON_ERROR)['text'],
            $wire->receipts(),
        );
        expect(collect($texts)->contains(static fn (string $t): bool => str_contains($t, '10-minute spend guard triggered for gem-10m-1')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, 'Daily budget exceeded for gem-daily-1')))->toBeTrue()
            ->and(collect($texts)->contains(static fn (string $t): bool => str_contains($t, 'Низкий остаток баланса oai-low-bal')))->toBeTrue();
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('SyncProviderBillingCommand отклоняет некорректный --days и работает без OPENAI_ADMIN_KEY', function (): void {
    config(['llm.credentials.openai_admin' => '']);

    $this->artisan('llm:billing:sync', ['--days' => 0])
        ->assertExitCode(2);

    $this->artisan('llm:billing:sync', ['--days' => 181])
        ->assertExitCode(2);

    $this->artisan('llm:billing:sync', ['--days' => 7])
        ->expectsOutputToContain('OpenAI Admin credential is not configured; executing local spend-guard evaluation only.')
        ->assertSuccessful();
});

test('Spend guard ставит на паузу группу при нулевом остатке баланса и при превышении global_daily_spend_cap_usd', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'llm.credentials.openai_admin' => '',
    ]);
    Cache::flush();

    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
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
        for ($i = 0; $i < 4; $i++) {
            $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        }

        (new LlmCatalogSeeder)->run();
        $gemini = Provider::query()->where('code', 'gemini')->sole();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('oai-global-cap', 'USD', 1, null, 'test', 'global cap test');
        $periodOai = $finance->openPeriod('oai-global-cap', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

        $zeroBalA = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-zero-a',
            'budget_account_id' => 'gem-zero-a',
            'billing_group_id' => 'gcp-zero-group',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 5_000_000,
            'ledger_spent_micros' => 5_000_000,
        ]);
        $zeroBalB = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-zero-b',
            'budget_account_id' => 'gem-zero-b',
            'billing_group_id' => 'gcp-zero-group',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 5_000_000,
            'ledger_spent_micros' => 0,
        ]);
        $globalCapVictim = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'oai-global-cap',
            'budget_account_id' => 'oai-global-cap',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 200_000_000,
        ]);

        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        insertLedgerCallForAccount($openai, 'oai-global-cap', $periodOai, '51.00000000', '51.00000000', $now->subMinutes(20));

        if (DB::table('prc_settings')->where('group', BudgetAndLimitsSettings::group())->exists()) {
            $budget = app(BudgetAndLimitsSettings::class);
            $budget->global_daily_spend_cap_usd = '50.00';
            $budget->save();
        }

        app(ProviderBillingSyncService::class)->runSpendGuard($now);

        expect($zeroBalA->fresh()->status)->toBe('balance_exhausted')
            ->and($zeroBalB->fresh()->status)->toBe('balance_exhausted')
            ->and($globalCapVictim->fresh()->status)->toBe('spend_limit_exceeded')
            ->and($globalCapVictim->fresh()->status_reason)->toBe('global_daily_spend_cap_exceeded');
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('ProviderBillingSyncService суммирует непересекающиеся недели по дневным бакетам идемпотентно и запускает spend guard даже при сбое OpenAI Costs API', function (): void {
    PermitFixtures::clean();
    config([
        'services.telegram.bot_token' => 'test-token',
        'services.telegram.chat_id' => '12345',
        'llm.credentials.openai_admin' => 'sk-admin-test-key',
    ]);
    Cache::flush();

    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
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
        for ($i = 0; $i < 6; $i++) {
            $wire->respond('/bottest-token/sendMessage', '{"ok":true}', method: 'POST', recordBody: true);
        }

        (new LlmCatalogSeeder)->run();
        $openai = Provider::query()->where('code', 'openai')->sole();
        $gemini = Provider::query()->where('code', 'gemini')->sole();

        $oaiAccount = LlmAccount::query()->create([
            'provider_id' => $openai->id,
            'execution_via' => 'direct_api',
            'label' => 'oai-buckets',
            'budget_account_id' => 'oai-buckets',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'credit_deposited_micros' => 100_000_000,
            'billing_sync_config' => ['project_id' => 'proj_buckets'],
        ]);

        // 1. Disjoint Week 1 ($10 on 2026-11-25) -> $10.00 total
        $week1Body = json_encode([
            'data' => [
                [
                    'start_time' => CarbonImmutable::parse('2026-11-25T00:00:00Z')->getTimestamp(),
                    'end_time' => CarbonImmutable::parse('2026-11-26T00:00:00Z')->getTimestamp(),
                    'results' => [
                        ['amount' => ['value' => '10.00', 'currency' => 'USD'], 'project_id' => 'proj_buckets'],
                    ],
                ],
            ],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR);
        app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
            transport: new class($week1Body) implements OpenAiCostsTransport
            {
                public function __construct(private string $body) {}

                public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                {
                    return ['status' => 200, 'body' => $this->body];
                }
            },
        ));
        app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-11-30T12:00:00Z'));
        expect($oaiAccount->fresh()->provider_reported_spent_micros)->toBe(10_000_000);

        // 2. Disjoint Week 2 ($10 on 2026-12-03) -> sums to $20.00!
        $week2Body = json_encode([
            'data' => [
                [
                    'start_time' => CarbonImmutable::parse('2026-12-03T00:00:00Z')->getTimestamp(),
                    'end_time' => CarbonImmutable::parse('2026-12-04T00:00:00Z')->getTimestamp(),
                    'results' => [
                        ['amount' => ['value' => '10.00', 'currency' => 'USD'], 'project_id' => 'proj_buckets'],
                    ],
                ],
            ],
            'has_more' => false,
        ], JSON_THROW_ON_ERROR);
        app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
            transport: new class($week2Body) implements OpenAiCostsTransport
            {
                public function __construct(private string $body) {}

                public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                {
                    return ['status' => 200, 'body' => $this->body];
                }
            },
        ));
        app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:00:00Z'));
        expect($oaiAccount->fresh()->provider_reported_spent_micros)->toBe(20_000_000);

        // 3. Overlapping re-sync of Week 2 remains idempotent ($20.00, NOT $30.00)
        app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:05:00Z'));
        expect($oaiAccount->fresh()->provider_reported_spent_micros)->toBe(20_000_000);

        // 4. OpenAI Costs API failure (HTTP 500) records openAiSyncError AND STILL runs local Gemini spend guard + expired quota recovery!
        $gemZero = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-zero-during-oai-outage',
            'budget_account_id' => 'gem-zero-during-oai-outage',
            'billing_group_id' => 'gem-outage-grp',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'credit_deposited_micros' => 1_000_000,
            'ledger_spent_micros' => 1_000_000,
        ]);
        $gemExpiredQuota = LlmAccount::query()->create([
            'provider_id' => $gemini->id,
            'execution_via' => 'direct_api',
            'label' => 'gem-expired-quota',
            'budget_account_id' => 'gem-expired-quota',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_prepay',
            'status' => 'quota_exhausted',
            'status_reason' => 'PerDay',
            'cooldown_until' => CarbonImmutable::parse('2026-12-07T08:00:00Z'),
            'credit_deposited_micros' => 10_000_000,
        ]);

        app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
            transport: new class implements OpenAiCostsTransport
            {
                public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                {
                    return ['status' => 500, 'body' => 'Upstream Error'];
                }
            },
        ));

        $res = app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:10:00Z'));
        expect($res->openAiSynced)->toBeFalse()
            ->and($res->openAiSyncError)->toContain('HTTP 500')
            ->and($res->pausedAccountIds)->toContain($gemZero->id)
            ->and($gemZero->fresh()->status)->toBe('balance_exhausted')
            ->and($gemExpiredQuota->fresh()->status)->toBe('active');
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('ProviderBillingSyncService сохраняет reconciled_opening_micros и перезагружает аккаунт под lockForUpdate при перекрывающихся синкaх', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $oaiAccount = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-opening-balance',
        'budget_account_id' => 'oai-opening-balance',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 200_000_000,
        'provider_reported_spent_micros' => 100_000_000,
        'billing_sync_config' => ['project_id' => 'proj_legacy'],
    ]);

    config(['llm.credentials.openai_admin' => 'sk-admin-test-key']);

    // Two identical $10 daily bucket syncs against a $100 legacy reported total MUST keep $110 (never collapse to $10!)
    $identicalDayBody = json_encode([
        'data' => [[
            'start_time' => CarbonImmutable::parse('2026-12-01T00:00:00Z')->getTimestamp(),
            'end_time' => CarbonImmutable::parse('2026-12-02T00:00:00Z')->getTimestamp(),
            'results' => [['amount' => ['value' => '10.00', 'currency' => 'USD'], 'project_id' => 'proj_legacy']],
        ]],
        'has_more' => false,
    ], JSON_THROW_ON_ERROR);
    app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
        transport: new class($identicalDayBody) implements OpenAiCostsTransport
        {
            public function __construct(private string $body) {}

            public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
            {
                return ['status' => 200, 'body' => $this->body];
            }
        },
    ));

    app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:00:00Z'));
    expect($oaiAccount->fresh()->provider_reported_spent_micros)->toBe(110_000_000)
        ->and($oaiAccount->fresh()->billing_sync_config['reconciled_opening_micros'] ?? null)->toBe(100_000_000);

    app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:05:00Z'));
    expect($oaiAccount->fresh()->provider_reported_spent_micros)->toBe(110_000_000);

    // Concurrent overlapping sync test: while outer sync fetches Week A ($15), inner sync commits Week B ($25) before outer locks & reloads -> total = $100 + $10 + $15 + $25 = $150!
    $concurrentAccount = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-concurrent-sync',
        'budget_account_id' => 'oai-concurrent-sync',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 200_000_000,
        'billing_sync_config' => ['project_id' => 'proj_concurrent'],
    ]);
    $oaiAccount->update(['locally_enabled' => false]);

    $innerRan = false;
    $innerBody = json_encode([
        'data' => [[
            'start_time' => CarbonImmutable::parse('2026-12-03T00:00:00Z')->getTimestamp(),
            'end_time' => CarbonImmutable::parse('2026-12-04T00:00:00Z')->getTimestamp(),
            'results' => [['amount' => ['value' => '25.00', 'currency' => 'USD'], 'project_id' => 'proj_concurrent']],
        ]],
        'has_more' => false,
    ], JSON_THROW_ON_ERROR);
    $outerBody = json_encode([
        'data' => [[
            'start_time' => CarbonImmutable::parse('2026-11-26T00:00:00Z')->getTimestamp(),
            'end_time' => CarbonImmutable::parse('2026-11-27T00:00:00Z')->getTimestamp(),
            'results' => [['amount' => ['value' => '15.00', 'currency' => 'USD'], 'project_id' => 'proj_concurrent']],
        ]],
        'has_more' => false,
    ], JSON_THROW_ON_ERROR);
    app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
        transport: new class($innerRan, $innerBody, $outerBody) implements OpenAiCostsTransport
        {
            public function __construct(private bool &$innerRan, private string $innerBody, private string $outerBody) {}

            public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
            {
                if (! $this->innerRan) {
                    $this->innerRan = true;
                    app()->instance(OpenAiCostsClient::class, new OpenAiCostsClient(
                        transport: new class($this->innerBody) implements OpenAiCostsTransport
                        {
                            public function __construct(private string $body) {}

                            public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
                            {
                                return ['status' => 200, 'body' => $this->body];
                            }
                        },
                    ));
                    app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:10:00Z'));
                }

                return ['status' => 200, 'body' => $this->outerBody];
            }
        },
    ));
    app(ProviderBillingSyncService::class)->sync(windowDays: 7, now: CarbonImmutable::parse('2026-12-07T12:15:00Z'));

    $freshConcurrent = $concurrentAccount->fresh();
    expect($freshConcurrent->provider_reported_spent_micros)->toBe(40_000_000)
        ->and($freshConcurrent->billing_sync_config['daily_cost_buckets'] ?? [])->toHaveKeys(['2026-11-26', '2026-12-03']);
});

test('FinancialReservationRepository учитывает проверенный overdraft сверх резерва в ledger_spent_micros ровно один раз', function (): void {
    FinancialFixtures::reset();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('oai-overdraft', 'USD', 5, null, 'test', 'Overdraft accounting test');
    $period = $finance->openPeriod('oai-overdraft', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '100');

    $account = LlmAccount::query()->create([
        'provider_id' => $openai->id,
        'execution_via' => 'direct_api',
        'label' => 'oai-overdraft',
        'budget_account_id' => 'oai-overdraft',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credit_deposited_micros' => 10_000_000,
    ]);

    $requests = app(RequestRepository::class);
    $context = new PinnedLlmContext('openai', 'oai-overdraft', 'v1', 'gpt-6-luna', 'responses', ['max_output_tokens' => 100_000], ['effort' => 'low'], $account->id);
    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog:test-overdraft',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 0,
        outputMaxTokens: 100_000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 0,
        outputPerMillion: 10_000_000, // $10.00 / 1M -> $1.00 reserve
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'catalog:test-overdraft',
        validUntil: '2099-01-01T00:00:00Z',
    );

    // 1. $1.00 reservation settled conservatively as $1.00, then corrected late to verified $2.00 charge -> MUST deduct full $2.00 (no $1 phantom credit)
    $plan1 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:ov1'), hash('sha256', 'i:ov1'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $context,
        $pricing,
        'ov:1',
    );
    $op1 = DB::transaction(static fn () => $requests->authorize($plan1, (string) Str::uuid7(), 1, $period));
    $call1 = $requests->get($op1->physicalCallId);

    DB::transaction(static function () use ($requests, $op1): void {
        $requests->claimFinancialLocked($op1);
        $requests->interruptLocked($requests->get($op1->physicalCallId));
    });
    $requests->abandon(
        $requests->get($op1->physicalCallId),
        'finops@agelto.test',
        'Conservative settlement before late receipt',
        conservativelySettle: true,
    );
    expect($account->fresh()->ledger_reserved_micros)->toBe(0)
        ->and($account->fresh()->ledger_spent_micros)->toBe(1_000_000);

    DB::transaction(static function () use ($requests, $op1, $finance): void {
        $lockedAccount = null;
        $locked = $requests->lock($requests->get($op1->physicalCallId), $lockedAccount);
        $receiptHash = hash('sha256', 'verified-overdraft-receipt-1');
        $finance->settleLocked($locked, '2.00000000', $receiptHash);
        // Idempotent replay of exact same settlement must not double-charge!
        $finance->settleLocked($locked, '2.00000000', $receiptHash);
    });
    expect($account->fresh()->ledger_reserved_micros)->toBe(0)
        ->and($account->fresh()->ledger_spent_micros)->toBe(2_000_000);

    // 2. Direct verified $2.50 settlement on a $1.00 reservation -> total ledger_spent_micros becomes $4.50 (4_500_000)
    $plan2 = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'r:ov2'), hash('sha256', 'i:ov2'), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        $context,
        $pricing,
        'ov:2',
    );
    $op2 = DB::transaction(static fn () => $requests->authorize($plan2, (string) Str::uuid7(), 1, $period));
    DB::transaction(static function () use ($requests, $op2, $finance): void {
        $requests->claimFinancialLocked($op2);
        $finance->settleLocked($requests->get($op2->physicalCallId), '2.50000000', hash('sha256', 'verified-overdraft-receipt-2'));
    });
    expect($account->fresh()->ledger_reserved_micros)->toBe(0)
        ->and($account->fresh()->ledger_spent_micros)->toBe(4_500_000);
});

test('OpenAiCostsClient маршрутизирует GET /v1/organization/costs через Proxyma CallerOutbound и OpenAiCostsOutbound', function (): void {
    PermitFixtures::clean();
    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
        (new LlmCatalogSeeder)->run();
        new PermitFixtures($wire);
        $origin = $wire->url('/')->origin;
        $profile = TransportFixtures::profile(['code' => 'openai.costs', 'attempts' => 1, 'distinct_routes' => 1, 'delays_ms' => [], 'redirects' => 0]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('openai'),
            [new SourceTargetDefinition('provider:openai:costs', 'provider', $origin, [$profile], new OriginBudgetPolicy(600, 1, 2))],
        ));
        $targetId = DB::table('prc_source_targets')->where('provider_key', 'openai')->soleValue('id');
        ProxymaProviderFixtures::installTarget($targetId, $origin->value(), 'openai');

        $wire->respond('/v1/organization/costs', json_encode([
            'object' => 'page',
            'data' => [[
                'object' => 'bucket',
                'start_time' => 1764547200,
                'end_time' => 1764633600,
                'results' => [[
                    'object' => 'organization.costs.result',
                    'amount' => ['value' => '3.25', 'currency' => 'USD'],
                    'project_id' => 'proj_wire',
                    'api_key_id' => 'key_wire',
                    'line_item' => 'input',
                ]],
            ]],
            'has_more' => false,
            'next_page' => null,
        ], JSON_THROW_ON_ERROR));

        $outbound = new OpenAiCostsOutbound(
            app(CallerOutbound::class),
            app(OutboundOperationRepository::class),
            app(ProcessTransaction::class),
            app(ProfileResolver::class),
            app(SourceCatalogRepository::class),
            $wire->policy(),
        );
        $client = new OpenAiCostsClient(origin: $origin->value(), transport: $outbound);
        $report = $client->fetchDailyCosts('sk-admin-wire-secret', 1764547200, 1764633600);

        expect($report->totalCostMicros)->toBe(3_250_000)
            ->and($report->byProjectMicros)->toBe(['proj_wire' => 3_250_000])
            ->and($wire->receipts())->toHaveCount(1)
            ->and($wire->receipts()[0]['method'])->toBe('GET')
            ->and($wire->receipts()[0]['path'])->toStartWith('/v1/organization/costs?')
            ->and($wire->receipts()[0]['headers']['authorization'] ?? $wire->receipts()[0]['headers']['Authorization'] ?? null)->toBe('Bearer sk-admin-wire-secret');
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});

test('OpenAiCostsOutbound ограничивает физический timeout запроса значением min(catalog, caller)', function (): void {
    PermitFixtures::clean();
    $wire = new WireFixture;
    try {
        FinancialFixtures::reset();
        (new LlmCatalogSeeder)->run();
        new PermitFixtures($wire);
        $origin = $wire->url('/')->origin;
        $profile = TransportFixtures::profile([
            'code' => 'openai.costs',
            'connect_seconds' => 10,
            'low_speed_seconds' => 20,
            'total_seconds' => 60,
            'attempts' => 1,
            'distinct_routes' => 1,
            'delays_ms' => [],
            'redirects' => 0,
        ]);
        app(SourceCatalogSync::class)->syncProvider(new ProviderTargetDefinitions(
            new ProviderKey('openai'),
            [new SourceTargetDefinition('provider:openai:costs', 'provider', $origin, [$profile], new OriginBudgetPolicy(600, 1, 2))],
        ));
        $targetId = DB::table('prc_source_targets')->where('provider_key', 'openai')->soleValue('id');
        ProxymaProviderFixtures::installTarget($targetId, $origin->value(), 'openai');
        config(['proxyma.policy.project_defaults' => [
            'route.allow_direct' => true,
            'timeout.connect_ms' => 10_000,
        ]]);

        $wire->respond('/v1/organization/costs', json_encode([
            'object' => 'page',
            'data' => [],
            'has_more' => false,
            'next_page' => null,
        ], JSON_THROW_ON_ERROR));

        $outbound = new OpenAiCostsOutbound(
            app(CallerOutbound::class),
            app(OutboundOperationRepository::class),
            app(ProcessTransaction::class),
            app(ProfileResolver::class),
            app(SourceCatalogRepository::class),
            $wire->policy(),
        );
        $client = new OpenAiCostsClient(origin: $origin->value(), transport: $outbound, timeoutSeconds: 3);
        $client->fetchDailyCosts('sk-admin-wire-secret', 1764547200, 1764633600);

        $operationRow = DB::table('pxm_operations')->orderByDesc('created_at')->first();
        expect($operationRow)->not->toBeNull()
            ->and((int) $operationRow->request_timeout_ms)->toBe(3000)
            ->and((int) $operationRow->connect_timeout_ms)->toBe(3000);
    } finally {
        $wire->stop();
        PermitFixtures::clean();
    }
});
