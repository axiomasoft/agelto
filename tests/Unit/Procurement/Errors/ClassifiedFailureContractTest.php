<?php

declare(strict_types=1);

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Platforms\Eis\EisXmlParseFailure;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\DesktopTaskError;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Prepare\DocKitFailure;

/** Общие инварианты всех типизированных отказов конвейера. */
test('каждый типизированный отказ имеет уникальный трассируемый код одного узла', function (): void {
    /** @var list<class-string<ClassifiedFailure>> $failures */
    $failures = [
        EisXmlParseFailure::class,
        DesktopTaskError::class,
        ArchiveViolation::class,
        DocKitFailure::class,
    ];

    $codes = [];
    foreach ($failures as $enum) {
        $nodes = [];
        foreach ($enum::cases() as $case) {
            $code = FailureNode::code($case);
            expect($code)->toMatch('/^[a-z_]+\.[a-z0-9_]+$/')
                ->and($codes)->not->toHaveKey($code);
            $codes[$code] = true;
            $nodes[$case->node()->value] = true;
            $case->recovery();
        }
        expect($nodes)->toHaveCount(1);
    }
});

test('политика восстановления согласована по узлам конвейера', function (): void {
    expect(FailureNode::code(EisXmlParseFailure::Malformed))->toBe('crawl.malformed')
        ->and(EisXmlParseFailure::UnexpectedSchema->recovery())->toBe(FailureRecovery::Escalate)
        ->and(FailureNode::code(DesktopTaskError::MaxBytesExceeded))->toBe('desktop_worker.max_bytes_exceeded')
        ->and(FailureNode::code(ArchiveViolation::UnsafePath))->toBe('archive.unsafe_path')
        ->and(DocKitFailure::Timeout->recovery())->toBe(FailureRecovery::Retry)
        ->and(FailureRecovery::Permanent->retryable())->toBeFalse()
        ->and(FailureRecovery::Escalate->retryable())->toBeFalse()
        ->and(FailureRecovery::RetryAfterPause->retryable())->toBeTrue();
});
