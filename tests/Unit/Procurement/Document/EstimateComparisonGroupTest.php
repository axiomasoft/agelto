<?php

declare(strict_types=1);

use App\Repositories\Procurement\Estimate\Dedup\EstimateSiblingRepository;
use App\Services\Procurement\Document\Dedup\EstimateComparisonGroup;
use App\Services\Procurement\Document\Dedup\EstimateSiblingMatcher;

test('одинаковая сумма не объединяет несовместимые объёмы и сметы одного документа', function (): void {
    $candidates = [];
    foreach (range(0, 9) as $rows) {
        foreach ([1, 2] as $document) {
            $candidates[] = ['id' => count($candidates) + 1, 'priority' => 1, 'total_amount' => '200.00',
                'rows' => $rows, 'document_id' => $rows === 9 ? 1 : $document];
        }
    }

    // Вместо одной группы из 20 смет (190 возможных пар) остаются 9 независимых пар.
    $groups = iterator_to_array(EstimateComparisonGroup::partition(array_reverse($candidates)));
    expect($groups)->toHaveCount(9);
    foreach ($groups as $rows => $group) {
        expect(array_column($group->candidates, 'rows'))->toBe([$rows, $rows])
            ->and($group->allWithinTolerance)->toBeTrue();
    }
});

test('разрешение на сравнение всей группы требует совместимости обоих краёв', function (array $rows, array $amounts, bool $allMatch): void {
    $candidates = [];
    foreach ($rows as $i => $count) {
        $candidates[] = ['id' => $i, 'priority' => 1, 'total_amount' => $amounts[$i], 'rows' => $count, 'document_id' => $i];
    }

    $groups = iterator_to_array(EstimateComparisonGroup::partition($candidates));
    expect($groups)->toHaveCount(1)
        ->and($groups[0]->allWithinTolerance)->toBe($allMatch);
})->with([
    'нетранзитивные суммы' => [[100, 100, 100], ['0', '0.05', '-0.05'], false],
    'нетранзитивные объёмы' => [[49, 51, 50], ['10', '10', '10'], false],
    'усечение доли до шести знаков' => [[980000, 1000001], ['-999999999999999999.05', '-999999999999999999.00'], true],
    'пятый знак не разрывает совпадающую пару' => [[100, 100, 100], ['100.00009', '100.00000', '100.05010'], false],
    'пятый знак не открывает быстрый путь при несовпадающих краях' => [[100, 100, 100, 100], ['100.00009', '100.00000', '100.05000', '100.05010'], false],
]);

test('сопоставление с суммами точнее четырёх знаков совпадает с точным сравнением', function (): void {
    $matcher = new EstimateSiblingMatcher(new EstimateSiblingRepository);
    $candidates = [
        ['id' => 1, 'document_id' => 1, 'total_amount' => '100.00009', 'rows' => 100, 'priority' => 2],
        ['id' => 2, 'document_id' => 2, 'total_amount' => '100.00000', 'rows' => 100, 'priority' => 1],
        ['id' => 3, 'document_id' => 3, 'total_amount' => '100.05000', 'rows' => 100, 'priority' => 3],
        ['id' => 4, 'document_id' => 4, 'total_amount' => '100.05010', 'rows' => 100, 'priority' => 4],
    ];

    // 100.00000 (prio 1) поглощает 100.00009 и 100.05000, но не 100.05010 (разница 0.0501).
    expect($matcher->match($candidates, unnumbered: false))->toBe([1 => 2, 3 => 2]);

    // Если канон — 100.00009 (prio 1), он совпадает и с 100.00000, и с 100.05010 (bcsub = -0.0500).
    $promoted = [
        ['id' => 1, 'document_id' => 1, 'total_amount' => '100.00009', 'rows' => 100, 'priority' => 1],
        ['id' => 2, 'document_id' => 2, 'total_amount' => '100.00000', 'rows' => 100, 'priority' => 2],
        ['id' => 3, 'document_id' => 3, 'total_amount' => '100.05010', 'rows' => 100, 'priority' => 3],
    ];

    expect($matcher->match($promoted, unnumbered: false))->toBe([2 => 1, 3 => 1]);
});

test('отрицательное число строк отклоняется до разбиения', function (): void {
    expect(fn () => iterator_to_array(EstimateComparisonGroup::partition([
        ['id' => 1, 'document_id' => 1, 'total_amount' => '100.00', 'rows' => -1, 'priority' => 1],
        ['id' => 2, 'document_id' => 2, 'total_amount' => '100.00', 'rows' => 1, 'priority' => 1],
    ])))->toThrow(InvalidArgumentException::class);
});
