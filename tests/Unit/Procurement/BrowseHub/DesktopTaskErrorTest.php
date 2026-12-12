<?php

declare(strict_types=1);

use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;

test('коды ошибок desktop-worker сопоставляются с политикой восстановления', function (string $code, FailureRecovery $expected): void {
    expect(DesktopTaskError::recoveryOf($code))->toBe($expected);
})->with([
    'oversized file' => ['max_bytes_exceeded', FailureRecovery::Permanent],
    'missing document' => ['http_404', FailureRecovery::Permanent],
    'removed document' => ['http_410', FailureRecovery::Permanent],
    'foreign redirect' => ['redirect_disallowed', FailureRecovery::Permanent],
    'lost lease' => ['lease_expired', FailureRecovery::Permanent],
    'anubis page' => ['anubis_blocked', FailureRecovery::RetryAfterPause],
    'antibot page' => ['antibot_blocked', FailureRecovery::RetryAfterPause],
    'throttled' => ['http_429', FailureRecovery::RetryAfterPause],
    'forbidden' => ['http_403', FailureRecovery::RetryAfterPause],
    'browser crash' => ['source_unavailable', FailureRecovery::Retry],
    'cold varnish cache' => ['varnish_empty', FailureRecovery::Retry],
    'binary instead of csv' => ['invalid_csv_payload', FailureRecovery::Retry],
    'gateway error' => ['http_502', FailureRecovery::Retry],
    'unknown worker code' => ['tier2_staging_move_failed', FailureRecovery::Retry],
]);

test('постоянные коды никогда не переочередяются даже при retryable=true от воркера', function (): void {
    // Старые воркеры отправляли max_bytes_exceeded с retryable=true и тратили все попытки.
    expect(DesktopTaskError::shouldRequeue('max_bytes_exceeded', true))->toBeFalse()
        ->and(DesktopTaskError::shouldRequeue('http_404', true))->toBeFalse()
        ->and(DesktopTaskError::shouldRequeue('anubis_blocked', true))->toBeTrue()
        ->and(DesktopTaskError::shouldRequeue('source_unavailable', true))->toBeTrue()
        ->and(DesktopTaskError::shouldRequeue('source_unavailable', false))->toBeFalse();
});
