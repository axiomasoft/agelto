<?php

declare(strict_types=1);

use App\Enums\Procurement\Intelligence\Contract\AssertionActor;
use App\Enums\Procurement\Intelligence\Contract\AssertionPolarity;
use App\Enums\Procurement\Intelligence\Contract\AssertionRole;
use App\Enums\Procurement\Intelligence\Contract\NullReason;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Enums\Procurement\Intelligence\Contract\ProvenanceTier;
use App\Enums\Procurement\Intelligence\Contract\ValueKind;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnit;
use App\Services\Procurement\Intelligence\Contract\CanonicalUnitRegistry;

test('все 7 BackedEnum каркаса Assertion v2 соответствуют спецификации S02 и S11', function (): void {
    expect(ValueKind::values())->toBe([
        'quantity',
        'numeric_range',
        'categorical',
        'dimension_tuple',
        'schedule',
        'money_price',
        'regulatory',
    ])
        ->and(ValueKind::Quantity->isSupportedInPhase02())->toBeTrue()
        ->and(ValueKind::NumericRange->isSupportedInPhase02())->toBeTrue()
        ->and(ValueKind::Categorical->isSupportedInPhase02())->toBeFalse()
        ->and(ValueKind::DimensionTuple->isSupportedInPhase02())->toBeFalse()
        ->and(ValueKind::Schedule->isSupportedInPhase02())->toBeFalse()
        ->and(ValueKind::MoneyPrice->isSupportedInPhase02())->toBeFalse()
        ->and(ValueKind::Regulatory->isSupportedInPhase02())->toBeFalse();

    expect(ProvenanceTier::values())->toBe(['structured', 'text', 'ocr', 'inferred'])
        ->and(NullReason::values())->toBe(['not_read', 'not_stated', 'not_applicable', 'conflict'])
        ->and(AssertionRole::values())->toBe(['required', 'example', 'offer', 'context', 'uncertain'])
        ->and(AssertionActor::values())->toBe(['contractor', 'customer', 'other', 'unknown'])
        ->and(AssertionPolarity::values())->toBe(['affirmed', 'negated', 'conditional', 'uncertain'])
        ->and(PiiState::values())->toBe(['unchecked', 'clean', 'redacted']);

    expect(PiiState::Unchecked->storageCode())->toBe(0)
        ->and(PiiState::Clean->storageCode())->toBe(1)
        ->and(PiiState::Redacted->storageCode())->toBe(2)
        ->and(PiiState::fromStorageCode(0))->toBe(PiiState::Unchecked)
        ->and(PiiState::fromStorageCode(1))->toBe(PiiState::Clean)
        ->and(PiiState::fromStorageCode(2))->toBe(PiiState::Redacted)
        ->and(PiiState::Unchecked->isPublishable())->toBeFalse()
        ->and(PiiState::Clean->isPublishable())->toBeTrue()
        ->and(PiiState::Redacted->isPublishable())->toBeTrue();

    $allEnums = [
        ValueKind::class,
        ProvenanceTier::class,
        NullReason::class,
        AssertionRole::class,
        AssertionActor::class,
        AssertionPolarity::class,
        PiiState::class,
    ];

    foreach ($allEnums as $enumClass) {
        $storageCodes = [];

        foreach ($enumClass::cases() as $case) {
            expect($case->label())->toBeString()->not->toBe('')->not->toBe($case->value);
            $storageCodes[] = $case->storageCode();
        }

        expect(count(array_unique($storageCodes)))->toBe(count($storageCodes));
    }
});

test('реестр CanonicalUnitRegistry содержит не менее 50 базовых единиц с уникальными ID и кодами', function (): void {
    $registry = new CanonicalUnitRegistry;
    $units = $registry->all();

    expect(count($units))->toBeGreaterThanOrEqual(50);

    $ids = array_map(static fn (CanonicalUnit $u): int => $u->unitId, $units);
    $codes = array_map(static fn (CanonicalUnit $u): string => $u->canonicalUnitCode, $units);

    expect(min($ids))->toBeGreaterThan(0)
        ->and(count(array_unique($ids)))->toBe(count($units))
        ->and(count(array_unique($codes)))->toBe(count($units))
        ->and($registry->findByCode('796')?->name)->toBe('Штука')
        ->and($registry->findByCode('113_PER_356')?->baseSiUnit)->toBe('m3/s')
        ->and($registry->findById(32)?->canonicalUnitCode)->toBe('796')
        ->and($registry->findById(0))->toBeNull();
});

