<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionArithmeticPolicy;
use App\Dto\Procurement\Ai\Output\AnchoredEstimateRow;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateValidator;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\QuantityFormulaEvaluator;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;

test('EstimateBcMath использует строго HalfAwayFromZero (НЕ Banker HalfEven) и 7 значащих цифр для объёмов по 421/пр', function (): void {
    // Banker's HalfEven дал бы 2 и 1.00 / 1.02; Методика 421/пр требует строго HalfAwayFromZero!
    expect(EstimateBcMath::round('2.5', 0))->toBe('3')
        ->and(EstimateBcMath::round('-2.5', 0))->toBe('-3')
        ->and(EstimateBcMath::roundMoney('1.005'))->toBe('1.01')
        ->and(EstimateBcMath::roundMoney('1.015'))->toBe('1.02')
        ->and(EstimateBcMath::roundMoney('1.025'))->toBe('1.03')
        ->and(EstimateBcMath::roundMoney('-1.005'))->toBe('-1.01')
        ->and(EstimateBcMath::round('1.12345675', 7))->toBe('1.1234568')
        ->and(EstimateBcMath::roundQuantity('1.12345675'))->toBe('1.123457')
        ->and(EstimateBcMath::roundQuantity('1234.56789'))->toBe('1234.568')
        ->and(EstimateBcMath::roundQuantity('0.00123456789'))->toBe('0.001234568')
        ->and(EstimateBcMath::roundHaulDistance('14.5'))->toBe('15')
        ->and(EstimateBcMath::multiplyCoefficients(['1.15', '1.04', '1.0875']))->toBe('1.300650')
        ->and(EstimateBcMath::multiplyCoefficients(['1.234567', '1.2']))->toBe('1.481480')
        ->and(EstimateBcMath::roundSignificant('12345678', 7))->toBe('12345680')
        ->and(EstimateBcMath::roundQuantity('12345678'))->toBe('12345680')
        ->and(fn () => EstimateBcMath::div('10', '0'))->toThrow(InvalidArgumentException::class);
});

