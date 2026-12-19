<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\RowAttributes;
use App\Dto\Procurement\Analyzers\Estimate\RowQuality;
use App\Enums\Procurement\Estimate\RowQualityReason;
use App\Enums\Procurement\Estimate\RowType;

test('обе проекции сохраняют суммы КС-3, только строка с якорем переносит страницу и оценку модели', function (): void {
    $row = new EstimateRow(
        row_index: 1,
        row_type: RowType::SummaryRow,
        name: 'Итого',
        attributes: new RowAttributes(amount_since_start: '123.450', amount_since_year_start: '45.00', amount_reporting_period: '1.23'),
        quality: new RowQuality(RowQualityReason::Unreadable, [4 => 'total_price_curr']),
    );

    $plain = VerifiableRow::fromEstimateRow($row);
    $anchored = VerifiableRow::fromAnchoredRow(new AnchoredEstimateRow(1, 'A1', 0, $row, fot_curr: '10.05'));

    expect($plain->ks3SinceStart)->toBe('123.450')
        ->and($plain->ks3SinceYearStart)->toBe('45.00')
        ->and($plain->ks3ReportingPeriod)->toBe('1.23')
        ->and($plain->sourceLocation)->toBeNull()
        ->and($plain->pageNumber)->toBeNull()
        ->and($plain->fotCurr)->toBeNull()
        ->and($plain->modelQuality)->toBeNull()
        ->and(get_object_vars($anchored))->toBe([
            ...get_object_vars($plain),
            'sourceLocation' => 'A1',
            'pageNumber' => 1,
            'fotCurr' => '10.05',
            'modelQuality' => ['reason' => 'unreadable', 'fields' => ['total_price_curr']],
        ]);
});
