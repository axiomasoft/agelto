<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Document;

use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureRecovery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesktopTaskErrorTest extends TestCase
{
    /** @return iterable<string, array{string, FailureRecovery}> */
    public static function codes(): iterable
    {
        yield 'oversized file' => ['max_bytes_exceeded', FailureRecovery::Permanent];
        yield 'missing document' => ['http_404', FailureRecovery::Permanent];
        yield 'removed document' => ['http_410', FailureRecovery::Permanent];
        yield 'foreign redirect' => ['redirect_disallowed', FailureRecovery::Permanent];
        yield 'lost lease' => ['lease_expired', FailureRecovery::Permanent];
        yield 'anubis page' => ['anubis_blocked', FailureRecovery::RetryAfterPause];
        yield 'throttled' => ['http_429', FailureRecovery::RetryAfterPause];
        yield 'forbidden' => ['http_403', FailureRecovery::RetryAfterPause];
        yield 'browser crash' => ['source_unavailable', FailureRecovery::Retry];
        yield 'cold varnish cache' => ['varnish_empty', FailureRecovery::Retry];
        yield 'binary instead of csv' => ['invalid_csv_payload', FailureRecovery::Retry];
        yield 'gateway error' => ['http_502', FailureRecovery::Retry];
        yield 'unknown worker code' => ['tier2_staging_move_failed', FailureRecovery::Retry];
    }

    #[DataProvider('codes')]
    public function test_error_codes_map_to_recovery(string $code, FailureRecovery $expected): void
    {
        self::assertSame($expected, DesktopTaskError::recoveryOf($code));
    }

    public function test_permanent_codes_are_never_requeued_even_if_worker_asks(): void
    {
        // Старые воркеры отправляли max_bytes_exceeded с retryable=true и тратили все попытки.
        self::assertFalse(DesktopTaskError::shouldRequeue('max_bytes_exceeded', true));
        self::assertFalse(DesktopTaskError::shouldRequeue('http_404', true));
        self::assertTrue(DesktopTaskError::shouldRequeue('anubis_blocked', true));
        self::assertTrue(DesktopTaskError::shouldRequeue('source_unavailable', true));
        self::assertFalse(DesktopTaskError::shouldRequeue('source_unavailable', false));
    }
}
