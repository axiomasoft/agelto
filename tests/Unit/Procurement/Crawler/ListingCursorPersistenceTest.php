<?php

declare(strict_types=1);

use App\Dto\Procurement\Crawler\ListingCursor;
use App\Dto\Procurement\Crawler\RecoveryScope;

test('курсор сохраняет область восстановления и продвигает блок без изменения исходного значения', function (): void {
    $original = ListingCursor::fromArray([
        'blockFrom' => 101, 'day' => '2026-02-01', 'priceStack' => ['0:100', '100:200'],
        'reachedKnown' => false, 'dateField' => 'update', 'lastDedupSignature' => 'first',
        'blocksInInterval' => 2,
    ]);
    $scope = new RecoveryScope(42, ['region' => '77']);
    $ready = $original->withRecoveryScope($scope)->withReachedKnown();
    $next = $ready->afterFreshBlock(100, 'next');

    expect($original->blockFrom)->toBe(101)
        ->and($original->recoveryScope)->toBeNull()
        ->and($ready->reachedKnown)->toBeTrue()
        ->and($next->blockFrom)->toBe(201)
        ->and($next->reachedKnown)->toBeFalse()
        ->and($next->lastDedupSignature)->toBe('next')
        ->and($next->recoveryScope)->toBe(['freshCrawlerId' => 42, 'filter' => ['region' => '77']])
        ->and(ListingCursor::fromArray($next->toArray()))->toEqual($next);
});

test('пустой курсор получает безопасные значения по умолчанию', function (): void {
    expect(ListingCursor::fromArray([])->toArray())->toBe([
        'blockFrom' => 1, 'day' => null, 'priceStack' => null, 'reachedKnown' => false,
        'dateField' => null, 'lastDedupSignature' => null, 'blocksInInterval' => 0, 'recoveryScope' => null,
    ]);
});

test('повреждённые поля курсора отклоняются при восстановлении', function (array $input, string $message): void {
    expect(fn () => ListingCursor::fromArray($input))->toThrow(UnexpectedValueException::class, $message);
})->with([
    [['blockFrom' => '1'], 'blockFrom'],
    [['blocksInInterval' => 1.5], 'blocksInInterval'],
    [['day' => 12], 'day'],
    [['lastDedupSignature' => false], 'lastDedupSignature'],
    [['priceStack' => '0:100'], 'priceStack'],
    [['priceStack' => ['0:100', 2]], 'priceStack'],
    [['dateField' => 'other'], 'dateField'],
    [['recoveryScope' => '42'], 'recoveryScope'],
]);
