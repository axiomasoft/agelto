<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Verification\ReaskBudgetContext;
use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiableModifier;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Analyzers\Estimate\EstimateRow;
use App\Dto\Procurement\Analyzers\Estimate\EstimateTotalsBlock;
use App\Dto\Procurement\Analyzers\Estimate\TotalLine;
use App\Enums\Procurement\Estimate\CalcMethod;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ModifierKind;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Estimate\TotalKind;
use App\Services\Procurement\Analyzers\Estimate\Core\EstimateValidator;
use App\Services\Procurement\Analyzers\Estimate\Core\UnitNormalizer as AnalyzerUnitNormalizer;
use App\Services\Procurement\Extraction\Verification\Arithmetic\NrSpVerifier;
use App\Services\Procurement\Extraction\Verification\Arithmetic\RoundingPolicy;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Services\Procurement\Extraction\Verification\QuantityFormulaEvaluator;
use App\Services\Procurement\Extraction\Verification\ReaskPolicy;
use App\Services\Procurement\Extraction\Verification\Regulations\NmckVerifier;
use App\Services\Procurement\Extraction\Verification\Tax\UsnCalculator;
use App\Services\Procurement\Extraction\Verification\Tax\VatVerifier;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;
use Tests\Support\Procurement\ExtractionFixture;

// =================================================================================================
// GOLDEN UNIT TEST 1 (R3 §1): ЛСР РИМ 3.01 (ГЭСН 15-04-005-03) до копейки + БИМ vs РИМ vs РМ
// =================================================================================================
test('ЛСР РИМ 3.01 (ГЭСН 15-04-005-03) сходится до копейки (46852.30 ₽) и БИМ не задваивает ЗПМ', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // Golden Fixture 04 §5.1: ГЭСН 15-04-005-03, Q = 0.74 при 100 м²
    // ОЗП 16176.90 + ЗПМ 74.60 (7.90 + 66.70) = ФОТ 16251.50
    // ЭМ без ЗПМ 72.39 + МАТ 6313.67 (учт. 502.12 + 20.98 + 1676.36 = 2199.46 + неучт. 4114.21) → ПЗ = 22637.56
    // НР 100% = 16251.50 + СП 49% = 7963.24 (16251.50 * 0.49 = 7963.235 → HalfAwayFromZero = 7963.24!)
    // Итого = 46852.30 ₽ (до копейки!)
    $rimEstimate = new VerifiableEstimate(
        passport: new VerifiablePassport(
            estimateType: EstimateType::LocalEstimate,
            calcMethod: CalcMethod::ResourceIndex,
        ),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                sourcePositionNumber: '1',
                code: 'ГЭСН 15-04-005-03',
                name: 'Улучшенная окраска поливинилацетатными водоэмульсионными составами',
                unit: '100 м2',
                quantity: '0.74',
                directCostsCurr: '22637.56',
                fotCurr: '16251.50',
                nrRateBase: '100',
                nrAmount: '16251.50',
                spRateBase: '49',
                spAmount: '7963.24',
                totalPriceCurr: '46852.30',
                resources: [
                    new VerifiableResource(ResourceType::Labor, 'Затраты труда рабочих', code: '1-100-001', totalCurr: '16176.90'),
                    new VerifiableResource(ResourceType::Labor, 'Оплата труда машинистов (подъёмник)', code: '4-100-001', totalCurr: '7.90', isMachinistSalary: true),
                    new VerifiableResource(ResourceType::Labor, 'Оплата труда машинистов (компрессор)', code: '4-100-002', totalCurr: '66.70', isMachinistSalary: true),
                    new VerifiableResource(ResourceType::Machine, 'Эксплуатация машин без ЗПМ', code: '91.05.05-015', totalCurr: '72.39'),
                    new VerifiableResource(ResourceType::Material, 'Учтённый материал 1', code: '01.7.15.06', totalCurr: '502.12'),
                    new VerifiableResource(ResourceType::Material, 'Учтённый материал 2', code: '01.7.15.07', totalCurr: '20.98'),
                    new VerifiableResource(ResourceType::Material, 'Учтённый материал 3', code: '01.7.15.08', totalCurr: '1676.36'),
                    new VerifiableResource(ResourceType::Material, 'Неучтённый материал ФГИС ЦС', code: 'ТЦ_14.4.01.02_01', totalCurr: '4114.21', isUnaccounted: true),
                ],
            ),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого по смете', '46852.30', TotalKind::SubtotalNoVat),
        ],
    );

    $rimResult = $verifier->verify($rimEstimate);

    expect($rimResult->status)->toBe(EstimateValidationStatus::Valid)
        ->and($rimResult->diagnostics)->toBe([])
        ->and($rimResult->resolvedGrandTotal)->toBe('46852.30')
        ->and($rimResult->computedGrandTotal)->toBe('46852.30')
        ->and(EstimateBcMath::roundMoney(EstimateBcMath::mul('16251.50', '0.49')))->toBe('7963.24');

    // BIM: ОТм (ЗПМ) входит в ЭМ -> ПЗ = ОТ + ЭМ + М (НИКОГДА не прибавлять ОТм повторно!)
    $validBim = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate, calcMethod: CalcMethod::BaseIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кладка стен (БИМ)',
                ozpCurr: '10000.00',
                emCurr: '3000.00', // включает ЗПМ 800.00
                zpmCurr: '800.00',
                matCurr: '5000.00',
                directCostsCurr: '18000.00', // 10000 + 3000 + 5000
                fotCurr: '10800.00', // 10000 + 800
                nrRateBase: '100',
                nrAmount: '10800.00',
                spRateBase: '50',
                spAmount: '5400.00',
                totalPriceCurr: '34200.00',
            ),
        ],
    );
    expect($verifier->verify($validBim)->status)->toBe(EstimateValidationStatus::Valid);

    // BIM double-counted ZPM guard: ПЗ = 18800 (ошибочно прибавили ЗПМ 800 повторно!)
    $doubleCountedBim = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate, calcMethod: CalcMethod::BaseIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кладка стен (БИМ с двойным ЗПМ)',
                ozpCurr: '10000.00',
                emCurr: '3000.00',
                zpmCurr: '800.00',
                matCurr: '5000.00',
                directCostsCurr: '18800.00',
                fotCurr: '10800.00',
            ),
        ],
    );
    $bimFail = $verifier->verify($doubleCountedBim);
    expect($bimFail->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($bimFail->hasCode('bim_zpm_double_counted'))->toBeTrue();

    // BIM single SMR index in footer -> total_price_curr === null in item rows is LAWFUL
    $bimNullCurr = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate, calcMethod: CalcMethod::BaseIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Земляные работы (индекс к СМР в концовке)',
                quantity: '10',
                unitPriceBase: '150.00',
                totalPriceBase: '1500.00',
                totalPriceCurr: null,
            ),
        ],
    );
    expect($verifier->verify($bimNullCurr)->status)->toBe(EstimateValidationStatus::Valid);

    // Resource Method (РМ): *_base = null, direct current prices
    $rmEstimate = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate, calcMethod: CalcMethod::Resource),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Позиция ресурсным методом',
                quantity: '5',
                unitPriceBase: null,
                unitPriceCurr: '1234.56',
                totalPriceBase: null,
                totalPriceCurr: '6172.80',
            ),
        ],
    );
    expect($verifier->verify($rmEstimate)->status)->toBe(EstimateValidationStatus::Valid);
});

