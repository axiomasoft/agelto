<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Document;

use App\Enums\Procurement\Document\DesktopTaskFailureClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesktopTaskFailureClassTest extends TestCase
{
    /** @return iterable<string, array{string, DesktopTaskFailureClass}> */
    public static function codes(): iterable
    {
        yield 'oversized file' => ['max_bytes_exceeded', DesktopTaskFailureClass::Permanent];
        yield 'missing document' => ['http_404', DesktopTaskFailureClass::Permanent];
        yield 'removed document' => ['http_410', DesktopTaskFailureClass::Permanent];
        yield 'foreign redirect' => ['redirect_disallowed', DesktopTaskFailureClass::Permanent];
        yield 'anubis page' => ['anubis_blocked', DesktopTaskFailureClass::RateLimited];
        yield 'throttled' => ['http_429', DesktopTaskFailureClass::RateLimited];
        yield 'forbidden' => ['http_403', DesktopTaskFailureClass::RateLimited];
        yield 'browser crash' => ['source_unavailable', DesktopTaskFailureClass::Transient];
        yield 'cold varnish cache' => ['varnish_empty', DesktopTaskFailureClass::Transient];
        yield 'gateway error' => ['http_502', DesktopTaskFailureClass::Transient];
        yield 'unknown worker code' => ['tier2_staging_move_failed', DesktopTaskFailureClass::Transient];
    }

    #[DataProvider('codes')]
    public function test_error_codes_are_classified(string $code, DesktopTaskFailureClass $expected): void
    {
        self::assertSame($expected, DesktopTaskFailureClass::of($code));
    }

    public function test_permanent_codes_are_never_requeued_even_if_worker_asks(): void
    {
        // Старые воркеры отправляли max_bytes_exceeded с retryable=true и тратили все попытки.
        self::assertFalse(DesktopTaskFailureClass::shouldRequeue('max_bytes_exceeded', true));
        self::assertFalse(DesktopTaskFailureClass::shouldRequeue('http_404', true));
        self::assertTrue(DesktopTaskFailureClass::shouldRequeue('anubis_blocked', true));
        self::assertTrue(DesktopTaskFailureClass::shouldRequeue('source_unavailable', true));
        self::assertFalse(DesktopTaskFailureClass::shouldRequeue('source_unavailable', false));
    }
}
