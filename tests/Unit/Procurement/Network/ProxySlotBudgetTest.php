<?php

declare(strict_types=1);

use App\Services\Procurement\Network\BrowserProfileCapacity;
use App\Services\Procurement\Network\ProxySlotBudget;

test('при 16 слотах очередь браузера оставляет два места HTTP и AI', function (): void {
    $budget = new ProxySlotBudget(16, null);
    foreach (range(1, 14) as $slot) {
        $budget->held('cards');
    }

    expect($budget->take(browser: true))->toBeFalse()
        ->and($budget->take(browser: false))->toBeTrue()
        ->and($budget->take(browser: false))->toBeTrue()
        ->and($budget->take(browser: false))->toBeFalse();
});

test('занятый профиль в смежном пуле не блокирует обычный запрос', function (): void {
    $budget = new ProxySlotBudget(4, new BrowserProfileCapacity(1, ['listing', 'cards']));
    $budget->held('cards');

    expect($budget->take(browser: true))->toBeFalse()
        ->and($budget->take(browser: false))->toBeTrue();
});

test('независимый профиль допускает только одну передачу и учитывает общий предел', function (): void {
    $budget = new ProxySlotBudget(4, new BrowserProfileCapacity(1, ['listing']));
    $budget->held('cards');
    $budget->held(null);

    expect($budget->take(browser: true))->toBeTrue()
        ->and($budget->take(browser: true))->toBeFalse()
        ->and($budget->take(browser: false))->toBeTrue()
        ->and($budget->take(browser: false))->toBeFalse();
});

test('единственный слот получает первый совместимый кандидат', function (bool $first): void {
    $budget = new ProxySlotBudget(1, new BrowserProfileCapacity(1, ['listing']));

    expect($budget->take($first))->toBeTrue()
        ->and($budget->take(! $first))->toBeFalse();
})->with([true, false]);

test('при уменьшении ёмкости новых владельцев нет до освобождения слотов', function (): void {
    $budget = new ProxySlotBudget(1, null);
    $budget->held(null);
    $budget->held('cards');

    expect($budget->take(browser: true))->toBeFalse()
        ->and($budget->take(browser: false))->toBeFalse();
});
