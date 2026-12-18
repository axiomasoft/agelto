<?php

declare(strict_types=1);

namespace Tests\Unit\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Output\ColumnMapperColumns;
use App\Dto\Procurement\Ai\Output\ColumnMapperOutput;
use App\Dto\Procurement\Ai\Output\ColumnMapperSheet;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateFormVariant;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Tracks\Hybrid\MapperProgress;
use App\Services\Procurement\Extraction\Tracks\Hybrid\SheetAssessment;
use App\Services\Procurement\Extraction\Tracks\Hybrid\SheetEstimateMapper;
use App\Services\Procurement\Extraction\Tracks\Hybrid\SheetTotalsVerifier;
use App\Services\Procurement\Extraction\Tracks\Hybrid\WorkbookEvaluator;
use App\Services\Procurement\Extraction\Tracks\HybridExcelTrack;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;

function mappedBimSheet(string $name, int $scale = 1): ColumnMapperSheet
{
    return new ColumnMapperSheet(
        $name, true, EstimateType::LocalEstimate, EstimateFormVariant::Bim421_12Col,
        CalcMethod::BaseIndex, $scale, 0, 0, 1, 1, 2,
        ColumnMapperColumns::forBim421_12ColUnitIndexed(0), [],
    );
}

test('точно 5% пропусков допустимы, безымянная строка с суммой учитывается только в пропусках', function (int $count, string $rate, array $triggers): void {
    $items = array_fill(0, $count, ['name' => 'Монтаж', 'total_price_curr' => '1']);
    $items[] = ['name' => ' ', 'total_price_curr' => '999'];
    $sheet = SheetAssessment::evaluate(mappedBimSheet('ЛСР'), ['items' => $items]);

    expect($sheet->triggers)->toBe($triggers)
        ->and($sheet->telemetry['error_rate'])->toBe($rate)
        ->and($sheet->telemetry['unnamed_items_dropped'])->toBe(1)
        ->and($sheet->tax->totalAmount)->toBe($count.'.00');
})->with([
    [19, '0.050000', []],
    [18, '0.052631', ['unparsed_row_ratio_exceeded']],
]);

test('при сдвиге шапки доступны только проверенные позиции до сдвига и другие исправные листы', function (): void {
    $items = array_map(static fn (int $row): array => ['name' => 'Строка '.$row, 'row' => $row, 'total_price_curr' => '100'], [2, 3, 4, 5]);
    $book = ['sheets' => [
        [
            'sheet_name' => ' А ',
            'items' => $items,
            'anomalous_ranges' => [3],
            'row_diagnostics' => [['row' => 4, 'source_location' => 'sheet:1:row:4']],
            'layout_shift_detected' => true,
            'layout_shift_rows' => [7, 5],
            'totals' => [['name' => 'Всего', 'total_kind' => 'grand_total', 'amount' => '999']],
        ],
        ['sheet_name' => 'Б', 'items' => $items],
    ]];
    $result = (new WorkbookEvaluator)->evaluate($book, new ColumnMapperOutput([mappedBimSheet('а'), mappedBimSheet('Б')]), [], null);
    expect($result->escalationTriggers)->toBe([
        'mid_sheet_layout_shift', 'arithmetic_error_ratio_exceeded', 'totals_verification_failed', 'aggregate_error_ratio_exceeded',
    ])->and($result->telemetry['error_rate'])->toBe('0.125000')
        ->and($result->telemetry['sheets']['а']['totals_error'])->toBe('items_sum_grand_total_mismatch')
        ->and(array_column($result->localSheets[0]['rows'], 'name'))->toBe(['Строка 2'])
        ->and($result->localSheets[0]['totals'])->toBe([])
        ->and($result->localSheets[1]['rows'])->toHaveCount(4);
});

