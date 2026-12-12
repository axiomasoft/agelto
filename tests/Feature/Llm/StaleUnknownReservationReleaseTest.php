<?php

declare(strict_types=1);

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Configuration\LoggingOptions;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\StaleReservationRelease;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;

/** @return numeric-string */
function staleLedgerAmount(string $table, string $column, string $id): string
{
    $value = DB::table($table)->where('id', $id)->value($column);

    return FinancialAmount::normalize(is_string($value) ? $value : throw new LogicException("{$table}.{$column} is not numeric."));
}

function staleUnknownCall(string $period, string $seed, int $ageHours): AuthorizedProviderOperation
{
    app()->instance(LoggingOptions::class, new LoggingOptions);
    Log::spy();
    $requests = app(RequestRepository::class);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(hash('sha256', 'stale-recipe'), hash('sha256', $seed), OperationPurpose::Generate, 0, '11111111-1111-4111-8111-111111111111'),
        new PinnedLlmContext('fixture-provider', 'fixture-account', 'v1', 'fixture-model', 'policy/1', [], []),
        FinancialFixtures::pricing(),
        'stale:'.$seed,
    );
    $operation = DB::transaction(fn (): AuthorizedProviderOperation => $requests->authorize($plan, LedgerFixtures::uuid()->value, 1, $period));
    expect(FinancialFixtures::claim($operation))->toBeTrue();
    DB::transaction(fn () => $requests->interruptLocked($requests->get($operation->physicalCallId)));
    DB::update('UPDATE llm_provider_calls SET sent_at = clock_timestamp() - make_interval(hours => ?) WHERE physical_call_id = ?',
        [$ageHours, $operation->physicalCallId]);
    expect($requests->get($operation->physicalCallId)->requestState)->toBe('unknown');

    return $operation;
}

test('сброс зависших unknown-резервов идёт по каноническим блокировкам и двигает балансы дельтой, а не снимком', function (): void {
    $period = FinancialFixtures::reset();
    $provider = Provider::query()->where('code', 'fixture-provider')->sole();
    $account = LlmAccount::query()->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'stale-release',
        'credential_key' => 'fixture-provider',
        'budget_account_id' => 'fixture-account',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'credit_deposited_micros' => 100_000_000,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $stale = staleUnknownCall($period, 'stale', 30);
    $fresh = staleUnknownCall($period, 'fresh', 1);
    $bound = staleLedgerAmount('llm_budget_reservations', 'upper_bound', $stale->reservationId);
    $boundMicros = CostMath::usdStringToMicros($bound);

    // Остаток, учтённый вне этих резервов (другой поток, другая модель учёта), снимок SUM(open) его бы затёр.
    $account->forceFill(['ledger_reserved_micros' => $boundMicros * 2 + 7_000_000])->save();
    $periodReservedBefore = staleLedgerAmount('llm_budget_periods', 'reserved', $period);

    $requests = app(RequestRepository::class);
    $dry = $requests->releaseStaleUnknownReservations(24, 'test', 'dry run', dryRun: true);
    expect($dry['matched'])->toBe(1)->and($dry['released'])->toBe(0)->and($dry['call_ids'])->toBe([$stale->physicalCallId]);

    $result = $requests->releaseStaleUnknownReservations(24, 'test', 'reconcile against provider costs', accountId: 'fixture-account');
    Log::shouldHaveReceived('info')->once()->with('llm.reservation.stale_unknown_release', Mockery::on(
        static fn (array $context): bool => $context['outcome'] === StaleReservationRelease::Released->value
            && $context['physical_call_id'] === $stale->physicalCallId && $context['reservation_id'] === $stale->reservationId,
    ));

    expect($result['released'])->toBe(1)
        ->and(DB::table('llm_budget_reservations')->where('id', $stale->reservationId)->value('state'))->toBe('settled')
        ->and(DB::table('llm_budget_reservations')->where('id', $fresh->reservationId)->value('state'))->toBe('reserved')
        ->and($requests->get($stale->physicalCallId)->requestState)->toBe('abandoned_unknown')
        ->and($requests->get($fresh->physicalCallId)->requestState)->toBe('unknown')
        ->and(bcsub($periodReservedBefore, staleLedgerAmount('llm_budget_periods', 'reserved', $period), 8))
        ->toBe($bound)
        ->and($account->refresh()->ledger_reserved_micros)->toBe($boundMicros + 7_000_000)
        ->and(DB::table('llm_financial_actions')->where('physical_call_id', $stale->physicalCallId)
            ->where('action', 'release_stale_unknown_reserve')->count())->toBe(1);

    // Повторный запуск идемпотентен: резерв уже закрыт, балансы не двигаются второй раз.
    $again = $requests->releaseStaleUnknownReservations(24, 'test', 'second pass');
    expect($again['matched'])->toBe(0)->and($again['released'])->toBe(0)
        ->and($account->refresh()->ledger_reserved_micros)->toBe($boundMicros + 7_000_000);
});

test('консервативно урегулированный unknown-вызов не освобождается и не меняет балансы', function (): void {
    $period = FinancialFixtures::reset();
    $stale = staleUnknownCall($period, 'raced', 30);
    $requests = app(RequestRepository::class);
    $call = $requests->get($stale->physicalCallId);
    $periodReservedBefore = staleLedgerAmount('llm_budget_periods', 'reserved', $period);

    $requests->abandon($call, 'operator', 'conservative settle', conservativelySettle: true);
    $result = $requests->releaseStaleUnknownReservations(24, 'test', 'after settle');

    expect($result['released'])->toBe(0)
        ->and(DB::table('llm_budget_reservations')->where('id', $stale->reservationId)->value('settled_amount'))
        ->toEqual(DB::table('llm_budget_reservations')->where('id', $stale->reservationId)->value('upper_bound'))
        ->and(bcsub($periodReservedBefore, staleLedgerAmount('llm_budget_periods', 'reserved', $period), 8))
        ->toBe(staleLedgerAmount('llm_budget_reservations', 'upper_bound', $stale->reservationId));
});
