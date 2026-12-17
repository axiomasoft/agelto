<?php

declare(strict_types=1);

use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Gold\WorksheetCellReader;
use App\Services\Procurement\Prepare\Spreadsheet\DeterministicSpreadsheetEstimateParser;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Support\Numbers\EstimateBcMath;

test('двоичные значения ячеек сохраняют 15 значащих цифр без хвостов', function (float $cell, string $text): void {
    expect(WorksheetCellReader::stringify($cell))->toBe($text)
        ->and(EstimateBcMath::fromScalar($cell))->toBe($text);
})->with([[12345678901.23, '12345678901.23'], [1234567890123456.0, '1234567890123460'], [-1.42e-14, '0']]);

test('общий итог с учётом НДС отличается от суммы налога', function (): void {
    $parser = new DeterministicSpreadsheetEstimateParser;
    expect($parser->classifyTotalLabel('Итого по смете с учётом НДС')['total_kind'])->toBe(TotalKind::GrandTotal)
        ->and($parser->classifyTotalLabel('НДС 22%')['total_kind'])->toBe(TotalKind::Vat);
});

test('объединённая шапка и перенос строки в итоге не добавляют позиций', function (): void {
    $grid = "## TEXT_GRID_FORMAT: escaped_v1\n## SHEET: ЛСР\n1\t\t1\t2\t3\t3\t4\n2\t\t1\tМонтаж\t2\n3\t\t\tВсего по\\nпозиции\t10";
    $manifest = PositionManifestBuilder::grid($grid);
    expect($manifest->confidence)->toBe('exact')
        ->and($manifest->entries)->toHaveCount(1)
        ->and($manifest->entries[0]->fields()['total_anchor'])->toBe('sheet:1:row:3');
});
