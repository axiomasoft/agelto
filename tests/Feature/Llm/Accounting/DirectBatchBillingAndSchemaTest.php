<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Batch\DirectBatchBillingSummary;
use App\Services\Procurement\Extraction\Batch\DirectBatchBillingService;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Carbon\CarbonImmutable;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function insertDirectBatchLedgerRow(
    Provider $provider,
    string $accountId,
    string $periodId,
    string $upperBoundUsd,
    ?string $costActualUsd,
    CarbonImmutable $sentAt,
    string $reservationState,
    ?string $settledAmountUsd,
    string $outcome = 'success',
): void {
    $logicalId = (string) Str::uuid7();
    $physicalId = (string) Str::uuid7();
    $reservationId = (string) Str::uuid7();

    DB::transaction(static function () use (
        $logicalId,
        $physicalId,
        $reservationId,
        $provider,
        $accountId,
        $periodId,
        $upperBoundUsd,
        $costActualUsd,
        $sentAt,
        $reservationState,
        $settledAmountUsd,
        $outcome,
    ): void {
        DB::insert(
            'INSERT INTO llm_provider_requests
             (logical_request_id, logical_key, recipe_hash, input_hash, purpose, semantic_reask_ordinal, replay_intent_id, state, request_epoch, consumer_correlation_id, context_json, context_schema_version, max_physical_attempts)
             VALUES (?, decode(?, \'hex\'), decode(?, \'hex\'), decode(?, \'hex\'), \'generate\', 0, ?, \'completed\', 1, ?, \'{}\'::jsonb, 1, 3)',
            [
                $logicalId,
                hash('sha256', 'logical:'.$logicalId),
                hash('sha256', 'recipe:'.$logicalId),
                hash('sha256', 'input:'.$logicalId),
                (string) Str::uuid7(),
                'corr:'.$logicalId,
            ],
        );

        DB::insert(
            'INSERT INTO llm_provider_calls
             (physical_call_id, logical_request_id, ordinal, provider_id, account_id, api_surface, model, request_epoch, owner_attempt_id, owner_work_generation, send_authorization_token, send_claimed_at, sent_at, usage_status, cost_estimate, cost_actual, receipt_id, receipt_state, receipt_upload_key, receipt_disk, reservation_id, outcome)
             VALUES (?, ?, 1, ?, ?, \'v1\', \'gpt-4o-mini\', 1, ?, 1, ?, ?::timestamptz, ?::timestamptz, \'known\', ?, ?, ?, \'pending\', ?, \'local\', ?, ?)',
            [
                $physicalId,
                $logicalId,
                $provider->id,
                $accountId,
                (string) Str::uuid7(),
                (string) Str::uuid7(),
                $sentAt->toIso8601String(),
                $sentAt->toIso8601String(),
                $upperBoundUsd,
                $costActualUsd,
                (string) Str::uuid7(),
                'llm-receipts/v2/test/'.$physicalId.'.json.gz',
                $reservationId,
                $outcome,
            ],
        );

        DB::insert(
            'INSERT INTO llm_budget_reservations
             (id, operation_id, period_id, upper_bound, state, settled_amount, pricing_snapshot, pricing_snapshot_schema_version)
             VALUES (?, ?, ?, ?, ?, ?, \'{}\'::jsonb, 2)',
            [
                $reservationId,
                $physicalId,
                $periodId,
                $upperBoundUsd,
                $reservationState,
                $settledAmountUsd,
            ],
        );
    });
}

test('AnalysisProviderConnections не применяет фиксированную скидку для service_tier=batch', function (): void {
    config(['llm.credentials.openai' => 'sk-test-batch-key']);

    $provider = Provider::query()->firstOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'http', 'base_url' => 'https://api.openai.com', 'is_active' => true],
    );
    $accountId = 'oai-batch-no-discount-'.Str::lower(Str::random(6));
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'label' => 'Batch Test Account',
        'budget_account_id' => $accountId,
        'execution_via' => 'direct_api',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'credential_key' => 'openai',
        'status' => 'active',
        'locally_enabled' => true,
        'is_available_remote' => true,
    ]);
    $modelKey = 'gpt-4o-batch-test-'.Str::lower(Str::random(6));
    LlmModel::query()->create([
        'vendor' => 'openai',
        'model_key' => $modelKey,
        'display_name' => $modelKey,
        'complexity_tier' => 'medium',
        'context_window_tokens' => 128_000,
        'max_output_tokens' => 4096,
        'is_active' => true,
        'pricing' => [
            'currency' => 'USD',
            'input_per_1m' => 1_000_000,
            'output_per_1m' => 2_000_000,
            'thinking_per_1m' => 0,
            'batch_multiplier' => '0.5',
        ],
    ]);

    $context = new PinnedLlmContext(
        provider: 'openai',
        account: $accountId,
        apiVersion: 'v1',
        model: $modelKey,
        routePolicyVersion: 'v1',
        options: ['max_output_tokens' => 1024, 'service_tier' => 'batch'],
        thinking: [],
        catalogAccountId: $account->id,
    );

    $connection = app(AnalysisProviderConnections::class)->for($context);
    expect($connection->pricing->serviceTier)->toBe('batch')
        ->and($connection->pricing->tierMultiplier)->toBe('1.0');
});

