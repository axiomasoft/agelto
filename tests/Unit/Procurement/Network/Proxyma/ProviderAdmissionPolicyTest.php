<?php

declare(strict_types=1);

use App\Services\Procurement\Proxyma\Caller\ProviderAdmissionPolicy;
use ControLlm\Domain\Enums\ProviderSendDenial;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Admission\DemandWait;
use Proxyma\Domain\Admission\QueueLimits;
use Proxyma\Domain\Execution\RetryAt;

test('ожидание Proxyma сохраняет причину и точный срок повтора для ControLlm', function (string $reason, ProviderSendDenial $denial, bool $inline): void {
    $wait = new DemandWait($reason, new RetryAt(new DateTimeImmutable('2030-01-02T03:04:05.123456Z')));
    $result = ProviderAdmissionPolicy::deferred($wait, $wait->retryAt->value->modify('-1 second'));

    expect(ProviderAdmissionPolicy::canWaitInline($wait))->toBe($inline)
        ->and($result->denial)->toBe($denial)
        ->and($result->retryAt)->toBe($wait->retryAt->value)
        ->and($result->transport)->toBeNull();
})->with([
    ['capacity_wait', ProviderSendDenial::CapacityWait, false],
    ['fifo_predecessor', ProviderSendDenial::CapacityWait, false],
    ['fifo_predecessor_wait', ProviderSendDenial::CapacityWait, false],
    ['fifo_skip_bound', ProviderSendDenial::CapacityWait, false],
    ['queue_full', ProviderSendDenial::CapacityWait, false],
    ['quota_exhausted', ProviderSendDenial::Financial, false],
    ['quota_window_wait', ProviderSendDenial::Financial, false],
    ['slice_exhausted', ProviderSendDenial::SliceExhausted, false],
    ['work_budget_exhausted', ProviderSendDenial::SliceExhausted, false],
    ['rate_wait', ProviderSendDenial::RateLimit, true],
    ['budget_wait', ProviderSendDenial::RateLimit, true],
    ['unexpected_wait', ProviderSendDenial::RateLimit, false],
]);

test('таймаут провайдера сохраняет запас и отклоняет слишком короткий билет', function (): void {
    $limits = new QueueLimits(ticketTtlMs: 20_000);
    expect(ProviderAdmissionPolicy::transferMs($limits, 10_000, 15_000, 'provider_timeout_unfit'))->toBe(4_000)
        ->and(ProviderAdmissionPolicy::transferMs($limits, 3_000, 15_000, 'reservation_deadline'))->toBe(3_000)
        ->and(fn () => ProviderAdmissionPolicy::transferMs($limits, 3_000, 19_000, 'reservation_deadline'))->toThrow(AdmissionRejected::class);
});

test('просроченный срок повтора не создаёт мгновенный цикл ожидания', function (string $reason, string $offset): void {
    $now = new DateTimeImmutable('2030-01-02T03:04:05.123456Z');
    $expired = new DemandWait($reason, new RetryAt($now->modify($offset)));
    $next = ProviderAdmissionPolicy::futureWait($expired, $now);
    expect($next->retryAt->value)->toEqual($now->modify('+1 second'))
        ->and($next->reason)->toBe($expired->reason)
        ->and(ProviderAdmissionPolicy::deferred($expired, $now)->retryAt)->toEqual($next->retryAt->value)
        ->and(ProviderAdmissionPolicy::futureWait($next, $now))->toBe($next);
})->with([
    ['budget_wait', '-1 second'],
    ['rate_wait', '+0 seconds'],
    ['fifo_predecessor', '-1 second'],
]);