test('нормализует топ-единицы из prc_estimate_resources, prc_estimate_items и prc_items, включая нотацию ;^', function (
    string $unitRaw,
    string $expectedCode,
    string $expectedBaseSi,
    string $sampleValue,
    string $expectedSiValue,
): void {
    $registry = new CanonicalUnitRegistry;
    $result = $registry->normalize($sampleValue, $unitRaw);

    expect($result->isRecognized())->toBeTrue()
        ->and($result->unitRaw)->toBe($unitRaw)
        ->and($result->canonicalUnitCode)->toBe($expectedCode)
        ->and($result->unitId)->toBeGreaterThan(0)
        ->and($result->baseSiUnit)->toBe($expectedBaseSi)
        ->and($result->valueSi)->toBe($expectedSiValue);
})->with([
    'чел.-ч' => ['чел.-ч', '539', 'man_s', '2', '7200'],
    'чел.-ч.' => ['чел.-ч.', '539', 'man_s', '1.5', '5400'],
    'чел-ч' => ['чел-ч', '539', 'man_s', '1', '3600'],
    'Человеко-час' => ['Человеко-час', '539', 'man_s', '0.5', '1800'],
    'маш.час' => ['маш.час', '9501', 'machine_s', '3', '10800'],
    'маш.-ч' => ['маш.-ч', '9501', 'machine_s', '2', '7200'],
    'Вагоно (машино)-час' => ['Вагоно (машино)-час', '9501', 'machine_s', '1', '3600'],
    'шт' => ['шт', '796', 'pcs', '4', '4'],
    'шт.' => ['шт.', '796', 'pcs', '12', '12'],
    'ШТ' => ['ШТ', '796', 'pcs', '5', '5'],
    'Штука' => ['Штука', '796', 'pcs', '7', '7'],
    'т' => ['т', '168', 'kg', '2.5', '2500'],
    '1 т груза' => ['1 т груза', '168', 'kg', '3', '3000'],
    '1т груза' => ['1т груза', '168', 'kg', '1.25', '1250'],
    'Тонна;^метрическая тонна (1000 кг)' => ['Тонна;^метрическая тонна (1000 кг)', '168', 'kg', '4', '4000'],
    'Километр;^тысяча метров' => ['Километр;^тысяча метров', '008', 'm', '2.5', '2500'],
    'м3' => ['м3', '113', 'm3', '15', '15'],
    'м³' => ['м³', '113', 'm3', '1.5', '1.5'],
    'Кубический метр' => ['Кубический метр', '113', 'm3', '10', '10'],
    'м2' => ['м2', '055', 'm2', '25', '25'],
    'м²' => ['м²', '055', 'm2', '3.5', '3.5'],
    'кв.м.' => ['кв.м.', '055', 'm2', '10', '10'],
    'Квадратный метр' => ['Квадратный метр', '055', 'm2', '100', '100'],
    'м' => ['м', '006', 'm', '42', '42'],
    'п.м' => ['п.м', '018', 'm', '18', '18'],
    'пог.м' => ['пог.м', '018', 'm', '6.5', '6.5'],
    'М/П' => ['М/П', '018', 'm', '11', '11'],
    'Погонный метр' => ['Погонный метр', '018', 'm', '9', '9'],
    'кг' => ['кг', '166', 'kg', '50', '50'],
    'л' => ['л', '112', 'm3', '250', '0.25'],
    'кВт-ч' => ['кВт-ч', '245', 'J', '2', '7200000'],
    'кВт' => ['кВт', '214', 'W', '15', '15000'],
    'компл.' => ['компл.', '839', 'set', '3', '3'],
    'Комплект' => ['Комплект', '839', 'set', '2', '2'],
    '%' => ['%', '744', 'ratio', '20', '0.2'],
    'руб' => ['руб', '383', 'RUB', '1500.50', '1500.5'],
    'Условная единица' => ['Условная единица', '876', 'conv_unit', '1', '1'],
    'усл. ед.' => ['усл. ед.', '876', 'conv_unit', '4', '4'],
    'Гектар' => ['Гектар', '059', 'm2', '1.5', '15000'],
    'Ар (100 м2)' => ['Ар (100 м2)', '109', 'm2', '2', '200'],
    'Пара (2 шт.)' => ['Пара (2 шт.)', '715', 'pcs', '3', '6'],
    'Единица' => ['Единица', '642', 'pcs', '8', '8'],
    'Месяц' => ['Месяц', '362', 's', '1', '2592000'],
    'Час' => ['Час', '356', 's', '2', '7200'],
]);

