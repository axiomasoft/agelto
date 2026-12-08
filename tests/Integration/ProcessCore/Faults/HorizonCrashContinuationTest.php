<?php

declare(strict_types=1);

use Tests\Support\ProcessCore\HorizonCrashScenarios;

pest()->group('delivery-and-daemon-lifecycle', 'claim-recovery-and-invariants', 'provider-and-worker-recovery', 'faults');

test('SIGKILL конкретного Horizon worker восстанавливает тот же work ID с одной accepted финализацией', function (string $boundary): void {
    HorizonCrashScenarios::sigkill($boundary);
})->with(['mid-range-checkpoint', 'commit-before-ack']);

test('SIGTERM Horizon разрешает завершить уже полученные bytes и остановить все его workers', function (): void {
    HorizonCrashScenarios::sigterm();
});