// =================================================================================================
// GOLDEN UNIT TEST 2 (R3 §2.3): ВСЕ 5 налоговых режимов 425-ФЗ 2026 и каскад УСН 5% / 7%
// =================================================================================================
test('все 5 налоговых режимов 425-ФЗ 2026, каскад УСН 5%/7%, инерция НДС 20%→22% и возвратные суммы', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1. Golden Fixture R3 §2.3: УСН 5% с каскадом компенсации входного НДС 22%
    // МАТ=2 000 000, ЭМ=500 000 (в т.ч. ЗПМ=150 000), НР=800 000, СП=400 000, ОБ=300 000, ОЗП=1 000 000 -> S=5 000 000.00
    // B_комп = 2 000 000 + (500 000 - 150 000) + 300 000 + 800 000*0.1712 (136 960) + 400 000*0.15 (60 000) = 2 846 960.00
    // K_НДС (22%) = 626 331.20
    // B = 5 000 000.00 + 626 331.20 = 5 626 331.20
    // V_УСН (5%) = 281 316.56 (вкл. +31 316.56 на саму компенсацию!) -> T = 5 907 647.76
    $bComp = UsnCalculator::computeUsnCompensationBase(
        materials: '2000000.00',
        machines: '500000.00',
        machinistSalary: '150000.00',
        equipment: '300000.00',
        overhead: '800000.00',
        profit: '400000.00',
        calcMethod: CalcMethod::BaseIndex,
        nrShareOverride: '0.1712',
        spShareOverride: '0.15',
    );
    expect($bComp)->toBe('2846960.00');

    $cascade5 = UsnCalculator::computeUsnTaxCascade('5000000.00', '626331.20', TaxRegime::UsnVat5);
    expect($cascade5)->toBe([
        'base_with_compensation' => '5626331.20',
        'output_vat' => '281316.56',
        'grand_total' => '5907647.76',
    ]);

    $usn5Estimate = new VerifiableEstimate(
        passport: new VerifiablePassport(
            estimateType: EstimateType::LocalEstimate,
            calcMethod: CalcMethod::BaseIndex,
            taxRegime: TaxRegime::UsnVat5,
            vatRate: '5',
            inputVatCompensationAmount: '626331.20',
        ),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '5000000.00')],
        totals: [
            new VerifiableTotal('c1', null, 'Оплата труда рабочих', '1000000.00', TotalKind::Labor),
            new VerifiableTotal('c2', null, 'Эксплуатация машин', '500000.00', TotalKind::Machines),
            new VerifiableTotal('c3', 'c2', 'В т.ч. оплата труда машинистов', '150000.00', TotalKind::MachinistSalary),
            new VerifiableTotal('c4', null, 'Материалы', '2000000.00', TotalKind::Materials),
            new VerifiableTotal('c5', null, 'Оборудование', '300000.00', TotalKind::Equipment),
            new VerifiableTotal('c6', null, 'Накладные расходы', '800000.00', TotalKind::Overhead),
            new VerifiableTotal('c7', null, 'Сметная прибыль', '400000.00', TotalKind::Profit),
            new VerifiableTotal('t1', null, 'Итого по смете', '5000000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Компенсация НДС при УСН', '626331.20', TotalKind::InputVatCompensation, rate: '22'),
            new VerifiableTotal('t3', null, 'Итого с учетом компенсации НДС при УСН', '5626331.20', TotalKind::SubtotalWithCompensation),
            new VerifiableTotal('t4', null, 'НДС 5%', '281316.56', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('t5', null, 'Всего по смете с НДС', '5907647.76', TotalKind::GrandTotal),
        ],
    );
    $resUsn5 = $verifier->verify($usn5Estimate);
    expect($resUsn5->status)->toBe(EstimateValidationStatus::Valid)
        ->and($resUsn5->detectedTaxRegime)->toBe(TaxRegime::UsnVat5)
        ->and($resUsn5->computedGrandTotal)->toBe('5907647.76');

    // УСН 7% каскад: 5 626 331.20 * 0.07 = 393 843.184 -> 393 843.18; T = 6 020 174.38
    $cascade7 = UsnCalculator::computeUsnTaxCascade('5000000.00', '626331.20', TaxRegime::UsnVat7);
    expect($cascade7)->toBe([
        'base_with_compensation' => '5626331.20',
        'output_vat' => '393843.18',
        'grand_total' => '6020174.38',
    ]);
    expect(VatVerifier::extractVatFromGross('5907647.76', TaxRegime::UsnVat5))->toBe('281316.56')
        ->and(VatVerifier::extractVatFromGross('6020174.38', TaxRegime::UsnVat7))->toBe('393843.18');

    // Забыли каскад в УСН 5% (начислили 5% только на S = 250000.00 вместо B = 281316.56) -> usn_cascade_vat_mismatch!
    $brokenCascade = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnVat5),
        rows: [],
        totals: [
            new VerifiableTotal('t1', null, 'Итого по смете', '5000000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Компенсация НДС при УСН', '626331.20', TotalKind::InputVatCompensation),
            new VerifiableTotal('t3', null, 'НДС 5%', '250000.00', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('t4', null, 'Всего с НДС', '5876331.20', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($brokenCascade)->hasCode('usn_cascade_vat_mismatch'))->toBeTrue();

    // 2. УСН без выходного НДС + компенсация входного НДС (ст. 145 НК РФ <= 20 млн ₽)
    $usnExempt = new VerifiableEstimate(
        passport: new VerifiablePassport(calcMethod: CalcMethod::BaseIndex, taxRegime: TaxRegime::UsnNoVatCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '5000000.00')],
        totals: [
            new VerifiableTotal('c1', null, 'Оплата труда рабочих', '1000000.00', TotalKind::Labor),
            new VerifiableTotal('c2', null, 'Эксплуатация машин', '500000.00', TotalKind::Machines),
            new VerifiableTotal('c3', 'c2', 'ЗПМ', '150000.00', TotalKind::MachinistSalary),
            new VerifiableTotal('c4', null, 'Материалы', '2000000.00', TotalKind::Materials),
            new VerifiableTotal('c5', null, 'Оборудование', '300000.00', TotalKind::Equipment),
            new VerifiableTotal('c6', null, 'НР', '800000.00', TotalKind::Overhead),
            new VerifiableTotal('c7', null, 'СП', '400000.00', TotalKind::Profit),
            new VerifiableTotal('t1', null, 'Итого по смете', '5000000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Компенсация затрат на уплату НДС при УСН', '626331.20', TotalKind::InputVatCompensation),
            new VerifiableTotal('t3', null, 'Всего по смете (НДС не облагается)', '5626331.20', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($usnExempt)->status)->toBe(EstimateValidationStatus::Valid);

    // 3. ОСНО НДС 22% (2026) — валидный + инерционная галлюцинация LLM 20% вместо 22% (non-reaskable!)
    $osno22Ok = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '100000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '100000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '22000.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего по смете с НДС', '122000.00', TotalKind::GrandTotal),
            new VerifiableTotal('t4', null, 'Возвратные суммы', '5000.00', TotalKind::ReturnableInformational),
        ],
    );
    expect($verifier->verify($osno22Ok)->status)->toBe(EstimateValidationStatus::Valid);

    $osno22Inertia = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '100000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '20000.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего с НДС', '120000.00', TotalKind::GrandTotal),
        ],
    );
    $inertiaRes = $verifier->verify($osno22Inertia);
    expect($inertiaRes->hasCode('vat_rate_inertia_20_vs_22'))->toBeTrue()
        ->and($inertiaRes->diagnosticsByCode('vat_rate_inertia_20_vs_22')[0]->nonReaskable)->toBeTrue()
        ->and($inertiaRes->repairTargets)->toBe([]);

    // 4. Переходный 20% и прямой пересчёт 20% → 22% (строго S * 1.22, НЕ T_2025 * 1.01667!)
    expect(VatVerifier::recalculateTransitionalVat20To22('1000000.00'))->toBe([
        'vat' => '220000.00',
        'total' => '1220000.00',
    ]);
    $transitionalWrong = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::TransitionalVat20, documentDate: '2026-02-01'),
        rows: [],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1000000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '220000.00', TotalKind::Vat, rate: '22'),
            // Ошибочный пересчёт 1_200_000 * 1.01667 = 1_220_004.00 вместо 1_220_000.00!
            new VerifiableTotal('t3', null, 'Всего с НДС', '1220004.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($transitionalWrong)->hasCode('vat_transitional_recalc_error'))->toBeTrue();

    // 5. Льготный НДС 10% + смешанные ставки (22% СМР + 10% медоборудование)
    $mixedVat = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::ReducedVat10),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '1500000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1500000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22% (СМР)', '220000.00', TotalKind::Vat, rate: '22', taxableBase: '1000000.00'),
            new VerifiableTotal('t3', null, 'НДС 10% (медоборудование)', '50000.00', TotalKind::Vat, rate: '10', taxableBase: '500000.00'),
            new VerifiableTotal('t4', null, 'Всего по смете с НДС', '1770000.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($mixedVat)->status)->toBe(EstimateValidationStatus::Valid);

    // 6. Без НДС и без компенсации (vat_0 / no_vat)
    $noVat = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', totalPriceCurr: '250000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого по смете', '250000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Всего по смете (НДС не облагается)', '250000.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($noVat)->status)->toBe(EstimateValidationStatus::Valid);
});

// =================================================================================================
// GOLDEN UNIT TEST 3 (R3): НР/СП 3 гипотезы, запрет K=1.03/1.15 (209/210/пр), стек разделов и gap detector
// =================================================================================================
test('3 гипотезы НР/СП, запрет K=1.03/1.15 по 209/пр (пп. 109,110,112,113), стек разделов и SectionRepairTarget', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 3 гипотезы округления процента НР/СП: ФОТ = 10000.00, R_base = 65%, K = 0.8555 -> R*K = 55.6075%
    // (a) integer: 56% -> 5600.00
    // (b) two_decimals: 55.61% -> 5561.00
    // (c) unrounded (7-digit K): 55.6075% -> 5560.75
    $hyps = NrSpVerifier::evaluateNrSpHypotheses('10000.00', '65', '0.8555');
    expect($hyps)->toBe([
        'integer' => '5600.00',
        'two_decimals' => '5561.00',
        'unrounded' => '5560.75',
    ]);

    foreach ($hyps as $expectedMode => $amount) {
        $est = new VerifiableEstimate(
            rows: [
                new VerifiableRow(
                    rowIndex: 1,
                    rowType: RowType::Item,
                    name: "Позиция ({$expectedMode})",
                    fotCurr: '10000.00',
                    spRateBase: '65',
                    spCoeff: '0.8555',
                    spAmount: $amount,
                ),
            ],
        );
        $res = $verifier->verify($est);
        expect($res->status)->toBe(EstimateValidationStatus::Valid)
            ->and($res->detectedNrSpRoundingMode)->toBe($expectedMode);
    }

    // Запрет п. 27.1 812/пр (Приказ № 209/пр с 20.10.2026): K = 1.03 и 1.15 на пп. 109, 110, 112, 113!
    foreach ([109, 110, 112, 113] as $bannedItem) {
        foreach (['1.03', '1.15'] as $bannedK) {
            $bannedEst = new VerifiableEstimate(
                passport: new VerifiablePassport(frsnDate: '2026-10-20'),
                rows: [
                    new VerifiableRow(
                        rowIndex: 1,
                        rowType: RowType::Item,
                        name: "ПРР/перевозка п. {$bannedItem}",
                        fotCurr: '10000.00',
                        nrRateBase: '80',
                        nrCoeff: $bannedK,
                        nrAmount: NrSpVerifier::evaluateNrSpHypotheses('10000.00', '80', $bannedK)['two_decimals'],
                        nrTableItem: $bannedItem,
                        spRateBase: '25', // вне диапазона 36..140% -> аудит 210/пр
                    ),
                ],
            );
            $auditRes = $verifier->verify($bannedEst);
            // K=1.03 и 1.15 запрещены Приказом № 209/пр с 20.10.2026: они исключаются из валидного расчёта НР,
            // поэтому зависящая от них сумма НР помечается nr_arithmetic_mismatch и аудитами 209/210/пр.
            expect($auditRes->hasCode('audit_209_pr_banned_coeff'))->toBeTrue()
                ->and($auditRes->hasCode('audit_210_pr_sp_range'))->toBeTrue()
                ->and($auditRes->hasCode('nr_arithmetic_mismatch'))->toBeTrue()
                ->and($auditRes->status)->toBe(EstimateValidationStatus::Suspicious);
        }
    }

    // До даты вступления в силу (frsn_date < 2026-10-20) аудит 209/210/пр не срабатывает
    $preOrderEst = new VerifiableEstimate(
        passport: new VerifiablePassport(frsnDate: '2026-09-01'),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'ПРР до 20.10.2026',
                nrCoeff: '1.03',
                nrTableItem: 109,
                spRateBase: '25',
            ),
        ],
    );
    $preRes = $verifier->verify($preOrderEst);
    expect($preRes->hasCode('audit_209_pr_banned_coeff'))->toBeFalse()
        ->and($preRes->hasCode('audit_210_pr_sp_range'))->toBeFalse();

    // Иерархический стек [section_acc, subsection_acc] (исправляет EV-1 баг сброса раздела на подразделе!)
    // + дробные номера позиций (9.1, 9.2, 7.2.1) + приоритетный поиск итогов (игнорирует «Итого прямые затраты»)
    $hierarchyRows = [
        new EstimateRow(row_index: 1, row_type: RowType::SectionHeader, name: 'Раздел 1. Общестроительные'),
        new EstimateRow(row_index: 2, row_type: RowType::SubsectionHeader, name: 'Подраздел 1.1'),
        new EstimateRow(row_index: 3, row_type: RowType::Item, name: 'Поз 1', source_position_number: '1', code: 'ГЭСН-1', unit: 'м2', quantity: '1', total_price_curr: '100.00'),
        new EstimateRow(row_index: 4, row_type: RowType::Item, name: 'Поз 1.1', source_position_number: '1.1', code: 'ТЦ_1', unit: 'шт', quantity: '1', total_price_curr: '50.00'),
        new EstimateRow(row_index: 5, row_type: RowType::Subtotal, name: 'Итого по подразделу 1.1', total_price_curr: '150.00'),
        new EstimateRow(row_index: 6, row_type: RowType::SubsectionHeader, name: 'Подраздел 1.2'),
        new EstimateRow(row_index: 7, row_type: RowType::Item, name: 'Поз 2', source_position_number: '2', code: 'ГЭСН-2', unit: 'м3', quantity: '1', total_price_curr: '200.00'),
        new EstimateRow(row_index: 8, row_type: RowType::Subtotal, name: 'Итого по подразделу 1.2', total_price_curr: '200.00'),
        new EstimateRow(row_index: 9, row_type: RowType::Subtotal, name: 'Итого по разделу 1', total_price_curr: '350.00'),
    ];
    $hierarchyTotals = new EstimateTotalsBlock(footer: [
        new TotalLine(label: 'Итого прямые затраты', value: '210.00'),
        new TotalLine(label: 'Всего по смете', value: '350.00'),
    ]);
    $validatorReport = (new EstimateValidator)->validate(rowsExpected: 3, rows: $hierarchyRows, totals: $hierarchyTotals);
    expect($validatorReport->status)->toBe(EstimateValidationStatus::Valid)
        ->and($validatorReport->notes)->toBe([]);

    // Разрыв нумерации 41 → 44 + дефицит суммы раздела → точный SectionRepairTarget!
    $gapEstimate = new VerifiableEstimate(
        rows: [
            new VerifiableRow(rowIndex: 1, rowType: RowType::SectionHeader, name: 'Раздел 3. Кровля', pageNumber: 4),
            new VerifiableRow(rowIndex: 2, rowType: RowType::Item, sourcePositionNumber: '41', name: 'Стропила', totalPriceCurr: '1000.00', pageNumber: 4),
            new VerifiableRow(rowIndex: 3, rowType: RowType::Item, sourcePositionNumber: '44', name: 'Конёк', totalPriceCurr: '500.00', pageNumber: 5),
            new VerifiableRow(rowIndex: 4, rowType: RowType::Subtotal, name: 'Итого по разделу 3', totalPriceCurr: '2500.00', pageNumber: 5),
        ],
    );
    $gapRes = $verifier->verify($gapEstimate);
    expect($gapRes->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($gapRes->repairTargets)->toHaveCount(1)
        ->and($gapRes->repairTargets[0]->sectionId)->toBe('Раздел 3. Кровля')
        ->and($gapRes->repairTargets[0]->pageRange)->toBe('4-5')
        ->and($gapRes->repairTargets[0]->missingPositionNumbers)->toBe(['42', '43'])
        ->and($gapRes->repairTargets[0]->declaredSubtotal)->toBe('2500.00')
        ->and($gapRes->repairTargets[0]->computedSubtotal)->toBe('1500.00')
        ->and($gapRes->repairTargets[0]->delta)->toBe('1000.00');
});

