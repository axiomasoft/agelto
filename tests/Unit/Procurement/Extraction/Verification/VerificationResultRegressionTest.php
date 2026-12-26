<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;

test('полный результат проверки сохраняет порядок диагностик, суммы и границы повторного извлечения', function (): void {
    $verifier = new EstimateArithmeticVerifier;
    $summary = new VerifiableEstimate(
        rows: [
            new VerifiableRow(1, RowType::SectionHeader, 'Глава 1', pageNumber: 2),
            new VerifiableRow(3, RowType::Item, 'Монтаж', '4', quantity: '2', unitPriceCurr: '20', totalPriceCurr: '60', pageNumber: 4),
            new VerifiableRow(2, RowType::Item, 'Подготовка', '1', quantity: '1', unitPriceCurr: '40', totalPriceCurr: '40', pageNumber: 3),
            new VerifiableRow(4, RowType::Subtotal, 'Итого по главе 1', totalPriceCurr: '105', pageNumber: 5),
            new VerifiableRow(5, RowType::SectionHeader, 'Глава 2'),
            new VerifiableRow(6, RowType::Subtotal, 'Итого по главам 1–2', totalPriceCurr: '100'),
        ],
        totals: [
            new VerifiableTotal('s', null, 'Итого без НДС', '100', TotalKind::SubtotalNoVat),
            new VerifiableTotal('v', null, 'НДС 22%', '20', TotalKind::Vat, '22'),
            new VerifiableTotal('g', null, 'Всего с НДС', '120', TotalKind::GrandTotal),
        ],
        passport: new VerifiablePassport(EstimateType::SummaryEstimate, taxRegime: TaxRegime::OsnoVat22, rowsExpected: 3),
        ordinal: 3,
    );
    $local = new VerifiableEstimate(
        rows: [new VerifiableRow(1, RowType::Item, 'Окраска', totalPriceCurr: '100.10', pageNumber: 7)],
        totals: [
            new VerifiableTotal('s', null, 'Итого без НДС', '100.10', TotalKind::SubtotalNoVat),
            new VerifiableTotal('v', null, 'НДС 5%', '5.01', TotalKind::Vat, '5'),
            new VerifiableTotal('g', null, 'Всего с НДС', '105.11', TotalKind::GrandTotal),
        ],
        passport: new VerifiablePassport(EstimateType::LocalEstimate, taxRegime: TaxRegime::UsnVat5),
    );

    $results = [
        $verifier->verify($summary, new VerificationContext(checkRequiredFields: true)),
        $verifier->verify($local),
        $verifier->verify(new VerifiableEstimate($local->rows, totalAmount: '150')),
    ];

    expect(json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n")
        ->toBe(file_get_contents(dirname(__DIR__, 5).'/tests/Fixtures/Procurement/Extraction/verification-results.json'));
});