test('UnitNormalizer обрабатывает узкие NBSP, многоразрядные тысячи, ведущие нули и canonicalBase', function (): void {
    expect(UnitNormalizer::normalize("1\u{202F}000 шт"))->toBe(['unit_base' => 'шт', 'unit_multiplier' => '1000'])
        ->and(UnitNormalizer::normalize('1 000 000 м2'))->toBe(['unit_base' => 'м2', 'unit_multiplier' => '1000000'])
        ->and(UnitNormalizer::normalize('1 000,5 кг'))->toBe(['unit_base' => 'кг', 'unit_multiplier' => '1000.5'])
        ->and(UnitNormalizer::normalize('0010 шт'))->toBe(['unit_base' => 'шт', 'unit_multiplier' => '10'])
        ->and(UnitNormalizer::normalize('0,000 м2'))->toBe(['unit_base' => '0,000 м2', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::normalize('   '))->toBe(['unit_base' => '   ', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::canonicalBase('м²'))->toBe('м2')
        ->and(UnitNormalizer::canonicalBase('m2'))->toBe('м2')
        ->and(UnitNormalizer::canonicalBase('шт.'))->toBe('шт')
        ->and(UnitNormalizer::canonicalBase('куб.м'))->toBe('м3');
});

test('QuantityFormulaEvaluator соблюдает приоритет операций, левую ассоциативность и жёсткие лимиты', function (): void {
    $eval = new QuantityFormulaEvaluator;

    expect($eval->evaluate('2 + 3 * 4')->value)->toBe('14.00000')
        ->and($eval->evaluate('100 / 2 / 5')->value)->toBe('10.00000')
        ->and($eval->evaluate('10 - 3 - 2')->value)->toBe('5.000000')
        ->and($eval->evaluate('+5 + -2')->value)->toBe('3.000000')
        ->and($eval->evaluate(str_repeat('(', 32).'42'.str_repeat(')', 32))->value)->toBe('42.00000')
        ->and($eval->evaluate(str_repeat('(', 33).'42'.str_repeat(')', 33))->errorCode)->toBe('max_depth_exceeded')
        ->and($eval->evaluate('')->errorCode)->toBe('empty_formula')
        ->and($eval->evaluate('(1 + 2')->errorCode)->toBe('unmatched_parenthesis')
        ->and($eval->evaluate('1 + 2)')->errorCode)->toBe('unexpected_token')
        ->and($eval->evaluate('1.2.3 + 4')->errorCode)->toBe('invalid_number')
        ->and($eval->evaluate('5,')->errorCode)->toBe('invalid_number')
        ->and($eval->evaluate('1 +')->errorCode)->toBe('unexpected_token')
        ->and($eval->evaluateOrThrow('(12,5 + 7,5) / 4'))->toBe('5.000000')
        ->and($eval->evaluate('1 / 0.00000000000000001')->valid)->toBeTrue()
        ->and(fn () => $eval->evaluateOrThrow('10 / 0'))->toThrow(InvalidArgumentException::class);
});

test('EstimateValidator безопасно обрабатывает нечисловые значения без падения с UnexpectedValueException (EV-1)', function (): void {
    $rows = [
        new EstimateRow(
            row_index: 1,
            row_type: RowType::Item,
            name: 'Позиция с нераспознанной суммой',
            source_position_number: '1',
            code: 'ФЕР01',
            unit: 'шт',
            quantity: '2',
            total_price_curr: 'н/д',
        ),
    ];

    $report = (new EstimateValidator)->validate(rowsExpected: 1, rows: $rows, totals: null);

    expect($report->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($report->anomalousRowIndexes)->toContain(1);
});

test('EstimateArithmeticVerifier::verifyAttached проверяет канонический v2 AttachedEstimate и детектирует срывы баланса КС-3 и сторно', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // verifyAttached round-trip
    $attached = [
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '1220.00',
        'passport' => [
            'estimate_type' => 'local_estimate',
            'reference' => null,
            'target' => 'construction',
            'form_variant' => 'bim_421_12col',
            'calc_method' => 'base_index',
            'tax_regime' => 'osno_vat_22',
            'vat_rate' => '22',
            'input_vat_compensation_amount' => null,
            'base_year' => 2001,
            'price_level' => 'I кв. 2026',
            'regulatory_base' => 'ФЕР-2001',
            'regulatory_amendments' => null,
            'frsn_date' => '2026-01-15',
            'index_letter' => null,
            'estimate_guid' => null,
            'object_name' => null,
            'address' => null,
            'software' => null,
            'document_number' => null,
            'document_date' => null,
            'period_start' => null,
            'period_end' => null,
            'contract_number' => null,
            'contract_date' => null,
            'labor_hours_workers' => null,
            'labor_hours_machinists' => null,
            'unit_scale_rub' => 1,
            'rows_expected' => 1,
        ],
        'rows' => [[
            'row_index' => 1,
            'row_type' => 'item',
            'source_position_number' => '1',
            'code' => 'ФЕР01-01-001',
            'name' => 'Укладка плитки',
            'unit' => '100 м2',
            'quantity' => '2',
            'unit_price_curr' => '500.00',
            'total_price_curr' => '1000.00',
            'source_location' => 'page:1:line:1',
        ]],
        'totals' => [
            ['node_id' => 't1', 'parent_id' => null, 'label' => 'Итого без НДС', 'kind' => 'subtotal_no_vat', 'value' => '1000.00', 'source_location' => 'page:1:line:2'],
            ['node_id' => 't2', 'parent_id' => null, 'label' => 'НДС 22%', 'kind' => 'vat', 'rate' => '22', 'value' => '220.00', 'source_location' => 'page:1:line:3'],
            ['node_id' => 't3', 'parent_id' => null, 'label' => 'Всего с НДС', 'kind' => 'grand_total', 'value' => '1220.00', 'source_location' => 'page:1:line:4'],
        ],
    ];
    $attachedRes = $verifier->verifyAttached($attached);
    expect($attachedRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($attachedRes->detectedTaxRegime)->toBe(TaxRegime::OsnoVat22)
        ->and($attachedRes->resolvedGrandTotal)->toBe('1220.00');

    // KS-3 storno (isDeductible=true allows negative reporting period without monotonicity false positive)
    $stornoKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate),
        rows: [
            new VerifiableRow(1, RowType::SummaryRow, 'Корректировка (сторно)', isDeductible: true, ks3SinceStart: '90000.00', ks3SinceYearStart: '90000.00', ks3ReportingPeriod: '-10000.00'),
        ],
    );
    expect($verifier->verify($stornoKs3)->status)->toBe(EstimateValidationStatus::Valid);

    // KS-3 recurrent period balance mismatch + KS-3 <-> KS-2 mismatch
    $prevKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate, periodEnd: '2026-02-28'),
        rows: [
            new VerifiableRow(1, RowType::SummaryRow, 'Всего', code: 'ALL', ks3SinceStart: '200000.00', ks3SinceYearStart: '100000.00', ks3ReportingPeriod: '100000.00'),
        ],
    );
    $ks2 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::Act),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '50000.00')],
        totals: [new VerifiableTotal('t1', null, 'Итого без НДС', '50000.00', TotalKind::SubtotalNoVat)],
    );
    $badBalanceKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate, periodEnd: '2026-03-31'),
        rows: [
            // гр.4 должно быть 200000+60000=260000, но указано 270000; гр.6 (60000) ≠ КС-2 (50000)
            new VerifiableRow(1, RowType::SummaryRow, 'Всего', code: 'ALL', ks3SinceStart: '270000.00', ks3SinceYearStart: '160000.00', ks3ReportingPeriod: '60000.00'),
        ],
    );
    $ks3BadRes = $verifier->verify($badBalanceKs3, new VerificationContext(pairedKs2Acts: [$ks2], previousKs3: $prevKs3));
    expect($ks3BadRes->hasCode('ks3_period_balance_violation'))->toBeTrue()
        ->and($ks3BadRes->hasCode('ks3_ks2_reconciliation_mismatch'))->toBeTrue()
        ->and($ks3BadRes->repairTargets)->not->toBe([]);

    // USN compensation error when FOT is erroneously included in B_comp!
    $wrongFotUsn = new VerifiableEstimate(
        passport: new VerifiablePassport(calcMethod: CalcMethod::BaseIndex, taxRegime: TaxRegime::UsnNoVatCompensation),
        rows: [],
        totals: [
            new VerifiableTotal('c1', null, 'Оплата труда рабочих', '1000000.00', TotalKind::Labor),
            new VerifiableTotal('c2', null, 'Эксплуатация машин', '500000.00', TotalKind::Machines),
            new VerifiableTotal('c3', 'c2', 'ЗПМ', '150000.00', TotalKind::MachinistSalary),
            new VerifiableTotal('c4', null, 'Материалы', '2000000.00', TotalKind::Materials),
            new VerifiableTotal('c5', null, 'Оборудование', '300000.00', TotalKind::Equipment),
            new VerifiableTotal('c6', null, 'НР', '800000.00', TotalKind::Overhead),
            new VerifiableTotal('c7', null, 'СП', '400000.00', TotalKind::Profit),
            new VerifiableTotal('t1', null, 'Итого по смете', '5000000.00', TotalKind::SubtotalNoVat),
            // Ошибочно включили ФОТ (1150000) в базу: (2846960 + 1150000) * 0.22 = 879331.20!
            new VerifiableTotal('t2', null, 'Компенсация НДС при УСН', '879331.20', TotalKind::InputVatCompensation),
            new VerifiableTotal('t3', null, 'Всего по смете', '5879331.20', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($wrongFotUsn)->hasCode('usn_compensation_mismatch'))->toBeTrue();

    // RIM USN compensation base: EM is already EM_без_ЗПМ, so ZPM MUST NOT be subtracted from EM!
    $bCompRim = $verifier->computeUsnCompensationBase(
        materials: '2000000.00',
        machines: '350000.00', // ЭМ без ЗПМ в РИМ
        machinistSalary: '150000.00',
        equipment: '300000.00',
        overhead: '800000.00',
        profit: '400000.00',
        calcMethod: CalcMethod::ResourceIndex,
    );
    expect($bCompRim)->toBe('2846960.00');

    // SSRSS п. 180-181: вычет ст. 149 НК из налоговой базы НДС 22% + footer NR/SP verification
    $ssrssEstimate = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryEstimate, taxRegime: TaxRegime::OsnoVat22),
        rows: [],
        totals: [
            new VerifiableTotal('f1', null, 'Оплата труда рабочих', '100000.00', TotalKind::Labor),
            new VerifiableTotal('f2', null, 'Накладные расходы', '90000.00', TotalKind::Overhead, rate: '90'),
            new VerifiableTotal('f3', null, 'Сметная прибыль', '50000.00', TotalKind::Profit, rate: '50'),
            new VerifiableTotal('t1', null, 'Итого по главам 1–12 и резерву без НДС', '1000000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'В том числе не облагаемые НДС (ст. 149 НК РФ)', '200000.00', TotalKind::Other),
            // НДС 22% только с (1 000 000 - 200 000) = 800 000 -> 176 000.00; Всего = 1 176 000.00!
            new VerifiableTotal('t3', null, 'НДС 22%', '176000.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t4', null, 'Всего по ССРСС с НДС', '1176000.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($ssrssEstimate)->status)->toBe(EstimateValidationStatus::Valid);
});

test('header totalAmount, unitScaleRub=1 и ExtractionSemanticValidator unit_multiplier_mismatch проверяются строго', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // Header-only totalAmount без footer nodes обязан сверяться с суммой позиций!
    $headerMismatch = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Монтаж', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00'),
        ],
        totals: [],
        totalAmount: '9000.00',
    );
    $headerRes = $verifier->verify($headerMismatch);
    expect($headerRes->hasCode('grand_total_mismatch'))->toBeTrue()
        ->and($headerRes->status)->toBe(EstimateValidationStatus::Suspicious);

    // unitScaleRub = 1 НЕ должен молча проходить как валидный при расхождении в 1000 раз (1 000 000 vs 1 000)!
    $rubScaleEst = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation, unitScaleRub: 1),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Позиция', unit: 'шт', quantity: '1', unitPriceCurr: '1000000.00', totalPriceCurr: '1000000.00'),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Всего', '1000.00', TotalKind::GrandTotal),
        ],
    );
    $rubRes = $verifier->verify($rubScaleEst);
    expect($rubRes->status)->not->toBe(EstimateValidationStatus::Valid)
        ->and($rubRes->hasCode('grand_total_mismatch'))->toBeTrue()
        ->and($rubRes->scaleThousandDetected)->toBeFalse();

    // ExtractionSemanticValidator сохраняет unit_multiplier_mismatch как non-reaskable warning вместо totals_arithmetic!
    $output = PageExtractionOutput::from([
        'rows' => [[
            'estimate_ordinal' => 1,
            'page_index' => 0,
            'source_anchor' => 'page:0:line:1',
            'row' => [
                'row_index' => 1,
                'row_type' => 'item',
                'name' => 'Кирпич',
                'unit' => '1 000 шт',
                'quantity' => '5000',
                'unit_price_curr' => '200.00',
                'total_price_curr' => '1000.00',
                'source_location' => 'ЛСР!A1',
            ],
        ]],
        'totals' => [],
        'covered_pages' => [0],
    ]);
    $validator = new ExtractionSemanticValidator(
        expected: new PageRange(0, 1),
        estimateOrdinal: 1,
        sourceAnchors: ['page:0:line:1' => 0],
        checkPositionTotals: true,
        arithmetic: new ExtractionArithmeticPolicy('0.01', '0.01'),
    );
    expect($validator->errors($output))->toBe([])
        ->and($validator->warnings($output))->toContain('unit_multiplier_mismatch');
});