test('DirectBatchBillingService идемпотентно пишет подтверждения и строго разделяет резерв, usage и биллинг', function (): void {
    $provider = Provider::query()->firstOrCreate(
        ['code' => 'openai'],
        ['driver' => 'openai', 'transport_kind' => 'http', 'base_url' => 'https://api.openai.com', 'is_active' => true],
    );
    $accountId = 'oai-billing-summary-'.Str::lower(Str::random(6));
    $budget = app(FinancialReservationRepository::class);
    $budget->configureAccount($accountId, 'USD', 1, null, 'test', 'direct batch billing test');
    $periodId = $budget->openPeriod($accountId, 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '1000.00000000');

    $from = CarbonImmutable::parse('2026-12-15T00:00:00Z');
    $to = CarbonImmutable::parse('2026-12-16T00:00:00Z');

    // One reserved call ($1.50 upper bound) + one settled call ($2.00 upper bound, $0.75 actual cost).
    insertDirectBatchLedgerRow($provider, $accountId, $periodId, '1.50000000', null, $from->addHours(1), 'reserved', null);
    insertDirectBatchLedgerRow($provider, $accountId, $periodId, '2.00000000', '0.75000000', $from->addHours(2), 'settled', '0.75000000');

    $service = app(DirectBatchBillingService::class);

    // Before confirmations: confirmedBillingMicros and deltaMicros must be null.
    $before = $service->summarizeForAccount('openai', $accountId, $from, $to, 'USD');
    expect($before)->toBeInstanceOf(DirectBatchBillingSummary::class)
        ->and($before->reservedUpperBoundMicros)->toBe(1_500_000)
        ->and($before->estimatedUsageCostMicros)->toBe(750_000)
        ->and($before->confirmedBillingMicros)->toBeNull()
        ->and($before->deltaMicros)->toBeNull()
        ->and($before->granularity)->toBe('account_period');

    $fingerprint = hash('sha256', 'costs-v1');
    $id1 = $service->recordConfirmedSpend(
        source: 'openai_costs_api',
        provider: 'openai',
        accountId: $accountId,
        projectId: null,
        periodStart: $from,
        periodEnd: $to,
        currency: 'USD',
        confirmedMicros: 400_000,
        importVersion: 1,
        importFingerprint: $fingerprint,
        details: ['bucket' => 'batch'],
    );
    $id2 = $service->recordConfirmedSpend(
        source: 'openai_costs_api',
        provider: 'openai',
        accountId: $accountId,
        projectId: null,
        periodStart: $from,
        periodEnd: $to,
        currency: 'USD',
        confirmedMicros: 400_000,
        importVersion: 1,
        importFingerprint: $fingerprint,
        details: ['bucket' => 'batch'],
    );
    expect($id2)->toBe($id1);

    $after = $service->summarizeForAccount('openai', $accountId, $from, $to, 'USD');
    expect($after->reservedUpperBoundMicros)->toBe(1_500_000)
        ->and($after->estimatedUsageCostMicros)->toBe(750_000)
        ->and($after->confirmedBillingMicros)->toBe(400_000)
        ->and($after->deltaMicros)->toBe(-350_000);

    // Newer import_version supersedes older estimate for the same period without double-counting.
    $service->recordConfirmedSpend(
        source: 'openai_costs_api',
        provider: 'openai',
        accountId: $accountId,
        projectId: null,
        periodStart: $from,
        periodEnd: $to,
        currency: 'USD',
        confirmedMicros: 420_000,
        importVersion: 2,
        importFingerprint: hash('sha256', 'costs-v2'),
    );
    $updated = $service->summarizeForAccount('openai', $accountId, $from, $to, 'USD');
    expect($updated->confirmedBillingMicros)->toBe(420_000)
        ->and($updated->deltaMicros)->toBe(-330_000);
});

test('prc_direct_batches гарантирует единственную collecting-партию на compatibility_key', function (): void {
    $key = hash('sha256', 'compat-unique-'.Str::random(8));
    $deadline = '2026-12-16T00:00:00Z';

    DB::insert(
        "INSERT INTO prc_direct_batches
         (id, compatibility_key, provider, account_id, model, api_version, origin, context_json, prompt_family, state, provider_deadline_at, work_wait_deadline_at, financial_recovery_deadline_at)
         VALUES (?, ?, 'openai', 'acc-1', 'gpt-4o-mini', 'v1', 'https://api.openai.com', '{}'::jsonb, 'rows:default:v1:abc', 'collecting', ?::timestamptz, ?::timestamptz, ?::timestamptz)",
        [(string) Str::uuid7(), $key, $deadline, $deadline, $deadline],
    );

    expect(fn () => DB::insert(
        "INSERT INTO prc_direct_batches
         (id, compatibility_key, provider, account_id, model, api_version, origin, context_json, prompt_family, state, provider_deadline_at, work_wait_deadline_at, financial_recovery_deadline_at)
         VALUES (?, ?, 'openai', 'acc-1', 'gpt-4o-mini', 'v1', 'https://api.openai.com', '{}'::jsonb, 'rows:default:v1:abc', 'collecting', ?::timestamptz, ?::timestamptz, ?::timestamptz)",
        [(string) Str::uuid7(), $key, $deadline, $deadline, $deadline],
    ))->toThrow(QueryException::class);
});
