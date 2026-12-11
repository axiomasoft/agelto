<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Errors;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Prepare\DocKitFailure;
use PHPUnit\Framework\TestCase;

/** Общие инварианты всех типизированных отказов конвейера. */
final class ClassifiedFailureContractTest extends TestCase
{
    /** @var list<class-string<ClassifiedFailure>> */
    private const array FAILURES = [
        EisXmlParseFailure::class,
        DesktopTaskError::class,
        ArchiveViolation::class,
        DocKitFailure::class,
    ];

    public function test_every_failure_has_a_unique_traceable_code(): void
    {
        $codes = [];
        foreach (self::FAILURES as $enum) {
            $nodes = [];
            foreach ($enum::cases() as $case) {
                $code = FailureNode::code($case);
                self::assertMatchesRegularExpression('/^[a-z_]+\.[a-z0-9_]+$/', $code, $enum);
                self::assertArrayNotHasKey($code, $codes, "{$code} is declared twice");
                $codes[$code] = true;
                $nodes[$case->node()->value] = true;
                $case->recovery();
            }
            self::assertCount(1, $nodes, "{$enum} must belong to exactly one pipeline node");
        }
    }

    public function test_recovery_policy_examples_per_node(): void
    {
        self::assertSame('crawl.malformed', FailureNode::code(EisXmlParseFailure::Malformed));
        self::assertSame(FailureRecovery::Escalate, EisXmlParseFailure::UnexpectedSchema->recovery());
        self::assertSame('desktop_worker.max_bytes_exceeded', FailureNode::code(DesktopTaskError::MaxBytesExceeded));
        self::assertSame('archive.unsafe_path', FailureNode::code(ArchiveViolation::UnsafePath));
        self::assertSame(FailureRecovery::Retry, DocKitFailure::Timeout->recovery());
        self::assertFalse(FailureRecovery::Permanent->retryable());
        self::assertFalse(FailureRecovery::Escalate->retryable());
        self::assertTrue(FailureRecovery::RetryAfterPause->retryable());
    }
}
