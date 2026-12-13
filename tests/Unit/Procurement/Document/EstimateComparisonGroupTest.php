<?php

declare(strict_types=1);

use App\Services\Procurement\Document\Dedup\EstimateComparisonGroup;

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
]);
