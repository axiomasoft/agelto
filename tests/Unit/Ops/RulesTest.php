<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Governance\DaemonHealth;
use App\Services\Ops\Checks\Rules;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Severity;
use App\Services\Ops\Data\Status;
use Carbon\CarbonImmutable;

it('applies disk hysteresis and inclusive thresholds', function (int $used, Status $status, ?Severity $severity): void {
    $result = (new Rules(CarbonImmutable::now(), new Policy))->disk(100, 100 - $used);
    expect($result->status)->toBe($status)->and($result->severity)->toBe($severity);
})->with([
    [81, Status::Ok, null],
    [82, Status::Suppressed, null],
    [85, Status::Breach, Severity::Warning],
    [89, Status::Breach, Severity::Warning],
    [90, Status::Breach, Severity::Critical],
]);

it('separates unavailable storage and daemon states by stable scope', function (): void {
    $rules = new Rules(CarbonImmutable::now(), new Policy);
    $down = $rules->daemon('relay', DaemonHealth::Down);
    $degraded = $rules->daemon('relay', DaemonHealth::Degraded);
    expect($rules->disk(false, 0)->status)->toBe(Status::Unknown)
        ->and($down->severity)->toBe(Severity::Critical)
        ->and($degraded->severity)->toBe(Severity::Warning)
        ->and($down->fingerprint('prod'))->toBe($degraded->fingerprint('prod'))
        ->and($down->fingerprint('prod') !== $down->fingerprint('staging'))->toBeTrue()
        ->and($down->fingerprint('prod') !== $rules->daemon('feed', DaemonHealth::Down)->fingerprint('prod'))->toBeTrue()
        ->and($rules->daemon('feed', DaemonHealth::Healthy)->status)->toBe(Status::Ok);
});

it('distinguishes paused work, stalled work and a missing consumer', function (): void {
    $rules = new Rules(CarbonImmutable::now(), new Policy);
    [$missing, $stalled] = $rules->queue('prepare', 'redis:prepare', 'unconsumed_queue', 1, false, 3600);
    expect($missing->severity)->toBe(Severity::Critical)
        ->and($missing->confirmations(new Policy))->toBe(2)
        ->and($stalled->status)->toBe(Status::Suppressed)
        ->and($rules->queue('prepare', 'redis:prepare', 'paused', 0, false, 0)[0]->status)->toBe(Status::Suppressed)
        ->and($rules->queue('prepare', 'redis:prepare', 'stalled_progress', 1, true, 3600)[1]->severity)->toBe(Severity::Warning)
        ->and($rules->hold('prepare', 'v2', true)->severity)->toBe(Severity::Critical)
        ->and($rules->hold('prepare', 'v2', false)->status)->toBe(Status::Ok);
});

it('requires a full window of eligible extraction input and zero estimates', function (): void {
    $at = CarbonImmutable::parse('2026-12-18T12:00:00Z');
    $rules = new Rules($at, new Policy);
    $since = $at->subMinutes(30)->getTimestamp();
    $zero = $rules->estimates(10, 12, 0, $since, 15, 3);
    expect($zero->severity)->toBe(Severity::Critical)
        ->and($zero->confirmations(new Policy(confirm: 1)))->toBe(2)
        ->and($rules->estimates(9, 12, 0, $since, 0, 0)->status)->toBe(Status::Suppressed)
        ->and($rules->estimates(10, 12, 0, null, 0, 0)->status)->toBe(Status::Suppressed)
        ->and($rules->estimates(10, 12, 0, $since + 1, 0, 0)->status)->toBe(Status::Suppressed)
        ->and($rules->estimates(10, 12, 1, $since, 1, 1)->status)->toBe(Status::Ok);
});