// =================================================================================================
// GOLDEN UNIT TEST 4 (R3): UnitNormalizer ("1 000 шт"), 421/пр 7 знаков, Variant A/B, whole-ruble, ×1000
// =================================================================================================
test('UnitNormalizer (1 000 шт), unit_multiplier_mismatch, 7 знаков 421/пр, Variant A/B, целорублевый режим и ×1000', function (): void {
    // UnitNormalizer: exact deterministic BCMath parsing (both shared and analyzer facade!)
    expect(UnitNormalizer::normalize('1 000 шт'))->toBe(['unit_base' => 'шт', 'unit_multiplier' => '1000'])
        ->and(AnalyzerUnitNormalizer::normalize("1\u{00A0}000 шт"))->toBe(['unit_base' => 'шт', 'unit_multiplier' => '1000'])
        ->and(UnitNormalizer::normalize('1000 шт.'))->toBe(['unit_base' => 'шт.', 'unit_multiplier' => '1000'])
        ->and(UnitNormalizer::normalize('100 м2'))->toBe(['unit_base' => 'м2', 'unit_multiplier' => '100'])
        ->and(UnitNormalizer::normalize('10 м3'))->toBe(['unit_base' => 'м3', 'unit_multiplier' => '10'])
        ->and(UnitNormalizer::normalize('100 м'))->toBe(['unit_base' => 'м', 'unit_multiplier' => '100'])
        ->and(UnitNormalizer::normalize('10 т'))->toBe(['unit_base' => 'т', 'unit_multiplier' => '10'])
        ->and(UnitNormalizer::normalize('1 шт'))->toBe(['unit_base' => 'шт', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::normalize('0,5 т'))->toBe(['unit_base' => 'т', 'unit_multiplier' => '0.5'])
        ->and(UnitNormalizer::normalize('0 шт'))->toBe(['unit_base' => '0 шт', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::normalize('-10 шт'))->toBe(['unit_base' => '-10 шт', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::normalize('100'))->toBe(['unit_base' => '100', 'unit_multiplier' => '1'])
        ->and(UnitNormalizer::normalize(null))->toBe(['unit_base' => null, 'unit_multiplier' => '1']);

    $verifier = new EstimateArithmeticVerifier;

    // Level 1 unit_multiplier_mismatch (warning, nonReaskable, no repair target!):
    // Q = 5000 (вместо 5 при '1 000 шт'), P = 200.00, C = 1000.00 -> (5000 / 1000) * 200 = 1000.00!
    $multMismatchEst = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кирпич',
                unit: '1 000 шт',
                quantity: '5000',
                unitPriceCurr: '200.00',
                totalPriceCurr: '1000.00',
            ),
        ],
    );
    $multRes = $verifier->verify($multMismatchEst);
    expect($multRes->hasCode('unit_multiplier_mismatch'))->toBeTrue()
        ->and($multRes->hasCode('row_arithmetic_mismatch'))->toBeFalse()
        ->and($multRes->diagnosticsByCode('unit_multiplier_mismatch')[0]->severity)->toBe('warning')
        ->and($multRes->diagnosticsByCode('unit_multiplier_mismatch')[0]->nonReaskable)->toBeTrue()
        ->and($multRes->repairTargets)->toBe([]);

    // Dual intermediate rounding Variant A vs Variant B (Q=3, P=10.01, K=1.15):
    // Variant A: bcround(3 * 10.01 * 1.15, 2) = bcround(34.5345, 2) = 34.53
    // Variant B: bcround(3 * bcround(10.01 * 1.15, 2), 2) = bcround(3 * 11.51, 2) = 34.53 (try Q=100, P=1.004, K=1.15:
    //   A: bcround(100 * 1.004 * 1.15, 2) = 115.46; B: bcround(100 * bcround(1.004 * 1.15 = 1.1546 -> 1.15, 2), 2) = 115.00!)
    foreach (['115.46', '115.00'] as $dualTotal) {
        $dualEst = new VerifiableEstimate(
            rows: [
                new VerifiableRow(
                    rowIndex: 1,
                    rowType: RowType::Item,
                    name: 'Позиция с промежуточным округлением',
                    quantity: '100',
                    unitPriceCurr: '1.004',
                    totalPriceCurr: $dualTotal,
                    modifiers: [new VerifiableModifier(value: '1.15')],
                ),
            ],
        );
        expect($verifier->verify($dualEst, new VerificationContext(overrideLineToleranceRub: '0.00', overrideCoefficientToleranceRub: '0.00'))->status)
            ->toBe(EstimateValidationStatus::Valid);
    }

    // Whole-ruble mode autodetection (>= 5 items, >= 90% ending in .00)
    $wholeRows = array_map(
        static fn (int $i): VerifiableRow => new VerifiableRow($i, RowType::Item, "Поз {$i}", totalPriceCurr: (string) ($i * 100).'.00'),
        range(1, 5),
    );
    expect(RoundingPolicy::detectWholeRubleMode($wholeRows))->toBeTrue();

    // Scale ×1000 autodetection (ОС / ССРСС, п. 42 421/пр): items sum = 125450.00 ₽, footer = 125.45 тыс. руб.
    $scaleEst = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::ObjectEstimate, unitScaleRub: 1000),
        rows: [
            new VerifiableRow(1, RowType::Item, 'ЛСР-1', totalPriceCurr: '100000.00'),
            new VerifiableRow(2, RowType::Item, 'ЛСР-2', totalPriceCurr: '25450.00'),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого по смете', '125.45', TotalKind::SubtotalNoVat),
        ],
    );
    $scaleRes = $verifier->verify($scaleEst);
    expect($scaleRes->scaleThousandDetected)->toBeTrue()
        ->and($scaleRes->hasCode('scale_thousand_detected'))->toBeTrue()
        ->and($scaleRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($scaleRes->repairTargets)->toBe([]);
});

