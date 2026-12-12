<?php

declare(strict_types=1);

use Tests\Support\ProcessCore\HorizonCrashScenarios;

pest()->group('delivery-and-daemon-lifecycle', 'claim-recovery-and-invariants', 'provider-and-worker-recovery', 'faults');

test('SIGKILL конкретного Horizon worker восстанавливает тот же work ID с одной accepted финализацией', function (string $boundary): void {
    HorizonCrashScenarios::sigkill($boundary);
})->with(['before-send', 'sent-intent-before-wire']);
