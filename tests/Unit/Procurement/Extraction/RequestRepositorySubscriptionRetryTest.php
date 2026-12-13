<?php

declare(strict_types=1);

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeSubscriptionRetryPlan(string $account, string $billingMode, ?string $billingTier = null): ProviderOperationPlan
{
    $pricing = new PricingSnapshot('USD', 'catalog/1', OperationPurpose::Generate, 256_000, 65_536, 0, true, 0, 0, 0, 0, 0, 0, 0, 'fixture', '2027-12-31T23:59:59Z');
    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(
            recipeHash: hash('sha256', 'recipe-'.$billingMode),
            inputHash: hash('sha256', 'input-'.$billingMode),
            purpose: OperationPurpose::Generate,
            semanticReaskOrdinal: 0,
            replayIntentId: (string) Str::uuid(),
        ),
        context: new PinnedLlmContext(
            provider: 'agenthub',
            account: $account,
            apiVersion: 'v1',
            model: 'grok-4.7',
            routePolicyVersion: 'agenthub/1',
            options: [
                'billing_mode' => $billingMode,
                'remote_account_id' => (string) Str::uuid(),
                'failover_policy' => 'none',
            ],
            thinking: ['effort' => 'medium'],
            billingMode: $billingMode,
            billingTier: $billingTier ?? ($billingMode === 'subscription_quota' ? 'subscription_pro' : 'paid_standard'),
        ),
        pricing: $pricing,
        consumerCorrelationId: (string) Str::uuid(),
        maxPhysicalAttempts: 3,
    );

    return $plan;
}

test('RequestRepository разрешает безопасный повтор после verified billed_error с cost=0 для subscription_quota, но сохраняет retry_charge_unproven для metered_api и non-zero cost', function (): void {
    $finance = app(FinancialReservationRepository::class);
    $requests = app(RequestRepository::class);

    $account = 'agenthub-sub-test';
    Provider::query()->updateOrCreate(
        ['code' => 'agenthub'],
        ['driver' => 'agenthub', 'transport_kind' => 'agenthub_gateway', 'is_active' => true, 'connection_config' => []],
    );
    $periodId = DB::transaction(static function () use ($finance, $account): string {
        $finance->configureAccount($account, 'USD', 1, '100.00000000', 'unit-test', 'test');

        return $finance->openPeriod($account, 'USD', now()->subDay()->toIso8601String(), now()->addDay()->toIso8601String(), '100.00000000');
    });

    // 1. subscription_quota + verified billed_error + cost=0.00000000 -> повтор разрешён (ordinal=2)
    $subPlan = makeSubscriptionRetryPlan($account, 'subscription_quota');
    $attempt1 = (string) Str::uuid();
    $attempt2 = (string) Str::uuid();
    $firstAuth = DB::transaction(fn () => $requests->authorize($subPlan, $attempt1, 1, $periodId, ProviderOperationIds::allocate()));
    DB::transaction(function () use ($requests, $firstAuth): void {
        $requests->claimFinancialLocked($firstAuth);
        $call = $requests->get($firstAuth->physicalCallId);
        $requests->acceptReceiptLocked(new VerifiedReceipt(
            $call,
            hash('sha256', 'timeout-receipt'),
            200,
            '{"error":"JobDeadline"}',
            new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'agenthub/1:subscription_quota'),
        ));
    });

    $secondAuth = DB::transaction(fn () => $requests->authorize($subPlan, $attempt2, 2, $periodId, ProviderOperationIds::allocate()));
    expect($secondAuth->logicalRequestId)->toBe($firstAuth->logicalRequestId)
        ->and($secondAuth->physicalCallId)->not->toBe($firstAuth->physicalCallId)
        ->and((int) DB::table('llm_provider_calls')->where('physical_call_id', $secondAuth->physicalCallId)->value('ordinal'))->toBe(2);

    // 2. metered_api + verified billed_error (даже при cost=0) -> retry_charge_unproven
    $meteredPlan = makeSubscriptionRetryPlan($account, 'metered_api');
    $mAuth = DB::transaction(fn () => $requests->authorize($meteredPlan, (string) Str::uuid(), 1, $periodId, ProviderOperationIds::allocate()));
    DB::transaction(function () use ($requests, $mAuth): void {
        $requests->claimFinancialLocked($mAuth);
        $call = $requests->get($mAuth->physicalCallId);
        $requests->acceptReceiptLocked(new VerifiedReceipt(
            $call,
            hash('sha256', 'metered-error'),
            200,
            '{"error":"upstream"}',
            new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'direct/1:metered_api'),
        ));
    });

    expect(fn () => DB::transaction(fn () => $requests->authorize($meteredPlan, (string) Str::uuid(), 2, $periodId, ProviderOperationIds::allocate())))
        ->toThrow(OperationDenied::class, 'retry_charge_unproven');

    // Нулевая квитанция не подтверждает тариф подписки.
    $unverified = makeSubscriptionRetryPlan($account, 'subscription_quota', 'unknown_unverified');
    $unknownAuth = DB::transaction(fn () => $requests->authorize($unverified, (string) Str::uuid(), 1, $periodId, ProviderOperationIds::allocate()));
    DB::transaction(function () use ($requests, $unknownAuth): void {
        $requests->claimFinancialLocked($unknownAuth);
        $requests->acceptReceiptLocked(new VerifiedReceipt(
            $requests->get($unknownAuth->physicalCallId),
            hash('sha256', 'unverified-sub'),
            200,
            '{"error":"JobDeadline"}',
            new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'agenthub/1:subscription_quota'),
        ));
    });
    expect(fn () => DB::transaction(fn () => $requests->authorize($unverified, (string) Str::uuid(), 2, $periodId, ProviderOperationIds::allocate())))
        ->toThrow(OperationDenied::class, 'banned_billing_tier');

    // 3. subscription_quota с ненулевым фактическим списанием: ControLlm отвергает саму квитанцию,
    //    деньги по подписке не списываются, и такая попытка не становится основанием для повтора.
    $nonzeroSubPlan = makeSubscriptionRetryPlan($account, 'subscription_quota');
    $nzAuth = DB::transaction(fn () => $requests->authorize($nonzeroSubPlan, (string) Str::uuid(), 1, $periodId, ProviderOperationIds::allocate()));
    expect(fn () => DB::transaction(function () use ($requests, $nzAuth): void {
        $requests->claimFinancialLocked($nzAuth);
        $call = $requests->get($nzAuth->physicalCallId);
        $requests->acceptReceiptLocked(new VerifiedReceipt(
            $call,
            hash('sha256', 'nonzero-sub'),
            200,
            '{"error":"paid_fallback"}',
            new ReceiptAssessment(ReceiptOutcome::BilledError, '0.01000000', 'agenthub/1:fallback_paid'),
        ));
    }))->toThrow(OperationDenied::class, 'subscription_quota_monetary_charge_prohibited');
    expect(DB::table('llm_provider_calls')->where('physical_call_id', $nzAuth->physicalCallId)->value('receipt_state'))->not->toBe('verified');
});