test('QuantityFormulaEvaluator проверяет сырую длину <= 512 байт до trim и отвергает NUL-байты', function (): void {
    $eval = new QuantityFormulaEvaluator;

    // 516 байт с хвостовыми пробелами (511 пробелов + "2 + 3"): сырая длина > 512 отвергается до trim!
    $paddedOver512 = '2 + 3'.str_repeat(' ', 511);
    expect(strlen($paddedOver512))->toBe(516)
        ->and($eval->evaluate($paddedOver512)->errorCode)->toBe('expression_too_long');

    // Ровно 512 байт с разрешёнными ASCII-пробелами допускается:
    $exact512 = '2 + 3'.str_repeat(' ', 507);
    expect(strlen($exact512))->toBe(512)
        ->and($eval->evaluate($exact512)->value)->toBe('5.000000')
        ->and($eval->evaluate(" \t\r\n2 + 3\r\n\t ")->value)->toBe('5.000000');

    // Ведущий или хвостовой NUL-байт отвергается (не удаляется PHP default trim)!
    expect($eval->evaluate("\0".'2 + 3')->errorCode)->toBe('invalid_character')
        ->and($eval->evaluate("2 + 3\0")->errorCode)->toBe('invalid_character');
});

test('Оба адаптера VerifiableEstimate переносят ФОТ и НР/СП поля и выявляют ошибочную сумму НР/СП', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1. VerifiableEstimate::fromAttached()
    $attachedEst = [
        'ordinal' => 1,
        'currency' => 'RUB',
        'total_amount' => '1285.00',
        'passport' => [
            'tax_regime' => 'vat_exempt_no_compensation',
            'unit_scale_rub' => 1,
        ],
        'rows' => [[
            'row_index' => 1,
            'row_type' => 'item',
            'name' => 'Штукатурка',
            'unit' => 'м2',
            'quantity' => '1',
            'unit_price_curr' => '1000.00',
            'total_price_curr' => '1000.00',
            'fot_curr' => '500.00',
            'nr_rate_base' => '100',
            'nr_coeff' => '1.0',
            'nr_rate_applied' => '100',
            'nr_amount' => '400.00', // expected 500 * 100% = 500.00 != 400.00!
            'sp_rate_base' => '50',
            'sp_coeff' => '1.0',
            'sp_rate_applied' => '50',
            'sp_amount' => '250.00',
            'modifiers' => [],
            'resources' => [],
            'source_location' => 'p0:r1',
        ]],
        'totals' => [],
    ];
    $attachedRes = $verifier->verifyAttached($attachedEst);
    expect($attachedRes->hasCode('nr_arithmetic_mismatch'))->toBeTrue();

    // 2. VerifiableEstimate::fromAnchored()
    $anchoredRow = AnchoredEstimateRow::from([
        'estimate_ordinal' => 1,
        'source_anchor' => 'p0:r1',
        'page_index' => 0,
        'row' => [
            'row_index' => 1,
            'row_type' => 'item',
            'name' => 'Окраска',
            'unit' => 'м2',
            'quantity' => '1',
            'unit_price_curr' => '1000.00',
            'total_price_curr' => '1000.00',
            'source_location' => 'p0:r1',
        ],
        'fot_curr' => '500.00',
        'nr_rate_base' => '80',
        'nr_coeff' => '1.0',
        'nr_rate_applied' => '80',
        'nr_amount' => '400.00',
        'sp_rate_base' => '60',
        'sp_coeff' => '1.0',
        'sp_rate_applied' => '60',
        'sp_amount' => '200.00', // expected 500 * 60% = 300.00 != 200.00!
    ]);
    $verifiableAnchored = VerifiableEstimate::fromAnchored(
        anchoredRows: [$anchoredRow],
        totalNodes: [],
        passportInput: ['tax_regime' => 'vat_exempt_no_compensation', 'unit_scale_rub' => 1],
    );
    $anchoredRes = $verifier->verify($verifiableAnchored);
    expect($anchoredRes->hasCode('sp_arithmetic_mismatch'))->toBeTrue();
});
