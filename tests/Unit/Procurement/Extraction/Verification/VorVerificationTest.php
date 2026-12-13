<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Verification\VerifiableEstimate;
use App\Dto\Procurement\Ai\Verification\VerifiablePassport;
use App\Dto\Procurement\Ai\Verification\VerifiableResource;
use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerifiableTotal;
use App\Dto\Procurement\Ai\Verification\VerificationContext;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Enums\Procurement\Estimate\EstimateType;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\ResourceType;
use App\Enums\Procurement\Estimate\RowType;
use App\Repositories\Llm\ParsingDictionaryRepository;
use App\Services\Procurement\Extraction\Verification\EstimateArithmeticVerifier;
use App\Settings\EstimateParsingSettings;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;

test('ВОР пропускает строки без сопоставимого объёма и не запрашивает денежные настройки и словари итогов', function (): void {
    $resolved = [];
    foreach ([EstimateParsingSettings::class, ParsingDictionaryRepository::class] as $dependency) {
        app()->beforeResolving($dependency, static function (string $abstract) use (&$resolved): void {
            $resolved[] = $abstract;
        });
    }

    $vor = new VerifiableEstimate([
        new VerifiableRow(1, RowType::Item, "Монтаж\nпанелей", unit: 'шт', quantity: '5'),
        new VerifiableRow(2, RowType::Item, 'Снятие', unit: 'шт', quantity: '2'),
    ], passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities));
    $lsr = new VerifiableEstimate([
        new VerifiableRow(1, RowType::Item, 'Монтаж панелей', unit: 'т', quantity: 'нет'),
        new VerifiableRow(2, RowType::Item, 'Монтаж панелей', unit: 'т', quantity: null),
        new VerifiableRow(3, RowType::Subtotal, 'Снятие', unit: 'шт', quantity: '3'),
        new VerifiableRow(4, RowType::Item, 'Перевозка', unit: 'т', quantity: '1'),
    ]);

    $result = (new EstimateArithmeticVerifier)->verify($vor, new VerificationContext(pairedLsr: $lsr));
    expect($resolved)->toBe([])
        ->and($result->status)->toBe(EstimateValidationStatus::Valid)
        ->and($result->diagnostics)->toBe([]);
});

test('ВОР сохраняет порядок проверок цен, формул и сверки с ЛСР в диагностике и заметках', function (): void {
    $vor = new VerifiableEstimate(
        rows: [
            new VerifiableRow(3, RowType::Item, 'Снятие', vorFormula: '1 / 0'),
            new VerifiableRow(2, RowType::Item, 'Покрытие', unit: 'м²', quantity: '3', vorFormula: '1+1', unitPriceCurr: '0',
                equipmentTransportCost: '0', equipmentZsrCost: '0.5', resources: [
                    new VerifiableResource(ResourceType::Material, 'Краска', priceCurr: '6', transportCost: '0.00001', zsrCost: '-7'),
                ]),
            new VerifiableRow(1, RowType::SectionHeader, 'Раздел', totalPriceBase: '8', vorFormula: '1 / 0'),
        ],
        totals: [new VerifiableTotal('i', null, 'Итого', '9')],
        passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities, rowsExpected: 3),
        totalAmount: '10',
    );
    $lsr = new VerifiableEstimate([new VerifiableRow(1, RowType::Item, '  ПОКРЫТИЕ ', unit: '100 m2', quantity: '0.05')]);
    $result = (new EstimateArithmeticVerifier)->verify($vor, new VerificationContext(pairedLsr: $lsr));

    expect($result->status)->toBe(EstimateValidationStatus::Invalid)
        ->and($result->notes)->toBe(array_column($result->diagnostics, 'message'))
        ->and(array_map(static fn (VerificationDiagnostic $d): array => [$d->code, $d->rowIndex, $d->actual], $result->diagnostics))->toBe([
            ['completeness_mismatch', null, '2'],
            ['vor_unexpected_price', null, '10'],
            ['vor_unexpected_price', null, '9'],
            ['vor_unexpected_price', 1, '8'],
            ['vor_unexpected_price', 2, '0'],
            ['vor_unexpected_price', 2, '0.5'],
            ['vor_unexpected_price', 2, '6'],
            ['vor_unexpected_price', 2, '-7'],
            ['vor_formula_mismatch', 2, '3.000000'],
            ['vor_lsr_volume_mismatch', 2, '3.000000'],
            ['vor_formula_invalid', 3, null],
        ])
        ->and($result->diagnostics[8]->context)->toBe(['formula' => '1+1'])
        ->and($result->diagnostics[9]->expected)->toBe('5.000000')
        ->and($result->diagnostics[9]->delta)->toBe('-2.0000000')
        ->and($result->diagnostics[10]->context)->toBe(['formula' => '1 / 0', 'error_code' => 'division_by_zero'])
        ->and($result->anomalousRowIndexes)->toBe([])
        ->and($result->repairTargets)->toBe([]);

    foreach (array_slice($result->diagnostics, 1) as $diagnostic) {
        expect([$diagnostic->level, $diagnostic->severity, $diagnostic->nonReaskable])->toBe([4, 'warning', true]);
    }
});

