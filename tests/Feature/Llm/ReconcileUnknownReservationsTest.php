<?php

declare(strict_types=1);

use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\FinancialFixtures;

use function Pest\Laravel\artisan;

/** Состояние «ответ провайдера неизвестен»: резерв удерживается, вызов отправлялся давно. */
function staleUnknownReservation(string $requestState = 'unknown', string $age = '48 hours'): string
{
    $period = FinancialFixtures::reset();
    [, , , , $operation] = FinancialFixtures::authorized($period);
    expect(FinancialFixtures::claim($operation))->toBeTrue();
    DB::update('UPDATE llm_provider_requests SET state=? WHERE logical_request_id=(SELECT logical_request_id FROM llm_provider_calls WHERE physical_call_id=?)', [$requestState, $operation->physicalCallId]);
    // Журнал вызовов неизменяем; возраст отправки состарим единственный раз на время теста, как в AdminSafetyRegressionTest.
    DB::statement('ALTER TABLE llm_provider_calls DISABLE TRIGGER llm_call_identity');
    DB::update('UPDATE llm_provider_calls SET send_claimed_at=clock_timestamp()-?::interval, sent_at=NULL WHERE physical_call_id=?', [$age, $operation->physicalCallId]);
    DB::statement('ALTER TABLE llm_provider_calls ENABLE TRIGGER llm_call_identity');

    return $operation->physicalCallId;
}

test('сухой прогон показывает подходящие резервы и ничего не меняет', function (): void {
    $callId = staleUnknownReservation();

    $result = app(RequestRepository::class)->releaseStaleUnknownReservations(24, 'tester', 'dry', dryRun: true);

    expect($result['matched'])->toBe(1)->and($result['released'])->toBe(0)->and($result['call_ids'])->toBe([$callId])
        ->and(bccomp($result['released_amount'], '0', 8))->toBe(1)
        ->and(DB::table('llm_budget_reservations')->sole()->state)->toBe('reserved')
        ->and(DB::table('llm_financial_actions')->where('action', 'release_stale_unknown_reserve')->count())->toBe(0);
});

test('устаревший неизвестный резерв освобождается с аудитом и пересчётом леджера', function (): void {
    $callId = staleUnknownReservation();
    $before = DB::table('llm_budget_periods')->sole();
    $upper = DB::table('llm_budget_reservations')->sole()->upper_bound;

    $result = app(RequestRepository::class)->releaseStaleUnknownReservations(24, 'cli:test', 'сверено с биллингом', accountId: ' fixture-account ');

    expect($result['matched'])->toBe(1)->and($result['released'])->toBe(1)->and($result['call_ids'])->toBe([$callId])
        ->and($result['released_amount'])->toBe(bcadd('0', (string) $upper, 8));
    $reservation = DB::table('llm_budget_reservations')->sole();
    expect($reservation->state)->toBe('settled')->and(bccomp((string) $reservation->settled_amount, '0', 8))->toBe(0)
        ->and(bccomp((string) DB::table('llm_budget_periods')->sole()->reserved, (string) $before->reserved, 8))->toBe(-1)
        ->and(DB::table('llm_provider_requests')->sole()->state)->toBe('abandoned_unknown');
    $action = DB::table('llm_financial_actions')->where('action', 'release_stale_unknown_reserve')->sole();
    expect($action->action)->toBe('release_stale_unknown_reserve')->and($action->actor)->toBe('cli:test')
        ->and($action->reason)->toBe('сверено с биллингом')->and($action->physical_call_id)->toBe($callId)
        ->and(json_decode((string) $action->details, true)['reservation_id'])->toBe($reservation->id);

    $again = app(RequestRepository::class)->releaseStaleUnknownReservations(24, 'cli:test', 'повтор');
    expect($again)->toMatchArray(['matched' => 0, 'released' => 0])->and(DB::table('llm_financial_actions')->where('action', 'release_stale_unknown_reserve')->count())->toBe(1);
});

test('свежие резервы и обычные состояния запроса не затрагиваются', function (string $state, string $age): void {
    staleUnknownReservation($state, $age);

    expect(app(RequestRepository::class)->releaseStaleUnknownReservations(24, 'a', 'r'))->toMatchArray(['matched' => 0, 'released' => 0])
        ->and(DB::table('llm_budget_reservations')->sole()->state)->toBe('reserved');
})->with([
    'свежий неизвестный' => ['unknown', '1 hour'],
    'старый, но ещё отправляется' => ['sending', '48 hours'],
]);

test('фильтр по счёту отбирает только резервы выбранного бюджетного счёта', function (): void {
    staleUnknownReservation('abandoned_unknown');
    $requests = app(RequestRepository::class);

    expect($requests->releaseStaleUnknownReservations(24, 'a', 'r', accountId: 'other-account')['matched'])->toBe(0)
        ->and($requests->releaseStaleUnknownReservations(24, 'a', 'r', accountId: 'fixture-account')['released'])->toBe(1);
});

test('освобождение требует корректный возраст, исполнителя и причину', function (): void {
    $requests = app(RequestRepository::class);

    expect(fn () => $requests->releaseStaleUnknownReservations(0, 'a', 'r'))->toThrow(InvalidArgumentException::class, 'olderThanHours')
        ->and(fn () => $requests->releaseStaleUnknownReservations(1, ' ', 'r'))->toThrow(InvalidArgumentException::class, 'actor and reason')
        ->and(fn () => $requests->releaseStaleUnknownReservations(1, 'a', ''))->toThrow(InvalidArgumentException::class, 'actor and reason');
});

test('команда сверки показывает сухой прогон и освобождает резервы с аудитом', function (): void {
    staleUnknownReservation();

    artisan('llm:reservations:reconcile', ['--dry-run' => true, '--account' => 'fixture-account'])
        ->expectsOutputToContain('DRY-RUN: matched=1, released=0')->assertSuccessful();
    expect(DB::table('llm_financial_actions')->where('action', 'release_stale_unknown_reserve')->count())->toBe(0);

    artisan('llm:reservations:reconcile', ['--older-than-hours' => 0, '--reason' => '  '])
        ->expectsOutputToContain('RECONCILED: matched=1, released=1')->assertSuccessful();
    expect(DB::table('llm_financial_actions')->where('action', 'release_stale_unknown_reserve')->sole())->toMatchObject([
        'actor' => 'cli:llm:reservations:reconcile',
        'reason' => 'Stale unknown reservation reconciled',
    ]);
});