// =================================================================================================
// GOLDEN UNIT TEST 5 (R3): Безопасный QuantityFormulaEvaluator (ZERO dynamic PHP evaluation) + ВОР NO PRICES + ВОР↔ЛСР
// =================================================================================================
test('безопасный BCMath QuantityFormulaEvaluator (ZERO dynamic PHP evaluation) и ВОР (NO PRICES, формулы, ВОР↔ЛСР 250 символов)', function (): void {
    // Static security check: strictly ZERO dynamic PHP evaluation in QuantityFormulaEvaluator!
    $source = file_get_contents(base_path('app/Services/Procurement/Extraction/Verification/QuantityFormulaEvaluator.php'));
    if ($source === false) {
        throw new RuntimeException('Не удалось прочитать QuantityFormulaEvaluator');
    }
    expect($source)->toBeString()
        ->and(preg_match('/\beval\s*\(/i', $source))->toBe(0);

    $eval = new QuantityFormulaEvaluator;

    // Exact BCMath math with Russian decimal commas, thousands spaces, unary minus, parentheses, 7 sig-digits HalfAwayFromZero
    expect($eval->evaluate('1,5 * (2 + 3,5)')->value)->toBe('8.250000')
        ->and($eval->evaluate('1 000,5 * 2')->value)->toBe('2001.000')
        ->and($eval->evaluate('-1,5 * -(2 + 3,5)')->value)->toBe('8.250000')
        ->and($eval->evaluate('10 / 3')->value)->toBe('3.333333')
        ->and($eval->evaluate('2 / 3')->value)->toBe('0.6666667')
        ->and($eval->evaluate('10 / (2 - 2)')->errorCode)->toBe('division_by_zero')
        ->and($eval->evaluate(str_repeat('(', 40).'1'.str_repeat(')', 40))->errorCode)->toBe('max_depth_exceeded')
        ->and($eval->evaluate(str_repeat('1+', 300).'1')->errorCode)->toBe('expression_too_long')
        ->and($eval->evaluate("system('id')")->errorCode)->toBe('invalid_character')
        ->and($eval->evaluate('1; phpinfo()')->errorCode)->toBe('invalid_character')
        ->and($eval->evaluate('1 2')->errorCode)->toBe('unexpected_token');

    // VOR NO PRICES mode + formula check + VOR <-> LSR cross-check with 250-char prefix & scaled units
    $verifier = new EstimateArithmeticVerifier;
    $longPrefix250 = str_repeat('Устройство монолитной железобетонной плиты перекрытия ', 5); // > 250 chars
    $vorName = mb_substr($longPrefix250, 0, 250).' (продолжение ВОР)';
    $lsrName = mb_substr($longPrefix250, 0, 250).' (обрезано РИК)';

    $pairedLsr = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate),
        rows: [
            new VerifiableRow(1, RowType::Item, $lsrName, unit: '100 м2', quantity: '0.0825'), // 0.0825 * 100 = 8.25 м2
            new VerifiableRow(2, RowType::Item, 'Окраска стен', unit: 'м2', quantity: '50.00'),
        ],
    );

    $vorValid = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities),
        rows: [
            new VerifiableRow(1, RowType::Item, $vorName, unit: 'м²', quantity: '8.25', vorFormula: '1,5 * (2 + 3,5)', vorProjectLink: 'КЖ-12'),
            new VerifiableRow(2, RowType::Item, 'Окраска стен', unit: 'м2', quantity: '50.00', vorFormula: '10 * 5', vorProjectLink: 'АР-04'),
        ],
    );
    $vorRes = $verifier->verify($vorValid, new VerificationContext(pairedLsr: $pairedLsr));
    expect($vorRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($vorRes->diagnostics)->toBe([]);

    // VOR mismatch: formula mismatch + LSR volume mismatch + unexpected price (all non-reaskable warnings!)
    $vorBad = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities),
        totalAmount: '1000.00',
        rows: [
            new VerifiableRow(1, RowType::Item, 'Окраска стен', unit: 'м2', quantity: '60.00', vorFormula: '10 * 5', totalPriceCurr: '1000.00'),
        ],
    );
    $vorBadRes = $verifier->verify($vorBad, new VerificationContext(pairedLsr: $pairedLsr));
    expect($vorBadRes->hasCode('vor_formula_mismatch'))->toBeTrue()
        ->and($vorBadRes->hasCode('vor_lsr_volume_mismatch'))->toBeTrue()
        ->and($vorBadRes->hasCode('vor_unexpected_price'))->toBeTrue()
        ->and($vorBadRes->repairTargets)->toBe([]);
});

// =================================================================================================
// GOLDEN UNIT TEST 6 (R3): 6 классов исключений + Уровень 4 КС-2 / КС-3 / НМЦК
// =================================================================================================
test('все 6 классов исключений и инварианты Уровня 4 (КС-2↔ЛСР, КС-3 монотонность/баланс/КС-2, НМЦК)', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 6 Exception Classes:
    // 1. Deductible/replacement (Q<0, total<0, FOT/NR/SP unchanged)
    // 2. Unaccounted material (ТЦ_..., reverse BIM P_base ±0.02, NR/SP=0)
    // 3. Equipment (Q*P + transport + zsr, NR/SP=0)
    // 4. Extra haul >30km (integer extra km) & PRR (FOT=0)
    // 5. Returnable sums (ReturnableInformational + "К оплате = Всего - Возврат")
    // 6. PNR (Load+Idle=100) & Restoration (НР = 21.9% ПЗ, СП = 8% (ПЗ + НР))
    $exceptionsEst = new VerifiableEstimate(
        passport: new VerifiablePassport(
            estimateType: EstimateType::LocalEstimate,
            calcMethod: CalcMethod::BaseIndex,
        ),
        rows: [
            // Class 1: Deductible replacement row (negative qty & total allowed!)
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Исключить старую плитку (за минусом)',
                quantity: '-10',
                unitPriceCurr: '500.00',
                totalPriceCurr: '-5000.00',
                isDeductible: true,
            ),
            // Class 2: Unaccounted material ТЦ_... with reverse BIM price: 1000.00 / 8.50 = 117.647 -> 117.65
            new VerifiableRow(
                rowIndex: 2,
                rowType: RowType::Item,
                code: 'ТЦ_14.1.01_7701234567_01_01_2026',
                name: 'Смесь сухая (неучтённый материал по КА)',
                quantity: '2',
                unitPriceBase: '117.65',
                unitPriceCurr: '1000.00',
                indexValue: '8.50',
                totalPriceCurr: '2000.00',
                isUnaccountedMaterial: true,
            ),
            // Class 3: Equipment with transport_cost + zsr_cost: 2 * 10000 + 1500 + 500 = 22000.00
            new VerifiableRow(
                rowIndex: 3,
                rowType: RowType::Item,
                code: 'ОБ-01',
                name: 'Насосная станция (оборудование)',
                quantity: '2',
                unitPriceCurr: '10000.00',
                totalPriceCurr: '22000.00',
                equipmentTransportCost: '1500.00',
                equipmentZsrCost: '500.00',
                isEquipment: true,
            ),
            // Class 4: Extra haul > 30 km (45 km -> extra 15 km integer) & PRR (FOT = 0 allowed)
            new VerifiableRow(
                rowIndex: 4,
                rowType: RowType::Item,
                code: 'ФССЦпг-01-01-01-045',
                name: 'Перевозка грузов автотранспортом на 45 км',
                quantity: '10',
                unitPriceCurr: '120.00',
                totalPriceCurr: '1200.00',
                haulDistanceKm: '45',
                isTransportOrPrr: true,
            ),
            // Class 6a: PNR (Load 60% + Idle 40% = 100%)
            new VerifiableRow(
                rowIndex: 5,
                rowType: RowType::Item,
                code: 'ГЭСНп01-01-001-01',
                name: 'Пусконаладочные работы (вхолостую и под нагрузкой)',
                quantity: '1',
                unitPriceCurr: '5000.00',
                totalPriceCurr: '5000.00',
                loadPercent: '60',
                idlePercent: '40',
                isPnr: true,
            ),
            // Class 6b: Restoration (база 1984 г.: ПЗ=10000, НР=21.9% ПЗ=2190, СП=8% (12190)=975.20 -> Итого 13165.20)
            new VerifiableRow(
                rowIndex: 6,
                rowType: RowType::Item,
                code: 'ССН-84-01-001',
                name: 'Реставрация лепного декора',
                directCostsCurr: '10000.00',
                ozpCurr: '4000.00',
                emCurr: '1000.00',
                matCurr: '5000.00',
                nrAmount: '2190.00',
                spAmount: '975.20',
                totalPriceCurr: '13165.20',
                isRestoration: true,
            ),
        ],
        totals: [
            // Sum of rows: -5000 + 2000 + 22000 + 1200 + 5000 + 13165.20 = 38365.20
            new VerifiableTotal('t1', null, 'Итого по смете', '38365.20', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Возвратные суммы', '1365.20', TotalKind::ReturnableInformational),
            new VerifiableTotal('t3', null, 'К оплате', '37000.00'),
        ],
    );
    expect($verifier->verify($exceptionsEst)->status)->toBe(EstimateValidationStatus::Valid);

    // KS-2 cumulative volume check against paired LSR: ∑ Q_KS2 <= Q_LSR
    $lsr = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Кладка', sourcePositionNumber: '1', code: 'ГЭСН-08-01', unit: 'м3', quantity: '100.00'),
        ],
    );
    $ks2Prev = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::Act),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Кладка', estimatePositionNo: '1', code: 'ГЭСН-08-01', unit: 'м3', quantity: '60.00', unitPriceCurr: '1000.00', totalPriceCurr: '60000.00'),
        ],
    );
    $ks2Over = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::Act),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Кладка', estimatePositionNo: '1', code: 'ГЭСН-08-01', unit: 'м3', quantity: '50.00', unitPriceCurr: '1000.00', totalPriceCurr: '50000.00'),
        ],
    );
    expect($verifier->verify($ks2Over, new VerificationContext(pairedLsr: $lsr, pairedKs2Acts: [$ks2Prev]))->hasCode('ks2_cumulative_exceeds_lsr'))
        ->toBeTrue();

    // KS-3 monotonicity + recurrent period balance + KS-3 <-> KS-2 reconciliation + non-additive flag
    $prevKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate, periodEnd: '2026-02-28'),
        rows: [
            new VerifiableRow(1, RowType::SummaryRow, 'Всего работ', code: 'TOTAL', ks3SinceStart: '350000.00', ks3SinceYearStart: '170000.00', ks3ReportingPeriod: '170000.00'),
        ],
    );
    $ks2Period = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::Act),
        rows: [new VerifiableRow(1, RowType::Item, 'Монтаж', quantity: '1', unitPriceCurr: '130000.00', totalPriceCurr: '130000.00')],
        totals: [new VerifiableTotal('t1', null, 'Итого без НДС', '130000.00', TotalKind::SubtotalNoVat)],
    );
    $validKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate, taxRegime: TaxRegime::OsnoVat22, periodEnd: '2026-03-31'),
        rows: [
            // гр.4 = 350000 + 150000 = 500000; гр.5 = 170000 + 150000 = 320000; гр.6 = 130000 (КС-2) + 20000 (прямые) = 150000
            new VerifiableRow(1, RowType::SummaryRow, 'Всего работ', code: 'TOTAL', ks3SinceStart: '500000.00', ks3SinceYearStart: '320000.00', ks3ReportingPeriod: '150000.00'),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '150000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '33000.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего с НДС', '183000.00', TotalKind::GrandTotal),
        ],
    );
    $ks3Ok = $verifier->verify($validKs3, new VerificationContext(
        pairedKs2Acts: [$ks2Period],
        previousKs3: $prevKs3,
        ks3DirectCostsWithoutKs2: '20000.00',
    ));
    expect($ks3Ok->status)->toBe(EstimateValidationStatus::Valid)
        ->and($ks3Ok->metadata['non_additive_with_estimates'])->toBeTrue();

    // KS-3 monotonicity broken (гр.5 > гр.4) -> emits ks3_monotonicity_violation AND ks3_invariant_break repair target!
    $brokenKs3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate),
        rows: [
            new VerifiableRow(1, RowType::SummaryRow, 'Всего работ', ks3SinceStart: '100000.00', ks3SinceYearStart: '250000.00', ks3ReportingPeriod: '50000.00'),
        ],
    );
    $ks3Fail = $verifier->verify($brokenKs3);
    expect($ks3Fail->hasCode('ks3_monotonicity_violation'))->toBeTrue()
        ->and($ks3Fail->repairTargets)->toHaveCount(1)
        ->and($ks3Fail->repairTargets[0]->reason)->toBe('ks3_invariant_break');

    // NMCK cross-check: sums ONLY primary non-deduplicated LSRs (excludes duplicates, VOR, and reference KS-3!)
    $nmckPct = NmckVerifier::computeNmckVariance('1000000.00', [
        ['estimate_type' => EstimateType::LocalEstimate, 'total_amount' => '600000.00', 'is_duplicate' => false],
        ['estimate_type' => EstimateType::LocalEstimate, 'total_amount' => '450000.00', 'is_duplicate' => false],
        ['estimate_type' => EstimateType::LocalEstimate, 'total_amount' => '450000.00', 'is_duplicate' => true], // excluded duplicate
        ['estimate_type' => EstimateType::BillOfQuantities, 'total_amount' => '999999.00', 'is_duplicate' => false], // excluded VOR
        ['estimate_type' => EstimateType::SummaryCertificate, 'total_amount' => '500000.00', 'is_duplicate' => false], // excluded ref KS-3
    ]);
    // (1050000 - 1000000) / 1000000 * 100 = +5.00%
    expect($nmckPct)->toBe('5.00');
});