test('выбор объёма и примера расхождения ВОР совпадает с последовательным перебором ЛСР', function (): void {
    $candidates = [
        new VerifiableRow(50, RowType::Subtotal, 'Работы', unit: 'т', quantity: '99'),
        new VerifiableRow(49, RowType::Item, 'Работы', unit: 'т', quantity: 'ошибка'),
        new VerifiableRow(40, RowType::Item, 'Работы', unit: '100 м2', quantity: '0,75'),
        new VerifiableRow(39, RowType::Item, 'Работы', unit: 'кг', quantity: '-7'),
        new VerifiableRow(31, RowType::Item, 'Работы', unit: 'м²', quantity: '0.00010009'),
        new VerifiableRow(30, RowType::Item, 'Работы', unit: 'м²', quantity: '0.00010001'),
        new VerifiableRow(20, RowType::Item, 'Работы', unit: 'м²', quantity: '-10'),
        new VerifiableRow(12, RowType::Item, 'Работы', unit: '10 м²', quantity: '0.025'),
        new VerifiableRow(10, RowType::Item, 'Работы', unit: 'м²', quantity: '5'),
    ];
    $withoutUnit = new VerifiableRow(1, RowType::Item, 'Работы', unit: null, quantity: '23');
    $vorRows = [];
    foreach ([null, 'кв.м', '10 m2', 'кг', 'т'] as $unit) {
        foreach (['0', '-0.00000005', '-0.0000001', '0.2498999', '0.2499', '0.2501', '0.2501001', '-7', '23', '75', '99'] as $quantity) {
            $vorRows[] = new VerifiableRow(count($vorRows) + 1, RowType::Item, 'Работы', unit: $unit, quantity: $quantity);
        }
    }
    $vor = new VerifiableEstimate($vorRows, passport: new VerifiablePassport(estimateType: EstimateType::BillOfQuantities));
    foreach ([$candidates, [$withoutUnit, ...$candidates], [...$candidates, $withoutUnit]] as $lsrRows) {
        $result = (new EstimateArithmeticVerifier)->verify($vor, new VerificationContext(pairedLsr: new VerifiableEstimate($lsrRows)));
        $expected = [];
        foreach ($vorRows as $row) {
            $unit = UnitNormalizer::normalize($row->unit);
            $base = UnitNormalizer::canonicalBase($unit['unit_base']);
            $actual = EstimateBcMath::roundQuantity(EstimateBcMath::mul($row->quantity, $unit['unit_multiplier']));
            $firstUnit = $firstVolume = null;
            foreach ($lsrRows as $candidate) {
                $quantity = EstimateBcMath::parse($candidate->quantity);
                if ($candidate->rowType !== RowType::Item || $quantity === null) {
                    continue;
                }
                $other = UnitNormalizer::normalize($candidate->unit);
                $otherBase = UnitNormalizer::canonicalBase($other['unit_base']);
                if ($base !== '' && $otherBase !== '' && $base !== $otherBase) {
                    $firstUnit ??= $otherBase;

                    continue;
                }

                $volume = EstimateBcMath::roundQuantity(EstimateBcMath::mul($quantity, $other['unit_multiplier']));
                $firstVolume ??= $volume;
                if (EstimateBcMath::withinTolerance($actual, $volume, '0.0001', 7)) {
                    continue 2;
                }
            }

            $expected[] = $firstVolume === null
                ? [$row->rowIndex, 'vor_lsr_unit_mismatch', $firstUnit, $base, null]
                : [$row->rowIndex, 'vor_lsr_volume_mismatch', $firstVolume, $actual, bcsub($actual, $firstVolume, 7)];
        }

        expect(array_map(static fn (VerificationDiagnostic $d): array => [
            $d->rowIndex, $d->code, $d->expected, $d->actual, $d->delta,
        ], $result->diagnostics))->toBe($expected);
    }
});