test('поддерживает масштабные префиксы 10/100/1000 и словесные масштабы строго через BCMath', function (
    string $value,
    string $unitRaw,
    string $expectedCode,
    string $expectedScale,
    string $expectedCanonicalValue,
    string $expectedSiValue,
): void {
    $registry = new CanonicalUnitRegistry;
    $result = $registry->normalize($value, $unitRaw);

    expect($result->isRecognized())->toBeTrue()
        ->and($result->unitRaw)->toBe($unitRaw)
        ->and($result->canonicalUnitCode)->toBe($expectedCode)
        ->and($result->scaleMultiplier)->toBe($expectedScale)
        ->and($result->valueInCanonicalUnit)->toBe($expectedCanonicalValue)
        ->and($result->valueSi)->toBe($expectedSiValue);
})->with([
    '10 шт' => ['3', '10 шт', '796', '10', '30', '30'],
    '100 шт' => ['2.5', '100 шт', '796', '100', '250', '250'],
    '100шт без пробела' => ['4', '100шт', '796', '100', '400', '400'],
    '1000 шт' => ['1.25', '1000 шт', '796', '1000', '1250', '1250'],
    '1 000 шт с пробелом' => ['2', '1 000 шт', '796', '1000', '2000', '2000'],
    '10 м' => ['4.5', '10 м', '006', '10', '45', '45'],
    '100 м' => ['1.2', '100 м', '006', '100', '120', '120'],
    '1000м' => ['0.5', '1000м', '006', '1000', '500', '500'],
    '100 м2' => ['3.75', '100 м2', '055', '100', '375', '375'],
    '1000 м2' => ['2', '1000 м2', '055', '1000', '2000', '2000'],
    '10000 м2' => ['0.25', '10000 м2', '055', '10000', '2500', '2500'],
    '10 м3' => ['0.4', '10 м3', '113', '10', '4', '4'],
    '100 м3' => ['1.5', '100 м3', '113', '100', '150', '150'],
    '1000 м3' => ['0.2', '1000 м3', '113', '1000', '200', '200'],
    '100 т' => ['0.5', '100 т', '168', '100', '50', '50000'],
    '10 компл' => ['3', '10 компл', '839', '10', '30', '30'],
    'тыс. руб.' => ['12.5', 'тыс. руб.', '383', '1000', '12500', '12500'],
    'Сто штук' => ['2', 'Сто штук', '796', '100', '200', '200'],
    'Тысяча квадратных метров' => ['1.5', 'Тысяча квадратных метров', '055', '1000', '1500', '1500'],
    'Тысяча кубических метров' => ['3', 'Тысяча кубических метров', '113', '1000', '3000', '3000'],
]);

test('точно нормализует расход 40 м³/ч -> 113_PER_356 и 0.011111 в BCMath без float drift', function (): void {
    $registry = new CanonicalUnitRegistry;

    $pumpFlow = $registry->normalize('40', 'м³/ч');
    expect($pumpFlow->isRecognized())->toBeTrue()
        ->and($pumpFlow->unitRaw)->toBe('м³/ч')
        ->and($pumpFlow->canonicalUnitCode)->toBe('113_PER_356')
        ->and($pumpFlow->dimension)->toBe('volumetric_flow')
        ->and($pumpFlow->baseSiUnit)->toBe('m3/s')
        ->and($pumpFlow->valueSi)->toBe('0.011111');

    // Точное деление без дрейфа float: 3600 м³/ч == ровно 1 м³/с.
    $exactFlow = $registry->normalize('3600', 'м3/час');
    expect($exactFlow->canonicalUnitCode)->toBe('113_PER_356')
        ->and($exactFlow->valueSi)->toBe('1');

    // Высокая точность BCMath для больших и малых чисел без float drift.
    $largeTons = $registry->normalize('999999999.123456', 'т');
    expect($largeTons->valueSi)->toBe('999999999123.456');

    $tinyVolume = $registry->normalize('1', 'мм³');
    expect($tinyVolume->canonicalUnitCode)->toBe('110')
        ->and($tinyVolume->valueSi)->toBe('0.000000001');

    // Совместимость и конвертация между единицами одной размерности.
    $meters = $registry->normalize('100', 'м');
    $kilometers = $registry->normalize('1', 'км');
    $area = $registry->normalize('10', 'м²');

    expect($meters->isCompatibleWith($kilometers))->toBeTrue()
        ->and($meters->isCompatibleWith($area))->toBeFalse()
        ->and($registry->convert('2500', 'м', '008'))->toBe('2.5')
        ->and($registry->convert('10', 'м²', '113'))->toBeNull();
});

test('неизвестные и мусорные строки возвращают canonical_unit_code = null и сохраняют unit_raw без догадок', function (?string $garbage): void {
    $registry = new CanonicalUnitRegistry;
    $result = $registry->normalize('10', $garbage);

    expect($result->isRecognized())->toBeFalse()
        ->and($result->canonicalUnit)->toBeNull()
        ->and($result->canonicalUnitCode)->toBeNull()
        ->and($result->unitId)->toBe(0)
        ->and($result->valueInCanonicalUnit)->toBeNull()
        ->and($result->valueSi)->toBeNull()
        ->and($result->unitRaw)->toBe($garbage ?? '');
})->with([
    'не применяется' => ['не применяется'],
    'дефис' => ['-'],
    'Условный ремонт' => ['Условный ремонт'],
    'foo_unit' => ['foo_unit'],
    'пустая строка' => [''],
    'пробелы' => ['   '],
    'null' => [null],
    'голое число' => ['1'],
    'денежная строка' => ['1958840,16'],
    '100 отверстий' => ['100 отверстий'],
    'модель техники' => ['VOGELE SUPER 1800-2'],
]);

test('stateless вызовы CanonicalUnitRegistry детерминированы при повторении', function (): void {
    $registry = new CanonicalUnitRegistry;

    $first = $registry->normalize('40', 'м³/ч');
    $second = $registry->normalize('40', 'м³/ч');

    expect($first)->toEqual($second);
});