// =================================================================================================
// GOLDEN UNIT TEST 7 (R3): Бюджетный ReaskPolicy (max 2, <= 35%, non-reaskable guards, terminal fallback)
// =================================================================================================
test('ReaskPolicy соблюдает max 2, потолок <= 35%, запрет на детерминированные флаги и терминальный arithmetic_discrepancy_flagged', function (): void {
    $verifier = new EstimateArithmeticVerifier;
    $policy = new ReaskPolicy;

    // 1. Resolvable SectionRepairTarget on attempt 0 & attempt 1 within 35% cost cap -> APPROVED!
    $gapResult = $verifier->verify(new VerifiableEstimate(
        rows: [
            new VerifiableRow(1, RowType::SectionHeader, 'Раздел 2', pageNumber: 3),
            new VerifiableRow(2, RowType::Item, 'Поз 10', sourcePositionNumber: '10', totalPriceCurr: '1000.00', pageNumber: 3),
            new VerifiableRow(3, RowType::Item, 'Поз 12', sourcePositionNumber: '12', totalPriceCurr: '500.00', pageNumber: 4),
            new VerifiableRow(4, RowType::Subtotal, 'Итого по разделу 2', totalPriceCurr: '2200.00', pageNumber: 4),
        ],
    ));

    $attempt1 = $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.35', // exact 35% boundary -> ALLOWED!
        analysisTrack: 'track_3_llm',
        previousJobId: 'job-prev-1',
    ));
    expect($attempt1->shouldReask)->toBeTrue()
        ->and($attempt1->reason)->toBe('repair_target_approved')
        ->and($attempt1->purpose)->toBe('repair')
        ->and($attempt1->promptStep)->toBe('extraction:repair')
        ->and($attempt1->escalationModel)->toBe('gpt-6.2-sol')
        ->and(ExtractionFixture::field($attempt1->repairPayload, 'targets.0.missing_position_numbers'))->toBe(['11'])
        ->and(ExtractionFixture::field($attempt1->repairPayload, 'targets.0.delta'))->toBe('700.00');

    // Attempt 2 (reaskCount = 1 >= max 1) -> REFUSED with reask_exhausted (ONE re-ask per document contract!)
    $exhausted = $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 1,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.10',
        cumulativeReaskCostUsd: '0.15',
        analysisTrack: 'track_3_llm',
    ));
    expect($exhausted->shouldReask)->toBeFalse()
        ->and($exhausted->reason)->toBe('reask_exhausted')
        ->and($exhausted->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged)
        ->and(ExtractionFixture::field($exhausted->structuredValidationNotes, 'status'))->toBe('arithmetic_discrepancy_flagged')
        ->and(ExtractionFixture::field($exhausted->structuredValidationNotes, 'anomalous_row_indexes'))->toContain(2, 3, 4)
        ->and(ExtractionFixture::field($exhausted->structuredValidationNotes, 'delta'))->toBe('700.00');

    // Zero/unavailable pricing (primary = 0 & estimated = 0, or null) -> REFUSED as budget_pricing_unavailable!
    $zeroZeroPricing = $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '0.00000000',
        reaskEstimatedCostUsd: '0.00000000',
        analysisTrack: 'track_3_llm',
    ));
    expect($zeroZeroPricing->shouldReask)->toBeFalse()
        ->and($zeroZeroPricing->reason)->toBe('budget_pricing_unavailable')
        ->and($zeroZeroPricing->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);

    // Budget cap exceeded (> 35%: 0.36 > 0.35) -> REFUSED + terminal arithmetic_discrepancy_flagged!
    $overBudget = $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.36',
        analysisTrack: 'track_3_llm',
    ));
    expect($overBudget->shouldReask)->toBeFalse()
        ->and($overBudget->reason)->toBe('budget_cap_exceeded')
        ->and($overBudget->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);

    // Discrepancy ratio > 35% -> REFUSED + terminal arithmetic_discrepancy_flagged!
    $overRatio = $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.10',
        analysisTrack: 'track_3_llm',
        discrepancyRatio: '0.40',
    ));
    expect($overRatio->shouldReask)->toBeFalse()
        ->and($overRatio->reason)->toBe('discrepancy_ratio_exceeded')
        ->and($overRatio->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);

    // Track 1 & BOTH Track 2a constants: deterministic source errors -> NEVER reask!
    foreach (['track_1_native', 'track_2a_hybrid_excel', 'track_2a_smeta_ru_structured'] as $detTrack) {
        $detDecision = $policy->decide($gapResult, new ReaskBudgetContext(
            reaskCount: 0,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.05',
            analysisTrack: $detTrack,
        ));
        expect($detDecision->shouldReask)->toBeFalse()
            ->and($detDecision->reason)->toBe('deterministic_track_source_error')
            ->and($detDecision->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);
    }

    // Non-reaskable deterministic flags (×1000, vat_rate_inertia, unit_multiplier_mismatch, vor_formula_mismatch, 209/210/пр) -> NEVER reask!
    $nonReaskableEst = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22, frsnDate: '2026-10-20', incompleteArpsResources: true),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Кирпич', unit: '1 000 шт', quantity: '2000', unitPriceCurr: '500.00', totalPriceCurr: '1000.00', nrTableItem: 109, nrCoeff: '1.03'),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '200.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего с НДС', '1200.00', TotalKind::GrandTotal),
        ],
    );
    $nonReaskRes = $verifier->verify($nonReaskableEst);
    $nonReaskDec = $policy->decide($nonReaskRes, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.05',
        analysisTrack: 'track_3_llm',
    ));
    expect($nonReaskDec->shouldReask)->toBeFalse()
        ->and($nonReaskDec->reason)->toBe('only_non_reaskable_diagnostics');

    // Banned model guard: gemini-4-argon MUST be rejected!
    expect(fn () => $policy->decide($gapResult, new ReaskBudgetContext(
        reaskCount: 0,
        primaryCostUsd: '1.00',
        reaskEstimatedCostUsd: '0.10',
        analysisTrack: 'track_3_llm',
        escalationModel: 'gemini-4-argon',
    )))->toThrow(InvalidArgumentException::class);
});

