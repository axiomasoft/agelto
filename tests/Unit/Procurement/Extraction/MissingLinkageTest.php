<?php

declare(strict_types=1);

use App\Services\Procurement\Analysis\Recovery\LogicalRetry;
use App\Services\Procurement\Analysis\Recovery\MissingLinkage;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Str;

test('missing_linkage needs three stable observations and a known elapsed window', function (): void {
    expect((new MissingLinkage(2, 90000, 900))->cold())->toBeFalse()
        ->and((new MissingLinkage(3, 90000, null))->cold())->toBeFalse()
        ->and((new MissingLinkage(3, 899, 900))->cold())->toBeFalse()
        ->and((new MissingLinkage(3, 899, 900))->delay('work'))->toBe(1)
        ->and((new MissingLinkage(3, 900, 900))->cold())->toBeTrue();
});

test('one thousand stable missing calls back off deterministically within six hours', function (): void {
    foreach ([1 => 30, 2 => 120, 3 => 600, 4 => 3600, 5 => 21600, 100 => 21600] as $checks => $base) {
        $policy = new MissingLinkage($checks, 90000, 900);
        $delays = array_map(fn (int $id): int => $policy->delay((string) $id), range(1, 1000));
        expect(min($delays))->toBeGreaterThanOrEqual($base === 21600 ? 17280 : $base)
            ->and(count(array_unique($delays)))->toBeGreaterThan(1)
            ->and(max($delays))->toBeLessThanOrEqual(min(21600, $base * 1.2))
            ->and($delays[0])->toBe($policy->delay('1'));
    }
});

test('logical retry keeps the exact target and cannot reuse its source intent', function (): void {
    $source = new RequestIdentity(hash('sha256', 'recipe'), hash('sha256', 'input'), OperationPurpose::Generate,
        1, (string) Str::uuid(), 'rows', 'window:4');
    $retry = LogicalRetry::withIntent($source, (string) Str::uuid());
    expect($retry->logicalKey)->not->toBe($source->logicalKey)
        ->and($retry->taskPurpose)->toBe('rows')
        ->and($retry->targetIdentity)->toBe('window:4')
        ->and($retry->semanticReaskOrdinal)->toBe(1)
        ->and(fn () => LogicalRetry::withIntent($source, $source->replayIntentId))->toThrow(OperationDenied::class);
});
