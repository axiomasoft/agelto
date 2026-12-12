<?php

declare(strict_types=1);

use App\Services\Procurement\Analyzers\Estimate\Eval\EvalRowMatcher;

test('вставка до дублей сохраняет порядок строк и значения без нормализации результата', function (): void {
    $gold = [
        ['row_index' => 1, 'name' => str_repeat('Работа ', 250)],
        ['row_index' => 1, 'name' => 'Монтаж', 'code' => 'ABC'],
        ['row_index' => 1, 'name' => 'Монтаж', 'code' => 'ABC'],
    ];
    $predicted = [
        ['row_index' => 2, 'name' => 'Заголовок'],
        $gold[0],
        ['row_index' => 3, 'name' => '  МОНТАЖ ', 'code' => 'abc'],
        $gold[2],
    ];
    $aligned = (new EvalRowMatcher)->alignRows([['rows' => $gold]], [['rows' => $predicted]], [
        ['slot' => 1, 'gold_index' => 0, 'predicted_index' => 0, 'rule' => null],
    ]);

    expect(array_values($aligned['gold']))->toBe($gold)
        ->and(array_values($aligned['predicted']))->toBe($predicted)
        ->and(array_keys(array_intersect_key($aligned['gold'], $aligned['predicted'])))
        ->toBe(['1:1', 'duplicate:2:1:1', 'duplicate:3:1:1']);
});

test('крупный пропуск сохраняет обе стороны и сопоставляет только однозначные строки', function (bool $reverse): void {
    $short = array_map(static fn (int $number): array => [
        'row_index' => $number, 'source_position_number' => (string) $number, 'name' => 'Монтаж',
    ], range(1, 1000));
    $long = [
        ...array_slice($short, 0, 500),
        ...array_fill(0, 9000, $short[499]),
        ...array_slice($short, 500),
    ];
    [$gold, $predicted] = $reverse ? [$long, $short] : [$short, $long];
    $aligned = (new EvalRowMatcher)->alignRows([['rows' => $gold]], [['rows' => $predicted]], [
        ['slot' => 1, 'gold_index' => 0, 'predicted_index' => 0, 'rule' => null],
    ]);
    $matches = array_intersect_key($aligned['gold'], $aligned['predicted']);

    expect(array_values($aligned['gold']))->toBe($gold)
        ->and(array_values($aligned['predicted']))->toBe($predicted)
        ->and($matches)->toHaveCount(999)
        ->and(isset($matches['1:500']))->toBeFalse()
        ->and($matches['1:1000'])->toBe($short[999]);
})->with([true, false]);