// =================================================================================================
// DUAL REVIEW R1 REGRESSIONS (Groups 2, 3, 4): Hard ReaskPolicy Invariants, 421/pr Sig-Digits & Modifiers,
// NR/SP & Sections, All 5 Tax Regimes 425-FZ, KS-3 / VOR / MarketAnalysis
// =================================================================================================
test('жёсткие максимумы ReaskPolicy, валидация стоимости, авто-деривация ratio и vat_inertia terminal status', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1. Settings с завышенными лимитами (max=5, cap=0.90) жёстко обрезаются до max 2 и cap 0.35!
    $looseSettings = EstimateParsingSettings::fake([
        'screening_preview_head_pages' => 3,
        'screening_preview_tail_pages' => 2,
        'screening_excel_preview_head_rows' => 20,
        'screening_excel_preview_tail_rows' => 10,
        'screening_confidence_low' => 0.50,
        'screening_confidence_high' => 0.85,
        'deterministic_native_enabled' => false,
        'hybrid_excel_mapper_enabled' => false,
        'enable_content_hash_reuse' => false,
        'enable_sibling_format_dedup' => false,
        'api_window_pages' => 10,
        'api_window_overlap_pages' => 2,
        'attached_dialogue_max_pages' => 120,
        'max_estimates_per_document' => 20,
        'pdf_vision_ocr_ratio_threshold' => 0.25,
        'default_vat_rate' => 0.22,
        'allowed_vat_rates' => [0.0, 0.05, 0.07, 0.10, 0.20, 0.22],
        'usn_compensation_nr_share' => '0.1712',
        'usn_compensation_sp_share' => '0.12',
        'usn_input_vat_rate' => '0.22',
        'nr_sp_rate_rounding_mode' => 'auto',
        'line_rounding_tolerance_rub' => '0.01',
        'line_rounding_tolerance_pct' => 0.005,
        'section_tolerance_pct' => 0.01,
        'legacy_whole_ruble_mode' => false,
        'max_reasks_per_document' => 5,
        'reask_budget_cap_ratio' => 0.90,
    ], loadMissingValues: false);
    try {
        $clampedPolicy = new ReaskPolicy($looseSettings);

        $repairEst = new VerifiableEstimate(
            passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation),
            rows: [
                new VerifiableRow(1, RowType::Item, 'Монтаж', unit: 'шт', quantity: '1', unitPriceCurr: '650.00', totalPriceCurr: '650.00'),
            ],
            totals: [
                new VerifiableTotal('t1', null, 'Всего', '1000.00', TotalKind::GrandTotal),
            ],
        );
        $res = $verifier->verify($repairEst);

        // При reaskCount = 1 даже при settings.max_reasks_per_document = 5 обязателен отказ reask_exhausted!
        $atHardMax = $clampedPolicy->decide($res, new ReaskBudgetContext(
            reaskCount: 1,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.05',
            cumulativeReaskCostUsd: '0.10',
            analysisTrack: 'track_3_llm',
        ));
        expect($atHardMax->shouldReask)->toBeFalse()
            ->and($atHardMax->reason)->toBe('reask_exhausted')
            ->and($res->hasCode('cost_coverage_shortfall'))->toBeTrue()
            ->and($atHardMax->terminalStatus)->toBe(EstimateValidationStatus::Suspicious);

        // Без explicit discrepancyRatio вычисляется |1000 - 650| / |1000| = 0.35 (на границе -> разрешено!)
        $exact35 = $clampedPolicy->decide($res, new ReaskBudgetContext(
            reaskCount: 0,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.35',
            cumulativeReaskCostUsd: '0.00',
            analysisTrack: 'track_3_llm',
        ));
        expect($exact35->shouldReask)->toBeTrue();

        // Без explicit discrepancyRatio: 0.3501 > 0.35 (даже при settings cap=0.90) -> discrepancy_ratio_exceeded!
        $over3501Est = new VerifiableEstimate(
            passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation),
            rows: [
                new VerifiableRow(1, RowType::Item, 'Монтаж', unit: 'шт', quantity: '1', unitPriceCurr: '6499.00', totalPriceCurr: '6499.00'),
            ],
            totals: [
                new VerifiableTotal('t1', null, 'Всего', '10000.00', TotalKind::GrandTotal),
            ],
        );
        $over3501 = $clampedPolicy->decide($verifier->verify($over3501Est), new ReaskBudgetContext(
            reaskCount: 0,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.05',
            analysisTrack: 'track_3_llm',
        ));
        expect($over3501->shouldReask)->toBeFalse()
            ->and($over3501->reason)->toBe('discrepancy_ratio_exceeded');

        // Нулевой знаменатель declared = 0 при diff != 0 -> discrepancy_ratio_exceeded (не деление на ноль).
        $zeroDeclaredEst = new VerifiableEstimate(
            passport: new VerifiablePassport(taxRegime: TaxRegime::VatExemptNoCompensation),
            rows: [
                new VerifiableRow(1, RowType::Item, 'Монтаж', unit: 'шт', quantity: '1', unitPriceCurr: '100.00', totalPriceCurr: '100.00'),
            ],
            totals: [
                new VerifiableTotal('t1', null, 'Всего', '0.00', TotalKind::GrandTotal),
            ],
        );
        $zeroDenom = $clampedPolicy->decide($verifier->verify($zeroDeclaredEst), new ReaskBudgetContext(
            reaskCount: 0,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.05',
            analysisTrack: 'track_3_llm',
        ));
        expect($zeroDenom->shouldReask)->toBeFalse()
            ->and($zeroDenom->reason)->toBe('discrepancy_ratio_exceeded');

        // Бюджет > 0.35 при ослабленных settings=0.90 всё равно режется жёстким порогом 0.35!
        $overBudget = $clampedPolicy->decide($res, new ReaskBudgetContext(
            reaskCount: 0,
            primaryCostUsd: '1.00',
            reaskEstimatedCostUsd: '0.36',
            analysisTrack: 'track_3_llm',
        ));
        expect($overBudget->shouldReask)->toBeFalse()
            ->and($overBudget->reason)->toBe('budget_cap_exceeded');

        // Некорректные / отрицательные cost strings бросают InvalidArgumentException до принятия решения.
        foreach ([
            ['primaryCostUsd' => '-0.01', 'reaskEstimatedCostUsd' => '0.05', 'cumulativeReaskCostUsd' => '0.00'],
            ['primaryCostUsd' => '1.00', 'reaskEstimatedCostUsd' => 'abc', 'cumulativeReaskCostUsd' => '0.00'],
            ['primaryCostUsd' => '1.00', 'reaskEstimatedCostUsd' => '0.05', 'cumulativeReaskCostUsd' => '-1'],
        ] as $badBudget) {
            expect(fn () => $clampedPolicy->decide($res, new ReaskBudgetContext(
                reaskCount: 0,
                primaryCostUsd: $badBudget['primaryCostUsd'],
                reaskEstimatedCostUsd: $badBudget['reaskEstimatedCostUsd'],
                cumulativeReaskCostUsd: $badBudget['cumulativeReaskCostUsd'],
            )))->toThrow(InvalidArgumentException::class);
        }

        // vat_rate_inertia_20_vs_22 (22% в паспорте, база 1000, НДС 200, всего 1200) -> terminal ArithmeticDiscrepancyFlagged!
        $inertiaEst = new VerifiableEstimate(
            passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
            rows: [
                new VerifiableRow(1, RowType::Item, 'Работа', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00'),
            ],
            totals: [
                new VerifiableTotal('t1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
                new VerifiableTotal('t2', null, 'НДС 22%', '200.00', TotalKind::Vat, rate: '22'),
                new VerifiableTotal('t3', null, 'Всего с НДС', '1200.00', TotalKind::GrandTotal),
            ],
        );
        $inertiaRes = $verifier->verify($inertiaEst);
        $inertiaDec = $clampedPolicy->decide($inertiaRes, new ReaskBudgetContext(0, '1.00', '0.05', analysisTrack: 'track_3_llm'));
        expect($inertiaRes->hasCode('vat_rate_inertia_20_vs_22'))->toBeTrue()
            ->and($inertiaDec->shouldReask)->toBeFalse()
            ->and($inertiaDec->reason)->toBe('only_non_reaskable_diagnostics')
            ->and($inertiaDec->terminalStatus)->toBe(EstimateValidationStatus::ArithmeticDiscrepancyFlagged);
    } finally {
        app()->forgetInstance(EstimateParsingSettings::class);
    }
});

test('отказ от unrounded fallback, ModifierKind::Qty, equipment без FOT, расхождение applied_rate и EST-XLSX-LSR-001 + нумерация разделов', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1. Нет безусловного unrounded fallback: qty=1000000, price=1, K=1.12345678 -> истинные 7 значащих цифр = 1.123457 -> 1123457.00;
    // при каноническом допуске округления 0.01 руб. неокруглённый вариант 1123456.80 строго отвергается!
    $strictCtx = new VerificationContext(overrideLineToleranceRub: '0.01', overrideCoefficientToleranceRub: '0.01');
    $unroundedReject = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Позиция с точным коэффициентом',
                unit: 'шт',
                quantity: '1000000',
                unitPriceCurr: '1.00',
                totalPriceCurr: '1123456.80',
                modifiers: [new VerifiableModifier('1.12345678', code: 'К', kind: ModifierKind::Correction)],
            ),
        ],
    );
    expect($verifier->verify($unroundedReject, $strictCtx)->hasCode('row_arithmetic_mismatch'))->toBeTrue();

    $roundedAccept = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Позиция с округлённым по 421/пр коэффициентом (7 значащих цифр)',
                unit: 'шт',
                quantity: '1000000',
                unitPriceCurr: '1.00',
                totalPriceCurr: '1123457.00',
                modifiers: [new VerifiableModifier('1.12345678', code: 'К', kind: ModifierKind::Correction)],
            ),
        ],
    );
    expect($verifier->verify($roundedAccept, $strictCtx)->status)->toBe(EstimateValidationStatus::Valid);

    // 2. ModifierKind::Qty влияет только на расход ресурса и НЕ умножается повторно в стоимость:
    // qty=10, norm=1, qty_mod=2 -> Q_r = 20, price=100 -> ожидаем 2000.00, отвергаем 4000.00 (двойной учёт)!
    $qtyMod = new VerifiableModifier('2', code: 'К=2', kind: ModifierKind::Qty);
    $doubleQtyMod = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Монтаж с количественным коэффициентом',
                unit: 'шт',
                quantity: '10',
                unitPriceCurr: '200.00',
                totalPriceCurr: '2000.00',
                resources: [new VerifiableResource(ResourceType::Material, 'Материал', normConsumption: '1', quantity: '20', priceCurr: '100.00', totalCurr: '4000.00', modifiers: [$qtyMod])],
            ),
        ],
    );
    expect($verifier->verify($doubleQtyMod)->hasCode('resource_arithmetic_mismatch'))->toBeTrue();

    $singleQtyMod = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Монтаж с количественным коэффициентом',
                unit: 'шт',
                quantity: '10',
                unitPriceCurr: '200.00',
                totalPriceCurr: '2000.00',
                resources: [new VerifiableResource(ResourceType::Material, 'Материал', normConsumption: '1', quantity: '20', priceCurr: '100.00', totalCurr: '2000.00', modifiers: [$qtyMod])],
            ),
        ],
    );
    expect($verifier->verify($singleQtyMod)->status)->toBe(EstimateValidationStatus::Valid);

    // 3. Оборудование и неучтённые материалы: zero NR/SP проверяется ДАЖЕ при отсутствии FOT!
    $equipNrNoFot = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Оборудование с ошибочными НР',
                unit: 'шт',
                quantity: '1',
                unitPriceCurr: '1000.00',
                totalPriceCurr: '1500.00',
                directCostsCurr: '1000.00',
                nrAmount: '500.00',
                resources: [new VerifiableResource(ResourceType::Equipment, 'Насос', quantity: '1', priceCurr: '1000.00')],
            ),
        ],
    );
    expect($verifier->verify($equipNrNoFot)->hasCode('nr_arithmetic_mismatch'))->toBeTrue();

    // 4. Несовпадение rBase * K и явно переданного applied_rate (base=100%, K=1, applied=200%, NR=2000) -> флаг!
    $appliedConflict = new VerifiableEstimate(
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Работа с конфликтом ставок НР',
                fotCurr: '1000.00',
                nrRateBase: '100',
                nrCoeff: '1',
                nrRateApplied: '200',
                nrAmount: '2000.00',
            ),
        ],
    );
    expect($verifier->verify($appliedConflict)->hasCode('nr_arithmetic_mismatch'))->toBeTrue();

    // 5. EST-XLSX-LSR-001 (строки Итого прямые затраты, ФОТ, НР, СП, Всего по позиции) НЕ закрывают раздел о 0.00,
    //    а при переходе через SectionHeader счётчик позиций сбрасывается и ловит пропуск [2] в Разделе 2!
    $lsrWithSubtotalsAndSectionGap = new VerifiableEstimate(
        rows: [
            new VerifiableRow(1, RowType::SectionHeader, 'Раздел 1. Строительные работы'),
            new VerifiableRow(2, RowType::SubsectionHeader, 'Кровля'),
            new VerifiableRow(3, RowType::Item, 'Разборка покрытий', sourcePositionNumber: '1', unit: 'м2', quantity: '10', unitPriceCurr: '100.00', totalPriceCurr: '1000.00'),
            new VerifiableRow(4, RowType::Subtotal, 'Итого прямые затраты', totalPriceCurr: '1000.00'),
            new VerifiableRow(5, RowType::Subtotal, 'ФОТ', totalPriceCurr: '800.00'),
            new VerifiableRow(6, RowType::Subtotal, 'НР Работы по реконструкции зданий', totalPriceCurr: '400.00'),
            new VerifiableRow(7, RowType::Subtotal, 'СП Работы по реконструкции зданий', totalPriceCurr: '200.00'),
            new VerifiableRow(8, RowType::Subtotal, 'Всего по позиции', totalPriceCurr: '1600.00'),
            new VerifiableRow(9, RowType::Subtotal, 'Итого по разделу 1', totalPriceCurr: '1000.00'),
            new VerifiableRow(10, RowType::SectionHeader, 'Раздел 2. Монтажные работы'),
            new VerifiableRow(11, RowType::Item, 'Позиция 1 нового раздела', sourcePositionNumber: '1', unit: 'шт', quantity: '1', unitPriceCurr: '500.00', totalPriceCurr: '500.00'),
            // Пропущена позиция 2 внутри Раздела 2!
            new VerifiableRow(12, RowType::Item, 'Позиция 3 нового раздела', sourcePositionNumber: '3', unit: 'шт', quantity: '1', unitPriceCurr: '500.00', totalPriceCurr: '500.00'),
        ],
    );
    $lsrRes = $verifier->verify($lsrWithSubtotalsAndSectionGap);
    expect($lsrRes->hasCode('section_subtotal_mismatch'))->toBeFalse()
        ->and($lsrRes->hasCode('numbering_gap'))->toBeTrue();
});