test('масштабирование предшествует округлению, ссылки на ресурсы учитывают смещение индекса заголовком', function (): void {
    $map = mappedBimSheet('Смета', 1000);
    $data = [
        'sheet_number' => 4,
        'sections' => [['name' => 'Раздел', 'row' => 2]],
        'items' => [[
            'row' => 2, 'name' => 'Монтаж', 'total_price_curr' => '0.100005',
            'unit_price_curr' => '0.000123456',
            'resources' => [['row' => 3, 'name' => 'Кран', 'price_curr' => '0.001234567']],
        ]],
        'totals' => [
            ['total_kind' => 'subtotal_no_vat', 'amount' => '0.100005'],
            ['total_kind' => 'vat', 'amount' => '0.022', 'rate' => '22'],
            ['total_kind' => 'returnable_informational', 'amount' => '4'],
            ['total_kind' => 'grand_total', 'amount' => '0.12201'],
        ],
    ];
    $tax = (new SheetTotalsVerifier)->verify($data, $map);
    [$estimate, $sources] = (new SheetEstimateMapper)->map(1, $map, $data, $tax, [], null);

    expect($tax->valid())->toBeTrue()
        ->and($tax->taxRegime)->toBe(TaxRegime::OsnoVat22)
        ->and($tax->totalAmount)->toBe('122.01')
        ->and($estimate['rows'][1]['total_price_curr'])->toBe('100.01')
        ->and($estimate['rows'][1]['unit_price_curr'])->toBe('0.123456')
        ->and($estimate['rows'][1]['resources'][0]['price_curr'])->toBe('1.234567')
        ->and($sources)->toBe(['1:3:0' => 'sheet:4:row:3']);
});

test('публичный трек преобразует БИМ в проверенную смету и сохраняет границы предпросмотра', function (): void {
    $grid = implode("\n", [
        '## SHEET: ЛСР',
        '[sheet:1:row:1]',
        "1\t1\t2\t3\t4\t5\t6\t7\t8\t9\t10\t11\t12",
        '[sheet:1:row:2]',
        "2\t1\tГЭСН-01\tМонтаж\tшт\t2\t1\t2\t1\t100\t3\t300\t600",
        '[sheet:1:row:3]',
        "3\t\t\tИтого по смете\t\t\t\t\t\t\t\t\t600",
    ]);
    $track = new HybridExcelTrack(new AnalysisRepresentation, sheetFilter: SpreadsheetSheetFilter::fromRulesArray([]));
    $result = $track->extractFromTextGrid($grid, new ColumnMapperOutput([mappedBimSheet('ЛСР')]));

    expect($result->escalated)->toBeFalse()
        ->and($result->attachedResult['estimates'][0]['total_amount'])->toBe('600.00')
        ->and($result->attachedResult['estimates'][0]['rows'][0]['unit_price_curr'])->toBe('300.00');

    $book = str_replace('Монтаж', str_repeat('Я', 40000), $grid)."\n".str_replace('ЛСР', 'Смета Б', $grid);
    $preview = $track->buildMapperPreview($book);
    expect(mb_strlen($preview))->toBeLessThanOrEqual(HybridExcelTrack::MAX_PREVIEW_CHARS)
        ->and($preview)->toContain('## SHEET: ЛСР', '## SHEET: Смета Б');
});

test('ошибка формулы в итоге сохраняет исходный адрес и причину эскалации', function (): void {
    $sheet = SheetAssessment::evaluate(mappedBimSheet('ЛСР'), [
        'sheet_number' => 3,
        'items' => [['name' => 'Монтаж', 'total_price_curr' => '100']],
        'totals' => [['row' => 42, 'total_kind' => 'grand_total', 'formula_error' => '#REF!']],
    ]);

    expect($sheet->triggers)->toBe(['totals_verification_failed'])
        ->and($sheet->telemetry['totals_error'])->toBe('formula_error_in_total:grand_total:#REF!:sheet:3:row:42')
        ->and($sheet->telemetry['totals_error_location'])->toBe('sheet:3:row:42')
        ->and($sheet->canReuse)->toBeFalse();
});

test('при отсутствии маршрута маппера эскалация сохраняет номер попытки без квитанции', function (): void {
    $progress = new ScreeningProgress(reaskOrdinal: 1, columnMapperReaskOrdinal: 1);
    $reason = 'column_mapper_route_missing';
    $outcome = MapperProgress::escalate($progress, $reason, ['reason' => $reason]);

    expect($outcome->missing->values)->toBe(['hybrid_escalated_to_llm'])
        ->and($outcome->checkpoint->hybridExcelEscalated)->toBeTrue()
        ->and($outcome->checkpoint->hybridEscalationReason)->toBe($reason)
        ->and($outcome->checkpoint->hybridEscalationPayload)->toBe(['reason' => $reason])
        ->and($outcome->checkpoint->columnMapperReaskOrdinal)->toBe(1)
        ->and($outcome->checkpoint->reaskOrdinal)->toBe(1)
        ->and($outcome->checkpoint->receipt)->toBeNull();
});