test('строгий 425-ФЗ по режимам НДС, КС-3 балансы + non_additive, ВОР/КС-2 единицы и MarketAnalysis', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1. OSNO 22%: base=1000, VAT=220, grand=1200 MUST fail (vat_rate_inertia только при реальных 20% = 200)!
    $osnoBadGrand = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [new VerifiableRow(1, RowType::Item, 'Работа', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'НДС 22%', '220.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего с НДС', '1200.00', TotalKind::GrandTotal),
        ],
    );
    $osnoBadGrandRes = $verifier->verify($osnoBadGrand);
    expect($osnoBadGrandRes->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($osnoBadGrandRes->hasCode('vat_arithmetic_mismatch'))->toBeTrue()
        ->and($osnoBadGrandRes->hasCode('vat_rate_inertia_20_vs_22'))->toBeFalse();

    // 2. USN 5% с двумя строками VAT (25 + 25 = 50, base=1000, comp=100, grand=1050):
    // обязан пройти USN-каскад (expected VAT = 55, grand = 1155), НЕ смешанную ставку!
    $usnTwoVatLines = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnVat5, inputVatCompensationAmount: '100.00'),
        rows: [new VerifiableRow(1, RowType::Item, 'Работа', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Компенсация входного НДС', '100.00', TotalKind::InputVatCompensation),
            new VerifiableTotal('t3', null, 'НДС 5% (часть 1)', '25.00', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('t4', null, 'НДС 5% (часть 2)', '25.00', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('t5', null, 'Всего по смете', '1050.00', TotalKind::GrandTotal),
        ],
    );
    $usnTwoRes = $verifier->verify($usnTwoVatLines);
    expect($usnTwoRes->hasCode('usn_cascade_vat_mismatch'))->toBeTrue()
        ->and($usnTwoRes->hasCode('usn_vat_mismatch'))->toBeFalse();

    // 3. USN 5% с известной базой материалов 1000, ставкой входного НДС 22% и нулевой компенсацией -> expected comp = 220, cascade = 1281!
    $usnZeroComp = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnVat5),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Поставка материалов',
                matCurr: '1000.00',
                unit: 'шт',
                quantity: '1',
                unitPriceCurr: '1000.00',
                totalPriceCurr: '1000.00',
            ),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Компенсация входного НДС при УСН 22%', '0.00', TotalKind::InputVatCompensation, rate: '22'),
            new VerifiableTotal('t3', null, 'НДС 5%', '50.00', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('t4', null, 'Всего с НДС', '1050.00', TotalKind::GrandTotal),
        ],
    );
    $usnZeroCompRes = $verifier->verify($usnZeroComp);
    expect($usnZeroCompRes->hasCode('usn_compensation_mismatch'))->toBeTrue()
        ->and($usnZeroCompRes->hasCode('usn_cascade_vat_mismatch'))->toBeTrue()
        ->and($usnZeroCompRes->status)->toBe(EstimateValidationStatus::Suspicious);

    // 4. VAT-exempt режимы (VatExemptNoCompensation и UsnNoVatCompensation) отклоняют ненулевой исходящий НДС:
    foreach ([TaxRegime::VatExemptNoCompensation, TaxRegime::UsnNoVatCompensation] as $exemptRegime) {
        $exemptBadVat = new VerifiableEstimate(
            passport: new VerifiablePassport(taxRegime: $exemptRegime),
            rows: [new VerifiableRow(1, RowType::Item, 'Работа', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
            totals: [
                new VerifiableTotal('t1', null, 'Итого по смете без НДС', '1000.00', TotalKind::SubtotalNoVat),
                new VerifiableTotal('t2', null, 'НДС 22%', '220.00', TotalKind::Vat, rate: '22'),
                new VerifiableTotal('t3', null, 'Всего', '1000.00', TotalKind::GrandTotal),
            ],
        );
        expect($verifier->verify($exemptBadVat)->hasCode('vat_arithmetic_mismatch'))->toBeTrue();
    }

    // 5. Метка «Итого без НДС» при kind=null классифицируется как SubtotalNoVat ДО «ндс»:
    $labelOrderEst = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [new VerifiableRow(1, RowType::Item, 'Работа', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('t1', null, 'Итого по смете без НДС', '1000.00', null),
            new VerifiableTotal('t2', null, 'НДС 22%', '220.00', null, rate: '22'),
            new VerifiableTotal('t3', null, 'Всего с НДС', '1220.00', null),
        ],
    );
    expect($verifier->verify($labelOrderEst)->status)->toBe(EstimateValidationStatus::Valid);

    // 6. KS-3: col6=300 vs footer=400 vs KS-2=400 ОБЯЗАН упасть (col6 проверяется первым!), + non_additive_with_estimates!
    $ks3BadCol6 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::SummaryCertificate, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Позиция КС-3', ks3SinceStart: '1000.00', ks3SinceYearStart: '700.00', ks3ReportingPeriod: '300.00'),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Итого без НДС', '400.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('t2', null, 'Всего по справке', '400.00', TotalKind::GrandTotal),
        ],
    );
    $pairedKs2 = new VerifiableEstimate(
        rows: [],
        passport: new VerifiablePassport(estimateType: EstimateType::Act, taxRegime: TaxRegime::VatExemptNoCompensation),
        totals: [
            new VerifiableTotal('k1', null, 'Итого без НДС', '400.00', TotalKind::SubtotalNoVat),
        ],
    );
    $ks3BadRes = $verifier->verify($ks3BadCol6, new VerificationContext(pairedKs2Acts: [$pairedKs2]));
    expect($ks3BadRes->hasCode('ks3_period_balance_violation'))->toBeTrue()
        ->and($ks3BadRes->hasCode('ks3_ks2_reconciliation_mismatch'))->toBeTrue()
        ->and($ks3BadRes->structuredValidationNotes()['non_additive_with_estimates'] ?? null)->toBeTrue();

    // 7. ВОР↔ЛСР и КС-2↔ЛСР размерностное несоответствие (м² vs м³) -> диагностика!
    $pairedLsrM3 = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::LocalEstimate, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Стяжка', sourcePositionNumber: '1', code: 'ГЭСН11-01-011-01', unit: 'м³', quantity: '10', unitPriceCurr: '100.00', totalPriceCurr: '1000.00')],
    );
    $vorUnitDrift = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Стяжка', sourcePositionNumber: '1', code: 'ГЭСН11-01-011-01', unit: 'м²', quantity: '10', vorFormula: '10')],
    );
    $vorDriftRes = $verifier->verify($vorUnitDrift, new VerificationContext(pairedLsr: $pairedLsrM3));
    expect($vorDriftRes->hasCode('vor_lsr_unit_mismatch'))->toBeTrue();

    $ks2UnitDrift = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::Act, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Стяжка', sourcePositionNumber: '1', code: 'ГЭСН11-01-011-01', unit: 'м²', quantity: '10', unitPriceCurr: '100.00', totalPriceCurr: '1000.00')],
    );
    $ks2DriftRes = $verifier->verify($ks2UnitDrift, new VerificationContext(pairedLsr: $pairedLsrM3));
    expect($ks2DriftRes->hasCode('ks2_lsr_unit_mismatch'))->toBeTrue();

    // 8. ВОР с формулой "1+2" и null quantity НЕ проходит молча: фиксирует vor_missing_quantity!
    $vorMissingQty = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Кладка', unit: 'м3', quantity: null, vorFormula: '1+2')],
    );
    expect($verifier->verify($vorMissingQty)->hasCode('vor_missing_quantity'))->toBeTrue();

    // 9. Нативный фикстур MarketAnalysis (Quantity=2, PriceCur=15000, Transport=1200.50, Storage=300, total=30000): проходит БЕЗ ложного equipment_total_mismatch!
    $marketEst = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::MarketAnalysis, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Шкаф распределительный',
                unit: 'шт',
                quantity: '2',
                unitPriceCurr: '15000.00',
                totalPriceCurr: '30000.00',
                equipmentTransportCost: '1200.50',
                equipmentZsrCost: '300.00',
            ),
        ],
        totals: [
            new VerifiableTotal('t1', null, 'Всего', '30000.00', TotalKind::GrandTotal),
        ],
    );
    $marketRes = $verifier->verify($marketEst);
    expect($marketRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($marketRes->hasCode('equipment_total_mismatch'))->toBeFalse();
});

test('УСН 0.85/0.80 (НР и СП раздельно), переходный НДС, ОСНО 22% split/duplicate, ВОР footer/resources, КА оборудования', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    // 1a. УСН 0.85/0.80: отсутствующий понижающий коэффициент К_НР=0.85 или К_СП=0.80 -> диагностика!
    $usnOmittedNr = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnNoVatCompensation, calcMethod: CalcMethod::ResourceIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кровля (пропущен 0.85 к НР при УСН)',
                unit: 'м2',
                quantity: '1',
                unitPriceCurr: '1000.00',
                totalPriceCurr: '1000.00',
                fotCurr: '500.00',
                nrRateBase: '100',
                nrCoeff: '1.0',
                nrRateApplied: '100',
                nrAmount: '500.00',
                spRateBase: '50',
                spCoeff: '0.80',
                spRateApplied: '40',
                spAmount: '200.00',
            ),
        ],
    );
    expect($verifier->verify($usnOmittedNr)->hasCode('nr_arithmetic_mismatch'))->toBeTrue();

    // 1b. УСН: НР правильный (0.85), но пропущен СП 0.80 -> независимая диагностика по СП!
    $usnOmittedSp = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnNoVatCompensation, calcMethod: CalcMethod::ResourceIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кровля (пропущен 0.80 к СП при УСН)',
                unit: 'м2',
                quantity: '1',
                unitPriceCurr: '1000.00',
                totalPriceCurr: '1000.00',
                fotCurr: '500.00',
                nrRateBase: '100',
                nrCoeff: '0.85',
                nrRateApplied: '85',
                nrAmount: '425.00',
                spRateBase: '50',
                spCoeff: '1.0',
                spRateApplied: '50',
                spAmount: '250.00',
            ),
        ],
    );
    expect($verifier->verify($usnOmittedSp)->hasCode('sp_arithmetic_mismatch'))->toBeTrue();

    // 1c. УСН: оба коэффициента 0.85 и 0.80 применены корректно -> Valid!
    $usnValid = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::UsnNoVatCompensation, calcMethod: CalcMethod::ResourceIndex),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кровля (УСН 0.85/0.80 применён верно)',
                unit: 'м2',
                quantity: '1',
                unitPriceCurr: '1000.00',
                totalPriceCurr: '1000.00',
                fotCurr: '500.00',
                nrRateBase: '100',
                nrCoeff: '0.85',
                nrRateApplied: '85',
                nrAmount: '425.00',
                spRateBase: '50',
                spCoeff: '0.80',
                spRateApplied: '40',
                spAmount: '200.00',
            ),
        ],
    );
    expect($verifier->verify($usnValid)->status)->toBe(EstimateValidationStatus::Valid);

    // 2. Переходный режим transitional_vat_20: 5% НДС в накладной строке даёт vat_arithmetic_mismatch даже если итоги сходятся!
    $transitional5Pct = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::TransitionalVat20),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('s1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('v1', null, 'НДС 5%', '50.00', TotalKind::Vat, rate: '5'),
            new VerifiableTotal('g1', null, 'Всего с НДС', '1050.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($transitional5Pct)->hasCode('vat_arithmetic_mismatch'))->toBeTrue();

    // 3a. ОСНО 22% split VAT lines (110 + 110 = 220 по базам 500 + 500 = 1000) -> Valid!
    $osnoSplitVatValid = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('s1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('v1', null, 'НДС 22% (СМР)', '110.00', TotalKind::Vat, rate: '22', taxableBase: '500.00'),
            new VerifiableTotal('v2', null, 'НДС 22% (Оборудование)', '110.00', TotalKind::Vat, rate: '22', taxableBase: '500.00'),
            new VerifiableTotal('g1', null, 'Всего с НДС', '1220.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($osnoSplitVatValid)->status)->toBe(EstimateValidationStatus::Valid);

    // 3b. ОСНО 22% duplicate VAT lines (220 + 220 = 440 при базе 1000) -> vat_arithmetic_mismatch!
    $osnoDuplicateVat = new VerifiableEstimate(
        passport: new VerifiablePassport(taxRegime: TaxRegime::OsnoVat22),
        rows: [new VerifiableRow(1, RowType::Item, 'Работы', unit: 'шт', quantity: '1', unitPriceCurr: '1000.00', totalPriceCurr: '1000.00')],
        totals: [
            new VerifiableTotal('s1', null, 'Итого без НДС', '1000.00', TotalKind::SubtotalNoVat),
            new VerifiableTotal('v1', null, 'НДС 22% (дубль 1)', '220.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('v2', null, 'НДС 22% (дубль 2)', '220.00', TotalKind::Vat, rate: '22'),
            new VerifiableTotal('g1', null, 'Всего с НДС', '1220.00', TotalKind::GrandTotal),
        ],
    );
    expect($verifier->verify($osnoDuplicateVat)->hasCode('vat_arithmetic_mismatch'))->toBeTrue();

    // 4a. ВОР без цен в строках, НО с ценой в footer totals -> vor_unexpected_price!
    $vorFooterPrice = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [new VerifiableRow(1, RowType::Item, 'Кладка', unit: 'м3', quantity: '5')],
        totals: [new VerifiableTotal('t1', null, 'Всего по ВОР', '12500.00', TotalKind::GrandTotal)],
    );
    expect($verifier->verify($vorFooterPrice)->hasCode('vor_unexpected_price'))->toBeTrue();

    // 4b. ВОР с ценой внутри вложенного ресурса -> vor_unexpected_price!
    $vorResourcePrice = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Кладка',
                unit: 'м3',
                quantity: '5',
                resources: [new VerifiableResource(ResourceType::Material, 'Кирпич', unit: 'шт', quantity: '100', priceCurr: '25.00')],
            ),
        ],
    );
    expect($verifier->verify($vorResourcePrice)->hasCode('vor_unexpected_price'))->toBeTrue();

    // 5. КА (MarketAnalysis) с вложенным ресурсом оборудования, имеющим transportCost и zsrCost -> БЕЗ equipment_total_mismatch!
    $marketNestedRes = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::MarketAnalysis, taxRegime: TaxRegime::VatExemptNoCompensation),
        rows: [
            new VerifiableRow(
                rowIndex: 1,
                rowType: RowType::Item,
                name: 'Поставка щитового оборудования',
                unit: 'компл',
                quantity: '1',
                unitPriceCurr: '5000.00',
                totalPriceCurr: '5000.00',
                resources: [
                    new VerifiableResource(
                        resourceType: ResourceType::Equipment,
                        name: 'Щит ВРУ',
                        unit: 'шт',
                        quantity: '1',
                        priceCurr: '5000.00',
                        totalCurr: '5000.00',
                        transportCost: '450.00',
                        zsrCost: '100.00',
                    ),
                ],
            ),
        ],
        totals: [new VerifiableTotal('t1', null, 'Всего', '5000.00', TotalKind::GrandTotal)],
    );
    $nestedRes = $verifier->verify($marketNestedRes);
    expect($nestedRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($nestedRes->hasCode('equipment_total_mismatch'))->toBeFalse();
});

test('не-ВОР документ с позициями и нулевым числом заполненных цен получает missing_prices и не возвращает Valid', function (EstimateType $type): void {
    $verifier = new EstimateArithmeticVerifier;
    $policy = new ReaskPolicy;

    $estimate = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: $type, rowsExpected: 2),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Позиция 1', sourcePositionNumber: '1', code: 'ТЦ-1', unit: 'шт'),
            new VerifiableRow(2, RowType::Item, 'Позиция 2', sourcePositionNumber: '2', code: 'ТЦ-2', unit: 'м2', quantity: '5'),
        ],
    );

    $res = $verifier->verify($estimate);

    expect($res->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($res->hasCode('missing_prices'))->toBeTrue()
        ->and($res->hasMonetaryDiscrepancy())->toBeFalse()
        ->and($res->diagnosticsByCode('missing_prices')[0]->nonReaskable)->toBeTrue();

    $decision = $policy->decide($res, new ReaskBudgetContext(reaskCount: 0, primaryCostUsd: '1.00', reaskEstimatedCostUsd: '0.05', analysisTrack: 'track_3_llm'));
    expect($decision->shouldReask)->toBeFalse()
        ->and($decision->reason)->toBe('only_non_reaskable_diagnostics')
        ->and($decision->terminalStatus)->toBe(EstimateValidationStatus::Suspicious);
})->with([
    'LocalEstimate' => [EstimateType::LocalEstimate],
    'MarketAnalysis' => [EstimateType::MarketAnalysis],
    'Act' => [EstimateType::Act],
    'SummaryCertificate' => [EstimateType::SummaryCertificate],
    'ResourceCalculation' => [EstimateType::ResourceCalculation],
    'ObjectEstimate' => [EstimateType::ObjectEstimate],
    'SummaryEstimate' => [EstimateType::SummaryEstimate],
    'CommercialProposal' => [EstimateType::CommercialProposal],
]);

test('КА с unitPriceCurr при quantity=null и ВОР/дефектная ведомость без цен остаются Valid без missing_prices', function (): void {
    $verifier = new EstimateArithmeticVerifier;

    $validKa = new VerifiableEstimate(
        passport: new VerifiablePassport(estimateType: EstimateType::MarketAnalysis, rowsExpected: 2),
        rows: [
            new VerifiableRow(1, RowType::Item, 'Акустическая плита', sourcePositionNumber: '1', code: 'ТЦ_1', unit: 'м2', quantity: null, unitPriceCurr: '200.00'),
            new VerifiableRow(2, RowType::Item, 'Расцепитель', sourcePositionNumber: '2', code: 'ТЦ_2', unit: 'шт', quantity: null, unitPriceCurr: '2772.00'),
        ],
    );
    $kaRes = $verifier->verify($validKa);
    expect($kaRes->status)->toBe(EstimateValidationStatus::Valid)
        ->and($kaRes->hasCode('missing_prices'))->toBeFalse();

    foreach ([EstimateType::BillOfQuantities, EstimateType::DefectList] as $pricelessType) {
        $est = new VerifiableEstimate(
            passport: new VerifiablePassport(estimateType: $pricelessType, rowsExpected: 1),
            rows: [new VerifiableRow(1, RowType::Item, 'Разработка грунта', sourcePositionNumber: '1', unit: 'м3', quantity: '10')],
        );
        $res = $verifier->verify($est);
        expect($res->status)->toBe(EstimateValidationStatus::Valid)
            ->and($res->hasCode('missing_prices'))->toBeFalse();
    }

    // Нетипизированная смета без цен (не через EstimateValidator bridge) также не получает Valid
    $untypedNoPrice = new VerifiableEstimate(
        rows: [new VerifiableRow(1, RowType::Item, 'Позиция без цены и типа')],
    );
    $untypedRes = $verifier->verify($untypedNoPrice);
    expect($untypedRes->status)->toBe(EstimateValidationStatus::Suspicious)
        ->and($untypedRes->hasCode('missing_prices'))->toBeTrue();
});
